<?php

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/../../php/PluginEntryDriver.php');
require_once(__DIR__ . '/../../php/HttprpcListFixture.php');

final class RateLimitsBootReplies
{
    public const TOKEN = 'boot-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private $claimed = false;
    private $bootToken;
    private $restartAfterWrite;

    public function __construct($restartAfterWrite = false, $claimed = false)
    {
        $this->restartAfterWrite = $restartAfterWrite;
        $this->claimed = $claimed;
        if ($claimed) {
            $this->bootToken = self::TOKEN;
        }
    }

    public function __invoke($body, $methods)
    {
        if ($methods === ['rutorrent.rates.restored']) {
            return $this->claimed ? HttprpcRateLimitsTest::scalar(1)
                : FakeRtorrentDaemon::fault("Method 'rutorrent.rates.restored' not defined");
        }
        if ($methods === ['rutorrent.rates.boot']) {
            return $this->bootToken === null ? FakeRtorrentDaemon::fault("Method 'rutorrent.rates.boot' not defined")
                : new FakeRtorrentDirectStringReply($this->bootToken);
        }
        if ($methods === ['system.method.insert'] && strpos($body, 'rutorrent.rates.boot') !== false) {
            if ($this->bootToken !== null) {
                return FakeRtorrentDaemon::fault('Invalid key.');
            }
            preg_match('/<string>(boot-[0-9a-f]{32})<\/string>/', $body, $match);
            $this->bootToken = $match[1] ?? null;
            return HttprpcRateLimitsTest::scalar(0);
        }
        if ($methods === ['branch'] && strpos($body, 'rutorrent.rates.restored,value|const,1') !== false) {
            if (strpos($body, 'equal=') !== false) {
                if ($this->bootToken === null) {
                    return FakeRtorrentDaemon::fault('Command "rutorrent.rates.boot" does not exist.');
                }
                if (strpos($body, 'cat=' . $this->bootToken) === false) {
                    return new FakeRtorrentDirectStringReply('boot-changed');
                }
            }
            if ($this->claimed) {
                return FakeRtorrentDaemon::fault('Invalid key.');
            }
            $this->claimed = true;
            return new FakeRtorrentDirectStringReply('restored');
        }
        if ($methods === ['branch']) {
            return new FakeRtorrentDirectStringReply('restored');
        }
        if ($methods === ['get_download_rate']) {
            return HttprpcRateLimitsTest::scalar(7168);
        }
        if ($methods === ['get_download_rate', 'rutorrent.rates.boot']) {
            $witness = $this->bootToken === null
                ? ['faultCode' => -500, 'faultString' => "Method 'rutorrent.rates.boot' not defined"]
                : [$this->bootToken];
            return new FakeRtorrentRawReply(HttprpcListFixture::body([[7168], $witness]));
        }
        if ($this->restartAfterWrite && $methods === ['set_download_rate']) {
            $this->claimed = false;
            $this->bootToken = is_string($this->restartAfterWrite) ? $this->restartAfterWrite : null;
            $this->restartAfterWrite = false;
        }
        return HttprpcRateLimitsTest::scalar(0);
    }
}

class HttprpcRateLimitsTest extends TestCase
{
    private $base;
    private $daemon;

