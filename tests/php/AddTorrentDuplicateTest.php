<?php

require_once(__DIR__ . '/TestCase.php');
require_once(__DIR__ . '/AddTorrentHttpHarness.php');
require_once(__DIR__ . '/../../php/Torrent.php');

/**
 * php/addtorrent.php reports a torrent the daemon already holds as a
 * duplicate. rtorrent drops a load whose hash it already has before the
 * load's deferred proof can run, so a duplicate .torrent sent anyway could
 * only end Pending after the whole settle window, 2 s each (R3C-04, N6).
 * A hash from the download_list snapshot, or confirmed earlier in the
 * request, is answered without a load once one d.hash read shows it is still
 * there: the snapshot can be stale, and a magnet's hash proves nothing until
 * its stub shows (R4-CORE-01). A new hash still needs its deferred proof for
 * Success, and a magnet needs its stub (O-1).
 *
 * AddTorrentHttpHarness serves addtorrent.php in front of FakeRtorrentDaemon.
 * The tests read either the legacy redirect or the direct JSON result.
 */
class AddTorrentDuplicateTest extends TestCase
{
    public const LOADED = '1111111111111111111111111111111111111111';
    public const FRESH = '2222222222222222222222222222222222222222';

    private $server = null;
    private $daemon = null;
    private $response;

    public function tearDown()
    {
        $this->stop();
    }

    public function testFailedSnapshotRefusesTheWholeAddBeforeAnyLoad()
    {
        $magnet = 'magnet:?xt=urn:btih:' . self::FRESH;
        $results = $this->add(
            [],
            'application/x-www-form-urlencoded',
            'url=' . rawurlencode($magnet),
            [],
            true,
        );
        $this->assertEquals(
            ['Failed'],
            $results,
            'failed download_list is visible as a failed add',
        );
        $this->assertTrue(
            in_array('download_list', $this->daemon->calls(), true),
            'the snapshot was attempted',
        );
        $this->assertTrue(count(array_filter($this->daemon->calls(), function ($method) {
            return strpos($method, 'load_') === 0 || strpos($method, 'load.') === 0;
        })) === 0, 'no load is sent after the failed snapshot');
    }

    public function testAMagnetAlreadyLoadedIsADuplicateNotAnAddition()
    {
        $urls = 'magnet:?xt=urn:btih:' . self::LOADED . '&dn=loaded' . "\n"
            . 'magnet:?xt=urn:btih:' . self::FRESH . "\n"
            . 'magnet:?xt=urn:btih:' . strtolower(self::FRESH);
        $results = $this->add(
            [self::LOADED],
            'application/x-www-form-urlencoded',
            'url=' . rawurlencode($urls),
        );
        $this->assertEquals(
            ['Duplicate', 'Success', 'Duplicate'],
            $results,
            'the loaded magnet and the second copy of the new one are duplicates: ' . json_encode($results),
        );
        $this->assertEquals(3, $this->loadCalls(), 'each magnet was still sent');
    }

    public function testAnUploadedTorrentAlreadyLoadedIsADuplicateWithoutALoad()
    {
        $torrent = $this->torrent($hash);
        $results = $this->upload(
            [self::LOADED, $hash],
            ['one.torrent' => $torrent],
            ['one.torrent'],
            [],
        );
        $this->assertEquals(
            ['Duplicate'],
            $results,
            'a torrent the daemon already holds is answered as a duplicate: ' . json_encode($results),
        );
        $this->assertEquals(
            0,
            $this->loadCalls(),
            'no load is sent that rtorrent would drop before its proof could run',
        );
        $this->assertEquals(0, $this->proofReads(), 'so no settle window is waited out');
        $this->assertEquals(1, $this->presenceReads(), 'one d.hash read confirmed the torrent is still there');
        $this->assertEquals([], $this->kept(), 'the uploaded copy of a duplicate is not kept');
    }

