<?php

// How long a worker waits for the suppression lock, in seconds: a save, a
// page load that found work or the plugin's removal holds it exclusively for
// as long as its pass through the downloads takes.
if (!defined('RETRACKERS_RELOAD_LOCK_WAIT')) {
    define('RETRACKERS_RELOAD_LOCK_WAIT', 300);
}
// How long a save waits for reload workers to let go of the lock, in
// seconds. The save then applies the form to every download, and the page
// gives up on a request after webui.reqtimeout, 10 s by default.
if (!defined('RETRACKERS_SAVE_LOCK_WAIT')) {
    define('RETRACKERS_SAVE_LOCK_WAIT', 3);
}

final class RetrackersSuppression
{
    // A lock another holder keeps fails with its name and LOCK_BUSY; BUSY is
    // that failure for the suppression lock, SETTINGS_BUSY for settings POSTs.
    public const BUSY = 'suppression' . self::LOCK_BUSY;
    public const SETTINGS_BUSY = 'settings' . self::LOCK_BUSY;
    private const LOCK_BUSY = '-lock-busy';
    private const AMBIGUOUS = 'suppression-ownership-ambiguous';
    private const INSERT_EXCLUSIONS = 'retrackers.suppression.exclusions';
    private const MARKER_PREFIX = 'retrackers-suppressed-';
    // A download's check mark: the profile's suppressCheck once the insert
    // hook or a pass has applied the setting to it.
    private const CHECK_PREFIX = 'retrackers-checked-';
    private const LITERAL_COMMANDS = ['string.contains', 'string.contains_i', 'string.equals',
        'string.starts_with', 'string.substr'];
    // Downloads whose trackers one request reads, so the reply PHP holds at
    // once does not grow with the session.
    private const TRACKER_READ_BATCH = 64;
    private static $workerLock = null;
    private static $parkedLock = null;

    public static function validPatterns(array $patterns)
    {
        if (count($patterns) > 64) {
            return(false);
        }
        foreach ($patterns as $pattern) {
            // XML 1.0 text on one line: the insert hook carries every pattern,
            // and a hook that is not an XML string does not come back intact
            // from event.download.inserted_new (the native daemon answers
            // base64), so retrackers' lifecycle would refuse to start. A URL
            // has '"' and '\' only percent-encoded (RFC 3986), and each quoting
            // level of the hook doubles their escapes.
            if (!is_string($pattern) || $pattern === '' || strlen($pattern) > 256
                || preg_match('/[\x00-\x08\x0a-\x1f"\\\\]|\xEF\xBF[\xBE\xBF]/', $pattern) === 1
                || preg_match('//u', $pattern) !== 1) {
                return(false);
            }
        }
        return(true);
    }

    public static function marker($user)
    {
        return(self::MARKER_PREFIX . hash('sha256', $user));
    }

    // The patterns that apply to the stored settings: none while the toggle is off.
    public static function activePatterns($settings)
    {
        return(($settings->suppress ?? 0) === 1 ? ($settings->tosuppress ?? null) : []);
    }

    public static function insertAction($marker, array $patterns, $checkKey, $check)
    {
        $match = self::matchCommand($patterns);
        $enabled = self::flagged($match, true);
        $hasMatch = 'branch=' . self::quote($enabled) . ',cat=1';
        $notExcluded = 'not=(method.has_key,' . self::INSERT_EXCLUSIONS . ',(t.url))';
        $eligible = 'and=' . self::quote($enabled) . ',' . self::quote($notExcluded);
        $clear = self::trackerCommand('branch=' . self::quote($match) . ','
            . self::quote('method.set_key=' . self::INSERT_EXCLUSIONS . ',(t.url)'));
        $exclude = self::trackerCommand('branch=' . self::quote(self::flagged($match, false)) . ','
            . self::quote('method.set_key=' . self::INSERT_EXCLUSIONS . ',(t.url),cat=1'));
        $disable = 'branch=' . self::quote($eligible) . ','
            . self::quote('cat=$t.disable=,$t.url=,' . self::quote(' '));
        $apply = 'branch=' . self::quote('cat=' . self::trackerCommand(
            'branch=' . self::quote($eligible) . ',cat=1',
        )) . ',' . self::quote('d.custom.set=' . $marker . ',(cat,(d.custom,' . $marker . '),'
            . self::trackerCommand($disable) . ')');
        // The scratch keys live in this synchronous callback. Clear matching
        // keys on entry too, in case a previous callback was interrupted.
        $suppress = 'branch=' . self::quote('cat=' . self::trackerCommand($hasMatch)) . ',{'
            . self::quote('cat=' . $clear . ',' . $exclude) . ','
            . self::quote($apply) . ',' . self::quote('cat=' . $clear) . '},cat=';
        // Recovery loads supply their projected flags and their source's
        // check mark before inserted_new. An ordinary handoff may have set the
        // marker before this hook runs too. The check mark comes last, after
        // the trackers are changed.
        $recovery = 'string.starts_with=(d.custom,retrackers-recovery),v1:candidate-,v1:rollback-,v2:candidate-,v2:rollback-';
        return('branch=' . self::quote($recovery) . ',cat=,{' . self::quote($suppress) . ','
            . self::quote('d.custom.set=' . $checkKey . ',' . self::quote($check)) . '}');
    }

