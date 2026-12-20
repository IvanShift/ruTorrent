<?php

require_once(__DIR__ . '/TestCase.php');
require_once(__DIR__ . '/PhpProcess.php');
require_once(__DIR__ . '/TestTree.php');
require_once(__DIR__ . '/GetpluginsHarness.php');

/**
 * What php/getplugins.php reports about the temp directory.
 *
 * Two of these checks are the ones the script already had: badTempPath, for a
 * directory the web server user cannot use, and badTempPath2, for one the
 * rTorrent user cannot reach. They are here because a harness that cannot
 * observe the diagnostics a script already sends cannot be trusted to observe
 * a new one.
 */
class GetpluginsTempPathTest extends TestCase
{
    private $harness = null;

    public function tearDown()
    {
        $this->release();
    }

    public function testTheScriptRunsAndItsDiagnosticsAreReadable()
    {
        $harness = $this->harness('runs');
        $output = $harness->run(['RU_TEMP_DIRECTORY' => $harness->directory('temp', 0700)]);
        $this->assertTrue(
            GetpluginsHarness::ran($output),
            'getplugins.php ran to the point of describing the install',
        );
        // With no rTorrent the script says so, which is a diagnostic reaching
        // the harness through the same path the temp directory ones take.
        $this->assertTrue(
            GetpluginsHarness::reported($output, 'badLinkTorTorrent'),
            'a run with no rTorrent reports badLinkTorTorrent',
        );
    }

    public function testATempDirectoryTheScriptCannotUseIsReported()
    {
        $harness = $this->harness('unusable');
        $absent = $harness->uncreatablePath('denied');
        $output = $harness->run(['RU_TEMP_DIRECTORY' => $absent]);
        $this->assertTrue(
            !is_dir($absent),
            'the configured temp directory is one the script could not create',
        );
        $this->assertTrue(
            GetpluginsHarness::reported($output, 'badTempPath'),
            'a temp directory that is not there is reported as badTempPath',
        );
    }

    public function testAUsableTempDirectoryIsNotReported()
    {
        $harness = $this->harness('usable');
        $output = $harness->run(['RU_TEMP_DIRECTORY' => $harness->directory('temp', 0700)]);
        $this->assertTrue(
            !GetpluginsHarness::reported($output, 'badTempPath'),
            'a temp directory the script can read and write is not reported',
        );
    }

    public function testATempDirectoryTheRtorrentUserCannotReachIsReported()
    {
        $harness = $this->harness('unreachable');
        $harness->withRtorrent(4242, '4242');
        $temp = $harness->directory('reachable/temp', 0700);
        $output = $harness->run(['RU_TEMP_DIRECTORY' => $temp]);
        $this->assertTrue(
            GetpluginsHarness::reported($output, 'badTempPath2'),
            'a temp directory closed to the rTorrent user is reported as badTempPath2',
        );
    }

    public function testATempDirectoryTheRtorrentUserCanReachIsNotReported()
    {
        $harness = $this->harness('reachable');
        $harness->withRtorrent(4242, '4242');
        // doesUserHave() asks about the directory and the one above it, so
        // both have to be open to a user who owns neither.
        $harness->directory('open', 0711);
        $temp = $harness->directory('open/temp', 0777);
        $output = $harness->run(['RU_TEMP_DIRECTORY' => $temp]);
        $this->assertTrue(
            !GetpluginsHarness::reported($output, 'badTempPath2'),
            'a temp directory open to the rTorrent user is not reported as badTempPath2',
        );
    }

