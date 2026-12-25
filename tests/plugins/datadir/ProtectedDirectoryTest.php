<?php

require_once __DIR__ . '/../../php/TestCase.php';
require_once __DIR__ . '/../../php/PhpProcess.php';
require_once __DIR__ . '/../../php/PluginEntryDriver.php';
require_once __DIR__ . '/ClaimParserFixture.php';

class ProtectedDirectoryTest extends TestCase
{
    use ClaimParserFixture;

    private const HASH = '0123456789ABCDEF0123456789ABCDEF01234567';
    private const CLAIM = 'token:1|1|1|1|local-1';
    private const FAULT = "Download directory is protected: '/private'.";
    private const CLAIM_INACTIVE = 'directory-protected-rollback-claim-inactive';
    private const DIRECTORY_CHANGED = 'directory-protected-rollback-directory-changed';
    private const SETTER_UNCONFIRMED = 'daemon-d-directory-base-set_if_stop_close_claim-unconfirmed';
    private $base;
    private $daemon;
    private $job;
    private $inodes;

    public function setUp()
    {
        $this->base = sys_get_temp_dir() . '/protected-' . bin2hex(random_bytes(5));
        $this->job = $this->base . '/profile/settings/datadir-jobs/tester/' . self::HASH . '.json';
        mkdir($this->base . '/src', 0700, true);
        $this->inodes = [];
        $this->addFiles(['a', 'b']);
    }

    public function tearDown()
    {
        if ($this->daemon !== null) {
            $this->daemon->stop();
        }
        PluginEntryDriver::removeTree($this->base);
    }

    public function testProtectedBaseRestoresPayloadAndStart()
    {
        $this->checkSetter(true, 'd.directory.base.set_if_stop_close_claim');
    }

    public function testMetadataOnlyChangeAlsoReleasesTheClaim()
    {
        $this->checkSetter(false, 'd.directory.set_if_stop_close_claim');
    }

    public function testARecoveredAcknowledgementRetainsTheRefusal()
    {
        $result = $this->refusedMove([[1], ['done|S|' . self::CLAIM], FakeRtorrentDaemon::fault('ack failed')]);
        $this->assertSame(false, $result['answer'], 'retry the acknowledgement');
        $this->assertSame(false, file_exists($this->job . '.move'), 'payload receipt retired');
        $retry = $this->recover([['absent']]);
        $this->assertSame(true, $retry['answer'], 'acknowledged on recovery');
        $this->assertTrue(strpos($retry['notice'], 'move refused: directory-protected') !== false, 'original refusal');
        $this->assertSame(false, file_exists($this->job), 'job retired');
    }

    public function testAStaleSessionCannotRestartAtADifferentDirectoryAfterRollback()
    {
        $result = $this->refusedMove([FakeRtorrentDaemon::fault('start failed')]);
        $this->assertSame(false, $result['answer'], 'start still pending');
        $this->assertSame(false, file_exists($this->job . '.move'), 'rollback complete');
        $this->checkHeld($this->recover([
            ['active|' . self::CLAIM], [self::CLAIM], ['/stale'],
        ]), 'cancel-pending', self::DIRECTORY_CHANGED);
        $this->checkCancelled($this->recover([
            ['active|' . self::CLAIM], [self::CLAIM], ['/old'], [1], ['done|S|' . self::CLAIM], [1],
        ]));
    }

    public function testCompletedCancellationDoesNotNeedAnActiveClaimOrAnotherStart()
    {
        $finished = ['done|S|' . self::CLAIM];
        $result = $this->refusedMove([[1], FakeRtorrentDaemon::fault('state unavailable')]);
        $this->assertSame(false, $result['answer'], 'finish result not yet confirmed');
        $terminal = ['terminal|S|' . self::CLAIM];
        $retry = $this->recover([$terminal, $terminal, [1], $terminal]);
        $this->checkHeld($retry, 'cancel-pending', 'unmoved-done-unconfirmed', false);
        $retry = $this->recover([$finished, $finished, [1]]);
        $this->assertSame(true, $retry['answer'], 'done acknowledged');
        $this->assertTrue(strpos($retry['notice'], 'move refused: directory-protected') !== false, 'retained refusal');
        $this->assertSame(false, in_array('d.start_if_stop_close_claim', $retry['calls'], true), 'already restored');
    }

