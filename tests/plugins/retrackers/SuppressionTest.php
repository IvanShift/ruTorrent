<?php

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/../../php/PluginEntryDriver.php');
require_once(__DIR__ . '/../../php/PhpProcess.php');
require_once(__DIR__ . '/../../../php/rtorrent.php');
require_once(__DIR__ . '/../../../plugins/retrackers/retrackers.php');

class RetrackersSuppressionTest extends TestCase
{
    private const HASH = '0123456789012345678901234567890123456789';
    private const OTHER = 'ABCDEFABCDEFABCDEFABCDEFABCDEFABCDEFABCD';
    private const MANAGED = 'http://fixture.invalid/TEST.+managed';
    private const MANUAL = 'http://fixture.invalid/TEST.+manual';
    private const CONTROL = 'http://fixture.invalid/TESTXXcontrol';
    private const METHODS = ['system.listMethods', 'string.contains', 'string.contains_i', 'string.equals',
        'string.starts_with', 'string.substr'];
    // The marker of User::getUser() in this fixture, the empty user.
    private const MARKER = 'retrackers-suppressed-e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    private const SCHEMES = '"http://","https://","udp://"';
    private $base;
    private $daemon;

    public function setUp()
    {
        $this->base = sys_get_temp_dir() . '/rrs-' . bin2hex(random_bytes(5));
        mkdir($this->base . '/settings', 0700, true);
        $GLOBALS['profilePath'] = $this->base;
        $GLOBALS['log_file'] = $this->base . '/app.log';
        self::makeAccessible(new ReflectionProperty('FileUtil', 'profilePathInstance'))->setValue(null, null);
        $class = new ReflectionClass('rTorrentSettings');
        $settings = $class->newInstanceWithoutConstructor();
        $settings->iVersion = 0x101C;
        $settings->aliases = [];
        self::makeAccessible($class->getProperty('theSettings'))->setValue(null, $settings);
    }

    public function tearDown()
    {
        if ($this->daemon !== null) {
            $this->daemon->stop();
            $this->daemon = null;
        }
        PluginEntryDriver::removeTree($this->base);
    }

    public function testNewTrackerHookIsTheTextProvenOnTheDaemon()
    {
        // This text, with these patterns, was checked on rTorrent 0.16.29:
        // the '$' pattern matches literally, a disabled duplicate excludes
        // its URL, only enabled matching trackers are disabled and recorded.
        $match = self::matchText('"/t3/",(string.substr," $tag",1)');
        $enabled = 'and=$t.is_enabled=,' . self::q($match);
        $eligible = 'and=' . self::q($enabled) . ',' . self::q('not=(method.has_key,retrackers.suppression.exclusions,(t.url))');
        $clear = '(t.multicall,,' . self::q('branch=' . self::q($match) . ','
            . self::q('method.set_key=retrackers.suppression.exclusions,(t.url)')) . ')';
        $exclude = '(t.multicall,,' . self::q('branch=' . self::q('and=' . self::q('not=$t.is_enabled=') . ',' . self::q($match))
            . ',' . self::q('method.set_key=retrackers.suppression.exclusions,(t.url),cat=1')) . ')';
        $disable = 'branch=' . self::q($eligible) . ',' . self::q('cat=$t.disable=,$t.url=," "');
        $apply = 'branch=' . self::q('cat=(t.multicall,,' . self::q('branch=' . self::q($eligible) . ',cat=1') . ')') . ','
            . self::q('d.custom.set=' . self::MARKER . ',(cat,(d.custom,' . self::MARKER . '),(t.multicall,,' . self::q($disable) . '))');
        $suppress = 'branch=' . self::q('cat=(t.multicall,,' . self::q('branch=' . self::q($enabled) . ',cat=1') . ')')
            . ',{' . self::q('cat=' . $clear . ',' . $exclude) . ',' . self::q($apply) . ',' . self::q('cat=' . $clear) . '},cat=';
        $this->assertSame(
            'branch="string.starts_with=(d.custom,retrackers-recovery),v1:candidate-,v1:rollback-,v2:candidate-,v2:rollback-",cat=,'
                . self::q($suppress),
            RetrackersSuppression::insertAction(self::MARKER, ['/t3/', '$tag']),
        );
    }

