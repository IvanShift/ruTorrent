<?php

require_once('xmlrpc.php');
require_once(__DIR__ . '/xmlrpc_path.php');
require_once('cache.php');
require_once(__DIR__ . '/commandargs.php');

class rTorrentSettings
{
    // rtorrent 0.16.21. system.sockets.available_alloc and the per-category
    // limits do not exist before it, so the whole probe is gated on this.
    public const SOCKET_ALLOC_VERSION = 0x1015;

    // The form of the daemon strings this object holds: the directory,
    // session path, home, session name and versions obtain() reads. store()
    // stamps it. A cache stored before rXMLRPCRequest handed out the daemon's
    // own bytes carries no format, so it unserializes as 0 and holds every
    // quote and backslash escaped; get() reads the daemon once more instead
    // of using it (AUD-ESC-12). Raise VALUE_FORMAT whenever those strings
    // change form.
    public const VALUE_FORMAT = 1;
    // NAME_MAX and PATH_MAX as Linux counts them, in bytes. PATH_MAX includes
    // the terminating NUL, so the longest path a call can name is one less.
    public const DIRECTORY_NAME_MAX = 255;
    public const DIRECTORY_PATH_MAX = 4095;
    public $hash = "rtorrent.dat";
    public $modified = false;
    public $linkExist = false;
    public $badXMLRPCVersion = true;
    public $directory = '/tmp';
    public $session = null;
    public $gid = [];
    public $uid = -1;
    public $iVersion = null;
    public $version;
    public $libVersion;
    public $apiVersion = 0;

    public $socketAllocBudget = 0;
    public $socketHttpAllocMax = 0;
    public $socketFilesAllocMax = 0;
    public $socketFilesAllocMin = 0;
    public $plugins = [];
    public $hooks = [];
    public $aliases = [];
    public $started = 0;
    public $server = '';
    public $portRange = '6890-6999';
    public $port = '6890';
    public $bind = '0.0.0.0';
    public $idNotFound = false;
    public $home = '';
    public $tz = null;
    public $ip = '0.0.0.0';
    public $valueFormat = 0;

    private static $theSettings = null;

    private function __construct()
    {
        if (array_key_exists("browser_timezone", $_COOKIE)) {
            $this->tz = $_COOKIE["browser_timezone"];
        }
    }

    private function __clone() {}

    public function registerPlugin($plugin, $data = true)
    {
        $this->plugins[$plugin] = $data;
    }
    public function unregisterPlugin($plugin)
    {
        unset($this->plugins[$plugin]);
    }
    public function getPluginData($plugin)
    {
        $ret = null;
        if (array_key_exists($plugin, $this->plugins)) {
            $ret = $this->plugins[$plugin];
        }
        return($ret);
    }
    public function isPluginRegistered($plugin)
    {
        return(array_key_exists($plugin, $this->plugins));
    }

    public function registerEventHook($plugin, $ename, $level = 10, $save = false)
    {
        $subject
        = [
            "name" => $plugin,
            "level" => $level,
        ];

        $sort = function ($a, $b) {
            $lvl1 = (float) $a["level"];
            $lvl2 = (float) $b["level"];
            return($lvl1 > $lvl2 ? 1
                : ($lvl1 < $lvl2 ? -1 : strcmp($a["name"], $b["name"])));
        };

        if (is_array($ename)) {
            foreach ($ename as $name) {
                $this->hooks[$name][] = $subject;
                usort($this->hooks[$name], $sort);
            }
        } else {
            $this->hooks[$ename][] = $subject;
            usort($this->hooks[$ename], $sort);
        }
        // hooks with lesser level runs first
        if ($save) {
            $this->store();
        }
    }
    public function unregisterEventHook($plugin, $ename, $save = true)
    {
        if (is_array($ename)) {
            foreach ($ename as $name) {
                $this->unregisterEventHookPrim($plugin, $name);
            }
        } else {
            $this->unregisterEventHookPrim($plugin, $ename);
        }
        if ($save) {
            $this->store();
        }
    }
    public function pushEvent($ename, $prm)
    {
        $this->pushEventWithSource($ename, $prm, $activePlugin);
    }