    public function testLostSetterReplyKeepsThePublishedFilesAndTheClaim()
    {
        $result = $this->recover([
            ['absent'], [self::CLAIM], ['/old'], FakeRtorrentDaemon::raw(''),
        ], true);
        $this->checkHeld($result, 'setter-pending', self::SETTER_UNCONFIRMED);
        $this->assertSame(false, strpos($result['notice'], 'directory-protected'), 'no inferred protection fault');
        foreach ($this->inodes as $name => $ino) {
            $this->assertSame($ino, @fileinode($this->base . '/dst/' . $name), 'keep the published inode');
            $this->assertSame(false, file_exists($this->base . '/src/' . $name), 'no reverse move');
        }
    }

    public function testAnUncertainOrAlreadyAppliedSetterNeverReversesTheMove()
    {
        $this->checkHeld($this->recover([
            ['absent'], [self::CLAIM], ['/old'], FakeRtorrentDaemon::fault('other', -500),
        ], true), 'setter-pending', self::SETTER_UNCONFIRMED . ': rpc-fault');
        $this->checkHeld($this->recover([
            ['active|' . self::CLAIM], [self::CLAIM], FakeRtorrentDaemon::fault(self::FAULT, -500),
            FakeRtorrentDaemon::fault('other'),
        ]), 'setter-pending', 'directory-protected-daemon-d-directory-unconfirmed: rpc-fault');
        $this->checkHeld($this->recover([
            ['active|' . self::CLAIM], [self::CLAIM], FakeRtorrentDaemon::fault(self::FAULT, -500), ['/new'],
        ]), 'setter-pending', self::DIRECTORY_CHANGED);
        $this->assertSame($this->inodes['a'], @fileinode($this->base . '/dst/a'), 'keep published payload');
    }

    public function testAnInterruptedMoveNeverStartsOverWithoutItsReceipt()
    {
        $this->leaveSetterPending();
        rename($this->job . '.move', $this->base . '/saved');
        $this->checkHeld($this->recover([
            ['active|' . self::CLAIM], [self::CLAIM],
        ]), 'setter-pending', 'setter-without-payload-receipt');
    }

    public function testRollbackRechecksTheClaimAndReceiptBeforeTouchingFiles()
    {
        $this->leaveSetterPending();
        $job = json_decode(file_get_contents($this->job), true);
        $receipt = json_decode(file_get_contents($this->job . '.move'), true);
        $job['phase'] = 'rollback-pending';
        $active = [['active|' . self::CLAIM], [self::CLAIM]];
        $mismatch = 'directory-protected-rollback-receipt-mismatch';
        foreach ([
            [['previous_directory' => '/old\\name'], [], $active, 'directory-protected-rollback-paths-ambiguous'],
            [['move' => false], [], $active, 'directory-protected-rollback-move-mismatch'],
            [[], [], array_merge($active, [['/new']]), self::DIRECTORY_CHANGED],
            [['job' => str_repeat('d', 32)], [], null, $mismatch],
            [[], ['hash' => str_repeat('D', 40)], null, $mismatch],
            [['source' => $this->base], [], null, $mismatch],
            [['destination' => $this->base], [], null, $mismatch],
            [['files' => ['a', 'b', 'extra']], [], null, $mismatch],
            [['files' => ['b', 'a']], [], null, $mismatch],
            [[], ['phase' => 'ready'], null, $mismatch],
        ] as [$jobChange, $receiptChange, $steps, $reason]) {
            file_put_contents($this->job, json_encode(array_replace($job, $jobChange)));
            file_put_contents($this->job . '.move', json_encode(array_replace($receipt, $receiptChange)));
            $this->checkHeld($this->recover($steps ?? array_merge($active, [['/old']])), 'rollback-pending', $reason);
            $this->assertSame($this->inodes['a'], @fileinode($this->base . '/dst/a'), 'no reverse rename');
        }
        file_put_contents($this->job, json_encode($job));
        rename($this->job . '.move', $this->base . '/saved');
        $this->checkHeld($this->recover($active), 'rollback-pending', 'directory-protected-rollback-move-mismatch');
        $job['move'] = false;
        file_put_contents($this->job, json_encode($job));
        $this->checkHeld($this->recover($active), 'rollback-pending', 'directory-protected-rollback-move-mismatch');
    }