    public function testRandomizingLeavesAPrivateTorrentsHashAlone()
    {
        $torrent = $this->torrent($hash, "\x01", true);
        $results = $this->upload(
            [self::LOADED, $hash],
            ['one.torrent' => $torrent],
            ['one.torrent'],
            [],
            [],
            ['randomize_hash' => '1'],
        );
        $this->assertEquals(
            ['Duplicate'],
            $results,
            'the private torrent keeps its own hash, so a loaded one is still a duplicate: ' . json_encode($results),
        );
        $this->assertEquals(0, $this->loadCalls(), 'and no load is sent for it');
        $this->assertEquals(1, $this->presenceReads(), 'the d.hash read asked for its own hash');
    }

    public function testRandomizingStillGivesAPublicTorrentANewHash()
    {
        $torrent = $this->torrent($hash);
        $results = $this->upload(
            [self::LOADED, $hash],
            ['one.torrent' => $torrent],
            ['one.torrent'],
            [true],
            [],
            ['randomize_hash' => '1'],
        );
        $sent = $this->sentHash();
        $this->assertTrue(
            ($sent !== null) && ($sent !== $hash),
            'rtorrent was sent the public torrent with a new hash: ' . json_encode($sent),
        );
        $this->assertEquals(
            ['Success'],
            $results,
            'so a loaded one is added as a new torrent: ' . json_encode($results),
        );
    }

    /**
     * The snapshot is read when the request starts; the torrent can leave
     * the session before its upload is reached (R4-CORE-01 a).
     */
    public function testASnapshotHashThatLeftTheSessionIsLoadedAgain()
    {
        $torrent = $this->torrent($hash);
        $results = $this->upload(
            [self::LOADED, $hash],
            ['one.torrent' => $torrent],
            ['one.torrent'],
            [true],
            ['absent' => [$hash]],
        );
        $this->assertEquals(
            ['Success'],
            $results,
            'a torrent the snapshot listed but rTorrent no longer holds is added: ' . json_encode($results),
        );
        $this->assertEquals(1, $this->loadCalls(), 'its load was sent');
        $this->assertEquals(['one.torrent'], $this->kept(), 'and its confirmed source is kept');
    }

    public function testAnUnknownPresenceIsNotAnsweredAsADuplicate()
    {
        $torrent = $this->torrent($hash);
        $results = $this->upload(
            [$hash],
            ['one.torrent' => $torrent],
            ['one.torrent'],
            [true],
            ['unknown' => [$hash]],
        );
        $this->assertEquals(
            ['Success'],
            $results,
            'only a d.hash that names the torrent skips its load: ' . json_encode($results),
        );
        $this->assertEquals(1, $this->loadCalls(), 'the load was sent and confirmed by its proof');
    }

    public function testTheSecondCopyInOneUploadIsADuplicate()
    {
        $torrent = $this->torrent($hash);
        $results = $this->upload(
            [self::LOADED],
            ['one.torrent' => $torrent, 'two.torrent' => $torrent],
            ['one.torrent', 'two.torrent'],
            [true],
        );
        $this->assertEquals(
            ['Success', 'Duplicate'],
            $results,
            'the confirmed first copy makes the second a duplicate: ' . json_encode($results),
        );
        $this->assertEquals(1, $this->loadCalls(), 'only the first copy was sent');
        $this->assertEquals(1, $this->proofReads(), 'and confirmed by its deferred proof');
        $this->assertEquals(
            ['one.torrent'],
            $this->kept(),
            'the confirmed source remains and the duplicate copy does not: ' . json_encode($this->kept()),
        );
    }

    public function testANewTorrentNextToADuplicateStillNeedsItsProof()
    {
        $loaded = $this->torrent($loadedHash);
        $fresh = $this->torrent($freshHash, "\x02");
        $results = $this->upload(
            [self::LOADED, $loadedHash],
            ['a.torrent' => $loaded, 'b.torrent' => $fresh],
            ['a.torrent', 'b.torrent'],
            [false],
        );
        $this->assertEquals(
            ['Duplicate', 'Pending'],
            $results,
            'a hash outside the snapshot without its proof stays Pending: ' . json_encode($results),
        );
        $this->assertEquals(1, $this->loadCalls(), 'only the new torrent was sent');
        $this->assertTrue(
            $this->proofReads() > 1,
            'the new load was given the whole settle window: ' . $this->proofReads(),
        );
        $this->assertEquals(
            ['b.torrent'],
            $this->kept(),
            'the unconfirmed new source remains for recovery: ' . json_encode($this->kept()),
        );
    }