    // If loading or calling a hook throws, the caller can identify its plugin.
    public function pushEventWithSource($ename, $prm, &$activePlugin)
    {
        if (array_key_exists($ename, $this->hooks)) {
            $prm = [$prm];
            foreach ($this->hooks[$ename] as $hook) {
                $file = dirname(__FILE__) . '/../plugins/' . $hook['name'] . '/hooks.php';
                if (is_file($file)) {
                    $activePlugin = $hook['name'];
                    require_once($file);
                    $func = str_replace('-', '_', $hook['name']) . 'Hooks::On' . $ename;
                    if (is_callable($func)
                        && (call_user_func_array($func, $prm) == true)) {
                        break;
                    }
                }
            }
        }
    }

    public function store()
    {
        // Only obtain() sets linkExist. Keep a failed probe out of the cache:
        // readers retry it on a cache miss before resolving command aliases.
        if (!$this->linkExist || self::readOnlyContext()
            || (self::synchronousHook() && $this->valueFormat !== self::VALUE_FORMAT)) {
            return(false);
        }
        // A stale synchronous-hook cache is read-only: storing it must not
        // stamp old escaped bytes as current-format daemon strings.
        $this->valueFormat = self::VALUE_FORMAT;
        $cache = new rCache();
        return($cache->set($this));
    }

