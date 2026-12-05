<?php

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/CollectorFixture.php');
require_once(__DIR__ . '/../../../plugins/erasedata/removewithdata.php');
require_once(__DIR__ . '/../../../plugins/erasedata/collector.php');

/**
 * Remove with data for a multi-file download whose base path is not a
 * directory of its own.
 *
 * Added with "Don't add the torrent's name to the path", a multi-file
 * download has the directory it was added to as its base path, rather than
 * <directory>/<name>: a downloads directory that also holds whatever else was
 * downloaded or put there. Deleting the download's files must leave that
 * directory and everything else in it, and "Delete data (with path)", which
 * removes the base whole, must fall back to deleting the download's own files.
 * A download in a directory of its own is deleted as before.
 *
 * Each case collects paths through the real erasedataCollectPaths(), encodes
 * the manifest through ErasedataManifestCodec::encode(), and applies it with
 * the real ErasedataCollector.
 */
class SharedBasePathTest extends TestCase
{
    public const HASH = '0123456789ABCDEF0123456789ABCDEF01234567';

    private $tree;
    private $listPath;
    private $areas = 0;

    public function setUp()
    {
        $this->tree = sys_get_temp_dir() . '/rutorrent-sharedbase-' . getmypid() . '-' . uniqid();
        mkdir($this->tree . '/settings/erasedata', 0700, true);
        $this->listPath = $this->tree . '/settings/erasedata';
        FileUtil::$settingsPath = $this->tree . '/settings';
        FileUtil::$log = [];
    }

    public function tearDown()
    {
        $this->wipe();
    }

    // -- added without its name: the base is the directory it was added to --

    public function testOnlyTheOwnFilesAreDeletedFromASharedDirectory()
    {
        $shared = $this->area() . '/shared';
        $bystanders = $this->bystanders($shared);
        $own = $this->download($shared, 'Pack', ['a.bin', 'sub/b.bin'], false);

        $this->removeAndCollect($own, 1, false);

        $this->assertGone($own);
        $this->assertTrue(!is_dir($shared . '/sub'), 'the subdirectory the download emptied is removed');
        $this->assertKept($bystanders);
        $this->assertTrue(is_dir($shared), 'and the directory it was added to is kept');
    }

    public function testTheDirectoryItWasAddedToIsKeptEvenWhenEmpty()
    {
        $shared = $this->area() . '/shared';
        $own = $this->download($shared, 'Pack', ['a.bin', 'sub/b.bin'], false);

        $this->removeAndCollect($own, 1, false);

        $this->assertGone($own);
        $this->assertTrue(is_dir($shared), 'the directory it was added to is kept although nothing is left in it');
    }

    public function testDeleteWithPathKeepsWhatElseIsInTheSharedDirectory()
    {
        $shared = $this->area() . '/shared';
        $bystanders = $this->bystanders($shared);
        $own = $this->download($shared, 'Pack', ['a.bin', 'sub/b.bin'], false);

        $this->removeAndCollect($own, 2, true);

        $this->assertGone($own);
        $this->assertKept($bystanders);
        $this->assertTrue(is_dir($shared), 'and the directory it was added to is kept');
        $this->assertTrue(
            strpos($this->logged(), 'is not a directory of its own; only its own files are deleted') !== false,
            'the fallback is logged: ' . $this->logged(),
        );
    }

    public function testDeleteWithPathKeepsThemForADownloadNotOpenedThisSession()
    {
        // d.base_path is empty until rtorrent opens the download, so the
        // writer reads d.directory and f.path instead.
        $shared = $this->area() . '/shared';
        $bystanders = $this->bystanders($shared);
        $own = $this->download($shared, 'Pack', ['a.bin', 'sub/b.bin'], false);
        $own['base'] = '';

        $this->removeAndCollect($own, 2, true);

        $this->assertGone($own);
        $this->assertKept($bystanders);
        $this->assertTrue(is_dir($shared), 'and the directory it was added to is kept');
    }

    public function testDeleteWithPathKeepsThemWhenTheNameCannotBeRecorded()
    {
        // A name that cannot identify a directory component is left out of the
        // manifest, and a manifest without a name has no directory of its own.
        $shared = $this->area() . '/shared';
        $bystanders = $this->bystanders($shared);
        $own = $this->download($shared, "Pa\nck", ['a.bin', 'sub/b.bin'], false);

        $this->removeAndCollect($own, 2, true);

        $this->assertGone($own);
        $this->assertKept($bystanders);
        $this->assertTrue(is_dir($shared), 'and the directory it was added to is kept');
    }

    // -- a directory of its own: unchanged --------------------------------