    /** rTorrent drops some magnets without a stub; sendMagnet() answers their hash anyway (O-1). */
    public function testADroppedMagnetIsPendingNotSuccess()
    {
        $results = $this->addUrls(
            [],
            ['magnet:?xt=urn:btih:' . self::FRESH . '&dn'],
            [],
            ['dropMagnets' => [self::FRESH]],
        );
        $this->assertEquals(
            ['Pending'],
            $results,
            'a magnet whose stub never shows is not reported as added: ' . json_encode($results),
        );
        $this->assertTrue($this->presenceReads() > 1, 'its stub was looked for through the settle window');
        $this->assertTrue(
            strpos(
                $this->server->applicationLog(),
                'addtorrent: magnet unconfirmed: ' . self::FRESH,
            ) !== false,
            'the unconfirmed magnet is logged: ' . $this->server->applicationLog(),
        );
    }

    public function testAMagnetWhoseStubShowsLateIsStillASuccess()
    {
        $results = $this->addUrls(
            [],
            ['magnet:?xt=urn:btih:' . self::FRESH],
            [],
            ['stubAfter' => 3],
        );
        $this->assertEquals(
            ['Success'],
            $results,
            'a stub that shows within the settle window confirms the magnet: ' . json_encode($results),
        );
        $this->assertEquals(4, $this->presenceReads(), 'three misses, then the stub');
    }

    /**
     * A dropped magnet's hash must not make the torrent of the same hash,
     * later in the batch, a duplicate that is never loaded (R4-CORE-01 b).
     */
    public function testADroppedMagnetDoesNotMakeItsTorrentADuplicate()
    {
        $torrent = $this->torrent($hash);
        $root = sys_get_temp_dir() . '/addtorrent-duplicate-source-' . getmypid();
        @mkdir($root, 0700, true);
        file_put_contents($root . '/same.torrent', $torrent);
        $source = AddTorrentHttpHarness::forDocumentRoot($root);
        try {
            $results = $this->addUrls(
                [self::LOADED],
                ['magnet:?xt=urn:btih:' . $hash . '&dn', $source->url('/same.torrent')],
                [false, true],
                ['dropMagnets' => [$hash]],
            );
        } finally {
            $source->close();
            @unlink($root . '/same.torrent');
            @rmdir($root);
        }
        $this->assertEquals(
            ['Pending', 'Success'],
            $results,
            'the dropped magnet stays unconfirmed and its torrent is loaded: ' . json_encode($results),
        );
        $this->assertEquals(2, $this->loadCalls(), 'both the magnet and the torrent were sent');
    }

    public function testAnUploadRtorrentRefusesIsFailedAndNotKept()
    {
        $torrent = $this->torrent($hash);
        $results = $this->upload(
            [],
            ['one.torrent' => $torrent],
            ['one.torrent'],
            [],
            ['loadFault' => FakeRtorrentDaemon::fault('Could not create download')],
        );
        $this->assertEquals(
            ['Failed'],
            $results,
            'a load rtorrent refused is a failure: ' . json_encode($results),
        );
        $this->assertEquals(1, $this->loadCalls(), 'the upload was sent');
        $this->assertEquals([], $this->kept(), 'the refused copy is not kept');
    }

    public function testAMagnetRtorrentRefusesIsFailed()
    {
        $results = $this->addUrls(
            [],
            ['magnet:?xt=urn:btih:' . self::FRESH],
            [],
            ['loadFault' => FakeRtorrentDaemon::fault('Could not create download')],
        );
        $this->assertEquals(
            ['Failed'],
            $results,
            'a magnet rtorrent refused is a failure: ' . json_encode($results),
        );
        $this->assertEquals(1, $this->loadCalls(), 'the magnet was sent');
    }

