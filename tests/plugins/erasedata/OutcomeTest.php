<?php

// The durable outcome channel of datadir and AutoTools (ACC-OWNB-01,
// plugins/erasedata/outcome.php): rTorrent clears d.message on the next
// successful tracker answer, so an outcome is also kept in a custom key of
// the download and listed once per WebUI session while it still applies.

require_once dirname(__DIR__) . '/rutracker_check/TestLib.php';
require_once dirname(__DIR__) . '/rutracker_check/MiniRtorrent.php';
require_once testFindRepoRoot() . '/plugins/erasedata/outcome.php';

const OUTCOME_HASH = 'ABCDEF0123456789ABCDEF0123456789ABCDEF01';

// A legacy outcome with the original literal directory.
function outcomeValue($directory, $message, $whileStopped = false, $reason = 'r')
{
    return rawurlencode(json_encode(['at' => 1, 'reason' => $reason, 'message' => $message,
        'directory' => $directory, 'while_stopped' => $whileStopped], JSON_UNESCAPED_SLASHES));
}

$suite = new StrictTestSuite();

$suite->test('an outcome is kept in the custom key and shown as d.message, with the directory it is about', function () {
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(getCmd('d.get_directory'), true, false, ['/data/downloads/x']);
    $write = getCmd('d.set_custom') . '|' . getCmd('d.message.set');
    rXMLRPCRequest::queue($write, true, false, ['0', '0']);
    rXMLRPCRequest::queue(getCmd('d.save_full_session'), true, false, ['0']);
    strictAssertSame(true, FileOperationOutcome::record(
        'datadir',
        OUTCOME_HASH,
        'stopped-after-hash-check',
        'datadir: stopped',
        true,
    ), 'the daemon confirmed the outcome');
    $set = rXMLRPCRequest::requestsFor($write);
    strictAssertSame(1, count($set), 'one write');
    list($custom, $message) = $set[0]['commands'];
    strictAssertSame([OUTCOME_HASH, 'datadir: stopped'], $message->params, 'd.message is the immediate hint');
    strictAssertSame([OUTCOME_HASH, 'x-datadir-outcome'], array_slice($custom->params, 0, 2), 'the plugin key');
    // Stored URL-encoded: nothing in it for the core parser to escape.
    strictAssertSame(false, strpbrk($custom->params[2], "\"\\") !== false, 'the kept value has no quote or backslash');
    $kept = json_decode(rawurldecode($custom->params[2]), true);
    strictAssertSame(
        ['stopped-after-hash-check', 'datadir: stopped', '/data/downloads/x', true],
        [$kept['reason'], $kept['message'], base64_decode($kept['directory'], true), $kept['while_stopped']],
        'the kept outcome',
    );
    strictAssertSame([2, 'base64'], [$kept['version'], $kept['directory_encoding']], 'the raw directory encoding is explicit and versioned');
    strictAssertTrue(is_int($kept['at']) && abs($kept['at'] - time()) < 60, 'with its time');
    strictAssertSame(1, count(rXMLRPCRequest::requestsFor(getCmd('d.save_full_session'))), 'and a session save');
});

