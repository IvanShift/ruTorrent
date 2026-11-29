<?php

require_once(__DIR__ . '/cache.php');
require_once(__DIR__ . '/xmlrpc.php');

/** The last confirmed WebUI rate limits for a configured daemon. */
final class RateLimits
{
    public const WRITE_NOT_SENT = 'not-sent';
    public const WRITE_NOT_SAVED = 'not-saved';
    private const CACHE_KEY = 'rate-limits.dat';
    private const DAEMON_MARKER = 'rutorrent.rates.restored';
    private const BOOT_TOKEN = 'rutorrent.rates.boot';
    private const SETTERS = ['download_rate' => 'set_download_rate', 'upload_rate' => 'set_upload_rate'];
    private const INTEGER_TYPES = ['i4', 'i8', 'int'];

    public static function isRate($name)
    {
        return(isset(self::SETTERS[$name]));
    }

    /** @return array{bool, ?string} Daemon acceptance and the write status on a local failure. */
    public static function write($request, $rates)
    {
        if (!$rates) {
            return([$request->success(true), null]);
        }
        return(self::withLock(function () use ($request, $rates) {
            $needsReadback = false;
            foreach ($rates as [, $value]) {
                if (self::needsReadback($value)) {
                    $needsReadback = true;
                    break;
                }
            }
            [$boot, $claim] = self::writeBootToken($needsReadback);
            $request->retainFaultedMulticallCommandProofs = true;
            $success = $request->success(true);
            $allConfirmed = true;
            $values = [];
            foreach ($rates as $index => [$name, $value]) {
                if (in_array($request->responseCommandTypes[$index] ?? null, self::INTEGER_TYPES, true)
                    && ($request->responseCommandValues[$index] ?? null) === '0') {
                    $values[$name] = $value;
                } else {
                    $allConfirmed = false;
                }
            }
            $failure = $values && !self::saveConfirmed($values, $boot, $claim) ? self::WRITE_NOT_SAVED : null;
            if (!$success) {
                FileUtil::toLog('rate-limits: write-rpc-refused');
            } elseif (!$allConfirmed) {
                FileUtil::toLog('rate-limits: write-member-unconfirmed');
                $request->fault = true;
                $request->faultString = 'Could not confirm that rTorrent applied the rate limit.';
            }
            return([$success && $allConfirmed, $failure]);
        }) ?? [false, self::WRITE_NOT_SENT]);
    }

    public static function restore($daemonAvailable, $schedulerActive)
    {
        $profile = User::getUser();
        if (!$daemonAvailable) {
            try {
                if ($schedulerActive || array_intersect_key(self::load(self::sharedCache(false)), self::SETTERS)
                    || array_intersect_key(self::load(new rCache('', false)), self::SETTERS)) {
                    FileUtil::toLog('rate-limits: startup-daemon-unavailable');
                }
            } catch (Throwable $error) {
                FileUtil::toLog('rate-limits: startup-cache-unavailable');
            }
            return;
        }
        self::withLock(function () use ($schedulerActive, $profile) {
            $shared = $schedulerActive ? [] : self::savedRates(self::sharedCache(false));
            $legacy = $schedulerActive ? [] : self::savedRates(new rCache('', false));
            $rates = array_replace($legacy, $shared);
            if (!$schedulerActive && !$rates) {
                return;
            }
            $marker = self::bootMarker();
            if ($marker === null) {
                FileUtil::toLog('rate-limits: startup-marker-unknown');
                return;
            }
            if ($marker) {
                $rates = $shared;
            } else {
                $reason = self::claimBoot($rates) ?? ($schedulerActive ? 'scheduler-active' : 'restored');
                FileUtil::toLog('rate-limits: startup-' . $reason);
                if ($reason === 'claimed-elsewhere') {
                    $rates = $shared;
                }
            }
            if (array_diff_assoc($legacy, $rates)) {
                FileUtil::toLog('rate-limits: startup-profile-skipped profile=' . ($profile === '' ? '(default)' : $profile));
            }
        });
    }

    private static function rateText($value)
    {
        if (!is_string($value) || !preg_match('/\A[0-9]+\z/', $value)) {
            return(null);
        }
        return(rXMLRPCParam::integerText('i8', $value));
    }

    private static function needsReadback($value)
    {
        return($value === null || self::rateText($value) !== $value);
    }