    /**
     * Exercise auto-detection with a sticky, shared system temp directory.
     * In the local matrix leg /tmp is read-only, so give the child an
     * equivalent writable TMPDIR or it will fall back to the profile.
     */
    public function testTheDirectoryADefaultInstallPicksIsNotReported()
    {
        $harness = $this->harness('picked');
        $inherited = getenv('TMPDIR');
        $system = is_writable('/tmp') ? '/tmp' : $harness->directory('shared', 01777);
        putenv($system === '/tmp' ? 'TMPDIR' : 'TMPDIR=' . $system);
        try {
            $output = $harness->run(['RU_TEMP_DIRECTORY' => null]);
        } finally {
            putenv($inherited === false ? 'TMPDIR' : 'TMPDIR=' . $inherited);
        }
        $this->assertEquals(
            01777,
            fileperms($system) & 07777,
            'the system temp directory is sticky and world-writable',
        );
        $this->assertTrue(
            !GetpluginsHarness::reported($output, 'badTempPath'),
            'the detected temp directory is usable',
        );
        $this->assertTrue(
            !GetpluginsHarness::reported($output, 'worldWritableTempPath'),
            'the directory a default install picks is not reported',
        );
    }

    public function testAWorldWritableTempDirectoryWithTheStickyBitIsNotReported()
    {
        $harness = $this->harness('sticky');
        $temp = $harness->directory('temp', 01777);
        $output = $harness->run(['RU_TEMP_DIRECTORY' => $temp]);
        $this->assertTrue(
            !GetpluginsHarness::reported($output, 'worldWritableTempPath'),
            'a world-writable temp directory with the sticky bit is not reported',
        );
    }

    /**
     * Without the sticky bit any user on the box may rename or delete another
     * user's file in the directory, which is the whole of what the sticky bit
     * on a shared temp directory prevents.
     */
    public function testAWorldWritableTempDirectoryWithoutTheStickyBitIsReported()
    {
        $harness = $this->harness('wide');
        $temp = $harness->directory('temp', 0777);
        $output = $harness->run(['RU_TEMP_DIRECTORY' => $temp]);
        $this->assertTrue(
            GetpluginsHarness::reported($output, 'worldWritableTempPath'),
            'a world-writable temp directory without the sticky bit is reported',
        );
    }

    public function testATempDirectoryOnlyItsOwnerCanWriteIsNotReported()
    {
        $harness = $this->harness('narrow');
        $temp = $harness->directory('temp', 0700);
        $output = $harness->run(['RU_TEMP_DIRECTORY' => $temp]);
        $this->assertTrue(
            !GetpluginsHarness::reported($output, 'worldWritableTempPath'),
            'a temp directory at 0700 is not reported',
        );
    }

    public function testATempDirectoryItsGroupCanReadIsNotReported()
    {
        $harness = $this->harness('group');
        $temp = $harness->directory('temp', 0750);
        $output = $harness->run(['RU_TEMP_DIRECTORY' => $temp]);
        $this->assertTrue(
            !GetpluginsHarness::reported($output, 'worldWritableTempPath'),
            'a temp directory at 0750 is not reported',
        );
    }

    /**
     * There is no directory to judge, so the run says only that: the mode
     * check must not invent a second complaint out of a failed stat.
     */
    public function testATempDirectoryThatIsNotThereIsReportedOnlyAsMissing()
    {
        $harness = $this->harness('absent');
        $absent = $harness->uncreatablePath('denied');
        $output = $harness->run(['RU_TEMP_DIRECTORY' => $absent]);
        $this->assertTrue(
            GetpluginsHarness::reported($output, 'badTempPath'),
            'a temp directory that is not there is still reported as badTempPath',
        );
        $this->assertTrue(
            !GetpluginsHarness::reported($output, 'worldWritableTempPath'),
            'and is not also reported as world-writable',
        );
    }

