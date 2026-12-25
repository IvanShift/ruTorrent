<?php

require_once('../../php/xmlrpc.php');
require_once('../../php/xmlrpc_proxy.php');
require_once(__DIR__ . '/../../php/xmlrpc_path.php');
require_once('rpccache.php');
require_once('settingspolicy.php');

$mode = "raw";
$add = [];
$ss = [];
$vs = [];
$hash = [];
$noMessage = false;
$fileNames = false;
$malformedForm = false;
if (!isset($HTTP_RAW_POST_DATA)) {
    $HTTP_RAW_POST_DATA = file_get_contents("php://input");
}
$vars = explode('&', $HTTP_RAW_POST_DATA);
foreach ($vars as $var) {
    $parts = explode("=", $var, 2);
    if (count($parts) !== 2 || $parts[0] === "") {
        $malformedForm = true;
        continue;
    }
    switch ($parts[0]) {
        case "cmd":
            {
                $add[] = rawurldecode($parts[1]);
                break;
            }
        case "s":
            {
                $ss[] = rawurldecode($parts[1]);
                break;
            }
        case "v":
            {
                $vs[] = rawurldecode($parts[1]);
                break;
            }
        case "hash":
            {
                $hash[] = $parts[1];
                break;
            }
        case "mode":
            {
                $mode = $parts[1];
                break;
            }
        case "cid":
            {
                $cid = $parts[1];
                break;
            }

        case "nomsg":
            {
                $noMessage = $parts[1] === '1';
                break;
            }
        case "names":
            {
                $fileNames = isset($parts[1]) && $parts[1] === '1';
                break;
            }
    }
}

// The settings object is cached across daemon restarts. A newer cached version
// could authorize an rc alias on an older daemon, so query this SCGI endpoint.
function httprpcVerifiedDaemonVersion()
{
    static $version = false;
    if ($version !== false) {
        return $version;
    }
    $reply = rXMLRPCRequest::send(XMLRPCProxy::daemonVersionProbe(), false);
    $separator = is_string($reply) ? strpos($reply, "\r\n\r\n") : false;
    $body = ($separator === false) ? null : substr($reply, $separator + 4);
    $version = XMLRPCProxy::daemonVersionFromReply($body);
    if ($version === null) {
        // Name a release this proxy has not reviewed, so the operator sees why.
        $why = XMLRPCProxy::daemonVersionRefusal($body);
        FileUtil::toLog('httprpc: refusing request: rTorrent version unavailable or unsupported'
            . (($why === null) ? '' : ': ' . $why));
        header('HTTP/1.0 503 Service Unavailable');
        CachedEcho::send('Could not verify the rTorrent version.'
            . (($why === null) ? '' : ' ' . htmlspecialchars($why, ENT_QUOTES, 'UTF-8') . '.'), 'text/html');
        exit;
    }
    return $version;
}

// mode= can follow cmd= in the body. Validate every extension after parsing
// the whole request, before a mode can turn it into a trusted RPC call.
foreach ($add as $ndx => $rawCommand) {
    $mappedCommand = getCmd($rawCommand);
    $safeCommand = XMLRPCProxy::sanitizeHttprpcCommandParameter(
        $rawCommand,
        $mappedCommand,
        $mode,
        rTorrentSettings::get()->aliases,
        httprpcVerifiedDaemonVersion(),
    );
    if ($safeCommand === null) {
        $refusedCommand = XMLRPCProxy::refusedCommandName($mappedCommand);
        $name = ($refusedCommand === null) ? $mappedCommand : $refusedCommand;
        $name = XMLRPCProxy::normalizeMethodName(explode('=', $name, 2)[0]);
        if ($name === null) {
            $name = 'command';
        }
        FileUtil::toLog("httprpc: refused a command parameter naming " . $name);
        header("HTTP/1.0 403 Forbidden");
        CachedEcho::send("Refused: this server does not allow "
            . htmlspecialchars($name, ENT_QUOTES, "UTF-8")
            . " on this connection.", "text/html");
        exit;
    }
    $add[$ndx] = $safeCommand;
}

// The rows of one d.multicall or f.multicall answer, each $cnt values wide.
// rtorrent sends numbers as <i8> and text as <string> or <base64>; the reader
// gives each as a PHP string. Any other shape, a nested value or a nil cell
// among them, refuses the whole table: null.
function httprpcRows($req, $cnt)
{
    $rows = $req->responseValues[0] ?? null;
    if (!is_array($rows)) {
        return(null);
    }
    foreach ($rows as $row) {
        if (!is_array($row) || (array_keys($row) !== range(0, $cnt - 1)) || (count(array_filter($row, 'is_string')) !== $cnt)) {
            return(null);
        }
    }
    return($rows);
}

function makeMulticall($cmds, $hash, $add, $prefix, &$req = null)
{
    $cmd = new rXMLRPCCommand($prefix . ".multicall", [ $hash, "" ]);
    $cmd->addParameters(array_map("getCmd", $cmds));
    foreach ($add as $prm) {
        $cmd->addParameter($prm);
    }
    $cnt = count($cmds) + count($add);
    $req = new rXMLRPCRequest($cmd);
    // Detail polling can race with torrent erase/replacement.
    if (($prefix === 'f') || ($prefix === 'p') || ($prefix === 't')) {
        $req->important = false;
    }
    if ($prefix === 'f') {
        $rows = $req->run(true) ? httprpcRows($req, $cnt) : null;
        return(($rows === null) ? false : $rows);
    }
    if ($req->success(true)) {
        $result = [];
        for ($i = 0; $i < count($req->val); $i += $cnt) {
            $result[] = array_slice($req->val, $i, $cnt);
        }
        return($result);
    }
    return(false);
}

