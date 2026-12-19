<?php

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/../../php/TestTree.php');
require_once(__DIR__ . '/CollectorFixture.php');
require_once(__DIR__ . '/RenameProbeReadFixture.php');
require_once(__DIR__ . '/../../../plugins/erasedata/collector.php');

class CaptureInitializationTest extends TestCase
{
    private $dir;
    private $path;
    private $key;
    private $fs;

    public function setUp()
    {
        $this->dir = sys_get_temp_dir() . '/capture-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        mkdir($this->dir . '/queue', 0700);
        mkdir($this->dir . '/data', 0700);
        $this->path = $this->dir . '/data/public';
        file_put_contents($this->path, 'public bytes');
        $this->key = $this->dir . '/queue/job';
        $this->fs = new ErasedataFilesystemOps();
    }

    public function tearDown()
    {
        TestTree::remove($this->dir);
    }

    public function testInterruptedMarkerIsNeverPublishedAndTheNextPassCanRetry()
    {
        foreach ([$this->key, 'manifest-consumption'] as $key) {
            foreach (['chmod', 'write', 'partial', 'rename'] as $step) {
                if ($key === 'manifest-consumption' && ($step === 'write' || $step === 'partial')) {
                    continue; // The queue marker carries no signature.
                }
                $parent = $this->dir . '/' . basename($key) . '-' . $step;
                mkdir($parent, 0700);
                $this->path = $parent . '/public';
                file_put_contents($this->path, 'public bytes');
                $old = umask(0022);
                try {
                    $this->withMarkerCut($key, $step);
                    $this->assertTrue(false, $step . ' was not reached');
                } catch (RuntimeException $e) {
                    $this->assertSame($step, $e->getMessage(), 'interrupted the intended marker operation');
                    unset($e); // A PHP exception trace can keep the creator's lock alive.
                } finally {
                    umask($old);
                }
                $roots = glob($parent . '/.erasedata-entry-*');
                $this->assertSame(1, count($roots), 'the interrupted root is still present');
                $this->assertSame(false, file_exists($roots[0] . '/.initialized'), $step . ' left no published marker');
                foreach (glob($roots[0] . '/..initialized.*.tmp') as $staging) {
                    touch($staging, time() - 60, time() - 60); // Reading it can advance atime.
                }
                $this->assertTrue(erasedataResumeCapturedEntries($parent, $key, $this->fs), $step . ' heals in one pass');
                $this->assertSame(['.', '..', 'public'], scandir($parent), 'the staging file and its root are gone');
                $this->assertSame('public bytes', file_get_contents($this->path), 'the sweep only retired metadata');
                $fs = new ErasedataCollectorFixture([]);
                $this->assertTrue($fs->unlinkCapturedEntry($this->path, lstat($this->path), $key), 'the original job can retry');
                $this->assertSame(['.', '..'], scandir($parent), 'the retry consumed the entry and capture');
            }
        }
    }

    public function testMarkerPublicationRefusesCollisionsAndRollsBackFailedWrites()
    {
        foreach (['chmod-failure', 'rename-failure'] as $step) {
            $this->assertSame(false, $this->withMarkerCut($this->key, $step), $step . ' stops capture');
            $this->assertSame(['.', '..', 'public'], scandir(dirname($this->path)), 'no failed publication remains');
        }
        $root = $this->dir . '/reservation';
        mkdir($root, 0700);
        file_put_contents($root . '/.initialized', 'original');
        $this->assertSame(false, erasedataCreatePrivateMarker($root, $this->key), 'creation refuses a pre-existing marker');
        $this->assertSame('original', file_get_contents($root . '/.initialized'), 'the original marker is intact');
    }

