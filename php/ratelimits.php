<?php

require_once(__DIR__ . '/cache.php');
require_once(__DIR__ . '/xmlrpc.php');

/** The per-profile preferences last set by the WebUI. */
final class RateLimits
{
    private const CACHE_KEY = 'rate-limits.dat';
    private const DAEMON_MARKER = 'rutorrent.rates.restored';
    private const SETTERS = ['download_rate' => 'set_download_rate', 'upload_rate' => 'set_upload_rate'];

    public static function isRate($name)
    {
        return(isset(self::SETTERS[$name]));
    }

    public static function rateText($value)
    {
        if (!is_string($value) || !preg_match('/\A[0-9]+\z/', $value)) {
            return(null);
        }
        return(rXMLRPCParam::integerText('i8', $value));
    }

    public static function write($request, $rates)
    {
        if (!$rates) {
            return($request->success(true));
        }
        return(self::withLock(function () use ($request, $rates) {
            $request->retainFaultedMulticallCommandProofs = true;
            $success = $request->success(true);
            $confirmed = [];
            $allConfirmed = true;
            foreach ($rates as $index => [$name, $value]) {
                if (in_array($request->responseCommandTypes[$index] ?? null, ['i4', 'i8', 'int'], true)
                    && ($request->responseCommandValues[$index] ?? null) === '0') {
                    $confirmed[$name] = $value;
                } else {
                    $allConfirmed = false;
                }
            }
            if ($confirmed && !(new rCache())->set(array_replace(self::load(), $confirmed))) {
                FileUtil::toLog('rate-limits: write-cache-refused');
                return(null);
            }
            if (!$success) {
                FileUtil::toLog('rate-limits: write-rpc-refused');
                return(false);
            }
            if (!$allConfirmed) {
                FileUtil::toLog('rate-limits: write-member-unconfirmed');
                $request->fault = true;
                $request->faultString = 'Could not confirm that rTorrent applied the rate limit.';
                return(false);
            }
            return(true);
        }));
    }

    public static function restore($daemonAvailable, $schedulerActive)
    {
        if (!$daemonAvailable) {
            if ($schedulerActive || self::savedRates()) {
                FileUtil::toLog('rate-limits: startup-daemon-unavailable');
            }
            return;
        }
        self::withLock(function () use ($schedulerActive) {
            $rates = self::savedRates();
            $marker = self::DAEMON_MARKER;
            $probe = new rXMLRPCRequest(new rXMLRPCCommand($marker));
            $probe->important = false;
            if ($probe->success() && $probe->val === ['1']) {
                return;
            }
            if ($probe->rawFaultString === null
                || strcasecmp($probe->rawFaultString, "method '" . $marker . "' not defined") !== 0) {
                if ($schedulerActive || $rates) {
                    FileUtil::toLog('rate-limits: startup-marker-unknown');
                }
                return;
            }

            // Claim and apply on one daemon callback, including when a daemon
            // restart lands after the probe. A setter fault consumes this boot's
            // attempt, so a partially executed body is never replayed.
            $body = [RtorrentCommandArguments::quote('$' . getCmd('system.method.insert=')
                . $marker . ',value|const,1')];
            if (!$schedulerActive) {
                foreach ($rates as $setter => $rate) {
                    $body[] = RtorrentCommandArguments::quote('$' . getCmd($setter . '=') . $rate);
                }
            }
            $body[] = 'restored';
            $apply = new rXMLRPCRequest(new rXMLRPCCommand(
                'branch',
                ['', 1, getCmd('cat=') . implode(',', $body)],
            ));
            $apply->important = false;
            $reason = !$apply->success() || $apply->val !== ['restored'] ? 'startup-rpc-refused'
                : ($schedulerActive ? 'startup-scheduler-active' : 'startup-restored');
            if ($schedulerActive || $rates) {
                FileUtil::toLog('rate-limits: ' . $reason);
            }
        });
    }

    private static function load()
    {
        $saved = ['__hash__' => self::CACHE_KEY];
        (new rCache('', false))->get($saved);
        return(['__hash__' => self::CACHE_KEY] + array_intersect_key($saved, self::SETTERS));
    }

    private static function withLock($operation)
    {
        global $profileMask;
        $handle = null;
        try {
            // CLI and web workers may have different UIDs in a shared profile.
            $previousMask = umask(0666 & ~($profileMask & 0666));
            try {
                $handle = @fopen(FileUtil::getSettingsPath() . '/rate-limits-operation.lock', 'c');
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

    private static function savedRates()
    {
        $saved = self::load();
        $rates = [];
        foreach (self::SETTERS as $name => $setter) {
            if (isset($saved[$name])) {
                $rate = self::rateText($saved[$name]);
                if ($rate === null) {
                    FileUtil::toLog('rate-limits: invalid-saved-rate');
                    return([]);
                }
                $rates[$setter] = $rate;
            }
        }
        return($rates);
    }
}