    public static function projectOwnership($saved, array $source, array $candidate)
    {
        $owned = self::ownership($saved);
        if ($owned === false) {
            return(false);
        }
        $next = '';
        foreach ($candidate as $url => $count) {
            if (($source[$url]['state'] ?? null) === '0'
                && ($owned[$url] ?? 0) === $source[$url]['multiplicity']) {
                $next .= str_repeat($url . ' ', $count);
            }
        }
        return($next);
    }

    public static function errorNotice($failure, $defer = false)
    {
        $ambiguous = $failure === self::AMBIGUOUS;
        $message = $ambiguous ? 'theUILang.retrackersSuppressAmbiguous' : 'theUILang.retrackersSuppressFailed';
        if ($defer) {
            return('thePlugins.get("retrackers").showError(' . JSON::safeEncode($message)
                . ($ambiguous ? '' : ', ' . JSON::safeEncode($failure)) . ');');
        }
        return('noty(' . $message . ($ambiguous ? '' : ' + ' . JSON::safeEncode(' (' . $failure . ')')) . ", 'error');");
    }

    // A page load installs the insert hook and looks for work under the
    // shared lock, beside workers. Only work found takes the lock exclusively,
    // and while a worker runs it waits for the next page load. A page load
    // tries each lock once, and a busy one is no failure. Teardown (stop)
    // applies under the exclusive lock directly.
    public static function refresh($stop = false, &$failure = null)
    {
        if ($stop) {
            return(self::applyLocked(true, $failure));
        }
        $work = false;
        $looked = self::withLock(function () use (&$work, &$failure) {
            $settings = rRetrackers::load(false);
            return(!$settings->hasSuppressionSettings() || self::look($settings, $work, $failure));
        }, true, $failure, 'suppression', 0);
        if ($failure === self::BUSY) {
            // An exclusive holder installs and reconciles a policy itself.
            $failure = null;
            return(true);
        }
        if (!$work) {
            return($looked);
        }
        $lookFailure = $failure;
        $applied = self::applyLocked(false, $failure);
        if ($failure === self::BUSY) {
            // A worker runs: the next page load applies the work found.
            $failure = $lookFailure;
            return($looked);
        }
        return($applied);
    }

    // One lock file per name in the settings directory: 'suppression' orders
    // policy changes against workers (shared), 'settings' orders settings POSTs
    // through their lifecycle refresh, 'parked' marks parked workers. A busy
    // lock is tried for about a second (rCache::flock()), or for $wait
    // seconds: 0 tries it once.
    public static function withLock(callable $callback, $shared = false, &$failure = null, $name = 'suppression', $wait = null)
    {
        $failure = null;
        $lock = self::acquire($name, $shared ? LOCK_SH : LOCK_EX, $failure, $wait);
        if ($lock === false) {
            return(false);
        }
        if ($shared) {
            self::$workerLock = $lock;
        }
        try {
            return($callback());
        } finally {
            if ($shared && self::$workerLock === $lock) {
                self::releaseWorkerLock();
            } elseif (is_resource($lock)) {
                fclose($lock);
            }
        }
    }