    public function testRecoveryRefusesUnknownOrBusyMarkerStaging()
    {
        foreach ([$this->key, 'manifest-consumption'] as $key) {
            try {
                $this->withMarkerCut($key, 'rename');
                throw new RuntimeException('marker publication was not reached');
            } catch (RuntimeException $e) {
                $this->assertSame('rename', $e->getMessage(), 'the marker was ready to publish');
                unset($e);
            }
            $parent = dirname($this->path);
            [$root] = glob($parent . '/.erasedata-entry-*');
            [$stage] = glob($root . '/..initialized.*.tmp');
            $original = file_get_contents($stage);
            $lock = erasedataLockCapturedRoot($root);
            $this->assertSame(false, erasedataResumeCapturedEntries($parent, $key, $this->fs, $blocker, $failure), 'the creator owns its staging file');
            $this->assertTrue($failure === 'busy' && $blocker === $root, 'lock contention is reported separately');
            fclose($lock);
            $refuse = function ($reason) use ($root, $key) {
                $this->assertSame(false, erasedataDiscardCompletedCapturedRoot($root, $key, $this->fs), $reason . ' prevents cleanup');
            };
            rename($stage, $root . '/other.tmp');
            $refuse('an unrelated temporary file');
            rename($root . '/other.tmp', $stage);
            file_put_contents($stage, 'x');
            $refuse('unexpected marker bytes');
            file_put_contents($stage, $original);
            touch($root . '/entry');
            $refuse('captured payload');
            unlink($root . '/entry');
            $other = $parent . '/copy';
            symlink(basename($root) . '/entry', $other);
            $refuse('a public bridge');
            unlink($other);
            link($stage, $other);
            $refuse('a hard link');
            unlink($other);
            rename($stage, $other);
            symlink($other, $stage);
            $refuse('a symbolic link');
            unlink($stage);
            rename($other, $stage);
            chmod($root, 0755);
            $refuse('a non-private directory');
            chmod($root, 0700);
            $this->assertSame($original, file_get_contents($stage), 'all refusals retain the staging file');
            $this->assertTrue(erasedataResumeCapturedEntries($parent, $key, $this->fs), 'the exact metadata heals once released');
        }
    }

    public function testAnUnreadableQueueDoesNotSuggestDeletingIt()
    {
        FileUtil::$log = [];
        $collector = new ErasedataCollector($this->fs, null, null, null, false);
        $collector->run($this->dir . '/missing');
        $message = implode("\n", FileUtil::$log);
        $this->assertTrue(strpos($message, 'Check directory access') !== false
            && strpos($message, 'removed by hand') === false, 'an unreadable queue needs an access check');
    }

    public function testInterruptedReservationMarkersHealInBothDirectorySlots()
    {
        $path = dirname($this->path);
        $slot = erasedataDirectoryReservationPath($path, $this->key, $this->fs->entryIdentity($path));
        $second = erasedataNewRecoveryCaptureRoot($path);
        foreach ([$slot, $second] as $root) {
            mkdir($root, 0700);
            $signature = erasedataPrivateRootSignature($root, $this->key, true);
            $stage = $root . '/..initialized.' . str_repeat('a', 32) . '.tmp';
            file_put_contents($stage, substr($signature, 0, 12));
            $scan = function () use ($root, $slot, $path) {
                return $root === $slot
                    ? erasedataDirectoryReservations($path, $this->key, $this->fs)
                    : erasedataRecoveryCaptureRoots($path, $this->fs, $this->key);
            };
            $lock = erasedataLockCapturedRoot($root);
            $this->assertSame(false, $scan(), 'a live reservation is retained');
            fclose($lock);
            $this->assertSame([], $scan(), 'an interrupted reservation is swept');
            $this->assertSame(false, is_dir($root), 'no staging directory remains');
            $this->assertSame('public bytes', file_get_contents($this->path), 'the public directory remains intact');
        }
    }

    public function testRecoveryRetainsAForeignEmptyRootOrStagingFile()
    {
        $discard = 'erasedataDiscardUninitializedRoot';
        $uid = erasedataEffectiveUid();
        if ($uid !== 0) {
            // Without chown privileges, change only the uid returned by lstat.
            $discard = 'ErasedataRenameProbeReadFixture\\erasedataDiscardUninitializedRoot';
            if (!function_exists($discard)) {
                eval('namespace ErasedataRenameProbeReadFixture; use \\ErasedataFilesystemOps; use \\ErasedataManifestCodec;'
                    . loadFunctionDefinition(__DIR__ . '/../../../plugins/erasedata/filesystem.php', 'erasedataDiscardUninitializedRoot'));
            }
        }
        foreach (['root', 'staging file'] as $case) {
            $root = erasedataCreateCapturedEntryRoot($this->path, 'manifest-consumption', lstat($this->path), $this->fs);
            unlink($root . '/.name');
            unlink($root . '/.initialized');
            $foreign = $root;
            if ($case === 'staging file') {
                $foreign .= '/..initialized.' . str_repeat('b', 32) . '.tmp';
                touch($foreign);
            }
            if ($uid === 0) {
                chown($foreign, 65534);
            } else {
                ErasedataRenameProbeReadFixture\Script::$lstatChanges = [$foreign => ['uid' => $uid + 1]];
            }
            try {
                $this->assertSame(false, $discard($root, 'manifest-consumption', $this->fs), 'a foreign ' . $case . ' prevents cleanup');
                $this->assertTrue(file_exists($foreign), 'the foreign ' . $case . ' remains');
            } finally {
                ErasedataRenameProbeReadFixture\Script::$lstatChanges = [];
            }
        }
    }

