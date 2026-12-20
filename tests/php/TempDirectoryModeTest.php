<?php

require_once(__DIR__ . '/TestCase.php');
require_once(__DIR__ . '/PhpProcess.php');
require_once(__DIR__ . '/../../php/utility/fileutil.php');

class TempDirectoryModeTest extends TestCase
{
    private $root;
    private $umask;

    // The fixtures mkdir() outside makeDirectory(), which masks nothing of
    // its own, so what these cases read back is the mode the runner's umask
    // allows. Choose one rather than inherit it.
    public function setUp()
    {
        $this->umask = umask(0022);
        $this->root = sys_get_temp_dir() . '/rutorrent-temp-mode-' . getmypid();
        @mkdir($this->root, 0700);
    }

    public function tearDown()
    {
        global $tempDirectory, $tempDirectory_init_done, $profileMask;
        $tempDirectory = null;
        $tempDirectory_init_done = false;
        $profileMask = 0777;
        foreach (glob($this->root . '/*') ?: [] as $path) {
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                foreach (glob($path . '/*') ?: [] as $entry) {
                    @unlink($entry);
                }
                @rmdir($path);
            }
        }
        @rmdir($this->root);
        umask($this->umask);
    }

    public function testExistingCustomTempDirectoryKeepsItsProtectedMode()
    {
        global $tempDirectory, $tempDirectory_init_done, $profileMask;
        $path = $this->root . '/existing';
        mkdir($path, 0700);
        file_put_contents($path . '/keep', 'old');
        $tempDirectory = $path;
        $tempDirectory_init_done = false;
        $profileMask = 0777;
        $this->assertEquals($path . '/', FileUtil::getTempDirectory());
        $this->assertEquals(
            0700,
            $this->mode($path),
            'selecting an existing custom temp path must not reopen its mode',
        );
        $this->assertEquals('old', file_get_contents($path . '/keep'));
    }

    public function testSymlinkAliasToExistingCustomTempDoesNotRemodeTarget()
    {
        global $tempDirectory, $tempDirectory_init_done, $profileMask;
        $target = $this->root . '/target';
        $alias = $this->root . '/alias';
        mkdir($target, 0700);
        symlink($target, $alias);
        $tempDirectory = $alias;
        $tempDirectory_init_done = false;
        $profileMask = 0777;
        $this->assertEquals($alias . '/', FileUtil::getTempDirectory());
        $this->assertEquals(
            0700,
            $this->mode($target),
            'selecting a symlink alias must not reopen the existing target',
        );
    }

    public function testMissingCustomTempDirectoryIsCreatedWithProfileMask()
    {
        global $tempDirectory, $tempDirectory_init_done, $profileMask;
        $path = $this->root . '/new';
        $tempDirectory = $path;
        $tempDirectory_init_done = false;
        $profileMask = 0750;
        $this->assertEquals($path . '/', FileUtil::getTempDirectory());
        $this->assertEquals(
            0750,
            $this->mode($path),
            'a missing selected temp path still uses the configured mask',
        );
    }

    public function testAutoDetectSkipsUnsearchableTempDirectory()
    {
        $locked = $this->root . '/locked-temp';
        mkdir($locked, 0700);
        chmod($locked, 0600);
        try {
            clearstatcache(true);
            if (@is_executable($locked)) {
                $this->assertTrue(true, 'skipped: this process still searches a 0600 directory (running as root)');
                return;
            }
            $code = 'require_once ' . var_export(__DIR__ . '/../../php/utility/fileutil.php', true) . ';'
                . '$tempDirectory = ""; $tempDirectory_init_done = false;'
                . 'echo FileUtil::getTempDirectory();';
            $run = PhpProcess::run(array_merge(PhpProcess::sameIni(), [
                '-d', 'upload_tmp_dir=' . $locked,
                '-r', $code,
            ]));
            $this->assertSame(0, $run['code'], 'auto-detect child exited cleanly: ' . $run['err']);
            $this->assertTrue(
                $run['out'] !== $locked . '/',
                'auto-detection must not pick an unsearchable 0600 temp directory: picked=' . $run['out'],
            );
        } finally {
            @chmod($locked, 0700);
        }
    }

    public function testSearchableDirectoryFallbackWhenIsExecutableIsDisabled()
    {
        $good = $this->root . '/good-temp';
        $locked = $this->root . '/locked-fallback';
        mkdir($good, 0700);
        mkdir($locked, 0700);
        chmod($locked, 0600);
        $isRoot = @is_executable($locked);
        try {
            $code = 'require_once ' . var_export(__DIR__ . '/../../php/utility/fileutil.php', true) . ';'
                . 'require_once ' . var_export(__DIR__ . '/../../plugins/erasedata/filesystem.php', true) . ';'
                . '$tempDirectory = ""; $tempDirectory_init_done = false;'
                . 'echo json_encode(['
                . '"fu_good" => FileUtil::isSearchableDirectory($argv[1]),'
                . '"fu_locked" => FileUtil::isSearchableDirectory($argv[2]),'
                . '"ed_good" => erasedataDirectoryLookupsAnswer($argv[1]),'
                . '"ed_locked" => erasedataDirectoryLookupsAnswer($argv[2]),'
                . '"picked" => FileUtil::getTempDirectory(),'
                . ']);';
            $run = PhpProcess::run(array_merge(PhpProcess::sameIni(), [
                '-d', 'disable_functions=is_executable',
                '-d', 'upload_tmp_dir=' . $good,
                '-r', $code, '--', $good, $locked,
            ]));
            $this->assertSame(0, $run['code'], 'disable_functions=is_executable child exited cleanly: ' . $run['err']);
            $data = json_decode($run['out'], true);
            $this->assertTrue(is_array($data), 'child printed JSON: ' . $run['out']);
            if (!is_array($data)) {
                return;
            }
            if (PHP_ZTS) {
                $this->assertSame(false, $data['fu_good'], 'ZTS FileUtil fails closed without is_executable');
                $this->assertSame(false, $data['fu_locked'], 'ZTS FileUtil rejects 0600 without is_executable');
                $this->assertSame(false, $data['ed_good'], 'ZTS erasedata fails closed without is_executable');
                $this->assertSame(false, $data['ed_locked'], 'ZTS erasedata rejects 0600 without is_executable');
            } else {
                $this->assertSame(true, $data['fu_good'], 'NTS FileUtil keeps /. fallback for healthy 0700 dir');
                $this->assertSame(true, $data['ed_good'], 'NTS erasedata keeps /. fallback for healthy 0700 dir');
                $this->assertSame($good . '/', $data['picked'], 'NTS getTempDirectory picks healthy dir without is_executable');
                if (!$isRoot) {
                    $this->assertSame(false, $data['fu_locked'], 'NTS FileUtil /. fallback still rejects 0600 dir');
                    $this->assertSame(false, $data['ed_locked'], 'NTS erasedata /. fallback still rejects 0600 dir');
                }
            }
        } finally {
            @chmod($locked, 0700);
        }
    }

    private function mode($path)
    {
        clearstatcache(true, $path);
        return(fileperms($path) & 07777);
    }
}