    public function testInactiveClaimCanRetireOnlyAfterEveryOriginalIsBack()
    {
        $this->leaveRollbackPending();
        $done = ['done|S|' . self::CLAIM];
        $confirmed = [$done, ['/old'], ['local-1']];
        $src = $this->base . '/src/';
        $dst = $this->base . '/dst/';
        foreach ($this->inodes as $name => $ino) {
            $result = $this->recover($confirmed);
            $this->checkHeld($result, 'rollback-pending', self::CLAIM_INACTIVE, false);
            $this->assertSame(false, in_array('d.stop_close_claim', $result['calls'], true), 'no new claim');
            $this->assertSame($ino, @fileinode($dst . $name), 'no reverse rename without an active claim');
            $this->assertSame(false, file_exists($src . $name), 'no new payload name');
            rename($dst . $name, $src . $name);
        }
        $this->checkHeld($this->recover([$done, ['/other']]), 'rollback-pending', self::DIRECTORY_CHANGED, false);
        $this->checkHeld($this->recover([$done, ['/old'], ['other']]), 'rollback-pending', 'torrent-generation-changed', false);
        $result = $this->recover([$done, ['/old'], FakeRtorrentDaemon::raw('')]);
        $this->checkHeld($result, 'rollback-pending', 'daemon-d-local_id-unconfirmed', false);
        rename($src . 'a', $src . 'aside');
        file_put_contents($src . 'a', 'a');
        $this->checkHeld($this->recover($confirmed), 'rollback-pending', 'directory-protected-rollback-occupied-destination', false);
        $this->assertSame(2, stat($src . 'aside')['nlink'], 'witness and original still linked');
        rename($src . 'aside', $src . 'a');
        $this->checkCancelled($this->recover(array_merge($confirmed, [$done, [1]])), false);
    }

    public function testInactiveTerminalClaimReplaysOnlyAfterProof()
    {
        $this->leaveRollbackPending();
        foreach (array_keys($this->inodes) as $name) {
            rename($this->base . '/dst/' . $name, $this->base . '/src/' . $name);
        }
        $terminal = ['terminal|S|' . self::CLAIM];
        $retry = $this->recover([$terminal, ['/old'], ['local-1'], $terminal, [1], ['done|S|' . self::CLAIM], [1]]);
        $this->checkCancelled($retry, false);
        $this->assertSame(1, count(array_keys($retry['calls'], 'd.replay_stop_close_claim', true)), 'finish the recorded replay');
    }

    public function testHeldNoticeFollowsClaimStateAcrossFinishAndLostReplies()
    {
        $this->leaveSetterPending();
        $stopped = 'token:1|0|0|0|local-1';
        $finish = [['active|' . $stopped], [$stopped], [1]];
        $this->checkHeld($this->recover([['active|truncated']]), 'setter-pending', 'claim-state-invalid', false);
        $this->checkHeld($this->recover([[1]]), 'setter-pending', 'claim-state-invalid', false);
        $this->checkHeld($this->recover([['absent']]), 'setter-pending', 'claim-lost-before-ack', false);
        $result = $this->recover(array_merge($finish, [FakeRtorrentDaemon::raw('')]));
        $this->checkHeld($result, 'setter-pending', 'daemon-d-release_stop_close_claim-unconfirmed', false);
        foreach (['absent' => false, 'active|' . $stopped => true] as $answer => $active) {
            $result = $this->recover(array_merge($finish, [[1], [$answer]]));
            $this->checkHeld($result, 'setter-pending', 'daemon-done-unconfirmed', $active);
        }
        $done = ['done|R|' . $stopped];
        rename($this->base . '/dst/b', $this->base . '/aside');
        file_put_contents($this->base . '/dst/b', 'replacement');
        $this->checkHeld($this->recover([$done, $done]), 'setter-pending', 'move-terminal-unconfirmed', false);
        $path = $this->job . '.move';
        $receipt = json_decode(file_get_contents($path), true);
        $receipt['phase'] = 'ready';
        file_put_contents($path, json_encode($receipt));
        $this->checkHeld($this->recover([$done]), 'setter-pending', 'daemon-terminal-without-payload-receipt', false);
    }

    public function testUnreadableJobDoesNotInheritThePreviousClaim()
    {
        $this->leaveSetterPending();
        $other = str_repeat('F', 40);
        file_put_contents(dirname($this->job) . '/' . $other . '.json', '{}');
        $result = $this->recover([['active|' . self::CLAIM], [self::CLAIM], [0], ['/old'], [0, 0], [0]]);
        $this->assertTrue(strpos($result['notice'], 'key=' . self::HASH . ' consequence=claim-retained-') !== false);
        $this->assertTrue(strpos($result['notice'], 'key=' . $other . ' consequence=job-retained-') !== false);
    }

