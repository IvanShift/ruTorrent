<?php

require_once(__DIR__ . '/TorrentSequenceFixtures.php');
require_once(__DIR__ . '/FakeRtorrentDaemon.php');
require_once(__DIR__ . '/GlobalSettingsFixture.php');
require_once(__DIR__ . '/TestTree.php');
require_once(__DIR__ . '/../../php/rtorrent.php');

class EditedLoadTestSettings extends rTorrentSettings
{
    public function installAliases()
    {
        foreach (['0.9.4', '0.10.2', '0.16.0', '0.16.16', '0.16.18'] as $version) {
            require(__DIR__ . '/../../php/methods-' . $version . '.php');
        }
    }
}

class RtorrentEditedLoadTest extends TestCase
{
    use TorrentSequenceFixtures;

    private const EDITED = 'load.raw_start_edited';
    private const PLAIN = 'load.raw_start';
    private const LISTING = ['system.listMethods', self::EDITED];

    private $globals;
    private $settingsProperty;
    private $settingsBefore;
    private $directory;
    private $daemon;

    public function setUp()
    {
        $this->globals = GlobalSettingsFixture::scgi();
        $this->directory = sys_get_temp_dir() . '/edited-load-' . bin2hex(random_bytes(5));
        mkdir($this->directory, 0700);
        file_put_contents($this->directory . '/test.data', str_repeat('x', 1024));

        $settings = (new ReflectionClass('EditedLoadTestSettings'))->newInstanceWithoutConstructor();
        $settings->iVersion = 0x101D;
        $settings->directory = $settings->home = $this->directory;
        $settings->installAliases();
        $this->settingsProperty = new ReflectionProperty('rTorrentSettings', 'theSettings');
        if (PHP_VERSION_ID < 80100) {
            $this->settingsProperty->setAccessible(true);
        }
        $this->settingsBefore = $this->settingsProperty->getValue();
        $this->settingsProperty->setValue(null, $settings);

        $GLOBALS['topDirectory'] = $this->directory . '/';
        $GLOBALS['scgi_host'] = '127.0.0.1';
        $GLOBALS['rpcTimeOut'] = $GLOBALS['rpcTransferTimeOut'] = 2;
        $GLOBALS['log_file'] = $this->directory . '/rtorrent.log';
        $GLOBALS['tempDirectory'] = $this->directory;
        $GLOBALS['tempDirectory_init_done'] = false;
    }

    public function tearDown()
    {
        try {
            if ($this->daemon !== null) {
                $this->daemon->stop();
            }
            TestTree::remove($this->directory);
        } finally {
            $this->settingsProperty->setValue(null, $this->settingsBefore);
            $this->globals->restore();
        }
    }

    public function testServerGeneratedProgressSelectsTheListedEditedCommand()
    {
        $this->start([self::LISTING, [0], ['1']]);
        $torrent = new Torrent($this->sessionTorrent());
        $torrent->libtorrent_resume['fixture-note'] = 'copied metadata';
        $receipt = null;
        $hash = rTorrent::sendTorrent($torrent, true, true, '', '', true, true, true, null, $receipt);
        $this->assertEquals(['system.listMethods', self::EDITED, 'd.custom'], $this->daemon->calls());
        $this->assertEquals($torrent->hash_info(), $hash);
        $sent = $this->payloadAt(1);
        $this->assertSame(['bitfield', 'files'], array_keys($sent->libtorrent_resume ?? []), 'the prepared resume only has locally generated fields');
        $this->assertEquals(1, $sent->libtorrent_resume['bitfield'] ?? null);
        $this->assertEquals(filemtime($this->directory . '/test.data'), $sent->libtorrent_resume['files'][0]['mtime'] ?? null);
    }

    public function testAnUnlistedEditedCommandUsesThePlainLoad()
    {
        $this->start([['system.listMethods'], [0], ['1']]);
        $torrent = new Torrent($this->announceOnlyTorrent());
        $this->assertEquals($torrent->hash_info(), rTorrent::sendTorrent($torrent, true, true, '', '', true, true));
        $this->assertEquals(['system.listMethods', self::PLAIN, 'd.custom'], $this->daemon->calls());
    }

    public function testStoppedRawLoadUsesItsOwnEditedCommand()
    {
        $method = 'load.raw_edited';
        $this->start([['system.listMethods', $method], [0], ['1']]);
        $torrent = new Torrent($this->announceOnlyTorrent());
        $this->assertEquals($torrent->hash_info(), rTorrent::sendTorrent($torrent, false, true, '', '', true, true));
        $this->assertEquals(['system.listMethods', $method, 'd.custom'], $this->daemon->calls());
    }

