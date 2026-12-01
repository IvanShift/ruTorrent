<?php

require_once(__DIR__ . '/TestCase.php');
require_once(__DIR__ . '/PhpProcess.php');
require_once(__DIR__ . '/../../plugins/check_port/result-cache.php');

class CheckPortResultCacheTest extends TestCase
{
    public function testActionReusesOnlyAnIdenticalInit()
    {
        $root = sys_get_temp_dir() . '/check-port-cache-' . getmypid();
        mkdir($root, 0700, true);
        $script = $this->actionScript();
        $source = realpath(__DIR__ . '/../..');
        $cases = [
            ['alice', 'init', 6881, '192.0.2.1', 'a', 1],
            ['alice', 'init', 6881, '192.0.2.1', 'a', 1],
            ['alice', 'update', 6881, '192.0.2.1', 'a', 2],
            ['alice', 'setport', 6881, '192.0.2.1', 'a', 3],
            ['alice', 'init', 6882, '192.0.2.1', 'a', 4],
            ['alice', 'init', 6882, '192.0.2.2', 'a', 5],
            ['alice', 'init', 6882, '192.0.2.2', 'b', 6],
            ['bob', 'init', 6882, '192.0.2.2', 'b', 7],
            ['alice', 'init', 6882, '192.0.2.2', 'b', 7],
        ];
        try {
            foreach ($cases as $case) {
                [$user, $mode, $port, $ip, $provider, $count] = $case;
                $run = PhpProcess::run(array_merge(PhpProcess::sameIni(), ['-r', $script, $source, $root,
                    $user, $mode, (string) $port, $ip, $provider]), ['timeout' => 10]);
                $this->assertEquals(0, $run['code'], "$mode child exits: " . $run['err']);
                $response = json_decode($run['out'], true);
                $this->assertEquals(2, $response['ipv4_status'] ?? null, "$mode status");
                $this->assertEquals($port, $response['ipv4_port'] ?? null, "$mode uses live port rather than cached settings");
                $this->assertEquals($ip, $response['ipv4'] ?? null, "$mode uses live configured IP");
                $this->assertEquals(
                    $count,
                    is_file($root . '/calls') ? strlen(file_get_contents($root . '/calls')) : 0,
                    "$user $mode $port $ip $provider provider calls",
                );
            }
            $args = array_merge(PhpProcess::sameIni(), ['-r', $script, $source, $root,
                'alice', 'init', '6882', '192.0.2.2', 'b']);
            $failedLive = PhpProcess::run($args, ['timeout' => 10, 'env' => ['FAIL_LIVE' => '1']]);
            $this->assertEquals(0, $failedLive['code'], 'live RPC failure leaves the action usable');
            $this->assertEquals(8, strlen(file_get_contents($root . '/calls')), 'failed live RPC bypasses cache');
            $failedAgain = PhpProcess::run($args, ['timeout' => 10, 'env' => ['FAIL_LIVE' => '1']]);
            $this->assertEquals(0, $failedAgain['code'], 'repeated RPC failure leaves action usable');
            $this->assertEquals(9, strlen(file_get_contents($root . '/calls')), 'failed RPC result is not cached');
            $recovered = PhpProcess::run($args, ['timeout' => 10]);
            $this->assertEquals(0, $recovered['code'], 'live RPC recovers');
            $this->assertEquals(10, strlen(file_get_contents($root . '/calls')), 'failed live lookup invalidates old result');
            $guardArgs = array_merge(PhpProcess::sameIni(), ['-r', $script, $source, $root,
                'charlie', 'init', '6882', '192.0.2.2', 'b']);
            $guardFail = PhpProcess::run($guardArgs, ['timeout' => 10, 'env' => ['UNAVAILABLE_GUARD' => '1']]);
            $this->assertEquals(0, $guardFail['code'], 'unavailable cache guard falls back');
            $this->assertEquals(2, json_decode($guardFail['out'], true)['ipv4_status'] ?? null, 'guard failure returns provider result');
            $this->assertEquals(11, strlen(file_get_contents($root . '/calls')), 'guard failure still invokes provider');
            $count = 11;
            foreach ([
                'hash' => ['alice', 'hash,error_log'],
                'random_bytes' => ['frank', 'random_bytes,error_log'],
                'bin2hex' => ['grace', 'bin2hex,error_log'],
            ] as $label => [$user, $disabledFunctions]) {
                $disabledArgs = array_merge(PhpProcess::sameIni(), ['-d', 'disable_functions=' . $disabledFunctions, '-r', $script,
                    $source, $root, $user, 'init', '6882', '192.0.2.2', 'b']);
                $disabled = PhpProcess::run($disabledArgs, ['timeout' => 10]);
                $this->assertEquals(0, $disabled['code'], "disabled $label falls back: " . $disabled['err']);
                $this->assertSame('', $disabled['err'], "disabled $label emits no PHP diagnostics");
                $this->assertEquals(2, json_decode($disabled['out'], true)['ipv4_status'] ?? null, "disabled $label returns provider result");
                $this->assertEquals(++$count, strlen(file_get_contents($root . '/calls')), "disabled $label still invokes provider");
                if ($label !== 'hash') {
                    $this->assertTrue(
                        !is_file($root . '/settings/check-port-' . hash('sha256', $user) . '.dat'),
                        "disabled $label does not store an empty generation",
                    );
                }
            }
            foreach (['partial', 'port', 'ip', 'throw'] as $bad) {
                $badRun = PhpProcess::run($args, ['timeout' => 10, 'env' => ['BAD_LIVE' => $bad]]);
                $this->assertEquals(0, $badRun['code'], "$bad live response falls back: " . $badRun['err']);
                $this->assertTrue(
                    strpos($badRun['err'] . $badRun['out'], 'Warning') === false,
                    "$bad live response emits no PHP warning: " . $badRun['err'] . $badRun['out'],
                );
                $this->assertSame(
                    ['live settings unavailable' . ($bad === 'throw' ? ' (fixture RPC)' : '') . '; cache skipped'],
                    $this->messages($badRun['err']),
                    "$bad live response is logged once, a thrown failure with its cause",
                );
                $this->assertEquals(2, json_decode($badRun['out'], true)['ipv4_status'] ?? null, "$bad live response checks provider");
                $this->assertEquals(++$count, strlen(file_get_contents($root . '/calls')), "$bad live response skips cache");
            }
            $readbackArgs = array_merge(PhpProcess::sameIni(), ['-r', $script, $source, $root,
                'dave', 'setport', '6882', '192.0.2.2', 'b']);
            $readback = PhpProcess::run($readbackArgs, ['timeout' => 10, 'env' => ['READBACK_PORT' => '7000']]);
            $this->assertEquals(0, $readback['code'], 'setport readback exits');
            $this->assertEquals(7000, json_decode($readback['out'], true)['ipv4_port'] ?? null, 'setport reports actual readback port');
            foreach (['denied', 'lost'] as $outcome) {
                $actual = $outcome === 'denied' ? '6882' : '7000';
                $run = PhpProcess::run($readbackArgs, ['timeout' => 10,
                    'env' => ['SET_OUTCOME' => $outcome, 'READBACK_PORT' => $actual]]);
                $this->assertEquals(0, $run['code'], "$outcome setport exits: " . $run['err']);
                $this->assertEquals(
                    (int) $actual,
                    json_decode($run['out'], true)['ipv4_port'] ?? null,
                    "$outcome setport uses readback",
                );
                $this->assertSame(
                    $outcome === 'lost' ? ['set port reply unavailable (lost reply)'] : [],
                    $this->messages($run['err']),
                    "$outcome setport logs only a lost reply, with its cause",
                );
            }
            $before = strlen(file_get_contents($root . '/calls'));
            $unknown = PhpProcess::run($readbackArgs, ['timeout' => 10, 'env' => ['READBACK_FAIL' => '1']]);
            $unknownResult = json_decode($unknown['out'], true);
            $this->assertEquals(0, $unknown['code'], 'unavailable readback exits');
            $this->assertEquals(0, $unknownResult['ipv4_port'] ?? null, 'unavailable readback has indeterminate port');
            $this->assertEquals(0, $unknownResult['ipv4_status'] ?? null, 'unavailable readback has unknown status');
            $this->assertEquals($before, strlen(file_get_contents($root . '/calls')), 'unavailable readback does not check an old port');
            foreach (['6900', '6900', '6901'] as $index => $advertised) {
                $run = PhpProcess::run($args, ['timeout' => 10, 'env' => ['ADVERTISED_IPV4' => $advertised]]);
                $response = json_decode($run['out'], true);
                $this->assertEquals(0, $run['code'], 'advertised port check exits');
                $this->assertEquals(6882, $response['listen_port'] ?? null, 'listener remains distinct from the advertised port');
                $this->assertEquals((int) $advertised, $response['ipv4_port'] ?? null, 'reuse key includes the advertised port');
                $this->assertEquals($before + ($index < 2 ? 1 : 2), strlen(file_get_contents($root . '/calls')), 'a changed advertised port forces a check');
            }
            $composeBase = strlen(file_get_contents($root . '/calls'));
            $composeArgs = array_merge(PhpProcess::sameIni(), ['-r', $script, $source, $root,
                'eve', 'init', '6882', '192.0.2.2', 'b']);
            $composeEnv = ['ENABLE_IPV6' => '1', 'BUDGET' => '2', 'ADVERTISED_IPV4' => '6900'];
            $skipped = PhpProcess::run($composeArgs, ['timeout' => 10, 'env' => $composeEnv + ['SPEND_BUDGET_ON_V4' => '1']]);
            $skippedResponse = json_decode($skipped['out'], true);
            $this->assertEquals(0, $skipped['code'], 'budget-exhausted init exits: ' . $skipped['err']);
            $this->assertEquals(6882, $skippedResponse['listen_port'] ?? null, 'budget-exhausted reply keeps listening port');
            $this->assertEquals(6900, $skippedResponse['ipv4_port'] ?? null, 'budget-exhausted reply keeps advertised IPv4 port');
            $this->assertEquals(6882, $skippedResponse['ipv6_port'] ?? null, 'budget-exhausted reply keeps IPv6 port');
            $this->assertEquals(2, $skippedResponse['ipv4_status'] ?? null, 'IPv4 completes within the budget');
            $this->assertEquals(0, $skippedResponse['ipv6_status'] ?? null, 'IPv6 skipped by shared deadline is unknown');
            $this->assertEquals('-', $skippedResponse['ipv6'] ?? null, 'skipped IPv6 has no discovered address');
            $this->assertTrue(
                strpos($skipped['err'], 'IPv6 skipped: shared deadline exhausted') !== false,
                'budget-skipped family is logged',
            );
            $this->assertEquals($composeBase + 1, strlen(file_get_contents($root . '/calls')), 'only IPv4 ran before deadline exhaustion');
            $cacheFile = $root . '/settings/check-port-' . hash('sha256', 'eve') . '.dat';
            $this->assertTrue(is_file($cacheFile), 'generation marker is stored on deadline-skipped check');
            $stored = @unserialize(file_get_contents($cacheFile));
            $this->assertTrue(is_array($stored) && !isset($stored['response']), 'budget-skipped family prevents persistence');

            $full = PhpProcess::run($composeArgs, ['timeout' => 10, 'env' => $composeEnv]);
            $fullResponse = json_decode($full['out'], true);
            $this->assertEquals(0, $full['code'], 'follow-up init after deadline skip exits: ' . $full['err']);
            $this->assertEquals(2, $fullResponse['ipv4_status'] ?? null, 'follow-up checks IPv4');
            $this->assertEquals(2, $fullResponse['ipv6_status'] ?? null, 'follow-up checks IPv6');
            $this->assertEquals(6900, $fullResponse['ipv4_port'] ?? null, 'follow-up keeps advertised IPv4 port');
            $this->assertEquals($composeBase + 3, strlen(file_get_contents($root . '/calls')), 'follow-up calls both families (1 -> 3)');

            $reused = PhpProcess::run($composeArgs, ['timeout' => 10, 'env' => $composeEnv]);
            $reusedResponse = json_decode($reused['out'], true);
            $this->assertEquals(0, $reused['code'], 'third init exits: ' . $reused['err']);
            $this->assertEquals($fullResponse, $reusedResponse, 'third init reuses the complete advertised-port response');
            $this->assertEquals($composeBase + 3, strlen(file_get_contents($root . '/calls')), 'third init reuses cached result (1 -> 3 -> 3)');
        } finally {
            $this->removeTree($root);
        }
    }