    // Every worker reads its settings and runs under the shared lock, so no
    // policy change or its reconcile interleaves with a worker's projection.
    // A worker that cannot take the lock in RETRACKERS_RELOAD_LOCK_WAIT
    // seconds is cancelled before start; a parked one gives the lock up
    // (parkWorker()).
    public static function runWorker(callable $run, callable $cancel)
    {
        $failure = null;
        $result = self::withLock(function () use ($run) {
            return($run(rRetrackers::load(false)));
        }, true, $failure, 'suppression', RETRACKERS_RELOAD_LOCK_WAIT);
        if ($failure !== null) {
            $cancel($failure);
        }
        return($result);
    }

    // A save that changes the policy waits RETRACKERS_SAVE_LOCK_WAIT seconds
    // for workers to let go of the lock. Without the lock $callback does not
    // run, and $failure says why.
    public static function whileSaving(callable $callback, &$failure = null)
    {
        return(self::withLock($callback, false, $failure, 'suppression', RETRACKERS_SAVE_LOCK_WAIT));
    }

    public static function releaseWorkerLock()
    {
        if (is_resource(self::$workerLock)) {
            fclose(self::$workerLock);
        }
        self::$workerLock = null;
    }

    // A worker parked on an unknown outcome lets policy changes run, but the
    // download it may have loaded can appear only after the daemon restarts.
    // While it holds the parked lock, Off stays pending and keeps reconciling.
    // Without that lock the worker keeps its shared one.
    public static function parkWorker()
    {
        if (!is_resource(self::$workerLock)) {
            return;
        }
        $parked = self::acquire('parked', LOCK_SH, $failure);
        if ($parked !== false) {
            self::$parkedLock = $parked;
            self::releaseWorkerLock();
        }
    }

    // Applies the setting: switched on, to the downloads not checked under the
    // profile's suppressCheck yet or, with $all (a save), to every download;
    // switched off, to the downloads with a marker.
    public static function apply(rRetrackers $settings, $stop = false, &$failure = null, $all = false)
    {
        $user = User::getUser();
        $marker = self::marker($user);
        $check = (string) $settings->suppressCheck;
        $patterns = $stop ? [] : $settings->suppressionPatterns();
        if (!self::install($user, $patterns, $check, $failure, $literal)) {
            return(false);
        }
        $changed = self::changedDownloads($marker, $patterns, $literal, $all ? null : self::checked($user, $check));
        $ambiguous = [];
        $reconciled = $changed !== false && self::reconcileDownloads($marker, self::checkKey($user), $check, $changed, $patterns, $ambiguous);
        self::reportAmbiguous($ambiguous, $failure);
        if (!$reconciled) {
            $failure = 'suppression-reconcile-incomplete';
            FileUtil::toLog('retrackers: suppression-reconcile-incomplete; suppression refresh incomplete; next refresh will retry');
            return(false);
        }
        // Off is done once no parked worker can still load a download with
        // the marker (parkWorker()); until then each refresh reconciles again.
        // apply() runs under the exclusive suppression lock and a worker parks
        // only under the shared one, keeping the parked lock until it ends: a
        // busy parked lock is a parked worker, so it is tried once.
        if ($settings->suppressionPatterns() === [] && self::withLock(function () {
            return(true);
        }, false, $parkedFailure, 'parked', 0) && !$settings->clearSuppressionPending()) {
            $failure = 'settings-store-failed';
            FileUtil::toLog('retrackers: settings-store-failed; retrackers.dat could not clear pending suppression state; Off will retry');
            return(false);
        }
        return($failure === null);
    }

    public static function matches($url, array $patterns)
    {
        if (!self::validUrl($url)) {
            return(false);
        }
        foreach ($patterns as $pattern) {
            if (stripos($url, $pattern) !== false) {
                return(true);
            }
        }
        return(false);
    }

    private static function applyLocked($stop, &$failure)
    {
        return(self::withLock(function () use ($stop, &$failure) {
            $settings = rRetrackers::load(false);
            return(!$settings->hasSuppressionSettings() || self::apply($settings, $stop, $failure));
        }, false, $failure, 'suppression', $stop ? null : 0));
    }

    // An unchecked download may be left alone because its copies are mixed.
    // Inspect it under the shared lock before paying for an exclusive pass.
    private static function look(rRetrackers $settings, &$work, &$failure)
    {
        $user = User::getUser();
        $check = (string) $settings->suppressCheck;
        $patterns = $settings->suppressionPatterns();
        if (!self::install($user, $patterns, $check, $failure, $literal)) {
            return(false);
        }
        if ($patterns === []) {
            $work = true;
        } else {
            $marker = self::marker($user);
            $changed = self::changedDownloads($marker, $patterns, $literal, self::checked($user, $check));
            $ambiguous = [];
            $work = $changed === false
                || !self::reconcileDownloads($marker, self::checkKey($user), $check, $changed, $patterns, $ambiguous, true);
            if (!$work) {
                self::reportAmbiguous($ambiguous, $failure);
            }
        }
        return($failure === null);
    }