    public function testTheResultPageShowsADuplicateAsAnAlert()
    {
        $this->server = AddTorrentHttpHarness::forAddTorrent(
            new FakeRtorrentAddTorrentReplies([], [], false),
        );
        $response = $this->server->request(
            'GET',
            '/php/addtorrent.php?result[]=Duplicate&name[]=x.torrent',
        );
        $this->assertEquals(
            'noty("x.torrent - "+theUILang["addTorrent"+"Duplicate"],"alert");',
            $response['body'],
            'a duplicate is named with its own wording in the alert style',
        );
    }

    public function testAnAddedUploadIsNotKeptWhenUploadsAreNotSaved()
    {
        $torrent = $this->torrent($hash);
        $this->server = AddTorrentHttpHarness::forAddTorrent(
            new FakeRtorrentAddTorrentReplies([], [true], false),
            ['globals' => ['saveUploadedTorrents' => false],
                'preamble' => "define('RTORRENT_LOAD_WAIT_DELAY_US', 20000);"],
        );
        $this->daemon = $this->server->daemon();
        list($contentType, $body) = AddTorrentHttpHarness::multipart(
            AddTorrentHttpHarness::torrentFiles(['one.torrent'], $torrent),
        );
        $response = $this->server->request(
            'POST',
            '/php/addtorrent.php',
            $body,
            ['Content-Type' => $contentType],
        );
        $this->assertTrue(
            strpos($response['headers']['location'] ?? '', 'result[]=Success') !== false,
            'the upload is confirmed before its source is discarded',
        );
        $this->assertEquals(1, $this->loadCalls(), 'the upload reaches the daemon once');
        $this->assertEquals([], $this->kept(), 'the confirmed source is not saved');
    }

    public function testJsonResultsAnswersEveryUploadWithItsName()
    {
        $torrent = $this->torrent($hash);
        $this->upload(
            [],
            ['one.torrent' => $torrent, 'two.torrent' => $torrent],
            ['one.torrent', 'two.torrent'],
            [true],
            [],
            ['torrent_file_count' => '2'],
            '?json_results=1',
        );
        $this->assertSame(200, $this->response['code'], 'the batch answers directly');
        $this->assertTrue(!isset($this->response['headers']['location']), 'no redirect is sent');
        $this->assertEquals(['results' => [
            ['status' => 'Success', 'name' => 'one.torrent'],
            ['status' => 'Duplicate', 'name' => 'two.torrent'],
        ]], json_decode($this->response['body'], true), 'each upload retains its name and status');
        $this->assertEquals(1, $this->loadCalls(), 'only the new hash is loaded');
    }

    public function testJsonResultsCountFilesDroppedByMaxFileUploads()
    {
        $names = ['one.torrent', 'two.torrent', 'three.torrent', 'four.torrent', 'five.torrent'];
        $this->upload(
            [],
            array_fill_keys($names, $this->torrent($hash)),
            $names,
            [true],
            [],
            ['json_results' => '1', 'torrent_file_count' => '5'],
            '',
            ['max_file_uploads' => '2'],
        );
        $this->assertSame(200, $this->response['code'], 'the batch is answered directly');
        $this->assertSame(['results' => [
            ['status' => 'Success', 'name' => 'one.torrent'],
            ['status' => 'Duplicate', 'name' => 'two.torrent'],
            ['status' => 'Failed', 'name' => 'Not processed: 3 of the 5 selected files (max_file_uploads=2)',
                'missing' => 3, 'selected' => 5, 'max_file_uploads' => 2],
        ]], json_decode($this->response['body'], true), 'the missing files follow the two received files');
        $this->assertSame(1, $this->loadCalls(), 'only the first received copy is loaded');
        $this->stop(['/Maximum number of allowable file uploads has been exceeded/']);
    }

    public function testJsonResultsIgnoreInvalidCountsAndReportOnlyAShortfall()
    {
        $torrent = $this->torrent($hash);
        foreach (['2', '1', '3x', "3\n", '1000000000', ['3']] as $count) {
            $this->upload(
                [],
                ['one.torrent' => $torrent, 'two.torrent' => $torrent],
                ['one.torrent', 'two.torrent'],
                [true],
                [],
                [],
                '?json_results=1&' . http_build_query(['torrent_file_count' => $count]),
            );
            $this->assertSame(200, $this->response['code'], 'the upload is answered directly');
            $this->assertSame(['results' => [
                ['status' => 'Success', 'name' => 'one.torrent'],
                ['status' => 'Duplicate', 'name' => 'two.torrent'],
            ]], json_decode($this->response['body'], true), 'no shortfall for count ' . json_encode($count));
        }
    }