    public function testApplyReadsOnlyDownloadsTheDaemonCannotProveUnchanged()
    {
        $daemon = $this->startDaemon([self::METHODS, [], [0], self::snapshot([
            [self::HASH, '', '1'],
            [self::OTHER, '', ''],
        ]), self::snapshot([[1, self::MANAGED], [0, self::MANUAL], [1, self::CONTROL], [1, 'dht://fixture']]), ['']]);
        $failure = 'unset';
        $this->assertTrue(RetrackersSuppression::apply(self::settings(['test.+']), false, $failure));
        $this->assertSame(null, $failure);
        $this->assertSame(['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall', 't.multicall', 'branch'], $daemon->calls());
        $bodies = $daemon->bodies();
        // rXMLRPCParam sends a string that is not XML text as base64. The
        // native daemon answers such a hook as base64 too, and retrackers'
        // lifecycle cannot read event.download.inserted_new back.
        $this->assertSame(
            ['event.download.inserted_new', 'retrackers_suppress', RetrackersSuppression::insertAction(self::MARKER, ['test.+'])],
            self::params($bodies[2]),
            'the insert hook is sent as plain text',
        );
        $match = self::matchText('"test.+"');
        $readMarker = 'd.get_custom=' . self::q(self::MARKER);
        // contains_i, or the flag, rules most trackers out before the whole match.
        $enabledMatches = 'cat=(t.multicall,,' . self::q('branch=(string.contains_i,(t.url),"test.+"),'
            . self::q('branch=' . self::q('and=$t.is_enabled=,' . self::q($match)) . ',cat=1')) . ')';
        $disabledMatches = 'cat=(t.multicall,,' . self::q('branch=$t.is_enabled=,cat=,'
            . self::q('branch=' . self::q($match) . ',' . self::q('cat=$t.url=," "'))) . ')';
        $unchanged = 'and=' . self::q('equal=' . self::q($enabledMatches) . ',' . self::q('cat=""')) . ','
            . self::q('equal=' . self::q($readMarker) . ',' . self::q($disabledMatches));
        $this->assertSame(['main', 'd.get_hash=', $readMarker, 'branch=' . self::q($unchanged) . ',cat=,cat=1'], self::params($bodies[3]));
        $this->assertSame([self::HASH, '', 't.is_enabled=', 't.url='], self::params($bodies[4]));
        $this->assertSame(
            self::write('', '1', '"t.disable="', self::MANAGED . ' '),
            self::params($bodies[5]),
            'the write rechecks the marker and the flags of the URL it disables',
        );
    }

    public function testOffReadsDownloadsWithAMarkerAndRestoresOnlyExactOwnership()
    {
        $daemon = $this->startDaemon([[0], self::snapshot([
            [self::HASH, self::MANAGED . ' ', '1'],
            [self::OTHER, '', ''],
        ]), self::snapshot([[0, self::MANAGED], [0, self::MANUAL]]), ['']]);
        $this->assertTrue(RetrackersSuppression::apply(self::settings(['test.+']), true));
        $this->assertSame(['system.method.set_key', 'd.multicall', 't.multicall', 'branch'], $daemon->calls());
        $bodies = $daemon->bodies();
        $this->assertSame(['event.download.inserted_new', 'retrackers_suppress'], self::params($bodies[0]), 'without a value the key is erased');
        $readMarker = 'd.get_custom=' . self::q(self::MARKER);
        $this->assertSame(['main', 'd.get_hash=', $readMarker, 'branch=' . self::q($readMarker) . ',cat=1,cat='], self::params($bodies[1]));
        $this->assertSame(self::write(self::MANAGED . ' ', '0', '"t.enable="', ''), self::params($bodies[3]));
    }

    public function testSteadyDownloadsCostOneReadOfTheirChangeFlags()
    {
        $daemon = $this->startDaemon([self::METHODS, [], [0], self::snapshot([
            [self::HASH, self::MANAGED . ' ', ''],
            [self::OTHER, '', ''],
        ])]);
        $this->assertTrue(RetrackersSuppression::apply(self::settings(['test.+'])));
        $this->assertSame(['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall'], $daemon->calls());
    }