    public static function get($create = false)
    {
        if (is_null(self::$theSettings)) {
            self::$theSettings = new rTorrentSettings();
            if ($create && !self::synchronousHook()) {
                self::$theSettings->obtain();
            } else {
                $cache = new rCache();
                // Nothing read means nothing known: the first request of a
                // profile's life, a profile the web server cannot write, a
                // cache file removed. An unprobed object reports no version
                // and an empty alias map, and every caller takes it at its
                // word -- getCommand() answers with the pre-0.9 spelling of
                // each renamed command, and patchDeprecatedCommand() leaves
                // out the target argument d.multicall has taken since
                // 0.16.16. So every entry point probes here, inside the
                // once-per-process guard above: obtain() builds commands of
                // its own, and every command asks get() for the settings.
                if (!$cache->get(self::$theSettings)) {
                    if (self::synchronousHook()) {
                        self::$theSettings = null;
                        FileUtil::toLog('settings-cache-unavailable-in-synchronous-hook');
                        throw new RuntimeException('settings-cache-unavailable-in-synchronous-hook');
                    }
                    self::$theSettings->obtain();
                } elseif ((self::$theSettings->valueFormat !== self::VALUE_FORMAT
                    || empty(self::$theSettings->iVersion)) && !self::synchronousHook()) {
                    // As on a cache miss, but the plugin registrations stored
                    // with the old values stay until getplugins renews them.
                    // A cache that records no version is the same nothing
                    // written down: store() has not always refused a failed
                    // probe, so a profile carried over from an older install
                    // can hold one.
                    $stale = self::$theSettings;
                    self::$theSettings = new rTorrentSettings();
                    if (is_array($stale->plugins)) {
                        self::$theSettings->plugins = $stale->plugins;
                    }
                    if (is_array($stale->hooks)) {
                        self::$theSettings->hooks = $stale->hooks;
                    }
                    self::$theSettings->obtain();
                }
            }
        }
        return(self::$theSettings);
    }
    public function obtain()
    {
        if (self::synchronousHook()) {
            throw new RuntimeException('settings-refresh-refused-in-synchronous-hook');
        }
        $this->aliases = [];
        $req = new rXMLRPCRequest(new rXMLRPCCommand("system.client_version"));
        if ($req->run() && count($req->val)) {
            $this->linkExist = true;
            $this->version = $req->val[0];
            $parts = explode('.', $this->version);
            $this->iVersion = 0;
            for ($i = 0; $i < count($parts); $i++) {
                $this->iVersion = ($this->iVersion << 8) + (int) $parts[$i];
            }

            if ($this->iVersion > 0x806) {
                $this->aliases
                = [
                    "d.set_peer_exchange" => [ "name" => "d.peer_exchange.set", "prm" => 0 ],
                    "d.set_connection_seed" => [ "name" => "d.connection_seed.set", "prm" => 0 ],
                ];
            }
            if ($this->iVersion == 0x808) {
                $req = new rXMLRPCRequest(new rXMLRPCCommand("file.prioritize_toc"));
                $req->important = false;
                if ($req->success()) {
                    $this->iVersion = 0x809;
                }
            }
            if ($this->iVersion < 0x900) {
                require('methods-pre-0.9.0.php');
            }
            if ($this->iVersion >= 0x904) {
                require('methods-0.9.4.php');
            }
            // iVersion packs one version component per byte, so 0.10.2 is
            // 0x0a02 (0x1002 would be 0.16.2). Newer daemons inherit these.
            if ($this->iVersion >= 0x0a02) {
                require('methods-0.10.2.php');
            }
            if ($this->iVersion >= 0x1000) {
                require('methods-0.16.0.php');
            }
            if ($this->iVersion >= 0x1010) {
                require('methods-0.16.16.php');
            }
            if ($this->iVersion >= 0x1012) {
                require('methods-0.16.18.php');
            }
            $this->apiVersion = 0;
            if ($this->iVersion >= 0x901) {
                $req = new rXMLRPCRequest(new rXMLRPCCommand("system.api_version"));
                $req->important = false;
                if ($req->success()) {
                    $this->apiVersion = $req->val[0];
                }
            }
            // system.sockets.available_alloc is the total the configurable
            // categories may share. internal and rpc are not exposed on the
            // settings page, so what is left is what open files and HTTP
            // connections have between them. Absent before rtorrent 0.16.21.
            if (self::socketAllocSupported($this->iVersion)) {
                $req = new rXMLRPCRequest([
                    new rXMLRPCCommand("system.sockets.available_alloc"),
                    new rXMLRPCCommand("system.sockets.internal.max_size"),
                    new rXMLRPCCommand("system.sockets.rpc.max_size"),
                    new rXMLRPCCommand("system.sockets.http.max_alloc.limit"),
                    new rXMLRPCCommand("system.sockets.files.max_alloc.limit"),
                    new rXMLRPCCommand("system.sockets.files.min_alloc.limit") ]);
                $req->important = false;
                if ($req->success()) {
                    $this->applySocketAllocLimits($req->val);
                }
            }

            $req = new rXMLRPCRequest(new rXMLRPCCommand(
                "convert.kb",
                ['',floatval(1024)],
            ));
            if ($req->run()) {
                if (!$req->fault) {
                    $this->badXMLRPCVersion = false;
                }
                // The size limit is a request, not a reading. Sent inside the
                // batch below, a refusal would take every reading with it.
                //
                // 16777216 is SCgiTask::max_content_size, which the SCGI
                // transport applies to CONTENT_LENGTH: a request larger than
                // that is refused whatever this limit says, so asking for more
                // buys nothing and from 0.16.22 rtorrent refuses to set it.
                // Worth asking for at all because the default, 524288, is
                // smaller than plenty of torrent files, and load.raw_start
                // carries them through here.
                if (!self::readOnlyContext()) {
                    $req = new rXMLRPCRequest(new rXMLRPCCommand("set_xmlrpc_size_limit", 16777216));
                    $req->important = false;
                    $req->success();
                }

                $req = new rXMLRPCRequest([
                    new rXMLRPCCommand("get_directory"),
                    new rXMLRPCCommand("get_session"),
                    new rXMLRPCCommand("system.library_version"),
                    new rXMLRPCCommand("get_name"),
                    new rXMLRPCCommand("get_port_range"),
                    new rXMLRPCCommand("get_bind"),
                    new rXMLRPCCommand("get_ip"),
                ]);
                if ($req->success()) {
                    $this->directory = $req->val[0];
                    $this->session = $req->val[1];
                    $this->libVersion = $req->val[2];
                    $this->server = $req->val[3];
                    $this->portRange = $req->val[4];
                    $this->port = intval($this->portRange);
                    $this->bind = $req->val[5];
                    $this->ip = $req->val[6];

                    if ($this->iVersion >= 0x809) {
                        $req = new rXMLRPCRequest(new rXMLRPCCommand("network.listen.port"));
                        $req->important = false;
                        if ($req->success()) {
                            $this->port = intval($req->val[0]);
                        }
                    }

                    if (User::isLocalMode() && !self::readOnlyContext()) {
                        if (!empty($this->session)) {
                            $this->started = @filemtime($this->session . '/rtorrent.lock');
                            if ($this->started === false) {
                                $this->started = 0;
                            }
                        }
                        $id = Utility::getExternal('id');
                        $req = new rXMLRPCRequest(
                            new rXMLRPCCommand("execute_capture", ["sh","-c",$id . " -u ; " . $id . " -G ; echo ~ "]),
                        );
                        if ($req->run() && !$req->fault && (($line = explode("\n", $req->val[0])) !== false) && (count($line) > 2)) {
                            $this->uid = intval(trim($line[0]));
                            $this->gid = explode(' ', trim($line[1]));
                            $this->home = trim($line[2]);
                            $this->expandHomePath($this->directory);
                        } else {
                            $this->idNotFound = true;
                        }
                    }
                    $this->store();
                }
            }
        }
    }
    // The WebUI's view of a reachable daemon, as one script statement. The
    // versions are daemon strings in the daemon's own bytes, so they travel
    // as JSON::jsValue() literals: a quote or a backslash in them must not
    // end the literal it sits in.
    public function systemInfoScript($trackerStatusCommands = [])
    {
        return("theWebUI.systemInfo.rTorrent = { started: true, iVersion : " . $this->iVersion . ", version : "
            . JSON::jsValue($this->version) . ", libVersion : " . JSON::jsValue($this->libVersion) . ", apiVersion : " . intval($this->apiVersion)
            . ", trackerStatusCommands : " . JSON::jsValue($trackerStatusCommands)
            . ", socketAllocBudget : " . $this->socketAllocBudget
            . ", socketHttpAllocMax : " . $this->socketHttpAllocMax
            . ", socketFilesAllocMax : " . $this->socketFilesAllocMax
            . ", socketFilesAllocMin : " . $this->socketFilesAllocMin . " };\n");
    }
    public function getCommand($cmd)
    {
        $add = '';
        $len = strlen($cmd);
        if ($len && ($cmd[$len - 1] == '=')) {
            $cmd = substr($cmd, 0, -1);
            $add = '=';
        }
        return(array_key_exists($cmd, $this->aliases) ? $this->aliases[$cmd]["name"] . $add : $cmd . $add);
    }
    public function getRatioGroupCommand($ratio, $cmd, $args)
    {
        // The limits of a ratio group are not reached the same way on
        // every rtorrent:
        //
        // Below 0.15 they are group2.NAME.ratio.{min,max,upload}[.set].
        // Some 0.9.8 builds also define group.NAME.ratio.*, others do
        // not, so group2.* is the name that works on all of them. It
        // takes (target, value); patchDeprecatedCommand() prepends the
        // target.
        //
        // 0.15.x stubs group2.*, and group.NAME.*.set takes a bare value,
        // rejecting (target, value) with "Wrong object type".
        //
        // 0.16+ removed group2.*, and group.NAME.*.set requires
        // (target, value), rejecting a bare value with "invalid
        // parameters: target must be a string".
        //
        // ratio.enable, ratio.disable and ratio.command are group.NAME.*
        // on every version.
        if (($this->iVersion >= 0x904) && ($this->iVersion < 0x0f00)
            && preg_match('/^ratio\.(min|max|upload)(\.set)?$/', $cmd)) {
            return(new rXMLRPCCommand("group2." . $ratio . "." . $cmd, $args));
        }
        if (($this->iVersion >= 0x1000) && (substr($cmd, -4) === ".set")) {
            if (!is_array($args)) {
                $args = [$args];
            }
            array_unshift($args, "");
        }
        return(new rXMLRPCCommand("group." . $ratio . "." . $cmd, $args));
    }
    public function getEventCommand($cmd1, $cmd2, $args)
    {
        if ($this->iVersion < 0x804) {
            $cmd = new rXMLRPCCommand($cmd1);
        } else {
            $cmd = new rXMLRPCCommand('system.method.set_key', 'event.download.' . $cmd2);
        }
        $cmd->addParameters($args);
        return($cmd);
    }
    /**
     * Select the required counters and timestamps, plus message getters both
     * listed by the daemon and permitted by XMLRPCProxy for its version.
     *
     * @param int|null $version packed rTorrent version
     * @param array|null $methods the method names the daemon listed
     * @return string[]
     */
    public static function getTrackerStatusCommands($version, $methods)
    {
        $commands = ['t.success_counter', 't.failed_counter', 't.success_time_last', 't.failed_time_last'];
        if (!is_array($methods) || array_diff($commands, $methods)) {
            return [];
        }
        if (!class_exists('XMLRPCProxy', false)) {
            require_once(__DIR__ . '/xmlrpc_proxy.php');
        }
        foreach (['t.error_message', 't.warning_message'] as $getter) {
            if (in_array($getter, $methods, true) && XMLRPCProxy::nativeOnDaemon($getter, $version)) {
                $commands[] = $getter;
            }
        }
        return $commands;
    }
    /**
     * Whether the daemon reports its socket allocation limits at all.
     *
     * @param int|null $iVersion packed rtorrent version, or null when unknown
     */
    public static function socketAllocSupported($iVersion)
    {
        // null before the version has been read, and 0 is the sentinel
        // php/getplugins.php emits while the daemon is unreachable. Both
        // compare below the threshold, so neither is asked.
        return($iVersion >= self::SOCKET_ALLOC_VERSION);
    }

