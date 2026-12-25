<?php

require_once(__DIR__ . '/TestCase.php');
require_once(__DIR__ . '/AddTorrentHttpHarness.php');

/**
 * PHP registers at most max_file_uploads file parts of a POST and drops the
 * rest before php/addtorrent.php runs, without counting them. The image
 * allows 100, so a batch of 101 answered for 100 files and the 101st
 * vanished (R3C-03). The add dialog now sends how many files it selected
 * (torrent_file_count), and the answer names the files left out.
 *
 * PHP's own startup warning is only a fallback for clients that send no
 * count: error_get_last() keeps the last startup diagnostic, and PHP-FPM
 * 8.5 with register_argc_argv on raises a deprecation after the warning
 * (measured on the round-3 image, 2026-10-08; the image's FPM pool has
 * turned the directive off since).
 */
final class AddTorrentUploadLimitTest extends TestCase
{
    /** What PHP-FPM 8.5 with register_argc_argv on raises after the upload warning. */
    public const LATER_STARTUP_DIAGNOSTIC = '@trigger_error(\'Deriving $_SERVER["argv"] from the query string is deprecated\', E_USER_DEPRECATED);';

    private $server = null;

    public function tearDown()
    {
        if ($this->server !== null) {
            // PHP's own refusals of the upload are what these cases provoke.
            $diagnostics = $this->server->phpDiagnostics([
                '/Maximum number of allowable file uploads has been exceeded/',
                '/POST Content-Length of [0-9]+ bytes exceeds the limit/',
                '/Deriving \$_SERVER\["argv"\] from the query string is deprecated/']);
            $this->server->close();
            $this->assertSame(
                [],
                $diagnostics,
                'no PHP diagnostic beyond the provoked ones: ' . implode(' | ', $diagnostics),
            );
        }
        $this->server = null;
    }

    public function testTheDialogCountNamesTheFilesBeyondTheLimit()
    {
        $answer = $this->upload(5, 3, 5);
        $this->assertSame(
            ['FailedFile', 'FailedFile', 'FailedFile', 'Failed'],
            $answer['results'],
            'the three registered files keep their results and the rest are one failure',
        );
        $this->assertSame(
            'Not processed: 2 of the 5 selected files (max_file_uploads=3)',
            $answer['names'][3] ?? null,
            'the failure counts the files left out and names the limit',
        );
        $this->assertTrue(
            strpos($this->server->applicationLog(), 'addtorrent: upload incomplete: '
            . 'not processed: 2 of the 5 selected files (max_file_uploads=3)') !== false,
            'the application log records the classified refusal: ' . $this->server->applicationLog(),
        );
        $result = $this->server->request('GET', '/php/addtorrent.php' . strstr($answer['location'], '?'));
        $this->assertTrue(
            strpos($result['body'], 'noty("Not processed: 2 of the 5 selected files '
            . '(max_file_uploads=3) - "+theUILang["addTorrent"+"Failed"],"error");') !== false,
            'the dialog shows the left-out files as an error: ' . $result['body'],
        );
    }

    public function testTheCountSurvivesALaterStartupDiagnostic()
    {
        $answer = $this->upload(5, 3, 5, ['preamble' => self::LATER_STARTUP_DIAGNOSTIC]);
        $this->assertSame(
            'Not processed: 2 of the 5 selected files (max_file_uploads=3)',
            $answer['names'][3] ?? null,
            'a diagnostic after the upload warning cannot hide what the count shows',
        );
    }

    public function testWithoutACountThePhpWarningStillReportsTheDrop()
    {
        $answer = $this->upload(5, 3);
        $this->assertSame(
            ['FailedFile', 'FailedFile', 'FailedFile', 'Failed'],
            $answer['results'],
            'a client without a count still learns that files were left out',
        );
        $this->assertSame(
            'Not processed: the files after the first 3 (max_file_uploads=3)',
            $answer['names'][3] ?? null,
            'from the warning PHP left when nothing replaced it',
        );
    }