    public function testTrackersAreReadInBatchesAndAFailedBatchSkipsOnlyItsDownloads()
    {
        $rows = [];
        $batch = [];
        for ($i = 0; $i < 65; $i++) {
            $rows[] = [sprintf('%040X', $i), self::MANAGED . ' ', '1'];
            $batch[] = [[0, self::MANAGED]];
        }
        $last = [[0, self::MANAGED]];
        $daemon = $this->startDaemon([self::METHODS, [], [0], self::snapshot($rows), self::multicall(array_slice($batch, 0, 64)), self::snapshot($last)]);
        $failure = null;
        $this->assertTrue(RetrackersSuppression::apply(self::settings(['test.+']), false, $failure), (string) $failure);
        $bodies = $daemon->bodies();
        $this->assertSame(6, count($bodies), 'one read of 64 downloads, one of the last, no write for unchanged ones');
        $this->assertSame(64, substr_count($bodies[4], '<string>t.multicall</string>'));
        $this->assertSame([sprintf('%040X', 64), '', 't.is_enabled=', 't.url='], self::params($bodies[5]));

        $this->daemon->stop();
        $this->startDaemon([self::METHODS, [], [0], self::snapshot($rows), false, self::snapshot($last)]);
        $this->assertTrue(!RetrackersSuppression::apply(self::settings(['test.+']), false, $failure));
        $this->assertSame('suppression-reconcile-incomplete', $failure);
        $this->assertSame(6, count($this->daemon->bodies()), 'the batch after a refused one is still read');
    }

    public function testMiscountedOwnershipNeverEnablesADuplicate()
    {
        $daemon = $this->startDaemon([[0], self::snapshot([[self::HASH, self::MANAGED . ' ', '1']]),
            self::snapshot([[0, self::MANAGED], [0, self::MANAGED]]), ['']]);
        $this->assertTrue(RetrackersSuppression::apply(new rRetrackers()));
        $write = self::params($daemon->bodies()[3]);
        $this->assertSame('cat=(d.custom.set,' . self::MARKER . ',"")', $write[2], 'ownership is dropped, nothing enabled');
    }

    public function testManualReenableMakesPreviouslyOwnedDuplicatesAmbiguous()
    {
        $daemon = $this->startDaemon([self::METHODS, [], [0], self::snapshot([[self::HASH, str_repeat(self::MANAGED . ' ', 2), '1']]),
            self::snapshot([[0, self::MANAGED], [1, self::MANAGED]]), ['']]);
        $failure = null;
        $this->assertTrue(!RetrackersSuppression::apply(self::settings(['test.+']), false, $failure));
        $this->assertSame('suppression-reconcile-incomplete', $failure);
        $this->assertSame('cat=(d.custom.set,' . self::MARKER . ',"")', self::params($daemon->bodies()[5])[2]);
        $this->assertSame("retrackers: suppression-ownership-ambiguous: " . self::HASH . "\n", self::logLines());
    }

    public function testUnreadableMarkerNamesTheDownloadAndTheKeyAndKeepsOffPending()
    {
        $settings = rRetrackers::load(false);
        $this->assertTrue($settings->set('suppress=1&tosuppress=test.%2B') && $settings->set('suppress=0'));
        $daemon = $this->startDaemon([[0], self::snapshot([[self::HASH, 'garbage', '1']]), self::snapshot([[0, self::MANAGED]])]);
        $failure = null;
        $this->assertTrue(!RetrackersSuppression::apply($settings, false, $failure));
        $this->assertSame('suppression-reconcile-incomplete', $failure);
        $this->assertSame(['system.method.set_key', 'd.multicall', 't.multicall'], $daemon->calls(), 'nothing is written');
        $this->assertSame('retrackers: suppression-state-unreadable: ' . self::HASH . '; d.custom ' . self::MARKER
            . " is not a list of tracker URLs; suppression changes nothing on this download until that key is cleared\n", self::logLines());
        $this->assertTrue(rRetrackers::load(false)->hasSuppressionSettings());
    }

    public function testChangedDownloadIsNamedAndKeepsTheOffObligationForRetry()
    {
        $settings = rRetrackers::load(false);
        $this->assertTrue($settings->set('suppress=1&tosuppress=test.%2B') && $settings->set('suppress=0'));
        $marked = self::snapshot([[self::HASH, self::MANAGED . ' ', '1']]);
        $trackers = self::snapshot([[0, self::MANAGED]]);
        $this->startDaemon([[0], $marked, $trackers, ['changed'], [0], $marked, $trackers, ['']]);
        $failure = null;
        $this->assertTrue(!RetrackersSuppression::apply($settings, false, $failure));
        $this->assertSame('suppression-reconcile-incomplete', $failure);
        $this->assertSame('retrackers: suppression-state-changed: ' . self::HASH . "; the next refresh retries this download\n", self::logLines());
        $this->assertTrue(rRetrackers::load(false)->hasSuppressionSettings());
        $this->assertTrue(RetrackersSuppression::apply($settings, true));
        $this->assertTrue(!rRetrackers::load(false)->hasSuppressionSettings(), 'successful teardown clears an Off retry');
    }