    /**
     * Take the limits out of the answer to the six-command probe.
     *
     * The budget is what the two categories the settings page offers have
     * between them: the total, less the two categories it does not offer. A
     * daemon that answered with anything else leaves the defaults alone --
     * a zero budget is read as "unknown" by the settings page, and a wrong
     * one would be offered to the user as a limit to type against.
     *
     * @param array $val the six values, in the order they were asked for
     */
    public function applySocketAllocLimits($val)
    {
        if (!is_array($val) || (count($val) != 6)) {
            return(false);
        }
        foreach ($val as $v) {
            if (!is_numeric($v)) {
                return(false);
            }
        }
        $this->socketAllocBudget = max(0, $val[0] - $val[1] - $val[2]);
        $this->socketHttpAllocMax = $val[3];
        $this->socketFilesAllocMax = $val[4];
        $this->socketFilesAllocMin = $val[5];
        return(true);
    }

    public function getOnInsertCommand($args)
    {
        return($this->getEventCommand('on_insert', 'inserted_new', $args));
    }
    public function getOnEraseCommand($args)
    {
        return($this->getEventCommand('on_erase', 'erased', $args));
    }
    public function getOnFinishedCommand($args)
    {
        return($this->getEventCommand('on_finished', 'finished', $args));
    }
    public function getOnResumedCommand($args)
    {
        return($this->getEventCommand('on_start', 'resumed', $args));
    }
    public function getOnHashdoneCommand($args)
    {
        return($this->getEventCommand('on_hash_done', 'hash_done', $args));
    }
    public function getAbsScheduleCommand($name, $interval, $cmd)	// $interval in seconds
    {
        global $schedule_rand;
        if (!isset($schedule_rand)) {
            $schedule_rand = 10;
        }
        $startAt = $interval + rand(0, $schedule_rand);
        return(new rXMLRPCCommand("schedule", [ $name . User::getUser(), $startAt . "", $interval . "", $cmd ]));
    }
    public function getScheduleCommand($name, $interval, $cmd, &$startAt = null, $now = null, $daemonClock = false)	// $interval in minutes
    {
        // The start has to be deterministic, not jittered with rand().
        // php/getplugins.php re-runs every enabled plugin's init.php on each
        // full load of the web interface, and rTorrent's scheduler replaces an
        // entry that reuses a key, restarting its countdown at now+start
        // (CommandScheduler::insert). With a random offset a reload landing in
        // the jitter window -- after the wall-clock boundary but before the
        // task actually fired -- recomputed to the *next* boundary, so a user
        // who kept refreshing cost the task a whole interval each time.
        // getAlignedStart spreads the tasks over that same window by the crc32
        // of their key instead, so every re-registration of one task resolves
        // to the same absolute instant; it counts in seconds, hence the
        // conversion first. It also never returns 0, so a reload cannot fire
        // the task at once, and $startAt stays the seconds-until-fire that
        // callers such as plugins/rss report as the next update time.
        //
        // $now is the same clock seam getAlignedStart already carries, and it
        // is here for the same reason: what this function has to promise is
        // that two registrations made at *different* instants resolve to the
        // same fire time, and a caller that can only read the clock samples a
        // single instant. Production callers pass nothing and get time().
        $interval = $interval * 60;
        if ($now === null) {
            $now = time();
        }
        $startAt = self::getAlignedStart($name, $interval, $now);
        if ($daemonClock && $interval >= 1) {
            // schedule measures relative starts from its cached callback clock,
            // which may lag PHP while another callback runs. Subtract that same
            // clock inside this callback to preserve the selected absolute slot.
            // Only an overdue target advances to the next profile phase; a
            // cached clock more than one interval behind still targets T.
            $difference = '$math.sub=' . ($now + $startAt) . ',$system.time=';
            $shifted = '$math.sub=' . RtorrentCommandArguments::quote($difference) . ',1';
            $remainder = '$math.mod=' . RtorrentCommandArguments::quote($shifted) . ',' . $interval;
            $positive = '$math.add=' . $interval . ',' . RtorrentCommandArguments::quote($remainder);
            $normalized = '$math.mod=' . RtorrentCommandArguments::quote($positive) . ',' . $interval;
            $delay = '$math.add=1,' . RtorrentCommandArguments::quote($normalized);
            $delay = '$math.max=' . RtorrentCommandArguments::quote($difference)
                . ',' . RtorrentCommandArguments::quote($delay);
            $delay = '$cat=' . RtorrentCommandArguments::quote($delay);
            $command = getCmd('schedule') . '=' . RtorrentCommandArguments::quote($name . User::getUser())
                . ',' . RtorrentCommandArguments::quote($delay) . ',' . $interval
                . ',' . RtorrentCommandArguments::quote($cmd);
            return(new rXMLRPCCommand('branch', ['', 1, $command]));
        }
        return(new rXMLRPCCommand("schedule", [ $name . User::getUser(), $startAt . "", $interval . "", $cmd ]));
    }
    public static function getAlignedStart($name, $interval, $now = null)	// $interval in seconds
    {
        global $schedule_rand;
        if (!isset($schedule_rand)) {
            $schedule_rand = 10;
        }
        if ($interval < 1) {
            return(0);
        }
        if (is_null($now)) {
            $now = time();
        }
        $offset = ($schedule_rand > 0) ? (abs(crc32($name . User::getUser())) % ($schedule_rand + 1)) : 0;
        $startAt = (($offset - $now) % $interval + $interval) % $interval;
        return($startAt < 1 ? $interval : $startAt);
    }
    public function getAlignedScheduleCommand($name, $interval, $cmd)	// $interval in seconds
    {
        return(new rXMLRPCCommand("schedule", [ $name . User::getUser(),
            self::getAlignedStart($name, $interval) . "", $interval . "", $cmd ]));
    }
    public function getRemoveScheduleCommand($name)
    {
        return(new rXMLRPCCommand("schedule_remove", $name . User::getUser()));
    }