    public function testRecoveryRechecksTheStagingFileAfterScanningForBridges()
    {
        $root = erasedataCreateCapturedEntryRoot($this->path, $this->key, lstat($this->path), $this->fs);
        unlink($root . '/.name');
        $stage = $root . '/..initialized.' . str_repeat('b', 32) . '.tmp';
        rename($root . '/.initialized', $stage);
        $signature = file_get_contents($stage);
        $fs = new class extends ErasedataFilesystemOps {
            public $stage;
            public $change;

            public function scanDirectory($path)
            {
                if ($path === dirname($this->stage, 2)) {
                    ($this->change)($this->stage);
                }
                return parent::scanDirectory($path);
            }
        };
        $fs->stage = $stage;
        $changes = [
            'contents' => static function ($file) {
                file_put_contents($file, str_repeat('X', 64));
            },
            'mode' => static function ($file) {
                chmod($file, 0644);
            },
            'root mode' => static function ($file) {
                chmod(dirname($file), 0755);
            },
            'another file' => static function ($file) {
                touch(dirname($file) . '/entry');
            },
            'inode' => static function ($file) {
                copy($file, $file . '.new');
                chmod($file . '.new', 0600);
                rename($file . '.new', $file);
            },
        ];
        foreach ($changes as $case => $change) {
            $fs->change = $change;
            $this->assertSame(false, erasedataDiscardCompletedCapturedRoot($root, $this->key, $fs), $case . ' changed during inspection');
            $this->assertTrue(is_file($stage), 'a changed staging file is retained');
            if (!is_file($stage)) {
                return;
            }
            if ($case === 'another file') {
                unlink($root . '/entry');
            }
            chmod($root, 0700);
            file_put_contents($stage, $signature);
            chmod($stage, 0600);
        }
        $this->assertTrue(erasedataDiscardCompletedCapturedRoot($root, $this->key, $this->fs), 'unchanged staging is retired');
    }

    public function testQueueRetriesLiveAndTemporarilyUnavailableCaptures()
    {
        $key = 'manifest-consumption';
        $root = erasedataCreateCapturedEntryRoot($this->path, $key, lstat($this->path), $this->fs);
        unlink($root . '/.name');
        $marker = $root . '/.initialized';
        unlink($marker);
        $fs = new class extends ErasedataFilesystemOps {
            public $root;
            public $reads = 0;

            public function scanDirectory($path)
            {
                if ($path === $this->root) {
                    $this->reads++;
                }
                return parent::scanDirectory($path);
            }
        };
        $fs->root = $root;
        $collector = new ErasedataCollector($fs, null, null, null, false);
        $stage = $root . '/..initialized.' . str_repeat('a', 32) . '.tmp';
        foreach (['empty' => $root, 'staging' => $stage, 'published' => $marker] as $state => $target) {
            if ($state === 'staging') {
                touch($stage);
                chmod($stage, 0600);
            } elseif ($state === 'published') {
                rename($stage, $marker);
            }
            $lock = erasedataLockCapturedRoot($root);
            FileUtil::$log = [];
            $collector->run(dirname($root));
            $message = implode("\n", FileUtil::$log);
            $this->assertTrue(
                is_dir($root) && strpos($message, 'lock is busy') !== false
                && strpos($message, 'will retry') !== false && strpos($message, 'removed by hand') === false,
                $state . ' belongs to a live creator',
            );
            fclose($lock);
            $this->assertSame(0, $fs->reads, 'the lock precedes inspection of the changing directory');
            if (!is_dir($root)) {
                return;
            }

            $operation = $state === 'empty' ? 'removeDirectory' : 'unlink';
            $failed = new ErasedataCollectorFixture([$operation . ':*' => ['path' => $target, 'result' => false]]);
            FileUtil::$log = [];
            (new ErasedataCollector($failed, null, null, null, false))->run(dirname($root));
            $message = implode("\n", FileUtil::$log);
            $this->assertTrue(
                file_exists($target) && strpos($message, 'will retry') !== false
                && strpos($message, 'removed by hand') === false && strpos($message, 'lock is busy') === false,
                $state . ' cleanup can retry after a failed ' . $operation,
            );
        }
        $this->assertTrue(erasedataResumeCapturedEntries(dirname($root), $key, $this->fs), 'retry succeeds');
        $this->assertSame(false, is_dir($root), 'the next pass retires the marker');
    }

