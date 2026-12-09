<?php

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/CollectorFixture.php');
require_once(__DIR__ . '/../../../plugins/erasedata/collector.php');

class SuccessorChangingAndRearmTest extends TestCase
{
    private $dir;

    public function setUp()
    {
        global $profileMask;
        $profileMask = 0700;
        $this->dir = sys_get_temp_dir() . '/ed-f2n1-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        FileUtil::$settingsPath = $this->dir . '/settings';
        mkdir(FileUtil::$settingsPath, 0700);
        FileUtil::$log = [];
        rXMLRPCRequest::$responses = [];
        rXMLRPCRequest::$requested = [];
    }

    public function tearDown()
    {
        $this->removeTree($this->dir);
    }

    public function testSuccessorSnapshotDistinguishesConcurrentFileCreationAndChangesFromUnsafePaths()
    {
        $base = $this->dir . '/payload';
        mkdir($base, 0700);

        // 1. Absent at Read 1, created as a regular file by rTorrent before Read 2 -> successor-changing.
        $created = $base . '/created-mid-scan.bin';
        $creatingFs = new class ($created) extends ErasedataFilesystemOps {
            private $target;
            private $didCreate = false;
            public function __construct($target)
            {
                $this->target = $target;
            }
            public function entryIdentity($path)
            {
                $res = parent::entryIdentity($path);
                if (!$this->didCreate && $path === $this->target) {
                    $this->didCreate = true;
                    file_put_contents($this->target, 'created-by-rtorrent');
                }
                return $res;
            }
        };
        $reason = null;
        $this->assertSame(
            false,
            erasedataCleanupSuccessorSnapshot([$created], $creatingFs, $reason),
            'mid-snapshot creation refuses the snapshot',
        );
        $this->assertSame(
            'successor-changing',
            $reason,
            'mid-snapshot creation is classified as successor-changing, not unsafe-path',
        );

        // 1b. Absent at both entryIdentity and targetIdentity, created before Read 2 -> successor-changing.
        $createdAfterTarget = $base . '/created-after-target.bin';
        $creatingAfterTargetFs = new class ($createdAfterTarget) extends ErasedataFilesystemOps {
            private $target;
            private $didCreate = false;
            public function __construct($target)
            {
                $this->target = $target;
            }
            public function targetIdentity($path)
            {
                $res = parent::targetIdentity($path);
                if (!$this->didCreate && $path === $this->target) {
                    $this->didCreate = true;
                    file_put_contents($this->target, 'created-after-target');
                }
                return $res;
            }
        };
        $reason = null;
        $this->assertSame(
            false,
            erasedataCleanupSuccessorSnapshot([$createdAfterTarget], $creatingAfterTargetFs, $reason),
            'post-targetIdentity creation refuses the snapshot',
        );
        $this->assertSame(
            'successor-changing',
            $reason,
            'post-targetIdentity creation is classified as successor-changing',
        );

        // 2. Existing regular file replaced by another inode between Read 1 and Read 2 -> successor-changing.
        $replaced = $base . '/replaced-mid-scan.bin';
        file_put_contents($replaced, 'v1');
        $replacingFs = new class ($replaced) extends ErasedataFilesystemOps {
            private $target;
            private $didReplace = false;
            public function __construct($target)
            {
                $this->target = $target;
            }
            public function targetIdentity($path)
            {
                $res = parent::targetIdentity($path);
                if (!$this->didReplace && $path === $this->target) {
                    $this->didReplace = true;
                    $tmp = $this->target . '.new';
                    file_put_contents($tmp, 'v2');
                    rename($tmp, $this->target);
                }
                return $res;
            }
        };
        $reason = null;
        $this->assertSame(
            false,
            erasedataCleanupSuccessorSnapshot([$replaced], $replacingFs, $reason),
            'mid-snapshot inode replacement refuses the snapshot',
        );
        $this->assertSame(
            'successor-changing',
            $reason,
            'mid-snapshot regular file replacement is classified as successor-changing',
        );

        // 3. Existing regular file unlinked between Read 1 and Read 2 -> successor-changing (not unsafe-path) when Read 2 fails.
        $snapshotStable = erasedataCleanupSuccessorSnapshot([$created], new ErasedataFilesystemOps(), $reason);
        $this->assertTrue(is_array($snapshotStable), 'once stable, snapshot succeeds');
        unlink($created);
        $reason = null;
        $this->assertSame(
            false,
            erasedataCleanupSuccessorSnapshotStillMatches($snapshotStable, new ErasedataFilesystemOps(), $reason),
            'a successor file disappearing fails revalidation',
        );
        $this->assertSame(
            'successor-changing',
            $reason,
            'revalidation mismatch is classified as successor-changing',
        );

        // 4. Real unsafe paths stay unsafe-path: directory, dangling symlink, invalid path.
        $dirTarget = $base . '/subdir';
        mkdir($dirTarget, 0700);
        $reason = null;
        $this->assertSame(
            false,
            erasedataCleanupSuccessorSnapshot([$dirTarget], new ErasedataFilesystemOps(), $reason),
            'directory target fails snapshot',
        );
        $this->assertSame('unsafe-path', $reason, 'directory target remains unsafe-path');

        $dangling = $base . '/dangling.bin';
        symlink($base . '/no-such-file.bin', $dangling);
        $reason = null;
        $this->assertSame(
            false,
            erasedataCleanupSuccessorSnapshot([$dangling], new ErasedataFilesystemOps(), $reason),
            'dangling symlink fails snapshot',
        );
        $this->assertSame('unsafe-path', $reason, 'dangling symlink remains unsafe-path');

        $reason = null;
        $this->assertSame(
            false,
            erasedataCleanupSuccessorSnapshot([''], new ErasedataFilesystemOps(), $reason),
            'empty path fails snapshot',
        );
        $this->assertSame('unsafe-path', $reason, 'empty path remains unsafe-path');

        // 5. Revalidation finding a newly created directory (not regular file) stays unsafe-path.
        $becomesDir = $base . '/becomes-dir';
        $absentSnapshot = erasedataCleanupSuccessorSnapshot([$becomesDir], new ErasedataFilesystemOps(), $reason);
        $this->assertTrue(is_array($absentSnapshot), 'absent path snapshots cleanly');
        mkdir($becomesDir, 0700);
        $reason = null;
        $this->assertSame(
            false,
            erasedataCleanupSuccessorSnapshotStillMatches($absentSnapshot, new ErasedataFilesystemOps(), $reason),
            'absent path turning into directory fails revalidation',
        );
        $this->assertSame('unsafe-path', $reason, 'absent path turning into directory remains unsafe-path');

        // 6. Read 1 observes a valid regular file, then Read 2 (current identity) fails -> successor-changing (m6).
        $becomesUnresolvable = $base . '/read1-file-read2-unresolvable.bin';
        file_put_contents($becomesUnresolvable, 'v1');
        $read2FailsFs = new class ($becomesUnresolvable, $base . '/no-such-target.bin') extends ErasedataFilesystemOps {
            private $target;
            private $missing;
            private $swapped = false;
            public function __construct($target, $missing)
            {
                $this->target = $target;
                $this->missing = $missing;
            }
            public function targetIdentity($path)
            {
                $res = parent::targetIdentity($path);
                if (!$this->swapped && $path === $this->target) {
                    $this->swapped = true;
                    unlink($this->target);
                    symlink($this->missing, $this->target);
                }
                return $res;
            }
        };
        $reason = null;
        $this->assertSame(
            false,
            erasedataCleanupSuccessorSnapshot([$becomesUnresolvable], $read2FailsFs, $reason),
            'valid Read 1 followed by unresolvable Read 2 fails snapshot',
        );
        $this->assertSame(
            'successor-changing',
            $reason,
            'valid Read 1 followed by unresolvable Read 2 is classified as successor-changing',
        );

        // 7a. Read 1a sees a directory, then removed before Read 1b and replaced by a file before Read 2 -> unsafe-path (m9 entryTypeOk).
        $dirToFileA = $base . '/dir-entry-to-file';
        mkdir($dirToFileA, 0700);
        $dirEntryToFileFs = new class ($dirToFileA) extends ErasedataFilesystemOps {
            private $target;
            private $stage = 0;
            public function __construct($target)
            {
                $this->target = $target;
            }
            public function entryIdentity($path)
            {
                $res = parent::entryIdentity($path);
                if ($this->stage === 0 && $path === $this->target) {
                    $this->stage = 1;
                    rmdir($this->target);
                }
                return $res;
            }
            public function targetIdentity($path)
            {
                $res = parent::targetIdentity($path);
                if ($this->stage === 1 && $path === $this->target) {
                    $this->stage = 2;
                    file_put_contents($this->target, 'regular-now');
                }
                return $res;
            }
        };
        $reason = null;
        $this->assertSame(
            false,
            erasedataCleanupSuccessorSnapshot([$dirToFileA], $dirEntryToFileFs, $reason),
            'directory in Read 1a replaced by file before Read 2 fails snapshot',
        );
        $this->assertSame(
            'unsafe-path',
            $reason,
            'directory in Read 1a replaced by file remains unsafe-path',
        );

        // 7b. Read 1a sees absent, directory created before Read 1b, replaced by file before Read 2 -> unsafe-path (m9 targetTypeOk).
        $dirToFileB = $base . '/dir-target-to-file';
        $dirTargetToFileFs = new class ($dirToFileB) extends ErasedataFilesystemOps {
            private $target;
            private $stage = 0;
            public function __construct($target)
            {
                $this->target = $target;
            }
            public function entryIdentity($path)
            {
                $res = parent::entryIdentity($path);
                if ($this->stage === 0 && $path === $this->target) {
                    $this->stage = 1;
                    mkdir($this->target, 0700);
                }
                return $res;
            }
            public function targetIdentity($path)
            {
                $res = parent::targetIdentity($path);
                if ($this->stage === 1 && $path === $this->target) {
                    $this->stage = 2;
                    rmdir($this->target);
                    file_put_contents($this->target, 'regular-now');
                }
                return $res;
            }
        };
        $reason = null;
        $this->assertSame(
            false,
            erasedataCleanupSuccessorSnapshot([$dirToFileB], $dirTargetToFileFs, $reason),
            'directory in Read 1b replaced by file before Read 2 fails snapshot',
        );
        $this->assertSame(
            'unsafe-path',
            $reason,
            'directory in Read 1b replaced by file remains unsafe-path',
        );
    }