    /**
     * The absolute directory a user's typed directory names, or false.
     *
     * A relative value is joined to $default, rtorrent's default directory,
     * or to $top when $default is not inside $top. An absolute value inside
     * $top is kept; one outside it is read as relative to $top, so "/x" is
     * <top>/x. "//", "." and ".." are folded, and a value that would end
     * outside $top is put under it the same way, so ".." cannot leave it.
     * "~" is an ordinary character.
     *
     * Refused before anything is joined: a URL or a magnet link, which
     * folding would turn into an ordinary looking path; a NUL byte; and a
     * name no filesystem holds. The result is refused when it is longer than
     * a path can be.
     */
    public static function userDirectory($dir, $top, $default = '')
    {
        if (!is_string($dir) || (strpos($dir, "\0") !== false)
            || preg_match('`[A-Za-z][A-Za-z0-9+.-]*://`', $dir) || (stripos($dir, 'magnet:?') !== false)) {
            return(false);
        }
        foreach (explode('/', $dir) as $name) {
            if (strlen($name) > self::DIRECTORY_NAME_MAX) {
                return(false);
            }
        }
        $top = FileUtil::fullpath('/' . $top);
        $rooted = FileUtil::fullpath('/' . $dir);
        if (($dir !== '') && ($dir[0] === '/')) {
            $path = $rooted;
        } else {
            $base = FileUtil::fullpath('/' . $default);
            if (!is_string($default) || ($default === '') || !self::isUnder($base, $top)) {
                $base = $top;
            }
            $path = FileUtil::fullpath($base . '/' . $dir);
        }
        if (!self::isUnder($path, $top)) {
            $path = FileUtil::fullpath($top . $rooted);
        }
        if (strlen($path) > self::DIRECTORY_PATH_MAX) {
            return(false);
        }
        return($path);
    }

