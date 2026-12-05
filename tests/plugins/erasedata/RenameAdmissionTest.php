<?php

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/CollectorFixture.php');
require_once(__DIR__ . '/../../../plugins/erasedata/removewithdata.php');

class ErasedataAdmissionProbeFixture extends ErasedataCollectorFixture
{
    public $parents = [];
    public $refused = null;
    public $aliasIdentity = null;

    public function __construct($refused = null)
    {
        parent::__construct([]);
        $this->refused = $refused;
    }

    public function targetIdentity($path)
    {
        if ($this->aliasIdentity !== null) {
            return($this->aliasIdentity);
        }
        return(parent::targetIdentity($path));
    }

    protected function renameCapability($directory)
    {
        $this->parents[] = $directory;
        if ($directory !== $this->refused) {
            return(true);
        }
        ErasedataFilesystemOps::canRenameNoReplace($directory . '/missing-probe-parent', false);
        return(false);
    }
}

class RenameAdmissionTest extends TestCase
{
    private $dir;
    private $queue;
    private $hash;
    private $payload;

    public function setUp()
    {
        $this->dir = sys_get_temp_dir() . '/era-' . getmypid() . '-' . uniqid();
        mkdir($this->dir, 0700);
        mkdir($this->dir . '/data', 0700);
        $this->queue = $this->dir . '/erasedata';
        mkdir($this->queue, 0700);
        $this->hash = str_repeat('A', 40);
        $this->payload = $this->dir . '/data/payload';
        file_put_contents($this->payload, 'payload bytes');
        FileUtil::$settingsPath = $this->dir;
        FileUtil::$log = [];
        rXMLRPCRequest::$erased = [];
        rXMLRPCRequest::$requested = [];
        rXMLRPCRequest::$responses = [
            'system.client_version' => ['ok' => true, 'val' => ['0.16.24']],
            'd.get_base_path' => ['ok' => true, 'val' => [$this->payload, 0, 'payload', $this->payload]],
            'd.set_custom5' => ['ok' => true, 'val' => ['', '', '']],
            'schedule.if_absent' => ['ok' => true, 'val' => [0]],
            'schedule' => ['ok' => true, 'val' => [0], 'callback' => function () {
                $state = erasedataReadDrainState($this->queue);
                $state['acknowledged'] = $state['generation'];
                erasedataWriteDrainState($this->queue, $state);
            }],
        ];
    }

    public function tearDown()
    {
        $this->remove($this->dir);
    }

    public function testUnsupportedPayloadParentRefusesBeforeEraseAndStaging()
    {
        $filesystem = new ErasedataAdmissionProbeFixture($this->dir . '/data');
        $this->assertTrue($this->admit($filesystem) === false, 'unsupported data parent refuses admission');
        $this->assertEquals([], rXMLRPCRequest::$erased, 'unsupported filesystem never reaches d.erase');
        $this->assertEquals('payload bytes', file_get_contents($this->payload), 'refusal preserves payload bytes');
        $this->assertEquals([], glob($this->queue . '/*.tmp'), 'refusal creates no staging');
        $this->assertEquals([], glob($this->queue . '/*.pending'), 'refusal creates no obligation');
        $this->assertTrue(!in_array('schedule', rXMLRPCRequest::$requested, true), 'refusal precedes schedule registration');
    }