    public function testFailedOpensAreNotLockContention()
    {
        $key = 'manifest-consumption';
        $root = erasedataCreateCapturedEntryRoot($this->path, $key, lstat($this->path), $this->fs);
        unlink($root . '/.name');
        $discard = 'MarkerOpenCut\\erasedataDiscardCompletedCapturedRoot';
        if (!function_exists($discard)) {
            eval('namespace MarkerOpenCut; use \\ErasedataFilesystemOps; use \\ErasedataManifestCodec;'
                . 'function fopen($path, $mode) { return false; }'
                . loadFunctionDefinition(__DIR__ . '/../../../plugins/erasedata/filesystem.php', 'erasedataDiscardCompletedCapturedRoot'));
        }
        $failure = null;
        $this->assertSame(false, $discard($root, $key, $this->fs, $failure), 'the unreadable marker remains');
        $this->assertSame('retry', $failure, 'failure to open the marker allows a retry');
        unlink($root . '/.initialized');
        rmdir($root);
        $failure = null;
        $this->assertSame(false, erasedataLockCapturedRoot($root, $failure), 'opening the vanished root fails');
        $this->assertSame('retry', $failure, 'only lock contention is busy');
    }

    public function testQueueReportsPersistentCapturesForManualInspection()
    {
        $key = 'manifest-consumption';
        $collector = new ErasedataCollector($this->fs, null, null, null, false);
        foreach (['setgid shell', 'replaced entry'] as $case) {
            $stat = lstat($this->path);
            $root = erasedataCreateCapturedEntryRoot($this->path, $key, $stat, $this->fs);
            if ($case === 'setgid shell') {
                unlink($root . '/.name');
                chmod($root, 02700);
                $this->assertSame(02700, fileperms($root) & 07777, 'the shell retained setgid');
            } else {
                $entry = $root . '/entry';
                $rename = new ErasedataSettlingRenameFixture('~/entry$~', 1, true);
                $this->assertTrue($rename->rename($this->path, $entry) && $rename->settle($entry), 'the capture settled');
                $this->assertTrue(lstat($entry)['ino'] !== $stat['ino'], 'another inode replaced the captured entry');
            }
            for ($pass = 1; $pass <= 3; $pass++) {
                FileUtil::$log = [];
                $collector->run(dirname($root));
                $message = implode("\n", FileUtil::$log);
                $this->assertTrue(
                    is_dir($root) && strpos($message, 'key=' . $key . ' directory="' . $root . '"') !== false,
                    $case . ' identifies the retained directory and key on pass ' . $pass,
                );
                $this->assertTrue(
                    strpos($message, 'the capture could not be resumed. Inspect it') !== false
                    && strpos($message, 'Nothing in the queue runs until') !== false
                    && strpos($message, 'will retry') === false,
                    $case . ' needs inspection on pass ' . $pass,
                );
            }
            TestTree::remove($root);
        }
    }

    public function testAnOpenNameCannotBeResumedWhileTheWriterHoldsTheLock()
    {
        $key = 'manifest-consumption';
        $root = erasedataCreateCapturedEntryRoot($this->path, $key, lstat($this->path), $this->fs);
        $lock = erasedataLockCapturedRoot($root);
        $this->assertSame(false, erasedataCapturedEntryRoots($this->path, $key, $this->fs), 'a direct retry also waits for the creator');
        file_put_contents($root . '/.name', base64_encode('pub'));
        $this->assertSame(false, erasedataResumeCapturedEntries(dirname($root), $key, $this->fs, $blocker, $failure), 'a valid prefix of the name cannot skip the busy root');
        $this->assertTrue($failure === 'busy' && $blocker === $root, 'the live writer is reported');
        fclose($lock);
    }