    public function testFailedLookupIsReusedOnlyForIPv6WithoutARoute()
    {
        $root = sys_get_temp_dir() . '/check-port-lookup-' . getmypid();
        mkdir($root, 0700, true);
        $response = function ($ipv4, $ipv4Status, $ipv6, $ipv6Status) {
            return ['listen_port' => 6882, 'ipv4' => $ipv4, 'ipv4_port' => 6882, 'ipv4_status' => $ipv4Status,
                'ipv6' => $ipv6, 'ipv6_port' => 6882, 'ipv6_status' => $ipv6Status];
        };
        try {
            $both = ['ENABLE_IPV6' => '1'];
            $failedIPv4 = $response('-', -1, '2001:db8::1', 2);
            $this->assertSame($failedIPv4, $this->action($root, 'alice', '', $both)[0], 'a failed IPv4 lookup reaches the caller');
            $this->assertSame(null, $this->storedResponse($root, 'alice'), 'a failed IPv4 lookup is not published');
            $this->assertSame(
                $response('198.51.100.7', 2, '2001:db8::1', 2),
                $this->action($root, 'alice', '', ['IPV4_ADDRESS' => '198.51.100.7'] + $both)[0],
                'the next init looks up IPv4 again',
            );
            $this->assertSame(3, $this->calls($root), 'the failed IPv4 lookup was not reused');

            // Without an IPv6 route api64 can answer only over IPv4, so Unavailable is final there.
            $failedIPv6 = ['IPV6_ADDRESS' => '198.51.100.7'] + $both;
            $unrouted = ['NO_IPV6_ROUTE' => '1'] + $failedIPv6;
            $unavailable = $response('192.0.2.2', 2, '-', -1);
            $this->assertSame($unavailable, $this->action($root, 'bob', '192.0.2.2', $failedIPv6)[0], 'a failed IPv6 lookup reaches the caller');
            $this->assertSame(null, $this->storedResponse($root, 'bob'), 'a failed IPv6 lookup with a route is not published');
            $this->assertSame($unavailable, $this->action($root, 'bob', '192.0.2.2', $unrouted)[0], 'IPv6 without a route is unavailable');
            $this->assertSame($unavailable, $this->storedResponse($root, 'bob'), 'IPv6 without a route is published as unavailable');
            $this->assertSame($unavailable, $this->action($root, 'bob', '192.0.2.2', $unrouted)[0], 'IPv6 without a route is reused');
            $this->assertSame(5, $this->calls($root), 'only IPv4 was checked for bob so far');
            $open = $response('192.0.2.2', 2, '2001:db8::1', 2);
            $this->assertSame($open, $this->action($root, 'bob', '192.0.2.2', $both)[0], 'a new IPv6 route checks again');
            $this->assertSame(7, $this->calls($root), 'the result without a route was not reused');
            $this->assertSame($open, $this->storedResponse($root, 'bob'), 'the result with a route is published');
            $this->assertSame($unavailable, $this->action($root, 'bob', '192.0.2.2', $unrouted)[0], 'a lost IPv6 route checks again');
            $this->assertSame(8, $this->calls($root), 'the result with a route was not reused');

            $disabledIPv4 = ['DISABLE_IPV4' => '1'] + $both;
            $this->assertSame($failedIPv4, $this->action($root, 'carol', '192.0.2.2', $disabledIPv4)[0], 'disabled IPv4 is unavailable');
            $this->assertSame($failedIPv4, $this->action($root, 'carol', '192.0.2.2', $disabledIPv4)[0], 'disabled IPv4 is reused');
            $this->assertSame(9, $this->calls($root), 'the result with disabled IPv4 was reused');
        } finally {
            $this->removeTree($root);
        }
    }