    public function testOffStaysPendingWhileAWorkerIsParked()
    {
        $settings = rRetrackers::load(false);
        $this->assertTrue($settings->set('suppress=1&tosuppress=test.%2B') && $settings->set('suppress=0'));
        $parked = fopen($this->base . '/settings/retrackers-parked.lock', 'x+');
        $this->assertTrue(flock($parked, LOCK_SH | LOCK_NB));
        $this->startDaemon([[0], self::snapshot([]), [0], self::snapshot([])]);
        try {
            $failure = 'unset';
            $this->assertTrue(RetrackersSuppression::apply($settings, false, $failure));
            $this->assertSame(null, $failure);
            $this->assertTrue(rRetrackers::load(false)->hasSuppressionSettings(), 'its download may still appear after a restart');
        } finally {
            fclose($parked);
        }
        $this->assertTrue(RetrackersSuppression::apply($settings));
        $this->assertTrue(!rRetrackers::load(false)->hasSuppressionSettings());
    }

    public function testParkedWorkerTradesItsSharedLockForTheParkedLock()
    {
        $lock = $this->base . '/settings/retrackers-suppression.lock';
        $parked = $this->base . '/settings/retrackers-parked.lock';
        RetrackersSuppression::withLock(function () use ($lock, $parked) {
            RetrackersSuppression::parkWorker();
            $this->assertTrue(self::lockable($lock, LOCK_EX), 'policy changes run beside a parked worker');
            $this->assertTrue(!self::lockable($parked, LOCK_EX));
        }, true);
        mkdir($this->base . '/parked-dir');
        rename($parked, $this->base . '/parked-dir/old');
        mkdir($parked);
        RetrackersSuppression::withLock(function () use ($lock) {
            RetrackersSuppression::parkWorker();
            $this->assertTrue(!self::lockable($lock, LOCK_EX), 'without the parked lock the worker keeps its shared one');
        }, true);
        $this->assertTrue(strpos(self::logLines(), 'retrackers: parked-lock-open-failed; lock=') === 0);
        $held = self::makeAccessible(new ReflectionProperty('RetrackersSuppression', 'parkedLock'));
        fclose($held->getValue());
        $held->setValue(null, null);
    }

    public function testPageLoadLooksBesideWorkersAndAppliesOnlyTheWorkItFinds()
    {
        $this->assertTrue(rRetrackers::load(false)->set('suppress=1&tosuppress=test.%2B'));
        $look = [self::METHODS, [], [0]];
        $calls = ['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall'];
        $steady = self::snapshot([[self::HASH, self::MANAGED . ' ', '']]);
        $changed = self::snapshot([[self::HASH, '', '1']]);
        $replies = [];
        foreach ([$steady, $changed, $changed, $changed] as $filter) {
            $replies = array_merge($replies, $look, [$filter]);
        }
        $daemon = $this->startDaemon(array_merge($replies, [self::snapshot([[1, self::MANAGED]]), ['']]));
        $worker = fopen($this->base . '/settings/retrackers-suppression.lock', 'c+');
        $failure = 'unset';
        try {
            $this->assertTrue(flock($worker, LOCK_SH | LOCK_NB));
            $this->assertTrue(RetrackersSuppression::refresh(false, $failure));
            $this->assertSame(null, $failure);
            $this->assertSame($calls, $daemon->calls(), 'a steady session needs no exclusive lock');
            $this->assertSame(RetrackersSuppression::insertAction(self::MARKER, ['test.+']), self::params($daemon->bodies()[2])[2]);
            $this->assertTrue(RetrackersSuppression::refresh(false, $failure));
            $this->assertSame(null, $failure, 'work found beside a worker waits for the next page load');
            $this->assertSame(array_merge($calls, $calls), $daemon->calls());
            $this->assertTrue(!RetrackersSuppression::refresh(true, $failure), 'plugin teardown needs the downloads now');
            $this->assertSame('suppression-lock-busy', $failure);
            $this->assertTrue(flock($worker, LOCK_EX | LOCK_NB));
            $this->assertTrue(RetrackersSuppression::refresh(false, $failure), 'another apply does the work itself');
            $this->assertSame(null, $failure);
            $this->assertSame(8, count($daemon->calls()));
        } finally {
            fclose($worker);
        }
        $this->assertTrue(RetrackersSuppression::refresh(false, $failure));
        $this->assertSame(null, $failure);
        $this->assertSame(array_merge($calls, $calls, $calls, $calls, ['t.multicall', 'branch']), $daemon->calls());
        $this->assertSame(self::write('', '1', '"t.disable="', self::MANAGED . ' '), self::params($daemon->bodies()[17]));
    }