    public function testCollectorReportsPostCaptureSuccessorChangingDistinctFromRpcUnknown()
    {
        $queue = FileUtil::$settingsPath . '/erasedata';
        mkdir($queue, 0700);
        $base = $this->dir . '/post-capture';
        mkdir($base, 0700);
        $old = $base . '/old.bin';
        $new = $base . '/new.bin';
        file_put_contents($old, 'obsolete-data');

        $oldHash = str_repeat('A', 40);
        $newHash = str_repeat('B', 40);
        $marker = str_repeat('c', 32);
        $record = $oldHash . '-started-1796000000';
        $identity = erasedataCleanupCurrentIdentity($old);
        $this->assertTrue(is_array($identity), 'old identity captured');
        $payload = ErasedataManifestCodec::encodeCleanupObsolete(
            $oldHash,
            $newHash,
            $marker,
            $record,
            $base,
            [[
                'path' => $old,
                'identity' => [
                    'canonical' => $identity['path'],
                    'lstat' => ['dev' => $identity['lstat']['dev'], 'ino' => $identity['lstat']['ino']],
                    'stat' => ['dev' => $identity['stat']['dev'], 'ino' => $identity['stat']['ino']],
                    'size' => $identity['size'],
                    'mtime' => $identity['mtime'],
                ],
            ]],
        );
        $stem = $oldHash . '.cleanup.124.tok2';
        file_put_contents($queue . '/' . $stem . '.tmp', $payload);
        file_put_contents($queue . '/' . $stem . '.list', '');

        $presence = function ($hash) use ($newHash) {
            return $hash === $newHash ? ERASEDATA_TORRENT_PRESENT : ERASEDATA_TORRENT_ABSENT;
        };
        $paths = function ($hash) use ($newHash, $base, $new) {
            return $hash === $newHash ? ['base' => $base, 'multi' => '1', 'files' => [$new]] : false;
        };

        // Case A: initial snapshot + batch revalidation succeed while $new is absent;
        // after capture, the post-capture snapshot sees $new created mid-observation -> successor-changing (m7).
        $postCaptureChangingFs = new class ($new) extends ErasedataCollectorFixture {
            private $target;
            private $calls = 0;
            public function __construct($target)
            {
                parent::__construct([]);
                $this->target = $target;
            }
            public function entryIdentity($path)
            {
                $res = parent::entryIdentity($path);
                if ($path === $this->target) {
                    $this->calls++;
                    // Calls 1 & 2: initial snapshot + batch revalidation. Call 3: post-capture snapshot.
                    if ($this->calls === 3) {
                        file_put_contents($this->target, 'created-after-capture');
                    }
                }
                return $res;
            }
        };
        $retentionsA = [];
        $collectorA = new ErasedataCollector($postCaptureChangingFs, $presence, $paths, function () {}, false);
        $collectorA->reportRetentionsTo(function ($kind, $hash, $gen, $reason) use (&$retentionsA) {
            $retentionsA[] = [$kind, $hash, $gen, $reason];
        });
        $collectorA->run($queue);
        $this->assertSame(
            [['cleanup', $oldHash, 'none', 'successor-changing']],
            $retentionsA,
            'post-capture concurrent successor creation reports successor-changing, not rpc-unknown',
        );
        $this->assertTrue(is_file($old), 'old file is restored when post-capture snapshot fails');

        // Case B: post-capture successor RPC fails -> stays rpc-unknown.
        $pathCalls = 0;
        $failingPostPaths = function ($hash) use ($newHash, $base, $new, &$pathCalls) {
            if ($hash !== $newHash) {
                return false;
            }
            $pathCalls++;
            return $pathCalls === 1 ? ['base' => $base, 'multi' => '1', 'files' => [$new]] : false;
        };
        $retentionsB = [];
        $collectorB = new ErasedataCollector(new ErasedataCollectorFixture([]), $presence, $failingPostPaths, function () {}, false);
        $collectorB->reportRetentionsTo(function ($kind, $hash, $gen, $reason) use (&$retentionsB) {
            $retentionsB[] = [$kind, $hash, $gen, $reason];
        });
        $collectorB->run($queue);
        $this->assertSame(
            [['cleanup', $oldHash, 'none', 'rpc-unknown']],
            $retentionsB,
            'post-capture successor RPC failure stays rpc-unknown',
        );
        $this->assertTrue(is_file($old), 'old file is restored when post-capture RPC fails');
    }

