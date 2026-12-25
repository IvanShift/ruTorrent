<?php

require_once __DIR__ . '/../../php/TestCase.php';
require_once __DIR__ . '/../../php/PhpProcess.php';
require_once __DIR__ . '/../../php/PluginEntryDriver.php';
require_once __DIR__ . '/../../../plugins/rutracker_check/runstate.php';
require_once __DIR__ . '/ClaimParserFixture.php';

class MoveDestinationTest extends TestCase
{
    use ClaimParserFixture;

    public const HASH = '0123456789ABCDEF0123456789ABCDEF01234567';
    private $base;
    private $daemon;

    public function setUp()
    {
        $this->base = sys_get_temp_dir() . '/move-destination-' . bin2hex(random_bytes(5));
        mkdir($this->base . '/src/name', 0700, true);
    }

    public function tearDown()
    {
        if ($this->daemon !== null) {
            $this->daemon->stop();
        }
        PluginEntryDriver::removeTree($this->base);
    }

    public function testProtectedMoveRollsBackTheRequestedTargetAndTheTorrentDirectory()
    {
        $source = $this->base . '/src/name';
        mkdir($this->base . '/physical', 0700);
        symlink('physical', $this->base . '/alias');
        file_put_contents($source . '/file', 'original');
        chmod($source . '/file', 0600);
        $inode = fileinode($source . '/file');
        $claim = 'token:1|1|1|1|local-1';
        $result = $this->claimDrive(
            [
                array_fill(0, 1 + count(RuTrackerAtomicOwnership::ownershipKeys()), ''),
                ['absent'], [1, 'local-1', $source], ['name', 1],
                [1, $source, $source, 'file', 1], ['file'],
                ['absent'], [$claim], [$source],
                FakeRtorrentDaemon::fault("Download directory is protected: '/private'.", -500), [$source],
                [1], ['done|S|' . $claim], [1],
            ],
            '$hash = ' . var_export(self::HASH, true) . ';' . <<<'PHP'
$topDirectory = dirname($_ENV['RU_PROFILE_PATH']) . '/';
$target = $topDirectory . 'alias/inbox';
$failure = rtDataDirRequestRefusal($hash, $target);
$applied = $failure === '' && rtDataDirApplyLocked($hash, $target, true, true, false, false, false, $failure);
echo json_encode([$applied, $failure, $target]);
PHP,
        );
        $target = $this->base . '/physical/inbox';
        $this->assertSame([false, 'directory-protected', $target], $result['answer'], $result['output']);
        $this->assertTrue(in_array('d.directory.set_if_stop_close_claim', $result['calls'], true), 'reached setter');
        $this->assertTrue(in_array('d.ack_stop_close_claim', $result['calls'], true), 'claim released');
        clearstatcache();
        $this->assertSame($inode, @fileinode($source . '/file'), 'original inode restored');
        $this->assertSame(1, @stat($source . '/file')['nlink'] ?? null, 'no witness remains');
        $this->assertSame(false, file_exists($target), 'both new directories removed');
        $this->assertTrue(is_link($this->base . '/alias') && is_dir($this->base . '/physical'), 'existing alias intact');
    }
}
