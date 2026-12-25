<?php

require_once __DIR__ . '/ClaimParserFixture.php';
require_once __DIR__ . '/../../php/TestCase.php';
require_once __DIR__ . '/../../php/PluginEntryDriver.php';
require_once __DIR__ . '/../../../plugins/rutracker_check/runstate.php';

class ClaimRecoveryFaultTest extends TestCase
{
    private const HASH = '0123456789ABCDEF0123456789ABCDEF01234567';
    private const DETAIL = 'stop claim: checker ownership is active';

    public function testSetDirWorkerKeepsTheClaimDiagnosis()
    {
        $admission = [DATADIR_CLAIM_METHODS, array_fill(0, 1 + count(RuTrackerAtomicOwnership::ownershipKeys()), '')];
        $this->checkWorker('setdir.php', array_merge($admission, [
            FakeRtorrentDaemon::fault(self::DETAIL),
        ]), 'daemon-claim-unconfirmed', false, false);
        $this->checkWorker('setdir.php', array_merge($admission, [
            ['absent'], [1, 'local-1', '/old'], ['absent'], FakeRtorrentDaemon::fault(self::DETAIL),
            ['active|token:1|1|1|1|local-1'], [self::HASH],
        ]), 'daemon-d-stop_close_claim-unconfirmed', false, true);
    }

    public function testBothRecoveryModesKeepConfirmedCancellationAndHeldClaimDistinct()
    {
        foreach ([false, true] as $exact) {
            $this->checkWorker('recover.php', [
                ['absent'], FakeRtorrentDaemon::fault(self::DETAIL), ['absent'],
            ], 'daemon-claim-refused', $exact, false);
            $this->checkWorker('recover.php', [
                ['active|token:1|1|1|1|local-1'], FakeRtorrentDaemon::fault(self::DETAIL),
            ], 'daemon-d-stop_close_claim-unconfirmed', $exact, true);
            foreach ([['active|truncated'], FakeRtorrentDaemon::raw('')] as $readback) {
                $this->checkWorker('recover.php', [
                    ['absent'], FakeRtorrentDaemon::fault(self::DETAIL), $readback, [self::HASH],
                ], 'daemon-d-stop_close_claim-unconfirmed', $exact, true, false);
            }
        }
    }

    private function checkWorker($entry, $steps, $reason, $exact, $held, $active = true)
    {
        $base = sys_get_temp_dir() . '/claim-' . bin2hex(random_bytes(5));
        mkdir($base, 0700);
        $daemon = null;
        try {
            $daemon = new FakeRtorrentDaemon(array_merge($steps, [['/old'], [0, 0], [0], ['/old'], [0, 0], [0]]), $base . '/calls');
            $script = 'plugins/datadir/' . $entry;
            $path = realpath(dirname(__DIR__, 3) . '/' . $script);
            $args = [$entry, self::HASH, $base . '/dst', '1', '0', '0', 'tester'];
            $seed = '';
            if ($entry === 'recover.php') {
                $args = $exact ? [$entry, '--retry', self::HASH, 'tester'] : [$entry, 'tester'];
                $seed = <<<'SEED'
chdir(dirname($_SERVER['SCRIPT_FILENAME']));
require_once './util_setdir.php';
DataDirMoveJob::create(rtDataDirJournal(), [
    'hash' => $hash,
    'directory' => '/new', 'previous_directory' => '/old', 'local_id' => 'local-1',
    'source' => '', 'destination' => '', 'files' => [], 'add' => true, 'move' => false,
], 'rtDataDirClaimRpc', 'rtDataDirMoveNoReplace', 'rtDataDirTorrentPresence');
SEED;
            }
            [$exit, $out, $err] = PluginEntryDriver::run($base, $daemon->port(), $script, [
                'user' => 'tester',
                'before' => '$_SERVER["SCRIPT_FILENAME"] = ' . var_export($path, true)
                    . '; $hash = ' . var_export(self::HASH, true) . '; $argv = ' . var_export($args, true) . ';' . $seed,
            ]);
            $description = $reason . ': ' . self::DETAIL;
            $this->assertSame((int) ($entry === 'recover.php' && $held), $exit, $entry . ' status: ' . $out . $err);
            $this->assertSame($held, is_file($base . '/profile/settings/datadir-jobs/tester/' . self::HASH . '.json'), 'journal disposition');
            $this->assertTrue(
                substr_count((string) @file_get_contents($base . '/application.log'), $description) === 1,
                $entry . ' logs the daemon reason once',
            );
            if ($exact) {
                $this->assertTrue(strpos($held ? $err : $out, $description) !== false, 'retry output explains the failure');
            }
            $written = preg_grep('/x-datadir-outcome/', $daemon->bodies());
            $this->assertSame(1, count($written), 'one notice reaches the download');
            $this->assertTrue(strpos((string) reset($written), $description) !== false, 'the notice explains the refusal');
            if ($held) {
                $consequence = $active ? 'claim-retained-start-and-move-blocked' : 'job-retained-move-blocked';
                $this->assertTrue(strpos((string) reset($written), $consequence) !== false, 'last confirmed state');
            }
        } finally {
            if ($daemon !== null) {
                $daemon->stop();
            }
            PluginEntryDriver::removeTree($base);
        }
    }
}