    public function testSkippedFamilyWithDisabledErrorLogHasNoPhpDiagnostic()
    {
        $root = sys_get_temp_dir() . '/check-port-nolog-' . getmypid();
        mkdir($root, 0700, true);
        try {
            $skipIPv6 = ['ENABLE_IPV6' => '1', 'BUDGET' => '2', 'SPEND_BUDGET_ON_V4' => '1'];
            [$response, $log] = $this->action($root, 'alice', '192.0.2.2', $skipIPv6, 'error_log');
            $this->assertSame(['listen_port' => 6882, 'ipv4' => '192.0.2.2', 'ipv4_port' => 6882, 'ipv4_status' => 2,
                'ipv6' => '-', 'ipv6_port' => 6882, 'ipv6_status' => 0], $response, 'IPv6 skipped by the shared deadline stays unknown');
            $this->assertSame([], $log, 'the skipped family is not logged');
        } finally {
            $this->removeTree($root);
        }
    }

    public function testCacheFailuresKeepTheirCause()
    {
        $root = sys_get_temp_dir() . '/check-port-cause-' . getmypid();
        mkdir($root, 0700, true);
        try {
            [$response, $log] = $this->action($root, 'alice', '192.0.2.2', ['CACHE_ERROR' => 'settings unreadable']);
            $this->assertSame(2, $response['ipv4_status'] ?? null, 'a failed cache setup still returns the provider result');
            $this->assertSame(['result cache unavailable (settings unreadable)'], $log, 'the failed cache setup keeps its cause');
        } finally {
            $this->removeTree($root);
        }
        $this->withCacheProfile(function ($log) {
            $cache = new class {
                public function get(&$entry)
                {
                    throw new RuntimeException('cache read failed');
                }
            };
            $this->assertSame([null, null], check_port_cache_begin($cache, 'test.dat', ['test'], true), 'a throwing cache refuses the cache');
            $this->assertSame(['result cache lock unavailable (cache read failed)'], $this->messages(file_get_contents($log)), 'the failed cache operation keeps its cause');
        });
        $this->withCacheProfile(function ($log) {
            // Calls inside the namespace reach this random_bytes() before the built-in one.
            $source = file_get_contents(__DIR__ . '/../../plugins/check_port/result-cache.php');
            $result = eval('namespace CheckPortEntropy; use FileUtil, rCache, rXMLRPCCommand, rXMLRPCRequest, Throwable; '
                . 'function random_bytes($length) { throw new \Exception("entropy unavailable"); }' . substr($source, 5)
                . ' return check_port_cache_begin(new rCache(), "test.dat", ["test"], false);');
            $this->assertSame([null, null], $result, 'a failed random source refuses the cache');
            $this->assertSame(['result cache generation unavailable (entropy unavailable)'], $this->messages(file_get_contents($log)), 'the failed random source keeps its cause');
        });
    }