    private static function saveConfirmed($values, $boot, $claim)
    {
        try {
            // Only the daemon can resolve units, prefixes and other native rate syntax.
            $native = [];
            $getters = new rXMLRPCRequest();
            $getters->important = false;
            $getters->retainFaultedMulticallCommandProofs = true;
            foreach ($values as $name => $value) {
                if (self::needsReadback($value)) {
                    $native[] = $name;
                    unset($values[$name]);
                    $getters->addCommand(new rXMLRPCCommand('get_' . $name));
                }
            }
            $sameBoot = false;
            if ($native && $boot !== null) {
                // Read the rates and the boot witness in the same daemon request.
                $getters->addCommand(new rXMLRPCCommand(self::BOOT_TOKEN));
                $getters->run();
                $index = count($native);
                $sameBoot = ($getters->responseCommandTypes[$index] ?? null) === 'string'
                    && ($getters->responseCommandValues[$index] ?? null) === $boot;
            }
            if ($claim) {
                $reason = self::claimBoot([], $boot);
                if ($reason !== null && $reason !== 'claimed-elsewhere') {
                    FileUtil::toLog('rate-limits: write-marker-' . $reason);
                }
            }
            $saved = true;
            foreach ($native as $index => $name) {
                $type = $getters->responseCommandTypes[$index] ?? null;
                $value = $getters->responseCommandValues[$index] ?? null;
                $rate = in_array($type, self::INTEGER_TYPES, true) ? self::rateText($value) : null;
                if (!$sameBoot || $rate === null) {
                    FileUtil::toLog('rate-limits: write-readback-unconfirmed key=' . $name);
                    $saved = false;
                } else {
                    $values[$name] = $rate;
                }
            }
            if ($values) {
                $cache = self::sharedCache(true);
                if (!$cache->set(array_replace(self::load($cache), $values))) {
                    FileUtil::toLog('rate-limits: write-cache-refused');
                    return(false);
                }
            }
            return($saved);
        } catch (Throwable $error) {
            FileUtil::toLog('rate-limits: write-persistence-error');
            return(false);
        }
    }

    private static function bootMarker()
    {
        $probe = self::probe(self::DAEMON_MARKER);
        if (!$probe->fault && in_array($probe->responseTypes[0] ?? null, self::INTEGER_TYPES, true)
            && $probe->val === ['1']) {
            return(true);
        }
        if (self::missingMethod($probe, self::DAEMON_MARKER)) {
            return(false);
        }
        return(null);
    }

    /** @return array{?string, bool} Boot token and whether this write should claim the marker. */
    private static function writeBootToken($needsReadback)
    {
        try {
            $marker = self::bootMarker();
            if ($marker === true && !$needsReadback) {
                return([null, false]);
            }
            if ($marker !== null) {
                $probe = self::probe(self::BOOT_TOKEN);
                if (self::missingMethod($probe, self::BOOT_TOKEN)) {
                    $token = 'boot-' . bin2hex(random_bytes(16));
                    $init = new rXMLRPCRequest(new rXMLRPCCommand('system.method.insert', [self::BOOT_TOKEN, 'string|const', $token]));
                    $init->important = false;
                    if ($init->success()) {
                        return([$token, !$marker]);
                    }
                    if ($init->rawFaultString === 'Invalid key.') {
                        $probe = self::probe(self::BOOT_TOKEN);
                    }
                }
                $value = $probe->val[0] ?? null;
                if (!$probe->fault && $probe->responseTypes === ['string'] && is_string($value)
                    && preg_match('/\Aboot-[0-9a-f]{32}\z/', $value) === 1) {
                    return([$value, !$marker]);
                }
            }
        } catch (Throwable $error) {
            // The setter and cache stay available if the boot witness fails.
        }
        FileUtil::toLog('rate-limits: write-marker-unknown');
        return([null, false]);
    }

    private static function probe($name)
    {
        $request = new rXMLRPCRequest(new rXMLRPCCommand($name));
        $request->important = false;
        $request->run();
        return($request);
    }

    private static function missingMethod($request, $method)
    {
        return($request->rawFaultString !== null
            && strcasecmp($request->rawFaultString, "method '" . $method . "' not defined") === 0);
    }