    public function testRecoveredRollbackRemovesOnlyItsOwnEmptyDirectories()
    {
        $dst = $this->base . '/dst';
        mkdir($dst . '/existing', 0700, true);
        $this->addFiles(['existing/one', 'existing/new/two', 'tree/left/a', 'tree/right/b', 'busy/c', 'replaced/d', 'lost/e']);
        $this->leaveSetterPending();
        file_put_contents($dst . '/busy/other', 'keep');
        $marker = basename(json_decode(file_get_contents($this->job . '.move'), true)['witness']);
        $this->assertTrue(@rmdir($dst . '/lost/' . $marker), 'lose the marker, as after directory reuse');
        rename($dst . '/replaced', $dst . '/aside');
        mkdir($dst . '/replaced', 0700);
        rename($dst . '/aside/d', $dst . '/replaced/d');
        mkdir($dst . '/replaced/' . $marker, 0700);

        $this->checkCancelled($this->recover([
            ['active|' . self::CLAIM], [self::CLAIM], FakeRtorrentDaemon::fault(self::FAULT, -500), ['/old'],
            [1], ['done|S|' . self::CLAIM], [1],
        ]));
        $this->assertSame(false, file_exists($dst . '/tree'), 'shared parents removed from the leaves up');
        $this->assertSame(false, file_exists($dst . '/existing/new'), 'new child removed');
        $this->assertTrue(is_dir($dst . '/existing'), 'pre-existing parent kept');
        $this->assertTrue(is_dir($dst . '/replaced/' . $marker), 'replacement directory untouched');
        $this->assertTrue(is_dir($dst . '/lost'), 'no cleanup without the job marker');
        $this->assertSame(false, file_exists($dst . '/busy/' . $marker), 'marker retired even with foreign content');
        $this->assertSame('keep', @file_get_contents($dst . '/busy/other'), 'foreign content kept');
    }

    public function testReceiptCannotGrantCleanupAboveTheFileParents()
    {
        $this->addFiles(['sub/file']);
        $this->leaveSetterPending();
        $path = $this->job . '.move';
        $receipt = json_decode(file_get_contents($path), true);
        foreach ([null, '1:2', ['wrong' => '1:2'], ['1:2', '3:4'], [1], ['1:2x']] as $invalid) {
            $receipt['files'][2]['parents'] = $invalid;
            file_put_contents($path, json_encode($receipt));
            $this->checkHeld($this->recover([]), 'setter-pending', 'receipt-corrupt', false);
        }
        $this->assertSame($this->inodes['sub/file'], @fileinode($this->base . '/dst/sub/file'), 'no reverse move');
    }

    public function testInterruptedRollbackResumesInReverseAndKeepsALaterStop()
    {
        $this->leaveSetterPending();
        $occupied = $this->base . '/src/b';
        file_put_contents($occupied, 'foreign');
        $this->checkHeld($this->recover([
            ['active|' . self::CLAIM], [self::CLAIM],
            FakeRtorrentDaemon::fault("Download directory is a child of a protected directory: '/private'.", -500), ['/old'],
        ]), 'rollback-pending', 'directory-protected-rollback-occupied-destination');
        clearstatcache();
        $this->assertSame('foreign', file_get_contents($occupied), 'no replacement');
        $this->assertSame($this->inodes['a'], @fileinode($this->base . '/src/a'), 'first restored');
        $this->assertSame($this->inodes['b'], @fileinode($this->base . '/dst/b'), 'second still in destination');
        unlink($occupied);
        $result = $this->recover([
            ['active|' . self::CLAIM], [self::CLAIM], ['/old'], [0], ['done|K|' . self::CLAIM], [1],
        ]);
        $this->checkCancelled($result);
        $this->assertSame(false, in_array('d.directory.base.set_if_stop_close_claim', $result['calls'], true), 'no second setter');
    }