    public function testJsonResultsAnswersEveryUrlWithItsName()
    {
        $loaded = 'magnet:?xt=urn:btih:' . self::LOADED;
        $fresh = 'magnet:?xt=urn:btih:' . self::FRESH;
        $this->add(
            [self::LOADED],
            'application/x-www-form-urlencoded',
            'url=' . rawurlencode($loaded . "\n" . $fresh),
            [],
            false,
            [],
            '?json_results=1&torrent_file_count=3',
        );
        $this->assertEquals(['results' => [
            ['status' => 'Duplicate', 'name' => $loaded],
            ['status' => 'Success', 'name' => $fresh],
        ]], json_decode($this->response['body'], true), 'each magnet retains its URL and status');
        $this->assertEquals(2, $this->loadCalls(), 'both magnets are sent');
    }

    public function testJsonResultsCarriesNamesAsData()
    {
        $torrent = $this->torrent($hash);
        $name = "<img src=x>&'x.torrent";
        $invalid = "bad\xFF.torrent";
        $this->upload(
            [],
            [$name => $torrent, $invalid => $torrent],
            [$name, $invalid],
            [true],
            [],
            ['torrent_file_count' => '2'],
            '?json_results=1',
        );
        $body = $this->response['body'];
        $this->assertEquals(['results' => [
            ['status' => 'Success', 'name' => $name],
            ['status' => 'Duplicate', 'name' => 'bad\\xFF.torrent'],
        ]], json_decode($body, true), 'names remain data with invalid bytes safely displayed');
        $this->assertTrue(strpbrk($body, "<>&'") === false, 'no markup characters appear unescaped');
        $this->assertSame('application/json; charset=UTF-8', $this->response['headers']['content-type'] ?? '', 'the response is JSON');
        $this->assertSame('nosniff', $this->response['headers']['x-content-type-options'] ?? '', 'the response forbids sniffing');
    }

    public function testWithoutJsonResultsTheUploadIsStillRedirected()
    {
        $torrent = $this->torrent($hash);
        $result = $this->upload(
            [],
            ['one.torrent' => $torrent, 'two.torrent' => $torrent],
            ['one.torrent', 'two.torrent'],
            [true],
            [],
            ['torrent_file_count' => '2'],
        );
        $this->assertEquals(['Success', 'Duplicate'], $result, 'the redirect carries both results');
        $this->assertSame(302, $this->response['code'], 'the legacy upload redirects');
        $this->assertTrue(strpos($this->response['headers']['location'] ?? '', './addtorrent.php?') === 0, 'the redirect remains relative');
    }

    private function stop(array $expected = [])
    {
        if ($this->server !== null) {
            $diagnostics = $this->server->phpDiagnostics($expected);
            $this->server->close();
            $this->assertSame(
                [],
                $diagnostics,
                'the requests were served without a PHP diagnostic: ' . implode(' | ', $diagnostics),
            );
        }
        $this->server = null;
        $this->daemon = null;
    }

    /**
     * A single file torrent whose info dictionary hashes to the return value.
     * The private flag is a key of that dictionary.
     */
    private function torrent(&$hash, $piece = "\x01", $private = false)
    {
        $info = 'd6:lengthi1e4:name5:a.bin12:piece lengthi16384e6:pieces20:'
            . str_repeat($piece, 20) . ($private ? '7:privatei1e' : '') . 'e';
        $hash = strtoupper(sha1($info));
        $announce = 'http://127.0.0.1:1/announce';
        return 'd8:announce' . strlen($announce) . ':' . $announce . '4:info' . $info . 'e';
    }