$suite->test('legacy byte directories survive record and pending comparisons exactly', function () {
    foreach (['/data/中文 🙂 %FF', "/data/raw\xFF\\%41"] as $directory) {
        rXMLRPCRequest::reset();
        rXMLRPCRequest::queue(getCmd('d.get_directory'), true, false, [$directory]);
        $write = getCmd('d.set_custom') . '|' . getCmd('d.message.set');
        rXMLRPCRequest::queue($write, true, false, ['0','0']);
        rXMLRPCRequest::queue(getCmd('d.save_full_session'), true, false, ['0']);
        strictAssertSame(true, FileOperationOutcome::record('datadir', OUTCOME_HASH, 'held', "path needs attention: \xFF", true), 'the outcome is confirmed');
        $requests = rXMLRPCRequest::requestsFor($write);
        $kept = $requests[0]['commands'][0]->params[2];
        $stored = json_decode(rawurldecode($kept), true);
        strictAssertSame($directory, base64_decode($stored['directory'], true), 'the journal keeps exact directory bytes, including literal percent and backslash');
        strictAssertSame('path needs attention: \\xFF', $requests[0]['commands'][1]->params[1], 'the immediate message displays unknown bytes visibly');
        rXMLRPCRequest::queue('d.multicall', true, false, [OUTCOME_HASH, "name\xFF", $directory, '0', $kept]);
        $pending = FileOperationOutcome::pending('datadir');
        strictAssertSame(1, count($pending), 'the kept outcome remains applicable to its original directory');
        strictAssertSame($directory, $pending[0][2]['directory'], 'the reader restores raw identity before comparing');
        rXMLRPCRequest::queue('d.multicall', true, false, [OUTCOME_HASH, "name\xFF", $directory, '0', $kept]);
        $notice = FileOperationOutcome::sessionNotice('datadir');
        strictAssertTrue(strpos($notice, json_encode('name\\xFF')) !== false || strpos($notice, 'name\\\\xFF') !== false, 'the session notice displays the raw torrent name visibly');
        strictAssertSame(false, strpos($notice, '\\ufffd') !== false, 'the notice introduces no replacement characters');
        rXMLRPCRequest::queue('d.multicall', true, false, [OUTCOME_HASH, 'moved', $directory . '/different', '0', $kept]);
        strictAssertSame([], FileOperationOutcome::pending('datadir'), 'an actual directory change still retires the notice');
        rXMLRPCRequest::queue('d.multicall', true, false, [OUTCOME_HASH, 'started', $directory, '1', $kept]);
        strictAssertSame([], FileOperationOutcome::pending('datadir'), 'starting a stopped download still retires its notice');
    }
});

$suite->test('old literal directories remain literal and malformed encoded outcomes are refused', function () {
    rXMLRPCRequest::reset();
    $directory = '/data/literal%FF%2F %41';
    $legacy = outcomeValue($directory, 'old valid record');
    rXMLRPCRequest::queue('d.multicall', true, false, [OUTCOME_HASH, 'old', $directory, '0', $legacy]);
    strictAssertSame(1, count(FileOperationOutcome::pending('datadir')), 'an old valid directory is never percent-decoded');
    $valid = ['version' => 2, 'directory_encoding' => 'base64', 'directory' => base64_encode($directory), 'message' => 'notice'];
    foreach ([['version' => 3], ['directory_encoding' => 'percent'], ['directory' => '%2Fdata'],
        ['directory' => base64_encode($directory) . "\n"], ['directory' => []], ['directory' => null], ['message' => 0]] as $bad) {
        $record = array_replace($valid, $bad);
        rXMLRPCRequest::queue('d.multicall', true, false, [OUTCOME_HASH, 'bad', $directory, '0', rawurlencode(json_encode($record))]);
        strictAssertSame([], FileOperationOutcome::pending('datadir'), 'malformed messages, versions and encoded directories cannot name an outcome');
    }
});

$suite->test('unavailable byte codecs refuse recording and skip unreadable notices without crashing', function () {
    $root = testFindRepoRoot();
    $record = rawurlencode(json_encode(['version' => 2, 'directory_encoding' => 'base64',
        'directory' => base64_encode("/raw\xFF"), 'message' => 'kept']));
    $script = 'require ' . var_export($root . '/tests/plugins/rutracker_check/TestLib.php', true) . ';'
        . ' require ' . var_export($root . '/plugins/erasedata/outcome.php', true) . ';'
        . ' $directory="/raw".chr(255);rXMLRPCRequest::reset();'
        . ' rXMLRPCRequest::queue("d.get_directory",true,false,array($directory));'
        . ' $ok=FileOperationOutcome::record("datadir",' . var_export(OUTCOME_HASH, true) . ',"held","notice");'
        . ' rXMLRPCRequest::queue("d.multicall",true,false,array(' . var_export(OUTCOME_HASH, true) . ',"name",$directory,"0",' . var_export($record, true) . '));'
        . ' $pending=FileOperationOutcome::pending("datadir");'
        . ' echo json_encode(array($ok,count(rXMLRPCRequest::requestsFor("d.set_custom|d.message.set")),count($pending)));';
    foreach (['base64_encode','base64_decode','base64_encode,base64_decode'] as $disabled) {
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' -d disable_functions=' . escapeshellarg($disabled) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        strictAssertSame(0, $status, 'disabled byte codecs cannot crash the outcome owner: ' . implode("\n", $output));
        strictAssertSame([false,0,0], json_decode(implode("\n", $output), true), 'unrepresentable identity never reaches a write or guessed comparison');
    }
});