    public function testAnOlderCheckCannotOverwriteANewerRefresh()
    {
        $this->withCacheProfile(function () {
            $cache = new rCache();
            mkdir(FileUtil::getSettingsPath() . '/unavailable.dat.guard');
            [$missing, $missingToken] = check_port_cache_begin($cache, 'unavailable.dat', ['test'], false);
            $this->assertTrue($missing === null && $missingToken === null, 'unavailable guard refuses the check');
            $held = fopen(FileUtil::getSettingsPath() . '/busy.dat.guard', 'c');
            flock($held, LOCK_EX);
            try {
                [$busy, $busyToken] = check_port_cache_begin($cache, 'busy.dat', ['test'], false);
                $this->assertTrue($busy === null && $busyToken === null, 'busy guard refuses the check');
            } finally {
                flock($held, LOCK_UN);
                fclose($held);
            }
            $ports = ['listen' => 6881, 'ipv4' => 6881, 'ipv6' => 6881];
            $key = ['test', $ports, ['ipv4' => false, 'ipv6' => true]];
            [$old, $oldToken] = check_port_cache_begin($cache, 'test.dat', $key, false);
            [$new, $newToken] = check_port_cache_begin($cache, 'test.dat', $key, false);
            $this->assertTrue($old === null && $new === null && $oldToken !== $newToken, 'requests have distinct generations');
            $newResponse = ['listen_port' => 6881, 'ipv4' => '192.0.2.2', 'ipv4_port' => 6881, 'ipv4_status' => 2,
                'ipv6' => '-', 'ipv6_port' => 6881, 'ipv6_status' => -1];
            $oldResponse = ['listen_port' => 6881, 'ipv4' => '192.0.2.1', 'ipv4_port' => 6881, 'ipv4_status' => 1,
                'ipv6' => '-', 'ipv6_port' => 6881, 'ipv6_status' => -1];
            check_port_cache_finish($cache, 'test.dat', $key, $newToken, $newResponse);
            check_port_cache_finish($cache, 'test.dat', $key, $oldToken, $oldResponse);
            $entry = ['__hash__' => 'test.dat'];
            $this->assertTrue($cache->get($entry), 'result is stored');
            $this->assertEquals('192.0.2.2', $entry['response']['ipv4'] ?? null, 'older response cannot replace newer');
        });
    }

