<?php

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/../../php/TestTree.php');
require_once(__DIR__ . '/../../php/PhpProcess.php');
require_once(__DIR__ . '/../../php/TestHttpServer.php');

class RetrackersFormTest extends TestCase
{
    public function testGetpluginsDefersTheStartupNoticeAndLoadsThePluginLanguage()
    {
        $out = $this->runStartup(true);
        $this->assertTrue(
            strpos($out, 'thePlugins.get("retrackers").showError("theUILang.retrackersSuppressFailed", "suppression-lock-open-failed");') !== false,
            'The startup passes the language key and failure class safely to the deferred error handler: ' . $out,
        );
        $this->assertTrue(
            strpos($out, 'noty(theUILang.retrackersSuppressFailed') === false,
            'The startup failure has no immediate notification: ' . $out,
        );
    }

    public function testTheActionSavesAndReportsASettingItCouldNotApply()
    {
        $dir = sys_get_temp_dir() . '/rutorrent-rt-action-' . bin2hex(random_bytes(8));
        mkdir($dir . '/profile/settings', 0700, true);
        mkdir($dir . '/plugins/retrackers', 0700, true);
        $root = dirname(__DIR__, 3);
        try {
            foreach (['action.php', 'retrackers.php', 'suppression.php', 'trackerurl.php'] as $file) {
                copy($root . '/plugins/retrackers/' . $file, $dir . '/plugins/retrackers/' . $file);
            }
            symlink($root . '/php', $dir . '/php');
            symlink($root . '/conf', $dir . '/conf');
            file_put_contents($dir . '/plugins/retrackers/update.php', '<?php
function retrackersRunLifecycleInit($u, $s, $p, &$j, &$f, $a = null, $t = null) { return true; }');
            $driver = $dir . '/drive.php';
            file_put_contents($driver, '<?php
$_ENV["RU_PROFILE_PATH"] = ' . var_export($dir . '/profile', true) . ';
$_ENV["RU_LOG_FILE"] = ' . var_export($dir . '/app.log', true) . ';
$profileMask = 0700;
$rootPath = ' . var_export($dir, true) . ';
$scgi_host = "127.0.0.1";
$scgi_port = 1;
require_once ' . var_export($dir . '/php/settings.php', true) . ';
$s = (new ReflectionClass("rTorrentSettings"))->newInstanceWithoutConstructor();
$s->iVersion = 0x1018;
$s->apiVersion = 10;
$p = new ReflectionProperty("rTorrentSettings", "theSettings");
if (PHP_VERSION_ID < 80100) { $p->setAccessible(true); }
$p->setValue(null, $s);
require ' . var_export($dir . '/plugins/retrackers/action.php', true) . ';');
            $server = TestHttpServer::start($dir, [], [], $driver);
            try {
                $http = TestHttpServer::rawPost(
                    $server->port(),
                    '/action.php',
                    'suppress=1&tosuppress=saved',
                    'application/x-www-form-urlencoded',
                );
            } finally {
                $server->close();
            }
            $this->assertTrue(is_array($http) && isset($http['body']) && is_string($http['body']), 'HTTP response carries a body');
            $response = $http['body'];
            $this->assertTrue(
                preg_match('/^theWebUI\.retrackers = \{.*"suppress":1,/', $response) === 1,
                'The page gets what was saved: ' . $response,
            );
            $this->assertTrue(
                strpos($response, 'noty(theUILang.retrackersSuppressFailed + " (suppression-hook-install-failed)", \'error\');') !== false,
                'The action reports the classified apply failure: ' . $response,
            );
            $rawSaved = (string) @file_get_contents($dir . '/profile/settings/retrackers.dat');
            $this->assertTrue(
                strpos($rawSaved, 's:8:"suppress";i:1;') !== false
                    && strpos($rawSaved, 's:5:"saved";') !== false,
                'The form is saved first before apply fails.',
            );
            $log = (string) @file_get_contents($dir . '/app.log');
            $this->assertTrue(
                strpos($log, 'retrackers: suppression-hook-install-failed;') !== false,
                'The hook installation failure is logged: ' . $log,
            );
        } finally {
            TestTree::remove($dir);
        }
    }

    public function testStartupWithTheSettingNeverSwitchedOnHasNothingToApply()
    {
        $out = $this->runStartup(false);
        $this->assertTrue(preg_match('/theWebUI\.retrackers\s*=\s*\{/', $out) === 1, 'The plugin started: ' . $out);
        $this->assertTrue(strpos($out, 'showError("theUILang.retrackersSuppress') === false, 'Without the setting the lock is not needed.');
        $this->assertTrue(strpos($out, 'noty(theUILang.retrackersSuppress') === false, 'Without the setting no suppression notice is emitted.');
    }

    public function testPluginDeclaresEachPhpFileItsDaemonWorkerLoads()
    {
        require_once(dirname(__DIR__, 3) . '/php/plugininfo.php');
        $dir = dirname(__DIR__, 3) . '/plugins/retrackers';
        $info = PluginInfo::parse(file($dir . '/plugin.info'), ['rtorrent.php.error' => []]);
        $declared = $info['rtorrent.php.error'];
        $queue = ['update.php', 'dispatch.php'];
        $needed = [];
        while ($queue !== []) {
            $file = array_shift($queue);
            if (isset($needed[$file])) {
                continue;
            }
            $needed[$file] = true;
            $source = file_get_contents($dir . '/' . $file);
            if (preg_match_all(
                '/(?:__DIR__|dirname\(__FILE__\))\s*\.\s*[\'"]\/([A-Za-z0-9_.-]+\.php)[\'"]|require(?:_once)?\s*\(\s*[\'"]([A-Za-z0-9_.-]+\.php)[\'"]\s*\)/',
                $source,
                $matches,
            )) {
                foreach (array_merge($matches[1], $matches[2]) as $dep) {
                    if ($dep !== '' && is_file($dir . '/' . $dep) && !isset($needed[$dep])) {
                        $queue[] = $dep;
                    }
                }
            }
        }
        $needed = array_keys($needed);
        sort($needed);
        sort($declared);
        $this->assertSame($needed, $declared, 'rtorrent.php.error lists exactly the files the daemon entry points load');
    }

    private function runStartup($configured)
    {
        $dir = sys_get_temp_dir() . '/rutorrent-rt-form-' . bin2hex(random_bytes(8));
        mkdir($dir . '/profile/settings/retrackers-suppression.lock', 0700, true);
        mkdir($dir . '/plugins/retrackers', 0700, true);
        $root = dirname(__DIR__, 3);
        try {
            foreach (['init.php', 'retrackers.php', 'suppression.php', 'trackerurl.php'] as $file) {
                copy($root . '/plugins/retrackers/' . $file, $dir . '/plugins/retrackers/' . $file);
            }
            symlink($root . '/php', $dir . '/php');
            symlink($root . '/conf', $dir . '/conf');
            file_put_contents($dir . '/plugins/retrackers/update.php', '<?php
class RetrackersLifecycleRpcAdapter {}
function retrackersRunLifecycleInit($u, $s, $p, &$j, &$f, $a = null) { return true; }');
            file_put_contents($dir . '/plugins/retrackers/retryreset.php', '<?php
final class RetrackersRetryReset { public static function sessionNotice($a, $u) { return ""; } }');
            file_put_contents($dir . '/plugins/retrackers/applyexisting.php', '<?php
final class RetrackersApplyExisting { public static function sessionNotice($a, $u) { return ""; } }');
            if ($configured) {
                $data = 'O:11:"rRetrackers":4:{s:8:"suppress";i:1;s:10:"tosuppress";a:1:{i:0;s:5:"test.";}'
                    . 's:21:"suppressionConfigured";b:1;s:13:"suppressCheck";i:1;}';
                file_put_contents($dir . '/profile/settings/retrackers.dat', $data);
            }
            $driver = $dir . '/drive.php';
            file_put_contents($driver, '<?php
$_ENV["RU_PROFILE_PATH"] = ' . var_export($dir . '/profile', true) . ';
$_ENV["RU_LOG_FILE"] = ' . var_export($dir . '/app.log', true) . ';
$profileMask = 0700;
$rootPath = ' . var_export($dir, true) . ';
$jResult = "";
$plugin = ["name" => "retrackers"];
$pInfo = ["perms" => 0];
$theSettings = new class { public function registerPlugin($n, $p) {} };
require ' . var_export($dir . '/plugins/retrackers/init.php', true) . ';
echo $jResult;');
            $run = PhpProcess::run(array_merge(PhpProcess::sameIni(), [$driver]), ['timeout' => 10]);
            $this->assertTrue($run['code'] === 0 && $run['err'] === '', 'startup driver runs cleanly: ' . $run['err']);
            return $run['out'];
        } finally {
            TestTree::remove($dir);
        }
    }
}
