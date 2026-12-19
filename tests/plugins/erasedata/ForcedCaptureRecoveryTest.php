<?php

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/../../php/TestTree.php');
require_once(__DIR__ . '/CollectorFixture.php');
require_once(__DIR__ . '/../../../plugins/erasedata/collector.php');

class ForcedCaptureRecoveryTest extends TestCase
{
    private $dir;
    private $base;
    private $list;

    public function setUp()
    {
        global $profileMask;
        $profileMask = 0700;
        $this->dir = sys_get_temp_dir() . '/forced-' . bin2hex(random_bytes(6));
        FileUtil::$settingsPath = $this->dir;
        $this->base = $this->dir . '/data';
        mkdir($this->base, 0700, true);
        mkdir($this->dir . '/queue', 0700);
        file_put_contents($this->base . '/payload', 'original');
        $this->list = $this->dir . '/queue/' . str_repeat('A', 40) . '.list';
        $this->queue(2);
    }

    public function tearDown()
    {
        TestTree::remove($this->dir);
    }

    public function testRetryAfterSecondCaptureMkdirChecksTheRecordedDeviceAndInode()
    {
        // Leave the empty second shell, before its marker and rename.
        $this->collect(['makeDirectory:1' => [
            'basename_prefix' => 'directory.force-', 'action' => 'recreate', 'result' => false,
        ]]);
        $reserved = readlink($this->base);
        $this->assertTrue(is_dir($reserved) && !is_link($reserved), 'the first capture is still a real directory');
        $roots = glob($reserved . '.force-*');
        $this->assertSame(1, count($roots), 'the second capture stopped after mkdir');
        $this->assertSame(['.', '..'], scandir($roots[0]), 'the second shell is still empty');
        $intent = $this->intent();
        $this->assertIdentityRequired($intent, $reserved . '/payload');
        $this->assertResumes($intent);
    }

    public function testRetryBetweenSecondCaptureRenameAndLink()
    {
        [, $capture] = $this->interruptLink();
        $intent = $this->intent();
        $this->assertIdentityRequired($intent, $capture . '/payload');
        $this->assertResumes($intent);
    }

    public function testDeletingAfterInternalLinkRemovalStillChecksTheIntentIdentity()
    {
        $this->collect(['removePrivateContainer:1' => ['basename_prefix' => 'directory.force-', 'result' => false]]);
        $reserved = readlink($this->base);
        $this->assertSame(false, erasedataPathExists($reserved), 'the internal link has already been removed');
        $intent = $this->intent('deleting');
        $this->assertIdentityRequired($intent, erasedataPrivateMarkerPath(dirname($reserved)));
        $this->assertResumes($intent);
    }

    public function testForcedRetryReusesTheSameJobNameAfterNonForceRecovery()
    {
        $this->queue(1);
        // A file arrives after the empty directory has been captured.
        $this->collect(['removeDirectory:1' => [
            'basename' => 'directory', 'action' => 'recreate', 'content' => ['name' => 'payload', 'bytes' => 'late'],
        ]]);
        $this->assertTrue(!is_file($this->list) && is_link($this->base), 'the first job finishes with a recovery link');
        $this->assertSame('late', file_get_contents($this->base . '/payload'), 'the link exposes the recovered directory');
        $link = lstat($this->base);
        $reservation = dirname(readlink($this->base));
        $this->assertTrue(erasedataPrivateMarkerIsValid($reservation, $this->list), 'the same job key authenticates the reservation');
        $this->queue(2);
        $this->collect(['removePrivateContainer:1' => ['basename_prefix' => 'directory.force-', 'result' => false]]);
        $intent = $this->intent('deleting');
        $record = JSON::decodeBytes(file_get_contents($intent));
        $this->assertSame(basename($reservation), $record['reservation'], 'the force job takes over the earlier reservation');
        $this->assertSame((string) $link['dev'], $record['targetDev'], 'the intent records the public link device');
        $this->assertSame((string) $link['ino'], $record['targetIno'], 'the intent records the public link inode');
        $this->assertResumes($intent);
    }

    public function testDeletingWithoutEitherLinkRetiresTheEmptyShellWithoutRepublishing()
    {
        $this->collect(['removePrivateContainer:1' => ['basename_prefix' => '.erasedata-rmdir-', 'result' => false]]);
        $intent = $this->intent('deleting');
        $this->assertSame(false, erasedataPathExists(readlink($this->base)), 'the public link is dangling');
        unlink($this->base);
        $this->assertResumes($intent, ['makeSymlink:*' => ['result' => false]]);
    }

    public function testDirectoryReturningToTheFirstSlotDuringInspectionRequiresAnotherPass()
    {
        [$reserved, $capture] = $this->interruptLink();
        $intent = $this->intent();
        $this->collect(['scanDirectory:1' => [
            'within' => ['erasedataRecoveryLinkTarget'], 'action' => 'replace-public', 'at' => 'after',
            'public_path' => $reserved, 'replacement' => $capture,
        ]]);
        $this->assertTrue(!erasedataPathExists($capture) && is_file($this->list), 'the moved directory keeps the job pending');
        $this->assertSame('original', @file_get_contents($reserved . '/payload'), 'the first slot is inspected afresh next time');
        $this->assertResumes($intent);
    }