    public function testPageLoadFinishesOffAndKeepsALegacyDaemonsNotice()
    {
        $settings = rRetrackers::load(false);
        $this->assertTrue($settings->set('suppress=1&tosuppress=test.%2B') && $settings->set('suppress=0'));
        $daemon = $this->startDaemon([[0], [0], self::snapshot([])]);
        $failure = 'unset';
        $this->assertTrue(RetrackersSuppression::refresh(false, $failure));
        $this->assertSame(null, $failure);
        $this->assertSame(['system.method.set_key', 'system.method.set_key', 'd.multicall'], $daemon->calls());
        $this->assertTrue(!rRetrackers::load(false)->hasSuppressionSettings(), 'the page load finishes Off');
        $this->daemon->stop();

        $this->assertTrue(rRetrackers::load(false)->set('suppress=1&tosuppress=test.%2B'));
        $daemon = $this->startDaemon([['system.listMethods'], [0], self::snapshot([])]);
        $this->assertTrue(!RetrackersSuppression::refresh(false, $failure));
        $this->assertSame('suppression-insert-unsupported', $failure, 'an empty session still names the missing insert hook');
        $this->assertSame(['system.listMethods', 'system.method.set_key', 'd.multicall'], $daemon->calls());
        $this->daemon->stop();

        $daemon = $this->startDaemon([['system.listMethods'], [0], self::snapshot([[self::HASH, '', '1']])]);
        $worker = fopen($this->base . '/settings/retrackers-suppression.lock', 'c+');
        try {
            $this->assertTrue(flock($worker, LOCK_SH | LOCK_NB));
            $this->assertTrue(!RetrackersSuppression::refresh(false, $failure));
        } finally {
            fclose($worker);
        }
        $this->assertSame('suppression-insert-unsupported', $failure, 'work left to the next page load keeps the notice');
        $this->assertSame(['system.listMethods', 'system.method.set_key', 'd.multicall'], $daemon->calls());
    }

    public function testPageLoadWhoseHookFailsReportsItWithoutAnExclusiveRetry()
    {
        $this->assertTrue(rRetrackers::load(false)->set('suppress=1&tosuppress=test.%2B'));
        $daemon = $this->startDaemon([self::METHODS, [], false, self::METHODS, [], [0], self::snapshot([])]);
        $failure = null;
        $this->assertTrue(!RetrackersSuppression::refresh(false, $failure));
        $this->assertSame('suppression-hook-install-failed', $failure);
        $this->assertSame(['system.listMethods', 'method.list_keys', 'system.method.set_key'], $daemon->calls());
    }

    public function testEveryApplyRefusalIsClassified()
    {
        $failure = null;
        $this->assertTrue(!RetrackersSuppression::apply(self::settings(array_fill(0, 65, 'fixture')), false, $failure));
        $this->assertSame('tosuppress: invalid-patterns', $failure, 'a stored list the form would refuse is not applied');

        $this->startDaemon([false]);
        $this->assertTrue(!RetrackersSuppression::apply(new rRetrackers(), false, $failure));
        $this->assertSame('suppression-hook-install-failed', $failure);
        $this->daemon->stop();

        $off = rRetrackers::load(false);
        $this->assertTrue($off->set('suppress=1&tosuppress=fixture') && $off->set('suppress=0'));
        // rCache cannot take a key lock that is a directory, so the store fails.
        $keyLock = $this->base . '/settings/retrackers.dat.lock';
        unlink($keyLock);
        mkdir($keyLock);
        $this->startDaemon([[0], self::snapshot([])]);
        $this->assertTrue(!RetrackersSuppression::apply($off, false, $failure));
        $this->assertSame('settings-store-failed', $failure);
        $this->assertTrue($off->hasSuppressionSettings(), 'an unstored Off stays pending in memory too');
        rmdir($keyLock);
        $this->assertTrue(rRetrackers::load(false)->hasSuppressionSettings(), 'and on disk');
    }

    public function testPatternsAreOneLineOfTextWithoutQuotesOrBackslashes()
    {
        foreach (["\xFF", "a\xEF\xBF\xBEb", "a\nb", "a\rb", "a\x01b", 'a"b', 'a\\b', '', str_repeat('a', 257)] as $pattern) {
            $this->assertTrue(!RetrackersSuppression::validPatterns([$pattern]), bin2hex($pattern));
        }
        $this->assertTrue(!RetrackersSuppression::validPatterns(array_fill(0, 65, 'a')));
        $this->assertTrue(RetrackersSuppression::validPatterns(array_merge(
            ['трекер.example', "a\tb", "a\x7Fb", '(p),$x;{}', str_repeat('a', 256)],
            array_fill(0, 59, 'a'),
        )));
    }