    // Installs the insert hook of these patterns, which checks each new
    // download under $check. $literal is whether the daemon has the string
    // commands the hook and the download filter use.
    private static function install($user, $patterns, $check, &$failure, &$literal = null)
    {
        $failure = null;
        $literal = false;
        if (!is_array($patterns) || !self::validPatterns($patterns)) {
            $failure = 'tosuppress: invalid-patterns';
            FileUtil::toLog('retrackers: tosuppress: invalid-patterns; retrackers.dat key tosuppress is invalid; suppression will not apply until settings are repaired');
            return(false);
        }
        $hook = ['retrackers_suppress' . $user];
        if ($patterns !== []) {
            $capability = rpcMethodCapability(self::LITERAL_COMMANDS);
            $literal = $capability === 'available';
            if ($literal && self::ensureExclusions()) {
                $hook[] = self::insertAction(self::marker($user), $patterns, self::checkKey($user), $check);
            } else {
                $failure = 'suppression-insert-' . ($literal ? 'setup-failed' : $capability);
                FileUtil::toLog('retrackers: ' . $failure . '; automatic suppression on new downloads unavailable');
            }
        }
        $install = new rXMLRPCRequest(rTorrentSettings::get()->getOnInsertCommand($hook));
        if (!$install->success()) {
            $failure = 'suppression-hook-install-failed';
            FileUtil::toLog('retrackers: suppression-hook-install-failed; suppression insert hook could not be installed');
            return(false);
        }
        return(true);
    }

    // The downloads apply() takes, each with its marker and whether its
    // trackers are read: Off reads those with a marker. On reads, given the
    // string commands, those the daemon does not prove unchanged and only
    // checks the rest, else reads every download; with $checked, it leaves
    // out the downloads that condition holds for.
    private static function changedDownloads($marker, array $patterns, $literal, $checked)
    {
        $readMarker = getCmd('d.get_custom=') . self::quote($marker);
        if ($patterns === []) {
            $changes = 'branch=' . self::quote($readMarker) . ',cat=1,cat=';
        } else {
            $changes = $literal ? 'branch=' . self::quote(self::unchanged($readMarker, $patterns)) . ',cat=0,cat=1' : 'cat=1';
            if ($checked !== null) {
                $changes = 'branch=' . self::quote($checked) . ',cat=,' . self::quote($changes);
            }
        }
        $request = new rXMLRPCRequest(new rXMLRPCCommand('d.multicall', [
            'main', getCmd('d.get_hash='), $readMarker, $changes,
        ]));
        $rows = $request->success() ? $request->stringTable(3) : null;
        if ($rows === null) {
            return(false);
        }
        $changed = [];
        foreach ($rows as [$hash, $saved, $change]) {
            if (preg_match('/^[0-9A-F]{40}$/iD', $hash) !== 1) {
                return(false);
            }
            if ($change !== '') {
                $changed[$hash] = [$saved, $change !== '0'];
            }
        }
        return($changed);
    }