    /**
     * Sends one request to addtorrent.php. The daemon reports existing hashes
     * and confirms only the loads selected by $proofs, in load order.
     */
    private function add(
        $loaded,
        $contentType,
        $body,
        $proofs = [],
        $snapshotFails = false,
        $daemon = [],
        $query = '',
        $ini = []
    ) {
        $this->stop();
        $this->server = AddTorrentHttpHarness::forAddTorrent(
            new FakeRtorrentAddTorrentReplies($loaded, $proofs, $snapshotFails, $daemon),
            ['ini' => $ini, 'globals' => ['rpcTimeOut' => 10, 'rpcLogCalls' => false,
                'saveUploadedTorrents' => true],
                // The settle window is a courtesy to the daemon; the fake daemon
                // shows a late stub by read count, so 20 ms polls keep its fourth
                // read far inside a 0.8 s window.
                'preamble' => "define('RTORRENT_LOAD_WAIT_DELAY_US', 20000);"],
        );
        $this->daemon = $this->server->daemon();
        $response = $this->response = $this->server->request(
            'POST',
            '/php/addtorrent.php' . $query,
            $body,
            ['Content-Type' => $contentType],
        );
        $location = $response['headers']['location'] ?? null;
        if ($location === null || !preg_match('`^[^?]*\?(.*)$`', $location, $query)) {
            return ['no redirect: ' . $response['raw']];
        }
        parse_str($query[1], $fields);
        return isset($fields['result']) ? $fields['result'] : [];
    }

    private function loadCalls()
    {
        $calls = $this->daemon->calls();
        $listPos = array_search('download_list', $calls, true);
        $firstLoad = null;
        foreach ($calls as $position => $call) {
            if (strpos($call, 'load_') === 0 || strpos($call, 'load.') === 0) {
                $firstLoad = $position;
                break;
            }
        }
        $this->assertTrue(
            $listPos !== false && ($firstLoad === null || $listPos < $firstLoad),
            'the loaded hashes are read before any load: ' . implode(', ', $calls),
        );
        return count(array_filter($calls, function ($call) {
            return strpos($call, 'load_') === 0 || strpos($call, 'load.') === 0;
        }));
    }

    /** The d.hash reads the daemon was asked for. */
    private function presenceReads()
    {
        return count(array_filter($this->daemon->calls(), function ($call) {
            return $call === 'd.hash' || $call === 'd.get_hash';
        }));
    }

    /** The deferred proof reads the daemon was asked for. */
    private function proofReads()
    {
        return count(array_filter($this->daemon->calls(), function ($call) {
            return $call === 'd.custom' || $call === 'd.get_custom';
        }));
    }

    /**
     * Uploads one file per name, each with the torrent its name maps to in
     * $torrents (name => torrent bytes), to a daemon holding $loaded, after
     * the plain form $fields (name => value).
     */
    private function upload($loaded, $torrents, $names, $proofs, $daemon = [], $fields = [], $query = '', $ini = [])
    {
        $parts = [];
        foreach ($fields as $field => $value) {
            $parts[] = ['name' => $field, 'content' => $value];
        }
        foreach ($names as $name) {
            $parts = array_merge($parts, AddTorrentHttpHarness::torrentFiles([$name], $torrents[$name]));
        }
        list($contentType, $body) = AddTorrentHttpHarness::multipart($parts);
        return $this->add($loaded, $contentType, $body, $proofs, false, $daemon, $query, $ini);
    }

    private function kept()
    {
        return array_values(array_diff(scandir($this->server->profile() . '/torrents'), ['.', '..']));
    }

    /** The info hash of the torrent rtorrent was sent: the load is the only call with a base64 value. */
    private function sentHash()
    {
        foreach ($this->daemon->bodies() as $body) {
            if (preg_match('`<base64>([^<]*)</base64>`', $body, $match)) {
                $torrent = new Torrent(base64_decode($match[1]));
                return $torrent->hash_info();
            }
        }
        return null;
    }

    /** A URL batch, sent like the URL box of the add dialog. */
    private function addUrls($loaded, $urls, $proofs, $daemon)
    {
        return $this->add(
            $loaded,
            'application/x-www-form-urlencoded',
            'url=' . rawurlencode(implode("\n", $urls)),
            $proofs,
            false,
            $daemon,
        );
    }
}