    public function testCollectorReportsSuccessorChangingOnConcurrentCreationAndCompletesOnRetry()
    {
        $queue = FileUtil::$settingsPath . '/erasedata';
        mkdir($queue, 0700);
        $base = $this->dir . '/sdi';
        mkdir($base, 0700);
        $old = $base . '/old.bin';
        $new = $base . '/new.bin';
        file_put_contents($old, 'obsolete-data');

        $oldHash = str_repeat('A', 40);
        $newHash = str_repeat('B', 40);
        $marker = str_repeat('c', 32);
        $record = $oldHash . '-started-1796000000';
        $identity = erasedataCleanupCurrentIdentity($old);
        $this->assertTrue(is_array($identity), 'old identity captured');
        $payload = ErasedataManifestCodec::encodeCleanupObsolete(
            $oldHash,
            $newHash,
            $marker,
            $record,
            $base,
            [[
                'path' => $old,
                'identity' => [
                    'canonical' => $identity['path'],
                    'lstat' => ['dev' => $identity['lstat']['dev'], 'ino' => $identity['lstat']['ino']],
                    'stat' => ['dev' => $identity['stat']['dev'], 'ino' => $identity['stat']['ino']],
                    'size' => $identity['size'],
                    'mtime' => $identity['mtime'],
                ],
            ]],
        );
        $stem = $oldHash . '.cleanup.123.tok1';
        file_put_contents($queue . '/' . $stem . '.tmp', $payload);
        file_put_contents($queue . '/' . $stem . '.list', '');

        $creatingFs = new class ($new) extends ErasedataFilesystemOps {
            private $target;
            private $didCreate = false;
            public function __construct($target)
            {
                $this->target = $target;
            }
            public function entryIdentity($path)
            {
                $res = parent::entryIdentity($path);
                if (!$this->didCreate && $path === $this->target) {
                    $this->didCreate = true;
                    file_put_contents($this->target, 'new-successor-file');
                }
                return $res;
            }
        };

        $presence = function ($hash) use ($newHash) {
            return $hash === $newHash ? ERASEDATA_TORRENT_PRESENT : ERASEDATA_TORRENT_ABSENT;
        };
        $paths = function ($hash) use ($newHash, $base, $new) {
            return $hash === $newHash ? ['base' => $base, 'multi' => '1', 'files' => [$new]] : false;
        };

        // Pass 1: concurrent creation retains old file + artifacts with reason=successor-changing.
        $retentions = [];
        $collector = new ErasedataCollector($creatingFs, $presence, $paths, function () {}, false);
        $collector->reportRetentionsTo(function ($kind, $hash, $gen, $reason) use (&$retentions) {
            $retentions[] = [$kind, $hash, $gen, $reason];
        });
        $collector->run($queue);
        $this->assertSame(
            [['cleanup', $oldHash, 'none', 'successor-changing']],
            $retentions,
            'sink receives successor-changing instead of unsafe-path',
        );
        $this->assertTrue(
            is_file($old) && is_file($queue . '/' . $stem . '.tmp') && is_file($queue . '/' . $stem . '.list'),
            'retention behavior is unchanged on successor-changing',
        );

        // Pass 2: once successor file is stable, cleanup deletes old and consumes manifest + token.
        $retentions2 = [];
        $collector2 = new ErasedataCollector(new ErasedataCollectorFixture([]), $presence, $paths, function () {}, false);
        $collector2->reportRetentionsTo(function ($kind, $hash, $gen, $reason) use (&$retentions2) {
            $retentions2[] = [$kind, $hash, $gen, $reason];
        });
        $collector2->run($queue);
        $this->assertSame([], $retentions2, 'second pass succeeds without retention');
        $this->assertTrue(!file_exists($old), 'old file is removed on retry');
        $this->assertTrue(is_file($new), 'new successor file is preserved');
        $this->assertTrue(
            !file_exists($queue . '/' . $stem . '.tmp') && !file_exists($queue . '/' . $stem . '.list'),
            'cleanup manifest and token are consumed on retry',
        );
    }