    // An inspection returns false as soon as a write or a failed read needs
    // an exclusive pass. It uses the same tracker grouping as the writer.
    private static function reconcileDownloads($marker, $checkKey, $check, array $changed, array $patterns, array &$ambiguous, $inspect = false)
    {
        $ok = true;
        $checked = $reads = [];
        foreach ($changed as $hash => [$saved, $read]) {
            if ($read) {
                $reads[$hash] = $saved;
            } elseif ($inspect) {
                return(false);
            } else {
                $checked[] = $hash;
            }
        }
        foreach (array_chunk($reads, self::TRACKER_READ_BATCH, true) as $batch) {
            $read = new rXMLRPCRequest();
            // A failure is logged in a line of its own, not with the answer,
            // which holds tracker URLs. The calls that got an answer are
            // reconciled when another call of the batch fails.
            $read->important = false;
            $read->retainFaultedMulticallCommandProofs = true;
            foreach (array_keys($batch) as $hash) {
                $read->addCommand(new rXMLRPCCommand('t.multicall', [$hash, '', 't.is_enabled=', 't.url=']));
            }
            $read->run();
            $states = $read->responseCommandValues;
            $failed = null;
            foreach ($batch as $hash => $saved) {
                $state = array_shift($states);
                if ($state === null && $read->fault) {
                    // A download removed since the list was read is left out.
                    $failed = $failed ?? (self::gone($read, $hash) ? null : $hash);
                    continue;
                }
                $mixed = false;
                $reconciled = self::reconcile($hash, $marker, $checkKey, $saved, $state, $patterns, $mixed, $inspect);
                if ($mixed) {
                    $ambiguous[] = $hash;
                }
                if (!$reconciled) {
                    if ($inspect) {
                        return(false);
                    }
                    $ok = false;
                } elseif (!$mixed) {
                    $checked[] = $hash;
                }
            }
            if ($failed !== null) {
                if ($inspect) {
                    return(false);
                }
                FileUtil::toLog('retrackers: suppression-read-failed: ' . $failed);
                $ok = false;
            }
        }
        if (!$inspect && $patterns !== []) {
            self::markChecked($checked, $checkKey, $check);
        }
        return($ok);
    }

    // A mark that is not written only has its download read again by the
    // next page load, so it is no failure and is not logged.
    private static function markChecked(array $hashes, $checkKey, $check)
    {
        $request = new rXMLRPCRequest();
        $request->important = false;
        foreach ($hashes as $hash) {
            $request->addCommand(new rXMLRPCCommand('d.custom.set', [$hash, $checkKey, $check]));
        }
        $request->run();
    }

    // Whether $request failed with rTorrent's answer for a download it no
    // longer has: only a fault the daemon sent is asked about.
    private static function gone(rXMLRPCRequest $request, $hash)
    {
        require_once(__DIR__ . '/../../php/utility/hashfault.php');
        return($request->rawFaultString !== null && HashFault::presence($hash) === HashFault::ABSENT);
    }

    private static function checkKey($user)
    {
        return(self::CHECK_PREFIX . hash('sha256', $user));
    }

    // The condition, for the download in context, that the insert hook or a
    // pass has applied the setting to it under $check.
    private static function checked($user, $check)
    {
        return(RtorrentCommandArguments::equals('d.custom=' . self::checkKey($user), $check));
    }

    // The patterns as string.contains_i arguments.
    private static function needles(array $patterns)
    {
        $needles = [];
        foreach ($patterns as $pattern) {
            // The command parser evaluates dollar-prefixed arguments, even quoted ones.
            $needles[] = $pattern[0] === '$' ? '(string.substr,' . self::quote(' ' . $pattern) . ',1)' : self::quote($pattern);
        }
        return(implode(',', $needles));
    }

    // matches() in the daemon's command language, for the tracker in context.
    private static function matchCommand(array $patterns)
    {
        $schemes = implode(',', array_map([self::class, 'quote'], array_keys(RetrackersTrackerURL::SCHEMES)));
        return('and=(string.starts_with,(t.url),' . $schemes . '),'
            . self::quote('not=(string.equals,(t.url),' . $schemes . ')') . ','
            . self::quote('not=(string.contains,(t.url),' . self::quote(' ') . ')') . ','
            . self::quote('string.contains_i=(t.url),' . self::needles($patterns)));
    }

    // The tracker in context matches and is enabled, or disabled.
    private static function flagged($match, $enabled)
    {
        return('and=' . ($enabled ? '$t.is_enabled=' : self::quote('not=$t.is_enabled=')) . ',' . self::quote($match));
    }

    // The setting leaves the download in context as it is when none of its
    // enabled trackers matches and its marker lists exactly its disabled
    // matching trackers, in their order: reconcile() would switch no tracker
    // and own no other URL. Each tracker first meets the one cheap test that
    // rules most out, contains_i or its flag, and the whole match only then.
    private static function unchanged($readMarker, array $patterns)
    {
        $match = self::matchCommand($patterns);
        $enabled = 'cat=' . self::trackerCommand('branch=(string.contains_i,(t.url),' . self::needles($patterns) . '),'
            . self::quote('branch=' . self::quote(self::flagged($match, true)) . ',cat=1'));
        $disabled = 'cat=' . self::trackerCommand('branch=$t.is_enabled=,cat=,' . self::quote('branch='
            . self::quote($match) . ',' . self::quote('cat=$t.url=,' . self::quote(' '))));
        return('and=' . self::quote(RtorrentCommandArguments::equals($enabled, '')) . ','
            . self::quote('equal=' . self::quote($readMarker) . ',' . self::quote($disabled)));
    }