$suite->test('an outcome is not written without its directory, a known plugin or a valid hash', function () {
    rXMLRPCRequest::reset();
    strictAssertSame(false, FileOperationOutcome::record('datadir', OUTCOME_HASH, 'r', 'm'), 'an unread directory');
    strictAssertSame(false, FileOperationOutcome::record('other', OUTCOME_HASH, 'r', 'm'), 'an unknown plugin');
    strictAssertSame(false, FileOperationOutcome::record('datadir', strtolower(OUTCOME_HASH), 'r', 'm'), 'a hash');
    strictAssertSame(false, FileOperationOutcome::clear('other', OUTCOME_HASH), 'nor cleared for an unknown plugin');
    strictAssertSame(
        [getCmd('d.get_directory')],
        array_column(rXMLRPCRequest::$requests, 'key'),
        'only the directory read was tried',
    );
});

$suite->test('a datadir success retires the old notice and only its own current message', function () {
    $key = 'x-datadir-outcome';
    $message = 'datadir: move refused: directory-protected; resolve the cause, then set the directory again';
    $legacy = outcomeValue('/old', $message);
    $special = 'datadir: stopped-after-hash-check directory=/a "q" \\s; $name, &';
    $encoded = rawurlencode(json_encode(['version' => 2, 'directory_encoding' => 'base64',
        'directory' => base64_encode('/old'), 'while_stopped' => true, 'message' => $special]));
    $new = outcomeValue('/new', $message);
    $other = outcomeValue('/new', 'tracker error');
    $nul = outcomeValue('/old', "datadir: a\0b");
    $malformed = outcomeValue(0, $message);
    foreach ([
        'legacy' => [$legacy, $legacy, $message, ''],
        'moved and restarted' => [$encoded, $encoded, $special, ''],
        'tracker' => [$legacy, $legacy, 'tracker error', 'tracker error'],
        'different warning' => [$legacy, $legacy, $message . '!', $message . '!'],
        'newer notice' => [$legacy, $new, $message, $message],
        'foreign text' => [$other, $other, 'tracker error', 'tracker error'],
        'truncated text' => [$nul, $nul, 'datadir: a', 'datadir: a'],
        'malformed directory' => [$malformed, $malformed, $message, $message],
        'broken notice' => ['{', '{', $message, $message],
    ] as $case => [$read, $current, $before, $after]) {
        rXMLRPCRequest::reset();
        $daemon = new MiniRtorrent('', '', '', '');
        $daemon->addDownload(OUTCOME_HASH, ['directory' => '/new', 'state' => 1, 'message' => $before,
            'customs' => [$key => $current, 'x-autotools-outcome' => 'other']]);
        // A tracker or another worker may write between the read and the callback.
        rXMLRPCRequest::queue('d.get_custom', true, false, [$read]);
        rXMLRPCRequest::queue('branch', true, false, function ($commands) use ($daemon) {
            $params = $commands[0]->params;
            $hash = array_shift($params);
            $args = array_map([RtorrentCommandArguments::class, 'quote'], $params);
            return [$daemon->exec('branch=' . implode(',', $args), $hash)];
        });
        strictAssertSame($read === $current, FileOperationOutcome::clear('datadir', OUTCOME_HASH), $case);
        $requests = rXMLRPCRequest::$requests;
        strictAssertSame(['d.get_custom', 'branch'], array_column($requests, 'key'), 'one guarded mutation: ' . $case);
        strictAssertSame([false, false], array_column($requests, 'important'), 'best effort: ' . $case);
        strictAssertSame([OUTCOME_HASH, $key], $requests[0]['commands'][0]->params, 'read the datadir key');
        $body = $requests[1]['commands'][0]->params[2];
        $actions = RtorrentCommandParser::commands($body)[0]['args'];
        strictAssertSame('$branch=d.save_full_session=,cat=cleared,cat=cleared', end($actions), 'save and acknowledge either result');
        strictAssertSame(false, strpos($body, "\0"), 'no truncated command');
        $download = $daemon->downloads[OUTCOME_HASH];
        strictAssertSame($after, $download['message'], 'message: ' . $case);
        strictAssertSame(
            [$key => $read === $current ? '' : $current, 'x-autotools-outcome' => 'other'],
            $download['customs'],
            'durable state: ' . $case,
        );
    }
});