    public function setUp()
    {
        $this->base = sys_get_temp_dir() . '/rl-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/profile/settings', 0700, true);
    }

    public function tearDown()
    {
        if ($this->daemon !== null) {
            $this->daemon->stop();
        }
        PluginEntryDriver::removeTree($this->base);
    }

    public function testMenuAndSettingsShareTheLatestSavedRatesIncludingZero()
    {
        $zero = self::scalar(0);
        $marked = self::scalar(1);
        $this->start([$marked, $zero, $marked, $zero, $zero, $marked, $zero, $zero]);
        $this->assertSame('["0"]', $this->submit('mode=setul&s=100352'), 'The menu successfully sets upload.');
        $this->assertSame('["0"]', $this->submit('mode=setdl&s=51200'), 'The menu successfully sets download.');
        $this->assertSame('["0"]', $this->submit('mode=setsettings&s=supload_rate&v=0'), 'Settings accepts unlimited.');
        $rates = $this->saved();
        $this->assertSame('51200', $rates['download_rate'] ?? null, 'Settings preserves download.');
        $this->assertSame('0', $rates['upload_rate'] ?? null, 'Settings replaces the upload rate with zero.');
    }

    public function testRefusedWriteLeavesTheSavedRateAlone()
    {
        $this->start([self::scalar(1), self::scalar(0), self::scalar(1), FakeRtorrentDaemon::fault('fixture-refusal')]);
        $this->submit('mode=setul&s=1024');
        $this->submit('mode=setul&s=2048');
        $this->assertSame('1024', $this->saved()['upload_rate'] ?? null, 'The refused rate is never saved.');
        $this->assertTrue($this->logContains('write-rpc-refused'), 'The refusal is classified.');
    }

    public function testStartupClaimsOnceAndUsesTheSavedRates()
    {
        $marker = 'rutorrent.rates.restored';
        $this->start(new RateLimitsBootReplies());
        $this->seed(['download_rate' => '51200']);
        $this->restore(true, false);
        $this->restore(true, false);
        $this->assertSame([$marker, 'branch', $marker], $this->daemon->calls(), 'Only the first initialization applies the rate.');
        $body = $this->daemon->bodies()[1] ?? '';
        $claim = strpos($body, 'rutorrent.rates.restored,value|const,1');
        $setter = strpos($body, 'set_download_rate=51200');
        $this->assertTrue($claim !== false && $setter !== false && $claim < $setter, 'The atomic callback claims the boot before changing speed.');
        $this->assertTrue($this->logContains('startup-restored'), 'Restoration is classified.');
        $this->assertTrue(!$this->logContains('startup-marker-unknown'), 'A second initializer recognizes the marker.');
    }

    public function testSchedulerRetainsAuthorityAndThePriorPreference()
    {
        $marker = 'rutorrent.rates.restored';
        $this->start([FakeRtorrentDaemon::fault("Method '" . $marker . "' not defined"), self::scalar('restored')]);
        $this->seed(['download_rate' => '51200']);
        $this->restore(true, true);
        $this->assertSame([$marker, 'branch'], $this->daemon->calls(), 'The marker still covers this daemon.');
        $this->assertTrue(strpos($this->daemon->bodies()[1] ?? '', 'set_download_rate') === false, 'Startup leaves the scheduling limit alone.');
        $this->assertSame('51200', $this->saved()['download_rate'] ?? null, 'Scheduler does not replace the preference.');
        $this->assertTrue($this->logContains('startup-scheduler-active'), 'The decision to defer to the scheduler is classified.');
    }

    public function testBootWithoutPreferencesPreservesRcAndDoesNotReapplyLaterOnPageLoad()
    {
        $marker = 'rutorrent.rates.restored';
        $this->start(new RateLimitsBootReplies());
        $this->restore(true, false);
        $this->assertSame([], $this->daemon->calls(), 'A profile with no saved rates leaves the rc and the boot claim untouched.');
        $this->submit('mode=setdl&s=51200');
        $this->restore(true, false);
        $expected = [$marker, 'rutorrent.rates.boot', 'system.method.insert', 'set_download_rate', 'branch', $marker];
        $this->assertSame($expected, $this->daemon->calls(), 'A later page load cannot reapply a rate within this boot.');
        $this->restore(false, false);
        $this->assertSame($expected, $this->daemon->calls(), 'No extra RPCs follow an unavailable daemon.');
        $this->assertTrue($this->logContains('startup-daemon-unavailable'), 'The failed startup is visible.');
    }

    public function testAWriteInAClaimedBootDoesNotReportAnUnknownMarker()
    {
        $this->start([self::scalar(1), self::scalar(0)]);
        $this->submit('mode=setdl&s=2048');
        $this->assertSame(['rutorrent.rates.restored', 'set_download_rate'], $this->daemon->calls(), 'A claimed boot needs no token probe.');
        $this->assertTrue(!$this->logContains('write-marker-unknown'), 'The existing boot marker is a normal outcome.');
    }

    public function testTheWinnerOfABootTokenRaceProvidesTheWriteWitness()
    {
        $token = 'boot-' . str_repeat('a', 32);
        $this->start([FakeRtorrentDaemon::fault("Method 'rutorrent.rates.restored' not defined"),
            FakeRtorrentDaemon::fault("Method 'rutorrent.rates.boot' not defined"),
            FakeRtorrentDaemon::fault('Invalid key.'), self::scalar($token), self::scalar(0), self::scalar('restored')]);
        $this->assertSame('["0"]', $this->submit('mode=setdl&s=2048'), 'A concurrent witness insert does not affect the write.');
        $this->assertSame(['rutorrent.rates.restored', 'rutorrent.rates.boot', 'system.method.insert',
            'rutorrent.rates.boot', 'set_download_rate', 'branch'], $this->daemon->calls(), 'The existing token is read after the concurrent insert.');
        $this->assertTrue(strpos($this->daemon->bodies()[5] ?? '', $token) !== false, 'The marker claim uses the winning token.');
    }

    public function testAMalformedBootTokenCannotWitnessTheWrite()
    {
        $this->start([FakeRtorrentDaemon::fault("Method 'rutorrent.rates.restored' not defined"),
            self::scalar('invalid-boot-token'), self::scalar(0)]);
        $this->assertSame('["0"]', $this->submit('mode=setdl&s=2048'), 'The setter remains available when the witness is invalid.');
        $this->assertSame(['rutorrent.rates.restored', 'rutorrent.rates.boot', 'set_download_rate'], $this->daemon->calls(), 'A malformed token cannot authorize a claim.');
        $this->assertTrue($this->logContains('write-marker-unknown'), 'The unusable boot witness is visible.');
    }

    public function testAWriterDoesNotLogAConfirmedConcurrentBootClaimAsARefusal()
    {
        $token = 'boot-' . str_repeat('a', 32);
        $this->start([FakeRtorrentDaemon::fault("Method 'rutorrent.rates.restored' not defined"),
            self::scalar($token), self::scalar(0), FakeRtorrentDaemon::fault('Invalid key.'), self::scalar(1)]);
        $this->assertSame('["0"]', $this->submit('mode=setdl&s=2048'), 'The setter result survives a concurrent claim.');
        $this->assertSame('2048', $this->saved()['download_rate'] ?? null, 'The confirmed preference is stored.');
        $this->assertTrue(!$this->logContains('write-marker-claimed-elsewhere'), 'The expected race does not turn a successful write into a warning.');
        $this->assertTrue(!$this->logContains('write-marker-rpc-refused'), 'The daemon marker confirms a successful claim elsewhere.');
    }

    public function testAWriteAcknowledgedByThePreviousDaemonCannotClaimTheNewBoot()
    {
        foreach ([true, 'boot-' . str_repeat('a', 32)] as $replacementBoot) {
            $this->start(new RateLimitsBootReplies($replacementBoot));
            $this->assertSame('["0"]', $this->submit('mode=setdl&s=51200'), 'The acknowledged write keeps its normal response.');
            $this->assertSame('51200', $this->saved()['download_rate'] ?? null, 'The acknowledged preference survives the restart.');
            $this->restore(true, false);
            $this->assertTrue(strpos(implode("\n", $this->daemon->bodies()), 'set_download_rate=51200') !== false, 'Startup still applies the saved rate to the new daemon.');
            $this->assertTrue($this->logContains('write-marker-boot-changed'), 'The writer reports why it could not claim the boot.');
            $this->assertTrue(!$this->logContains('write-marker-rpc-refused'), 'A restart is diagnosed as a boot change.');
            $this->daemon->stop();
            $this->daemon = null;
            file_put_contents($this->base . '/application.log', '');
        }
    }

    public function testAFailedFirstWriteDoesNotClaimTheBoot()
    {
        $markerMissing = FakeRtorrentDaemon::fault("Method 'rutorrent.rates.restored' not defined");
        $this->start([$markerMissing, FakeRtorrentDaemon::fault("Method 'rutorrent.rates.boot' not defined"),
            self::scalar(0), FakeRtorrentDaemon::fault('fixture-refusal'), $markerMissing, self::scalar('restored')]);
        $this->seed(['download_rate' => '51200'], '/users/admin');
        $this->assertSame('fixture-refusal', $this->submit('mode=setdl&s=2048'), 'The rejected setter still returns the daemon fault.');
        $this->assertSame(null, $this->saved(), 'The request cannot publish an unconfirmed value.');
        $this->restore(true, false, 'admin');
        $this->assertTrue($this->logContains('startup-restored'), 'A failed setter does not reserve the boot for its profile.');
        $this->assertTrue(strpos($this->daemon->bodies()[5] ?? '', 'set_download_rate=51200') !== false, 'The valid preference can still be restored.');
    }

    public function testAnUnknownBootMarkerDoesNotBlockAnExplicitRateWrite()
    {
        $this->start([self::scalar(2), self::scalar(0)]);
        $this->assertSame('["0"]', $this->submit('mode=setdl&s=51200'), 'An unavailable boot witness does not change a successful setter response.');
        $this->assertSame('51200', $this->saved()['download_rate'] ?? null, 'The acknowledged preference is stored.');
        $this->assertTrue($this->logContains('write-marker-unknown'), 'The write reports the unknown boot marker.');
        $this->assertSame(['rutorrent.rates.restored', 'set_download_rate'], $this->daemon->calls(), 'An unknown boot marker does not trigger a claim.');
    }

    public function testAnEmptyUserProfileLeavesTheClaimForTheUserWithSavedLimits()
    {
        $this->start(new RateLimitsBootReplies());
        $this->seed(['download_rate' => '51200'], '/users/admin');
        $this->restore(true, false, 'torrent');
        $this->restore(true, false, 'admin');
        $this->assertSame(['rutorrent.rates.restored', 'branch'], $this->daemon->calls(), 'Only the saved profile tries to claim.');
        $this->assertTrue(strpos($this->daemon->bodies()[1] ?? '', 'set_download_rate=51200') !== false, 'The saved profile restores its rate.');
        $path = $this->base . '/profile/settings/rate-limits-operation.lock';
        $this->assertSame(0666, is_file($path) ? fileperms($path) & 0777 : null, 'The default mask shares the root operation lock across worker UIDs.');
    }

    public function testTheFirstProfileRestoresTheLatestWriteInEachDirection()
    {
        $this->seed(['download_rate' => '2048', 'upload_rate' => '4096'], '/users/alice');
        $missing = FakeRtorrentDaemon::fault("Method 'rutorrent.rates.restored' not defined");
        $this->start([self::scalar(1), self::scalar(0), self::scalar(1), self::scalar(0),
            self::scalar(1), self::scalar(0), $missing, self::scalar('restored')]);
        $this->submit('mode=setdl&s=51200', 'alice');
        $this->submit('mode=setul&s=16384', 'alice');
        $this->submit('mode=setdl&s=20480', 'bob');
        $this->restore(true, false, 'alice');
        $body = $this->daemon->bodies()[7] ?? '';
        $this->assertTrue(strpos($body, 'set_download_rate=20480') !== false, 'The first profile restores the last confirmed download rate.');
        $this->assertTrue(strpos($body, 'set_upload_rate=16384') !== false, 'The last download write leaves the previous upload rate intact.');
        $this->assertTrue($this->logContains('startup-profile-skipped profile=alice'), 'The skipped old preference names its profile.');
    }

    public function testDifferentConfiguredDaemonsRestoreIndependentRates()
    {
        $missing = FakeRtorrentDaemon::fault("Method 'rutorrent.rates.restored' not defined");
        $replies = [self::scalar(1), self::scalar(0), $missing, self::scalar('restored')];
        $this->start($replies);
        $firstDaemon = $this->daemon;
        $this->seed(['upload_rate' => '4096'], '');
        $this->assertSame('["0"]', $this->submit('mode=setdl&s=51200', 'alice'), 'Alice changes the first configured endpoint.');
        $secondDaemon = new FakeRtorrentDaemon($replies, $this->base . '/private-daemon-calls', false, [__FILE__]);
        try {
            $this->daemon = $secondDaemon;
            $this->assertSame('["0"]', $this->submit('mode=setdl&s=20480', 'bob'), 'Bob changes a different configured endpoint.');
            $this->restore(true, false, 'bob');
            $this->assertTrue(strpos($secondDaemon->bodies()[3] ?? '', 'set_download_rate=20480') !== false, 'Bob restores the setting of his own daemon.');
            $this->assertTrue(strpos($secondDaemon->bodies()[3] ?? '', 'set_upload_rate') === false, 'Another profile\'s legacy file has no daemon identity and is left alone.');
            $this->daemon = $firstDaemon;
            $this->restore(true, false, 'alice');
            $this->assertTrue(strpos($firstDaemon->bodies()[3] ?? '', 'set_download_rate=51200') !== false, 'Alice restores the setting of her own daemon.');
        } finally {
            $this->daemon = $firstDaemon;
            $secondDaemon->stop();
        }
    }

    public function testAnAnonymousProfileStillRestoresItsLegacyRateFile()
    {
        $this->start(new RateLimitsBootReplies());
        $this->seed(['upload_rate' => '4096'], '');
        $this->seed(['download_rate' => '51200']);
        $this->restore(true, false);
        $body = $this->daemon->bodies()[1] ?? '';
        $this->assertTrue(strpos($body, 'set_upload_rate=4096') !== false, 'The default profile can restore its own older rate.');
        $this->assertTrue(strpos($body, 'set_download_rate=51200') !== false, 'The daemon-scoped settings supply the current rate.');
    }

    public function testAnOldProfileFillsAnAbsentSharedDirection()
    {
        $this->start(new RateLimitsBootReplies());
        $this->seed(['upload_rate' => '16384']);
        $this->seed(['download_rate' => '20480', 'upload_rate' => '4096'], '/users/alice');
        $this->restore(true, false, 'alice');
        $body = $this->daemon->bodies()[1] ?? '';
        $this->assertTrue(strpos($body, 'set_download_rate=20480') !== false, 'The older profile supplies the missing direction.');
        $this->assertTrue(strpos($body, 'set_upload_rate=16384') !== false, 'The shared direction takes precedence.');
    }

    public function testAnOldProfileMissedAfterTheBootClaimIsNamed()
    {
        $this->start(new RateLimitsBootReplies());
        $this->seed(['download_rate' => '20480']);
        $this->seed(['upload_rate' => '4096'], '/users/bob');
        $this->restore(true, false);
        $this->restore(true, false, 'bob');
        $this->assertSame(['rutorrent.rates.restored', 'branch', 'rutorrent.rates.restored'], $this->daemon->calls(), 'An old profile cannot apply rates twice in the same boot.');
        $this->assertTrue(strpos($this->daemon->bodies()[1] ?? '', 'set_upload_rate') === false, 'Startup cannot assign another profile\'s legacy data to the daemon.');
        $this->assertTrue($this->logContains('startup-profile-skipped profile=bob'), 'The skipped profile is visible.');
    }

    public function testAnUnavailableDaemonNamesARefusedLegacyRestore()
    {
        $this->start([]);
        $this->seed(['download_rate' => '20480'], '/users/alice');
        $this->restore(false, false, 'alice');
        $this->assertSame([], $this->daemon->calls(), 'Startup does not try a known unavailable daemon.');
        $this->assertTrue($this->logContains('startup-daemon-unavailable'), 'A pending named profile restore is visible.');
    }

    public function testLosingTheBootClaimNamesTheSkippedLegacyProfile()
    {
        $this->start([FakeRtorrentDaemon::fault("Method 'rutorrent.rates.restored' not defined"),
            FakeRtorrentDaemon::fault('Invalid key.'), self::scalar(1)]);
        $this->seed(['download_rate' => '20480'], '/users/alice');
        $this->restore(true, false, 'alice');
        $this->assertTrue($this->logContains('startup-claimed-elsewhere'), 'The confirmed daemon race has its own result.');
        $this->assertTrue($this->logContains('startup-profile-skipped profile=alice'), 'The racing profile is visible.');
    }

    public function testAnUnknownMarkerReplyCannotTriggerARestore()
    {
        $this->start([self::scalar(2), self::scalar('restored')]);
        $this->seed(['download_rate' => '51200']);
        $this->restore(true, false);
        $this->assertSame(['rutorrent.rates.restored'], $this->daemon->calls(), 'An unknown marker never triggers mutation.');
        $this->assertTrue($this->logContains('startup-marker-unknown'), 'An unknown marker is visible.');
    }

    public function testLosingTheClaimRaceIsNotAnRpcRefusal()
    {
        $this->start([FakeRtorrentDaemon::fault("Method 'rutorrent.rates.restored' not defined"),
            FakeRtorrentDaemon::fault('Invalid key.'), self::scalar(1)]);
        $this->seed(['download_rate' => '51200']);
        $this->restore(true, false);
        $this->assertSame(['rutorrent.rates.restored', 'branch', 'rutorrent.rates.restored'], $this->daemon->calls(), 'A duplicate claim is checked once.');
        $this->assertTrue($this->logContains('startup-claimed-elsewhere'), 'The winner elsewhere is visible.');
        $this->assertTrue(!$this->logContains('startup-rpc-refused'), 'A confirmed race loss is not a daemon refusal.');
    }

    public function testAnInvalidSavedDirectionLeavesTheOtherDirectionRestorable()
    {
        $this->start(new RateLimitsBootReplies());
        $this->seed(['download_rate' => 'broken', 'upload_rate' => '8192', 'future' => ['extension' => 'value']]);
        $this->restore(true, false);
        $this->restore(true, false);
        $body = $this->daemon->bodies()[1] ?? '';
        $this->assertTrue(strpos($body, 'set_upload_rate=8192') !== false, 'The valid direction is restored.');
        $this->assertTrue(strpos($body, 'set_download_rate') === false, 'The invalid direction never reaches the daemon.');
        $this->assertTrue($this->logContains('invalid-saved-rate document=rate-limits.dat key=download_rate effect=direction-skipped'), 'The diagnostic identifies the repair and its effect.');
        $this->assertSame(1, substr_count($this->logs(), 'invalid-saved-rate'), 'A successful boot restores and diagnoses once.');
        $this->assertSame(['__hash__' => 'rate-limits.dat', 'upload_rate' => '8192', 'future' => ['extension' => 'value']], $this->saved(), 'Only the corrupt direction is removed from the preference.');
    }

    public function testACorruptOnlyProfileRepairsOnceAndDoesNotClaimTheBoot()
    {
        $this->start(new RateLimitsBootReplies());
        $this->seed(['download_rate' => 'broken'], '/users/admin');
        $this->seed(['download_rate' => '51200'], '/users/torrent');
        $this->restore(true, false, 'admin');
        $this->restore(true, false, 'admin');
        $this->assertSame(1, substr_count($this->logs(), 'invalid-saved-rate'), 'Repeated startup does not diagnose a repaired document.');
        $this->assertSame([], $this->daemon->calls(), 'A corrupt-only document cannot claim the boot.');
        $this->assertSame(['__hash__' => 'rate-limits.dat'], $this->saved('/users/admin'), 'The bad entry is removed.');
        $this->restore(true, false, 'torrent');
        $this->assertTrue($this->logContains('startup-restored'), 'A second profile can still restore its valid preference.');
    }

    public function testCacheRepairFailureLeavesTheValidDirectionRestorable()
    {
        $this->start(new RateLimitsBootReplies());
        $this->seed(['download_rate' => 'broken', 'upload_rate' => '8192']);
        $this->refuseCachePublication();
        $this->restore(true, false);
        $this->assertTrue($this->logContains('startup-cache-repair-refused document=rate-limits.dat'), 'An operator can identify the document whose repair failed.');
        $this->assertTrue(strpos($this->daemon->bodies()[1] ?? '', 'set_upload_rate=8192') !== false, 'The valid rate still reaches the daemon.');
        $this->assertSame('broken', $this->saved()['download_rate'] ?? null, 'The failed repair leaves the original document in place.');
    }

    public function testMenuPassesSupportedRateTextAndKeepsTheFirstArgument()
    {
        $token = self::scalar(RateLimitsBootReplies::TOKEN);
        $this->start([self::scalar(1), $token, self::scalar(0), self::readback([[102400]]),
            self::scalar(1), $token, self::scalar(0), self::readback([[1073741824]])]);
        $this->seed(['download_rate' => '20480', 'upload_rate' => '4096']);
        $this->assertSame('["0"]', $this->submit('mode=setul&s=100k&s=ignored'), 'The daemon decides which speed expressions are supported.');
        $this->assertSame('102400', $this->saved()['upload_rate'] ?? null, 'The new upload limit is persisted in bytes.');
        $this->assertSame('20480', $this->saved()['download_rate'] ?? null, 'Readback leaves the other direction alone.');
        $this->assertSame('["0"]', $this->submit('mode=setdl&s=1g'), 'The download route keeps gigabyte units.');
        $this->assertSame(
            ['rutorrent.rates.restored', 'rutorrent.rates.boot', 'set_upload_rate', 'get_upload_rate', 'rutorrent.rates.boot',
                'rutorrent.rates.restored', 'rutorrent.rates.boot', 'set_download_rate', 'get_download_rate', 'rutorrent.rates.boot'],
            $this->daemon->calls(),
            'Each menu setter reads its own direction and boot witness back.',
        );
        $this->assertTrue(strpos($this->daemon->bodies()[2] ?? '', '<string>100k</string>') !== false, 'Original rate text goes on the wire.');
        $this->assertTrue(strpos($this->daemon->bodies()[3] ?? '', '<string>rutorrent.rates.boot</string>') !== false, 'The getter and the boot witness use the same request.');
        $this->assertTrue(strpos($this->daemon->bodies()[6] ?? '', '<string>1g</string>') !== false, 'Download forwards the original expression, too.');
        $this->assertSame('1073741824', $this->saved()['download_rate'] ?? null, 'The download getter supplies the canonical limit.');
    }

    public function testSettingsPassesAllSupportedRateFormsThrough()
    {
        $before = new FakeRtorrentRawReply(HttprpcListFixture::body([[2048], [5120]]));
        $accepted = new FakeRtorrentRawReply(HttprpcListFixture::body([[0], [0]]));
        $after = new FakeRtorrentRawReply(HttprpcListFixture::body([[1048576], [32768]]));
        $this->start([$before, self::scalar(1), self::scalar(RateLimitsBootReplies::TOKEN), $accepted,
            self::readback([[1048576], [32768]]), $after]);
        $this->seed(['upload_rate' => '5120']);
        $out = $this->submit('mode=setsettings&s=sdownload_rate&v=1M&s=supload_rate&v=%200x8000');
        $this->assertSame('["0","0"]', $out, 'A batch still accepts units, whitespace and hexadecimal syntax.');
        $body = $this->daemon->bodies()[3] ?? '';
        $this->assertTrue(strpos($body, '<string>1M</string>') !== false && strpos($body, '<string> 0x8000</string>') !== false, 'Both expressions are sent untouched.');
        $this->assertSame('1048576', $this->saved()['download_rate'] ?? null, 'The getter supplies the confirmed download limit in bytes.');
        $this->assertSame('32768', $this->saved()['upload_rate'] ?? null, 'The getter replaces the old preference with the confirmed upload limit.');
        $this->assertTrue(strpos($this->logs(), 'setsettings: download_rate requested=1M from=') !== false, 'The settings log preserves the unquoted rate field.');
    }

    public function testTheFinalAcknowledgedMemberSuppliesTheNativeRate()
    {
        $before = new FakeRtorrentRawReply(HttprpcListFixture::body([[0], [0]]));
        $accepted = new FakeRtorrentRawReply(HttprpcListFixture::body([[0], [0]]));
        $after = new FakeRtorrentRawReply(HttprpcListFixture::body([[102400], [102400]]));
        $this->start([$before, self::scalar(1), self::scalar(RateLimitsBootReplies::TOKEN), $accepted,
            self::readback([[102400]]), $after]);
        $this->assertSame('["0","0"]', $this->submit('mode=setsettings&s=supload_rate&v=4096&s=supload_rate&v=100k'), 'Both submitted members are accepted.');
        $this->assertSame('102400', $this->saved()['upload_rate'] ?? null, 'The last confirmed occurrence replaces the earlier decimal rate.');
    }

    public function testNewlinesInTheRequestedRateStayOnTheSameLogLine()
    {
        $this->start([self::scalar(0), self::scalar(1), self::scalar(RateLimitsBootReplies::TOKEN),
            self::scalar(0), self::readback([[2048]]), self::scalar(2048)]);
        $this->assertSame('["0"]', $this->submit('mode=setsettings&s=sdownload_rate&v=%0D%0A2048'), 'Whitespace is still accepted as daemon syntax.');
        $this->assertTrue(strpos($this->logs(), 'setsettings: download_rate requested=\\r\\n2048 from=0 to=2048 accepted') !== false, 'Line breaks are escaped without changing the log field format.');
    }

    public function testUnconfirmedNativeReadbackIsNotSaved()
    {
        $this->start([self::scalar(1), self::scalar(RateLimitsBootReplies::TOKEN), self::scalar(0), self::readback([['102400']])]);
        $this->seed(['upload_rate' => '4096']);
        $out = $this->submit('mode=setul&s=100k');
        $this->assertSame('rTorrent applied a rate limit, but ruTorrent could not save it. Check the log.', $out, 'The user is told when the applied setting could not be saved.');
        $this->assertSame('4096', $this->saved()['upload_rate'] ?? null, 'An untyped value cannot replace the saved setting.');
        $this->assertTrue($this->logContains('write-readback-unconfirmed key=upload_rate'), 'The readback failure identifies the direction.');
    }

    public function testNativeReadbackFromAChangedBootIsNotSaved()
    {
        $this->start(new RateLimitsBootReplies(true));
        $this->seed(['download_rate' => '4096']);
        $out = $this->submit('mode=setdl&s=100k');
        $this->assertSame('rTorrent applied a rate limit, but ruTorrent could not save it. Check the log.', $out, 'The acknowledged write lost a reliable readback across restart.');
        $this->assertSame('4096', $this->saved()['download_rate'] ?? null, 'The new boot cannot supply the applied native rate from the previous boot.');
        $this->assertTrue($this->logContains('write-marker-boot-changed'), 'The restart is diagnosed separately.');
    }

    public function testNativeReadbackFromAReplacementForAnAlreadyClaimedBootIsNotSaved()
    {
        foreach ([true, 'boot-' . str_repeat('b', 32)] as $replacementBoot) {
            $this->start(new RateLimitsBootReplies($replacementBoot, true));
            $this->seed(['download_rate' => '4096']);
            $out = $this->submit('mode=setdl&s=100k');
            $this->assertSame('rTorrent applied a rate limit, but ruTorrent could not save it. Check the log.', $out, 'A rate read after a restart cannot confirm the acknowledged native write.');
            $this->assertSame('4096', $this->saved()['download_rate'] ?? null, 'The replacement daemon\'s rc value does not replace the saved rate.');
            $this->daemon->stop();
            $this->daemon = null;
        }
    }

    public function testAConfirmedNativeRateSurvivesRestartBeforeTheBootClaim()
    {
        $this->start([FakeRtorrentDaemon::fault("Method 'rutorrent.rates.restored' not defined"),
            self::scalar(RateLimitsBootReplies::TOKEN), self::scalar(0), self::readback([[102400]]),
            FakeRtorrentDaemon::fault('Command "rutorrent.rates.boot" does not exist.')]);
        $this->assertSame('["0"]', $this->submit('mode=setdl&s=100k'), 'The acknowledged write already has a verified getter result.');
        $this->assertSame('102400', $this->saved()['download_rate'] ?? null, 'The earlier result survives a later restart.');
        $this->assertTrue($this->logContains('write-marker-boot-changed'), 'The restarted daemon remains eligible for restoration.');
    }

    public function testNativeWriteWithoutABootWitnessLeavesThePreviousRate()
    {
        $this->start([self::scalar(1), self::scalar('invalid-boot-token'), self::scalar(0)]);
        $this->seed(['upload_rate' => '4096']);
        $out = $this->submit('mode=setul&s=100k');
        $this->assertSame('rTorrent applied a rate limit, but ruTorrent could not save it. Check the log.', $out, 'The setter still applies when its startup witness is unavailable.');
        $this->assertSame('4096', $this->saved()['upload_rate'] ?? null, 'The write cannot attribute a readback to the daemon that acknowledged it.');
        $this->assertSame(['rutorrent.rates.restored', 'rutorrent.rates.boot', 'set_upload_rate'], $this->daemon->calls(), 'No readback is attempted without a boot witness.');
    }

    public function testNativeReadbackRequiresAStringBootWitness()
    {
        $token = RateLimitsBootReplies::TOKEN;
        $xml = HttprpcListFixture::body([[102400], [$token]]);
        $read = new FakeRtorrentRawReply(str_replace(
            '<string>' . $token . '</string>',
            '<base64>' . base64_encode($token) . '</base64>',
            $xml,
        ));
        $this->start([self::scalar(1), self::scalar($token), self::scalar(0), $read]);
        $out = $this->submit('mode=setul&s=100k');
        $this->assertSame('rTorrent applied a rate limit, but ruTorrent could not save it. Check the log.', $out, 'A witness of the wrong type cannot confirm a getter result.');
        $this->assertSame(null, $this->saved(), 'The unusable witness does not create a saved preference.');
    }

    public function testConfirmedReadbackIsSavedWhenTheOtherGetterFaults()
    {
        $before = new FakeRtorrentRawReply(HttprpcListFixture::body([[2048], [4096]]));
        $accepted = new FakeRtorrentRawReply(HttprpcListFixture::body([[0], [0]]));
        $fault = ['faultCode' => -500, 'faultString' => 'fixture-refusal'];
        $after = new FakeRtorrentRawReply(HttprpcListFixture::body([[1048576], $fault]));
        $this->start([$before, self::scalar(1), self::scalar(RateLimitsBootReplies::TOKEN), $accepted,
            self::readback([[1048576], $fault]), $after]);
        $this->seed(['download_rate' => '2048', 'upload_rate' => '4096']);
        $out = $this->submit('mode=setsettings&s=sdownload_rate&v=1M&s=supload_rate&v=100k');
        $this->assertSame('rTorrent applied a rate limit, but ruTorrent could not save it. Check the log.', $out, 'The request reports that one applied direction could not be saved.');
        $this->assertSame('1048576', $this->saved()['download_rate'] ?? null, 'The proven getter result is saved.');
        $this->assertSame('4096', $this->saved()['upload_rate'] ?? null, 'The getter fault leaves the prior upload record available.');
    }

    public function testATypedNonzeroReplyCannotConfirmASuccessfulRequest()
    {
        $this->start([self::scalar(1), self::scalar(17)]);
        $this->assertSame('Could not confirm that rTorrent applied the rate limit.', $this->submit('mode=setdl&s=2048'), 'A nonzero acknowledgement is visible.');
        $this->assertSame(null, $this->saved(), 'A nonzero acknowledgement cannot be saved.');
    }

    public function testConcurrentWriterCannotSendALimitWhileTheOperationLockIsHeld()
    {
        $this->start([self::scalar(0)]);
        $lock = fopen($this->base . '/profile/settings/rate-limits-operation.lock', 'c');
        try {
            flock($lock, LOCK_EX);
            $this->assertSame('Could not send the rate limit to rTorrent. Check the log.', $this->submit('mode=setdl&s=2048'), 'The lock failure precedes any daemon write.');
            $this->assertSame([], $this->daemon->calls(), 'The competing request sends no RPC.');
        } finally {
            fclose($lock);
        }
    }

    public function testAnotherUserCannotRestoreWhileARateOperationOwnsTheSharedLock()
    {
        $this->start(new RateLimitsBootReplies());
        $this->seed(['download_rate' => '51200'], '/users/admin');
        $lock = fopen($this->base . '/profile/settings/rate-limits-operation.lock', 'c');
        try {
            flock($lock, LOCK_EX);
            $this->restore(true, false, 'admin');
            $this->assertSame([], $this->daemon->calls(), 'A restore from a different profile must wait for the rate operation.');
            $this->assertTrue($this->logContains('lock-unavailable'), 'The failed attempt is visible.');
        } finally {
            fclose($lock);
        }
        $this->restore(true, false, 'admin');
        $this->assertTrue($this->logContains('startup-restored'), 'A later attempt can restore after the lock becomes available.');
    }

    public function testSuccessfulSettingsRpcStaysAcceptedInTheLogWhenTheCacheFails()
    {
        $this->start([self::scalar(1024), self::scalar(1), self::scalar(0), self::scalar(2048)]);
        $this->refuseCachePublication();
        $out = $this->submit('mode=setsettings&s=sdownload_rate&v=2048');
        $this->assertSame('rTorrent applied a rate limit, but ruTorrent could not save it. Check the log.', $out, 'The user knows the effect took place.');
        $this->assertTrue(strpos($this->logs(), 'setsettings: batch accepted') !== false, 'A successful daemon batch remains accepted.');
    }

    public function testMenuCacheFailureCarriesTheRateWriteHeader()
    {
        $this->start([self::scalar(1), self::scalar(0)]);
        $this->refuseCachePublication();
        $response = PluginEntryDriver::postForm($this->base, $this->daemon->port(), 'plugins/httprpc/action.php', 'mode=setdl&s=2048');
        $this->assertTrue(strpos($response['status'], ' 500 ') !== false, 'A failed cache publication signals the request failure.');
        $this->assertSame('not-saved', $response['headers']['x-rtorrent-rate-write'] ?? null, 'The client receives the reason used for translation.');
        $this->assertSame('rTorrent applied a rate limit, but ruTorrent could not save it. Check the log.', $response['body'], 'The plain response also describes partial success.');
        $this->assertSame(['rutorrent.rates.restored', 'set_download_rate'], $this->daemon->calls(), 'A confirmed setter was sent once.');
    }

    public function testAnAcceptedSocketAdjustmentIsKeptWhenTheRateCacheFails()
    {
        $snapshot = new FakeRtorrentRawReply(HttprpcListFixture::body([[128], [131]]));
        $read = new FakeRtorrentRawReply(HttprpcListFixture::body([[1024], [131]]));
        $accepted = new FakeRtorrentRawReply(HttprpcListFixture::body([[0], [0], [0], [0]]));
        $this->start([$snapshot, $read, self::scalar(1), $accepted, $read]);
        $this->refuseCachePublication();
        $out = $this->submit('mode=setsettings&s=sdownload_rate&v=2048&s=nmax_open_files&v=100000');
        $this->assertSame('rTorrent applied a rate limit, but ruTorrent could not save it. Check the log.', $out, 'The cache failure is reported.');
        $this->assertSame(1, count(array_keys($this->daemon->calls(), 'system.sockets.adjust_alloc', true)), 'The accepted socket adjustment is not rolled back.');
        $this->assertTrue(strpos($this->logs(), 'setsettings: batch accepted') !== false, 'The whole daemon batch was acknowledged.');
    }

    public function testAnUnsentSocketAdjustmentDoesNotRollBack()
    {
        $snapshot = new FakeRtorrentRawReply(HttprpcListFixture::body([[128], [131]]));
        $read = new FakeRtorrentRawReply(HttprpcListFixture::body([[1024], [131]]));
        $this->start([$snapshot, $read, $read]);
        $lock = fopen($this->base . '/profile/settings/rate-limits-operation.lock', 'c');
        try {
            flock($lock, LOCK_EX);
            $out = $this->submit('mode=setsettings&s=sdownload_rate&v=2048&s=nmax_open_files&v=100000');
            $this->assertSame('Could not send the rate limit to rTorrent. Check the log.', $out, 'The attempt never sent the settings write.');
            $calls = $this->daemon->calls();
            $this->assertTrue(!in_array('set_download_rate', $calls, true) && !in_array('system.sockets.adjust_alloc', $calls, true), 'An unsent batch cannot trigger a rollback.');
        } finally {
            fclose($lock);
        }
    }

    public function testRestoreFaultDoesNotSendAnotherMutation()
    {
        $marker = 'rutorrent.rates.restored';
        $this->start([FakeRtorrentDaemon::fault("method '" . $marker . "' not defined"), FakeRtorrentDaemon::fault('fixture-refusal'), self::scalar(1)]);
        $this->seed(['download_rate' => '51200']);
        $this->restore(true, false);
        $this->restore(true, false);
        $this->assertSame([$marker, 'branch', $marker], $this->daemon->calls(), 'Restore refusal is not replayed after the marker is installed.');
        $this->assertTrue($this->logContains('startup-rpc-refused'), 'The failed restore is visible.');
    }

    public function testSettingsSavesOnlyTheConfirmedMembersOfAPartialReply()
    {
        $read = new FakeRtorrentRawReply(HttprpcListFixture::body([[2048], [5120]]));
        $fault = ['faultCode' => -500, 'faultString' => 'fixture-refusal'];
        $partial = new FakeRtorrentRawReply(HttprpcListFixture::body([[0], $fault]));
        $this->start([self::scalar(1), self::scalar(0), $read, self::scalar(1), $partial, $read]);
        $this->submit('mode=setul&s=5120');
        $out = $this->submit('mode=setsettings&s=sdownload_rate&v=2048&s=supload_rate&v=4096');
        $saved = $this->saved();
        $this->assertSame('2048', $saved['download_rate'] ?? null, 'The acknowledged setting is remembered.');
        $this->assertSame('5120', $saved['upload_rate'] ?? null, 'The refused setting does not replace the prior value.');
        $this->assertSame('fixture-refusal', $out, 'The partial refusal is visible.');
    }

    public function testAnUntypedAcknowledgementCannotReplaceASavedRate()
    {
        $read = new FakeRtorrentRawReply(HttprpcListFixture::body([[2048], [5120]]));
        $fault = ['faultCode' => -500, 'faultString' => 'fixture-refusal'];
        $partial = new FakeRtorrentRawReply(HttprpcListFixture::body([['0'], $fault]));
        $this->start([self::scalar(1), self::scalar(0), $read, self::scalar(1), $partial, $read]);
        $this->submit('mode=setdl&s=1024');
        $this->submit('mode=setsettings&s=sdownload_rate&v=2048&s=supload_rate&v=4096');
        $this->assertSame('1024', $this->saved()['download_rate'] ?? null, 'String zero is not a setter acknowledgement.');
        $this->assertTrue(!isset($this->saved()['upload_rate']), 'A fault does not create a saved rate.');
    }

    public function testSharedProfileLockMatchesTheConfiguredMask()
    {
        $this->start([self::scalar(1), self::scalar(0)]);
        $this->drive('$profileMask = 0770; umask(0077); $HTTP_RAW_POST_DATA = "mode=setdl&s=1024";', 'plugins/httprpc/action.php', 'admin');
        $this->assertSame('1024', $this->saved()['download_rate'] ?? null, 'The request persists the rate for the installation.');
        $this->assertSame(null, $this->saved('/users/admin'), 'The write does not create a legacy preference.');
        $path = $this->base . '/profile/settings/rate-limits-operation.lock';
        $this->assertSame(0660, is_file($path) ? fileperms($path) & 0777 : null, 'The lock remains writeable by the profile group.');
        $settings = $this->settingsPath();
        $this->assertSame(0660, fileperms($settings . '/rate-limits.dat') & 0777, 'The shared settings file keeps the cache mode.');
        $this->assertSame(0770, fileperms($settings) & 07777, 'The rate directory permits atomic replacement by the configured group.');
        $this->assertSame(0700, fileperms(dirname($path)) & 07777, 'The existing directory keeps its configured mode.');
    }

    public function testPerUserSettingsCanStartWithoutACommonSettingsDirectory()
    {
        $this->start(new RateLimitsBootReplies());
        $out = $this->drive(
            'rmdir($profilePath . "/settings"); $profileMask = 0770; $HTTP_RAW_POST_DATA = "mode=setdl&s=1024";',
            'plugins/httprpc/action.php',
            'admin',
        );
        $this->assertSame('["0"]', $out, 'The first signed-in request can set the rate.');
        $this->assertSame('1024', $this->saved()['download_rate'] ?? null, 'The first rate is saved for the installation.');
        $dir = $this->base . '/profile/settings';
        $this->assertSame(01770, is_dir($dir) ? fileperms($dir) & 07777 : null, 'The common settings directory is created with the configured mask and sticky bit.');
    }

    public function testSavedDocumentCannotChooseAnAlternateCacheKey()
    {
        $this->start([self::scalar(1), self::scalar(0)]);
        $dir = $this->settingsPath();
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/rate-limits.dat', serialize(['__hash__' => 'another.dat', 'upload_rate' => '2048']));
        $this->submit('mode=setdl&s=1024');
        $this->assertSame('__hash__', array_key_first($this->saved()), 'The stored record has its own key.');
        $this->assertSame('rate-limits.dat', $this->saved()['__hash__'], 'The configured filename owns the save.');
        $this->assertTrue(!file_exists($dir . '/another.dat'), 'The embedded key is ignored.');
    }

    public function testRateCacheFailureDoesNotSuppressARollbackOfFailedSocketAllocation()
    {
        $snapshot = new FakeRtorrentRawReply(HttprpcListFixture::body([[128], [131]]));
        $read = new FakeRtorrentRawReply(HttprpcListFixture::body([[1024], [131]]));
        $fault = ['faultCode' => -500, 'faultString' => 'over budget'];
        $partial = new FakeRtorrentRawReply(HttprpcListFixture::body([[0], [0], [0], $fault]));
        $rollback = new FakeRtorrentRawReply(HttprpcListFixture::body([[0], [0], [0]]));
        $this->start([$snapshot, $read, self::scalar(1), $partial, $rollback, $read]);
        $this->refuseCachePublication();
        $out = $this->submit('mode=setsettings&s=sdownload_rate&v=2048&s=nmax_open_files&v=100000');
        $calls = $this->daemon->calls();
        $this->assertSame(2, count(array_keys($calls, 'system.sockets.adjust_alloc', true)), 'A separate adjustment restores the socket bounds.');
        $this->assertSame('rTorrent applied a rate limit, but ruTorrent could not save it. Check the log.', $out, 'The rate cache failure remains visible.');
    }

    public function testCliBootstrapRestoresASavedLimit()
    {
        $this->start(new RateLimitsBootReplies());
        $this->seed(['download_rate' => '51200']);
        $this->boot('php/initplugins.php');
        $this->assertTrue($this->logContains('startup-restored'), 'The CLI startup performs restoration.');
    }

    public function testWebBootstrapRestoresASavedLimit()
    {
        $this->start(new RateLimitsBootReplies());
        $this->seed(['download_rate' => '51200']);
        $this->boot('php/getplugins.php');
        $this->assertTrue($this->logContains('startup-restored'), 'The WebUI startup performs restoration.');
    }

    public function testWebBootstrapClaimsOnceBeforeApplyingTheScheduler()
    {
        $this->start(new RateLimitsBootReplies());
        $this->seed(['download_rate' => '51200']);
        $seed = 'require_once ' . var_export(realpath(__DIR__ . '/../../../plugins/scheduler/scheduler.php'), true) . ';'
            . '$scheduler = rScheduler::load(); $scheduler->enabled = 1; $scheduler->store();';
        $this->boot('php/getplugins.php', true, $seed);
        $calls = $this->daemon->calls();
        $markerAt = array_search('rutorrent.rates.restored', $calls, true);
        $setterAt = array_search('set_download_rate', $calls, true);
        $this->assertSame(1, count(array_keys($calls, 'rutorrent.rates.restored', true)), 'The active scheduler handles the only startup probe.');
        $this->assertTrue($markerAt !== false && $setterAt !== false && $markerAt < $setterAt, 'The boot is claimed before the scheduler sets its speed.');
        $this->assertTrue($this->logContains('startup-scheduler-active'), 'The startup defers to the scheduler.');
    }

    public static function scalar($value)
    {
        return new FakeRtorrentRawReply('<?xml version="1.0"?><methodResponse><params><param>'
            . HttprpcListFixture::value($value) . '</param></params></methodResponse>');
    }

    private static function readback($rows)
    {
        $rows[] = [RateLimitsBootReplies::TOKEN];
        return new FakeRtorrentRawReply(HttprpcListFixture::body($rows));
    }

    private function start($replies)
    {
        $this->daemon = new FakeRtorrentDaemon($replies, $this->base . '/calls', false, [__FILE__]);
    }

    private function drive($before, $entry = 'plugins/httprpc/action.php', $user = null)
    {
        list($status, $output, $error) = PluginEntryDriver::run(
            $this->base,
            $this->daemon->port(),
            $entry,
            ['before' => $before, 'user' => $user],
        );
        $this->assertSame(0, $status, $error);
        $this->assertSame('', $error, 'The request emits no PHP diagnostics.');
        return $output;
    }

    private function submit($form, $user = null)
    {
        return $this->drive('$HTTP_RAW_POST_DATA = ' . var_export($form, true) . ';', 'plugins/httprpc/action.php', $user);
    }

    private function settingsPath($profile = null)
    {
        if ($profile !== null) {
            return $this->base . '/profile' . $profile . '/settings';
        }
        $key = hash('sha256', '127.0.0.1:' . $this->daemon->port());
        return $this->base . '/profile/settings/rate-limits/' . $key;
    }

    private function saved($profile = null)
    {
        $path = $this->settingsPath($profile) . '/rate-limits.dat';
        return is_file($path) ? unserialize(file_get_contents($path), ['allowed_classes' => false]) : null;
    }

    private function restore($available, $scheduler, $user = null)
    {
        $source = __DIR__ . '/../../../php/ratelimits.php';
        $this->drive('require_once(' . var_export(realpath($source), true) . '); RateLimits::restore('
            . var_export($available, true) . ', ' . var_export($scheduler, true) . '); exit;', 'plugins/httprpc/action.php', $user);
    }

    private function seed($rates, $profile = null)
    {
        $dir = $this->settingsPath($profile);
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($dir . '/rate-limits.dat', serialize(['__hash__' => 'rate-limits.dat'] + $rates));
    }

    private function refuseCachePublication()
    {
        mkdir($this->settingsPath() . '/rate-limits.dat.lock', 0700, true);
    }

    private function boot($entry, $scheduler = false, $before = '')
    {
        $plugins = ['__hash__' => 'plugins.dat'];
        foreach (scandir(__DIR__ . '/../../../plugins') as $plugin) {
            $plugins[$plugin] = $plugin === 'scheduler' && $scheduler;
        }
        file_put_contents($this->base . '/profile/settings/plugins.dat', serialize($plugins));
        return $this->drive('$_SERVER["RUTORRENT_INTERNAL_PLUGIN_HEALTH"] = "1"; $do_diagnostic = false; '
            . $before, $entry);
    }

    private function logContains($reason)
    {
        return strpos($this->logs(), 'rate-limits: ' . $reason) !== false;
    }

    private function logs()
    {
        $log = $this->base . '/application.log';
        return is_file($log) ? file_get_contents($log) : '';
    }
}