    // A daemon answer that does not describe the download's files (here one
    // outside its base), or no answer, refuses the removal before anything
    // is recorded, with its own reason in the 409 and the log. It used to be
    // reported as 'rename-capability', or admitted until the manifest encoder
    // refused it with an obligation already recorded.
    public function testUnresolvablePayloadPathsRefuseAdmissionBeforeAnyObligation()
    {
        $answers = [
            'a file outside its base' => ['ok' => true,
                'val' => [$this->dir . '/data', 1, $this->dir . '/elsewhere.bin']],
            'no answer' => null,
        ];
        foreach ($answers as $case => $answer) {
            FileUtil::$log = [];
            rXMLRPCRequest::$erased = [];
            rXMLRPCRequest::$requested = [];
            if ($answer === null) {
                unset(rXMLRPCRequest::$responses['d.get_base_path']);
            } else {
                rXMLRPCRequest::$responses['d.get_base_path'] = $answer;
            }
            $this->assertTrue(
                $this->admit(new ErasedataAdmissionProbeFixture()) === false,
                'the removal is refused: ' . $case,
            );
            $this->assertEquals('paths', erasedataAdmissionRefusalReason(), 'with its own reason: ' . $case);
            $this->assertEquals(
                ['erasedata: paths generation=unknown members=1 hash=' . $this->hash
                . ' consequence=admission-refused-torrents-retained'],
                FileUtil::$log,
                'one classified line names the download: ' . $case . ': ' . implode(' | ', FileUtil::$log),
            );
            $this->assertEquals([], rXMLRPCRequest::$erased, 'nothing is erased: ' . $case);
            $this->assertEquals([], glob($this->queue . '/*.pending'), 'no obligation is recorded: ' . $case);
            $this->assertEquals([], glob($this->queue . '/*.tmp'), 'nothing is staged: ' . $case);
            $this->assertTrue(
                !in_array('schedule', rXMLRPCRequest::$requested, true),
                'no drain is scheduled: ' . $case,
            );
            $this->assertEquals('payload bytes', file_get_contents($this->payload), 'the data stays: ' . $case);
        }
    }

    public function testSupportedAdmissionProbesPublicParentsBeforeErase()
    {
        $filesystem = new ErasedataAdmissionProbeFixture();
        rXMLRPCRequest::$responses['d.set_custom5']['callback'] = function () use ($filesystem) {
            $this->assertTrue(
                in_array($this->dir . '/data', $filesystem->parents, true),
                'actual payload parent was probed before the erase request',
            );
            $this->assertTrue(
                in_array($this->queue, $filesystem->parents, true),
                'queue support is proved before erase',
            );
        };
        $outcome = $this->admit($filesystem);
        $this->assertTrue(is_array($outcome), 'supported admission publishes its generation');
        $this->assertEquals([$this->hash], rXMLRPCRequest::$erased, 'supported admission erases the requested torrent');
        $this->assertEquals(
            [$this->queue, $this->dir . '/data'],
            $filesystem->parents,
            'admission probes queue and payload parents before publication',
        );
    }

    public function testAdmissionCannotTakeOverAnotherUsersDrainState()
    {
        foreach (['', 'another-user'] as $owner) {
            $state = erasedataDefaultDrainState();
            $state['user'] = $owner;
            $state['generation'] = $state['acknowledged'] = '0000000000000001';
            $state['phase'] = 'armed';
            $this->assertTrue(
                erasedataWriteDrainState($this->queue, $state),
                'the other user has an established durable queue',
            );
            $before = file_get_contents(erasedataDrainStatePath($this->queue));
            rXMLRPCRequest::$erased = rXMLRPCRequest::$requested = FileUtil::$log = [];
            $this->assertSame(
                false,
                $this->admit(new ErasedataAdmissionProbeFixture()),
                'an established owner, including the empty user, cannot be replaced by admission',
            );
            $this->assertSame(
                $before,
                file_get_contents(erasedataDrainStatePath($this->queue)),
                'refusal preserves the exact durable owner and generation',
            );
            $this->assertSame(
                'admission-user-mismatch',
                erasedataAdmissionRefusalReason(),
                'the refusal identifies the owner mismatch',
            );
            $this->assertSame([], rXMLRPCRequest::$erased, 'the foreign queue authorizes no erase');
            $this->assertTrue(
                !in_array('schedule', rXMLRPCRequest::$requested, true),
                'no second user schedule is installed over the same queue',
            );
            $this->assertSame([], glob($this->queue . '/*.pending'), 'no foreign obligation is added');
            $this->assertSame([], glob($this->queue . '/*.tmp'), 'no foreign manifest is staged');
        }
    }