    public function testMissingInternalLinkRequiresTheSignedSecondCapture()
    {
        [$reserved, $capture] = $this->interruptLink();
        $intent = $this->intent();
        $marker = erasedataPrivateMarkerPath(dirname($capture));
        $saved = $this->dir . '/saved';
        rename($marker, $saved);
        foreach (['missing', 'foreign'] as $case) {
            if ($case === 'foreign') {
                copy(erasedataPrivateMarkerPath(dirname($reserved)), $marker);
            }
            $this->collect();
            $this->assertTrue(is_file($intent) && is_file($this->list), $case . ' marker keeps both records');
            $this->assertSame(false, erasedataPathExists($reserved), $case . ' marker prevents publication');
            $this->assertSame('original', @file_get_contents($capture . '/payload'), $case . ' marker protects the payload');
        }
        rename($saved, $marker);
        $this->assertResumes($intent);
    }

    public function testMissingInternalLinkDoesNotAuthorizeAChangedOrMissingCapture()
    {
        [$reserved, $capture] = $this->interruptLink();
        $intent = $this->intent();
        $held = $this->dir . '/held';
        rename($capture, $held);
        $this->collect();
        $pending = is_file($intent) && is_file($this->list);
        $this->assertTrue($pending, 'a missing second capture keeps both records');
        if (!$pending) {
            return;
        }
        mkdir($capture, 0700);
        file_put_contents($capture . '/other', 'replacement');
        $this->assertTrue(fileinode($capture) !== fileinode($held), 'the replacement has its own inode');
        $this->collect();
        $this->assertSame('replacement', @file_get_contents($capture . '/other'), 'the replacement stays untouched');
        $this->assertSame(false, erasedataPathExists($reserved), 'no link is published to the replacement');
        rename($capture, $this->dir . '/other');
        rename($held, $capture);
        unlink($this->base);
        $this->collect();
        $this->assertSame('original', @file_get_contents($capture . '/payload'), 'the original needs its public link');
        $this->assertTrue(is_file($intent) && is_file($this->list), 'the missing public link keeps both records');
        symlink($reserved, $this->base);
        $this->assertResumes($intent);
    }

    private function queue($force)
    {
        $paths = ['base' => $this->base, 'name' => 'data', 'multi' => true, 'files' => [$this->base . '/payload']];
        file_put_contents($this->list, ErasedataManifestCodec::encode(basename($this->list, '.list'), $paths, $force));
    }

    private function interruptLink()
    {
        $this->collect(['makeSymlink:1' => ['basename' => 'directory', 'result' => false]]);
        $reserved = readlink($this->base);
        $this->assertSame(false, erasedataPathExists($reserved), 'the internal link was never published');
        $captures = glob($reserved . '.force-*/directory');
        $this->assertSame(1, count($captures), 'one private directory was captured');
        $this->assertSame('original', file_get_contents($captures[0] . '/payload'), 'the payload moved with the directory');
        return [$reserved, $captures[0]];
    }

    private function collect(array $scenario = [])
    {
        $collector = new ErasedataCollector(new ErasedataCollectorFixture($scenario), static function () {
            return ERASEDATA_TORRENT_ABSENT;
        }, null, null, true);
        $collector->run(dirname($this->list));
    }

    private function intent($phase = 'captured')
    {
        $intents = glob(dirname($this->list) . '/.erasedata-rmdir-intent-*');
        $this->assertSame(1, count($intents), 'one interrupted intent remains');
        $this->assertSame($phase, JSON::decodeBytes(file_get_contents($intents[0]))['phase'], 'the intent records the interrupted phase');
        return $intents[0];
    }

    private function assertIdentityRequired($intent, $file)
    {
        $bytes = file_get_contents($intent);
        $record = JSON::decodeBytes($bytes);
        $expected = file_get_contents($file);
        foreach (['targetDev', 'targetIno'] as $field) {
            $other = $record;
            $other[$field] .= '1';
            $changed = JSON::encodeBytes($other, JSON_UNESCAPED_SLASHES);
            file_put_contents($intent, $changed);
            $this->collect();
            $this->assertTrue(is_file($this->list) && is_link($this->base), $field . ' mismatch keeps the job and link');
            $this->assertSame($changed, @file_get_contents($intent), $field . ' mismatch leaves the intent intact');
            $this->assertSame($expected, @file_get_contents($file), $field . ' mismatch protects the private entry');
        }
        file_put_contents($intent, $bytes);
    }

    private function assertResumes($intent, array $scenario = [])
    {
        $this->collect($scenario);
        $this->assertSame(false, erasedataPathExists($this->list), 'the retry retires the manifest');
        $this->assertSame(false, erasedataPathExists($intent), 'the retry clears the intent');
        $this->assertSame(false, erasedataPathExists($this->base), 'the retry removes the public link');
        $this->assertSame([], glob($this->dir . '/.erasedata-rmdir-*'), 'the retry completes private cleanup');
    }
}