    public function testIdentityAndAgeGateReuse()
    {
        $now = 1000;
        $key = ['user', ['listen' => 6881, 'ipv4' => 6881, 'ipv6' => 6881], ['ipv4' => false, 'ipv6' => true],
            '192.0.2.1', 'provider', ['fallback']];
        $response = ['listen_port' => 6881, 'ipv4' => '192.0.2.1', 'ipv4_port' => 6881, 'ipv4_status' => 2,
            'ipv6' => '-', 'ipv6_port' => 6881, 'ipv6_status' => -1];
        $entry = ['key' => $key, 'time' => $now, 'response' => $response];
        $this->assertEquals($response, check_port_cached_result($entry, $key, $now + 59), 'fresh entry matches');
        $this->assertEquals(null, check_port_cached_result($entry, $key, $now + 60), 'expired entry misses');
        $this->assertEquals(null, check_port_cached_result($entry, ['other'], $now + 1), 'different identity misses');
        $this->assertEquals(null, check_port_cached_result($entry, $key, $now - 1), 'future entry misses');
        $this->assertEquals(null, check_port_cached_result([], $key, $now), 'invalid entry misses');
        $routed = $key;
        $routed[2]['ipv6'] = false;
        $this->assertSame(null, check_port_cached_result(['key' => $routed] + $entry, $routed, $now), 'unavailable IPv6 with a route misses');
        $disabledIPv4 = $key;
        $disabledIPv4[2]['ipv4'] = true;
        $failedIPv4 = ['key' => $disabledIPv4, 'response' => ['ipv4' => '-', 'ipv4_status' => -1,
            'ipv6' => '2001:db8::1', 'ipv6_status' => 2] + $response] + $entry;
        $this->assertSame(null, check_port_cached_result(['key' => $key] + $failedIPv4, $key, $now), 'unavailable enabled IPv4 misses');
        $this->assertSame($failedIPv4['response'], check_port_cached_result($failedIPv4, $disabledIPv4, $now), 'unavailable disabled IPv4 matches');
        $badPort = $entry;
        $badPort['response']['ipv4_port'] = 7000;
        $this->assertEquals(null, check_port_cached_result($badPort, $key, $now), 'wrong response port misses');
        $badIp = $entry;
        $badIp['response']['ipv4'] = 'not-an-ip';
        $this->assertEquals(null, check_port_cached_result($badIp, $key, $now), 'invalid response IP misses');
        $badIp['response']['ipv4'] = '-';
        $this->assertEquals(null, check_port_cached_result($badIp, $key, $now), 'confirmed port requires an address');
        $unknownFamily = $entry;
        $unknownFamily['response']['ipv6'] = '2001:db8::1';
        $unknownFamily['response']['ipv6_status'] = 0;
        $this->assertEquals(null, check_port_cached_result($unknownFamily, $key, $now), 'unknown or deadline-skipped family is never reused');
        $unavailableWithIp = $entry;
        $unavailableWithIp['response']['ipv6'] = '2001:db8::1';
        $this->assertEquals(null, check_port_cached_result($unavailableWithIp, $key, $now), 'unavailable family requires dash address');
    }