    private static function claimBoot($rates, $boot = null)
    {
        // A setter fault after insertion consumes this boot's attempt. The
        // single daemon callback prevents concurrent claims across profiles.
        $body = [RtorrentCommandArguments::quote('$' . getCmd('system.method.insert=')
            . self::DAEMON_MARKER . ',value|const,1')];
        foreach ($rates as $setter => $rate) {
            $body[] = RtorrentCommandArguments::quote('$' . getCmd($setter . '=') . $rate);
        }
        $body[] = 'restored';
        $commands = ['', 1, getCmd('cat=') . implode(',', $body)];
        if ($boot !== null) {
            // Check identity inside the callback that publishes the marker.
            // A restart before or after the setter leaves the new boot eligible
            // even if its setter acknowledged the write.
            $commands[1] = 'equal=' . RtorrentCommandArguments::quote(self::BOOT_TOKEN . '=')
                . ',' . RtorrentCommandArguments::quote('cat=' . $boot);
            $commands[] = getCmd('cat=') . 'boot-changed';
        }
        $apply = new rXMLRPCRequest(new rXMLRPCCommand('branch', $commands));
        $apply->important = false;
        if ($apply->success() && $apply->val === ['restored']) {
            return(null);
        }
        if ($apply->rawFaultString === 'Invalid key.' && self::bootMarker() === true) {
            return('claimed-elsewhere');
        }
        if ($boot !== null && ($apply->val === ['boot-changed']
            || $apply->rawFaultString === 'Command "' . self::BOOT_TOKEN . '" does not exist.')) {
            return('boot-changed');
        }
        return('rpc-refused');
    }

    private static function sharedCache($create)
    {
        global $scgi_host, $scgi_port, $profileMask;
        $address = rSCGITransport::address($scgi_host, $scgi_port);
        $dir = '/rate-limits/' . hash('sha256', $address);
        if ($create) {
            // The shared writers must be able to replace each other's cache files.
            FileUtil::makeDirectory(FileUtil::getSettingsPathEx('') . $dir, $profileMask & 0777, true);
        }
        return(new rCache($dir, false, ''));
    }

    private static function load($cache)
    {
        $saved = ['__hash__' => self::CACHE_KEY];
        $cache->get($saved);
        return(['__hash__' => self::CACHE_KEY] + $saved);
    }

    private static function withLock($operation)
    {
        global $profileMask;
        $handle = null;
        try {
            $settings = FileUtil::getSettingsPathEx('');
            if (!is_dir($settings)) {
                FileUtil::makeDirectory($settings, $profileMask | 01000, true);
            }
            $path = $settings . '/rate-limits-operation.lock';
            // Daemon rates are shared between profiles. CLI and web workers
            // may use different UIDs, so keep the common settings mask.
            $previousMask = umask(0666 & ~($profileMask & 0666));
            try {
                // Linux may refuse O_CREAT on another worker's lock in a
                // sticky settings directory, even when the file is writable.
                $handle = @fopen($path, 'r+') ?: @fopen($path, 'c') ?: @fopen($path, 'r+');
            } finally {
                umask($previousMask);
            }
            if (is_resource($handle) && rCache::flock($handle)) {
                return($operation());
            }
        } catch (Throwable $error) {
            FileUtil::toLog('rate-limits: operation-error');
            return(null);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
        FileUtil::toLog('rate-limits: lock-unavailable');
        return(null);
    }

    private static function savedRates($cache)
    {
        $saved = self::load($cache);
        $rates = [];
        $repair = false;
        foreach (self::SETTERS as $name => $setter) {
            if (array_key_exists($name, $saved)) {
                $rate = self::rateText($saved[$name]);
                if ($rate === null) {
                    FileUtil::toLog('rate-limits: invalid-saved-rate document=' . self::CACHE_KEY
                        . ' key=' . $name . ' effect=direction-skipped');
                    unset($saved[$name]);
                    $repair = true;
                    continue;
                }
                $rates[$setter] = $rate;
            }
        }
        if ($repair) {
            try {
                $repaired = $cache->set($saved);
            } catch (Throwable $error) {
                $repaired = false;
            }
            if (!$repaired) {
                FileUtil::toLog('rate-limits: startup-cache-repair-refused document=' . self::CACHE_KEY);
            }
        }
        return($rates);
    }
}