    public function testOverThePacketLimitEditedLoadsUsePaths()
    {
        $this->start([['system.listMethods', 'load.edited', 'load.start_edited'], [0], ['1'],
            ['system.listMethods', 'load.edited', 'load.start_edited'], [0], ['1']]);
        foreach ([false, true] as $start) {
            $torrent = new Torrent($this->announceOnlyTorrent());
            $torrent->comment(str_repeat('x', rTorrent::RTORRENT_PACKET_LIMIT));
            if ($start) {
                $prepared = rTorrent::preflightTorrentLoad($torrent, true, '', true, false);
                $file = $this->directory . '/large-edit.torrent';
                $prepared['torrent']->save($file);
                $receipt = null;
                $result = rTorrent::sendTorrent($file, true, true, '', '', true, false, false, null, $receipt, null, false, $prepared['resume_fingerprint']);
            } else {
                $result = rTorrent::sendTorrent($torrent, false, true, '', '', true, true);
            }
            $this->assertEquals($torrent->hash_info(), $result);
        }
        $this->assertEquals(['system.listMethods', 'load.edited', 'd.custom',
            'system.listMethods', 'load.start_edited', 'd.custom'], $this->daemon->calls());
        $bodies = $this->daemon->bodies();
        foreach ([1, 4] as $index) {
            $this->assertTrue(isset($bodies[$index]) && strpos($bodies[$index], '<base64>') === false, 'the large load carries a path');
        }
    }

    public function testAPathLoadWhoseFileIsNotThePreparedBytesUsesThePlainLoad()
    {
        // The daemon reads a large torrent from its file, so its prepared
        // resume is trusted only when that file holds exactly the bytes the
        // preparation encoded; the same torrent with reordered keys does not.
        $this->start([[0], ['1']]);
        $torrent = new Torrent($this->announceOnlyTorrent());
        $torrent->comment(str_repeat('x', rTorrent::RTORRENT_PACKET_LIMIT));
        $prepared = rTorrent::preflightTorrentLoad($torrent, true, '', true, false);
        $file = $this->directory . '/large-edit.torrent';
        $prepared['torrent']->save($file);
        $bytes = file_get_contents($file);
        $this->assertSame('d8:announce', substr($bytes, 0, 11));
        $at = 1;
        foreach ([0, 1] as $unused) {
            $colon = strpos($bytes, ':', $at);
            $at = $colon + 1 + (int) substr($bytes, $at, $colon - $at);
        }
        file_put_contents($file, 'd' . substr($bytes, $at, -1) . substr($bytes, 1, $at - 1) . 'e');
        $receipt = null;
        $result = rTorrent::sendTorrent($file, true, true, '', '', true, false, false, null, $receipt, null, false, $prepared['resume_fingerprint']);
        $this->assertEquals($torrent->hash_info(), $result);
        $this->assertEquals(['load.start', 'd.custom'], $this->daemon->calls());
    }

    public function testImportedProgressDoesNotSelectAnEditedCommand()
    {
        $this->start([[0], ['1']]);
        $torrent = new Torrent($this->sessionTorrent());
        $this->assertEquals($torrent->hash_info(), rTorrent::sendTorrent($torrent, true, true, '', '', true, false));
        $this->assertEquals([self::PLAIN, 'd.custom'], $this->daemon->calls());
        $this->assertSame(null, $this->payloadAt(0)->libtorrent_resume);
    }

    public function testARemoteDaemonKeepsThePlainLoadAfterLocalPreparation()
    {
        $this->start([[0], ['1']]);
        $mode = new ReflectionProperty('User', 'localModeInstance');
        if (PHP_VERSION_ID < 80100) {
            $mode->setAccessible(true);
        }
        $previous = $mode->getValue();
        $mode->setValue(null, false);
        try {
            $torrent = new Torrent($this->announceOnlyTorrent());
            $this->assertEquals($torrent->hash_info(), rTorrent::sendTorrent($torrent, true, true, '', '', true, true));
            $this->assertEquals([self::PLAIN, 'd.custom'], $this->daemon->calls());
        } finally {
            $mode->setValue(null, $previous);
        }
    }

    public function testAnExactlyMissingEditedCommandFallsBackWithTheSameReceipt()
    {
        $this->start([self::LISTING, FakeRtorrentDaemon::fault("method '" . self::EDITED . "' not defined", -506), [0], ['1']]);
        $torrent = new Torrent($this->announceOnlyTorrent());
        $pending = null;
        $receipts = [];
        $load = rTorrent::sendTorrent($torrent, true, true, '', '', true, true, true, null, $pending, function ($receipt) use (&$receipts) {
            $receipts[] = $receipt;
            return true;
        });
        $this->assertEquals($torrent->hash_info(), $load);
        $this->assertEquals(['system.listMethods', self::EDITED, self::PLAIN, 'd.custom'], $this->daemon->calls());
        $this->assertEquals(1, count($receipts));
        foreach (array_slice($this->daemon->bodies(), 1) as $body) {
            $this->assertTrue(strpos($body, $receipts[0]['key']) !== false, 'both attempts and readback use the reserved identity');
        }
    }