    public function testQueueNamesTheUnsignedLeftoverAndTheManualRepairOnEveryPass()
    {
        $key = 'manifest-consumption';
        $root = erasedataCreateCapturedEntryRoot($this->path, $key, lstat($this->path), $this->fs);
        unlink($root . '/.initialized');
        $collector = new ErasedataCollector($this->fs, null, null, null, false);
        for ($pass = 1; $pass <= 2; $pass++) {
            FileUtil::$log = [];
            $collector->run(dirname($root));
            $message = implode("\n", FileUtil::$log);
            $this->assertTrue(strpos($message, $root) !== false && strpos($message, $key) !== false, 'the diagnostic identifies the directory and reservation key');
            $this->assertTrue(strpos($message, 'Nothing in the queue runs until that directory is removed by hand') !== false, 'a permanent hold names its consequence and remedy');
            $this->assertSame(base64_encode('public'), file_get_contents($root . '/.name'), 'an unsigned name is never swept');
        }
    }

    public function testQueueRefusesMalformedRootsAndOldIncompleteMarkers()
    {
        $key = 'manifest-consumption';
        $root = erasedataCreateCapturedEntryRoot($this->path, $key, lstat($this->path), $this->fs);
        unlink($root . '/.name');
        $marker = $root . '/.initialized';
        chmod($marker, 0644);
        foreach (['mode', 'size', 'name'] as $case) {
            if ($case === 'size') {
                chmod($marker, 0600);
                file_put_contents($marker, 'partial');
            } elseif ($case === 'name') {
                unlink($marker);
                $invalid = dirname($root) . '/.erasedata-entry-invalid';
                rename($root, $invalid);
                $root = $invalid;
            }
            FileUtil::$log = [];
            (new ErasedataCollector($this->fs, null, null, null, false))->run(dirname($root));
            $message = implode("\n", FileUtil::$log);
            $this->assertTrue(is_dir($root) && strpos($message, $root) !== false
                && strpos($message, 'removed by hand') !== false, 'an invalid ' . $case . ' needs operator inspection');
        }
    }

    public function testInterruptedInitializationLeavesOnlyRecoverableMetadata()
    {
        chmod(dirname($this->path), 02700);
        foreach ([$this->key, 'manifest-consumption'] as $key) {
            try {
                $this->withNameWrite($key, function ($namePath) use ($key) {
                    $root = dirname($namePath);
                    $this->assertSame(0700, fileperms($root) & 07777, 'setgid is not inherited by the private root');
                    $this->assertSame(['.', '..', '.initialized'], scandir($root), 'only the marker is published first');
                    $this->assertSame(false, erasedataDiscardCompletedCapturedRoot($root, $key, $this->fs), 'a second collector leaves the creator alone');
                    if ($key === 'manifest-consumption') {
                        FileUtil::$log = [];
                        $collector = new ErasedataCollector($this->fs, null, null, null, false);
                        $collector->run(dirname($root));
                        $message = implode("\n", FileUtil::$log);
                        $this->assertTrue(strpos($message, $root) !== false && strpos($message, 'lock is busy') !== false
                            && strpos($message, 'removed by hand') === false, 'a busy queue names the lock without advising deletion');
                    }
                    throw new RuntimeException('interrupted');
                });
                $this->assertTrue(false, 'the creator reached the name write');
            } catch (RuntimeException $e) {
                $this->assertSame('interrupted', $e->getMessage(), 'the interruption was at the intended write');
            }
            $this->assertTrue(erasedataResumeCapturedEntries(dirname($this->path), $key, $this->fs), 'a later collector sweeps the metadata');
            $this->assertSame(['.', '..', 'public'], scandir(dirname($this->path)), 'no capture remains');
            $this->assertSame('public bytes', file_get_contents($this->path), 'the public entry was not captured');
        }
    }