    private static function acquire($name, $mode, &$failure, $wait = null)
    {
        $path = FileUtil::getSettingsPath() . '/retrackers-' . $name . '.lock';
        $lock = self::openLock($path, $reason);
        if ($lock === false) {
            $failure = $name . '-lock-open-failed';
            self::logLockFailure($failure, $path, $reason);
            return(false);
        }
        $locked = $wait === null ? rCache::flock($lock, $mode, $wouldBlock)
            : self::waitForLock($lock, $mode, $wait, $wouldBlock);
        if (!$locked) {
            fclose($lock);
            $failure = $name . ($wouldBlock ? self::LOCK_BUSY : '-lock-acquire-failed');
            if (!$wouldBlock) {
                // flock() names no operating system error.
                self::logLockFailure($failure, $path, 'flock refused without contention');
            }
            return(false);
        }
        return($lock);
    }

    // flock() has no timeout, so the lock is tried without blocking until the
    // deadline.
    private static function waitForLock($lock, $operation, $seconds, &$wouldBlock)
    {
        $deadline = microtime(true) + $seconds;
        while (!flock($lock, $operation | LOCK_NB, $wouldBlock)) {
            if (microtime(true) >= $deadline) {
                return(false);
            }
            usleep(100000);
        }
        return(true);
    }

    private static function openLock($path, &$reason)
    {
        global $profileMask;
        error_clear_last();
        // Opening a known file without O_CREAT also works for a different
        // writer in a sticky, shared settings directory.
        $lock = @fopen($path, 'r+');
        if ($lock === false) {
            $mask = umask(0666 & ~($profileMask ?? 0777));
            try {
                $lock = @fopen($path, 'x+');
            } finally {
                umask($mask);
            }
            $lock = $lock !== false ? $lock : @fopen($path, 'r+');
        }
        // PHP streams report the operating system's error only as text.
        $reason = $lock === false ? (error_get_last()['message'] ?? 'unknown') : null;
        return($lock);
    }

    private static function logLockFailure($failure, $path, $reason)
    {
        $flags = JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES;
        FileUtil::toLog('retrackers: ' . $failure . '; lock=' . json_encode($path, $flags)
            . '; error=' . json_encode($reason, $flags) . '; retrackers settings or worker admission may require repair');
    }

    private static function ensureExclusions()
    {
        $check = new rXMLRPCRequest(new rXMLRPCCommand('method.list_keys', ['', self::INSERT_EXCLUSIONS]));
        $check->important = false;
        if ($check->success()) {
            return(true);
        }
        $create = new rXMLRPCRequest(new rXMLRPCCommand('method.insert', ['', self::INSERT_EXCLUSIONS, 'multi|private']));
        return($create->success());
    }

    private static function trackerCommand($row)
    {
        return('(t.multicall,,' . self::quote($row) . ')');
    }

    private static function quote($value)
    {
        return(rTorrent::quoteCommandArg($value));
    }

    // A URL that suppression may own: a space would split it in the ownership list.
    private static function validUrl($url)
    {
        return(RetrackersTrackerURL::type($url) !== false && strpos($url, ' ') === false
            && !array_key_exists($url, RetrackersTrackerURL::SCHEMES));
    }

    private static function ownership($data)
    {
        if ($data === '') {
            return([]);
        }
        if (!is_string($data) || substr($data, -1) !== ' ') {
            return(false);
        }
        $urls = explode(' ', substr($data, 0, -1));
        foreach ($urls as $url) {
            if (!self::validUrl($url)) {
                return(false);
            }
        }
        return(array_count_values($urls));
    }