    // The action with stub providers: argv is the repository, the profile, the login, the mode
    // (init, update or setport), the live port, the live IP and the provider name.
    private function actionScript()
    {
        return <<<'PHP'
$_ENV['RU_PROFILE_PATH'] = $argv[2];
$_SERVER['REMOTE_USER'] = $argv[3];
$_SERVER['REQUEST_METHOD'] = $argv[4] === 'setport' ? 'POST' : 'GET';
if ($argv[4] === 'init') { $_GET['init'] = ''; }
if ($argv[4] === 'setport') { $_POST['setport'] = $argv[5]; }
require $argv[1] . '/php/cache.php';
$forbidUserSettings = true;
$profile = new ReflectionProperty('FileUtil', 'profilePathInstance');
if (PHP_VERSION_ID < 80100) { $profile->setAccessible(true); }
$profile->setValue(null, null);
require $argv[1] . '/plugins/check_port/result-cache.php';
require $argv[1] . '/plugins/check_port/ports.php';
class Snoopy {
    public $agent; public $proxy_host; public $read_timeout;
    public $status = 200; public $results = ''; public $error = '';
    public function __construct() {}
    // An empty address is a failed lookup. api64 answers over IPv4 when IPv6 does not work.
    public function fetch($url, $method = null, $type = null, $body = null) {
        $this->results = strpos($url, 'api4') !== false ? (string) getenv('IPV4_ADDRESS') : (getenv('IPV6_ADDRESS') ?: '2001:db8::1');
        return true;
    }
    protected function refuseRequest($reason) { $this->status = 0; $this->results = ''; $this->error = $reason; return false; }
}
require $argv[1] . '/plugins/check_port/deadline-snoopy.php';
if (getenv('UNAVAILABLE_GUARD') === '1') { new rCache(); mkdir(FileUtil::getSettingsPath() . '/check-port-' . hash('sha256', $argv[3]) . '.dat.guard'); }
class rTorrentSettings {
    public static function get() { return (object) ['port' => 6000, 'ip' => '198.51.100.1', 'iVersion' => 0x1018]; }
}
class rXMLRPCCommand {
    public $command;
    public function __construct($name, $args = []) { $this->command = $name; }
}
class rXMLRPCRequest {
    public $val = [];
    public $important;
    private $command;
    private static $liveCalls = 0;

    public function __construct($command) { $this->command = $command; }

    public function success() {
        global $argv;
        if (!is_array($this->command)) {
            if ($this->command->command === 'network.listen.port.set') {
                if (getenv('SET_OUTCOME') === 'lost') { throw new RuntimeException('lost reply'); }
                return getenv('SET_OUTCOME') !== 'denied';
            }
            if ($this->command->command === 'network.local_port.ipv4') {
                $this->val = [getenv('ADVERTISED_IPV4') ?: '0'];
            } elseif ($this->command->command === 'network.local_port.ipv6') {
                $this->val = ['0'];
            } else {
                $this->val = [$argv[5]];
            }
            return true;
        }
        self::$liveCalls++;
        if (getenv('BAD_LIVE') === 'throw') { throw new RuntimeException('fixture RPC'); }
        if (self::$liveCalls > 1 && getenv('READBACK_FAIL') === '1') { return false; }
        $port = self::$liveCalls > 1 && getenv('READBACK_PORT') ? getenv('READBACK_PORT') : $argv[5];
        $this->val = [$port, $argv[6]];
        if (getenv('BAD_LIVE') === 'partial') { $this->val = [$port]; }
        if (getenv('BAD_LIVE') === 'port') { $this->val[0] = []; }
        if (getenv('BAD_LIVE') === 'ip') { $this->val[1] = []; }
        return getenv('FAIL_LIVE') !== '1';
    }
}
class JSON { public static function safeEncode($value) { return json_encode($value); } }
class CachedEcho { public static function send($value, $type) { exit($value); } }
function fake_provider($ip, $port, $timeout, $deadline = null) {
    global $argv;
    file_put_contents($argv[2] . '/calls', "x", FILE_APPEND);
    if (getenv('SPEND_BUDGET_ON_V4') === '1' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        usleep(1100000);
    }
    return 2;
}
$checkPortTimeout = (int) (getenv('BUDGET') ?: 15);
$useWebsiteIPv4 = getenv('DISABLE_IPV4') === '1' ? false : $argv[7];
$useWebsiteIPv6 = getenv('ENABLE_IPV6') === '1' ? $argv[7] : false;
$failoverProvidersIPv4 = [];
$failoverProvidersIPv6 = [];
$checkPortProviders = [$argv[7] => ['function' => 'fake_provider', 'ipv4' => true, 'ipv6' => true]];
function check_port_fixture_cache() {
    if (getenv('CACHE_ERROR') !== false) { throw new RuntimeException(getenv('CACHE_ERROR')); }
    return new rCache();
}
$source = file_get_contents(getenv('CHECK_PORT_ACTION') ?: $argv[1] . '/plugins/check_port/action.php');
$source = preg_replace('/^<\?php\s*/', '', $source, 1);
$source = preg_replace('/^require_once\(.*;\s*$/m', '', $source);
$source = str_replace("eval(FileUtil::getPluginConf('check_port'));", '', $source);
$source = str_replace('check_port_has_ipv6_route()', "(getenv('NO_IPV6_ROUTE') !== '1')", $source);
$source = str_replace('new rCache()', 'check_port_fixture_cache()', $source);
ini_set('error_log', '');
eval($source);
PHP;
    }