$suite->test('an empty notice needs no write and an unreadable one never authorizes a clear', function () {
    foreach ([[true, false, [''], true], [false, false, [], false], [true, true, [''], false],
        [true, false, ['a', 'b'], false], [true, false, [0], false], [true, false, ['$value'], false]] as [$ok, $fault, $values, $expected]) {
        rXMLRPCRequest::reset();
        rXMLRPCRequest::queue('d.get_custom', $ok, $fault, $values);
        strictAssertSame($expected, FileOperationOutcome::clear('datadir', OUTCOME_HASH), 'read status');
        strictAssertSame(['d.get_custom'], array_column(rXMLRPCRequest::$requests, 'key'), 'no mutation');
    }
});

$suite->test('a fault in the aliased callback cannot confirm cleanup or trigger a replay', function () {
    $GLOBALS['testCommandAliases'] = [
        'd.get_custom' => 'd.custom', 'd.set_custom' => 'd.custom.set', 'd.get_message' => 'd.message',
    ];
    try {
        rXMLRPCRequest::reset();
        rXMLRPCRequest::queue('d.custom', true, false, [outcomeValue('/old', 'datadir: stopped')]);
        rXMLRPCRequest::queue('branch', true, true, ['cleared']);
        strictAssertSame(false, FileOperationOutcome::clear('datadir', OUTCOME_HASH), 'a fault cannot confirm cleanup');
        $branches = rXMLRPCRequest::requestsFor('branch');
        strictAssertSame(1, count($branches), 'no replay');
        $params = $branches[0]['commands'][0]->params;
        strictAssertTrue(strpos($params[1], 'd.custom=x-datadir-outcome') !== false, 'aliased key guard');
        strictAssertTrue(strpos($params[2], 'd.message=') !== false, 'aliased message guard');
        strictAssertTrue(strpos($params[2], '$d.custom.set=x-datadir-outcome,') !== false, 'aliased clear');
    } finally {
        unset($GLOBALS['testCommandAliases']);
    }
});

$suite->test('AutoTools still clears just its own key without reading the message', function () {
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.set_custom', true, false, ['0']);
    strictAssertSame(true, FileOperationOutcome::clear('autotools', OUTCOME_HASH), 'AutoTools success');
    strictAssertSame(['d.set_custom'], array_column(rXMLRPCRequest::$requests, 'key'), 'one direct write');
    strictAssertSame([OUTCOME_HASH, 'x-autotools-outcome', ''], rXMLRPCRequest::$requests[0]['commands'][0]->params, 'exact clear');
});