    public function testPreparedBindingUsesTheSameUnambiguousManifestRuleAsRecovery()
    {
        $generation = '0000000000000001';
        $path = $this->dir . '/data/quoted\\name';
        $contents = ErasedataManifestCodec::encode(
            $this->hash,
            ['base' => $path, 'multi' => false, 'files' => [$path]],
            1,
        );
        $staged = erasedataStageAdmittedManifest($this->queue, $this->hash, $generation, $contents);
        $this->assertTrue(is_array($staged), 'the initial daemon-byte manifest is staged');
        if (!is_array($staged)) {
            return;
        }
        $record = ['path' => $staged['path'], 'dev' => (string) $staged['stat']['dev'],
            'ino' => (string) $staged['stat']['ino']];
        $state = erasedataDefaultDrainState();
        $state['user'] = User::getUser();
        $state['generation'] = $state['acknowledged'] = $generation;
        $state['phase'] = 'armed';
        $state['journal'][$generation] = erasedataDrainJournalRecord(
            [$this->hash => $record],
            1,
            'prepared',
        );
        $this->assertTrue(erasedataPreparedBindingStillMatches(
            $state,
            $this->queue,
            User::getUser(),
            $generation,
            [$this->hash],
            1,
        ), 'the marked daemon paths admit the binding');
        $legacy = json_decode($contents, true);
        unset($legacy['path_bytes']);
        file_put_contents($record['path'], json_encode($legacy));
        $decoded = ErasedataManifestCodec::decodeBytes(file_get_contents($record['path']), $this->hash);
        $this->assertTrue(
            is_array($decoded) && $decoded['paths_ambiguous'],
            'the same inode now contains a readable but ambiguous historic path spelling',
        );
        $this->assertSame(
            false,
            erasedataStagingManifestStillMatches($record, $this->hash, 1),
            'recovery refuses the ambiguous manifest',
        );
        $this->assertSame(
            false,
            erasedataPreparedBindingStillMatches(
                $state,
                $this->queue,
                User::getUser(),
                $generation,
                [$this->hash],
                1,
            ),
            'admission also refuses before granting erase authority',
        );
    }

    public function testPrivateManifestPublicationNeedsNoNoReplaceCapability()
    {
        $filesystem = new ErasedataAdmissionProbeFixture($this->queue);
        $tmp = $this->queue . '/' . $this->hash . '.1.test.tmp';
        file_put_contents($tmp, 'private manifest bytes');
        $this->assertTrue(
            ErasedataManifestCodec::publishStaging($tmp, $this->hash, $filesystem),
            'private publication succeeds without no-replace filesystem support',
        );
        $this->assertEquals([], $filesystem->parents, 'publication leaves no probe debris in the queue');
        $this->assertEquals(
            'private manifest bytes',
            file_get_contents(substr($tmp, 0, -4) . '.list'),
            'publication preserves exact bytes',
        );
    }

    public function testMountAliasesWithTheSameInodeStillRequireSeparateProbes()
    {
        $filesystem = new ErasedataAdmissionProbeFixture($this->dir . '/data');
        $filesystem->aliasIdentity = $filesystem->targetIdentity($this->queue);
        $probed = [];
        $paths = ['base' => $this->payload, 'files' => [$this->payload], 'multi' => false];
        $this->assertTrue(
            !erasedataRemovalRenameReady($this->queue, $paths, $filesystem, $probed),
            'a refused mount alias cannot inherit support from the same inode at a different path',
        );
        $this->assertEquals(
            [$this->queue, $this->dir . '/data'],
            $filesystem->parents,
            'each resolved mount path is probed even when its dev and inode match',
        );
    }