    public function testOnlyTrackerSchemesTheDaemonAcceptsAreMatched()
    {
        $this->assertTrue(RetrackersSuppression::matches('udp://Fixture.invalid:80/announce', ['fixture.INVALID']));
        $this->assertTrue(RetrackersSuppression::matches('https://fixture.invalid/announce', ['fixture']));
        $this->assertTrue(
            !RetrackersSuppression::matches('HTTP://fixture.invalid/announce', ['fixture']),
            'the hook and libtorrent compare schemes exactly',
        );
        $this->assertTrue(!RetrackersSuppression::matches('http://', ['http']));
        $this->assertTrue(!RetrackersSuppression::matches('dht://fixture', ['fixture']));
        $this->assertTrue(!RetrackersSuppression::matches('dht://fixture/?u=http://x', ['fixture']), 'the scheme starts the URL');
        $this->assertTrue(
            !RetrackersSuppression::matches("http://fixture.invalid/a b", ['fixture']),
            'an owned URL never contains the ownership separator',
        );
    }

    public function testMalformedDaemonRepliesFailTheReconcileWithoutAWrite()
    {
        $failure = null;
        $text = new FakeRtorrentRawReply('<?xml version="1.0"?><methodResponse><params>'
            . '<param><value><string>rows</string></value></param></params></methodResponse>');
        $marked = self::snapshot([[self::HASH, self::MANAGED . ' ', '1']]);
        foreach ([
            'a filter reply that is not a list' => [[$text], 1],
            'a row without a hash' => [[self::snapshot([[self::HASH, '', '1'], ['not-a-hash', self::MANAGED . ' ', '1']]),
                self::multicall([[[0, self::MANAGED]], [[0, self::MANAGED]]])], 1],
            'a tracker reply that is not a list' => [[$marked, $text], 2],
            'tracker rows of another shape' => [[$marked, self::snapshot([[self::MANAGED, 0]])], 2],
            'a batch answer without one of its downloads' => [[self::snapshot([[self::HASH, self::MANAGED . ' ', '1'],
                [self::OTHER, self::MANAGED . ' ', '1']]), self::multicall([[[0, self::MANAGED]]])], 3],
        ] as $case => [$replies, $reads]) {
            $this->startDaemon(array_merge([[0]], $replies));
            $this->assertTrue(!RetrackersSuppression::apply(new rRetrackers(), true, $failure), $case);
            $this->assertSame('suppression-reconcile-incomplete', $failure, $case);
            $this->assertSame(1 + $reads, count($this->daemon->calls()), $case);
            $this->daemon->stop();
            $this->daemon = null;
        }
        $this->assertSame('', self::logLines(), 'a daemon reply is no stored value to repair');
    }

    public function testRefreshOfAnUnconfiguredProfileSendsNoRpc()
    {
        $daemon = $this->startDaemon([]);
        $failure = 'unset';
        $this->assertTrue(RetrackersSuppression::refresh(false, $failure) && RetrackersSuppression::refresh(true, $failure));
        $this->assertSame(null, $failure);
        $this->assertSame([], $daemon->calls(), 'a profile that never enabled suppression asks the daemon nothing');
    }

