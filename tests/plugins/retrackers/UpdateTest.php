<?php

require_once(__DIR__ . '/../../php/TestCase.php');

$retrackersUpdateTestProfile = sys_get_temp_dir() . '/rutorrent-retrackers-update-' . getmypid();
@rmdir($retrackersUpdateTestProfile);
mkdir($retrackersUpdateTestProfile, 0700);
$_ENV['RU_PROFILE_PATH'] = $retrackersUpdateTestProfile;
$tempDirectory = $retrackersUpdateTestProfile . '/';
$tempDirectory_init_done = true;

function retrackersTestReadCapability($capability)
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = @proc_open(['/bin/cat', $capability], $descriptors, $pipes);
    if (!is_resource($process)) {
        return(false);
    }
    fclose($pipes[0]);
    $bytes = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $status = proc_close($process);
    return($status === 0 && $error === '' ? $bytes : false);
}

function retrackersTestStatCapability($capability)
{
    if (!is_string($capability) || $capability === '') {
        return(false);
    }
    clearstatcache(true, $capability);
    $path = $capability;
    if (preg_match('#^/proc/([1-9][0-9]*)/fd/(0|[1-9][0-9]*)$#D', $capability, $match) === 1
        && $match[1] === (string) getmypid()) {
        $path = '/proc/self/fd/' . $match[2];
        clearstatcache(true, $path);
    }
    $stat = RetrackersTestProcStatProbe::statCapability($path);
    return(is_array($stat) ? $stat : false);
}

function retrackersTestCapabilityIdentityClosed(array $proof)
{
    if (!isset($proof['capability'], $proof['dev'], $proof['ino'])
        || !is_string($proof['capability'])) {
        return(false);
    }
    $stat = retrackersTestStatCapability($proof['capability']);
    return(!is_array($stat) || (string) $stat['dev'] !== (string) $proof['dev']
        || (string) $stat['ino'] !== (string) $proof['ino']);
}

$retrackersUpdateTestCommands = [
    'schedule' => 'schedule',
    'schedule_remove' => 'schedule.remove',
];
if (!function_exists('getCmd')) {
    function getCmd($command)
    {
        global $retrackersUpdateTestCommands;
        return(isset($retrackersUpdateTestCommands[$command])
            ? $retrackersUpdateTestCommands[$command] : $command);
    }
}

$retrackersUpdateImportsBefore = get_included_files();
define('RETRACKERS_IMPORT_ONLY', true);
// Use short waits in this process. The duration cases below verify these
// overrides with a monotonic timer; a separate child checks
// the shipped defaults without these declarations.
define('RETRACKERS_TEARDOWN_TIMEOUT', 0.2);
define('RETRACKERS_RECEIPT_POLL', 0.01);
// Bounded daemon reads retry for a peer initializer that no fixture here
// plays. One concurrent-init case waits out that whole budget to reach its
// verdict, five seconds at the shipped values; the verdict does not depend
// on the budget's length. InitInFlightTest declares the same two values.
define('RETRACKERS_PREFLIGHT_TIMEOUT', 0.05);
define('RETRACKERS_PREFLIGHT_POLL', 0.001);
require_once(__DIR__ . '/../../../plugins/retrackers/update.php');
$retrackersUpdateImportsAfter = get_included_files();

class RetrackersTestProcStatProbe extends RetrackersAnonymousStage
{
    public static function statCapability($path)
    {
        $probe = new self();
        return($probe->statProcEntry($path));
    }
}

class RetrackersUpdateTest extends TestCase
{
    public function tearDownClass()
    {
        global $retrackersUpdateTestProfile;
        $this->removeTree($retrackersUpdateTestProfile);
    }

    public function testImportOnlyDeclaresTheCliBoundaryWithoutRuntimeDependencies()
    {
        global $retrackersUpdateImportsBefore;
        global $retrackersUpdateImportsAfter;
        global $retrackersUpdateTestProfile;

        $added = array_values(array_diff($retrackersUpdateImportsAfter, $retrackersUpdateImportsBefore));
        $this->assertEquals(
            [realpath(__DIR__ . '/../../../plugins/retrackers/update.php'),
                realpath(__DIR__ . '/../../../plugins/retrackers/trackerurl.php'),
                realpath(__DIR__ . '/../../../php/commandargs.php'),
                realpath(__DIR__ . '/../../../php/utility/utility.php')],
            $added,
            'import-only update.php loads only pure tracker URL, command quoting and utility declarations, with no configuration, filesystem, or RPC dependency',
        );
        $this->assertTrue(
            !class_exists('rRetrackers', false) && !class_exists('rXMLRPCRequest', false),
            'import-only update.php leaves plugin and RPC runtime classes unloaded',
        );
        $this->assertEquals(
            [],
            array_diff(scandir($retrackersUpdateTestProfile), ['.', '..']),
            'import-only update.php creates no profile files or directories',
        );
    }

    public function testBoundedReaderOpensOnePlainRegularTargetAndAcceptsItsSymlink()
    {
        if (!class_exists('RetrackersBoundedFileReader', false)) {
            $this->assertTrue(false, 'update.php declares the one-open bounded plain-file reader');
            return;
        }
        $target = $this->metainfoFixturePath('reader-target.torrent');
        $link = $this->metainfoFixturePath('reader-link.torrent');
        file_put_contents($target, 'raw-source-bytes');
        symlink($target, $link);
        $reader = $this->scriptedFileReader();
        $result = $reader->capture($link);
        $this->assertTrue(
            $result === ['ok' => true, 'bytes' => 'raw-source-bytes']
            && $reader->openCount === 1 && $reader->closeCount === 1
            && count($reader->readRequests) === 1 && max($reader->readRequests) <= 65536,
            'a symlink is opened once and accepted only through its regular plainfile target',
        );
    }

    public function testBoundedReaderRejectsOpenWrapperStatAndNonRegularModesBeforeRead()
    {
        if (!class_exists('RetrackersBoundedFileReader', false)) {
            $this->assertTrue(false, 'update.php declares reader descriptor refusal before fread');
            return;
        }
        $missing = $this->scriptedFileReader();
        $missingResult = $missing->capture($this->metainfoFixturePath('absent.torrent'));
        $this->assertTrue(
            $missingResult === ['ok' => false, 'reason' => 'source-unreadable']
            && $missing->openCount === 1 && $missing->closeCount === 0 && count($missing->readRequests) === 0,
            'an open failure is source-unreadable with no read or close of a nonexistent handle',
        );

        $path = $this->metainfoFixturePath('descriptor-source.torrent');
        file_put_contents($path, 'x');
        $unknown = $this->scriptedFileReader();
        $unknown->metadataOverride = ['wrapper_type' => 'unknown-wrapper'];
        $unknownResult = $unknown->capture($path);
        $this->assertTrue(
            $unknownResult === ['ok' => false, 'reason' => 'source-not-regular']
            && $unknown->closeCount === 1 && count($unknown->readRequests) === 0,
            'an opened non-plainfile wrapper is rejected before its first read',
        );

        $failedStat = $this->scriptedFileReader();
        $failedStat->statOverrideSet = true;
        $failedStat->statOverride = false;
        $failedStatResult = $failedStat->capture($path);
        $this->assertTrue(
            $failedStatResult === ['ok' => false, 'reason' => 'source-not-regular']
            && $failedStat->closeCount === 1 && count($failedStat->readRequests) === 0,
            'an fstat failure is rejected and the opened handle is still closed without reading',
        );

        $modes = [0010000, 0020000, 0040000, 0060000, 0140000];
        foreach ($modes as $mode) {
            $reader = $this->scriptedFileReader();
            $reader->statOverrideSet = true;
            $reader->statOverride = ['mode' => $mode];
            $result = $reader->capture($path);
            $this->assertTrue(
                $result === ['ok' => false, 'reason' => 'source-not-regular']
                && $reader->closeCount === 1 && count($reader->readRequests) === 0,
                'a FIFO/device/directory/socket descriptor mode is rejected with zero reads: ' . decoct($mode),
            );
        }
    }

    public function testBoundedReaderRejectsFalseEmptyAndPositiveShortNonEofReads()
    {
        if (!class_exists('RetrackersBoundedFileReader', false)) {
            $this->assertTrue(false, 'update.php declares strict false and short-read handling');
            return;
        }
        $path = $this->metainfoFixturePath('short-source.torrent');
        file_put_contents($path, 'unused');
        $cases = [
            [false, [], 'source-read-error'],
            ['', [false], 'source-short-read'],
            ['x', [false], 'source-short-read'],
        ];
        foreach ($cases as $case) {
            $reader = $this->scriptedFileReader();
            $reader->readScript = [$case[0]];
            $reader->eofScript = $case[1];
            $result = $reader->capture($path);
            $this->assertTrue(
                $result === ['ok' => false, 'reason' => $case[2]]
                && count($reader->readRequests) === 1 && $reader->closeCount === 1,
                $case[2] . ' closes immediately without retrying the failed read state',
            );
        }

        $normal = $this->scriptedFileReader();
        $normal->readScript = ['short-at-eof'];
        $normal->eofScript = [true];
        $this->assertEquals(
            ['ok' => true, 'bytes' => 'short-at-eof'],
            $normal->capture($path),
            'a positive short read is accepted only when EOF is already true',
        );
    }

    public function testBoundedReaderAcceptsEmptyCapMinusOneAndExactCapButRejectsCapPlusOne()
    {
        if (!class_exists('RetrackersBoundedFileReader', false)
            || !defined('RETRACKERS_METAINFO_CAP')) {
            $this->assertTrue(false, 'update.php declares the exact 64 MiB reader boundary');
            return;
        }
        $emptyPath = $this->metainfoFixturePath('empty-source.torrent');
        file_put_contents($emptyPath, '');
        $emptyReader = $this->scriptedFileReader();
        $this->assertEquals(
            ['ok' => true, 'bytes' => ''],
            $emptyReader->capture($emptyPath),
            'a zero-length regular source reaches the bencode layer as an empty capture',
        );

        foreach ([RETRACKERS_METAINFO_CAP - 1, RETRACKERS_METAINFO_CAP,
            RETRACKERS_METAINFO_CAP + 1] as $size) {
            $result = $this->boundedReaderEnvelopeProbe($size);
            $this->assertTrue(
                is_array($result) && $result['memory_limit'] === '128M'
                && $result['peak_bytes'] <= 128 * 1024 * 1024,
                'the size-' . $size . ' reader probe preserves the literal 128M acceptance limit',
            );
            if (!is_array($result)) {
                continue;
            }
            if ($size <= RETRACKERS_METAINFO_CAP) {
                $this->assertTrue(
                    $result['verdict'] === 'ok' && $result['bytes'] === $size
                    && $result['max_request'] <= 65536 && $result['close_count'] === 1,
                    'a regular source at size ' . $size . ' is accepted with bounded reads',
                );
                if ($size === RETRACKERS_METAINFO_CAP) {
                    $this->assertTrue(
                        $result['last_request'] === 1,
                        'an exact-CAP source performs the mandatory final one-byte EOF probe',
                    );
                }
            } else {
                $this->assertTrue(
                    $result['verdict'] === 'source-too-large' && $result['bytes'] === -1
                    && $result['last_request'] === 1 && $result['close_count'] === 1,
                    'a CAP+1 source is rejected immediately after the bounded one-byte probe',
                );
            }
        }
    }

    public function testBencodeScannerAcceptsUnsortedSourceAndRetainsOffsetDescriptors()
    {
        if (!class_exists('RetrackersBencodeScanner', false)) {
            $this->assertTrue(false, 'update.php declares the iterative immutable bencode scanner');
            return;
        }
        $info = $this->rawInfoFixture();
        $source = $this->metainfoWithRawInfo(
            $info,
            '7:unknown3:raw' . '1:zi999999999999999999999999999e',
        );
        $scanner = new RetrackersBencodeScanner();
        $scan = $scanner->scan($source, strtoupper(sha1($info)));
        $this->assertTrue(
            $scan['ok'] === true
            && $scan['root'] === ['offset' => 0, 'length' => strlen($source), 'type' => 'dictionary']
            && $scan['info']['offset'] === strpos($source, $info)
            && $scan['info']['length'] === strlen($info) && count($scan['top']) === 3,
            'an unsorted source and arbitrary canonical integer retain exact root, info, and top descriptors',
        );
        $names = [];
        foreach ($scan['top'] as $entry) {
            $names[] = substr($source, $entry['key']['offset'], $entry['key']['length']);
            $this->assertTrue(
                $entry['pair']['offset'] === $entry['key']['encoded_offset']
                && $entry['pair']['length'] === $entry['value']['offset'] + $entry['value']['length']
                    - $entry['key']['encoded_offset'],
                'top-level raw key/value spans remain capture-relative descriptors',
            );
        }
        $this->assertEquals(
            ['unknown', 'z', 'info'],
            $names,
            'the scanner accepts source dictionary order without sorting or copying its values',
        );
        $this->assertEquals(
            strtoupper(sha1($info)),
            $scan['info_hash'],
            'the scanner hashes the exact raw info value bytes',
        );
    }

    public function testBencodeScannerRejectsMalformedTrailingNoncanonicalAndDuplicateKeys()
    {
        if (!class_exists('RetrackersBencodeScanner', false)) {
            $this->assertTrue(false, 'update.php declares strict canonical bencode grammar');
            return;
        }
        $info = $this->rawInfoFixture();
        $valid = $this->metainfoWithRawInfo($info);
        $hash = strtoupper(sha1($info));
        $invalid = [
            '',
            '0:',
            $valid . '0:',
            'd4:infoi01ee',
            'd4:infoi-0ee',
            'd4:infoi+1ee',
            'd4:infoi00ee',
            'd4:infoiee',
            'd4:infoi1.0ee',
            'd4:info01:xe',
            'd4:info999999999999999999999999:x',
            'di1e0:e',
        ];
        $scanner = new RetrackersBencodeScanner();
        foreach ($invalid as $index => $source) {
            $this->assertEquals(
                ['ok' => false, 'reason' => 'source-bencode-invalid'],
                $scanner->scan($source, $hash),
                'malformed, trailing, or noncanonical bencode is rejected at case ' . $index,
            );
        }
        $duplicates = [
            'd4:infod1:a0:1:a0:ee',
            'd4:info' . $info . '4:info' . $info . 'e',
        ];
        foreach ($duplicates as $index => $source) {
            $this->assertEquals(
                ['ok' => false, 'reason' => 'source-duplicate-key'],
                $scanner->scan($source, $hash),
                'duplicate byte-string keys are rejected independently in every dictionary: ' . $index,
            );
        }
    }

    public function testBencodeScannerRequiresOneRawInfoValueWithTheExpectedSha1()
    {
        if (!class_exists('RetrackersBencodeScanner', false)) {
            $this->assertTrue(false, 'update.php declares exact raw info hash authority');
            return;
        }
        $info = $this->rawInfoFixture();
        $scanner = new RetrackersBencodeScanner();
        $this->assertEquals(
            ['ok' => false, 'reason' => 'source-bencode-invalid'],
            $scanner->scan('d1:a0:e', strtoupper(sha1($info))),
            'a valid dictionary with no info value is not metainfo authority',
        );
        $this->assertEquals(
            ['ok' => false, 'reason' => 'source-hash-mismatch'],
            $scanner->scan($this->metainfoWithRawInfo($info), str_repeat('0', 40)),
            'a raw info SHA-1 mismatch is classified before semantic Torrent construction',
        );
        $this->assertEquals(
            ['ok' => false, 'reason' => 'source-hash-mismatch'],
            $scanner->scan($this->metainfoWithRawInfo($info), strtolower(sha1($info))),
            'the expected authority hash must be uppercase canonical 40-hex',
        );
    }

    public function testBencodeScannerAcceptsExactDepthAndComplexityThenRejectsNext()
    {
        if (!class_exists('RetrackersBencodeScanner', false)) {
            $this->assertTrue(false, 'update.php declares bounded iterative depth and complexity');
            return;
        }
        $scanner = new RetrackersBencodeScanner();
        $depthInfo = str_repeat('l', 127) . '0:' . str_repeat('e', 127);
        $depthSource = $this->metainfoWithRawInfo($depthInfo);
        $this->assertTrue(
            $scanner->scan($depthSource, strtoupper(sha1($depthInfo)))['ok'] === true,
            'exactly 128 containers are accepted without PHP recursion',
        );
        $tooDeepInfo = 'l' . $depthInfo . 'e';
        $this->assertEquals(
            ['ok' => false, 'reason' => 'source-too-deep'],
            $scanner->scan($this->metainfoWithRawInfo($tooDeepInfo), strtoupper(sha1($tooDeepInfo))),
            'container depth 129 is rejected before opening another frame',
        );

        $exactInfo = 'l' . str_repeat('0:', 999997) . 'e';
        $this->assertTrue(
            $scanner->scan(
                $this->metainfoWithRawInfo($exactInfo),
                strtoupper(sha1($exactInfo)),
            )['ok'] === true,
            'exactly 1000000 combined values and keys are accepted',
        );
        $overflowInfo = 'l' . str_repeat('0:', 999998) . 'e';
        $this->assertEquals(
            ['ok' => false, 'reason' => 'source-too-complex'],
            $scanner->scan($this->metainfoWithRawInfo($overflowInfo), strtoupper(sha1($overflowInfo))),
            'value or key 1000001 is rejected before retaining it',
        );
    }

    public function testMetainfoAuthorityUsesOneCapturedBytesTorrentAfterHashGateAndNeverRereadsPath()
    {
        if (!class_exists('RetrackersMetainfoAuthority', false)
            || !class_exists('RetrackersTorrentProjector', false)) {
            $this->assertTrue(false, 'update.php declares captured-bytes semantic metainfo authority');
            return;
        }
        $info = $this->rawInfoFixture();
        $initial = $this->metainfoWithRawInfo($info, '8:rtorrent0:');
        $otherInfo = 'd4:name5:othere';
        $replacement = $this->metainfoWithRawInfo($otherInfo);
        $path = $this->metainfoFixturePath('one-open-source.torrent');
        $replacementPath = $this->metainfoFixturePath('one-open-replacement.torrent');
        file_put_contents($path, $initial);
        file_put_contents($replacementPath, $replacement);
        $projector = $this->recordingTorrentProjector();
        $authority = new RetrackersMetainfoAuthority(
            $this->replacingFileReader($replacementPath),
            null,
            $projector,
        );
        $result = $authority->prepare(
            $path,
            strtoupper(sha1($info)),
            [['http://new']],
            [],
            false,
        );
        $this->assertTrue(
            $result['ok'] === true && $result['changed'] === true
            && $result['original'] === $initial && file_get_contents($path) === $replacement
            && $projector->constructionCount === 1
            && $projector->constructionInputs === [$initial]
            && strpos($result['candidate'], '4:info' . $info) !== false,
            'one Torrent receives captured bytes only after the raw hash gate despite pathname replacement',
        );

        $badPath = $this->metainfoFixturePath('hash-mismatch-source.torrent');
        file_put_contents($badPath, $initial);
        $badProjector = $this->recordingTorrentProjector();
        $bad = (new RetrackersMetainfoAuthority(null, null, $badProjector))->prepare(
            $badPath,
            str_repeat('0', 40),
            [['http://new']],
            [],
            false,
        );
        $this->assertTrue(
            $bad['ok'] === false && $bad['reason'] === 'source-hash-mismatch'
            && $badProjector->constructionCount === 0 && !array_key_exists('original', $bad),
            'a scanner/hash failure constructs no Torrent and exposes no unaccepted rollback authority',
        );
    }

    public function testTorrentProjectionMapsDecodeFailureAndRejectsNonStringTrackerShapes()
    {
        if (!class_exists('RetrackersTorrentProjector', false) || !$this->loadTorrentRuntime()) {
            $this->assertTrue(false, 'update.php declares the narrow captured Torrent projector');
            return;
        }
        if (!class_exists('RetrackersErroredTorrentProjector', false)) {
            eval(<<<'PHP'
class RetrackersErroredTorrentValue
{
	public function errors() { return(array(new Exception('decode failed'))); }
}
class RetrackersErroredTorrentProjector extends RetrackersTorrentProjector
{
	protected function constructTorrent($capture) { return(new RetrackersErroredTorrentValue()); }
}
PHP
            );
        }
        $failed = (new RetrackersErroredTorrentProjector())->project(
            $this->metainfoWithRawInfo($this->rawInfoFixture()),
            [],
            [],
            false,
        );
        $this->assertEquals(
            ['ok' => false, 'reason' => 'source-decode-failed'],
            $failed,
            'a Torrent parse error is classified without serializing the decoded object',
        );

        $projector = new RetrackersTorrentProjector();
        $badAnnounce = $this->metainfoWithRawInfo($this->rawInfoFixture(), '8:announcei1e');
        $this->assertEquals(
            ['ok' => false, 'reason' => 'candidate-tracker-projection-failed'],
            $projector->project($badAnnounce, [], [], false),
            'an integer announce cannot enter the logical tracker plan',
        );
        $badList = $this->metainfoWithRawInfo(
            $this->rawInfoFixture(),
            '13:announce-listd1:a1:be',
        );
        $this->assertEquals(
            ['ok' => false, 'reason' => 'candidate-tracker-projection-failed'],
            $projector->project($badList, [], [], false),
            'an announce-list dictionary cannot be reinterpreted as nested lists of strings',
        );
    }

    public function testTorrentProjectionNormalizesSparseLegacyTrackerMutations()
    {
        if (!class_exists('RetrackersTorrentProjector', false) || !$this->loadTorrentRuntime()) {
            $this->assertTrue(false, 'update.php declares normalized legacy tracker projection');
            return;
        }
        $info = $this->rawInfoFixture();
        $projector = new RetrackersTorrentProjector();
        $additionSource = $this->metainfoWithRawInfo(
            $info,
            '13:announce-listll10:http://dupee',
        );
        $addition = $projector->project(
            $additionSource,
            [['http://dup', 'http://new']],
            [],
            false,
        );
        $this->assertTrue(
            $addition['ok'] === true && $addition['changed'] === true
            && $addition['announce'] === null
            && $addition['announce_list'] === [['http://dup'], ['http://new']],
            'a partial duplicate removal keeps a dense nested tracker list',
        );

        $deletionSource = $this->metainfoWithRawInfo(
            $info,
            '13:announce-listll6:delete4:keepel5:otheree',
        );
        $deletion = $projector->project(
            $deletionSource,
            [],
            ['delete'],
            false,
        );
        $this->assertTrue(
            $deletion['ok'] === true && $deletion['changed'] === true
            && $deletion['announce'] === null
            && $deletion['announce_list'] === [['keep'], ['other']],
            'a partial tracker deletion keeps dense group and tier indexes',
        );
    }

    public function testTorrentProjectionStopsAfterFirstMatchingDeletionPattern()
    {
        if (!class_exists('RetrackersTorrentProjector', false) || !$this->loadTorrentRuntime()) {
            $this->assertTrue(false, 'update.php declares idempotent tracker deletion projection');
            return;
        }
        $source = $this->metainfoWithRawInfo(
            $this->rawInfoFixture(),
            '13:announce-listll13:http://deleteee',
        );
        foreach ([['delete', 'http'], ['delete', 'delete']] as $deletions) {
            $result = null;
            $failure = null;
            set_error_handler(function ($severity, $message, $file, $line) {
                throw new ErrorException($message, 0, $severity, $file, $line);
            });
            try {
                $result = (new RetrackersTorrentProjector())->project(
                    $source,
                    [],
                    $deletions,
                    false,
                );
            } catch (Throwable $error) {
                $failure = $error;
            } finally {
                restore_error_handler();
            }
            $this->assertTrue(
                $failure === null && is_array($result)
                && $result['ok'] === true && $result['changed'] === true
                && $result['announce'] === null && $result['announce_list'] === [],
                'overlapping or duplicate deletion patterns remove one tracker without warning twice',
            );
        }
    }

    public function testTorrentProjectionRejectsAnEmptyDeletionPatternDeterministically()
    {
        if (!class_exists('RetrackersTorrentProjector', false) || !$this->loadTorrentRuntime()) {
            $this->assertTrue(false, 'update.php declares deterministic non-empty deletion patterns');
            return;
        }
        $source = $this->metainfoWithRawInfo(
            $this->rawInfoFixture(),
            '13:announce-listll11:http://keepee',
        );
        $result = null;
        $failure = null;
        set_error_handler(function ($severity, $message, $file, $line) {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $result = (new RetrackersTorrentProjector())->project(
                $source,
                [],
                [''],
                false,
            );
        } catch (Throwable $error) {
            $failure = $error;
        } finally {
            restore_error_handler();
        }
        $this->assertTrue(
            $failure === null && $result
            === ['ok' => false, 'reason' => 'candidate-tracker-projection-failed'],
            'an empty deletion substring fails closed without version-dependent tracker mutation',
        );
    }

    public function testCapturedMetainfoBytesCannotBeReinterpretedAsAFilesystemPath()
    {
        if (!class_exists('RetrackersTorrentProjector', false) || !$this->loadTorrentRuntime()) {
            $this->assertTrue(false, 'update.php declares a captured-bytes-only Torrent construction');
            return;
        }
        global $retrackersUpdateTestProfile;
        $info = $this->rawInfoFixture();
        $capture = $this->metainfoWithRawInfo($info, '8:announce3:old');
        $current = getcwd();
        if ($current === false || !is_dir($retrackersUpdateTestProfile)
            || !chdir($retrackersUpdateTestProfile)) {
            $this->assertTrue(false, 'the isolated profile exists before creating a relative-path fixture');
            return;
        }
        try {
            $fixture = 'this file must never become Torrent input';
            $this->assertTrue(
                file_put_contents($capture, $fixture) === strlen($fixture),
                'the relative-path fixture is created inside the isolated profile',
            );
            $result = (new RetrackersTorrentProjector())->project(
                $capture,
                [['http://new']],
                [],
                false,
            );
        } finally {
            @unlink($capture);
            chdir($current);
        }
        $this->assertTrue(
            !file_exists($retrackersUpdateTestProfile . '/' . $capture),
            'the relative-path fixture is removed after the projection',
        );
        $this->assertTrue(
            $result['ok'] === true && $result['announce'] === 'old'
            && $result['announce_list'] === [['old'], ['http://new']],
            'captured bencode remains byte input even when identical bytes name a readable local file',
        );
    }

    public function testCandidateRewriteChangesOnlyTrackersAndPreservesRawProtectedSpans()
    {
        if (!class_exists('RetrackersMetainfoAuthority', false) || !$this->loadTorrentRuntime()) {
            $this->assertTrue(false, 'update.php declares the protected raw-envelope candidate rewrite');
            return;
        }
        $protectedInteger = (string) PHP_INT_MAX;
        $info = 'd1:zi' . $protectedInteger . 'e4:name1:xe';
        $resume = 'd1:zi2e1:ai1ee';
        $unknown = 'li' . $protectedInteger . 'e3:rawe';
        $rtorrent = 'd3:foo3:bare';
        $list = 'll10:http://oldel13:http://deleteee';
        $source = 'd'
            . '7:unknown' . $unknown
            . '8:rtorrent' . $rtorrent
            . '17:libtorrent_resume' . $resume
            . '4:info' . $info
            . '13:announce-list' . $list
            . '8:announce10:http://old'
            . 'e';
        $path = $this->metainfoFixturePath('protected-spans-source.torrent');
        file_put_contents($path, $source);
        $result = (new RetrackersMetainfoAuthority())->prepare(
            $path,
            strtoupper(sha1($info)),
            [['http://new']],
            ['delete'],
            true,
        );
        $expected = 'd'
            . '8:announce10:http://old'
            . '13:announce-listll10:http://newel10:http://oldee'
            . '4:info' . $info
            . '17:libtorrent_resume' . $resume
            . '7:unknown' . $unknown
            . 'e';
        $this->assertTrue(
            $result['ok'] === true && $result['changed'] === true
            && $result['original'] === $source && $result['candidate'] === $expected
            && $result['source_scan']['info_hash'] === strtoupper(sha1($info))
            && $result['candidate_scan']['info_hash'] === strtoupper(sha1($info)),
            'the candidate is key-sorted, drops rtorrent, rewrites trackers, and preserves raw protected bytes',
        );

        // The logical decoder now refuses integers PHP cannot write back exactly.
        // The raw scanner still admits their grammar, so refusal must retain the source.
        $unsupported = str_replace(
            'i' . $protectedInteger . 'e',
            'i' . $protectedInteger . '0e',
            $source,
        );
        $unsupportedInfo = str_replace(
            'i' . $protectedInteger . 'e',
            'i' . $protectedInteger . '0e',
            $info,
        );
        file_put_contents($path, $unsupported);
        $refused = (new RetrackersMetainfoAuthority())->prepare(
            $path,
            strtoupper(sha1($unsupportedInfo)),
            [['http://new']],
            ['delete'],
            true,
        );
        $this->assertSame(
            ['ok' => false, 'reason' => 'source-decode-failed',
                'original' => $unsupported],
            $refused,
            'an unrepresentable integer refuses the candidate and retains the exact original bytes',
        );
        $this->assertSame(
            $unsupported,
            file_get_contents($path),
            'the refused projection leaves the source file unchanged',
        );
    }

    public function testMetainfoAuthorityReturnsNoChangeWithoutAllocatingACandidate()
    {
        if (!class_exists('RetrackersMetainfoAuthority', false) || !$this->loadTorrentRuntime()) {
            $this->assertTrue(false, 'update.php declares a pure no-change metainfo result');
            return;
        }
        $info = $this->rawInfoFixture();
        $source = $this->metainfoWithRawInfo(
            $info,
            '8:rtorrent3:old8:announce10:http://old13:announce-listll10:http://oldee',
        );
        $path = $this->metainfoFixturePath('no-change-source.torrent');
        file_put_contents($path, $source);
        $result = (new RetrackersMetainfoAuthority())->prepare(
            $path,
            strtoupper(sha1($info)),
            [['http://old']],
            [],
            false,
        );
        $this->assertTrue(
            $result['ok'] === true && $result['changed'] === false
            && $result['original'] === $source && $result['candidate'] === null,
            'no tracker change retains rollback authority without dropping rtorrent or allocating output',
        );
    }

    public function testCandidateLengthUsesStableSubtractBeforeAddAtExactCap()
    {
        if (!class_exists('RetrackersBoundedLength', false)
            || !defined('RETRACKERS_METAINFO_CAP')) {
            $this->assertTrue(false, 'update.php declares the checked candidate length accumulator');
            return;
        }
        $length = new RetrackersBoundedLength();
        $this->assertTrue(
            $length->add(RETRACKERS_METAINFO_CAP - 1) && $length->add(1)
            && $length->total() === RETRACKERS_METAINFO_CAP,
            'exact candidate CAP is accepted with checked integer components',
        );
        $this->assertTrue(
            !$length->add(1) && !$length->add(-1)
            && !$length->add(PHP_INT_MAX) && $length->total() === RETRACKERS_METAINFO_CAP,
            'CAP+1, negative, and hostile platform integers are rejected before changing the total',
        );

        $many = new RetrackersBoundedLength();
        $accepted = true;
        for ($index = 0; $index < 1000000; $index++) {
            if (!$many->add(1)) {
                $accepted = false;
                break;
            }
        }
        $this->assertTrue(
            $accepted && $many->add(RETRACKERS_METAINFO_CAP - 1000000)
            && $many->total() === RETRACKERS_METAINFO_CAP && !$many->add(1)
            && $many->total() === RETRACKERS_METAINFO_CAP,
            'a hostile many-component plan remains exact and rejects overflow without an unchecked sum',
        );
    }

    public function testCandidateBuilderAcceptsExactCapAndRejectsRawSpanPlusNarrowCapPlusOne()
    {
        // The contract bounds each string, not allocator RSS for two simultaneous 64 MiB strings.
        // Measure the exact boundary without materializing it; exercise real output separately.
        foreach ([67108863, 67108864, 67108865, 33554432] as $size) {
            $body = '$size = ' . $size . ';' . "\n" . <<<'PHP'
$info = 'd4:name1:xe';
$hash = strtoupper(sha1($info));
$small = 'd4:info' . $info . 'e';
$builder = new RetrackersCandidateBuilder();
if ($size <= 67108864 && $size !== 33554432) {
$measure = new ReflectionMethod($builder, 'measure');
if (PHP_VERSION_ID < 80100) {
	$measure->setAccessible(true);
}
	$length = $measure->invoke($builder, array(array('kind' => 'raw',
		'source' => array('pair' => array('length' => $size - 2)))));
	$outcome = $length === $size ? 'preflight-accepted' : 'invalid';
} else {
	$scan = (new RetrackersBencodeScanner())->scan($small, $hash);
	$url = str_repeat('u', $size - 38);
	$projection = array('ok' => true, 'changed' => true,
		'announce' => $url, 'announce_list' => null);
	$result = $builder->build($small, $scan, $projection, $hash);
	$outcome = $result['ok'] ? 'materialized' : $result['reason'];
	$length = $result['ok'] ? strlen($result['candidate']) : 0;
}
echo PHP_VERSION, "\t", ini_get('memory_limit'), "\t", $size, "\t", $outcome,
	"\t", $length, "\t", memory_get_peak_usage(true), "\n";
PHP;
            $proof = $this->runBoundedMemoryChild($body);
            $expected = $size === 67108865 ? 'candidate-too-large'
                : ($size === 33554432 ? 'materialized' : 'preflight-accepted');
            $this->assertTrue(
                $proof !== false && $proof[2] === (string) $size
                && $proof[3] === $expected && $proof[4] === (string) ($size === 67108865 ? 0 : $size),
                '128M candidate boundary ' . $size . ' is ' . $expected . '; proof=' . json_encode($proof),
            );
        }
    }

    public function testMaximumHistoricalProjectionUsesTwoLazyReadsUnder128M()
    {
        $body = <<<'PHP'
class rTorrent
{
	public static function quoteCommandArg($value)
	{
		return('"' . str_replace(array('\\', '"'), array('\\\\', '\\"'), $value) . '"');
	}
}
class MaximumHistoricalAdapter extends RetrackersDirectRpcAdapter
{
	public $calls = 0;
	public function historicalBindingSample(&$failure = null)
	{
		$this->calls++;
		$names = array('foreign-0', 'foreign-1', 'foreign-2', 'foreign-3',
			'foreign-4', 'foreign-5', 'foreign-6', 'foreign-7');
		// Charge: names in list and map + 32-byte action digests + RR4 header + final digests.
		$remaining = 8388608 - 2 * 72 - 8 * 32 - 456;
		$list = '';
		$map = '';
		foreach ($names as $index => $name) {
			$length = min(1048576, $remaining);
			$remaining -= $length;
			$list .= '<value><string>' . $name . '</string></value>';
			$map .= '<member><name>' . $name . '</name><value><string>' .
				str_repeat('x', $length) . '</string></value></member>';
		}
		$slots = '';
		foreach (array('<array><data>' . $list . '</data></array>', '<struct>' . $map . '</struct>',
			'<array><data/></array>', '<array><data/></array>', '<struct/>') as $node) {
			$slots .= '<value><array><data><value>' . $node . '</value></data></array></value>';
		}
		unset($list, $map, $node);
		$body = '<?xml version="1.0"?><methodResponse><params><param><value><array><data>' .
			$slots . '</data></array></value></param></params></methodResponse>';
		unset($slots);
		$raw = 'Status: 200 OK' . "\r\n" . 'Content-Type: text/xml' . "\r\n" .
			'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body;
		unset($body);
		$sample = retrackersDecodeRestrictedRawResponse($raw, retrackersRestrictedPlanHistoricalBindingV2());
		unset($raw);
		return($sample);
	}
}
$adapter = new MaximumHistoricalAdapter();
$calls = 0;
$attestation = new RetrackersHistoricalLedgerAttestation(true, true, true, true);
$result = (new RetrackersStableHistoricalBinding($adapter))->consume('alice', null,
	$attestation, function ($decision) use (&$calls) {
		$calls++;
		return $decision['phase'] === 'BOOTSTRAP' && $decision['production_accepted'] === true;
	});
$ok = $result === array('ok' => true, 'consumer_result' => true) &&
	$adapter->calls === 2 && $calls === 1;
echo PHP_VERSION, "\t", ini_get('memory_limit'), "\t8388608\t",
	$ok ? 'accepted' : 'invalid', "\t", $calls, "\t", memory_get_peak_usage(true), "\n";
PHP;
        $proof = $this->runBoundedMemoryChild($body);
        $this->assertTrue(
            $proof !== false && $proof[2] === '8388608'
            && $proof[3] === 'accepted' && $proof[4] === '1',
            'two lazy maximum-projected raw samples reach exactly one production consumer under 128M; proof='
            . json_encode($proof),
        );
    }

    public function testCandidateAppenderBoundsRawAndGeneratedSlicesAndRejectsCrossing()
    {
        if (!class_exists('RetrackersBoundedAppender', false)) {
            $this->assertTrue(false, 'update.php declares the second bounded candidate append gate');
            return;
        }
        $generated = str_repeat('g', 65537);
        $appender = new RetrackersBoundedAppender(strlen($generated));
        $this->assertTrue(
            $appender->appendBytes($generated) && $appender->finish() === $generated
            && $appender->maxChunkLength() === 65536,
            'generated payload is appended only through slices no larger than 64 KiB',
        );

        $raw = 'prefix' . str_repeat('r', 131073) . 'suffix';
        $rawAppender = new RetrackersBoundedAppender(131073);
        $this->assertTrue(
            $rawAppender->appendSpan($raw, 6, 131073)
            && $rawAppender->finish() === str_repeat('r', 131073)
            && $rawAppender->maxChunkLength() === 65536,
            'raw capture spans are copied only through bounded offset slices',
        );

        $crossing = new RetrackersBoundedAppender(3);
        $crossing->appendBytes('ab');
        $before = $crossing->bytes();
        $this->assertTrue(
            !$crossing->appendBytes('cd') && $crossing->bytes() === $before
            && $crossing->finish() === false,
            'an inconsistent post-preflight append crossing rejects before changing prior output',
        );
        $span = new RetrackersBoundedAppender(1);
        $this->assertTrue(
            !$span->appendSpan('x', 1, 1) && $span->bytes() === '',
            'an out-of-range raw descriptor cannot append or mutate output',
        );
    }

    public function testFinalCandidateRescanRejectsInfoTrackerAndProtectedSpanMutations()
    {
        if (!class_exists('RetrackersCandidateBuilder', false) || !$this->loadTorrentRuntime()) {
            $this->assertTrue(false, 'update.php declares final candidate rescan and protected-span proof');
            return;
        }
        $info = $this->rawInfoFixture();
        $unknown = '3:raw';
        $source = $this->metainfoWithRawInfo($info, '7:unknown' . $unknown);
        $scanner = new RetrackersBencodeScanner();
        $sourceScan = $scanner->scan($source, strtoupper(sha1($info)));
        $projection = [
            'ok' => true,
            'changed' => true,
            'announce' => 'http://new',
            'announce_list' => [['http://new']],
        ];
        $builder = new RetrackersCandidateBuilder();
        $built = $builder->build($source, $sourceScan, $projection, strtoupper(sha1($info)));
        $this->assertTrue(
            $built['ok'] === true,
            'a valid logical tracker plan survives the final strict candidate scan',
        );
        $tamperedScan = $sourceScan;
        foreach ($tamperedScan['top'] as &$entry) {
            if (substr($source, $entry['key']['offset'], $entry['key']['length']) === 'unknown') {
                $entry['pair']['offset'] += $entry['key']['encoded_length'];
                $entry['pair']['length'] -= $entry['key']['encoded_length'];
            }
        }
        unset($entry);
        $this->assertEquals(
            ['ok' => false, 'reason' => 'candidate-hash-mismatch'],
            $builder->build($source, $tamperedScan, $projection, strtoupper(sha1($info))),
            'a candidate built from an inconsistent protected descriptor is rescanned before exposure',
        );
        $protected = str_replace('3:raw', '3:saw', $built['candidate']);
        $this->assertEquals(
            ['ok' => false, 'reason' => 'candidate-hash-mismatch'],
            $builder->validateCandidate(
                $source,
                $sourceScan,
                $protected,
                $projection,
                strtoupper(sha1($info)),
            ),
            'a byte-valid protected unknown-span mutation is rejected by final descriptor comparison',
        );
        $infoMutation = str_replace('1:x', '1:y', $built['candidate']);
        $this->assertEquals(
            ['ok' => false, 'reason' => 'candidate-hash-mismatch'],
            $builder->validateCandidate(
                $source,
                $sourceScan,
                $infoMutation,
                $projection,
                strtoupper(sha1($info)),
            ),
            'a raw info mutation is rejected by the final expected SHA-1 proof',
        );
        $trackerMutation = str_replace('http://new', 'http://bad', $built['candidate']);
        $this->assertEquals(
            ['ok' => false, 'reason' => 'candidate-tracker-projection-failed'],
            $builder->validateCandidate(
                $source,
                $sourceScan,
                $trackerMutation,
                $projection,
                strtoupper(sha1($info)),
            ),
            'a byte-valid tracker projection mutation is rejected before candidate exposure',
        );
    }

    public function testTask3SourceKeepsOneOpenPreflightAndBoundedRawSpanAllocation()
    {
        $source = file_get_contents(__DIR__ . '/../../../plugins/retrackers/update.php');
        $start = strpos($source, 'class RetrackersBoundedFileReader');
        $readerEnd = strpos($source, 'class RetrackersAnonymousStage');
        $end = strpos($source, 'class RetrackersRestrictedCodecError');
        $task3 = ($start === false || $end === false || $end <= $start) ? false
            : substr($source, $start, $end - $start);
        $reader = ($start === false || $readerEnd === false || $readerEnd <= $start) ? false
            : substr($source, $start, $readerEnd - $start);
        $this->assertTrue(
            is_string($reader)
            && substr_count($reader, '$this->openPath($path)') === 1
            && substr_count($reader, 'return(@fopen($path,') === 1
            && substr_count($reader, "@fopen('php://temp/maxmemory:1048576', 'w+b')") === 1
            && strpos($reader, 'file_get_contents') === false && strpos($reader, 'filesize(') === false,
            'Task 3 owns exactly one pathname open and has no unbounded or size-led pathname read',
        );

        $buildAt = is_string($task3) ? strrpos($task3, "\n    public function build(") : false;
        $build = $buildAt === false ? false : substr($task3, $buildAt);
        $measureAt = is_string($build) ? strpos($build, '$measured = $this->measure($plan);') : false;
        $allocateAt = is_string($build) ? strpos($build, 'new RetrackersBoundedAppender(') : false;
        $this->assertTrue(
            is_string($build) && $measureAt !== false && $allocateAt !== false
            && $measureAt < $allocateAt,
            'the complete logical plan is measured successfully before candidate allocation',
        );
        $this->assertTrue(
            is_string($build) && preg_match('/\$appender->appendSpan\(\s*\$source,/', $build) === 1
            && strpos($build, 'appendBytes(substr($source') === false && strpos($build, 'implode(') === false,
            'raw protected spans reach only the bounded offset appender without an eager full-span copy',
        );
        $this->assertTrue(
            is_string($task3) && strpos($task3, 'rSCGITransport::send') === false
            && strpos($task3, 'new rXMLRPCRequest') === false && strpos($task3, 'tempnam(') === false
            && strpos($task3, 'tmpfile(') === false,
            'Task 3 remains RPC-free and creates no staging artifact',
        );
    }

    public function testTask3FailuresStayRpcFreeAndCreateNoCandidateArtifacts()
    {
        if (!class_exists('RetrackersMetainfoAuthority', false)
            || !$this->installRawTransportDouble()) {
            $this->assertTrue(false, 'Task 3 failure purity can be observed with an isolated RPC sentinel');
            return;
        }
        $root = $this->metainfoFixturePath('pure-failures');
        mkdir($root, 0700);
        $invalidPath = $root . '/invalid.torrent';
        $hashPath = $root . '/hash.torrent';
        file_put_contents($invalidPath, 'not-bencode');
        $info = $this->rawInfoFixture();
        file_put_contents($hashPath, $this->metainfoWithRawInfo($info));
        $before = scandir($root);
        rSCGITransport::$calls = [];
        $authority = new RetrackersMetainfoAuthority();
        $failures = [
            $authority->prepare($root . '/absent.torrent', strtoupper(sha1($info)), [], [], false),
            $authority->prepare($invalidPath, strtoupper(sha1($info)), [], [], false),
            $authority->prepare($hashPath, str_repeat('0', 40), [], [], false),
        ];
        $this->assertTrue(
            $failures[0]['reason'] === 'source-unreadable'
            && $failures[1]['reason'] === 'source-bencode-invalid'
            && $failures[2]['reason'] === 'source-hash-mismatch'
            && rSCGITransport::$calls === [] && scandir($root) === $before,
            'open, scanner, and hash failures perform no RPC and create no candidate or rollback artifact',
        );
    }

    public function testCliValidationAcceptsOnlyAnAuthenticatedDenseHandoff()
    {
        if (!function_exists('retrackersParseCliArgv')) {
            $this->assertTrue(false, 'update.php declares the pure CLI parser');
            return;
        }

        $hash = '0123456789ABCDEF0123456789ABCDEF01234567';
        $user = 'user_42-name';
        $localId = '89ABCDEF0123456789ABCDEF0123456789ABCDEF';
        $handoff = 'v1:original:1:' . $localId . ':' . hash('sha256', $user);
        $parsed = retrackersParseCliArgv(['update.php', $hash, $user, $handoff]);

        $this->assertEquals([
            'hash' => $hash,
            'user' => $user,
            'state' => '1',
            'local_id' => $localId,
            'handoff' => $handoff,
        ], $parsed, 'a dense canonical CLI handoff is accepted without runtime work');
        $this->assertTrue(
            retrackersParseCliArgv(['update.php', strtolower($hash), $user, $handoff]) === false,
            'a lowercase torrent hash is rejected',
        );
        $this->assertTrue(
            retrackersParseCliArgv(['update.php', $hash, 'User', $handoff]) === false,
            'a non-canonical user is rejected',
        );
        $this->assertTrue(
            retrackersParseCliArgv(['update.php', $hash, $user,
                'v1:original:1:' . $localId . ':' . hash('sha256', 'other-user')]) === false,
            'a handoff token for another user is rejected',
        );
        $this->assertTrue(
            retrackersParseCliArgv(['update.php', $hash, $user,
                'v1:original:2:' . $localId . ':' . hash('sha256', $user)]) === false,
            'an invalid captured state is rejected',
        );
        $this->assertTrue(
            retrackersParseCliArgv([0 => 'update.php', 2 => $hash, 3 => $user, 4 => $handoff]) === false,
            'sparse argv keys are rejected before they can be reindexed',
        );
        $this->assertTrue(
            retrackersParseCliArgv(['update.php', $hash, '',
                'v1:original:0:' . $localId . ':' . hash('sha256', '')]) !== false,
            'an empty canonical user is accepted',
        );
    }

    public function testCliValidationRejectsNonStringsAndTrailingNewlines()
    {
        $hash = '0123456789ABCDEF0123456789ABCDEF01234567';
        $user = 'user_42-name';
        $localId = '89ABCDEF0123456789ABCDEF0123456789ABCDEF';
        $handoff = 'v1:original:1:' . $localId . ':' . hash('sha256', $user);
        $values = ['update.php', $hash, $user, $handoff];
        foreach ([0, 1, 2, 3] as $slot) {
            foreach ([['not-a-string'], new stdClass()] as $invalid) {
                $argv = $values;
                $argv[$slot] = $invalid;
                $result = $this->parseWithoutFatal($argv, $error);
                $this->assertTrue(
                    $error === null && $result === false,
                    'non-string argv slot ' . $slot . ' is rejected without a warning or TypeError',
                );
            }
        }

        $result = $this->parseWithoutFatal(['update.php', $hash . "\n", $user, $handoff], $error);
        $this->assertTrue($error === null && $result === false, 'a torrent-hash trailing newline is rejected');
        $newlineUser = $user . "\n";
        $result = $this->parseWithoutFatal(['update.php', $hash, $newlineUser,
            'v1:original:1:' . $localId . ':' . hash('sha256', $newlineUser)], $error);
        $this->assertTrue($error === null && $result === false, 'a user trailing newline is rejected');
        $result = $this->parseWithoutFatal(['update.php', $hash, $user, $handoff . "\n"], $error);
        $this->assertTrue($error === null && $result === false, 'a handoff trailing newline is rejected');
    }

    public function testInvalidCliArgvExitsBeforeLoadingOrWritingRuntimeDependencies()
    {
        if (!function_exists('exec') || PHP_BINARY === '') {
            $this->assertTrue(false, 'a PHP subprocess is required to test the CLI exit boundary');
            return;
        }

        $root = sys_get_temp_dir() . '/rutorrent-retrackers-invalid-cli-' . getmypid();
        $this->removeTree($root);
        mkdir($root, 0700);
        $profile = $root . '/profile';
        mkdir($profile, 0700);
        $report = $root . '/report.json';
        $errorLog = $root . '/error.log';
        $script = $root . '/entry.php';
        $update = realpath(__DIR__ . '/../../../plugins/retrackers/update.php');
        file_put_contents($script, '<?php' . "\n"
            . 'putenv(' . var_export('RU_PROFILE_PATH=' . $profile, true) . ');' . "\n"
            . 'ini_set(' . var_export('log_errors', true) . ', ' . var_export('1', true) . ');' . "\n"
            . 'ini_set(' . var_export('error_log', true) . ', ' . var_export($errorLog, true) . ');' . "\n"
            . 'unset($_SERVER[' . var_export('REMOTE_USER', true) . ']);' . "\n"
            . 'register_shutdown_function(function () {' . "\n"
            . '    $profile = ' . var_export($profile, true) . ';' . "\n"
            . '    file_put_contents(' . var_export($report, true) . ', json_encode(array(' . "\n"
            . '        "included" => get_included_files(),' . "\n"
            . '        "profile" => array_values(array_diff(scandir($profile), array(".", ".."))),' . "\n"
            . '        "remote_user" => array_key_exists("REMOTE_USER", $_SERVER),' . "\n"
            . '        "error_log" => is_file(' . var_export($errorLog, true) . '),' . "\n"
            . '    )));' . "\n"
            . '});' . "\n"
            . 'require ' . var_export($update, true) . ';' . "\n");

        $output = [];
        $status = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 ' . escapeshellarg($script)
            . ' not-a-hash user v1:original:0:0123456789ABCDEF0123456789ABCDEF01234567:'
            . hash('sha256', 'user') . ' 2>&1', $output, $status);
        $observed = json_decode(file_get_contents($report), true);

        $this->assertTrue($status !== 0, 'invalid CLI argv exits with a failure status');
        $this->assertEquals([], $output, 'invalid CLI argv writes no diagnostic output');
        $this->assertEquals(
            [realpath($script), $update, realpath(dirname($update) . '/trackerurl.php'),
                realpath(dirname($update) . '/../../php/commandargs.php'),
                realpath(dirname($update) . '/../../php/utility/utility.php'),
                realpath(dirname($update) . '/../../php/cli-only.php')],
            $observed['included'],
            'invalid CLI argv includes only pure leaves, with no configuration, filesystem, or RPC dependency',
        );
        $this->assertEquals([], $observed['profile'], 'invalid CLI argv creates no profile files');
        $this->assertTrue($observed['remote_user'] === false, 'invalid CLI argv does not set a runtime user');
        $this->assertTrue($observed['error_log'] === false, 'invalid CLI argv does not log');
        $this->removeTree($root);
    }

    public function testRealCliUsesConfiguredScgiSocketWithoutPreseededGlobals()
    {
        $root = sys_get_temp_dir() . '/rr-cli-' . getmypid();
        @unlink($root . '/rpc.sock');
        $this->removeTree($root);
        mkdir($root, 0700);
        $profile = $root . '/profile';
        $temp = $root . '/tmp';
        mkdir($profile, 0700);
        mkdir($temp, 0700);
        $socket = $root . '/rpc.sock';
        $server = @stream_socket_server('unix://' . $socket, $errno, $error);
        if (!is_resource($server)) {
            @unlink($socket);
            $this->removeTree($root);
            $this->assertTrue(false, 'the private SCGI fixture binds: ' . $error);
            return;
        }
        $hash = str_repeat('A', 40);
        $user = 'alice';
        $handoff = 'v1:original:0:' . str_repeat('B', 40) . ':' . hash('sha256', $user);
        $environment = [
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'RU_PROFILE_PATH' => $profile,
            'RU_TEMP_DIRECTORY' => $temp,
            'RU_LOG_FILE' => $root . '/error.log',
            'RU_SCGI_HOST' => 'unix://' . $socket,
            'RU_SCGI_PORT' => '0',
        ];
        $process = @proc_open(
            [PHP_BINARY, '-c', __DIR__ . '/../../php-test.ini',
                '-d', 'variables_order=EGPCS', '-d', 'display_errors=stderr',
                realpath(__DIR__ . '/../../../plugins/retrackers/update.php'),
                $hash, $user, $handoff],
            [0 => ['pipe', 'r'], 1 => ['file', $root . '/stdout', 'w'],
                2 => ['file', $root . '/stderr', 'w']],
            $pipes,
            null,
            $environment,
        );
        if (!is_resource($process)) {
            fclose($server);
            @unlink($socket);
            $this->removeTree($root);
            $this->assertTrue(false, 'the standalone CLI child starts');
            return;
        }
        fclose($pipes[0]);
        $connection = @stream_socket_accept($server, 2);
        $accepted = is_resource($connection);
        $request = '';
        if (is_resource($connection)) {
            stream_set_blocking($connection, false);
            $deadline = microtime(true) + 1;
            do {
                $request .= (string) @fread($connection, 8192);
                if (strpos($request, 'system.listMethods') !== false || feof($connection)) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            fclose($connection);
        }
        fclose($server);
        $deadline = microtime(true) + 1.5;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        $timedOut = $status['running'];
        if ($timedOut) {
            proc_terminate($process, 9);
        }
        $exit = $status['exitcode'];
        $closed = proc_close($process);
        if ($exit < 0) {
            $exit = $closed;
        }
        $stderr = file_get_contents($root . '/stderr');
        $log = is_file($root . '/error.log') ? file_get_contents($root . '/error.log') : '';
        @unlink($socket);
        $this->removeTree($root);
        $this->assertTrue(
            !$timedOut && strpos($stderr, 'Fatal error') === false,
            'the real CLI child finishes within the deadline without a PHP fatal',
        );
        $this->assertTrue(
            $accepted && strpos($request, 'system.listMethods') !== false,
            'the real CLI sends its first RPC to the configured private Unix SCGI socket',
        );
        $this->assertTrue(
            $exit === 1 && strpos($log, 'closed-before-headers') !== false,
            'the closed fixture produces one bounded, classified SCGI refusal',
        );
    }

    public function testWorkerFailureRecorderPersistsOnlyCanonicalHashAndClosedReason()
    {
        if (!function_exists('exec') || PHP_BINARY === '') {
            $this->assertTrue(
                false,
                'a PHP subprocess is required to isolate the persistent diagnostic sink',
            );
            return;
        }
        $root = sys_get_temp_dir() . '/rutorrent-retrackers-recorder-' . getmypid();
        $this->removeTree($root);
        mkdir($root, 0700);
        $script = $root . '/record.php';
        $update = realpath(__DIR__ . '/../../../plugins/retrackers/update.php');
        $hash1 = str_repeat('A', 40);
        $hash2 = str_repeat('B', 40);
        $raw = "<?xml fault>\npassword=secret https://tracker.invalid/passkey /private/session";
        file_put_contents($script, '<?php' . "\n"
            . 'define("RETRACKERS_IMPORT_ONLY", true);' . "\n"
            . 'class FileUtil { public static $records = array(); public static function toLog($value) {' . "\n"
            . '    self::$records[] = $value;' . "\n"
            . '} }' . "\n"
            . 'require ' . var_export($update, true) . ';' . "\n"
            . '$first = new RetrackersWorkerRpcAdapter(' . var_export($hash1, true) . ');' . "\n"
            . '$first->recordRecoveryFailure(' . var_export($raw, true) . ');' . "\n"
            . '$second = new RetrackersWorkerRpcAdapter(' . var_export($hash2, true) . ');' . "\n"
            . '$second->recordRecoveryFailure("load-fence-pending");' . "\n"
            . 'echo json_encode(FileUtil::$records);' . "\n");
        $output = [];
        $status = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 ' . escapeshellarg($script)
            . ' 2>&1', $output, $status);
        $records = json_decode(implode("\n", $output), true);
        $this->assertEquals(
            [
                'retrackers-recovery: ' . $hash1 . ' lifecycle-unsupported',
                'retrackers-recovery: ' . $hash2 . ' load-fence-pending',
            ],
            $records,
            'the persistent recorder accepts only a canonical hash and closed local classification',
        );
        $this->assertTrue(
            $status === 0 && strpos(implode("\n", $output), 'password=secret') === false
            && strpos(implode("\n", $output), 'tracker.invalid') === false
            && strpos(implode("\n", $output), '/private/session') === false,
            'adversarial fault text never reaches the persistent diagnostic record',
        );
        $this->removeTree($root);
    }

    public function testCapturedDirectStringResponsesSelectTheirMeasuredSerializerFamily()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $plan = retrackersRestrictedPlanDirectScalar('string');
        $old = retrackersDecodeRestrictedRawResponse($this->capturedRaw('rt098-client-version'), $plan);
        $new = retrackersDecodeRestrictedRawResponse($this->capturedRaw('rt1621-client-version'), $plan);
        $this->assertTrue(
            $old['ok'] === true && $old['family'] === 1 && $old['value'] === '0.9.8',
            'the literal 0.9.8 xmlrpc-c direct string capture is accepted without trimming',
        );
        $this->assertTrue(
            $new['ok'] === true && $new['family'] === 2 && $new['value'] === '0.16.21',
            'the literal 0.16.21 TinyXML2 direct string capture is accepted',
        );
    }

    public function testCapturedDownloadRowsEnforceExactWidthAndUppercaseIdentities()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $plan = retrackersRestrictedPlanDownloadRows();
        foreach (['rt098-download-empty', 'rt1621-download-empty'] as $capture) {
            $decoded = retrackersDecodeRestrictedRawResponse($this->capturedRaw($capture), $plan);
            $this->assertTrue(
                $decoded['ok'] === true && $decoded['value'] === [],
                $capture . ' preserves its measured empty container layout',
            );
        }
        $old = retrackersDecodeRestrictedRawResponse($this->capturedRaw('rt098-download-populated'), $plan);
        $new = retrackersDecodeRestrictedRawResponse($this->capturedRaw('rt1621-download-populated'), $plan);
        $this->assertTrue(
            count($old['value']) === 1 && count($old['value'][0]) === 2,
            'the captured 0.9.8 local-id response has one exact width-two row',
        );
        $this->assertTrue(
            count($new['value']) === 2 && count($new['value'][1]) === 2,
            'the captured 0.16.21 local-id response has two exact width-two rows',
        );
    }

    public function testCapturedTrackerRowsRequireStringThenFourExplicitI8Cells()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $plan = retrackersRestrictedPlanTrackerRows();
        foreach (['rt098-trackers-populated', 'rt1621-trackers-populated'] as $capture) {
            $decoded = retrackersDecodeRestrictedRawResponse($this->capturedRaw($capture), $plan);
            $this->assertEquals(
                ['http://127.0.0.1:9/announce', '0', '1', '0', '1'],
                $decoded['value'][0],
                $capture . ' preserves the exact five tracker columns',
            );
        }
    }

    public function testHistoricalB5BuilderIsByteIdenticalToTheFrozenRequest()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $request = retrackersBuildHistoricalBindingRequestV2();
        $this->assertTrue(
            $request === $this->capturedRaw('b5-request'),
            'the B5 builder emits the literal captured request bytes',
        );
        $this->assertTrue(
            strlen($request) === 1820 && hash('sha256', $request)
            === 'ae96a2e5264798d84e4a35e981bbe99d8337820a93a07ff989e480b329b44210',
            'the B5 request has its frozen length and SHA-256',
        );
    }

    public function testCapturedDirectIntegerTagsAndFaultsRemainRequestSpecific()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $oldZero = retrackersDecodeRestrictedRawResponse(
            $this->capturedRaw('rt098-mutating-zero'),
            retrackersRestrictedPlanDirectScalar('i4'),
        );
        $newZero = retrackersDecodeRestrictedRawResponse(
            $this->capturedRaw('rt1621-mutating-zero'),
            retrackersRestrictedPlanDirectScalar('i8'),
        );
        $this->assertTrue(
            $oldZero['value'] === '0' && $newZero['value'] === '0',
            'the measured mutating zero uses exact i4 on 0.9.8 and i8 on 0.16.21',
        );
        foreach (['rt098-has-present', 'rt1621-has-present'] as $capture) {
            $decoded = retrackersDecodeRestrictedRawResponse(
                $this->capturedRaw($capture),
                retrackersRestrictedPlanDirectScalar('i8'),
            );
            $this->assertTrue($decoded['value'] === '1', $capture . ' accepts targeted explicit i8 one');
        }
        $oldFault = retrackersDecodeRestrictedRawResponse(
            $this->capturedRaw('rt098-direct-fault'),
            retrackersRestrictedPlanTrackerRows(),
        );
        $newFault = retrackersDecodeRestrictedRawResponse(
            $this->capturedRaw('rt1621-direct-fault'),
            retrackersRestrictedPlanTrackerRows(),
        );
        $this->assertTrue($oldFault['ok'] === false && $oldFault['fault']['code_type'] === 'i4'
            && $oldFault['fault']['code'] === '-501', 'the 0.9.8 missing-target direct fault is typed i4');
        $this->assertTrue($newFault['ok'] === false && $newFault['fault']['code_type'] === 'i8'
            && $newFault['fault']['code'] === '-500', 'the 0.16.21 missing-target direct fault is typed i8');
    }

    public function testCapturedGenericMapsDecodeEntitiesOnceAndPreserveEmptyAndLfStrings()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        foreach (['rt098-custom-map', 'rt1621-custom-map'] as $capture) {
            $decoded = retrackersDecodeRestrictedRawResponse(
                $this->capturedRaw($capture),
                retrackersRestrictedPlanGenericMap(),
            );
            $map = $this->pairsToMap($decoded['value']);
            $this->assertTrue(
                array_key_exists('pkg5-empty', $map) && $map['pkg5-empty'] === '',
                $capture . ' preserves a present empty custom value',
            );
            $this->assertTrue(
                $map['pkg5-special'] === "line1\nline2<&\"\\,tail",
                $capture . ' decodes predefined entities exactly once and preserves LF',
            );
        }
        $numeric = $this->replaceRawBodyOnce(
            $this->capturedRaw('rt1621-client-version'),
            '0.16.21',
            '0.16.2&#000049;',
        );
        $decoded = retrackersDecodeRestrictedRawResponse(
            $numeric,
            retrackersRestrictedPlanDirectScalar('string'),
        );
        $this->assertTrue(
            $decoded['value'] === '0.16.21',
            'a valid numeric reference with leading zeroes decodes to one UTF-8 value',
        );
        $once = $this->replaceRawBodyOnce(
            $this->capturedRaw('rt1621-client-version'),
            '0.16.21',
            '0.16.2&amp;#49;',
        );
        $decoded = retrackersDecodeRestrictedRawResponse(
            $once,
            retrackersRestrictedPlanDirectScalar('string'),
        );
        $this->assertTrue(
            $decoded['value'] === '0.16.2&#49;',
            'a predefined entity result is not recursively decoded as a numeric reference',
        );
    }

    public function testCapturedCoherentLedgerReadsBindListsMapsAndOwnKeyOrder()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $plan = retrackersRestrictedPlanLedger(['ma:1', 'ta:1']);
        foreach (['rt098-ledger-empty', 'rt1621-ledger-empty'] as $capture) {
            $decoded = retrackersDecodeRestrictedRawResponse($this->capturedRaw($capture), $plan);
            $this->assertTrue(
                $decoded['ok'] === true && $decoded['value'][0]['value'] === []
                && $decoded['value'][2]['value'] === '0' && $decoded['value'][3]['value'] === '0',
                $capture . ' accepts the exact empty list/map plus two absent own keys',
            );
        }
        foreach (['rt098-ledger-populated', 'rt1621-ledger-populated'] as $capture) {
            $decoded = retrackersDecodeRestrictedRawResponse($this->capturedRaw($capture), $plan);
            $this->assertTrue(
                $decoded['ok'] === true && count($decoded['value'][0]['value']) === 2
                && $decoded['value'][2]['value'] === '1' && $decoded['value'][3]['value'] === '0',
                $capture . ' accepts the measured populated list/map with ordered has-key results',
            );
        }
    }

    public function testCapturedMemberFaultDoesNotHideTheAdjacentLaterSuccess()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $plan = retrackersRestrictedPlanScalarBatch(['string', 'string', 'string']);
        foreach (['rt098-missing-method-batch', 'rt1621-missing-method-batch'] as $capture) {
            $decoded = retrackersDecodeRestrictedRawResponse($this->capturedRaw($capture), $plan);
            $this->assertTrue(
                $decoded['ok'] === true && $decoded['value'][0]['ok'] === true
                && $decoded['value'][1]['ok'] === false && $decoded['value'][1]['fault']['code'] === '-506'
                && $decoded['value'][2]['ok'] === true && $decoded['value'][2]['value'] !== '',
                $capture . ' consumes the fault slot and exposes the complete later success in order',
            );
        }
    }

    public function testHistoricalNaturalB5MemberFaultsRejectTheWholeMeasuredSample()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $plan = retrackersRestrictedPlanHistoricalBindingV2();
        foreach (['rt098-b5-natural-fault', 'rt1621-b5-natural-fault'] as $capture) {
            $this->assertTrue(
                retrackersDecodeRestrictedRawResponse($this->capturedRaw($capture), $plan) === false,
                $capture . ' rejects the whole five-slot sample after natural ledger member faults',
            );
        }
    }

    public function testHistoricalSyntheticLedgerCapturesProjectTypedStreamsButRemainNonProduction()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $expected = [
            'rt098-b5-synthetic-ledger' => [1,
                ['event_keys' => 1, 'actions' => 1, 'recovery_rows' => 1, 'ledger_keys' => 2],
                '0859838a79442b5db06c35d09c732d7c7112d3d8ce0cbda7870750a254c41068'],
            'rt1621-b5-synthetic-ledger' => [2,
                ['event_keys' => 12, 'actions' => 12, 'recovery_rows' => 2, 'ledger_keys' => 2],
                '6ba326e28fffa1955a1d102aca3fd666a471dcee3b81622008231b843e0e74d2'],
        ];
        foreach ($expected as $capture => $known) {
            $decoded = retrackersDecodeRestrictedRawResponse(
                $this->capturedRaw($capture),
                retrackersRestrictedPlanHistoricalBindingV2(),
            );
            $this->assertTrue(
                $decoded['ok'] === true && $decoded['family'] === $known[0]
                && $decoded['value']['counts'] === $known[1] && $decoded['value']['digest'] === $known[2]
                && $decoded['value']['production_accepted'] === false,
                $capture . ' projects its measured typed streams without becoming production acceptance',
            );
        }
    }

    public function testDecodedRecoveryRowsRemainSortedAtTheDecisionBoundary()
    {
        foreach ([3, 17] as $count) {
            $decoded = retrackersDecodeRestrictedRawResponse(
                $this->tinyHistoricalRecoveryResponse($count),
                retrackersRestrictedPlanHistoricalBindingV2(),
            );
            $packed = $decoded['value']['recovery_rows'];
            $this->assertTrue(
                $packed === $this->packedRecoveryRows4Range($count),
                'the raw decoder preserves canonical order across ' . $count . ' distinct hash rows',
            );
            $decisions = RetrackersRecoveryRows4Decisions::project($packed, $count);
            $this->assertTrue(
                is_array($decisions) && $decisions['ok'] === true,
                'raw-decoded recovery rows reach the real decision projector without an ordering refusal',
            );
        }
    }

    public function testHistoricalRecoveryRowsRetainOnePackedBoundedBuffer()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $decoded = retrackersDecodeRestrictedRawResponse(
            $this->capturedRaw('rt1621-b5-synthetic-ledger'),
            retrackersRestrictedPlanHistoricalBindingV2(),
        );
        $packed = is_array($decoded) ? $decoded['value']['recovery_rows'] : null;
        $this->assertTrue(
            is_string($packed),
            'RecoveryRows4 retains one packed string instead of nested row and cell zvals',
        );
        if (!is_string($packed)) {
            return;
        }
        $this->assertTrue(
            substr($packed, 0, 8) === "RR4\0" . pack('N', 2) && strlen($packed) === 254,
            'the packed recovery buffer carries its exact format, count, offsets, lengths, and bytes',
        );

        $raw = $this->tinyHistoricalRecoveryResponse(4096);
        $before = memory_get_usage(false);
        $large = retrackersDecodeRestrictedRawResponse(
            $raw,
            retrackersRestrictedPlanHistoricalBindingV2(),
        );
        $retained = memory_get_usage(false) - $before;
        $this->assertTrue(
            is_array($large) && is_string($large['value']['recovery_rows'])
            && strlen($large['value']['recovery_rows']) === 8 + 4096 * 96 && $retained < 1048576,
            '4096 recovery rows retain a single exact-size buffer without per-cell hash-table growth',
        );
    }

    public function testFrozenLegacyV1BodiesRemainLiteralV2RejectionEvidence()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $identities = [
            'rt098-v1-empty' => [579,
                'b9a8f7504aa9c2112a2591df8f97d153936bcdeaa393d256b944e96e791b2ac4'],
            'rt098-v1-populated' => [1912,
                'e0fd0e152f473c2cde4d4c5f309460f288e00f0a025eb208fafa0eb67f88c6cb'],
            'rt1621-v1-empty' => [492,
                'db548d9f026175cc87107b07ae79c79b3dfa4203b53c27bf35b5e488a7ab9f34'],
            'rt1621-v1-populated' => [1909,
                '3a3592dbb52793745ec458fc81301b607ba7dc02d5222e10e525f37b7886f723'],
        ];
        foreach ($identities as $capture => $identity) {
            $raw = $this->capturedRaw($capture);
            $body = substr($raw, strpos($raw, "\r\n\r\n") + 4);
            $this->assertTrue(
                strlen($body) === $identity[0] && hash('sha256', $body) === $identity[1],
                $capture . ' is the literal frozen HistoricalSampleV1 BODY identity',
            );
            $this->assertTrue(
                retrackersDecodeRestrictedRawResponse(
                    $raw,
                    retrackersRestrictedPlanHistoricalBindingV2(),
                ) === false,
                $capture . ' remains explicit V2 rejection evidence',
            );
        }
    }

    public function testRecoveryRowCardinalityAcceptsExactMaxAndRejectsMaxPlusOne()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $raw = $this->tinyHistoricalRecoveryResponse(16384);
        $exact = retrackersDecodeRestrictedRawResponse(
            $raw,
            retrackersRestrictedPlanHistoricalBindingV2(),
        );
        $this->assertTrue(
            is_array($exact) && $exact['value']['counts']['recovery_rows'] === 16384
            && strlen($exact['value']['recovery_rows']) === 8 + 16384 * 96,
            'RecoveryRows4 accepts exactly 16384 rows in one bounded packed buffer',
        );
        unset($raw, $exact);
        $this->assertTrue(
            retrackersDecodeRestrictedRawResponse(
                $this->tinyHistoricalRecoveryResponse(16385),
                retrackersRestrictedPlanHistoricalBindingV2(),
            ) === false,
            'RecoveryRows4 rejects row 16385 before retaining it',
        );
    }

    public function testCursorCountersAcceptExactValueAndMemberMaximaThenRejectNext()
    {
        $valueRaw = str_repeat('<value>', 262145);
        $valueCursor = new RetrackersRestrictedXmlCursor($valueRaw, 0, strlen($valueRaw), 2);
        $valueExact = true;
        try {
            for ($index = 0; $index < 262144; $index++) {
                $valueCursor->beginValue();
            }
        } catch (RetrackersRestrictedCodecError $error) {
            $valueExact = false;
        }
        $valueOverflow = false;
        try {
            $valueCursor->beginValue();
        } catch (RetrackersRestrictedCodecError $error) {
            $valueOverflow = true;
        }
        $this->assertTrue(
            $valueExact && $valueOverflow,
            'the global value counter accepts exactly 262144 values and rejects value 262145',
        );

        $memberRaw = str_repeat('<member>', 12289);
        $memberCursor = new RetrackersRestrictedXmlCursor($memberRaw, 0, strlen($memberRaw), 2);
        $memberExact = true;
        try {
            for ($index = 0; $index < 12288; $index++) {
                $memberCursor->beginMember();
            }
        } catch (RetrackersRestrictedCodecError $error) {
            $memberExact = false;
        }
        $memberOverflow = false;
        try {
            $memberCursor->beginMember();
        } catch (RetrackersRestrictedCodecError $error) {
            $memberOverflow = true;
        }
        $this->assertTrue(
            $memberExact && $memberOverflow,
            'the global member counter accepts exactly 12288 members and rejects member 12289',
        );
    }

    public function testOpaqueDepthAcceptsExactMaxAndRejectsMaxPlusOne()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $exact = retrackersDecodeRestrictedRawResponse(
            $this->tinyHistoricalEventResponse($this->tinyNestedArrayAction(32)),
            retrackersRestrictedPlanHistoricalBindingV2(),
        );
        $this->assertTrue(
            is_array($exact) && $exact['value']['counts']['actions'] === 1,
            'an opaque action accepts exact nested array depth 32',
        );
        $this->assertTrue(
            retrackersDecodeRestrictedRawResponse(
                $this->tinyHistoricalEventResponse($this->tinyNestedArrayAction(33)),
                retrackersRestrictedPlanHistoricalBindingV2(),
            ) === false,
            'an opaque action rejects nested array depth 33 before pushing its frame',
        );
    }

    public function testDecodedTextAcceptsExactMaxAndRejectsMaxPlusOne()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $exactRaw = $this->tinyHistoricalEventResponse($this->tinyOpaqueTextAction(0));
        $exact = retrackersDecodeRestrictedRawResponse(
            $exactRaw,
            retrackersRestrictedPlanHistoricalBindingV2(),
        );
        $this->assertTrue(
            is_array($exact) && $exact['value']['counts']['actions'] === 1,
            'the decoder accepts exactly 8388608 decoded text bytes across opaque children',
        );
        unset($exactRaw, $exact);
        $this->assertTrue(
            retrackersDecodeRestrictedRawResponse(
                $this->tinyHistoricalEventResponse($this->tinyOpaqueTextAction(1)),
                retrackersRestrictedPlanHistoricalBindingV2(),
            ) === false,
            'the decoder rejects decoded text byte 8388609 before appending it',
        );
    }

    public function testRetainedNamesAcceptExactMaxAndRejectMaxPlusOne()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $exactRaw = $this->tinyGenericNamesResponse(0);
        $exact = retrackersDecodeRestrictedRawResponse(
            $exactRaw,
            retrackersRestrictedPlanGenericMap(),
        );
        $this->assertTrue(
            is_array($exact) && count($exact['value']) === 512,
            'the decoder accepts exactly 2097152 retained name bytes',
        );
        unset($exactRaw, $exact);
        $this->assertTrue(
            retrackersDecodeRestrictedRawResponse(
                $this->tinyGenericNamesResponse(1),
                retrackersRestrictedPlanGenericMap(),
            ) === false,
            'the decoder rejects retained name byte 2097153 before retaining it',
        );
    }

    public function testProjectedOutputAcceptsExactMaxAndRejectsMaxPlusOne()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $exactRaw = $this->tinyProjectedRecoveryResponse(1047352);
        $exact = retrackersDecodeRestrictedRawResponse(
            $exactRaw,
            retrackersRestrictedPlanHistoricalBindingV2(),
        );
        $this->assertTrue(
            is_array($exact) && $exact['value']['counts']['recovery_rows'] === 8
            && strlen($exact['value']['recovery_rows']) === 8388608 - 448,
            'the compact retained projection accepts exactly 8388608 charged output bytes',
        );
        unset($exactRaw, $exact);
        $this->assertTrue(
            retrackersDecodeRestrictedRawResponse(
                $this->tinyProjectedRecoveryResponse(1047353),
                retrackersRestrictedPlanHistoricalBindingV2(),
            ) === false,
            'the compact retained projection rejects charged output byte 8388609',
        );
    }

    public function testDirectAdapterExposesOnlyTheClosedHistoricalRequestBinding()
    {
        if (!$this->requireCodecApi() || !$this->installRawTransportDouble()) {
            return;
        }
        $adapter = new RetrackersDirectRpcAdapter();
        $this->assertTrue(
            !is_callable([$adapter, 'send']),
            'production callers cannot supply an arbitrary payload and response plan',
        );

        global $scgi_host, $scgi_port;
        $scgi_host = '/tmp/retrackers-test.sock';
        $scgi_port = 0;
        rSCGITransport::$calls = [];
        rSCGITransport::$raw = $this->capturedRaw('rt1621-b5-synthetic-ledger');
        $failure = 'stale';
        $decoded = $adapter->historicalBindingSample($failure);
        $this->assertTrue(
            is_array($decoded) && $decoded['value']['counts']['recovery_rows'] === 2
            && $failure === rSCGITransport::$failureWrite
            && count(rSCGITransport::$calls) === 1
            && rSCGITransport::$calls[0]['arguments'][2] === $this->capturedRaw('b5-request'),
            'the named historical adapter binds the exact B5 payload to its immutable V2 response plan',
        );
    }

    public function testRequestSpecificPlansRejectDirectAndMemberShapeSwaps()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $swaps = [
            ['rt1621-client-version', retrackersRestrictedPlanGenericMap()],
            ['rt1621-custom-map', retrackersRestrictedPlanDownloadRows()],
            ['rt1621-download-populated', retrackersRestrictedPlanTrackerRows()],
            ['rt1621-trackers-populated', retrackersRestrictedPlanDownloadRows()],
            ['rt1621-ledger-populated', retrackersRestrictedPlanHistoricalBindingV2()],
            ['rt1621-b5-synthetic-ledger', retrackersRestrictedPlanLedger(['ma:1', 'ta:1'])],
            ['rt1621-missing-method-batch', retrackersRestrictedPlanHistoricalBindingV2()],
        ];
        foreach ($swaps as $index => $swap) {
            $this->assertTrue(
                retrackersDecodeRestrictedRawResponse(
                    $this->capturedRaw($swap[0]),
                    $swap[1],
                ) === false,
                'direct/member response shape swap ' . $index . ' cannot be reinterpreted by another request plan',
            );
        }
    }

    public function testDirectAdapterUsesOneRawOptionsCallAcrossOptionalLimits()
    {
        if (!$this->requireCodecApi() || !$this->installRawTransportDouble()) {
            return;
        }
        global $scgi_host, $scgi_port, $tempDirectory;
        $scgi_host = '/tmp/retrackers-test.sock';
        $scgi_port = 0;
        rSCGITransport::$raw = $this->capturedRaw('rt1621-b5-synthetic-ledger');
        $adapter = new RetrackersDirectRpcAdapter();
        $configurations = [[7, 8192], [7, null], [null, 8192], [null, null]];
        set_error_handler(function ($severity, $message, $file, $line) {
            if (strpos($message, 'assert():') === 0) {
                return(false);
            }
            throw new ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            foreach ($configurations as $configuration) {
                if ($configuration[0] === null) {
                    unset($GLOBALS['rpcTransferTimeOut']);
                } else {
                    $GLOBALS['rpcTransferTimeOut'] = $configuration[0];
                }
                if ($configuration[1] === null) {
                    unset($GLOBALS['rpcMaxResponseBytes']);
                } else {
                    $GLOBALS['rpcMaxResponseBytes'] = $configuration[1];
                }
                rSCGITransport::$calls = [];
                $failure = 'stale';
                $decoded = $adapter->historicalBindingSample($failure);
                $this->assertTrue(
                    is_array($decoded)
                    && $decoded['value']['counts']['recovery_rows'] === 2
                    && $failure === rSCGITransport::$failureWrite
                    && count(rSCGITransport::$calls) === 1,
                    'the optional timeout/cap configuration makes exactly one successful transport call',
                );
                $this->assertEquals(
                    [
                        'argument_count' => 6,
                        'arguments' => [$scgi_host, $scgi_port, $this->capturedRaw('b5-request'),
                            true, ['connectTimeout' => 0.25,
                                'transferTimeout' => $configuration[0], 'maxResponseBytes' => $configuration[1],
                                'responseMode' => rSCGITransport::RESPONSE_RAW,
                                'temporaryDirectory' => isset($tempDirectory) ? $tempDirectory : null], null],
                        'failure_after' => rSCGITransport::$failureWrite,
                    ],
                    rSCGITransport::$calls[0],
                    'the adapter supplies the exact RAW options, configured temporary directory and failure reference',
                );
            }
        } finally {
            restore_error_handler();
        }
    }

    public function testDirectAdapterNeverRetriesNullMalformedFaultOrDelayedRawReplies()
    {
        if (!$this->requireCodecApi() || !$this->installRawTransportDouble()) {
            return;
        }
        global $scgi_host, $scgi_port;
        $scgi_host = '/tmp/retrackers-test.sock';
        $scgi_port = 0;
        unset($GLOBALS['rpcTransferTimeOut'], $GLOBALS['rpcMaxResponseBytes']);
        $adapter = new RetrackersDirectRpcAdapter();
        set_error_handler(function ($severity, $message, $file, $line) {
            if (strpos($message, 'assert():') === 0) {
                return(false);
            }
            throw new ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            rSCGITransport::$calls = [];
            rSCGITransport::$returnNull = true;
            $failure = null;
            $this->assertTrue(
                $adapter->historicalBindingSample($failure) === false
                && $failure === 'transport-failed' && count(rSCGITransport::$calls) === 1,
                'a null transport reply fails after exactly one send',
            );

            rSCGITransport::$returnNull = false;
            rSCGITransport::$calls = [];
            rSCGITransport::$raw = 'not a framed reply';
            $failure = null;
            $this->assertTrue(
                $adapter->historicalBindingSample($failure) === false
                && $failure === 'malformed-response' && count(rSCGITransport::$calls) === 1,
                'a malformed RAW reply fails after exactly one send',
            );

            rSCGITransport::$calls = [];
            rSCGITransport::$raw = $this->capturedRaw('rt1621-b5-natural-fault');
            $failure = 'stale';
            $this->assertTrue(
                $adapter->historicalBindingSample($failure) === false
                && $failure === 'receipt-ledger-corrupt' && count(rSCGITransport::$calls) === 1,
                'a ledger member-fault sample retains its typed refusal after exactly one send',
            );

            rSCGITransport::$calls = [];
            rSCGITransport::$raw = $this->capturedRaw('rt1621-b5-synthetic-ledger');
            rSCGITransport::$delayMicros = 300000;
            $failure = null;
            $delayed = $adapter->historicalBindingSample($failure);
            $this->assertTrue(
                is_array($delayed)
                && $delayed['value']['counts']['recovery_rows'] === 2
                && count(rSCGITransport::$calls) === 1
                && rSCGITransport::$calls[0]['arguments'][4]['transferTimeout'] === null
                && rSCGITransport::$calls[0]['argument_count'] === 6
                && rSCGITransport::$calls[0]['arguments'][4]['responseMode'] === rSCGITransport::RESPONSE_RAW,
                'a delayed read remains governed by the unset transfer budget, not the 0.25 connect timeout',
            );
        } finally {
            rSCGITransport::$delayMicros = 0;
            restore_error_handler();
        }
    }

    public function testLifecycleMulticallRejectsACompletedBatchContainingOneFaultSlot()
    {
        if (!$this->requireCodecApi() || !$this->installRawTransportDouble()) {
            return;
        }
        global $scgi_host, $scgi_port;
        $scgi_host = '/tmp/retrackers-test.sock';
        $scgi_port = 0;
        rSCGITransport::$calls = [];
        rSCGITransport::$raw = $this->tinyScalarBatchResponseWithFault();
        $adapter = new RetrackersWorkerRpcAdapter();
        $adapter->setFamily(2);
        $failure = null;
        $result = $adapter->executeMulticall([
            ['method.set_key', ['rr.receipts.v1', 'ta:1', '1']],
            ['method.set_key', ['rr.receipts.v1', 'pv:' . str_repeat('1', 32), '1']],
            ['method.set_key', ['rr.receipts.v1', 'ta:1']],
        ], $failure);

        $this->assertTrue(
            $result === false && $failure === 'rpc-fault',
            'a completed system.multicall with one member fault is a classified RPC failure',
        );
        $this->assertTrue(
            count(rSCGITransport::$calls) === 1,
            'a member fault never retries or splits the protected batch',
        );
    }

    public function testLifecycleDirectMutationClassifiesATopLevelFault()
    {
        if (!$this->requireCodecApi() || !$this->installRawTransportDouble()) {
            return;
        }
        global $scgi_host, $scgi_port;
        $scgi_host = '/tmp/retrackers-test.sock';
        $scgi_port = 0;
        rSCGITransport::$calls = [];
        rSCGITransport::$raw = $this->capturedRaw('rt1621-direct-fault');
        $adapter = new RetrackersWorkerRpcAdapter();
        $adapter->setFamily(2);
        $failure = null;

        $this->assertTrue(
            $adapter->executeDirectMutation(
                'd.erase',
                [str_repeat('A', 40)],
                $failure,
            ) === false && $failure === 'rpc-fault',
            'a top-level XMLRPC fault from a mutation remains distinct from malformed transport data',
        );
        $this->assertTrue(
            count(rSCGITransport::$calls) === 1,
            'a direct mutation fault never retries the state-changing request',
        );
    }

    public function testFirstLedgerInsertionBindsItsMeasuredSerializerFamily()
    {
        if (!$this->requireCodecApi() || !$this->installRawTransportDouble()) {
            return;
        }
        global $scgi_host, $scgi_port;
        $scgi_host = '/tmp/retrackers-test.sock';
        $scgi_port = 0;
        foreach ([
            ['rt098-mutating-zero', 1],
            ['rt1621-mutating-zero', 2],
        ] as $case) {
            rSCGITransport::$calls = [];
            rSCGITransport::$raw = $this->capturedRaw($case[0]);
            $adapter = new RetrackersLifecycleRpcAdapter();
            $failure = null;
            $this->assertTrue(
                $adapter->ensureLedgerExists($failure) === true
                && $failure === null && $adapter->getFamily() === $case[1],
                $case[0] . ' binds the response family before any later ledger operation',
            );
            $this->assertTrue(
                count(rSCGITransport::$calls) === 1,
                $case[0] . ' performs one unsplit insertion request without a dialect retry',
            );
        }
    }

    public function testDuplicateLedgerReattestationAcceptsOnlyExactCapturedFamilyFaults()
    {
        if (!$this->requireCodecApi() || !$this->installRawTransportDouble()) {
            return;
        }
        global $scgi_host, $scgi_port;
        $scgi_host = '/tmp/retrackers-test.sock';
        $scgi_port = 0;
        foreach ([
            [1, '-503', '-502', 'i4', 'i8'],
            [2, '-500', '-501', 'i8', 'i4'],
        ] as $case) {
            $raw = $this->capturedDuplicateLedgerFault($case[0]);
            rSCGITransport::$calls = [];
            rSCGITransport::$raw = $raw;
            rSCGITransport::$rawResponder = null;
            $adapter = new RetrackersLifecycleRpcAdapter();
            $failure = null;
            $this->assertTrue(
                $adapter->ensureLedgerExists($failure) === true
                && $failure === null && $adapter->getFamily() === $case[0]
                && count(rSCGITransport::$calls) === 1,
                'family ' . $case[0] . ' exact measured duplicate fault permits re-attestation',
            );

            $variants = [
                $this->replaceRawBodyOnce($raw, 'Invalid key.', 'prefix Invalid key.'),
                $this->replaceRawBodyOnce($raw, 'Invalid key.', 'Invalid key. suffix'),
                $this->replaceRawBodyOnce($raw, $case[1], $case[2]),
                $this->replaceRawBodyOnce(
                    $this->replaceRawBodyOnce(
                        $raw,
                        '<' . $case[3] . '>',
                        '<' . $case[4] . '>',
                    ),
                    '</' . $case[3] . '>',
                    '</' . $case[4] . '>',
                ),
                substr($raw, 0, -1),
                $this->replaceRawBodyOnce($raw, '<methodResponse>', 'x<methodResponse>'),
                $this->replaceRawBodyOnce($raw, '</methodResponse>', '</methodResponse>x'),
            ];
            foreach ($variants as $index => $variant) {
                rSCGITransport::$calls = [];
                rSCGITransport::$raw = $variant;
                $adapter = new RetrackersLifecycleRpcAdapter();
                $failure = null;
                $this->assertTrue(
                    $adapter->ensureLedgerExists($failure) === false
                    && $failure === 'receipt-ledger-corrupt'
                    && count(rSCGITransport::$calls) === 1,
                    'family ' . $case[0] . ' non-exact duplicate fault variant ' . $index
                    . ' is rejected without a retry',
                );
            }
        }
    }

    public function testExistingLedgerPrivacyProbeBindsItsMeasuredSerializerFamily()
    {
        if (!$this->requireCodecApi() || !$this->installRawTransportDouble()) {
            return;
        }
        global $scgi_host, $scgi_port;
        $scgi_host = '/tmp/retrackers-test.sock';
        $scgi_port = 0;
        foreach ([
            ['rt098-direct-fault', '-501', 1],
            ['rt1621-direct-fault', '-500', 2],
        ] as $case) {
            rSCGITransport::$calls = [];
            rSCGITransport::$raw = $this->replaceRawBodyOnce(
                $this->capturedRaw($case[0]),
                $case[1],
                '-506',
            );
            $adapter = new RetrackersLifecycleRpcAdapter();
            $failure = null;
            $this->assertTrue(
                $adapter->directPrivacyCheck($failure) === true
                && $failure === null && $adapter->getFamily() === $case[2],
                $case[0] . ' binds the response family before reading an existing private ledger',
            );
            $this->assertTrue(
                count(rSCGITransport::$calls) === 1,
                $case[0] . ' performs one privacy probe without a dialect retry',
            );
        }
    }

    public function testLifecycleAttestationReadsSafeCoherentLedgerBeforePrivacyProbe()
    {
        if (!$this->requireCodecApi() || !$this->installRawTransportDouble()) {
            return;
        }
        global $scgi_host, $scgi_port;
        $scgi_host = '/tmp/retrackers-test.sock';
        $scgi_port = 0;
        rSCGITransport::$calls = [];
        $unsafeLedger = $this->tinyUnsafeLedgerResponse();
        $privacy = $this->replaceRawBodyOnce(
            $this->capturedRaw('rt1621-direct-fault'),
            '-500',
            '-506',
        );
        rSCGITransport::$rawResponder = function ($payload) use ($unsafeLedger, $privacy) {
            return(strpos($payload, '<methodName>system.multicall</methodName>') !== false
                ? $unsafeLedger : $privacy);
        };
        try {
            $adapter = new RetrackersLifecycleRpcAdapter();
            $failure = null;
            $this->assertTrue(
                $adapter->attestLedger($failure) === false
                && $failure === 'receipt-ledger-corrupt',
                'an unsafe ledger value is classified before any direct privacy execution',
            );
            $this->assertTrue(
                count(rSCGITransport::$calls) === 1
                && strpos(
                    rSCGITransport::$calls[0]['arguments'][2],
                    '<methodName>system.multicall</methodName>',
                ) !== false,
                'attestation reads the coherent ledger list and map before invoking its value',
            );
        } finally {
            rSCGITransport::$rawResponder = null;
        }
    }

    public function testWorkerAdoptionEvaluatesAbsentReceiptsInsteadOfNegatingCommandStrings()
    {
        $this->installRtorrentQuoteDouble();
        $tx = str_repeat('2', 32);
        $local = str_repeat('B', 40);
        $model = $this->lifecycleQueueAdapter([]);
        $reflect = new ReflectionClass($model);
        $invoke = function ($method, ...$arguments) use ($reflect, $model) {
            $method = $reflect->getMethod($method);
            if (PHP_VERSION_ID < 80100) {
                $method->setAccessible(true);
            }
            return($method->invokeArgs($model, $arguments));
        };
        $ledger = $reflect->getProperty('modelLedger');
        if (PHP_VERSION_ID < 80100) {
            $ledger->setAccessible(true);
        }
        $callback = RetrackersWorkerAdoptCallback::build($tx, str_repeat('A', 40), 'handoff', $local);
        $outer = $invoke('splitArguments', substr($callback->params()[2], 7));
        $already = $invoke('unquote', $outer[0]);
        $inner = $invoke('splitArguments', substr($invoke('unquote', $outer[2]), 7));
        $adopt = $invoke('unquote', $inner[0]);
        foreach ([
            [['wp:' . $local], false, true],
            [['wa:' . $tx], true, false],
            [['wp:' . $local, 'ma:1'], false, false],
        ] as $case) {
            $ledger->setValue($model, array_fill_keys($case[0], true));
            $this->assertTrue(
                $invoke('evaluatePredicate', $already, '') === $case[1]
                && $invoke('evaluatePredicate', $adopt, '') === $case[2],
                'the real adoption predicate distinguishes pending adopted and contained receipts with captured not semantics',
            );
        }
    }

    public function testRecoverySchedulerCommandsComeFromTheActiveVersionMap()
    {
        if (!function_exists('retrackersResolveSchedulerCommand')) {
            $this->assertTrue(
                false,
                'update.php declares the closed scheduler command resolver',
            );
            return;
        }
        global $retrackersUpdateTestCommands;
        $old = $retrackersUpdateTestCommands;
        try {
            $retrackersUpdateTestCommands = [
                'schedule' => 'schedule2',
                'schedule_remove' => 'schedule_remove2',
            ];
            $this->assertEquals(
                'schedule',
                retrackersResolveSchedulerCommand('schedule'),
                'the 0.9.x version map resolves its deprecated alias to canonical schedule',
            );
            $this->assertEquals(
                'schedule_remove',
                retrackersResolveSchedulerCommand('schedule_remove'),
                'the 0.9.x version map resolves its deprecated alias to canonical schedule_remove',
            );

            $retrackersUpdateTestCommands = [
                'schedule' => 'schedule',
                'schedule_remove' => 'schedule.remove',
            ];
            $this->assertEquals(
                'schedule',
                retrackersResolveSchedulerCommand('schedule'),
                'the 0.16.x version map avoids its disabled deprecated scheduler alias',
            );
            $this->assertEquals(
                'schedule.remove',
                retrackersResolveSchedulerCommand('schedule_remove'),
                'the 0.16.x version map avoids its disabled deprecated scheduler removal alias',
            );
        } finally {
            $retrackersUpdateTestCommands = $old;
        }
    }

    public function testSchedulerResolverCanonicalizesBothSupportedFamiliesWithoutStarTwo()
    {
        $this->installRtorrentQuoteDouble();
        global $retrackersUpdateTestCommands;
        $old = $retrackersUpdateTestCommands;
        $tx = str_repeat('2', 32);
        try {
            $wires = [];
            foreach ([
                ['schedule', 'schedule_remove'],
                ['schedule2', 'schedule_remove2'],
                ['schedule', 'schedule.remove'],
            ] as $pair) {
                $retrackersUpdateTestCommands = [
                    'schedule' => $pair[0], 'schedule_remove' => $pair[1]];
                $current = [];
                foreach (['la', 'ra'] as $phase) {
                    $failure = null;
                    $callback = RetrackersLoadDispatchCallback::build(
                        $tx,
                        $phase,
                        '/proc/123/fd/4',
                        'load.normal',
                        ['d.custom.set=x,y', 'd.custom.set=z,w'],
                        16777216,
                        $failure,
                    );
                    $this->assertTrue($callback instanceof RetrackersLoadDispatchCallback
                        && $failure === null, 'a coherent scheduler family seals the ' . $phase . ' load');
                    $current[] = $callback ? $callback->wire() : '';
                }
                $cleanup = RetrackersTerminalCleanupCallback::build($tx);
                $current[] = $cleanup ? retrackersBuildDirectRequest(
                    $cleanup->method(),
                    $cleanup->params(),
                ) : '';
                $this->assertTrue(
                    $current[2] !== ''
                    && strpos(implode('', $current), 'schedule2') === false
                    && strpos(implode('', $current), 'schedule_remove2') === false,
                    'all complete serialized callbacks omit deprecated star-two scheduler names',
                );
                $wires[] = $current;
            }
            $this->assertTrue(
                $wires[0] === $wires[1],
                'old aliases and canonical old commands seal byte-identical complete callback wires',
            );
            $this->assertTrue(
                $wires[0][0] === $wires[2][0] && $wires[0][1] === $wires[2][1]
                && str_replace('$schedule_remove=', '$schedule.remove=', $wires[0][2]) === $wires[2][2],
                'modern complete wires differ only in the canonical terminal removal command',
            );
            foreach ([['schedule2', 'schedule.remove'], ['', 'schedule.remove'],
                ['schedule', ''], ['schedule', 'd.erase'],
                ['schedule;d.erase=', 'schedule_remove']] as $pair) {
                $retrackersUpdateTestCommands = [
                    'schedule' => $pair[0], 'schedule_remove' => $pair[1]];
                foreach (['la', 'ra'] as $phase) {
                    $failure = null;
                    $callback = RetrackersLoadDispatchCallback::build(
                        $tx,
                        $phase,
                        '/proc/123/fd/4',
                        'load.normal',
                        ['d.custom.set=x,y', 'd.custom.set=z,w'],
                        16777216,
                        $failure,
                    );
                    $this->assertTrue(
                        $callback === false && $failure === 'scheduler-command-unsupported',
                        'a mixed or invalid family refuses the ' . $phase . ' obligation before a load exists',
                    );
                }
                $this->assertTrue(
                    RetrackersTerminalCleanupCallback::build($tx) === false,
                    'a mixed or invalid family cannot seal terminal cleanup either',
                );
            }
        } finally {
            $retrackersUpdateTestCommands = $old;
        }
    }

    public function testProductionWorkerHasNoCallableLegacyMutationOrStandaloneDStart()
    {
        $this->assertTrue(
            !function_exists('retrackersRunLegacyWorker'),
            'the production import exposes no callable legacy recovery worker',
        );
        $source = file_get_contents(__DIR__ . '/../../../plugins/retrackers/update.php');
        $this->assertTrue(
            strpos($source, 'function retrackersRunLegacyWorker') === false
            && preg_match('/new\s+rXMLRPCCommand\s*\(\s*["\']d\.start["\']/', $source) !== 1
            && strpos($source, 'rTorrent::sendTorrent(') === false,
            'the complete production worker has no legacy direct start or generic reload surface',
        );
    }

    public function testRecoverySchedulerResolverRejectsUnexpectedRuntimeMappings()
    {
        global $retrackersUpdateTestCommands;
        $old = $retrackersUpdateTestCommands;
        try {
            foreach ([
                ['schedule', 'schedule.remove'],
                ['schedule', 'method.insert'],
                ['schedule_remove', 'schedule'],
                ['schedule_remove', 'd.erase'],
            ] as $case) {
                $retrackersUpdateTestCommands[$case[0]] = $case[1];
                $this->assertTrue(
                    retrackersResolveSchedulerCommand($case[0]) === false,
                    $case[0] . ' rejects unexpected mapped command ' . $case[1],
                );
            }
        } finally {
            $retrackersUpdateTestCommands = $old;
        }
    }

    public function testLifecycleUsesTheAcceptedHistoricalFamilyBeforeItsFirstMutation()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('BOOTSTRAP');
        $fixture['sample']['family'] = 1;
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $failure = null;
        $result = RetrackersLifecycleCoordinator::init(
            'alice',
            '/plugin/update.php',
            '/usr/bin/php',
            $failure,
            $adapter,
        );

        $this->assertTrue(
            $result === true && $failure === null,
            'a stable family-one historical binding can complete bootstrap initialization',
        );
        $this->assertTrue(
            count($adapter->mutationFamilies) > 0
            && count(array_unique($adapter->mutationFamilies)) === 1
            && $adapter->mutationFamilies[0] === 1,
            'the accepted historical serializer family is installed before the first mutation',
        );
    }

    public function testLifecycleRejectsSerializerFamilyDriftBeforeAnyMutation()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('BOOTSTRAP');
        $fixture['sample']['family'] = 1;
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $adapter->setFamily(2);
        $failure = null;

        $this->assertTrue(
            RetrackersLifecycleCoordinator::init(
                'alice',
                '/plugin/update.php',
                '/usr/bin/php',
                $failure,
                $adapter,
            ) === false
            && $failure === 'profile-binding-unstable',
            'a historical response from another serializer family is never used for mutation',
        );
        $this->assertTrue(
            $adapter->callbackHistory === [],
            'serializer-family drift fails before the first state-changing request',
        );
    }

    public function testHistoricalEmptyDigestVectorsAreHardCodedIndependentKnownAnswers()
    {
        if (!function_exists('retrackersHistoricalEmptyDigestVectors')) {
            $this->assertTrue(false, 'update.php declares the HistoricalBindingSampleV2 digest projector');
            return;
        }
        $this->assertEquals(
            [
                'EventKeyDigestV1' => '6be78367aeebc5a5291678a69df08c1851c8146d292574dbbd6444bd4cf8adf4',
                'EventMapDigestV1' => 'e161a0c9b4fa03bde365367c3dad2e241612c5051f57ec679599eecc69509fb6',
                'RecoveryRowsDigestV1' => '6ff9698fefb3ae39bf1df57c2bc88ef40b372e6a053bc1a3ef0d776ca067b7a6',
                'LedgerKeyDigestV1' => '94b79f8e5caa8e944b32c7f23990dd2b226133255041e62ec8791907760cfa3c',
                'LedgerMapDigestV1' => '4d728a8a6967ca2b7abeaa3722e6bac56b59d6ddcf7f354fb6148c8c33b37d1f',
                'LedgerDigestV1' => '184b1f3b0661242c459bf97ae031874af765bd0b79c9a9a766414e3cb878729b',
                'V2 family 0x01' => '4a2991f206fbd40e09a4bbb54f586013f7d99b2a2a7468a5d6e80b818a848336',
                'V2 family 0x02' => '1605e0cd8fb833a0757fd866fa150230c6b1bf3532e382c86b6860a5b95962c2',
            ],
            retrackersHistoricalEmptyDigestVectors(),
            'the empty typed streams match the eight implementation-independent SHA-256 vectors',
        );
    }

    public function testRestrictedCodecRejectsNamedRawXmlAndSchemaMutations()
    {
        if (!$this->requireCodecApi()) {
            return;
        }
        $scalar = $this->capturedRaw('rt1621-client-version');
        $plan = retrackersRestrictedPlanDirectScalar('string');
        $mutations = [
            'leading-zero-content-length' => preg_replace('/Content-Length: 125/', 'Content-Length: 0125', $scalar),
            'body-prefix-bom' => $this->replaceRawBodyOnce($scalar, '<?xml', "\xEF\xBB\xBF<?xml"),
            'tinyxml-structural-crlf' => $this->replaceRawBodyOnce(
                $scalar,
                '<?xml version="1.0"?>',
                '<?xml version="1.0"?>' . "\r\n",
            ),
            'attribute' => $this->replaceRawBodyOnce($scalar, '<string>', '<string x="1">'),
            'comment' => $this->replaceRawBodyOnce(
                $scalar,
                '<methodResponse>',
                '<methodResponse><!-- foreign -->',
            ),
            'dtd' => $this->replaceRawBodyOnce(
                $scalar,
                '<methodResponse>',
                '<!DOCTYPE methodResponse><methodResponse>',
            ),
            'cdata' => $this->replaceRawBodyOnce($scalar, '0.16.21', '<![CDATA[0.16.21]]>'),
            'implicit-string' => $this->replaceRawBodyOnce($scalar, '<string>0.16.21</string>', '0.16.21'),
            'unknown-type' => $this->replaceRawBodyOnce(
                $scalar,
                '<string>0.16.21</string>',
                '<dateTime.iso8601>20261009T00:00:00</dateTime.iso8601>',
            ),
            'referenced-cr' => $this->replaceRawBodyOnce($scalar, '0.16.21', '0.16.21&#13;'),
            'uppercase-numeric-x' => $this->replaceRawBodyOnce($scalar, '0.16.21', '0.16.2&#X31;'),
            'literal-nul' => $this->replaceRawBodyOnce($scalar, '0.16.21', "0.16\0.21"),
            'malformed-utf8' => $this->replaceRawBodyOnce($scalar, '0.16.21', "0.16.\xC3\x28"),
            'second-root' => $this->replaceRawBodyOnce(
                $scalar,
                '</methodResponse>',
                '</methodResponse><methodResponse/>',
            ),
            'second-scgi-delimiter' => $this->replaceRawBodyOnce(
                $scalar,
                '</methodResponse>',
                '</methodResponse>' . "\r\n\r\n",
            ),
        ];
        foreach ($mutations as $name => $raw) {
            $this->assertTrue(
                retrackersDecodeRestrictedRawResponse($raw, $plan) === false,
                $name . ' is rejected by the bounded cursor codec',
            );
        }
        $this->assertTrue(
            retrackersDecodeRestrictedRawResponse(
                $this->capturedRaw('rt1621-partial-download-row'),
                retrackersRestrictedPlanDownloadRows(),
            ) === false,
            'the captured 0.16.21 partial row is rejected instead of treated as empty',
        );
        $leadingZero = $this->replaceRawBodyOnce(
            $this->capturedRaw('rt1621-trackers-populated'),
            '<string>http://127.0.0.1:9/announce</string></value><value><i8>0</i8>',
            '<string>http://127.0.0.1:9/announce</string></value><value><i8>00</i8>',
        );
        $this->assertTrue(
            retrackersDecodeRestrictedRawResponse(
                $leadingZero,
                retrackersRestrictedPlanTrackerRows(),
            ) === false,
            'a noncanonical leading-zero i8 tracker cell is rejected',
        );
        $duplicateMap = $this->replaceRawBodyOnce(
            $this->capturedRaw('rt1621-custom-map'),
            '<struct>',
            '<struct><member><name>pkg5-empty</name><value><string></string></value></member>',
        );
        $this->assertTrue(
            retrackersDecodeRestrictedRawResponse(
                $duplicateMap,
                retrackersRestrictedPlanGenericMap(),
            ) === false,
            'a duplicate once-decoded struct name is rejected',
        );
        $expandedEmptyArray = $this->replaceRawBodyOnce(
            $this->capturedRaw('rt1621-download-empty'),
            '<array><data/></array>',
            '<array><data></data></array>',
        );
        $this->assertTrue(
            retrackersDecodeRestrictedRawResponse(
                $expandedEmptyArray,
                retrackersRestrictedPlanDownloadRows(),
            ) === false,
            'a TinyXML2 empty array must keep its measured self-closing data layout',
        );
        $expandedEmptyStruct = $this->replaceRawBodyOnce(
            $this->capturedRaw('rt1621-ledger-empty'),
            '<struct/>',
            '<struct></struct>',
        );
        $this->assertTrue(
            retrackersDecodeRestrictedRawResponse(
                $expandedEmptyStruct,
                retrackersRestrictedPlanLedger(['ma:1', 'ta:1']),
            ) === false,
            'a TinyXML2 empty struct must keep its measured self-closing layout',
        );
    }

    public function testCanonicalHistoricalSafetyAndDeferActionsShareTheFrozenGrammar()
    {
        $this->installRtorrentQuoteDouble();
        $this->assertTrue(
            function_exists('retrackersBuildSafetyOnlyInsertAction'),
            'update.php declares the canonical safety-only action builder',
        );
        $this->assertTrue(
            function_exists('retrackersBuildDeferOnlyInsertAction'),
            'update.php declares the canonical defer-only action builder',
        );
        $this->assertTrue(
            class_exists('RetrackersHistoricalLedgerAttestation', false),
            'update.php declares the typed historical ledger attestation',
        );
        if (!function_exists('retrackersBuildSafetyOnlyInsertAction')
            || !function_exists('retrackersBuildDeferOnlyInsertAction')
            || !class_exists('RetrackersHistoricalLedgerAttestation', false)) {
            return;
        }
        $safety = base64_decode('YnJhbmNoPSJkLmN1c3RvbT1yZXRyYWNrZXJzLXJlY292ZXJ5IiwiYnJhbmNoPVwiZXF1YWw9ZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeS1hY2ssZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeVwiLFwiY2F0PVwiLFwiYnJhbmNoPVxcXCJlcXVhbD1kLmN1c3RvbT1yZXRyYWNrZXJzLXJlY292ZXJ5LWFjayxjYXQ9XFxcIixcXFwiYnJhbmNoPVxcXFxcXFwibWV0aG9kLmhhc19rZXk9cnIucmVjZWlwdHMudjEsJGQuY3VzdG9tPXJldHJhY2tlcnMtcmVjb3ZlcnlcXFxcXFxcIixcXFxcXFxcImQuY3VzdG9tLnNldD1yZXRyYWNrZXJzLXJlY292ZXJ5LWFjaywkZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeVxcXFxcXFwiLFxcXFxcXFwiY2F0PVxcXFxcXFwiXFxcIixcXFwiY2F0PVxcXCJcIiIsImJyYW5jaD1cIiRlcXVhbD1kLmN1c3RvbTM9LGNhdD0xXCIsXCJkLmN1c3RvbTMuc2V0PVwiLFwiY2F0PVwiIg==', true);
        $defer = base64_decode('YnJhbmNoPSJkLmN1c3RvbT1yZXRyYWNrZXJzLXJlY292ZXJ5IiwiYnJhbmNoPVwiZXF1YWw9ZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeS1hY2ssZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeVwiLFwiY2F0PVwiLFwiYnJhbmNoPVxcXCJlcXVhbD1kLmN1c3RvbT1yZXRyYWNrZXJzLXJlY292ZXJ5LWFjayxjYXQ9XFxcIixcXFwiYnJhbmNoPVxcXFxcXFwibWV0aG9kLmhhc19rZXk9cnIucmVjZWlwdHMudjEsJGQuY3VzdG9tPXJldHJhY2tlcnMtcmVjb3ZlcnlcXFxcXFxcIixcXFxcXFxcImQuY3VzdG9tLnNldD1yZXRyYWNrZXJzLXJlY292ZXJ5LWFjaywkZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeVxcXFxcXFwiLFxcXFxcXFwiY2F0PVxcXFxcXFwiXFxcIixcXFwiY2F0PVxcXCJcIiIsImJyYW5jaD1cIiRlcXVhbD1kLmN1c3RvbTM9LGNhdD0xXCIsXCJkLmN1c3RvbTMuc2V0PVwiLFwiY2F0PVxcXCIkbWV0aG9kLnNldF9rZXk9cnIucmVjZWlwdHMudjEsZHE6MSwxXFxcIixcXFwiJG1ldGhvZC5zZXRfa2V5PXJyLnJlY2VpcHRzLnYxLFxcXFxcXFwiJGNhdD1kaTosJGQubG9jYWxfaWQ9XFxcXFxcXCIsMVxcXCJcIiI=', true);
        $this->assertTrue(
            retrackersBuildSafetyOnlyInsertAction(false) === $safety,
            'the safety-only builder returns the independently frozen exact action bytes',
        );
        $this->assertTrue(
            retrackersBuildDeferOnlyInsertAction(false) === $defer,
            'the defer-only builder returns the independently frozen exact action bytes',
        );
        $this->assertTrue(
            hash('sha256', $safety)
            === 'c1ec79a6767399434309847606d9dda5f5d5eaf5d3d849e42c72b32a9dae83bb'
            && hash('sha256', $defer)
            === 'db46e1e6ec1e6857edddc610f5ef40e632390a2a7792901d185ea015ef9f404f',
            'the two canonical identities retain their independent frozen hashes',
        );
        $trusted = new RetrackersHistoricalLedgerAttestation(true, true, true, true);
        $public = new RetrackersHistoricalLedgerAttestation(false, true, true, true);
        $untrustedWriter = new RetrackersHistoricalLedgerAttestation(true, true, true, false);
        $this->assertTrue(
            $trusted->failure() === null && $trusted->writerTrusted(),
            'the typed attestation accepts all four explicit assurances',
        );
        $this->assertTrue(
            $public->failure() === 'receipt-ledger-corrupt',
            'a failed privacy assurance is classified as ledger corruption',
        );
        $this->assertTrue(
            $untrustedWriter->failure() === 'profile-binding-writer-untrusted',
            'absent exclusive-writer assurance has its own typed refusal',
        );
    }

    /**
     * The functional action installed under tadd_trackers1<user>. It is the only
     * one of the three variants that launches the worker, so it is the only one
     * whose exact bytes decide what a freshly inserted download does.
     */
    public function testTheFunctionalInsertActionComposesTheFrozenOrdinaryGrammar()
    {
        $this->installRtorrentQuoteDouble();
        $this->assertTrue(
            function_exists('retrackersBuildInsertAction'),
            'update.php declares the canonical functional insert action builder',
        );
        if (!function_exists('retrackersBuildInsertAction')) {
            return;
        }
        $action = retrackersBuildInsertAction(
            '/opt/rutorrent/plugins/retrackers/run.sh',
            '/usr/bin/php',
            'tester',
            false,
            false,
        );
        $expected = base64_decode('YnJhbmNoPSJkLmN1c3RvbT1yZXRyYWNrZXJzLXJlY292ZXJ5IiwiYnJhbmNoPVwiZXF1YWw9ZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeS1hY2ssZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeVwiLFwiY2F0PVwiLFwiYnJhbmNoPVxcXCJlcXVhbD1kLmN1c3RvbT1yZXRyYWNrZXJzLXJlY292ZXJ5LWFjayxjYXQ9XFxcIixcXFwiYnJhbmNoPVxcXFxcXFwibWV0aG9kLmhhc19rZXk9cnIucmVjZWlwdHMudjEsJGQuY3VzdG9tPXJldHJhY2tlcnMtcmVjb3ZlcnlcXFxcXFxcIixcXFxcXFxcImQuY3VzdG9tLnNldD1yZXRyYWNrZXJzLXJlY292ZXJ5LWFjaywkZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeVxcXFxcXFwiLFxcXFxcXFwiY2F0PVxcXFxcXFwiXFxcIixcXFwiY2F0PVxcXCJcIiIsImJyYW5jaD1cIiRlcXVhbD1kLmN1c3RvbTM9LGNhdD0xXCIsXCJkLmN1c3RvbTMuc2V0PVwiLFwiYnJhbmNoPVxcXCJkLmN1c3RvbT1jaGstbWV0YS1vbGRcXFwiLFxcXCJjYXQ9XFxcIixcXFwiYnJhbmNoPVxcXFxcXFwibWV0aG9kLmhhc19rZXk9cnIucmVjZWlwdHMudjEsbWE6MVxcXFxcXFwiLFxcXFxcXFwiY2F0PVxcXFxcXFwiLFxcXFxcXFwiYnJhbmNoPVxcXFxcXFxcXFxcXFxcXCJtZXRob2QuaGFzX2tleT1yci5yZWNlaXB0cy52MSx0YToxXFxcXFxcXFxcXFxcXFxcIixcXFxcXFxcXFxcXFxcXFwiY2F0PVxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiJG1ldGhvZC5zZXRfa2V5PXJyLnJlY2VpcHRzLnYxLGRxOjEsMVxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiLFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiJG1ldGhvZC5zZXRfa2V5PXJyLnJlY2VpcHRzLnYxLFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXCIkY2F0PWRpOiwkZC5sb2NhbF9pZD1cXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiLDFcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcIlxcXFxcXFxcXFxcXFxcXCIsXFxcXFxcXFxcXFxcXFxcImNhdD1cXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcIiRtZXRob2Quc2V0X2tleT1yci5yZWNlaXB0cy52MSxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiJGNhdD13aDosJGQubG9jYWxfaWQ9XFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcIiwxXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXCIsXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXCIkbWV0aG9kLnNldF9rZXk9cnIucmVjZWlwdHMudjEsXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcIiRjYXQ9d3A6LCRkLmxvY2FsX2lkPVxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXCIsMVxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiLFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiJGQuY3VzdG9tLnNldD1yZXRyYWNrZXJzLXJlY292ZXJ5LWFjayxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiJGNhdD12MTpvcmlnaW5hbDosJGQuc3RhdGU9LDosJGQubG9jYWxfaWQ9LDosXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXCI5YmJhNWM1M2EwNTQ1ZTBjODAxODRiOTQ2MTUzYzlmNTgzODdlM2JkMWQ0ZWUzNTc0MGYyOWFjMmU3MThiMDE5XFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXCJcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXCIsXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXCIkZC5jdXN0b20uc2V0PXJldHJhY2tlcnMtcmVjb3ZlcnksXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcIiRjYXQ9djE6b3JpZ2luYWw6LCRkLnN0YXRlPSw6LCRkLmxvY2FsX2lkPSw6LFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiOWJiYTVjNTNhMDU0NWUwYzgwMTg0Yjk0NjE1M2M5ZjU4Mzg3ZTNiZDFkNGVlMzU3NDBmMjlhYzJlNzE4YjAxOVxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcIlxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiLFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiJGV4ZWN1dGUudGhyb3cuYmc9e3NoLFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXCIvb3B0L3J1dG9ycmVudC9wbHVnaW5zL3JldHJhY2tlcnMvcnVuLnNoXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcIixcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiL3Vzci9iaW4vcGhwXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcIiwkZC5oYXNoPSxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwidGVzdGVyXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcIiwkZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeX1cXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcIixcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcIiRtZXRob2Quc2V0X2tleT1yci5yZWNlaXB0cy52MSxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiJGNhdD13aDosJGQubG9jYWxfaWQ9XFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcIlxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFxcXFwiXFxcXFxcXFxcXFxcXFxcIlxcXFxcXFwiXFxcIlwiIg==', true);
        $this->assertTrue(
            $action === $expected,
            'the functional builder returns the independently frozen exact action bytes',
        );
        $this->assertTrue(
            hash('sha256', $action)
            === 'ee377a980f354e313f803f0a1cf33fc94a06ea8e5875fb53028002f5b9d0d653',
            'the functional identity retains its frozen hash',
        );
    }

    /**
     * Safety comes from the hook never being able to stop a download: the launch
     * return is not an acknowledgement, so nothing here may leave a download
     * stopped if the worker never runs. The shipped tadd_trackers2 hook this
     * package replaces did carry d.stop.
     */
    public function testTheFunctionalInsertActionNeverStopsClosesOrErasesADownload()
    {
        $this->installRtorrentQuoteDouble();
        if (!function_exists('retrackersBuildInsertAction')) {
            $this->assertTrue(false, 'the functional insert action builder exists');
            return;
        }
        $action = retrackersBuildInsertAction(
            '/opt/rutorrent/plugins/retrackers/run.sh',
            '/usr/bin/php',
            'tester',
        );
        foreach (['d.stop', 'd.close', 'd.erase'] as $forbidden) {
            $this->assertTrue(
                strpos($action, $forbidden) === false,
                "the functional insert action carries no {$forbidden} in any branch",
            );
        }
    }

    /**
     * The ordinary path writes in one frozen order: hook-active receipt, pending
     * lease, ack, marker, launch, and only then the two-argument delete of the
     * receipt. A launch that threw therefore leaves the receipt behind, which is
     * what stops a later teardown from erasing a hook that may still be running.
     */
    public function testTheFunctionalInsertActionOrdersItsReceiptsAroundTheLaunch()
    {
        $this->installRtorrentQuoteDouble();
        if (!function_exists('retrackersBuildInsertAction')) {
            $this->assertTrue(false, 'the functional insert action builder exists');
            return;
        }
        $action = retrackersBuildInsertAction(
            '/opt/rutorrent/plugins/retrackers/run.sh',
            '/usr/bin/php',
            'tester',
        );
        $this->assertTrue(
            strpos($action, 'd.custom=chk-meta-old') !== false
            && strpos($action, 'd.custom1=,cat=.chk-meta') === false,
            'the insert path uses the checker marker without capturing a user label',
        );
        // The marker/ack head this action shares with the other two variants also
        // mentions the ack key, so ordering is measured inside the ordinary path
        // alone -- it begins at the hook-active receipt, the first thing written.
        $setActive = strpos($action, 'cat=wh:');
        $this->assertTrue($setActive !== false, 'the ordinary path writes a hook-active receipt');
        $ordinary = substr($action, $setActive);
        $setPending = strpos($ordinary, 'cat=wp:');
        $ack = strpos($ordinary, 'd.custom.set=retrackers-recovery-ack,');
        $marker = strpos($ordinary, 'd.custom.set=retrackers-recovery,');
        $launch = strpos($ordinary, 'execute.throw.bg={sh,');
        $clearActive = strrpos($ordinary, 'cat=wh:');
        $this->assertTrue($setPending !== false && $ack !== false && $marker !== false
            && $launch !== false, 'the ordinary path carries every frozen step');
        $this->assertTrue(
            $setPending < $ack && $ack < $marker && $marker < $launch,
            'the pending lease, the ack and the marker are all written before the launch',
        );
        $this->assertTrue(
            $clearActive > $launch,
            'the hook-active receipt is cleared only after the launch returns',
        );
        $this->assertTrue(
            substr_count($ordinary, 'cat=wh:') === 2,
            'the hook-active receipt is written once and cleared once',
        );
    }

    /**
     * execute.throw.bg takes an argv list, not a shell string. A configured PHP
     * or script path holding a space, comma, quote or backslash must therefore
     * reach the worker as one argument, and must not be able to add another.
     */
    public function testAnAwkwardScriptOrPhpPathCannotChangeTheLaunchArgvShape()
    {
        $this->installRtorrentQuoteDouble();
        if (!function_exists('retrackersBuildInsertAction')) {
            $this->assertTrue(false, 'the functional insert action builder exists');
            return;
        }
        $script = '/opt/ru torrent/a,b/"q"/back\\slash/run.sh';
        $php = '/usr/bin/php 8.5,rc';
        $user = 'te,st "er"';
        $action = retrackersBuildInsertAction($script, $php, $user);
        // Depth is the measurement. Every nesting layer escapes a backslash and a
        // quote once more, so a value that reached the launch through its own
        // quote sits exactly one layer deeper than one interpolated raw. Asserting
        // only that the raw value is absent proves nothing here: the outer layers
        // escape it either way.
        $escape = function ($value, $times) {
            for ($i = 0; $i < $times; $i++) {
                $value = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
            }
            return($value);
        };
        $this->assertTrue(
            strpos($action, $escape($script, 8)) !== false,
            'the script path is carried escaped through every nesting layer',
        );
        $this->assertTrue(
            strpos($action, $escape($script, 7)) === false,
            'the script path is not one layer short, which is what losing its own quote looks like',
        );
        $this->assertTrue(
            strpos($action, $escape($user, 8)) !== false,
            'the canonical user is carried escaped through every nesting layer',
        );
        $this->assertTrue(
            strpos($action, $escape($user, 7)) === false,
            'the canonical user is not one layer short',
        );
        // The launch is bracketed by two literals the builder never quotes. If an
        // awkward value had escaped its argument and added structure of its own,
        // their count would move; the argv shape is fixed by them staying at one.
        $this->assertTrue(
            substr_count($action, ',$d.hash=,') === 1,
            'the launch carries exactly one unquoted hash argument',
        );
        $this->assertTrue(
            substr_count($action, ',$d.custom=retrackers-recovery}') === 1,
            'the launch closes on exactly one unquoted marker argument',
        );
        $this->assertTrue(
            strpos($action, 'execute.throw.bg={sh,') !== false,
            'the launch keeps its argv-list form for an awkward path',
        );
        // The handoff binds to the user by token, and never carries the name.
        $this->assertTrue(
            strpos($action, hash('sha256', $user)) !== false,
            'the handoff carries the exact SHA-256 of the canonical user',
        );
        $this->assertTrue(
            hash('sha256', $action)
            !== hash('sha256', retrackersBuildInsertAction($script, $php, 'tester')),
            'the canonical user is bound into the action rather than ignored',
        );
    }

    /**
     * All three variants share one marker/ack head, so an ongoing transaction is
     * acknowledged identically whichever variant a profile happens to carry.
     */
    public function testAllThreeInsertVariantsShareTheMarkerAndAckHead()
    {
        $this->installRtorrentQuoteDouble();
        if (!function_exists('retrackersBuildInsertAction')) {
            $this->assertTrue(false, 'the functional insert action builder exists');
            return;
        }
        $functional = retrackersBuildInsertAction(
            '/opt/rutorrent/plugins/retrackers/run.sh',
            '/usr/bin/php',
            'tester',
        );
        $safety = retrackersBuildSafetyOnlyInsertAction();
        $defer = retrackersBuildDeferOnlyInsertAction();
        $head = substr($safety, 0, 456);
        $this->assertTrue(
            strlen($head) === 456 && substr($functional, 0, 456) === $head
            && substr($defer, 0, 456) === $head,
            'the functional, safety-only and defer-only actions share the frozen marker/ack head',
        );
        $this->assertTrue(
            $functional !== $safety && $functional !== $defer,
            'the functional action is distinct from both non-launching variants',
        );
    }

    public function testHistoricalTypedFailureSeparatesLedgerFaultsFromMalformedRaw()
    {
        $this->assertTrue(
            function_exists('retrackersDecodeHistoricalBindingResponseV2'),
            'update.php declares the closed typed historical decode seam',
        );
        if (!function_exists('retrackersDecodeHistoricalBindingResponseV2')) {
            return;
        }
        $nodes = $this->tinyHistoricalEmptyNodes();
        foreach ([0, 1, 2] as $slot) {
            $result = retrackersDecodeHistoricalBindingResponseV2(
                $this->tinyHistoricalResponseWithFault($nodes, $slot),
            );
            $this->assertTrue(
                $result === ['ok' => false, 'failure' => 'malformed-response'],
                'historical member fault slot ' . ($slot + 1) . ' remains a malformed sample',
            );
        }
        foreach ([3, 4] as $slot) {
            $result = retrackersDecodeHistoricalBindingResponseV2(
                $this->tinyHistoricalResponseWithFault($nodes, $slot),
            );
            $this->assertTrue(
                $result === ['ok' => false, 'failure' => 'receipt-ledger-corrupt'],
                'historical ledger fault slot ' . ($slot + 1) . ' is classified as corrupt',
            );
        }
        $eventMismatch = $nodes;
        $eventMismatch[0] = '<array><data><value><string>unrelated</string></value></data></array>';
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2(
                $this->tinyHistoricalResponse($eventMismatch),
            )
            === ['ok' => false, 'failure' => 'malformed-response'],
            'an event list/map mismatch remains malformed',
        );
        foreach ([3, 4] as $ledgerFaultSlot) {
            $this->assertTrue(
                retrackersDecodeHistoricalBindingResponseV2(
                    $this->tinyHistoricalResponseWithFault($eventMismatch, $ledgerFaultSlot),
                )
                === ['ok' => false, 'failure' => 'malformed-response'],
                'an event list/map mismatch outranks ledger member fault slot '
                    . ($ledgerFaultSlot + 1),
            );
        }
        $ledgerMismatch = $nodes;
        $ledgerMismatch[3] = '<array><data><value><string>ma:1</string></value></data></array>';
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2(
                $this->tinyHistoricalResponse($ledgerMismatch),
            )
            === ['ok' => false, 'failure' => 'receipt-ledger-corrupt'],
            'a ledger list/map mismatch is classified as corrupt',
        );
        $foreignLedger = $nodes;
        $foreignLedger[3] = '<array><data><value><string>foreign:key</string></value></data></array>';
        $foreignLedger[4] = '<struct><member><name>foreign:key</name><value><string>1</string>'
            . '</value></member></struct>';
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2(
                $this->tinyHistoricalResponse($foreignLedger),
            )
            === ['ok' => false, 'failure' => 'receipt-ledger-corrupt'],
            'a foreign ledger key is classified without exposing its value',
        );
        $eventAndForeignLedger = $foreignLedger;
        $eventAndForeignLedger[0] = $eventMismatch[0];
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2(
                $this->tinyHistoricalResponse($eventAndForeignLedger),
            )
            === ['ok' => false, 'failure' => 'malformed-response'],
            'an event list/map mismatch outranks decoded-ledger corruption',
        );
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2(
                $this->tinyHistoricalResponseWithFault($foreignLedger, 0),
            )
            === ['ok' => false, 'failure' => 'malformed-response'],
            'a malformed event fault outranks later decoded-ledger corruption',
        );
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2(
                $this->tinyHistoricalResponseWithFault($foreignLedger, 3),
            )
            === ['ok' => false, 'failure' => 'receipt-ledger-corrupt'],
            'a ledger fault combined with decoded-ledger corruption stays in the ledger bucket',
        );
        $lateMalformed = $foreignLedger;
        $lateMalformed[4] = '<i8>0</i8>';
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2(
                $this->tinyHistoricalResponse($lateMalformed),
            )
            === ['ok' => false, 'failure' => 'malformed-response'],
            'a later ledger-slot schema failure outranks earlier decoded-ledger corruption',
        );
        $duplicateList = $nodes;
        $duplicateList[3] = '<array><data><value><string>ma:1</string></value>'
            . '<value><string>ma:1</string></value></data></array>';
        $duplicateList[4] = '<struct><member><name>ma:1</name><value><string>1</string>'
            . '</value></member></struct>';
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2(
                $this->tinyHistoricalResponse($duplicateList),
            )
            === ['ok' => false, 'failure' => 'receipt-ledger-corrupt'],
            'a duplicate decoded ledger-list key is ledger corruption rather than a generic bound failure',
        );
        $duplicateMap = $nodes;
        $duplicateMap[3] = '<array><data><value><string>ma:1</string></value></data></array>';
        $duplicateMap[4] = '<struct><member><name>ma:1</name><value><string>1</string></value>'
            . '</member><member><name>ma:1</name><value><string>1</string></value></member></struct>';
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2(
                $this->tinyHistoricalResponse($duplicateMap),
            )
            === ['ok' => false, 'failure' => 'receipt-ledger-corrupt'],
            'a duplicate decoded ledger-map key is classified as ledger corruption',
        );
        $duplicateWithMalformedValue = $nodes;
        $duplicateWithMalformedValue[3]
            = '<array><data><value><string>ma:1</string></value></data></array>';
        $duplicateWithMalformedValue[4] = '<struct><member><name>ma:1</name>'
            . '<value><string>1</string></value></member><member><name>ma:1</name>'
            . '<value><i8>01</i8></value></member></struct>';
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2(
                $this->tinyHistoricalResponse($duplicateWithMalformedValue),
            )
            === ['ok' => false, 'failure' => 'malformed-response'],
            'a malformed duplicate-member value outranks the earlier duplicate-name semantic',
        );
        $wrongType = $nodes;
        $wrongType[3] = '<array><data><value><string>ma:1</string></value></data></array>';
        $wrongType[4] = '<struct><member><name>ma:1</name><value><i8>1</i8></value></member></struct>';
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2(
                $this->tinyHistoricalResponse($wrongType),
            )
            === ['ok' => false, 'failure' => 'receipt-ledger-corrupt'],
            'a well-formed non-string ledger scalar is classified as ledger corruption',
        );
        foreach (['<array><data/></array>', '<struct/>'] as $container) {
            $wrongContainer = $nodes;
            $wrongContainer[3]
                = '<array><data><value><string>ma:1</string></value></data></array>';
            $wrongContainer[4] = '<struct><member><name>ma:1</name><value>' . $container
                . '</value></member></struct>';
            $this->assertTrue(
                retrackersDecodeHistoricalBindingResponseV2(
                    $this->tinyHistoricalResponse($wrongContainer),
                )
                === ['ok' => false, 'failure' => 'receipt-ledger-corrupt'],
                'a bounded well-formed non-string ledger container is ledger corruption',
            );
        }
        $wrongValue = $nodes;
        $wrongValue[3] = '<array><data><value><string>ma:1</string></value></data></array>';
        $wrongValue[4] = '<struct><member><name>ma:1</name><value><string>2</string>'
            . '</value></member></struct>';
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2(
                $this->tinyHistoricalResponse($wrongValue),
            )
            === ['ok' => false, 'failure' => 'receipt-ledger-corrupt'],
            'an explicit non-one ledger value is classified as ledger corruption',
        );
        $overBoundWithForeign = $this->tinyHistoricalClaimNames(2049);
        $overBoundWithForeign[] = 'foreign:key';
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2(
                $this->tinyHistoricalResponse($this->tinyHistoricalLedgerNodes($overBoundWithForeign)),
            )
            === ['ok' => false, 'failure' => 'malformed-response'],
            'the profile-claim application bound outranks decoded-ledger corruption',
        );
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2('not framed')
            === ['ok' => false, 'failure' => 'malformed-response'],
            'non-SCGI input remains a malformed historical response',
        );
    }

    public function testHistoricalProfileClaimApplicationBoundaryIsExactAndGeneric()
    {
        $exact = retrackersDecodeHistoricalBindingResponseV2($this->tinyHistoricalResponse(
            $this->tinyHistoricalLedgerNodes($this->tinyHistoricalClaimNames(2048)),
        ));
        $this->assertTrue(
            is_array($exact) && $exact['ok'] === true
            && $exact['sample']['value']['counts']['ledger_keys'] === 2048,
            'the exact 2048-profile-claim application boundary is accepted by the codec',
        );
        $over = retrackersDecodeHistoricalBindingResponseV2($this->tinyHistoricalResponse(
            $this->tinyHistoricalLedgerNodes($this->tinyHistoricalClaimNames(2049)),
        ));
        $this->assertTrue(
            $over === ['ok' => false, 'failure' => 'malformed-response'],
            'the 2049th profile claim is a generic application-bound failure',
        );
    }

    public function testCapturedFamilyOneStructLedgerValueIsReceiptCorruption()
    {
        $before = '<member><name>ma:1</name>' . "\r\n"
            . '<value><string>1</string></value></member>';
        $after = '<member><name>ma:1</name>' . "\r\n"
            . '<value><struct>' . "\r\n" . '</struct></value></member>';
        $raw = $this->replaceRawBodyOnce(
            $this->capturedRaw('rt098-b5-synthetic-ledger'),
            $before,
            $after,
        );
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2($raw)
            === ['ok' => false, 'failure' => 'receipt-ledger-corrupt'],
            'a captured family-one well-formed struct ledger value is ledger corruption',
        );
    }

    public function testCapturedFamilyOneMalformedStructLedgerValueStaysMalformed()
    {
        $before = '<member><name>ma:1</name>' . "\r\n"
            . '<value><string>1</string></value></member>';
        $after = '<member><name>ma:1</name>' . "\r\n" . '<value><struct>' . "\r\n"
            . '<member><name>nested</name>' . "\r\n"
            . '<value><i4>01</i4></value></member>' . "\r\n"
            . '</struct></value></member>';
        $raw = $this->replaceRawBodyOnce(
            $this->capturedRaw('rt098-b5-synthetic-ledger'),
            $before,
            $after,
        );
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2($raw)
            === ['ok' => false, 'failure' => 'malformed-response'],
            'a malformed scalar inside a family-one struct remains a schema failure',
        );
    }

    public function testCapturedFamilyOneNestedEventStructRemainsRejected()
    {
        $before = '<value><string>d.state</string></value>' . "\r\n"
            . '<value><i4>0</i4></value>';
        $after = '<value><string>d.state</string></value>' . "\r\n"
            . '<value><struct>' . "\r\n" . '</struct></value>';
        $raw = $this->replaceRawBodyOnce(
            $this->capturedRaw('rt098-b5-synthetic-ledger'),
            $before,
            $after,
        );
        $this->assertTrue(
            retrackersDecodeHistoricalBindingResponseV2($raw)
            === ['ok' => false, 'failure' => 'malformed-response'],
            'a family-one nested struct remains outside the frozen foreign EventAction grammar',
        );
    }

    public function testRecoveryRows4ProjectsTheFrozenMarkerAckDecisionTableCompactly()
    {
        $this->assertTrue(
            class_exists('RetrackersRecoveryRows4Decisions', false),
            'update.php declares the compact one-pass RecoveryRows4 decision projector',
        );
        if (!class_exists('RetrackersRecoveryRows4Decisions', false)) {
            return;
        }
        $userHash = str_repeat('a', 64);
        $tx = str_repeat('b', 32);
        $rows = [];
        $markers = [
            ['', '', 'C'],
            ['original-equal', null, 'O'],
            ['original-empty', '', 'P'],
            ['v1:candidate-claim:' . $tx, '', 'A'],
            ['v1:rollback-claim:' . $tx, '', 'B'],
            ['v1:candidate-ready:' . $tx, null, 'R'],
            ['v1:rollback-ready:' . $tx, null, 'S'],
            ['v1:candidate-ready:' . $tx, '', 'I'],
            ['v1:rollback-ready:' . $tx, '', 'J'],
            ['', 'foreign-ack-secret', 'Q'],
            ['original-wrong', 'wrong-original-ack-secret', 'Q'],
            ['original-mismatched-local', '', 'Q'],
            ['v1:candidate-claim:' . $tx, 'claim-ack-secret', 'Q'],
            ['v1:candidate-ready:' . $tx, 'ready-wrong-ack-secret', 'Q'],
            ['unknown-marker-secret', '', 'Q'],
        ];
        foreach ($markers as $index => $markerCase) {
            $hash = str_pad(strtoupper(dechex($index + 1)), 40, '0', STR_PAD_LEFT);
            $localId = 'F' . str_pad(strtoupper(dechex($index + 1)), 39, '0', STR_PAD_LEFT);
            if (strncmp($markerCase[0], 'original-', 9) === 0) {
                $markerLocal = $markerCase[0] === 'original-mismatched-local' ? str_repeat('E', 40) : $localId;
                $marker = 'v1:original:1:' . $markerLocal . ':' . $userHash;
            } else {
                $marker = $markerCase[0];
            }
            $ack = $markerCase[1] === null ? $marker : $markerCase[1];
            $rows[] = [$hash, $localId, $marker, $ack];
        }
        $result = RetrackersRecoveryRows4Decisions::project($this->packedRecoveryRows4($rows), 15);
        $this->assertTrue(
            is_array($result) && $result['ok'] && $result['count'] === 15
            && $result['quarantine_count'] === 6
            && $this->recoveryDecisionClasses($result['packed']) === 'COPABRSIJQQQQQQ',
            'the frozen clean/owned/prefix/partial/ready/incomplete/quarantine table is exact',
        );
        $this->assertTrue(
            strpos($result['packed'], 'foreign-ack-secret') === false
            && strpos($result['packed'], 'wrong-original-ack-secret') === false
            && strpos($result['packed'], 'unknown-marker-secret') === false,
            'quarantine retains only bounded length/digest evidence, never arbitrary marker or ack bytes',
        );
        $this->assertTrue(
            strpos($result['packed'], $tx) !== false
            && strpos($result['packed'], $userHash) !== false,
            'canonical transaction and original ownership fields remain reusable compact authority',
        );
    }

    public function testRecoveryRows4RejectsTruncatedExtraDuplicateAndUnorderedPackedRecords()
    {
        $this->assertTrue(
            class_exists('RetrackersRecoveryRows4Decisions', false),
            'update.php declares the RecoveryRows4 structural revalidation boundary',
        );
        if (!class_exists('RetrackersRecoveryRows4Decisions', false)) {
            return;
        }
        $row1 = [str_repeat('0', 39) . '1', str_repeat('A', 40), '', ''];
        $row2 = [str_repeat('0', 39) . '2', str_repeat('B', 40), '', ''];
        $valid = $this->packedRecoveryRows4([$row1, $row2]);
        $cases = [
            'truncated-header' => substr($valid, 0, 7),
            'count-mismatch' => substr_replace($valid, pack('N', 3), 4, 4),
            'truncated-cell' => substr($valid, 0, -1),
            'extra-byte' => $valid . 'x',
            'duplicate-hash' => $this->packedRecoveryRows4([$row1,
                [$row1[0], $row2[1], '', '']]),
            'duplicate-local-id' => $this->packedRecoveryRows4([$row1,
                [$row2[0], $row1[1], '', '']]),
            'unordered' => $this->packedRecoveryRows4([$row2, $row1]),
            'invalid-identity' => $this->packedRecoveryRows4([['lowercase', $row1[1], '', '']]),
        ];
        foreach ($cases as $name => $packed) {
            $this->assertTrue(
                RetrackersRecoveryRows4Decisions::project(
                    $packed,
                    $name === 'invalid-identity' ? 1 : 2,
                ) === false,
                $name . ' fails before any recovery decision is exposed',
            );
        }
    }

    public function testHistoricalClassifierMapsEightObservationsToExactlySixPhases()
    {
        $this->installRtorrentQuoteDouble();
        $this->assertTrue(
            class_exists('RetrackersHistoricalBindingClassifier', false),
            'update.php declares the bounded historical phase classifier',
        );
        if (!class_exists('RetrackersHistoricalBindingClassifier', false)) {
            return;
        }
        $classifier = new RetrackersHistoricalBindingClassifier();
        $observations = ['BOOTSTRAP', 'IDLE_EMPTY_CURRENT', 'IDLE_CURRENT',
            'FIRST_INIT_OWNER', 'SECOND_INIT_OWNER', 'DONE_OWNER', 'CONTAIN_OWNER', 'CONTAINED'];
        $phases = [];
        foreach ($observations as $observation) {
            $fixture = $this->historicalStateFixture($observation);
            $result = $classifier->classify(
                $fixture['sample'],
                $fixture['caller'],
                $fixture['expected_functional'],
            );
            $this->assertTrue(
                $result['status'] === 'valid'
                && $result['phase'] === $fixture['phase']
                && $result['observation'] === $fixture['observation'],
                $observation . ' maps to its exact semantic phase without an alias phase',
            );
            $phases[$result['phase']] = true;
        }
        $phaseNames = array_keys($phases);
        sort($phaseNames, SORT_STRING);
        $this->assertEquals(
            ['BOOTSTRAP', 'CONTAINED', 'CONTAIN_OWNER', 'DONE_OWNER',
                'IDLE_CURRENT', 'INIT_OWNER'],
            $phaseNames,
            'the observation matrix contains six and only six phase names',
        );
    }

    public function testHistoricalClassifierRejectsProfileClaimEpochAndOwnerInvalidStates()
    {
        $this->installRtorrentQuoteDouble();
        $this->assertTrue(
            class_exists('RetrackersHistoricalBindingClassifier', false),
            'update.php declares the strict historical semantic classifier',
        );
        if (!class_exists('RetrackersHistoricalBindingClassifier', false)) {
            return;
        }
        $classifier = new RetrackersHistoricalBindingClassifier();
        $idle = $this->historicalStateFixture('IDLE_CURRENT');
        $value = $idle['sample']['value'];
        $actions = ['tadd_trackers1alice' => 'functional-alice-exact-bytes'];
        $semanticCases = [
            'singleton pair' => $this->historicalProjectionFixture($actions, $value['ledger_keys']),
            'malformed suffix' => $this->historicalProjectionFixture([
                'tadd_trackers1Alice' => 'functional-alice-exact-bytes',
                'tadd_trackers2Alice' => $this->historicalSafetyActionFixture()], $value['ledger_keys']),
            'wrong claim hash' => $this->historicalProjectionFixture([
                'tadd_trackers1alice' => 'functional-alice-exact-bytes',
                'tadd_trackers2alice' => $this->historicalSafetyActionFixture()], [
                    'pv:' . str_repeat('1', 32), 'pf:' . hash('sha256', 'alice') . ':' . str_repeat('f', 64)]),
            'orphan claim' => $this->historicalProjectionFixture([], [
                'pv:' . str_repeat('1', 32), 'pf:' . hash('sha256', 'alice') . ':' . str_repeat('f', 64)]),
            'duplicate claim' => $this->historicalProjectionFixture([
                'tadd_trackers1alice' => 'functional-alice-exact-bytes',
                'tadd_trackers2alice' => $this->historicalSafetyActionFixture()], [
                    'pv:' . str_repeat('1', 32),
                    'pf:' . hash('sha256', 'alice') . ':' . hash('sha256', 'functional-alice-exact-bytes'),
                    'pf:' . hash('sha256', 'alice') . ':' . str_repeat('e', 64)]),
            'non-string profile action' => $this->historicalProjectionFixture([
                'tadd_trackers1alice' => ['type' => 'array'],
                'tadd_trackers2alice' => $this->historicalSafetyActionFixture()], $value['ledger_keys']),
        ];
        $bobHash = hash('sha256', 'bob');
        $twoIdleLedger = $value['ledger_keys'];
        $twoIdleLedger[] = 'pf:' . $bobHash . ':' . hash('sha256', 'functional-bob-exact-bytes');
        $semanticCases['two functional idle profiles'] = $this->historicalProjectionFixture([
            'tadd_trackers1alice' => 'functional-alice-exact-bytes',
            'tadd_trackers2alice' => $this->historicalSafetyActionFixture(),
            'tadd_trackers1bob' => 'functional-bob-exact-bytes',
            'tadd_trackers2bob' => $this->historicalSafetyActionFixture()], $twoIdleLedger);
        foreach ($semanticCases as $name => $sample) {
            $result = $classifier->classify($sample, 'alice', 'functional-alice-exact-bytes');
            $this->assertTrue(
                $result['status'] === 'semantic-invalid',
                $name . ' is retained only as a stable restart-required semantic refusal',
            );
        }

        $aliceHash = hash('sha256', 'alice');
        $token = str_repeat('2', 32);
        $pv = 'pv:' . str_repeat('1', 32);
        $ledgerCases = [
            'missing pv' => ['pf:' . $aliceHash . ':' . hash('sha256', 'functional-alice-exact-bytes')],
            'multiple pv' => [$pv, 'pv:' . str_repeat('3', 32)],
            'ta without owner' => [$pv, 'ta:1'],
            'owner without ta' => [$pv, 'to:' . $token . ':i:' . $aliceHash],
            'i owner with ma' => [$pv, 'ma:1', 'ta:1', 'to:' . $token . ':i:' . $aliceHash],
            'd owner with ma' => [$pv, 'ma:1', 'ta:1', 'to:' . $token . ':d:' . $aliceHash],
            'c owner without ma' => [$pv, 'ta:1', 'to:' . $token . ':c:' . $aliceHash],
            'legacy owner' => [$pv, 'ta:1', 'to:' . $token . ':' . $aliceHash],
        ];
        foreach ($ledgerCases as $name => $ledger) {
            $result = $classifier->classify(
                $this->historicalProjectionFixture([], $ledger),
                'alice',
                'functional-alice-exact-bytes',
            );
            $this->assertTrue(
                $result['status'] === 'ledger-corrupt',
                $name . ' is structural ledger corruption before BUSY classification',
            );
        }
        $init = $this->historicalStateFixture('FIRST_INIT_OWNER');
        $this->assertTrue($classifier->classify($init['sample'], 'alice', 'wrong-future-action')['status']
            === 'semantic-invalid', 'the one caller-specific prepared F hash is bound to its canonical caller');
    }

    public function testHistoricalClassifierValidatesRecoveryBeforeLedgerAndRequiresPvOutsideBootstrap()
    {
        $this->installRtorrentQuoteDouble();
        $classifier = new RetrackersHistoricalBindingClassifier();
        // A row carrying a marker. The ledger lives in the daemon's memory and
        // the marker lives in the session file, so a marker with no receipt
        // behind it is a recovery that outlived the ledger that authorised it --
        // which IS structural corruption.
        $localId = str_repeat('B', 40);
        $markedRow = [str_repeat('A', 40), $localId,
            'v1:original:1:' . $localId . ':' . str_repeat('c', 64), ''];
        $withoutEpoch = $this->historicalProjectionFixture(
            [],
            [],
            $this->packedRecoveryRows4([$markedRow]),
        );
        $this->assertTrue(
            $classifier->classify($withoutEpoch, 'alice', null)['status']
            === 'ledger-corrupt',
            'an empty ledger is structural corruption when an outstanding MARKER survived it',
        );
        $adapter = $this->historicalQueueAdapter([$withoutEpoch, $withoutEpoch]);
        $authority = new RetrackersStableHistoricalBinding($adapter);
        $this->assertTrue(
            $authority->consume(
                'alice',
                null,
                new RetrackersHistoricalLedgerAttestation(true, true, true, true),
                function () {
                    throw new Exception('ledger-corrupt state reached consumer');
                },
            ) === ['ok' => false, 'failure' => 'receipt-ledger-corrupt'],
            'the stable authority exposes missing pv as receipt-ledger-corrupt',
        );

        $truncated = "RR4\0" . pack('N', 1);
        $corruptLedger = $this->historicalProjectionFixture([], ['ma:1'], $truncated);
        $this->assertTrue(
            $classifier->classify($corruptLedger, 'alice', null)
            === ['status' => 'malformed'],
            'a malformed RecoveryRows4 buffer outranks independent ledger corruption',
        );
        $foreignHookBootstrap = $this->historicalProjectionFixture([
            'event.download.inserted_new.foreign_plugin' => 'foreign-plugin-action'], []);
        $bootstrap = $classifier->classify($foreignHookBootstrap, 'alice', null);
        $this->assertTrue(
            $bootstrap['status'] === 'valid' && $bootstrap['phase'] === 'BOOTSTRAP',
            'unrelated event actions remain valid in an otherwise empty BOOTSTRAP sample',
        );
    }

    public function testHookWithEmptyLedgerReportsObservedMismatchWithoutAdoptingIt()
    {
        $this->installRtorrentQuoteDouble();
        $classifier = new RetrackersHistoricalBindingClassifier();
        $cases = [
            'legacy single hook' => ['tadd_trackers1alice' => 'legacy-insert-action'],
            'legacy hook pair' => ['tadd_trackers1alice' => 'legacy-insert-action',
                'tadd_trackers2alice' => 'legacy-recovery-action'],
            'current pair with lost claim' => ['tadd_trackers1alice'
                => 'functional-alice-exact-bytes', 'tadd_trackers2alice'
                => $this->historicalSafetyActionFixture()],
        ];
        foreach ($cases as $name => $actions) {
            $sample = $this->historicalProjectionFixture($actions, []);
            $this->assertTrue($classifier->classify($sample, 'alice', null)['status']
                === 'hook-ledger-mismatch', $name . ' reports only the observed hook and empty ledger');
            $adapter = $this->historicalQueueAdapter([$sample, $sample]);
            $called = false;
            $outcome = (new RetrackersStableHistoricalBinding($adapter))->consume(
                'alice',
                null,
                new RetrackersHistoricalLedgerAttestation(true, true, true, true),
                function () use (&$called) {
                    $called = true;
                },
            );
            $this->assertTrue(
                $outcome === ['ok' => false,
                    'failure' => 'hook-ledger-mismatch-restart-required']
                && $adapter->calls === 2 && !$called,
                $name . ' remains a two-read refusal before any consumer mutation',
            );
            $readback = new class ($sample) extends RetrackersLifecycleRpcAdapter {
                private $samples;
                public function __construct($sample)
                {
                    $this->samples = [$sample, $sample];
                }
                public function historicalBindingSample(&$failure = null)
                {
                    $failure = null;
                    return(array_shift($this->samples));
                }
            };
            $readback->setFamily(2);
            $readbackFailure = null;
            $this->assertTrue(
                $readback->coherentLifecycleReadback(
                    'alice',
                    null,
                    $readbackFailure,
                ) === false
                && $readbackFailure === 'hook-ledger-mismatch-restart-required',
                $name . ' keeps the same closed reason at direct lifecycle readback',
            );
            foreach (['init', 'done'] as $door) {
                $entryAdapter = $this->lifecycleQueueAdapter([$sample, $sample]);
                $jResult = '';
                $failure = null;
                $ok = $door === 'init' ? retrackersRunLifecycleInit(
                    'alice',
                    '/plugin/run.sh',
                    '/usr/bin/php',
                    $jResult,
                    $failure,
                    $entryAdapter,
                )
                    : retrackersRunLifecycleDone('alice', $jResult, $failure, $entryAdapter);
                $this->assertTrue(
                    $ok === false
                    && $failure === 'hook-ledger-mismatch-restart-required'
                    && strpos($jResult, 'restart rTorrent and recheck') !== false
                    && $entryAdapter->callbackHistory === [],
                    $name . ' gives the closed reason at the ' . $door . ' entrypoint',
                );
            }
        }
        $legacy = $this->historicalProjectionFixture($cases['legacy hook pair'], []);
        $current = $this->historicalProjectionFixture($cases['current pair with lost claim'], []);
        $unstable = (new RetrackersStableHistoricalBinding(
            $this->historicalQueueAdapter([$legacy, $current]),
        ))->consume(
            'alice',
            null,
            new RetrackersHistoricalLedgerAttestation(true, true, true, true),
            function () {
                throw new Exception('unstable hook reached consumer');
            },
        );
        $this->assertTrue(
            $unstable === ['ok' => false,
                'failure' => 'profile-binding-unstable'],
            'a changing hook still gets the unstable readback classification',
        );
        $untrusted = (new RetrackersStableHistoricalBinding(
            $this->historicalQueueAdapter([$legacy, $legacy]),
        ))->consume(
            'alice',
            null,
            new RetrackersHistoricalLedgerAttestation(false, true, true, true),
            function () {
                throw new Exception('untrusted ledger reached consumer');
            },
        );
        $this->assertTrue(
            $untrusted === ['ok' => false,
                'failure' => 'receipt-ledger-corrupt'],
            'ledger attestation corruption outranks the neutral hook diagnosis',
        );
        $markedRow = [str_repeat('A', 40), str_repeat('B', 40),
            'v1:original:1:' . str_repeat('B', 40) . ':' . str_repeat('c', 64), ''];
        $marked = $this->historicalProjectionFixture(
            $cases['legacy hook pair'],
            [],
            $this->packedRecoveryRows4([$markedRow]),
        );
        $this->assertTrue($classifier->classify($marked, 'alice', null)['status']
            === 'ledger-corrupt', 'a persisted recovery marker still means structural corruption');
        $markedOutcome = (new RetrackersStableHistoricalBinding(
            $this->historicalQueueAdapter([$marked, $marked]),
        ))->consume(
            'alice',
            null,
            new RetrackersHistoricalLedgerAttestation(true, true, true, true),
            function () {
                throw new Exception('marked recovery reached consumer');
            },
        );
        $this->assertTrue(
            $markedOutcome === ['ok' => false,
                'failure' => 'receipt-ledger-corrupt'],
            'a real persisted marker remains visible as receipt-ledger-corrupt',
        );
        $this->assertTrue(
            strpos(retrackersLifecycleDiagnosticJavascript(
                'init',
                'receipt-ledger-corrupt',
            ), 'restart rTorrent and recheck') === false,
            'the ledger corruption message does not claim a restart will repair a persisted marker',
        );
    }

    /**
     * An ordinary download is not an outstanding recovery.
     *
     * The rows this classifier reads come from an unfiltered d.multicall2 over
     * the whole 'main' view (retrackersBuildHistoricalBindingRequestV2), so
     * their COUNT is the number of downloads on the installation. Reading that
     * count as "a recovery is in flight" made a first init answer
     * 'receipt-ledger-corrupt' on any daemon holding a single torrent, and kept
     * answering it: the ledger lives in the daemon's memory and comes back empty
     * after every restart, while the torrents come back with the session.
     * Measured on a live container -- zero torrents initialised, one torrent
     * carrying no marker at all did not.
     *
     * The rule this pins: an empty ledger plus rows that carry NO marker is
     * BOOTSTRAP, whatever the row count; the guard belongs to markers, which
     * outlive the ledger, and the case above holds it there.
     */
    public function testCleanDownloadsAreNotAnOutstandingRecoveryHoweverManyThereAre()
    {
        $this->installRtorrentQuoteDouble();
        $classifier = new RetrackersHistoricalBindingClassifier();

        foreach ([1, 2, 400] as $downloads) {
            $sample = $this->historicalProjectionFixture(
                [],
                [],
                $this->packedRecoveryRows4Range($downloads),
            );
            $verdict = $classifier->classify($sample, 'alice', null);
            $this->assertTrue(
                $verdict['status'] === 'valid' && $verdict['phase'] === 'BOOTSTRAP',
                $downloads . ' marker-free downloads and an empty ledger are still BOOTSTRAP',
            );
        }

        // The mirror image, so this case cannot pass by disabling the guard: one
        // marker among the same clean rows and the sample is corrupt again.
        $rows = [];
        for ($index = 1; $index <= 3; $index++) {
            $hash = str_pad(strtoupper(dechex($index)), 40, '0', STR_PAD_LEFT);
            $localId = 'F' . str_pad(strtoupper(dechex($index)), 39, '0', STR_PAD_LEFT);
            $rows[] = $index === 2
                ? [$hash, $localId,
                    'v1:original:0:' . $localId . ':' . str_repeat('d', 64), '']
                : [$hash, $localId, '', ''];
        }
        $withMarker = $this->historicalProjectionFixture(
            [],
            [],
            $this->packedRecoveryRows4($rows),
        );
        $this->assertTrue(
            $classifier->classify($withMarker, 'alice', null)['status']
            === 'ledger-corrupt',
            'one marker among clean rows still makes an empty ledger corruption',
        );

        // And a marker this code cannot parse counts too. Absence is a known
        // state; present-but-unreadable is not, and must not read as absent.
        $unreadable = [];
        for ($index = 1; $index <= 3; $index++) {
            $hash = str_pad(strtoupper(dechex($index)), 40, '0', STR_PAD_LEFT);
            $localId = 'F' . str_pad(strtoupper(dechex($index)), 39, '0', STR_PAD_LEFT);
            $unreadable[] = $index === 2
                ? [$hash, $localId, 'v1:original:0:' . $localId, '']
                : [$hash, $localId, '', ''];
        }
        $withUnreadable = $this->historicalProjectionFixture(
            [],
            [],
            $this->packedRecoveryRows4($unreadable),
        );
        $this->assertTrue(
            $classifier->classify($withUnreadable, 'alice', null)['status']
            === 'ledger-corrupt',
            'a marker in a shape this code cannot read is not the same as no marker',
        );
    }

    public function testStableHistoricalBindingReadsExactlyTwiceAndExposesOnlySampleTwoDecision()
    {
        $this->installRtorrentQuoteDouble();
        $this->assertTrue(
            class_exists('RetrackersStableHistoricalBinding', false),
            'update.php declares the closed two-read historical binding authority',
        );
        if (!class_exists('RetrackersStableHistoricalBinding', false)) {
            return;
        }
        $fixture = $this->historicalStateFixture('IDLE_CURRENT');
        $adapter = $this->historicalQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $authority = new RetrackersStableHistoricalBinding($adapter);
        $consumed = [];
        $outcome = $authority->consume(
            'alice',
            'functional-alice-exact-bytes',
            new RetrackersHistoricalLedgerAttestation(true, true, true, true),
            function ($decision) use (&$consumed, $adapter) {
                $consumed[] = ['calls' => $adapter->calls, 'decision' => $decision];
                return('consumer-result');
            },
        );
        $this->assertTrue(
            $outcome === ['ok' => true, 'consumer_result' => 'consumer-result']
            && $adapter->calls === 2 && count($consumed) === 1 && $consumed[0]['calls'] === 2,
            'the consumer runs once only after two complete named adapter reads',
        );
        $decision = $consumed[0]['decision'];
        $this->assertTrue(
            $decision['production_accepted'] === true
            && $decision['phase'] === 'IDLE_CURRENT'
            && $decision['observation'] === 'IDLE_CURRENT'
            && $decision['persistent_epoch'] === str_repeat('1', 32)
            && $decision['caller']['membership'] === 'profile',
            'the bounded sample-two decision carries exact phase, epoch and caller membership',
        );
        $serialized = serialize($decision);
        $this->assertTrue(
            strpos($serialized, 'functional-alice-exact-bytes') === false
            && strpos($serialized, $this->historicalSafetyActionFixture()) === false
            && strpos($serialized, '<methodResponse>') === false,
            'the lifecycle decision exposes no functional/safety action bytes or raw XML',
        );
        $consume = new ReflectionMethod('RetrackersStableHistoricalBinding', 'consume');
        $this->assertTrue(
            $consume->getNumberOfParameters() === 4,
            'the closed consumer accepts one caller functional action and no action allow-map',
        );
    }

    public function testStableHistoricalBindingSuppressesConsumerOnFailuresAndRetainedFieldDrift()
    {
        $this->installRtorrentQuoteDouble();
        $this->assertTrue(
            class_exists('RetrackersStableHistoricalBinding', false),
            'update.php declares stable failure and drift handling',
        );
        if (!class_exists('RetrackersStableHistoricalBinding', false)) {
            return;
        }
        $fixture = $this->historicalStateFixture('IDLE_EMPTY_CURRENT', str_repeat('a', 64));
        $attestation = new RetrackersHistoricalLedgerAttestation(true, true, true, true);
        $consumerCalls = 0;
        $consumer = function () use (&$consumerCalls) {
            $consumerCalls++;
        };
        $firstFailure = $this->historicalQueueAdapter([['failure' => 'transport-failed']]);
        $outcome = (new RetrackersStableHistoricalBinding($firstFailure))->consume(
            'alice',
            null,
            $attestation,
            $consumer,
        );
        $this->assertTrue(
            $outcome === ['ok' => false, 'failure' => 'transport-failed']
            && $firstFailure->calls === 1 && $consumerCalls === 0,
            'a first read failure stops without retry, third read or consumer',
        );
        $secondFailure = $this->historicalQueueAdapter([$fixture['sample'],
            ['failure' => 'receipt-ledger-corrupt']]);
        $outcome = (new RetrackersStableHistoricalBinding($secondFailure))->consume(
            'alice',
            null,
            $attestation,
            $consumer,
        );
        $this->assertTrue(
            $outcome === ['ok' => false, 'failure' => 'receipt-ledger-corrupt']
            && $secondFailure->calls === 2 && $consumerCalls === 0,
            'a second read failure exposes neither the first projection nor a lifecycle decision',
        );

        $epochDrift = $fixture['sample'];
        $epochDrift['value']['ledger_keys'] = ['pv:' . str_repeat('3', 32)];
        $drifts = [
            'family' => [$fixture['sample'], array_replace($fixture['sample'], ['family' => 1])],
            'raw digest' => [$fixture['sample'], $this->historicalStateFixture(
                'IDLE_EMPTY_CURRENT',
                str_repeat('b', 64),
            )['sample']],
            'epoch with equal digest' => [$fixture['sample'], $epochDrift],
        ];
        $changedFunctional = 'functional-alice-new-exact-bytes';
        $drifts['action and claim with equal digest/count/phase'] = [
            $this->historicalStateFixture('IDLE_CURRENT', str_repeat('e', 64))['sample'],
            $this->historicalProjectionFixture([
                'tadd_trackers1alice' => $changedFunctional,
                'tadd_trackers2alice' => $this->historicalSafetyActionFixture()], [
                    'pv:' . str_repeat('1', 32), 'pf:' . hash('sha256', 'alice') . ':'
                        . hash('sha256', $changedFunctional)], null, str_repeat('e', 64)),
        ];
        $drifts['receipt key with equal digest/count/phase'] = [
            $this->historicalProjectionFixture(
                [],
                ['pv:' . str_repeat('1', 32), 'dq:1'],
                null,
                str_repeat('f', 64),
            ),
            $this->historicalProjectionFixture([], ['pv:' . str_repeat('1', 32),
                'wa:' . str_repeat('4', 32)], null, str_repeat('f', 64)),
        ];
        $drifts['caller membership with equal digest/count/phase'] = [
            $this->historicalStateFixture('IDLE_CURRENT', str_repeat('6', 64))['sample'],
            $this->historicalProjectionFixture([
                'tadd_trackers1bob' => 'functional-bob-exact-bytes',
                'tadd_trackers2bob' => $this->historicalSafetyActionFixture()], [
                    'pv:' . str_repeat('1', 32), 'pf:' . hash('sha256', 'bob') . ':'
                        . hash('sha256', 'functional-bob-exact-bytes')], null, str_repeat('6', 64)),
        ];
        $rowHash = str_repeat('0', 39) . '1';
        $rowLocal = str_repeat('A', 40);
        $firstRows = $this->packedRecoveryRows4([[$rowHash, $rowLocal, '', '']]);
        $marker = 'v1:original:1:' . $rowLocal . ':' . str_repeat('c', 64);
        $secondRows = $this->packedRecoveryRows4([[$rowHash, $rowLocal, $marker, '']]);
        $drifts['recovery decision with equal digest/count'] = [
            $this->historicalProjectionFixture(
                [],
                ['pv:' . str_repeat('1', 32)],
                $firstRows,
                str_repeat('d', 64),
            ),
            $this->historicalProjectionFixture(
                [],
                ['pv:' . str_repeat('1', 32)],
                $secondRows,
                str_repeat('d', 64),
            ),
        ];
        foreach ($drifts as $name => $pair) {
            $adapter = $this->historicalQueueAdapter($pair);
            $outcome = (new RetrackersStableHistoricalBinding($adapter))->consume(
                'alice',
                null,
                $attestation,
                $consumer,
            );
            $expected = $name === 'recovery decision with equal digest/count'
                ? 'marked-recovery-pending' : 'profile-binding-unstable';
            $this->assertTrue(
                $outcome === ['ok' => false, 'failure' => $expected]
                && $adapter->calls === 2 && $consumerCalls === 0,
                $name . ' drift refuses without digest-only acceptance or consumer exposure',
            );
        }
    }

    public function testHistoricalAuthorityRejectsInvalidCallerInputBeforeAnyRpc()
    {
        $this->installRtorrentQuoteDouble();
        $this->assertTrue(
            class_exists('RetrackersStableHistoricalBinding', false),
            'update.php declares the pre-RPC historical caller validation boundary',
        );
        if (!class_exists('RetrackersStableHistoricalBinding', false)) {
            return;
        }
        $fixture = $this->historicalStateFixture('IDLE_EMPTY_CURRENT');
        $attestation = new RetrackersHistoricalLedgerAttestation(true, true, true, true);
        $cases = [['Invalid User', null], ['alice', ['not-one-action']],
            ['alice', str_repeat('f', 1048577)]];
        foreach ($cases as $index => $case) {
            $adapter = $this->historicalQueueAdapter([$fixture['sample'], $fixture['sample']]);
            $consumerCalls = 0;
            $outcome = (new RetrackersStableHistoricalBinding($adapter))->consume(
                $case[0],
                $case[1],
                $attestation,
                function () use (&$consumerCalls) {
                    $consumerCalls++;
                },
            );
            $this->assertTrue(
                $outcome
                === ['ok' => false, 'failure' => 'historical-hook-restart-required']
                && $adapter->calls === 0 && $consumerCalls === 0,
                'invalid caller/expected-action input ' . $index . ' refuses before the first RPC',
            );
        }
    }

    public function testHistoricalRecoveryDecisionProjectionAcceptsExactMaxUnderBoundedMemory()
    {
        $this->installRtorrentQuoteDouble();
        $exactPacked = $this->packedRecoveryRows4Range(16384);
        $beforePeak = memory_get_peak_usage(true);
        $exact = RetrackersRecoveryRows4Decisions::project($exactPacked, 16384);
        $peakDelta = memory_get_peak_usage(true) - $beforePeak;
        $this->assertTrue(
            is_array($exact) && $exact['count'] === 16384
            && $exact['quarantine_count'] === 0 && strlen($exact['packed']) < 4194304,
            'the exact 16384-row boundary retains one compact decision buffer',
        );
        $maxPlusOne = $this->packedRecoveryRows4Range(16385);
        $this->assertTrue(
            RetrackersRecoveryRows4Decisions::project($maxPlusOne, 16385) === false,
            'the 16385th packed recovery row is rejected before decision exposure',
        );
        $this->assertTrue(
            $peakDelta < 64 * 1024 * 1024,
            'the exact-row projector uses bounded transient memory below 64 MiB in-process',
        );
        unset($exact, $maxPlusOne);
        $sample = $this->historicalProjectionFixture(
            [],
            ['pv:' . str_repeat('1', 32)],
            $exactPacked,
        );
        $adapter = $this->historicalQueueAdapter([$sample, $sample]);
        $seen = null;
        $outcome = (new RetrackersStableHistoricalBinding($adapter))->consume(
            'alice',
            null,
            new RetrackersHistoricalLedgerAttestation(true, true, true, true),
            function ($decision) use (&$seen) {
                $seen = $decision;
                return('accepted-max');
            },
        );
        $this->assertTrue(
            $outcome === ['ok' => true, 'consumer_result' => 'accepted-max']
            && $adapter->calls === 2 && $seen['binding']['counts']['recovery_rows'] === 16384
            && strlen($seen['recovery_decisions']) < 4194304,
            'the exact-max stable pair retains bounded sample-2 recovery decisions across exactly two reads',
        );
    }

    public function testPublicHistoricalClassifierRechecksCountsAndStringActionDigest()
    {
        $this->installRtorrentQuoteDouble();
        $classifier = new RetrackersHistoricalBindingClassifier();
        $idle = $this->historicalStateFixture('IDLE_CURRENT')['sample'];
        $extraCount = $idle;
        $extraCount['value']['counts']['unbounded-extra']
            = ['nested' => str_repeat('x', 1048577)];
        $this->assertTrue(
            $classifier->classify(
                $extraCount,
                'alice',
                'functional-alice-exact-bytes',
            )['status'] === 'malformed',
            'the public projection requires exactly the four frozen component counts',
        );
        $idle['value']['actions'][0]['digest'] = str_repeat("\0", 32);
        $this->assertTrue(
            $classifier->classify(
                $idle,
                'alice',
                'functional-alice-exact-bytes',
            )['status'] === 'malformed',
            'a public decoded projection cannot detach a string action digest from retained bytes',
        );

        $manyActions = [];
        for ($index = 0; $index < 4097; $index++) {
            $manyActions['unrelated-' . str_pad((string) $index, 4, '0', STR_PAD_LEFT)] = '';
        }
        $this->assertTrue(
            $classifier->classify($this->historicalProjectionFixture(
                $manyActions,
                ['pv:' . str_repeat('1', 32)],
            ), 'alice', null)['status'] === 'malformed',
            'the public classifier independently enforces the 4096 event/action ceiling',
        );
        $manyLedger = ['pv:' . str_repeat('1', 32)];
        for ($index = 0; $index < 4096; $index++) {
            $manyLedger[] = 'wa:' . str_pad(dechex($index), 32, '0', STR_PAD_LEFT);
        }
        $this->assertTrue(
            $classifier->classify($this->historicalProjectionFixture(
                [],
                $manyLedger,
            ), 'alice', null)['status'] === 'malformed',
            'the public classifier independently enforces the 4096 ledger-key ceiling',
        );
    }

    public function testDirectHistoricalClassifierEnforcesExpectedActionByteBoundary()
    {
        $this->installRtorrentQuoteDouble();
        $classifier = new RetrackersHistoricalBindingClassifier();
        $idle = $this->historicalStateFixture('IDLE_EMPTY_CURRENT')['sample'];
        $this->assertTrue($classifier->classify($idle, 'alice', str_repeat('f', 1048576))['status']
            !== 'malformed', 'the exact 1 MiB expected functional action boundary is accepted');
        $this->assertTrue(
            $classifier->classify($idle, 'alice', str_repeat('f', 1048577))
            === ['status' => 'malformed'],
            'the direct classifier rejects an expected functional action above 1 MiB',
        );
    }

    public function testHistoricalRefusalPrecedenceKeepsBusyBehindTrustDriftAndSemantics()
    {
        $this->installRtorrentQuoteDouble();
        $this->assertTrue(
            class_exists('RetrackersStableHistoricalBinding', false),
            'update.php declares the exact historical refusal precedence authority',
        );
        if (!class_exists('RetrackersStableHistoricalBinding', false)) {
            return;
        }
        $trusted = new RetrackersHistoricalLedgerAttestation(true, true, true, true);
        $never = function () {
            throw new Exception('refusal reached lifecycle consumer');
        };
        $idle = $this->historicalStateFixture('IDLE_EMPTY_CURRENT');
        $transport = $this->historicalQueueAdapter([['failure' => 'transport-failed']]);
        $this->assertTrue(
            (new RetrackersStableHistoricalBinding($transport))->consume(
                'alice',
                null,
                new RetrackersHistoricalLedgerAttestation(false, false, false, false),
                $never,
            )
            === ['ok' => false, 'failure' => 'transport-failed'] && $transport->calls === 1,
            'transport failure precedes an independently corrupt attestation',
        );
        $adapter = $this->historicalQueueAdapter([$idle['sample'], $idle['sample']]);
        $this->assertTrue(
            (new RetrackersStableHistoricalBinding($adapter))->consume(
                'alice',
                null,
                new RetrackersHistoricalLedgerAttestation(false, true, true, true),
                $never,
            )
            === ['ok' => false, 'failure' => 'receipt-ledger-corrupt'],
            'privacy/type/modifiability failure precedes stable lifecycle classification',
        );
        $adapter = $this->historicalQueueAdapter([$idle['sample'], $idle['sample']]);
        $this->assertTrue(
            (new RetrackersStableHistoricalBinding($adapter))->consume(
                'alice',
                null,
                new RetrackersHistoricalLedgerAttestation(true, true, true, false),
                $never,
            )
            === ['ok' => false, 'failure' => 'profile-binding-writer-untrusted'],
            'absent exclusive-writer assurance is visible before acceptance',
        );

        $secondOwner = $this->historicalStateFixture('SECOND_INIT_OWNER');
        $busyDrift = $secondOwner['sample'];
        foreach ($busyDrift['value']['ledger_keys'] as &$key) {
            if (strncmp($key, 'pv:', 3) === 0) {
                $key = 'pv:' . str_repeat('7', 32);
            }
        }
        unset($key);
        sort($busyDrift['value']['ledger_keys'], SORT_STRING);
        $adapter = $this->historicalQueueAdapter([$secondOwner['sample'], $busyDrift]);
        $this->assertTrue(
            (new RetrackersStableHistoricalBinding($adapter))->consume(
                'alice',
                'functional-alice-exact-bytes',
                $trusted,
                $never,
            )
            === ['ok' => false, 'failure' => 'profile-binding-unstable'],
            'pair drift precedes an otherwise valid foreign-owner BUSY result',
        );
        $adapter = $this->historicalQueueAdapter([$secondOwner['sample'], $secondOwner['sample']]);
        $this->assertTrue(
            (new RetrackersStableHistoricalBinding($adapter))->consume(
                'alice',
                'functional-alice-exact-bytes',
                $trusted,
                $never,
            )
            === ['ok' => false, 'failure' => 'lifecycle-busy'],
            'a stable valid foreign owner yields BUSY after trust and stability checks',
        );
        $invalidOwner = $secondOwner['sample'];
        foreach ($invalidOwner['value']['actions'] as &$entry) {
            if ($entry['name'] === 'tadd_trackers1bob') {
                $entry['value'] = 'invalid-owner-action';
                $entry['digest'] = retrackersRestrictedHashString($entry['value']);
            }
        }
        unset($entry);
        $adapter = $this->historicalQueueAdapter([$invalidOwner, $invalidOwner]);
        $this->assertTrue(
            (new RetrackersStableHistoricalBinding($adapter))->consume(
                'alice',
                'functional-alice-exact-bytes',
                $trusted,
                $never,
            )
            === ['ok' => false, 'failure' => 'historical-hook-restart-required'],
            'an invalid foreign-owner action cannot be masked by BUSY',
        );
        $contained = $this->historicalStateFixture('CONTAINED');
        $adapter = $this->historicalQueueAdapter([$contained['sample'], $contained['sample']]);
        $this->assertTrue(
            (new RetrackersStableHistoricalBinding($adapter))->consume(
                'alice',
                null,
                $trusted,
                $never,
            )
            === ['ok' => false, 'failure' => 'shared-daemon-contained'],
            'valid contained state remains a distinct visible restart-required refusal',
        );
    }

    public function testSourceScalarBatchUsesTheCapturedTwentyThreeMemberWireContract()
    {
        $required = ['retrackersBuildSourceScalarRequest',
            'retrackersDecodeSourceScalarResponse', 'retrackersBuildSourceGenericMapRequest',
            'retrackersBuildSourceTrackerRequest'];
        foreach ($required as $function) {
            if (!function_exists($function)) {
                $this->assertTrue(
                    false,
                    'update.php declares the closed source snapshot request and decode operations',
                );
                return;
            }
        }
        $hash = 'F5B2DC3C9AD3D8351B3536979490D1B10B9057B8';
        $scalarRequest = retrackersBuildSourceScalarRequest($hash);
        $this->assertTrue(
            strlen($scalarRequest) === 6326 && hash('sha256', $scalarRequest)
            === '4311065f69e432a96cca199ff0cf0eae63b953b816675bf39bb90bd34530a357',
            'the scalar request is the exact captured 23-member order and spelling',
        );
        $mapRequest = retrackersBuildSourceGenericMapRequest($hash);
        $this->assertTrue(
            strlen($mapRequest) === 214 && hash('sha256', $mapRequest)
            === '4f2277156aa479f974ee271bfbd8143e7b51a26babe7ebd387e7772ff88e2931',
            'the map request is the captured direct d.custom.items operation',
        );
        $trackerRequest = retrackersBuildSourceTrackerRequest($hash);
        $this->assertTrue(
            strlen($trackerRequest) === 570 && hash('sha256', $trackerRequest)
            === '3dc0c79cdce5f9ca6826dc1439ee227521f629c0edafe1c526d06efd62f8774f',
            'the tracker request is the captured direct five-column t.multicall operation',
        );

        $old = retrackersDecodeSourceScalarResponse($this->capturedRaw('rt098-source-scalar23'));
        $new = retrackersDecodeSourceScalarResponse($this->capturedRaw('rt1621-source-scalar23'));
        $this->assertTrue(
            is_array($old) && $old['family'] === 1
            && count($old['values']) === 23 && $old['values']['session_path'] === '/session/'
            && $old['values']['priority'] === '2' && $old['values']['trackers_use_udp'] === '0',
            'the literal rTorrent 0.9.8 capture decodes as 15 strings and 8 i8 values',
        );
        $this->assertTrue(
            is_array($new) && $new['family'] === 2
            && count($new['values']) === 23 && $new['values']['session_path'] === '/data/.session/'
            && $new['values']['priority'] === '2' && $new['values']['trackers_use_udp'] === '1',
            'the literal rTorrent 0.16.21 capture decodes as 15 strings and 8 i8 values',
        );
        $wrongTag = $this->replaceRawBodyOnce(
            $this->capturedRaw('rt1621-source-scalar23'),
            '<i8>2</i8>',
            '<i4>2</i4>',
        );
        $this->assertTrue(
            retrackersDecodeSourceScalarResponse($wrongTag) === false,
            'the source scalar decoder rejects a wrong integer tag before projection',
        );
    }

    public function testSourceAdapterExposesOnlyThreeClosedReadsThroughTheRawBoundary()
    {
        if (!$this->installRawTransportDouble()) {
            return;
        }
        $adapter = new RetrackersDirectRpcAdapter();
        $public = get_class_methods($adapter);
        sort($public, SORT_STRING);
        $this->assertEquals(
            ['historicalBindingSample', 'sourceGenericMapSnapshot',
                'sourceScalarSnapshot', 'sourceTrackerSnapshot'],
            $public,
            'the adapter exposes only the frozen historical and three named source reads',
        );
        $hash = 'F5B2DC3C9AD3D8351B3536979490D1B10B9057B8';
        global $scgi_host, $scgi_port;
        $scgi_host = '/tmp/retrackers-source-test.sock';
        $scgi_port = 0;
        $cases = [
            ['sourceScalarSnapshot', 'rt1621-source-scalar23',
                retrackersBuildSourceScalarRequest($hash), 'values'],
            ['sourceGenericMapSnapshot', 'rt1621-custom-map',
                retrackersBuildSourceGenericMapRequest($hash), 'pairs'],
            ['sourceTrackerSnapshot', 'rt1621-trackers-populated',
                retrackersBuildSourceTrackerRequest($hash), 'rows'],
        ];
        foreach ($cases as $case) {
            rSCGITransport::$calls = [];
            rSCGITransport::$raw = $this->capturedRaw($case[1]);
            $failure = 'stale';
            $result = $adapter->{$case[0]}($hash, $failure);
            $this->assertTrue(
                is_array($result) && isset($result[$case[3]])
                && $failure === null && count(rSCGITransport::$calls) === 1
                && rSCGITransport::$calls[0]['argument_count'] === 6
                && rSCGITransport::$calls[0]['arguments'][2] === $case[2],
                $case[0] . ' binds one exact request and plan to the shared RAW options send',
            );
        }
        $memberFault = $this->replaceRawBodyOnce(
            $this->capturedRaw('rt1621-source-scalar23'),
            '<value><array><data><value><string>/data/.session/</string></value></data></array></value>',
            '<value><struct><member><name>faultCode</name><value><i8>-500</i8></value></member>'
            . '<member><name>faultString</name><value><string>hash missing</string></value></member>'
            . '</struct></value>',
        );
        rSCGITransport::$calls = [];
        rSCGITransport::$raw = $memberFault;
        $failure = null;
        $this->assertTrue(
            $adapter->sourceScalarSnapshot($hash, $failure) === false
            && $failure === 'rpc-fault' && count(rSCGITransport::$calls) === 1,
            'a scalar member fault stays distinct from malformed XML after one RAW send',
        );
    }

    public function testSourceScalarTopLevelFaultRemainsAnRpcFault()
    {
        if (!$this->installRawTransportDouble()) {
            return;
        }
        $adapter = new RetrackersDirectRpcAdapter();
        $hash = 'F5B2DC3C9AD3D8351B3536979490D1B10B9057B8';
        global $scgi_host, $scgi_port;
        $scgi_host = '/tmp/retrackers-source-test.sock';
        $scgi_port = 0;
        rSCGITransport::$calls = [];
        rSCGITransport::$raw = $this->capturedRaw('rt1621-direct-fault');
        $failure = null;

        $this->assertTrue(
            $adapter->sourceScalarSnapshot($hash, $failure) === false
            && $failure === 'rpc-fault' && count(rSCGITransport::$calls) === 1,
            'a scalar top-level fault stays distinct from malformed XML after one RAW send',
        );
    }

    public function testSourceMissingTargetHasADedicatedTerminalClassification()
    {
        if (!$this->installRawTransportDouble()) {
            return;
        }
        $adapter = new RetrackersDirectRpcAdapter();
        $hash = 'F5B2DC3C9AD3D8351B3536979490D1B10B9057B8';
        global $scgi_host, $scgi_port;
        $scgi_host = '/tmp/retrackers-source-test.sock';
        $scgi_port = 0;
        foreach (['rt098-source-scalar23-missing',
            'rt1621-source-scalar23-missing'] as $capture) {
            rSCGITransport::$calls = [];
            rSCGITransport::$raw = $this->capturedRaw($capture);
            $failure = null;
            $this->assertTrue(
                $adapter->sourceScalarSnapshot($hash, $failure) === false
                && $failure === 'target-absent' && count(rSCGITransport::$calls) === 1,
                $capture . ' is classified as target-absent without another read',
            );
        }
        $scalarWrongFault = preg_replace(
            '/info-hash not found/',
            'info/hash not found',
            $this->capturedRaw('rt1621-source-scalar23-missing'),
            1,
            $replacementCount,
        );
        rSCGITransport::$calls = [];
        rSCGITransport::$raw = $scalarWrongFault;
        $failure = null;
        $this->assertTrue(
            $replacementCount === 1
            && $adapter->sourceScalarSnapshot($hash, $failure) === false
            && $failure === 'rpc-fault' && count(rSCGITransport::$calls) === 1,
            'one non-missing target fault prevents scalar absence classification',
        );

        $directFaults = [
            'rt098-direct-fault' => ['<i4>-501</i4>', '<i4>-506</i4>',
                'Could not find info-hash.', 'Could not find info/hash.'],
            'rt1621-direct-fault' => ['<i8>-500</i8>', '<i8>-506</i8>',
                'info-hash not found', 'info/hash not found'],
        ];
        foreach ($directFaults as $capture => $mutations) {
            foreach (['sourceGenericMapSnapshot', 'sourceTrackerSnapshot'] as $method) {
                rSCGITransport::$calls = [];
                rSCGITransport::$raw = $this->capturedRaw($capture);
                $failure = null;
                $this->assertTrue(
                    $adapter->{$method}($hash, $failure) === false
                    && $failure === 'target-absent' && count(rSCGITransport::$calls) === 1,
                    $method . ' keeps the captured missing target distinct from an RPC fault',
                );
                foreach ([[$mutations[0], $mutations[1]],
                    [$mutations[2], $mutations[3]]] as $mutation) {
                    rSCGITransport::$calls = [];
                    rSCGITransport::$raw = str_replace(
                        $mutation[0],
                        $mutation[1],
                        $this->capturedRaw($capture),
                        $replacementCount,
                    );
                    $failure = null;
                    $this->assertTrue(
                        $replacementCount === 1
                        && $adapter->{$method}($hash, $failure) === false
                        && $failure === 'rpc-fault' && count(rSCGITransport::$calls) === 1,
                        $method . ' requires the exact family-specific missing-target fault',
                    );
                }
            }
        }

        $scalar = $this->sourceScalarFixture();
        $queue = $this->sourceQueueAdapter(
            [['failure' => 'target-absent']],
            [],
            [],
        );
        $outcome = (new RetrackersStableSourceSnapshot($queue))->capture(
            $hash,
            $scalar['values']['recovery_marker'],
        );
        $this->assertTrue(
            $outcome === ['ok' => false, 'failure' => 'initial-absent']
            && count($queue->calls) === 1,
            'a missing object is terminal initial-absent and never starts another snapshot round',
        );
    }

    public function testStableSourceSnapshotBracketsCanonicalMapAndTrackerPairs()
    {
        if (!class_exists('RetrackersStableSourceSnapshot', false)) {
            $this->assertTrue(
                false,
                'update.php declares the stable source snapshot authority',
            );
            return;
        }
        $hash = 'F5B2DC3C9AD3D8351B3536979490D1B10B9057B8';
        $scalar = $this->sourceScalarFixture();
        $map = $this->sourceMapFixture();
        $mapReordered = $map;
        $mapReordered['pairs'] = array_reverse($mapReordered['pairs']);
        $trackers = $this->sourceTrackerFixture();
        $trackersReordered = $trackers;
        $trackersReordered['rows'] = array_reverse($trackersReordered['rows']);
        $adapter = $this->sourceQueueAdapter(
            [$scalar, $scalar],
            [$map, $mapReordered],
            [$trackers, $trackersReordered],
        );
        $outcome = (new RetrackersStableSourceSnapshot($adapter))->capture(
            $hash,
            $scalar['values']['recovery_marker'],
        );
        $expectedCalls = [];
        foreach (['scalar', 'map', 'map', 'tracker', 'tracker', 'scalar'] as $kind) {
            $expectedCalls[] = $kind . ':' . $hash;
        }
        $this->assertTrue(
            is_array($outcome) && $outcome['ok'] === true
            && $adapter->calls === $expectedCalls,
            'the accepted snapshot uses one complete scalar-map-map-tracker-tracker-scalar bracket',
        );
        if (!is_array($outcome) || !isset($outcome['snapshot'])) {
            return;
        }
        $snapshot = $outcome['snapshot'];
        $this->assertTrue(
            $snapshot['source'] === ['kind' => 'session',
                'path' => '/session/' . $hash . '.torrent']
            && $snapshot['scalar']['loaded_file'] === '/loaded-file-guard',
            'the session path wins without a filesystem probe while loaded_file remains a guard',
        );
        $this->assertEquals(
            [
                ['name' => 'present-empty', 'value' => ''],
                ['name' => 'retrackers-recovery',
                    'value' => $scalar['values']['recovery_marker']],
                ['name' => 'retrackers-recovery-ack',
                    'value' => $scalar['values']['recovery_ack']],
            ],
            $snapshot['generic_map'],
            'the complete sorted generic map retains a present-empty value',
        );
        $this->assertEquals(
            [
                ['group' => '0', 'url' => 'http://127.0.0.1:9/a', 'type' => '1',
                    'extra' => '0'],
                ['group' => '0', 'url' => 'http://127.0.0.1:9/b', 'type' => '1',
                    'extra' => '0'],
            ],
            $snapshot['tracker_topology'],
            'intra-tier tracker row order is not topology identity',
        );
        $this->assertEquals(
            [
                ['url' => 'http://127.0.0.1:9/a', 'multiplicity' => 1, 'state' => '0'],
                ['url' => 'http://127.0.0.1:9/b', 'multiplicity' => 1, 'state' => '1'],
            ],
            $snapshot['tracker_enabled'],
            'enabled state is frozen by exact URL with multiplicity',
        );
    }

    public function testSourceSelectionAndInitialOwnershipLifecycleGuardsAreFailClosed()
    {
        if (!class_exists('RetrackersStableSourceSnapshot', false)) {
            $this->assertTrue(
                false,
                'update.php declares the source selection and ownership authority',
            );
            return;
        }
        $hash = 'F5B2DC3C9AD3D8351B3536979490D1B10B9057B8';
        $capture = function ($scalar, $map, $tracker, $handoff) use ($hash) {
            $adapter = $this->sourceQueueAdapter(
                [$scalar, $scalar],
                [$map, $map],
                [$tracker, $tracker],
            );
            return([(new RetrackersStableSourceSnapshot($adapter))->capture($hash, $handoff),
                $adapter]);
        };
        $invalid = $this->sourceQueueAdapter([], [], []);
        $this->assertTrue(
            (new RetrackersStableSourceSnapshot($invalid))->capture(
                strtolower($hash),
                'not-a-handoff',
            )
            === ['ok' => false, 'failure' => 'ownership-mismatch'] && $invalid->calls === [],
            'invalid source authority input is refused before any RPC read',
        );

        $scalar = $this->sourceScalarFixture(['session_path' => '',
            'tied_source' => 'missing://tied-source']);
        list($tied) = $capture(
            $scalar,
            $this->sourceMapFixture(),
            $this->sourceTrackerFixture(),
            $scalar['values']['recovery_marker'],
        );
        $this->assertTrue(
            $tied['ok'] === true && $tied['snapshot']['source']
            === ['kind' => 'tied', 'path' => 'missing://tied-source'],
            'a nonempty tied source is accepted without probing the filesystem when session is empty',
        );

        $scalar = $this->sourceScalarFixture(['session_path' => 'virtual://session/',
            'tied_source' => 'missing://must-not-win']);
        list($session) = $capture(
            $scalar,
            $this->sourceMapFixture(),
            $this->sourceTrackerFixture(),
            $scalar['values']['recovery_marker'],
        );
        $this->assertTrue(
            $session['ok'] === true && $session['snapshot']['source']
            === ['kind' => 'session', 'path' => 'virtual://session/' . $hash . '.torrent'],
            'a nonempty session path always wins over tied and loaded-file strings',
        );

        foreach ([['0', '0', '0'], ['0', '0', '1']] as $lifecycle) {
            $scalar = $this->sourceScalarFixture(['state' => $lifecycle[0],
                'is_active' => $lifecycle[1], 'is_open' => $lifecycle[2]]);
            list($allowed) = $capture(
                $scalar,
                $this->sourceMapFixture(),
                $this->sourceTrackerFixture(),
                $scalar['values']['recovery_marker'],
            );
            $this->assertTrue(
                $allowed['ok'] === true,
                'the characterized stopped lifecycle ' . implode(',', $lifecycle) . ' is eligible',
            );
        }
        $scalar = $this->sourceScalarFixture(['trackers_use_udp' => '0'], 2);
        list($newFamilyUdpOff) = $capture(
            $scalar,
            $this->sourceMapFixture([], 2),
            $this->sourceTrackerFixture(null, 2),
            $scalar['values']['recovery_marker'],
        );
        $this->assertTrue(
            $newFamilyUdpOff
            === ['ok' => false, 'failure' => 'initial-malformed'],
            'rTorrent 0.16.21 must expose its fixed trackers.use_udp value as one',
        );
        foreach (['0', '1'] as $udp) {
            $scalar = $this->sourceScalarFixture(['trackers_use_udp' => $udp], 1);
            list($oldFamilyUdp) = $capture(
                $scalar,
                $this->sourceMapFixture([], 1),
                $this->sourceTrackerFixture(null, 1),
                $scalar['values']['recovery_marker'],
            );
            $this->assertTrue(
                $oldFamilyUdp['ok'] === true,
                'the older XMLRPC family accepts canonical trackers.use_udp=' . $udp,
            );
        }
        $localId = $this->sourceScalarFixture()['values']['local_id'];
        $stateOneHandoff = 'v1:original:1:' . $localId . ':' . hash('sha256', 'alice');
        $startedScalar = $this->sourceScalarFixture(['state' => '1', 'is_active' => '1',
            'is_open' => '1', 'recovery_marker' => $stateOneHandoff,
            'recovery_ack' => $stateOneHandoff]);
        $startedMap = $this->sourceMapFixture(['retrackers-recovery' => $stateOneHandoff,
            'retrackers-recovery-ack' => $stateOneHandoff]);
        list($started) = $capture(
            $startedScalar,
            $startedMap,
            $this->sourceTrackerFixture(),
            $stateOneHandoff,
        );
        $this->assertTrue(
            $started['ok'] === true,
            'the characterized active lifecycle 1,1,1 is eligible',
        );
        $nativeMarker = 'v2:original:0:' . $localId . ':' . hash('sha256', 'alice') . ':' . str_repeat('c', 32);
        $scalar = $this->sourceScalarFixture(['state' => '1', 'is_active' => '1',
            'is_open' => '1', 'recovery_marker' => $nativeMarker, 'recovery_ack' => $nativeMarker]);
        $map = $this->sourceMapFixture(['retrackers-recovery' => $nativeMarker,
            'retrackers-recovery-ack' => $nativeMarker]);
        list($changedState) = $capture($scalar, $map, $this->sourceTrackerFixture(), $nativeMarker);
        $this->assertTrue(
            $changedState['ok'] === true,
            'a native original claim accepts current user state after Start while retaining exact marker ownership',
        );

        $scalar = $this->sourceScalarFixture(['session_path' => '', 'tied_source' => '',
            'loaded_file' => '/not-a-source']);
        list($missing) = $capture(
            $scalar,
            $this->sourceMapFixture(),
            $this->sourceTrackerFixture(),
            $scalar['values']['recovery_marker'],
        );
        $this->assertTrue(
            $missing === ['ok' => false, 'failure' => 'source-unreadable'],
            'loaded_file alone is a CAS guard and never becomes a third source',
        );

        $scalar = $this->sourceScalarFixture(['recovery_marker' => 'foreign',
            'recovery_ack' => 'foreign']);
        $map = $this->sourceMapFixture(['retrackers-recovery' => 'foreign',
            'retrackers-recovery-ack' => 'foreign']);
        list($foreign) = $capture(
            $scalar,
            $map,
            $this->sourceTrackerFixture(),
            $this->sourceScalarFixture()['values']['recovery_marker'],
        );
        $this->assertTrue(
            $foreign === ['ok' => false, 'failure' => 'ownership-mismatch'],
            'a stable foreign marker and acknowledgement cannot authorize the original generation',
        );

        $scalar = $this->sourceScalarFixture(['state' => '1', 'is_active' => '0',
            'is_open' => '1', 'recovery_marker' => $stateOneHandoff,
            'recovery_ack' => $stateOneHandoff]);
        $map = $this->sourceMapFixture(['retrackers-recovery' => $stateOneHandoff,
            'retrackers-recovery-ack' => $stateOneHandoff]);
        list($paused) = $capture($scalar, $map, $this->sourceTrackerFixture(), $stateOneHandoff);
        $this->assertTrue(
            $paused === ['ok' => false, 'failure' => 'lifecycle-unsupported'],
            'the measured paused tuple is refused without lifecycle mutation',
        );

        foreach (['1', '2', '3'] as $hashing) {
            $scalar = $this->sourceScalarFixture(['hashing' => $hashing]);
            list($busyHashing) = $capture(
                $scalar,
                $this->sourceMapFixture(),
                $this->sourceTrackerFixture(),
                $scalar['values']['recovery_marker'],
            );
            $this->assertTrue(
                $busyHashing
                === ['ok' => false, 'failure' => 'initial-hashing-pending'],
                'd.hashing enum ' . $hashing . ' is valid wire data and waits before mutation',
            );
        }

        foreach (['-9223372036854775808', '-1', '1', '2', '3', '17'] as $hashingFailed) {
            $scalar = $this->sourceScalarFixture(['hashing_failed' => $hashingFailed]);
            list($failed) = $capture(
                $scalar,
                $this->sourceMapFixture(),
                $this->sourceTrackerFixture(),
                $scalar['values']['recovery_marker'],
            );
            $this->assertTrue(
                $failed
                === ['ok' => false, 'failure' => 'initial-hashing-failed'],
                'an already canonical nonzero hashing_failed=' . $hashingFailed
                . ' original is classified as failed rather than malformed',
            );
        }
    }

    public function testSourceSnapshotRetriesOnlyCompleteRoundsWithoutMixingSamples()
    {
        if (!class_exists('RetrackersStableSourceSnapshot', false)) {
            $this->assertTrue(
                false,
                'update.php declares the bounded complete-round snapshot authority',
            );
            return;
        }
        $hash = 'F5B2DC3C9AD3D8351B3536979490D1B10B9057B8';
        $scalar = $this->sourceScalarFixture();
        $tracker = $this->sourceTrackerFixture();
        foreach (['transport-failed' => 'initial-transport',
            'rpc-fault' => 'initial-fault', 'malformed-response' => 'initial-malformed'] as $wireFailure => $visibleFailure) {
            $failedAdapter = $this->sourceQueueAdapter(
                [['failure' => $wireFailure]],
                [],
                [],
            );
            $failed = (new RetrackersStableSourceSnapshot($failedAdapter))->capture(
                $hash,
                $scalar['values']['recovery_marker'],
            );
            $this->assertTrue(
                $failed === ['ok' => false, 'failure' => $visibleFailure]
                && count($failedAdapter->calls) === 1,
                'a ' . $wireFailure . ' source read is classified without retry',
            );
        }
        $firstMap = $this->sourceMapFixture(['round' => 'one-a']);
        $firstMapDrift = $this->sourceMapFixture(['round' => 'one-b']);
        $secondMap = $this->sourceMapFixture(['round' => 'two']);
        $adapter = $this->sourceQueueAdapter(
            [$scalar, $scalar, $scalar, $scalar],
            [$firstMap, $firstMapDrift, $secondMap, $secondMap],
            [$tracker, $tracker, $tracker, $tracker],
        );
        $outcome = (new RetrackersStableSourceSnapshot($adapter))->capture(
            $hash,
            $scalar['values']['recovery_marker'],
        );
        $this->assertTrue(
            $outcome['ok'] === true && count($adapter->calls) === 12
            && $this->pairsToMap($outcome['snapshot']['generic_map'])['round'] === 'two',
            'a drifting first generation is discarded and only the complete second round is exposed',
        );
        $scalarDrift = $this->sourceScalarFixture(['custom1' => 'changed-between-brackets']);
        $stableMap = $this->sourceMapFixture();
        $adapter = $this->sourceQueueAdapter(
            [$scalar, $scalarDrift, $scalar, $scalar],
            [$stableMap, $stableMap, $stableMap, $stableMap],
            [$tracker, $tracker, $tracker, $tracker],
        );
        $outcome = (new RetrackersStableSourceSnapshot($adapter))->capture(
            $hash,
            $scalar['values']['recovery_marker'],
        );
        $this->assertTrue(
            $outcome['ok'] === true && count($adapter->calls) === 12
            && $outcome['snapshot']['scalar']['custom1'] === $scalar['values']['custom1'],
            'a scalar bracket drift discards every specialised sample from that generation',
        );

        $maps = [];
        for ($round = 0; $round < 3; $round++) {
            $maps[] = $this->sourceMapFixture(['round' => (string) $round . '-a']);
            $maps[] = $this->sourceMapFixture(['round' => (string) $round . '-b']);
        }
        $adapter = $this->sourceQueueAdapter(
            array_fill(0, 6, $scalar),
            $maps,
            array_fill(0, 6, $tracker),
        );
        $outcome = (new RetrackersStableSourceSnapshot($adapter))->capture(
            $hash,
            $scalar['values']['recovery_marker'],
        );
        $this->assertTrue(
            $outcome === ['ok' => false,
                'failure' => 'runtime-map-unstable'] && count($adapter->calls) === 18,
            'three drifting map pairs consume three complete rounds and then fail visibly',
        );

        $trackers = [];
        for ($round = 0; $round < 3; $round++) {
            $trackers[] = $this->sourceTrackerFixture([
                ['http://127.0.0.1:9/a', '0', '1', '0', '1']]);
            $trackers[] = $this->sourceTrackerFixture([
                ['http://127.0.0.1:9/b', '0', '1', '0', '1']]);
        }
        $map = $this->sourceMapFixture();
        $adapter = $this->sourceQueueAdapter(
            array_fill(0, 6, $scalar),
            array_fill(0, 6, $map),
            $trackers,
        );
        $outcome = (new RetrackersStableSourceSnapshot($adapter))->capture(
            $hash,
            $scalar['values']['recovery_marker'],
        );
        $this->assertTrue(
            $outcome === ['ok' => false,
                'failure' => 'tracker-state-ambiguous'] && count($adapter->calls) === 18,
            'three drifting canonical tracker pairs fail without mixing tracker generations',
        );

        $mixed = $this->sourceTrackerFixture([
            ['http://127.0.0.1:9/duplicate', '0', '1', '0', '0'],
            ['http://127.0.0.1:9/duplicate', '0', '1', '0', '1'],
        ]);
        $mixedReordered = $mixed;
        $mixedReordered['rows'] = array_reverse($mixedReordered['rows']);
        $adapter = $this->sourceQueueAdapter(
            [$scalar, $scalar],
            [$map, $map],
            [$mixed, $mixedReordered],
        );
        $outcome = (new RetrackersStableSourceSnapshot($adapter))->capture(
            $hash,
            $scalar['values']['recovery_marker'],
        );
        $this->assertTrue(
            $outcome === ['ok' => false,
                'failure' => 'tracker-state-ambiguous'] && count($adapter->calls) === 6,
            'a reordered duplicate URL with mixed enabled state is immediately ambiguous',
        );
    }

    /**
     * Task 5: Hook installation wiring and safety.
     * Proves that init.php and done.php use RETRACKERS_IMPORT_ONLY,
     * do not stop/close/erase in the hook or overwrite no-op in done,
     * and invoke RetrackersLifecycleCoordinator.
     */
    public function testTask5InitAndDoneWiringUsesImportOnlyAndAvoidsLegacyHooks()
    {
        $initPath = __DIR__ . '/../../../plugins/retrackers/init.php';
        $donePath = __DIR__ . '/../../../plugins/retrackers/done.php';
        $initCode = file_get_contents($initPath);
        $doneCode = file_get_contents($donePath);

        $this->assertTrue(
            strpos($initCode, "define('RETRACKERS_IMPORT_ONLY', true);") !== false,
            'init.php defines RETRACKERS_IMPORT_ONLY before imports',
        );
        $this->assertTrue(
            strpos($doneCode, "define('RETRACKERS_IMPORT_ONLY', true);") !== false,
            'done.php defines RETRACKERS_IMPORT_ONLY before imports',
        );

        $this->assertTrue(
            strpos($initCode, 'd.stop') === false,
            'init.php does not carry d.stop in its hook',
        );
        $this->assertTrue(
            strpos($initCode, 'd.close') === false && strpos($initCode, 'd.erase') === false,
            'init.php does not carry d.close or d.erase in its hook',
        );
        $this->assertTrue(
            strpos($initCode, 'd.set_custom4') === false,
            'init.php does not rely on legacy custom4 state',
        );

        $this->assertTrue(
            strpos($doneCode, 'cat=') === false,
            'done.php does not overwrite historical hooks with no-op cat= actions',
        );
        $this->assertTrue(
            strpos($doneCode, 'getOnInsertCommand') === false,
            'done.php does not use getOnInsertCommand overwrite',
        );

        $this->assertTrue(
            class_exists('RetrackersLifecycleCoordinator', false),
            'update.php declares RetrackersLifecycleCoordinator',
        );
        $this->assertTrue(
            strpos($initCode, 'retrackersRunLifecycleInit') !== false,
            'init.php invokes the classified lifecycle initialization seam',
        );
        $this->assertTrue(
            strpos($doneCode, 'retrackersRunLifecycleDone') !== false,
            'done.php invokes the classified lifecycle teardown seam',
        );
    }

    public function testLifecycleEntrypointDiagnosticsBoundArbitraryCoordinatorFailures()
    {
        if (!function_exists('retrackersRunLifecycleInit')
            || !function_exists('retrackersRunLifecycleDone')) {
            $this->assertTrue(
                false,
                'the production lifecycle entrypoint seams publish bounded coordinator failures',
            );
            return;
        }
        $this->installRtorrentQuoteDouble();
        $raw = '<?xml fault="https://tracker.invalid/passkey" path="/private/session">';
        foreach ([$raw, 'receipt-ledger-corrupt'] as $reported) {
            $adapter = new class ($reported) extends RetrackersLifecycleRpcAdapter {
                private $reported;
                public function __construct($reported)
                {
                    $this->reported = $reported;
                }
                public function ensureLedgerExists(&$failure = null)
                {
                    $failure = $this->reported;
                    return(false);
                }
            };
            $jResult = '';
            $failure = null;
            $ok = retrackersRunLifecycleInit(
                'alice',
                '/plugin/run.sh',
                '/usr/bin/php',
                $jResult,
                $failure,
                $adapter,
            );
            $expected = $reported === 'receipt-ledger-corrupt'
                ? 'receipt-ledger-corrupt' : 'lifecycle-unsupported';
            $this->assertTrue(
                $ok === false && strpos($jResult, $expected) !== false
                && strpos($jResult, 'tracker.invalid') === false
                && strpos($jResult, '/private/session') === false,
                'init exposes only a closed classified failure before activation refusal',
            );
        }

        $adapter = new class ($raw) extends RetrackersLifecycleRpcAdapter {
            private $reported;
            public function __construct($reported)
            {
                $this->reported = $reported;
            }
            public function attestLedger(&$failure = null)
            {
                $failure = $this->reported;
                return(false);
            }
        };
        $jResult = '';
        $failure = null;
        $ok = retrackersRunLifecycleDone('alice', $jResult, $failure, $adapter);
        $this->assertTrue(
            $ok === false && strpos($jResult, 'lifecycle-unsupported') !== false
            && strpos($jResult, 'tracker.invalid') === false
            && strpos($jResult, '/private/session') === false,
            'done exposes only a closed classified failure when the coordinator reports raw text',
        );
    }

    public function testDoneEntrypointPublishesExactRestartRequiredTimeout()
    {
        if (!function_exists('retrackersRunLifecycleDone')) {
            $this->assertTrue(
                false,
                'the production done entrypoint seam publishes its timeout classification',
            );
            return;
        }
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('IDLE_CURRENT');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $adapter->ledgerKeys = ['pv:' . str_repeat('1', 32), 'wa:' . str_repeat('a', 32)];
        $jResult = '';
        $failure = null;
        $ok = retrackersRunLifecycleDone('alice', $jResult, $failure, $adapter);
        $operatorMessage
            = 'hook-teardown-pending; daemon restart required after active recovery finishes';
        $this->assertTrue(
            $ok === false && $failure === 'hook-teardown-pending'
            && substr_count($jResult, $operatorMessage) === 1,
            'done publishes the exact restart-required meaning after its real timeout path',
        );
    }

    public function testTask5LifecycleCoordinatorBootstrapInstallFlow()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('BOOTSTRAP');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $failure = null;
        $ok = RetrackersLifecycleCoordinator::init(
            'alice',
            '/opt/rutorrent/plugins/retrackers/run.sh',
            '/usr/bin/php',
            $failure,
            $adapter,
        );
        $this->assertTrue($ok === true && $failure === null, 'init succeeds on BOOTSTRAP state');
        $this->assertTrue($adapter->ensureCalled, 'init idempotently ensures ledger exists');
        $this->assertTrue($adapter->attestCalled, 'init attests the ledger');
        $this->assertTrue(
            count($adapter->callbackHistory) === 2,
            'init executes exactly two atomic callbacks: acquire then final install',
        );
        $this->assertEquals(
            ['bootstrap-acquire', 'init-finalization'],
            array_map(
                function ($callback) {
                    return($callback->name());
                },
                $adapter->callbackHistory,
            ),
            'bootstrap initialization uses only its two narrow callback types',
        );
    }

    public function testLifecycleInitDoesNotActivateFunctionalHooksAfterUnknownDeferredRead()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('BOOTSTRAP');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $adapter->ledgerKeys = ['dq:1'];
        $adapter->readbackFailAt = 2;
        $failure = null;

        $this->assertTrue(
            RetrackersLifecycleCoordinator::init(
                'alice',
                '/opt/rutorrent/plugins/retrackers/run.sh',
                '/usr/bin/php',
                $failure,
                $adapter,
            ) === false && $failure === 'hook-deferred-replay-pending',
            'an unknown deferred-ledger read cannot release the initialization safety gate',
        );
        $this->assertTrue(
            count($adapter->callbackHistory) === 2,
            'functional hooks are not installed after an unknown deferred-ledger read',
        );
    }

    public function testLifecycleInitNeverDeletesAnUnresolvedDeferredInsert()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('BOOTSTRAP');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $localId = str_repeat('A', 40);
        $adapter->ledgerKeys = ['dq:1', 'di:' . $localId];
        $adapter->downloadRowsQueue = [false];
        $failure = null;

        $this->assertTrue(
            RetrackersLifecycleCoordinator::init(
                'alice',
                '/opt/rutorrent/plugins/retrackers/run.sh',
                '/usr/bin/php',
                $failure,
                $adapter,
            ) === false && $failure === 'hook-deferred-replay-pending',
            'an unresolved deferred local id keeps initialization safely pending',
        );
        $this->assertTrue(
            in_array('di:' . $localId, $adapter->ledgerKeys, true),
            'a deferred insert obligation is never discarded without resolution',
        );
    }

    public function testTask5LifecycleCoordinatorInitMultiProfileContainment()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('IDLE_CURRENT');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $failure = null;
        $ok = RetrackersLifecycleCoordinator::init(
            'bob',
            '/opt/rutorrent/plugins/retrackers/run.sh',
            '/usr/bin/php',
            $failure,
            $adapter,
        );
        $this->assertTrue(
            $ok === false && $failure === 'shared-daemon-owner-ambiguous',
            'second profile init triggers multi-profile containment and returns shared-daemon-owner-ambiguous',
        );
        $this->assertEquals(
            ['current-init-acquire', 'containment', 'containment-finalization'],
            array_map(function ($callback) {
                return($callback->name());
            }, $adapter->callbackHistory),
            'containment executes acquire, transition and cleanup as three typed callbacks',
        );
    }

    public function testInitRejectsFamilyTwoWithoutExactNativeMethodsBeforeInstallingHook()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('BOOTSTRAP');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $adapter->nativeMethodsPresent = false;
        $failure = null;
        $this->assertTrue(
            RetrackersLifecycleCoordinator::init(
                'alice',
                '/opt/rutorrent/plugins/retrackers/run.sh',
                '/usr/bin/php',
                $failure,
                $adapter,
            ) === false
            && $failure === 'native-original-capability-unconfirmed'
            && count($adapter->callbackHistory) === 0,
            'family-two daemon without native methods leaves the hook uninstalled',
        );
    }

    public function testTask5LifecycleCoordinatorDoneTeardownFlow()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('IDLE_CURRENT');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $failure = null;
        $ok = RetrackersLifecycleCoordinator::done('alice', $failure, $adapter);
        $this->assertTrue($ok === true && $failure === null, 'done succeeds for registered profile');
        $this->assertEquals(
            ['done-acquire', 'done-finalization'],
            array_map(
                function ($callback) {
                    return($callback->name());
                },
                $adapter->callbackHistory,
            ),
            'done executes acquire and final deletion as two typed callbacks',
        );
    }

    public function testTheShippedTeardownIsFiveSecondsAndThePollAQuarterSecond()
    {
        // Declared nothing, so the plugin's own defaults, read in a child.
        $script = 'define("RETRACKERS_IMPORT_ONLY", true); require $argv[1];'
            . ' echo RETRACKERS_TEARDOWN_TIMEOUT, "|", RETRACKERS_RECEIPT_POLL;';
        $process = proc_open(
            [PHP_BINARY, '-c', __DIR__ . '/../../php-test.ini',
                '-r', $script, '--', realpath(__DIR__ . '/../../../plugins/retrackers/update.php')],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
        );
        $this->assertTrue(is_resource($process), 'a child PHP starts');
        if (!is_resource($process)) {
            return;
        }
        // Drain both streams together so diagnostics cannot block a full stderr pipe.
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        $this->assertTrue(
            $status === 0 && $output === '5|0.25',
            'the child exits successfully with shipped waits of 5 s and 250 ms (exit '
                . $status . ', output ' . var_export($output, true) . ')',
        );
    }

    // The deadline is nanoseconds added to hrtime(true). Narrowed to int
    // first, five seconds is 5e9, past a 32-bit int: PHP 7.4 on such a build
    // keeps the low bits, about 0.7 s, and done() reports hook-teardown-pending
    // before a worker had the seconds it was promised. The suite runs on 64-bit
    // only, so the same narrowing is provoked with a length past PHP_INT_MAX:
    // the arithmetic that survives it is the arithmetic that survives 32 bits.
    public function testTheTeardownDeadlineIsNotNarrowedToAnInt()
    {
        $deadline = new ReflectionMethod('RetrackersLifecycleCoordinator', 'teardownDeadline');
        if (PHP_VERSION_ID < 80100) {
            $deadline->setAccessible(true);
        }
        $seconds = 1e10;
        $before = hrtime(true);
        $at = $deadline->invoke(null, $seconds);
        $this->assertTrue(
            $at - $before >= $seconds * 1e9 * 0.999,
            'a deadline of ' . $seconds . ' s lies that far ahead, not wrapped or clamped ('
                . var_export($at, true) . ')',
        );
    }

    // Both cases measure elapsed time with a monotonic timer. Teardown also
    // uses a monotonic deadline in production; receipt polling uses usleep.
    // The upper bounds reject the shipped waits.
    public function testDelayedReceiptsArePolledAtTheDeclaredInterval()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)) {
            $this->assertTrue(false, 'receipt polling requires a complete immutable obligation');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $tx = str_repeat('2', 32);
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->loadCallbackResults = [false];
        // Three polls before the fence lands: 750 ms at the default, 30 ms declared.
        $adapter->loadPhaseReceiptSequence = [false,
            ['begin' => '1', 'fence' => '0'],
            ['begin' => '1', 'fence' => '0'],
            ['begin' => '1', 'fence' => '1']];
        $failure = null;
        $began = hrtime(true);
        $result = RetrackersRecoveryCoordinator::dispatchLoadObligation(
            $tx,
            $fixture['obligation']->candidate(),
            $adapter,
            $failure,
            true,
        );
        $took = (hrtime(true) - $began) / 1e9;
        $this->closeTask5Fixture($fixture);
        $this->assertTrue(
            $result === true && $failure === null
            && $adapter->loadPhaseReceiptReads === 4,
            'the fixture sequence completes successfully on its fourth receipt read',
        );
        $this->assertTrue(
            $took >= 3 * RETRACKERS_RECEIPT_POLL && $took < 0.2,
            'and the polls are the declared ' . RETRACKERS_RECEIPT_POLL . ' s, not 250 ms ('
                . round($took, 3) . 's)',
        );
    }

    public function testSuccessfulFenceWaitWritesNoRecoveryLine()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)) {
            $this->assertTrue(false, 'the fence wait requires a complete immutable obligation');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $tx = str_repeat('2', 32);
        $this->recoveryTestAdapter();
        $adapter = new class (['wa:' . $tx], []) extends RetrackersRecoveryTestAdapter {
            public $loud = [];
            public function recordRecoveryFailure($failure)
            {
                $this->loud[] = $failure;
                parent::recordRecoveryFailure($failure);
            }
        };
        $adapter->loadCallbackResults = [false];
        $adapter->loadPhaseReceiptSequence = [false,
            ['begin' => '1', 'fence' => '0'],
            ['begin' => '1', 'fence' => '0'],
            ['begin' => '1', 'fence' => '1']];
        $failure = null;
        $result = RetrackersRecoveryCoordinator::dispatchLoadObligation(
            $tx,
            $fixture['obligation']->candidate(),
            $adapter,
            $failure,
            true,
        );
        $this->closeTask5Fixture($fixture);
        $this->assertTrue(
            $result === true && $failure === null && $adapter->loud === []
            && $adapter->recoveryFailure() === 'load-fence-pending',
            'a fence that lands records its wait quietly and the successful worker writes no recovery line',
        );
    }

    public function testTask5LifecycleCoordinatorDoneWithActiveWorkersTimesOut()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('IDLE_CURRENT');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $adapter->ledgerKeys = ['pv:' . str_repeat('1', 32), 'wa:' . str_repeat('a', 32)];
        $failure = null;
        $began = hrtime(true);
        $ok = RetrackersLifecycleCoordinator::done('alice', $failure, $adapter);
        $took = (hrtime(true) - $began) / 1e9;
        $this->assertTrue(
            $ok === false && $failure === 'hook-teardown-pending',
            'done times out with active worker keys and returns hook-teardown-pending',
        );
        $this->assertTrue(
            count($adapter->callbackHistory) === 1,
            'done does not perform final hook deletion when worker keys remain active',
        );
        $this->assertTrue(
            $took >= RETRACKERS_TEARDOWN_TIMEOUT && $took < 1.0,
            'and the timeout is the declared ' . RETRACKERS_TEARDOWN_TIMEOUT . ' s, not 5 s ('
                . round($took, 2) . 's)',
        );
    }

    public function testReadyOnlyReceiptsBlockInitDoneAndContainmentRelease()
    {
        $this->installRtorrentQuoteDouble();
        foreach (['v1:candidate-ready:', 'v1:rollback-ready:'] as $prefix) {
            $receipt = $prefix . str_repeat('a', 32);

            $bootstrap = $this->historicalStateFixture('BOOTSTRAP');
            $init = $this->lifecycleQueueAdapter([
                $bootstrap['sample'], $bootstrap['sample']]);
            $init->afterCallbackLedgerAdds = ['bootstrap-acquire' => [$receipt]];
            $failure = null;
            $this->assertTrue(
                RetrackersLifecycleCoordinator::init(
                    'alice',
                    '/plugin/run.sh',
                    '/usr/bin/php',
                    $failure,
                    $init,
                ) === false
                && $failure === 'hook-deferred-replay-pending'
                && count($init->callbackHistory) === 1,
                $prefix . ' blocks init final release as an active receipt',
            );

            $idle = $this->historicalStateFixture('IDLE_CURRENT');
            $done = $this->lifecycleQueueAdapter([$idle['sample'], $idle['sample']]);
            $done->ledgerKeys = [$receipt];
            $done->readbackFailAt = 2;
            $failure = null;
            $this->assertTrue(
                RetrackersLifecycleCoordinator::done(
                    'alice',
                    $failure,
                    $done,
                ) === false
                && $failure === 'hook-teardown-unconfirmed'
                && count($done->callbackHistory) === 1,
                $prefix . ' blocks done final release as an active receipt',
            );

            $contain = $this->lifecycleQueueAdapter([$idle['sample'], $idle['sample']]);
            $contain->ledgerKeys = [$receipt];
            $contain->readbackFailAt = 3;
            $failure = null;
            $this->assertTrue(
                RetrackersLifecycleCoordinator::init(
                    'bob',
                    '/plugin/run.sh',
                    '/usr/bin/php',
                    $failure,
                    $contain,
                ) === false
                && $failure === 'shared-daemon-owner-ambiguous-uncontained'
                && count($contain->callbackHistory) === 2,
                $prefix . ' blocks containment final release as an active receipt',
            );
        }
    }

    public function testLifecycleDoneKeepsTheSafetyOwnerStickyWhenALedgerReadIsUnknown()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('IDLE_CURRENT');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $adapter->readbackFailAt = 1;
        $failure = null;

        $this->assertTrue(
            RetrackersLifecycleCoordinator::done('alice', $failure, $adapter) === false
            && $failure === 'lifecycle-acquire-unconfirmed',
            'an unknown post-acquire ledger read cannot be reinterpreted as an empty ledger',
        );
        $this->assertTrue(
            count($adapter->callbackHistory) === 1,
            'unknown ledger state keeps the safety hook and lifecycle owner sticky',
        );
    }

    public function testDoneResumesItsOwnPendingV2TeardownAfterWorkerFinalizes()
    {
        $this->installRtorrentQuoteDouble();
        $hash = str_repeat('A', 40);
        $localId = str_repeat('B', 40);
        $tx = str_repeat('c', 32);
        $incarnation = str_repeat('e', 32);
        $marker = 'v2:original:0:' . $localId . ':' . hash('sha256', 'alice') . ':' . $tx;
        $fixture = $this->historicalStateFixture('IDLE_CURRENT');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $adapter->ledgerKeys = ['wp:' . $localId];
        $adapter->downloadRowsQueue = array_fill(0, 8, [[$hash, $localId]]);
        $adapter->sourceScalarQueue = array_fill(0, 8, ['family' => 2,
            'values' => ['local_id' => $localId, 'recovery_marker' => $marker,
                'recovery_ack' => $marker]]);
        $failure = null;
        $first = RetrackersLifecycleCoordinator::done('alice', $failure, $adapter);
        $this->assertTrue(
            $first === false && $failure === 'hook-teardown-pending'
            && in_array('wp:' . $localId, $adapter->ledgerKeys, true),
            'first done owns D but keeps active v2 wp through its bounded wait',
        );
        $adapter->queueCurrentSample();
        $adapter->downloadRowsQueue = [[[$hash, $localId]]];
        $adapter->sourceScalarQueue = [['family' => 2, 'values' => [
            'local_id' => $localId, 'recovery_marker' => '', 'recovery_ack' => '']]];
        $adapter->nativeFinalized = ['tx' => $tx, 'incarnation' => $incarnation];
        $adapter->nativeIncarnation = $incarnation;
        $failure = null;
        $second = RetrackersLifecycleCoordinator::done('alice', $failure, $adapter);
        $this->assertTrue(
            $second === true && $failure === null
            && !in_array('wp:' . $localId, $adapter->ledgerKeys, true)
            && array_map(
                function ($callback) {
                    return($callback->name());
                },
                $adapter->callbackHistory,
            ) === ['done-acquire',
                'native-pending-retire', 'done-finalization'],
            'repeated done resumes only its exact D owner and terminal T/I cleanup',
        );
    }

    public function testNativeWpRetirementUsesTerminalIncarnationAcrossLocalIdDrift()
    {
        $this->installRtorrentQuoteDouble();
        $hash = str_repeat('A', 40);
        $originalLocalId = str_repeat('B', 40);
        $currentLocalId = str_repeat('C', 40);
        $tx = str_repeat('d', 32);
        $incarnation = str_repeat('e', 32);
        $fixture = $this->historicalStateFixture('IDLE_CURRENT');
        foreach ([false, true] as $foreignIncarnation) {
            $adapter = $this->lifecycleQueueAdapter([$fixture['sample']]);
            $adapter->ledgerKeys = ['wp:' . $originalLocalId];
            $adapter->sourceScalarQueue = [['family' => 2, 'values' => [
                'local_id' => $currentLocalId, 'recovery_marker' => '',
                'recovery_ack' => '']]];
            $failure = null;
            $adapter->sourceScalarSnapshot($hash, $failure);
            $adapter->nativeFinalized = ['tx' => $tx, 'incarnation' => $incarnation];
            $adapter->nativeIncarnation = $foreignIncarnation ? str_repeat('f', 32) : $incarnation;
            $callback = RetrackersLifecycleCallbacks::retireNativePending(
                $hash,
                $originalLocalId,
                $tx,
                $incarnation,
            );
            $result = $adapter->executeLifecycleCallback($callback, $failure);
            $this->assertTrue(
                $result === ($foreignIncarnation ? 'CHANGED' : 'ACQUIRED')
                && in_array('wp:' . $originalLocalId, $adapter->ledgerKeys, true) === $foreignIncarnation,
                $foreignIncarnation ? 'foreign same-hash I cannot retire the old wp'
                : 'cold restart L drift does not block exact terminal T/I retirement',
            );
        }
    }

    public function testDoneRetiresFinalizedNativeWpButKeepsActiveV2Pending()
    {
        $this->installRtorrentQuoteDouble();
        $hash = str_repeat('A', 40);
        $localId = str_repeat('B', 40);
        $tx = str_repeat('c', 32);
        $incarnation = str_repeat('e', 32);
        $marker = 'v2:original:0:' . $localId . ':' . hash('sha256', 'alice') . ':' . $tx;
        $fixture = $this->historicalStateFixture('IDLE_CURRENT');
        $active = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $active->ledgerKeys = ['wp:' . $localId];
        $active->downloadRowsQueue = array_fill(0, 8, [[$hash, $localId]]);
        $activeScalar = ['family' => 2, 'values' => [
            'local_id' => $localId, 'recovery_marker' => $marker,
            'recovery_ack' => $marker]];
        $active->sourceScalarQueue = array_fill(0, 8, $activeScalar);
        $failure = null;
        $this->assertTrue(
            RetrackersLifecycleCoordinator::done('alice', $failure, $active) === false
            && $failure === 'hook-teardown-pending'
            && in_array('wp:' . $localId, $active->ledgerKeys, true)
            && array_map(
                function ($callback) {
                    return($callback->name());
                },
                $active->callbackHistory,
            ) === ['done-acquire'],
            'active v2 claim stays pending without generic marker cancellation',
        );

        $finalized = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $finalized->ledgerKeys = ['wp:' . $localId];
        $finalized->downloadRowsQueue = [[[$hash, $localId]]];
        $finalized->sourceScalarQueue = [['family' => 2, 'values' => [
            'local_id' => $localId, 'recovery_marker' => '',
            'recovery_ack' => '']]];
        $finalized->nativeFinalized = ['tx' => $tx, 'incarnation' => $incarnation];
        $finalized->nativeIncarnation = $incarnation;
        $failure = null;
        $finalizedDone = RetrackersLifecycleCoordinator::done('alice', $failure, $finalized);
        $this->assertTrue(
            $finalizedDone === true
            && $failure === null && !in_array('wp:' . $localId, $finalized->ledgerKeys, true)
            && array_map(
                function ($callback) {
                    return($callback->name());
                },
                $finalized->callbackHistory,
            ) === [
                'done-acquire', 'native-pending-retire', 'done-finalization'],
            'done retires crash-left wp only after exact native T/I and marker-free CAS',
        );
    }

    public function testLifecycleDoneDoesNotBlindlyDeleteAPendingWorkerLease()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('IDLE_CURRENT');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $localId = str_repeat('B', 40);
        $adapter->ledgerKeys = ['wp:' . $localId];
        $adapter->downloadRowsQueue = [false];
        $failure = null;

        $this->assertTrue(
            RetrackersLifecycleCoordinator::done('alice', $failure, $adapter) === false
            && $failure === 'hook-teardown-unconfirmed',
            'a pending worker lease must be reconciled with its object before teardown',
        );
        $this->assertTrue(
            in_array('wp:' . $localId, $adapter->ledgerKeys, true),
            'done never deletes a pending worker lease using ledger presence alone',
        );
    }

    public function testLifecycleBootstrapAcquireIsOneAtomicTypedCallbackWithTaFirst()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('RetrackersLifecycleCallbacks', false)) {
            $this->assertTrue(false, 'update.php declares the narrow lifecycle callback builders');
            return;
        }
        $userHash = hash('sha256', 'alice');
        $claimHash = hash('sha256', 'functional');
        $callback = RetrackersLifecycleCallbacks::bootstrapAcquire(
            str_repeat('1', 32),
            str_repeat('2', 32),
            $userHash,
            $claimHash,
            'tadd_trackers1alice',
            'tadd_trackers2alice',
            'defer-action',
        );

        $this->assertTrue(
            $callback instanceof RetrackersLifecycleCallback,
            'bootstrap acquire returns a typed lifecycle callback',
        );
        $this->assertTrue(
            $callback->method() === 'branch' && count($callback->params()) === 4,
            'bootstrap acquire is one global daemon callback',
        );
        $this->assertTrue(
            $callback->successSentinel() === 'ACQUIRED',
            'the lifecycle success sentinel is frozen as literal ACQUIRED',
        );
        $this->assertEquals(
            ['ACQUIRED', 'CHANGED'],
            $callback->allowedSentinels(),
            'the lifecycle callback declares its complete scalar sentinel set',
        );
        $this->assertTrue(
            strpos(
                $callback->params()[1],
                'not=(method.list_keys,rr.receipts.v1)',
            ) !== false,
            'bootstrap CASes the complete sampled empty ledger, not only its own future keys',
        );
        $body = $callback->params()[2];
        $this->assertTextOrder($body, [
            'method.set_key=rr.receipts.v1,ta:1,1',
            'method.set_key=rr.receipts.v1,pv:' . str_repeat('2', 32) . ',1',
            'method.set_key=rr.receipts.v1,to:' . str_repeat('1', 32) . ':i:' . $userHash . ',1',
            'method.set_key=rr.receipts.v1,pf:' . $userHash . ':' . $claimHash . ',1',
            'method.set_key=event.download.inserted_new,tadd_trackers1alice',
            'method.set_key=event.download.inserted_new,tadd_trackers2alice',
            'ACQUIRED',
        ], 'bootstrap sets ta first and returns the sentinel only after D/D');
    }

    public function testLifecycleCurrentAcquireRotatesSampledEpochAndOnlyChangedClaim()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('RetrackersLifecycleCallbacks', false)) {
            $this->assertTrue(false, 'update.php declares current-init acquire callback builder');
            return;
        }
        $userHash = hash('sha256', 'alice');
        $oldClaim = hash('sha256', 'old-functional');
        $newClaim = hash('sha256', 'new-functional');
        $callback = RetrackersLifecycleCallbacks::currentInitAcquire(
            str_repeat('0', 32),
            str_repeat('1', 32),
            str_repeat('2', 32),
            $userHash,
            $oldClaim,
            $newClaim,
            'tadd_trackers1alice',
            'tadd_trackers2alice',
            'defer-action',
        );
        $body = $callback->params()[2];

        $this->assertTextOrder($body, [
            'method.set_key=rr.receipts.v1,ta:1,1',
            'method.set_key=rr.receipts.v1,pv:' . str_repeat('0', 32),
            'method.set_key=rr.receipts.v1,pv:' . str_repeat('1', 32) . ',1',
            'method.set_key=rr.receipts.v1,to:' . str_repeat('2', 32) . ':i:' . $userHash . ',1',
            'method.set_key=rr.receipts.v1,pf:' . $userHash . ':' . $newClaim . ',1',
            'method.set_key=rr.receipts.v1,pf:' . $userHash . ':' . $oldClaim,
        ], 'current init rotates the sampled epoch and installs the future claim before deleting the changed claim');
        $this->assertTrue(
            substr_count(
                $body,
                'method.set_key=rr.receipts.v1,pf:' . $userHash . ':' . $oldClaim,
            ) === 1,
            'current init deletes only the sampled old claim',
        );
    }

    public function testLifecycleCurrentAcquireKeepsAnUnchangedPreparedClaimSatisfiable()
    {
        $this->installRtorrentQuoteDouble();
        $userHash = hash('sha256', 'alice');
        $claimHash = hash('sha256', 'functional');
        $callback = RetrackersLifecycleCallbacks::currentInitAcquire(
            str_repeat('0', 32),
            str_repeat('1', 32),
            str_repeat('2', 32),
            $userHash,
            $claimHash,
            $claimHash,
            'tadd_trackers1alice',
            'tadd_trackers2alice',
            'defer-action',
        );
        $condition = $callback->params()[1];
        $claim = 'method.has_key=rr.receipts.v1,pf:' . $userHash . ':' . $claimHash;

        $this->assertTrue(
            substr_count($condition, $claim) === 1
            && strpos($condition, 'not=' . rTorrent::quoteCommandArg($claim)) === false,
            'an unchanged sampled claim is required present without a contradictory absent predicate',
        );
        $this->assertTrue(
            substr_count(
                $callback->params()[2],
                'method.set_key=rr.receipts.v1,pf:' . $userHash . ':' . $claimHash,
            ) === 1,
            'an unchanged prepared claim is retained and never deleted',
        );
    }

    public function testLifecycleAcceptedResponseLossIsOneShotAndKeepsOwnerSticky()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('BOOTSTRAP');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $adapter->callbackResults = [false];
        $failure = null;

        $this->assertTrue(
            RetrackersLifecycleCoordinator::init(
                'alice',
                '/plugin/run.sh',
                '/usr/bin/php',
                $failure,
                $adapter,
            ) === false
            && $failure === 'lifecycle-acquire-unconfirmed',
            'an accepted response loss leaves acquisition visibly unconfirmed',
        );
        $this->assertTrue(
            count($adapter->callbackHistory) === 1
            && $adapter->callbackHistory[0]->name() === 'bootstrap-acquire',
            'the unknown callback is never retried, revoked, or followed by functional activation',
        );
    }

    public function testLifecycleContainmentSetsMaBeforeEveryOverwriteAndKeepsLiveReceipts()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('RetrackersLifecycleCallbacks', false)) {
            $this->assertTrue(false, 'update.php declares containment callback builder');
            return;
        }
        $userHash = hash('sha256', 'bob');
        $profiles = [
            ['user' => 'alice', 'user_hash' => hash('sha256', 'alice'),
                'claim_hash' => hash('sha256', 'functional-alice')],
            ['user' => 'bob', 'user_hash' => $userHash,
                'claim_hash' => hash('sha256', 'functional-bob')],
        ];
        $callback = RetrackersLifecycleCallbacks::contain(
            str_repeat('0', 32),
            str_repeat('1', 32),
            str_repeat('2', 32),
            $userHash,
            $profiles,
            'safety-action',
        );
        $body = $callback->params()[2];
        $ma = strpos($body, 'method.set_key=rr.receipts.v1,ma:1,1');
        $firstOverwrite = strpos($body, 'method.set_key=event.download.inserted_new');

        $this->assertTrue(
            $ma !== false && $firstOverwrite !== false && $ma < $firstOverwrite,
            'containment installs ma before every hook overwrite',
        );
        $this->assertTrue(
            strpos($body, 'method.set_key=rr.receipts.v1,wh:') === false
            && strpos($body, 'method.set_key=rr.receipts.v1,wa:') === false,
            'containment never deletes a live hook or worker receipt',
        );
        $this->assertTextOrder($body, [
            'method.set_key=event.download.inserted_new,tadd_trackers1alice',
            'method.set_key=event.download.inserted_new,tadd_trackers2alice',
            'method.set_key=event.download.inserted_new,tadd_trackers1bob',
            'method.set_key=event.download.inserted_new,tadd_trackers2bob',
            'method.set_key=rr.receipts.v1,pf:' . $profiles[0]['user_hash'] . ':'
                . $profiles[0]['claim_hash'],
            'method.set_key=rr.receipts.v1,pf:' . $profiles[1]['user_hash'] . ':'
                . $profiles[1]['claim_hash'],
        ], 'containment writes every profile S/S before deleting the first claim');
    }

    public function testLifecycleDoneAcquireRequiresOwnSoleFunctionalProfile()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('RetrackersLifecycleCallbacks', false)) {
            $this->assertTrue(false, 'update.php declares done acquire callback builder');
            return;
        }
        $userHash = hash('sha256', 'alice');
        $claimHash = hash('sha256', 'functional');
        $callback = RetrackersLifecycleCallbacks::doneAcquire(
            str_repeat('0', 32),
            str_repeat('1', 32),
            str_repeat('2', 32),
            $userHash,
            $claimHash,
            'tadd_trackers1alice',
            'tadd_trackers2alice',
            'functional',
            'safety-action',
        );
        $condition = $callback->params()[1];

        $this->assertTrue(
            strpos($condition, 'pf:' . $userHash . ':' . $claimHash) !== false
            && strpos($condition, 'pv:' . str_repeat('0', 32)) !== false
            && strpos($condition, 'tadd_trackers1alice') !== false
            && strpos($condition, 'tadd_trackers2alice') !== false,
            'done acquire CAS binds the sampled epoch, sole owner claim and complete pair',
        );
        $this->assertTrue(
            strpos(
                $callback->params()[2],
                'method.set_key=rr.receipts.v1,pf:' . $userHash . ':' . $claimHash,
            ) === false,
            'done acquire retains the exact profile claim',
        );
    }

    public function testDoneAcquireRejectsCooperativeValueAndProfileDriftWithoutWrites()
    {
        $this->installRtorrentQuoteDouble();
        foreach (['value', 'profile'] as $mutation) {
            $fixture = $this->historicalStateFixture('IDLE_CURRENT');
            $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
            $adapter->beforeCallbackLedgerRemoves = ['pv:' . str_repeat('1', 32)];
            $adapter->beforeCallbackLedgerAdds = ['pv:' . str_repeat('9', 32)];
            if ($mutation === 'value') {
                $oldClaim = 'pf:' . hash('sha256', 'alice') . ':'
                    . hash('sha256', 'functional-alice-exact-bytes');
                $newAction = 'functional-alice-concurrent-bytes';
                $adapter->beforeCallbackLedgerRemoves[] = $oldClaim;
                $adapter->beforeCallbackLedgerAdds[] = 'pf:' . hash('sha256', 'alice') . ':'
                    . hash('sha256', $newAction);
                $adapter->beforeCallbackActionChanges = ['tadd_trackers1alice' => $newAction];
            } else {
                $bobAction = 'functional-bob-concurrent-bytes';
                $adapter->beforeCallbackActionChanges = [
                    'tadd_trackers1bob' => $bobAction,
                    'tadd_trackers2bob' => $this->historicalSafetyActionFixture(),
                ];
                $adapter->beforeCallbackLedgerAdds[] = 'pf:' . hash('sha256', 'bob') . ':'
                    . hash('sha256', $bobAction);
            }
            $failure = null;
            $result = RetrackersLifecycleCoordinator::done('alice', $failure, $adapter);
            $this->assertTrue(
                $result === false && $failure === 'lifecycle-busy'
                && $adapter->callbackReturnHistory === ['CHANGED']
                && $adapter->modelWriteCount === 0,
                'a cooperative ' . $mutation . ' change rotates pv, returns exact CHANGED and writes nothing',
            );
        }
    }

    public function testDoneAcquireCommandModelReadsBackExactSoleSafetyOwner()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('IDLE_CURRENT');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $failure = null;
        $before = $adapter->coherentLifecycleReadback(
            'alice',
            'functional-alice-exact-bytes',
            $failure,
        );
        $userHash = hash('sha256', 'alice');
        $token = str_repeat('2', 32);
        $newEpoch = str_repeat('3', 32);
        $claimHash = hash('sha256', 'functional-alice-exact-bytes');
        $callback = RetrackersLifecycleCallbacks::doneAcquire(
            str_repeat('1', 32),
            $newEpoch,
            $token,
            $userHash,
            $claimHash,
            'tadd_trackers1alice',
            'tadd_trackers2alice',
            'functional-alice-exact-bytes',
            $this->historicalSafetyActionFixture(),
        );
        $result = $adapter->executeLifecycleCallback($callback, $failure);
        $after = $adapter->coherentLifecycleReadback(
            'alice',
            'functional-alice-exact-bytes',
            $failure,
        );

        $this->assertTrue(
            $before['phase'] === 'IDLE_CURRENT' && $result === 'ACQUIRED'
            && $after['phase'] === 'DONE_OWNER' && $after['persistent_epoch'] === $newEpoch
            && $after['owner'] === ['token' => $token, 'mode' => 'd', 'user_hash' => $userHash]
            && $after['profile_count'] === 1 && $after['claim_count'] === 1
            && $after['profiles'][0]['pair'] === 'S/S'
            && $after['profiles'][0]['claim_hash'] === $claimHash,
            'the actual done callback body classifies only as exact sole-profile S/S DONE_OWNER',
        );
    }

    public function testCommandModelRejectsAnAcquiredBodyMissingItsOwnerWrite()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('IDLE_CURRENT');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $userHash = hash('sha256', 'alice');
        $token = str_repeat('2', 32);
        $callback = RetrackersLifecycleCallbacks::doneAcquire(
            str_repeat('1', 32),
            str_repeat('3', 32),
            $token,
            $userHash,
            hash('sha256', 'functional-alice-exact-bytes'),
            'tadd_trackers1alice',
            'tadd_trackers2alice',
            'functional-alice-exact-bytes',
            $this->historicalSafetyActionFixture(),
        );
        $property = new ReflectionProperty('RetrackersLifecycleCallback', 'params');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $params = $property->getValue($callback);
        $ownerWrite = rTorrent::quoteCommandArg('$method.set_key=rr.receipts.v1,to:'
            . $token . ':d:' . $userHash . ',1') . ',';
        $this->assertTrue(
            substr_count($params[2], $ownerWrite) === 1,
            'the command-model mutation removes one exact owner command',
        );
        $params[2] = str_replace($ownerWrite, '', $params[2]);
        $property->setValue($callback, $params);
        $failure = null;
        $this->assertTrue(
            $adapter->executeLifecycleCallback($callback, $failure) === 'ACQUIRED'
            && $adapter->coherentLifecycleReadback(
                'alice',
                'functional-alice-exact-bytes',
                $failure,
            ) === false
            && $failure === 'ledger-corrupt',
            'an ACQUIRED tail cannot make a malformed actual callback body satisfy expected state',
        );
    }

    public function testLifecycleDoneCancellationLinearizesPendingVersusAdoptedWorker()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('RetrackersLifecycleCallbacks', false)) {
            $this->assertTrue(false, 'update.php declares pending cancellation callback builder');
            return;
        }
        $localId = str_repeat('A', 40);
        $handoff = 'v1:original:0:' . $localId . ':' . hash('sha256', 'alice');
        $callback = RetrackersLifecycleCallbacks::cancelPending(
            str_repeat('0', 32),
            str_repeat('1', 32),
            hash('sha256', 'alice'),
            str_repeat('B', 40),
            $localId,
            $handoff,
        );
        $condition = $callback->params()[1];
        $body = $callback->params()[2];

        $this->assertTrue(
            strpos($condition, 'wp:' . $localId) !== false
            && strpos($condition, 'd.local_id=') !== false && strpos($condition, $handoff) !== false,
            'pending cancellation CASes the lease against exact object ownership',
        );
        $this->assertTextOrder($body, [
            'd.custom.set=retrackers-recovery-ack,',
            'd.custom.set=retrackers-recovery,',
            'method.set_key=rr.receipts.v1,wp:' . $localId,
        ], 'done clears ack, marker, then wp so worker adoption linearizes on one side');
    }

    public function testLifecycleFinalizationDeletesHooksDirectlyAndTaLast()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('RetrackersLifecycleCallbacks', false)) {
            $this->assertTrue(false, 'update.php declares done finalization callback builder');
            return;
        }
        $userHash = hash('sha256', 'alice');
        $claimHash = hash('sha256', 'functional');
        $callback = RetrackersLifecycleCallbacks::doneFinalization(
            str_repeat('0', 32),
            str_repeat('1', 32),
            str_repeat('2', 32),
            $userHash,
            $claimHash,
            'tadd_trackers1alice',
            'tadd_trackers2alice',
        );
        $body = $callback->params()[2];

        $this->assertTextOrder($body, [
            'method.set_key=rr.receipts.v1,pv:' . str_repeat('0', 32),
            'method.set_key=rr.receipts.v1,pv:' . str_repeat('1', 32) . ',1',
            'method.set_key=event.download.inserted_new,tadd_trackers1alice',
            'method.set_key=event.download.inserted_new,tadd_trackers2alice',
            'method.set_key=rr.receipts.v1,pf:' . $userHash . ':' . $claimHash,
            'method.set_key=rr.receipts.v1,to:' . str_repeat('2', 32) . ':d:' . $userHash,
            'method.set_key=rr.receipts.v1,ta:1',
            'ACQUIRED',
        ], 'done finalization uses direct two-argument hook deletes and removes ta last');
        $this->assertTrue(
            strpos($body, 'tadd_trackers1alice,cat=') === false
            && strpos($body, 'tadd_trackers2alice,cat=') === false,
            'finalization cannot replace either hook with a no-op action',
        );
    }

    public function testDeferredReplayClearsDqBeforeDirectScanAndPreservesUnknownOrStaleDi()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('RetrackersLifecycleCallbacks', false)) {
            $this->assertTrue(false, 'update.php declares deferred callback builders');
            return;
        }
        $localId = str_repeat('A', 40);
        $clear = RetrackersLifecycleCallbacks::clearDeferredDirty(
            str_repeat('0', 32),
            str_repeat('1', 32),
            'i',
            hash('sha256', 'alice'),
        );
        $stale = RetrackersLifecycleCallbacks::deleteStaleDeferred(
            str_repeat('0', 32),
            str_repeat('1', 32),
            'i',
            hash('sha256', 'alice'),
            $localId,
        );

        $this->assertTrue(
            strpos($clear->params()[1], 'dq:1') !== false
            && strpos($clear->params()[2], 'dq:1') !== false,
            'dq clear is owner-CASed before any deferred scan',
        );
        $this->assertTrue(
            strpos($stale->params()[2], 'di:' . $localId) !== false
            && strpos($stale->params()[2], 'dq:1') === false,
            'a known stale local id deletes only its owned di obligation',
        );
        $code = file_get_contents(__DIR__ . '/../../../plugins/retrackers/update.php');
        $this->assertTrue(
            strpos($code, "retrackersBuildDirectRequest('d.multicall2'") !== false,
            'deferred replay resolves local ids with the direct d.multicall2 request',
        );
    }

    public function testLifecycleLateDqBlocksReleaseAndAdapterHasNoGenericMutationSurface()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('RetrackersLifecycleCallbacks', false)) {
            $this->assertTrue(false, 'update.php declares lifecycle finalization callback builders');
            return;
        }
        $callback = RetrackersLifecycleCallbacks::initFinalization(
            str_repeat('0', 32),
            str_repeat('1', 32),
            str_repeat('2', 32),
            hash('sha256', 'alice'),
            'tadd_trackers1alice',
            'tadd_trackers2alice',
            'functional',
            'safety-action',
        );

        $this->assertTrue(
            strpos($callback->params()[1], 'dq:1') !== false,
            'a late deferred event blocks final lifecycle release inside the same callback',
        );
        $this->assertTrue(
            !method_exists('RetrackersLifecycleRpcAdapter', 'executeMulticall')
            && !method_exists('RetrackersLifecycleRpcAdapter', 'executeDirectMutation'),
            'the lifecycle adapter exposes no generic state mutation entry point',
        );
    }

    public function testDeferredReplayClearsBeforeScanAndLaunchesTheExactFreshLocalId()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('BOOTSTRAP');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $localId = str_repeat('A', 40);
        $hash = str_repeat('B', 40);
        $adapter->ledgerKeys = ['dq:1', 'di:' . $localId];
        $adapter->downloadRowsQueue = [[[$hash, $localId]]];
        $adapter->sourceScalarQueue = [['family' => 2, 'values' => [
            'local_id' => $localId, 'state' => '0', 'recovery_marker' => '',
            'recovery_ack' => '', 'custom3' => '',
        ]]];
        $failure = null;

        $this->assertTrue(RetrackersLifecycleCoordinator::init(
            'alice',
            '/plugin/run.sh',
            '/usr/bin/php',
            $failure,
            $adapter,
        ) === true
            && $failure === null, 'one exact local-id match is replayed before init finalization');
        $this->assertEquals(
            [
                'bootstrap-acquire', 'deferred-dirty-clear', 'deferred-replay', 'init-finalization',
            ],
            array_map(function ($callback) {
                return($callback->name());
            }, $adapter->callbackHistory),
            'dq clear is acknowledged before the direct scan and replay callback',
        );
        $this->assertTrue(
            $adapter->downloadRowReads === 1
            && $adapter->callbackHistory[2]->params()[0] === $hash,
            'replay uses one fresh direct scan and targets its paired hash',
        );
        $this->assertTrue(
            strpos($adapter->callbackHistory[2]->params()[1], 'value=0') !== false,
            'deferred replay compares numeric state with numeric value',
        );
        $this->assertTrue(
            strpos($adapter->callbackHistory[2]->params()[1], 'd.state=') !== false,
            'replay CASes the sampled state carried by the exact handoff marker',
        );
    }

    public function testDeferredReplayDistinguishesCheckerMarkerFromUserLabel()
    {
        $this->installRtorrentQuoteDouble();
        foreach (['marker', 'label', 'metadata'] as $kind) {
            $fixture = $this->historicalStateFixture('BOOTSTRAP');
            $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
            $localId = str_repeat('A', 40);
            $hash = str_repeat('B', 40);
            $adapter->ledgerKeys = ['dq:1', 'di:' . $localId];
            $adapter->downloadRowsQueue = [[[$hash, $localId]]];
            $adapter->sourceScalarQueue = [['family' => 2, 'values' => [
                'local_id' => $localId, 'state' => '0', 'recovery_marker' => '',
                'recovery_ack' => '', 'custom3' => '',
                'custom1' => $kind === 'label' ? '.chk-meta' : '',
                'chk_meta_old' => $kind === 'marker' ? str_repeat('C', 40) : '',
            ]]];
            if ($kind === 'metadata') {
                $adapter->metadataRows[$hash] = $localId;
            }
            $failure = null;
            $result = RetrackersLifecycleCoordinator::init(
                'alice',
                '/plugin/run.sh',
                '/usr/bin/php',
                $failure,
                $adapter,
            );
            $this->assertTrue(
                $result === true && $failure === null,
                'the ' . $kind . ' row completes initialization',
            );
            $this->assertEquals(
                [
                    'bootstrap-acquire', 'deferred-dirty-clear',
                    $kind === 'marker' ? 'deferred-service-skip'
                        : ($kind === 'metadata' ? 'deferred-metadata-skip' : 'deferred-replay'),
                    'init-finalization',
                ],
                array_map(
                    function ($callback) {
                        return($callback->name());
                    },
                    $adapter->callbackHistory,
                ),
                'the checker marker is skipped while a user label reaches deferred replay',
            );
            if ($kind === 'metadata') {
                $this->assertTrue(
                    count($adapter->sourceScalarQueue) === 1,
                    'metadata retirement reads no source snapshot and never reaches worker or claim work',
                );
            }
            $this->assertTrue(
                !in_array('di:' . $localId, $adapter->ledgerKeys, true),
                'the ' . $kind . ' obligation is removed from the ledger',
            );
        }
    }

    public function testDeferredReplayDeletesOnlyAKnownStaleDiAndUnknownScanPreservesIt()
    {
        $this->installRtorrentQuoteDouble();
        $localId = str_repeat('A', 40);
        foreach ([[], false] as $index => $rows) {
            $fixture = $this->historicalStateFixture('BOOTSTRAP');
            $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
            $adapter->ledgerKeys = ['dq:1', 'di:' . $localId];
            $adapter->downloadRowsQueue = [$rows];
            $failure = null;
            $result = RetrackersLifecycleCoordinator::init(
                'alice',
                '/plugin/run.sh',
                '/usr/bin/php',
                $failure,
                $adapter,
            );
            if ($index === 0) {
                $this->assertTrue(
                    $result === true && $failure === null
                    && $adapter->callbackHistory[2]->name() === 'deferred-stale-delete',
                    'a complete zero-match scan deletes only the stale di under owner CAS',
                );
            } else {
                $this->assertTrue(
                    $result === false && $failure === 'hook-deferred-replay-pending'
                    && count($adapter->callbackHistory) === 2,
                    'an unknown scan preserves di and never reaches stale delete or final release',
                );
            }
        }
    }

    public function testDeferredReplayLateDqAbaMakesFinalReleaseANoOp()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('BOOTSTRAP');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $localId = str_repeat('A', 40);
        $hash = str_repeat('B', 40);
        $adapter->ledgerKeys = ['dq:1', 'di:' . $localId];
        $adapter->downloadRowsQueue = [[[$hash, $localId]]];
        $adapter->sourceScalarQueue = [['family' => 2, 'values' => [
            'local_id' => $localId, 'state' => '0', 'recovery_marker' => '',
            'recovery_ack' => '', 'custom3' => '',
        ]]];
        $adapter->callbackResults = ['ACQUIRED', 'ACQUIRED', 'ACQUIRED', 'CHANGED'];
        $failure = null;

        $this->assertTrue(
            RetrackersLifecycleCoordinator::init(
                'alice',
                '/plugin/run.sh',
                '/usr/bin/php',
                $failure,
                $adapter,
            ) === false
            && $failure === 'hook-deferred-replay-pending',
            'a dq event between replay scan and final callback makes release a known no-op',
        );
        $this->assertTrue(
            count($adapter->callbackHistory) === 4
            && $adapter->callbackHistory[3]->name() === 'init-finalization',
            'the changed final callback is neither retried nor followed by another release',
        );
    }

    public function testDonePendingCancellationAndWorkerAdoptionRaceShareOneCasBoundary()
    {
        $this->installRtorrentQuoteDouble();
        $localId = str_repeat('A', 40);
        $hash = str_repeat('B', 40);
        $userHash = hash('sha256', 'alice');
        $handoff = 'v1:original:0:' . $localId . ':' . $userHash;
        foreach (['ACQUIRED', 'CHANGED'] as $cancelResult) {
            $fixture = $this->historicalStateFixture('IDLE_CURRENT');
            $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
            $adapter->ledgerKeys = ['wp:' . $localId];
            $adapter->downloadRowsQueue = [[[$hash, $localId]]];
            $adapter->sourceScalarQueue = [['family' => 2, 'values' => [
                'local_id' => $localId, 'recovery_marker' => $handoff, 'recovery_ack' => $handoff,
            ]]];
            $adapter->callbackResults = ['ACQUIRED', $cancelResult];
            $failure = null;
            $result = RetrackersLifecycleCoordinator::done('alice', $failure, $adapter);
            $this->assertTrue(
                $adapter->callbackHistory[1]->name() === 'pending-cancel',
                'done reconciles exact pending ownership through the cancellation callback',
            );
            if ($cancelResult === 'ACQUIRED') {
                $this->assertTrue(
                    $result === true && $failure === null
                    && $adapter->callbackHistory[2]->name() === 'done-finalization',
                    'cancellation-first clears marker, ack and wp before final teardown',
                );
            } else {
                $this->assertTrue(
                    $result === false && $failure === 'hook-teardown-pending'
                    && count($adapter->callbackHistory) === 2,
                    'adoption-first makes cancellation a no-op and keeps the d owner sticky',
                );
            }
        }
    }

    public function testDoneCancelsAPendingLeaseOwnedByAnotherWellFormedUser()
    {
        $this->installRtorrentQuoteDouble();
        $localId = str_repeat('A', 40);
        $hash = str_repeat('B', 40);
        $otherUserHash = hash('sha256', 'bob');
        $handoff = 'v1:original:0:' . $localId . ':' . $otherUserHash;
        $fixture = $this->historicalStateFixture('IDLE_CURRENT');
        $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
        $adapter->ledgerKeys = ['wp:' . $localId];
        $adapter->downloadRowsQueue = [[[$hash, $localId]]];
        $adapter->sourceScalarQueue = [['family' => 2, 'values' => [
            'local_id' => $localId, 'recovery_marker' => $handoff,
            'recovery_ack' => $handoff,
        ]]];
        $adapter->callbackResults = ['ACQUIRED', 'ACQUIRED', 'ACQUIRED'];
        $failure = null;
        $result = RetrackersLifecycleCoordinator::done('alice', $failure, $adapter);
        $this->assertTrue(
            $result === true && $failure === null
            && isset($adapter->callbackHistory[1])
            && $adapter->callbackHistory[1]->name() === 'pending-cancel'
            && strpos($adapter->callbackHistory[1]->params()[1], $handoff) !== false,
            'done cancels the other user pending lease only against its exact handoff',
        );
    }

    public function testDonePreservesAnUnrecognizedPendingObject()
    {
        $this->installRtorrentQuoteDouble();
        $localId = str_repeat('A', 40);
        $hash = str_repeat('B', 40);
        $otherUserHash = hash('sha256', 'bob');
        $valid = 'v1:original:0:' . $localId . ':' . $otherUserHash;
        foreach ([
            ['local_id' => $localId, 'recovery_marker' => $valid,
                'recovery_ack' => 'wrong'],
            ['local_id' => $localId, 'recovery_marker' => 'unknown',
                'recovery_ack' => 'unknown'],
            ['local_id' => str_repeat('C', 40), 'recovery_marker' => $valid,
                'recovery_ack' => $valid],
        ] as $values) {
            $fixture = $this->historicalStateFixture('IDLE_CURRENT');
            $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
            $adapter->ledgerKeys = ['wp:' . $localId];
            $adapter->downloadRowsQueue = [[[$hash, $localId]]];
            $adapter->sourceScalarQueue = [['family' => 2, 'values' => $values]];
            $adapter->callbackResults = ['ACQUIRED'];
            $failure = null;
            $result = RetrackersLifecycleCoordinator::done('alice', $failure, $adapter);
            $this->assertTrue(
                $result === false && $failure === 'hook-teardown-unconfirmed'
                && count($adapter->callbackHistory) === 1
                && in_array('wp:' . $localId, $adapter->ledgerKeys, true),
                'an unknown pending object cannot be declared stale from a live local id',
            );
        }
    }

    public function testPendingCancellationKeepsEveryUnexpectedScalarSticky()
    {
        $this->installRtorrentQuoteDouble();
        $localId = str_repeat('A', 40);
        $hash = str_repeat('B', 40);
        $userHash = hash('sha256', 'alice');
        $handoff = 'v1:original:0:' . $localId . ':' . $userHash;
        foreach (['', 'BUSY', '0', 'acquired'] as $sentinel) {
            $fixture = $this->historicalStateFixture('IDLE_CURRENT');
            $adapter = $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
            $adapter->ledgerKeys = ['wp:' . $localId];
            $adapter->downloadRowsQueue = [[[$hash, $localId]]];
            $adapter->sourceScalarQueue = [['family' => 2, 'values' => [
                'local_id' => $localId, 'recovery_marker' => $handoff,
                'recovery_ack' => $handoff,
            ]]];
            $adapter->callbackResults = ['ACQUIRED', $sentinel];
            $failure = null;
            $result = RetrackersLifecycleCoordinator::done('alice', $failure, $adapter);
            $this->assertTrue(
                $result === false && $failure === 'hook-teardown-unconfirmed'
                && $adapter->readbackCalls === 1 && count($adapter->callbackHistory) === 2
                && in_array('wp:' . $localId, $adapter->ledgerKeys, true),
                'an unexpected scalar ' . var_export($sentinel, true)
                . ' is not read back as CHANGED and keeps the safety owner sticky',
            );
        }
    }

    public function testLifecycleCallbackFaultIsOneRawOptionsRequest()
    {
        $this->installRtorrentQuoteDouble();
        if (!$this->requireCodecApi() || !$this->installRawTransportDouble()) {
            return;
        }
        global $scgi_host, $scgi_port;
        $scgi_host = '/tmp/retrackers-test.sock';
        $scgi_port = 0;
        rSCGITransport::$calls = [];
        rSCGITransport::$raw = $this->capturedRaw('rt1621-direct-fault');
        $adapter = new RetrackersLifecycleRpcAdapter();
        $adapter->setFamily(2);
        $callback = RetrackersLifecycleCallbacks::bootstrapAcquire(
            str_repeat('1', 32),
            str_repeat('2', 32),
            hash('sha256', 'alice'),
            hash('sha256', 'functional'),
            'tadd_trackers1alice',
            'tadd_trackers2alice',
            'defer-action',
        );
        $failure = null;

        $this->assertTrue($adapter->executeLifecycleCallback($callback, $failure) === false
            && $failure === 'rpc-fault', 'a lifecycle callback fault is classified without splitting writes');
        $this->assertTrue(
            count(rSCGITransport::$calls) === 1
            && rSCGITransport::$calls[0]['argument_count'] === 6,
            'the atomic callback remains one exact RAW options transport call',
        );
    }

    /**
     * Task 6: Worker adoption and 17 own keys preflight.
     */
    public function testTask6RecoveryCoordinatorDeclaredAndAdoptsWorker()
    {
        $this->assertTrue(
            class_exists('RetrackersRecoveryCoordinator', false),
            'update.php declares RetrackersRecoveryCoordinator',
        );
        $this->assertTrue(
            function_exists('retrackersRunRecoveryWorker'),
            'update.php declares retrackersRunRecoveryWorker',
        );
    }

    public function testTask6WorkerAdoptionThreeWayLogic()
    {
        $this->installRtorrentQuoteDouble();
        $tx = str_repeat('1', 32);
        $localId = str_repeat('2', 40);
        $hash = str_repeat('A', 40);
        $handoff = 'v1:original:0:' . $localId . ':' . hash('sha256', 'alice');

        $adapter1 = $this->recoveryTestAdapter(['wa:' . $tx]);
        $this->assertTrue(
            RetrackersRecoveryCoordinator::adoptWorker(
                $tx,
                $hash,
                $handoff,
                $localId,
                $adapter1,
            ) === true,
            'adopt succeeds immediately when already adopted',
        );
        $this->assertTrue(count($adapter1->mutations) === 0, 'no mutations when already adopted');

        $adapter2 = $this->recoveryTestAdapter(['wp:' . $localId]);
        $this->assertTrue(
            RetrackersRecoveryCoordinator::adoptWorker(
                $tx,
                $hash,
                $handoff,
                $localId,
                $adapter2,
            ) === true,
            'adopt succeeds for pending worker',
        );
        $this->assertTrue(in_array('wa:' . $tx, $adapter2->ledgerKeys, true), 'adopt sets wa:tx');
        $this->assertTrue(!in_array('wp:' . $localId, $adapter2->ledgerKeys, true), 'adopt deletes wp:localId');

        $adapter3 = $this->recoveryTestAdapter(['wp:' . $localId, 'ma:1']);
        $fail3 = null;
        $this->assertTrue(
            RetrackersRecoveryCoordinator::adoptWorker(
                $tx,
                $hash,
                $handoff,
                $localId,
                $adapter3,
                $fail3,
            ) === false
            && $fail3 === 'worker-adopt-denied',
            'adopt denied when multi-profile containment is active',
        );

        $adapter4 = $this->recoveryTestAdapter([]);
        $fail4 = null;
        $this->assertTrue(
            RetrackersRecoveryCoordinator::adoptWorker(
                $tx,
                $hash,
                $handoff,
                $localId,
                $adapter4,
                $fail4,
            ) === false
            && $fail4 === 'worker-adopt-changed',
            'adopt denied when wp key is absent',
        );
    }

    public function testWorkerTransactionCollisionReadNeverTreatsUnknownAsEmpty()
    {
        $adapter = $this->recoveryTestAdapter();
        $adapter->ledgerReadUnknown = true;
        $failure = null;

        $this->assertTrue(
            RetrackersRecoveryCoordinator::generateCleanTx(
                $adapter,
                $failure,
            ) === false && $failure === 'receipt-ledger-attestation-unconfirmed',
            'an unknown collision preflight never becomes an empty ledger, nor a corruption verdict',
        );
        $this->assertTrue(
            $adapter->adoptCallbacks === [] && $adapter->mutations === [],
            'unknown ledger state creates neither a transaction lease nor another mutation',
        );
    }

    public function testTask6CommitOldGenerationOuterCasMismatchReleasesHandoffAndSkipsCommit()
    {
        $this->installRtorrentQuoteDouble();
        $tx = str_repeat('1', 32);
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('1');
        $localId = $snapshot['scalar']['local_id'];
        $handoff = $snapshot['scalar']['recovery_marker'];
        $drifted = $snapshot;
        $drifted['scalar']['custom1'] = 'authoritative-concurrent-drift';
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->oldCommitResult = 'RETRACKERS_SKIPPED';
        $adapter->oldCommitLedgerKeys = ['wa:' . $tx];
        $observer = $this->task4Observer([
            ['ok' => true, 'presence' => 'present', 'snapshot' => $drifted],
        ]);

        $failure = null;
        $ok = RetrackersRecoveryCoordinator::commitOldGeneration(
            $tx,
            $hash,
            $handoff,
            '1',
            $localId,
            $snapshot,
            $adapter,
            $failure,
            $observer,
        );

        $this->assertTrue(
            $ok === false && $failure === 'commit-skipped',
            'exact outer-CAS skip preserves authoritative non-ownership drift',
        );
        $this->assertTrue(!in_array('eb:' . $tx, $adapter->ledgerKeys, true), 'eb is never set on skipped commit');
        $this->assertTrue(
            $adapter->phaseArmCalls === [['ea', $tx]]
            && count($adapter->oldCommitCalls) === 1,
            'outer CAS is evaluated only inside the one armed daemon callback',
        );
        $this->assertTrue(
            in_array('wa:' . $tx, $adapter->ledgerKeys, true)
            && $adapter->mutations === [],
            'commit reconciliation neither releases ownership nor adds a split mutation',
        );
    }

    public function testTask6CommitOldGenerationSuccessQuiescesAndErasesWithEdExReceipts()
    {
        $this->installRtorrentQuoteDouble();
        $tx = str_repeat('1', 32);
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('1');
        $localId = $snapshot['scalar']['local_id'];
        $handoff = $snapshot['scalar']['recovery_marker'];
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->oldCommitLedgerKeys = ['wa:' . $tx, 'eb:' . $tx,
            'ed:' . $tx, 'ex:' . $tx];
        $observer = $this->task4Observer([
            ['ok' => true, 'presence' => 'absent'],
        ]);

        $failure = null;
        $ok = RetrackersRecoveryCoordinator::commitOldGeneration(
            $tx,
            $hash,
            $handoff,
            '1',
            $localId,
            $snapshot,
            $adapter,
            $failure,
            $observer,
        );

        $this->assertTrue(
            $ok === true && $failure === null,
            'ed plus ex and fresh absence prove the matching active generation was erased',
        );
        $this->assertTrue(in_array('eb:' . $tx, $adapter->ledgerKeys, true), 'eb is recorded');
        $this->assertTrue(in_array('ed:' . $tx, $adapter->ledgerKeys, true), 'ed is recorded on successful erase');
        $this->assertTrue(in_array('ex:' . $tx, $adapter->ledgerKeys, true), 'ex is recorded as terminal tail');
        $this->assertTrue(
            count($adapter->oldCommitCalls) === 1
            && $adapter->oldCommitReceiptReads === 1 && $adapter->mutations === [],
            'stop, close, erase and receipts are never split into PHP mutation requests',
        );
    }

    public function testTask7CandidateLoadAndConfirmationWithTerminalCleanup()
    {
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)) {
            $this->assertTrue(false, 'candidate load confirmation requires a complete immutable obligation');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->loadPhaseReceiptSequence = [
            ['begin' => '1', 'fence' => '1']];
        $failure = null;
        $loaded = RetrackersRecoveryCoordinator::dispatchCandidateObligation(
            $tx,
            $fixture['obligation'],
            $fixture['stage'],
            $adapter,
            $failure,
        );
        $class = RetrackersRecoveryCoordinator::classifyCandidateObservation(
            $tx,
            $hash,
            $fixture['obligation']->candidate(),
            $this->task5ReadyObservation($fixture['obligation']->candidate(), 'candidate', $tx),
        );
        $fixture['stage']->closeOriginalAfterNoRollback();
        $adapter->scalarSequence[] = [
            'local_id' => $hash, 'recovery_marker' => '', 'recovery_ack' => ''];
        $released = RetrackersRecoveryCoordinator::releaseSurvivingHandoff(
            $tx,
            $hash,
            'v1:candidate-ready:' . $tx,
            $hash,
            $adapter,
            $failure,
        );
        $cleaned = RetrackersRecoveryCoordinator::terminalCleanup($tx, $adapter, $failure);
        $this->assertTrue(
            $loaded === true && $class === 'candidate-confirmed'
            && $released === 'released' && $cleaned === 'clean' && $failure === null,
            'candidate load is confirmed before one typed release and terminal cleanup',
        );
        $this->assertTrue(
            !in_array('wa:' . $tx, $adapter->ledgerKeys, true),
            'wa is deleted during terminal cleanup',
        );
        $this->assertTrue(
            !in_array('v1:candidate-ready:' . $tx, $adapter->ledgerKeys, true),
            'marker capability is deleted during terminal cleanup',
        );
        $loadBody = implode("\n", $adapter->loadCallbacks[0]->params());
        $this->assertTrue(
            strpos($loadBody, '$load.start=') !== false,
            'load.start is the sole active-state load inside the sealed wrapper',
        );
        $this->assertTrue(
            strpos($loadBody, '$schedule=') !== false,
            'the canonical scheduler is installed inside the same sealed wrapper',
        );
        $this->assertTrue(
            count($adapter->terminalCleanupCallbacks) === 1
            && strpos(
                implode("\n", $adapter->terminalCleanupCallbacks[0]->params()),
                '$schedule.remove=rr-lf-' . $tx,
            ) !== false,
            'scheduler fence is cleaned up inside the typed terminal callback',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask7CandidatePartialFailureTriggersCleanupAndRollback()
    {
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)) {
            $this->assertTrue(false, 'partial cleanup and rollback require the complete immutable obligation');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->loadPhaseReceiptSequence = [
            ['begin' => '1', 'fence' => '1'],
            ['begin' => '1', 'fence' => '1']];
        $adapter->cleanupReceiptSequence = [
            ['begin' => '1', 'done' => '1', 'exit' => '1']];
        $failure = null;
        $loaded = RetrackersRecoveryCoordinator::dispatchCandidateObligation(
            $tx,
            $fixture['obligation'],
            $fixture['stage'],
            $adapter,
            $failure,
        );
        $partial = $fixture['obligation']->candidate()->validPrefixes()[0];
        $class = RetrackersRecoveryCoordinator::classifyCandidateObservation(
            $tx,
            $hash,
            $fixture['obligation']->candidate(),
            $this->task5PresentObservation($partial),
        );
        $absent = new class {
            public function observe($hash)
            {
                return(['ok' => true, 'presence' => 'absent']);
            }
        };
        $cleanup = RetrackersRecoveryCoordinator::cleanupOwnedCandidate(
            $tx,
            $hash,
            $fixture['obligation']->candidate(),
            $partial,
            $adapter,
            $absent,
            $failure,
        );
        $rollbackObservation = $this->task5ReadyObservation(
            $fixture['obligation']->rollback(),
            'rollback',
            $tx,
        );
        $rollbackObserver = new class ($rollbackObservation) {
            private $observation;
            public function __construct($observation)
            {
                $this->observation = $observation;
            }
            public function observe($hash)
            {
                return($this->observation);
            }
        };
        $rollback = RetrackersRecoveryCoordinator::rollbackOwnedGeneration(
            $tx,
            $hash,
            $fixture['obligation'],
            $fixture['stage'],
            $adapter,
            $rollbackObserver,
            $failure,
        );
        $adapter->scalarSequence[] = [
            'local_id' => $hash, 'recovery_marker' => '', 'recovery_ack' => ''];
        $released = RetrackersRecoveryCoordinator::releaseSurvivingHandoff(
            $tx,
            $hash,
            'v1:rollback-ready:' . $tx,
            $hash,
            $adapter,
            $failure,
        );
        $cleaned = RetrackersRecoveryCoordinator::terminalCleanup($tx, $adapter, $failure);
        $this->assertTrue(
            $loaded === true && $class === 'candidate-partial'
            && $cleanup === 'candidate-cleanup-confirmed'
            && $rollback === 'rollback-confirmed' && $released === 'released'
            && $cleaned === 'clean' && $failure === null,
            'candidate partial failure triggers cleanup and successfully rolls back',
        );
        $cleanupParams = count($adapter->cleanupCallbacks) === 1
            ? $this->task5DecodeCleanupWire($adapter->cleanupCallbacks[0]->wire()) : false;
        $this->assertTrue(
            is_array($cleanupParams)
            && strpos(implode("\n", $cleanupParams), '$d.erase=') !== false,
            'partial object erase is contained in the exact tuple CAS callback',
        );
        $this->assertTrue(
            !in_array('wa:' . $tx, $adapter->ledgerKeys, true),
            'wa is removed on terminal cleanup',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask3ImmutableStageCreatesDistinctUnlinkedCapabilitiesWithBoundedShortWrites()
    {
        $candidate = str_repeat('candidate-', 8193);
        $original = 'original-metainfo';
        $previousMask = umask(0027);
        $result = $this->anonymousStage($candidate, $original, ['write' => 'short']);
        $observedMask = umask($previousMask);
        $this->assertTrue(
            $observedMask === 0027,
            'the immutable stage restores the caller umask after success',
        );
        if ($result === false) {
            return;
        }
        $stage = $result['stage'];
        $this->assertTrue(
            $stage instanceof RetrackersAnonymousStage && $result['failure'] === null,
            'the complete positive-short-write loop creates one immutable stage',
        );
        if (!$stage instanceof RetrackersAnonymousStage) {
            return;
        }
        $candidateProof = $stage->candidate();
        $originalProof = $stage->original();
        $this->assertTrue(
            preg_match('#^/proc/[1-9][0-9]*/fd/[0-9]+$#D', $candidateProof['capability']) === 1
            && preg_match('#^/proc/[1-9][0-9]*/fd/[0-9]+$#D', $originalProof['capability']) === 1,
            'only decimal procfd capabilities are published',
        );
        $this->assertTrue(
            $candidateProof['dev'] !== $originalProof['dev']
            || $candidateProof['ino'] !== $originalProof['ino'],
            'candidate and original retain distinct open-file identities',
        );
        $this->assertTrue(
            retrackersTestReadCapability($candidateProof['capability']) === $candidate
            && retrackersTestReadCapability($originalProof['capability']) === $original,
            'both unlinked capabilities remain byte-readable',
        );
        foreach ([$candidateProof, $originalProof] as $proof) {
            $stat = retrackersTestStatCapability($proof['capability']);
            $this->assertTrue(
                is_array($stat) && ($stat['mode'] & 0170000) === 0100000
                && ($stat['mode'] & 0777) === 0600 && $stat['nlink'] === 0
                && (string) $stat['size'] === $proof['size']
                && hash('sha256', retrackersTestReadCapability($proof['capability'])) === $proof['sha256'],
                'an anonymous capability retains exact regular-file mode, link, size and hash',
            );
        }
        $this->assertTrue(
            max($stage->writeRequests) <= 65536 && count($stage->writeRequests) > 3,
            'every write request is bounded and positive short writes are retried to completion',
        );
        $this->assertEquals(
            [],
            array_values(array_diff(scandir($result['root']), ['.', '..'])),
            'the proven empty private directory is removed before capability publication',
        );
        $stage->abortBeforeArm();
    }

    public function testTask3ImmutableStageRejectsFalseZeroOvercountAndFlushFailures()
    {
        $cases = [
            [['write' => 'false'], 'stage-write-failed'],
            [['write' => 'zero'], 'stage-write-failed'],
            [['write' => 'over-count'], 'stage-write-failed'],
            [['flush-failure' => true], 'stage-flush-failed'],
        ];
        foreach ($cases as $index => $case) {
            $result = $this->anonymousStage('candidate', 'original', $case[0]);
            if ($result === false) {
                continue;
            }
            $this->assertTrue(
                $result['stage'] === false && $result['failure'] === $case[1],
                'write or flush failure is refused at case ' . $index,
            );
            $this->assertEquals(
                [],
                array_values(array_diff(scandir($result['root']), ['.', '..'])),
                'owned named artifacts are safely removed at case ' . $index,
            );
        }
    }

    public function testTask3ImmutableStageRejectsFileIdentityModeOwnerAndLinkDrift()
    {
        foreach (['inode', 'mode', 'owner', 'link'] as $kind) {
            $result = $this->anonymousStage('candidate', 'original', ['file-drift' => $kind]);
            if ($result === false) {
                continue;
            }
            $this->assertTrue(
                $result['stage'] === false && $result['failure'] === 'stage-identity-failed',
                'a named/handle ' . $kind . ' mismatch refuses staging',
            );
            $this->assertTrue(
                count(array_diff(scandir($result['root']), ['.', '..'])) === 1,
                'unproven named identity is not removed at case ' . $kind,
            );
        }
        $result = $this->anonymousStage('candidate', 'original', ['post-unlink-link' => true]);
        if ($result !== false) {
            $this->assertTrue(
                $result['stage'] === false && $result['failure'] === 'stage-identity-failed',
                'an unlinked handle that still reports one link is refused',
            );
        }
    }

    public function testTask3ImmutableStagePreservesADirectoryWhoseIdentityDrifts()
    {
        $result = $this->anonymousStage('candidate', 'original', ['directory-drift' => true]);
        if ($result === false) {
            return;
        }
        $this->assertTrue(
            $result['stage'] === false && $result['failure'] === 'stage-directory-changed',
            'directory identity drift fails closed after both names are unlinked',
        );
        $this->assertTrue(
            count(array_diff(scandir($result['root']), ['.', '..'])) === 1,
            'a directory with unproven identity is never removed',
        );
    }

    public function testTask3ImmutableStageRequiresOneExactProcfdIdentityPerHandle()
    {
        foreach (['missing', 'duplicate'] as $kind) {
            $result = $this->anonymousStage('candidate', 'original', ['proc' => $kind]);
            if ($result === false) {
                continue;
            }
            $this->assertTrue(
                $result['stage'] === false && $result['failure'] === 'stage-procfd-failed',
                $kind . ' procfd identity is refused',
            );
            $this->assertEquals(
                [],
                array_values(array_diff(scandir($result['root']), ['.', '..'])),
                'procfd lookup happens only after the private directory is removed',
            );
        }
    }

    public function testTask3DaemonPreflightSendsExactlyTwoNoShellNonceHashProbes()
    {
        $result = $this->anonymousStage('candidate-preflight', 'original-preflight');
        if ($result === false) {
            return;
        }
        $stage = $result['stage'];
        if (!method_exists('RetrackersWorkerRpcAdapter', 'preflightStage')) {
            $this->assertTrue(false, 'the worker adapter exposes one narrow anonymous-stage preflight');
            $stage->abortBeforeArm();
            return;
        }
        $this->installRawTransportDouble();
        global $scgi_host, $scgi_port;
        $scgi_host = '/tmp/retrackers-test.sock';
        $scgi_port = 0;
        $nonces = [str_repeat('1', 32), str_repeat('2', 32)];
        rSCGITransport::$calls = [];
        rSCGITransport::$returnNull = false;
        rSCGITransport::$raw = $this->tinyStringBatchResponse($nonces);
        $adapter = $this->fixedPreflightAdapter($nonces);
        $failure = null;
        $ok = $adapter->preflightStage($stage, '/configured/php', $failure);
        $payload = rSCGITransport::$calls[0]['arguments'][2];
        $this->assertTrue(
            $ok === true && $failure === null && count(rSCGITransport::$calls) === 1,
            'two procfd checks share one trusted RAW request',
        );
        $this->assertTrue(
            substr_count($payload, '<name>methodName</name><value><string>execute.capture</string>') === 2
            && strpos($payload, '<string>sh</string>') === false && strpos($payload, $result['root']) === false,
            'the request uses two direct execute.capture argv probes and exposes no temporary pathname',
        );
        $this->assertTrue(
            substr_count($payload, '<name>params</name><value><array><data>'
            . "\r\n<value><string></string></value>\r\n<value><string>/configured/php</string></value>") === 2,
            'both global execute.capture calls carry the empty XMLRPC target before the executable argv',
        );
        $this->assertTrue(
            strpos($payload, 'proc_open(array("/bin/cat",$a[1])') !== false
            && strpos($payload, 'fread($pipes[1],65536)') !== false
            && strpos($payload, 'shell_exec') === false && strpos($payload, 'proc_open("') === false,
            'the frozen probe uses fixed array-form /bin/cat and bounded incremental PHP hashing',
        );
        $this->assertTextOrder(
            $payload,
            ['$s=@stat($a[1])', '$s["nlink"]!==0',
                'proc_open(array("/bin/cat",$a[1])', '$b=@fread($pipes[1],65536)',
                '$x=@proc_close($p)', '!hash_equals($a[5],hash_final($c))', 'echo $a[6]'],
            'the frozen helper validates identity before an argv-only open, then counts and hashes to clean exit',
        );
        $this->assertTrue(
            strpos($payload, '!function_exists("proc_open")') !== false
            && strpos($payload, '!is_resource($p)') !== false && strpos($payload, '$b===false') !== false
            && strpos($payload, '$l&gt;$r') !== false && strpos($payload, '$err===false') !== false
            && strpos($payload, '$err!==""') !== false && strpos($payload, '$x!==0') !== false
            && strpos($payload, '$r!==0') !== false,
            'every missing open, read, byte-count, stderr or exit result is a no-nonce helper failure',
        );
        $probeNonce = str_repeat('a', 32);
        $probeSuccess = $this->runFrozenPreflightProbe(
            $stage->candidate(),
            $stage->candidate()['sha256'],
            $probeNonce,
        );
        $this->assertTrue(
            is_array($probeSuccess) && $probeSuccess['status'] === 0
            && $probeSuccess['output'] === $probeNonce && $probeSuccess['error'] === '',
            'the configured PHP probe reads the live unlinked capability and emits only its nonce',
        );
        $probeMismatch = $this->runFrozenPreflightProbe($stage->candidate(), str_repeat('0', 64), $probeNonce);
        $this->assertTrue(
            is_array($probeMismatch) && $probeMismatch['status'] !== 0
            && $probeMismatch['output'] === '' && $probeMismatch['error'] === '',
            'a daemon-side capability hash mismatch exits without emitting a nonce',
        );
        $wrongIno = $stage->candidate();
        $wrongIno['ino'] = (string) ((int) $wrongIno['ino'] + 1);
        $probeWrongIno = $this->runFrozenPreflightProbe($wrongIno, $wrongIno['sha256'], $probeNonce);
        $this->assertTrue(
            is_array($probeWrongIno) && $probeWrongIno['status'] === 23
            && $probeWrongIno['output'] === '' && $probeWrongIno['error'] === '',
            'an unlinked capability inode mismatch exits at stat validation',
        );
        // A still-linked (nlink=1) open file must be refused by the probe's
        // stat verification on both NTS and ZTS.
        $linkedPath = $result['root'] . '/linked-preflight';
        $linkedHandle = fopen($linkedPath, 'x+b');
        $this->assertTrue(is_resource($linkedHandle), 'linked fixture file opens');
        if (is_resource($linkedHandle)) {
            fwrite($linkedHandle, 'linked-bytes');
            fflush($linkedHandle);
            chmod($linkedPath, 0600);
            $linkedStat = fstat($linkedHandle);
            $linkedCap = null;
            foreach (scandir('/proc/self/fd') as $fdEntry) {
                if (!ctype_digit($fdEntry)) {
                    continue;
                }
                $fdPath = '/proc/' . getmypid() . '/fd/' . $fdEntry;
                $fdStat = retrackersTestStatCapability($fdPath);
                if (is_array($fdStat) && $fdStat['dev'] === $linkedStat['dev']
                    && $fdStat['ino'] === $linkedStat['ino']) {
                    $linkedCap = $fdPath;
                    break;
                }
            }
            $this->assertTrue(is_string($linkedCap), 'linked fixture descriptor is visible in /proc');
            if (is_string($linkedCap)) {
                $linkedProof = [
                    'capability' => $linkedCap,
                    'dev' => (string) $linkedStat['dev'],
                    'ino' => (string) $linkedStat['ino'],
                    'size' => (string) $linkedStat['size'],
                ];
                $linkedHash = hash('sha256', 'linked-bytes');
                $probeLinked = $this->runFrozenPreflightProbe($linkedProof, $linkedHash, $probeNonce);
                $this->assertTrue(
                    is_array($probeLinked) && $probeLinked['status'] === 23
                    && $probeLinked['output'] === '' && $probeLinked['error'] === '',
                    'a linked descriptor with nlink=1 is refused at stat validation',
                );
                // Unlinked with mode 0644 exercises the ZTS stat -L fallback's
                // mode rejection as well as NTS stat().
                chmod($linkedPath, 0644);
                unlink($linkedPath);
                $probeMode = $this->runFrozenPreflightProbe($linkedProof, $linkedHash, $probeNonce);
                $this->assertTrue(
                    is_array($probeMode) && $probeMode['status'] === 23
                    && $probeMode['output'] === '' && $probeMode['error'] === '',
                    'an unlinked descriptor with mode 0644 is refused at stat validation',
                );
            }
            fclose($linkedHandle);
            @unlink($linkedPath);
        }
        foreach ([$stage->candidate(), $stage->original()] as $proof) {
            $this->assertTrue(
                strpos($payload, '<string>' . $proof['capability'] . '</string>') !== false
                && strpos($payload, '<string>' . $proof['dev'] . '</string>') !== false
                && strpos($payload, '<string>' . $proof['ino'] . '</string>') !== false
                && strpos($payload, '<string>' . $proof['size'] . '</string>') !== false
                && strpos($payload, '<string>' . $proof['sha256'] . '</string>') !== false,
                'each daemon probe receives only its capability and exact proof values',
            );
        }
        $stage->abortBeforeArm();
    }

    public function testTask3DaemonPreflightCollapsesEveryUntrustedOutcomeBeforeArm()
    {
        $result = $this->anonymousStage('candidate-preflight', 'original-preflight');
        if ($result === false) {
            return;
        }
        $stage = $result['stage'];
        if (!method_exists('RetrackersWorkerRpcAdapter', 'preflightStage')) {
            $this->assertTrue(false, 'the worker adapter exposes the pre-arm preflight refusal');
            $stage->abortBeforeArm();
            return;
        }
        $this->installRawTransportDouble();
        global $scgi_host, $scgi_port;
        $scgi_host = '/tmp/retrackers-test.sock';
        $scgi_port = 0;
        $nonces = [str_repeat('3', 32), str_repeat('4', 32)];
        $cases = [
            [true, null, 'transport fault'],
            [false, $this->capturedRaw('rt1621-direct-fault'), 'top-level XMLRPC fault'],
            [false, $this->tinyHistoricalResponseWithFault(['<string>' . $nonces[0] . '</string>',
                '<string>' . $nonces[1] . '</string>'], 0), 'member fault'],
            [false, $this->tinyHistoricalResponse(['<i8>0</i8>', '<i8>0</i8>']), 'integer output'],
            [false, $this->tinyStringBatchResponse([$nonces[0]]), 'missing result'],
            [false, $this->tinyStringBatchResponse([$nonces[0], $nonces[1], 'extra']), 'duplicate result'],
            [false, $this->tinyStringBatchResponse(['wrong', $nonces[1]]), 'wrong nonce'],
            [false, $this->tinyStringBatchResponse(['', $nonces[1]]), 'helper open/read/exit failure'],
        ];
        foreach ($cases as $case) {
            rSCGITransport::$calls = [];
            rSCGITransport::$returnNull = $case[0];
            rSCGITransport::$raw = $case[1];
            $adapter = $this->fixedPreflightAdapter($nonces);
            $failure = null;
            $this->assertTrue(
                $adapter->preflightStage($stage, '/configured/php', $failure) === false
                && $failure === 'procfd-preflight-failed' && count(rSCGITransport::$calls) === 1,
                $case[2] . ' fails closed as procfd-preflight-failed after one send',
            );
        }
        rSCGITransport::$returnNull = false;
        $stage->abortBeforeArm();
    }

    public function testTask3RecoveryPreflightFailureOccursBeforeEraseArmOrOldMutation()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('FileUtil', false)) {
            require_once(__DIR__ . '/../../../php/util.php');
        }
        if (!class_exists('RetrackersAnonymousStage', false)
            || !method_exists('RetrackersWorkerRpcAdapter', 'preflightStage')) {
            $this->assertTrue(false, 'the recovery worker exposes immutable staging plus preflight');
            return;
        }
        $hash = str_repeat('A', 40);
        $localId = str_repeat('B', 40);
        $handoff = 'v1:original:0:' . $localId . ':' . hash('sha256', 'alice');
        $snapshot = [
            'source' => ['path' => '/not-reread'],
            'scalar' => ['state' => '0', 'is_private' => '0', 'name' => 'pkg5-source'],
        ];
        $snapshotService = new class ($snapshot) {
            private $snapshot;
            public function __construct($snapshot)
            {
                $this->snapshot = $snapshot;
            }
            public function capture($hash, $handoff)
            {
                return(['ok' => true, 'snapshot' => $this->snapshot]);
            }
        };
        $authority = new class {
            public function prepare($path, $hash, $additions, $deletions, $addToBegin)
            {
                return(['ok' => true, 'changed' => true,
                    'candidate' => 'candidate-before-arm', 'original' => 'original-before-arm']);
            }
        };
        $adapter = $this->recoveryTestAdapter(['wp:' . $localId]);
        $adapter->preflightResult = false;
        $adapter->preflightFailure = 'procfd-preflight-failed';
        $failure = null;
        $ok = RetrackersRecoveryCoordinator::run(
            $hash,
            'alice',
            $handoff,
            '0',
            $localId,
            $adapter,
            $authority,
            $snapshotService,
            null,
            '/configured/php',
        );
        $methods = array_column($adapter->mutations, 'method');
        $armed = false;
        foreach ($adapter->mutations as $mutation) {
            if ($mutation['method'] === 'method.set_key' && isset($mutation['params'][1])
                && substr($mutation['params'][1], 0, 3) === 'ea:' && isset($mutation['params'][2])) {
                $armed = true;
            }
        }
        $this->assertTrue($ok === false, 'failed procfd preflight stops the recovery worker');
        $this->assertTrue(
            count($adapter->preflightCalls) === 1,
            'failed procfd preflight executes exactly once',
        );
        $this->assertTrue(!$armed, 'failed procfd preflight occurs before ea can be armed');
        $this->assertTrue(
            count(array_intersect(
                $methods,
                ['d.stop', 'd.close', 'd.erase', 'load.normal', 'load.start'],
            )) === 0,
            'preflight refusal performs no old-object or load mutation',
        );
    }

    public function testTask3CapabilitiesRemainReadableThroughCandidateAndRollbackFences()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)) {
            $this->assertTrue(false, 'both exact load obligations preserve their matching procfd until fence');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $stage = $fixture['stage'];
        $candidateProof = $stage->candidate();
        $originalProof = $stage->original();
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->loadPhaseReceiptSequence = [
            ['begin' => '1', 'fence' => '1'],
            ['begin' => '1', 'fence' => '1']];
        $candidateBefore = retrackersTestReadCapability($candidateProof['capability']);
        $originalBefore = retrackersTestReadCapability($originalProof['capability']);
        $failure = null;
        $candidate = RetrackersRecoveryCoordinator::dispatchCandidateObligation(
            $tx,
            $fixture['obligation'],
            $stage,
            $adapter,
            $failure,
        );
        $candidateClosed = retrackersTestCapabilityIdentityClosed($candidateProof);
        $originalBetween = retrackersTestReadCapability($originalProof['capability']);
        $rollback = RetrackersRecoveryCoordinator::rollbackOwnedGeneration(
            $tx,
            $hash,
            $fixture['obligation'],
            $stage,
            $adapter,
            new class ($this->task5ReadyObservation(
                $fixture['obligation']->rollback(),
                'rollback',
                $tx,
            )) {
                private $observation;
                public function __construct($observation)
                {
                    $this->observation = $observation;
                }
                public function observe($hash)
                {
                    return($this->observation);
                }
            },
            $failure,
        );
        $this->assertTrue(
            $candidate === true && $rollback === 'rollback-confirmed'
            && $failure === null && $candidateBefore === 'candidate-task5'
            && $originalBefore === 'original-task5' && $candidateClosed
            && $originalBetween === 'original-task5',
            'candidate closes only at lf while original bytes stay readable until rf',
        );
        $this->assertTrue(
            retrackersTestCapabilityIdentityClosed($candidateProof)
            && retrackersTestCapabilityIdentityClosed($originalProof),
            'each capability closes only after its observed terminal fence',
        );
        $loadPaths = [
            $fixture['obligation']->candidate()->capability(),
            $fixture['obligation']->rollback()->capability(),
        ];
        $this->assertEquals(
            [$candidateProof['capability'], $originalProof['capability']],
            $loadPaths,
            'candidate and rollback loads receive only their anonymous procfd capabilities',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask3LoadRpcReplyCannotCloseAHandleBeforeTheObservedFence()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)) {
            $this->assertTrue(false, 'lost load reply reconciliation requires a sealed candidate wrapper');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $stage = $fixture['stage'];
        $candidateProof = $stage->candidate();
        $tx = str_repeat('2', 32);
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->loadCallbackResults = [false];
        $adapter->loadPhaseReceiptSequence = [
            ['begin' => '1', 'fence' => '1']];
        $before = retrackersTestReadCapability($candidateProof['capability']);
        $failure = null;
        $ok = RetrackersRecoveryCoordinator::dispatchCandidateObligation(
            $tx,
            $fixture['obligation'],
            $stage,
            $adapter,
            $failure,
        );
        $this->assertTrue(
            $ok === true && $failure === null && $before === 'candidate-task5'
            && count($adapter->loadCallbacks) === 1 && $adapter->loadPhaseReceiptReads === 1,
            'a transport-failed wrapper reply is reconciled only by exact lf with no second load',
        );
        $this->assertTrue(
            retrackersTestCapabilityIdentityClosed($candidateProof),
            'the candidate closes only after the observed lf, not on the load RPC reply',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask4AtomicCommitBuilderFreezesEveryOuterAndInnerCasDimension()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('RetrackersOldGenerationCommitCallback', false)) {
            $this->assertTrue(
                false,
                'update.php declares the atomic old-generation commit callback',
            );
            return;
        }
        $tx = str_repeat('1', 32);
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('1');
        $handoff = $snapshot['scalar']['recovery_marker'];
        $callback = RetrackersOldGenerationCommitCallback::build(
            $tx,
            $hash,
            $handoff,
            $snapshot,
            16 * 1024 * 1024,
        );
        $this->assertTrue(
            $callback instanceof RetrackersOldGenerationCommitCallback
            && $callback->method() === 'branch' && count($callback->params()) === 4
            && $callback->params()[0] === $hash,
            'the old generation is targeted by one typed direct branch callback',
        );
        if (!($callback instanceof RetrackersOldGenerationCommitCallback)) {
            return;
        }
        $params = $callback->params();
        $grammar = $params[1] . "\n" . $params[2];
        foreach ([
            'd.local_id=' => 'local id',
            'd.tied_to_file=' => 'tied source',
            'd.loaded_file=' => 'loaded source',
            'math.cnt=(d.custom.keys)' => 'generic map cardinality',
            'd.custom_throw=' => 'generic map membership and value',
            'math.cnt=(t.multicall,,cat=1)' => 'tracker row cardinality',
            't.is_extra_tracker=' => 'tracker topology extra flag',
            't.is_enabled=' => 'tracker enabled state',
            'd.state=' => 'state lifecycle',
            'd.is_active=' => 'active lifecycle',
            'd.is_open=' => 'open lifecycle',
            'd.hashing=' => 'hashing lifecycle',
        ] as $needle => $dimension) {
            $this->assertTrue(
                substr_count($grammar, $needle) >= 2,
                'both CAS layers freeze ' . $dimension,
            );
        }
        $this->assertTextOrder($params[2], [
            'eb:' . $tx, 'ea:' . $tx, '$d.stop=', '$d.close=', '$branch=',
            '$d.erase=', 'ed:' . $tx, 'ex:' . $tx,
        ], 'begin, quiesce, inner CAS, erase, done and terminal tail share one command');
        $this->assertTrue(
            $params[3] === 'cat=RETRACKERS_SKIPPED',
            'outer false returns only the exact skipped sentinel',
        );
        $arm = RetrackersRecoveryPhaseArmCallback::build('ea', $tx);
        $armGrammar = implode("\n", $arm->params());
        $this->assertTrue(
            $arm instanceof RetrackersRecoveryPhaseArmCallback
            && $arm->params()[0] === ''
            && substr_count($armGrammar, 'wa:' . $tx) === 1
            && substr_count($armGrammar, 'ea:' . $tx) === 2
            && strpos($armGrammar, 'eb:' . $tx) !== false
            && strpos($armGrammar, 'ed:' . $tx) !== false
            && strpos($armGrammar, 'ex:' . $tx) !== false,
            'ea arms once only under live wa and no prior phase receipt',
        );
        foreach (['ea', 'eb', 'ed', 'ex'] as $prefix) {
            $this->assertTrue(
                strpos(
                    $armGrammar,
                    'not=(method.has_key,rr.receipts.v1,' . $prefix . ':' . $tx . ')',
                ) !== false,
                $prefix . ' absence uses the live rTorrent parenthesized command form',
            );
        }
        $this->assertTrue(
            strpos($armGrammar, 'not=\\"method.has_key') === false,
            'phase absence checks never negate a quoted string literal',
        );
    }

    public function testTask4BoundedCommitBuilderOwnsExactEscapedWireAndCap()
    {
        $this->installRtorrentQuoteDouble();
        if (!$this->installRawTransportDouble()) {
            return;
        }
        rSCGITransport::$calls = [];
        if (!method_exists('RetrackersOldGenerationCommitCallback', 'wire')
            || !method_exists('RetrackersOldGenerationCommitCallback', 'estimatedWireBytes')) {
            $this->assertTrue(
                false,
                'the bounded callback exposes its one checked wire and exact byte estimate',
            );
            return;
        }
        $tx = str_repeat('8', 32);
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('1');
        $handoff = $snapshot['scalar']['recovery_marker'];
        $snapshot['scalar']['custom1'] = 'slash\\quote"amp&less<greater>';
        $snapshot['generic_map'][] = [
            'name' => 'name\\"&<>',
            'value' => 'value\\"&<>',
        ];
        $failure = null;
        $probe = RetrackersOldGenerationCommitCallback::build(
            $tx,
            $hash,
            $handoff,
            $snapshot,
            16 * 1024 * 1024,
            $failure,
        );
        $this->assertTrue($probe instanceof RetrackersOldGenerationCommitCallback
            && $failure === null, 'the escape-heavy snapshot builds below the daemon cap');
        if (!($probe instanceof RetrackersOldGenerationCommitCallback)) {
            $this->assertTrue(false, 'escape estimator parity refused before transport: '
                . (string) $failure . ' sends=' . count(rSCGITransport::$calls));
            return;
        }
        $expectedWire = retrackersBuildDirectRequest($probe->method(), $probe->params());
        $failure = null;
        $callback = RetrackersOldGenerationCommitCallback::build(
            $tx,
            $hash,
            $handoff,
            $snapshot,
            strlen($expectedWire),
            $failure,
        );
        $this->assertTrue(
            $callback instanceof RetrackersOldGenerationCommitCallback
            && $failure === null && $callback->wire() === retrackersBuildDirectRequest(
                $callback->method(),
                $callback->params(),
            )
            && $callback->estimatedWireBytes() === strlen($callback->wire()),
            'the complete escaped direct request has exact materialised and estimated bytes',
        );
        $failure = null;
        $tooSmall = RetrackersOldGenerationCommitCallback::build(
            $tx,
            $hash,
            $handoff,
            $snapshot,
            strlen($expectedWire) - 1,
            $failure,
        );
        $this->assertTrue(
            $tooSmall === false && $failure === 'commit-request-too-large',
            'the exact complete-wire cap rejects only cap plus one',
        );

        $sealedWire = $callback->wire();
        $changedParams = $callback->params();
        $changedParams[3] .= '-mutated-after-build';
        $paramsProperty = new ReflectionProperty(
            'RetrackersOldGenerationCommitCallback',
            'params',
        );
        if (PHP_VERSION_ID < 80100) {
            $paramsProperty->setAccessible(true);
        }
        $paramsProperty->setValue($callback, $changedParams);
        $this->assertTrue(
            retrackersBuildDirectRequest(
                $callback->method(),
                $callback->params(),
            ) !== $sealedWire,
            'a later callback parameter mutation would produce different rebuilt bytes',
        );
        rSCGITransport::$calls = [];
        rSCGITransport::$returnNull = false;
        rSCGITransport::$raw = $this->tinyRawResponse('<string>RETRACKERS_ERASED</string>');
        $adapter = new RetrackersWorkerRpcAdapter();
        $failure = null;
        $reply = $adapter->executeOldGenerationCommit($callback, $failure);
        $this->assertTrue(
            $reply === 'RETRACKERS_ERASED' && $failure === null
            && count(rSCGITransport::$calls) === 1
            && $callback->wire() === $sealedWire
            && rSCGITransport::$calls[0]['arguments'][2] === $sealedWire,
            'execution sends the already checked callback wire exactly once byte-for-byte',
        );
    }

    public function testTask4OversizedCommitDryPassIsBoundedAt128MWithoutMaterialisation()
    {
        $probe = $this->task4BoundedBuilderProbe();
        $this->assertTrue(
            is_array($probe) && $probe['status'] === 0
            && strpos($probe['output'] . $probe['error'], 'Fatal error') === false
            && strpos($probe['output'] . $probe['error'], 'Allowed memory size') === false
            && $probe['error'] === ''
            && $probe['output'] === '128M|false|commit-request-too-large|0',
            'a 1024-pair 16 MiB callback refuses in the dry pass under literal 128M',
        );
    }

    public function testTask4MaximumTrackerDryRefusalIsFastAtLiteral128M()
    {
        $probe = $this->task4MaximumTrackerBuilderProbe();
        $parts = is_array($probe) ? explode('|', $probe['output']) : [];
        $this->assertTrue(
            is_array($probe) && !$probe['timed_out']
            && $probe['status'] === 0 && $probe['error'] === '' && count($parts) === 6
            && $parts[0] === '128M' && $parts[1] === 'false'
            && $parts[2] === 'commit-request-too-large' && $parts[3] === '0'
            && (float) $parts[4] < 10.0
            && strpos($probe['output'] . $probe['error'], 'Fatal error') === false
            && strpos($probe['output'] . $probe['error'], 'Allowed memory size') === false,
            'a maximum 16384-row tracker callback rejects below ten seconds of CPU time at literal 128M '
            . 'without materialisation: ' . (is_array($probe) ? json_encode($probe) : 'no probe'),
        );
    }

    public function testTask4DuplicateEnabledTrackerUrlIsRejected()
    {
        $this->installRtorrentQuoteDouble();
        $snapshot = $this->task4Snapshot('1');
        $snapshot['tracker_enabled'][] = $snapshot['tracker_enabled'][0];
        $failure = null;
        $callback = RetrackersOldGenerationCommitCallback::build(
            str_repeat('7', 32),
            str_repeat('A', 40),
            $snapshot['scalar']['recovery_marker'],
            $snapshot,
            16 * 1024 * 1024,
            $failure,
        );
        $this->assertTrue(
            $callback === false && $failure === 'runtime-value-unrepresentable',
            'duplicate enabled tracker URLs are rejected after one validation pass',
        );
    }

    public function testTask4SortedTrackerIndexesPreserveRepeatedTupleWire()
    {
        $this->installRtorrentQuoteDouble();
        $snapshot = $this->task4Snapshot('1');
        $snapshot['tracker_topology'][] = $snapshot['tracker_topology'][0];
        $snapshot['tracker_enabled'][0]['multiplicity'] = 2;
        $failure = null;
        $baseline = RetrackersOldGenerationCommitCallback::build(
            str_repeat('7', 32),
            str_repeat('A', 40),
            $snapshot['scalar']['recovery_marker'],
            $snapshot,
            16 * 1024 * 1024,
            $failure,
        );
        $reordered = $snapshot;
        $reordered['tracker_enabled'] = array_reverse($reordered['tracker_enabled']);
        $reorderedFailure = null;
        $binaryLookup = RetrackersOldGenerationCommitCallback::build(
            str_repeat('7', 32),
            str_repeat('A', 40),
            $reordered['scalar']['recovery_marker'],
            $reordered,
            16 * 1024 * 1024,
            $reorderedFailure,
        );
        $wireHash = $baseline instanceof RetrackersOldGenerationCommitCallback
            ? hash('sha256', $baseline->wire()) : '';
        $this->assertTrue(
            $baseline instanceof RetrackersOldGenerationCommitCallback
            && $binaryLookup instanceof RetrackersOldGenerationCommitCallback
            && $failure === null && $reorderedFailure === null
            && $baseline->wire() === $binaryLookup->wire()
            && $wireHash === 'da8521f592dfb0e83459d062737389f7543f7e62ab22ba99547db9168bd4e437',
            'repeated topology tuples retain first-occurrence group order, count and original '
            . 'membership order while enabled lookup is reordered; wire=' . $wireHash,
        );
    }

    public function testTask4CommitDispatchUsesOneShotArmAndOneConditionalCommand()
    {
        $this->installRtorrentQuoteDouble();
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('1');
        $handoff = $snapshot['scalar']['recovery_marker'];
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->oldCommitLedgerKeys = ['wa:' . $tx, 'eb:' . $tx,
            'ed:' . $tx, 'ex:' . $tx];
        $observer = $this->task4Observer([
            ['ok' => true, 'presence' => 'absent'],
        ]);
        $failure = null;
        $ok = RetrackersRecoveryCoordinator::commitOldGeneration(
            $tx,
            $hash,
            $handoff,
            '1',
            $snapshot['scalar']['local_id'],
            $snapshot,
            $adapter,
            $failure,
            $observer,
        );
        $this->assertTrue(
            $ok === true && $failure === null,
            'exact ed plus ex and absent snapshot prove the one owned erase',
        );
        $this->assertEquals(
            [['ea', $tx]],
            $adapter->phaseArmCalls,
            'ea is armed exactly once through the phase-arm boundary',
        );
        $this->assertTrue(
            count($adapter->oldCommitCalls) === 1
            && $adapter->oldCommitCalls[0] instanceof RetrackersOldGenerationCommitCallback,
            'one conditional daemon callback owns every old-generation mutation',
        );
        $this->assertTrue(
            $adapter->oldCommitReceiptReads === 1
            && $observer->calls === [$hash] && $adapter->mutations === [],
            'reconciliation performs one receipt read and one read-only observation without split mutations',
        );

        $unknownArm = $this->recoveryTestAdapter(['wa:' . $tx]);
        $unknownArm->phaseArmResult = false;
        $failure = null;
        $this->assertTrue(
            RetrackersRecoveryCoordinator::commitOldGeneration(
                $tx,
                $hash,
                $handoff,
                '1',
                $snapshot['scalar']['local_id'],
                $snapshot,
                $unknownArm,
                $failure,
                $observer,
            ) === false
            && $failure === 'commit-arm-pending'
            && $unknownArm->phaseArmCalls === [['ea', $tx]]
            && $unknownArm->oldCommitCalls === []
            && $unknownArm->oldCommitReceiptReads === 0,
            'an unknown one-shot ea arm remains sticky and never dispatches erase',
        );
    }

    public function testTask4CommitCapRefusesBeforeArmOrCommitTransport()
    {
        $this->installRtorrentQuoteDouble();
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('1');
        $handoff = $snapshot['scalar']['recovery_marker'];
        foreach ([
            [0, 'commit-request-limit-invalid', 'invalid'],
            [1, 'commit-request-too-large', 'undersized'],
        ] as $case) {
            $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
            $adapter->daemonCap = $case[0];
            $failure = null;
            $ok = RetrackersRecoveryCoordinator::commitOldGeneration(
                $tx,
                $hash,
                $handoff,
                '1',
                $snapshot['scalar']['local_id'],
                $snapshot,
                $adapter,
                $failure,
                $this->task4Observer([]),
            );
            $this->assertTrue(
                $ok === false && $failure === $case[1]
                && $adapter->maxContentSizeCalls === 1 && $adapter->phaseArmCalls === []
                && $adapter->oldCommitCalls === [],
                $case[2] . ' daemon cap refuses before ea or commit transport',
            );
        }
    }

    public function testTask4OuterAndInnerCasFreezeAllMutableGenerationDimensions()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('RetrackersOldGenerationCommitCallback', false)) {
            $this->assertTrue(
                false,
                'update.php declares the full old-generation CAS builder',
            );
            return;
        }
        $tx = str_repeat('3', 32);
        $hash = str_repeat('A', 40);
        $original = $this->task4Snapshot('1');
        $handoff = $original['scalar']['recovery_marker'];
        $baseline = RetrackersOldGenerationCommitCallback::build(
            $tx,
            $hash,
            $handoff,
            $original,
            16 * 1024 * 1024,
        )->params();
        $localIdChanged = $original;
        $newLocalId = str_repeat('C', 40);
        $newHandoff = str_replace(str_repeat('B', 40), $newLocalId, $handoff);
        $localIdChanged['scalar']['local_id'] = $newLocalId;
        $localIdChanged['scalar']['recovery_marker'] = $newHandoff;
        $localIdChanged['scalar']['recovery_ack'] = $newHandoff;
        foreach ($localIdChanged['generic_map'] as &$pair) {
            if (in_array($pair['name'], ['retrackers-recovery',
                'retrackers-recovery-ack'], true)) {
                $pair['value'] = $newHandoff;
            }
        }
        unset($pair);
        $localParams = RetrackersOldGenerationCommitCallback::build(
            $tx,
            $hash,
            $newHandoff,
            $localIdChanged,
            16 * 1024 * 1024,
        )->params();
        $this->assertTrue(
            $localParams[1] !== $baseline[1]
            && $localParams[2] !== $baseline[2],
            'local-id participates independently in both outer and post-quiesce CAS',
        );
        $mutations = [
            'source' => function ($snapshot) {
                $snapshot['scalar']['loaded_file'] .= '.changed';
                return($snapshot);
            },
            'generic-map' => function ($snapshot) {
                $snapshot['generic_map'][0]['value'] = 'changed';
                return($snapshot);
            },
            'tracker-topology' => function ($snapshot) {
                $snapshot['tracker_topology'][0]['extra'] = '1';
                return($snapshot);
            },
            'enabled-state' => function ($snapshot) {
                $snapshot['tracker_enabled'][0]['state'] = '1';
                return($snapshot);
            },
        ];
        foreach ($mutations as $name => $mutate) {
            $changed = $mutate($original);
            $params = RetrackersOldGenerationCommitCallback::build(
                $tx,
                $hash,
                $handoff,
                $changed,
                16 * 1024 * 1024,
            )->params();
            $this->assertTrue(
                $params[1] !== $baseline[1] && $params[2] !== $baseline[2],
                $name . ' participates independently in both outer and post-quiesce CAS',
            );
        }
    }

    public function testTask4FreshObservationIsFullStableAndReadOnly()
    {
        $hash = str_repeat('A', 40);
        $original = $this->task4Snapshot('1');
        $scalar = ['family' => $original['family'], 'values' => $original['scalar']];
        $scalar['values']['state'] = '0';
        $scalar['values']['is_active'] = '0';
        $scalar['values']['is_open'] = '0';
        $map = ['family' => $original['family'], 'pairs' => $original['generic_map']];
        $rows = [];
        foreach ($original['tracker_topology'] as $row) {
            $enabled = '0';
            foreach ($original['tracker_enabled'] as $entry) {
                if ($entry['url'] === $row['url']) {
                    $enabled = $entry['state'];
                    break;
                }
            }
            $rows[] = [$row['url'], $row['group'], $row['type'], $row['extra'], $enabled];
        }
        $trackers = ['family' => $original['family'], 'rows' => $rows];
        $adapter = $this->sourceQueueAdapter(
            [$scalar, $scalar],
            [$map, $map],
            [$trackers, $trackers],
        );
        $outcome = (new RetrackersStableSourceSnapshot($adapter))->observe($hash);
        $this->assertTrue(
            isset($outcome['ok'], $outcome['presence'], $outcome['snapshot'])
            && $outcome['ok'] === true && $outcome['presence'] === 'present'
            && $outcome['snapshot']['scalar']['state'] === '0'
            && $outcome['snapshot']['generic_map'] === $original['generic_map']
            && $outcome['snapshot']['tracker_topology'] === $original['tracker_topology']
            && $outcome['snapshot']['tracker_enabled'] === $original['tracker_enabled'],
            'reconciliation observes the complete stable post-quiesce generation',
        );
        $this->assertEquals(
            ['scalar:' . $hash, 'map:' . $hash, 'map:' . $hash,
                'tracker:' . $hash, 'tracker:' . $hash, 'scalar:' . $hash],
            $adapter->calls,
            'the fresh observation is bounded and read-only',
        );

        $absentAdapter = $this->sourceQueueAdapter(
            [['failure' => 'target-absent']],
            [],
            [],
        );
        $absent = (new RetrackersStableSourceSnapshot($absentAdapter))->observe($hash);
        $this->assertTrue(
            $absent === ['ok' => true, 'presence' => 'absent']
            && $absentAdapter->calls === ['scalar:' . $hash],
            'exact target absence is a terminal observation without extra requests',
        );
    }

    public function testTask4PreacceptConnectFailureNeedsExactNoBeginAndUnchangedOwner()
    {
        $this->installRtorrentQuoteDouble();
        $tx = str_repeat('e', 32);
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('1');
        $handoff = $snapshot['scalar']['recovery_marker'];
        $changed = $snapshot;
        $changed['scalar']['custom1'] = 'changed';
        $cases = [
            'preaccept connect failure' => ['connect-failed', ['wa', 'ea'],
                $snapshot, 'commit-not-sent'],
            'post-connect write failure' => ['write-failed', ['wa', 'ea'],
                $snapshot, 'commit-dispatch-pending'],
            'changed source' => ['connect-failed', ['wa', 'ea'],
                $changed, 'commit-dispatch-pending'],
            'begin receipt' => ['connect-failed', ['wa', 'ea', 'eb'],
                $snapshot, 'commit-completion-pending'],
        ];
        foreach ($cases as $name => $case) {
            $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
            $adapter->oldCommitResult = false;
            $adapter->oldCommitFailure = $case[0];
            $adapter->oldCommitLedgerKeys = array_map(function ($prefix) use ($tx) {
                return($prefix . ':' . $tx);
            }, $case[1]);
            $observer = $this->task4Observer([
                ['ok' => true, 'presence' => 'present', 'snapshot' => $case[2]],
            ]);
            $failure = null;
            $result = RetrackersRecoveryCoordinator::commitOldGeneration(
                $tx,
                $hash,
                $handoff,
                '1',
                $snapshot['scalar']['local_id'],
                $snapshot,
                $adapter,
                $failure,
                $observer,
            );
            $this->assertTrue(
                $result === false && $failure === $case[3]
                && $adapter->phaseArmCalls === [['ea', $tx]]
                && count($adapter->oldCommitCalls) === 1
                && $adapter->oldCommitReceiptReads === 1 && $observer->calls === [$hash]
                && $adapter->mutations === [],
                $name . ' is classified after one dispatch and read-only reconciliation',
            );
        }
        $created = $this->anonymousStage('candidate-not-sent', 'original-not-sent');
        if ($created !== false && $created['stage'] instanceof RetrackersAnonymousStage) {
            $adapter = $this->recoveryTestAdapter(['wa:' . $tx, 'ea:' . $tx]);
            $failure = null;
            $disposition = RetrackersRecoveryCoordinator::handleCommitFailureBeforeArm(
                'commit-not-sent',
                $tx,
                $hash,
                $handoff,
                $snapshot['scalar']['local_id'],
                $created['stage'],
                $adapter,
                $failure,
            );
            $this->assertTrue(
                $disposition === 'clean' && $failure === null
                && $adapter->recoveryEvents === ['release', 'cleanup']
                && count($adapter->releaseCallbacks) === 1
                && count($adapter->terminalCleanupCallbacks) === 1
                && $adapter->oldCommitCalls === [],
                'a proven unsent commit closes staging and retires the lease without redispatch',
            );
            $this->removeTree($created['root']);
        }
    }

    public function testTask4ResponseLostReconciliationNeverMutatesOrRedispatches()
    {
        $this->installRtorrentQuoteDouble();
        $tx = str_repeat('4', 32);
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('1');
        $handoff = $snapshot['scalar']['recovery_marker'];
        $post = $snapshot;
        $post['scalar']['state'] = '0';
        $post['scalar']['is_active'] = '0';
        $post['scalar']['is_open'] = '0';
        $foreign = $post;
        $foreign['scalar']['local_id'] = str_repeat('C', 40);
        $foreign['scalar']['recovery_marker'] = 'v1:original:1:'
            . $foreign['scalar']['local_id'] . ':' . str_repeat('d', 64);
        $foreign['scalar']['recovery_ack'] = $foreign['scalar']['recovery_marker'];
        $foreignObservation = ['ok' => true, 'presence' => 'present', 'snapshot' => $foreign];
        $cases = [
            'wrong erased sentinel' => ['0RETRACKERS_ERASED', ['wa', 'eb', 'ed', 'ex'],
                ['ok' => true, 'presence' => 'absent'], 'commit-response-inconsistent', false],
            'erased reply missing exit' => ['RETRACKERS_ERASED', ['wa', 'eb', 'ed'],
                ['ok' => true, 'presence' => 'absent'], 'commit-completion-pending', false],
            'skipped reply with erased receipts' => ['RETRACKERS_SKIPPED',
                ['wa', 'eb', 'ed', 'ex'], ['ok' => true, 'presence' => 'absent'],
                'commit-response-inconsistent', false],
            'erased reply with foreign present generation' => ['RETRACKERS_ERASED',
                ['wa', 'eb', 'ed', 'ex'], $foreignObservation, 'foreign-generation', false],
            'skipped reply after later absence' => ['RETRACKERS_SKIPPED', ['wa'],
                ['ok' => true, 'presence' => 'absent'], 'commit-absent-ambiguous', false],
            'lost erased response' => [false, ['wa', 'eb', 'ed', 'ex'],
                ['ok' => true, 'presence' => 'absent'], null, true],
            'begin only' => [false, ['wa', 'eb'],
                ['ok' => true, 'presence' => 'present', 'snapshot' => $post],
                'commit-completion-pending', false],
            'transport unknown before begin' => [false, ['wa', 'ea'],
                ['ok' => true, 'presence' => 'present', 'snapshot' => $snapshot],
                'commit-dispatch-pending', false],
            'invalid begin-zero receipts' => ['RETRACKERS_SKIPPED', ['wa', 'ed'],
                ['ok' => true, 'presence' => 'present', 'snapshot' => $snapshot],
                'receipt-ledger-corrupt', false],
            'incoherent snapshot' => [false, ['wa', 'eb', 'ed', 'ex'],
                ['ok' => false, 'failure' => 'initial-transport'],
                'commit-completion-pending', false],
            'receipt member fault' => [false, ['wa', 'eb'],
                ['ok' => true, 'presence' => 'present', 'snapshot' => $post],
                'receipt-ledger-corrupt', false, 'receipt-ledger-corrupt'],
            'partial quiesce' => ['RETRACKERS_QUIESCE_CHANGED', ['wa', 'eb', 'ex'],
                ['ok' => true, 'presence' => 'present', 'snapshot' => $post],
                'partial-quiesce-ambiguous', false],
        ];
        foreach ($cases as $name => $case) {
            $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
            $adapter->oldCommitResult = $case[0];
            $adapter->oldCommitFailure = $case[0] === false ? 'transport-failed' : null;
            $adapter->oldCommitLedgerKeys = array_map(function ($prefix) use ($tx) {
                return($prefix . ':' . $tx);
            }, $case[1]);
            if (isset($case[5])) {
                $adapter->oldCommitReceiptFailure = $case[5];
            }
            $observer = $this->task4Observer([$case[2]]);
            $failure = null;
            $ok = RetrackersRecoveryCoordinator::commitOldGeneration(
                $tx,
                $hash,
                $handoff,
                '1',
                $snapshot['scalar']['local_id'],
                $snapshot,
                $adapter,
                $failure,
                $observer,
            );
            $this->assertTrue(
                $ok === $case[4] && $failure === $case[3],
                $name . ' follows the exact sticky reconciliation outcome',
            );
            $this->assertTrue(
                count($adapter->phaseArmCalls) === 1
                && count($adapter->oldCommitCalls) === 1
                && $adapter->oldCommitReceiptReads === 1 && count($observer->calls) === 1
                && $adapter->mutations === [],
                $name . ' never retries or adds a reconciliation mutation',
            );
        }
    }

    public function testTask4RunCannotReachEraseBeforeTask5DurableFenceExists()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('FileUtil', false)) {
            require_once(__DIR__ . '/../../../php/util.php');
        }
        if (!method_exists('RetrackersWorkerRpcAdapter', 'hasDurableCandidateFenceObligation')) {
            $this->assertTrue(
                false,
                'worker exposes the narrow fail-closed Task 5 fence prerequisite',
            );
            return;
        }
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('0');
        $localId = $snapshot['scalar']['local_id'];
        $handoff = $snapshot['scalar']['recovery_marker'];
        $snapshotService = new class ($snapshot) {
            private $snapshot;
            public function __construct($snapshot)
            {
                $this->snapshot = $snapshot;
            }
            public function capture($hash, $handoff)
            {
                return(['ok' => true, 'snapshot' => $this->snapshot]);
            }
        };
        $authority = new class {
            public function prepare($path, $hash, $additions, $deletions, $addToBegin)
            {
                return(['ok' => true, 'changed' => true,
                    'candidate' => 'candidate-before-task5', 'original' => 'original-before-task5',
                    'projection' => ['ok' => true, 'changed' => true,
                        'announce' => 'http://127.0.0.1:9/a?x=1,2',
                        'announce_list' => [
                            ['http://127.0.0.1:9/a?x=1,2'],
                            ['udp://127.0.0.1:9/b']]]]);
            }
        };
        $adapter = $this->recoveryTestAdapter(['wp:' . $localId]);
        $result = RetrackersRecoveryCoordinator::run(
            $hash,
            'alice',
            $handoff,
            '0',
            $localId,
            $adapter,
            $authority,
            $snapshotService,
            null,
            '/configured/php',
        );
        $methods = array_column($adapter->mutations, 'method');
        $this->assertTrue(
            $result === false && $adapter->candidateFenceChecks === 1,
            'the worker refuses visibly at the missing durable candidate fence prerequisite',
        );
        $this->assertTrue(
            $adapter->phaseArmCalls === []
            && $adapter->oldCommitCalls === []
            && count(array_intersect($methods, ['d.stop', 'd.close', 'd.erase'])) === 0,
            'no erase phase can arm or dispatch before Task 5 supplies its fence',
        );
    }

    public function testTask4ReleaseAndCleanupCallbacksAreExactOrderedSingleCommands()
    {
        $this->installRtorrentQuoteDouble();
        $this->assertTrue(
            class_exists('RetrackersHandoffReleaseCallback', false)
            && class_exists('RetrackersTerminalCleanupCallback', false),
            'Task 3 declares both narrow typed callbacks',
        );
        if (!class_exists('RetrackersHandoffReleaseCallback', false)
            || !class_exists('RetrackersTerminalCleanupCallback', false)) {
            return;
        }
        $tx = str_repeat('a', 32);
        $hash = str_repeat('A', 40);
        $localId = str_repeat('B', 40);
        $handoff = 'v1:original:0:' . $localId . ':' . str_repeat('c', 64);
        $release = RetrackersHandoffReleaseCallback::build($tx, $hash, $handoff, $localId);
        $this->assertTrue(
            $release instanceof RetrackersHandoffReleaseCallback
            && $release->method() === 'branch' && count($release->params()) === 4
            && $release->params()[0] === $hash,
            'release is one targeted four-parameter branch',
        );
        $releaseParams = $release->params();
        foreach (['wa:' . $tx, 'd.local_id=', $localId,
            'd.custom=retrackers-recovery', 'd.custom=retrackers-recovery-ack', $handoff] as $needle) {
            $this->assertTrue(
                strpos($releaseParams[1], $needle) !== false,
                'release condition freezes ' . $needle,
            );
        }
        $this->assertTextOrder($releaseParams[2], [
            'd.custom.set=retrackers-recovery-ack,',
            'd.custom.set=retrackers-recovery,',
            'RETRACKERS_HANDOFF_RELEASED',
        ], 'release clears acknowledgement before marker and returns its terminal sentinel');
        $this->assertTrue(
            $releaseParams[3] === 'cat=RETRACKERS_HANDOFF_CHANGED'
            && $release->responsePlan(2) === retrackersRestrictedPlanDirectScalar('string'),
            'release false body and direct string response plan are exact',
        );

        $cleanup = RetrackersTerminalCleanupCallback::build($tx);
        $this->assertTrue(
            $cleanup instanceof RetrackersTerminalCleanupCallback
            && $cleanup->method() === 'branch' && count($cleanup->params()) === 4
            && $cleanup->params()[0] === '',
            'cleanup is one global non-yielding branch callback',
        );
        $cleanupGrammar = implode("\n", $cleanup->params());
        $this->assertTextOrder($cleanupGrammar, [
            'v1:candidate-ready:' . $tx,
            'v1:rollback-ready:' . $tx,
            'wa:' . $tx,
            'rr-lf-' . $tx,
            'rr-rf-' . $tx,
            'ea:' . $tx, 'eb:' . $tx, 'ed:' . $tx, 'ex:' . $tx,
            'la:' . $tx, 'lb:' . $tx, 'lf:' . $tx,
            'ca:' . $tx, 'cb:' . $tx, 'cd:' . $tx, 'cx:' . $tx,
            'ra:' . $tx, 'rb:' . $tx, 'rf:' . $tx,
            'RETRACKERS_TERMINAL_CLEANED',
        ], 'terminal cleanup deletes both capabilities before wa and the ordered suffix');
        $this->assertTrue(
            preg_match(
                '/(?:d\\.(?:stop|close|erase)|load\\.|d\\.start)/',
                $releaseParams[2] . "\n" . $cleanupGrammar,
            ) === 0,
            'release and cleanup contain no object lifecycle operation',
        );
    }

    public function testTask4ReleaseReconciliationIsOneShotAcrossNineOutcomes()
    {
        $this->installRtorrentQuoteDouble();
        if (!method_exists('RetrackersRecoveryCoordinator', 'releaseSurvivingHandoff')) {
            $this->assertTrue(false, 'Task 3 exposes one-shot handoff release reconciliation');
            return;
        }
        $tx = str_repeat('b', 32);
        $hash = str_repeat('A', 40);
        $localId = str_repeat('B', 40);
        $foreignId = str_repeat('C', 40);
        $handoff = 'v1:original:0:' . $localId . ':' . str_repeat('c', 64);
        $sameEmpty = ['local_id' => $localId,
            'recovery_marker' => '', 'recovery_ack' => ''];
        $sameOwned = ['local_id' => $localId,
            'recovery_marker' => $handoff, 'recovery_ack' => $handoff];
        $sameMarker = ['local_id' => $localId,
            'recovery_marker' => $handoff, 'recovery_ack' => ''];
        $cases = [
            'exact released then empty' => [
                'RETRACKERS_HANDOFF_RELEASED', [$sameEmpty], 'released', null, 1],
            'exact released then owned' => [
                'RETRACKERS_HANDOFF_RELEASED', [$sameOwned], false,
                'handoff-release-pending', 1],
            'exact changed then owned' => [
                'RETRACKERS_HANDOFF_CHANGED', [$sameOwned], false,
                'handoff-release-pending', 1],
            'exact changed then foreign id' => ['RETRACKERS_HANDOFF_CHANGED',
                [['local_id' => $foreignId, 'recovery_marker' => $handoff,
                    'recovery_ack' => $handoff]], 'quarantined', null, 1],
            'lost then empty' => [false, [$sameEmpty], 'released', null, 1],
            'lost then owned' => [false, [$sameOwned], false, 'handoff-release-pending', 1],
            'lost then marker' => [false, [$sameMarker], false, 'handoff-release-pending', 1],
            'lost then absent' => [false, [], 'quarantined', null, 1],
            'lost then foreign id' => [false, [['local_id' => $foreignId,
                'recovery_marker' => $handoff, 'recovery_ack' => $handoff]], 'quarantined', null, 1],
            'lost then wrong marker' => [false, [['local_id' => $localId,
                'recovery_marker' => 'foreign', 'recovery_ack' => '']], 'quarantined', null, 1],
            'lost then unreadable' => [false, [false], false, 'handoff-release-pending', 1],
        ];
        foreach ($cases as $name => $case) {
            $adapter = $this->recoveryTestAdapter(['wa:' . $tx], $case[1]);
            $adapter->releaseResults = [$case[0]];
            $failure = null;
            $result = RetrackersRecoveryCoordinator::releaseSurvivingHandoff(
                $tx,
                $hash,
                $handoff,
                $localId,
                $adapter,
                $failure,
            );
            $this->assertTrue(
                $result === $case[2] && $failure === $case[3]
                && count($adapter->releaseCallbacks) === 1 && $adapter->scalarReads === $case[4],
                $name . ' follows the exact one-send release matrix',
            );
            if ($result === false) {
                $this->assertTrue(
                    in_array('wa:' . $tx, $adapter->ledgerKeys, true)
                    && $adapter->terminalCleanupCallbacks === [],
                    $name . ' retains wa and performs zero cleanup while pending',
                );
            }
        }
    }

    public function testTask4TypedReleaseAndCleanupAdaptersEachSendOneStringScalar()
    {
        $this->installRtorrentQuoteDouble();
        if (!$this->installRawTransportDouble()) {
            return;
        }
        $tx = str_repeat('b', 32);
        $hash = str_repeat('A', 40);
        $localId = str_repeat('B', 40);
        $handoff = 'v1:original:0:' . $localId . ':' . str_repeat('c', 64);
        $adapter = new RetrackersWorkerRpcAdapter();
        $adapter->setFamily(2);
        rSCGITransport::$returnNull = false;
        rSCGITransport::$calls = [];
        rSCGITransport::$raw = $this->tinyRawResponse(
            '<string>RETRACKERS_HANDOFF_RELEASED</string>',
        );
        $failure = null;
        $released = $adapter->executeHandoffRelease(
            RetrackersHandoffReleaseCallback::build($tx, $hash, $handoff, $localId),
            $failure,
        );
        $this->assertTrue(
            $released === 'RETRACKERS_HANDOFF_RELEASED'
            && $failure === null && count(rSCGITransport::$calls) === 1,
            'typed handoff release decodes one direct string scalar from one send',
        );
        rSCGITransport::$calls = [];
        rSCGITransport::$raw = $this->tinyRawResponse(
            '<string>RETRACKERS_TERMINAL_CLEANED</string>',
        );
        $failure = null;
        $cleaned = $adapter->executeTerminalCleanup(
            RetrackersTerminalCleanupCallback::build($tx),
            $failure,
        );
        $this->assertTrue(
            $cleaned === 'RETRACKERS_TERMINAL_CLEANED'
            && $failure === null && count(rSCGITransport::$calls) === 1,
            'typed terminal cleanup decodes one direct string scalar from one send',
        );
    }

    public function testTask4UnexpectedReleaseScalarAlsoObservesExactlyOnceWithoutReplay()
    {
        $this->installRtorrentQuoteDouble();
        if (!method_exists('RetrackersRecoveryCoordinator', 'releaseSurvivingHandoff')) {
            $this->assertTrue(false, 'unexpected release scalars share one-shot observation');
            return;
        }
        $tx = str_repeat('c', 32);
        $hash = str_repeat('A', 40);
        $localId = str_repeat('B', 40);
        $handoff = 'v1:original:0:' . $localId . ':' . str_repeat('c', 64);
        foreach ([false, 'UNEXPECTED'] as $reply) {
            $adapter = $this->recoveryTestAdapter(['wa:' . $tx], [[
                'local_id' => $localId, 'recovery_marker' => '', 'recovery_ack' => '']]);
            $adapter->releaseResults = [$reply];
            $failure = null;
            $this->assertTrue(
                RetrackersRecoveryCoordinator::releaseSurvivingHandoff(
                    $tx,
                    $hash,
                    $handoff,
                    $localId,
                    $adapter,
                    $failure,
                ) === 'released'
                && $failure === null && count($adapter->releaseCallbacks) === 1
                && $adapter->scalarReads === 1,
                ($reply === false ? 'transport loss' : 'unexpected scalar')
                . ' takes one observation and never replays release',
            );
        }
    }

    public function testTask4TerminalCleanupFencesWaAndBoundsSuffixRetry()
    {
        $this->installRtorrentQuoteDouble();
        if (!method_exists('RetrackersRecoveryCoordinator', 'terminalCleanup')) {
            $this->assertTrue(false, 'Task 3 exposes fenced terminal cleanup');
            return;
        }
        $tx = str_repeat('d', 32);
        $cases = [
            'exact and absent' => ['RETRACKERS_TERMINAL_CLEANED', [], [], 'clean', null, 1],
            'lost and absent' => [false, [], [false], 'clean', null, 1],
            'lost with live wa' => [false, ['wa:' . $tx], [false], false,
                'terminal-cleanup-pending', 1],
            'lost and unreadable' => [false, ['wa:' . $tx], [false], false,
                'terminal-cleanup-pending', 1, [false]],
            'exact and unreadable' => ['RETRACKERS_TERMINAL_CLEANED', ['wa:' . $tx],
                [true], false, 'terminal-cleanup-pending', 1, [false]],
            'proved absent wa with suffix' => [false, ['ea:' . $tx], [false, true],
                'clean', null, 2, [['ea:' . $tx], []]],
        ];
        foreach ($cases as $name => $case) {
            $adapter = $this->recoveryTestAdapter($case[1]);
            $adapter->terminalCleanupResults = [$case[0]];
            $adapter->terminalCleanupApply = $case[2];
            if (isset($case[6])) {
                $adapter->ledgerReadSequence = $case[6];
            }
            $failure = null;
            $result = RetrackersRecoveryCoordinator::terminalCleanup($tx, $adapter, $failure);
            $this->assertTrue(
                $result === $case[3] && $failure === $case[4]
                && count($adapter->terminalCleanupCallbacks) === $case[5]
                && $adapter->ledgerReadCount === ($case[5] === 2 ? 2 : 1),
                $name . ' follows the fenced cleanup matrix without an unbounded retry',
            );
        }
    }

    public function testTask4TerminalCleanupUnavailableAfterSuffixIsUnconfirmedAndStops()
    {
        $this->installRtorrentQuoteDouble();
        if (!method_exists('RetrackersRecoveryCoordinator', 'terminalCleanup')) {
            $this->assertTrue(false, 'Task 3 handles unavailable final suffix readback');
            return;
        }
        $tx = str_repeat('e', 32);
        foreach (['unavailable' => false, 'invalid' => 'not-a-ledger'] as $name => $lastRead) {
            $adapter = $this->recoveryTestAdapter(['ea:' . $tx]);
            $adapter->terminalCleanupResults = [false, 'RETRACKERS_TERMINAL_CLEANED'];
            $adapter->terminalCleanupApply = [false, true];
            $adapter->ledgerReadSequence = [['ea:' . $tx], $lastRead];
            $failure = null;
            $result = RetrackersRecoveryCoordinator::terminalCleanup($tx, $adapter, $failure);
            $this->assertTrue(
                $result === 'unconfirmed'
                && $failure === 'terminal-cleanup-unconfirmed'
                && count($adapter->terminalCleanupCallbacks) === 2
                && $adapter->ledgerReadCount === 2,
                'an ' . $name . ' final read is unconfirmed after exactly one suffix cleanup',
            );
            if (count($adapter->terminalCleanupCallbacks) < 2) {
                continue;
            }
            $this->assertTrue(
                strpos(implode(
                    "\n",
                    $adapter->terminalCleanupCallbacks[1]->params(),
                ), 'd.custom.set') === false,
                'the bounded suffix retry contains no object-field write after ' . $name,
            );
        }
    }

    public function testTask4FiveBuilderFailuresAbortThenReleaseThenCleanup()
    {
        $this->installRtorrentQuoteDouble();
        $failures = [
            'runtime-value-unrepresentable',
            'commit-request-limit-invalid',
            'commit-request-too-large',
            'commit-builder-headroom',
            'commit-size-invariant',
        ];
        foreach ($failures as $builderFailure) {
            $this->assertTrue(RetrackersRecoveryCoordinator::isDeterministicBuilderFailure(
                $builderFailure,
            ), $builderFailure . ' is an exact deterministic pre-arm class');
            $created = $this->anonymousStage(
                'candidate-' . $builderFailure,
                'original-' . $builderFailure,
            );
            if ($created === false || !($created['stage'] instanceof RetrackersAnonymousStage)) {
                continue;
            }
            $stage = $created['stage'];
            $candidateProof = $stage->candidate();
            $originalProof = $stage->original();
            $tx = substr(hash('sha256', $builderFailure), 0, 32);
            $hash = str_repeat('A', 40);
            $localId = str_repeat('B', 40);
            $handoff = 'v1:original:0:' . $localId . ':' . str_repeat('c', 64);
            $keys = ['v1:candidate-ready:' . $tx,
                'v1:rollback-ready:' . $tx, 'wa:' . $tx, 'ea:' . $tx];
            $adapter = $this->recoveryTestAdapter($keys);
            $failure = null;
            $result = RetrackersRecoveryCoordinator::handleCommitFailureBeforeArm(
                $builderFailure,
                $tx,
                $hash,
                $handoff,
                $localId,
                $stage,
                $adapter,
                $failure,
            );
            $methods = array_column($adapter->mutations, 'method');
            $this->assertTrue(
                $result === 'clean' && $failure === null
                && $adapter->recoveryEvents === ['release', 'cleanup']
                && count($adapter->releaseCallbacks) === 1
                && count($adapter->terminalCleanupCallbacks) === 1,
                $builderFailure . ' follows abort, one release, then one cleanup',
            );
            $this->assertTrue(
                retrackersTestCapabilityIdentityClosed($candidateProof)
                && retrackersTestCapabilityIdentityClosed($originalProof)
                && $adapter->phaseArmCalls === [] && $adapter->oldCommitCalls === []
                && count(array_intersect(
                    $methods,
                    ['d.stop', 'd.close', 'd.erase', 'load.normal', 'load.start'],
                )) === 0,
                $builderFailure . ' closes both capabilities before any ea, commit or load',
            );
            $this->removeTree($created['root']);
        }
        foreach (['commit-arm-pending', 'commit-dispatch-pending',
            'commit-completion-pending', 'partial-quiesce-ambiguous'] as $uncertain) {
            $this->assertTrue(!RetrackersRecoveryCoordinator::isDeterministicBuilderFailure(
                $uncertain,
            ), $uncertain . ' stays outside deterministic disposal');
        }
        $untouched = $this->anonymousStage('candidate-uncertain', 'original-uncertain');
        if ($untouched !== false && $untouched['stage'] instanceof RetrackersAnonymousStage) {
            $tx = str_repeat('9', 32);
            $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
            $failure = null;
            $result = RetrackersRecoveryCoordinator::handleCommitFailureBeforeArm(
                'commit-completion-pending',
                $tx,
                str_repeat('A', 40),
                'v1:original:0:' . str_repeat('B', 40) . ':' . str_repeat('c', 64),
                str_repeat('B', 40),
                $untouched['stage'],
                $adapter,
                $failure,
            );
            $this->assertTrue(
                $result === 'not-deterministic'
                && $failure === 'commit-completion-pending'
                && $adapter->releaseCallbacks === []
                && $adapter->terminalCleanupCallbacks === [],
                'non-builder completion uncertainty is left intact for the caller hold path',
            );
            $untouched['stage']->abortBeforeArm();
            $this->removeTree($untouched['root']);
        }
    }

    public function testTask4PendingCleanupDirectHelperStopsBeforeAnyRetry()
    {
        $this->installRtorrentQuoteDouble();
        $created = $this->anonymousStage('candidate-pending', 'original-pending');
        if ($created === false || !($created['stage'] instanceof RetrackersAnonymousStage)) {
            return;
        }
        $tx = str_repeat('f', 32);
        $hash = str_repeat('A', 40);
        $localId = str_repeat('B', 40);
        $handoff = 'v1:original:0:' . $localId . ':' . str_repeat('c', 64);
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->terminalCleanupResults = [false];
        $adapter->terminalCleanupApply = [false];
        $failure = null;
        $result = RetrackersRecoveryCoordinator::handleCommitFailureBeforeArm(
            'commit-request-too-large',
            $tx,
            $hash,
            $handoff,
            $localId,
            $created['stage'],
            $adapter,
            $failure,
        );
        $this->assertTrue(
            $result === false && $failure === 'terminal-cleanup-pending'
            && count($adapter->releaseCallbacks) === 1
            && count($adapter->terminalCleanupCallbacks) === 1
            && $adapter->ledgerReadCount === 1 && in_array(
                'wa:' . $tx,
                $adapter->ledgerKeys,
                true,
            ),
            'the direct helper exposes the one-send cleanup hold decision without looping',
        );
        $this->removeTree($created['root']);
    }

    public function testTask4CommitUncertaintyNeverEntersReleaseOrCleanup()
    {
        $this->installRtorrentQuoteDouble();
        $tx = str_repeat('1', 32);
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('1');
        $handoff = $snapshot['scalar']['recovery_marker'];
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->phaseArmResult = false;
        $failure = null;
        $result = RetrackersRecoveryCoordinator::commitOldGeneration(
            $tx,
            $hash,
            $handoff,
            '1',
            $snapshot['scalar']['local_id'],
            $snapshot,
            $adapter,
            $failure,
            $this->task4Observer([]),
        );
        $this->assertTrue(
            $result === false && $failure === 'commit-arm-pending'
            && $adapter->releaseCallbacks === []
            && $adapter->terminalCleanupCallbacks === [],
            'non-builder arm uncertainty keeps ownership and performs no release or cleanup',
        );
    }

    public function testTask4CommitSkippedUsesTypedReleaseAndCleanupWithoutSplitWrites()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('FileUtil', false)) {
            require_once(__DIR__ . '/../../../php/util.php');
        }
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('0');
        $localId = $snapshot['scalar']['local_id'];
        $handoff = $snapshot['scalar']['recovery_marker'];
        $snapshotService = new class ($snapshot) {
            private $snapshot;
            public function __construct($snapshot)
            {
                $this->snapshot = $snapshot;
            }
            public function capture($hash, $handoff)
            {
                return(['ok' => true, 'snapshot' => $this->snapshot]);
            }
            public function observe($hash)
            {
                return(['ok' => true, 'presence' => 'present',
                    'snapshot' => $this->snapshot]);
            }
        };
        $authority = new class {
            public function prepare($path, $hash, $additions, $deletions, $addToBegin)
            {
                return(['ok' => true, 'changed' => true,
                    'candidate' => 'candidate-skipped', 'original' => 'original-skipped',
                    'projection' => ['ok' => true, 'changed' => true,
                        'announce' => 'http://127.0.0.1:9/a?x=1,2',
                        'announce_list' => [
                            ['http://127.0.0.1:9/a?x=1,2'],
                            ['udp://127.0.0.1:9/b']]]]);
            }
        };
        $adapter = $this->recoveryTestAdapter(['wp:' . $localId]);
        $adapter->candidateFenceReady = true;
        $adapter->oldCommitResult = 'RETRACKERS_SKIPPED';
        $result = RetrackersRecoveryCoordinator::run(
            $hash,
            'alice',
            $handoff,
            '0',
            $localId,
            $adapter,
            $authority,
            $snapshotService,
            null,
            '/configured/php',
        );
        $objectWrites = array_filter($adapter->mutations, function ($mutation) {
            return($mutation['method'] === 'd.custom.set');
        });
        $this->assertTrue(
            $result === false && count($adapter->oldCommitCalls) === 1
            && count($adapter->releaseCallbacks) === 1
            && count($adapter->terminalCleanupCallbacks) === 1
            && $objectWrites === [] && $adapter->recoveryFailure() === 'commit-skipped',
            'exact commit-skipped releases and cleans only through typed callbacks',
        );
    }

    public function testTask4Real1024PairRunClosesCapabilitiesBeforeSafeCleanup()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('FileUtil', false)) {
            require_once(__DIR__ . '/../../../php/util.php');
        }
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('0');
        $localId = $snapshot['scalar']['local_id'];
        $handoff = $snapshot['scalar']['recovery_marker'];
        for ($index = 0; $index < 1024; $index++) {
            $snapshot['generic_map'][] = [
                'name' => sprintf('task3-%04d', $index),
                'value' => sprintf('value-%04d', $index),
            ];
        }
        $snapshotService = new class ($snapshot) {
            private $snapshot;
            public function __construct($snapshot)
            {
                $this->snapshot = $snapshot;
            }
            public function capture($hash, $handoff)
            {
                return(['ok' => true, 'snapshot' => $this->snapshot]);
            }
            public function observe($hash)
            {
                throw new Exception('builder refusal must not observe a dispatched commit');
            }
        };
        $authority = new class {
            public function prepare($path, $hash, $additions, $deletions, $addToBegin)
            {
                return(['ok' => true, 'changed' => true,
                    'candidate' => 'candidate-1024', 'original' => 'original-1024']);
            }
        };
        $adapter = $this->recoveryTestAdapter(['wp:' . $localId]);
        $adapter->candidateFenceReady = true;
        $adapter->daemonCap = 2048;
        $result = RetrackersRecoveryCoordinator::run(
            $hash,
            'alice',
            $handoff,
            '0',
            $localId,
            $adapter,
            $authority,
            $snapshotService,
            null,
            '/configured/php',
        );
        $proofs = isset($adapter->preflightCalls[0]) ? $adapter->preflightCalls[0] : [];
        $methods = array_column($adapter->mutations, 'method');
        $cleanupGrammar = count($adapter->terminalCleanupCallbacks) === 1
            ? implode("\n", $adapter->terminalCleanupCallbacks[0]->params()) : '';
        $this->assertTrue(
            $result === false && count($proofs) >= 2
            && retrackersTestCapabilityIdentityClosed($proofs[0])
            && retrackersTestCapabilityIdentityClosed($proofs[1]),
            'the real 1024-pair run closes both anonymous procfd capabilities',
        );
        $this->assertTrue(
            $adapter->maxContentSizeCalls === 1
            && $adapter->recoveryFailure() === 'commit-request-too-large'
            && $adapter->phaseArmCalls === [] && $adapter->oldCommitCalls === []
            && count($adapter->releaseCallbacks) === 1
            && count($adapter->terminalCleanupCallbacks) === 1
            && $adapter->ledgerKeys === []
            && count(array_intersect(
                $methods,
                ['d.stop', 'd.close', 'd.erase', 'load.normal', 'load.start'],
            )) === 0,
            'the bounded refusal sends no ea, old commit, candidate, rollback or load mutation',
        );
        $this->assertTextOrder(
            $cleanupGrammar,
            [
                'v1:candidate-ready:', 'v1:rollback-ready:', 'wa:'],
            'the run cleanup callback removes capabilities before wa',
        );
    }

    public function testTask4RunReportsUnconfirmedCleanupInsteadOfHandledBuilderFailure()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('FileUtil', false)) {
            require_once(__DIR__ . '/../../../php/util.php');
        }
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('0');
        $localId = $snapshot['scalar']['local_id'];
        $handoff = $snapshot['scalar']['recovery_marker'];
        for ($index = 0; $index < 1024; $index++) {
            $snapshot['generic_map'][] = [
                'name' => sprintf('task3-unconfirmed-%04d', $index),
                'value' => sprintf('value-%04d', $index),
            ];
        }
        $snapshotService = new class ($snapshot) {
            private $snapshot;
            public function __construct($snapshot)
            {
                $this->snapshot = $snapshot;
            }
            public function capture($hash, $handoff)
            {
                return(['ok' => true, 'snapshot' => $this->snapshot]);
            }
            public function observe($hash)
            {
                throw new Exception('builder refusal must not observe a dispatched commit');
            }
        };
        $authority = new class {
            public function prepare($path, $hash, $additions, $deletions, $addToBegin)
            {
                return(['ok' => true, 'changed' => true,
                    'candidate' => 'candidate-unconfirmed',
                    'original' => 'original-unconfirmed']);
            }
        };
        $adapter = $this->recoveryTestAdapter(['wp:' . $localId]);
        $adapter->candidateFenceReady = true;
        $adapter->daemonCap = 2048;
        $adapter->scalarSequence = [[
            'local_id' => $localId, 'recovery_marker' => '', 'recovery_ack' => '']];
        $adapter->terminalCleanupResidualPrefixes = [['ea']];
        $adapter->ledgerReadFailureAt = 4;
        $result = RetrackersRecoveryCoordinator::run(
            $hash,
            'alice',
            $handoff,
            '0',
            $localId,
            $adapter,
            $authority,
            $snapshotService,
            null,
            '/configured/php',
        );
        $this->assertTrue(
            $result === false
            && $adapter->recoveryFailure() === 'terminal-cleanup-unconfirmed'
            && count($adapter->releaseCallbacks) === 1
            && count($adapter->terminalCleanupCallbacks) === 2
            && $adapter->phaseArmCalls === [] && $adapter->oldCommitCalls === [],
            'run reports cleanup uncertainty instead of a fully handled builder refusal',
        );
    }

    public function testTask4OriginalHandoffDisposalDecisionIsBoundedAndOneShot()
    {
        $this->installRtorrentQuoteDouble();
        if (!method_exists('RetrackersRecoveryCoordinator', 'disposeOriginalHandoff')) {
            $this->assertTrue(
                false,
                'Task 4 exposes a bounded original-handoff disposal decision before any hold',
            );
            return;
        }
        $tx = str_repeat('7', 32);
        $hash = str_repeat('A', 40);
        $localId = str_repeat('B', 40);
        $handoff = 'v1:original:0:' . $localId . ':' . str_repeat('c', 64);
        $owned = ['local_id' => $localId, 'recovery_marker' => $handoff,
            'recovery_ack' => $handoff];
        $sameEmpty = ['local_id' => $localId,
            'recovery_marker' => '', 'recovery_ack' => ''];
        $cases = [
            'released clean' => [[], [], [$sameEmpty], [],
                'released-clean', null, 1, false],
            'quarantined clean' => [['RETRACKERS_HANDOFF_CHANGED'], [],
                [], [], 'quarantined-clean', null, 1, false],
            'release pending' => [[false], [], [$owned], [],
                'hold-release', 'handoff-release-pending', 0, true],
            'cleanup pending' => [[], [false], [$sameEmpty], [false],
                'hold-cleanup', 'terminal-cleanup-pending', 1, true],
            'cleanup suffix unconfirmed' => [[], [], [$sameEmpty], [false],
                'terminal-unconfirmed', 'terminal-cleanup-unconfirmed', 2, false],
        ];
        foreach ($cases as $name => $case) {
            $keys = $name === 'cleanup suffix unconfirmed'
                ? ['ea:' . $tx] : ['wa:' . $tx];
            $adapter = $this->recoveryTestAdapter($keys, $case[2]);
            $adapter->releaseResults = $case[0];
            $adapter->terminalCleanupResults = $case[1];
            $adapter->terminalCleanupApply = $case[3];
            if ($name === 'cleanup suffix unconfirmed') {
                $adapter->ledgerReadFailureAt = 2;
            }
            $failure = null;
            $result = RetrackersRecoveryCoordinator::disposeOriginalHandoff(
                $tx,
                $hash,
                $handoff,
                $localId,
                $adapter,
                $failure,
            );
            $this->assertTrue(
                $result === $case[4] && $failure === $case[5]
                && count($adapter->releaseCallbacks) === 1
                && count($adapter->terminalCleanupCallbacks) === $case[6]
                && (in_array('wa:' . $tx, $adapter->ledgerKeys, true) === $case[7]),
                $name . ' is a bounded one-shot disposal decision',
            );
        }
    }

    public function testTask4RunDisposesEveryReachablePreFenceFailure()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('FileUtil', false)) {
            require_once(__DIR__ . '/../../../php/util.php');
        }
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('0');
        $localId = $snapshot['scalar']['local_id'];
        $handoff = $snapshot['scalar']['recovery_marker'];
        $cases = [
            'snapshot' => 'initial-transport',
            'prepare' => 'source-hash-mismatch',
            'stage' => 'stage-input-invalid',
            'preflight' => 'procfd-preflight-failed',
            'fence' => 'candidate-fence-not-implemented',
        ];
        foreach ($cases as $kind => $expectedFailure) {
            $snapshotService = new class ($snapshot, $kind) {
                private $snapshot;
                private $kind;
                public function __construct($snapshot, $kind)
                {
                    $this->snapshot = $snapshot;
                    $this->kind = $kind;
                }
                public function capture($hash, $handoff)
                {
                    return($this->kind === 'snapshot'
                        ? ['ok' => false, 'failure' => 'initial-transport']
                        : ['ok' => true, 'snapshot' => $this->snapshot]);
                }
                public function observe($hash)
                {
                    throw new Exception('pre-fence refusal must not observe a commit');
                }
            };
            $authority = new class ($kind) {
                private $kind;
                public function __construct($kind)
                {
                    $this->kind = $kind;
                }
                public function prepare($path, $hash, $additions, $deletions, $addToBegin)
                {
                    if ($this->kind === 'prepare') {
                        return(['ok' => false, 'reason' => 'source-hash-mismatch']);
                    }
                    if ($this->kind === 'stage') {
                        return(['ok' => true, 'changed' => true,
                            'candidate' => [], 'original' => 'original-stage']);
                    }
                    return(['ok' => true, 'changed' => true,
                        'candidate' => 'candidate-' . $this->kind,
                        'original' => 'original-' . $this->kind,
                        'projection' => ['ok' => true, 'changed' => true,
                            'announce' => 'http://127.0.0.1:9/a?x=1,2',
                            'announce_list' => [
                                ['http://127.0.0.1:9/a?x=1,2'],
                                ['udp://127.0.0.1:9/b']]]]);
                }
            };
            $adapter = $this->recoveryTestAdapter(['wp:' . $localId]);
            if ($kind === 'preflight') {
                $adapter->preflightResult = false;
                $adapter->preflightFailure = 'procfd-preflight-failed';
            }
            $result = RetrackersRecoveryCoordinator::run(
                $hash,
                'alice',
                $handoff,
                '0',
                $localId,
                $adapter,
                $authority,
                $snapshotService,
                null,
                '/configured/php',
            );
            $methods = array_column($adapter->mutations, 'method');
            $objectWrites = array_filter($adapter->mutations, function ($mutation) {
                return($mutation['method'] === 'd.custom.set');
            });
            $closed = true;
            if ($kind === 'preflight' || $kind === 'fence') {
                $proofs = isset($adapter->preflightCalls[0])
                    ? $adapter->preflightCalls[0] : [];
                $closed = count($proofs) >= 2
                    && retrackersTestCapabilityIdentityClosed($proofs[0])
                    && retrackersTestCapabilityIdentityClosed($proofs[1]);
            }
            $this->assertTrue(
                $result === false
                && $adapter->recoveryFailure() === $expectedFailure
                && $adapter->recoveryEvents === ['release', 'cleanup']
                && count($adapter->releaseCallbacks) === 1
                && count($adapter->terminalCleanupCallbacks) === 1
                && $adapter->ledgerKeys === [] && $objectWrites === [] && $closed
                && $adapter->phaseArmCalls === [] && $adapter->oldCommitCalls === []
                && count(array_intersect(
                    $methods,
                    ['d.stop', 'd.close', 'd.erase', 'load.normal', 'load.start'],
                )) === 0,
                $kind . ' refusal releases and cleans the adopted original handoff',
            );
        }
    }

    public function testTask4RunRecordsOnlyClosedProducerFailureVocabulary()
    {
        $this->installRtorrentQuoteDouble();
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('0');
        $localId = $snapshot['scalar']['local_id'];
        $handoff = $snapshot['scalar']['recovery_marker'];
        $cases = [
            'snapshot closed reason' => ['snapshot', 'ownership-mismatch',
                'ownership-mismatch'],
            'snapshot arbitrary shaped reason' => ['snapshot', 'remote-secret-token',
                'initial-malformed'],
            'prepare closed reason' => ['prepare', 'candidate-too-large',
                'candidate-too-large'],
            'prepare duplicate-key reason' => ['prepare', 'source-duplicate-key',
                'source-duplicate-key'],
            'prepare arbitrary shaped reason' => ['prepare', 'remote-secret-token',
                'candidate-tracker-projection-failed'],
        ];
        foreach ($cases as $name => $case) {
            $snapshotService = new class ($snapshot, $case) {
                private $snapshot;
                private $case;
                public function __construct($snapshot, $case)
                {
                    $this->snapshot = $snapshot;
                    $this->case = $case;
                }
                public function capture($hash, $handoff)
                {
                    return($this->case[0] === 'snapshot'
                        ? ['ok' => false, 'failure' => $this->case[1]]
                        : ['ok' => true, 'snapshot' => $this->snapshot]);
                }
            };
            $authority = new class ($case) {
                private $case;
                public function __construct($case)
                {
                    $this->case = $case;
                }
                public function prepare($path, $hash, $additions, $deletions, $addToBegin)
                {
                    return(['ok' => false, 'reason' => $this->case[1]]);
                }
            };
            $adapter = $this->recoveryTestAdapter(['wp:' . $localId]);
            $result = RetrackersRecoveryCoordinator::run(
                $hash,
                'alice',
                $handoff,
                '0',
                $localId,
                $adapter,
                $authority,
                $snapshotService,
                null,
                '/configured/php',
            );
            $this->assertTrue(
                $result === false
                && $adapter->recoveryFailure() === $case[2]
                && $adapter->recoveryEvents === ['release', 'cleanup'],
                $name . ' is normalized through its producer-specific closed vocabulary',
            );
        }
    }

    public function testRunNormalizesShippedBinaryTrackerFlagsBeforeProjection()
    {
        $this->installRtorrentQuoteDouble();
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('0');
        $localId = $snapshot['scalar']['local_id'];
        $handoff = $snapshot['scalar']['recovery_marker'];
        $released = ['local_id' => $localId,
            'recovery_marker' => '', 'recovery_ack' => ''];
        foreach ([
            [0, false], [1, true], ['0', false], ['1', true],
            [false, false], [true, true], ['absent', false],
        ] as $case) {
            $snapshotService = new class ($snapshot) {
                private $snapshot;
                public function __construct($snapshot)
                {
                    $this->snapshot = $snapshot;
                }
                public function capture($hash, $handoff)
                {
                    return(['ok' => true, 'snapshot' => $this->snapshot]);
                }
            };
            $authority = new class {
                public $flags = [];
                public $groups = [];
                public function prepare($path, $hash, $additions, $deletions, $addToBegin)
                {
                    $this->flags[] = $addToBegin;
                    $this->groups[] = [$additions, $deletions];
                    return(['ok' => true, 'changed' => false,
                        'candidate' => null, 'original' => 'original']);
                }
            };
            $additions = [['http://127.0.0.1/b', 'udp://127.0.0.1/a'],
                ['http://127.0.0.1/z']];
            $deletions = ['remove-second', 'remove-first'];
            $config = (object) ['list' => $additions, 'todelete' => $deletions,
                'addToBegin' => $case[0], 'dontAddPrivate' => 0];
            if ($case[0] === 'absent') {
                unset($config->addToBegin, $config->dontAddPrivate);
            }
            $adapter = $this->recoveryTestAdapter(
                ['wp:' . $localId],
                [$released],
            );
            $result = RetrackersRecoveryCoordinator::run(
                $hash,
                'alice',
                $handoff,
                '0',
                $localId,
                $adapter,
                $authority,
                $snapshotService,
                $config,
                '/configured/php',
            );
            $this->assertTrue(
                $result === true && $authority->flags === [$case[1]]
                && $authority->groups === [[$additions, $deletions]]
                && count($adapter->releaseCallbacks) === 1
                && count($adapter->terminalCleanupCallbacks) === 1,
                'run normalizes shipped addToBegin ' . var_export($case[0], true)
                . ' to one exact boolean without bypassing safe no-change release',
            );
        }

        foreach (['addToBegin', 'dontAddPrivate'] as $property) {
            foreach ([2, -1, 'yes', '', null, '01', ' 0', 0.0, 1.0, [], new stdClass()] as $invalid) {
                $snapshotService = new class ($snapshot) {
                    private $snapshot;
                    public function __construct($snapshot)
                    {
                        $this->snapshot = $snapshot;
                    }
                    public function capture($hash, $handoff)
                    {
                        return(['ok' => true, 'snapshot' => $this->snapshot]);
                    }
                };
                $authority = new class {
                    public $calls = 0;
                    public function prepare($path, $hash, $additions, $deletions, $addToBegin)
                    {
                        $this->calls++;
                        return(['ok' => true, 'changed' => false]);
                    }
                };
                $config = (object) ['list' => [], 'todelete' => [],
                    'addToBegin' => false, 'dontAddPrivate' => false];
                $config->{$property} = $invalid;
                $adapter = $this->recoveryTestAdapter(
                    ['wp:' . $localId],
                    [$released],
                );
                $result = RetrackersRecoveryCoordinator::run(
                    $hash,
                    'alice',
                    $handoff,
                    '0',
                    $localId,
                    $adapter,
                    $authority,
                    $snapshotService,
                    $config,
                    '/configured/php',
                );
                $this->assertTrue(
                    $result === false && $authority->calls === 0
                    && $adapter->recoveryFailure() === 'runtime-value-unrepresentable'
                    && count($adapter->releaseCallbacks) === 1
                    && count($adapter->terminalCleanupCallbacks) === 1,
                    'an unsupported ' . $property . ' value is classified after adoption and released safely',
                );
            }
        }
    }

    public function testRunReleasesAuthenticatedPrivateAndMetaNameExclusionsWithoutPreparing()
    {
        $this->installRtorrentQuoteDouble();
        $hash = str_repeat('A', 40);
        $base = $this->task4Snapshot('0');
        $cases = [
            'private excluded by integer one' => ['1', 1, 'ordinary', true],
            'private excluded by string one' => ['1', '1', 'ordinary', true],
            'private excluded by boolean true' => ['1', true, 'ordinary', true],
            'private allowed by integer zero' => ['1', 0, 'ordinary', false],
            'private allowed by string zero' => ['1', '0', 'ordinary', false],
            'private allowed by boolean false' => ['1', false, 'ordinary', false],
            'exact meta name excluded' => ['0', 0, $hash . '.meta', true],
            'non-exact meta name allowed' => ['0', 0, strtolower($hash) . '.meta', false],
            'uppercase suffix allowed' => ['0', 0, $hash . '.META', false],
            'extra prefix allowed' => ['0', 0, 'x' . $hash . '.meta', false],
            'extra suffix allowed' => ['0', 0, $hash . '.meta.extra', false],
        ];
        foreach ($cases as $name => $case) {
            $snapshot = $base;
            $snapshot['scalar']['is_private'] = $case[0];
            $snapshot['scalar']['name'] = $case[2];
            $localId = $snapshot['scalar']['local_id'];
            $handoff = $snapshot['scalar']['recovery_marker'];
            $released = ['local_id' => $localId,
                'recovery_marker' => '', 'recovery_ack' => ''];
            $snapshotService = new class ($snapshot) {
                private $snapshot;
                public function __construct($snapshot)
                {
                    $this->snapshot = $snapshot;
                }
                public function capture($hash, $handoff)
                {
                    return(['ok' => true, 'snapshot' => $this->snapshot]);
                }
            };
            $authority = new class {
                public $calls = 0;
                public function prepare($path, $hash, $additions, $deletions, $addToBegin)
                {
                    $this->calls++;
                    return(['ok' => true, 'changed' => false,
                        'candidate' => null, 'original' => 'original']);
                }
            };
            $config = (object) ['list' => [], 'todelete' => [],
                'addToBegin' => 0, 'dontAddPrivate' => $case[1]];
            $adapter = $this->recoveryTestAdapter(
                ['wp:' . $localId],
                [$released],
            );
            $result = RetrackersRecoveryCoordinator::run(
                $hash,
                'alice',
                $handoff,
                '0',
                $localId,
                $adapter,
                $authority,
                $snapshotService,
                $config,
                '/configured/php',
            );
            $this->assertTrue(
                $result === true
                && $authority->calls === ($case[3] ? 0 : 1)
                && count($adapter->preflightCalls) === 0
                && count($adapter->phaseArmCalls) === 0
                && count($adapter->oldCommitCalls) === 0
                && count($adapter->loadCallbacks) === 0
                && count($adapter->releaseCallbacks) === 1
                && count($adapter->terminalCleanupCallbacks) === 1,
                $name . ' uses authenticated no-change release before preparation or mutation',
            );
        }
    }

    public function testRunCandidateSuccessUsesOneExactWholeTransactionOrder()
    {
        $run = $this->runWholeTransactionFixture('candidate');
        $expected = [
            'collision-check/adopt',
            'stable-capture',
            'eligibility',
            'prepare',
            'anonymous-stage',
            'daemon-preflight',
            'seal-complete-post-erase-obligation',
            'old-arm',
            'old-commit',
            'fresh-old-observation',
            'candidate-arm',
            'candidate-dispatch',
            'fresh-candidate-observation-confirmed',
            'conditional-release-ack',
            'conditional-release-marker',
            'terminal-capability-cleanup',
        ];
        $adapter = $run['adapter'];
        $this->assertTrue(
            $run['result'] === true && $run['trace'] === $expected
            && $adapter->sealedBeforeOldArm && $adapter->usedOnlySealedCallbacks
            && $adapter->releaseOrderValid && $adapter->terminalOrderValid
            && $adapter->recoveryFailure() === null && $adapter->ledgerKeys === []
            && $run['snapshot_service']->observations === 2
            && array_column($adapter->phaseArmCalls, 0) === ['ea', 'la']
            && count($adapter->oldCommitCalls) === 1
            && count($adapter->loadCallbacks) === 1
            && count($adapter->cleanupCallbacks) === 0
            && count(array_filter($adapter->phaseArmCalls, function ($call) {
                return($call[0] === 'ra');
            })) === 0,
            'candidate confirmation completes one sealed transaction with no cleanup rollback or third load',
        );
    }

    public function testRunPartialCandidateUsesOneCleanupAndRollbackOrder()
    {
        $run = $this->runWholeTransactionFixture('partial');
        $expected = [
            'collision-check/adopt',
            'stable-capture',
            'eligibility',
            'prepare',
            'anonymous-stage',
            'daemon-preflight',
            'seal-complete-post-erase-obligation',
            'old-arm',
            'old-commit',
            'fresh-old-observation',
            'candidate-arm',
            'candidate-dispatch',
            'fresh-candidate-observation-partial',
            'exact-owned-candidate-cleanup',
            'rollback-arm',
            'rollback-dispatch',
            'fresh-rollback-observation-confirmed',
            'conditional-release-ack',
            'conditional-release-marker',
            'terminal-capability-cleanup',
        ];
        $adapter = $run['adapter'];
        $this->assertTrue(
            $run['result'] === true && $run['trace'] === $expected
            && $adapter->sealedBeforeOldArm && $adapter->usedOnlySealedCallbacks
            && $adapter->releaseOrderValid && $adapter->terminalOrderValid
            && $adapter->recoveryFailure() === null && $adapter->ledgerKeys === []
            && $run['snapshot_service']->observations === 4
            && array_column($adapter->phaseArmCalls, 0) === ['ea', 'la', 'ca', 'ra']
            && count($adapter->oldCommitCalls) === 1
            && count($adapter->loadCallbacks) === 2
            && count($adapter->cleanupCallbacks) === 1
            && count(array_filter($adapter->phaseArmCalls, function ($call) {
                return($call[0] === 'la');
            })) === 1
            && count(array_filter($adapter->phaseArmCalls, function ($call) {
                return($call[0] === 'ra');
            })) === 1,
            'partial candidate performs one sealed owned cleanup and one rollback without retry or third load',
        );
    }

    public function testTask4NoChangeSucceedsOnlyAfterReleasedAndCleanHandoff()
    {
        $this->installRtorrentQuoteDouble();
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('0');
        $localId = $snapshot['scalar']['local_id'];
        $handoff = $snapshot['scalar']['recovery_marker'];
        $sameEmpty = ['local_id' => $localId,
            'recovery_marker' => '', 'recovery_ack' => ''];
        $cases = [
            'released clean' => [[], [$sameEmpty], null, true, null,
                [], 1],
            'changed clean' => [['RETRACKERS_HANDOFF_CHANGED'], [], null,
                false, 'handoff-release-changed', [], 1],
            'cleanup suffix unconfirmed' => [[], [$sameEmpty], 4, false,
                'terminal-cleanup-unconfirmed', [['ea']], 2],
        ];
        foreach ($cases as $name => $case) {
            $snapshotService = new class ($snapshot) {
                private $snapshot;
                public function __construct($snapshot)
                {
                    $this->snapshot = $snapshot;
                }
                public function capture($hash, $handoff)
                {
                    return(['ok' => true, 'snapshot' => $this->snapshot]);
                }
            };
            $authority = new class {
                public function prepare($path, $hash, $additions, $deletions, $addToBegin)
                {
                    return(['ok' => true, 'changed' => false,
                        'candidate' => null, 'original' => 'original']);
                }
            };
            $adapter = $this->recoveryTestAdapter(['wp:' . $localId]);
            $adapter->releaseResults = $case[0];
            $adapter->scalarSequence = $case[1];
            $adapter->ledgerReadFailureAt = $case[2];
            $adapter->terminalCleanupResidualPrefixes = $case[5];
            $result = RetrackersRecoveryCoordinator::run(
                $hash,
                'alice',
                $handoff,
                '0',
                $localId,
                $adapter,
                $authority,
                $snapshotService,
                null,
                '/configured/php',
            );
            $objectWrites = array_filter($adapter->mutations, function ($mutation) {
                return($mutation['method'] === 'd.custom.set');
            });
            $this->assertTrue(
                $result === $case[3]
                && $adapter->recoveryFailure() === $case[4]
                && $adapter->recoveryEvents === array_merge(
                    ['release'],
                    array_fill(0, $case[6], 'cleanup'),
                )
                && count($adapter->releaseCallbacks) === 1
                && count($adapter->terminalCleanupCallbacks) === $case[6]
                && $objectWrites === [] && $adapter->phaseArmCalls === []
                && $adapter->oldCommitCalls === [],
                $name . ' follows the typed no-change terminalization matrix',
            );
        }
    }

    public function testTask4OnlyExactUnsupportedFenceMayDisposeBeforeArm()
    {
        if (!method_exists('RetrackersRecoveryCoordinator', 'preFenceFailureAction')) {
            $this->assertTrue(
                false,
                'Task 4 exposes the bounded exact-fence disposal decision',
            );
            return;
        }
        $this->assertTrue(
            RetrackersRecoveryCoordinator::preFenceFailureAction(
                'candidate-fence-not-implemented',
            ) === 'dispose'
            && RetrackersRecoveryCoordinator::preFenceFailureAction(
                'load-fence-pending',
            ) === 'hold'
            && RetrackersRecoveryCoordinator::preFenceFailureAction(
                'transport-failed',
            ) === 'hold',
            'exact local unsupported fence disposes while uncertain fence state holds',
        );
    }

    public function testNativeWorkerFirstCommandSetsTheCapturedMultifileRoot()
    {
        $this->installRtorrentQuoteDouble();
        $snapshot = $this->task4Snapshot();
        $snapshot['scalar']['directory_base'] = '/data/torrents/multi, file';
        $failure = null;
        $commands = RetrackersPostEraseObligation::nativeWorkerCommands($snapshot, $failure);

        $this->assertSame(null, $failure, 'the captured directory is representable');
        $this->assertSame(
            'd.directory_base.set="/data/torrents/multi, file"',
            $commands[0] ?? null,
            'the first native worker command sets the captured multi-file root directly',
        );
    }

    public function testTask5OmittingAnyBaselineCreationFieldBreaksExactCandidateAndRollbackPlans()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('RetrackersPostEraseObligation', false)) {
            $this->assertTrue(
                false,
                'Task 5 builds the complete candidate and rollback obligation before old erase',
            );
            return;
        }
        $created = $this->anonymousStage('candidate-task5-plan', 'original-task5-plan');
        if ($created === false || !($created['stage'] instanceof RetrackersAnonymousStage)) {
            return;
        }
        $tx = str_repeat('1', 32);
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('1');
        $projection = [
            'ok' => true,
            'changed' => true,
            'announce' => 'http://127.0.0.1:9/a?x=1,2',
            'announce_list' => [
                ['http://127.0.0.1:9/a?x=1,2'],
                ['udp://127.0.0.1:9/b'],
            ],
        ];
        $failure = null;
        $obligation = RetrackersPostEraseObligation::build(
            $tx,
            $hash,
            $created['stage'],
            $snapshot,
            $projection,
            16 * 1024 * 1024,
            $failure,
        );
        $this->assertTrue(
            $obligation instanceof RetrackersPostEraseObligation && $failure === null,
            'Task 5 builds the complete candidate and rollback obligation before old erase',
        );
        if (!($obligation instanceof RetrackersPostEraseObligation)) {
            $created['stage']->abortBeforeArm();
            $this->removeTree($created['root']);
            return;
        }
        $candidate = array_values(array_filter(
            $obligation->candidate()->creationCommands(),
            function ($command) {
                return(strpos($command, 't.multicall=') !== 0);
            },
        ));
        $rollback = array_values(array_filter(
            $obligation->rollback()->creationCommands(),
            function ($command) {
                return(strpos($command, 't.multicall=') !== 0);
            },
        ));
        $expectedCandidate = [
            'd.custom.set=retrackers-recovery,"v1:candidate-claim:' . $tx . '"',
            'd.custom.set=retrackers-recovery-ack,""',
            'd.custom.set="awkward,key","line' . "\n" . 'quoted\\"slash\\\\"',
            'd.custom.set="present-empty",""',
            'd.directory_base.set="/data/with,comma"',
            'd.tied_to_file.set=""',
            'd.loaded_file.set=""',
            'd.custom1.set="label"',
            'd.custom2.set=""',
            'd.custom3.set="category"',
            'd.custom4.set="state"',
            'd.custom5.set="fifth"',
            'd.priority.set="2"',
            'd.throttle_name.set="slow"',
        ];
        $expectedRollback = $expectedCandidate;
        $expectedRollback[0] = 'd.custom.set=retrackers-recovery,"v1:rollback-claim:' . $tx . '"';
        $this->assertEquals(
            $expectedCandidate,
            array_slice($candidate, 0, count($expectedCandidate)),
            'omitting any candidate baseline field loses frozen state before the replacement hook',
        );
        $this->assertEquals(
            $expectedRollback,
            array_slice($rollback, 0, count($expectedRollback)),
            'omitting any rollback baseline field loses the byte-identical source restoration state',
        );

        $newTracker = 'http://127.0.0.1:9/new';
        $projection['announce_list'][] = [$newTracker];
        $suppressed = RetrackersPostEraseObligation::build(
            $tx,
            $hash,
            $created['stage'],
            $snapshot,
            $projection,
            16 * 1024 * 1024,
            $failure,
            (object) ['suppress' => 1, 'tosuppress' => ['127.0.0.1:9/']],
            'fixture',
        );
        $this->assertTrue($suppressed instanceof RetrackersPostEraseObligation && $failure === null);
        if ($suppressed instanceof RetrackersPostEraseObligation) {
            $commands = $suppressed->candidate()->creationCommands();
            $key = 'retrackers-suppressed-' . hash('sha256', 'fixture');
            $this->assertTrue(
                in_array('d.custom.set="' . $key . '","' . $newTracker . ' "', $commands, true),
                'the non-native candidate owns only the newly suppressed URL',
            );
            $flags = array_values(array_filter($commands, static function ($command) {
                return(strpos($command, 't.multicall=') === 0);
            }));
            $this->assertTrue(strpos(implode("\n", $flags), 'udp://127.0.0.1:9/b') !== false
                && count(array_filter($flags, static function ($command) use ($newTracker) {
                    return(strpos($command, $newTracker) !== false && strpos($command, 't.disable=') !== false);
                })) === 1, 'the non-native load plans tracker flags after applying the literal policy');
            $this->assertSame(
                $obligation->rollback()->creationCommands(),
                $suppressed->rollback()->creationCommands(),
                'the original rollback plan stays byte-identical',
            );
        }
        $created['stage']->abortBeforeArm();
        $this->removeTree($created['root']);
    }

    public function testTask5MissingReservedOrUnsortedGenericKeysCannotEnterCreationPlans()
    {
        $snapshot = $this->task4Snapshot('1');
        $snapshot['generic_map'] = [
            ['name' => 'z-key', 'value' => 'z'],
            ['name' => 'retrackers-recovery-ack',
                'value' => $snapshot['scalar']['recovery_ack']],
            ['name' => 'A-key', 'value' => 'A'],
            ['name' => 'retrackers-recovery',
                'value' => $snapshot['scalar']['recovery_marker']],
            ['name' => 'a-key', 'value' => 'a'],
        ];
        $fixture = $this->task5ObligationFixture($snapshot);
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)) {
            $this->assertTrue(
                false,
                'generic keys are decoded-byte sorted while both reserved source keys are proved and replaced',
            );
            $this->closeTask5Fixture($fixture);
            return;
        }
        $commands = $fixture['obligation']->candidate()->creationCommands();
        $generic = array_values(array_filter($commands, function ($command) {
            return(strpos($command, 'd.custom.set="') === 0);
        }));
        $this->assertEquals(
            [
                'd.custom.set="A-key","A"',
                'd.custom.set="a-key","a"',
                'd.custom.set="z-key","z"',
            ],
            $generic,
            'unsorted input cannot reorder generic creation or copy either reserved marker key',
        );
        $missing = $snapshot;
        array_splice($missing['generic_map'], 1, 1);
        $missingFixture = $this->task5ObligationFixture($missing);
        $this->assertTrue(
            is_array($missingFixture) && $missingFixture['obligation'] === false
            && $missingFixture['failure'] === 'runtime-value-unrepresentable',
            'missing reserved source keys cannot silently become a smaller candidate map',
        );
        $this->closeTask5Fixture($missingFixture);
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5ClaimAssertionAndReadyOrderCannotBeMovedOrMadeVacuous()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)) {
            $this->assertTrue(
                false,
                'claim is first, exact topology assertion is penultimate, and ready is last',
            );
            $this->closeTask5Fixture($fixture);
            return;
        }
        $commands = $fixture['obligation']->candidate()->creationCommands();
        $count = count($commands);
        $this->assertTrue(
            strpos($commands[0], 'v1:candidate-claim:') !== false
            && strpos($commands[$count - 2], 'math.cnt=') !== false
            && strpos($commands[$count - 2], 'd.custom_throw=') !== false
            && strpos($commands[$count - 1], 'v1:candidate-ready:') !== false,
            'claim is first, exact topology assertion is penultimate, and ready is last',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5CommandArgumentsRoundTripEmptyLfQuoteCommaAndBackslashOnce()
    {
        $snapshot = $this->task4Snapshot('0');
        $snapshot['scalar']['directory_base'] = "dir\nquote\"comma,slash\\";
        $snapshot['scalar']['custom1'] = '';
        $snapshot['generic_map'][] = ['name' => 'roundtrip',
            'value' => "line\nquote\"comma,slash\\"];
        $fixture = $this->task5ObligationFixture($snapshot);
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)) {
            $this->assertTrue(false, 'every accepted command value crosses one canonical quote boundary');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $commands = $fixture['obligation']->candidate()->creationCommands();
        $this->assertTrue(
            in_array('d.directory_base.set="dir' . "\n"
            . 'quote\\"comma,slash\\\\"', $commands, true)
            && in_array('d.custom1.set=""', $commands, true)
            && in_array('d.custom.set="roundtrip","line' . "\n"
                . 'quote\\"comma,slash\\\\"', $commands, true),
            'empty LF quote comma and backslash values retain exact decoded bytes after one quote layer',
        );
        $bad = $snapshot;
        $bad['scalar']['custom2'] = '$method-reference';
        $badFixture = $this->task5ObligationFixture($bad);
        $this->assertTrue(
            is_array($badFixture) && $badFixture['obligation'] === false
            && $badFixture['failure'] === 'runtime-value-unrepresentable',
            'a leading command-reference form is rejected before old mutation',
        );
        $this->closeTask5Fixture($badFixture);
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5CandidateTrackerProjectionCannotReuseDeletedOrDefaultNewUrls()
    {
        $snapshot = $this->task4Snapshot('0');
        $snapshot['family'] = 1;
        $snapshot['scalar']['trackers_use_udp'] = '0';
        $snapshot['tracker_topology'] = [
            ['group' => '0', 'url' => 'http://survive', 'type' => '1', 'extra' => '0'],
            ['group' => '1', 'url' => 'udp://delete', 'type' => '2', 'extra' => '0'],
            ['group' => '2', 'url' => 'dht://', 'type' => '3', 'extra' => '0'],
        ];
        $snapshot['tracker_enabled'] = [
            ['url' => 'dht://', 'multiplicity' => 1, 'state' => '1'],
            ['url' => 'http://survive', 'multiplicity' => 1, 'state' => '0'],
            ['url' => 'udp://delete', 'multiplicity' => 1, 'state' => '1'],
        ];
        $projection = ['ok' => true, 'changed' => true,
            'announce' => 'http://survive',
            'announce_list' => [
                ['https://new', 'http://survive'],
                ['udp://new', 'http://survive'],
            ]];
        $fixture = $this->task5ObligationFixture($snapshot, $projection);
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)
            || !method_exists($fixture['obligation']->candidate(), 'expectedTrackerState')) {
            $this->assertTrue(
                false,
                'candidate projection freezes surviving, new, deleted, duplicate, DHT and 0.9.8 UDP state',
            );
            $this->closeTask5Fixture($fixture);
            return;
        }
        $expected = [
            'topology' => [
                ['group' => '0', 'url' => 'http://survive', 'type' => '1', 'extra' => '0'],
                ['group' => '0', 'url' => 'https://new', 'type' => '1', 'extra' => '0'],
                ['group' => '1', 'url' => 'http://survive', 'type' => '1', 'extra' => '0'],
                ['group' => '1', 'url' => 'udp://new', 'type' => '2', 'extra' => '0'],
            ],
            'enabled' => [
                ['url' => 'http://survive', 'multiplicity' => 2, 'state' => '0'],
                ['url' => 'https://new', 'multiplicity' => 1, 'state' => '1'],
                ['url' => 'udp://new', 'multiplicity' => 1, 'state' => '0'],
            ],
            'dht_present' => true,
        ];
        $this->assertEquals(
            $expected,
            $fixture['obligation']->candidate()->expectedTrackerState(),
            'candidate projection freezes surviving, new, deleted, duplicate, DHT and 0.9.8 UDP state',
        );
        $largest = null;
        foreach ($fixture['obligation']->candidate()->validPrefixes() as $tuple) {
            $current = $fixture['obligation']->candidate()->cleanupPlanForTuple($tuple);
            if ($current instanceof RetrackersCandidateCleanupPlan
                && ($largest === null || $current->estimatedWireBytes()
                    > $largest->estimatedWireBytes())) {
                $largest = $current;
            }
        }
        $cleanupFailure = null;
        $callback = $largest instanceof RetrackersCandidateCleanupPlan
            ? $largest->materialize($cleanupFailure) : false;
        $this->assertTrue(
            $callback instanceof RetrackersCandidateCleanupCallback
            && $cleanupFailure === null && strlen($callback->wire())
                === $largest->estimatedWireBytes(),
            'a family-1 DHT prefix accepted at 128M materializes the exact preflighted cleanup wire',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5TopologyAssertionRejectsUnsupportedNormalizedMissingAndExtraRows()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)) {
            $this->assertTrue(false, 'the load assertion freezes complete tracker topology and enabled membership');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $commands = $fixture['obligation']->candidate()->creationCommands();
        $assertion = $commands[count($commands) - 2];
        $http = ['url' => 'http://127.0.0.1:9/a?x=1,2',
            'group' => '0', 'type' => '1', 'extra' => '0', 'enabled' => '0'];
        $udp = ['url' => 'udp://127.0.0.1:9/b',
            'group' => '1', 'type' => '2', 'extra' => '0', 'enabled' => '1'];
        $valid = [$http, $udp];
        $cases = [
            'exact tuple' => [$valid, true],
            'missing disabled row' => [[$udp], false],
            'extra row' => [[$http, $udp, $udp], false],
            'normalized type drift' => [[$http, array_merge(
                $udp,
                ['type' => '1'],
            )], false],
            'group drift' => [[$http, array_merge(
                $udp,
                ['group' => '0'],
            )], false],
            'extra-bit drift' => [[array_merge(
                $http,
                ['extra' => '1'],
            ), $udp], false],
            'enabled drift' => [[array_merge(
                $http,
                ['enabled' => '1'],
            ), $udp], false],
            'unexpected dht row' => [[$http, $udp, [
                'url' => 'dht://', 'group' => '2', 'type' => '3',
                'extra' => '0', 'enabled' => '1']], false],
        ];
        foreach ($cases as $name => $case) {
            $this->assertTrue(
                $this->task5EvaluateTrackerAssertion(
                    $assertion,
                    $case[0],
                ) === $case[1],
                $name . ' is decided by the generated daemon predicate, so a vacuous comparison retaining every command token fails',
            );
        }
        $sparseProjection = $fixture['projection'];
        $sparseProjection['announce_list'] = [
            1 => ['http://127.0.0.1:9/a?x=1,2']];
        $sparse = $this->task5ObligationFixture($fixture['snapshot'], $sparseProjection);
        $this->assertTrue(
            is_array($sparse) && $sparse['obligation'] === false
            && $sparse['failure'] === 'candidate-tracker-projection-failed',
            'a sparse or noncanonical announce-list group cannot become an unvalidated tracker group command',
        );
        $this->closeTask5Fixture($sparse);
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5CompleteEncodedLoadWireAcceptsExactLimitAndRejectsLimitPlusOne()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)
            || !method_exists($fixture['obligation']->candidate(), 'wire')
            || !method_exists($fixture['obligation']->candidate(), 'estimatedWireBytes')) {
            $this->assertTrue(false, 'the exact complete load wrapper wire is sealed and size checked before erase');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $plan = $fixture['obligation']->candidate();
        $cleanupLimit = 0;
        $largestCleanup = null;
        foreach ($plan->validPrefixes() as $tuple) {
            $cleanupPlan = $plan->cleanupPlanForTuple($tuple);
            if ($cleanupPlan instanceof RetrackersCandidateCleanupPlan
                && $cleanupPlan->estimatedWireBytes() > $cleanupLimit) {
                $cleanupLimit = $cleanupPlan->estimatedWireBytes();
                $largestCleanup = $cleanupPlan;
            }
        }
        $limit = max(
            strlen($plan->wire()),
            strlen($fixture['obligation']->rollback()->wire()),
            $cleanupLimit,
        );
        $this->assertTrue(
            strlen($plan->wire()) === $plan->estimatedWireBytes(),
            'the exact escaped XML wire length is measured from the same bytes later dispatched',
        );
        $cleanupFailure = null;
        $cleanupCallback = $largestCleanup instanceof RetrackersCandidateCleanupPlan
            ? $largestCleanup->materialize($cleanupFailure) : false;
        $this->assertTrue(
            $cleanupCallback instanceof RetrackersCandidateCleanupCallback
            && $cleanupFailure === null && strlen($cleanupCallback->wire()) === $cleanupLimit
            && $cleanupCallback->estimatedWireBytes() === $cleanupLimit,
            'the largest sealed cleanup plan materializes the exact complete XML length preflighted before erase',
        );
        $failure = null;
        $exact = RetrackersPostEraseObligation::build(
            str_repeat('2', 32),
            str_repeat('A', 40),
            $fixture['stage'],
            $fixture['snapshot'],
            $fixture['projection'],
            $limit,
            $failure,
        );
        $tooSmallFailure = null;
        $tooSmall = RetrackersPostEraseObligation::build(
            str_repeat('2', 32),
            str_repeat('A', 40),
            $fixture['stage'],
            $fixture['snapshot'],
            $fixture['projection'],
            $limit - 1,
            $tooSmallFailure,
        );
        $this->assertTrue(
            $exact instanceof RetrackersPostEraseObligation
            && $failure === null && $tooSmall === false
            && $tooSmallFailure === 'cleanup-request-too-large',
            'exact largest complete XML limit is accepted while cleanup limit plus one is rejected before old mutation',
        );
        $headroom = $this->task5PrefixHeadroomProbe();
        $parts = is_array($headroom) ? explode('|', $headroom['output']) : [];
        $this->assertTrue(
            is_array($headroom) && $headroom['status'] === 0
            && $headroom['error'] === '' && count($parts) === 4 && $parts[0] === '128M'
            && $parts[1] === 'false' && $parts[2] === 'prefix-builder-headroom'
            && (int) $parts[3] < 128 * 1024 * 1024,
            'a large finite prefix obligation refuses with explicit headroom before quadratic tuple materialisation or old mutation',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5CleanupPreflightRejectsTwentyFiveKBackslashPrefixBeforeErase()
    {
        $probe = $this->task5CleanupAmplificationProbe(25000);
        $result = is_array($probe) ? $probe['result'] : null;
        $this->assertTrue(
            is_array($probe) && $probe['status'] === 0
            && is_array($result) && $result['memory_limit'] === '128M'
            && $result['obligation'] === false
            && $result['obligation_failure'] === 'cleanup-request-too-large'
            && $result['cleanup_attempted'] === false
            && $result['original_readable'] === true
            && $result['peak'] < 128 * 1024 * 1024
            && $probe['error'] === '',
            'a 25000-byte backslash prefix is size-rejected before erase instead of losing rollback in post-erase cleanup',
        );
    }

    public function testTask5CleanupPreflightRejectsHundredKBackslashPrefixWithoutOom()
    {
        $probe = $this->task5CleanupAmplificationProbe(100000);
        $result = is_array($probe) ? $probe['result'] : null;
        $this->assertTrue(
            is_array($probe) && $probe['status'] === 0
            && is_array($result) && $result['memory_limit'] === '128M'
            && $result['obligation'] === false
            && $result['obligation_failure'] === 'cleanup-request-too-large'
            && $result['cleanup_attempted'] === false
            && $result['original_readable'] === true
            && $result['peak'] < 128 * 1024 * 1024
            && $probe['error'] === '',
            'a 100000-byte backslash prefix is rejected by a dry exact-size pass under 128M without OOM or rollback loss',
        );
    }

    public function testTask5AggregateCleanupWireHeadroomRejectsBeforeErase()
    {
        $probe = $this->task5CleanupAmplificationProbe(10000);
        $result = is_array($probe) ? $probe['result'] : null;
        $this->assertTrue(
            is_array($probe) && $probe['status'] === 0
            && is_array($result) && $result['memory_limit'] === '128M'
            && $result['obligation'] === false
            && $result['obligation_failure'] === 'cleanup-builder-headroom'
            && $result['cleanup_attempted'] === false
            && $result['original_readable'] === true
            && $result['peak'] < 128 * 1024 * 1024 && $probe['error'] === '',
            'all simultaneously retained exact cleanup wires plus the largest transient are headroom-rejected before erase',
        );
    }

    public function testTask5EveryEligibleCleanupPrefixStoresExactWireBeforeEraseAndDispatchesWithoutRebuild()
    {
        $fixture = $this->task5ObligationFixture();
        $candidate = is_array($fixture)
            && $fixture['obligation'] instanceof RetrackersPostEraseObligation
            ? $fixture['obligation']->candidate() : null;
        $prefixes = $candidate instanceof RetrackersLoadObligation
            ? $candidate->validPrefixes() : [];
        $callbacks = [];
        $allSealed = count($prefixes) > 0;
        foreach ($prefixes as $tuple) {
            $plan = $candidate->cleanupPlanForTuple($tuple);
            if (!($plan instanceof RetrackersCandidateCleanupPlan)
                || !method_exists($plan, 'callback')) {
                $allSealed = false;
                break;
            }
            $callback = $plan->callback();
            if (!($callback instanceof RetrackersCandidateCleanupCallback)
                || $callback->wire() === '' || strlen($callback->wire())
                    !== $plan->estimatedWireBytes()) {
                $allSealed = false;
                break;
            }
            $callbacks[] = $callback;
        }
        $this->assertTrue(
            $allSealed && count($callbacks) === count($prefixes),
            'every cleanup-eligible finite prefix owns its exact checked XML callback before old-generation mutation',
        );
        if (!$allSealed || count($callbacks) !== count($prefixes)) {
            $this->closeTask5Fixture($fixture);
            return;
        }
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $stored = $callbacks[0];
        $storedWire = $stored->wire();
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->cleanupCallbackResults = ['RETRACKERS_CANDIDATE_SKIPPED'];
        $adapter->cleanupReceiptSequence = [
            ['begin' => '0', 'done' => '0', 'exit' => '0']];
        $observer = new class ($this->task5PresentObservation($prefixes[0])) {
            private $observation;
            public function __construct($observation)
            {
                $this->observation = $observation;
            }
            public function observe($hash)
            {
                return($this->observation);
            }
        };
        $failure = null;
        $result = RetrackersRecoveryCoordinator::cleanupOwnedCandidate(
            $tx,
            $hash,
            $candidate,
            $prefixes[0],
            $adapter,
            $observer,
            $failure,
        );
        $this->assertTrue(
            $result === 'candidate-cleanup-skipped' && $failure === null
            && count($adapter->cleanupCallbacks) === 1
            && $adapter->cleanupCallbacks[0] === $stored
            && $adapter->cleanupCallbacks[0]->wire() === $storedWire,
            'post-erase cleanup dispatch consumes the identical prechecked stored XML callback without param or wire reconstruction',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5CleanupInterpreterRejectsEraseInPlaceOfCloseBeforeInnerCas()
    {
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $cb = 'cb:' . $tx;
        $ca = 'ca:' . $tx;
        $cd = 'cd:' . $tx;
        $cx = 'cx:' . $tx;
        $wa = 'wa:' . $tx;
        $callbacks = [];
        $tuples = [];
        foreach (['1', '0'] as $state) {
            $fixture = $this->task5ObligationFixture(
                $this->task4Snapshot($state),
            );
            $candidate = is_array($fixture)
                && $fixture['obligation'] instanceof RetrackersPostEraseObligation
                ? $fixture['obligation']->candidate() : null;
            $capability = is_array($fixture)
                ? $fixture['stage']->candidate()['capability'] : '';
            $tuples[$state] = $this->task5LiteralCleanupTuple($capability, $state);
            $plan = $candidate instanceof RetrackersLoadObligation
                ? $candidate->cleanupPlanForTuple($tuples[$state]) : false;
            $failure = null;
            $callbacks[$state] = $plan instanceof RetrackersCandidateCleanupPlan
                ? $plan->materialize($failure) : false;
            $this->closeTask5Fixture($fixture);
            unset($fixture, $candidate, $plan);
        }
        if (!($callbacks['1'] instanceof RetrackersCandidateCleanupCallback)
            || !($callbacks['0'] instanceof RetrackersCandidateCleanupCallback)) {
            $this->assertTrue(
                false,
                'the emitted cleanup callbacks are available to the independent semantic evaluator',
            );
            return;
        }

        $running = $this->task5EvaluateCleanupCallback(
            $callbacks['1'],
            $this->task5LiteralCleanupModel($tuples['1'], $tx),
        );
        $this->assertTrue(
            $running['result'] === 'RETRACKERS_CANDIDATE_ERASED'
            && $running['trace'] === ['outer-match', $cb, $ca . '-consume',
                'stop', 'close', 'inner-match', 'erase', $cd, $cx]
            && $running['model']['exists'] === false
            && isset($running['model']['ledger'][$wa], $running['model']['ledger'][$cb],
                $running['model']['ledger'][$cd], $running['model']['ledger'][$cx])
            && !isset($running['model']['ledger'][$ca]),
            'a running exact tuple executes outer CAS cb ca stop close inner CAS erase cd then terminal cx in order',
        );

        $stopped = $this->task5EvaluateCleanupCallback(
            $callbacks['0'],
            $this->task5LiteralCleanupModel($tuples['0'], $tx),
        );
        $this->assertTrue(
            $stopped['result'] === 'RETRACKERS_CANDIDATE_ERASED'
            && $stopped['trace'] === ['outer-match', $cb, $ca . '-consume',
                'close', 'inner-match', 'erase', $cd, $cx]
            && !in_array('stop', $stopped['trace'], true),
            'an already stopped exact tuple omits stop but still closes before inner CAS erase cd and cx',
        );

        $outerModel = $this->task5LiteralCleanupModel($tuples['1'], $tx);
        $outerModel['scalar']['custom1'] = 'concurrent-before-outer';
        $outer = $this->task5EvaluateCleanupCallback($callbacks['1'], $outerModel);
        $this->assertTrue(
            $outer['result'] === 'RETRACKERS_CANDIDATE_SKIPPED'
            && $outer['trace'] === ['outer-miss'] && $outer['model']['exists'] === true
            && isset($outer['model']['ledger'][$wa], $outer['model']['ledger'][$ca])
            && !isset($outer['model']['ledger'][$cb], $outer['model']['ledger'][$cd],
                $outer['model']['ledger'][$cx]),
            'an outer frozen-tuple mismatch writes no cleanup receipt and leaves the candidate untouched',
        );

        $trackerDrifts = [];
        $missing = $this->task5LiteralCleanupModel($tuples['1'], $tx);
        array_pop($missing['trackers']);
        $trackerDrifts[] = $missing;
        $extra = $this->task5LiteralCleanupModel($tuples['1'], $tx);
        $extra['trackers'][] = ['url' => 'https://foreign.invalid/announce',
            'group' => '2', 'type' => '1', 'extra' => '0', 'enabled' => '1'];
        $trackerDrifts[] = $extra;
        $duplicate = $this->task5LiteralCleanupModel($tuples['1'], $tx);
        $duplicate['trackers'][] = $duplicate['trackers'][0];
        $trackerDrifts[] = $duplicate;
        $enabled = $this->task5LiteralCleanupModel($tuples['1'], $tx);
        $enabled['trackers'][0]['enabled'] = '0';
        $trackerDrifts[] = $enabled;
        $dht = $this->task5LiteralCleanupModel($tuples['1'], $tx);
        $dht['trackers'][] = ['url' => 'dht://', 'group' => '0',
            'type' => '3', 'extra' => '0', 'enabled' => '1'];
        $trackerDrifts[] = $dht;
        $trackerFrozen = true;
        foreach ($trackerDrifts as $model) {
            $evaluated = $this->task5EvaluateCleanupCallback($callbacks['1'], $model);
            $trackerFrozen = $trackerFrozen
                && $evaluated['result'] === 'RETRACKERS_CANDIDATE_SKIPPED'
                && $evaluated['trace'] === ['outer-miss']
                && $evaluated['model']['exists'] === true
                && isset($evaluated['model']['ledger'][$wa],
                    $evaluated['model']['ledger'][$ca])
                && !isset($evaluated['model']['ledger'][$cb],
                    $evaluated['model']['ledger'][$cd],
                    $evaluated['model']['ledger'][$cx]);
        }
        $this->assertTrue(
            $trackerFrozen,
            'missing extra duplicate enabled-drift and unexpected-DHT rows all fail the outer frozen cleanup CAS',
        );

        $inner = $this->task5EvaluateCleanupCallback(
            $callbacks['1'],
            $this->task5LiteralCleanupModel($tuples['1'], $tx),
            ['custom1' => 'concurrent-before-inner'],
        );
        $this->assertTrue(
            $inner['result'] === 'RETRACKERS_CANDIDATE_QUIESCE_CHANGED'
            && $inner['trace'] === ['outer-match', $cb, $ca . '-consume',
                'stop', 'close', 'inner-miss', $cx]
            && $inner['model']['exists'] === true
            && isset($inner['model']['ledger'][$wa], $inner['model']['ledger'][$cb],
                $inner['model']['ledger'][$cx])
            && !isset($inner['model']['ledger'][$ca], $inner['model']['ledger'][$cd]),
            'a post-close frozen-tuple mismatch cannot erase or write cd and still reaches terminal cx',
        );
    }

    public function testTask5HardFenceOpensOnlyForACompleteImmutableObligationWithoutSending()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)) {
            $this->assertTrue(false, 'the hard fence opens only for both sealed load plans and finite prefixes');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $adapter = new class extends RetrackersWorkerRpcAdapter {
            public $sendCount = 0;
            protected function send($payload, $plan, &$failure = null, $historical = false)
            {
                $this->sendCount++;
                $failure = 'unexpected-send';
                return(false);
            }
        };
        $failure = null;
        $ready = $adapter->hasDurableCandidateFenceObligation(
            str_repeat('2', 32),
            $failure,
            $fixture['obligation'],
        );
        $this->assertTrue(
            $ready === true && $failure === null && $adapter->sendCount === 0,
            'the hard fence opens only for both sealed load plans and finite prefixes without sending',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5EveryPhaseArmIsOneAtomicWaFencedCallbackWithExactCapabilityWrite()
    {
        $this->installRtorrentQuoteDouble();
        $tx = str_repeat('3', 32);
        $expect = [
            'ea' => ['ea', 'eb', 'ed', 'ex'],
            'la' => ['la', 'lb', 'lf'],
            'ca' => ['ca', 'cb', 'cd', 'cx'],
            'ra' => ['ra', 'rb', 'rf'],
        ];
        foreach ($expect as $phase => $keys) {
            $callback = RetrackersRecoveryPhaseArmCallback::build($phase, $tx);
            if (!($callback instanceof RetrackersRecoveryPhaseArmCallback)) {
                $this->assertTrue(false, $phase . ' must be a supported one-shot phase arm');
                continue;
            }
            $grammar = implode("\n", $callback->params());
            $ok = strpos($grammar, 'wa:' . $tx) !== false
                && strpos($grammar, 'RETRACKERS_PHASE_ARMED') !== false
                && strpos($grammar, 'RETRACKERS_PHASE_CHANGED') !== false;
            foreach ($keys as $key) {
                $ok = $ok && strpos($grammar, $key . ':' . $tx) !== false;
            }
            if ($phase === 'la') {
                $ok = $ok && strpos($grammar, 'v1:candidate-ready:' . $tx . ',1') !== false;
            } elseif ($phase === 'ra') {
                $ok = $ok && strpos($grammar, 'v1:rollback-ready:' . $tx . ',1') !== false;
            }
            $this->assertTrue($ok, $phase
                . ' arm must reject every own phase key and atomically write its exact capability');
        }
    }

    public function testTask5LoadWrapperCannotUseLegacySchedulerOrRegisterAfterBeginOrLoad()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)) {
            $this->assertTrue(false, 'candidate and rollback wrappers use the canonical ordered scheduler grammar');
            $this->closeTask5Fixture($fixture);
            return;
        }
        foreach ([$fixture['obligation']->candidate(),
            $fixture['obligation']->rollback()] as $plan) {
            $fence = $plan->phase() === 'la' ? 'lf' : 'rf';
            $body = $plan->callback()->params()[2];
            $this->assertTextOrder(
                $body,
                [
                    '$schedule=', 'method.set_key=rr.receipts.v1,'
                        . ($plan->phase() === 'la' ? 'lb:' : 'rb:'),
                    'method.set_key=rr.receipts.v1,' . $plan->phase() . ':',
                    '$' . $plan->loadMethod() . '=', 'RETRACKERS_LOAD_DISPATCHED'],
                'a wrapper must register the exact schedule before begin, arm consumption and load',
            );
            $this->assertTrue(
                strpos(
                    $body,
                    'rr-' . $fence . '-' . str_repeat('2', 32),
                ) !== false
                && strpos($body, 'schedule2') === false
                && strpos($body, '\\"1\\"') !== false && strpos($body, '\\"0\\"') !== false,
                'a load wrapper cannot change the tx-specific fence schedule name emit schedule2 or use noncanonical first and interval values',
            );
        }
        $this->closeTask5Fixture($fixture);
        global $retrackersUpdateTestCommands;
        $old = $retrackersUpdateTestCommands;
        $retrackersUpdateTestCommands['schedule'] = 'schedule2';
        $retrackersUpdateTestCommands['schedule_remove'] = 'schedule_remove2';
        $legacy = $this->task5ObligationFixture();
        $retrackersUpdateTestCommands = $old;
        $legacyWire = is_array($legacy)
            && $legacy['obligation'] instanceof RetrackersPostEraseObligation
            ? $legacy['obligation']->candidate()->wire() . "\n"
                . $legacy['obligation']->rollback()->wire() : '';
        $this->assertTrue(
            $legacyWire !== ''
            && strpos($legacyWire, '$schedule=') !== false
            && strpos($legacyWire, 'schedule2') === false,
            'a legacy scheduler alias is canonicalized before any candidate or rollback wire is sealed',
        );
        $this->closeTask5Fixture($legacy);
    }

    public function testTask5ScheduleBuildFailureCannotDispatchCandidateLoad()
    {
        $this->installRtorrentQuoteDouble();
        global $retrackersUpdateTestCommands;
        $old = $retrackersUpdateTestCommands;
        $retrackersUpdateTestCommands['schedule'] = false;
        $fixture = $this->task5ObligationFixture();
        $retrackersUpdateTestCommands = $old;
        $this->assertTrue(
            is_array($fixture) && $fixture['obligation'] === false
            && $fixture['failure'] === 'scheduler-command-unsupported',
            'a scheduler resolution fault refuses the obligation before begin and load exist',
        );
        $this->closeTask5Fixture($fixture);
    }


    public function testReviewPostEventRuntimeTrackersRemainAuthoritative()
    {
        $fixture = $this->task5ObligationFixture();
        $tx = str_repeat('2', 32);
        foreach (['candidate', 'rollback'] as $kind) {
            $plan = $kind === 'candidate' ? $fixture['obligation']->candidate()
                : $fixture['obligation']->rollback();
            foreach (['http://post-event', 'dht://'] as $url) {
                $ready = $this->task5ReadyObservation($plan, $kind, $tx);
                unset($ready['snapshot']['dht_present']);
                $ready['snapshot']['tracker_topology'][] = ['group' => '2',
                    'url' => $url, 'type' => $url === 'dht://' ? '3' : '1', 'extra' => '1'];
                $ready['snapshot']['tracker_enabled'][] = ['url' => $url,
                    'multiplicity' => 1, 'state' => '1'];
                $class = $kind === 'candidate'
                    ? RetrackersRecoveryCoordinator::classifyCandidateObservation(
                        $tx,
                        str_repeat('A', 40),
                        $plan,
                        $ready,
                    )
                    : RetrackersRecoveryCoordinator::classifyRollbackObservation(
                        $tx,
                        str_repeat('A', 40),
                        $ready,
                    );
                $this->assertTrue(
                    $class === $kind . '-confirmed',
                    $kind . ' preserves an authenticated post-event extra ' . $url,
                );
                $claim = $ready;
                $claim['snapshot']['scalar']['hashing_failed'] = '1';
                $marker = 'v1:' . $kind . '-claim:' . $tx;
                $claim['snapshot']['scalar']['recovery_marker'] = $marker;
                $claim['snapshot']['scalar']['recovery_ack'] = '';
                foreach ($claim['snapshot']['generic_map'] as &$pair) {
                    if ($pair['name'] === 'retrackers-recovery') {
                        $pair['value'] = $marker;
                    }
                    if ($pair['name'] === 'retrackers-recovery-ack') {
                        $pair['value'] = '';
                    }
                }
                unset($pair);
                if ($kind === 'candidate') {
                    $this->assertTrue(
                        RetrackersRecoveryCoordinator::classifyCandidateObservation(
                            $tx,
                            str_repeat('A', 40),
                            $plan,
                            $claim,
                        ) !== 'candidate-partial',
                        'an extra post-event row cannot disappear from the partial-cleanup CAS tuple',
                    );
                }
            }
        }
        $this->closeTask5Fixture($fixture);
    }

    public function testReviewProductionRoutePollsAndRealShellPreservesEveryArgument()
    {
        $fixture = $this->runWholeTransactionFixture('candidate', function ($adapter) {
            $adapter->loadPhaseReceiptSequence = [false,
                ['begin' => '0', 'fence' => '0'], ['begin' => '1', 'fence' => '1']];
            array_unshift($adapter->scalarSequence, false);
            $adapter->ledgerReadFailureAt = 3;
        });
        $adapter = $fixture['adapter'];
        $this->assertTrue(
            $fixture['result'] === true
            && count($adapter->oldCommitCalls) === 1 && count($adapter->loadCallbacks) === 1
            && count($adapter->releaseCallbacks) === 1 && count($adapter->terminalCleanupCallbacks) === 1
            && $adapter->loadPhaseReceiptReads === 3 && $adapter->scalarReads === 2
            && $adapter->ledgerReadCount === 4,
            'the production run route survives delayed load release and cleanup reads without replay',
        );

        global $retrackersUpdateTestProfile;
        $root = $retrackersUpdateTestProfile . "/shell path ' , \\ fixture";
        mkdir($root, 0700);
        copy(__DIR__ . '/../../../plugins/retrackers/run.sh', $root . '/run.sh');
        // Some supported run.sh revisions intentionally discard stdout/stderr.
        // A file receipt tests argv independently of that logging policy.
        file_put_contents(
            $root . '/update.php',
            '<?php file_put_contents(' . var_export($root . '/argv.json', true)
            . ', json_encode($argv)); exit(23);',
        );
        symlink(PHP_BINARY, $root . "/php ' , \\ binary");
        $args = ["hash with ' , \\ spaces", '', 'v1:original:0:' . str_repeat('B', 40)];
        $process = proc_open(
            ['/bin/sh', $root . '/run.sh', $root . "/php ' , \\ binary",
                $args[0], $args[1], $args[2]],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertTrue(is_resource($process), 'the actual run.sh starts through its shell interpreter');
        if (is_resource($process)) {
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);
            $this->assertTrue(
                $status === 23 && $error === ''
                && json_decode(file_get_contents($root . '/argv.json'), true)
                    === array_merge(['./update.php'], $args),
                'the actual run.sh preserves empty and quoted argv and the worker exit status',
            );
        }
        $this->removeTree($root);
    }

    public function testNewConfiguredTrackersMustSurviveDaemonLoaderBeforeCandidatePreparation()
    {
        $this->loadTorrentRuntime();
        $pub = 'http://pub.tracker.invalid/announce';
        $info = $this->rawInfoFixture();
        $source = $this->metainfoWithRawInfo(
            $info,
            '8:announce' . strlen($pub) . ':' . $pub
            . '13:announce-listll' . strlen($pub) . ':' . $pub . 'ee',
        );
        $path = $this->metainfoFixturePath('configured-addition-admission.torrent');
        file_put_contents($path, $source);
        $snapshot = $this->task4Snapshot();
        $snapshot['tracker_topology'] = [['group' => '0', 'url' => $pub,
            'type' => '1', 'extra' => '0']];
        $snapshot['tracker_enabled'] = [['url' => $pub, 'multiplicity' => 1, 'state' => '1']];
        $cases = [
            'wss' => [['wss://configured-retracker.invalid/announce']],
            'empty' => [['']],
            'unsupported' => [['junk']],
            'normalization required' => [['http://configured-retracker.invalid/announce ']],
            'mixed supported and ignored' => [[
                'http://configured-retracker.invalid/announce', 'wss://configured-retracker.invalid/announce']],
        ];
        foreach ($cases as $name => $additions) {
            $result = (new RetrackersMetainfoAuthority())->prepare(
                $path,
                strtoupper(sha1($info)),
                $additions,
                [],
                false,
                $snapshot,
            );
            $this->assertTrue(
                $result['ok'] === false
                && $result['reason'] === 'candidate-tracker-projection-failed'
                && !isset($result['candidate']) && !isset($result['projection']) && file_get_contents($path) === $source,
                $name . ' configured addition refuses before any candidate or completion obligation',
            );
        }
    }

    public function testCapturedDaemonTrackerNormalizationPreservesForeignMetainfo()
    {
        $this->loadTorrentRuntime();
        $pub = 'http://pub.tracker.invalid/announce';
        $retracker = 'http://retracker.local.invalid/announce';
        $info = $this->rawInfoFixture();
        $b = function ($s) {
            return(strlen($s) . ':' . $s);
        };
        // Captured from the 2026-10-09 production-compiled 0.16.25 and stock
        // 0.9.8 daemons: ignored tiers consume no group, HTTP whitespace trims.
        $cases = [
            'wss' => ['wss://tracker.openwebtorrent.invalid', null],
            'empty' => ['', null],
            'junk' => ['junk', null],
            'space' => ['http://sp.tracker.invalid/announce ', 'http://sp.tracker.invalid/announce'],
        ];
        foreach ($cases as $name => $case) {
            $list = [[$pub], [$case[0]]];
            $source = $this->metainfoWithRawInfo(
                $info,
                '8:announce' . $b($pub) . '13:announce-listll' . $b($pub) . 'el' . $b($case[0]) . 'ee',
            );
            $path = $this->metainfoFixturePath('captured-loader-' . $name . '.torrent');
            file_put_contents($path, $source);
            $snapshot = $this->task4Snapshot();
            $snapshot['tracker_topology'] = [['group' => '0', 'url' => $pub,
                'type' => '1', 'extra' => '0']];
            $snapshot['tracker_enabled'] = [['url' => $pub, 'multiplicity' => 1, 'state' => '1']];
            if ($case[1] !== null) {
                $snapshot['tracker_topology'][] = ['group' => '1', 'url' => $case[1],
                    'type' => '1', 'extra' => '0'];
                $snapshot['tracker_enabled'][] = ['url' => $case[1], 'multiplicity' => 1, 'state' => '1'];
            }
            $result = (new RetrackersMetainfoAuthority())->prepare(
                $path,
                strtoupper(sha1($info)),
                [[$retracker]],
                [],
                false,
                $snapshot,
            );
            $this->assertTrue(
                $result['ok'] === true && $result['changed'] === true,
                $name . ' source prepares using the captured daemon topology',
            );
            if ($result['ok'] !== true) {
                continue;
            }
            $this->assertTrue(
                $result['original'] === $source && file_get_contents($path) === $source
                && $result['projection']['announce_list'] === array_merge($list, [[$retracker]])
                && strpos($result['candidate'], $b($case[0])) !== false
                && strpos($result['candidate'], '4:info' . $info) !== false,
                $name . ' keeps the foreign metainfo string and exact original/info bytes',
            );
            $fixture = $this->task5ObligationFixture($snapshot, $result['projection']);
            $this->assertTrue(
                $fixture['obligation'] instanceof RetrackersPostEraseObligation,
                $name . ' seals a complete candidate and rollback obligation',
            );
            if ($fixture['obligation'] instanceof RetrackersPostEraseObligation) {
                $expected = [['group' => '0', 'url' => $pub, 'type' => '1', 'extra' => '0']];
                if ($case[1] !== null) {
                    $expected[] = ['group' => '1', 'url' => $case[1], 'type' => '1', 'extra' => '0'];
                }
                $expected[] = ['group' => $case[1] === null ? '1' : '2',
                    'url' => $retracker, 'type' => '1', 'extra' => '0'];
                $this->assertEquals(
                    $expected,
                    $fixture['obligation']->candidate()->expectedTrackerState()['topology'],
                    $name . ' seals the loader-normalized candidate groups',
                );
            }
            $this->closeTask5Fixture($fixture);
        }
    }

    public function testReviewSourceAndResumeTopologyRefuseLossBeforeMutation()
    {
        if (!method_exists('RetrackersPostEraseObligation', 'sourceEligible')) {
            $this->assertTrue(false, 'source and resume topology have an executable pre-erase gate');
            return;
        }
        $this->loadTorrentRuntime();
        $b = function ($s) {
            return(strlen($s) . ':' . $s);
        };
        $info = $this->rawInfoFixture();
        $url = 'http://one';
        $projection = ['announce' => $url, 'announce_list' => [[$url]]];
        $snapshot = $this->task4Snapshot();
        $snapshot['tracker_topology'] = [['group' => '0', 'url' => $url,
            'type' => '1', 'extra' => '0']];
        $snapshot['tracker_enabled'] = [['url' => $url, 'multiplicity' => 1, 'state' => '1']];
        $envelope = '8:announce' . $b($url) . '13:announce-listll' . $b($url) . 'ee';
        $resume = '17:libtorrent_resumed8:trackersd' . $b($url);
        $cases = [
            'exact source' => [$snapshot, $envelope, '', true],
            'valid resume enabled' => [$snapshot, $envelope, $resume . 'd7:enabledi0eeee', true],
            'valid redundant resume extra' => [$snapshot, $envelope,
                $resume . 'd7:enabledi1e13:extra_trackeri1e5:groupi0eeee', true],
            'wrong resume enabled type' => [$snapshot, $envelope,
                $resume . 'd7:enabled1:0eee', false],
            'wrong resume enabled value' => [$snapshot, $envelope,
                $resume . 'd7:enabledi2eeee', false],
            'negative resume group' => [$snapshot, $envelope,
                $resume . 'd13:extra_trackeri1e5:groupi-1eeee', false],
            'extra without group' => [$snapshot, $envelope,
                $resume . 'd13:extra_trackeri1eeee', false],
            'list where tracker map belongs' => [$snapshot, $envelope,
                '17:libtorrent_resumed8:trackerslee', false],
            'list where resume map belongs' => [$snapshot, $envelope,
                '17:libtorrent_resumele', false],
            'resume non-source endpoint' => [$snapshot, $envelope,
                '17:libtorrent_resumed8:trackersd10:http://twod7:enabledi1eeee', false],
            'list wins over top announce' => [$snapshot,
                '8:announce10:http://two13:announce-listll' . $b($url) . 'ee', '', true],
            'empty and unsupported groups do not consume group numbers' => [$snapshot,
                '13:announce-listllel9:ftp://fooe l' . $b($url) . 'ee', '', true],
            'trimmed source matches daemon URL' => [$snapshot,
                '8:announce' . $b(" \t" . $url . "\r\n"), '', true],
        ];
        // Whitespace between bencode values is not legal; this spelling keeps
        // the intentionally empty / unsupported tiers readable in the fixture.
        $cases['empty and unsupported groups do not consume group numbers'][1]
            = str_replace(' ', '', $cases['empty and unsupported groups do not consume group numbers'][1]);
        $extra = $snapshot;
        $extra['tracker_topology'][0]['extra'] = '1';
        $cases['runtime extra is never erased'] = [$extra, $envelope, '', false];
        $drift = $snapshot;
        $drift['tracker_topology'][0]['group'] = '1';
        $cases['source group mismatch'] = [$drift, $envelope, '', false];
        $dht = $snapshot;
        $dht['tracker_topology'][] = ['group' => '1', 'url' => 'dht://', 'type' => '3', 'extra' => '0'];
        $dht['tracker_enabled'][] = ['url' => 'dht://', 'multiplicity' => 1, 'state' => '1'];
        $cases['one synthetic DHT row'] = [$dht, $envelope, '', true];
        $dht['tracker_topology'][1]['type'] = '1';
        $cases['wrong DHT type'] = [$dht, $envelope, '', false];
        foreach ($cases as $name => $case) {
            $bytes = 'd' . $case[1] . '4:info' . $info . $case[2] . 'e';
            $scan = (new RetrackersBencodeScanner())->scan($bytes, strtoupper(sha1($info)), true);
            $this->assertTrue($scan['ok'] === true, $name . ' fixture is valid canonical bencode');
            $failure = null;
            $result = RetrackersPostEraseObligation::sourceEligible(
                $case[0],
                $bytes,
                $scan,
                $projection,
                $failure,
            );
            $this->assertTrue(
                $result === $case[3]
                && $failure === ($case[3] ? null : 'runtime-tracker-topology-mismatch'),
                $name . ' has the exact pre-erase topology verdict',
            );
        }
    }

    public function testReviewLateReceiptsNeverRedispatchAndKnownOutcomesRetire()
    {
        $fixture = $this->task5ObligationFixture();
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $snapshot = $fixture['snapshot'];
        $observer = $this->task4Observer(array_fill(
            0,
            8,
            ['ok' => true, 'presence' => 'absent'],
        ));
        $lateReceipts = [false,
            ['begin' => '0', 'done' => '0', 'exit' => '0'],
            ['begin' => '1', 'done' => '0', 'exit' => '0'],
            ['begin' => '1', 'done' => '1', 'exit' => '1']];
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->oldCommitResult = false;
        $adapter->oldCommitReceiptSequence = $lateReceipts;
        $failure = null;
        $result = RetrackersRecoveryCoordinator::commitOldGeneration(
            $tx,
            $hash,
            $snapshot['scalar']['recovery_marker'],
            '1',
            $snapshot['scalar']['local_id'],
            $snapshot,
            $adapter,
            $failure,
            $observer,
            null,
            null,
            true,
        );
        $this->assertTrue(
            $result === true && $failure === null
            && $adapter->oldCommitReceiptReads === 4 && count($adapter->oldCommitCalls) === 1
            && count($adapter->phaseArmCalls) === 1,
            'a late old-commit receipt completes through reads, never another erase or arm',
        );

        foreach ([$fixture['obligation']->candidate(),
            $fixture['obligation']->rollback()] as $plan) {
            $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
            $adapter->loadCallbackResults = [false];
            $adapter->loadPhaseReceiptSequence = [false,
                ['begin' => '0', 'fence' => '0'],
                ['begin' => '1', 'fence' => '0'],
                ['begin' => '1', 'fence' => '1']];
            $result = RetrackersRecoveryCoordinator::dispatchLoadObligation(
                $tx,
                $plan,
                $adapter,
                $failure,
                true,
            );
            $this->assertTrue(
                $result === true && $failure === null
                && $adapter->loadPhaseReceiptReads === 4 && count($adapter->loadCallbacks) === 1
                && count($adapter->phaseArmCalls) === 1,
                $plan->phase() . ' awaits delayed begin and fence without a second arm or load',
            );
        }
        $candidate = $fixture['obligation']->candidate();
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->cleanupCallbackResults = [false];
        $adapter->cleanupReceiptSequence = $lateReceipts;
        $confirmedId = null;
        $result = RetrackersRecoveryCoordinator::cleanupOwnedCandidate(
            $tx,
            $hash,
            $candidate,
            $candidate->validPrefixes()[0],
            $adapter,
            $observer,
            $failure,
            $confirmedId,
            true,
        );
        $this->assertTrue(
            $result === 'candidate-cleanup-confirmed' && $failure === null
            && $adapter->cleanupReceiptReads === 4 && count($adapter->cleanupCallbacks) === 1
            && count($adapter->phaseArmCalls) === 1,
            'late cleanup completion is read-only and does not erase twice',
        );

        $marker = 'v1:candidate-ready:' . $tx;
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx], [
            ['local_id' => $hash, 'recovery_marker' => $marker, 'recovery_ack' => $marker],
            ['local_id' => $hash, 'recovery_marker' => '', 'recovery_ack' => '']]);
        $adapter->releaseResults = [false];
        $result = RetrackersRecoveryCoordinator::releaseSurvivingHandoff(
            $tx,
            $hash,
            $marker,
            $hash,
            $adapter,
            $failure,
            true,
        );
        $this->assertTrue(
            $result === 'released' && $failure === null
            && $adapter->scalarReads === 2 && count($adapter->releaseCallbacks) === 1
            && $adapter->terminalCleanupCallbacks === [],
            'a delayed release is observed without retrying the write or cleaning a live lease',
        );

        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->terminalCleanupResults = [false];
        $adapter->ledgerReadSequence = [false, ['wa:' . $tx], []];
        $result = RetrackersRecoveryCoordinator::terminalCleanup($tx, $adapter, $failure, true);
        $this->assertTrue(
            $result === 'clean' && $failure === null
            && $adapter->ledgerReadCount === 3 && count($adapter->terminalCleanupCallbacks) === 1,
            'unknown and live-wa reads are polled without repeating the full cleanup callback',
        );
        $this->closeTask5Fixture($fixture);

        foreach (['quiesce-changed', 'partial-quiesce-ambiguous',
            'foreign-generation', 'commit-absent-ambiguous'] as $reason) {
            $fixture = $this->task5ObligationFixture();
            $adapter = $this->recoveryTestAdapter(['wa:' . $tx, 'eb:' . $tx, 'ex:' . $tx]);
            $candidate = $fixture['stage']->candidate();
            $original = $fixture['stage']->original();
            $result = RetrackersRecoveryCoordinator::handleCommitFailureBeforeArm(
                $reason,
                $tx,
                $hash,
                $snapshot['scalar']['recovery_marker'],
                $snapshot['scalar']['local_id'],
                $fixture['stage'],
                $adapter,
                $failure,
                true,
            );
            $this->assertTrue(
                $result === 'clean' && $failure === null
                && count($adapter->terminalCleanupCallbacks) === 1
                && $adapter->releaseCallbacks === [] && $adapter->loadCallbacks === []
                && $adapter->ledgerKeys === []
                && retrackersTestCapabilityIdentityClosed($candidate)
                && retrackersTestCapabilityIdentityClosed($original),
                $reason . ' is terminal quarantine, not an indefinite lease or a restart',
            );
            $this->closeTask5Fixture($fixture);
        }
    }

    public function testTask5LostArmReplyNeverAuthorizesDispatchFromLaterKeys()
    {
        if (!method_exists('RetrackersRecoveryCoordinator', 'armPostErasePhase')) {
            $this->assertTrue(false, 'lost post-erase arm replies have a sticky pending outcome');
            return;
        }
        $tx = str_repeat('4', 32);
        $cases = [
            'candidate absent' => ['la', [], false, 'load-arm-pending'],
            'candidate phase without capability' => [
                'la', ['la:' . $tx], false, 'load-arm-pending'],
            'candidate complete' => ['la', [
                'la:' . $tx, 'v1:candidate-ready:' . $tx], false, 'load-arm-pending'],
            'rollback phase without capability' => [
                'ra', ['ra:' . $tx], false, 'load-arm-pending'],
            'rollback complete' => ['ra', [
                'ra:' . $tx, 'v1:rollback-ready:' . $tx], false, 'load-arm-pending'],
            'cleanup complete' => ['ca', ['ca:' . $tx], false, 'cleanup-arm-pending'],
        ];
        foreach ($cases as $name => $case) {
            $keys = array_merge(['wa:' . $tx], $case[1]);
            $adapter = $this->recoveryTestAdapter($keys);
            $adapter->phaseArmResults = [false];
            $failure = null;
            $result = RetrackersRecoveryCoordinator::armPostErasePhase(
                $case[0],
                $tx,
                $adapter,
                $failure,
            );
            $this->assertTrue(
                $result === $case[2] && count($adapter->phaseArmCalls) === 1
                && $adapter->mutations === [] && $adapter->terminalCleanupCallbacks === []
                && $failure === $case[3],
                $name . ' lost arm reply stays pending despite later keys without retry revoke or cleanup',
            );
        }
    }

    public function testTask5LostWrapperReplyBeforeBeginStaysStickyAndNeverSecondLoads()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)
            || !method_exists('RetrackersRecoveryCoordinator', 'dispatchLoadObligation')) {
            $this->assertTrue(false, 'a lost wrapper reply with absent begin remains one-shot and sticky');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $tx = str_repeat('2', 32);
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->loadCallbackResults = [false];
        $adapter->loadPhaseReceiptSequence = [['begin' => '0', 'fence' => '0']];
        $failure = null;
        $result = RetrackersRecoveryCoordinator::dispatchLoadObligation(
            $tx,
            $fixture['obligation']->candidate(),
            $adapter,
            $failure,
        );
        $this->assertTrue(
            $result === false && $failure === 'load-dispatch-pending'
            && count($adapter->loadCallbacks) === 1 && $adapter->loadPhaseReceiptReads === 1
            && $adapter->terminalCleanupCallbacks === [],
            'a lost wrapper reply with absent begin keeps ownership and never dispatches a second load',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5BeginReceiptWaitsForExactFenceAndNoOrdinaryRpcIsABarrier()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)
            || !method_exists('RetrackersRecoveryCoordinator', 'dispatchLoadObligation')) {
            $this->assertTrue(false, 'begin without the matching fence remains a receipt-only wait');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $tx = str_repeat('2', 32);
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx, 'la:' . $tx]);
        $adapter->loadPhaseReceiptSequence = [
            ['begin' => '1', 'fence' => '0'],
            ['begin' => '1', 'fence' => '1'],
        ];
        $failure = null;
        $result = RetrackersRecoveryCoordinator::dispatchLoadObligation(
            $tx,
            $fixture['obligation']->candidate(),
            $adapter,
            $failure,
        );
        $this->assertTrue(
            $result === true && $failure === null
            && count($adapter->loadCallbacks) === 1 && $adapter->loadPhaseReceiptReads === 2
            && $adapter->scalarReads === 0 && $adapter->mutations === [],
            'begin without exact lf keeps polling only restricted receipts until lf and never uses an ordinary RPC as a barrier',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5UnknownFenceRetainsTheMatchingCapabilityAndNeverSecondLoads()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)
            || !method_exists('RetrackersRecoveryCoordinator', 'dispatchLoadObligation')) {
            $this->assertTrue(false, 'an unknown load fence keeps the matching procfd capability live');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $tx = str_repeat('2', 32);
        $proof = $fixture['stage']->candidate();
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx, 'la:' . $tx]);
        $adapter->loadPhaseReceiptSequence = [false];
        $failure = null;
        $result = RetrackersRecoveryCoordinator::dispatchLoadObligation(
            $tx,
            $fixture['obligation']->candidate(),
            $adapter,
            $failure,
        );
        $this->assertTrue(
            $result === false && $failure === 'load-fence-pending'
            && count($adapter->loadCallbacks) === 1
            && retrackersTestReadCapability($proof['capability']) === 'candidate-task5',
            'an unknown lf keeps the candidate handle readable and never dispatches another load',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testPostLoadIdentityUsesCapturedLocalIdAndBindsBothCleanupCasLayers()
    {
        $fixture = $this->task5ObligationFixture();
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        // Measured new-generation IDs, not torrent info hashes, from both supported daemons.
        foreach (['2D6C74304438302DD1DEB352A8C364798AD9775A',
            '2D6C74313031342DD2D7374057935D871D315E0A'] as $localId) {
            $ready = $this->task5ReadyObservation($fixture['obligation']->candidate(), 'candidate', $tx);
            $ready['snapshot']['scalar']['local_id'] = $localId;
            $this->assertTrue(
                RetrackersRecoveryCoordinator::classifyCandidateObservation(
                    $tx,
                    $hash,
                    $fixture['obligation']->candidate(),
                    $ready,
                ) === 'candidate-confirmed',
                'a captured native local-id authenticates ready without being equal to the info hash',
            );
            $rollback = $this->task5ReadyObservation($fixture['obligation']->rollback(), 'rollback', $tx);
            $rollback['snapshot']['scalar']['local_id'] = $localId;
            $this->assertTrue(
                RetrackersRecoveryCoordinator::classifyRollbackObservation(
                    $tx,
                    $hash,
                    $rollback,
                ) === 'rollback-confirmed',
                'rollback likewise accepts its newly allocated native local-id',
            );
            $tuple = $fixture['obligation']->candidate()->validPrefixes()[0];
            $tuple['scalar']['local_id'] = $localId;
            $this->assertTrue(
                RetrackersRecoveryCoordinator::classifyCandidateObservation(
                    $tx,
                    $hash,
                    $fixture['obligation']->candidate(),
                    $this->task5PresentObservation($tuple),
                ) === 'candidate-partial',
                'an exact creation prefix binds the observed native identity after the scheduler fence',
            );
            $plan = $fixture['obligation']->candidate()->cleanupPlanForTuple($tuple);
            $this->assertTrue(
                $plan instanceof RetrackersCandidateCleanupPlan && $plan->matches($tx, $hash, $tuple),
                'presealed cleanup can bind the fixed-width observed identity without changing any other tuple field',
            );
            if ($plan instanceof RetrackersCandidateCleanupPlan) {
                $params = $this->task5DecodeCleanupWire($plan->callback()->wire());
                $this->assertTrue(
                    $params[0] === $hash && substr_count(implode('', $params), $localId) === 2
                    && strlen($plan->callback()->wire()) === $plan->estimatedWireBytes(),
                    'only the two CAS identity slots are bound; target hash and exact wire length remain unchanged',
                );
                $model = $this->task5LiteralCleanupModel($tuple, $tx);
                $clean = $this->task5EvaluateCleanupCallback($plan->callback(), $model);
                $foreign = $model;
                $foreign['scalar']['local_id'] = str_repeat('F', 40);
                $outer = $this->task5EvaluateCleanupCallback($plan->callback(), $foreign);
                $inner = $this->task5EvaluateCleanupCallback(
                    $plan->callback(),
                    $model,
                    ['local_id' => str_repeat('F', 40)],
                );
                $this->assertTrue(
                    !$clean['model']['exists'] && $outer['model']['exists']
                    && $inner['model']['exists'] && in_array('outer-miss', $outer['trace'], true)
                    && !in_array('erase', $inner['trace'], true),
                    'both CAS layers execute against the captured native ID and preserve a replacement before or after quiesce',
                );
            }
            $release = RetrackersHandoffReleaseCallback::build($tx, $hash, 'v1:candidate-ready:' . $tx, $localId);
            $this->assertTrue(
                $release instanceof RetrackersHandoffReleaseCallback
                && strpos(implode('', $release->params()), $localId) !== false,
                'the release callback fences the observed local-id instead of an invented hash identity',
            );
        }
        $this->closeTask5Fixture($fixture);
        $empty = ['tracker_topology' => [], 'tracker_enabled' => [], 'dht_present' => false];
        $assertion = RetrackersPostEraseObligation::trackerAssertionForTuple($empty);
        $this->assertTrue(
            $this->task5EvaluateTrackerPredicate($assertion, [])
            && !$this->task5EvaluateTrackerPredicate($assertion, [['url' => 'unexpected']]),
            'the empty tracker assertion evaluates the multicall result, not a quoted command name',
        );
        $tuple = $this->task5LiteralCleanupTuple('/proc/123/fd/4', '0');
        $tuple['scalar']['custom1'] = $hash;
        $callback = RetrackersCandidateCleanupCallback::build($tx, $hash, $tuple, 4 * 1024 * 1024);
        $bound = $callback->bindLocalId(str_repeat('B', 40));
        $this->assertTrue(
            substr_count($callback->wire(), $hash) > 3
            && substr_count($bound->wire(), $hash) === substr_count($callback->wire(), $hash) - 2
            && substr_count($bound->wire(), str_repeat('B', 40)) === 2,
            'binding cannot replace identical hash-shaped text in user metadata or the XML target',
        );
        $tuple['tracker_topology'] = [];
        $tuple['tracker_enabled'] = [];
        $emptyCleanup = RetrackersCandidateCleanupCallback::build($tx, $hash, $tuple, 4 * 1024 * 1024);
        $clean = $this->task5EvaluateCleanupCallback($emptyCleanup, $this->task5LiteralCleanupModel($tuple, $tx));
        $this->assertTrue(
            !$clean['model']['exists'],
            'empty cleanup topology uses a boolean emptiness check without empty arithmetic arguments',
        );
        foreach (['0', '1'] as $state) {
            $source = $this->task4Snapshot($state);
            $fixture = $this->task5ObligationFixture($source);
            $plan = $fixture['obligation']->candidate();
            $partial = $plan->validPrefixes()[0];
            // Captured real creation faults on 0.9.8 and 0.16.21: new objects
            // are closed/inactive even when the source was active and open.
            $partial['scalar']['is_active'] = '0';
            $partial['scalar']['is_open'] = '0';
            $this->assertTrue(
                RetrackersRecoveryCoordinator::classifyCandidateObservation(
                    $tx,
                    $hash,
                    $plan,
                    $this->task5PresentObservation($partial),
                ) === 'candidate-partial',
                'a failed creation prefix never inherits source open/active state ' . $state,
            );
            $this->closeTask5Fixture($fixture);
        }
    }

    public function testTask5CandidateReadyAckZeroConfirmsDespiteMutablePostEventDrift()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)
            || !method_exists('RetrackersRecoveryCoordinator', 'classifyCandidateObservation')) {
            $this->assertTrue(false, 'candidate ready plus ack and zero hashing failure confirms after mutable drift');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $tx = str_repeat('2', 32);
        $prefixes = $fixture['obligation']->candidate()->validPrefixes();
        $snapshot = $prefixes[count($prefixes) - 1];
        $ready = 'v1:candidate-ready:' . $tx;
        $snapshot['scalar']['recovery_marker'] = $ready;
        $snapshot['scalar']['recovery_ack'] = $ready;
        $snapshot['scalar']['hashing_failed'] = '0';
        $snapshot['scalar']['directory_base'] = '/authoritative/post-event';
        $snapshot['scalar']['state'] = '0';
        $snapshot['scalar']['is_active'] = '0';
        $snapshot['generic_map'] = array_values(array_filter(
            $snapshot['generic_map'],
            function ($pair) {
                return($pair['name'] !== 'retrackers-recovery'
                    && $pair['name'] !== 'retrackers-recovery-ack');
            },
        ));
        $snapshot['generic_map'][] = ['name' => 'retrackers-recovery', 'value' => $ready];
        $snapshot['generic_map'][] = ['name' => 'retrackers-recovery-ack', 'value' => $ready];
        usort($snapshot['generic_map'], function ($left, $right) {
            return(strcmp($left['name'], $right['name']));
        });
        foreach (['0', '1', '2', '3'] as $hashing) {
            $drifted = $snapshot;
            $drifted['scalar']['hashing'] = $hashing;
            $this->assertTrue(
                RetrackersRecoveryCoordinator::classifyCandidateObservation(
                    $tx,
                    str_repeat('A', 40),
                    $fixture['obligation']->candidate(),
                    $this->task5PresentObservation($drifted),
                ) === 'candidate-confirmed',
                'candidate ready plus ack and zero hashing failure confirms after canonical hashing drift=' . $hashing,
            );
        }
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5AbsentCandidateIsAmbiguousAndNeverAuthorizesRollback()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)
            || !method_exists('RetrackersRecoveryCoordinator', 'classifyCandidateObservation')) {
            $this->assertTrue(false, 'plain post-fence absence remains candidate-absent-ambiguous');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $this->assertTrue(
            RetrackersRecoveryCoordinator::classifyCandidateObservation(
                str_repeat('2', 32),
                str_repeat('A', 40),
                $fixture['obligation']->candidate(),
                ['ok' => true, 'presence' => 'absent'],
            ) === 'candidate-absent-ambiguous',
            'plain post-fence absence remains candidate-absent-ambiguous and cannot authorize rollback',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5ReadyEmptyWrongAckAndHashFailureNeverBecomePartialCleanup()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)
            || !method_exists('RetrackersRecoveryCoordinator', 'classifyCandidateObservation')) {
            $this->assertTrue(false, 'ready generations are never reclassified as cleanup-eligible partials');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $tx = str_repeat('2', 32);
        $ready = 'v1:candidate-ready:' . $tx;
        $base = $fixture['obligation']->candidate()->validPrefixes()[0];
        $cases = [
            ['', '0', 'candidate-hook-incomplete'],
            ['wrong-nonempty', '0', 'candidate-unconfirmed'],
            [$ready, '-9223372036854775808', 'candidate-load-failed'],
            ['', '-1', 'candidate-load-failed'],
            [$ready, '1', 'candidate-load-failed'],
            ['', '1', 'candidate-load-failed'],
            [$ready, '2', 'candidate-load-failed'],
            ['', '3', 'candidate-load-failed'],
            ['wrong-nonempty', '17', 'candidate-load-failed'],
        ];
        foreach ($cases as $case) {
            $snapshot = $base;
            $snapshot['scalar']['recovery_marker'] = $ready;
            $snapshot['scalar']['recovery_ack'] = $case[0];
            $snapshot['scalar']['hashing_failed'] = $case[1];
            $snapshot['generic_map'] = array_values(array_filter(
                $snapshot['generic_map'],
                function ($pair) {
                    return($pair['name'] !== 'retrackers-recovery'
                        && $pair['name'] !== 'retrackers-recovery-ack');
                },
            ));
            $snapshot['generic_map'][] = [
                'name' => 'retrackers-recovery', 'value' => $ready];
            if ($case[0] !== '') {
                $snapshot['generic_map'][] = [
                    'name' => 'retrackers-recovery-ack', 'value' => $case[0]];
            }
            usort($snapshot['generic_map'], function ($left, $right) {
                return(strcmp($left['name'], $right['name']));
            });
            $result = RetrackersRecoveryCoordinator::classifyCandidateObservation(
                $tx,
                str_repeat('A', 40),
                $fixture['obligation']->candidate(),
                $this->task5PresentObservation($snapshot),
            );
            $this->assertTrue(
                $result === $case[2],
                $case[2] . ' cannot enter partial cleanup or rollback',
            );
        }
        $this->assertTrue(
            RetrackersRecoveryCoordinator::classifyCandidateObservation(
                $tx,
                str_repeat('A', 40),
                $fixture['obligation']->candidate(),
                ['ok' => false, 'failure' => 'initial-transport'],
            )
                === 'candidate-unconfirmed',
            'a malformed or unknown candidate observation remains candidate-unconfirmed',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5ClaimRequiresHashFailureAndLiteralFirstAndLastPrefixTuples()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)
            || !method_exists('RetrackersRecoveryCoordinator', 'classifyCandidateObservation')) {
            $this->assertTrue(false, 'candidate claim cleanup requires hashing failure and a finite exact prefix');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $plan = $fixture['obligation']->candidate();
        $capability = $fixture['stage']->candidate()['capability'];
        $topology = [
            ['group' => '0', 'url' => 'http://127.0.0.1:9/a?x=1,2',
                'type' => '1', 'extra' => '0'],
            ['group' => '1', 'url' => 'udp://127.0.0.1:9/b',
                'type' => '2', 'extra' => '0'],
        ];
        $initialEnabled = [
            ['url' => 'http://127.0.0.1:9/a?x=1,2',
                'multiplicity' => 1, 'state' => '1'],
            ['url' => 'udp://127.0.0.1:9/b',
                'multiplicity' => 1, 'state' => '1'],
        ];
        $claim = 'v1:candidate-claim:' . str_repeat('2', 32);
        $first = ['scalar' => [
            'local_id' => str_repeat('A', 40),
            'recovery_marker' => $claim,
            'recovery_ack' => '',
            'state' => '1', 'is_active' => '0', 'is_open' => '0',
            'hashing' => '0', 'hashing_failed' => '1',
            'directory_base' => '/data/default',
            'tied_source' => $capability, 'loaded_file' => $capability,
            'custom1' => '', 'custom2' => '', 'custom3' => '', 'custom4' => '', 'custom5' => '',
            'priority' => '2', 'throttle_name' => '',
        ], 'generic_map' => [[
            'name' => 'retrackers-recovery', 'value' => $claim]],
            'tracker_topology' => $topology,
            'tracker_enabled' => $initialEnabled,
            'dht_present' => false,
        ];
        $last = ['scalar' => [
            'local_id' => str_repeat('A', 40),
            'recovery_marker' => $claim,
            'recovery_ack' => '',
            'state' => '1', 'is_active' => '0', 'is_open' => '0',
            'hashing' => '0', 'hashing_failed' => '1',
            'directory_base' => '/data/with,comma',
            'tied_source' => '', 'loaded_file' => '',
            'custom1' => 'label', 'custom2' => '', 'custom3' => 'category',
            'custom4' => 'state', 'custom5' => 'fifth',
            'priority' => '2', 'throttle_name' => 'slow',
        ], 'generic_map' => [
            ['name' => 'awkward,key', 'value' => "line\nquoted\"slash\\"],
            ['name' => 'present-empty', 'value' => ''],
            ['name' => 'retrackers-recovery', 'value' => $claim],
            ['name' => 'retrackers-recovery-ack', 'value' => ''],
        ], 'tracker_topology' => $topology,
            'tracker_enabled' => [
                ['url' => 'http://127.0.0.1:9/a?x=1,2',
                    'multiplicity' => 1, 'state' => '0'],
                ['url' => 'udp://127.0.0.1:9/b',
                    'multiplicity' => 1, 'state' => '1'],
            ],
            'dht_present' => false,
        ];
        $prefixes = $plan->validPrefixes();
        $this->assertTrue(
            $prefixes[0] === $first
            && $prefixes[count($prefixes) - 1] === $last,
            'the first and last complete finite prefix tuples are fixed independently including topology enabled state and DHT presence',
        );
        $this->assertTrue(
            RetrackersRecoveryCoordinator::classifyCandidateObservation(
                str_repeat('2', 32),
                str_repeat('A', 40),
                $plan,
                $this->task5PresentObservation($first),
            ) === 'candidate-partial'
            && RetrackersRecoveryCoordinator::classifyCandidateObservation(
                str_repeat('2', 32),
                str_repeat('A', 40),
                $plan,
                $this->task5PresentObservation($last),
            ) === 'candidate-partial',
            'the independently derived first and last exact claim prefixes with hashing failure are cleanup eligible',
        );
        $noFailure = $first;
        $noFailure['scalar']['hashing_failed'] = '0';
        $negativeFailure = $first;
        $negativeFailure['scalar']['hashing_failed'] = '-1';
        $drift = $first;
        $drift['scalar']['custom1'] = 'foreign-drift';
        $this->assertTrue(
            RetrackersRecoveryCoordinator::classifyCandidateObservation(
                str_repeat('2', 32),
                str_repeat('A', 40),
                $plan,
                $this->task5PresentObservation($noFailure),
            ) === 'candidate-prefix-changed'
            && RetrackersRecoveryCoordinator::classifyCandidateObservation(
                str_repeat('2', 32),
                str_repeat('A', 40),
                $plan,
                $this->task5PresentObservation($negativeFailure),
            ) === 'candidate-load-failed'
            && RetrackersRecoveryCoordinator::classifyCandidateObservation(
                str_repeat('2', 32),
                str_repeat('A', 40),
                $plan,
                $this->task5PresentObservation($drift),
            ) === 'candidate-prefix-changed',
            'claim without hashing failure or with tuple drift cannot enter cleanup',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5ForeignTransactionLocalIdOrTupleDriftCannotEnterCleanup()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)
            || !method_exists('RetrackersRecoveryCoordinator', 'classifyCandidateObservation')) {
            $this->assertTrue(false, 'foreign candidate identity is never transaction-owned cleanup');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $tx = str_repeat('2', 32);
        $plan = $fixture['obligation']->candidate();
        $prefix = $plan->validPrefixes()[0];
        $foreignTx = $prefix;
        $foreignMarker = 'v1:candidate-claim:' . str_repeat('9', 32);
        $foreignTx['scalar']['recovery_marker'] = $foreignMarker;
        $foreignTx['generic_map'][0]['value'] = $foreignMarker;
        $foreignId = $prefix;
        $foreignId['scalar']['local_id'] = str_repeat('f', 40);
        $this->assertTrue(
            RetrackersRecoveryCoordinator::classifyCandidateObservation(
                $tx,
                str_repeat('A', 40),
                $plan,
                $this->task5PresentObservation($foreignTx),
            )
                === 'foreign-generation'
            && RetrackersRecoveryCoordinator::classifyCandidateObservation(
                $tx,
                str_repeat('A', 40),
                $plan,
                $this->task5PresentObservation($foreignId),
            )
                === 'candidate-unconfirmed',
            'a foreign transaction marker or noncanonical local id cannot enter candidate cleanup',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5CleanupArmDispatchAndCompletionUnknownStayOneShotAndSticky()
    {
        $fixture = $this->task5ObligationFixture();
        $candidate = is_array($fixture)
            && $fixture['obligation'] instanceof RetrackersPostEraseObligation
            ? $fixture['obligation']->candidate() : null;
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)
            || !class_exists('RetrackersCandidateCleanupCallback', false)
            || !method_exists('RetrackersRecoveryCoordinator', 'cleanupOwnedCandidate')
            || !is_object($candidate) || !method_exists($candidate, 'cleanupPlanForTuple')) {
            $this->assertTrue(
                false,
                'unknown cleanup uses the pre-erase sealed request without rebuilding and retains the original rollback capability',
            );
            $this->closeTask5Fixture($fixture);
            return;
        }
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $tuple = $candidate->validPrefixes()[0];
        $originalCapability = $fixture['stage']->original()['capability'];
        $present = $this->task5PresentObservation($tuple);
        $cases = [
            'arm' => [[false], [], [],
                'cleanup-arm-pending', 0, 0, 0],
            'dispatch' => [[], [false],
                [['begin' => '0', 'done' => '0', 'exit' => '0']],
                'cleanup-dispatch-pending', 1, 1, 1],
            'completion' => [[], [false],
                [['begin' => '1', 'done' => '0', 'exit' => '0']],
                'cleanup-completion-pending', 1, 1, 1],
        ];
        foreach ($cases as $name => $case) {
            $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
            $adapter->phaseArmResults = $case[0];
            $adapter->cleanupCallbackResults = $case[1];
            $adapter->cleanupReceiptSequence = $case[2];
            $observer = new class ($present) {
                public $calls = 0;
                private $observation;
                public function __construct($observation)
                {
                    $this->observation = $observation;
                }
                public function observe($hash)
                {
                    $this->calls++;
                    return($this->observation);
                }
            };
            $failure = null;
            $result = RetrackersRecoveryCoordinator::cleanupOwnedCandidate(
                $tx,
                $hash,
                $candidate,
                $tuple,
                $adapter,
                $observer,
                $failure,
            );
            $this->assertTrue(
                $result === false && $failure === $case[3]
                && count($adapter->phaseArmCalls) === 1
                && count($adapter->cleanupCallbacks) === $case[4]
                && $adapter->cleanupReceiptReads === $case[5]
                && $observer->calls === $case[6]
                && in_array('wa:' . $tx, $adapter->ledgerKeys, true)
                && $adapter->terminalCleanupCallbacks === []
                && retrackersTestReadCapability($originalCapability) === 'original-task5',
                $name . ' uncertainty is sticky after exactly one sealed attempt and preserves durable rollback bytes',
            );
        }
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5RollbackRequiresExactCleanupDoneExitAndFreshAbsence()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)
            || !class_exists('RetrackersCandidateCleanupCallback', false)
            || !method_exists('RetrackersRecoveryCoordinator', 'cleanupOwnedCandidate')) {
            $this->assertTrue(
                false,
                'rollback authorization requires cd plus cx plus fresh candidate absence',
            );
            $this->closeTask5Fixture($fixture);
            return;
        }
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $tuple = $fixture['obligation']->candidate()->validPrefixes()[0];
        $cases = [
            'exact proof' => [['begin' => '1', 'done' => '1', 'exit' => '1'],
                ['ok' => true, 'presence' => 'absent'],
                'candidate-cleanup-confirmed', null],
            'missing done' => [['begin' => '1', 'done' => '0', 'exit' => '1'],
                ['ok' => true, 'presence' => 'absent'],
                'candidate-absent-ambiguous', null],
            'missing exit' => [['begin' => '1', 'done' => '1', 'exit' => '0'],
                ['ok' => true, 'presence' => 'absent'], false,
                'cleanup-completion-pending'],
            'still present' => [['begin' => '1', 'done' => '1', 'exit' => '1'],
                $this->task5PresentObservation($tuple),
                'candidate-prefix-changed', null],
            'known outer false' => [
                ['begin' => '0', 'done' => '0', 'exit' => '0'],
                $this->task5PresentObservation($tuple),
                'candidate-cleanup-skipped', null, 'RETRACKERS_CANDIDATE_SKIPPED'],
        ];
        $foreignTuple = $tuple;
        $foreignTuple['scalar']['local_id'] = str_repeat('F', 40);
        $cases['terminal foreign tuple'] = [
            ['begin' => '1', 'done' => '0', 'exit' => '1'],
            $this->task5PresentObservation($foreignTuple), 'foreign-generation', null];
        foreach ($cases as $name => $case) {
            $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
            $adapter->cleanupReceiptSequence = [$case[0]];
            if (isset($case[4])) {
                $adapter->cleanupCallbackResults = [$case[4]];
            }
            $observer = new class ($case[1]) {
                private $observation;
                public function __construct($observation)
                {
                    $this->observation = $observation;
                }
                public function observe($hash)
                {
                    return($this->observation);
                }
            };
            $failure = null;
            $result = RetrackersRecoveryCoordinator::cleanupOwnedCandidate(
                $tx,
                $hash,
                $fixture['obligation']->candidate(),
                $tuple,
                $adapter,
                $observer,
                $failure,
            );
            $this->assertTrue(
                $result === $case[2] && $failure === $case[3]
                && count($adapter->cleanupCallbacks) === 1,
                $name . ' cannot authorize rollback without exactly cd cx and absence',
            );
        }
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5CandidateHandleClosesOnlyAfterLfWhileOriginalSurvives()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)
            || !method_exists('RetrackersRecoveryCoordinator', 'dispatchCandidateObligation')) {
            $this->assertTrue(
                false,
                'exact lf closes only the candidate handle and preserves original rollback bytes',
            );
            $this->closeTask5Fixture($fixture);
            return;
        }
        $tx = str_repeat('2', 32);
        $candidateProof = $fixture['stage']->candidate();
        $originalProof = $fixture['stage']->original();
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->loadPhaseReceiptSequence = [['begin' => '1', 'fence' => '1']];
        $failure = null;
        $result = RetrackersRecoveryCoordinator::dispatchCandidateObligation(
            $tx,
            $fixture['obligation'],
            $fixture['stage'],
            $adapter,
            $failure,
        );
        $this->assertTrue(
            $result === true && $failure === null
            && retrackersTestCapabilityIdentityClosed($candidateProof)
            && retrackersTestReadCapability($originalProof['capability']) === 'original-task5',
            'exact lf closes only candidate procfd while original rollback procfd remains readable',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5RollbackUsesOriginalBytesAndDistinctRaRbRfFencePath()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)
            || !method_exists('RetrackersRecoveryCoordinator', 'rollbackOwnedGeneration')) {
            $this->assertTrue(
                false,
                'rollback consumes exact original bytes through only the distinct ra rb rf path',
            );
            $this->closeTask5Fixture($fixture);
            return;
        }
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $plan = $fixture['obligation']->rollback();
        $originalProof = $fixture['stage']->original();
        $candidateCapability = $fixture['stage']->candidate()['capability'];
        $wire = $plan->wire();
        $fixture['stage']->closeCandidateAfterFence();
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->loadPhaseReceiptSequence = [['begin' => '1', 'fence' => '1']];
        $rollbackReady = $this->task5ReadyObservation($plan, 'rollback', $tx);
        $rollbackReady['snapshot']['scalar']['hashing'] = '3';
        $observer = new class ($rollbackReady) {
            private $observation;
            public function __construct($observation)
            {
                $this->observation = $observation;
            }
            public function observe($hash)
            {
                return($this->observation);
            }
        };
        $failure = null;
        $result = RetrackersRecoveryCoordinator::rollbackOwnedGeneration(
            $tx,
            $hash,
            $fixture['obligation'],
            $fixture['stage'],
            $adapter,
            $observer,
            $failure,
        );
        $this->assertTrue(
            $result === 'rollback-confirmed' && $failure === null
            && strpos($wire, $originalProof['capability']) !== false
            && strpos($wire, $candidateCapability) === false
            && strpos($wire, 'ra:' . $tx) !== false && strpos($wire, 'rb:' . $tx) !== false
            && strpos($wire, 'rf:' . $tx) !== false && strpos($wire, 'la:' . $tx) === false
            && count($adapter->loadCallbacks) === 1
            && retrackersTestCapabilityIdentityClosed($originalProof),
            'rollback ready plus ack and zero failure confirms through hashing drift 3 while loading exact original bytes once and closing only after rf',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5RollbackTerminalFailuresNeverCleanupOrThirdLoad()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)
            || !method_exists('RetrackersRecoveryCoordinator', 'rollbackOwnedGeneration')
            || !method_exists('RetrackersRecoveryCoordinator', 'classifyRollbackObservation')) {
            $this->assertTrue(
                false,
                'rollback partial wrong ack hash failure absence and unknown never trigger a third load',
            );
            $this->closeTask5Fixture($fixture);
            return;
        }
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $plan = $fixture['obligation']->rollback();
        $ready = $this->task5ReadyObservation($plan, 'rollback', $tx);
        $partial = $plan->validPrefixes()[0];
        $partial['scalar']['hashing_failed'] = '0';
        $failedClaim = $plan->validPrefixes()[0];
        $failedClaimNegative = $plan->validPrefixes()[0];
        $failedClaimNegative['scalar']['hashing_failed'] = '-1';
        $wrongAck = $ready;
        $wrongAck['snapshot']['scalar']['recovery_ack'] = 'wrong';
        foreach ($wrongAck['snapshot']['generic_map'] as &$pair) {
            if ($pair['name'] === 'retrackers-recovery-ack') {
                $pair['value'] = 'wrong';
            }
        }
        unset($pair);
        $hashFailure = $ready;
        $hashFailure['snapshot']['scalar']['hashing_failed'] = '1';
        $hashFailureNegative = $ready;
        $hashFailureNegative['snapshot']['scalar']['hashing_failed'] = '-1';
        $hashFailureMinimum = $ready;
        $hashFailureMinimum['snapshot']['scalar']['hashing_failed']
            = '-9223372036854775808';
        $hashFailureTwo = $ready;
        $hashFailureTwo['snapshot']['scalar']['hashing_failed'] = '2';
        $hashFailureSeventeen = $ready;
        $hashFailureSeventeen['snapshot']['scalar']['hashing_failed'] = '17';
        $cases = [
            'partial' => [$this->task5PresentObservation($partial), 'rollback-partial'],
            'failed claim' => [$this->task5PresentObservation($failedClaim),
                'rollback-load-failed'],
            'negative failed claim' => [
                $this->task5PresentObservation($failedClaimNegative),
                'rollback-load-failed'],
            'wrong ack' => [$wrongAck, 'rollback-unconfirmed'],
            'negative hash failure' => [$hashFailureNegative, 'rollback-load-failed'],
            'minimum i8 hash failure' => [$hashFailureMinimum, 'rollback-load-failed'],
            'hash failure' => [$hashFailure, 'rollback-load-failed'],
            'hash failure 2' => [$hashFailureTwo, 'rollback-load-failed'],
            'hash failure above enum' => [
                $hashFailureSeventeen, 'rollback-load-failed'],
            'absence' => [['ok' => true, 'presence' => 'absent'],
                'rollback-unconfirmed'],
            'unknown' => [['ok' => false, 'failure' => 'initial-transport'],
                'rollback-unconfirmed'],
        ];
        $foreign = $ready;
        $foreign['snapshot']['scalar']['recovery_marker'] = 'v1:rollback-ready:' . str_repeat('9', 32);
        foreach ($foreign['snapshot']['generic_map'] as &$pair) {
            if ($pair['name'] === 'retrackers-recovery') {
                $pair['value'] = $foreign['snapshot']['scalar']['recovery_marker'];
            }
        }
        unset($pair);
        $cases['foreign'] = [$foreign, 'foreign-generation'];
        foreach ($cases as $name => $case) {
            $created = $this->task5ObligationFixture();
            $created['stage']->closeCandidateAfterFence();
            $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
            $adapter->loadPhaseReceiptSequence = [
                ['begin' => '1', 'fence' => '1']];
            $observer = new class ($case[0]) {
                private $observation;
                public function __construct($observation)
                {
                    $this->observation = $observation;
                }
                public function observe($hash)
                {
                    return($this->observation);
                }
            };
            $failure = null;
            $result = RetrackersRecoveryCoordinator::rollbackOwnedGeneration(
                $tx,
                $hash,
                $created['obligation'],
                $created['stage'],
                $adapter,
                $observer,
                $failure,
            );
            $this->assertTrue(
                $result === false && $failure === $case[1]
                && count($adapter->loadCallbacks) === 1
                && $adapter->cleanupCallbacks === [],
                $name . ' rollback terminal class cannot cleanup or dispatch a third load',
            );
            $this->closeTask5Fixture($created);
        }
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5WorkerNeverAddsDStartAfterLoadStart()
    {
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)) {
            $this->assertTrue(false, 'load.start is the sole start owner and worker never adds d.start');
            $this->closeTask5Fixture($fixture);
            return;
        }
        $combined = $fixture['obligation']->candidate()->wire() . "\n"
            . $fixture['obligation']->rollback()->wire();
        $this->assertTrue(
            strpos($combined, 'load.start') !== false
            && strpos($combined, '$d.start') === false,
            'load.start is the sole intended-state mutation and worker never adds d.start',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5CandidateReleaseClearsAckBeforeMarkerAndNeverRetriesLoss()
    {
        $this->installRtorrentQuoteDouble();
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $marker = 'v1:candidate-ready:' . $tx;
        $unchanged = ['local_id' => $hash, 'recovery_marker' => $marker,
            'recovery_ack' => $marker];
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx], [$unchanged]);
        $adapter->releaseResults = [false];
        $failure = null;
        $result = RetrackersRecoveryCoordinator::releaseSurvivingHandoff(
            $tx,
            $hash,
            $marker,
            $hash,
            $adapter,
            $failure,
        );
        $grammar = count($adapter->releaseCallbacks) === 1
            ? implode("\n", $adapter->releaseCallbacks[0]->params()) : '';
        $this->assertTrue(
            $result === false && $failure === 'handoff-release-pending'
            && count($adapter->releaseCallbacks) === 1 && $adapter->scalarReads === 1
            && strpos($grammar, '$d.custom.set=retrackers-recovery-ack,')
            < strpos($grammar, '$d.custom.set=retrackers-recovery,'),
            'lost candidate release clears ack before marker and is never sent twice',
        );
        $released = ['local_id' => $hash, 'recovery_marker' => '',
            'recovery_ack' => ''];
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx], [$released]);
        $adapter->releaseResults = [false];
        $failure = null;
        $this->assertTrue(
            RetrackersRecoveryCoordinator::releaseSurvivingHandoff(
                $tx,
                $hash,
                'v1:rollback-ready:' . $tx,
                $hash,
                $adapter,
                $failure,
            )
                === 'released' && $failure === null && count($adapter->releaseCallbacks) === 1,
            'lost rollback release is reconciled by one fresh read without retry',
        );
    }

    public function testTask5TerminalCleanupIsCapabilityFirstCanonicalAndWaFenced()
    {
        $this->installRtorrentQuoteDouble();
        global $retrackersUpdateTestCommands;
        $old = $retrackersUpdateTestCommands;
        $tx = str_repeat('2', 32);
        try {
            $retrackersUpdateTestCommands['schedule_remove'] = 'schedule_remove2';
            $legacy = RetrackersTerminalCleanupCallback::build($tx);
            $legacyGrammar = $legacy instanceof RetrackersTerminalCleanupCallback
                ? implode("\n", $legacy->params()) : '';
            $this->assertTrue(
                $legacyGrammar !== ''
                && strpos($legacyGrammar, '$schedule_remove=rr-lf-' . $tx) !== false
                && strpos($legacyGrammar, 'schedule_remove2') === false,
                'legacy schedule_remove2 is canonicalized before terminal cleanup is sealed',
            );
            $retrackersUpdateTestCommands['schedule_remove'] = 'schedule.remove';
            $callback = RetrackersTerminalCleanupCallback::build($tx);
            $grammar = $callback instanceof RetrackersTerminalCleanupCallback
                ? implode("\n", $callback->params()) : '';
            $order = [
                'v1:candidate-ready:' . $tx,
                'v1:rollback-ready:' . $tx,
                'wa:' . $tx,
                '$schedule.remove=rr-lf-' . $tx,
                '$schedule.remove=rr-rf-' . $tx,
            ];
            $ordered = true;
            $offset = -1;
            foreach ($order as $needle) {
                $position = strpos($grammar, $needle);
                $ordered = $ordered && $position !== false && $position > $offset;
                $offset = $position === false ? $offset : $position;
            }
            $allReceipts = true;
            foreach (['ea', 'eb', 'ed', 'ex', 'la', 'lb', 'lf',
                'ca', 'cb', 'cd', 'cx', 'ra', 'rb', 'rf'] as $prefix) {
                $allReceipts = $allReceipts
                    && substr_count($grammar, $prefix . ':' . $tx) === 1;
            }
            $this->assertTrue(
                $callback instanceof RetrackersTerminalCleanupCallback
                && $ordered && $allReceipts && strpos($grammar, 'schedule_remove2') === false
                && RetrackersTerminalCleanupCallback::buildSuffix(
                    $tx,
                    ['wa:' . $tx, 'ea:' . $tx],
                ) === false,
                'terminal cleanup drops both capabilities before wa uses canonical removal deletes fourteen receipts and refuses live-wa suffix',
            );
        } finally {
            $retrackersUpdateTestCommands = $old;
        }
    }

    public function testTask5RunBuildsCompleteImmutableObligationBeforeOldCommit()
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('FileUtil', false)) {
            require_once(__DIR__ . '/../../../php/util.php');
        }
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('0');
        $localId = $snapshot['scalar']['local_id'];
        $handoff = $snapshot['scalar']['recovery_marker'];
        $snapshotService = new class ($snapshot) {
            private $snapshot;
            public function __construct($snapshot)
            {
                $this->snapshot = $snapshot;
            }
            public function capture($hash, $handoff)
            {
                return(['ok' => true, 'snapshot' => $this->snapshot]);
            }
            public function observe($hash)
            {
                return(['ok' => true, 'presence' => 'present',
                    'snapshot' => $this->snapshot]);
            }
        };
        $projection = ['ok' => true, 'changed' => true,
            'announce' => 'http://127.0.0.1:9/a?x=1,2',
            'announce_list' => [
                ['http://127.0.0.1:9/a?x=1,2'],
                ['udp://127.0.0.1:9/b'],
            ]];
        $authority = new class ($projection) {
            private $projection;
            public function __construct($projection)
            {
                $this->projection = $projection;
            }
            public function prepare($path, $hash, $additions, $deletions, $addToBegin)
            {
                return(['ok' => true, 'changed' => true,
                    'candidate' => 'candidate-obligation',
                    'original' => 'original-obligation',
                    'projection' => $this->projection]);
            }
        };
        $adapter = $this->recoveryTestAdapter(['wp:' . $localId]);
        $adapter->candidateFenceReady = true;
        $adapter->oldCommitResult = 'RETRACKERS_SKIPPED';
        $result = RetrackersRecoveryCoordinator::run(
            $hash,
            'alice',
            $handoff,
            '0',
            $localId,
            $adapter,
            $authority,
            $snapshotService,
            null,
            '/configured/php',
        );
        $this->assertTrue(
            $result === false && $adapter->candidateFenceChecks === 1
            && $adapter->candidateFenceObligation instanceof RetrackersPostEraseObligation
            && $adapter->candidateFenceObligation->complete()
            && $adapter->maxContentSizeCalls === 1 && count($adapter->oldCommitCalls) === 1
            && $adapter->loadCallbacks === [],
            'run seals complete candidate rollback prefix and wire obligations before old commit',
        );
    }

    public function testTask5LateHookWrapperFenceAndReleaseCannotWriteAfterCapabilityFirstCleanup()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->task5ObligationFixture();
        if ($fixture === false || !($fixture['obligation'] instanceof RetrackersPostEraseObligation)) {
            $this->assertTrue(
                false,
                'late callback safety requires both complete sealed load wrappers',
            );
            $this->closeTask5Fixture($fixture);
            return;
        }
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $ready = 'v1:candidate-ready:' . $tx;
        $cleanup = RetrackersTerminalCleanupCallback::build($tx);
        $release = RetrackersHandoffReleaseCallback::build($tx, $hash, $ready, $hash);
        $hook = retrackersBuildSafetyOnlyInsertAction();
        $candidate = $fixture['obligation']->candidate()->callback();
        $rollback = $fixture['obligation']->rollback()->callback();
        $cleanupGrammar = $cleanup instanceof RetrackersTerminalCleanupCallback
            ? implode("\n", $cleanup->params()) : '';
        $releaseGrammar = $release instanceof RetrackersHandoffReleaseCallback
            ? implode("\n", $release->params()) : '';
        $candidateCondition = $candidate->params()[1];
        $candidateBody = $candidate->params()[2];
        $rollbackCondition = $rollback->params()[1];
        $rollbackBody = $rollback->params()[2];
        $capabilityPosition = strpos($cleanupGrammar, 'v1:candidate-ready:' . $tx);
        $rollbackCapabilityPosition = strpos($cleanupGrammar, 'v1:rollback-ready:' . $tx);
        $waPosition = strpos($cleanupGrammar, 'wa:' . $tx);
        $this->assertTrue(
            $capabilityPosition !== false
            && $rollbackCapabilityPosition !== false && $waPosition !== false
            && $capabilityPosition < $waPosition && $rollbackCapabilityPosition < $waPosition,
            'capability deletion precedes wa deletion before any delayed writer is released',
        );
        $this->assertTrue(
            strpos($hook, 'method.has_key=rr.receipts.v1,$d.custom=retrackers-recovery') !== false
            && strpos($hook, 'd.custom.set=retrackers-recovery-ack') !== false
            && strpos($candidateCondition, 'wa:' . $tx) !== false
            && strpos($candidateCondition, 'la:' . $tx) !== false
            && strpos($candidateBody, 'wa:' . $tx) !== false
            && strpos($candidateBody, 'lb:' . $tx) !== false
            && strpos($candidateBody, 'lf:' . $tx . ',1') !== false
            && strpos($rollbackCondition, 'wa:' . $tx) !== false
            && strpos($rollbackCondition, 'ra:' . $tx) !== false
            && strpos($rollbackBody, 'wa:' . $tx) !== false
            && strpos($rollbackBody, 'rb:' . $tx) !== false
            && strpos($rollbackBody, 'rf:' . $tx . ',1') !== false
            && strpos($releaseGrammar, 'wa:' . $tx) !== false
            && strpos($releaseGrammar, 'd.custom.set=retrackers-recovery-ack,') !== false,
            'a late hook needs its deleted marker capability while delayed wrappers fences and release all need deleted wa',
        );
        $this->closeTask5Fixture($fixture);
    }

    public function testTask5EveryPostEraseClassificationUsesTheClosedBriefVocabulary()
    {
        if (!method_exists(
            'RetrackersRecoveryCoordinator',
            'postEraseClassificationVocabulary',
        )) {
            $this->assertTrue(
                false,
                'post-erase outcomes cannot leak an arbitrary remote or transport string',
            );
            return;
        }
        $expected = [
            'candidate' => [
                'candidate-confirmed', 'candidate-absent-ambiguous',
                'foreign-generation', 'candidate-partial',
                'candidate-hook-incomplete', 'candidate-unconfirmed',
                'candidate-load-failed', 'candidate-prefix-changed'],
            'rollback' => [
                'rollback-confirmed', 'rollback-partial', 'rollback-unconfirmed',
                'rollback-load-failed', 'foreign-generation'],
            'cleanup' => [
                'candidate-cleanup-confirmed', 'candidate-cleanup-skipped',
                'candidate-confirmed', 'candidate-absent-ambiguous',
                'foreign-generation', 'candidate-hook-incomplete',
                'candidate-unconfirmed', 'candidate-load-failed',
                'candidate-prefix-changed'],
        ];
        $this->assertEquals(
            $expected,
            RetrackersRecoveryCoordinator::postEraseClassificationVocabulary(),
            'the candidate and rollback classifiers expose only the closed brief vocabulary',
        );
    }

    public function testNativeFamilyRefusesLegacyWorkerBeforeAdoption()
    {
        $this->installRtorrentQuoteDouble();
        $hash = str_repeat('A', 40);
        $localId = str_repeat('B', 40);
        $handoff = 'v1:original:0:' . $localId . ':' . str_repeat('c', 64);
        $adapter = $this->recoveryTestAdapter([]);
        $adapter->setFamily(2);
        $snapshot = new class {
            public $reads = 0;
            public function capture($hash, $handoff)
            {
                $this->reads++;
                return(['ok' => false, 'failure' => 'initial-absent']);
            }
        };
        $result = RetrackersRecoveryCoordinator::run(
            $hash,
            'alice',
            $handoff,
            '0',
            $localId,
            $adapter,
            null,
            $snapshot,
        );
        $this->assertTrue(
            $result === false
            && $adapter->recoveryFailure() === 'receipt-ledger-corrupt'
            && $adapter->adoptCallbacks === [] && $snapshot->reads === 0,
            'a v1 marker on the native daemon cannot start an unreceipted worker',
        );
    }

    public function testFreshLegacyWorkerProbesFamilyBeforeRejectingV1Handoff()
    {
        $this->installRtorrentQuoteDouble();
        $this->recoveryTestAdapter();
        $hash = str_repeat('A', 40);
        $localId = str_repeat('B', 40);
        $handoff = 'v1:original:0:' . $localId . ':' . str_repeat('c', 64);
        $makeAdapter = function ($family) {
            return(new class ([], [], $family) extends RetrackersRecoveryTestAdapter {
                public $methodReads = 0;
                private $answerFamily;
                public function __construct($keys, $sequence, $answerFamily)
                {
                    parent::__construct($keys, $sequence);
                    $this->family = null;
                    $this->answerFamily = $answerFamily;
                    $this->ledgerReadUnknown = true;
                }
                protected function send($payload, $plan, &$failure = null, $historical = false)
                {
                    if (strpos($payload, '<methodName>system.listMethods</methodName>') === false) {
                        throw new RuntimeException('family probe must be read-only');
                    }
                    $this->methodReads++;
                    $failure = null;
                    return(['ok' => true, 'family' => $this->answerFamily,
                        'value' => ['system.listMethods']]);
                }
            });
        };
        $legacy = $makeAdapter(1);
        $result = RetrackersRecoveryCoordinator::run(
            $hash,
            'alice',
            $handoff,
            '0',
            $localId,
            $legacy,
        );
        $this->assertTrue(
            $result === false && $legacy->methodReads === 1
            && $legacy->ledgerReadCount === 1 && $legacy->getFamily() === 1
            && $legacy->adoptCallbacks === [],
            'a fresh legacy worker probes the daemon before deciding whether v1 adoption is safe',
        );
        $native = $makeAdapter(2);
        $result = RetrackersRecoveryCoordinator::run(
            $hash,
            'alice',
            $handoff,
            '0',
            $localId,
            $native,
        );
        $this->assertTrue(
            $result === false && $native->methodReads === 1
            && $native->ledgerReadCount === 0 && $native->adoptCallbacks === []
            && $native->recoveryFailure() === 'receipt-ledger-corrupt',
            'a fresh native worker holds a v1 handoff without adopting its owner',
        );
    }

    public function testNativeLegacyDisposalKeepsMarkerAndWa()
    {
        $this->installRtorrentQuoteDouble();
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $localId = str_repeat('B', 40);
        $handoff = 'v1:original:0:' . $localId . ':' . str_repeat('c', 64);
        $adapter = $this->recoveryTestAdapter(['wa:' . $tx]);
        $adapter->setFamily(2);
        $failure = null;
        $result = RetrackersRecoveryCoordinator::disposeOriginalHandoff(
            $tx,
            $hash,
            $handoff,
            $localId,
            $adapter,
            $failure,
        );
        $this->assertTrue(
            $result === 'hold-release'
            && $failure === 'durable-release-required'
            && $adapter->releaseCallbacks === []
            && $adapter->terminalCleanupCallbacks === []
            && in_array('wa:' . $tx, $adapter->ledgerKeys, true),
            'a native-daemon v1 handoff cannot clear its marker before proof exists',
        );
    }

    public function testNativeTerminalCleanupRequiresExactFinalizedOwner()
    {
        $this->installRtorrentQuoteDouble();
        $this->recoveryTestAdapter();
        $tx = str_repeat('2', 32);
        $hash = str_repeat('A', 40);
        $incarnation = str_repeat('a', 32);
        $make = function ($family, $proof, $currentI, $marker) use ($tx, $hash, $incarnation) {
            $adapter = new class ($tx, $hash, $incarnation, $proof, $currentI, $marker) extends RetrackersRecoveryTestAdapter {
                private $proof;
                private $currentI;
                private $marker;
                private $expected;
                public function __construct($tx, $hash, $incarnation, $proof, $currentI, $marker)
                {
                    parent::__construct(['wa:' . $tx], []);
                    $this->expected = [$hash, $tx, $incarnation];
                    $this->proof = $proof;
                    $this->currentI = $currentI;
                    $this->marker = $marker;
                }
                public function nativeFinalizedOriginal($hash, $tx, $incarnation, &$failure = null)
                {
                    $matched = $this->proof && [$hash, $tx, $incarnation] === $this->expected;
                    $failure = $matched ? null : 'native-original-finalize-pending';
                    return($matched);
                }
                public function nativeOriginalIncarnation($hash, &$failure = null)
                {
                    $failure = null;
                    return($this->currentI);
                }
                public function sourceScalarSnapshot($hash, &$failure = null)
                {
                    $failure = null;
                    return(['family' => 2, 'values' => [
                        'recovery_marker' => $this->marker,
                        'recovery_ack' => $this->marker]]);
                }
            };
            $adapter->setFamily($family);
            return($adapter);
        };
        $cases = [
            'missing source tuple' => [2, true, $incarnation, '', null, null, false],
            'missing final receipt' => [2, false, $incarnation, '', $hash, $incarnation, false],
            'foreign incarnation' => [2, true, str_repeat('b', 32), '', $hash, $incarnation, false],
            'foreign source hash' => [2, true, $incarnation, '', str_repeat('C', 40), $incarnation, false],
            'foreign receipt incarnation' => [2, true, $incarnation, '', $hash, str_repeat('b', 32), false],
            'marked owner' => [2, true, $incarnation, 'v2:foreign', $hash, $incarnation, false],
            'exact finalized owner' => [2, true, $incarnation, '', $hash, $incarnation, true],
            'legacy family one' => [1, false, '', 'v1:original', null, null, true],
        ];
        foreach ($cases as $name => $case) {
            $adapter = $make($case[0], $case[1], $case[2], $case[3]);
            $failure = null;
            $result = RetrackersRecoveryCoordinator::terminalCleanup(
                $tx,
                $adapter,
                $failure,
                false,
                $case[4],
                $case[5],
            );
            $this->assertTrue(
                ($result === 'clean') === $case[6]
                && in_array('wa:' . $tx, $adapter->ledgerKeys, true) !== $case[6],
                $name . ' retains wa until the exact native terminal owner is proven',
            );
        }
    }

    public function testMarkedIdleRowCannotHidePendingRecovery()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('IDLE_CURRENT');
        $actions = [];
        foreach ($fixture['sample']['value']['actions'] as $action) {
            $actions[$action['name']] = $action['value'];
        }
        $localId = str_repeat('B', 40);
        $marker = 'v1:original:1:' . $localId . ':' . str_repeat('c', 64);
        $sample = $this->historicalProjectionFixture(
            $actions,
            $fixture['sample']['value']['ledger_keys'],
            $this->packedRecoveryRows4([[str_repeat('A', 40),
                $localId, $marker, $marker]]),
        );
        $decision = (new RetrackersHistoricalBindingClassifier())->classify(
            $sample,
            $fixture['caller'],
            $fixture['expected_functional'],
        );
        $this->assertTrue(
            $decision['status'] === 'recovery-pending',
            'a marked row cannot pass as an idle current profile',
        );
    }
    public function testIdenticalInstalledInitRearmsDispatcherAfterScheduleRefusal()
    {
        $adapter = $this->deferredRecoveryFixtureAdapter();
        $adapter->queueScheduleFailOnce = true;
        $failure = null;
        $settings = (object) ['list' => [['http://retracker.invalid/announce']],'todelete' => [],'dontAddPrivate' => 0];
        $this->assertTrue(
            !RetrackersLifecycleCoordinator::init('alice', '/plugin/run.sh', '/usr/bin/php', $failure, $adapter, $settings) && $failure === 'native-queue-schedule-unconfirmed',
            'a refused dispatcher schedule is visible after functional hooks are installed',
        );
        $adapter->queueCurrentSample();
        $this->assertTrue(
            RetrackersLifecycleCoordinator::init('alice', '/plugin/run.sh', '/usr/bin/php', $failure, $adapter, $settings) && $adapter->queueScheduleCalls === 2,
            'an identical installed profile retry rearms dispatcher instead of silently stranding durable Q',
        );
    }
    public function testAsyncReplayDoesNotWaitForItsNewWorkerToFinish()
    {
        $adapter = $this->deferredRecoveryFixtureAdapter();
        $id = str_repeat('A', 40);
        $hash = str_repeat('B', 40);
        $adapter->deferWorkerCompletion = true;
        $adapter->ledgerKeys = ['dq:1','di:' . $id];
        $adapter->downloadRowsQueue = [[[$hash,$id]]];
        $adapter->sourceScalarQueue = [['family' => 2,'values' => [
            'local_id' => $id,'state' => '0','recovery_marker' => '','recovery_ack' => '','custom3' => '']]];
        $failure = null;
        $ok = RetrackersLifecycleCoordinator::init('alice', '/plugin/run.sh', '/usr/bin/php', $failure, $adapter);
        $this->assertTrue(
            $ok === true && $failure === null && in_array('wp:' . $id, $adapter->ledgerKeys, true),
            'init finalizes while its asynchronous worker remains pending',
        );
        $this->assertTrue(
            count(array_filter($adapter->ledgerKeys, function ($key) {
                return strncmp($key, 'to:', 3) === 0;
            })) === 0,
            'async worker does not leave an INIT_OWNER lifecycle lease',
        );
    }
    public function testSameUserResumesAcquireWhoseReadbackWasLost()
    {
        $adapter = $this->deferredRecoveryFixtureAdapter();
        $adapter->readbackFailAt = 1;
        $failure = null;
        $this->assertTrue(
            RetrackersLifecycleCoordinator::init('alice', '/plugin/run.sh', '/usr/bin/php', $failure, $adapter) === false,
            'the first lost readback is refused without guessing the acquire outcome',
        );
        $adapter->readbackFailAt = null;
        $adapter->queueCurrentSample();
        $this->assertTrue(
            RetrackersLifecycleCoordinator::init('alice', '/plugin/run.sh', '/usr/bin/php', $failure, $adapter) === true,
            'the same owner continues its exact INIT_OWNER on a later confirmed read',
        );
        $names = array_map(function ($callback) {
            return $callback->name();
        }, $adapter->callbackHistory);
        $this->assertEquals(
            ['bootstrap-acquire','init-finalization'],
            $names,
            'continuation neither reacquires nor invents a new lifecycle token',
        );
    }
    public function testEmptySettingsRetireDeferredInsertionWithoutClaimOrWorker()
    {
        $adapter = $this->deferredRecoveryFixtureAdapter();
        $id = str_repeat('A', 40);
        $hash = str_repeat('B', 40);
        $adapter->ledgerKeys = ['dq:1','di:' . $id];
        $adapter->downloadRowsQueue = [[[$hash,$id]]];
        $settings = (object) ['list' => [],'todelete' => [],'dontAddPrivate' => 1];
        $adapter->sourceScalarQueue = [['family' => 2,'values' => [
            'local_id' => $id,'recovery_marker' => '','recovery_ack' => '']]];
        $adapter->sourceScalarSnapshot($hash); // Populate the live daemon row in the existing model.
        $failure = null;
        $ok = RetrackersLifecycleCoordinator::init('alice', '/plugin/run.sh', '/usr/bin/php', $failure, $adapter, $settings);
        $names = array_map(function ($callback) {
            return $callback->name();
        }, $adapter->callbackHistory);
        $this->assertTrue(
            $ok === true && in_array('deferred-unneeded-skip', $names, true)
            && !in_array('deferred-replay', $names, true) && !in_array('wp:' . $id, $adapter->ledgerKeys, true),
            'empty additions and deletion rules retire only di without claiming or launching a worker',
        );
        $adapter = $this->deferredRecoveryFixtureAdapter();
        $adapter->ledgerKeys = ['dq:1','di:' . $id];
        $adapter->downloadRowsQueue = [[[$hash,$id]]];
        $adapter->sourceScalarQueue = [['family' => 2,'values' => [
            'local_id' => $id,'state' => '0','is_private' => '1','recovery_marker' => '','recovery_ack' => '','custom3' => '']]];
        $settings->list = [['http://retracker.invalid/announce']];
        $failure = null;
        $ok = RetrackersLifecycleCoordinator::init('alice', '/plugin/run.sh', '/usr/bin/php', $failure, $adapter, $settings);
        $names = array_map(function ($callback) {
            return $callback->name();
        }, $adapter->callbackHistory);
        $this->assertTrue(
            $ok === true && in_array('deferred-unneeded-skip', $names, true)
            && !in_array('deferred-replay', $names, true) && !in_array('wp:' . $id, $adapter->ledgerKeys, true),
            'an excluded private deferred insertion retires only di without native claim or worker',
        );
    }

    public function testPendingInitRetargetsSettingsAfterLostAcquireReadback()
    {
        foreach ([[['http://retracker.invalid/announce'],1],[[],0]] as $case) {
            $adapter = $this->deferredRecoveryFixtureAdapter();
            $adapter->readbackFailAt = 1;
            $before = (object) ['list' => [['http://retracker.invalid/announce']],'todelete' => [],'dontAddPrivate' => 0];
            $after = (object) ['list' => $case[0] ? [$case[0]] : [],'todelete' => [],'dontAddPrivate' => $case[1]];
            $failure = null;
            $this->assertTrue(
                RetrackersLifecycleCoordinator::init('alice', '/plugin/run.sh', '/usr/bin/php', $failure, $adapter, $before) === false,
                'lost acquire readback leaves its exact owner available for retarget',
            );
            $adapter->readbackFailAt = null;
            $adapter->queueCurrentSample();
            $this->assertTrue(
                RetrackersLifecycleCoordinator::init('alice', '/plugin/run.sh', '/usr/bin/php', $failure, $adapter, $after) === true && $failure === null,
                'the pending owner atomically retargets its pinned functional settings and completes without restart',
            );
            $names = array_map(function ($callback) {
                return $callback->name();
            }, $adapter->callbackHistory);
            $this->assertTrue(in_array('init-retarget', $names, true), 'changed pending settings pass through their dedicated exact-owner CAS');
        }
    }

    public function testPendingRetargetLostReplyResumesNewClaimWithoutReacquire()
    {
        $adapter = $this->deferredRecoveryFixtureAdapter();
        $adapter->readbackFailAt = 1;
        $before = (object) ['list' => [['http://retracker.invalid/announce']],'todelete' => [],'dontAddPrivate' => 0];
        $after = (object) ['list' => [],'todelete' => [],'dontAddPrivate' => 0];
        $failure = null;
        RetrackersLifecycleCoordinator::init('alice', '/plugin/run.sh', '/usr/bin/php', $failure, $adapter, $before);
        $adapter->readbackFailAt = null;
        $adapter->callbackResults = [false];
        $adapter->queueCurrentSample();
        $this->assertTrue(
            RetrackersLifecycleCoordinator::init('alice', '/plugin/run.sh', '/usr/bin/php', $failure, $adapter, $after) === false && $failure === 'lifecycle-retarget-unconfirmed',
            'a lost retarget reply does not authorize another lifecycle mutation',
        );
        $adapter->queueCurrentSample();
        $this->assertTrue(
            RetrackersLifecycleCoordinator::init('alice', '/plugin/run.sh', '/usr/bin/php', $failure, $adapter, $after) === true,
            'the next stable read resumes the exact new claim installed before the lost reply',
        );
        $names = array_map(function ($callback) {
            return $callback->name();
        }, $adapter->callbackHistory);
        $this->assertEquals(
            ['bootstrap-acquire','init-retarget','init-finalization'],
            $names,
            'lost retarget reply neither replays the retarget nor reacquires owner',
        );
    }

    public function testPendingRetargetRefusesChangedOldClaimWithoutWrites()
    {
        $adapter = $this->deferredRecoveryFixtureAdapter();
        $adapter->readbackFailAt = 1;
        $failure = null;
        $before = (object) ['list' => [['http://retracker.invalid/announce']],'todelete' => [],'dontAddPrivate' => 0];
        $after = (object) ['list' => [],'todelete' => [],'dontAddPrivate' => 0];
        RetrackersLifecycleCoordinator::init('alice', '/plugin/run.sh', '/usr/bin/php', $failure, $adapter, $before);
        $old = array_values(array_filter($adapter->ledgerKeys, function ($key) {
            return strncmp($key, 'pf:', 3) === 0;
        }))[0];
        $adapter->beforeCallbackLedgerRemoves = [$old];
        $adapter->readbackFailAt = null;
        $adapter->queueCurrentSample();
        $writes = $adapter->modelWriteCount;
        $this->assertTrue(
            RetrackersLifecycleCoordinator::init('alice', '/plugin/run.sh', '/usr/bin/php', $failure, $adapter, $after) === false
            && $failure === 'lifecycle-retarget-changed' && $writes === $adapter->modelWriteCount,
            'an old claim changed after sampling makes retarget refuse before its first write',
        );
    }

    public function testTask5All165PreTaskPublicMethodsRemainOnePassRunnerReachable()
    {
        // Everything declared after the 165 were frozen, whatever added it -- the
        // name says Task5 but the list already carries the review-era cases too.
        // Keep the frozen methods explicit so a new or missing one is named by
        // the failure instead of hidden behind a fingerprint.
        $added = [
            'testPendingInitRetargetsSettingsAfterLostAcquireReadback',
            'testIdenticalInstalledInitRearmsDispatcherAfterScheduleRefusal',
            'testPendingRetargetLostReplyResumesNewClaimWithoutReacquire',
            'testPendingRetargetRefusesChangedOldClaimWithoutWrites',
            'testAsyncReplayDoesNotWaitForItsNewWorkerToFinish',
            'testSameUserResumesAcquireWhoseReadbackWasLost',
            'testEmptySettingsRetireDeferredInsertionWithoutClaimOrWorker',
            'testFreshLegacyWorkerProbesFamilyBeforeRejectingV1Handoff',
            'testNativeFamilyRefusesLegacyWorkerBeforeAdoption',
            'testNativeLegacyDisposalKeepsMarkerAndWa',
            'testNativeTerminalCleanupRequiresExactFinalizedOwner',
            'testMarkedIdleRowCannotHidePendingRecovery',
            'testInitRejectsFamilyTwoWithoutExactNativeMethodsBeforeInstallingHook',
            'testDoneResumesItsOwnPendingV2TeardownAfterWorkerFinalizes',
            'testNativeWpRetirementUsesTerminalIncarnationAcrossLocalIdDrift',
            'testDoneRetiresFinalizedNativeWpButKeepsActiveV2Pending',
            'testDoneCancelsAPendingLeaseOwnedByAnotherWellFormedUser',
            'testDonePreservesAnUnrecognizedPendingObject',
            'testCleanDownloadsAreNotAnOutstandingRecoveryHoweverManyThereAre',
            'testHookWithEmptyLedgerReportsObservedMismatchWithoutAdoptingIt',
            'testReviewPostEventRuntimeTrackersRemainAuthoritative',
            'testReviewProductionRoutePollsAndRealShellPreservesEveryArgument',
            'testNewConfiguredTrackersMustSurviveDaemonLoaderBeforeCandidatePreparation',
            'testCapturedDaemonTrackerNormalizationPreservesForeignMetainfo',
            'testReviewSourceAndResumeTopologyRefuseLossBeforeMutation',
            'testReviewLateReceiptsNeverRedispatchAndKnownOutcomesRetire',
            'testPostLoadIdentityUsesCapturedLocalIdAndBindsBothCleanupCasLayers',
            'testWorkerAdoptionEvaluatesAbsentReceiptsInsteadOfNegatingCommandStrings',
            'testDecodedRecoveryRowsRemainSortedAtTheDecisionBoundary',
            'testMaximumHistoricalProjectionUsesTwoLazyReadsUnder128M',
            'testProductionWorkerHasNoCallableLegacyMutationOrStandaloneDStart',
            'testNativeWorkerFirstCommandSetsTheCapturedMultifileRoot',
            'testRunCandidateSuccessUsesOneExactWholeTransactionOrder',
            'testRunNormalizesShippedBinaryTrackerFlagsBeforeProjection',
            'testRunPartialCandidateUsesOneCleanupAndRollbackOrder',
            'testRunReleasesAuthenticatedPrivateAndMetaNameExclusionsWithoutPreparing',
            'testSchedulerResolverCanonicalizesBothSupportedFamiliesWithoutStarTwo',
            'testDuplicateLedgerReattestationAcceptsOnlyExactCapturedFamilyFaults',
            'testDoneEntrypointPublishesExactRestartRequiredTimeout',
            'testLifecycleEntrypointDiagnosticsBoundArbitraryCoordinatorFailures',
            'testTask5AbsentCandidateIsAmbiguousAndNeverAuthorizesRollback',
            'testTask5AggregateCleanupWireHeadroomRejectsBeforeErase',
            'testTask5All165PreTaskPublicMethodsRemainOnePassRunnerReachable',
            'testTask5BeginReceiptWaitsForExactFenceAndNoOrdinaryRpcIsABarrier',
            'testTask5CandidateHandleClosesOnlyAfterLfWhileOriginalSurvives',
            'testTask5CandidateReadyAckZeroConfirmsDespiteMutablePostEventDrift',
            'testTask5CandidateReleaseClearsAckBeforeMarkerAndNeverRetriesLoss',
            'testTask5CandidateTrackerProjectionCannotReuseDeletedOrDefaultNewUrls',
            'testTask5ClaimAssertionAndReadyOrderCannotBeMovedOrMadeVacuous',
            'testTask5ClaimRequiresHashFailureAndLiteralFirstAndLastPrefixTuples',
            'testTask5CleanupArmDispatchAndCompletionUnknownStayOneShotAndSticky',
            'testTask5CleanupInterpreterRejectsEraseInPlaceOfCloseBeforeInnerCas',
            'testTask5CleanupPreflightRejectsHundredKBackslashPrefixWithoutOom',
            'testTask5CleanupPreflightRejectsTwentyFiveKBackslashPrefixBeforeErase',
            'testTask5CommandArgumentsRoundTripEmptyLfQuoteCommaAndBackslashOnce',
            'testTask5CompleteEncodedLoadWireAcceptsExactLimitAndRejectsLimitPlusOne',
            'testTask5EveryEligibleCleanupPrefixStoresExactWireBeforeEraseAndDispatchesWithoutRebuild',
            'testTask5EveryPhaseArmIsOneAtomicWaFencedCallbackWithExactCapabilityWrite',
            'testTask5EveryPostEraseClassificationUsesTheClosedBriefVocabulary',
            'testTask5ForeignTransactionLocalIdOrTupleDriftCannotEnterCleanup',
            'testTask5HardFenceOpensOnlyForACompleteImmutableObligationWithoutSending',
            'testTask5LateHookWrapperFenceAndReleaseCannotWriteAfterCapabilityFirstCleanup',
            'testTask5LoadWrapperCannotUseLegacySchedulerOrRegisterAfterBeginOrLoad',
            'testLifecycleAttestationReadsSafeCoherentLedgerBeforePrivacyProbe',
            'testTask5LostArmReplyNeverAuthorizesDispatchFromLaterKeys',
            'testTask5LostWrapperReplyBeforeBeginStaysStickyAndNeverSecondLoads',
            'testTask5MissingReservedOrUnsortedGenericKeysCannotEnterCreationPlans',
            'testTask5OmittingAnyBaselineCreationFieldBreaksExactCandidateAndRollbackPlans',
            'testTask5ReadyEmptyWrongAckAndHashFailureNeverBecomePartialCleanup',
            'testTask5RollbackRequiresExactCleanupDoneExitAndFreshAbsence',
            'testTask5RollbackTerminalFailuresNeverCleanupOrThirdLoad',
            'testTask5RollbackUsesOriginalBytesAndDistinctRaRbRfFencePath',
            'testTask5RunBuildsCompleteImmutableObligationBeforeOldCommit',
            'testTask5ScheduleBuildFailureCannotDispatchCandidateLoad',
            'testTask5TerminalCleanupIsCapabilityFirstCanonicalAndWaFenced',
            'testTask5TopologyAssertionRejectsUnsupportedNormalizedMissingAndExtraRows',
            'testTask5UnknownFenceRetainsTheMatchingCapabilityAndNeverSecondLoads',
            'testTask5WorkerNeverAddsDStartAfterLoadStart',
            'testWorkerFailureRecorderPersistsOnlyCanonicalHashAndClosedReason',
            'testTheShippedTeardownIsFiveSecondsAndThePollAQuarterSecond',
            'testTheTeardownDeadlineIsNotNarrowedToAnInt',
            'testDelayedReceiptsArePolledAtTheDeclaredInterval',
            'testSuccessfulFenceWaitWritesNoRecoveryLine',
        ];
        $expectedPreTask = [
            'testAllThreeInsertVariantsShareTheMarkerAndAckHead',
            'testAnAwkwardScriptOrPhpPathCannotChangeTheLaunchArgvShape',
            'testBencodeScannerAcceptsExactDepthAndComplexityThenRejectsNext',
            'testBencodeScannerAcceptsUnsortedSourceAndRetainsOffsetDescriptors',
            'testBencodeScannerRejectsMalformedTrailingNoncanonicalAndDuplicateKeys',
            'testBencodeScannerRequiresOneRawInfoValueWithTheExpectedSha1',
            'testBoundedReaderAcceptsEmptyCapMinusOneAndExactCapButRejectsCapPlusOne',
            'testBoundedReaderOpensOnePlainRegularTargetAndAcceptsItsSymlink',
            'testBoundedReaderRejectsFalseEmptyAndPositiveShortNonEofReads',
            'testBoundedReaderRejectsOpenWrapperStatAndNonRegularModesBeforeRead',
            'testCandidateAppenderBoundsRawAndGeneratedSlicesAndRejectsCrossing',
            'testCandidateBuilderAcceptsExactCapAndRejectsRawSpanPlusNarrowCapPlusOne',
            'testCandidateLengthUsesStableSubtractBeforeAddAtExactCap',
            'testCandidateRewriteChangesOnlyTrackersAndPreservesRawProtectedSpans',
            'testCanonicalHistoricalSafetyAndDeferActionsShareTheFrozenGrammar',
            'testCapturedCoherentLedgerReadsBindListsMapsAndOwnKeyOrder',
            'testCapturedDirectIntegerTagsAndFaultsRemainRequestSpecific',
            'testCapturedDirectStringResponsesSelectTheirMeasuredSerializerFamily',
            'testCapturedDownloadRowsEnforceExactWidthAndUppercaseIdentities',
            'testCapturedFamilyOneMalformedStructLedgerValueStaysMalformed',
            'testCapturedFamilyOneNestedEventStructRemainsRejected',
            'testCapturedFamilyOneStructLedgerValueIsReceiptCorruption',
            'testCapturedGenericMapsDecodeEntitiesOnceAndPreserveEmptyAndLfStrings',
            'testCapturedMemberFaultDoesNotHideTheAdjacentLaterSuccess',
            'testCapturedMetainfoBytesCannotBeReinterpretedAsAFilesystemPath',
            'testCapturedTrackerRowsRequireStringThenFourExplicitI8Cells',
            'testCliValidationAcceptsOnlyAnAuthenticatedDenseHandoff',
            'testCliValidationRejectsNonStringsAndTrailingNewlines',
            'testCommandModelRejectsAnAcquiredBodyMissingItsOwnerWrite',
            'testCursorCountersAcceptExactValueAndMemberMaximaThenRejectNext',
            'testDecodedTextAcceptsExactMaxAndRejectsMaxPlusOne',
            'testDeferredReplayClearsBeforeScanAndLaunchesTheExactFreshLocalId',
            'testDeferredReplayDistinguishesCheckerMarkerFromUserLabel',
            'testDeferredReplayClearsDqBeforeDirectScanAndPreservesUnknownOrStaleDi',
            'testDeferredReplayDeletesOnlyAKnownStaleDiAndUnknownScanPreservesIt',
            'testDeferredReplayLateDqAbaMakesFinalReleaseANoOp',
            'testDirectAdapterExposesOnlyTheClosedHistoricalRequestBinding',
            'testDirectAdapterNeverRetriesNullMalformedFaultOrDelayedRawReplies',
            'testDirectAdapterUsesOneRawOptionsCallAcrossOptionalLimits',
            'testDirectHistoricalClassifierEnforcesExpectedActionByteBoundary',
            'testDoneAcquireCommandModelReadsBackExactSoleSafetyOwner',
            'testDoneAcquireRejectsCooperativeValueAndProfileDriftWithoutWrites',
            'testDonePendingCancellationAndWorkerAdoptionRaceShareOneCasBoundary',
            'testExistingLedgerPrivacyProbeBindsItsMeasuredSerializerFamily',
            'testFinalCandidateRescanRejectsInfoTrackerAndProtectedSpanMutations',
            'testFirstLedgerInsertionBindsItsMeasuredSerializerFamily',
            'testFrozenLegacyV1BodiesRemainLiteralV2RejectionEvidence',
            'testHistoricalAuthorityRejectsInvalidCallerInputBeforeAnyRpc',
            'testHistoricalB5BuilderIsByteIdenticalToTheFrozenRequest',
            'testHistoricalClassifierMapsEightObservationsToExactlySixPhases',
            'testHistoricalClassifierRejectsProfileClaimEpochAndOwnerInvalidStates',
            'testHistoricalClassifierValidatesRecoveryBeforeLedgerAndRequiresPvOutsideBootstrap',
            'testHistoricalEmptyDigestVectorsAreHardCodedIndependentKnownAnswers',
            'testHistoricalNaturalB5MemberFaultsRejectTheWholeMeasuredSample',
            'testHistoricalProfileClaimApplicationBoundaryIsExactAndGeneric',
            'testHistoricalRecoveryDecisionProjectionAcceptsExactMaxUnderBoundedMemory',
            'testHistoricalRecoveryRowsRetainOnePackedBoundedBuffer',
            'testHistoricalRefusalPrecedenceKeepsBusyBehindTrustDriftAndSemantics',
            'testHistoricalSyntheticLedgerCapturesProjectTypedStreamsButRemainNonProduction',
            'testHistoricalTypedFailureSeparatesLedgerFaultsFromMalformedRaw',
            'testImportOnlyDeclaresTheCliBoundaryWithoutRuntimeDependencies',
            'testInvalidCliArgvExitsBeforeLoadingOrWritingRuntimeDependencies',
            'testLifecycleAcceptedResponseLossIsOneShotAndKeepsOwnerSticky',
            'testLifecycleBootstrapAcquireIsOneAtomicTypedCallbackWithTaFirst',
            'testLifecycleCallbackFaultIsOneRawOptionsRequest',
            'testLifecycleContainmentSetsMaBeforeEveryOverwriteAndKeepsLiveReceipts',
            'testLifecycleCurrentAcquireKeepsAnUnchangedPreparedClaimSatisfiable',
            'testLifecycleCurrentAcquireRotatesSampledEpochAndOnlyChangedClaim',
            'testLifecycleDirectMutationClassifiesATopLevelFault',
            'testLifecycleDoneAcquireRequiresOwnSoleFunctionalProfile',
            'testLifecycleDoneCancellationLinearizesPendingVersusAdoptedWorker',
            'testLifecycleDoneDoesNotBlindlyDeleteAPendingWorkerLease',
            'testLifecycleDoneKeepsTheSafetyOwnerStickyWhenALedgerReadIsUnknown',
            'testLifecycleFinalizationDeletesHooksDirectlyAndTaLast',
            'testLifecycleInitDoesNotActivateFunctionalHooksAfterUnknownDeferredRead',
            'testLifecycleInitNeverDeletesAnUnresolvedDeferredInsert',
            'testLifecycleLateDqBlocksReleaseAndAdapterHasNoGenericMutationSurface',
            'testLifecycleMulticallRejectsACompletedBatchContainingOneFaultSlot',
            'testLifecycleRejectsSerializerFamilyDriftBeforeAnyMutation',
            'testLifecycleUsesTheAcceptedHistoricalFamilyBeforeItsFirstMutation',
            'testMetainfoAuthorityReturnsNoChangeWithoutAllocatingACandidate',
            'testMetainfoAuthorityUsesOneCapturedBytesTorrentAfterHashGateAndNeverRereadsPath',
            'testOpaqueDepthAcceptsExactMaxAndRejectsMaxPlusOne',
            'testPendingCancellationKeepsEveryUnexpectedScalarSticky',
            'testProjectedOutputAcceptsExactMaxAndRejectsMaxPlusOne',
            'testPublicHistoricalClassifierRechecksCountsAndStringActionDigest',
            'testReadyOnlyReceiptsBlockInitDoneAndContainmentRelease',
            'testRecoveryRowCardinalityAcceptsExactMaxAndRejectsMaxPlusOne',
            'testRecoveryRows4ProjectsTheFrozenMarkerAckDecisionTableCompactly',
            'testRecoveryRows4RejectsTruncatedExtraDuplicateAndUnorderedPackedRecords',
            'testRecoverySchedulerCommandsComeFromTheActiveVersionMap',
            'testRecoverySchedulerResolverRejectsUnexpectedRuntimeMappings',
            'testRequestSpecificPlansRejectDirectAndMemberShapeSwaps',
            'testRestrictedCodecRejectsNamedRawXmlAndSchemaMutations',
            'testRetainedNamesAcceptExactMaxAndRejectMaxPlusOne',
            'testSourceAdapterExposesOnlyThreeClosedReadsThroughTheRawBoundary',
            'testSourceMissingTargetHasADedicatedTerminalClassification',
            'testSourceScalarBatchUsesTheCapturedTwentyThreeMemberWireContract',
            'testSourceScalarTopLevelFaultRemainsAnRpcFault',
            'testSourceSelectionAndInitialOwnershipLifecycleGuardsAreFailClosed',
            'testSourceSnapshotRetriesOnlyCompleteRoundsWithoutMixingSamples',
            'testStableHistoricalBindingReadsExactlyTwiceAndExposesOnlySampleTwoDecision',
            'testStableHistoricalBindingSuppressesConsumerOnFailuresAndRetainedFieldDrift',
            'testStableSourceSnapshotBracketsCanonicalMapAndTrackerPairs',
            'testTask3CapabilitiesRemainReadableThroughCandidateAndRollbackFences',
            'testTask3DaemonPreflightCollapsesEveryUntrustedOutcomeBeforeArm',
            'testTask3DaemonPreflightSendsExactlyTwoNoShellNonceHashProbes',
            'testTask3FailuresStayRpcFreeAndCreateNoCandidateArtifacts',
            'testTask3ImmutableStageCreatesDistinctUnlinkedCapabilitiesWithBoundedShortWrites',
            'testTask3ImmutableStagePreservesADirectoryWhoseIdentityDrifts',
            'testTask3ImmutableStageRejectsFalseZeroOvercountAndFlushFailures',
            'testTask3ImmutableStageRejectsFileIdentityModeOwnerAndLinkDrift',
            'testTask3ImmutableStageRequiresOneExactProcfdIdentityPerHandle',
            'testTask3LoadRpcReplyCannotCloseAHandleBeforeTheObservedFence',
            'testTask3RecoveryPreflightFailureOccursBeforeEraseArmOrOldMutation',
            'testTask3SourceKeepsOneOpenPreflightAndBoundedRawSpanAllocation',
            'testTask4AtomicCommitBuilderFreezesEveryOuterAndInnerCasDimension',
            'testTask4BoundedCommitBuilderOwnsExactEscapedWireAndCap',
            'testTask4CommitCapRefusesBeforeArmOrCommitTransport',
            'testTask4CommitDispatchUsesOneShotArmAndOneConditionalCommand',
            'testTask4PreacceptConnectFailureNeedsExactNoBeginAndUnchangedOwner',
            'testTask4CommitSkippedUsesTypedReleaseAndCleanupWithoutSplitWrites',
            'testTask4CommitUncertaintyNeverEntersReleaseOrCleanup',
            'testTask4DuplicateEnabledTrackerUrlIsRejected',
            'testTask4FiveBuilderFailuresAbortThenReleaseThenCleanup',
            'testTask4FreshObservationIsFullStableAndReadOnly',
            'testTask4MaximumTrackerDryRefusalIsFastAtLiteral128M',
            'testTask4NoChangeSucceedsOnlyAfterReleasedAndCleanHandoff',
            'testTask4OnlyExactUnsupportedFenceMayDisposeBeforeArm',
            'testTask4OriginalHandoffDisposalDecisionIsBoundedAndOneShot',
            'testTask4OuterAndInnerCasFreezeAllMutableGenerationDimensions',
            'testTask4OversizedCommitDryPassIsBoundedAt128MWithoutMaterialisation',
            'testTask4PendingCleanupDirectHelperStopsBeforeAnyRetry',
            'testTask4Real1024PairRunClosesCapabilitiesBeforeSafeCleanup',
            'testTask4ReleaseAndCleanupCallbacksAreExactOrderedSingleCommands',
            'testTask4ReleaseReconciliationIsOneShotAcrossNineOutcomes',
            'testTask4ResponseLostReconciliationNeverMutatesOrRedispatches',
            'testTask4RunCannotReachEraseBeforeTask5DurableFenceExists',
            'testTask4RunDisposesEveryReachablePreFenceFailure',
            'testTask4RunRecordsOnlyClosedProducerFailureVocabulary',
            'testTask4RunReportsUnconfirmedCleanupInsteadOfHandledBuilderFailure',
            'testTask4SortedTrackerIndexesPreserveRepeatedTupleWire',
            'testTask4TerminalCleanupFencesWaAndBoundsSuffixRetry',
            'testTask4TerminalCleanupUnavailableAfterSuffixIsUnconfirmedAndStops',
            'testTask4TypedReleaseAndCleanupAdaptersEachSendOneStringScalar',
            'testTask4UnexpectedReleaseScalarAlsoObservesExactlyOnceWithoutReplay',
            'testTask5InitAndDoneWiringUsesImportOnlyAndAvoidsLegacyHooks',
            'testTask5LifecycleCoordinatorBootstrapInstallFlow',
            'testTask5LifecycleCoordinatorDoneTeardownFlow',
            'testTask5LifecycleCoordinatorDoneWithActiveWorkersTimesOut',
            'testTask5LifecycleCoordinatorInitMultiProfileContainment',
            'testTask6CommitOldGenerationOuterCasMismatchReleasesHandoffAndSkipsCommit',
            'testTask6CommitOldGenerationSuccessQuiescesAndErasesWithEdExReceipts',
            'testTask6RecoveryCoordinatorDeclaredAndAdoptsWorker',
            'testTask6WorkerAdoptionThreeWayLogic',
            'testTask7CandidateLoadAndConfirmationWithTerminalCleanup',
            'testTask7CandidatePartialFailureTriggersCleanupAndRollback',
            'testTheFunctionalInsertActionComposesTheFrozenOrdinaryGrammar',
            'testTheFunctionalInsertActionNeverStopsClosesOrErasesADownload',
            'testTheFunctionalInsertActionOrdersItsReceiptsAroundTheLaunch',
            'testTorrentProjectionMapsDecodeFailureAndRejectsNonStringTrackerShapes',
            'testTorrentProjectionNormalizesSparseLegacyTrackerMutations',
            'testTorrentProjectionRejectsAnEmptyDeletionPatternDeterministically',
            'testTorrentProjectionStopsAfterFirstMatchingDeletionPattern',
            'testRealCliUsesConfiguredScgiSocketWithoutPreseededGlobals',
            'testWorkerTransactionCollisionReadNeverTreatsUnknownAsEmpty',
        ];
        $runtime = [];
        $reflection = new ReflectionClass('RetrackersUpdateTest');
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() === 'RetrackersUpdateTest'
                && strncmp($method->getName(), 'test', 4) === 0) {
                $runtime[] = $method->getName();
            }
        }
        $expected = array_merge($expectedPreTask, $added);
        $unexpected = array_values(array_diff($runtime, $expected));
        $missing = array_values(array_diff($expected, $runtime));
        $duplicateExpected = array_values(array_diff_assoc($expected, array_unique($expected)));
        $duplicateRuntime = array_values(array_diff_assoc($runtime, array_unique($runtime)));
        $matches = !$unexpected && !$missing && !$duplicateExpected && !$duplicateRuntime;
        $detail = $matches ? '' : '; unexpected: ' . implode(', ', $unexpected)
            . '; missing: ' . implode(', ', $missing)
            . '; duplicate expected: ' . implode(', ', $duplicateExpected)
            . '; duplicate runtime: ' . implode(', ', $duplicateRuntime);
        $this->assertTrue(
            $matches,
            'the one-pass generated runner retains every frozen pre-task public method exactly once' . $detail,
        );
    }
    private function capturedRaw($name)
    {
        // The source-scalar entries are literal disposable-daemon replies to the
        // 6326-byte request with SHA-256 4311065f69e432a96cca199ff0cf0eae63b953b816675bf39bb90bd34530a357.
        $captures = [
            'rt098-source-scalar23-missing' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiA0NjMwDQoNCjw/eG1sIHZlcnNpb249IjEuMCIgZW5jb2Rpbmc9IlVURi04Ij8+DQo8bWV0aG9kUmVzcG9uc2U+DQo8cGFyYW1zPg0KPHBhcmFtPjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPHZhbHVlPjxzdHJpbmc+L2F1ZGl0L3J0MDk4LW1pc3Npbmctc2Vzc2lvbi88L3N0cmluZz48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT4NCjx2YWx1ZT48c3RydWN0Pg0KPG1lbWJlcj48bmFtZT5mYXVsdENvZGU8L25hbWU+DQo8dmFsdWU+PGk0Pi01MDE8L2k0PjwvdmFsdWU+PC9tZW1iZXI+DQo8bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPg0KPHZhbHVlPjxzdHJpbmc+Q291bGQgbm90IGZpbmQgaW5mby1oYXNoLjwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+DQo8L3N0cnVjdD48L3ZhbHVlPg0KPHZhbHVlPjxzdHJ1Y3Q+DQo8bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT4NCjx2YWx1ZT48aTQ+LTUwMTwvaTQ+PC92YWx1ZT48L21lbWJlcj4NCjxtZW1iZXI+PG5hbWU+ZmF1bHRTdHJpbmc8L25hbWU+DQo8dmFsdWU+PHN0cmluZz5Db3VsZCBub3QgZmluZCBpbmZvLWhhc2guPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj4NCjwvc3RydWN0PjwvdmFsdWU+DQo8dmFsdWU+PHN0cnVjdD4NCjxtZW1iZXI+PG5hbWU+ZmF1bHRDb2RlPC9uYW1lPg0KPHZhbHVlPjxpND4tNTAxPC9pND48L3ZhbHVlPjwvbWVtYmVyPg0KPG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT4NCjx2YWx1ZT48c3RyaW5nPkNvdWxkIG5vdCBmaW5kIGluZm8taGFzaC48L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPg0KPC9zdHJ1Y3Q+PC92YWx1ZT4NCjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PHN0cmluZz4vYXVkaXQvcnQwOTgtbWlzc2luZy1kYXRhPC9zdHJpbmc+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8dmFsdWU+PHN0cnVjdD4NCjxtZW1iZXI+PG5hbWU+ZmF1bHRDb2RlPC9uYW1lPg0KPHZhbHVlPjxpND4tNTAxPC9pND48L3ZhbHVlPjwvbWVtYmVyPg0KPG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT4NCjx2YWx1ZT48c3RyaW5nPkNvdWxkIG5vdCBmaW5kIGluZm8taGFzaC48L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPg0KPC9zdHJ1Y3Q+PC92YWx1ZT4NCjx2YWx1ZT48c3RydWN0Pg0KPG1lbWJlcj48bmFtZT5mYXVsdENvZGU8L25hbWU+DQo8dmFsdWU+PGk0Pi01MDE8L2k0PjwvdmFsdWU+PC9tZW1iZXI+DQo8bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPg0KPHZhbHVlPjxzdHJpbmc+Q291bGQgbm90IGZpbmQgaW5mby1oYXNoLjwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+DQo8L3N0cnVjdD48L3ZhbHVlPg0KPHZhbHVlPjxzdHJ1Y3Q+DQo8bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT4NCjx2YWx1ZT48aTQ+LTUwMTwvaTQ+PC92YWx1ZT48L21lbWJlcj4NCjxtZW1iZXI+PG5hbWU+ZmF1bHRTdHJpbmc8L25hbWU+DQo8dmFsdWU+PHN0cmluZz5Db3VsZCBub3QgZmluZCBpbmZvLWhhc2guPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj4NCjwvc3RydWN0PjwvdmFsdWU+DQo8dmFsdWU+PHN0cnVjdD4NCjxtZW1iZXI+PG5hbWU+ZmF1bHRDb2RlPC9uYW1lPg0KPHZhbHVlPjxpND4tNTAxPC9pND48L3ZhbHVlPjwvbWVtYmVyPg0KPG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT4NCjx2YWx1ZT48c3RyaW5nPkNvdWxkIG5vdCBmaW5kIGluZm8taGFzaC48L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPg0KPC9zdHJ1Y3Q+PC92YWx1ZT4NCjx2YWx1ZT48c3RydWN0Pg0KPG1lbWJlcj48bmFtZT5mYXVsdENvZGU8L25hbWU+DQo8dmFsdWU+PGk0Pi01MDE8L2k0PjwvdmFsdWU+PC9tZW1iZXI+DQo8bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPg0KPHZhbHVlPjxzdHJpbmc+Q291bGQgbm90IGZpbmQgaW5mby1oYXNoLjwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+DQo8L3N0cnVjdD48L3ZhbHVlPg0KPHZhbHVlPjxzdHJ1Y3Q+DQo8bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT4NCjx2YWx1ZT48aTQ+LTUwMTwvaTQ+PC92YWx1ZT48L21lbWJlcj4NCjxtZW1iZXI+PG5hbWU+ZmF1bHRTdHJpbmc8L25hbWU+DQo8dmFsdWU+PHN0cmluZz5Db3VsZCBub3QgZmluZCBpbmZvLWhhc2guPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj4NCjwvc3RydWN0PjwvdmFsdWU+DQo8dmFsdWU+PHN0cnVjdD4NCjxtZW1iZXI+PG5hbWU+ZmF1bHRDb2RlPC9uYW1lPg0KPHZhbHVlPjxpND4tNTAxPC9pND48L3ZhbHVlPjwvbWVtYmVyPg0KPG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT4NCjx2YWx1ZT48c3RyaW5nPkNvdWxkIG5vdCBmaW5kIGluZm8taGFzaC48L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPg0KPC9zdHJ1Y3Q+PC92YWx1ZT4NCjx2YWx1ZT48c3RydWN0Pg0KPG1lbWJlcj48bmFtZT5mYXVsdENvZGU8L25hbWU+DQo8dmFsdWU+PGk0Pi01MDE8L2k0PjwvdmFsdWU+PC9tZW1iZXI+DQo8bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPg0KPHZhbHVlPjxzdHJpbmc+Q291bGQgbm90IGZpbmQgaW5mby1oYXNoLjwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+DQo8L3N0cnVjdD48L3ZhbHVlPg0KPHZhbHVlPjxzdHJ1Y3Q+DQo8bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT4NCjx2YWx1ZT48aTQ+LTUwMTwvaTQ+PC92YWx1ZT48L21lbWJlcj4NCjxtZW1iZXI+PG5hbWU+ZmF1bHRTdHJpbmc8L25hbWU+DQo8dmFsdWU+PHN0cmluZz5Db3VsZCBub3QgZmluZCBpbmZvLWhhc2guPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj4NCjwvc3RydWN0PjwvdmFsdWU+DQo8dmFsdWU+PHN0cnVjdD4NCjxtZW1iZXI+PG5hbWU+ZmF1bHRDb2RlPC9uYW1lPg0KPHZhbHVlPjxpND4tNTAxPC9pND48L3ZhbHVlPjwvbWVtYmVyPg0KPG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT4NCjx2YWx1ZT48c3RyaW5nPkNvdWxkIG5vdCBmaW5kIGluZm8taGFzaC48L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPg0KPC9zdHJ1Y3Q+PC92YWx1ZT4NCjx2YWx1ZT48c3RydWN0Pg0KPG1lbWJlcj48bmFtZT5mYXVsdENvZGU8L25hbWU+DQo8dmFsdWU+PGk0Pi01MDE8L2k0PjwvdmFsdWU+PC9tZW1iZXI+DQo8bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPg0KPHZhbHVlPjxzdHJpbmc+Q291bGQgbm90IGZpbmQgaW5mby1oYXNoLjwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+DQo8L3N0cnVjdD48L3ZhbHVlPg0KPHZhbHVlPjxzdHJ1Y3Q+DQo8bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT4NCjx2YWx1ZT48aTQ+LTUwMTwvaTQ+PC92YWx1ZT48L21lbWJlcj4NCjxtZW1iZXI+PG5hbWU+ZmF1bHRTdHJpbmc8L25hbWU+DQo8dmFsdWU+PHN0cmluZz5Db3VsZCBub3QgZmluZCBpbmZvLWhhc2guPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj4NCjwvc3RydWN0PjwvdmFsdWU+DQo8dmFsdWU+PHN0cnVjdD4NCjxtZW1iZXI+PG5hbWU+ZmF1bHRDb2RlPC9uYW1lPg0KPHZhbHVlPjxpND4tNTAxPC9pND48L3ZhbHVlPjwvbWVtYmVyPg0KPG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT4NCjx2YWx1ZT48c3RyaW5nPkNvdWxkIG5vdCBmaW5kIGluZm8taGFzaC48L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPg0KPC9zdHJ1Y3Q+PC92YWx1ZT4NCjx2YWx1ZT48c3RydWN0Pg0KPG1lbWJlcj48bmFtZT5mYXVsdENvZGU8L25hbWU+DQo8dmFsdWU+PGk0Pi01MDE8L2k0PjwvdmFsdWU+PC9tZW1iZXI+DQo8bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPg0KPHZhbHVlPjxzdHJpbmc+Q291bGQgbm90IGZpbmQgaW5mby1oYXNoLjwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+DQo8L3N0cnVjdD48L3ZhbHVlPg0KPHZhbHVlPjxzdHJ1Y3Q+DQo8bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT4NCjx2YWx1ZT48aTQ+LTUwMTwvaTQ+PC92YWx1ZT48L21lbWJlcj4NCjxtZW1iZXI+PG5hbWU+ZmF1bHRTdHJpbmc8L25hbWU+DQo8dmFsdWU+PHN0cmluZz5Db3VsZCBub3QgZmluZCBpbmZvLWhhc2guPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj4NCjwvc3RydWN0PjwvdmFsdWU+DQo8dmFsdWU+PHN0cnVjdD4NCjxtZW1iZXI+PG5hbWU+ZmF1bHRDb2RlPC9uYW1lPg0KPHZhbHVlPjxpND4tNTAxPC9pND48L3ZhbHVlPjwvbWVtYmVyPg0KPG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT4NCjx2YWx1ZT48c3RyaW5nPkNvdWxkIG5vdCBmaW5kIGluZm8taGFzaC48L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPg0KPC9zdHJ1Y3Q+PC92YWx1ZT4NCjx2YWx1ZT48c3RydWN0Pg0KPG1lbWJlcj48bmFtZT5mYXVsdENvZGU8L25hbWU+DQo8dmFsdWU+PGk0Pi01MDE8L2k0PjwvdmFsdWU+PC9tZW1iZXI+DQo8bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPg0KPHZhbHVlPjxzdHJpbmc+Q291bGQgbm90IGZpbmQgaW5mby1oYXNoLjwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+DQo8L3N0cnVjdD48L3ZhbHVlPg0KPHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48aTg+MTwvaTg+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPjwvcGFyYW0+DQo8L3BhcmFtcz4NCjwvbWV0aG9kUmVzcG9uc2U+DQo=',
            'rt1621-source-scalar23-missing' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiA0NTk3DQoNCjw/eG1sIHZlcnNpb249IjEuMCI/PjxtZXRob2RSZXNwb25zZT48cGFyYW1zPjxwYXJhbT48dmFsdWU+PGFycmF5PjxkYXRhPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxzdHJpbmc+L2RhdGEvLnNlc3Npb24vPC9zdHJpbmc+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjx2YWx1ZT48c3RydWN0PjxtZW1iZXI+PG5hbWU+ZmF1bHRDb2RlPC9uYW1lPjx2YWx1ZT48aTg+LTUwMDwvaTg+PC92YWx1ZT48L21lbWJlcj48bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPjx2YWx1ZT48c3RyaW5nPmludmFsaWQgcGFyYW1ldGVyczogaW5mby1oYXNoIG5vdCBmb3VuZDwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+PC9zdHJ1Y3Q+PC92YWx1ZT48dmFsdWU+PHN0cnVjdD48bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT48dmFsdWU+PGk4Pi01MDA8L2k4PjwvdmFsdWU+PC9tZW1iZXI+PG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT48dmFsdWU+PHN0cmluZz5pbnZhbGlkIHBhcmFtZXRlcnM6IGluZm8taGFzaCBub3QgZm91bmQ8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPjwvc3RydWN0PjwvdmFsdWU+PHZhbHVlPjxzdHJ1Y3Q+PG1lbWJlcj48bmFtZT5mYXVsdENvZGU8L25hbWU+PHZhbHVlPjxpOD4tNTAwPC9pOD48L3ZhbHVlPjwvbWVtYmVyPjxtZW1iZXI+PG5hbWU+ZmF1bHRTdHJpbmc8L25hbWU+PHZhbHVlPjxzdHJpbmc+aW52YWxpZCBwYXJhbWV0ZXJzOiBpbmZvLWhhc2ggbm90IGZvdW5kPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj48L3N0cnVjdD48L3ZhbHVlPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxzdHJpbmc+L2RhdGEvZG93bmxvYWRzPC9zdHJpbmc+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjx2YWx1ZT48c3RydWN0PjxtZW1iZXI+PG5hbWU+ZmF1bHRDb2RlPC9uYW1lPjx2YWx1ZT48aTg+LTUwMDwvaTg+PC92YWx1ZT48L21lbWJlcj48bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPjx2YWx1ZT48c3RyaW5nPmludmFsaWQgcGFyYW1ldGVyczogaW5mby1oYXNoIG5vdCBmb3VuZDwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+PC9zdHJ1Y3Q+PC92YWx1ZT48dmFsdWU+PHN0cnVjdD48bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT48dmFsdWU+PGk4Pi01MDA8L2k4PjwvdmFsdWU+PC9tZW1iZXI+PG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT48dmFsdWU+PHN0cmluZz5pbnZhbGlkIHBhcmFtZXRlcnM6IGluZm8taGFzaCBub3QgZm91bmQ8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPjwvc3RydWN0PjwvdmFsdWU+PHZhbHVlPjxzdHJ1Y3Q+PG1lbWJlcj48bmFtZT5mYXVsdENvZGU8L25hbWU+PHZhbHVlPjxpOD4tNTAwPC9pOD48L3ZhbHVlPjwvbWVtYmVyPjxtZW1iZXI+PG5hbWU+ZmF1bHRTdHJpbmc8L25hbWU+PHZhbHVlPjxzdHJpbmc+aW52YWxpZCBwYXJhbWV0ZXJzOiBpbmZvLWhhc2ggbm90IGZvdW5kPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj48L3N0cnVjdD48L3ZhbHVlPjx2YWx1ZT48c3RydWN0PjxtZW1iZXI+PG5hbWU+ZmF1bHRDb2RlPC9uYW1lPjx2YWx1ZT48aTg+LTUwMDwvaTg+PC92YWx1ZT48L21lbWJlcj48bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPjx2YWx1ZT48c3RyaW5nPmludmFsaWQgcGFyYW1ldGVyczogaW5mby1oYXNoIG5vdCBmb3VuZDwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+PC9zdHJ1Y3Q+PC92YWx1ZT48dmFsdWU+PHN0cnVjdD48bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT48dmFsdWU+PGk4Pi01MDA8L2k4PjwvdmFsdWU+PC9tZW1iZXI+PG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT48dmFsdWU+PHN0cmluZz5pbnZhbGlkIHBhcmFtZXRlcnM6IGluZm8taGFzaCBub3QgZm91bmQ8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPjwvc3RydWN0PjwvdmFsdWU+PHZhbHVlPjxzdHJ1Y3Q+PG1lbWJlcj48bmFtZT5mYXVsdENvZGU8L25hbWU+PHZhbHVlPjxpOD4tNTAwPC9pOD48L3ZhbHVlPjwvbWVtYmVyPjxtZW1iZXI+PG5hbWU+ZmF1bHRTdHJpbmc8L25hbWU+PHZhbHVlPjxzdHJpbmc+aW52YWxpZCBwYXJhbWV0ZXJzOiBpbmZvLWhhc2ggbm90IGZvdW5kPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj48L3N0cnVjdD48L3ZhbHVlPjx2YWx1ZT48c3RydWN0PjxtZW1iZXI+PG5hbWU+ZmF1bHRDb2RlPC9uYW1lPjx2YWx1ZT48aTg+LTUwMDwvaTg+PC92YWx1ZT48L21lbWJlcj48bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPjx2YWx1ZT48c3RyaW5nPmludmFsaWQgcGFyYW1ldGVyczogaW5mby1oYXNoIG5vdCBmb3VuZDwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+PC9zdHJ1Y3Q+PC92YWx1ZT48dmFsdWU+PHN0cnVjdD48bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT48dmFsdWU+PGk4Pi01MDA8L2k4PjwvdmFsdWU+PC9tZW1iZXI+PG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT48dmFsdWU+PHN0cmluZz5pbnZhbGlkIHBhcmFtZXRlcnM6IGluZm8taGFzaCBub3QgZm91bmQ8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPjwvc3RydWN0PjwvdmFsdWU+PHZhbHVlPjxzdHJ1Y3Q+PG1lbWJlcj48bmFtZT5mYXVsdENvZGU8L25hbWU+PHZhbHVlPjxpOD4tNTAwPC9pOD48L3ZhbHVlPjwvbWVtYmVyPjxtZW1iZXI+PG5hbWU+ZmF1bHRTdHJpbmc8L25hbWU+PHZhbHVlPjxzdHJpbmc+aW52YWxpZCBwYXJhbWV0ZXJzOiBpbmZvLWhhc2ggbm90IGZvdW5kPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj48L3N0cnVjdD48L3ZhbHVlPjx2YWx1ZT48c3RydWN0PjxtZW1iZXI+PG5hbWU+ZmF1bHRDb2RlPC9uYW1lPjx2YWx1ZT48aTg+LTUwMDwvaTg+PC92YWx1ZT48L21lbWJlcj48bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPjx2YWx1ZT48c3RyaW5nPmludmFsaWQgcGFyYW1ldGVyczogaW5mby1oYXNoIG5vdCBmb3VuZDwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+PC9zdHJ1Y3Q+PC92YWx1ZT48dmFsdWU+PHN0cnVjdD48bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT48dmFsdWU+PGk4Pi01MDA8L2k4PjwvdmFsdWU+PC9tZW1iZXI+PG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT48dmFsdWU+PHN0cmluZz5pbnZhbGlkIHBhcmFtZXRlcnM6IGluZm8taGFzaCBub3QgZm91bmQ8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPjwvc3RydWN0PjwvdmFsdWU+PHZhbHVlPjxzdHJ1Y3Q+PG1lbWJlcj48bmFtZT5mYXVsdENvZGU8L25hbWU+PHZhbHVlPjxpOD4tNTAwPC9pOD48L3ZhbHVlPjwvbWVtYmVyPjxtZW1iZXI+PG5hbWU+ZmF1bHRTdHJpbmc8L25hbWU+PHZhbHVlPjxzdHJpbmc+aW52YWxpZCBwYXJhbWV0ZXJzOiBpbmZvLWhhc2ggbm90IGZvdW5kPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj48L3N0cnVjdD48L3ZhbHVlPjx2YWx1ZT48c3RydWN0PjxtZW1iZXI+PG5hbWU+ZmF1bHRDb2RlPC9uYW1lPjx2YWx1ZT48aTg+LTUwMDwvaTg+PC92YWx1ZT48L21lbWJlcj48bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPjx2YWx1ZT48c3RyaW5nPmludmFsaWQgcGFyYW1ldGVyczogaW5mby1oYXNoIG5vdCBmb3VuZDwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+PC9zdHJ1Y3Q+PC92YWx1ZT48dmFsdWU+PHN0cnVjdD48bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT48dmFsdWU+PGk4Pi01MDA8L2k4PjwvdmFsdWU+PC9tZW1iZXI+PG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT48dmFsdWU+PHN0cmluZz5pbnZhbGlkIHBhcmFtZXRlcnM6IGluZm8taGFzaCBub3QgZm91bmQ8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPjwvc3RydWN0PjwvdmFsdWU+PHZhbHVlPjxzdHJ1Y3Q+PG1lbWJlcj48bmFtZT5mYXVsdENvZGU8L25hbWU+PHZhbHVlPjxpOD4tNTAwPC9pOD48L3ZhbHVlPjwvbWVtYmVyPjxtZW1iZXI+PG5hbWU+ZmF1bHRTdHJpbmc8L25hbWU+PHZhbHVlPjxzdHJpbmc+aW52YWxpZCBwYXJhbWV0ZXJzOiBpbmZvLWhhc2ggbm90IGZvdW5kPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj48L3N0cnVjdD48L3ZhbHVlPjx2YWx1ZT48c3RydWN0PjxtZW1iZXI+PG5hbWU+ZmF1bHRDb2RlPC9uYW1lPjx2YWx1ZT48aTg+LTUwMDwvaTg+PC92YWx1ZT48L21lbWJlcj48bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPjx2YWx1ZT48c3RyaW5nPmludmFsaWQgcGFyYW1ldGVyczogaW5mby1oYXNoIG5vdCBmb3VuZDwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+PC9zdHJ1Y3Q+PC92YWx1ZT48dmFsdWU+PHN0cnVjdD48bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT48dmFsdWU+PGk4Pi01MDA8L2k4PjwvdmFsdWU+PC9tZW1iZXI+PG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT48dmFsdWU+PHN0cmluZz5pbnZhbGlkIHBhcmFtZXRlcnM6IGluZm8taGFzaCBub3QgZm91bmQ8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPjwvc3RydWN0PjwvdmFsdWU+PHZhbHVlPjxhcnJheT48ZGF0YT48dmFsdWU+PGk4PjE8L2k4PjwvdmFsdWU+PC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjwvcGFyYW0+PC9wYXJhbXM+PC9tZXRob2RSZXNwb25zZT4=',
            'rt098-source-scalar23' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAyMDg2DQoNCjw/eG1sIHZlcnNpb249IjEuMCIgZW5jb2Rpbmc9IlVURi04Ij8+DQo8bWV0aG9kUmVzcG9uc2U+DQo8cGFyYW1zPg0KPHBhcmFtPjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPHZhbHVlPjxzdHJpbmc+L3Nlc3Npb24vPC9zdHJpbmc+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPHZhbHVlPjxzdHJpbmc+L2NhcHR1cmUvdHJhY2tlci50b3JyZW50PC9zdHJpbmc+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPHZhbHVlPjxzdHJpbmc+L2NhcHR1cmUvdHJhY2tlci50b3JyZW50PC9zdHJpbmc+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPHZhbHVlPjxzdHJpbmc+L2RhdGE8L3N0cmluZz48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT4NCjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PHN0cmluZz4vZGF0YTwvc3RyaW5nPjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPg0KPHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48c3RyaW5nPjwvc3RyaW5nPjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPg0KPHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48c3RyaW5nPjwvc3RyaW5nPjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPg0KPHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48c3RyaW5nPjwvc3RyaW5nPjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPg0KPHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48c3RyaW5nPjwvc3RyaW5nPjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPg0KPHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48c3RyaW5nPjwvc3RyaW5nPjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPg0KPHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48aTg+MjwvaTg+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPHZhbHVlPjxzdHJpbmc+PC9zdHJpbmc+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPHZhbHVlPjxzdHJpbmc+PC9zdHJpbmc+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPHZhbHVlPjxzdHJpbmc+PC9zdHJpbmc+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPHZhbHVlPjxpOD4xPC9pOD48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT4NCjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PHN0cmluZz5wa2c1LXRyYWNrZXI8L3N0cmluZz48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT4NCjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PGk4PjA8L2k4PjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPg0KPHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48aTg+MDwvaTg+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPHZhbHVlPjxpOD4wPC9pOD48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT4NCjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PGk4PjA8L2k4PjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPg0KPHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48aTg+MDwvaTg+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPHZhbHVlPjxzdHJpbmc+MkQ2Qzc0MzA0NDM4MzAyRDc4Njc3QjA0M0UxNDIwMTcxMDg1Q0NCRjwvc3RyaW5nPjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPg0KPHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48aTg+MDwvaTg+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPjwvcGFyYW0+DQo8L3BhcmFtcz4NCjwvbWV0aG9kUmVzcG9uc2U+DQo=',
            'rt1621-source-scalar23' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAxOTc3DQoNCjw/eG1sIHZlcnNpb249IjEuMCI/PjxtZXRob2RSZXNwb25zZT48cGFyYW1zPjxwYXJhbT48dmFsdWU+PGFycmF5PjxkYXRhPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxzdHJpbmc+L2RhdGEvLnNlc3Npb24vPC9zdHJpbmc+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxzdHJpbmc+L2NhcHR1cmUvdHJhY2tlci50b3JyZW50PC9zdHJpbmc+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxzdHJpbmc+L2NhcHR1cmUvdHJhY2tlci50b3JyZW50PC9zdHJpbmc+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxzdHJpbmc+L2RhdGE8L3N0cmluZz48L3ZhbHVlPjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PHZhbHVlPjxhcnJheT48ZGF0YT48dmFsdWU+PHN0cmluZz4vZGF0YTwvc3RyaW5nPjwvdmFsdWU+PC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48dmFsdWU+PGFycmF5PjxkYXRhPjx2YWx1ZT48c3RyaW5nPjwvc3RyaW5nPjwvdmFsdWU+PC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48dmFsdWU+PGFycmF5PjxkYXRhPjx2YWx1ZT48c3RyaW5nPjwvc3RyaW5nPjwvdmFsdWU+PC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48dmFsdWU+PGFycmF5PjxkYXRhPjx2YWx1ZT48c3RyaW5nPjwvc3RyaW5nPjwvdmFsdWU+PC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48dmFsdWU+PGFycmF5PjxkYXRhPjx2YWx1ZT48c3RyaW5nPjwvc3RyaW5nPjwvdmFsdWU+PC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48dmFsdWU+PGFycmF5PjxkYXRhPjx2YWx1ZT48c3RyaW5nPjwvc3RyaW5nPjwvdmFsdWU+PC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48dmFsdWU+PGFycmF5PjxkYXRhPjx2YWx1ZT48aTg+MjwvaTg+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxzdHJpbmc+PC9zdHJpbmc+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxzdHJpbmc+djE6b3JpZ2luYWw6MDoyRDZDNzQzMTMwMzEzNDJERjU3NEQwRkYyNzFDOTMzMDExRDk4N0Y2PC9zdHJpbmc+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxzdHJpbmc+PC9zdHJpbmc+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxpOD4xPC9pOD48L3ZhbHVlPjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PHZhbHVlPjxhcnJheT48ZGF0YT48dmFsdWU+PHN0cmluZz5wa2c1LXRyYWNrZXI8L3N0cmluZz48L3ZhbHVlPjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PHZhbHVlPjxhcnJheT48ZGF0YT48dmFsdWU+PGk4PjA8L2k4PjwvdmFsdWU+PC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48dmFsdWU+PGFycmF5PjxkYXRhPjx2YWx1ZT48aTg+MDwvaTg+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxpOD4wPC9pOD48L3ZhbHVlPjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PHZhbHVlPjxhcnJheT48ZGF0YT48dmFsdWU+PGk4PjA8L2k4PjwvdmFsdWU+PC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48dmFsdWU+PGFycmF5PjxkYXRhPjx2YWx1ZT48aTg+MDwvaTg+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxzdHJpbmc+MkQ2Qzc0MzEzMDMxMzQyREY1NzREMEZGMjcxQzkzMzAxMUQ5ODdGNjwvc3RyaW5nPjwvdmFsdWU+PC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48dmFsdWU+PGFycmF5PjxkYXRhPjx2YWx1ZT48aTg+MTwvaTg+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PC9wYXJhbT48L3BhcmFtcz48L21ldGhvZFJlc3BvbnNlPg==',
            'rt098-client-version' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAxNTINCg0KPD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiPz4NCjxtZXRob2RSZXNwb25zZT4NCjxwYXJhbXM+DQo8cGFyYW0+PHZhbHVlPjxzdHJpbmc+MC45Ljg8L3N0cmluZz48L3ZhbHVlPjwvcGFyYW0+DQo8L3BhcmFtcz4NCjwvbWV0aG9kUmVzcG9uc2U+DQo=',
            'rt1621-client-version' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAxMjUNCg0KPD94bWwgdmVyc2lvbj0iMS4wIj8+PG1ldGhvZFJlc3BvbnNlPjxwYXJhbXM+PHBhcmFtPjx2YWx1ZT48c3RyaW5nPjAuMTYuMjE8L3N0cmluZz48L3ZhbHVlPjwvcGFyYW0+PC9wYXJhbXM+PC9tZXRob2RSZXNwb25zZT4=',
            'rt098-download-empty' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAxNjANCg0KPD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiPz4NCjxtZXRob2RSZXNwb25zZT4NCjxwYXJhbXM+DQo8cGFyYW0+PHZhbHVlPjxhcnJheT48ZGF0YT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PC9wYXJhbT4NCjwvcGFyYW1zPg0KPC9tZXRob2RSZXNwb25zZT4NCg==',
            'rt1621-download-empty' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAxMjMNCg0KPD94bWwgdmVyc2lvbj0iMS4wIj8+PG1ldGhvZFJlc3BvbnNlPjxwYXJhbXM+PHBhcmFtPjx2YWx1ZT48YXJyYXk+PGRhdGEvPjwvYXJyYXk+PC92YWx1ZT48L3BhcmFtPjwvcGFyYW1zPjwvbWV0aG9kUmVzcG9uc2U+',
            'rt098-download-populated' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAzNTUNCg0KPD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiPz4NCjxtZXRob2RSZXNwb25zZT4NCjxwYXJhbXM+DQo8cGFyYW0+PHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PHN0cmluZz5GNUIyREMzQzlBRDNEODM1MUIzNTM2OTc5NDkwRDFCMTBCOTA1N0I4PC9zdHJpbmc+PC92YWx1ZT4NCjx2YWx1ZT48c3RyaW5nPjJENkM3NDMwNDQzODMwMkQ0RUI4RTA4MzgxOTk0NzJBQzA1MzE5NDE8L3N0cmluZz48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PC9wYXJhbT4NCjwvcGFyYW1zPg0KPC9tZXRob2RSZXNwb25zZT4NCg==',
            'rt1621-download-populated' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiA1MDMNCg0KPD94bWwgdmVyc2lvbj0iMS4wIj8+PG1ldGhvZFJlc3BvbnNlPjxwYXJhbXM+PHBhcmFtPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxhcnJheT48ZGF0YT48dmFsdWU+PHN0cmluZz5GNUIyREMzQzlBRDNEODM1MUIzNTM2OTc5NDkwRDFCMTBCOTA1N0I4PC9zdHJpbmc+PC92YWx1ZT48dmFsdWU+PHN0cmluZz4yRDZDNzQzMTMwMzEzNDJENzY4NDIzNDkxRTI0Q0JBRUMyREUyMDhGPC9zdHJpbmc+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxzdHJpbmc+RTQzNDNDNUNGQzlCRjMzMjdDNTJDQTFBNzhDNDU4MkQwNUQzODJEQjwvc3RyaW5nPjwvdmFsdWU+PHZhbHVlPjxzdHJpbmc+MkQ2Qzc0MzEzMDMxMzQyRDY1OEZERDFBMjE1MDkxNDRFRjNEMzEyRTwvc3RyaW5nPjwvdmFsdWU+PC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjwvcGFyYW0+PC9wYXJhbXM+PC9tZXRob2RSZXNwb25zZT4=',
            'rt098-trackers-populated' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAzNzYNCg0KPD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiPz4NCjxtZXRob2RSZXNwb25zZT4NCjxwYXJhbXM+DQo8cGFyYW0+PHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PHN0cmluZz5odHRwOi8vMTI3LjAuMC4xOjkvYW5ub3VuY2U8L3N0cmluZz48L3ZhbHVlPg0KPHZhbHVlPjxpOD4wPC9pOD48L3ZhbHVlPg0KPHZhbHVlPjxpOD4xPC9pOD48L3ZhbHVlPg0KPHZhbHVlPjxpOD4wPC9pOD48L3ZhbHVlPg0KPHZhbHVlPjxpOD4xPC9pOD48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PC9wYXJhbT4NCjwvcGFyYW1zPg0KPC9tZXRob2RSZXNwb25zZT4NCg==',
            'rt1621-trackers-populated' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAzMzENCg0KPD94bWwgdmVyc2lvbj0iMS4wIj8+PG1ldGhvZFJlc3BvbnNlPjxwYXJhbXM+PHBhcmFtPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxhcnJheT48ZGF0YT48dmFsdWU+PHN0cmluZz5odHRwOi8vMTI3LjAuMC4xOjkvYW5ub3VuY2U8L3N0cmluZz48L3ZhbHVlPjx2YWx1ZT48aTg+MDwvaTg+PC92YWx1ZT48dmFsdWU+PGk4PjE8L2k4PjwvdmFsdWU+PHZhbHVlPjxpOD4wPC9pOD48L3ZhbHVlPjx2YWx1ZT48aTg+MTwvaTg+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PC9wYXJhbT48L3BhcmFtcz48L21ldGhvZFJlc3BvbnNlPg==',
            'rt098-custom-map' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiA1NTgNCg0KPD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiPz4NCjxtZXRob2RSZXNwb25zZT4NCjxwYXJhbXM+DQo8cGFyYW0+PHZhbHVlPjxzdHJ1Y3Q+DQo8bWVtYmVyPjxuYW1lPnBrZzUtZW1wdHk8L25hbWU+DQo8dmFsdWU+PHN0cmluZz48L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPg0KPG1lbWJlcj48bmFtZT5wa2c1LXNwZWNpYWw8L25hbWU+DQo8dmFsdWU+PHN0cmluZz5saW5lMQpsaW5lMiZsdDsmYW1wOyJcLHRhaWw8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPg0KPG1lbWJlcj48bmFtZT5yZXRyYWNrZXJzLXJlY292ZXJ5PC9uYW1lPg0KPHZhbHVlPjxzdHJpbmc+djE6b3JpZ2luYWw6MDpMT0NBTDpwcm9maWxlPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj4NCjxtZW1iZXI+PG5hbWU+cmV0cmFja2Vycy1yZWNvdmVyeS1hY2s8L25hbWU+DQo8dmFsdWU+PHN0cmluZz52MTpvcmlnaW5hbDowOkxPQ0FMOnByb2ZpbGU8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPg0KPC9zdHJ1Y3Q+PC92YWx1ZT48L3BhcmFtPg0KPC9wYXJhbXM+DQo8L21ldGhvZFJlc3BvbnNlPg0K',
            'rt1621-custom-map' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiA1OTENCg0KPD94bWwgdmVyc2lvbj0iMS4wIj8+PG1ldGhvZFJlc3BvbnNlPjxwYXJhbXM+PHBhcmFtPjx2YWx1ZT48c3RydWN0PjxtZW1iZXI+PG5hbWU+YWRkdGltZTwvbmFtZT48dmFsdWU+PHN0cmluZz4xNzg4MTcwNzIzCjwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+PG1lbWJlcj48bmFtZT5wa2c1LWVtcHR5PC9uYW1lPjx2YWx1ZT48c3RyaW5nPjwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+PG1lbWJlcj48bmFtZT5wa2c1LXNwZWNpYWw8L25hbWU+PHZhbHVlPjxzdHJpbmc+bGluZTEKbGluZTImbHQ7JmFtcDsiXCx0YWlsPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj48bWVtYmVyPjxuYW1lPnJldHJhY2tlcnMtcmVjb3Zlcnk8L25hbWU+PHZhbHVlPjxzdHJpbmc+djE6b3JpZ2luYWw6MDpMT0NBTDpwcm9maWxlPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj48bWVtYmVyPjxuYW1lPnJldHJhY2tlcnMtcmVjb3ZlcnktYWNrPC9uYW1lPjx2YWx1ZT48c3RyaW5nPnYxOm9yaWdpbmFsOjA6TE9DQUw6cHJvZmlsZTwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+PC9zdHJ1Y3Q+PC92YWx1ZT48L3BhcmFtPjwvcGFyYW1zPjwvbWV0aG9kUmVzcG9uc2U+',
            'rt098-mutating-zero' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAxNDANCg0KPD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiPz4NCjxtZXRob2RSZXNwb25zZT4NCjxwYXJhbXM+DQo8cGFyYW0+PHZhbHVlPjxpND4wPC9pND48L3ZhbHVlPjwvcGFyYW0+DQo8L3BhcmFtcz4NCjwvbWV0aG9kUmVzcG9uc2U+DQo=',
            'rt1621-mutating-zero' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAxMTENCg0KPD94bWwgdmVyc2lvbj0iMS4wIj8+PG1ldGhvZFJlc3BvbnNlPjxwYXJhbXM+PHBhcmFtPjx2YWx1ZT48aTg+MDwvaTg+PC92YWx1ZT48L3BhcmFtPjwvcGFyYW1zPjwvbWV0aG9kUmVzcG9uc2U+',
            'rt098-has-present' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAxNDANCg0KPD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiPz4NCjxtZXRob2RSZXNwb25zZT4NCjxwYXJhbXM+DQo8cGFyYW0+PHZhbHVlPjxpOD4xPC9pOD48L3ZhbHVlPjwvcGFyYW0+DQo8L3BhcmFtcz4NCjwvbWV0aG9kUmVzcG9uc2U+DQo=',
            'rt1621-has-present' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAxMTENCg0KPD94bWwgdmVyc2lvbj0iMS4wIj8+PG1ldGhvZFJlc3BvbnNlPjxwYXJhbXM+PHBhcmFtPjx2YWx1ZT48aTg+MTwvaTg+PC92YWx1ZT48L3BhcmFtPjwvcGFyYW1zPjwvbWV0aG9kUmVzcG9uc2U+',
            'rt098-ledger-empty' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiA0ODUNCg0KPD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiPz4NCjxtZXRob2RSZXNwb25zZT4NCjxwYXJhbXM+DQo8cGFyYW0+PHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPHZhbHVlPjxzdHJ1Y3Q+DQo8L3N0cnVjdD48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT4NCjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PGk4PjA8L2k4PjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPg0KPHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48aTg+MDwvaTg+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPjwvcGFyYW0+DQo8L3BhcmFtcz4NCjwvbWV0aG9kUmVzcG9uc2U+DQo=',
            'rt1621-ledger-empty' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiA0MTINCg0KPD94bWwgdmVyc2lvbj0iMS4wIj8+PG1ldGhvZFJlc3BvbnNlPjxwYXJhbXM+PHBhcmFtPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxhcnJheT48ZGF0YT48dmFsdWU+PGFycmF5PjxkYXRhLz48L2FycmF5PjwvdmFsdWU+PC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48dmFsdWU+PGFycmF5PjxkYXRhPjx2YWx1ZT48c3RydWN0Lz48L3ZhbHVlPjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PHZhbHVlPjxhcnJheT48ZGF0YT48dmFsdWU+PGk4PjA8L2k4PjwvdmFsdWU+PC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48dmFsdWU+PGFycmF5PjxkYXRhPjx2YWx1ZT48aTg+MDwvaTg+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PC9wYXJhbT48L3BhcmFtcz48L21ldGhvZFJlc3BvbnNlPg==',
            'rt098-ledger-populated' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiA3NjUNCg0KPD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiPz4NCjxtZXRob2RSZXNwb25zZT4NCjxwYXJhbXM+DQo8cGFyYW0+PHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPHZhbHVlPjxzdHJpbmc+bWE6MTwvc3RyaW5nPjwvdmFsdWU+DQo8dmFsdWU+PHN0cmluZz5wdjowMTIzNDU2Nzg5YWJjZGVmMDEyMzQ1Njc4OWFiY2RlZjwvc3RyaW5nPjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT4NCjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PHN0cnVjdD4NCjxtZW1iZXI+PG5hbWU+bWE6MTwvbmFtZT4NCjx2YWx1ZT48c3RyaW5nPjE8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPg0KPG1lbWJlcj48bmFtZT5wdjowMTIzNDU2Nzg5YWJjZGVmMDEyMzQ1Njc4OWFiY2RlZjwvbmFtZT4NCjx2YWx1ZT48c3RyaW5nPjE8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPg0KPC9zdHJ1Y3Q+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPHZhbHVlPjxpOD4xPC9pOD48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT4NCjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PGk4PjA8L2k4PjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48L3BhcmFtPg0KPC9wYXJhbXM+DQo8L21ldGhvZFJlc3BvbnNlPg0K',
            'rt1621-ledger-populated' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiA2OTQNCg0KPD94bWwgdmVyc2lvbj0iMS4wIj8+PG1ldGhvZFJlc3BvbnNlPjxwYXJhbXM+PHBhcmFtPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxhcnJheT48ZGF0YT48dmFsdWU+PGFycmF5PjxkYXRhPjx2YWx1ZT48c3RyaW5nPm1hOjE8L3N0cmluZz48L3ZhbHVlPjx2YWx1ZT48c3RyaW5nPnB2OjAxMjM0NTY3ODlhYmNkZWYwMTIzNDU2Nzg5YWJjZGVmPC9zdHJpbmc+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PHZhbHVlPjxhcnJheT48ZGF0YT48dmFsdWU+PHN0cnVjdD48bWVtYmVyPjxuYW1lPm1hOjE8L25hbWU+PHZhbHVlPjxzdHJpbmc+MTwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+PG1lbWJlcj48bmFtZT5wdjowMTIzNDU2Nzg5YWJjZGVmMDEyMzQ1Njc4OWFiY2RlZjwvbmFtZT48dmFsdWU+PHN0cmluZz4xPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj48L3N0cnVjdD48L3ZhbHVlPjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PHZhbHVlPjxhcnJheT48ZGF0YT48dmFsdWU+PGk4PjE8L2k4PjwvdmFsdWU+PC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48dmFsdWU+PGFycmF5PjxkYXRhPjx2YWx1ZT48aTg+MDwvaTg+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PC9wYXJhbT48L3BhcmFtcz48L21ldGhvZFJlc3BvbnNlPg==',
            'rt098-direct-fault' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAzMDUNCg0KPD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiPz4NCjxtZXRob2RSZXNwb25zZT4NCjxmYXVsdD4NCjx2YWx1ZT48c3RydWN0Pg0KPG1lbWJlcj48bmFtZT5mYXVsdENvZGU8L25hbWU+DQo8dmFsdWU+PGk0Pi01MDE8L2k0PjwvdmFsdWU+PC9tZW1iZXI+DQo8bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPg0KPHZhbHVlPjxzdHJpbmc+Q291bGQgbm90IGZpbmQgaW5mby1oYXNoLjwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+DQo8L3N0cnVjdD48L3ZhbHVlPg0KPC9mYXVsdD4NCjwvbWV0aG9kUmVzcG9uc2U+DQo=',
            'rt1621-direct-fault' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAyODANCg0KPD94bWwgdmVyc2lvbj0iMS4wIj8+PG1ldGhvZFJlc3BvbnNlPjxmYXVsdD48dmFsdWU+PHN0cnVjdD48bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT48dmFsdWU+PGk4Pi01MDA8L2k4PjwvdmFsdWU+PC9tZW1iZXI+PG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT48dmFsdWU+PHN0cmluZz5pbnZhbGlkIHBhcmFtZXRlcnM6IGluZm8taGFzaCBub3QgZm91bmQ8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPjwvc3RydWN0PjwvdmFsdWU+PC9mYXVsdD48L21ldGhvZFJlc3BvbnNlPg==',
            'rt098-missing-method-batch' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiA1NTcNCg0KPD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiPz4NCjxtZXRob2RSZXNwb25zZT4NCjxwYXJhbXM+DQo8cGFyYW0+PHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PHN0cmluZz4wLjkuODwvc3RyaW5nPjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPg0KPHZhbHVlPjxzdHJ1Y3Q+DQo8bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT4NCjx2YWx1ZT48aTQ+LTUwNjwvaTQ+PC92YWx1ZT48L21lbWJlcj4NCjxtZW1iZXI+PG5hbWU+ZmF1bHRTdHJpbmc8L25hbWU+DQo8dmFsdWU+PHN0cmluZz5NZXRob2QgJ3BrZzUubm9fc3VjaF9tZXRob2QnIG5vdCBkZWZpbmVkPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj4NCjwvc3RydWN0PjwvdmFsdWU+DQo8dmFsdWU+PGFycmF5PjxkYXRhPg0KPHZhbHVlPjxzdHJpbmc+MC4xMy44PC9zdHJpbmc+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+DQo8L2RhdGE+PC9hcnJheT48L3ZhbHVlPjwvcGFyYW0+DQo8L3BhcmFtcz4NCjwvbWV0aG9kUmVzcG9uc2U+DQo=',
            'rt1621-missing-method-batch' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiA1MDUNCg0KPD94bWwgdmVyc2lvbj0iMS4wIj8+PG1ldGhvZFJlc3BvbnNlPjxwYXJhbXM+PHBhcmFtPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxhcnJheT48ZGF0YT48dmFsdWU+PHN0cmluZz4wLjE2LjIxPC9zdHJpbmc+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjx2YWx1ZT48c3RydWN0PjxtZW1iZXI+PG5hbWU+ZmF1bHRDb2RlPC9uYW1lPjx2YWx1ZT48aTg+LTUwNjwvaTg+PC92YWx1ZT48L21lbWJlcj48bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPjx2YWx1ZT48c3RyaW5nPm1ldGhvZCAncGtnNS5ub19zdWNoX21ldGhvZCcgbm90IGRlZmluZWQ8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPjwvc3RydWN0PjwvdmFsdWU+PHZhbHVlPjxhcnJheT48ZGF0YT48dmFsdWU+PHN0cmluZz4wLjE2LjIxPC9zdHJpbmc+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PC9wYXJhbT48L3BhcmFtcz48L21ldGhvZFJlc3BvbnNlPg==',
            'rt1621-partial-download-row' => 'U3RhdHVzOiAyMDAgT0sNCkNvbnRlbnQtVHlwZTogdGV4dC94bWwNCkNvbnRlbnQtTGVuZ3RoOiAyNjkNCg0KPD94bWwgdmVyc2lvbj0iMS4wIj8+PG1ldGhvZFJlc3BvbnNlPjxwYXJhbXM+PHBhcmFtPjx2YWx1ZT48YXJyYXk+PGRhdGE+PHZhbHVlPjxhcnJheT48ZGF0YT48dmFsdWU+PHN0cmluZz5GNUIyREMzQzlBRDNEODM1MUIzNTM2OTc5NDkwRDFCMTBCOTA1N0I4PC9zdHJpbmc+PC92YWx1ZT48dmFsdWU+PGk4PjA8L2k4PjwvdmFsdWU+PC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48L2RhdGE+PC9hcnJheT48L3ZhbHVlPjwvcGFyYW0+PC9wYXJhbXM+PC9tZXRob2RSZXNwb25zZT4=',
            'rt098-b5-natural-fault' => 'gz:H4sIAAAAAAACA91UyW7CMBC9I/EPVu7ESSlVhYw5IPVCpUqFniODB4iU2JE9SeHv60BUaMMOvfQSObO/N8sIBea2Sx6CgLwNm42BVggKW+NVBl2CsES6TJOt/BXUHBddEnae2s1Gs8H6Tk0KMDbWqueFfuARUFMtYzXveR/jl9az1+fOLgVcaPkONtPKQinJhBGp/X5xVogkB86EMWLFmRQoSuUVUovGpedhlBlwsYHRSsLoxsKZ0rUPo1WEMxSnUuZT3ABNJ2A4UyKF3RLW/zfhmRihpot9YM7xlr51vYYj7vEjDxh133uwUaYoYvj0LWBUxDaeJMdyVwpXokGQFzXsryrRWXZhJTeV6PojCohmeZJEFmy5T/fq1X4Fo9WolhbV/N4M5pf0aqoO7NNM5AkOtKzvk6Oi1QnaPzjZRVgPM1pzWwtUUT6EFVEayUznSvq1Tpwg73+gODQ3m3tdGmxvOK0d+C8XuyIwWwYAAA==',
            'rt1621-b5-natural-fault' => 'gz:H4sIAAAAAAACA9VX32+bMBB+r9T/AbGsLyM4pK1UtTid1MdOmrTusRJy4BpQwXj2OU1WZX/7DAXyY6QkTTdpL9g+fz7fd3c+mztkqNWlNRwMrK+3x0c3OUfg2P8+F3BpIcyQzLJ0Kf8CfILxpXV65g2Pj46P/GszbU1BqiTn1PbcgX098jPAOI++gRI5VzDyBZMsU1U78qcs1UbKpGTzkR8xZHvLFMqET0ZeICQYreCTSuKTCrEODJjGPGVjSDuRMJMMk9zbFTjsBJawThTGMkdMO6mwKMIk64btShiNwgAlCx9NFL290J3UMU4U5nLehfsVKDaF4EGnLeaSl8iTKg86xK8njQ6xSM9sDHLkc5bBagqV4zdm4lgyHsZbeb6yMnKVOYTb45lcjAY+Md/DmBeqpwk8uQowmCYqGXenmjFMIkQ7h+RvWJALsYcFe4rrTFjLiNVasZYSlQ0hQ9piULuuZTV5L1XDd1BVVaSD9Sxr1qGqmqrWpihyQ20yISsyh1ZIx+7BDEKN4IZMoJZAn02Uwfn0US3snbd9v1Bv1tE2fS9VgvYYj+iz3eM50h780Cylz72apEedXrGvG8aPfXOTsoXtVNAaQuupfp5G9sKx64mz0kPl8l5VV6j9JgLDf0ug1ruGOqWO3VDJBXXum5jTZxU7RJroSWneJYQJQUSqJwlXREJNwgC4WwC1kmSccCJicXHuGH0xUzF1nGarM7q4t23rymr2Lj25u++ai67Na3WiGnbmwDyVxvfDgs7g3rZM89k0JylekQimhJtb0DqZrI6GxfCEZeLKs8pmk9IWV1RWES2Ko+EarOMVpAsjadFRyU8IxnMEVQ7LXhDl/GVWCxdzNMEtBmXNKHuhhKLPg0IpXTqxOZpLiQKIjAeqA4tuplNMQpamtAkCulqaHYpAf7CdtSxq1Mz6Qqt4bFwB6Cx2Dcraq6Lzcl9ex/WiQIEq3rWHX82NfaR+g7z9Jl2RkX1fRa0voAdmgnKTR5vF1/Dqnw82CbZ6ulRxVzqp/QTcwtwy2W895JpH7isB/MNB/6/l23Kh+gsi9V8R2fhd+g2BNUPnlA0AAA==',
            'rt098-b5-synthetic-ledger' => 'gz:H4sIAAAAAAACA8VVW2+bMBR+j5T/gPLeYGMIF7lUAdqXRaq0dc+RE04SS2CQ7bD23880bO3aroEk014QPtfv+Ds+55tmeq8iy0HIuv8yHqWV0CD01cNTDZGl4VHbj2XxIl+A2OpdZOHQxePReERvjNpqQCpeiesJnqKJBWJd5VxsryffH+6ugslNbOxK0Lsq/wqqroSCVlIzyUr1+y+mDSv2EFMmJXuKac40a5UnSJWWJn2Ml7UEExuo3UmofbAwpvazD7W7CD0Ux1Lu1/pQaLkCGVPBSngN4fl8Vj0rycR691ExfbzzqTJcwyfu3I0Rtc33ErfRpmg4/Jgq0MuGK74qPsvdKQxEqSEfRNi/QlLV9UAkZ0E0/LAGlpt9USwVqPY9XYqrjxXU7lq1tej69+xiTmjrOy9xspSk4TwjWUA8nBCPzEI/dEOU4QSjJESenwTHOXOyWeq7BLkuCQhyMvc2CW5RQAIchq7vzFPkkXZwHY/U4KiSfMsFKyIULe7T+SKqZbXhfVpnoPPwdrokNR2ekkU9rqVuIoQd4nozPwjZap3D5u35/83aQwlvxuyvVfAO1uvu/yNMrxpPyTLkjf3txR42ZWvwsj3td6v1J9uV+qPVBwAA',
            'rt1621-b5-synthetic-ledger' => 'gz:H4sIAAAAAAACA71X3W+bOhR/r9T/AXFz+zICmI+EpHF2E0heVmnSvXushBxwCxofvrbJ0lXZ3z5DgTRVOpK02wvGxz8fny+fc/wfR7xgY8nQdenzp8sLN884znj/ywPBY4njDdc2abKj3+DsnkdjydJNcHlxeTH5KJalNaYszjMoA1WXP04nKeZRHv6LGckzhqcTgihKWT1OJ2uUFIKKKEUP00mIODqZxjiNs/sp8AnFgiueaDVlotWIfaCPCp4naIWTTiTeUMTjHBwLNDqBFawTxSOac550qoLCkMdpN+xYhblg6HOKgq/Ci+AkdKfqPIoZz+lDF+6Hz9Aa+3dFckBc7cnzWh0HHeRfB00R8DI80xWm00mGUvw8hKr5mZG4oigLolf1/MXOUGXiEr7uz9iZ6hNNfN+mecl6HeNvKsPcX8csXnWHmhCMchwe7ZLfIUFOyAkSnEhuImEvIp7nir2QqGUIEIcHBDrMa5dN3ouV8Q6s6oz0Zj67nPVWVm1WO8QoVINCREJaRg6skYrcwxscFByrASK8oBg+Ci9j5cPfbCsffez7ufplHj3E7ylLwB7KQvgo97Kcwx7+v0AJfOw1SgKo9Mpz1SD62heVFG1lpYY2ENgs9fMklLeK3CxYlYWq7b06r0D5LAWMP6tAw3cPZUJFblXJCVRuW5/DRxYpGhXeo1T0JRoiRCNJcR9nTKO4UUIAMrUEFoxqqzjTSEQcWxH8IsQiqCjtURbc3sqydC21Z1eWPN52baE7ZLUmUIV24sJ8q4TvB6U6+q0sieEfMVwl/FoL8VrLRBWUru6fz4xyeoVScg2kanip0iumqKXSClJeDVVgFVAqXQoJyx8Wf8f+6oFjVk2rPz/Ms6fVgqg858K55aTKGdVfQHH5n/klU7gzYns1dxSGcSgsUF9YrqZFwuMAJQlsncDVgooTSkf/JSt7UdSy2fRJwaKVMAXmyvZYp+x1FZ3FfVeOm00+w6zsa99emlv5tKYHOb+SntiYLO254bmmO5p5pueYNpibtjkYDUfWSPfAHOjzkW4P505XJTa8gTu0TGCKzt+0DG84cCzDtEZgYVjufLZwDW9h6M6yi88ajHMai+hEyVgf33x2ZzdjQvO7uLsZOGnr2S3KwjIt07XdpTuaL03TGLq24c7AbOi4lu0Ynm57phjmpxpsYDtLzwMzA9j6CFjWYml6JjAWXXxOX3+X3ui8aEvRuPMJQdZjHYjQsQdDZ4RWQYjvXs7/9CPgSexDqRscm2yO0urUE45NF6+R6we31jzAtRcv8596lYRm/w8AAA==',
            'rt098-v1-empty' => 'gz:H4sIAAAAAAACA71SwQqCQBS8C/7D4t3Wgshk3Q5Bl4Kg7AMWfaiQu7L7FP37tCQPhRBRl8cwM294MO+MAisTkIXnkePetrZKIkh0o7aEgCA0SJviOvIHkClmAVmu1rZlW2zTqaQGbXIlQ2c+8xwCMlZJLtPQuUQ713c2vPMVgJlKTmBKJQ30TCm0KMwTcVaLawWcCa1Fy1kiUPTiJyy9A0YHmj5cU8JkukFdxXjfH+DXkb89OPe5x2g3/5v0XmD00WtvGLumL49wA3kRDrWCAgAA',
            'rt1621-v1-empty' => 'gz:H4sIAAAAAAACA72RQQuCQBCF74L/YfFes0mHkm09dCwIqj8w5JCC7sruKPrvEzICoQiKLjPM94bHg3di5MYnIpZSHHZhsLWGyfDs3NeUCKaOoavKJ9+TuXKeiOU6DoMwUOmgipacL6zZRIu5jFKtKuLcZkfytTWetKrRYeXHrVWLZTNQdA57rTJk/JSBVjCeMKpw/53iN36eXXNh+Mbi15GKlZYKhvkPj1d4bAcebcGkxhsnVUwDKwIAAA==',
            'rt098-v1-populated' => 'gz:H4sIAAAAAAACA61V3W+bMBB/j5T/AUV7bIZtPgyIUIExWrW1kZbsYU+RA16CBiYFJ2o67X8vadJ1XRqgWXlA1n387nfnO99EMrmuHAUBoIw/93ukEJILOZxuV9xRJL+T6l2ePcu/cLGQS0eBNkT9Xr/nXtZqZcPLKi3EaAA/goHCRVwkqViMBt+m0dAaXHq1Xc7lski+8mpViIrvJCtWsrz6c/LcDcvW3HNZWbKt5yZMsp3yDGklyzq8J1mSzGTJ4p81PbhMKxkX+dxVD2pX3Zs3+6Hufvf3syfjmeCV5MlrPuojWVc9UO+gaMt1Hct9hfM5Lz1XsJyfzP1RecQ8ZnL06WoyJePrYDa+oUe8XfWA3hgHtcWZl0zEy9EHfrtm2ejXLmzGf8iLp8PvixdMvtPJS8HNuDuz127jH1aN3bPn2nDrjd417QbX1PKgq9b/N1z/AaxYsds1795Yf9dHPTTLfzfdGcMIoY2IrlnID4wAaRGC2LZpQAgGAQ4pIBRq2PfN9jFDoUmwrgG9RtMACgnCBGBiGL4Gbd8CNg0DgKnVjrSBTlGmi1SwzKm2Qi65TOOh/66OZ0/1Dgf70MZ2RCEOfNMkENAo1CwzpJoObSMKCYlCyzDI24tmWwBQQE0IAdCobuogQIYOQKfcYyaStGbMh3HG0tyZt3ztoO/zUJ5X63OG8SQS6Ix0alz3y3Bn8Lwg1aPt+QAUM+pnuAcAAA==',
            'rt1621-v1-populated' => 'gz:H4sIAAAAAAACA61VXW+bMBR9j5T/gKo9NsM24cOIUIENWrWtkZa+7ClywAtoYFJwoqbT/vucNdGULECyFQmMrn2Ozz3XHzPJ5LpxNQSANv04HJBKSC7k6HG74q4m+bPUn8viT/wTF0uZuRrEAA8Hw4F3p7q1Da+bvBKTG/ge3Nz5XsllVqVfeLOqRMN9b8VqVjb71vc2rFirKKtrtvW9lEl2dayRdS6WvmRpOpc1S74rBTDLG5lU5cLT992evh/egUKXol5e5oehc8EbydO/EfqrSH0vuSfcnd86kTsnywWvfU+wkrdm+7vzRG3C5OTD/eyRTD+H8+lDdEbrgbt9DtQ9x6JmIskm7/jTmhWTH7spC/5N3h5+ft4eqfgazY4DD9NLVZ3z/khRxxp5Vdla3Q6kEtsKyx0ferr6XljkswUVJ1kouhE6YT3vx/mCVCv2tOYdpuoHGX0L9lrA221pCDEiY8NBQWiGyIgRtDGOQkJsENo0AiSChh0EVt92RdQi9tiABlDvGFGEIDItJ7KpHQbEBMbYdLBBoz6eDXSrOl/mghVusxUy4zJPRsGbwf7pbNgx2AHENo4jqPKxLAJBFFPDsWhkjCE2Y0pITB3TJNcaFVhxDJTBhGJCCTYNddbHluVckHHCRJorrXyUFCwv3UXP00f5vwfs9d5eu61bOMBFHG3h/TWpH65N/eQ+/QWBzN/MtQcAAA==',
            'b5-request' => 'PD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiPz48bWV0aG9kQ2FsbD48bWV0aG9kTmFtZT5zeXN0ZW0ubXVsdGljYWxsPC9tZXRob2ROYW1lPjxwYXJhbXM+PHBhcmFtPjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PHN0cnVjdD48bWVtYmVyPjxuYW1lPm1ldGhvZE5hbWU8L25hbWU+PHZhbHVlPjxzdHJpbmc+bWV0aG9kLmxpc3Rfa2V5czwvc3RyaW5nPjwvdmFsdWU+PC9tZW1iZXI+PG1lbWJlcj48bmFtZT5wYXJhbXM8L25hbWU+PHZhbHVlPjxhcnJheT48ZGF0YT4NCjx2YWx1ZT48c3RyaW5nPjwvc3RyaW5nPjwvdmFsdWU+DQo8dmFsdWU+PHN0cmluZz5ldmVudC5kb3dubG9hZC5pbnNlcnRlZF9uZXc8L3N0cmluZz48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48L21lbWJlcj48L3N0cnVjdD48L3ZhbHVlPg0KPHZhbHVlPjxzdHJ1Y3Q+PG1lbWJlcj48bmFtZT5tZXRob2ROYW1lPC9uYW1lPjx2YWx1ZT48c3RyaW5nPm1ldGhvZC5nZXQ8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPjxtZW1iZXI+PG5hbWU+cGFyYW1zPC9uYW1lPjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PHN0cmluZz48L3N0cmluZz48L3ZhbHVlPg0KPHZhbHVlPjxzdHJpbmc+ZXZlbnQuZG93bmxvYWQuaW5zZXJ0ZWRfbmV3PC9zdHJpbmc+PC92YWx1ZT4NCjwvZGF0YT48L2FycmF5PjwvdmFsdWU+PC9tZW1iZXI+PC9zdHJ1Y3Q+PC92YWx1ZT4NCjx2YWx1ZT48c3RydWN0PjxtZW1iZXI+PG5hbWU+bWV0aG9kTmFtZTwvbmFtZT48dmFsdWU+PHN0cmluZz5kLm11bHRpY2FsbDI8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPjxtZW1iZXI+PG5hbWU+cGFyYW1zPC9uYW1lPjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PHN0cmluZz48L3N0cmluZz48L3ZhbHVlPg0KPHZhbHVlPjxzdHJpbmc+bWFpbjwvc3RyaW5nPjwvdmFsdWU+DQo8dmFsdWU+PHN0cmluZz5kLmhhc2g9PC9zdHJpbmc+PC92YWx1ZT4NCjx2YWx1ZT48c3RyaW5nPmQubG9jYWxfaWQ9PC9zdHJpbmc+PC92YWx1ZT4NCjx2YWx1ZT48c3RyaW5nPmQuY3VzdG9tPXJldHJhY2tlcnMtcmVjb3Zlcnk8L3N0cmluZz48L3ZhbHVlPg0KPHZhbHVlPjxzdHJpbmc+ZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeS1hY2s8L3N0cmluZz48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48L21lbWJlcj48L3N0cnVjdD48L3ZhbHVlPg0KPHZhbHVlPjxzdHJ1Y3Q+PG1lbWJlcj48bmFtZT5tZXRob2ROYW1lPC9uYW1lPjx2YWx1ZT48c3RyaW5nPm1ldGhvZC5saXN0X2tleXM8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPjxtZW1iZXI+PG5hbWU+cGFyYW1zPC9uYW1lPjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PHN0cmluZz48L3N0cmluZz48L3ZhbHVlPg0KPHZhbHVlPjxzdHJpbmc+cnIucmVjZWlwdHMudjE8L3N0cmluZz48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48L21lbWJlcj48L3N0cnVjdD48L3ZhbHVlPg0KPHZhbHVlPjxzdHJ1Y3Q+PG1lbWJlcj48bmFtZT5tZXRob2ROYW1lPC9uYW1lPjx2YWx1ZT48c3RyaW5nPm1ldGhvZC5nZXQ8L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPjxtZW1iZXI+PG5hbWU+cGFyYW1zPC9uYW1lPjx2YWx1ZT48YXJyYXk+PGRhdGE+DQo8dmFsdWU+PHN0cmluZz48L3N0cmluZz48L3ZhbHVlPg0KPHZhbHVlPjxzdHJpbmc+cnIucmVjZWlwdHMudjE8L3N0cmluZz48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48L21lbWJlcj48L3N0cnVjdD48L3ZhbHVlPg0KPC9kYXRhPjwvYXJyYXk+PC92YWx1ZT48L3BhcmFtPjwvcGFyYW1zPjwvbWV0aG9kQ2FsbD4=',
        ];
        $encoded = $captures[$name];
        if (strpos($encoded, 'gz:') === 0) {
            return(gzdecode(base64_decode(substr($encoded, 3), true)));
        }
        return(base64_decode($encoded, true));
    }

    private function requireCodecApi()
    {
        $functions = [
            'retrackersDecodeRestrictedRawResponse',
            'retrackersRestrictedPlanDirectScalar',
            'retrackersRestrictedPlanDownloadRows',
            'retrackersRestrictedPlanTrackerRows',
            'retrackersRestrictedPlanGenericMap',
            'retrackersRestrictedPlanScalarBatch',
            'retrackersRestrictedPlanLedger',
            'retrackersRestrictedPlanHistoricalBindingV2',
            'retrackersHistoricalEmptyDigestVectors',
            'retrackersBuildHistoricalBindingRequestV2',
        ];
        foreach ($functions as $function) {
            if (!function_exists($function)) {
                $this->assertTrue(false, 'update.php declares the restricted RAW codec API: ' . $function);
                return(false);
            }
        }
        if (!class_exists('RetrackersDirectRpcAdapter', false)) {
            $this->assertTrue(false, 'update.php declares the final RAW transport adapter');
            return(false);
        }
        return(true);
    }

    private function pairsToMap($pairs)
    {
        $map = [];
        foreach ($pairs as $pair) {
            $map[$pair['name']] = $pair['value'];
        }
        return($map);
    }

    private function sourceScalarFixture($overrides = [], $family = 2)
    {
        $localId = '89ABCDEF0123456789ABCDEF0123456789ABCDEF';
        $handoff = 'v1:original:0:' . $localId . ':' . hash('sha256', 'alice');
        $values = [
            'session_path' => '/session/',
            'tied_source' => 'missing://tied-source',
            'loaded_file' => '/loaded-file-guard',
            'directory_base' => '/data/base',
            'directory_default' => '/data/default',
            'custom1' => 'label',
            'custom2' => '',
            'custom3' => '',
            'custom4' => '',
            'custom5' => '',
            'priority' => '2',
            'throttle_name' => '',
            'recovery_marker' => $handoff,
            'recovery_ack' => $handoff,
            'is_private' => '0',
            'name' => 'pkg5-source',
            'state' => '0',
            'is_active' => '0',
            'is_open' => '1',
            'hashing' => '0',
            'hashing_failed' => '0',
            'local_id' => $localId,
            'trackers_use_udp' => '1',
        ];
        foreach ($overrides as $name => $value) {
            $values[$name] = $value;
        }
        return(['family' => $family, 'values' => $values]);
    }

    private function sourceMapFixture($overrides = [], $family = 2)
    {
        $scalar = $this->sourceScalarFixture([], $family);
        $pairs = [
            ['name' => 'present-empty', 'value' => ''],
            ['name' => 'retrackers-recovery', 'value'
                => $scalar['values']['recovery_marker']],
            ['name' => 'retrackers-recovery-ack', 'value'
                => $scalar['values']['recovery_ack']],
        ];
        $map = [];
        foreach ($pairs as $pair) {
            $map[$pair['name']] = $pair['value'];
        }
        foreach ($overrides as $name => $value) {
            $map[$name] = $value;
        }
        $pairs = [];
        foreach ($map as $name => $value) {
            $pairs[] = ['name' => $name, 'value' => $value];
        }
        return(['family' => $family, 'pairs' => $pairs]);
    }

    private function sourceTrackerFixture($rows = null, $family = 2)
    {
        if ($rows === null) {
            $rows = [
                ['http://127.0.0.1:9/b', '0', '1', '0', '1'],
                ['http://127.0.0.1:9/a', '0', '1', '0', '0'],
            ];
        }
        return(['family' => $family, 'rows' => $rows]);
    }

    private function sourceQueueAdapter($scalars, $maps, $trackers)
    {
        return(new class ($scalars, $maps, $trackers) extends RetrackersDirectRpcAdapter {
            public $calls = [];
            private $scalars;
            private $maps;
            private $trackers;

            public function __construct($scalars, $maps, $trackers)
            {
                $this->scalars = $scalars;
                $this->maps = $maps;
                $this->trackers = $trackers;
            }

            private function next(&$queue, $kind, $hash, &$failure)
            {
                $this->calls[] = $kind . ':' . $hash;
                if (count($queue) === 0) {
                    $failure = 'unexpected-read';
                    return(false);
                }
                $value = array_shift($queue);
                if (isset($value['failure'])) {
                    $failure = $value['failure'];
                    return(false);
                }
                $failure = null;
                return($value);
            }

            public function sourceScalarSnapshot($hash, &$failure = null)
            {
                return($this->next($this->scalars, 'scalar', $hash, $failure));
            }

            public function sourceGenericMapSnapshot($hash, &$failure = null)
            {
                return($this->next($this->maps, 'map', $hash, $failure));
            }

            public function sourceTrackerSnapshot($hash, &$failure = null)
            {
                return($this->next($this->trackers, 'tracker', $hash, $failure));
            }
        });
    }

    private function replaceRawBodyOnce($raw, $before, $after)
    {
        $delimiter = strpos($raw, "\r\n\r\n");
        $body = substr($raw, $delimiter + 4);
        $this->assertTrue(
            substr_count($body, $before) === 1,
            'the adversarial mutation target occurs exactly once',
        );
        $body = str_replace($before, $after, $body);
        return('Status: 200 OK' . "\r\n" . 'Content-Type: text/xml' . "\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body);
    }

    private function tinyRawResponse($resultNode)
    {
        $body = '<?xml version="1.0"?><methodResponse><params><param><value>' . $resultNode
            . '</value></param></params></methodResponse>';
        return('Status: 200 OK' . "\r\n" . 'Content-Type: text/xml' . "\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body);
    }

    private function tinyScalarBatchResponseWithFault()
    {
        return($this->tinyRawResponse('<array><data>'
            . '<value><array><data><value><i8>0</i8></value></data></array></value>'
            . '<value><struct><member><name>faultCode</name><value><i8>-506</i8></value></member>'
            . '<member><name>faultString</name><value><string>method not found</string></value></member></struct></value>'
            . '<value><array><data><value><i8>0</i8></value></data></array></value>'
            . '</data></array>'));
    }

    private function tinyHistoricalResponse($nodes)
    {
        return($this->tinyHistoricalResponseWithFault($nodes, null));
    }

    private function tinyUnsafeLedgerResponse()
    {
        return($this->tinyHistoricalResponse([
            '<array><data><value><string>ma:1</string></value></data></array>',
            '<struct><member><name>ma:1</name><value><string>unsafe-command</string>'
                . '</value></member></struct>',
        ]));
    }

    private function capturedDuplicateLedgerFault($family)
    {
        $captures = [
            1 => [
                'PD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0iVVRGLTgiPz4NCjxtZXRob2RSZXNwb25zZT4NCjxmYXVsdD4NCjx2YWx1ZT48c3RydWN0Pg0KPG1lbWJlcj48bmFtZT5mYXVsdENvZGU8L25hbWU+DQo8dmFsdWU+PGk0Pi01MDM8L2k0PjwvdmFsdWU+PC9tZW1iZXI+DQo8bWVtYmVyPjxuYW1lPmZhdWx0U3RyaW5nPC9uYW1lPg0KPHZhbHVlPjxzdHJpbmc+SW52YWxpZCBrZXkuPC9zdHJpbmc+PC92YWx1ZT48L21lbWJlcj4NCjwvc3RydWN0PjwvdmFsdWU+DQo8L2ZhdWx0Pg0KPC9tZXRob2RSZXNwb25zZT4NCg==',
                292, 'd8734faed2790c96060fa1d5898702bc4e3db38bf11f0d921ac0d9d40d678384'],
            2 => [
                'PD94bWwgdmVyc2lvbj0iMS4wIj8+PG1ldGhvZFJlc3BvbnNlPjxmYXVsdD48dmFsdWU+PHN0cnVjdD48bWVtYmVyPjxuYW1lPmZhdWx0Q29kZTwvbmFtZT48dmFsdWU+PGk4Pi01MDA8L2k4PjwvdmFsdWU+PC9tZW1iZXI+PG1lbWJlcj48bmFtZT5mYXVsdFN0cmluZzwvbmFtZT48dmFsdWU+PHN0cmluZz5JbnZhbGlkIGtleS48L3N0cmluZz48L3ZhbHVlPjwvbWVtYmVyPjwvc3RydWN0PjwvdmFsdWU+PC9mYXVsdD48L21ldGhvZFJlc3BvbnNlPg==',
                253, '2a6e465a6460590fb9c66efde2608365708f47b3e6a3275b5015e8f94cc23fde'],
        ];
        $body = base64_decode($captures[$family][0], true);
        $this->assertTrue(
            is_string($body) && strlen($body) === $captures[$family][1]
            && hash('sha256', $body) === $captures[$family][2],
            'family ' . $family . ' duplicate-ledger fixture retains its literal measured BODY',
        );
        return('Status: 200 OK' . "\r\n" . 'Content-Type: text/xml' . "\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body);
    }

    private function tinyHistoricalResponseWithFault($nodes, $faultSlot)
    {
        $slots = '';
        foreach ($nodes as $slot => $node) {
            if ($slot === $faultSlot) {
                $slots .= '<value><struct><member><name>faultCode</name><value><i8>-506</i8></value>'
                    . '</member><member><name>faultString</name><value><string>method not found</string>'
                    . '</value></member></struct></value>';
            } else {
                $slots .= '<value><array><data><value>' . $node . '</value></data></array></value>';
            }
        }
        return($this->tinyRawResponse('<array><data>' . $slots . '</data></array>'));
    }

    private function tinyHistoricalEmptyNodes()
    {
        return(['<array><data/></array>', '<struct/>', '<array><data/></array>',
            '<array><data/></array>', '<struct/>']);
    }

    private function tinyHistoricalClaimNames($count)
    {
        $names = [];
        for ($index = 0; $index < $count; $index++) {
            $names[] = 'pf:' . hash('sha256', 'user-' . $index) . ':'
                . hash('sha256', 'action-' . $index);
        }
        return($names);
    }

    private function tinyHistoricalLedgerNodes($names)
    {
        $list = '';
        $map = '';
        foreach ($names as $name) {
            $list .= '<value><string>' . $name . '</string></value>';
            $map .= '<member><name>' . $name
                . '</name><value><string>1</string></value></member>';
        }
        return(['<array><data/></array>', '<struct/>', '<array><data/></array>',
            '<array><data>' . $list . '</data></array>', '<struct>' . $map . '</struct>']);
    }

    private function packedRecoveryRows4($rows)
    {
        $packed = "RR4\0" . pack('N', count($rows));
        foreach ($rows as $row) {
            foreach ($row as $cell) {
                $packed .= pack('N', strlen($cell)) . $cell;
            }
        }
        return($packed);
    }

    private function packedRecoveryRows4Range($count)
    {
        $packed = "RR4\0" . pack('N', $count);
        for ($index = 1; $index <= $count; $index++) {
            $hash = str_pad(strtoupper(dechex($index)), 40, '0', STR_PAD_LEFT);
            $localId = 'F' . str_pad(strtoupper(dechex($index)), 39, '0', STR_PAD_LEFT);
            foreach ([$hash, $localId, '', ''] as $cell) {
                $packed .= pack('N', strlen($cell)) . $cell;
            }
        }
        return($packed);
    }

    private function recoveryDecisionClasses($packed)
    {
        if (substr($packed, 0, 4) !== "RD4\0") {
            return(false);
        }
        $count = unpack('Ncount', substr($packed, 4, 4))['count'];
        $offset = 8;
        $classes = '';
        for ($index = 0; $index < $count; $index++) {
            $offset += 80;
            $classes .= $packed[$offset++];
            $offset++;
            $payloadLength = unpack('Nlength', substr($packed, $offset, 4))['length'];
            $offset += 4 + $payloadLength + 4 + 32 + 4 + 32;
        }
        return($offset === strlen($packed) ? $classes : false);
    }

    private function tinyRecoveryRowsNode($count)
    {
        if ($count === 0) {
            return('<array><data/></array>');
        }
        $rows = '';
        for ($index = 1; $index <= $count; $index++) {
            $hash = str_pad(strtoupper(dechex($index)), 40, '0', STR_PAD_LEFT);
            $localId = 'F' . str_pad(strtoupper(dechex($index)), 39, '0', STR_PAD_LEFT);
            $rows .= '<value><array><data><value><string>' . $hash . '</string></value>'
                . '<value><string>' . $localId . '</string></value>'
                . '<value><string></string></value><value><string></string></value>'
                . '</data></array></value>';
        }
        return('<array><data>' . $rows . '</data></array>');
    }

    private function tinyHistoricalRecoveryResponse($rowCount)
    {
        return($this->tinyHistoricalResponse([
            '<array><data/></array>',
            '<struct/>',
            $this->tinyRecoveryRowsNode($rowCount),
            '<array><data/></array>',
            '<struct/>',
        ]));
    }

    private function tinyHistoricalEventResponse($action)
    {
        return($this->tinyHistoricalResponse([
            '<array><data><value><string></string></value></data></array>',
            '<struct><member><name></name><value>' . $action . '</value></member></struct>',
            '<array><data/></array>',
            '<array><data/></array>',
            '<struct/>',
        ]));
    }

    private function tinyNestedArrayAction($depth)
    {
        $action = '<array><data/></array>';
        for ($current = 1; $current < $depth; $current++) {
            $action = '<array><data><value>' . $action . '</value></data></array>';
        }
        return($action);
    }

    private function tinyOpaqueTextAction($extraBytes)
    {
        $full = str_repeat('x', 1048576);
        $children = '';
        for ($index = 0; $index < 8; $index++) {
            $children .= '<value><string>' . $full . '</string></value>';
        }
        if ($extraBytes > 0) {
            $children .= '<value><string>' . str_repeat('x', $extraBytes) . '</string></value>';
        }
        return('<array><data>' . $children . '</data></array>');
    }

    private function tinyGenericNamesResponse($extraNameBytes)
    {
        $members = '';
        for ($index = 0; $index < 512; $index++) {
            $name = str_pad(strtoupper(dechex($index)), 8, '0', STR_PAD_LEFT) . str_repeat('n', 4088);
            $members .= '<member><name>' . $name
                . '</name><value><string></string></value></member>';
        }
        if ($extraNameBytes > 0) {
            $members .= '<member><name>' . str_repeat('x', $extraNameBytes)
                . '</name><value><string></string></value></member>';
        }
        return($this->tinyRawResponse('<struct>' . $members . '</struct>'));
    }

    private function tinyProjectedRecoveryResponse($lastMarkerBytes)
    {
        $rows = '';
        for ($index = 1; $index <= 8; $index++) {
            $hash = str_pad(strtoupper(dechex($index)), 40, '0', STR_PAD_LEFT);
            $localId = 'F' . str_pad(strtoupper(dechex($index)), 39, '0', STR_PAD_LEFT);
            $markerBytes = $index <= 7 ? 1048576 : $lastMarkerBytes;
            $rows .= '<value><array><data><value><string>' . $hash . '</string></value>'
                . '<value><string>' . $localId . '</string></value>'
                . '<value><string>' . str_repeat('m', $markerBytes) . '</string></value>'
                . '<value><string></string></value></data></array></value>';
        }
        return($this->tinyHistoricalResponse([
            '<array><data/></array>',
            '<struct/>',
            '<array><data>' . $rows . '</data></array>',
            '<array><data/></array>',
            '<struct/>',
        ]));
    }

    private function installRawTransportDouble()
    {
        if (class_exists('rSCGITransport', false)) {
            if (property_exists('rSCGITransport', 'calls')) {
                return(true);
            }
            $this->assertTrue(false, 'the adapter test process owns an isolated RAW transport double');
            return(false);
        }
        eval(<<<'PHP'
class rSCGITransport
{
	const RESPONSE_RAW = 'raw';
	public static $calls = array();
	public static $raw = null;
	public static $returnNull = false;
	public static $delayMicros = 0;
	public static $failureWrite = 'transport-reference-written';
	public static $rawResponder = null;

	public static function send($host, $port, $payload, $trusted = true, $options = array(),
		&$failure = null, &$connectError = null)
	{
		$failureBefore = $failure;
		$failure = self::$failureWrite;
		self::$calls[] = array(
			'argument_count' => func_num_args(),
			'arguments' => array($host, $port, $payload, $trusted, $options, $failureBefore),
			'failure_after' => $failure,
		);
		if (self::$delayMicros > 0) {
			usleep(self::$delayMicros);
		}
		if (self::$returnNull) {
			$failure = 'transport-failed';
			return(null);
		}
		if (is_callable(self::$rawResponder)) {
			return(call_user_func(self::$rawResponder, $payload));
		}
		return(self::$raw);
	}
}
PHP
        );
        return(true);
    }

    private function installRtorrentQuoteDouble()
    {
        if (class_exists('rTorrent', false)) {
            return;
        }
        require_once(__DIR__ . '/RetrackersCoreImport.php');
        eval(<<<'PHP'
class rTorrent
{
	public static $quoteCalls = 0;

	public static function quoteCommandArg($value)
	{
		self::$quoteCalls++;
		return('"' . str_replace(array('\\', '"'), array('\\\\', '\\"'), $value) . '"');
	}
PHP
            . "\n" . retrackersTestCoreMethod('isMetadataStubName') . "\n}\n");
    }

    private function historicalSafetyActionFixture()
    {
        return(base64_decode('YnJhbmNoPSJkLmN1c3RvbT1yZXRyYWNrZXJzLXJlY292ZXJ5IiwiYnJhbmNoPVwiZXF1YWw9ZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeS1hY2ssZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeVwiLFwiY2F0PVwiLFwiYnJhbmNoPVxcXCJlcXVhbD1kLmN1c3RvbT1yZXRyYWNrZXJzLXJlY292ZXJ5LWFjayxjYXQ9XFxcIixcXFwiYnJhbmNoPVxcXFxcXFwibWV0aG9kLmhhc19rZXk9cnIucmVjZWlwdHMudjEsJGQuY3VzdG9tPXJldHJhY2tlcnMtcmVjb3ZlcnlcXFxcXFxcIixcXFxcXFxcImQuY3VzdG9tLnNldD1yZXRyYWNrZXJzLXJlY292ZXJ5LWFjaywkZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeVxcXFxcXFwiLFxcXFxcXFwiY2F0PVxcXFxcXFwiXFxcIixcXFwiY2F0PVxcXCJcIiIsImJyYW5jaD1cIiRlcXVhbD1kLmN1c3RvbTM9LGNhdD0xXCIsXCJkLmN1c3RvbTMuc2V0PVwiLFwiY2F0PVwiIg==', true));
    }

    private function historicalDeferActionFixture()
    {
        return(base64_decode('YnJhbmNoPSJkLmN1c3RvbT1yZXRyYWNrZXJzLXJlY292ZXJ5IiwiYnJhbmNoPVwiZXF1YWw9ZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeS1hY2ssZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeVwiLFwiY2F0PVwiLFwiYnJhbmNoPVxcXCJlcXVhbD1kLmN1c3RvbT1yZXRyYWNrZXJzLXJlY292ZXJ5LWFjayxjYXQ9XFxcIixcXFwiYnJhbmNoPVxcXFxcXFwibWV0aG9kLmhhc19rZXk9cnIucmVjZWlwdHMudjEsJGQuY3VzdG9tPXJldHJhY2tlcnMtcmVjb3ZlcnlcXFxcXFxcIixcXFxcXFxcImQuY3VzdG9tLnNldD1yZXRyYWNrZXJzLXJlY292ZXJ5LWFjaywkZC5jdXN0b209cmV0cmFja2Vycy1yZWNvdmVyeVxcXFxcXFwiLFxcXFxcXFwiY2F0PVxcXFxcXFwiXFxcIixcXFwiY2F0PVxcXCJcIiIsImJyYW5jaD1cIiRlcXVhbD1kLmN1c3RvbTM9LGNhdD0xXCIsXCJkLmN1c3RvbTMuc2V0PVwiLFwiY2F0PVxcXCIkbWV0aG9kLnNldF9rZXk9cnIucmVjZWlwdHMudjEsZHE6MSwxXFxcIixcXFwiJG1ldGhvZC5zZXRfa2V5PXJyLnJlY2VpcHRzLnYxLFxcXFxcXFwiJGNhdD1kaTosJGQubG9jYWxfaWQ9XFxcXFxcXCIsMVxcXCJcIiI=', true));
    }

    private function historicalProjectionFixture(
        $actions,
        $ledgerKeys,
        $rows = null,
        $digest = null,
        $family = 2
    ) {
        ksort($actions, SORT_STRING);
        sort($ledgerKeys, SORT_STRING);
        $entries = [];
        foreach ($actions as $name => $action) {
            if (is_array($action)) {
                $entries[] = ['name' => $name, 'type' => $action['type'],
                    'digest' => str_repeat("\x7f", 32)];
            } else {
                $entries[] = ['name' => $name, 'type' => 'string',
                    'digest' => retrackersRestrictedHashString($action), 'value' => $action];
            }
        }
        if ($rows === null) {
            $rows = $this->packedRecoveryRows4([]);
        }
        $rowCount = unpack('Ncount', substr($rows, 4, 4))['count'];
        if ($digest === null) {
            $digest = hash('sha256', serialize([$family, $actions, $ledgerKeys, $rows]));
        }
        $component = hash('sha256', 'component:' . $digest);
        return(['ok' => true, 'family' => $family, 'value' => [
            'digest' => $digest,
            'event_key_digest' => $component,
            'event_map_digest' => $component,
            'recovery_rows_digest' => $component,
            'ledger_key_digest' => $component,
            'ledger_map_digest' => $component,
            'ledger_digest' => $component,
            'event_keys' => array_keys($actions),
            'actions' => $entries,
            'recovery_rows' => $rows,
            'ledger_keys' => $ledgerKeys,
            'counts' => ['event_keys' => count($actions), 'actions' => count($actions),
                'recovery_rows' => $rowCount, 'ledger_keys' => count($ledgerKeys)],
            'production_accepted' => false,
        ]]);
    }

    private function historicalStateFixture($observation, $digest = null)
    {
        $alice = 'alice';
        $bob = 'bob';
        $aliceHash = hash('sha256', $alice);
        $bobHash = hash('sha256', $bob);
        $aliceF = 'functional-alice-exact-bytes';
        $bobF = 'functional-bob-exact-bytes';
        $epoch = 'pv:' . str_repeat('1', 32);
        $token = str_repeat('2', 32);
        $safety = $this->historicalSafetyActionFixture();
        $defer = $this->historicalDeferActionFixture();
        $actions = [];
        $ledger = [];
        $caller = $alice;
        $expected = $aliceF;
        $phase = $observation;
        if ($observation === 'BOOTSTRAP') {
            $phase = 'BOOTSTRAP';
        } elseif ($observation === 'IDLE_EMPTY_CURRENT') {
            $ledger[] = $epoch;
            $phase = 'IDLE_CURRENT';
        } elseif ($observation === 'IDLE_CURRENT') {
            $actions = ['tadd_trackers1alice' => $aliceF,
                'tadd_trackers2alice' => $safety];
            $ledger = [$epoch, 'pf:' . $aliceHash . ':' . hash('sha256', $aliceF)];
            $phase = 'IDLE_CURRENT';
        } elseif ($observation === 'FIRST_INIT_OWNER') {
            $actions = ['tadd_trackers1alice' => $defer,
                'tadd_trackers2alice' => $defer];
            $ledger = [$epoch, 'ta:1', 'to:' . $token . ':i:' . $aliceHash,
                'pf:' . $aliceHash . ':' . hash('sha256', $aliceF)];
            $phase = 'INIT_OWNER';
        } elseif ($observation === 'SECOND_INIT_OWNER') {
            $actions = ['tadd_trackers1alice' => $aliceF,
                'tadd_trackers2alice' => $safety,
                'tadd_trackers1bob' => $defer, 'tadd_trackers2bob' => $defer];
            $ledger = [$epoch, 'ta:1', 'to:' . $token . ':i:' . $bobHash,
                'pf:' . $aliceHash . ':' . hash('sha256', $aliceF),
                'pf:' . $bobHash . ':' . hash('sha256', $bobF)];
            $caller = $bob;
            $expected = $bobF;
            $phase = 'INIT_OWNER';
        } elseif ($observation === 'DONE_OWNER') {
            $actions = ['tadd_trackers1alice' => $safety,
                'tadd_trackers2alice' => $safety];
            $ledger = [$epoch, 'ta:1', 'to:' . $token . ':d:' . $aliceHash,
                'pf:' . $aliceHash . ':' . hash('sha256', $aliceF)];
            $phase = 'DONE_OWNER';
        } elseif ($observation === 'CONTAIN_OWNER') {
            $actions = ['tadd_trackers1alice' => $safety,
                'tadd_trackers2alice' => $safety,
                'tadd_trackers1bob' => $safety, 'tadd_trackers2bob' => $safety];
            $ledger = [$epoch, 'ma:1', 'ta:1', 'to:' . $token . ':c:' . $aliceHash];
            $phase = 'CONTAIN_OWNER';
        } elseif ($observation === 'CONTAINED') {
            $actions = ['tadd_trackers1alice' => $safety,
                'tadd_trackers2alice' => $safety,
                'tadd_trackers1bob' => $safety, 'tadd_trackers2bob' => $safety];
            $ledger = [$epoch, 'ma:1'];
            $phase = 'CONTAINED';
        }
        return(['sample' => $this->historicalProjectionFixture($actions, $ledger, null, $digest),
            'caller' => $caller, 'expected_functional' => $expected,
            'phase' => $phase, 'observation' => $observation]);
    }

    private function historicalQueueAdapter($queue)
    {
        if (!class_exists('RetrackersHistoricalQueueAdapter', false)) {
            eval(<<<'PHP'
class RetrackersHistoricalQueueAdapter extends RetrackersDirectRpcAdapter
{
	public $queue;
	public $calls = 0;

	public function __construct($queue)
	{
		$this->queue = $queue;
	}

	public function historicalBindingSample(&$failure = null)
	{
		$this->calls++;
		if (count($this->queue) === 0) {
			$failure = 'unexpected-third-read';
			return(false);
		}
		$result = array_shift($this->queue);
		if (isset($result['failure'])) {
			$failure = $result['failure'];
			return(false);
		}
		$failure = null;
		return($result);
	}
}
PHP
            );
        }
        return(new RetrackersHistoricalQueueAdapter($queue));
    }

    private function lifecycleQueueAdapter($queue)
    {
        if (!class_exists('RetrackersLifecycleQueueAdapter', false)) {
            eval(<<<'PHP'
class RetrackersLifecycleQueueAdapter extends RetrackersLifecycleRpcAdapter
{
	public $queue;
	public $ensureCalled = false;
	public $attestCalled = false;
	public $callbackHistory = array();
	public $callbackReturnHistory = array();
	public $callbackResults = array();
	public $mutationFamilies = array();
	public $ledgerKeys = array();
	public $readbackQueue = array();
	public $readbackCalls = 0;
	public $readbackFailAt = null;
	public $downloadRowsQueue = array();
	public $downloadRowReads = 0;
	public $sourceScalarQueue = array();
	public $metadataRows = array();
	public $nativeFinalized = null;
	public $nativeIncarnation = null;
	public $nativeMethodsPresent = true;
	public $queueScheduleCalls = 0;
	public $queueScheduleFailOnce = false;
	public $beforeCallbackActionChanges = array();
	public $beforeCallbackLedgerAdds = array();
	public $beforeCallbackLedgerRemoves = array();
	public $afterCallbackLedgerAdds = array();
	public $modelWriteCount = 0;
	public $deferWorkerCompletion = false;
	private $initialSample;
	private $modelActions = null;
	private $modelLedger = null;
	private $modelDownloads = array();
	private $postBootstrapAcquireLedger = array();

	public function __construct($queue)
	{
		$this->queue = $queue;
		$this->initialSample = isset($queue[0]) ? $queue[0] : null;
		$this->family = isset($queue[0]['family']) ? $queue[0]['family'] : 2;
	}

	public function historicalBindingSample(&$failure = null)
	{
		if (count($this->queue) === 0) {
			$failure = 'queue-empty';
			return(false);
		}
		$failure = null;
		return(array_shift($this->queue));
	}

	public function nativeOriginalCapability(&$failure = null)
	{
		$failure = $this->nativeMethodsPresent ? null :
			'native-original-capability-unconfirmed';
		return($this->nativeMethodsPresent);
	}

	public function nativeQueueCapability(&$failure = null)
	{
		$failure = $this->nativeMethodsPresent ? null : 'native-queue-capability-unconfirmed';
		return($this->nativeMethodsPresent);
	}

	public function armNativeQueueDispatcher($user, &$failure = null)
	{
		$this->queueScheduleCalls++;
		if ($this->queueScheduleFailOnce) {
			$this->queueScheduleFailOnce = false;
			$failure = 'native-queue-schedule-unconfirmed';
			return(false);
		}
		$failure = null;
		return(true);
	}

	public function ensureLedgerExists(&$failure = null)
	{
		$this->ensureCalled = true;
		$failure = null;
		return(true);
	}

	public function attestLedger(&$failure = null)
	{
		$this->attestCalled = true;
		$failure = null;
		return(new RetrackersHistoricalLedgerAttestation(true, true, true, true));
	}

	private function initializeModel()
	{
		if ($this->modelActions !== null) {
			return;
		}
		$this->modelActions = array();
		$this->modelLedger = array();
		if (isset($this->initialSample['value']['actions'])) {
			foreach ($this->initialSample['value']['actions'] as $action) {
				if (isset($action['name'], $action['type'], $action['value']) &&
					$action['type'] === 'string') {
					$this->modelActions[$action['name']] = $action['value'];
				}
			}
		}
		if (isset($this->initialSample['value']['ledger_keys'])) {
			foreach ($this->initialSample['value']['ledger_keys'] as $key) {
				$this->modelLedger[$key] = true;
			}
		}
		if (count($this->modelLedger) === 0) {
			$this->postBootstrapAcquireLedger = $this->ledgerKeys;
		} else {
			foreach ($this->ledgerKeys as $key) {
				$this->modelLedger[$key] = true;
			}
		}
		$this->syncLedgerKeys();
	}

	private function syncLedgerKeys()
	{
		$this->ledgerKeys = array_keys($this->modelLedger);
		sort($this->ledgerKeys, SORT_STRING);
	}

	private function unquote($value)
	{
		$length = strlen($value);
		if ($length < 2 || $value[0] !== '"' || $value[$length - 1] !== '"') {
			return($value);
		}
		$output = '';
		for ($index = 1; $index < $length - 1; $index++) {
			if ($value[$index] === '\\' && $index + 1 < $length - 1) {
				$index++;
			}
			$output .= $value[$index];
		}
		return($output);
	}

	private function splitArguments($value)
	{
		$parts = array();
		$part = '';
		$quoted = false;
		$escaped = false;
		for ($index = 0; $index < strlen($value); $index++) {
			$byte = $value[$index];
			if ($escaped) {
				$part .= $byte;
				$escaped = false;
				continue;
			}
			if ($byte === '\\' && $quoted) {
				$part .= $byte;
				$escaped = true;
				continue;
			}
			if ($byte === '"') {
				$quoted = !$quoted;
				$part .= $byte;
				continue;
			}
			if ($byte === ',' && !$quoted) {
				$parts[] = $part;
				$part = '';
				continue;
			}
			$part .= $byte;
		}
		$parts[] = $part;
		return($parts);
	}

	private function actionKeyPresent($map, $key)
	{
		if ($map === 'rr.receipts.v1') {
			return(isset($this->modelLedger[$key]));
		}
		if ($map === 'event.download.inserted_new') {
			return(array_key_exists($key, $this->modelActions));
		}
		return(false);
	}

	private function expressionValue($expression, $target)
	{
		if ($expression === 'd.incarnation=') return($this->nativeIncarnation);
		if (strncmp($expression, 'system.retrackers.finalized=', strlen('system.retrackers.finalized=')) === 0)
			return($this->nativeFinalized === null ? 'none' :
				'finalized:' . $this->nativeFinalized['tx'] . ':' .
				$this->nativeFinalized['incarnation']);
		if ($expression === 'method.list_keys=rr.receipts.v1') {
			return(array_keys($this->modelLedger));
		}
		if (strncmp($expression, 'value=', 6) === 0) {
			return((int)substr($expression, 6));
		}
		if (strncmp($expression, 'cat=', 4) === 0) {
			$parts = $this->splitArguments(substr($expression, 4));
			$value = '';
			foreach ($parts as $part) {
				$value .= $this->unquote($part);
			}
			return($value);
		}
		$getters = array(
			'd.local_id=' => 'local_id',
			'd.state=' => 'state',
			'd.is_meta=' => 'is_meta',
			'd.is_private=' => 'is_private',
			'd.custom=retrackers-recovery' => 'recovery_marker',
			'd.custom=retrackers-recovery-ack' => 'recovery_ack',
			'd.custom=chk-meta-old' => 'chk_meta_old',
			'd.custom3=' => 'custom3',
		);
		if (isset($getters[$expression], $this->modelDownloads[$target])) {
			$key = $getters[$expression];
			$value = isset($this->modelDownloads[$target][$key]) ?
				$this->modelDownloads[$target][$key] : '';
			return(in_array($expression, array('d.state=', 'd.is_meta=', 'd.is_private='), true) ? (int)$value : $value);
		}
		return(null);
	}

	private function evaluatePredicate($expression, $target)
	{
		if ($expression === 'd.is_meta=') {
			return((bool)$this->expressionValue($expression, $target));
		}
		if ($expression === 'not=(method.list_keys,rr.receipts.v1)') {
			return(count($this->modelLedger) === 0);
		}
		if (strncmp($expression, 'and=', 4) === 0) {
			$parts = $this->splitArguments(substr($expression, 4));
			return(count($parts) === 2 &&
				$this->evaluatePredicate($this->unquote($parts[0]), $target) &&
				$this->evaluatePredicate($this->unquote($parts[1]), $target));
		}
		if (strncmp($expression, 'not=', 4) === 0) {
			$operand = substr($expression, 4);
			// Captured on 0.9.8 and 0.16.21: not treats a quoted command as a string,
			// unlike and/branch. A parenthesized command object is evaluated first.
			if (substr($operand, 0, 1) === '(' && substr($operand, -1) === ')') {
				$command = substr($operand, 1, -1);
				$comma = strpos($command, ',');
				$command = substr($command, 0, $comma) . '=' . substr($command, $comma + 1);
				return(!$this->evaluatePredicate($command, $target));
			}
			return($this->unquote($operand) === '');
		}
		if (strncmp($expression, 'method.has_key=', 15) === 0) {
			$parts = $this->splitArguments(substr($expression, 15));
			return(count($parts) === 2 && $this->actionKeyPresent($parts[0], $parts[1]));
		}
		if (strncmp($expression, 'equal=', 6) === 0) {
			$parts = $this->splitArguments(substr($expression, 6));
			return(count($parts) === 2 &&
				$this->expressionValue($this->unquote($parts[0]), $target) ===
				$this->expressionValue($this->unquote($parts[1]), $target));
		}
		if ($expression === 'd.custom=chk-meta-old') {
			$value = $this->expressionValue($expression, $target);
			return(is_string($value) && $value !== '' && $value !== '0');
		}
		return(false);
	}

	private function setModelKey($map, $key, $valuePresent, $value = null)
	{
		if ($map === 'rr.receipts.v1') {
			if ($valuePresent) {
				$this->modelLedger[$key] = true;
			} else {
				unset($this->modelLedger[$key]);
			}
			$this->syncLedgerKeys();
			return;
		}
		if ($map === 'event.download.inserted_new') {
			if ($valuePresent) {
				$this->modelActions[$key] = $value;
			} else {
				unset($this->modelActions[$key]);
			}
		}
	}

	private function executeCommand($command, $target)
	{
		if (strncmp($command, '$branch=', 8) === 0) {
			$parts = $this->splitArguments(substr($command, 8));
			if (count($parts) === 3 &&
				strncmp($this->unquote($parts[0]), '$execute.throw.bg=', 18) === 0 &&
				$this->unquote($parts[1]) === 'cat=' &&
				$this->unquote($parts[2]) === 'cat=') {
				$this->executeCommand($this->unquote($parts[0]), $target);
			}
			return;
		}
		if (strncmp($command, '$method.set_key=', 16) === 0) {
			$parts = $this->splitArguments(substr($command, 16));
			if (count($parts) >= 2) {
				$this->setModelKey($parts[0], $parts[1], count($parts) >= 3,
					count($parts) >= 3 ? $this->unquote($parts[2]) : null);
				$this->modelWriteCount++;
			}
			return;
		}
		if (strncmp($command, '$d.custom.set=', 14) === 0 && isset($this->modelDownloads[$target])) {
			$parts = $this->splitArguments(substr($command, 14));
			$keys = array('retrackers-recovery' => 'recovery_marker',
				'retrackers-recovery-ack' => 'recovery_ack');
			if (isset($parts[0], $keys[$parts[0]])) {
				$this->modelDownloads[$target][$keys[$parts[0]]] = isset($parts[1]) ?
					$this->unquote($parts[1]) : '';
				$this->modelWriteCount++;
			}
			return;
		}
		if (strncmp($command, '$execute.throw.bg=', 18) === 0 &&
			isset($this->modelDownloads[$target]['local_id'])) {
			if ($this->deferWorkerCompletion) return;
			$localId = $this->modelDownloads[$target]['local_id'];
			unset($this->modelLedger['wp:' . $localId]);
			$this->modelDownloads[$target]['recovery_marker'] = '';
			$this->modelDownloads[$target]['recovery_ack'] = '';
			$this->syncLedgerKeys();
		}
	}

	private function executeBody($body, $target)
	{
		if (strncmp($body, 'cat=', 4) !== 0) {
			return(false);
		}
		$parts = $this->splitArguments(substr($body, 4));
		if (count($parts) === 0 || array_pop($parts) !== 'ACQUIRED') {
			return(false);
		}
		foreach ($parts as $part) {
			$this->executeCommand($this->unquote($part), $target);
		}
		return(true);
	}

	private function applyBeforeCallbackMutation()
	{
		foreach ($this->beforeCallbackLedgerRemoves as $key) {
			unset($this->modelLedger[$key]);
		}
		foreach ($this->beforeCallbackLedgerAdds as $key) {
			$this->modelLedger[$key] = true;
		}
		foreach ($this->beforeCallbackActionChanges as $key => $value) {
			if ($value === null) {
				unset($this->modelActions[$key]);
			} else {
				$this->modelActions[$key] = $value;
			}
		}
		$this->beforeCallbackLedgerRemoves = array();
		$this->beforeCallbackLedgerAdds = array();
		$this->beforeCallbackActionChanges = array();
		$this->syncLedgerKeys();
	}

	private function modelSample()
	{
		$actions = $this->modelActions;
		ksort($actions, SORT_STRING);
		$entries = array();
		foreach ($actions as $name => $action) {
			$entries[] = array('name' => $name, 'type' => 'string',
				'digest' => retrackersRestrictedHashString($action), 'value' => $action);
		}
		$this->syncLedgerKeys();
		$digest = hash('sha256', serialize(array($this->family, $actions, $this->ledgerKeys)));
		$component = hash('sha256', 'component:' . $digest);
		return(array('ok' => true, 'family' => $this->family, 'value' => array(
			'digest' => $digest, 'event_key_digest' => $component,
			'event_map_digest' => $component, 'recovery_rows_digest' => $component,
			'ledger_key_digest' => $component, 'ledger_map_digest' => $component,
			'ledger_digest' => $component, 'event_keys' => array_keys($actions),
			'actions' => $entries, 'recovery_rows' => "RR4\0" . pack('N', 0),
			'ledger_keys' => $this->ledgerKeys,
			'counts' => array('event_keys' => count($actions), 'actions' => count($actions),
				'recovery_rows' => 0, 'ledger_keys' => count($this->ledgerKeys)),
			'production_accepted' => false,
		)));
	}

	public function executeLifecycleCallback(RetrackersLifecycleCallbacks $callback, &$failure = null)
	{
		$this->initializeModel();
		$this->callbackHistory[] = $callback;
		$this->mutationFamilies[] = $this->getFamily();
		$this->applyBeforeCallbackMutation();
		$matches = $this->evaluatePredicate($callback->params()[1], $callback->params()[0]);
		$result = count($this->callbackResults) > 0 ? array_shift($this->callbackResults) :
			($matches ? 'ACQUIRED' : 'CHANGED');
		if ($matches && ($result === 'ACQUIRED' || $result === false)) {
			$this->executeBody($callback->params()[2], $callback->params()[0]);
		}
		if ($callback->name() === 'bootstrap-acquire') {
			foreach ($this->postBootstrapAcquireLedger as $key) {
				$this->modelLedger[$key] = true;
			}
			$this->postBootstrapAcquireLedger = array();
			$this->syncLedgerKeys();
		}
		if (isset($this->afterCallbackLedgerAdds[$callback->name()])) {
			foreach ($this->afterCallbackLedgerAdds[$callback->name()] as $key) {
				$this->modelLedger[$key] = true;
			}
			$this->syncLedgerKeys();
		}
		if ($callback->name() === 'pending-cancel' && $result === 'CHANGED') {
			foreach (array_keys($this->modelLedger) as $key) {
				if (strncmp($key, 'wp:', 3) === 0) {
					unset($this->modelLedger[$key]);
					$this->modelLedger['wa:' . str_repeat('a', 32)] = true;
					break;
				}
			}
			$this->syncLedgerKeys();
		}
		$this->callbackReturnHistory[] = $result;
		if ($result === false) {
			$failure = 'transport-failed';
			return(false);
		}
		$failure = null;
		return($result);
	}

	public function queueCurrentSample()
	{
		$this->queue = array($this->modelSample(), $this->modelSample());
	}

	public function coherentLifecycleReadback($canonicalUser, $expectedFunctionalAction,
		&$failure = null)
	{
		$this->readbackCalls++;
		if ($this->readbackFailAt === $this->readbackCalls) {
			$failure = 'transport-failed';
			return(false);
		}
		if (count($this->readbackQueue) > 0) {
			$result = array_shift($this->readbackQueue);
			if ($result === false) {
				$failure = 'transport-failed';
				return(false);
			}
			$failure = null;
			return($result);
		}
		$this->initializeModel();
		$classified = (new RetrackersHistoricalBindingClassifier())->classify(
			$this->modelSample(), $canonicalUser, $expectedFunctionalAction);
		if (!isset($classified['status']) || $classified['status'] !== 'valid') {
			$failure = isset($classified['status']) ? $classified['status'] : 'model-classification-failed';
			return(false);
		}
		$failure = null;
		return($classified['decision']);
	}

	public function downloadLocalIdRows(&$failure = null)
	{
		$this->downloadRowReads++;
		$result = count($this->downloadRowsQueue) > 0 ? array_shift($this->downloadRowsQueue) : array();
		if ($result === false) {
			$failure = 'transport-failed';
			return(false);
		}
		$failure = null;
		return($result);
	}

	public function checkerServiceMarker($hash, &$failure = null)
	{
		if (!isset($this->modelDownloads[$hash])) {
			$failure = 'target-absent';
			return(false);
		}
		$failure = null;
		return(isset($this->modelDownloads[$hash]['chk_meta_old']) ?
			$this->modelDownloads[$hash]['chk_meta_old'] : '');
	}

	public function nativeFinalizedReceipt($hash, &$failure = null)
	{
		$failure = $this->nativeFinalized === null ? 'native-original-finalize-pending' : null;
		return($this->nativeFinalized === null ? false : $this->nativeFinalized);
	}

	public function nativeOriginalIncarnation($hash, &$failure = null)
	{
		$failure = $this->nativeIncarnation === null ?
			'native-original-incarnation-unconfirmed' : null;
		return($this->nativeIncarnation === null ? false : $this->nativeIncarnation);
	}

	public function metadataDownload($hash, &$failure = null)
	{
		$failure = null;
		if (isset($this->metadataRows[$hash])) {
			$this->modelDownloads[$hash] = array('local_id'=>$this->metadataRows[$hash],
				'is_meta'=>'1', 'state'=>'0', 'recovery_marker'=>'', 'recovery_ack'=>'');
			return(true);
		}
		return(!empty($this->modelDownloads[$hash]['is_meta']));
	}

	public function sourceScalarSnapshot($hash, &$failure = null)
	{
		$result = count($this->sourceScalarQueue) > 0 ? array_shift($this->sourceScalarQueue) : false;
		if ($result === false) {
			$failure = 'target-absent';
			return(false);
		}
		if (isset($result['values']) && is_array($result['values'])) {
			$this->modelDownloads[$hash] = $result['values'];
		}
		$failure = null;
		return($result);
	}

	public function getFamily()
	{
		return($this->family !== null ? $this->family : 2);
	}

	public function setFamily($family)
	{
		$this->family = $family;
	}
}
PHP
            );
        }
        return(new RetrackersLifecycleQueueAdapter($queue));
    }

    private function recoveryTestAdapter($ledgerKeys = [], $scalarSequence = [])
    {
        if (!class_exists('RetrackersRecoveryTestAdapter', false)) {
            require_once(__DIR__ . '/RecoveryTestAdapter.php');
        }
        return(new RetrackersRecoveryTestAdapter($ledgerKeys, $scalarSequence));
    }

    private function wholeRunTestAdapter(&$trace, $ledgerKeys, $scalarSequence)
    {
        $this->recoveryTestAdapter();
        if (!class_exists('RetrackersWholeRunTestAdapter', false)) {
            eval(<<<'PHP'
class RetrackersWholeRunTestAdapter extends RetrackersRecoveryTestAdapter
{
	public $trace;
	public $sealedBeforeOldArm = false;
	public $usedOnlySealedCallbacks = true;
	public $releaseOrderValid = false;
	public $terminalOrderValid = false;
	private $sealedLoadCallbacks = array();
	private $sealedLoadWires = array();
	private $sealedCleanupCallbacks = array();

	public function __construct(&$trace, $ledgerKeys, $scalarSequence)
	{
		parent::__construct($ledgerKeys, $scalarSequence);
		$this->trace =& $trace;
	}

	private function addTrace($event)
	{
		$this->trace[] = $event;
	}

	private function addLedgerKey($key)
	{
		if (!in_array($key, $this->ledgerKeys, true)) {
			$this->ledgerKeys[] = $key;
		}
	}

	public function executeWorkerAdoptCallback(RetrackersWorkerAdoptCallback $callback,
		&$failure = null)
	{
		$result = parent::executeWorkerAdoptCallback($callback, $failure);
		if ($result === 'ADOPTED') {
			$this->addTrace('collision-check/adopt');
		}
		return($result);
	}

	public function preflightStage(RetrackersAnonymousStage $stage, $php, &$failure = null)
	{
		$this->addTrace('anonymous-stage');
		$result = parent::preflightStage($stage, $php, $failure);
		if ($result) {
			$this->addTrace('daemon-preflight');
		}
		return($result);
	}

	public function hasDurableCandidateFenceObligation($tx, &$failure = null,
		$obligation = null)
	{
		$result = parent::hasDurableCandidateFenceObligation($tx, $failure, $obligation);
		if ($result) {
			foreach (array('la' => $obligation->candidate(),
				'ra' => $obligation->rollback()) as $phase => $plan) {
				$this->sealedLoadCallbacks[$phase] = $plan->callback();
				$this->sealedLoadWires[$phase] = hash('sha256', $plan->wire());
			}
			foreach ($obligation->candidate()->validPrefixes() as $prefix) {
				$plan = $obligation->candidate()->cleanupPlanForTuple($prefix);
				$callback = $plan instanceof RetrackersCandidateCleanupPlan ?
					$plan->callback() : null;
				if ($callback instanceof RetrackersCandidateCleanupCallback) {
					$this->sealedCleanupCallbacks[spl_object_id($callback)] =
						hash('sha256', $callback->wire());
				}
			}
			$this->addTrace('seal-complete-post-erase-obligation');
		}
		return($result);
	}

	public function armPhase($phase, $tx, &$failure = null)
	{
		if ($phase === 'ea') {
			$this->sealedBeforeOldArm = $this->candidateFenceObligation instanceof
				RetrackersPostEraseObligation && $this->candidateFenceObligation->complete();
		}
		$result = parent::armPhase($phase, $tx, $failure);
		if ($result === 'RETRACKERS_PHASE_ARMED') {
			$events = array('ea' => 'old-arm', 'la' => 'candidate-arm',
				'ra' => 'rollback-arm');
			if (isset($events[$phase])) {
				$this->addTrace($events[$phase]);
			}
		}
		return($result);
	}

	public function executeOldGenerationCommit($callback, &$failure = null)
	{
		$result = parent::executeOldGenerationCommit($callback, $failure);
		$params = is_object($callback) && method_exists($callback, 'params') ?
			implode("\n", $callback->params()) : '';
		if ($result === 'RETRACKERS_ERASED' &&
			preg_match('/ea:([0-9a-f]{32})/', $params, $match) === 1) {
			foreach (array('eb', 'ed', 'ex') as $prefix) {
				$this->addLedgerKey($prefix . ':' . $match[1]);
			}
			$this->addTrace('old-commit');
		}
		return($result);
	}

	public function executeLoadDispatch(RetrackersLoadDispatchCallback $callback,
		&$failure = null)
	{
		$last = end($this->phaseArmCalls);
		$phase = is_array($last) ? $last[0] : null;
		if (!isset($this->sealedLoadCallbacks[$phase], $this->sealedLoadWires[$phase]) ||
			$this->sealedLoadCallbacks[$phase] !== $callback ||
			hash('sha256', $callback->wire()) !== $this->sealedLoadWires[$phase]) {
			$this->usedOnlySealedCallbacks = false;
		}
		$result = parent::executeLoadDispatch($callback, $failure);
		if ($result === 'RETRACKERS_LOAD_DISPATCHED' &&
			in_array($phase, array('la', 'ra'), true)) {
			$tx = $last[1];
			foreach ($phase === 'la' ? array('lb', 'lf') : array('rb', 'rf') as $prefix) {
				$this->addLedgerKey($prefix . ':' . $tx);
			}
			$this->addTrace($phase === 'la' ? 'candidate-dispatch' : 'rollback-dispatch');
		}
		return($result);
	}

	public function executeCandidateCleanup(RetrackersCandidateCleanupCallback $callback,
		&$failure = null)
	{
		$id = spl_object_id($callback);
		if (!isset($this->sealedCleanupCallbacks[$id]) ||
			hash('sha256', $callback->wire()) !== $this->sealedCleanupCallbacks[$id]) {
			$this->usedOnlySealedCallbacks = false;
		}
		$result = parent::executeCandidateCleanup($callback, $failure);
		$last = end($this->phaseArmCalls);
		if ($result === 'RETRACKERS_CANDIDATE_ERASED' && is_array($last) &&
			$last[0] === 'ca') {
			foreach (array('cb', 'cd', 'cx') as $prefix) {
				$this->addLedgerKey($prefix . ':' . $last[1]);
			}
			$this->addTrace('exact-owned-candidate-cleanup');
		}
		return($result);
	}

	public function executeHandoffRelease(RetrackersHandoffReleaseCallback $callback,
		&$failure = null)
	{
		$grammar = implode("\n", $callback->params());
		$ack = strpos($grammar, '$d.custom.set=retrackers-recovery-ack,');
		$marker = strpos($grammar, '$d.custom.set=retrackers-recovery,');
		$this->releaseOrderValid = $ack !== false && $marker !== false && $ack < $marker;
		$result = parent::executeHandoffRelease($callback, $failure);
		if ($this->releaseOrderValid) {
			$this->addTrace('conditional-release-ack');
			$this->addTrace('conditional-release-marker');
		}
		return($result);
	}

	public function executeTerminalCleanup(RetrackersTerminalCleanupCallback $callback,
		&$failure = null)
	{
		$grammar = implode("\n", $callback->params());
		$candidate = strpos($grammar, 'v1:candidate-ready:');
		$rollback = strpos($grammar, 'v1:rollback-ready:');
		$wa = strpos($grammar, 'wa:');
		$this->terminalOrderValid = $candidate !== false && $rollback !== false &&
			$wa !== false && $candidate < $wa && $rollback < $wa;
		$this->addTrace($this->terminalOrderValid ?
			'terminal-capability-cleanup' : 'terminal-cleanup-order-invalid');
		return(parent::executeTerminalCleanup($callback, $failure));
	}
}
PHP
            );
        }
        return(new RetrackersWholeRunTestAdapter($trace, $ledgerKeys, $scalarSequence));
    }

    private function runWholeTransactionFixture($mode, $configure = null)
    {
        $this->installRtorrentQuoteDouble();
        if (!class_exists('FileUtil', false)) {
            require_once(__DIR__ . '/../../../php/util.php');
        }
        $trace = [];
        $hash = str_repeat('A', 40);
        $snapshot = $this->task4Snapshot('0');
        $localId = $snapshot['scalar']['local_id'];
        $handoff = $snapshot['scalar']['recovery_marker'];
        $released = ['local_id' => $hash,
            'recovery_marker' => '', 'recovery_ack' => ''];
        $adapter = $this->wholeRunTestAdapter(
            $trace,
            ['wp:' . $localId],
            [$released],
        );
        $adapter->candidateFenceReady = true;
        $snapshotService = new class ($trace, $adapter, $snapshot, $hash, $mode) {
            private $trace;
            private $adapter;
            private $snapshot;
            private $hash;
            private $mode;
            public $observations = 0;
            public function __construct(&$trace, $adapter, $snapshot, $hash, $mode)
            {
                $this->trace = & $trace;
                $this->adapter = $adapter;
                $this->snapshot = $snapshot;
                $this->hash = $hash;
                $this->mode = $mode;
            }
            private function readySnapshot($kind, $tx)
            {
                $plan = $kind === 'candidate'
                    ? $this->adapter->candidateFenceObligation->candidate()
                    : $this->adapter->candidateFenceObligation->rollback();
                $prefixes = $plan->validPrefixes();
                $snapshot = $prefixes[count($prefixes) - 1];
                $marker = 'v1:' . $kind . '-ready:' . $tx;
                $snapshot['scalar']['local_id'] = $this->hash;
                $snapshot['scalar']['recovery_marker'] = $marker;
                $snapshot['scalar']['recovery_ack'] = $marker;
                $snapshot['scalar']['hashing_failed'] = '0';
                foreach ($snapshot['generic_map'] as &$pair) {
                    if ($pair['name'] === 'retrackers-recovery'
                        || $pair['name'] === 'retrackers-recovery-ack') {
                        $pair['value'] = $marker;
                    }
                }
                unset($pair);
                usort($snapshot['generic_map'], function ($left, $right) {
                    return(strcmp($left['name'], $right['name']));
                });
                return($snapshot);
            }
            public function capture($hash, $handoff)
            {
                $this->trace[] = 'stable-capture';
                return(['ok' => true, 'snapshot' => $this->snapshot]);
            }
            public function observe($hash)
            {
                $this->observations++;
                if ($this->observations === 1) {
                    $this->trace[] = 'fresh-old-observation';
                    return(['ok' => true, 'presence' => 'absent']);
                }
                $arms = $this->adapter->phaseArmCalls;
                $tx = count($arms) > 0 ? $arms[0][1] : '';
                if ($this->observations === 2 && $this->mode === 'candidate') {
                    $this->trace[] = 'fresh-candidate-observation-confirmed';
                    return(['ok' => true, 'presence' => 'present',
                        'snapshot' => $this->readySnapshot('candidate', $tx)]);
                }
                if ($this->observations === 2) {
                    $this->trace[] = 'fresh-candidate-observation-partial';
                    $prefixes = $this->adapter->candidateFenceObligation
                        ->candidate()->validPrefixes();
                    return(['ok' => true, 'presence' => 'present',
                        'snapshot' => $prefixes[count($prefixes) - 1]]);
                }
                if ($this->observations === 3) {
                    return(['ok' => true, 'presence' => 'absent']);
                }
                $this->trace[] = 'fresh-rollback-observation-confirmed';
                return(['ok' => true, 'presence' => 'present',
                    'snapshot' => $this->readySnapshot('rollback', $tx)]);
            }
        };
        $projection = ['ok' => true, 'changed' => true,
            'announce' => 'http://127.0.0.1:9/a?x=1,2',
            'announce_list' => [
                ['http://127.0.0.1:9/a?x=1,2'],
                ['udp://127.0.0.1:9/b']]];
        $authority = new class ($trace, $projection) {
            private $trace;
            private $projection;
            public function __construct(&$trace, $projection)
            {
                $this->trace = & $trace;
                $this->projection = $projection;
            }
            public function prepare($path, $hash, $additions, $deletions, $addToBegin)
            {
                $this->trace[] = 'eligibility';
                $this->trace[] = 'prepare';
                return(['ok' => true, 'changed' => true,
                    'candidate' => 'candidate-whole-run',
                    'original' => 'original-whole-run',
                    'projection' => $this->projection]);
            }
        };
        $config = (object) ['list' => [], 'todelete' => [],
            'addToBegin' => 0, 'dontAddPrivate' => 0];
        if ($configure !== null) {
            $configure($adapter);
        }
        $result = RetrackersRecoveryCoordinator::run(
            $hash,
            'alice',
            $handoff,
            '0',
            $localId,
            $adapter,
            $authority,
            $snapshotService,
            $config,
            '/configured/php',
        );
        return(['result' => $result, 'trace' => $trace, 'adapter' => $adapter,
            'snapshot_service' => $snapshotService]);
    }

    private function task4Snapshot($state = '1')
    {
        $localId = str_repeat('B', 40);
        $handoff = 'v1:original:' . $state . ':' . $localId . ':' . str_repeat('c', 64);
        $lifecycle = $state === '1' ? ['1', '1', '1'] : ['0', '0', '1'];
        $scalar = $this->sourceScalarFixture([
            'local_id' => $localId,
            'session_path' => '/session/',
            'tied_source' => '/tied/source.torrent',
            'loaded_file' => '/loaded/source.torrent',
            'directory_base' => '/data/with,comma',
            'custom1' => 'label',
            'custom2' => '',
            'custom3' => 'category',
            'custom4' => 'state',
            'custom5' => 'fifth',
            'priority' => '2',
            'throttle_name' => 'slow',
            'recovery_marker' => $handoff,
            'recovery_ack' => $handoff,
            'state' => $lifecycle[0],
            'is_active' => $lifecycle[1],
            'is_open' => $lifecycle[2],
        ]);
        $map = $this->sourceMapFixture([
            'retrackers-recovery' => $handoff,
            'retrackers-recovery-ack' => $handoff,
            'awkward,key' => "line\nquoted\"slash\\",
        ]);
        $trackers = $this->sourceTrackerFixture([
            ['http://127.0.0.1:9/a?x=1,2', '0', '1', '0', '0'],
            ['udp://127.0.0.1:9/b', '1', '2', '0', '1'],
        ]);
        $adapter = $this->sourceQueueAdapter(
            [$scalar, $scalar],
            [$map, $map],
            [$trackers, $trackers],
        );
        $outcome = (new RetrackersStableSourceSnapshot($adapter))->capture(
            str_repeat('A', 40),
            $handoff,
        );
        return($outcome['snapshot']);
    }

    private function task4BoundedBuilderProbe()
    {
        $script = <<<'PHP'
class rTorrent
{
	public static $quoteCalls = 0;
	public static function quoteCommandArg($value)
	{
		self::$quoteCalls++;
		return('"' . str_replace(array('\\', '"'), array('\\\\', '\\"'), $value) . '"');
	}
}
define('RETRACKERS_IMPORT_ONLY', true);
require $argv[1];
$tx = str_repeat('7', 32);
$hash = str_repeat('A', 40);
$localId = str_repeat('B', 40);
$handoff = 'v1:original:1:' . $localId . ':' . str_repeat('c', 64);
$snapshot = array(
	'scalar' => array(
		'local_id' => $localId,
		'recovery_marker' => $handoff,
		'recovery_ack' => $handoff,
		'tied_source' => '/tied/source.torrent',
		'loaded_file' => '/loaded/source.torrent',
		'directory_base' => '/data/base',
		'custom1' => 'label',
		'custom2' => '',
		'custom3' => 'category',
		'custom4' => 'state',
		'custom5' => 'fifth',
		'throttle_name' => 'slow',
		'priority' => '2',
		'state' => '1',
		'is_active' => '1',
		'is_open' => '1',
		'hashing' => '0',
		'hashing_failed' => '0',
	),
	'generic_map' => array(
		array('name' => 'retrackers-recovery', 'value' => $handoff),
		array('name' => 'retrackers-recovery-ack', 'value' => $handoff),
	),
	'tracker_topology' => array(),
	'tracker_enabled' => array(),
);
for ($index = 0; $index < 1024; $index++) {
	$snapshot['generic_map'][] = array(
		'name' => sprintf('short-%04d', $index),
		'value' => sprintf('value-%04d', $index),
	);
}
$failure = null;
$before = rTorrent::$quoteCalls;
$callback = RetrackersOldGenerationCommitCallback::build(
	$tx, $hash, $handoff, $snapshot, 16 * 1024 * 1024, $failure);
echo implode('|', array(
	ini_get('memory_limit'),
	$callback === false ? 'false' : 'true',
	(string)$failure,
	rTorrent::$quoteCalls === $before ? '0' : '1',
));
PHP;
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=128M', '-r', $script,
                '--', realpath(__DIR__ . '/../../../plugins/retrackers/update.php')],
            $descriptors,
            $pipes,
        );
        if (!is_resource($process)) {
            return(false);
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        return(['status' => proc_close($process), 'output' => $output, 'error' => $error]);
    }

    private function task4MaximumTrackerBuilderProbe()
    {
        $script = <<<'PHP'
class rTorrent
{
	public static $quoteCalls = 0;
	public static function quoteCommandArg($value)
	{
		self::$quoteCalls++;
		return('"' . str_replace(array('\\', '"'), array('\\\\', '\\"'), $value) . '"');
	}
}
define('RETRACKERS_IMPORT_ONLY', true);
require $argv[1];
$tx = str_repeat('7', 32);
$hash = str_repeat('A', 40);
$localId = str_repeat('B', 40);
$handoff = 'v1:original:1:' . $localId . ':' . str_repeat('c', 64);
$snapshot = array(
	'scalar' => array(
		'local_id' => $localId,
		'recovery_marker' => $handoff,
		'recovery_ack' => $handoff,
		'tied_source' => '/tied/source.torrent',
		'loaded_file' => '/loaded/source.torrent',
		'directory_base' => '/data/base',
		'custom1' => 'label',
		'custom2' => '',
		'custom3' => 'category',
		'custom4' => 'state',
		'custom5' => 'fifth',
		'throttle_name' => 'slow',
		'priority' => '2',
		'state' => '1',
		'is_active' => '1',
		'is_open' => '1',
		'hashing' => '0',
		'hashing_failed' => '0',
	),
	'generic_map' => array(
		array('name' => 'retrackers-recovery', 'value' => $handoff),
		array('name' => 'retrackers-recovery-ack', 'value' => $handoff),
	),
	'tracker_topology' => array(),
	'tracker_enabled' => array(),
);
for ($index = 0; $index < 16384; $index++) {
	$url = sprintf('udp://127.0.0.1:9/%05d', $index);
	$snapshot['tracker_topology'][] = array(
		'group' => '0', 'url' => $url, 'type' => '1', 'extra' => '0');
	$snapshot['tracker_enabled'][] = array(
		'url' => $url, 'multiplicity' => 1, 'state' => '1');
}
$failure = null;
$beforeQuotes = rTorrent::$quoteCalls;
$beforePeak = memory_get_peak_usage(true);
// CPU time: the claim is about work done, and wall time also counts a busy host.
$cpu = function () {
	$usage = getrusage();
	return($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] +
		($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000000);
};
$started = $cpu();
$callback = RetrackersOldGenerationCommitCallback::build(
	$tx, $hash, $handoff, $snapshot, 1, $failure);
$elapsed = $cpu() - $started;
echo implode('|', array(
	ini_get('memory_limit'),
	$callback === false ? 'false' : 'true',
	(string)$failure,
	rTorrent::$quoteCalls === $beforeQuotes ? '0' : '1',
	sprintf('%.6f', $elapsed),
	(string)(memory_get_peak_usage(true) - $beforePeak),
));
PHP;
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=128M', '-r', $script,
                '--', realpath(__DIR__ . '/../../../plugins/retrackers/update.php')],
            $descriptors,
            $pipes,
        );
        if (!is_resource($process)) {
            return(false);
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $output = '';
        $error = '';
        $started = microtime(true);
        $timedOut = false;
        $status = proc_get_status($process);
        while ($status['running']) {
            $output .= stream_get_contents($pipes[1]);
            $error .= stream_get_contents($pipes[2]);
            // Only a stuck child ends here: the ceiling is on CPU time.
            if (microtime(true) - $started > 60) {
                $timedOut = true;
                proc_terminate($process);
                usleep(100000);
                $status = proc_get_status($process);
                if ($status['running']) {
                    proc_terminate($process, 9);
                }
                break;
            }
            usleep(10000);
            $status = proc_get_status($process);
        }
        $output .= stream_get_contents($pipes[1]);
        $error .= stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = isset($status['exitcode']) ? $status['exitcode'] : -1;
        $closed = proc_close($process);
        if ($exitCode < 0 && $closed >= 0) {
            $exitCode = $closed;
        }
        return(['status' => $exitCode, 'output' => $output, 'error' => $error,
            'timed_out' => $timedOut]);
    }

    private function task4Observer(array $observations)
    {
        return(new class ($observations) {
            public $calls = [];
            private $observations;

            public function __construct($observations)
            {
                $this->observations = $observations;
            }

            public function observe($hash)
            {
                $this->calls[] = $hash;
                return(count($this->observations) > 0
                    ? array_shift($this->observations)
                    : ['ok' => false, 'failure' => 'initial-transport']);
            }
        });
    }

    private function assertTextOrder($text, array $needles, $message)
    {
        $offset = -1;
        foreach ($needles as $needle) {
            $next = strpos($text, $needle, $offset + 1);
            if ($next === false) {
                $this->assertTrue(false, $message . ': missing ' . $needle);
                return;
            }
            if ($next <= $offset) {
                $this->assertTrue(false, $message . ': out of order ' . $needle);
                return;
            }
            $offset = $next;
        }
        $this->assertTrue(true, $message);
    }

    private function anonymousStage($candidate, $original, array $options = [])
    {
        if (!class_exists('RetrackersAnonymousStage', false)) {
            $this->assertTrue(false, 'update.php declares the immutable anonymous staging abstraction');
            return(false);
        }
        if (!class_exists('RetrackersAnonymousStageTestDouble', false)) {
            eval(<<<'PHP'
class RetrackersAnonymousStageTestDouble extends RetrackersAnonymousStage
{
	public static $root;
	public static $options = array();
	public $writeRequests = array();
	private $pathStatCalls = array();
	private $unlinked = false;

	public static function stageAt($root, $candidate, $original, array $options, &$failure)
	{
		self::$root = $root;
		self::$options = $options;
		return(parent::create($candidate, $original, $failure));
	}

	protected function temporaryRoot()
	{
		return(self::$root . '/');
	}

	protected function writeFile($handle, $bytes)
	{
		$this->writeRequests[] = strlen($bytes);
		$mode = isset(self::$options['write']) ? self::$options['write'] : 'normal';
		if ($mode === 'false') {
			return(false);
		}
		if ($mode === 'zero') {
			return(0);
		}
		if ($mode === 'over-count') {
			return(strlen($bytes) + 1);
		}
		if ($mode === 'short' && strlen($bytes) > 7) {
			$bytes = substr($bytes, 0, 7);
		}
		return(parent::writeFile($handle, $bytes));
	}

	protected function flushFile($handle)
	{
		return(isset(self::$options['flush-failure']) ? false : parent::flushFile($handle));
	}

	protected function lstatPath($path)
	{
		$stat = parent::lstatPath($path);
		if (!is_array($stat)) {
			return($stat);
		}
		$this->pathStatCalls[$path] = isset($this->pathStatCalls[$path]) ?
			$this->pathStatCalls[$path] + 1 : 1;
		$type = $stat['mode'] & 0170000;
		if ($type === 0100000 && isset(self::$options['file-drift'])) {
			switch (self::$options['file-drift']) {
			case 'inode': $stat['ino']++; break;
			case 'mode': $stat['mode'] = ($stat['mode'] & ~07777) | 0640; break;
			case 'owner': $stat['uid']++; break;
			case 'link': $stat['nlink']++; break;
			}
		}
		if ($type === 0040000 && isset(self::$options['directory-drift']) &&
			$this->pathStatCalls[$path] > 1) {
			$stat['ino']++;
		}
		return($stat);
	}

	protected function unlinkFile($path)
	{
		$result = parent::unlinkFile($path);
		if ($result) {
			$this->unlinked = true;
		}
		return($result);
	}

	protected function statHandle($handle)
	{
		$stat = parent::statHandle($handle);
		if (is_array($stat) && $this->unlinked && isset(self::$options['post-unlink-link'])) {
			$stat['nlink'] = 1;
		}
		return($stat);
	}

	protected function procEntries()
	{
		$entries = parent::procEntries();
		if (isset(self::$options['proc']) && self::$options['proc'] === 'missing') {
			return(array());
		}
		if (isset(self::$options['proc']) && self::$options['proc'] === 'duplicate') {
			return(array_merge($entries, $entries));
		}
		return($entries);
	}
}
PHP
            );
        }
        $root = $this->metainfoFixturePath('anonymous-stage-' . bin2hex(random_bytes(6)));
        mkdir($root, 0700);
        $failure = null;
        $stage = RetrackersAnonymousStageTestDouble::stageAt(
            $root,
            $candidate,
            $original,
            $options,
            $failure,
        );
        return(['stage' => $stage, 'root' => $root, 'failure' => $failure]);
    }

    private function fixedPreflightAdapter(array $nonces)
    {
        if (!class_exists('RetrackersStagePreflightAdapter', false)) {
            eval(<<<'PHP'
class RetrackersStagePreflightAdapter extends RetrackersWorkerRpcAdapter
{
	public $nonces = array();

	protected function freshPreflightNonce()
	{
		return(array_shift($this->nonces));
	}
}
PHP
            );
        }
        $adapter = new RetrackersStagePreflightAdapter();
        $adapter->nonces = $nonces;
        $adapter->setFamily(2);
        return($adapter);
    }

    private function runFrozenPreflightProbe($proof, $sha256, $nonce)
    {
        $adapter = new RetrackersWorkerRpcAdapter();
        $method = new ReflectionMethod('RetrackersWorkerRpcAdapter', 'preflightProbe');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $probe = $method->invoke($adapter);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open([PHP_BINARY, '-r', $probe, $proof['capability'],
            $proof['dev'], $proof['ino'], $proof['size'], $sha256, $nonce], $descriptors, $pipes);
        if (!is_resource($process)) {
            return(false);
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        return(['output' => $output, 'error' => $error, 'status' => proc_close($process)]);
    }

    private function tinyStringBatchResponse(array $values)
    {
        $nodes = [];
        foreach ($values as $value) {
            $nodes[] = '<string>' . htmlspecialchars($value, ENT_NOQUOTES, 'UTF-8') . '</string>';
        }
        return($this->tinyHistoricalResponse($nodes));
    }

    private function removeTree($path)
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
            $this->removeTree($path . '/' . $entry);
        }
        @rmdir($path);
    }

    private function metainfoFixturePath($name)
    {
        global $retrackersUpdateTestProfile;
        return($retrackersUpdateTestProfile . '/' . $name);
    }

    private function rawInfoFixture()
    {
        return('d4:name1:xe');
    }

    private function metainfoWithRawInfo($info, $prefix = '')
    {
        return('d' . $prefix . '4:info' . $info . 'e');
    }

    private function scriptedFileReader()
    {
        if (!class_exists('RetrackersBoundedFileReader', false)) {
            return(null);
        }
        if (!class_exists('RetrackersScriptedFileReader', false)) {
            eval(<<<'PHP'
class RetrackersScriptedFileReader extends RetrackersBoundedFileReader
{
	public $openCount = 0;
	public $closeCount = 0;
	public $readRequests = array();
	public $readScript = array();
	public $eofScript = array();
	public $metadataOverride = null;
	public $statOverrideSet = false;
	public $statOverride = null;

	protected function openPath($path)
	{
		$this->openCount++;
		return(parent::openPath($path));
	}

	protected function openedMetadata($handle)
	{
		return(is_array($this->metadataOverride) ? $this->metadataOverride :
			parent::openedMetadata($handle));
	}

	protected function openedStat($handle)
	{
		return($this->statOverrideSet ? $this->statOverride : parent::openedStat($handle));
	}

	protected function readOpened($handle, $length)
	{
		$this->readRequests[] = $length;
		return(count($this->readScript) ? array_shift($this->readScript) :
			parent::readOpened($handle, $length));
	}

	protected function openedEof($handle)
	{
		return(count($this->eofScript) ? array_shift($this->eofScript) :
			parent::openedEof($handle));
	}

	protected function closeOpened($handle)
	{
		$this->closeCount++;
		return(parent::closeOpened($handle));
	}
}
PHP
            );
        }
        return(new RetrackersScriptedFileReader());
    }

    private function boundedReaderEnvelopeProbe($size)
    {
        $script = <<<'PHP'
define('RETRACKERS_IMPORT_ONLY', true);
require $argv[1];
class RetrackersEnvelopeProbeReader extends RetrackersBoundedFileReader
{
	public $maxRequest = 0;
	public $lastRequest = 0;
	public $closeCount = 0;
	protected function readOpened($handle, $length)
	{
		$this->maxRequest = max($this->maxRequest, $length);
		$this->lastRequest = $length;
		return(parent::readOpened($handle, $length));
	}
	protected function closeOpened($handle)
	{
		$this->closeCount++;
		return(parent::closeOpened($handle));
	}
}
$size = (int)$argv[2];
$path = tempnam(sys_get_temp_dir(), 'retrackers-envelope-');
register_shutdown_function(function() use ($path) { @unlink($path); });
$handle = fopen($path, 'wb');
if (!is_resource($handle) || !ftruncate($handle, $size) || !fclose($handle)) {
	exit(20);
}
$reader = new RetrackersEnvelopeProbeReader();
$result = $reader->capture($path);
$verdict = $result['ok'] === true ? 'ok' : $result['reason'];
$bytes = $result['ok'] === true ? strlen($result['bytes']) : -1;
echo implode("\t", array(ini_get('memory_limit'), $verdict, $bytes,
	$reader->maxRequest, $reader->lastRequest, $reader->closeCount,
	memory_get_peak_usage(true)));
PHP;
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open(
            [PHP_BINARY, '-c', __DIR__ . '/../../php-test.ini',
                '-d', 'memory_limit=128M', '-r', $script, '--',
                realpath(__DIR__ . '/../../../plugins/retrackers/update.php'), (string) $size],
            $descriptors,
            $pipes,
        );
        if (!is_resource($process)) {
            return(false);
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $status = proc_close($process);
        $fields = explode("\t", $output);
        if ($status !== 0 || $error !== '' || count($fields) !== 7) {
            return(false);
        }
        return([
            'memory_limit' => $fields[0],
            'verdict' => $fields[1],
            'bytes' => (int) $fields[2],
            'max_request' => (int) $fields[3],
            'last_request' => (int) $fields[4],
            'close_count' => (int) $fields[5],
            'peak_bytes' => (int) $fields[6],
        ]);
    }

    private function loadTorrentRuntime()
    {
        require_once(__DIR__ . '/../../../php/Torrent.php');
        return(class_exists('Torrent', false));
    }

    private function recordingTorrentProjector()
    {
        if (!class_exists('RetrackersTorrentProjector', false) || !$this->loadTorrentRuntime()) {
            return(null);
        }
        if (!class_exists('RetrackersRecordingTorrentProjector', false)) {
            eval(<<<'PHP'
class RetrackersRecordingTorrentProjector extends RetrackersTorrentProjector
{
	public $constructionCount = 0;
	public $constructionInputs = array();

	protected function constructTorrent($capture)
	{
		$this->constructionCount++;
		$this->constructionInputs[] = $capture;
		return(parent::constructTorrent($capture));
	}
}
PHP
            );
        }
        return(new RetrackersRecordingTorrentProjector());
    }

    private function replacingFileReader($replacementPath)
    {
        if (!class_exists('RetrackersBoundedFileReader', false)) {
            return(null);
        }
        if (!class_exists('RetrackersReplacingFileReader', false)) {
            eval(<<<'PHP'
class RetrackersReplacingFileReader extends RetrackersBoundedFileReader
{
	public $replacementPath;

	public function capture($path)
	{
		$result = parent::capture($path);
		if (is_string($this->replacementPath)) {
			rename($this->replacementPath, $path);
		}
		return($result);
	}
}
PHP
            );
        }
        $reader = new RetrackersReplacingFileReader();
        $reader->replacementPath = $replacementPath;
        return($reader);
    }

    private function runBoundedMemoryChild($body)
    {
        $script = $this->metainfoFixturePath('bounded-child.php');
        $stdout = $this->metainfoFixturePath('bounded-child.stdout');
        $stderr = $this->metainfoFixturePath('bounded-child.stderr');
        $update = realpath(__DIR__ . '/../../../plugins/retrackers/update.php');
        file_put_contents($script, "<?php\n" . 'define("RETRACKERS_IMPORT_ONLY", true);' . "\n"
            . 'require ' . var_export($update, true) . ";\n" . $body);
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=128M',
                '-d', 'display_errors=stderr', '-d', 'error_reporting=32767', $script],
            [0 => ['pipe', 'r'], 1 => ['file', $stdout, 'w'],
                2 => ['file', $stderr, 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            return(false);
        }
        fclose($pipes[0]);
        $deadline = microtime(true) + 60;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        if ($status['running']) {
            proc_terminate($process, 9);
        }
        proc_close($process);
        $output = file_get_contents($stdout);
        $error = file_get_contents($stderr);
        if ($status['running'] || $status['exitcode'] !== 0 || $error !== ''
            || preg_match(
                '/\A([0-9]+\.[0-9]+\.[0-9]+[^\t\n]*)\t128M\t[0-9]+\t[a-z-]+\t[0-9]+\t[0-9]+\n\z/D',
                $output,
            ) !== 1) {
            echo 'Child diagnostic: ' . json_encode([$status['exitcode'], $output, $error]) . "\n";
            return(false);
        }
        $fields = explode("\t", rtrim($output, "\n"));
        echo 'MEMORY_PROBE ' . $output;
        return($fields[0] === PHP_VERSION && (int) $fields[5] < 134217728 ? $fields : false);
    }

    private function parseWithoutFatal($argv, &$error)
    {
        $error = null;
        try {
            return(retrackersParseCliArgv($argv));
        } catch (Throwable $caught) {
            $error = $caught;
            return(null);
        }
    }

    private function task5ObligationFixture(
        $snapshot = null,
        $projection = null,
        $cap = 16777216
    ) {
        $this->installRtorrentQuoteDouble();
        $created = $this->anonymousStage('candidate-task5', 'original-task5');
        if ($created === false || !($created['stage'] instanceof RetrackersAnonymousStage)
            || !class_exists('RetrackersPostEraseObligation', false)) {
            return(false);
        }
        if ($snapshot === null) {
            $snapshot = $this->task4Snapshot('1');
        }
        if ($projection === null) {
            $projection = ['ok' => true, 'changed' => true,
                'announce' => 'http://127.0.0.1:9/a?x=1,2',
                'announce_list' => [
                    ['http://127.0.0.1:9/a?x=1,2'],
                    ['udp://127.0.0.1:9/b'],
                ]];
        }
        $failure = null;
        $obligation = RetrackersPostEraseObligation::build(
            str_repeat('2', 32),
            str_repeat('A', 40),
            $created['stage'],
            $snapshot,
            $projection,
            $cap,
            $failure,
        );
        return(['stage' => $created['stage'], 'root' => $created['root'],
            'obligation' => $obligation, 'failure' => $failure, 'snapshot' => $snapshot,
            'projection' => $projection]);
    }

    private function closeTask5Fixture($fixture)
    {
        if (is_array($fixture) && isset($fixture['stage'])
            && $fixture['stage'] instanceof RetrackersAnonymousStage) {
            $fixture['stage']->abortBeforeArm();
            $this->removeTree($fixture['root']);
        }
    }

    private function task5PrefixHeadroomProbe()
    {
        $script = <<<'PHP'
require $argv[1];
$test = new RetrackersUpdateTest();
$snapshotMethod = new ReflectionMethod('RetrackersUpdateTest', 'task4Snapshot');
if (PHP_VERSION_ID < 80100) $snapshotMethod->setAccessible(true);
$snapshot = $snapshotMethod->invoke($test, '0');
for ($index = 0; $index < 1024; $index++) {
	$snapshot['generic_map'][] = array(
		'name' => sprintf('task5-prefix-%04d', $index),
		'value' => sprintf('value-%04d', $index),
	);
}
$fixtureMethod = new ReflectionMethod('RetrackersUpdateTest', 'task5ObligationFixture');
if (PHP_VERSION_ID < 80100) $fixtureMethod->setAccessible(true);
$beforePeak = memory_get_peak_usage(true);
$fixture = $fixtureMethod->invoke($test, $snapshot, null, 16 * 1024 * 1024);
$failure = is_array($fixture) && array_key_exists('failure', $fixture) ?
	$fixture['failure'] : 'no-fixture';
$built = is_array($fixture) &&
	$fixture['obligation'] instanceof RetrackersPostEraseObligation;
$closeMethod = new ReflectionMethod('RetrackersUpdateTest', 'closeTask5Fixture');
if (PHP_VERSION_ID < 80100) $closeMethod->setAccessible(true);
$closeMethod->invoke($test, $fixture);
echo implode('|', array(
	ini_get('memory_limit'),
	$built ? 'true' : 'false',
	(string)$failure,
	(string)(memory_get_peak_usage(true) - $beforePeak),
));
PHP;
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', '-r', $script,
            '--', realpath(__DIR__ . '/UpdateTest.php')], $descriptors, $pipes);
        if (!is_resource($process)) {
            return(false);
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        return(['status' => proc_close($process), 'output' => $output, 'error' => $error]);
    }

    private function task5CleanupAmplificationProbe($bytes)
    {
        $script = <<<'PHP'
require $argv[1];
$test = new RetrackersUpdateTest();
$snapshotMethod = new ReflectionMethod('RetrackersUpdateTest', 'task4Snapshot');
if (PHP_VERSION_ID < 80100) $snapshotMethod->setAccessible(true);
$snapshot = $snapshotMethod->invoke($test, '0');
$snapshot['scalar']['custom1'] = str_repeat('\\', (int)$argv[2]);
$fixtureMethod = new ReflectionMethod('RetrackersUpdateTest', 'task5ObligationFixture');
if (PHP_VERSION_ID < 80100) $fixtureMethod->setAccessible(true);
$fixture = $fixtureMethod->invoke($test, $snapshot, null, 16 * 1024 * 1024);
$built = is_array($fixture) &&
	$fixture['obligation'] instanceof RetrackersPostEraseObligation;
$cleanupAttempted = false;
$cleanupBuilt = false;
$cleanupFailure = null;
if ($built) {
	$prefixes = $fixture['obligation']->candidate()->validPrefixes();
	$cleanupAttempted = true;
	$cleanupBuilt = RetrackersCandidateCleanupCallback::build(
		str_repeat('2', 32), str_repeat('A', 40),
		$prefixes[count($prefixes) - 1], 16 * 1024 * 1024,
		$cleanupFailure) instanceof RetrackersCandidateCleanupCallback;
}
$originalReadable = is_array($fixture) && isset($fixture['stage']) &&
	$fixture['stage'] instanceof RetrackersAnonymousStage &&
	retrackersTestReadCapability($fixture['stage']->original()['capability']) === 'original-task5';
$result = array(
	'memory_limit' => ini_get('memory_limit'),
	'obligation' => $built,
	'obligation_failure' => is_array($fixture) ? $fixture['failure'] : 'no-fixture',
	'cleanup_attempted' => $cleanupAttempted,
	'cleanup_built' => $cleanupBuilt,
	'cleanup_failure' => $cleanupFailure,
	'original_readable' => $originalReadable,
	'peak' => memory_get_peak_usage(true),
);
echo json_encode($result);
$closeMethod = new ReflectionMethod('RetrackersUpdateTest', 'closeTask5Fixture');
if (PHP_VERSION_ID < 80100) $closeMethod->setAccessible(true);
$closeMethod->invoke($test, $fixture);
$test->tearDownClass();
PHP;
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=128M', '-r', $script,
                '--', realpath(__DIR__ . '/UpdateTest.php'), (string) $bytes],
            $descriptors,
            $pipes,
        );
        if (!is_resource($process)) {
            return(false);
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        return(['status' => proc_close($process), 'output' => $output,
            'error' => $error, 'result' => json_decode($output, true)]);
    }

    private function task5UnquoteCommandArgument($value)
    {
        $length = strlen($value);
        if ($length < 2 || $value[0] !== '"' || $value[$length - 1] !== '"') {
            return($value);
        }
        $output = '';
        for ($index = 1; $index < $length - 1; $index++) {
            if ($value[$index] === '\\' && $index + 1 < $length - 1) {
                $index++;
            }
            $output .= $value[$index];
        }
        return($output);
    }

    private function task5SplitCommandArguments($value)
    {
        $parts = [];
        $part = '';
        $quoted = false;
        $escaped = false;
        for ($index = 0; $index < strlen($value); $index++) {
            $byte = $value[$index];
            if ($escaped) {
                $part .= $byte;
                $escaped = false;
                continue;
            }
            if ($byte === '\\' && $quoted) {
                $part .= $byte;
                $escaped = true;
                continue;
            }
            if ($byte === '"') {
                $quoted = !$quoted;
                $part .= $byte;
                continue;
            }
            if ($byte === ',' && !$quoted) {
                $parts[] = $part;
                $part = '';
                continue;
            }
            $part .= $byte;
        }
        $parts[] = $part;
        return($parts);
    }

    private function task5TrackerExpressionValue($expression, array $rows, $row = null)
    {
        if (strncmp($expression, 'cat=', 4) === 0) {
            $value = '';
            foreach ($this->task5SplitCommandArguments(substr($expression, 4)) as $part) {
                $value .= $this->task5UnquoteCommandArgument($part);
            }
            return($value);
        }
        if (strncmp($expression, 'value=', 6) === 0) {
            return(substr($expression, 6));
        }
        $getters = [
            't.url=' => 'url',
            't.group=' => 'group',
            't.type=' => 'type',
            't.is_extra_tracker=' => 'extra',
            't.is_enabled=' => 'enabled',
        ];
        if (is_array($row) && isset($getters[$expression])
            && array_key_exists($getters[$expression], $row)) {
            return($row[$getters[$expression]]);
        }
        if ($expression === 'math.cnt=(t.multicall,,cat=1)') {
            // Empty flattened arguments fault on the measured daemon, not zero.
            return(count($rows) === 0 ? null : (string) count($rows));
        }
        foreach (['math.add=(t.multicall,,' => 'add',
            'math.min=(t.multicall,,' => 'min'] as $prefix => $operator) {
            if (strncmp($expression, $prefix, strlen($prefix)) !== 0
                || substr($expression, -1) !== ')') {
                continue;
            }
            $project = $this->task5UnquoteCommandArgument(substr(
                $expression,
                strlen($prefix),
                -1,
            ));
            $values = [];
            foreach ($rows as $tracker) {
                $value = $this->task5TrackerExpressionValue($project, $rows, $tracker);
                if (!is_string($value) || preg_match('/^-?[0-9]+$/D', $value) !== 1) {
                    return(null);
                }
                $values[] = (int) $value;
            }
            if ($operator === 'add') {
                return(count($values) === 0 ? null : (string) array_sum($values));
            }
            return(count($values) > 0 ? (string) min($values) : null);
        }
        if (strncmp($expression, 'branch=', 7) === 0) {
            $parts = $this->task5SplitCommandArguments(substr($expression, 7));
            if (count($parts) !== 3) {
                return(null);
            }
            $selected = $this->task5EvaluateTrackerPredicate(
                $this->task5UnquoteCommandArgument($parts[0]),
                $rows,
                $row,
            )
                ? $parts[1] : $parts[2];
            return($this->task5TrackerExpressionValue(
                $this->task5UnquoteCommandArgument($selected),
                $rows,
                $row,
            ));
        }
        return(null);
    }

    private function task5EvaluateTrackerPredicate($expression, array $rows, $row = null)
    {
        foreach (['and=' => true, 'or=' => false] as $prefix => $isAnd) {
            if (strncmp($expression, $prefix, strlen($prefix)) !== 0) {
                continue;
            }
            $parts = $this->task5SplitCommandArguments(
                substr($expression, strlen($prefix)),
            );
            if (count($parts) !== 2) {
                return(false);
            }
            $left = $this->task5EvaluateTrackerPredicate(
                $this->task5UnquoteCommandArgument($parts[0]),
                $rows,
                $row,
            );
            $right = $this->task5EvaluateTrackerPredicate(
                $this->task5UnquoteCommandArgument($parts[1]),
                $rows,
                $row,
            );
            return($isAnd ? $left && $right : $left || $right);
        }
        if (strncmp($expression, 'not=', 4) === 0) {
            // Captured on both daemon families: not evaluates command objects,
            // but a quoted command is just a nonempty string.
            return(substr($expression, 4) === '(t.multicall,,cat=1)'
                ? count($rows) === 0 : $this->task5UnquoteCommandArgument(substr($expression, 4)) === '');
        }
        if (strncmp($expression, 'equal=', 6) === 0) {
            $parts = $this->task5SplitCommandArguments(substr($expression, 6));
            return(count($parts) === 2
                && $this->task5TrackerExpressionValue(
                    $this->task5UnquoteCommandArgument($parts[0]),
                    $rows,
                    $row,
                )
                === $this->task5TrackerExpressionValue(
                    $this->task5UnquoteCommandArgument($parts[1]),
                    $rows,
                    $row,
                ));
        }
        $value = $this->task5TrackerExpressionValue($expression, $rows, $row);
        return(is_string($value) && $value !== '' && $value !== '0');
    }

    private function task5EvaluateTrackerAssertion($command, array $rows)
    {
        if (!is_string($command) || strncmp($command, 'branch=', 7) !== 0) {
            return(false);
        }
        $parts = $this->task5SplitCommandArguments(substr($command, 7));
        return(count($parts) === 3 && $this->task5EvaluateTrackerPredicate(
            $this->task5UnquoteCommandArgument($parts[0]),
            $rows,
        ));
    }

    private function task5LiteralCleanupTuple($capability, $state)
    {
        $tx = str_repeat('2', 32);
        $claim = 'v1:candidate-claim:' . $tx;
        return([
            'scalar' => [
                'local_id' => str_repeat('A', 40),
                'recovery_marker' => $claim,
                'recovery_ack' => '',
                'state' => $state,
                'is_active' => '0',
                'is_open' => '0',
                'hashing' => '0',
                'hashing_failed' => '1',
                'directory_base' => '/data/default',
                'tied_source' => $capability,
                'loaded_file' => $capability,
                'custom1' => '', 'custom2' => '', 'custom3' => '',
                'custom4' => '', 'custom5' => '',
                'priority' => '2', 'throttle_name' => '',
            ],
            'generic_map' => [
                ['name' => 'retrackers-recovery', 'value' => $claim],
            ],
            'tracker_topology' => [
                ['group' => '0', 'url' => 'http://127.0.0.1:9/a?x=1,2',
                    'type' => '1', 'extra' => '0'],
                ['group' => '1', 'url' => 'udp://127.0.0.1:9/b',
                    'type' => '2', 'extra' => '0'],
            ],
            'tracker_enabled' => [
                ['url' => 'http://127.0.0.1:9/a?x=1,2',
                    'multiplicity' => 1, 'state' => '1'],
                ['url' => 'udp://127.0.0.1:9/b',
                    'multiplicity' => 1, 'state' => '1'],
            ],
            'dht_present' => false,
        ]);
    }

    private function task5LiteralCleanupModel(array $tuple, $tx)
    {
        $generic = [];
        foreach ($tuple['generic_map'] as $pair) {
            $generic["\0" . $pair['name']] = $pair['value'];
        }
        $states = [];
        foreach ($tuple['tracker_enabled'] as $entry) {
            $states["\0" . $entry['url']] = $entry['state'];
        }
        $trackers = [];
        foreach ($tuple['tracker_topology'] as $row) {
            $key = "\0" . $row['url'];
            $trackers[] = ['url' => $row['url'], 'group' => $row['group'],
                'type' => $row['type'], 'extra' => $row['extra'],
                'enabled' => $states[$key]];
        }
        if ($tuple['dht_present']) {
            $trackers[] = ['url' => 'dht://', 'group' => '0',
                'type' => '3', 'extra' => '0', 'enabled' => '1'];
        }
        return([
            'exists' => true,
            'scalar' => $tuple['scalar'],
            'generic' => $generic,
            'trackers' => $trackers,
            'ledger' => ['wa:' . $tx => '1', 'ca:' . $tx => '1'],
            'before_inner' => [],
            'before_inner_applied' => false,
        ]);
    }

    private function task5CleanupExpressionValue($expression, array &$model, $row = null)
    {
        if (strncmp($expression, 'cat=', 4) === 0) {
            $value = '';
            foreach ($this->task5SplitCommandArguments(substr($expression, 4)) as $part) {
                $value .= $this->task5UnquoteCommandArgument($part);
            }
            return($value);
        }
        if (strncmp($expression, 'value=', 6) === 0) {
            return(substr($expression, 6));
        }
        if (!$model['exists']) {
            return(null);
        }
        $getters = [
            'd.local_id=' => 'local_id',
            'd.custom=retrackers-recovery' => 'recovery_marker',
            'd.custom=retrackers-recovery-ack' => 'recovery_ack',
            'd.directory_base=' => 'directory_base',
            'd.tied_to_file=' => 'tied_source',
            'd.loaded_file=' => 'loaded_file',
            'd.custom1=' => 'custom1', 'd.custom2=' => 'custom2',
            'd.custom3=' => 'custom3', 'd.custom4=' => 'custom4',
            'd.custom5=' => 'custom5', 'd.throttle_name=' => 'throttle_name',
            'd.state=' => 'state', 'd.is_active=' => 'is_active',
            'd.is_open=' => 'is_open', 'd.hashing=' => 'hashing',
            'd.hashing_failed=' => 'hashing_failed', 'd.priority=' => 'priority',
        ];
        if (isset($getters[$expression])) {
            return($model['scalar'][$getters[$expression]]);
        }
        if ($expression === 'math.cnt=(d.custom.keys)') {
            return((string) count($model['generic']));
        }
        if (strncmp($expression, 'd.custom_throw=', 15) === 0) {
            $name = $this->task5UnquoteCommandArgument(substr($expression, 15));
            $key = "\0" . $name;
            return(array_key_exists($key, $model['generic']) ? $model['generic'][$key] : null);
        }
        return($this->task5TrackerExpressionValue(
            $expression,
            $model['trackers'],
            $row,
        ));
    }

    private function task5EvaluateCleanupPredicate($expression, array &$model, $row = null)
    {
        foreach (['and=' => true, 'or=' => false] as $prefix => $isAnd) {
            if (strncmp($expression, $prefix, strlen($prefix)) !== 0) {
                continue;
            }
            $parts = $this->task5SplitCommandArguments(
                substr($expression, strlen($prefix)),
            );
            if (count($parts) !== 2) {
                return(false);
            }
            $left = $this->task5EvaluateCleanupPredicate(
                $this->task5UnquoteCommandArgument($parts[0]),
                $model,
                $row,
            );
            $right = $this->task5EvaluateCleanupPredicate(
                $this->task5UnquoteCommandArgument($parts[1]),
                $model,
                $row,
            );
            return($isAnd ? $left && $right : $left || $right);
        }
        if (strncmp($expression, 'not=', 4) === 0) {
            $argument = substr($expression, 4);
            if (strncmp($argument, '(method.has_key,', 16) === 0 && substr($argument, -1) === ')') {
                return(!$this->task5EvaluateCleanupPredicate(
                    'method.has_key=' . substr($argument, 16, -1),
                    $model,
                    $row,
                ));
            }
            return($this->task5EvaluateTrackerPredicate($expression, $model['trackers'], $row));
        }
        if (strncmp($expression, 'method.has_key=', 15) === 0) {
            $parts = $this->task5SplitCommandArguments(substr($expression, 15));
            return(count($parts) === 2 && $parts[0] === 'rr.receipts.v1'
                && isset($model['ledger'][$parts[1]]));
        }
        if (strncmp($expression, 'equal=', 6) === 0) {
            $parts = $this->task5SplitCommandArguments(substr($expression, 6));
            return(count($parts) === 2
                && $this->task5CleanupExpressionValue(
                    $this->task5UnquoteCommandArgument($parts[0]),
                    $model,
                    $row,
                )
                === $this->task5CleanupExpressionValue(
                    $this->task5UnquoteCommandArgument($parts[1]),
                    $model,
                    $row,
                ));
        }
        $value = $this->task5CleanupExpressionValue($expression, $model, $row);
        return(is_string($value) && $value !== '' && $value !== '0');
    }

    private function task5ExecuteCleanupExpression(
        $expression,
        array &$model,
        array &$trace
    ) {
        if (strncmp($expression, 'cat=', 4) === 0) {
            $result = '';
            foreach ($this->task5SplitCommandArguments(substr($expression, 4)) as $part) {
                $result .= $this->task5ExecuteCleanupExpression(
                    $this->task5UnquoteCommandArgument($part),
                    $model,
                    $trace,
                );
            }
            return($result);
        }
        if (strncmp($expression, '$method.set_key=', 16) === 0) {
            $parts = $this->task5SplitCommandArguments(substr($expression, 16));
            if (count($parts) < 2 || count($parts) > 3
                || $parts[0] !== 'rr.receipts.v1') {
                $trace[] = 'invalid-ledger-command';
                return('');
            }
            $key = $parts[1];
            if (count($parts) === 3) {
                $model['ledger'][$key] = $this->task5UnquoteCommandArgument($parts[2]);
            } else {
                unset($model['ledger'][$key]);
            }
            $trace[] = count($parts) === 2 ? $key . '-consume' : $key;
            return('');
        }
        if ($expression === '$d.stop=') {
            $trace[] = 'stop';
            $model['scalar']['state'] = '0';
            $model['scalar']['is_active'] = '0';
            return('');
        }
        if ($expression === '$d.close=') {
            $trace[] = 'close';
            $model['scalar']['is_open'] = '0';
            $model['scalar']['hashing'] = '0';
            return('');
        }
        if ($expression === '$d.erase=') {
            $trace[] = 'erase';
            $model['exists'] = false;
            return('');
        }
        if (strncmp($expression, '$branch=', 8) === 0) {
            $parts = $this->task5SplitCommandArguments(substr($expression, 8));
            if (count($parts) !== 3) {
                $trace[] = 'invalid-inner-branch';
                return('');
            }
            if (!$model['before_inner_applied']) {
                foreach ($model['before_inner'] as $name => $value) {
                    $model['scalar'][$name] = $value;
                }
                $model['before_inner_applied'] = true;
            }
            $matched = $this->task5EvaluateCleanupPredicate(
                $this->task5UnquoteCommandArgument($parts[0]),
                $model,
            );
            $trace[] = $matched ? 'inner-match' : 'inner-miss';
            return($this->task5ExecuteCleanupExpression(
                $this->task5UnquoteCommandArgument($parts[$matched ? 1 : 2]),
                $model,
                $trace,
            ));
        }
        return($expression);
    }

    private function task5DecodeCleanupWire($wire)
    {
        $prefix = '<?xml version="1.0" encoding="UTF-8"?><methodCall>'
            . '<methodName>branch</methodName><params>';
        $open = '<param><value><string>';
        $close = '</string></value></param>';
        $suffix = '</params></methodCall>';
        if (!is_string($wire) || strncmp($wire, $prefix, strlen($prefix)) !== 0
            || substr($wire, -strlen($suffix)) !== $suffix) {
            return(false);
        }
        $offset = strlen($prefix);
        $end = strlen($wire) - strlen($suffix);
        $params = [];
        while ($offset < $end) {
            if (substr($wire, $offset, strlen($open)) !== $open) {
                return(false);
            }
            $offset += strlen($open);
            $next = strpos($wire, $close, $offset);
            if ($next === false || $next > $end) {
                return(false);
            }
            $params[] = htmlspecialchars_decode(
                substr($wire, $offset, $next - $offset),
                ENT_NOQUOTES,
            );
            $offset = $next + strlen($close);
        }
        return($offset === $end ? $params : false);
    }

    private function task5EvaluateCleanupCallback(
        RetrackersCandidateCleanupCallback $callback,
        array $model,
        array $beforeInner = []
    ) {
        $params = $this->task5DecodeCleanupWire($callback->wire());
        $trace = [];
        if ($callback->method() !== 'branch' || !is_array($params) || count($params) !== 4) {
            return(['result' => 'invalid-callback', 'trace' => $trace,
                'model' => $model]);
        }
        $model['before_inner'] = $beforeInner;
        $model['before_inner_applied'] = false;
        $matched = $this->task5EvaluateCleanupPredicate($params[1], $model);
        $trace[] = $matched ? 'outer-match' : 'outer-miss';
        $result = $this->task5ExecuteCleanupExpression(
            $params[$matched ? 2 : 3],
            $model,
            $trace,
        );
        return(['result' => $result, 'trace' => $trace, 'model' => $model]);
    }

    private function task5PresentObservation(array $snapshot)
    {
        return(['ok' => true, 'presence' => 'present', 'snapshot' => $snapshot]);
    }

    private function task5ReadyObservation(RetrackersLoadObligation $plan, $kind, $tx)
    {
        $prefixes = $plan->validPrefixes();
        $snapshot = $prefixes[count($prefixes) - 1];
        $ready = 'v1:' . $kind . '-ready:' . $tx;
        $snapshot['scalar']['recovery_marker'] = $ready;
        $snapshot['scalar']['recovery_ack'] = $ready;
        $snapshot['scalar']['hashing_failed'] = '0';
        $snapshot['generic_map'] = array_values(array_filter(
            $snapshot['generic_map'],
            function ($pair) {
                return($pair['name'] !== 'retrackers-recovery'
                    && $pair['name'] !== 'retrackers-recovery-ack');
            },
        ));
        $snapshot['generic_map'][] = ['name' => 'retrackers-recovery',
            'value' => $ready];
        $snapshot['generic_map'][] = ['name' => 'retrackers-recovery-ack',
            'value' => $ready];
        usort($snapshot['generic_map'], function ($left, $right) {
            return(strcmp($left['name'], $right['name']));
        });
        return($this->task5PresentObservation($snapshot));
    }

    private function deferredRecoveryFixtureAdapter()
    {
        $this->installRtorrentQuoteDouble();
        $fixture = $this->historicalStateFixture('BOOTSTRAP');
        return $this->lifecycleQueueAdapter([$fixture['sample'], $fixture['sample']]);
    }
}