    // ErasedataFilesystemOps::preflightParents() is the one parent rule that
    // erasedata, datadir and AutoTools share; these cases pin it directly.
    public function testSharedPreflightProbesTheDeepestExistingAncestorOfANewDirectory()
    {
        $filesystem = new ErasedataAdmissionProbeFixture();
        $probed = [];
        $this->assertTrue(
            $filesystem->preflightParents([$this->dir . '/data/new/nested'], $probed),
            'a directory created later is admitted through its existing ancestor',
        );
        $this->assertEquals(
            [$this->dir . '/data'],
            $filesystem->parents,
            'the filesystem that will hold the new directory is the one probed',
        );
        $this->assertTrue(!file_exists($this->dir . '/data/new'), 'preflight creates nothing');
    }

    public function testSharedPreflightRefusesWithAClassifiedReasonAndLogsNothing()
    {
        file_put_contents($this->dir . '/data/file', 'not a directory');
        $filesystem = new ErasedataAdmissionProbeFixture($this->dir . '/data');
        $probed = [];
        $cases = [
            // The entry that blocks the walk is the one the operator must inspect.
            [[$this->dir . '/data/file/sub'], 'rename-noreplace-parent-unresolved', $this->dir . '/data/file'],
            [['relative/parent'], 'rename-noreplace-invalid-parent', 'relative/parent'],
            [[$this->dir . '/data/../data'], 'rename-noreplace-invalid-parent', $this->dir . '/data/../data'],
            // The fixture refuses this parent through the real helper query.
            [[$this->dir . '/data'], null, $this->dir . '/data/missing-probe-parent'],
        ];
        foreach ($cases as $case) {
            FileUtil::$log = [];
            $this->assertTrue(!$filesystem->preflightParents($case[0], $probed), 'refused: ' . $case[2]);
            $reason = ErasedataFilesystemOps::lastRenameRefusal();
            $this->assertTrue(
                $case[1] === null ? strpos($reason, 'rename-noreplace-') === 0 : $reason === $case[1],
                'the refusal is classified: ' . $reason,
            );
            $this->assertTrue(strpos(
                ErasedataFilesystemOps::lastRenameRefusalContext(),
                'path=' . erasedataLogPath($case[2]),
            ) !== false, 'the refusal names its path');
            $this->assertEquals([], FileUtil::$log, 'the shared preflight leaves reporting to its caller');
        }
        $this->assertEquals(
            [$this->dir . '/data'],
            $filesystem->parents,
            'only a resolvable directory reaches the helper probe',
        );
    }

    public function testSharedPreflightProbesOneResolvedParentOncePerOperation()
    {
        symlink($this->dir . '/data', $this->dir . '/alias');
        $filesystem = new ErasedataAdmissionProbeFixture();
        $probed = [];
        $this->assertTrue($filesystem->preflightParents([$this->dir . '/data',
            $this->dir . '/alias', $this->dir . '/data/absent'], $probed), 'one usable parent admits all spellings');
        $this->assertTrue(
            $filesystem->preflightParents([$this->queue, $this->dir . '/alias'], $probed),
            'a later call of the same operation reuses its answers',
        );
        $this->assertEquals(
            [$this->dir . '/data', $this->queue],
            $filesystem->parents,
            'each resolved physical parent is probed once',
        );
        unlink($this->dir . '/alias');
    }

    public function testChangedPayloadParentRefusalKeepsItsDiagnosticContext()
    {
        $next = $this->dir . '/next-data';
        mkdir($next, 0700);
        file_put_contents($next . '/payload', 'next payload bytes');
        $filesystem = new ErasedataAdmissionProbeFixture($next);
        $ack = rXMLRPCRequest::$responses['schedule']['callback'];
        rXMLRPCRequest::$responses['schedule']['callback'] = function () use ($ack, $next) {
            $ack();
            rXMLRPCRequest::$responses['d.get_base_path']['val'] = [$next . '/payload', 0, 'payload', $next . '/payload'];
        };
        $this->assertTrue($this->admit($filesystem) === false, 'changed unsupported parent refuses before erase');
        $this->assertEquals([], rXMLRPCRequest::$erased, 'late preflight failure retains the torrent');
        $this->assertTrue(
            strpos(
                implode("\n", FileUtil::$log),
                'path=' . erasedataLogPath($next . '/missing-probe-parent'),
            ) !== false,
            'the second parent lookup retains the named helper refusal context',
        );
    }