    public function testAnUnknownEditedReplyDoesNotDispatchASecondLoad()
    {
        $this->start([self::LISTING, null, [0], ['1']]);
        $torrent = new Torrent($this->announceOnlyTorrent());
        $this->assertSame(false, rTorrent::sendTorrent($torrent, true, true, '', '', true, true));
        $this->assertEquals(['system.listMethods', self::EDITED], $this->daemon->calls());
    }

    public function testAnotherFaultCodeWithTheMissingMethodTextDoesNotRepeatTheLoad()
    {
        $this->start([self::LISTING, FakeRtorrentDaemon::fault("method '" . self::EDITED . "' not defined", -501), [0], ['1']]);
        $torrent = new Torrent($this->announceOnlyTorrent());
        $this->assertSame(false, rTorrent::sendTorrent($torrent, true, true, '', '', true, true));
        $this->assertEquals(['system.listMethods', self::EDITED], $this->daemon->calls());
    }

    public function testAMissingEditedLoadMemberStillFallsBackAfterMkdir()
    {
        $success = '<value><array><data><value><i8>0</i8></value></data></array></value>';
        $missing = '<value><struct>'
            . '<member><name>faultCode</name><value><i4>-506</i4></value></member>'
            . '<member><name>faultString</name><value><string>method &apos;' . self::EDITED
            . '&apos; not defined</string></value></member></struct></value>';
        $reply = function ($members) {
            return new FakeRtorrentRawReply('<methodResponse><params><param><value><array><data>'
                . $members . '</data></array></value></param></params></methodResponse>');
        };
        $this->start([self::LISTING, $reply($success . $missing), $reply($success . $success), ['1']]);
        $torrent = new Torrent($this->announceOnlyTorrent());
        $hash = rTorrent::sendTorrent($torrent, true, true, $this->directory, '', true, true, false);
        $this->assertEquals($torrent->hash_info(), $hash);
        $this->assertEquals(['system.listMethods', 'execute', self::EDITED, 'execute', self::PLAIN, 'd.custom'], $this->daemon->calls());
    }

    public function testAPreparedEditPassesItsOwnResumeThroughTheSavedFile()
    {
        $this->checkPreparedEdit(false);
    }

    public function testAChangedRecoveryFileDoesNotUseThePreparedResumeDecision()
    {
        $this->checkPreparedEdit(true);
    }

    public function testChangingTheDataDirectoryInvalidatesPreparedResume()
    {
        $torrent = new Torrent($this->announceOnlyTorrent());
        $prepared = rTorrent::preflightTorrentLoad($torrent, true, '', true, false);
        $other = $this->directory . '/other';
        mkdir($other, 0700);
        $failure = null;
        $this->assertTrue(is_string($prepared['resume_fingerprint']));
        $relocated = rTorrent::preflightTorrentLoad($prepared['torrent'], true, $other, false, false, null, $failure, null, false, $prepared['resume_fingerprint']);
        $this->assertSame(null, $relocated['resume_fingerprint'], 'the original directory proof does not travel with only the metainfo');
        $this->assertSame(null, $failure, 'plain load preparation remains available');
    }

    private function checkPreparedEdit($changed)
    {
        $this->start($changed ? [[0], ['1']] : [self::LISTING, [0], ['1']]);
        $torrent = new Torrent($this->announceOnlyTorrent());
        $prepared = rTorrent::preflightTorrentLoad($torrent, true, '', true, false);
        $file = $this->directory . '/recovery.torrent';
        if ($changed) {
            $prepared['torrent']->comment('changed after preparation');
        }
        $prepared['torrent']->save($file);
        $receipt = null;
        $result = rTorrent::sendTorrent($file, true, true, '', '', true, false, false, null, $receipt, null, false, $prepared['resume_fingerprint'] ?? null);
        $this->assertEquals($torrent->hash_info(), $result);
        $this->assertEquals($changed ? [self::PLAIN, 'd.custom'] : ['system.listMethods', self::EDITED, 'd.custom'], $this->daemon->calls());
        $this->assertTrue(is_file($file), 'the recovery file requested by the caller is retained');
    }

    private function start($replies)
    {
        $this->daemon = new FakeRtorrentDaemon($replies, $this->directory . '/calls');
        $GLOBALS['scgi_port'] = $this->daemon->port();
    }

    private function payloadAt($index)
    {
        $bodies = $this->daemon->bodies();
        preg_match('~<base64>([^<]+)</base64>~', $bodies[$index] ?? '', $match);
        return new Torrent(base64_decode($match[1] ?? ''));
    }
}