// Whether the daemon refused $req because a command the caller added with cmd=
// does not exist: the page asks for the getters the daemon listed when the page
// loaded, and a daemon replaced since may lack them.
function lacksAddedCommand($req, $add)
{
    if (!$req->fault) {
        return(false);
    }
    foreach ($add as $command) {
        $name = explode('=', $command)[0];
        if ((strpos($req->faultString, 'does not exist') !== false
                && strpos($req->faultString, '"' . $name . '"') !== false)
            || (stripos($req->faultString, "method '" . $name . "' not defined") !== false)) {
            return(true);
        }
    }
    return(false);
}

// The socket manager stages min_alloc/max_alloc until adjust_alloc recomputes
// the allocation. A rejected recompute keeps the staged values, which then also
// breaks every later recompute, so the bounds in effect are read before they are
// touched and put back if the recompute is refused.
function getSocketAlloc($categories)
{
    $req = new rXMLRPCRequest();
    foreach ($categories as $category) {
        $req->addCommand(new rXMLRPCCommand("system.sockets." . $category . ".min_alloc"));
        $req->addCommand(new rXMLRPCCommand("system.sockets." . $category . ".max_alloc"));
    }
    $req->important = false;
    if (!$req->success(true) || (count($req->val) != 2 * count($categories))) {
        return([]);
    }
    $ret = [];
    foreach ($categories as $ndx => $category) {
        $ret[$category] = array_slice($req->val, 2 * $ndx, 2);
    }
    return($ret);
}

function restoreSocketAlloc($saved)
{
    $req = new rXMLRPCRequest();
    foreach ($saved as $category => $bounds) {
        $req->addCommand(new rXMLRPCCommand(
            "system.sockets." . $category . ".min_alloc.set",
            ["",floatval($bounds[0])],
        ));
        $req->addCommand(new rXMLRPCCommand(
            "system.sockets." . $category . ".max_alloc.set",
            ["",floatval($bounds[1])],
        ));
    }
    $req->addCommand(new rXMLRPCCommand("system.sockets.adjust_alloc"));
    // These bounds were in effect moments ago, so the recompute has to accept
    // them again. Report it rather than leave a stale allocation staged.
    if (!$req->success(true)) {
        FileUtil::toLog("setsettings: socket allocation left staged, restore was refused");
    }
}

// Every settings write is recorded: what was asked for, the value in effect
// before and after, and whether rtorrent took it. A refused batch can leave a
// value clamped or untouched, so the "to" side is read back rather than assumed.
//
// Everything on the settings page has a symmetric get_* alias except these: the
// hash_* trio stopped being readable in 0.9.0, and dht is reported through
// dht.statistics instead of a getter.
function getSettingReadCommand($name)
{
    if ($name == "dht") {
        return(null);
    }
    if ((rTorrentSettings::get()->iVersion >= 0x900)
        && in_array($name, ["hash_interval","hash_max_tries","hash_read_ahead"])) {
        return(null);
    }
    return("get_" . $name);
}

function readSettingValues($names)
{
    $ret = array_fill(0, count($names), null);
    $ndxs = [];
    $req = new rXMLRPCRequest();
    foreach ($names as $ndx => $name) {
        if (($cmd = getSettingReadCommand($name)) !== null) {
            $req->addCommand(new rXMLRPCCommand($cmd));
            $ndxs[] = $ndx;
        }
    }
    if (!count($ndxs)) {
        return($ret);
    }
    $req->important = false;
    if ($req->success(true) && (count($req->val) == count($ndxs))) {
        foreach ($ndxs as $pos => $ndx) {
            $ret[$ndx] = $req->val[$pos];
        }
    }
    return($ret);
}

function logSettingsWrite($names, $values, $before, $after, $accepted, $faultString)
{
    foreach ($names as $ndx => $name) {
        FileUtil::toLog("setsettings: " . $name
            . " requested=" . $values[$ndx]
            . " from=" . (($before[$ndx] === null) ? "unavailable" : $before[$ndx])
            . " to=" . (($after[$ndx] === null) ? "unavailable" : $after[$ndx])
            . " " . ($accepted ? "accepted" : "rejected"));
    }
    FileUtil::toLog("setsettings: batch " . ($accepted ? "accepted" : "rejected")
        . ((!$accepted && ($faultString !== '')) ? " (" . $faultString . ")" : ""));
}

function validTorrentHashBatch($hash, $malformedForm, $single = false)
{
    if ($malformedForm || !count($hash) || ($single && count($hash) !== 1)) {
        return false;
    }
    foreach ($hash as $h) {
        if (!preg_match('/^[A-Fa-f0-9]{40}$/D', $h)) {
            return false;
        }
    }
    return true;
}

function refuseTrustedHashBatch($mode)
{
    $reason = 'missing or invalid torrent hash';
    FileUtil::toLog('httprpc: ' . $mode . ' refused: ' . $reason);
    header('HTTP/1.0 400 Bad Request');
    CachedEcho::send('Refused: ' . $reason . '.', 'text/plain');
    exit;
}

// $persist: the commands change what rTorrent keeps in the session, such as a
// start or a stop, so the downloads are saved after them in the same request.
function makeSimpleCall($cmds, $hash, $persist = false)
{
    $req = new rXMLRPCRequest();
    foreach ($hash as $h) {
        foreach ($cmds as $cmd) {
            $req->addCommand(new rXMLRPCCommand($cmd, $h));
        }
    }
    if ($persist) {
        $req->addSessionSaves($hash);
    }
    return($req->success(true) ? $req->val : false);
}

function httprpcClosedBeforeHeadersMessage()
{
    return "rTorrent closed the SCGI connection before sending response headers. "
        . "A long-running request may have hit the daemon's SCGI timeout.";
}

// The label cell a names=1 file list appends to a row whose path is not
// UTF-8. Fork: pathKey, the path's bytes percent-encoded per component, keeps
// two directories apart when their bytes differ but their labels, or the
// U+FFFD the JSON reply turns those bytes into, are equal. The key only
// identifies a row in the WebUI; requests still name files by index.
function httprpcFileLabel($path, $name)
{
    $label = ['displayName' => $name];
    $value = FileUtil::displayPath($path);
    if (is_array($value)) {
        $label['pathKey'] = str_replace('%2F', '/', $value['pathKey']);
    }
    return $label;
}

