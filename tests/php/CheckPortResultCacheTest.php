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
        $script = <<<'PHP'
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
if (getenv('UNAVAILABLE_GUARD') === '1') { new rCache(); mkdir(FileUtil::getSettingsPath() . '/check-port-' . hash('sha256', $argv[3]) . '.dat.guard'); }
function check_port_now() { return microtime(true); }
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
function fake_provider($ip, $port, $timeout) { global $argv; file_put_contents($argv[2] . '/calls', "x", FILE_APPEND); return 2; }
$useWebsiteIPv4 = $argv[7];
$useWebsiteIPv6 = false;
$failoverProvidersIPv4 = [];
$failoverProvidersIPv6 = [];
$checkPortProviders = [$argv[7] => ['function' => 'fake_provider', 'ipv4' => true]];
$source = file_get_contents(getenv('CHECK_PORT_ACTION') ?: $argv[1] . '/plugins/check_port/action.php');
$source = preg_replace('/^<\?php\s*/', '', $source, 1);
$source = preg_replace('/^require_once\(.*;\s*$/m', '', $source);
$source = str_replace("eval(FileUtil::getPluginConf('check_port'));", '', $source);
eval($source);
PHP;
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
            $disabledArgs = array_merge(PhpProcess::sameIni(), ['-d', 'disable_functions=hash,error_log', '-r', $script,
                $source, $root, 'alice', 'init', '6882', '192.0.2.2', 'b']);
            $disabled = PhpProcess::run($disabledArgs, ['timeout' => 10]);
            $this->assertEquals(0, $disabled['code'], 'disabled hashing and logging fall back: ' . $disabled['err']);
            $this->assertEquals(2, json_decode($disabled['out'], true)['ipv4_status'] ?? null, 'disabled hashing returns provider result');
            $this->assertEquals(12, strlen(file_get_contents($root . '/calls')), 'disabled hashing still invokes provider');
            $count = 12;
            foreach (['partial', 'port', 'ip', 'throw'] as $bad) {
                $badRun = PhpProcess::run($args, ['timeout' => 10, 'env' => ['BAD_LIVE' => $bad]]);
                $this->assertEquals(0, $badRun['code'], "$bad live response falls back: " . $badRun['err']);
                $this->assertTrue(
                    strpos($badRun['err'] . $badRun['out'], 'Warning') === false,
                    "$bad live response emits no PHP warning: " . $badRun['err'] . $badRun['out'],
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
        } finally {
            $this->removeTree($root);
        }
    }

    public function testAnOlderCheckCannotOverwriteANewerRefresh()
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
        try {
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
            $key = ['test'];
            [$old, $oldToken] = check_port_cache_begin($cache, 'test.dat', $key, false);
            [$new, $newToken] = check_port_cache_begin($cache, 'test.dat', $key, false);
            $this->assertTrue($old === null && $new === null && $oldToken !== $newToken, 'requests have distinct generations');
            check_port_cache_finish($cache, 'test.dat', $key, $newToken, ['version' => 'new']);
            check_port_cache_finish($cache, 'test.dat', $key, $oldToken, ['version' => 'old']);
            $entry = ['__hash__' => 'test.dat'];
            $this->assertTrue($cache->get($entry), 'result is stored');
            $this->assertEquals('new', $entry['response']['version'] ?? null, 'older response cannot replace newer');
        } finally {
            $this->removeTree($root);
        }
    }

    public function testIdentityAndAgeGateReuse()
    {
        $now = 1000;
        $key = ['user', ['listen' => 6881, 'ipv4' => 6881, 'ipv6' => 6881], '192.0.2.1', 'provider', ['fallback']];
        $response = ['listen_port' => 6881, 'ipv4' => '192.0.2.1', 'ipv4_port' => 6881, 'ipv4_status' => 2,
            'ipv6' => '-', 'ipv6_port' => 6881, 'ipv6_status' => -1];
        $entry = ['key' => $key, 'time' => $now, 'response' => $response];
        $this->assertEquals($response, check_port_cached_result($entry, $key, $now + 59), 'fresh entry matches');
        $this->assertEquals(null, check_port_cached_result($entry, $key, $now + 60), 'expired entry misses');
        $this->assertEquals(null, check_port_cached_result($entry, ['other'], $now + 1), 'different identity misses');
        $this->assertEquals(null, check_port_cached_result($entry, $key, $now - 1), 'future entry misses');
        $this->assertEquals(null, check_port_cached_result([], $key, $now), 'invalid entry misses');
        $badPort = $entry;
        $badPort['response']['ipv4_port'] = 7000;
        $this->assertEquals(null, check_port_cached_result($badPort, $key, $now), 'wrong response port misses');
        $badIp = $entry;
        $badIp['response']['ipv4'] = 'not-an-ip';
        $this->assertEquals(null, check_port_cached_result($badIp, $key, $now), 'invalid response IP misses');
        $badIp['response']['ipv4'] = '-';
        $this->assertEquals(null, check_port_cached_result($badIp, $key, $now), 'confirmed port requires an address');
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