    public function testADirectoryOfItsOwnIsRemovedOnceEmptied()
    {
        $dir = $this->area() . '/downloads';
        $bystanders = $this->bystanders($dir);
        $own = $this->download($dir, 'Pack', ['a.bin', 'sub/b.bin'], true);

        $this->removeAndCollect($own, 1, false);

        $this->assertGone($own);
        $this->assertTrue(!is_dir($dir . '/Pack'), 'its own directory is removed');
        $this->assertKept($bystanders);
    }

    public function testADirectoryOfItsOwnBehindASymlinkIsRemovedOnceEmptied()
    {
        // The downloads directory is a link into a storage pool, the usual
        // layout: the base resolves to another path with the same name.
        $area = $this->area();
        $pool = $area . '/pool';
        @mkdir($pool, 0700, true);
        symlink($pool, $area . '/link');
        $own = $this->download($area . '/link', 'Pack', ['a.bin', 'sub/b.bin'], true);

        $this->removeAndCollect($own, 1, false);

        $this->assertGone($own);
        $this->assertTrue(!is_dir($pool . '/Pack'), 'its own directory is removed');
        $this->assertTrue(is_dir($pool), 'and the pool is kept');
    }

    public function testDeleteWithPathRemovesADirectoryOfItsOwnWhole()
    {
        $dir = $this->area() . '/downloads';
        $bystanders = $this->bystanders($dir);
        $own = $this->download($dir, 'Pack', ['a.bin', 'sub/b.bin'], true);
        // What the download's directory holds besides its files -- something
        // unpacked there -- is what "with path" is for.
        $this->file($dir . '/Pack/unpacked/extra.mkv');

        $this->removeAndCollect($own, 2, true);

        $this->assertTrue(!file_exists($dir . '/Pack'), 'its own directory is removed with everything in it');
        $this->assertKept($bystanders);
    }

    public function testASingleFileDownloadIsUnchanged()
    {
        foreach ([1 => false, 2 => true] as $mode => $force) {
            $shared = $this->area() . '/single';
            $bystanders = $this->bystanders($shared);
            $own = $this->download($shared, 'movie.mkv', ['movie.mkv'], false, false);

            $this->removeAndCollect($own, $mode, $force);

            $this->assertTrue(!file_exists($shared . '/movie.mkv'), 'the file is deleted (mode ' . $mode . ')');
            $this->assertKept($bystanders);
            $this->assertTrue(is_dir($shared), 'and the directory holding it is kept (mode ' . $mode . ')');
        }
    }

    // -- a base that does not carry the name fails safe -------------------

    public function testABaseWithAnotherNameIsNotRemovedWhole()
    {
        // Moved to a directory of another name: what else is there is not
        // known to be the download's.
        $dir = $this->area() . '/finished';
        $own = $this->download($dir . '/Renamed', 'Pack', ['a.bin', 'sub/b.bin'], false);
        $other = $this->file($dir . '/Renamed/not-of-this-download.bin');

        $this->removeAndCollect($own, 2, true);

        $this->assertGone($own);
        $this->assertTrue(is_file($other), 'a file the download does not list is kept');
        $this->assertTrue(is_dir($dir . '/Renamed'), 'and so is the directory');
    }

    public function testAListWithoutANameDeletesOnlyTheFilesItNames()
    {
        // A manifest queued by an earlier version does not name its download.
        $shared = $this->area() . '/shared';
        $bystanders = $this->bystanders($shared);
        $own = $this->download($shared, 'Pack', ['a.bin', 'sub/b.bin'], false);
        $this->queueUnnamed($own, 2);
        $this->collect(true);

        $this->assertGone($own);
        $this->assertKept($bystanders);
        $this->assertTrue(is_dir($shared), 'and the directory it names as its base is kept');
    }

    public function testAListWithoutANameKeepsEvenADirectoryOfItsOwn()
    {
        // Fewer deletions, never more: the emptied directory is left.
        $dir = $this->area() . '/downloads';
        $own = $this->download($dir, 'Pack', ['a.bin', 'sub/b.bin'], true);
        $this->queueUnnamed($own, 1);
        $this->collect(false);

        $this->assertGone($own);
        $this->assertTrue(is_dir($dir . '/Pack'), 'the directory is kept');
        $this->assertTrue(count(glob($this->listPath . '/*.list')) === 0, 'and the manifest is consumed');
    }