    public function testUnsearchableTempUploadsAndSettingsDirectoriesAreReported()
    {
        $harness = $this->harness('unsearchable');
        $temp = $harness->directory('temp', 0600);
        $uploads = $harness->directory('profile/torrents', 0600);
        $settings = $harness->directory('profile/settings', 0600);
        clearstatcache(true);
        if (@is_executable($temp) || @is_executable($uploads) || @is_executable($settings)) {
            $this->assertTrue(true, 'skipped: this process still searches a 0600 directory (running as root)');
            return;
        }
        // Run getplugins.php from a private runtime copy so RU_PROFILE_MASK=0600
        // cannot chmod test.sh or plugin scripts inside the shared suite tree.
        $app = $harness->path('app');
        TestTree::copyRuntime(dirname(__DIR__, 2), $app);
        mkdir($app . '/plugins', 0700);
        $daemon = new FakeRtorrentDaemon(
            new GetpluginsRtorrentResponder(1000, '1000 1001', '/home/rtorrent', null, null),
            $harness->path('calls.log'),
            false,
            [__DIR__ . '/GetpluginsRtorrentResponder.php'],
        );
        try {
            $script = $harness->path('run-unsearchable.php');
            file_put_contents(
                $script,
                "<?php\n"
                . '$_SERVER = array_merge($_SERVER, ' . var_export([
                    'REQUEST_METHOD' => 'GET', 'REQUEST_SCHEME' => 'http',
                    'HTTP_HOST' => 'localhost', 'HTTP_ORIGIN' => 'http://localhost',
                    'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
                    'HTTP_SEC_FETCH_SITE' => 'same-origin'], true) . ");\n"
                . 'chdir(' . var_export($app . '/php', true) . ");\n"
                . 'require("getplugins.php");' . "\n",
            );
            $run = PhpProcess::run(
                array_merge(PhpProcess::sameIni(), ['-d', 'display_errors=0', $script]),
                ['env' => [
                    'RU_PROFILE_PATH' => $harness->path('profile'),
                    'RU_LOG_FILE' => $harness->path('errors.log'),
                    'RU_SCGI_HOST' => '127.0.0.1',
                    'RU_SCGI_PORT' => (string) $daemon->port(),
                    'RU_TEMP_DIRECTORY' => $temp,
                    'RU_PROFILE_MASK' => '0600',
                ]],
            );
            $this->assertSame(0, $run['code'], 'getplugins.php exited cleanly: ' . $run['err']);
            $output = $run['out'];
            $this->assertTrue(
                GetpluginsHarness::ran($output),
                'getplugins.php ran to the point of describing the install',
            );
            $this->assertTrue(
                GetpluginsHarness::reported($output, 'badTempPath'),
                'a 0600 temp directory is reported as badTempPath',
            );
            $this->assertTrue(
                GetpluginsHarness::reported($output, 'badUploadsPath'),
                'a 0600 uploads directory is reported as badUploadsPath',
            );
            $this->assertTrue(
                GetpluginsHarness::reported($output, 'badSettingsPath'),
                'a 0600 settings directory is reported as badSettingsPath',
            );
        } finally {
            $daemon->stop();
        }
    }

    public function testInitpluginsStopsOnUnsearchableTempDirectory()
    {
        $harness = $this->harness('init-unsearchable');
        $temp = $harness->directory('temp', 0600);
        clearstatcache(true);
        if (@is_executable($temp)) {
            $this->assertTrue(true, 'skipped: this process still searches a 0600 directory (running as root)');
            return;
        }
        $app = $harness->path('app');
        TestTree::copyRuntime(dirname(__DIR__, 2), $app);
        mkdir($app . '/plugins', 0700);
        $daemon = new FakeRtorrentDaemon(
            new GetpluginsRtorrentResponder(1000, '1000 1001', '/home/rtorrent', null, null),
            $harness->path('init-calls.log'),
            false,
            [__DIR__ . '/GetpluginsRtorrentResponder.php'],
        );
        try {
            $run = PhpProcess::run(
                array_merge(PhpProcess::sameIni(), [
                    '-d', 'display_errors=0',
                    $app . '/php/initplugins.php',
                ]),
                ['env' => [
                    'RU_PROFILE_PATH' => $harness->path('profile'),
                    'RU_LOG_FILE' => $harness->path('init-errors.log'),
                    'RU_SCGI_HOST' => '127.0.0.1',
                    'RU_SCGI_PORT' => (string) $daemon->port(),
                    'RU_TEMP_DIRECTORY' => $temp,
                ]],
            );
            $this->assertSame(0, $run['code'], 'initplugins.php exited cleanly: ' . $run['err']);
            $calls = is_file($harness->path('init-calls.log'))
                ? trim((string) file_get_contents($harness->path('init-calls.log')))
                : '';
            $this->assertSame(
                '',
                $calls,
                'initplugins.php stops before contacting rTorrent when the temp directory is 0600',
            );
        } finally {
            $daemon->stop();
        }
    }