    // Runs init for $login with the live port 6882 and the live IP $ip; returns the response and the check_port log lines.
    private function action($root, $login, $ip, $env, $disabled = '')
    {
        $ini = $disabled === '' ? [] : ['-d', 'disable_functions=' . $disabled];
        $run = PhpProcess::run(array_merge(PhpProcess::sameIni(), $ini, ['-r', $this->actionScript(),
            realpath(__DIR__ . '/../..'), $root, $login, 'init', '6882', $ip, 'b']), ['timeout' => 10, 'env' => $env]);
        $this->assertTrue($run['code'] === 0 && strpos($run['err'], 'PHP ') === false, "$login init exits without a PHP diagnostic: " . $run['err']);
        return [json_decode($run['out'], true), $this->messages($run['err'])];
    }

    private function storedResponse($root, $login)
    {
        $stored = @unserialize(file_get_contents($root . '/settings/check-port-' . hash('sha256', $login) . '.dat'));
        return $stored['response'] ?? null;
    }

    private function calls($root)
    {
        return is_file($root . '/calls') ? strlen(file_get_contents($root . '/calls')) : 0;
    }

    // The check_port lines of a log, without the time stamp error_log() adds to a file.
    private function messages($log)
    {
        preg_match_all('/check_port: (.*)$/m', $log, $matches);
        return $matches[1];
    }

    // Runs $check with rCache in a private profile and error_log() in a private file.
    private function withCacheProfile($check)
    {
        $root = sys_get_temp_dir() . '/check-port-generation-' . getmypid();
        mkdir($root, 0700, true);
        $_ENV['RU_PROFILE_PATH'] = $root;
        require_once(__DIR__ . '/../../php/cache.php');
        $GLOBALS['profilePath'] = $root;
        $GLOBALS['profileMask'] = 0777;
        mkdir($root . '/settings');
        $profile = new ReflectionProperty('FileUtil', 'profilePathInstance');
        if (PHP_VERSION_ID < 80100) {
            $profile->setAccessible(true);
        }
        $profile->setValue(null, null);
        $previousLog = ini_set('error_log', $root . '/error.log');
        try {
            touch($root . '/error.log');
            $check($root . '/error.log');
        } finally {
            ini_set('error_log', $previousLog);
            $this->removeTree($root);
        }
    }

    private function removeTree($path)
    {
        if (!is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (array_diff(scandir($path), ['.', '..']) as $name) {
            $this->removeTree($path . '/' . $name);
        }
        rmdir($path);
    }
}
