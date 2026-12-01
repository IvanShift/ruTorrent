<?php

// Logs a check_port diagnostic; a disabled error_log() must not stop the port check.
function check_port_log($message)
{
    if (function_exists('error_log')) {
        @error_log('check_port: ' . $message);
    }
}

// A cached rTorrentSettings object can predate a change made by another client.
function check_port_live_settings()
{
    $cause = '';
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
        $cause = ' (' . $error->getMessage() . ')';
    }
    check_port_log("live settings unavailable$cause; cache skipped");
    return null;
}

// Reuse a recent check on page load. Explicit refresh always checks again.
function check_port_cached_result($entry, $key, $now)
{
    if (!is_array($entry) || !isset($entry['key'], $entry['time'], $entry['response'])
        || $entry['key'] !== $key || !is_int($entry['time'])
        || $entry['time'] > $now || $now - $entry['time'] >= 60) {
        return null;
    }
    return check_port_cache_response($entry['response'], $key);
}

// Only definitive results are cacheable: a family skipped by the shared
// deadline or left unknown (status 0) must not be persisted or reused.
// $key[1] holds the ports. Unavailable (-1) is a result only for a family
// $key[2] marks as one this server cannot check (disabled, or IPv6 without
// a route); after a failed address lookup it is not.
function check_port_cache_response($response, $key)
{
    $ports = $key[1] ?? null;
    if (!is_array($response) || !is_array($ports)
        || !isset($ports['listen']) || ($response['listen_port'] ?? null) !== $ports['listen']) {
        return null;
    }
    foreach (['ipv4' => FILTER_FLAG_IPV4, 'ipv6' => FILTER_FLAG_IPV6] as $version => $flag) {
        $ip = $response[$version] ?? null;
        $status = $response[$version . '_status'] ?? null;
        if (!isset($response[$version . '_port'], $ports[$version])
            || !is_int($response[$version . '_port'])
            || $response[$version . '_port'] !== $ports[$version]
            || !in_array($status, [-1, 1, 2], true)
            || ($status === -1
                ? $ip !== '-' || empty($key[2][$version])
                : filter_var($ip, FILTER_VALIDATE_IP, $flag) === false)) {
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
            check_port_log('result cache lock unavailable');
            return null;
        }
        try {
            if (!rCache::flock($handle)) {
                check_port_log('result cache lock unavailable');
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
        check_port_log('result cache lock unavailable (' . $error->getMessage() . ')');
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
        if (!function_exists('random_bytes') || !function_exists('bin2hex')) {
            check_port_log('result cache generation unavailable');
            return [null, null];
        }
        try {
            $token = bin2hex(random_bytes(16));
        } catch (Throwable $error) {
            check_port_log('result cache generation unavailable (' . $error->getMessage() . ')');
            return [null, null];
        }
        if (!is_string($token) || strlen($token) !== 32) {
            check_port_log('result cache generation unavailable');
            return [null, null];
        }
        if (!$cache->set(['__hash__' => $name, 'generation' => $token])) {
            check_port_log('result cache generation not stored');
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
    $response = check_port_cache_response($response, $key);
    if ($response === null) {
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