    /**
     * Resolve a typed directory under the configured top. Real daemon paths
     * and picker entries use correctReportedDirectory() so their identity is
     * never moved under a different directory.
     */
    public function correctDirectory(&$dir, $resolve_links = false, $preserve_top = false)
    {
        global $topDirectory;
        $resolved = self::userDirectory($dir, $topDirectory, $this->directory);
        if ($resolved === false) {
            return(false);
        }
        $dir = $resolved;
        return($this->checkDirectoryBoundary($dir, $resolve_links, $preserve_top));
    }

    /** Judge a daemon-reported path without changing which directory it names. */
    public function correctReportedDirectory(&$dir, $resolve_links = false, $preserve_top = false)
    {
        if (!$this->expandHomePath($dir)) {
            return(false);
        }
        $base = $this->directory;
        if ((!strlen($dir) || $dir[0] != '/') && !$this->expandHomePath($base)) {
            return(false);
        }
        $dir = FileUtil::fullpath($dir, $base);
        return($this->checkDirectoryBoundary($dir, $resolve_links, $preserve_top));
    }
    // The file and HTTP socket limits belong to libtorrent's socket manager:
    // network.max_open_files.set is an inert stub, and
    // system.sockets.<category>.max_alloc is a ceiling that can only lower the
    // allocation. Landing on the exact requested value therefore needs both
    // min_alloc and max_alloc, followed by a system.sockets.adjust_alloc
    // recompute -- nothing takes effect until adjust_alloc runs.
    //
    // Before 0.16.19, an over-budget adjust_alloc could terminate the daemon;
    // from 0.16.19, it returns a normal XMLRPC fault.
    // 0.16.20 exposes shared allocation totals and the generic minimum, but
    // not per-category hard-limit getters; 0.16.21 adds the per-category
    // limit getters used by the UI's complete six-value preflight.
    // The fault/rollback path remains the final safety boundary because
    // values can change between pre-read and adjust_alloc.
    public function getSocketAllocCategory($name)
    {
        if ($this->iVersion < 0x1013) {
            return(null);
        }
        if ($name == "nmax_open_files") {
            return("files");
        }
        if ($name == "nmax_open_http") {
            return("http");
        }
        return(null);
    }
    public function patchDeprecatedCommand($cmd, $name)
    {
        if ((array_key_exists($name, $this->aliases) && $this->aliases[$name]["prm"])
            || (($this->iVersion >= 0x904) && (strpos($cmd->command, "group2.") === 0))) {
            $cmd->addParameter("");
        }
    }
    public function maxContentSize()
    {
        return 2 << (20 + 3 * ($this->apiVersion >= 11));
    }
    public function patchDeprecatedRequest($commands)
    {
        if ($this->iVersion >= 0x904) {
            foreach ($commands as $cmd) {
                $prefix = '';
                if (strpos($cmd->command, 't.') === 0) {
                    $prefix = ':t';
                } elseif (strpos($cmd->command, 'p.') === 0) {
                    $prefix = ':p';
                } elseif (strpos($cmd->command, 'f.') === 0) {
                    $prefix = ':f';
                }
                if (!empty($prefix)
                    && (count($cmd->params) > 1)
                    && (substr($cmd->command, -10) !== '.multicall')
                    && (strpos($cmd->params[0]->value, ':') === false)) {
                    $cmd->params[0]->value = $cmd->params[0]->value . $prefix . $cmd->params[1]->value;
                    array_splice($cmd->params, 1, 1);
                }
            }
        }
    }
    protected function unregisterEventHookPrim($plugin, $ename)
    {
        if (array_key_exists($ename, $this->hooks)) {
            foreach ($this->hooks[$ename] as $i => $subject) {
                // A cache written before 63f15c6c holds the plugin name alone
                // where a subject array sits now, and either shape answers for
                // the same registration.
                if (($subject["name"] ?? $subject) === $plugin) {
                    unset($this->hooks[$ename][$i]);
                    if (empty($this->hooks[$ename])) {
                        unset($this->hooks[$ename]);
                    }
                    break;
                }
            }
        }
    }
    private static function synchronousHook()
    {
        return defined('RUTORRENT_SYNCHRONOUS_HOOK') && RUTORRENT_SYNCHRONOUS_HOOK;
    }