    public function testStartupRearmContentionIsSilentWhenDeferredRetrySchedulesAndVisibleWhenItFails()
    {
        $queue = FileUtil::$settingsPath . '/erasedata';
        mkdir($queue, 0700);
        $held = erasedataAcquireDrainStateLock($queue);
        $this->assertTrue(is_resource($held), 'state lock acquired');
        try {
            // Confirmed one-shot retry -> silent (self-healing), refusal reason recorded.
            FileUtil::$log = [];
            rXMLRPCRequest::$responses['schedule'] = ['ok' => true, 'val' => [0]];
            $this->assertSame(false, erasedataRearmDrainSchedule(false), 'busy startup rearm returns false');
            $this->assertSame([], FileUtil::$log, 'confirmed startup retry emits no log noise');
            $this->assertSame('rearm-state-busy', erasedataAdmissionRefusalReason(), 'refusal reason is recorded');

            // Failed one-shot retry schedule -> visible refusal.
            FileUtil::$log = [];
            rXMLRPCRequest::$responses['schedule'] = ['ok' => false];
            $this->assertSame(false, erasedataRearmDrainSchedule(false), 'unconfirmed startup retry returns false');
            $log = implode("\n", FileUtil::$log);
            $this->assertTrue(
                strpos($log, 'rearm-state-busy') !== false
                && strpos($log, 'consequence=startup-recovery-retry-unconfirmed') !== false,
                'failed retry scheduling stays visible: ' . $log,
            );

            // Deferred retry itself still seeing contention -> visible refusal.
            FileUtil::$log = [];
            $this->assertSame(false, erasedataRearmDrainSchedule(true), 'busy deferred retry returns false');
            $log = implode("\n", FileUtil::$log);
            $this->assertTrue(
                strpos($log, 'rearm-state-busy') !== false
                && strpos($log, 'consequence=headless-recovery-refused-obligations-retained') !== false,
                'failed deferred retry stays visible: ' . $log,
            );
        } finally {
            erasedataReleaseDrainStateLock($held);
        }
    }

    private function removeTree($path)
    {
        if (!is_string($path) || $path === '' || (!file_exists($path) && !is_link($path))) {
            return;
        }
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);
            return;
        }
        $entries = @scandir($path);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $this->removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