    public function testAdmissionReportsTheActualParentAndErrno()
    {
        chmod($this->dir . '/data', 0500);
        try {
            $this->assertTrue(
                $this->admit(new ErasedataFilesystemOps()) === false,
                'admission refuses an unwritable payload parent',
            );
            $this->assertEquals([], rXMLRPCRequest::$erased, 'the refusal retains the torrent');
            $log = implode("\n", FileUtil::$log);
            $this->assertTrue(
                strpos($log, 'path=' . erasedataLogPath($this->dir . '/data')) !== false
                && strpos($log, 'errno=13') !== false,
                'the refusal reports the actual native parent and errno',
            );
        } finally {
            chmod($this->dir . '/data', 0700);
        }
    }

    public function testCaptureProbesOnlyThePublicSourceParent()
    {
        $filesystem = new ErasedataAdmissionProbeFixture();
        $private = $this->dir . '/data/.erasedata-entry-test';
        mkdir($private, 0700);
        $this->assertTrue($filesystem->rename($this->payload, $private . '/entry'), 'supported capture succeeds');
        $this->assertEquals(
            [$this->dir . '/data'],
            $filesystem->parents,
            'capture never probes inside its private protocol root',
        );
    }

    public function testAttestedProbeResidueDoesNotHoldAnEmptyQueue()
    {
        $root = $this->queue . '/.rutorrent-rename-probe-999-0123456789abcdef';
        mkdir($root, 0700);
        file_put_contents($root . '/from-file', 'interrupted probe');
        chmod($root . '/from-file', 0600);
        $scan = erasedataRetirementScan(['listPath' => $this->queue]);
        $this->assertTrue($scan['empty'], 'finite attested probe residue is not a deletion obligation');
        file_put_contents($root . '/unexpected', 'preserve unrelated bytes');
        $scan = erasedataRetirementScan(['listPath' => $this->queue]);
        $this->assertTrue(!$scan['empty'], 'unexpected workspace contents conservatively hold retirement');
        $this->assertTrue(!erasedataEnsureQueueDirectory($this->queue), 'unsafe workspace refuses queue admission visibly');
        $this->assertEquals('preserve unrelated bytes', file_get_contents($root . '/unexpected'), 'admission never discards unexpected bytes');
    }

    public function testOnlyAttestedPrivateCaptureParentsSkipAProbe()
    {
        $root = $this->dir . '/data/.erasedata-entry-private';
        mkdir($root, 0700);
        file_put_contents($root . '/captured', 'captured bytes');
        $filesystem = new ErasedataAdmissionProbeFixture();
        $this->assertTrue($filesystem->rename($root . '/captured', $root . '/unattested'), 'ordinary parent still supports its capture');
        $this->assertEquals([$root], $filesystem->parents, 'a matching directory name alone never bypasses the probe');
        file_put_contents(erasedataPrivateMarkerPath($root), '');
        chmod(erasedataPrivateMarkerPath($root), 0600);
        $filesystem->parents = [];
        $this->assertTrue($filesystem->rename($root . '/unattested', $root . '/captured'), 'attested private capture operation succeeds');
        $this->assertEquals([], $filesystem->parents, 'attested protocol roots receive no crash-prone probe artifacts');
    }

    private function remove($path)
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
                $this->remove($path . '/' . $entry);
            }
            rmdir($path);
        } else {
            unlink($path);
        }
    }

    private function admit($filesystem)
    {
        return erasedataRemovalAdmissionRun(
            ['listPath' => $this->queue,
                'user' => User::getUser(), 'filesystem' => $filesystem,
                'log' => ['FileUtil','toLog'], 'ackTimeout' => 0.1, 'ackPoll' => 0.01],
            [$this->hash],
            1,
        );
    }
}