    public function testAnUploadWithinTheLimitHasNoLimitFailure()
    {
        foreach ([3, null] as $declared) {
            $answer = $this->upload(3, 3, $declared);
            $this->assertSame(
                ['FailedFile', 'FailedFile', 'FailedFile'],
                $answer['results'],
                'an upload at the limit answers for its files only, count ' . var_export($declared, true),
            );
            $this->assertTrue(
                strpos($this->server->applicationLog(), 'upload incomplete') === false,
                'and logs no refusal, count ' . var_export($declared, true),
            );
            $this->tearDown();
        }
    }

    public function testAnImplausibleCountIsIgnored()
    {
        foreach (['2', 'x', '-1', '1e3', ''] as $declared) {
            $answer = $this->upload(3, 5, $declared);
            $this->assertSame(
                ['FailedFile', 'FailedFile', 'FailedFile'],
                $answer['results'],
                'a count of ' . var_export($declared, true) . ' adds no failure',
            );
            $this->tearDown();
        }
    }

    public function testFilesLostToPostMaxSizeAreCountedWithoutBlamingTheFileLimit()
    {
        $answer = $this->upload(3, 100, 3, ['ini' => self::oversizedPostIni()]);
        $this->assertOversizedPostHandled();
        $this->assertSame(
            ['Failed'],
            $answer['results'],
            'PHP discarded the whole body, and the answer is the one failure',
        );
        $this->assertSame(
            ['Not processed: 3 of the 3 selected files'],
            $answer['names'],
            'it counts the files and does not name a limit that was not reached',
        );
    }

    public function testOversizedPostKeepsJsonResultAndSelectedCountFromQuery()
    {
        $this->server = AddTorrentHttpHarness::forAddTorrent(
            new FakeRtorrentAddTorrentReplies([], [], false),
            ['ini' => self::oversizedPostIni()],
        );
        list($contentType, $body) = AddTorrentHttpHarness::multipart(
            AddTorrentHttpHarness::torrentFiles(['one.torrent', 'two.torrent', 'three.torrent'], str_repeat('x', 512)),
        );
        $response = $this->server->request(
            'POST',
            '/php/addtorrent.php?csrf=token%2B1&torrent_file_count=3&json_results=1',
            $body,
            ['Content-Type' => $contentType],
        );
        $this->assertOversizedPostHandled();
        $this->assertSame(200, $response['code'], 'discarded POST receives JSON directly');
        $this->assertTrue(!isset($response['headers']['location']), 'no result redirect is needed');
        $this->assertSame(['results' => [[
            'status' => 'Failed', 'name' => 'Not processed: 3 of the 3 selected files',
            'missing' => 3, 'selected' => 3,
        ]]], json_decode($response['body'], true), 'the selected count survives the discarded body');
    }

    public function testJsonResultsCountAllFilesWhenPhpDiscardsTheBody()
    {
        $answer = $this->upload(3, 100, 3, [
            'ini' => self::oversizedPostIni(),
            'preamble' => self::LATER_STARTUP_DIAGNOSTIC,
        ], true);
        $this->assertSame(['results' => [[
            'status' => 'Failed', 'name' => 'Not processed: 3 of the 3 selected files',
            'missing' => 3, 'selected' => 3,
        ]]], $answer, 'a later startup diagnostic cannot hide the discarded body');
        $this->assertOversizedPostHandled();
        $this->assertSame([], array_values(preg_grep('/^load[_.]/', $this->server->daemon()->calls())), 'no load is sent');
    }

    public function testAnUnreadBodyDoesNotImplyAFileCountLimitOfZero()
    {
        $answer = $this->upload(2, 0, 2, [
            'ini' => ['max_file_uploads' => '0', 'enable_post_data_reading' => '0'],
        ], true);
        $this->assertSame(['results' => [[
            'status' => 'Failed', 'name' => 'Not processed: 2 of the 2 selected files',
            'missing' => 2, 'selected' => 2,
        ]]], $answer, 'no positive limit was reached');
    }