function httprpcPathValues($base, $name)
{
    $pos = strrpos($base, '/');
    $save = ($pos !== false && substr($base, $pos + 1) === $name) ? substr($base, 0, $pos) : $base;
    return ['base' => FileUtil::displayPath($base), 'save' => FileUtil::displayPath($save)];
}

$result = null;
$refused = false;

if (in_array($mode, ['setsettings', 'setul', 'setdl'], true)) {
    require_once(__DIR__ . '/../../php/ratelimits.php');
}

// Several modes name a command from request input: setsettings and setprops
// concatenate one, and glbl, ttl and prp take cmd= as a name outright. A name
// that is not one stops the mode here, with whatever it had built discarded
// unsent, rather than travelling any further.
try {
    switch ($mode) {
        case "list":	/**/
            {
                $cmds = [
                    "d.get_hash=", "d.is_open=", "d.is_hash_checking=", "d.is_hash_checked=", "d.get_state=",
                    "d.get_name=", "d.get_size_bytes=", "d.get_completed_chunks=", "d.get_size_chunks=", "d.get_bytes_done=",
                    "d.get_up_total=", "d.get_ratio=", "d.get_up_rate=", "d.get_down_rate=", "d.get_chunk_size=",
                    "d.get_custom1=", "d.get_peers_accounted=", "d.get_peers_not_connected=", "d.get_peers_connected=", "d.get_peers_complete=",
                    "d.get_left_bytes=", "d.get_priority=", "d.get_state_changed=", "d.get_skip_total=", "d.get_hashing=",
                    "d.get_chunks_hashed=", "d.get_base_path=", "d.get_creation_date=", "d.get_tracker_size=", "d.is_active=",
                    "d.get_message=", "d.get_custom2=", "d.get_free_diskspace=", "d.is_private=", "d.is_multi_file=",
                    "d.is_partially_done=",
                ];
                if ($noMessage) {
                    $cmds[30] = 'd.get_custom5=';
                }
                $cmd = new rXMLRPCCommand("d.multicall", "main");
                $cmd->addParameters(array_map("getCmd", $cmds));
                foreach ($add as $prm) {
                    $cmd->addParameter($prm);
                }
                $cnt = count($cmds) + count($add);
                $req = new rXMLRPCRequest($cmd);
                if ($req->run(true) && $req->responseTypes === ['array'] && count($req->responseValues) === 1) {
                    $rows = httprpcRows($req, $cnt);
                    if ($rows === null) {
                        // The daemon answered, so the refusal must not call it unreachable.
                        $req->fault = true;
                        $req->faultString = 'Warning: rTorrent answered the list in an unexpected shape.';
                        break;
                    }
                    $theCache = new rpcCache();
                    $dTorrents = [];
                    $torrents = [];
                    foreach ($rows as $row) {
                        $torrents[$row[0]] = array_slice($row, 1);
                    }

                    // Without a previous state there is nothing to diff against, so the
                    // answer is the whole list and carries no deletions -- say so, or a
                    // client that has been running since before the state was lost keeps
                    // torrents rtorrent no longer has, with only a reload to clear them.
                    $pathValues = [];
                    foreach ($torrents as $torrentHash => $values) {
                        if (!UTF::isValid($values[25])) {
                            $pathValues[$torrentHash] = httprpcPathValues($values[25], $values[4]);
                        }
                    }
                    $hasPrevious = $theCache->calcDifference($cid, $torrents, $dTorrents);
                    foreach ($pathValues as $torrentHash => $values) {
                        if (!isset($torrents[$torrentHash][4]) && !isset($torrents[$torrentHash][25])) {
                            unset($pathValues[$torrentHash]);
                        }
                    }
                    // Cache and diff daemon bytes first: unchanged titles need no source read.
                    // Every existing cell keeps its bytes; labels for legacy names are
                    // optional side data, and source paths are read only for them.
                    require_once(__DIR__ . '/../../php/torrentfilenames.php');
                    $names = [];
                    foreach ($torrents as $torrentHash => $values) {
                        if (isset($values[4]) && TorrentFileNames::needsTitleMetadata($values[4])) {
                            $names[$torrentHash] = rXMLRPCRequest::unescapeValue($values[4]);
                        }
                    }
                    if (count($names)) {
                        try {
                            $names = TorrentFileNames::titles($names);
                        } catch (Throwable $error) {
                            // Optional display evidence must not discard the live list.
                            $names = array_map(['UTF', 'display'], $names);
                        }
                    }
                    $labelValues = [];
                    foreach ($torrents as $torrentHash => &$values) {
                        if (isset($values[14])) {
                            $label = LabelValue::fromEncoded($values[14]);
                            if (is_array($label)) {
                                $labelValues[$torrentHash] = $label;
                            }
                        }
                        if (isset($values[29])) {
                            $values[29] = UTF::display($values[29]);
                        }
                        if (isset($values[30])) {
                            $values[30] = strpos($values[30], 'VRS24mrker') === 0
                                ? 'VRS24mrker' . rawurlencode(UTF::display(rawurldecode(substr($values[30], 10))))
                                : UTF::display($values[30]);
                        }
                    }
                    unset($values);
                    $result = [ "t" => $torrents, "cid" => $cid ];
                    if (count($names)) {
                        $result['n'] = $names;
                    }
                    if (count($labelValues)) {
                        $result['l'] = $labelValues;
                    }
                    if (count($pathValues)) {
                        $result['p'] = $pathValues;
                    }
                    if (!$hasPrevious) {
                        $result["full"] = 1;
                    }
                    if (count($dTorrents)) {
                        $result["d"] = $dTorrents;
                    }
                }
                break;
            }
        case "fls":	/**/
            {
                $result = makeMulticall([
                    "f.get_path=", "f.get_completed_chunks=", "f.get_size_chunks=", "f.get_size_bytes=", "f.get_priority=",
                ], $hash[0], $add, 'f');
                if ($result === false) {
                    $result = [];
                }
                if ($fileNames) {
                    require_once('../../php/torrentfilenames.php');
                    if (TorrentFileNames::needsMetadata($result)) {
                        // Metadata matching uses raw bytes; the existing wire rows stay untouched.
                        $rawRows = $result;
                        foreach ($rawRows as &$row) {
                            if (!UTF::isValid($row[0])) {
                                $row[0] = rXMLRPCRequest::unescapeValue($row[0]);
                            }
                        }
                        unset($row);
                        $source = false;
                        try {
                            require_once('../../php/rtorrent.php');
                            if (@preg_match('/^[0-9A-F]{40}\z/i', $hash[0]) === 1) {
                                // Fork: read like the file list above, so an erase race is no logged fault.
                                $paths = new rXMLRPCRequest([new rXMLRPCCommand('get_session'), new rXMLRPCCommand('d.get_tied_to_file', $hash[0])]);
                                $paths->important = false;
                                $source = @rTorrent::getSource(strtoupper($hash[0]), $paths->success() ? $paths->val : false);
                            }
                        } catch (Throwable $error) {
                            // Optional metadata must not hide the live file list.
                        }
                        foreach (TorrentFileNames::resolve($rawRows, $hash[0], $source) as $index => $name) {
                            $result[$index][] = httprpcFileLabel($rawRows[$index][0], $name);
                        }
                    }
                }
                break;
            }
        case "prs":	/**/
            {
                $result = makeMulticall([
                    "p.get_id=", "p.get_address=", "p.get_client_version=", "p.is_incoming=", "p.is_encrypted=",
                    "p.is_snubbed=", "p.get_completed_percent=", "p.get_down_total=", "p.get_up_total=", "p.get_down_rate=",
                    "p.get_up_rate=", "p.get_id_html=", "p.get_peer_rate=", "p.get_peer_total=", "p.get_port=",
                ], $hash[0], $add, 'p');
                if ($result === false) {
                    $result = [];
                }
                break;
            }
        case "trk":	/**/
            {
                $result = makeMulticall([
                    "t.get_url=", "t.get_type=", "t.is_enabled=", "t.get_group=", "t.get_scrape_complete=",
                    "t.get_scrape_incomplete=", "t.get_scrape_downloaded=",
                    "t.get_normal_interval=", "t.get_scrape_time_last=",
                ], $hash[0], $add, 't', $req);
                if ($result === false) {
                    // Answered with the fault, which tells the page to ask without it.
                    $result = lacksAddedCommand($req, $add) ? null : [];
                }
                break;
            }
        case "stg":	/**/
            {
                $cmds = HttprpcSettingsPolicy::readCommands();
                if (rTorrentSettings::get()->iVersion >= 0x900) {
                    $cmds[5] = $cmds[6] = $cmds[7] = "cat";
                }
                $req = new rXMLRPCRequest(new rXMLRPCCommand("dht_statistics"));
                foreach ($cmds as $cmd) {
                    $req->addCommand(new rXMLRPCCommand($cmd));
                }
                foreach ($add as $prm) {
                    $req->addCommand(new rXMLRPCCommand($prm));
                }
                if ($req->success(true)) {
                    // dht.statistics is one struct, regardless of the number of counters.
                    $dht = $req->responseCommandValues[0]['dht'] ?? null;
                    $settings = array_slice($req->responseCommandValues, 1);
                    if (!is_string($dht) || count(array_filter($settings, 'is_string')) !== count($settings)) {
                        $req->fault = true;
                        $req->faultString = 'Invalid settings response';
                        break;
                    }
                    foreach ($cmds as $index => $command) {
                        if ($command === 'get_directory') {
                            $settings[$index] = FileUtil::displayPath($settings[$index]);
                        }
                    }
                    $result = array_merge([($dht === 'auto' || $dht === 'on') ? 1 : 0], $settings);
                }
                break;
            }
        case "ttl":	/**/
            {
                $cmds = [
                    "get_up_total", "get_down_total", "get_upload_rate", "get_download_rate",
                ];
                $req = new rXMLRPCRequest();
                foreach ($cmds as $cmd) {
                    $req->addCommand(new rXMLRPCCommand($cmd));
                }
                foreach ($add as $prm) {
                    $req->addCommand(new rXMLRPCCommand($prm));
                }
                if ($req->success(true)) {
                    $result = $req->val;
                }
                break;
            }
        case "opn":	/**/
            {
                $cmds = [
                    "network.http.current_open", "network.open_sockets",
                ];
                if (rTorrentSettings::get()->apiVersion >= 11) {
                    $cmds[] = "network.open_files";
                }
                $req = new rXMLRPCRequest();
                foreach ($cmds as $cmd) {
                    $req->addCommand(new rXMLRPCCommand($cmd));
                }
                if ($req->success(true)) {
                    $result = $req->val;
                    if (count($cmds) < 3) {
                        $result[] = -1;
                    }
                }
                break;
            }
        case "prp":	/**/
            {
                $cmds = [
                    "d.get_peer_exchange", "d.get_peers_max", "d.get_peers_min", "d.get_tracker_numwant", "d.get_uploads_max",
                    "d.is_private", "d.get_connection_seed",
                ];
                $req = new rXMLRPCRequest();
                foreach ($cmds as $cmd) {
                    $req->addCommand(new rXMLRPCCommand($cmd, $hash[0]));
                }
                foreach ($add as $prm) {
                    $req->addCommand(new rXMLRPCCommand($prm, $hash[0]));
                }
                if ($req->success(true)) {
                    $result = $req->val;
                }
                break;
            }
        case "trkstate":	/**/
            {
                // The WebUI sends this mode even with the httprpc JavaScript disabled,
                // and it sends trusted RPC: check the one download it names first.
                if (!validTorrentHashBatch($hash, $malformedForm, true)) {
                    refuseTrustedHashBatch('trkstate');
                }
                $req = new rXMLRPCRequest();
                foreach ($vs as $ndx => $value) {
                    $req->addCommand(new rXMLRPCCommand("t.set_enabled", [$hash[0], intval($value), intval($ss[0])]));
                }
                $req->addSessionSaves($hash);
                if ($req->success(true)) {
                    $result = $req->val;
                }
                break;
            }
        case "setprio":	/**/
            {
                // The WebUI sends this mode even with the httprpc JavaScript disabled,
                // and it sends trusted RPC: check the one download it names first.
                if (!validTorrentHashBatch($hash, $malformedForm, true)) {
                    refuseTrustedHashBatch('setprio');
                }
                $req = new rXMLRPCRequest();
                foreach ($vs as $v) {
                    // Only a spelled-out file index may select a file; intval() maps any other string to zero.
                    if (!preg_match('/^[0-9]+$/D', $v)) {
                        continue;
                    }
                    $req->addCommand(new rXMLRPCCommand("f.set_priority", [$hash[0], intval($v), intval($ss[0])]));
                }
                $req->addCommand(new rXMLRPCCommand("d.update_priorities", $hash[0]));
                $req->addSessionSaves($hash);
                if ($req->success(true)) {
                    $result = $req->val;
                }
                break;
            }
        case "recheck":	/**/
            {
                if (!validTorrentHashBatch($hash, $malformedForm)) {
                    refuseTrustedHashBatch('recheck');
                }
                $result = makeSimpleCall(["d.check_hash"], $hash);
                break;
            }
        case "getsavepath":	/**/
            {
                if (!validTorrentHashBatch($hash, $malformedForm, true)) {
                    refuseTrustedHashBatch('getsavepath');
                }
                // Read without opening a closed torrent: the d.close after a
                // temporary open would cancel a hash check the daemon queued
                // for it (rTorrent::getFilePath()). The first and last cells
                // held the answers of that d.open and d.close, "0".
                require_once(__DIR__ . '/../../php/rtorrent.php');
                $base = rTorrent::getBasePath($hash[0]);
                if ($base !== false) {
                    $result = ['0', $base, '0'];
                    if (!UTF::isValid($base)) {
                        $req = new rXMLRPCRequest(new rXMLRPCCommand('d.get_name', $hash[0]));
                        if ($req->success(true) && count($req->val) === 1) {
                            $result[] = httprpcPathValues($base, $req->val[0]);
                        } else {
                            $result = null;
                        }
                    }
                }
                break;
            }
        case "start":	/**/
            {
                $result = makeSimpleCall(["d.open","d.start","d.resume"], $hash, true);
                break;
            }
        case "stop":	/**/
            {
                $result = makeSimpleCall(["d.stop","d.close"], $hash, true);
                break;
            }
        case "updatetracker":	/**/
            {
                $result = makeSimpleCall(["d.tracker_announce"], $hash);
                break;
            }
        case "pause":	/**/
            {
                $result = makeSimpleCall(["d.stop"], $hash, true);
                break;
            }
        case "unpause":	/**/
            {
                // d.start (not just d.resume) so d.state is restored: d.resume alone
                // leaves the torrent flagged paused in the UI forever and marked
                // user-stopped for the next rtorrent restart (the direct XML-RPC
                // mount's unpause stub sends d.start as well)
                $result = makeSimpleCall(["d.start"], $hash, true);
                break;
            }
        case "removewithdata":	/**/
            {
                // This route must use the same generation-bound admission as the
                // direct erasedata door. Without the helper, deletion is refused.
                $helper = dirname(__FILE__) . "/../erasedata/removewithdata.php";
                if (!is_file($helper)) {
                    $removalRefusal = 'helper unavailable';
                    $removalMessage = 'Deletion handler unavailable.';
                    break;
                }
                require_once($helper);
                if ($malformedForm || !count($hash)) {
                    $removalRefusal = 'invalid request';
                    $removalMessage = 'Invalid deletion request: missing or invalid hash or form entry.';
                    break;
                }
                $forceDelete = isset($vs[0]) ? $vs[0] : null;
                if (is_null($forceDelete)) {
                    $removalRefusal = 'missing or invalid v';
                    $removalMessage = 'Invalid deletion request: missing or invalid v.';
                    break;
                }
                $result = erasedataAdmitRemoval($hash, $forceDelete);
                if ($result === false) {
                    $reason = erasedataAdmissionRefusalReason();
                    $removalRefusal = ($reason === 'invalid-force') ? 'missing or invalid v' : $reason;
                    $removalMessage = ($reason === 'invalid-force')
                        ? 'Invalid deletion request: missing or invalid v.'
                        : erasedataRemovalRefusalMessage($reason);
                    $result = null;
                } else {
                    erasedataReportPartialRemovalRefusal($result);
                }
                break;
            }
        case "remove":	/**/
            {
                if (!validTorrentHashBatch($hash, $malformedForm)) {
                    refuseTrustedHashBatch('remove');
                }
                $result = makeSimpleCall(["d.erase"], $hash);
                break;
            }
        case "dsetprio":	/**/
            {
                $req = new rXMLRPCRequest();
                foreach ($hash as $ndx => $h) {
                    $req->addCommand(new rXMLRPCCommand("d.set_priority", [$h, intval($vs[0])]));
                }
                $req->addSessionSaves($hash);
                if ($req->success(true)) {
                    $result = $req->val;
                }
                break;
            }
        case "setlabel":	/**/
            {
                $req = new rXMLRPCRequest();
                foreach ($hash as $ndx => $h) {
                    $req->addCommand(new rXMLRPCCommand("d.set_custom1", [$h, $vs[0]]));
                }
                $req->addSessionSaves($hash);
                if ($req->success(true)) {
                    $result = $req->val;
                }
                break;
            }
        case "trkall2":
        case "trkall":	/**/
            {
                $cmds = [
                    "t.get_url=", "t.get_type=", "t.is_enabled=", "t.get_group=", "t.get_scrape_complete=",
                    "t.get_scrape_incomplete=", "t.get_scrape_downloaded=",
                ];
                $result = [];
                if (empty($hash)) {
                    // Both public modes return the same tracker rows. Preserve the
                    // daemon's arrays: '#' is legal data in a tracker URL fragment.
                    $columns = array_merge($cmds, $add);
                    $prm = getCmd('t.multicall=') . '$' . getCmd('d.get_hash=') . ','
                        . implode(',', array_map('getCmd', $columns));
                    $req = new rXMLRPCRequest(new rXMLRPCCommand(
                        'd.multicall',
                        ['main', getCmd('d.get_hash='), $prm],
                    ));
                    if ($req->success(true) && count($req->responseValues) === 1 && is_array($req->responseValues[0])) {
                        foreach ($req->responseValues[0] as $row) {
                            if (is_array($row) && count($row) === 2 && is_string($row[0]) && is_array($row[1])) {
                                $result[$row[0]] = $row[1];
                            }
                        }
                    }
                } else {
                    foreach ($hash as $ndx => $h) {
                        $ret = makeMulticall($cmds, $h, $add, 't');
                        if ($ret === false) {
                            $result[$h] = [];
                        } else {
                            $result[$h] = $ret;
                        }
                    }
                }
                break;
            }
        case "setsettings":
            {
                // Reject the whole batch before constructing any trusted setter. The
                // settings page uses a fixed set of names; arbitrary s= would
                // otherwise become set_<name> over the internal trusted connection.
                $valid = count($ss) === count($vs);
                foreach ($ss as $setting) {
                    if (!HttprpcSettingsPolicy::allowsWrite($setting)) {
                        $valid = false;
                    }
                }
                if (!$valid) {
                    FileUtil::toLog("setsettings: refused an unsupported setting name");
                    header("HTTP/1.0 403 Forbidden");
                    CachedEcho::send("Refused: unsupported setting.", "text/html");
                    exit;
                }
                $req = new rXMLRPCRequest();
                $socketCategories = [];
                $logNames = [];
                $logValues = [];
                $rates = [];
                foreach ($vs as $ndx => $v) {
                    $name = substr($ss[$ndx], 1);
                    if ($ss[$ndx][0] == 'n') {
                        $v = floatval($v);
                    }
                    // A download added without a directory of its own is written
                    // there through any link along it, so it has to stay inside the
                    // top directory once they are followed, not only as written.
                    if ($ss[$ndx] == "sdirectory") {
                        require_once(__DIR__ . '/../../php/rtorrent.php');
                        $refusal = !rTorrentSettings::get()->correctDirectory($v) ? "invalid-directory"
                            : (!rTorrent::isInsideTopDirectory($v) ? "outside-top-directory" : "");
                        // The answer is the same as for no setting, so say why here.
                        if ($refusal !== "") {
                            FileUtil::toLog("setsettings: refused key=sdirectory reason=" . $refusal);
                            continue;
                        }
                    }
                    $socketAlloc = rTorrentSettings::get()->getSocketAllocCategory($ss[$ndx]);
                    if ($ss[$ndx] == "ndht") {
                        $cmd = new rXMLRPCCommand('dht', (($v == 0) ? "disable" : "auto"));
                    } elseif ($socketAlloc !== null) {
                        $req->addCommand(new rXMLRPCCommand(
                            "system.sockets." . $socketAlloc . ".min_alloc.set",
                            ["",$v],
                        ));
                        $cmd = new rXMLRPCCommand(
                            "system.sockets." . $socketAlloc . ".max_alloc.set",
                            ["",$v],
                        );
                        $socketCategories[$socketAlloc] = true;
                    } else {
                        $cmd = new rXMLRPCCommand('set_' . substr($ss[$ndx], 1), $v);
                    }
                    $isRate = RateLimits::isRate($name);
                    if ($isRate) {
                        $rates[$req->getCommandsCount()] = [$name, $v];
                    }
                    $req->addCommand($cmd);
                    $logNames[] = $name;
                    $logValues[] = $isRate ? strtr($v, ["\r" => '\\r', "\n" => '\\n']) : $v;
                }
                $socketCategories = array_keys($socketCategories);
                // The staged min_alloc/max_alloc values only take effect once the
                // socket manager recomputes its allocation. Send it once per batch,
                // having first read the bounds it would replace.
                $savedAlloc = [];
                if (count($socketCategories)) {
                    $savedAlloc = getSocketAlloc($socketCategories);
                    $req->addCommand(new rXMLRPCCommand("system.sockets.adjust_alloc"));
                }
                if ($req->getCommandsCount()) {
                    $before = readSettingValues($logNames);
                    [$accepted, $rateWriteFailure] = RateLimits::write($req, $rates);
                    if ($accepted && $rateWriteFailure === null) {
                        $result = $req->val;
                    } elseif (!$accepted && $rateWriteFailure !== RateLimits::WRITE_NOT_SENT && count($savedAlloc)) {
                        restoreSocketAlloc($savedAlloc);
                    }
                    logSettingsWrite(
                        $logNames,
                        $logValues,
                        $before,
                        readSettingValues($logNames),
                        $accepted,
                        $req->faultString,
                    );
                } else {
                    $result = [];
                }
                break;
            }
        case "setprops":	/**/
            {
                // This mode sends trusted RPC. Accept only the properties exposed by
                // the shipped Properties dialog, before sending any member of a batch.
                $allowedProps = ['peers_max', 'peers_min', 'tracker_numwant',
                    'ulslots', 'pex', 'superseed'];
                $propertyRefusal = null;
                if (!validTorrentHashBatch($hash, $malformedForm, true)) {
                    $propertyRefusal = 'missing or invalid torrent hash';
                } elseif (count($ss) === 0 || count($ss) !== count($vs)) {
                    $propertyRefusal = 'missing or mismatched properties';
                } else {
                    foreach ($ss as $ndx => $s) {
                        if (!in_array($s, $allowedProps, true)) {
                            $propertyRefusal = 'unsupported property';
                            break;
                        }
                        $value = $vs[$ndx];
                        if (!preg_match('/^(?:0|-?[1-9][0-9]*)$/D', $value)
                            || strlen(ltrim($value, '-')) > 10
                            || (float) $value < -2147483648 || (float) $value > 2147483647
                            || (($s === 'pex' || $s === 'superseed')
                                && $value !== '0' && $value !== '1')) {
                            $propertyRefusal = 'invalid property value';
                            break;
                        }
                    }
                }
                if ($propertyRefusal !== null) {
                    FileUtil::toLog('httprpc: setprops refused: ' . $propertyRefusal);
                    header('HTTP/1.0 400 Bad Request');
                    CachedEcho::send('Refused: ' . $propertyRefusal . '.', 'text/plain');
                }
                $req = new rXMLRPCRequest();
                foreach ($ss as $ndx => $s) {
                    if ($s == "superseed") {
                        $conn = ($vs[$ndx] != 0) ? "initial_seed" : "seed";
                        $cmd = new rXMLRPCCommand("branch", [
                            $hash[0],
                            getCmd("d.is_active="),
                            getCmd("cat") . '=$' . getCmd("d.stop=") . ',$' . getCmd("d.close=") . ',$' . getCmd("d.set_connection_seed=") . $conn . ',$' . getCmd("d.open=") . ',$' . getCmd("d.start="),
                            getCmd("d.set_connection_seed=") . $conn,
                        ]);
                    } else {
                        if ($s == "ulslots") {
                            $cmd = new rXMLRPCCommand("d.set_uploads_max");
                        } elseif ($s == "pex") {
                            $cmd = new rXMLRPCCommand("d.set_peer_exchange");
                        } else {
                            $cmd = new rXMLRPCCommand("d.set_" . $s);
                        }
                        $cmd->addParameters([$hash[0], $vs[$ndx]]);
                    }
                    $req->addCommand($cmd);
                }
                // Superseed lives in the session (d.connection_seed); save it too.
                $req->addSessionSaves($hash);
                if ($req->success(true)) {
                    $result = $req->val;
                }
                break;
            }
        case "setul":	/**/
        case "setdl":	/**/
            {
                $name = $mode === 'setul' ? 'upload_rate' : 'download_rate';
                $rate = $ss[0] ?? null;
                $req = new rXMLRPCRequest(new rXMLRPCCommand('set_' . $name, $rate));
                [$accepted, $rateWriteFailure] = RateLimits::write($req, [[$name, $rate]]);
                if ($accepted && $rateWriteFailure === null) {
                    $result = $req->val;
                }
                break;
            }
        case "unsnub":
        case "snub":
            {
                $on = (($mode == "snub") ? 1 : 0);
                $req = new rXMLRPCRequest();
                foreach ($vs as $v) {
                    $req->addCommand(new rXMLRPCCommand("p.snubbed.set", [$hash[0] . ":p" . $v,$on]));
                }
                if ($req->success(true)) {
                    $result = $req->val;
                }
                break;
            }
        case "ban":
            {
                $req = new rXMLRPCRequest();
                foreach ($vs as $v) {
                    $req->addCommand(new rXMLRPCCommand("p.banned.set", [$hash[0] . ":p" . $v,1]));
                    $req->addCommand(new rXMLRPCCommand("p.disconnect", $hash[0] . ":p" . $v));
                }
                if ($req->success(true)) {
                    $result = $req->val;
                }
                break;
            }
        case "kick":
            {
                $req = new rXMLRPCRequest();
                foreach ($vs as $v) {
                    $req->addCommand(new rXMLRPCCommand("p.disconnect", $hash[0] . ":p" . $v));
                }
                if ($req->success(true)) {
                    $result = $req->val;
                }
                break;
            }
        case "add_peer":
            {
                $req = new rXMLRPCRequest(
                    new rXMLRPCCommand("add_peer", [$hash[0], $vs[0]]),
                );
                if ($req->success(true)) {
                    $result = $req->val;
                }
                break;
            }
        case "getchunks":
            {
                $req = new rXMLRPCRequest([
                    new rXMLRPCCommand("d.get_bitfield", $hash[0]),
                    new rXMLRPCCommand("d.get_chunk_size", $hash[0]),
                    new rXMLRPCCommand("d.get_size_chunks", $hash[0]) ]);
                if (rTorrentSettings::get()->apiVersion >= 4) {
                    $req->addCommand(new rXMLRPCCommand("d.chunks_seen", $hash[0]));
                }
                if ($req->success(true)) {
                    $result = [ "chunks" => $req->val[0], "size" => $req->val[1], "tsize" => $req->val[2] ];
                    if (rTorrentSettings::get()->apiVersion >= 4) {
                        $result["seen"] = $req->val[3];
                    }
                }
                break;
            }
        default:
            {
                // The policy is shared with rpc2.php: one statement of what a
                // caller may name, for every door that reaches rtorrent through
                // this filter. The plugin conf is evaluated after it, so a
                // deployment that means this door to differ still says so there.
                if (!require(dirname(__FILE__) . '/../../php/xmlrpc_proxy_policy.php')) {
                    FileUtil::toLog('xmlrpc-proxy: conf/xmlrpc_proxy.php exists but is not readable; proxy disabled');
                    header('HTTP/1.0 503 Service Unavailable');
                    CachedEcho::send(XMLRPCProxy::faultXml('XMLRPC proxy policy is not readable.'), 'text/xml');
                    exit;
                }
                eval(FileUtil::getPluginConf('httprpc'));
                $policy = XMLRPCProxy::policySettings(get_defined_vars());
                $proxyMode = $policy['mode'];
                $proxyLog = $policy['log'];
                if ($policy['policyError'] !== null) {
                    FileUtil::toLog('xmlrpc-proxy: ' . $policy['policyError']);
                    header('HTTP/1.0 503 Service Unavailable');
                    CachedEcho::send(XMLRPCProxy::faultXml($policy['policyError']), 'text/xml');
                    exit;
                }
                if ($HTTP_RAW_POST_DATA === false) {
                    if ($proxyLog) {
                        FileUtil::toLog("xmlrpc-proxy: could not read request body");
                    }
                    header("HTTP/1.0 400 Bad Request");
                    CachedEcho::send("Could not read XMLRPC request.", "text/html");
                    exit;
                }
                if ($HTTP_RAW_POST_DATA === '') {
                    if ($proxyLog) {
                        FileUtil::toLog("xmlrpc-proxy: empty request body");
                    }
                    header("HTTP/1.0 400 Bad Request");
                    CachedEcho::send("Empty XMLRPC request.", "text/html");
                    exit;
                }
                // An explicit empty list remains an override, not a request to
                // use the built-in fallback. Invalid lists were refused above.
                $proxySafeParams = $policy['safeParams'];
                $proxyLocalPaths = $policy['allowLocalPaths'];
                $allowRootDirectory = $policy['allowRootDirectory'];
                // d.directory.set names the directory rtorrent writes a download
                // into, and the caller supplies the torrent, so it names the file
                // too. Confine it to the same boundary the panel already holds
                // itself to: correctDirectory() is applied to the directory in
                // sendTorrent(), in addtorrent.php, and to sdirectory in the
                // setsettings branch above. Raw XMLRPC reached rtorrent without it.
                //
                // $topDirectory is a global by now -- php/util.php requires
                // conf/config.php, and php/xmlrpc.php requires util.php. Where it
                // is "/" it is not a boundary at all, so the empty root is passed
                // instead and loads carrying directory setters are rejected, unless the
                // operator opted in with $XMLRPCProxyAllowRootDirectory.
                $topDir = (isset($topDirectory) && ($topDirectory !== '')) ? trim($topDirectory) : '';
                $rootBoundary = (($topDir === '') || ($topDir === '/'))
                    ? ($allowRootDirectory ? '/' : '')
                    : $topDir;

                $proxyOptions = ['directory' => [
                    'root' => $rootBoundary,
                    'resolve' => ['XMLRPCPathResolver', 'deepestExistingAncestor'],
                ]];
                if ($proxyMode === 'sanitize') {
                    $proxyOptions['rtorrentVersion'] = httprpcVerifiedDaemonVersion();
                }
                // decide() here, not process(): this endpoint owns its own
                // connection to rtorrent and needs the refused method for its
                // named XMLRPC fault. The process() adapter returns no decision
                // metadata; rpc2.php uses the same decide() contract.
                $decision = XMLRPCProxy::decide($HTTP_RAW_POST_DATA, $proxyMode, $proxySafeParams, $proxyLocalPaths, $proxyOptions);
                if ($proxyLog) {
                    foreach (XMLRPCProxy::decisionLogLines($decision, $policy) as $line) {
                        FileUtil::toLog("xmlrpc-proxy: " . $line);
                    }
                }
                if ($decision['action'] !== 'send') {
                    // This filter refused the call; rtorrent never saw it. Name the
                    // command and say this server refused it, the 403/-501 rpc2.php
                    // answers for the same refusals -- not "is rtorrent running",
                    // which sends the client to restart a client that is up.
                    header("HTTP/1.0 403 Forbidden");
                    CachedEcho::send(XMLRPCProxy::rejectionFault($decision['method']), "text/xml");
                }
                $transportFailure = null;
                $result = rXMLRPCRequest::send(
                    $decision['payload'],
                    $decision['trusted'],
                    $transportFailure,
                    rSCGITransport::RESPONSE_BODY,
                );
                if ($result === false) {
                    header("HTTP/1.0 500 Server Error");
                    $message = ($transportFailure === 'closed-before-headers')
                        ? httprpcClosedBeforeHeadersMessage()
                        : "Could not complete the rTorrent XMLRPC request.";
                    CachedEcho::send($message, "text/html");
                    exit;
                }
                if (!empty($result)) {
                    CachedEcho::send($result, "text/xml");
                }
                break;
            }
    }
} catch (rXMLRPCInvalidCommandName $e) {
    $result = null;
    $refused = true;
    // The name itself only ever reaches the log, and with anything that is not
    // printable ASCII replaced, so that it cannot forge a line there or be
    // reflected into the answer.
    FileUtil::toLog("httprpc: " . preg_replace('/[^\x20-\x7e]/', '.', $e->getMessage()));
}

