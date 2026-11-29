<?php

// A cache failure must not prevent the ordinary port check, even if logging is disabled.
function check_port_cache_log($message)
{
    try {
        @error_log($message);
    } catch (Throwable $error) {
    }
}

// A cached rTorrentSettings object can predate a change made by another client.
function check_port_live_settings()
{
    try {
        $request = new rXMLRPCRequest([new rXMLRPCCommand("network.listen.port"), new rXMLRPCCommand("get_ip")]);
        $request->important = false;
        if ($request->success()) {
            $values = $request->val;
            $ip = $values[1] ?? null;
            $port = filter_var($values[0] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            if (is_array($values) && count($values) === 2 && is_int($port) && is_string($ip)
                && ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) !== false)) {
                return [$port, $ip];
            }
        }
    } catch (Throwable $error) {
    }
    check_port_cache_log('check_port: live settings unavailable; cache skipped');
    return null;
}

// Reuse a recent check on page load. Explicit refresh always checks again.
function check_port_cached_result($entry, $key, $now)
{
    if (!is_array($entry) || !isset($entry['key'], $entry['time'], $entry['response'])
        || $entry['key'] !== $key || !is_int($entry['time'])
        || $entry['time'] > $now || $now - $entry['time'] >= 60
        || !is_array($entry['response'])) {
        return null;
    }
    $response = $entry['response'];
    $ports = $key[1] ?? [];
    if (!isset($ports['listen']) || ($response['listen_port'] ?? null) !== $ports['listen']) {
        return null;
    }
    foreach (['ipv4', 'ipv6'] as $version) {
        $flag = $version === 'ipv4' ? FILTER_FLAG_IPV4 : FILTER_FLAG_IPV6;
        if (!isset($response[$version], $response[$version . '_port'], $response[$version . '_status'], $ports[$version])
            || !is_string($response[$version]) || !is_int($response[$version . '_port'])
            || $response[$version . '_port'] !== $ports[$version]
            || ($response[$version] !== '-' && filter_var($response[$version], FILTER_VALIDATE_IP, $flag) === false)
            || ($response[$version] === '-' && $response[$version . '_status'] > 0)
            || !in_array($response[$version . '_status'], [-1, 0, 1, 2], true)) {
            return null;
        }
    }
    return ($response['ipv4_status'] > 0 || $response['ipv6_status'] > 0) ? $response : null;
}

// The guard only covers cache metadata, never the external checks.
function check_port_cache_locked($name, $callback)
{
    try {
        $handle = @fopen(FileUtil::getSettingsPath() . '/' . $name . '.guard', 'c');
        if (!is_resource($handle)) {
            check_port_cache_log('check_port: result cache lock unavailable');
            return null;
        }
        try {
            if (!rCache::flock($handle)) {
                check_port_cache_log('check_port: result cache lock unavailable');
                return null;
            }
            try {
                return $callback();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    } catch (Throwable $error) {
        check_port_cache_log('check_port: result cache lock unavailable');
        return null;
    }
}

function check_port_cache_begin($cache, $name, $key, $reuse)
{
    $result = check_port_cache_locked($name, function () use ($cache, $name, $key, $reuse) {
        $entry = ['__hash__' => $name];
        if ($cache->get($entry) && $reuse) {
            $response = check_port_cached_result($entry, $key, time());
            if ($response !== null) {
                return [$response, null];
            }
        }
        try {
            $token = bin2hex(random_bytes(16));
        } catch (Throwable $error) {
            check_port_cache_log('check_port: result cache generation unavailable');
            return [null, null];
        }
        if (!$cache->set(['__hash__' => $name, 'generation' => $token])) {
            check_port_cache_log('check_port: result cache generation not stored');
            return [null, null];
        }
        return [null, $token];
    });
    return $result ?? [null, null];
}

function check_port_cache_finish($cache, $name, $key, $token, $response)
{
    if ($token === null) {
        return;
    }
    check_port_cache_locked($name, function () use ($cache, $name, $key, $token, $response) {
        $entry = ['__hash__' => $name];
        if ($cache->get($entry) && ($entry['generation'] ?? null) === $token) {
            $cache->set(['__hash__' => $name, 'generation' => $token,
                'key' => $key, 'time' => time(), 'response' => $response]);
        }
    });
}