    public function testOnlyAnEmptyPrivateNameCanBeSweptAfterAnInterruptedOpen()
    {
        foreach ([$this->key, 'manifest-consumption'] as $key) {
            foreach (['empty', 'hardlink', 'symlink', 'partial'] as $case) {
                $root = null;
                try {
                    $this->withNameWrite($key, function ($namePath) use (&$root, $key) {
                        $root = dirname($namePath);
                        fclose(fopen($namePath, 'xb'));
                        $this->assertSame(false, erasedataDiscardCompletedCapturedRoot($root, $key, $this->fs), 'the creator still holds the directory lock');
                        throw new RuntimeException('interrupted');
                    });
                } catch (RuntimeException $e) {
                    $this->assertSame('interrupted', $e->getMessage(), 'the name was opened');
                }
                $name = $root . '/.name';
                if ($case === 'empty') {
                    $this->assertSame(false, erasedataCapturedShellNameStat($root, scandir($root), fileowner($name) + 1), 'an empty name owned by another uid is retained');
                }
                if ($case === 'hardlink') {
                    link($name, $this->dir . '/copy');
                } elseif ($case === 'symlink') {
                    unlink($name);
                    touch($this->dir . '/copy');
                    symlink($this->dir . '/copy', $name);
                } elseif ($case === 'partial') {
                    file_put_contents($name, 'x');
                }
                $heal = $case === 'empty';
                $this->assertSame($heal, erasedataResumeCapturedEntries(dirname($this->path), $key, $this->fs), $case . ' gets the expected verdict');
                $this->assertSame(!$heal, is_dir($root), 'only a verifiably empty record is removed');
                $this->assertSame('public bytes', file_get_contents($this->path), 'the public entry remains');
                TestTree::remove($root);
                if ($case === 'hardlink' || $case === 'symlink') {
                    unlink($this->dir . '/copy');
                }
            }
        }
    }

    public function testShortNameWriteRollsBackBothRecords()
    {
        $result = $this->withNameWrite($this->key, function ($path, $bytes, $flags) {
            return file_put_contents($path, substr($bytes, 0, -1), $flags);
        });
        $this->assertSame(false, $result, 'a short name write refuses capture');
        $this->assertSame(['.', '..', 'public'], scandir(dirname($this->path)), 'neither metadata record remains');
    }

    public function testRecoveryRechecksTheEmptyNameBeforeUnlinkingIt()
    {
        $root = erasedataCreateCapturedEntryRoot($this->path, $this->key, lstat($this->path), $this->fs);
        $name = $root . '/.name';
        file_put_contents($name, '');
        $busy = new ErasedataCollectorFixture(['unlink:*' => ['path' => $name, 'result' => false]]);
        $this->assertSame(false, erasedataDiscardCompletedCapturedRoot($root, $this->key, $busy), 'a failed unlink keeps the marker');
        $this->assertTrue(erasedataPrivateMarkerIsValid($root, $this->key), 'the empty name can be retried');
        $changing = new class extends ErasedataFilesystemOps {
            public $name;

            public function scanDirectory($path)
            {
                if ($path === dirname($this->name, 2)) {
                    file_put_contents($this->name, 'changed');
                }
                return parent::scanDirectory($path);
            }
        };
        $changing->name = $name;
        $this->assertSame(false, erasedataDiscardCompletedCapturedRoot($root, $this->key, $changing), 'a name that acquired bytes is retained');
        $this->assertSame('changed', file_get_contents($name), 'the second inspection protects the new bytes');
    }

    public function testUnavailableLockOrMarkerLeavesNoMetadata()
    {
        $busy = new class extends ErasedataFilesystemOps {
            public $handle;

            public function makeDirectory($path, $mode)
            {
                if (!parent::makeDirectory($path, $mode)) {
                    return false;
                }
                $this->handle = fopen($path, 're');
                if (!flock($this->handle, LOCK_SH | LOCK_NB)) {
                    throw new RuntimeException('could not hold capture lock');
                }
                return true;
            }
        };
        $identity = lstat($this->path);
        $this->assertSame(false, erasedataCreateCapturedEntryRoot($this->path, $this->key, $identity, $busy), 'a busy capture refuses initialization');
        fclose($busy->handle);
        $this->assertSame(false, erasedataCreateCapturedEntryRoot($this->path, 'invalid', $identity, $this->fs), 'an unavailable marker refuses initialization');
        $this->assertSame(['.', '..', 'public'], scandir(dirname($this->path)), 'no partial root remains');
    }

    public function testCleanupChecksBothThePublishedNameAndItsTarget()
    {
        $old = umask(0022);
        try {
            $root = erasedataCreateCapturedEntryRoot($this->path, $this->key, lstat($this->path), $this->fs);
        } finally {
            umask($old);
        }
        $this->assertSame(0600, fileperms($root . '/.name') & 0777, 'the name is private');
        $this->assertSame('public', erasedataCapturedEntryName($root), 'the original name is recoverable');
        $reason = null;
        $this->assertSame(false, $this->resumeCleanup($this->path . '-other', $reason), 'the name must be among the targets');
        file_put_contents($root . '/.name', base64_encode('public-other'));
        $this->assertSame(false, $this->resumeCleanup($this->path . '-other', $reason), 'the target must also match the root');
        $this->assertTrue(is_dir($root), 'a mismatched name prevents cleanup');
        file_put_contents($root . '/.name', base64_encode('public'));
        $this->assertTrue($this->resumeCleanup($this->path, $reason), 'a matching capture resumes');
        $this->assertSame(false, is_dir($root), 'the completed root is gone');
    }