    public function testADirectoryOfItsOwnWithNonAsciiNameIsRemovedInCLocale()
    {
        $dir = $this->area() . '/downloads';
        $own = $this->download($dir, 'Сериал', ['Фильм.mkv'], true);
        $locale = setlocale(LC_CTYPE, '0');
        setlocale(LC_CTYPE, 'C');
        try {
            $this->removeAndCollect($own, 1, false);
        } finally {
            setlocale(LC_CTYPE, $locale);
        }
        $this->assertGone($own);
        $this->assertTrue(!is_dir($dir . '/Сериал'), 'non-ASCII own directory is removed even in C locale');
    }

    public function testV4BoundManifestBindsDownloadNameInDigest()
    {
        $paths = ['base' => '/downloads/Pack', 'multi' => '1', 'name' => 'Pack', 'files' => ['/downloads/Pack/a.bin']];
        $payload = ErasedataManifestCodec::encode(self::HASH, $paths, 2);
        $this->assertTrue(is_string($payload), 'V2 payload with name encodes cleanly');
        $intent = [
            'incarnation' => str_repeat('a', 32),
            'nonce' => str_repeat('b', 32),
            'generation' => '0000000000000001',
            'user' => 'alice',
            'digest' => hash('sha256', $payload),
        ];
        $bound = ErasedataManifestCodec::encodeBound(self::HASH, $paths, 2, $intent);
        $this->assertTrue(is_string($bound), 'V4 bound manifest with name encodes cleanly');
        $decoded = ErasedataManifestCodec::decodeBytes($bound, self::HASH);
        $this->assertTrue(is_array($decoded) && $decoded['name'] === 'Pack' && $decoded['keep_base'] === false, 'V4 bound manifest round-trips name');
        $tampered = json_decode($bound, true);
        $tampered['name'] = base64_encode('Other');
        $this->assertSame(
            false,
            ErasedataManifestCodec::decodeBytes(json_encode($tampered, JSON_UNESCAPED_SLASHES) . "\n", self::HASH),
            'altering name breaks the V4 native digest',
        );
    }

    public function testInvalidDownloadNameAndSingleFileNameAreRejected()
    {
        $this->assertSame(
            false,
            ErasedataManifestCodec::isValidDownloadName('nested/name'),
            'a download name containing a path separator cannot identify a single directory component',
        );
        $this->assertSame(
            false,
            ErasedataManifestCodec::isValidDownloadName('..'),
            'dot-dot is not a valid download name',
        );
        $encoded = ErasedataManifestCodec::encode(self::HASH, [
            'base' => '/downloads/nested/name',
            'multi' => '1',
            'name' => 'nested/name',
            'files' => ['/downloads/nested/name/a.bin'],
        ], 1);
        $this->assertTrue(is_string($encoded), 'manifest with invalid name still encodes without the name field');
        $decoded = ErasedataManifestCodec::decodeBytes($encoded, self::HASH);
        $this->assertTrue(
            is_array($decoded) && $decoded['name'] === null && $decoded['keep_base'] === true,
            'an invalid download name is omitted and keeps the base directory',
        );
        $single = ErasedataManifestCodec::encode(self::HASH, [
            'base' => '/downloads/one.bin',
            'multi' => '0',
            'files' => ['/downloads/one.bin'],
        ], 1);
        $crafted = json_decode($single, true);
        $crafted['name'] = base64_encode('one.bin');
        $this->assertSame(
            false,
            ErasedataManifestCodec::decodeBytes(json_encode($crafted, JSON_UNESCAPED_SLASHES) . "\n", self::HASH),
            'a single-file V2 manifest carrying a name field is rejected',
        );
    }

    public function testInterruptedForcedRemovalOfUnnamedManifestCompletesInsteadOfStalling()
    {
        $dir = $this->area();
        $own = $this->download($dir, 'PreUpgrade', ['a.bin'], true);
        $extra = $this->file($own['base'] . '/extra.nfo', 'inside own dir');
        $this->queueUnnamed($own, 2);

        $item = $this->listPath . '/' . self::HASH . '.list';
        $parent = dirname($own['base']);
        $parentStat = stat($parent);
        $targetStat = lstat($own['base']);
        $intent = [
            'version' => 2,
            'manifest' => hash_file('sha256', $item),
            'logical' => $own['base'],
            'parent' => realpath($parent),
            'parentDev' => (string) $parentStat['dev'],
            'parentIno' => (string) $parentStat['ino'],
            'targetDev' => (string) $targetStat['dev'],
            'targetIno' => (string) $targetStat['ino'],
            'phase' => 'prepared',
            'reservation' => null,
        ];
        $intentPath = $this->listPath . '/.erasedata-rmdir-intent-' . hash('sha256', $item);
        file_put_contents($intentPath, json_encode($intent, JSON_UNESCAPED_SLASHES) . "\n");

        $this->collect(true);
        $this->assertGone($own);
        $this->assertTrue(!file_exists($extra), 'interrupted forced removal finishes deleting the whole directory');
        $this->assertTrue(!is_dir($own['base']), 'the directory committed before upgrade is removed');
        $this->assertTrue(!file_exists($item), 'the manifest is consumed instead of stalling on directory-intent-unresolved');
        $this->assertTrue(!file_exists($intentPath), 'the directory intent sidecar is cleaned up');
        $this->assertTrue(
            strpos($this->logged(), 'shared-base-path') === false
                && strpos($this->logged(), 'directory-intent-unresolved') === false,
            'no shared-base fallback or intent stall is logged: ' . $this->logged(),
        );
    }