if (isset($removalRefusal)) {
    header(in_array($removalRefusal, ['invalid request', 'invalid-request', 'invalid-hash',
        'missing or invalid v'], true)
        ? 'HTTP/1.0 400 Bad Request' : 'HTTP/1.0 409 Conflict');
    FileUtil::toLog('erasedata: removewithdata refused: ' . $removalRefusal);
    CachedEcho::send($removalMessage, 'text/plain');
} elseif (is_null($result)) {
    header("HTTP/1.0 500 Server Error");
    $message = "Could not reach rTorrent over XMLRPC. Is rTorrent running?";
    if (isset($rateWriteFailure)) {
        header('X-rTorrent-Rate-Write: ' . $rateWriteFailure);
        $message = $rateWriteFailure === RateLimits::WRITE_NOT_SENT ? 'Could not send the rate limit to rTorrent. Check the log.'
            : 'rTorrent applied a rate limit, but ruTorrent could not save it. Check the log.';
    } elseif ($refused) {
        $message = "Refused: not an rtorrent command name.";
    } elseif (isset($req) && $req->fault && !isset($req->transportFailure)) {
        $message = ($req->faultString === '') ? "Warning: the XMLRPC call failed." : $req->faultString;
    } else {
        // Keep the human diagnostic independent of the client's state signal.
        header("X-rTorrent-State: unreachable");
        if (isset($req) && $req->transportFailure === 'closed-before-headers') {
            $message = httprpcClosedBeforeHeadersMessage();
        }
    }
    CachedEcho::send($message, "text/html");
} else {
    CachedEcho::send(JSON::safeEncode($result), "application/json");
}