    public function testFlockRefusalWithoutContentionIsClassified()
    {
        $dir = $this->base . '/stub';
        mkdir($dir . '/settings', 0700, true);
        $script = $dir . '/run.php';
        file_put_contents($script, '<?php
class FileUtil {
    public static function getSettingsPath() { return ' . var_export($dir . '/settings', true) . '; }
    public static function toLog($line) { file_put_contents(' . var_export($dir . '/log', true) . ', $line, FILE_APPEND); }
}
class rCache {
    public static function flock($fp, $mode = LOCK_EX, &$wouldBlock = null) { $wouldBlock = 0; return false; }
}
require ' . var_export(realpath(__DIR__ . '/../../../plugins/retrackers/suppression.php'), true) . ';
$failure = null;
$result = RetrackersSuppression::withLock(function () { return true; }, true, $failure);
echo var_export($result, true), " ", $failure;
');
        $child = PhpProcess::run(array_merge(PhpProcess::sameIni(), [$script]));
        $this->assertSame(0, $child['code'], $child['err']);
        $this->assertSame('false suppression-lock-acquire-failed', $child['out']);
        $this->assertTrue(strpos((string) @file_get_contents($dir . '/log'), 'suppression-lock-acquire-failed') !== false);
    }

    public function testUnavailableLegacyInsertReadsEveryDownloadAndLeavesAClassifiedNotice()
    {
        $daemon = $this->startDaemon([['system.listMethods'], [0], self::snapshot([[self::HASH, '', '1']]),
            self::snapshot([[1, self::MANAGED]]), ['']]);
        $failure = null;
        $this->assertTrue(!RetrackersSuppression::apply(self::settings(['test.+']), false, $failure));
        $this->assertSame('suppression-insert-unsupported', $failure);
        $this->assertSame(['system.listMethods', 'system.method.set_key', 'd.multicall', 't.multicall', 'branch'], $daemon->calls());
        $this->assertSame(['event.download.inserted_new', 'retrackers_suppress'], self::params($daemon->bodies()[1]));
        $this->assertSame(['main', 'd.get_hash=', 'd.get_custom=' . self::q(self::MARKER), 'cat=1'], self::params($daemon->bodies()[2]));
        $this->assertSame(self::write('', '1', '"t.disable="', self::MANAGED . ' '), self::params($daemon->bodies()[4]));
        $this->assertSame("retrackers: suppression-insert-unsupported; automatic suppression on new downloads unavailable\n", self::logLines());
    }

    public function testMigrationCarriesOwnershipOnlyForEveryDisabledOccurrence()
    {
        $source = [self::MANAGED => ['state' => '0', 'multiplicity' => 2], self::CONTROL => ['state' => '1', 'multiplicity' => 1]];
        $candidate = [self::MANAGED => 2, self::CONTROL => 1];
        $this->assertSame(
            str_repeat(self::MANAGED . ' ', 2),
            RetrackersSuppression::projectOwnership(str_repeat(self::MANAGED . ' ', 2), $source, $candidate),
        );
        $this->assertSame(
            '',
            RetrackersSuppression::projectOwnership(self::MANAGED . ' ', $source, $candidate),
            'one owned occurrence of two cannot claim the URL',
        );
        $this->assertSame(
            '',
            RetrackersSuppression::projectOwnership(self::CONTROL . ' ', $source, $candidate),
            'an enabled tracker carries no ownership',
        );
        $this->assertSame(false, RetrackersSuppression::projectOwnership('no-scheme ', $source, $candidate));
    }

    public function testLockOpenFailureDiffersFromAContendedLock()
    {
        $path = $this->base . '/settings/retrackers-suppression.lock';
        mkdir($path);
        $failure = null;
        $callback = static function () {
            throw new LogicException('unadmitted callback');
        };
        $this->assertTrue(!RetrackersSuppression::withLock($callback, false, $failure));
        $this->assertSame('suppression-lock-open-failed', $failure);
        $log = file_get_contents($this->base . '/app.log');
        $this->assertTrue(strpos($log, $failure) !== false && strpos($log, $path) !== false
            && strpos($log, 'Is a directory') !== false, 'the open refusal names the file and the system error');
        rmdir($path);
        $lock = fopen($path, 'x+');
        try {
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $this->assertTrue(!RetrackersSuppression::withLock($callback, true, $failure));
            $this->assertSame('suppression-lock-busy', $failure);
            $this->assertSame($log, file_get_contents($this->base . '/app.log'));
            $this->assertSame('ran', RetrackersSuppression::withLock(static function () {
                return('ran');
            }, false, $failure, 'settings'), 'settings POSTs do not wait on the suppression lock');
            $this->assertSame(null, $failure);
        } finally {
            fclose($lock);
        }
    }

    public function testStaleUnprotectedSaveCannotOverwriteFirstEnable()
    {
        $old = rRetrackers::load(false);
        $this->assertTrue(rRetrackers::load(false)->set('suppress=1&tosuppress=test.%2B'));
        $failure = null;
        $this->assertTrue(!$old->set('dont_private=1&suppress=0', $failure));
        $this->assertSame('settings-store-failed', $failure);
        $this->assertSame(['test.+'], rRetrackers::load(false)->suppressionPatterns());
    }

    public function testWorkersWithoutSuppressionSettingsStillRunUnderTheSharedLock()
    {
        $path = $this->base . '/settings/retrackers-suppression.lock';
        $cancelled = [];
        $result = RetrackersSuppression::runWorker(function ($settings) use ($path) {
            $this->assertTrue($settings instanceof rRetrackers && !$settings->hasSuppressionSettings());
            $this->assertTrue(!self::lockable($path, LOCK_EX), 'a first enable cannot interleave with this worker');
            $this->assertTrue(self::lockable($path, LOCK_SH), 'other workers keep running');
            return('ran');
        }, function ($reason) use (&$cancelled) {
            $cancelled[] = $reason;
        });
        $this->assertSame('ran', $result);
        $this->assertSame([], $cancelled);
        $this->assertTrue(self::lockable($path, LOCK_EX), 'the worker releases its lock');
    }

    public function testWorkerThatCannotTakeTheLockIsCancelledBeforeItRuns()
    {
        $path = $this->base . '/settings/retrackers-suppression.lock';
        $lock = fopen($path, 'x+');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        $cancelled = [];
        try {
            $result = RetrackersSuppression::runWorker(function () {
                throw new LogicException('a worker ran during a policy change');
            }, function ($reason) use (&$cancelled) {
                $cancelled[] = $reason;
            });
        } finally {
            fclose($lock);
        }
        $this->assertSame(false, $result);
        $this->assertSame(['suppression-lock-busy'], $cancelled);
    }

    private function startDaemon(array $replies)
    {
        $this->daemon = new FakeRtorrentDaemon($replies, $this->base . '/calls');
        $GLOBALS['scgi_host'] = '127.0.0.1';
        $GLOBALS['scgi_port'] = $this->daemon->port();
        return($this->daemon);
    }

    // The log without its timestamps.
    private function logLines()
    {
        return(preg_replace('/^\[[^]]*\] /m', '', (string) @file_get_contents($this->base . '/app.log')));
    }

    private static function settings(array $patterns)
    {
        $settings = new rRetrackers();
        $settings->suppress = 1;
        $settings->tosuppress = $patterns;
        return($settings);
    }

    private static function q($value)
    {
        return(RtorrentCommandArguments::quote($value));
    }

    // matches() for these quoted needles, written out.
    private static function matchText($needles)
    {
        return('and=(string.starts_with,(t.url),' . self::SCHEMES . '),' . self::q('not=(string.equals,(t.url),' . self::SCHEMES . ')')
            . ',' . self::q('not=(string.contains,(t.url)," ")') . ',' . self::q('string.contains_i=(t.url),' . $needles));
    }

    // The guarded write for MANAGED: the marker and the flags read, one switch, the new marker.
    private static function write($saved, $flags, $switch, $next)
    {
        $managed = 'equal="t.url=",' . self::q('cat=' . self::q(self::MANAGED));
        return([
            self::HASH,
            'and=' . self::q('equal=' . self::q('d.custom=' . self::MARKER) . ',' . self::q('cat=' . self::q($saved))) . ','
                . self::q('equal=' . self::q('cat=(t.multicall,,' . self::q('branch=' . self::q($managed) . ',t.is_enabled=,cat=') . ')')
                . ',' . self::q('cat=' . self::q($flags))),
            'cat=(t.multicall,,' . self::q('branch=' . self::q($managed) . ',' . $switch . ',"cat="') . '),(d.custom.set,'
                . self::MARKER . ',' . self::q($next) . ')',
            'cat=changed',
        ]);
    }

    private static function lockable($path, $mode)
    {
        $probe = fopen($path, 'r+');
        try {
            return(flock($probe, $mode | LOCK_NB));
        } finally {
            fclose($probe);
        }
    }

    // The string values of one request body, method names of a multicall included.
    private static function params($body)
    {
        preg_match_all('|<value><string>(.*?)</string></value>|s', $body, $values);
        return(array_map(function ($value) {
            return(htmlspecialchars_decode($value, ENT_NOQUOTES));
        }, $values[1]));
    }

    private static function snapshot(array $rows)
    {
        return(new FakeRtorrentRawReply('<?xml version="1.0"?><methodResponse><params><param>'
            . self::value($rows) . '</param></params></methodResponse>'));
    }

    // A system.multicall answer: each result in its one-element array.
    private static function multicall(array $results)
    {
        return(new FakeRtorrentRawReply('<?xml version="1.0"?><methodResponse><params><param>'
            . self::value(array_map(function ($result) {
                return([$result]);
            }, $results)) . '</param></params></methodResponse>'));
    }

    private static function value($value)
    {
        if (is_array($value)) {
            $body = '<array><data>' . implode('', array_map([self::class, 'value'], $value)) . '</data></array>';
        } elseif (is_int($value)) {
            $body = '<i8>' . $value . '</i8>';
        } else {
            $body = '<string>' . htmlspecialchars($value, ENT_NOQUOTES, 'UTF-8') . '</string>';
        }
        return('<value>' . $body . '</value>');
    }
}