$suite->test('a kept outcome is listed while it applies, and the notice escapes it', function () {
    rXMLRPCRequest::reset();
    $rows = [
        OUTCOME_HASH, 'Shown "name" </script>', '/d/a', '1', outcomeValue('/d/a', 'kept <b>message</b>'),
        str_repeat('B', 40), 'Moved since', '/d/new', '1', outcomeValue('/d/old', 'stale'),
        str_repeat('C', 40), 'Started again', '/d/c', '1', outcomeValue('/d/c', 'while stopped', true),
        str_repeat('D', 40), 'Still stopped', '/d/d', '0', outcomeValue('/d/d', 'stays stopped', true),
        str_repeat('E', 40), 'None', '/d/e', '0', '',
        str_repeat('F', 40), 'Broken', '/d/f', '0', '{broken'];
    rXMLRPCRequest::queue('d.multicall', true, false, $rows);
    $notice = FileOperationOutcome::sessionNotice('autotools');
    $request = rXMLRPCRequest::$requests[0]['commands'][0]->params;
    strictAssertSame(['main', 'd.get_hash=', 'd.get_name=', 'd.get_directory=', 'd.get_state=',
        'd.get_custom=x-autotools-outcome'], $request, 'one read of the plugin key for every download');
    strictAssertSame(
        'noty(' . json_encode(
            'AutoTools: Shown "name" </script> (' . OUTCOME_HASH . '): kept <b>message</b>',
            JSON_UNESCAPED_SLASHES | JSON_HEX_TAG,
        ) . ",'error');\n"
        . 'noty(' . json_encode(
            'AutoTools: Still stopped (' . str_repeat('D', 40) . '): stays stopped',
            JSON_UNESCAPED_SLASHES | JSON_HEX_TAG,
        ) . ",'error');\n",
        $notice,
        'only outcomes that still apply are listed, as escaped JavaScript strings',
    );
    strictAssertSame(false, strpos($notice, '</script>'), 'a name cannot close the script');
    rXMLRPCRequest::reset();
    strictAssertSame('', FileOperationOutcome::sessionNotice('autotools'), 'an unanswered read shows nothing');
});

$suite->test('only the four datadir rollback holds select translated headings', function () {
    rXMLRPCRequest::reset();
    $row = [OUTCOME_HASH, 'name', '/d', '0'];
    foreach ([
        'claim-inactive' => 'datadirRollbackClaimInactive',
        'paths-ambiguous' => 'datadirRollbackPathsAmbiguous',
        'move-mismatch' => 'datadirRollbackMoveMismatch',
        'directory-changed' => 'datadirRollbackDirectoryChanged',
    ] as $suffix => $key) {
        $reason = 'directory-protected-rollback-' . $suffix;
        $value = outcomeValue('/d', $reason . ' </script>', true, $reason);
        rXMLRPCRequest::queue('d.multicall', true, false, array_merge($row, [$value]));
        $message = json_encode('DataDir: name (' . OUTCOME_HASH . '): ' . $reason . ' </script>', JSON_HEX_TAG | JSON_UNESCAPED_SLASHES);
        strictAssertSame(
            "plugin.showError('theUILang." . $key . "'," . $message . ");\n",
            FileOperationOutcome::sessionNotice('datadir'),
            'fixed language key with escaped details',
        );
    }
    foreach ([['autotools', $reason], ['datadir', [$reason]], ['datadir', $reason . '-other']] as [$plugin, $code]) {
        rXMLRPCRequest::queue('d.multicall', true, false, array_merge($row, [outcomeValue('/d', 'kept', true, $code)]));
        strictAssertSame(0, strpos(FileOperationOutcome::sessionNotice($plugin), 'noty('), 'keep ordinary notices');
    }
});

$suite->test('a long list of outcomes is counted past the limit', function () {
    rXMLRPCRequest::reset();
    $rows = [];
    for ($index = 0; $index < FileOperationOutcome::NOTICE_LIMIT + 3; $index++) {
        array_push($rows, sprintf('%040X', $index), 'n' . $index, '/d', '0', outcomeValue('/d', 'm'));
    }
    rXMLRPCRequest::queue('d.multicall', true, false, $rows);
    $lines = explode("\n", trim(FileOperationOutcome::sessionNotice('datadir')));
    strictAssertSame(FileOperationOutcome::NOTICE_LIMIT + 1, count($lines), 'the limit and one count line');
    strictAssertSame(
        'noty("DataDir: 3 more downloads keep an outcome (custom key x-datadir-outcome)",\'error\');',
        end($lines),
        'the rest is counted',
    );
});

exit($suite->run());