    public function testInitpluginsFallbackWhenIsExecutableIsDisabled()
    {
        $harness = $this->harness('init-no-isexec');
        $good = $harness->directory('good-temp', 0700);
        $locked = $harness->directory('locked-temp', 0600);
        clearstatcache(true);
        $isRoot = @is_executable($locked);
        $app = $harness->path('app');
        TestTree::copyRuntime(dirname(__DIR__, 2), $app);
        mkdir($app . '/plugins', 0700);
        $daemon = new FakeRtorrentDaemon(
            new GetpluginsRtorrentResponder(1000, '1000 1001', '/home/rtorrent', null, null),
            $harness->path('init-good-calls.log'),
            false,
            [__DIR__ . '/GetpluginsRtorrentResponder.php'],
        );
        try {
            $run = PhpProcess::run(
                array_merge(PhpProcess::sameIni(), [
                    '-d', 'display_errors=0',
                    '-d', 'disable_functions=is_executable',
                    $app . '/php/initplugins.php',
                ]),
                ['env' => [
                    'RU_PROFILE_PATH' => $harness->path('profile'),
                    'RU_LOG_FILE' => $harness->path('init-good-errors.log'),
                    'RU_SCGI_HOST' => '127.0.0.1',
                    'RU_SCGI_PORT' => (string) $daemon->port(),
                    'RU_TEMP_DIRECTORY' => $good,
                ]],
            );
            $this->assertSame(0, $run['code'], 'initplugins.php with disabled is_executable exited cleanly: ' . $run['err']);
            $calls = is_file($harness->path('init-good-calls.log'))
                ? trim((string) file_get_contents($harness->path('init-good-calls.log')))
                : '';
            if (PHP_ZTS) {
                $this->assertSame(
                    '',
                    $calls,
                    'on ZTS without is_executable initplugins.php fails closed before contacting rTorrent',
                );
            } else {
                $this->assertTrue(
                    $calls !== '',
                    'on NTS without is_executable initplugins.php keeps /. fallback and reaches rTorrent',
                );
            }
        } finally {
            $daemon->stop();
        }
        if (!$isRoot && !PHP_ZTS) {
            $daemon2 = new FakeRtorrentDaemon(
                new GetpluginsRtorrentResponder(1000, '1000 1001', '/home/rtorrent', null, null),
                $harness->path('init-locked-calls.log'),
                false,
                [__DIR__ . '/GetpluginsRtorrentResponder.php'],
            );
            try {
                $run2 = PhpProcess::run(
                    array_merge(PhpProcess::sameIni(), [
                        '-d', 'display_errors=0',
                        '-d', 'disable_functions=is_executable',
                        $app . '/php/initplugins.php',
                    ]),
                    ['env' => [
                        'RU_PROFILE_PATH' => $harness->path('profile'),
                        'RU_LOG_FILE' => $harness->path('init-locked-errors.log'),
                        'RU_SCGI_HOST' => '127.0.0.1',
                        'RU_SCGI_PORT' => (string) $daemon2->port(),
                        'RU_TEMP_DIRECTORY' => $locked,
                    ]],
                );
                $this->assertSame(0, $run2['code'], 'initplugins.php on 0600 temp without is_executable exited cleanly: ' . $run2['err']);
                $calls2 = is_file($harness->path('init-locked-calls.log'))
                    ? trim((string) file_get_contents($harness->path('init-locked-calls.log')))
                    : '';
                $this->assertSame(
                    '',
                    $calls2,
                    'on NTS without is_executable the /. fallback still stops initplugins.php on a 0600 temp dir',
                );
            } finally {
                $daemon2->stop();
            }
        }
    }

    private function release()
    {
        if ($this->harness !== null) {
            $this->harness->release();
            $this->harness = null;
        }
    }

    private function harness($name)
    {
        $this->release();
        $this->harness = new GetpluginsHarness($name);
        return $this->harness;
    }
}