    // -- helpers ------------------------------------------------------------

    private function area()
    {
        return $this->tree . '/data/' . (++$this->areas);
    }

    private function download($dir, $name, $files, $addName, $multi = true)
    {
        $root = $addName ? $dir . '/' . $name : $dir;
        $paths = [];
        foreach ($files as $path) {
            $paths[] = $this->file($root . '/' . $path);
        }
        return [
            'base' => $multi ? $root : $root . '/' . $files[0],
            'directory' => $root,
            'multi' => $multi ? 1 : 0,
            'name' => $name,
            'files' => $files,
            'paths' => $paths,
        ];
    }

    private function bystanders($dir)
    {
        return [
            $this->file($dir . '/other.mkv', 'another download'),
            $this->file($dir . '/OtherPack/x.bin', 'another download'),
            $this->file($dir . '/.hidden', 'the owner\'s'),
        ];
    }

    private function removeAndCollect($download, $mode, $force)
    {
        $this->reset();
        $frozenFiles = array_map(
            function ($rel) use ($download) {
                return $download['base'] === '' ? '' : $download['directory'] . '/' . $rel;
            },
            $download['files'],
        );
        rXMLRPCRequest::$responses = [
            'd.get_base_path' => [
                'ok' => true,
                'val' => array_merge([$download['base'], $download['multi'], $download['name']], $frozenFiles),
            ],
            'd.get_directory' => [
                'ok' => true,
                'val' => array_merge([$download['directory'], $download['multi'], $download['name']], $download['files']),
            ],
        ];
        $paths = erasedataCollectPaths(self::HASH);
        $this->assertTrue(is_array($paths), 'erasedataCollectPaths reads the download paths and name');
        $bytes = ErasedataManifestCodec::encode(self::HASH, $paths, $mode);
        $this->assertTrue(is_string($bytes), 'manifest encodes cleanly');
        file_put_contents($this->listPath . '/' . self::HASH . '.list', $bytes);
        $this->collect($force);
    }

    /** A manifest as the writer before this change recorded it (without name). */
    private function queueUnnamed($download, $mode)
    {
        $this->reset();
        $bytes = ErasedataManifestCodec::encode(self::HASH, [
            'base' => $download['base'],
            'multi' => $download['multi'] ? '1' : '0',
            'files' => $download['paths'],
        ], $mode);
        $this->assertTrue(is_string($bytes), 'unnamed manifest encodes cleanly');
        file_put_contents($this->listPath . '/' . self::HASH . '.list', $bytes);
    }

    private function collect($force)
    {
        rXMLRPCRequest::$responses = [
            'd.multicall2' => ['ok' => true, 'val' => []],
        ];
        $collector = new ErasedataCollector(
            new ErasedataCollectorFixture([]),
            function ($hash) {
                return ERASEDATA_TORRENT_ABSENT;
            },
            function ($hash, $physicalOnly = false) {
                return false;
            },
            function ($line) {},
            $force,
        );
        $collector->run($this->listPath);
    }

    private function assertGone($download)
    {
        foreach ($download['paths'] as $path) {
            clearstatcache(true, $path);
            $this->assertTrue(!file_exists($path), 'a file of the download is deleted: ' . $path);
        }
    }

    private function assertKept($paths)
    {
        foreach ($paths as $path) {
            clearstatcache(true, $path);
            $this->assertTrue(is_file($path), 'a file of something else is kept: ' . $path);
        }
    }

    private function reset()
    {
        foreach (glob($this->listPath . '/*') as $f) {
            @unlink($f);
        }
        FileUtil::$log = [];
        rXMLRPCRequest::$responses = [];
    }

    private function file($path, $content = 'x')
    {
        @mkdir(dirname($path), 0700, true);
        file_put_contents($path, $content);
        return $path;
    }

    private function logged()
    {
        return implode("\n", FileUtil::$log);
    }

    private function wipe()
    {
        if (!is_dir($this->tree)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tree, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->tree);
    }
}