    private function addFiles($names)
    {
        foreach ($names as $name) {
            $path = $this->base . '/src/' . $name;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0700, true);
            }
            file_put_contents($path, $name);
            chmod($path, 0600);
            $this->inodes[$name] = fileinode($path);
        }
    }

    private function recover($steps, $create = false, $move = true)
    {
        $seed = $create ? '$files = ' . var_export(array_keys($this->inodes), true)
            . '; $move = ' . var_export($move, true) . '; $hash = ' . var_export(self::HASH, true) . ';' . <<<'PHP'
$base = dirname($_ENV['RU_PROFILE_PATH']);
DataDirMoveJob::create(rtDataDirJournal(), [
    'hash' => $hash, 'directory' => $base . '/dst/', 'local_id' => 'local-1',
    'previous_directory' => '/old', 'source' => $base . '/src', 'destination' => $base . '/dst',
    'files' => $move ? $files : [], 'add' => !$move, 'move' => $move,
], 'rtDataDirClaimRpc', 'rtDataDirMoveNoReplace', 'rtDataDirTorrentPresence');
PHP
            : '';
        $result = $this->claimDrive(array_merge($steps, [['/old'], [0, 0], [0]]), $seed . 'echo json_encode(rtDataDirRecover());');
        $result['notice'] = implode('', preg_grep('/x-datadir-outcome/', $result['bodies']));
        return $result;
    }

    private function checkCancelled($result, $restore = true)
    {
        $this->assertSame(true, $result['answer'], 'proven cancellation: ' . $result['output']);
        $this->assertTrue(strpos($result['notice'], 'move refused: directory-protected') !== false, 'durable reason');
        $this->assertSame(false, strpos(rawurldecode($result['notice']), '/private'), 'no daemon path');
        $this->assertSame((int) $restore, count(array_keys($result['calls'], 'd.start_if_stop_close_claim', true)), 'restore only an active claim');
        $this->assertSame(1, count(array_keys($result['calls'], 'd.ack_stop_close_claim', true)), 'acknowledge the job');
        clearstatcache();
        $this->assertSame(false, file_exists($this->job) || file_exists($this->job . '.move'), 'both documents retired');
        foreach ($this->inodes as $name => $ino) {
            $path = $this->base . '/src/' . $name;
            $this->assertSame($ino, @fileinode($path), 'original inode ' . $name);
            $this->assertSame(1, @stat($path)['nlink'] ?? null, 'witness removed ' . $name);
            $this->assertSame(false, file_exists($this->base . '/dst/' . $name), 'destination empty');
        }
    }

    private function checkHeld($result, $phase, $reason, $active = true)
    {
        $this->assertSame(false, $result['answer'], 'held: ' . $result['output']);
        $this->assertSame($phase, json_decode((string) @file_get_contents($this->job), true)['phase'] ?? null, 'recovery direction');
        preg_match('~<string>datadir: (.*?); document=~', $result['notice'], $match);
        $this->assertSame($reason, $match[1] ?? null);
        preg_match('~<string>(%7B[^<]+)</string>~', $result['notice'], $custom);
        $outcome = json_decode(rawurldecode($custom[1] ?? ''), true);
        $this->assertSame(explode(': ', $reason, 2)[0], $outcome['reason'] ?? null);
        $this->assertSame($active, $outcome['while_stopped'] ?? null, 'only an active claim implies a stopped download');
        $consequence = $active ? 'claim-retained-start-and-move-blocked' : 'job-retained-move-blocked';
        foreach (['document=', 'key=' . self::HASH, 'consequence=' . $consequence, 'recover.php --retry'] as $part) {
            $this->assertTrue(strpos($result['notice'], $part) !== false, 'visible ' . $part);
        }
        $this->assertSame(false, in_array('d.start_if_stop_close_claim', $result['calls'], true), 'never start with a partial payload');
    }

    private function refusedMove($finish, $move = true)
    {
        return $this->recover(array_merge([
            ['absent'], [self::CLAIM], ['/old'], FakeRtorrentDaemon::fault(self::FAULT, -500), ['/old'],
        ], $finish), true, $move);
    }

    private function checkSetter($move, $method)
    {
        $result = $this->refusedMove([[1], ['done|S|' . self::CLAIM], [1]], $move);
        $this->checkCancelled($result);
        $this->assertTrue(in_array($method, $result['calls'], true), $method);
    }

    private function leaveRollbackPending()
    {
        $this->leaveSetterPending();
        $job = json_decode(file_get_contents($this->job), true);
        $job['phase'] = 'rollback-pending';
        file_put_contents($this->job, json_encode($job));
    }

    private function leaveSetterPending()
    {
        $this->checkHeld($this->recover([
            ['absent'], [self::CLAIM], ['/old'], [0],
        ], true), 'setter-pending', 'directory-set-refused');
        testAssertTrue(is_file($this->job) && is_file($this->job . '.move'), 'the refused setter keeps both documents');
    }
}
