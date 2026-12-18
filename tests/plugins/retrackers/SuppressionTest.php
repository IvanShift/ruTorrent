<?php

// A worker's wait for the lock, short enough to watch it end.
define('RETRACKERS_RELOAD_LOCK_WAIT', 3);
// A save's, still longer than rCache::flock() tries a lock.
define('RETRACKERS_SAVE_LOCK_WAIT', 2);

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/../../php/PluginEntryDriver.php');
require_once(__DIR__ . '/../../php/PhpProcess.php');
require_once(__DIR__ . '/../../../php/rtorrent.php');
require_once(__DIR__ . '/../../../plugins/retrackers/retrackers.php');

class RetrackersSuppressionTest extends TestCase
{
    private const HASH = '0123456789012345678901234567890123456789';
    private const OTHER = 'ABCDEFABCDEFABCDEFABCDEFABCDEFABCDEFABCD';
    private const THIRD = 'FEDCBAFEDCBAFEDCBAFEDCBAFEDCBAFEDCBAFEDC';
    private const MANAGED = 'http://fixture.invalid/TEST.+managed';
    private const MANUAL = 'http://fixture.invalid/TEST.+manual';
    private const CONTROL = 'http://fixture.invalid/TESTXXcontrol';
    private const METHODS = ['system.listMethods', 'string.contains', 'string.contains_i', 'string.equals',
        'string.starts_with', 'string.substr'];
    // The marker of User::getUser() in this fixture, the empty user.
    private const MARKER = 'retrackers-suppressed-e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    // Its check mark, and the suppressCheck of self::settings().
    private const CHECK = 'retrackers-checked-e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    private const NUMBER = 7;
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
        // its URL, only enabled matching trackers are disabled and recorded,
        // and every new download is checked, with a matching tracker or not.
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
            'branch="string.starts_with=(d.custom,retrackers-recovery),v1:candidate-,v1:rollback-,v2:candidate-,v2:rollback-",cat=,{'
                . self::q($suppress) . ',' . self::q('d.custom.set=' . self::CHECK . ',"7"') . '}',
            RetrackersSuppression::insertAction(self::MARKER, ['/t3/', '$tag'], self::CHECK, '7'),
        );
    }

    public function testASaveReadsOnlyDownloadsTheDaemonCannotProveUnchangedAndChecksEach()
    {
        $daemon = $this->startDaemon([self::METHODS, [], [0], self::snapshot([
            [self::HASH, '', '1'],
            [self::OTHER, '', '0'],
        ]), self::snapshot([[1, self::MANAGED], [0, self::MANUAL], [1, self::CONTROL], [1, 'dht://fixture']]), [''], [0]]);
        $failure = 'unset';
        $this->assertTrue(RetrackersSuppression::apply(self::settings(['test.+']), false, $failure, true));
        $this->assertSame(null, $failure);
        $this->assertSame(['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall', 't.multicall', 'branch',
            'd.custom.set', 'd.custom.set'], $daemon->calls());
        $bodies = $daemon->bodies();
        // rXMLRPCParam sends a string that is not XML text as base64. The
        // native daemon answers such a hook as base64 too, and retrackers'
        // lifecycle cannot read event.download.inserted_new back.
        $this->assertSame(
            ['event.download.inserted_new', 'retrackers_suppress', RetrackersSuppression::insertAction(self::MARKER, ['test.+'], self::CHECK, '7')],
            self::params($bodies[2]),
            'the insert hook is sent as plain text and checks new downloads under the profile\'s number',
        );
        $this->assertSame(
            ['main', 'd.get_hash=', self::readMarker(), self::changes('"test.+"')],
            self::params($bodies[3]),
            'a save reads every download, checked or not',
        );
        $this->assertSame([self::HASH, '', 't.is_enabled=', 't.url='], self::params($bodies[4]));
        $this->assertSame(
            self::write('', '1', '"t.disable="', self::MANAGED . ' '),
            self::params($bodies[5]),
            'the write rechecks the marker and the flags of the URL it disables',
        );
        $this->assertSame(
            self::marks([self::OTHER, self::HASH]),
            self::params($bodies[6]),
            'the download proven unchanged and the one changed are checked',
        );
    }

    public function testAPageLoadReadsOnlyDownloadsNotCheckedYet()
    {
        $daemon = $this->startDaemon([self::METHODS, [], [0], self::snapshot([
            [self::HASH, '', '1'],
            [self::OTHER, '', '0'],
            [self::THIRD, self::MANAGED . ' ', ''],
        ]), self::snapshot([[0, self::MANAGED]]), [0]]);
        $failure = 'unset';
        $this->assertTrue(RetrackersSuppression::apply(self::settings(['test.+']), false, $failure));
        $this->assertSame(null, $failure);
        $this->assertSame(['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall', 't.multicall',
            'd.custom.set', 'd.custom.set'], $daemon->calls(), 'a download whose trackers are as the setting wants is not written');
        $bodies = $daemon->bodies();
        $checked = 'equal=' . self::q('d.custom=' . self::CHECK) . ',' . self::q('cat=' . self::q('7'));
        $this->assertSame(
            ['main', 'd.get_hash=', self::readMarker(), 'branch=' . self::q($checked) . ',cat=,' . self::q(self::changes('"test.+"'))],
            self::params($bodies[3]),
            'a checked download costs its check mark only',
        );
        $this->assertSame([self::HASH, '', 't.is_enabled=', 't.url='], self::params($bodies[4]));
        $this->assertSame(self::marks([self::OTHER, self::HASH]), self::params($bodies[5]));
    }

    public function testOnlyDownloadsThatGetThroughAreChecked()
    {
        $daemon = $this->startDaemon([self::METHODS, [], [0], self::snapshot([
            [self::HASH, '', '1'],
            [self::OTHER, '', '1'],
        ]), self::multicall([[[1, self::MANAGED]], [[1, self::MANAGED]]]), ['changed'], [''], [0]]);
        $failure = null;
        $this->assertTrue(!RetrackersSuppression::apply(self::settings(['test.+']), false, $failure));
        $this->assertSame('suppression-reconcile-incomplete', $failure);
        $this->assertSame(['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall', 't.multicall', 't.multicall',
            'branch', 'branch', 'd.custom.set'], $daemon->calls());
        $this->assertSame(self::HASH, self::params($daemon->bodies()[5])[0]);
        $this->assertSame(
            [self::OTHER, self::CHECK, '7'],
            self::params($daemon->bodies()[7]),
            'the download the guard refused is read again by the next page load',
        );
    }

    public function testAMarkNotWrittenIsNoFailure()
    {
        $this->startDaemon([self::METHODS, [], [0], self::snapshot([[self::HASH, '', '0']]), FakeRtorrentDaemon::fault('refused')]);
        $failure = 'unset';
        $GLOBALS['rpcLogFaults'] = true;
        try {
            $this->assertTrue(RetrackersSuppression::apply(self::settings(['test.+']), false, $failure));
        } finally {
            $GLOBALS['rpcLogFaults'] = false;
        }
        $this->assertSame(null, $failure, 'its download is only read again by the next page load');
        $this->assertSame(['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall', 'd.custom.set'], $this->daemon->calls());
        $this->assertSame('', self::logLines());
    }

    public function testOffReadsDownloadsWithAMarkerAndRestoresOnlyExactOwnership()
    {
        $daemon = $this->startDaemon([[0], self::snapshot([
            [self::HASH, self::MANAGED . ' ', '1'],
            [self::OTHER, '', ''],
        ]), self::snapshot([[0, self::MANAGED], [0, self::MANUAL]]), [''], [0]]);
        $this->assertTrue(RetrackersSuppression::apply(self::settings(['test.+']), true));
        $this->assertSame(['system.method.set_key', 'd.multicall', 't.multicall', 'branch'], $daemon->calls(), 'switched off, nothing is checked');
        $bodies = $daemon->bodies();
        $this->assertSame(['event.download.inserted_new', 'retrackers_suppress'], self::params($bodies[0]), 'without a value the key is erased');
        $readMarker = 'd.get_custom=' . self::q(self::MARKER);
        $this->assertSame(['main', 'd.get_hash=', $readMarker, 'branch=' . self::q($readMarker) . ',cat=1,cat='], self::params($bodies[1]));
        $this->assertSame(self::write(self::MANAGED . ' ', '0', '"t.enable="', ''), self::params($bodies[3]));
    }

    public function testCheckedDownloadsCostOneReadOfTheirCheckMarks()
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
        $daemon = $this->startDaemon([self::METHODS, [], [0], self::snapshot($rows), self::multicall(array_slice($batch, 0, 64)),
            self::snapshot($last), [0]]);
        $failure = null;
        $this->assertTrue(RetrackersSuppression::apply(self::settings(['test.+']), false, $failure), (string) $failure);
        $bodies = $daemon->bodies();
        $this->assertSame(7, count($bodies), 'one read of 64 downloads, one of the last, no write for unchanged ones, one check');
        $this->assertSame(64, substr_count($bodies[4], '<string>t.multicall</string>'));
        $this->assertSame([sprintf('%040X', 64), '', 't.is_enabled=', 't.url='], self::params($bodies[5]));
        $this->assertSame(self::marks(array_column($rows, 0)), self::params($bodies[6]));

        $this->daemon->stop();
        // The daemon still has the first download of the refused batch.
        $this->startDaemon([self::METHODS, [], [0], self::snapshot($rows), FakeRtorrentDaemon::fault('refused'), [$rows[0][0]],
            self::snapshot($last), [0]]);
        $this->assertTrue(!RetrackersSuppression::apply(self::settings(['test.+']), false, $failure));
        $this->assertSame('suppression-reconcile-incomplete', $failure);
        $bodies = $this->daemon->bodies();
        $this->assertSame(8, count($bodies), 'the batch after a refused one is still read');
        $this->assertSame([$rows[0][0]], self::params($bodies[5]), 'one download of the refused batch is asked for');
        $this->assertSame(self::marks([sprintf('%040X', 64)]), self::params($bodies[7]), 'and only the download read is checked');
        $this->assertSame(
            'retrackers: suppression-read-failed: ' . $rows[0][0] . "\n"
                . "retrackers: suppression-reconcile-incomplete; suppression refresh incomplete; next refresh will retry\n",
            self::logLines(),
        );
    }

    public function testADownloadRemovedBeforeItsTrackersAreReadIsNoFailure()
    {
        $rows = self::snapshot([[self::HASH, '', '1'], [self::OTHER, self::MANAGED . ' ', '1']]);
        $read = function ($code, $message) {
            return(self::multicallWithFault($code, $message, [[[0, self::MANAGED]]]));
        };
        $start = [self::METHODS, [], [0], $rows];
        $GLOBALS['rpcLogFaults'] = true;
        try {
            $this->startDaemon(array_merge($start, [$read(-501, 'Could not find info-hash.'),
                FakeRtorrentDaemon::fault('Could not find info-hash.'), [0]]));
            $failure = 'unset';
            $this->assertTrue(RetrackersSuppression::apply(self::settings(['test.+']), false, $failure));
            $this->assertSame(null, $failure);
            $this->assertSame(['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall', 't.multicall',
                't.multicall', 'd.hash', 'd.custom.set'], $this->daemon->calls(), 'the other download is reconciled from the same answer');
            $this->assertSame(self::marks([self::OTHER]), self::params($this->daemon->bodies()[6]));
            $this->assertSame('', self::logLines(), 'nor is the answer logged, which holds tracker URLs');
            $this->daemon->stop();

            $this->startDaemon(array_merge($start, [$read(-501, 'refused'), [self::HASH], [0]]));
            $this->assertTrue(!RetrackersSuppression::apply(self::settings(['test.+']), false, $failure));
            $this->assertSame('suppression-reconcile-incomplete', $failure);
            $this->assertSame(self::marks([self::OTHER]), self::params($this->daemon->bodies()[6]));
            $this->assertSame(
                'retrackers: suppression-read-failed: ' . self::HASH . "\n"
                    . "retrackers: suppression-reconcile-incomplete; suppression refresh incomplete; next refresh will retry\n",
                self::logLines(),
                'a failure for a download rTorrent still has is named',
            );
            $this->daemon->stop();
            unlink($this->base . '/app.log');

            $this->startDaemon(array_merge($start, [FakeRtorrentDaemon::raw('no answer'), FakeRtorrentDaemon::fault('Could not find info-hash.')]));
            $this->assertTrue(!RetrackersSuppression::apply(self::settings(['test.+']), false, $failure));
            $this->assertSame(['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall', 't.multicall',
                't.multicall'], $this->daemon->calls(), 'without the daemon\'s answer nothing more is asked');
            $this->assertSame(
                'retrackers: suppression-read-failed: ' . self::HASH . "\n"
                    . "retrackers: suppression-reconcile-incomplete; suppression refresh incomplete; next refresh will retry\n",
                preg_replace('/^rXMLRPCRequest: .*\n/m', '', self::logLines()),
            );
        } finally {
            $GLOBALS['rpcLogFaults'] = false;
        }
    }

    public function testARefusedChangeIsLoggedUnlessTheDownloadIsGone()
    {
        $start = [self::METHODS, [], [0], self::snapshot([[self::HASH, '', '1']]), self::snapshot([[1, self::MANAGED]]),
            FakeRtorrentDaemon::fault('refused')];
        $GLOBALS['rpcLogFaults'] = true;
        try {
            $this->startDaemon(array_merge($start, [FakeRtorrentDaemon::fault('Could not find info-hash.'), [0]]));
            $failure = 'unset';
            $this->assertTrue(RetrackersSuppression::apply(self::settings(['test.+']), false, $failure));
            $this->assertSame(null, $failure, 'a download removed since its read is no failure');
            $this->assertSame(['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall', 't.multicall',
                'branch', 'd.hash', 'd.custom.set'], $this->daemon->calls());
            $this->assertSame('', self::logLines(), 'nor is the request logged, which holds tracker URLs');
            $this->daemon->stop();

            foreach ([[self::HASH], FakeRtorrentDaemon::fault('busy')] as $presence) {
                $this->startDaemon(array_merge($start, [$presence]));
                $this->assertTrue(!RetrackersSuppression::apply(self::settings(['test.+']), false, $failure));
                $this->assertSame('suppression-reconcile-incomplete', $failure);
                $this->assertSame(['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall', 't.multicall',
                    'branch', 'd.hash'], $this->daemon->calls(), 'and the download is not checked');
                $this->assertSame(
                    'retrackers: suppression-change-failed: ' . self::HASH . "\n"
                        . "retrackers: suppression-reconcile-incomplete; suppression refresh incomplete; next refresh will retry\n",
                    self::logLines(),
                    'a download rTorrent has, or may have, is named',
                );
                $this->daemon->stop();
                $this->daemon = null;
                unlink($this->base . '/app.log');
            }
        } finally {
            $GLOBALS['rpcLogFaults'] = false;
        }
    }

    public function testAUrlWithABackslashAndAQuoteIsChangedInItsOwnBytes()
    {
        $url = 'http://fixture.invalid/TEST.\\a"b/announce';
        $settings = rRetrackers::load(false);
        $this->assertTrue($settings->set('suppress=1&tosuppress=test.') && $settings->set('suppress=0'));
        $this->startDaemon([[0], self::snapshot([[self::HASH, $url . ' ', '1']]), self::snapshot([[0, $url]]), ['']]);
        $failure = 'unset';
        $this->assertTrue(RetrackersSuppression::apply($settings, false, $failure));
        $this->assertSame(null, $failure);
        $this->assertSame(
            self::write($url . ' ', '0', '"t.enable="', '', $url),
            self::params($this->daemon->bodies()[3]),
            'the marker and the URL read are compared and switched in the daemon\'s bytes',
        );
    }

    public function testMiscountedOwnershipNeverEnablesADuplicate()
    {
        $daemon = $this->startDaemon([[0], self::snapshot([[self::HASH, self::MANAGED . ' ', '1']]),
            self::snapshot([[0, self::MANAGED], [0, self::MANAGED]]), ['']]);
        $this->assertTrue(RetrackersSuppression::apply(new rRetrackers()));
        $write = self::params($daemon->bodies()[3]);
        $this->assertSame(
            'cat=(d.custom.set,' . self::MARKER . ',""),(d.custom.set,' . self::CHECK . ',"")',
            $write[2],
            'ownership is dropped, nothing enabled',
        );
    }

    public function testManualReenableMakesPreviouslyOwnedDuplicatesAmbiguous()
    {
        $daemon = $this->startDaemon([self::METHODS, [], [0], self::snapshot([[self::HASH, str_repeat(self::MANAGED . ' ', 2), '1']]),
            self::snapshot([[0, self::MANAGED], [1, self::MANAGED]]), ['']]);
        $failure = null;
        $this->assertTrue(!RetrackersSuppression::apply(self::settings(['test.+']), false, $failure));
        $this->assertSame('suppression-ownership-ambiguous', $failure);
        $this->assertSame('cat=(d.custom.set,' . self::MARKER . ',""),(d.custom.set,' . self::CHECK . ',"")', self::params($daemon->bodies()[5])[2]);
        $this->assertSame(6, count($daemon->bodies()), 'a download left ambiguous is not checked');
        $this->assertSame(self::ambiguous(), self::logLines());
    }

    public function testAnEnabledCopyBesideADisabledOneIsAmbiguousWhenSuppressionDoesNotOwnBoth()
    {
        // A copy disabled by hand, or one added beside a copy suppression
        // disabled: no copy is switched and the download is not checked, so
        // the next page load reads and reports it again.
        foreach (['', self::MANAGED . ' '] as $saved) {
            $replies = [self::METHODS, [], [0], self::snapshot([[self::HASH, $saved, '1']]),
                self::snapshot([[0, self::MANAGED], [1, self::MANAGED]])];
            // A marker to drop costs a write; the last reply would answer a check mark.
            $daemon = $this->startDaemon(array_merge($replies, $saved === '' ? [] : [['']], [[0]]));
            $failure = null;
            $this->assertTrue(
                !RetrackersSuppression::apply(self::settings(['test.+']), false, $failure),
                'the pass fails, marker ' . var_export($saved, true),
            );
            $this->assertSame('suppression-ownership-ambiguous', $failure);
            $calls = ['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall', 't.multicall'];
            if ($saved !== '') {
                $calls[] = 'branch';
                $this->assertSame(
                    'cat=(d.custom.set,' . self::MARKER . ',""),(d.custom.set,' . self::CHECK . ',"")',
                    self::params($daemon->bodies()[5])[2],
                    'a miscounted ownership is dropped and nothing is switched',
                );
            }
            $this->assertSame($calls, $daemon->calls(), 'the download is not checked: ' . $saved);
            $this->assertSame(self::ambiguous(), self::logLines());
            $daemon->stop();
            unlink($this->base . '/app.log');
        }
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
        $this->assertSame(
            'retrackers: suppression-state-unreadable: ' . self::HASH . '; d.custom ' . self::MARKER
                . " is not a list of tracker URLs; suppression changes nothing on this download until that key is cleared\n"
                . "retrackers: suppression-reconcile-incomplete; suppression refresh incomplete; next refresh will retry\n",
            self::logLines(),
        );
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
        $this->assertSame(
            'retrackers: suppression-state-changed: ' . self::HASH . "; the next refresh retries this download\n"
                . "retrackers: suppression-reconcile-incomplete; suppression refresh incomplete; next refresh will retry\n",
            self::logLines(),
        );
        $this->assertTrue(rRetrackers::load(false)->hasSuppressionSettings());
        $this->assertTrue(RetrackersSuppression::apply($settings, true));
        $this->assertTrue(!rRetrackers::load(false)->hasSuppressionSettings(), 'successful teardown clears an Off retry');
    }

    public function testOffStaysPendingWhileAWorkerIsParked()
    {
        $settings = rRetrackers::load(false);
        $this->assertTrue($settings->set('suppress=1&tosuppress=test.%2B') && $settings->set('suppress=0'));
        // The daemon starts first: a child started later would inherit the lock.
        $this->startDaemon([[0], self::snapshot([]), [0], self::snapshot([])]);
        $parked = fopen($this->base . '/settings/retrackers-parked.lock', 'x+');
        $this->assertTrue(flock($parked, LOCK_SH | LOCK_NB));
        try {
            $failure = 'unset';
            $started = microtime(true);
            $this->assertTrue(RetrackersSuppression::apply($settings, false, $failure));
            $took = microtime(true) - $started;
            $this->assertTrue($took < 0.5, 'a parked worker keeps the parked lock, which is tried once: ' . $took);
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
        $trackers = self::snapshot([[1, self::MANAGED]]);
        $read = array_merge($calls, ['t.multicall']);
        $active = array_merge($look, [$changed, $trackers]);
        $daemon = $this->startDaemon(array_merge($look, [$steady], $active, $active, $active, [[''], [0]]));
        $worker = fopen($this->base . '/settings/retrackers-suppression.lock', 'c+');
        $failure = 'unset';
        try {
            $this->assertTrue(flock($worker, LOCK_SH | LOCK_NB));
            $this->assertTrue(RetrackersSuppression::refresh(false, $failure));
            $this->assertSame(null, $failure);
            $this->assertSame($calls, $daemon->calls(), 'a steady session needs no exclusive lock');
            $checked = 'equal=' . self::q('d.custom=' . self::CHECK) . ',' . self::q('cat=' . self::q('1'));
            $this->assertSame(
                'branch=' . self::q($checked) . ',cat=,' . self::q(self::changes('"test.+"')),
                self::params($daemon->bodies()[3])[3],
                'a page load looks only at downloads not checked yet',
            );
            $this->assertSame(
                RetrackersSuppression::insertAction(self::MARKER, ['test.+'], self::CHECK, '1'),
                self::params($daemon->bodies()[2])[2],
                'the hook checks new downloads under the number the save stored',
            );
            $started = microtime(true);
            $this->assertTrue(RetrackersSuppression::refresh(false, $failure));
            $took = microtime(true) - $started;
            $this->assertTrue($took < 0.5, 'a page load tries the exclusive lock once: ' . $took);
            $this->assertSame(null, $failure, 'work found beside a worker waits for the next page load');
            $this->assertSame(array_merge($calls, $read), $daemon->calls());
            $started = microtime(true);
            $this->assertTrue(!RetrackersSuppression::refresh(true, $failure), 'plugin teardown needs the downloads now');
            $took = microtime(true) - $started;
            $this->assertTrue($took >= 0.3, 'and keeps trying the lock for about a second: ' . $took);
            $this->assertSame('suppression-lock-busy', $failure);
            $this->assertTrue(flock($worker, LOCK_EX | LOCK_NB));
            $started = microtime(true);
            $this->assertTrue(RetrackersSuppression::refresh(false, $failure), 'another apply does the work itself');
            $took = microtime(true) - $started;
            $this->assertTrue($took < 0.5, 'a page load tries the shared lock once: ' . $took);
            $this->assertSame(null, $failure);
            $this->assertSame(9, count($daemon->calls()));
        } finally {
            fclose($worker);
        }
        $this->assertTrue(RetrackersSuppression::refresh(false, $failure));
        $this->assertSame(null, $failure);
        $this->assertSame(array_merge($calls, $read, $read, $read, ['branch', 'd.custom.set']), $daemon->calls());
        $this->assertSame(self::write('', '1', '"t.disable="', self::MANAGED . ' '), self::params($daemon->bodies()[19]));
        $this->assertSame(self::marks([self::HASH], '1'), self::params($daemon->bodies()[20]));
    }

    public function testRepeatedPageLoadsReportUnchangedAmbiguityWithoutAnotherPass()
    {
        $this->assertTrue(rRetrackers::load(false)->set('suppress=1&tosuppress=test.%2B'));
        $look = [self::METHODS, [], [0], self::snapshot([[self::HASH, '', '1']])];
        $mixed = self::snapshot([[0, self::MANAGED], [1, self::MANAGED]]);
        $disabled = self::snapshot([[0, self::MANAGED], [0, self::MANAGED]]);
        $daemon = $this->startDaemon(array_merge($look, [$mixed], $look, [$mixed], $look, [$disabled], $look, [$disabled, [0]]));
        $read = ['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall', 't.multicall'];
        $calls = [];
        foreach ([1, 2] as $page) {
            $this->assertSame(false, RetrackersSuppression::refresh(false, $failure), 'page ' . $page . ' reports the mixed flags');
            $this->assertSame('suppression-ownership-ambiguous', $failure);
            $calls = array_merge($calls, $read);
            $this->assertSame($calls, $daemon->calls(), 'page ' . $page . ' reads the session and trackers once');
        }
        $this->assertSame(str_repeat(self::ambiguous(), 2), self::logLines());
        $this->assertTrue(RetrackersSuppression::refresh(false, $failure), 'all copies disabled by hand clears the notice');
        $this->assertSame(null, $failure);
        $this->assertSame(array_merge($calls, $read, $read, ['d.custom.set']), $daemon->calls());
        $this->assertSame(self::marks([self::HASH], '1'), self::params($daemon->bodies()[20]));
    }

    public function testLegacyDaemonStillReportsTheMixedCopies()
    {
        $this->assertTrue(rRetrackers::load(false)->set('suppress=1&tosuppress=test.%2B'));
        $pass = [['system.listMethods'], [0], self::snapshot([[self::HASH, '', '1']]),
            self::snapshot([[0, self::MANAGED], [1, self::MANAGED]])];
        $daemon = $this->startDaemon(array_merge($pass, $pass));
        $this->assertSame(false, RetrackersSuppression::apply(rRetrackers::load(false), false, $failure));
        $this->assertSame('suppression-ownership-ambiguous', $failure, 'saving reports the mixed copies');
        $this->assertSame(false, RetrackersSuppression::refresh(false, $failure));
        $this->assertSame('suppression-ownership-ambiguous', $failure, 'a page load reports the mixed copies');
        $calls = ['system.listMethods', 'system.method.set_key', 'd.multicall', 't.multicall'];
        $this->assertSame(array_merge($calls, $calls), $daemon->calls());
        $this->assertSame(str_repeat(
            "retrackers: suppression-insert-unsupported; automatic suppression on new downloads unavailable\n" . self::ambiguous(),
            2,
        ), self::logLines());
    }

    public function testPageLoadHasWorkWhenAnotherDownloadNeedsChecking()
    {
        $this->assertTrue(rRetrackers::load(false)->set('suppress=1&tosuppress=test.%2B'));
        $look = [self::METHODS, [], [0], self::snapshot([[self::HASH, '', '1'], [self::OTHER, '', '0']])];
        $mixed = self::snapshot([[0, self::MANAGED], [1, self::MANAGED]]);
        $daemon = $this->startDaemon(array_merge($look, $look, [$mixed, [0]]));
        $this->assertSame(false, RetrackersSuppression::refresh(false, $failure));
        $this->assertSame('suppression-ownership-ambiguous', $failure);
        $read = ['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall'];
        $this->assertSame(array_merge($read, $read, ['t.multicall', 'd.custom.set']), $daemon->calls());
        $this->assertSame(self::marks([self::OTHER], '1'), self::params($daemon->bodies()[9]));
        $this->assertSame(self::ambiguous(), self::logLines());
    }

    public function testPageLoadLogsMixedCopiesOnceWhenSameBatchAlsoNeedsWrite()
    {
        $this->assertTrue(rRetrackers::load(false)->set('suppress=1&tosuppress=test.%2B'));
        $look = [self::METHODS, [], [0], self::snapshot([[self::HASH, '', '1'], [self::OTHER, '', '1']])];
        $trackers = self::multicall([[[0, self::MANAGED], [1, self::MANAGED]], [[1, self::MANAGED]]]);
        $daemon = $this->startDaemon(array_merge($look, [$trackers], $look, [$trackers, [''], [0]], $look, [$trackers]));
        $this->assertSame(false, RetrackersSuppression::refresh(false, $failure));
        $this->assertSame('suppression-ownership-ambiguous', $failure);
        $read = ['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall', 't.multicall', 't.multicall'];
        $this->assertSame(array_merge($read, $read, ['branch', 'd.custom.set']), $daemon->calls());
        $this->assertSame(self::marks([self::OTHER], '1'), self::params($daemon->bodies()[11]));
        $this->assertSame(self::ambiguous(), self::logLines(), 'look() does not log mixed copies before apply() runs');

        unlink($this->base . '/app.log');
        $worker = fopen($this->base . '/settings/retrackers-suppression.lock', 'c+');
        try {
            $this->assertTrue(flock($worker, LOCK_SH | LOCK_NB));
            $this->assertSame(true, RetrackersSuppression::refresh(false, $failure));
            $this->assertSame(null, $failure, 'work left to the next page load does not surface ambiguity early');
            $this->assertSame('', self::logLines(), 'and does not log ambiguity while apply() waits for the lock');
        } finally {
            fclose($worker);
        }
    }

    public function testPageLoadReportsAReadFailureEvenWithAnAmbiguousDownload()
    {
        $this->assertTrue(rRetrackers::load(false)->set('suppress=1&tosuppress=test.%2B'));
        $look = [self::METHODS, [], [0], self::snapshot([[self::HASH, '', '1'], [self::OTHER, '', '1']])];
        $refused = self::multicallWithFault(-501, 'refused', [[[0, self::MANAGED], [1, self::MANAGED]]]);
        $daemon = $this->startDaemon(array_merge($look, [$refused, [self::HASH]], $look, [$refused, [self::HASH]]));
        $this->assertSame(false, RetrackersSuppression::refresh(false, $failure));
        $this->assertSame('suppression-reconcile-incomplete', $failure);
        $read = ['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall', 't.multicall', 't.multicall', 'd.hash'];
        $this->assertSame(array_merge($read, $read), $daemon->calls());
        $log = self::logLines();
        $this->assertTrue(strpos($log, 'retrackers: suppression-read-failed: ' . self::HASH) !== false);
        $this->assertTrue(strpos($log, 'retrackers: suppression-ownership-ambiguous: ' . self::OTHER) !== false);
    }

    public function testAmbiguityHasAnActionableNoticeWithoutDownloadDetails()
    {
        $failure = 'suppression-ownership-ambiguous';
        $this->assertSame(
            'thePlugins.get("retrackers").showError("theUILang.retrackersSuppressAmbiguous");',
            RetrackersSuppression::errorNotice($failure, true),
        );
        $this->assertSame(
            "noty(theUILang.retrackersSuppressAmbiguous, 'error');",
            RetrackersSuppression::errorNotice($failure),
        );
        $this->assertSame(
            'thePlugins.get("retrackers").showError("theUILang.retrackersSuppressFailed", "suppression-reconcile-incomplete");',
            RetrackersSuppression::errorNotice('suppression-reconcile-incomplete', true),
        );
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

        $daemon = $this->startDaemon([['system.listMethods'], [0], self::snapshot([[self::HASH, '', '1']]),
            self::snapshot([[1, self::MANAGED]])]);
        $worker = fopen($this->base . '/settings/retrackers-suppression.lock', 'c+');
        try {
            $this->assertTrue(flock($worker, LOCK_SH | LOCK_NB));
            $this->assertTrue(!RetrackersSuppression::refresh(false, $failure));
        } finally {
            fclose($worker);
        }
        $this->assertSame('suppression-insert-unsupported', $failure, 'work left to the next page load keeps the notice');
        $this->assertSame(['system.listMethods', 'system.method.set_key', 'd.multicall', 't.multicall'], $daemon->calls());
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
        $log = self::logLines();
        $this->assertTrue(
            strpos($log, 'retrackers: tosuppress: invalid-patterns;') !== false,
            'invalid stored patterns are logged: ' . $log,
        );
        $this->assertTrue(
            strpos($log, 'retrackers: suppression-hook-install-failed;') !== false,
            'hook installation failure is logged: ' . $log,
        );
        $this->assertTrue(
            strpos($log, 'retrackers: settings-store-failed;') !== false,
            'pending Off clear failure is logged: ' . $log,
        );

        unlink($this->base . '/app.log');
        $this->startDaemon([[0], FakeRtorrentDaemon::fault('list failed')]);
        $this->assertTrue(!RetrackersSuppression::apply(new rRetrackers(), true, $failure));
        $this->assertSame('suppression-reconcile-incomplete', $failure);
        $this->assertSame(
            "retrackers: suppression-reconcile-incomplete; suppression refresh incomplete; next refresh will retry\n",
            self::logLines(),
            'an incomplete apply pass logs suppression-reconcile-incomplete where the failure is classified',
        );
    }

    public function testSeveralUrlsAndDuplicateCopiesChangeInOneCommand()
    {
        $second = 'http://second.test.invalid/announce';
        $daemon = $this->startDaemon([
            self::METHODS, [], [0],
            self::snapshot([[self::HASH, '', '1']]),
            self::snapshot([[1, self::MANAGED], [1, $second], [1, self::MANAGED]]),
            [''], [0],
        ]);
        $failure = null;
        $this->assertTrue(RetrackersSuppression::apply(self::settings(['fixture.invalid', 'second.test']), false, $failure));
        $this->assertSame(null, $failure);
        $params = self::params($daemon->bodies()[5]);
        $this->assertSame(self::HASH, $params[0]);
        $expectedMarker = self::MANAGED . ' ' . self::MANAGED . ' ' . $second . ' ';
        $guardFor = static function ($url, $flags) {
            $eq = 'equal="t.url=",' . self::q('cat=' . self::q($url));
            return(self::q('equal=' . self::q('cat=(t.multicall,,'
                . self::q('branch=' . self::q($eq) . ',t.is_enabled=,cat=') . ')')
                . ',' . self::q('cat=' . self::q($flags))));
        };
        $this->assertTrue(
            strpos($params[1], $guardFor(self::MANAGED, '11')) !== false
                && strpos($params[1], $guardFor($second, '1')) !== false,
            'the guard checks multiplicity for both URLs: ' . $params[1],
        );
        $this->assertTrue(
            strpos($params[2], self::q($expectedMarker)) !== false
                && strpos($params[2], self::MANAGED) !== false
                && strpos($params[2], $second) !== false,
            'each duplicate copy is recorded in the ownership marker: ' . $params[2],
        );
    }

    public function testOffEnablesBothOwnedCopiesWhenOneWasEnabledByHand()
    {
        $owned = self::MANAGED . ' ' . self::MANAGED . ' ';
        $daemon = $this->startDaemon([
            [0],
            self::snapshot([[self::HASH, $owned, '1']]),
            self::snapshot([[1, self::MANAGED], [0, self::MANAGED]]),
            [''],
        ]);
        $failure = null;
        $this->assertTrue(RetrackersSuppression::apply(new rRetrackers(), false, $failure));
        $this->assertSame(null, $failure);
        $this->assertSame(
            self::write($owned, '10', '"t.enable="', ''),
            self::params($daemon->bodies()[3]),
            'Off enables both owned copies even when one was enabled manually',
        );
        $this->assertSame('', self::logLines());
    }

    public function testDuplicatesOwnedTogetherAreEnabledTogether()
    {
        $owned = self::MANAGED . ' ' . self::MANAGED . ' ';
        $daemon = $this->startDaemon([
            [0],
            self::snapshot([[self::HASH, $owned, '1']]),
            self::snapshot([[0, self::MANAGED], [0, self::MANAGED]]),
            [''],
        ]);
        $failure = null;
        $this->assertTrue(RetrackersSuppression::apply(new rRetrackers(), false, $failure));
        $this->assertSame(null, $failure);
        $this->assertSame(
            self::write($owned, '00', '"t.enable="', ''),
            self::params($daemon->bodies()[3]),
            'Off enables duplicate owned copies together and clears the marker',
        );
        $this->assertSame('', self::logLines());
    }

    public function testAlreadyDisabledOwnedDuplicatesKeepEveryCopyInTheMarker()
    {
        $owned = self::MANAGED . ' ' . self::MANAGED . ' ';
        $daemon = $this->startDaemon([
            self::METHODS, [], [0],
            self::snapshot([[self::HASH, $owned, '1']]),
            self::snapshot([[0, self::MANAGED], [0, self::MANAGED]]),
            [0],
        ]);
        $failure = null;
        $this->assertTrue(RetrackersSuppression::apply(self::settings(['fixture.invalid']), false, $failure));
        $this->assertSame(null, $failure);
        $this->assertSame(
            ['system.listMethods', 'method.list_keys', 'system.method.set_key', 'd.multicall', 't.multicall', 'd.custom.set'],
            $daemon->calls(),
            'already-disabled owned duplicates need no tracker or marker rewrite',
        );
        $this->assertSame(self::marks([self::HASH]), self::params($daemon->bodies()[5]));
        $this->daemon->stop();
        $this->daemon = null;

        $second = 'http://second.test.invalid/announce';
        $daemon = $this->startDaemon([
            self::METHODS, [], [0],
            self::snapshot([[self::HASH, $owned, '1']]),
            self::snapshot([[0, self::MANAGED], [0, self::MANAGED], [1, $second]]),
            [''], [0],
        ]);
        $this->assertTrue(RetrackersSuppression::apply(self::settings(['fixture.invalid', 'second.test']), false, $failure));
        $this->assertSame(null, $failure);
        $params = self::params($daemon->bodies()[5]);
        $expectedMarker = self::MANAGED . ' ' . self::MANAGED . ' ' . $second . ' ';
        $this->assertTrue(
            strpos($params[2], '(d.custom.set,' . self::MARKER . ',' . self::q($expectedMarker) . ')') !== false,
            'every already-disabled owned duplicate copy is preserved in the saved marker: ' . $params[2],
        );
    }

    public function testMissingExclusionsCommandIsCreatedAndSetupFailureIsClassified()
    {
        $daemon = $this->startDaemon([
            self::METHODS,
            FakeRtorrentDaemon::fault('missing'),
            [0],
            [0],
            self::snapshot([]),
        ]);
        $failure = null;
        $this->assertTrue(RetrackersSuppression::apply(self::settings(['fixture.invalid']), false, $failure));
        $this->assertSame(null, $failure);
        $this->assertSame(
            ['system.listMethods', 'method.list_keys', 'method.insert', 'system.method.set_key', 'd.multicall'],
            $daemon->calls(),
            'missing exclusions command is created via method.insert',
        );
        $this->assertSame(
            ['', 'retrackers.suppression.exclusions', 'multi|private'],
            self::params($daemon->bodies()[2]),
            'method.insert registers the exclusions multi|private command',
        );
        $this->daemon->stop();
        $this->daemon = null;

        $this->startDaemon([
            self::METHODS,
            FakeRtorrentDaemon::fault('missing'),
            FakeRtorrentDaemon::fault('insert failed'),
            [0],
            self::snapshot([]),
        ]);
        $this->assertTrue(!RetrackersSuppression::apply(self::settings(['fixture.invalid']), false, $failure));
        $this->assertSame('suppression-insert-setup-failed', $failure);
        $this->assertTrue(
            strpos(self::logLines(), 'retrackers: suppression-insert-setup-failed;') !== false,
            'exclusions setup failure is logged',
        );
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
        $this->assertSame(
            str_repeat("retrackers: suppression-reconcile-incomplete; suppression refresh incomplete; next refresh will retry\n", 5),
            self::logLines(),
            'each malformed daemon reply logs only the classified incomplete reconcile, never tracker URLs',
        );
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
            self::snapshot([[1, self::MANAGED]]), [''], [0]]);
        $failure = null;
        $this->assertTrue(!RetrackersSuppression::apply(self::settings(['test.+']), false, $failure));
        $this->assertSame('suppression-insert-unsupported', $failure);
        $this->assertSame(['system.listMethods', 'system.method.set_key', 'd.multicall', 't.multicall', 'branch', 'd.custom.set'], $daemon->calls());
        $this->assertSame(['event.download.inserted_new', 'retrackers_suppress'], self::params($daemon->bodies()[1]));
        // equal and cat, unlike the string commands, are on the legacy daemon too.
        $checked = 'equal=' . self::q('d.custom=' . self::CHECK) . ',' . self::q('cat=' . self::q('7'));
        $this->assertSame(
            ['main', 'd.get_hash=', 'd.get_custom=' . self::q(self::MARKER), 'branch=' . self::q($checked) . ',cat=,"cat=1"'],
            self::params($daemon->bodies()[2]),
            'every download not checked yet is read',
        );
        $this->assertSame(self::write('', '1', '"t.disable="', self::MANAGED . ' '), self::params($daemon->bodies()[4]));
        $this->assertSame(self::marks([self::HASH]), self::params($daemon->bodies()[5]));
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
            $started = microtime(true);
            $this->assertTrue(!RetrackersSuppression::withLock($callback, true, $failure));
            $this->assertSame('suppression-lock-busy', $failure);
            $this->assertTrue(microtime(true) - $started < RETRACKERS_RELOAD_LOCK_WAIT, 'the default wait is shorter than a worker\'s');
            $this->assertSame($log, file_get_contents($this->base . '/app.log'));
            $this->assertSame('ran', RetrackersSuppression::withLock(static function () {
                return('ran');
            }, false, $failure, 'settings'), 'settings POSTs do not wait on the suppression lock');
            $this->assertSame(null, $failure);
        } finally {
            fclose($lock);
        }
    }

    public function testAFormThatChangesThePatternsInEffectRaisesTheCheck()
    {
        // A profile stored without the check, as before this version.
        file_put_contents(
            $this->base . '/settings/retrackers.dat',
            'O:11:"rRetrackers":2:{s:8:"suppress";i:1;s:10:"tosuppress";a:1:{i:0;s:5:"test.";}}',
        );
        $settings = rRetrackers::load(false);
        $this->assertSame([0, ['test.']], [$settings->suppressCheck, $settings->suppressionPatterns()]);
        $this->assertTrue($settings->set('dont_private=0&suppress=1&tosuppress=test.'));
        $this->assertSame(0, rRetrackers::load(false)->suppressCheck, 'the patterns in effect are the same');
        $stale = rRetrackers::load(false);
        $this->assertTrue($settings->set('suppress=0&tosuppress=test.') && $settings->set('suppress=1&tosuppress=test.'));
        $this->assertSame(2, rRetrackers::load(false)->suppressCheck, 'Off and On each raise it');
        $failure = null;
        $this->assertTrue(!$stale->set('dont_private=1&suppress=1&tosuppress=test.', $failure));
        $this->assertSame('settings-store-failed', $failure, 'a stale form cannot take the check back');
        $this->assertSame(2, rRetrackers::load(false)->suppressCheck);
        $keyLock = $this->base . '/settings/retrackers.dat.lock';
        unlink($keyLock);
        mkdir($keyLock);
        try {
            $this->assertTrue(!$settings->set('suppress=0', $failure));
        } finally {
            rmdir($keyLock);
        }
        $this->assertSame(2, $settings->suppressCheck, 'a form that is not stored raises nothing');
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
        $started = microtime(true);
        $cpu = self::cpu();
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
        $waited = microtime(true) - $started;
        $this->assertTrue(
            $waited >= RETRACKERS_RELOAD_LOCK_WAIT && $waited < RETRACKERS_RELOAD_LOCK_WAIT + 3,
            'the worker waits RETRACKERS_RELOAD_LOCK_WAIT seconds: ' . $waited,
        );
        $this->assertTrue(self::cpu() - $cpu < 0.5, 'asleep between its tries');
    }

    public function testAWorkerWaitsForAPolicyChangeThatHoldsTheLockLonger()
    {
        $path = $this->base . '/settings/retrackers-suppression.lock';
        // Longer than a page load waits, shorter than a worker does.
        $holder = proc_open(array_merge([PHP_BINARY], PhpProcess::sameIni(), ['-r',
            '$lock = fopen($argv[1], "c"); flock($lock, LOCK_EX); echo "held\n"; usleep(2500000);', $path]), [1 => ['pipe', 'w']], $pipes);
        try {
            $this->assertSame("held\n", fgets($pipes[1]), 'the holder took the lock');
            $started = microtime(true);
            $result = RetrackersSuppression::runWorker(function () {
                return('ran');
            }, function ($reason) {
                throw new LogicException('cancelled: ' . $reason);
            });
            $this->assertSame('ran', $result);
            $this->assertTrue(microtime(true) - $started >= 2, 'the worker waited for the lock');
        } finally {
            fclose($pipes[1]);
            proc_close($holder);
        }
        $this->assertSame('', self::logLines());
    }

    public function testASaveThatWorkersKeepFromTheLockRunsNothing()
    {
        $worker = fopen($this->base . '/settings/retrackers-suppression.lock', 'x+');
        $this->assertTrue(flock($worker, LOCK_SH | LOCK_NB));
        $failure = null;
        $started = microtime(true);
        try {
            $this->assertSame(false, RetrackersSuppression::whileSaving(function () {
                throw new LogicException('a save ran beside a worker');
            }, $failure));
        } finally {
            fclose($worker);
        }
        $waited = microtime(true) - $started;
        $this->assertSame('suppression-lock-busy', $failure);
        $this->assertTrue(
            $waited >= RETRACKERS_SAVE_LOCK_WAIT && $waited < RETRACKERS_SAVE_LOCK_WAIT + 3,
            'the save waits RETRACKERS_SAVE_LOCK_WAIT seconds: ' . $waited,
        );
        $this->assertSame('', self::logLines(), 'workers that keep the lock are no failure to log');
    }

    /** The CPU seconds this process has used. */
    private static function cpu()
    {
        $usage = getrusage();
        return($usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6 + $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6);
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

    // The log of a pass that leaves the copies of a URL in self::HASH as they are.
    private static function ambiguous()
    {
        return('retrackers: suppression-ownership-ambiguous: ' . self::HASH . '; a matching tracker URL has enabled'
            . " and disabled copies, which suppression leaves as they are, so the enabled ones keep announcing;"
            . " the next refresh reads this download again until its copies are all disabled or all enabled."
            . " If all are enabled, suppression disables them and takes ownership."
            . ' To allow this tracker to announce, change the suppression patterns or turn suppression off.'
            . " Removing the duplicate only clears this report, and suppression keeps the remaining copy off.\n");
    }

    private static function settings(array $patterns)
    {
        $settings = new rRetrackers();
        $settings->suppress = 1;
        $settings->tosuppress = $patterns;
        $settings->suppressCheck = self::NUMBER;
        return($settings);
    }

    private static function readMarker()
    {
        return('d.get_custom=' . self::q(self::MARKER));
    }

    // The change column of a download for these quoted needles: 0 when the
    // daemon proves it unchanged, else 1. contains_i, or the flag, rules most
    // trackers out before the whole match.
    private static function changes($needles)
    {
        $match = self::matchText($needles);
        $enabledMatches = 'cat=(t.multicall,,' . self::q('branch=(string.contains_i,(t.url),' . $needles . '),'
            . self::q('branch=' . self::q('and=$t.is_enabled=,' . self::q($match)) . ',cat=1')) . ')';
        $disabledMatches = 'cat=(t.multicall,,' . self::q('branch=$t.is_enabled=,cat=,'
            . self::q('branch=' . self::q($match) . ',' . self::q('cat=$t.url=," "'))) . ')';
        $unchanged = 'and=' . self::q('equal=' . self::q($enabledMatches) . ',' . self::q('cat=""')) . ','
            . self::q('equal=' . self::q(self::readMarker()) . ',' . self::q($disabledMatches));
        return('branch=' . self::q($unchanged) . ',cat=0,cat=1');
    }

    // The parameters of the request that checks these downloads.
    private static function marks(array $hashes, $number = '7')
    {
        if (count($hashes) === 1) {
            return([$hashes[0], self::CHECK, $number]);
        }
        $params = [];
        foreach ($hashes as $hash) {
            $params = array_merge($params, ['d.custom.set', $hash, self::CHECK, $number]);
        }
        return($params);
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

    // The guarded write for one URL: the marker and the flags read, one
    // switch, the new marker, no check mark.
    private static function write($saved, $flags, $switch, $next, $url = self::MANAGED)
    {
        $managed = 'equal="t.url=",' . self::q('cat=' . self::q($url));
        return([
            self::HASH,
            'and=' . self::q('equal=' . self::q('d.custom=' . self::MARKER) . ',' . self::q('cat=' . self::q($saved))) . ','
                . self::q('equal=' . self::q('cat=(t.multicall,,' . self::q('branch=' . self::q($managed) . ',t.is_enabled=,cat=') . ')')
                . ',' . self::q('cat=' . self::q($flags))),
            'cat=(t.multicall,,' . self::q('branch=' . self::q($managed) . ',' . $switch . ',"cat="') . '),(d.custom.set,'
                . self::MARKER . ',' . self::q($next) . '),(d.custom.set,' . self::CHECK . ',"")',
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

    // A system.multicall answer whose first call failed with this fault.
    private static function multicallWithFault($code, $message, array $results)
    {
        return(new FakeRtorrentRawReply('<?xml version="1.0"?><methodResponse><params><param><value><array><data>'
            . '<value><struct><member><name>faultCode</name><value><i4>' . $code . '</i4></value></member>'
            . '<member><name>faultString</name><value><string>' . $message . '</string></value></member></struct></value>'
            . implode('', array_map(function ($result) {
                return(self::value([$result]));
            }, $results)) . '</data></array></value></param></params></methodResponse>'));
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