    private static function readOnlyContext()
    {
        return FileUtil::settingsReadOnlyContext();
    }

    /** Whether the normalised absolute $path is $top or under it. */
    private static function isUnder($path, $top)
    {
        return(($top === '/') || ($path === $top) || (strpos($path, $top . '/') === 0));
    }

    private function expandHomePath(&$path)
    {
        if (strlen($path) && $path[0] == '~') {
            // A remote daemon may have no known home; ~user is not its home.
            if ($this->home === '' || $this->home[0] != '/' || (strlen($path) > 1 && $path[1] != '/')) {
                return(false);
            }
            $path = $this->home . substr($path, 1);
        }
        return(true);
    }

    private function checkDirectoryBoundary(&$dir, $resolve_links, $preserve_top)
    {
        global $topDirectory;
        $logicalTop = rtrim($topDirectory, '/');
        $top = $logicalTop;
        if ($resolve_links) {
            $dir = XMLRPCPathResolver::deepestExistingAncestor($dir);
            $top = XMLRPCPathResolver::deepestExistingAncestor($topDirectory);
            if ($dir === '' || $top === '') {
                return(false);
            }
            $top = rtrim($top, '/');
        }
        $allowed = $dir === $top || strpos($dir, $top . '/') === 0;
        // Pickers must return the configured top spelling for lexical consumers,
        // after enforcing the same physical boundary as other resolved callers.
        // An empty top has no spelling to keep: realpath('') is the working
        // directory, whose prefix the mapping would cut off. Any other top
        // spelling leaves the mapped path nonempty.
        if ($allowed && $resolve_links && $preserve_top && $logicalTop !== '') {
            $dir = $logicalTop . substr($dir, strlen($top));
        }
        return($allowed);
    }
}
