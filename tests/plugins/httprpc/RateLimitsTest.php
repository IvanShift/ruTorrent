<?php

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/../../php/PluginEntryDriver.php');
require_once(__DIR__ . '/../../php/HttprpcListFixture.php');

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
        $this->start([$zero, $zero, $zero, $zero, $zero]);
        $this->assertSame('["0"]', $this->submit('mode=setul&s=100352'), 'The menu successfully sets upload.');
        $this->assertSame('["0"]', $this->submit('mode=setdl&s=51200'), 'The menu successfully sets download.');
        $this->assertSame('["0"]', $this->submit('mode=setsettings&s=supload_rate&v=0'), 'Settings accepts unlimited.');
        $rates = $this->saved();
        $this->assertSame('51200', $rates['download_rate'] ?? null, 'Settings preserves download.');
        $this->assertSame('0', $rates['upload_rate'] ?? null, 'Settings replaces the upload rate with zero.');
    }

    public function testRefusedWriteLeavesTheSavedRateAlone()
    {
        $this->start([self::scalar(0), FakeRtorrentDaemon::fault('fixture-refusal')]);
        $this->submit('mode=setul&s=1024');
        $this->submit('mode=setul&s=2048');
        $this->assertSame('1024', $this->saved()['upload_rate'] ?? null, 'The refused rate is never saved.');
        $this->assertTrue($this->logContains('write-rpc-refused'), 'The refusal is classified.');
    }

    public function testStartupClaimsOnceAndUsesTheSavedRates()
    {
        $marker = 'rutorrent.rates.restored';
        $this->start([self::scalar(0), FakeRtorrentDaemon::fault("method '" . $marker . "' not defined"), self::scalar('restored'), self::scalar(1)]);
        $this->submit('mode=setdl&s=51200');
        $this->restore(true, false);
        $this->restore(true, false);
        $this->assertSame(['set_download_rate', $marker, 'branch', $marker], $this->daemon->calls(), 'Only the first initialization applies the rate.');
        $this->assertTrue(strpos($this->daemon->bodies()[2] ?? '', 'set_download_rate=51200') !== false, 'The same callback installs the saved rate.');
        $this->assertTrue($this->logContains('startup-restored'), 'Restoration is classified.');
    }

    public function testSchedulerRetainsAuthorityAndThePriorPreference()
    {
        $marker = 'rutorrent.rates.restored';
        $this->start([self::scalar(0), FakeRtorrentDaemon::fault("Method '" . $marker . "' not defined"), self::scalar('restored')]);
        $this->submit('mode=setdl&s=51200');
        $this->restore(true, true);
        $this->assertSame(['set_download_rate', $marker, 'branch'], $this->daemon->calls(), 'The marker still covers this daemon.');
        $this->assertTrue(strpos($this->daemon->bodies()[2] ?? '', 'set_download_rate') === false, 'Startup leaves the scheduling limit alone.');
        $this->assertSame('51200', $this->saved()['download_rate'] ?? null, 'Scheduler does not replace the preference.');
        $this->assertTrue($this->logContains('startup-scheduler-active'), 'The decision to defer to the scheduler is classified.');
    }

    public function testBootWithoutPreferencesPreservesRcAndDoesNotReapplyLaterOnPageLoad()
    {
        $marker = 'rutorrent.rates.restored';
        $this->start([FakeRtorrentDaemon::fault("method '" . $marker . "' not defined"), self::scalar('restored'), self::scalar(0), self::scalar(1)]);
        $this->restore(true, false);
        $this->assertSame([$marker, 'branch'], $this->daemon->calls(), 'The boot is marked even without saved rates.');
        $this->assertTrue(strpos($this->daemon->bodies()[1] ?? '', 'set_download_rate') === false, 'Without a saved rate the rc settings stand.');
        $this->submit('mode=setdl&s=51200');
        $this->restore(true, false);
        $this->assertSame([$marker, 'branch', 'set_download_rate', $marker], $this->daemon->calls(), 'A later page load cannot reapply a rate within this boot.');
        $this->restore(false, false);
        $this->assertSame([$marker, 'branch', 'set_download_rate', $marker], $this->daemon->calls(), 'No extra RPCs follow an unavailable daemon.');
        $this->assertTrue($this->logContains('startup-daemon-unavailable'), 'The failed startup is visible.');
    }

    public function testRestoreFaultDoesNotSendAnotherMutation()
    {
        $marker = 'rutorrent.rates.restored';
        $this->start([self::scalar(0), FakeRtorrentDaemon::fault("method '" . $marker . "' not defined"), FakeRtorrentDaemon::fault('fixture-refusal'), self::scalar(1)]);
        $this->submit('mode=setdl&s=51200');
        $this->restore(true, false);
        $this->restore(true, false);
        $this->assertSame(['set_download_rate', $marker, 'branch', $marker], $this->daemon->calls(), 'Restore refusal is not replayed after the marker is installed.');
        $this->assertTrue($this->logContains('startup-rpc-refused'), 'The failed restore is visible.');
    }

    public function testSettingsSavesOnlyTheConfirmedMembersOfAPartialReply()
    {
        $read = new FakeRtorrentRawReply(HttprpcListFixture::body([[2048], [5120]]));
        $fault = ['faultCode' => -500, 'faultString' => 'fixture-refusal'];
        $partial = new FakeRtorrentRawReply(HttprpcListFixture::body([[0], $fault]));
        $this->start([self::scalar(0), $read, $partial, $read]);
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
        $this->start([self::scalar(0), $read, $partial, $read]);
        $this->submit('mode=setdl&s=1024');
        $this->submit('mode=setsettings&s=sdownload_rate&v=2048&s=supload_rate&v=4096');
        $this->assertSame('1024', $this->saved()['download_rate'] ?? null, 'String zero is not a setter acknowledgement.');
        $this->assertTrue(!isset($this->saved()['upload_rate']), 'A fault does not create a saved rate.');
    }

    public function testSharedProfileLockMatchesTheConfiguredMask()
    {
        $this->start([self::scalar(0)]);
        $this->drive('$profileMask = 0770; umask(0077); $HTTP_RAW_POST_DATA = "mode=setdl&s=1024";');
        $this->assertSame('1024', $this->saved()['download_rate'] ?? null, 'The request reaches persistence.');
        $this->assertSame(0660, fileperms($this->base . '/profile/settings/rate-limits-operation.lock') & 0777, 'The lock remains writeable by the profile group.');
    }

    public function testSavedDocumentCannotChooseAnAlternateCacheKey()
    {
        $this->start([self::scalar(0)]);
        $dir = $this->base . '/profile/settings';
        file_put_contents($dir . '/rate-limits.dat', serialize(['__hash__' => 'another.dat', 'upload_rate' => '2048']));
        $this->submit('mode=setdl&s=1024');
        $this->assertSame('__hash__', array_key_first($this->saved()), 'The stored record has its own key.');
        $this->assertSame('rate-limits.dat', $this->saved()['__hash__'], 'The configured filename owns the save.');
        $this->assertTrue(!file_exists($dir . '/another.dat'), 'The embedded key is ignored.');
    }

    public function testRateCacheFailureDoesNotSuppressARollbackOfFailedSocketAllocation()
    {
        mkdir($this->base . '/profile/settings/rate-limits.dat.lock', 0700);
        $snapshot = new FakeRtorrentRawReply(HttprpcListFixture::body([[128], [131]]));
        $read = new FakeRtorrentRawReply(HttprpcListFixture::body([[1024], [131]]));
        $fault = ['faultCode' => -500, 'faultString' => 'over budget'];
        $partial = new FakeRtorrentRawReply(HttprpcListFixture::body([[0], [0], [0], $fault]));
        $rollback = new FakeRtorrentRawReply(HttprpcListFixture::body([[0], [0], [0]]));
        $this->start([$snapshot, $read, $partial, $rollback, $read]);
        $out = $this->submit('mode=setsettings&s=sdownload_rate&v=2048&s=nmax_open_files&v=100000');
        $calls = $this->daemon->calls();
        $this->assertSame(2, count(array_keys($calls, 'system.sockets.adjust_alloc', true)), 'A separate adjustment restores the socket bounds.');
        $this->assertSame('Could not save the rTorrent rate limit. Check the log.', $out, 'The rate cache failure remains visible.');
    }

    private function start($replies)
    {
        $this->daemon = new FakeRtorrentDaemon($replies, $this->base . '/calls');
    }

    private static function scalar($value)
    {
        return new FakeRtorrentRawReply('<?xml version="1.0"?><methodResponse><params><param>'
            . HttprpcListFixture::value($value) . '</param></params></methodResponse>');
    }

    private function drive($before)
    {
        list($status, $output, $error) = PluginEntryDriver::run(
            $this->base,
            $this->daemon->port(),
            'plugins/httprpc/action.php',
            ['before' => $before],
        );
        $this->assertSame(0, $status, $error);
        $this->assertSame('', $error, 'The request emits no PHP diagnostics.');
        return $output;
    }

    private function submit($form)
    {
        return $this->drive('$HTTP_RAW_POST_DATA = ' . var_export($form, true) . ';');
    }

    private function saved()
    {
        $path = $this->base . '/profile/settings/rate-limits.dat';
        return is_file($path) ? unserialize(file_get_contents($path), ['allowed_classes' => false]) : null;
    }

    private function restore($available, $scheduler)
    {
        $source = __DIR__ . '/../../../php/ratelimits.php';
        $this->drive('require_once(' . var_export(realpath($source), true) . '); RateLimits::restore('
            . var_export($available, true) . ', ' . var_export($scheduler, true) . '); exit;');
    }

    private function logContains($reason)
    {
        $log = $this->base . '/application.log';
        return is_file($log) && strpos(file_get_contents($log), 'rate-limits: ' . $reason) !== false;
    }
}