    public function testCleanupResumesOnlyItsOwnEmptyOrAuthenticatedShell()
    {
        foreach (['marker', 'empty', 'unsigned', 'payload'] as $case) {
            $root = erasedataCreateCapturedEntryRoot($this->path, $this->key, lstat($this->path), $this->fs);
            if (!is_string($root)) {
                throw new RuntimeException('could not create a capture');
            }
            if ($case !== 'unsigned') {
                unlink($root . '/.name');
            }
            if ($case === 'empty' || $case === 'unsigned') {
                unlink($root . '/.initialized');
            }
            if ($case === 'payload') {
                file_put_contents($root . '/entry', 'captured bytes');
            }
            $reason = null;
            $this->assertSame(false, $this->resumeCleanup($this->path . '-other', $reason), 'a different target cannot retire the root');
            $this->assertSame('capture-unbound', $reason, 'the unbound capture is reported');
            $this->assertTrue(is_dir($root), 'the other target leaves the root alone');
            $heal = $case === 'marker' || $case === 'empty';
            $this->assertSame($heal, $this->resumeCleanup($this->path, $reason), $case . ' returns the expected cleanup result');
            $this->assertSame(!$heal, is_dir($root), $case . ' leaves only unresolved captures');
            $this->assertSame('public bytes', file_get_contents($this->path), 'cleanup preserves the public entry');
            if ($case === 'payload') {
                $this->assertSame('captured bytes', file_get_contents($root . '/entry'), 'unbound payload is never discarded');
            }
            TestTree::remove($root);
        }
    }

    public function testCleanupStillChecksTheNextCaptureInTheSameParent()
    {
        $second = $this->path . '-second';
        file_put_contents($second, 'second');
        foreach ([true, false] as $named) {
            $roots = [];
            foreach ([$this->path, $second] as $file) {
                $root = erasedataCreateCapturedEntryRoot($file, $this->key, lstat($file), $this->fs);
                $roots[$root] = $file;
            }
            ksort($roots, SORT_STRING);
            [$first, $other] = array_keys($roots);
            if (!$named) {
                unlink($first . '/.name');
            }
            unlink($other . '/.initialized');
            $reason = null;
            $this->assertSame(false, $this->resumeCleanup($roots[$first], $reason), 'the sweep must check the next capture');
            $this->assertSame('capture-unbound', $reason, 'the next unsigned root is reported');
            $this->assertTrue(is_dir($other), 'the unsigned capture is retained');
            TestTree::remove($first);
            TestTree::remove($other);
        }
    }

