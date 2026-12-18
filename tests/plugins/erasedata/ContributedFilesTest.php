<?php

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/../../php/GlobalSettingsFixture.php');
require_once(__DIR__ . '/../../php/PluginEntryDriver.php');

// Like php/settings.php, pass the parameter array by value. The caller must
// pass its files element by reference to receive what the hook appends.
class rTorrentSettings
{
    public $hooks = [];

    public static function get()
    {
        static $settings;
        return $settings ?? ($settings = new self());
    }

    public function pushEventWithSource($event, $parameters, &$plugin)
    {
        if (isset($this->hooks[$event])) {
            ($this->hooks[$event])($event, $parameters, $plugin);
        }
    }

    public static function getAlignedStart()
    {
        return 1;
    }
}

require_once(__DIR__ . '/CollectorFixture.php');
require_once(__DIR__ . '/../../../plugins/erasedata/removewithdata.php');
require_once(__DIR__ . '/../../../plugins/erasedata/collector.php');

/** EraseDataFiles through admission, the durable manifest and the collector. */
class ContributedFilesTest extends TestCase
{
    private const HASH = '0123456789ABCDEF0123456789ABCDEF01234567';

    private $tree;
    private $queue;
    private $base;
    private $own;
    private $events;
    private $extra;

    public function setUp()
    {
        $this->tree = sys_get_temp_dir() . '/rutorrent-contributed-' . bin2hex(random_bytes(6));
        $this->queue = $this->tree . '/settings/erasedata';
        mkdir($this->queue, 0700, true);
        $this->base = $this->tree . '/data/Pack';
        $this->own = $this->file($this->base . '/pack.rar');
        FileUtil::$settingsPath = dirname($this->queue);
        FileUtil::$log = $this->events = $this->extra = [];
        rTorrentSettings::get()->hooks = ['EraseDataFiles' => function ($event, $parameters) {
            $this->events[] = [$event, $parameters];
            foreach ($this->extra as $path) {
                $parameters['files'][] = $path;
            }
        }];
        rXMLRPCRequest::$erased = rXMLRPCRequest::$requested = [];
        rXMLRPCRequest::$responses = [
            'system.client_version' => ['ok' => true, 'val' => ['0.16.29']],
            'd.get_base_path' => ['ok' => true, 'val' => [$this->base, 1, 'Pack', $this->own]],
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
        rTorrentSettings::get()->hooks = [];
        rXMLRPCRequest::$responses = [];
        PluginEntryDriver::removeTree($this->tree);
    }

    public function testAContributedFileIsDeletedWithTheDownload()
    {
        $made = $this->file($this->base . '/extracted/movie.mkv');
        $this->extra = [$this->own, $made, $made];
        $filesystem = new class ([]) extends ErasedataCollectorFixture {
            public $parents = [];

            public function probeRenameParent($directory)
            {
                $this->parents[] = $directory;
                return parent::probeRenameParent($directory);
            }
        };
        $manifest = $this->admit($filesystem);
        $this->assertTrue(in_array(dirname($made), $filesystem->parents, true), 'preflight includes the plugin file');
        $this->assertSame([$this->own, $made], $manifest['files'] ?? null, 'the exact list includes each file once');
        $this->assertTrue(is_file($made), 'only the collector consumes the file');
        $this->collect();
        $this->assertTrue(!is_file($this->own), 'the download file is deleted');
        $this->assertTrue(!is_file($made), 'the plugin file is deleted');
        $this->assertTrue(!is_dir(dirname($made)), 'the empty plugin directory is removed');
        $this->assertTrue(!is_dir($this->base), 'the empty download directory is removed');
    }

    public function testThePluginIsToldWhichDownload()
    {
        $alias = $this->tree . '/link';
        symlink(dirname($this->base), $alias);
        $listed = $alias . '/Pack';
        $made = $this->file($listed . '/inside');
        rXMLRPCRequest::$responses['d.get_base_path']['val'] = [$listed . '/', 1, 'Pack', $listed . '/pack.rar'];
        $this->extra = [$made];
        $this->admit();
        $this->assertSame([['EraseDataFiles', [
            'hash' => self::HASH, 'base' => $listed, 'real_base' => realpath($this->base),
            'name' => 'Pack', 'files' => [$made],
        ]]], $this->events, 'one event names the hash, listed and physical base, and the download');
        $this->collect();
        $this->assertTrue(!is_file($made), 'a link above the base is allowed');
    }

    public function testAContributedFileOutsideTheDownloadIsNotDeleted()
    {
        $victim = $this->file($this->tree . '/data/keep.txt');
        $sibling = $this->file($this->base . 'age/keep.txt');
        $made = $this->file($this->base . '/inside');
        $this->extra = [$victim, $sibling, $this->base . '/../keep.txt', 'relative', null,
            [$made], $made . "\0", $this->base . '//inside', $made];
        $this->admit();
        $this->collect();
        $this->assertTrue(is_file($victim) && is_file($sibling), 'outside and prefix sibling files survive');
        $this->assertTrue(!is_file($this->own) && !is_file($made), 'bad contributions do not stop the rest');
        $this->assertRefused(8);
    }

    public function testAContributedFileThroughASymlinkIsNotDeleted()
    {
        $victim = $this->file($this->tree . '/elsewhere/keep.txt');
        symlink(dirname($victim), $this->base . '/out');
        symlink($victim, $this->base . '/link');
        $this->extra = [$this->base . '/out/keep.txt', $this->base . '/link'];
        $this->admit();
        $this->collect();
        $this->assertTrue(is_file($victim) && is_link($this->base . '/link'), 'target and link survive');
        $this->assertTrue(!is_file($this->own), 'the download file is deleted');
        $this->assertRefused(2);
    }

    public function testADirectoryTheDownloadWasAddedToIsNotAskedAbout()
    {
        rXMLRPCRequest::$responses['d.get_base_path']['val'][2] = 'Different';
        $this->extra = [$this->file($this->base . '/other')];
        $this->admit();
        $this->collect();
        $this->assertTrue(is_file($this->extra[0]), 'files beside the download stay');
        $this->assertSame([], $this->events, 'no event about a shared base');
        $this->assertSame([], FileUtil::$log, 'a shared base is not a lookup failure');
    }

    public function testASingleFileDownloadIsNotAskedAbout()
    {
        rXMLRPCRequest::$responses['d.get_base_path']['val'] = [$this->own, 0, 'pack.rar', $this->own];
        $this->extra = [$this->file($this->base . '/other')];
        $this->admit();
        $this->collect();
        $this->assertTrue(!is_file($this->own) && is_file($this->extra[0]), 'only the single file is deleted');
        $this->assertSame([], $this->events, 'no event about a single file');
        $this->assertSame([], FileUtil::$log, 'a single file is not a lookup failure');
    }

    public function testAWritableParentAndAWritableFileAreRefusedOutsideATrustedTop()
    {
        $settings = new GlobalSettingsFixture(['topDirectory']);
        try {
            $GLOBALS['topDirectory'] = '/';
            $inside = $this->file($this->base . '/open/plugin');
            $writable = $this->file($this->base . '/writable');
            chmod(dirname($inside), 0777);
            chmod($writable, 0666);
            $this->extra = [$inside, $writable];
            $this->admit();
            $this->collect();
            $this->assertTrue(!is_file($this->own), 'the download file is deleted');
            $this->assertTrue(is_file($inside), 'a writable parent prevents admission');
            $this->assertTrue(is_file($writable), 'a writable file in a trusted parent is also refused');
            $this->assertRefused(2);
        } finally {
            $settings->restore();
        }
    }

    public function testTheBaseItselfIsNotAContribution()
    {
        $other = $this->file($this->base . '/sub/notes');
        $this->extra = [$this->base, $this->base . '/', dirname($other)];
        $this->admit();
        $this->collect();
        $this->assertTrue(is_file($other) && !is_file($this->own), 'a directory never enters the file list');
        $this->assertRefused(3);
    }

    public function testARegularFileCannotBeTheDownloadDirectory()
    {
        $file = $this->file($this->tree . '/Pack');
        rXMLRPCRequest::$responses['d.get_base_path']['val'] = [$file, 1, 'Pack', $file . '/pack.rar'];
        $this->admit();
        $this->assertSame([], $this->events, 'no event about a regular file naming the base');
    }

    public function testTheBaseCannotItselfBeASymlink()
    {
        $alias = $this->tree . '/Pack';
        symlink($this->base, $alias);
        rXMLRPCRequest::$responses['d.get_base_path']['val'] = [$alias, 1, 'Pack', $alias . '/pack.rar'];
        $this->admit();
        $this->assertSame([], $this->events, 'no event about a symlink naming the base');
    }

    public function testNoListenerAddsNoPathRead()
    {
        rTorrentSettings::get()->hooks = [];
        $this->admit();
        $this->assertSame(
            2,
            count(array_keys(rXMLRPCRequest::$requested, 'd.get_base_path', true)),
            'only the original preflight and staging path requests',
        );
    }

    public function testNoEventWithoutAnInitialNativeOwner()
    {
        $this->loseFirstIncarnation();
        $this->admit();
        $this->assertSame([], $this->events, 'no event while the incarnation is unknown');
        $this->assertSkipped('contribution-incarnation-unknown');
    }

    public function testAnUnknownIncarnationNeedsNoWarningForASharedBase()
    {
        $this->loseFirstIncarnation();
        rXMLRPCRequest::$responses['d.get_base_path']['val'][2] = 'Different';
        $this->admit();
        $this->assertSame([], FileUtil::$log, 'a shared base needs no native owner for plugin files');
    }

    public function testAnUnavailableFirstPathListIsReportedEvenWhenAdmissionRecovers()
    {
        $paths = rXMLRPCRequest::$responses['d.get_base_path'];
        rXMLRPCRequest::$responses['d.get_base_path'] = ['ok' => false, 'callback' => function () use ($paths) {
            rXMLRPCRequest::$responses['d.get_base_path'] = $paths;
        }];
        $this->admit();
        $this->collect();
        $this->assertSame([], $this->events, 'no event without the first path list');
        $this->assertSkipped('contribution-directory-unresolved');
    }

    public function testNoEventAboutAnUnresolvedDirectory()
    {
        $this->assertUnstableDirectorySkipped(null);
    }

    public function testNoEventWhenTheEntryChangesDuringResolution()
    {
        $this->assertUnstableDirectorySkipped('lstat');
    }

    public function testNoEventWhenTheTargetChangesDuringResolution()
    {
        $this->assertUnstableDirectorySkipped('stat');
    }

    public function testAMalformedAnswerIsReported()
    {
        rTorrentSettings::get()->hooks['EraseDataFiles'] = function ($event, $parameters) {
            $parameters['files'] = 'bad';
        };
        $manifest = $this->admit();
        $this->assertSame([$this->own], $manifest['files'], 'a malformed answer cannot widen the list');
        $this->assertSkipped('contribution-invalid-response');
    }

    public function testAThrowingHandlerCannotAuthorizeAPartialAnswer()
    {
        $extra = $this->file($this->base . '/partial');
        // Exercise the production dispatcher with a failure between subscribers.
        $dispatcher = $this->file($this->tree . '/php/settings.php');
        file_put_contents($dispatcher, '<?php return new class { public $hooks = []; public '
            . loadFunctionDefinition(__DIR__ . '/../../../php/settings.php', 'pushEventWithSource') . ' };');
        $settings = require $dispatcher;
        rTorrentSettings::get()->hooks['EraseDataFiles'] = [$settings, 'pushEventWithSource'];
        foreach (['early', 'broken-plugin', 'late'] as $name) {
            $settings->hooks['EraseDataFiles'][] = ['name' => $name];
            mkdir($this->tree . '/plugins/' . $name, 0700, true);
        }
        file_put_contents($this->tree . '/plugins/late/hooks.php', '<?php throw new LogicException("late");');
        file_put_contents($this->tree . '/plugins/early/hooks.php', <<<'PHP'
<?php
class earlyHooks {
    public static function OnEraseDataFiles($parameters) {
        $parameters['files'][] = $parameters['base'] . '/partial';
    }
}
PHP);
        file_put_contents($this->tree . '/plugins/broken-plugin/hooks.php', <<<'PHP'
<?php
class broken_pluginHooks {
    public static function OnEraseDataFiles($parameters) {
        if ($parameters['files']) {
            throw new RuntimeException('secret');
        }
    }
}
PHP);
        $this->admit();
        $this->collect();
        $this->assertTrue(is_file($extra) && !is_file($this->own), 'no partial plugin answer is applied');
        $this->assertSkipped('contribution-hook-failed plugin=broken-plugin exception=RuntimeException');
    }

    public function testHookDiagnosticsExcludePathsAndRawErrors()
    {
        rTorrentSettings::get()->hooks['EraseDataFiles'] = function ($event, $parameters, &$plugin) {
            $plugin = "broken\n/private";
            throw new class ('secret') extends RuntimeException {};
        };
        $this->admit();
        $this->assertSame(1, count(FileUtil::$log), 'one failure for the anonymous exception');
        $this->assertTrue(
            preg_match('/ reason=contribution-hook-failed plugin=unknown exception=\w+@anonymous$/D', FileUtil::$log[0] ?? '') === 1,
            'no untrusted name, source path or error text reaches the log',
        );
    }

    public function testHookDiagnosticsBoundLongNames()
    {
        $name = str_repeat('E', 256);
        file_put_contents($this->tree . '/error.php', '<?php class ' . $name . ' extends Exception {}');
        require $this->tree . '/error.php';
        rTorrentSettings::get()->hooks['EraseDataFiles'] = function ($event, $parameters, &$plugin) use ($name) {
            $plugin = $name;
            throw new $name('secret');
        };
        $this->admit();
        $this->assertSkipped('contribution-hook-failed plugin=unknown exception=' . str_repeat('E', 255));
    }

    public function testTheDirectoryMustStillMatchAtStaging()
    {
        rTorrentSettings::get()->hooks['EraseDataFiles'] = function ($event, $parameters) {
            $parameters['files'][] = $this->file($this->base . '/plugin');
            rename($this->base, $this->base . '-old');
            $this->file($this->own);
            $this->file($this->base . '/plugin');
        };
        $manifest = $this->admit();
        $this->assertSame([$this->own], $manifest['files'], 'a replacement directory inherits no contribution');
        $this->assertSkipped('contribution-owner-changed');
    }

    public function testAChangedNativeIncarnationDropsContributions()
    {
        $this->native();
        rTorrentSettings::get()->hooks['EraseDataFiles'] = function ($event, $parameters) {
            $parameters['files'][] = $this->file($this->base . '/plugin');
            rXMLRPCRequest::$responses['d.incarnation']['val'] = [str_repeat('b', 32)];
        };
        $manifest = $this->admit();
        $this->assertSame([$this->own], $manifest['files'], 'only the new incarnation supplies its paths');
        $this->assertSkipped('contribution-owner-changed');
    }

    public function testNativeDigestBindsTheContributionAndLoadedOwnersKeepIt()
    {
        $this->native();
        $made = $this->file($this->base . '/movie.mkv');
        $this->extra = [$made];
        $manifest = $this->admit();
        $this->assertSame(4, $manifest['version'], 'native admission binds a V4 manifest');
        $this->assertSame([$this->own, $made], $manifest['files'], 'the digest covers the contributed path');
        $late = $this->file($this->base . '/late');
        $this->extra = [$late];
        rXMLRPCRequest::$responses['d.multicall'] = ['fleet' => [str_repeat('C', 40) => [
            'directory' => $this->base, 'files' => ['movie.mkv' => filesize($made)],
        ]]];
        $terminal = $this->collector()->runNative($this->queue, self::HASH, $manifest['native_intent']);
        $this->assertTrue(is_array($terminal), 'the matching native intent completes');
        $this->assertTrue(!is_file($this->own) && is_file($made) && is_file($late), 'the claim and late file survive');
        $this->assertSame(1, count($this->events), 'collection cannot widen the bound intent');
        $this->assertTrue(
            strpos(implode("\n", FileUtil::$log), 'reason=shared-with-loaded-torrent') !== false,
            'the other loaded download is the reason for keeping the file',
        );
    }

    public function testLegacyKeepsAReplacedContribution()
    {
        $this->assertReplacementKept(false, 'file');
    }

    public function testNativeKeepsAReplacedContribution()
    {
        $this->assertReplacementKept(true, 'file');
    }

    public function testLegacyKeepsAReplacedDirectory()
    {
        $this->assertReplacementKept(false, 'base');
    }

    public function testNativeKeepsAReplacedDirectory()
    {
        $this->assertReplacementKept(true, 'base');
    }

    public function testLegacyKeepsAnAliasedBase()
    {
        $this->assertReplacementKept(false, 'alias');
    }

    public function testNativeKeepsAnAliasedBase()
    {
        $this->assertReplacementKept(true, 'alias');
    }

    public function testMovingTheSameFileIntoANewParentDoesNotAuthorizeIt()
    {
        $this->assertReplacementKept(false, 'parent');
    }

    public function testAnEmptyReplacementDirectoryIsNotCleanedUp()
    {
        $this->assertReplacementKept(false, 'empty');
    }

    public function testARewrittenContributionIsKept()
    {
        $this->assertReplacementKept(false, 'contents');
    }

    public function testASymlinkReplacingTheFileIsKept()
    {
        $this->assertReplacementKept(false, 'link');
    }

    public function testADeferredRemovalRechecksTheContribution()
    {
        $this->assertReplacementKept(false, 'deferred');
    }

    public function testTheWholeDirectoryPolicyDoesNotExpandTheFileList()
    {
        $this->extra = [$this->file($this->base . '/plugin')];
        $manifest = $this->admit(null, 2);
        $this->assertSame([$this->own], $manifest['files'], 'force 2 uses the original paths');
        $this->assertSame([], $this->events, 'force 2 needs no plugin paths');
        $this->assertSame([], FileUtil::$log, 'admission does not decide the force policy');
        $this->collect();
        $this->assertTrue(!is_file($this->own) && is_file($this->extra[0]), 'the fallback deletes only the listed file');
        $this->assertForceFallback();
    }

    public function testEnabledForceRemovalDoesNotReportAFallback()
    {
        $this->extra = [$this->file($this->base . '/plugin')];
        $this->admit(null, 2);
        $this->collector(null, true)->run($this->queue);
        $this->assertTrue(!is_dir($this->base), 'enabled force removal deletes the whole directory');
        $this->assertSame([], FileUtil::$log, 'no fallback when the whole directory is deleted');
    }

    public function testDisabledForceIsReportedWithoutListeners()
    {
        rTorrentSettings::get()->hooks = [];
        $this->admit(null, 2);
        $this->collect();
        $this->assertForceFallback();
    }

    public function testForceFallbackStillReportsAfterTheListenerIsRemoved()
    {
        $this->extra = [$this->file($this->base . '/plugin')];
        $this->admit(null, 2);
        rTorrentSettings::get()->hooks = [];
        $this->collect();
        $this->collector()->run($this->queue);
        $this->assertTrue(!is_file($this->own) && is_file($this->extra[0]), 'the unlisted file survives both passes');
        $this->assertForceFallback();
    }

    public function testNativeForceFallbackDoesNotAskANewListener()
    {
        $this->native();
        $listeners = rTorrentSettings::get()->hooks;
        rTorrentSettings::get()->hooks = [];
        $manifest = $this->admit(null, 2);
        rTorrentSettings::get()->hooks = $listeners;
        $terminal = $this->collector()->runNative($this->queue, self::HASH, $manifest['native_intent']);
        $this->assertTrue(is_array($terminal) && !is_file($this->own), 'the native fallback completes');
        $this->assertForceFallback();
    }

    public function testDisabledForceOnASingleFileDoesNotReportAFallback()
    {
        rXMLRPCRequest::$responses['d.get_base_path']['val'] = [$this->own, 0, 'pack.rar', $this->own];
        $this->admit(null, 2);
        $this->collect();
        $this->assertSame([], FileUtil::$log, 'single files have no directory policy to narrow');
    }

    public function testDisabledForceOnASharedBaseDoesNotReportAFallback()
    {
        rXMLRPCRequest::$responses['d.get_base_path']['val'][2] = 'Different';
        $this->admit(null, 2);
        $this->collect();
        $this->assertSame([], FileUtil::$log, 'the base is not a directory of its own');
    }

    public function testForceFallbackWaitsForRemovalOfTheList()
    {
        $this->assertRetriedFallback(false);
    }

    public function testNativeForceFallbackWaitsForTheTerminalRename()
    {
        $this->assertRetriedFallback(true);
    }

    public function testNativeForceFallbackSurvivesAnUnconfirmedTerminalRename()
    {
        $this->native();
        $manifest = $this->admit(null, 2);
        $filesystem = new class ([]) extends ErasedataCollectorFixture {
            public function renamedEntryIdentity($path)
            {
                return substr($path, -15) === '.list.completed' ? false : parent::renamedEntryIdentity($path);
            }
        };
        $intent = $manifest['native_intent'];
        $this->assertSame(false, $this->collector($filesystem)->runNative($this->queue, self::HASH, $intent), 'verification failed');
        $this->assertTrue(is_array($this->collector()->runNative($this->queue, self::HASH, $intent)), 'terminal recovery succeeds');
        $this->assertSame(1, substr_count(implode("\n", FileUtil::$log), 'reason=contribution-force-disabled'), 'one fallback');
    }

    public function testAnUnfinishedContributionDirectoryStillOwnsItsJournalRecord()
    {
        $this->assertDirectoryResumes(false, 'extra');
    }

    public function testAnUnfinishedBaseDirectoryStillOwnsItsJournalRecord()
    {
        $this->assertDirectoryResumes(false, 'Pack');
    }

    public function testNativeCompletionWaitsForTheContributionDirectory()
    {
        $this->assertDirectoryResumes(true, 'extra');
    }

    public function testNativeCompletionWaitsForTheBaseDirectory()
    {
        $this->assertDirectoryResumes(true, 'Pack');
    }

    public function testAnInterruptedContributionCaptureCanResume()
    {
        $this->assertCaptureResumes('scan');
    }

    public function testAnUnresolvedBaseEntryRetainsAnInterruptedCapture()
    {
        $this->assertCaptureResumes('base');
    }

    public function testAnUnresolvedBaseTargetRetainsAnInterruptedCapture()
    {
        $this->assertCaptureResumes('target');
    }

    public function testAnUnresolvedParentRetainsAnInterruptedCapture()
    {
        $this->assertCaptureResumes('parent');
    }

    public function testBindingsRoundTripWithinBothLimitsAndTheNativeDigest()
    {
        $this->native();
        $this->extra = [$this->file($this->base . '/plugin'), $this->file($this->base . '/other')];
        $manifest = $this->admit();
        $bytes = ErasedataManifestCodec::encode(self::HASH, $manifest, 1);
        $this->assertSame($manifest['native_intent']['digest'], hash('sha256', $bytes), 'the intent binds all metadata');
        $this->assertSame($bytes, ErasedataManifestCodec::encode(
            self::HASH,
            $manifest,
            1,
            ['max_manifest_bytes' => strlen($bytes), 'max_files' => 3],
        ), 'the exact limits fit');
        $this->assertSame(false, ErasedataManifestCodec::encode(
            self::HASH,
            $manifest,
            1,
            ['max_manifest_bytes' => strlen($bytes) - 1],
        ), 'one byte less refuses');
        $this->assertSame(false, ErasedataManifestCodec::encode(
            self::HASH,
            $manifest,
            1,
            ['max_files' => 2],
        ), 'contributions count toward the file limit');
        $wire = json_decode($bytes, true);
        $this->assertSame([1, 2], array_keys($wire['contributions'] ?? []), 'only the new files have bindings');
        $bound = json_decode(ErasedataManifestCodec::encodeBound(self::HASH, $manifest, 1, $manifest['native_intent']), true);
        unset($bound['contributions']);
        $this->assertSame(
            false,
            ErasedataManifestCodec::decodeBytes(json_encode($bound), self::HASH),
            'the native digest rejects a stripped binding',
        );
        $first = $wire['contributions'][1];
        $second = $wire['contributions'][2];
        $this->assertSame(
            false,
            ErasedataManifestCodec::decodeBytes(str_replace('"contributions":', '"contributions":{},"contributions":', $bytes), self::HASH),
            'duplicate binding keys are rejected',
        );
        $this->assertSame(
            false,
            ErasedataManifestCodec::decodeBytes(json_encode(['name' => base64_encode('Shared')] + $wire), self::HASH),
            'a shared directory cannot claim plugin files',
        );
        $bad = $wire;
        $bad['files'][2] = $bad['base'];
        $this->assertSame(false, ErasedataManifestCodec::decodeBytes(json_encode($bad), self::HASH), 'a binding must be below the base');
        $reordered = $manifest;
        $reordered['files'] = array_reverse($manifest['files'], true);
        $this->assertSame(false, ErasedataManifestCodec::encode(self::HASH, $reordered, 1), 'bindings need positional file indices');
        foreach ([null, 'invalid', [], [2 => 'bad'], [0 => $first], [1 => $first], [$first, $first, $second],
            [2 => ['extra' => $first['file']] + $second], [2 => ['parent' => 1] + $second],
            [2 => array_reverse($second, true)], [2 => array_replace($second, ['file' => 'x'])],
            [2 => array_replace($second, ['file' => str_repeat('Z', 64)])]] as $invalid) {
            $bad = ['contributions' => $invalid] + $wire;
            $this->assertSame(
                false,
                ErasedataManifestCodec::decodeBytes(json_encode($bad), self::HASH),
                'malformed and displaced bindings are rejected',
            );
        }
        $this->assertSame(
            false,
            ErasedataManifestCodec::encode(self::HASH, $manifest, 2),
            'a binding cannot become a whole directory request',
        );
    }

    private function loseFirstIncarnation()
    {
        $this->native();
        rXMLRPCRequest::$responses['d.incarnation'] = ['ok' => false];
        rXMLRPCRequest::$responses['d.get_base_path']['callback'] = function () {
            rXMLRPCRequest::$responses['d.incarnation'] = ['ok' => true, 'val' => [str_repeat('b', 32)]];
        };
    }

    private function assertCaptureResumes($failure)
    {
        $made = $this->file($this->base . '/extra/plugin');
        $this->extra = [$made];
        $this->admit();
        $filesystem = new class ([]) extends ErasedataCollectorFixture {
            public function unlink($path)
            {
                if (basename($path) === 'entry' && erasedataCapturedEntryName(dirname($path)) === 'plugin') {
                    return false;
                }
                return parent::unlink($path);
            }
        };
        $this->collector($filesystem)->run($this->queue);
        $this->assertTrue(is_link($made) && is_file($made), 'the interrupted capture retains its bridge');
        $unreadable = new class ([]) extends ErasedataCollectorFixture {
            public $failure;
            public $failed = false;

            // Admission, queue discovery and the retry all inspect these paths.
            // Fail only the lookup used to verify the saved binding.
            public function entryIdentity($path)
            {
                $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? '';
                if (!$this->failed && (($this->failure === 'base' && $caller === 'erasedataContributionDirectory')
                    || ($this->failure === 'parent' && $caller === 'erasedataContributionParent'))) {
                    $this->failed = true;
                    return false;
                }
                return parent::entryIdentity($path);
            }

            public function pathIdentity($path)
            {
                if (!$this->failed && $this->failure === 'target'
                    && (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? '') === 'erasedataContributionDirectory') {
                    $this->failed = true;
                    return false;
                }
                return parent::pathIdentity($path);
            }

            public function scanDirectory($path)
            {
                if (!$this->failed && $this->failure === 'scan' && is_link($path . '/plugin')
                    && in_array('deleteBoundFile', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 5), 'function'), true)) {
                    $this->failed = true;
                    return false;
                }
                return parent::scanDirectory($path);
            }
        };
        $unreadable->failure = $failure;
        $this->collector($unreadable)->run($this->queue);
        $this->assertTrue($unreadable->failed, 'the private entry could not be inspected on the first retry');
        $this->assertSame(
            1,
            count(erasedataDirectoryMatches($this->queue, self::HASH . '.', '.list')),
            'an unresolved capture stays queued after a failed ' . $failure . ' lookup',
        );
        $this->collect();
        $this->assertTrue(!is_link($made) && !is_dir($this->base), 'retry consumes the original capture');
    }

    private function assertDirectoryResumes($native, $name)
    {
        if ($native) {
            $this->native();
        }
        $parent = $name === 'extra' ? $this->base : dirname($this->base);
        $this->extra = [$this->file($parent . '/' . $name . '/plugin')];
        $manifest = $this->admit();
        $filesystem = new class ([]) extends ErasedataCollectorFixture {
            public function removeDirectory($path)
            {
                return basename($path) !== 'directory' && parent::removeDirectory($path);
            }

            public function makeSymlink($target, $path)
            {
                return !in_array(basename($path), ['extra', 'Pack'], true) && parent::makeSymlink($target, $path);
            }
        };
        if ($native) {
            $this->collector($filesystem)->runNative($this->queue, self::HASH, $manifest['native_intent']);
        } else {
            $this->collector($filesystem)->run($this->queue);
        }
        $intent = $this->queue . '/.erasedata-rmdir-intent-*';
        $captured = $parent . '/.erasedata-rmdir-*/directory';
        $this->assertSame(1, count(glob($intent)), 'the failed removal retains its directory intent');
        if (!glob($intent)) {
            return;
        }
        $this->assertSame(1, count(glob($captured)), 'the empty directory is still held privately');
        if (!$native && $name === 'extra') {
            $record = glob($intent)[0];
            $original = file_get_contents($record);
            file_put_contents($record, '{}');
            $this->collector()->run($this->queue);
            $this->assertSame(
                1,
                count(erasedataDirectoryMatches($this->queue, self::HASH . '.', '.list')),
                'an unreadable directory intent prevents completion',
            );
            file_put_contents($record, $original);
        }
        if ($native) {
            $result = $this->collector()->runNative($this->queue, self::HASH, $manifest['native_intent']);
            $this->assertTrue(is_array($result), 'the native retry reaches completion');
        } else {
            $this->collect();
        }
        $this->assertSame([], glob($intent), 'the retry resolves the intent before consuming the list');
        $this->assertSame([], glob($captured), 'the retry completes the original directory capture');
        $this->assertTrue(!is_dir($this->base), 'the retry finishes cleaning the empty download directory');
        $this->assertTrue(
            strpos(implode("\n", FileUtil::$log), 'reason=contribution-identity-changed') === false,
            'an interrupted directory removal is not a replacement',
        );
    }

    private function assertReplacementKept($native, $change)
    {
        if ($native) {
            $this->native();
        }
        $made = $this->file($this->base . '/extra/plugin');
        $this->extra = [$made];
        $manifest = $this->admit();
        $this->assertSame([$this->own, $made], $manifest['files'], 'the extra file was admitted');
        if ($change === 'deferred') {
            rXMLRPCRequest::$responses['d.multicall'] = ['ok' => false];
            $this->collector()->run($this->queue);
            $this->assertTrue(
                is_file($made) && count(erasedataDirectoryMatches($this->queue, self::HASH . '.', '.list')) === 1,
                'an unreadable owner list defers collection',
            );
            unset(rXMLRPCRequest::$responses['d.multicall']);
        }
        if ($change === 'file' || $change === 'deferred') {
            rename($this->file($this->tree . '/replacement'), $made);
        } elseif ($change === 'link') {
            unlink($made);
            symlink($this->file($this->tree . '/other'), $made);
        } elseif ($change === 'contents') {
            file_put_contents($made, 'rewritten');
        } elseif ($change === 'parent' || $change === 'empty') {
            rename(dirname($made), $this->tree . '/renamed');
            mkdir(dirname($made), 0700);
            if ($change === 'parent') {
                link($this->tree . '/renamed/plugin', $made);
            }
        } else {
            rename($this->base, $this->tree . '/renamed');
            if ($change === 'alias') {
                mkdir($this->tree . '/other', 0700);
                symlink($this->tree . '/other', $this->base);
            }
            $this->file($made);
        }
        clearstatcache(true);
        $replacement = $change === 'empty' ? dirname($made) : $made;
        $identity = lstat($replacement);
        if ($native) {
            $terminal = $this->collector()->runNative($this->queue, self::HASH, $manifest['native_intent']);
            $this->assertTrue(is_array($terminal), 'native keep reaches a terminal result');
            $this->collector()->runNative($this->queue, self::HASH, $manifest['native_intent']);
        } else {
            $this->collect();
            $this->collector()->run($this->queue);
        }
        clearstatcache(true);
        $this->assertTrue(erasedataSameStatIdentity($identity, @lstat($replacement)), 'the replacement survives both passes');
        $this->assertTrue(
            strpos(implode("\n", FileUtil::$log), 'reason=contribution-identity-changed') !== false,
            'the changed contribution is reported',
        );
        $this->assertSame(1, count($this->events), 'collection never asks for a fresh contribution');
    }

    private function native()
    {
        rXMLRPCRequest::$responses['fixture.nativeCapability'] = 'available';
        rXMLRPCRequest::$responses['d.incarnation'] = ['ok' => true, 'val' => [str_repeat('a', 32)]];
        rXMLRPCRequest::$responses['system.erasedata.prepare'] = ['ok' => true, 'val' => ['prepared']];
        rXMLRPCRequest::$responses['system.erasedata.erase'] = ['ok' => true, 'val' => ['committed']];
    }

    private function admit($filesystem = null, $force = 1)
    {
        $result = erasedataRemovalAdmissionRun([
            'listPath' => $this->queue, 'user' => User::getUser(), 'filesystem' => $filesystem ?? new ErasedataCollectorFixture([]),
            'log' => ['FileUtil', 'toLog'], 'ackTimeout' => 0.3,
        ], [self::HASH], $force);
        $this->assertSame([self::HASH], $result['published'] ?? [], 'published one generation: ' . implode(' ', FileUtil::$log));
        $lists = erasedataDirectoryMatches($this->queue, self::HASH . '.', '.list');
        $this->assertSame(1, count($lists), 'exactly one list');
        $manifest = count($lists) === 1
            ? ErasedataManifestCodec::decodeBytes(file_get_contents($lists[0]), self::HASH) : false;
        $this->assertTrue(is_array($manifest), 'the manifest passes the codec and native digest check');
        return $manifest;
    }

    private function collector($filesystem = null, $forceEnabled = false)
    {
        return new ErasedataCollector($filesystem ?? new ErasedataCollectorFixture([]), function () {
            return ERASEDATA_TORRENT_ABSENT;
        }, 'erasedataCollectPaths', null, $forceEnabled);
    }

    private function collect()
    {
        $this->collector()->run($this->queue);
        $this->assertSame([], erasedataDirectoryMatches($this->queue, self::HASH . '.', '.list'), 'the list is consumed');
    }

    private function file($path)
    {
        @mkdir(dirname($path), 0700, true);
        file_put_contents($path, 'x');
        chmod($path, 0600);
        return $path;
    }

    private function assertRetriedFallback($native)
    {
        if ($native) {
            $this->native();
        }
        $manifest = $this->admit(null, 2);
        foreach ([true, true, false, false] as $fail) {
            $collector = $this->collector(new ErasedataCollectorFixture($fail ? [
                'unlinkCapturedEntry:*' => ['contains' => '.list', 'result' => false],
                'renameNoReplace:*' => ['contains' => '.list.completed', 'result' => false],
            ] : []));
            if ($native) {
                $collector->runNative($this->queue, self::HASH, $manifest['native_intent']);
            } else {
                $collector->run($this->queue);
            }
            $this->assertSame(
                $fail ? 1 : 0,
                count(erasedataDirectoryMatches($this->queue, self::HASH . '.', '.list')),
                'only an unfinished list is retried',
            );
            $this->assertSame(
                $fail ? 0 : 1,
                substr_count(implode("\n", FileUtil::$log), 'reason=contribution-force-disabled'),
                'the fallback is reported once when the list leaves the queue',
            );
        }
    }

    private function assertForceFallback()
    {
        $this->assertSame([], $this->events, 'the fallback never asks for new paths');
        $this->assertSame(
            ['erasedata: Delete Path of ' . self::HASH . ' used file-by-file removal reason=contribution-force-disabled'],
            FileUtil::$log,
            'the policy change is reported once regardless of listener registration',
        );
    }

    private function assertSkipped($reason)
    {
        $this->assertSame(
            ['erasedata: skipped plugin files for ' . self::HASH . ' reason=' . $reason],
            FileUtil::$log,
            'one classified reason for skipping plugin files',
        );
    }

    private function assertUnstableDirectorySkipped($changed)
    {
        $filesystem = new class ([]) extends ErasedataCollectorFixture {
            public $changed;

            public function pathIdentity($path)
            {
                if ($this->changed === null) {
                    return false;
                }
                $real = parent::pathIdentity($path);
                ++$real[$this->changed]['ino'];
                return $real;
            }
        };
        $filesystem->changed = $changed;
        $this->extra = [$this->file($this->base . '/plugin')];
        $this->admit($filesystem);
        $this->collect();
        $this->assertTrue(!is_file($this->own) && is_file($this->extra[0]), 'only the named download file is deleted');
        $this->assertSame([], $this->events, 'only a stable entry and target can identify the download directory');
        $this->assertSkipped('contribution-directory-unresolved');
    }

    private function assertRefused($count)
    {
        $this->assertSame(['erasedata: skipped ' . $count . ' plugin file(s) for ' . self::HASH
            . ' reason=invalid-contributed-file'], FileUtil::$log, 'one classified refusal without plugin paths');
    }
}