    public function testJsonResultsWithoutACountReportTheWarningWithoutInventingCounts()
    {
        $answer = $this->upload(3, 2, null, [], true);
        $this->assertSame(['results' => [
            ['status' => 'FailedFile', 'name' => '00.torrent'],
            ['status' => 'FailedFile', 'name' => '01.torrent'],
            ['status' => 'Failed', 'name' => 'Not processed: the files after the first 2 (max_file_uploads=2)'],
        ]], $answer, 'the startup warning reports an unknown shortfall');
    }

    public function testFilesOverUploadMaxFilesizeAlreadyHaveTheirOwnResults()
    {
        $answer = $this->upload(2, 100, 2, ['ini' => ['upload_max_filesize' => '1']], true);
        $this->assertSame(['results' => [
            ['status' => 'Failed', 'name' => '00.torrent'],
            ['status' => 'Failed', 'name' => '01.torrent'],
        ]], $answer, 'received files that failed the size check are not missing');
    }

    /**
     * Upload $count invalid torrents to a server that accepts $limit files,
     * declaring $declared selected files when it is not null.
     */
    private function upload($count, $limit, $declared = null, array $options = [], $json = false)
    {
        $this->server = AddTorrentHttpHarness::forAddTorrent(
            new FakeRtorrentAddTorrentReplies([], [], false),
            array_merge(['ini' => ['max_file_uploads' => (string) $limit]], $options),
        );
        $names = [];
        for ($index = 0; $index < $count; $index++) {
            $names[] = sprintf('%02d.torrent', $index);
        }
        list($contentType, $body) = AddTorrentHttpHarness::multipart(
            AddTorrentHttpHarness::torrentFiles($names, str_repeat('x', 512)),
        );
        $query = $declared === null ? '' : '?torrent_file_count=' . rawurlencode((string) $declared);
        $response = $this->server->request(
            'POST',
            '/php/addtorrent.php' . $query . ($json ? ($query === '' ? '?' : '&') . 'json_results=1' : ''),
            $body,
            ['Content-Type' => $contentType],
        );
        if ($json) {
            $this->assertSame(200, $response['code'], 'the upload answers directly');
            return json_decode($response['body'], true);
        }
        $this->assertSame(302, $response['code'], 'the upload answers with its result redirect');
        $location = $response['headers']['location'] ?? '';
        parse_str((string) substr((string) strstr($location, '?'), 1), $fields);
        return ['location' => $location,
            'results' => $fields['result'] ?? [], 'names' => $fields['name'] ?? []];
    }

    private function assertOversizedPostHandled()
    {
        $this->assertTrue(
            strpos(
                $this->server->applicationLog(),
                'addtorrent: upload incomplete: not processed: 3 of the 3 selected files',
            ) !== false
            && strpos($this->server->applicationLog(), 'max_file_uploads=') === false,
            'addtorrent logged the discarded-body shortfall without blaming max_file_uploads: '
                . $this->server->applicationLog(),
        );
        if (!self::builtInServerRejectsOversizedPost()) {
            $this->assertTrue(
                preg_match('/POST Content-Length of [0-9]+ bytes exceeds the limit/', $this->server->phpErrors()) === 1,
                'PHP < 8.6 discarded the POST body via post_max_size',
            );
        }
    }

    /**
     * PHP 8.6's built-in server answers 413 Request Entity Too Large before
     * invoking the script whenever a POST body exceeds a non-zero
     * post_max_size, even with enable_post_data_reading=0. PHP-FPM 8.6 still
     * invokes php/addtorrent.php with empty $_POST and $_FILES. On PHP 8.6+,
     * post_max_size=0 lifts the limit and enable_post_data_reading=0 leaves
     * $_POST and $_FILES empty (the body stays readable on php://input, which
     * addtorrent.php does not read), so addtorrent.php takes the same branch as
     * under FPM with a discarded body.
     */
    private static function builtInServerRejectsOversizedPost()
    {
        return PHP_VERSION_ID >= 80600;
    }

    private static function oversizedPostIni()
    {
        if (self::builtInServerRejectsOversizedPost()) {
            return ['max_file_uploads' => '100', 'post_max_size' => '0', 'enable_post_data_reading' => '0'];
        }
        return ['max_file_uploads' => '100', 'post_max_size' => '1K'];
    }
}