    public function testForcedDirectoryReplayRequiresTheOriginalCapturedDirectory()
    {
        global $profileMask;
        $profileMask = 0700;
        FileUtil::$settingsPath = $this->dir;
        $queue = dirname($this->key);
        $hash = str_repeat('A', 40);
        $list = $queue . '/' . $hash . '.list';
        $directory = dirname($this->path);
        $paths = ['base' => $directory, 'name' => 'data', 'multi' => true, 'files' => [$this->path]];
        file_put_contents($list, ErasedataManifestCodec::encode($hash, $paths, 2));
        rXMLRPCRequest::$responses = [
            'd.hash' => ['ok' => true, 'fault' => true, 'val' => [], 'faultString' => 'invalid parameters: info-hash not found'],
            'd.multicall' => ['ok' => true, 'fault' => false, 'fleet' => [], 'faults' => []],
        ];
        $fs = new class ([]) extends ErasedataCollectorFixture {
            public $cut = false;

            public function rename($from, $to)
            {
                if (!$this->cut && basename($from) === 'public' && basename($to) === 'entry') {
                    // Leave the marker-only state before the first child moves.
                    unlink(dirname($to) . '/.name');
                    $this->cut = true;
                    throw new RuntimeException('interrupted');
                }
                return parent::rename($from, $to);
            }
        };
        $run = function () use ($fs, $queue) {
            $collector = new ErasedataCollector($fs, 'erasedataTorrentPresence', 'erasedataCollectPaths', 'eLog', true);
            $collector->run($queue);
        };
        try {
            $run();
        } catch (RuntimeException $e) {
            $this->assertSame('interrupted', $e->getMessage(), 'interrupted inside the captured directory');
        }
        $this->assertTrue($fs->cut && is_link($directory) && is_file($list), 'the forced job and its link are still present');
        $capture = realpath($directory);
        $held = $this->dir . '/held';
        rename($capture, $held);
        $run();
        $this->assertTrue(is_file($list) && is_link($directory), 'a missing captured directory cannot settle this job');
        mkdir($capture, 0700);
        $run();
        $this->assertTrue(is_file($list) && is_dir($capture), 'a replacement directory cannot settle this job');
        rmdir($capture);
        $this->assertSame('public bytes', file_get_contents($held . '/public'), 'the original directory is untouched');
        rename($held, $capture);
        $run();
        $this->assertSame(false, file_exists($list), 'the retry retires the manifest');
        $this->assertSame(false, file_exists($directory) || is_link($directory), 'the retry completes the forced removal');
        $this->assertSame([], glob($queue . '/.erasedata-rmdir-intent-*'), 'the directory intent is retired');
    }

    // Interrupt the actual writer, leaving the same on-disk state as a killed process.
    private function withMarkerCut($key, $step)
    {
        $create = 'MarkerCut\\erasedataCreateCapturedEntryRoot';
        if (!function_exists($create)) {
            $source = __DIR__ . '/../../../plugins/erasedata/filesystem.php';
            eval(<<<'PHP'
                namespace MarkerCut;
                use \ErasedataFilesystemOps;
                use \FileUtil;
                class Cut {public static $step;}
                function chmod($path, $mode) {
                    if (strpos(basename($path), '.initialized') !== false) {
                        if (Cut::$step === 'chmod-failure') {
                            return false;
                        }
                        if (Cut::$step === 'chmod') {
                            throw new \RuntimeException('chmod');
                        }
                    }
                    return \chmod($path, $mode);
                }
                function fwrite($stream, $bytes) {
                    if (Cut::$step === 'partial') {
                        \fwrite($stream, substr($bytes, 0, 13));
                        throw new \RuntimeException('partial');
                    }
                    if (Cut::$step === 'write') {
                        throw new \RuntimeException('write');
                    }
                    return \fwrite($stream, $bytes);
                }
                function rename($from, $to) {
                    if (Cut::$step === 'chmod-failure') {
                        return \rename($from, $to);
                    }
                    if (Cut::$step === 'rename-failure') {
                        return false;
                    }
                    throw new \RuntimeException('rename');
                }
                PHP
                . loadFunctionDefinition($source, 'erasedataWriteDurableFile')
                . loadFunctionDefinition($source, 'erasedataCreatePrivateMarker')
                . loadFunctionDefinition($source, 'erasedataCreateCapturedEntryRoot'));
        }
        $cut = 'MarkerCut\\Cut';
        $cut::$step = $step;
        return $create($this->path, $key, lstat($this->path), $this->fs);
    }

    // Keep the real creator and marker. Intercept only the name write.
    private function withNameWrite($key, $write)
    {
        $create = 'CaptureCut\\erasedataCreateCapturedEntryRoot';
        if (!function_exists($create)) {
            eval('namespace CaptureCut; use \ErasedataFilesystemOps; use \FileUtil;'
                . 'class Cut {public static $write;}'
                . 'function file_put_contents($path, $bytes, $flags) {'
                . 'return (Cut::$write)($path, $bytes, $flags);}'
                . loadFunctionDefinition(__DIR__ . '/../../../plugins/erasedata/filesystem.php', 'erasedataCreateCapturedEntryRoot'));
        }
        $cut = 'CaptureCut\\Cut';
        $cut::$write = $write;
        try {
            return $create($this->path, $key, lstat($this->path), $this->fs);
        } finally {
            $cut::$write = null;
        }
    }

    private function resumeCleanup($file, &$reason)
    {
        return erasedataResumeCleanupCapturedTargets(
            ['base' => dirname($file), 'files' => [$file . '-first', $file]],
            $this->key,
            ['observations' => []],
            $this->fs,
            $reason,
        );
    }
}