    // Logs mixed copies and lets ambiguity take precedence over a soft hook
    // failure (suppression-insert-*).
    private static function reportAmbiguous(array $hashes, &$failure)
    {
        if ($hashes === []) {
            return;
        }
        foreach ($hashes as $hash) {
            FileUtil::toLog('retrackers: ' . self::AMBIGUOUS . ': ' . $hash . '; a matching tracker URL has enabled'
                . ' and disabled copies, which suppression leaves as they are, so the enabled ones keep announcing;'
                . ' the next refresh reads this download again until its copies are all disabled or all enabled.'
                . ' If all are enabled, suppression disables them and takes ownership.'
                . ' To allow this tracker to announce, change the suppression patterns or turn suppression off.'
                . ' Removing the duplicate only clears this report, and suppression keeps the remaining copy off.');
        }
        $failure = self::AMBIGUOUS;
    }

    private static function reconcile($hash, $marker, $checkKey, $saved, $state, array $patterns, &$ambiguous, $inspect)
    {
        $owned = self::ownership($saved);
        if ($owned === false) {
            if (!$inspect) {
                FileUtil::toLog('retrackers: suppression-state-unreadable: ' . $hash . '; d.custom ' . $marker
                    . ' is not a list of tracker URLs; suppression changes nothing on this download until that key is cleared');
            }
            return(false);
        }
        if (!is_array($state)) {
            return(false);
        }
        $states = [];
        foreach ($state as $row) {
            if (!is_array($row) || array_keys($row) !== [0, 1] || !in_array($row[0], ['0', '1'], true)
                || !is_string($row[1])) {
                return(false);
            }
            [$flag, $url] = $row;
            $states[$url][] = $flag;
        }
        $next = '';
        $body = [];
        $checkUrls = $owned;
        foreach ($states as $url => $flags) {
            $enabled = count(array_keys($flags, '1', true));
            $wantDisabled = self::matches($url, $patterns);
            if ($wantDisabled && $enabled > 0 && $enabled < count($flags)) {
                // Ownership counts the copies of a URL and cannot name one of
                // them: copies that announce beside disabled ones, whoever
                // switched or added them, keep their flags and leave the
                // marker, and the download is reported.
                $ambiguous = true;
            } elseif ($enabled < count($flags) && ($owned[$url] ?? 0) === count($flags)) {
                if ($wantDisabled) {
                    $next .= str_repeat($url . ' ', count($flags));
                } else {
                    $body[] = self::trackerCommand(RetrackersTrackerURL::switchAction($url, true));
                }
            } elseif ($enabled === count($flags) && $wantDisabled) {
                $next .= str_repeat($url . ' ', count($flags));
                $body[] = self::trackerCommand(RetrackersTrackerURL::switchAction($url, false));
                $checkUrls[$url] = true;
            }
        }
        if ($body === [] && $saved === $next) {
            // A resolved download still needs a check mark.
            return(!$inspect || $ambiguous);
        }
        if ($inspect) {
            return(false);
        }
        $body[] = '(d.custom.set,' . $marker . ',' . self::quote($next) . ')';
        // A change also drops the check mark. Switched on, apply() checks the
        // download again once this gets through; switched off, as when the
        // plugin is removed, the next page load with the setting on reads it.
        $body[] = '(d.custom.set,' . $checkKey . ',' . self::quote('') . ')';
        // Recheck ownership and each affected URL's flags and multiplicity
        // together, so the switches above see what was read.
        $checks = [RtorrentCommandArguments::equals('d.custom=' . $marker, $saved)];
        foreach ($checkUrls as $url => $unused) {
            $flags = 'cat=' . self::trackerCommand('branch='
                . self::quote(RtorrentCommandArguments::equals('t.url=', $url)) . ',t.is_enabled=,cat=');
            $checks[] = RtorrentCommandArguments::equals($flags, implode('', $states[$url] ?? []));
        }
        $guard = 'and=' . implode(',', array_map([self::class, 'quote'], $checks));
        $request = new rXMLRPCRequest(new rXMLRPCCommand('branch', [
            $hash, $guard, 'cat=' . implode(',', $body), 'cat=changed',
        ]));
        // A failure is logged in a line of its own, not with the request,
        // which holds tracker URLs.
        $request->important = false;
        $applied = $request->success();
        if (!$applied) {
            // A download removed since its trackers were read is left out.
            $applied = self::gone($request, $hash);
            if (!$applied) {
                FileUtil::toLog('retrackers: suppression-change-failed: ' . $hash);
            }
        } elseif ($request->val !== ['']) {
            FileUtil::toLog('retrackers: suppression-state-changed: ' . $hash . '; the next refresh retries this download');
            $applied = false;
        }
        return($applied);
    }
}
