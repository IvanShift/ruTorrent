<?php

/**
 * Tests for plugins/rutracker_check/trackers/rutracker.php.
 *
 * download_torrent() now runs the four-layer post-API flow (layer1Verdict ->
 * layer 2 announce probe -> forum dump classification -> RuTrackerMetaFetch),
 * so this file needs the layer modules (detector/announce/forumindex,
 * pulled in transitively by rutracker.php itself) plus a recording rTorrent
 * double for layer 4 -- exactly like MetaFetchTest.php's own double, since
 * RuTrackerMetaFetch::begin() is exercised here only far enough to prove it
 * was reached with the right hash; its own internals are MetaFetchTest's job.
 *
 * Absorption remains an active dump-status contract: tor_status 7 maps to the
 * absorbed verdict and message without a separate forum-HTML parser.
 */

define('TESTLIB_HANDLER_STUBS', 1);
require_once(__DIR__ . '/TestLib.php');

class rTorrent
{
    public static $magnets = [];
    public static $sendResult = null;

    public static function sendMagnet($magnet, $isStart, $isAddPath, $directory, $label, $addition = null)
    {
        self::$magnets[] = compact('magnet', 'isStart', 'directory', 'addition');
        return self::$sendResult;
    }
}

require_once(testFindRepoRoot() . '/plugins/rutracker_check/trackers/rutracker.php');

$suite = new StrictTestSuite();
$hash = str_repeat('A', 40);
$newHash = str_repeat('B', 40);
$topicId = 42;
$topicUrl = 'https://rutracker.org/forum/viewtopic.php?t=' . $topicId;
$announceUrl = 'http://bt.t-ru.org/ann?pk=SECRET';
$oldTorrent = new Torrent(strictTorrentRaw('release name', $announceUrl, $topicUrl));

$GLOBALS['tmpState'] = sys_get_temp_dir() . '/chk-handler-' . getmypid();

// Fresh RuTrackerState directory (this also clears the persisted announce
// budget -- cooldown and windowed cap alike -- since both live under it),
// and sane config globals (layer 2 off by default -- individual tests opt
// in). TESTLIB_HANDLER_STUBS never loads conf.php, so every config global
// the handler reads must be set here explicitly.
function hReset()
{
    ruTrackerChecker::reset();
    RuTrackerAnnounce::resetCycle();
    rTorrent::$magnets = [];
    rTorrent::$sendResult = null;
    strictRemoveTree($GLOBALS['tmpState']);
    strictSetPrivateStatic('RuTrackerState', 'dir', $GLOBALS['tmpState']);
    // fetchDump()'s per-process memo (finding 5) is scoped to one real cycle
    // (one update.php/batch_check.php process); this whole test file runs as
    // a single PHP process, so each test here models a fresh cycle and must
    // clear the memo itself, or a later test reusing the same forum id would
    // be served an earlier test's stale dump instead of its own fixture.
    strictSetPrivateStatic('RuTrackerForumIndex', 'memo', []);
    $GLOBALS['updateInterval'] = 60;
    $GLOBALS['rutrackerDeleteCycles'] = 3;
    // 0 is the documented no-pause setting, and probeSleepSeconds() honours
    // it exactly: the jitter goes through probePause()'s clamp together with
    // the pause, so a configured 0 sleeps 0 and no probing test costs wall
    // time.
    //
    // This used to read -3, on the stated ground that "max(0, -3 +
    // random_int(0, 3)) is always 0". Production never grouped it that way:
    // it computed max(0, -3) + random_int(0, 3), i.e. 0..3, so every probing
    // test slept and this file's 27 s of wall time against 0.02 s of CPU was
    // that arithmetic rather than anything the tests do.
    $GLOBALS['rutrackerAnnouncePause'] = 0;
    $GLOBALS['rutrackerAnnounceCap'] = 10;
    $GLOBALS['rutrackerLayer2Enabled'] = false;
}


// t.multicall row shape layer1Verdict() maps into RuTrackerDetector::classify()'s
// [url, enabled, failed, success] fields.
function hAliveRow($host = 'bt.t-ru.org')
{
    return ["http://{$host}/ann?pk=x", 1, 0, 5];
}

function hCandidateRow($host = 'bt.t-ru.org', $failed = 6)
{
    return ["http://{$host}/ann?pk=x", 1, $failed, 0];
}

// Both counters zero: the torrent has not announced in this rTorrent session,
// which is the normal state of a stopped one. RuTrackerDetector calls that
// 'cold' -- no signal either way, as opposed to a tracker that answered badly.
function hColdRow($host = 'bt.t-ru.org')
{
    return ["http://{$host}/ann?pk=x", 1, 0, 0];
}

function hQueueLayer1($rows, $message = '')
{
    // Mirrors the real transport (php/xmlrpc.php): layer1Verdict() issues
    // d.get_tracker_size, t.multicall and d.get_message as ONE request, so
    // the answer is a single flat list -- the row count, each row's 4 values
    // in order, then the message.
    //
    // array_values(), not the row as it comes: array_merge() PRESERVES string
    // keys, so a caller that spells a row out as array('url' => ..., 'enabled'
    // => ...) -- which reads perfectly naturally -- produced a map, not a list.
    // layer1Verdict() then indexed it numerically, found nothing at 1..4, and
    // parsed ZERO rows out of the answer. The verdict came back 'none' either
    // way, so the case still went green while exercising "the multicall answer
    // was unreadable" instead of the branch it names.
    $flat = [count($rows)];
    foreach ($rows as $row) {
        $flat = array_merge($flat, array_values($row));
    }
    $flat[] = $message;
    rXMLRPCRequest::queue('d.get_tracker_size|t.multicall|d.get_message', true, false, $flat);
}

// A positive system.multicall response cut after four scalars. The first value
// is the tracker-count prefix the hardened request will carry; the remaining
// three values are only a prefix of its first tracker row. Returned rather than
// queued: two tests need this exact reply, and a second spelling of it could
// drift away from the first.
function hTruncatedLayer1Reply()
{
    return [
        1,
        'http://bt.t-ru.org/ann?pk=x',
        1,
        0,
    ];
}

function hQueueRawLayer1($values)
{
    rXMLRPCRequest::queue('d.get_tracker_size|t.multicall|d.get_message', true, false, $values);
}

// rememberTopic()'s read, pre-answered as "already known" so its write
// branch never fires -- tests that care about the write exercise
// rememberTopic() directly instead.
function hQueueTopicKnown($topicId)
{
    rXMLRPCRequest::queue('d.get_custom', true, false, [(string) $topicId]);
}

// download_torrent()'s superseded short-circuit reads chk-state and chk-msg
// as ONE paired request ('d.get_custom|d.get_custom'), a key no other read in
// this handler uses. Tests that do not queue it get the double's default
// fault, which is exactly the production "no usable record -> run the normal
// flow" answer; the two tests that exercise the short-circuit queue it with
// hQueueSuperseded() below.
function hQueueSuperseded($successorHash, $state = ruTrackerChecker::STE_NOT_NEED)
{
    rXMLRPCRequest::queue(['d.get_custom', 'd.get_custom'], true, false, [
        (string) $state,
        ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . $successorHash,
    ]);
}

// The message text recorded for the Nth setMessage call, so token assertions
// read as one value while the transport remains independently observable.
function hMessage($index)
{
    $calls = ruTrackerChecker::callsFor('setMessage');
    if (!isset($calls[$index])) {
        return null;
    }
    return $calls[$index]['arguments'][1];
}

function hQueueForum($forumId)
{
    rXMLRPCRequest::queue('d.get_custom', true, false, [(string) $forumId]);
}

// RuTrackerAnnounceTest.php's own bencode fixtures for classify(): a clean
// dict (registered) and a dict with the canonical failure reason
// (unregistered).
function hRegisteredBody()
{
    return 'd8:intervali3021e5:peers6:' . "\x01\x02\x03\x04\x05\x06" . 'e';
}

function hUnregisteredBody()
{
    $reason = RuTrackerAnnounce::UNREGISTERED_FAILURE_REASON;
    return 'd14:failure reason' . strlen($reason) . ':' . $reason . 'e';
}

// Layer1 candidate -> layer2 unregistered -> forum dump carrying $newHash
// under $topicId (layer 3 says "updated") -> RuTrackerMetaFetch::begin()'s
// own successful-load sequence (mirrors MetaFetchTest.php's "begin loads a
// stopped magnet..." queuing). Shared by the two tests that need the full
// four-layer path to actually reach layer 4.
function hQueueMetaFetchFlow($hash, $newHash, $topicId, $forumId = 1106, $rows = null)
{
    hQueueTopicKnown($topicId);
    hQueueLayer1($rows === null ? [hCandidateRow()] : $rows);
    Snoopy::queueAny(200, hUnregisteredBody());
    hQueueForum($forumId);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . $forumId, 200, fiDump($topicId, 0, $newHash));
    rXMLRPCRequest::queue('d.set_custom', true, false, []);         // row found: resetDeletion
    ruTrackerChecker::queueResult('torrentExists', false);               // begin(): collision check, missing
    ruTrackerChecker::queueResult('awaitMetadata', false);                // leave the service fetch pending
    rXMLRPCRequest::queue(
        ['d.get_custom', 'd.get_custom', 'd.get_custom', 'd.is_meta'],
        true,
        false,
        function () use ($hash, $topicId) {
            $deadline = '';
            if (isset(rTorrent::$magnets[0]['addition'])) {
                foreach (rTorrent::$magnets[0]['addition'] as $addition) {
                    if (strpos($addition, 'chk-meta-until,') !== false) {
                        $deadline = substr($addition, strpos($addition, 'chk-meta-until,') + strlen('chk-meta-until,'));
                    }
                }
            }
            return [$hash, (string) (int) $topicId, $deadline, 1];
        },
    );
    rXMLRPCRequest::queue('branch', true, false, [RuTrackerAtomicOwnership::SENTINEL_ACTED]);
    // markOldTorrent: chk-meta-new and chk-meta-until (chk-meta-run removed in M-03)
    rXMLRPCRequest::queue(['d.set_custom', 'd.set_custom'], true, false, []);
}

// --- Active private helper contracts ---------------------------------------

$suite->test('extractTopicId accepts only canonical positive int32 topic IDs', function () {
    foreach ([
        '1' => 1,
        '2147483647' => 2147483647,
        '0' => null,
        '-1' => null,
        '01' => null,
        '+1' => null,
        '2147483648' => null,
        '%201' => null,
        '1%20' => null,
        '1&t[]=1' => null,
    ] as $query => $expected) {
        $actual = strictInvoke('RuTrackerCheckImpl', 'extractTopicId', [
            'https://rutracker.org/forum/viewtopic.php?t=' . $query,
        ]);
        strictAssertSame($expected, $actual, 'topic query t=' . $query);
    }
});

$suite->test('layer1Verdict maps the multicall row plus d.get_message through RuTrackerDetector', function () use ($hash) {
    ruTrackerChecker::reset();
    hQueueLayer1([hAliveRow()], '');
    strictAssertSame('alive', strictInvoke('RuTrackerCheckImpl', 'layer1Verdict', [$hash]), 'alive row');

    ruTrackerChecker::reset();
    hQueueLayer1([hCandidateRow()], 'Tracker: [Failure reason "unregistered"]');
    strictAssertSame(
        'candidate',
        strictInvoke('RuTrackerCheckImpl', 'layer1Verdict', [$hash]),
        'candidate row, non-transport message',
    );

    ruTrackerChecker::reset();
    hQueueLayer1([hCandidateRow()], 'Tracker: [Could not resolve hostname]');
    strictAssertSame(
        'transport',
        strictInvoke('RuTrackerCheckImpl', 'layer1Verdict', [$hash]),
        'transport message',
    );
});

$suite->test('layer1Verdict treats a failed XMLRPC request as retryable, not as "none"', function () use ($hash) {
    ruTrackerChecker::reset();
    // Nothing queued -> the double answers with a fault.
    strictAssertSame(
        'transport',
        strictInvoke('RuTrackerCheckImpl', 'layer1Verdict', [$hash]),
        'a local RPC failure must not be mistaken for a disabled tracker row',
    );
});

// Two rows, one guard: both replies are refused because their LENGTH
// contradicts the tracker count they declare, at the single
// `count($values) !== $expectedValues` return. Every other 'transport' verdict
// in this file leaves layer1Verdict() at a different statement -- the RPC
// fault, the count that is not canonical, the message that is not a string,
// the row URL that is not a string, the counter that will not parse -- so each
// of those stays a case of its own rather than joining this table.
$suite->test('layer1Verdict rejects a reply whose length contradicts its declared tracker count', function () use ($hash) {
    foreach ([
        'a positively parsed reply cut after four scalars' => [
            hTruncatedLayer1Reply(),
            'A positive transport status cannot make an incomplete tracker projection authoritative',
        ],
        'a count of one followed immediately by the message' => [
            [1, ''],
            'A count of one followed immediately by a message is missing its declared tracker row',
        ],
    ] as $label => $case) {
        ruTrackerChecker::reset();
        hQueueRawLayer1($case[0]);

        strictAssertSame(
            'transport',
            strictInvoke('RuTrackerCheckImpl', 'layer1Verdict', [$hash]),
            $label . ': ' . $case[1],
        );
    }
});

$suite->test('layer1Verdict rejects a noncanonical declared tracker count', function () use ($hash) {
    $cases = [
        'leading zero' => '01',
        'leading plus' => '+1',
        'float' => 1.0,
        'object' => new stdClass(),
    ];
    foreach ($cases as $label => $trackerCount) {
        ruTrackerChecker::reset();
        hQueueRawLayer1([$trackerCount, '']);
        strictAssertSame(
            'transport',
            strictInvoke('RuTrackerCheckImpl', 'layer1Verdict', [$hash]),
            $label . ': the row-count command must contribute a canonical nonnegative integer',
        );
    }
});

$suite->test('download_torrent keeps a successful truncated layer1 reply retryable', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    hQueueTopicKnown($topicId);
    hQueueRawLayer1(hTruncatedLayer1Reply());
    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(
        ruTrackerChecker::STE_CANT_REACH_TRACKER,
        $result,
        'A truncated local RPC answer must retry instead of permanently stamping STE_NOT_NEED',
    );
    strictAssertSame([], Snoopy::$requests, 'No network layer runs from an incomplete local projection');
});

$suite->test('layer1Verdict rejects a non-string tracker URL', function () use ($hash) {
    ruTrackerChecker::reset();
    hQueueRawLayer1([1, 123, 1, 6, 0, '']);

    strictAssertSame(
        'transport',
        strictInvoke('RuTrackerCheckImpl', 'layer1Verdict', [$hash]),
        'A tracker row without the daemon URL scalar is not a complete projection',
    );
});

$suite->test('layer1Verdict rejects a non-string download message', function () use ($hash) {
    ruTrackerChecker::reset();
    hQueueRawLayer1([0, new stdClass()]);

    strictAssertSame(
        'transport',
        strictInvoke('RuTrackerCheckImpl', 'layer1Verdict', [$hash]),
        'The final command must contribute its expected message scalar',
    );
});

$suite->test('resolveForum reads chk-forum, treating blank or non-numeric as unknown', function () use ($hash) {
    ruTrackerChecker::reset();
    hQueueForum(1106);
    strictAssertSame(1106, strictInvoke('RuTrackerCheckImpl', 'resolveForum', [$hash]), 'numeric forum id');

    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);
    strictAssertSame(null, strictInvoke('RuTrackerCheckImpl', 'resolveForum', [$hash]), 'blank -> unknown');

    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['not-a-number']);
    strictAssertSame(null, strictInvoke('RuTrackerCheckImpl', 'resolveForum', [$hash]), 'garbage -> unknown');
});

// chk-forum is the persisted RPC custom layer 3 fetches a dump BY, and those
// dump rows are what decide whether the torrent is deleted. ctype_digit() plus
// a bare (int) read "007" as the forum 7 and "0" as the forum 0 -- a dump
// fetched from a forum the stored value never named. A spelling this plugin
// could not have written names no forum, so the crawl is queued instead.
$suite->test('a non-canonical chk-forum names no forum and fetches no dump', function () use ($hash) {
    foreach (['leading zero' => '007', 'zero' => '0', 'plus sign' => '+7',
        'negative' => '-7', 'trailing text' => '7abc', 'overflow' => '2147483648',
        'float' => '7.0', 'hex' => '0x7'] as $label => $stored) {
        ruTrackerChecker::reset();
        rXMLRPCRequest::queue('d.get_custom', true, false, [$stored]);
        strictAssertSame(
            null,
            strictInvoke('RuTrackerCheckImpl', 'resolveForum', [$hash]),
            $label . ': ' . var_export($stored, true) . ' is not a forum id',
        );
    }

    // The control: canonical ids across the whole domain still resolve.
    foreach (['1', '1106', '2147483647'] as $stored) {
        ruTrackerChecker::reset();
        rXMLRPCRequest::queue('d.get_custom', true, false, [$stored]);
        strictAssertSame(
            (int) $stored,
            strictInvoke('RuTrackerCheckImpl', 'resolveForum', [$hash]),
            'a canonical forum id still resolves: ' . $stored,
        );
    }
});

$suite->test('rememberTopic writes chk-topic only when it was blank', function () use ($hash, $topicId) {
    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);
    rXMLRPCRequest::queue('d.set_custom', true, false, []);
    strictInvoke('RuTrackerCheckImpl', 'rememberTopic', [$hash, $topicId]);
    $writes = rXMLRPCRequest::requestsFor('d.set_custom');
    strictAssertSame(1, count($writes), 'one write when blank');
    strictAssertSame(
        [$hash, 'chk-topic', (string) $topicId],
        $writes[0]['commands'][0]->params,
        'writes the resolved topic id',
    );

    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, [(string) $topicId]);
    strictInvoke('RuTrackerCheckImpl', 'rememberTopic', [$hash, $topicId]);
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom')), 'no write when already known');
});

$suite->test('handler topic and deletion writes use the checker ownership helper', function () use ($hash, $topicId) {
    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);
    rXMLRPCRequest::queue('d.set_custom', true, false, []);
    rXMLRPCRequest::queue('d.set_custom', true, false, []);
    strictInvoke('RuTrackerCheckImpl', 'rememberTopic', [$hash, $topicId]);
    strictInvoke('RuTrackerCheckImpl', 'resetDeletion', [$hash]);
    $calls = ruTrackerChecker::callsFor('writeHandlerCustom');
    strictAssertSame(
        [
            [$hash, 'chk-topic', (string) $topicId],
            [$hash, 'chk-del', ''],
        ],
        array_column($calls, 'arguments'),
        'both handler writes pass through the checker ownership guard',
    );
});

$suite->test('resetDeletion clears its own custom field', function () use ($hash) {
    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.set_custom', true, false, []);
    strictInvoke('RuTrackerCheckImpl', 'resetDeletion', [$hash]);
    strictAssertSame(
        [$hash, 'chk-del', ''],
        rXMLRPCRequest::requestsFor('d.set_custom')[0]['commands'][0]->params,
        'chk-del cleared',
    );
});

$suite->test('confirmDeletion increments at most once per interval and reaches STE_DELETED at the cycle cap', function () use ($hash) {
    $now = 1000000;

    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);  // no prior chk-del
    rXMLRPCRequest::queue('d.set_custom', true, false, []);    // chk-del write
    $state = strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, $now, 3600]);
    strictAssertSame(ruTrackerChecker::STE_CANT_REACH_TRACKER, $state, 'first miss: 1/3');
    strictAssertSame(
        [$hash, 'chk-del', '1:' . $now],
        rXMLRPCRequest::requestsFor('d.set_custom')[0]['commands'][0]->params,
        'count starts at 1',
    );
    strictAssertSame('deleting|1/3', hMessage(0), 'the deleting token carries the cycle counter');

    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['2:' . ($now - 10)]); // fresh -> no increment
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);                  // no later healthy verdict
    $state = strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, $now, 3600]);
    strictAssertSame(ruTrackerChecker::STE_CANT_REACH_TRACKER, $state, 'within the interval: no increment');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom')), 'chk-del is untouched inside the interval');
    strictAssertSame('deleting|2/3', hMessage(0), 'the unchanged count is restated, not advanced');

    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['2:' . ($now - 7200)]); // old -> increments to 3
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);                    // no later healthy verdict
    rXMLRPCRequest::queue('d.set_custom', true, false, []);                     // chk-del write
    $state = strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, $now, 3600]);
    strictAssertSame(ruTrackerChecker::STE_DELETED, $state, 'third confirmation reaches the cap');
    strictAssertSame(
        [$hash, 'chk-del', '3:' . $now],
        rXMLRPCRequest::requestsFor('d.set_custom')[0]['commands'][0]->params,
        'count reaches 3',
    );
    strictAssertSame('deleting|3/3', hMessage(0), 'the final cycle is still the deleting token');

    foreach (ruTrackerChecker::callsFor('setMessage') as $call) {
        strictAssertTrue(
            preg_match('/^[a-z-]+\|[^|]+$/', $call['arguments'][1]) === 1,
            'token|parameter, one separator, no prose: ' . $call['arguments'][1],
        );
    }

    $line = strictAssertOneLogMatching(
        ruTrackerChecker::$logs,
        'row missing from the dump for',
        'the consecutive-cycle count is logged',
    );
    strictAssertEnglish($line, 'the deletion-progress line');
    strictAssertTrue(strpos($line, '3 of 3 consecutive cycles') !== false, 'the counts survive the move: ' . $line);
    strictAssertTrue(
        strpos($line, 'tracker confirming the deletion') !== false,
        'so does the tracker confirmation: ' . $line,
    );
    strictAssertTrue(strpos($line, $hash) !== false, 'the line names the torrent');
});

// chk-del is "count:timestamp", and the count alone decides whether a torrent
// reaches STE_DELETED. Read with a bare (int) behind /^(\d+):/, "03" was the
// count 3 -- a non-canonical spelling this plugin never writes, arriving at the
// threshold with fewer real cycles behind it than the count claims. A count
// that cannot be believed restarts rather than counting toward a deletion.
$suite->test('a non-canonical deletion counter reaches no deletion verdict', function () use ($hash) {
    $now = 1000000;
    $GLOBALS['rutrackerDeleteCycles'] = 3;
    foreach (['leading zero' => '03:1000', 'padded count' => ' 3:1000',
        'padded stamp' => '3: 1000', 'leading zero stamp' => '3:01000'] as $label => $stored) {
        ruTrackerChecker::reset();
        rXMLRPCRequest::queue('d.get_custom', true, false, [$stored]); // chk-del
        rXMLRPCRequest::queue('d.get_custom', true, false, ['']);      // no healthy verdict yet
        rXMLRPCRequest::queue('d.set_custom', true, false, []);        // the restart

        strictAssertSame(
            ruTrackerChecker::STE_CANT_REACH_TRACKER,
            strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, $now, 3600]),
            $label . ': a counter nobody can read is not three consecutive cycles',
        );
        $writes = rXMLRPCRequest::requestsFor('d.set_custom');
        strictAssertSame(1, count($writes), $label . ': the counter is rewritten canonically');
        strictAssertSame(
            [$hash, 'chk-del', '1:' . $now],
            $writes[0]['commands'][0]->params,
            $label . ': and it restarts at one rather than resuming a number it could not read',
        );
    }

    // Control: the canonical spelling of the same count still reaches the cap.
    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['2:1000']);
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);
    rXMLRPCRequest::queue('d.set_custom', true, false, []);
    strictAssertSame(
        ruTrackerChecker::STE_DELETED,
        strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, $now, 3600]),
        'a canonical count still reaches the third consecutive cycle',
    );
});

// The same counter, read by the OTHER function: deletionConfirmedOnce() is the
// durable record that a full confirmation run happened, and a settled DELETED
// verdict is held on its word alone whenever layer 2 confirmed nothing -- a
// spent budget, a probe that was never sent, or (since the 2026-09-05 S01
// contract change) one that ran and answered 'uncertain'.
$suite->test(
    'a non-canonical deletion counter is not a settled deletion either',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        foreach (['leading zero' => '03:1000', 'padded' => ' 3:1000',
            'plus sign' => '+3:1000'] as $label => $stored) {
            hReset();
            $GLOBALS['rutrackerLayer2Enabled'] = true;
            $GLOBALS['rutrackerAnnounceCap'] = 0; // the recheck lands on an exhausted budget
            hQueueTopicKnown($topicId);
            hQueueLayer1([hCandidateRow()]);
            hQueueForum(1106);
            Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40)));
            rXMLRPCRequest::queue('d.set_custom', true, false, []);        // forgetForum
            rXMLRPCRequest::queue('d.get_custom', true, false, [$stored]); // chk-del

            strictAssertSame(
                ruTrackerChecker::STE_CANT_REACH_TRACKER,
                RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
                $label . ': an unreadable count is no proof the threshold was ever reached',
            );
        }
    },
);

// Trailing bytes are the member of that family only the anchor refuses.
// '3:1000 junk' matches /^([0-9]+):([0-9]+)/ and "3:1000\n" matches
// /^([0-9]+):([0-9]+)$/ without the /D modifier, so a reader missing either
// half would read a threshold-reaching count out of a value confirmDeletion()
// cannot have written -- and the two readers, which carry the same pattern
// precisely so they cannot disagree about one stored value, would then answer
// differently: settled here, restart there.
$suite->test(
    'a deletion counter with trailing bytes is a counter to neither reader',
    function () use ($hash) {
        $now = 1000000;
        $GLOBALS['rutrackerDeleteCycles'] = 3;
        foreach (['trailing text' => '3:1000 junk',
            'trailing newline' => "3:1000\n"] as $label => $stored) {
            // confirmDeletion(): the count restarts rather than resuming.
            ruTrackerChecker::reset();
            rXMLRPCRequest::queue('d.get_custom', true, false, [$stored]); // chk-del
            rXMLRPCRequest::queue('d.get_custom', true, false, ['']);      // no healthy verdict yet
            rXMLRPCRequest::queue('d.set_custom', true, false, []);        // the restart
            strictAssertSame(
                ruTrackerChecker::STE_CANT_REACH_TRACKER,
                strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, $now, 3600]),
                $label . ': trailing bytes are not three consecutive cycles',
            );
            $writes = rXMLRPCRequest::requestsFor('d.set_custom');
            strictAssertSame(1, count($writes), $label . ': the counter is rewritten canonically');
            strictAssertSame(
                [$hash, 'chk-del', '1:' . $now],
                $writes[0]['commands'][0]->params,
                $label . ': and it restarts at one rather than resuming what it could not read',
            );

            // deletionConfirmedOnce(): the same value is no settled deletion
            // either. chk-stime is queued as a stamp OLDER than the counter's, so
            // a reader that accepted the value would find the run unbroken and
            // answer true -- which is the disagreement this pins.
            ruTrackerChecker::reset();
            rXMLRPCRequest::queue('d.get_custom', true, false, [$stored]); // chk-del
            rXMLRPCRequest::queue('d.get_custom', true, false, ['999']);   // chk-stime
            strictAssertSame(
                false,
                strictInvoke('RuTrackerCheckImpl', 'deletionConfirmedOnce', [$hash]),
                $label . ': and it is no record of a completed confirmation run',
            );
        }
    },
);

// Finding 3: conf.php documents $updateInterval = 0 as "disable the
// scheduler", but manual batch_check.php clicks still call confirmDeletion()
// with $updateInterval * 60 -- i.e. 0. Without a floor the per-cycle cap
// never holds, so repeated manual clicks could reach STE_DELETED in three
// clicks instead of three real cycles.
$suite->test('confirmDeletion floors a zero interval so the per-cycle cap survives a disabled scheduler', function () use ($hash) {
    $now = 1000000;

    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);
    rXMLRPCRequest::queue('d.set_custom', true, false, []);
    $state = strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, $now, 0]);
    strictAssertSame(ruTrackerChecker::STE_CANT_REACH_TRACKER, $state, 'first click: 1/3');
    strictAssertSame(
        [$hash, 'chk-del', '1:' . $now],
        rXMLRPCRequest::requestsFor('d.set_custom')[0]['commands'][0]->params,
        'count starts at 1',
    );

    // A second click the very same instant (interval "disabled" -> 0) must
    // not be free to advance the count: the floor still applies.
    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['1:' . $now]);
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);
    $state = strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, $now, 0]);
    strictAssertSame(ruTrackerChecker::STE_CANT_REACH_TRACKER, $state, 'same-instant re-click stays at 1/3');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom')), 'chk-del remains untouched');

    // A third click 30 seconds later is still well inside the floor.
    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['1:' . $now]);
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);
    $state = strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, $now + 30, 0]);
    strictAssertSame(ruTrackerChecker::STE_CANT_REACH_TRACKER, $state, 'still 1/3, thirty seconds later');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom')), 'three clicks in a row must not touch chk-del');
});

$suite->test('nonpositive deletion cycles settle exactly one recorded confirmation', function () use ($hash) {
    $now = 1000000;
    try {
        foreach ([0, -5] as $configuredCycles) {
            hReset();
            $GLOBALS['rutrackerDeleteCycles'] = $configuredCycles;
            rXMLRPCRequest::queue('d.get_custom', true, false, ['']);
            rXMLRPCRequest::queue('d.set_custom', true, false, []);
            strictAssertSame(
                ruTrackerChecker::STE_DELETED,
                strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, $now, 3600]),
                'one observed missing row completes the floored one-cycle run',
            );
            strictAssertSame(
                [$hash, 'chk-del', '1:' . $now],
                rXMLRPCRequest::requestsFor('d.set_custom')[0]['commands'][0]->params,
                'the settled verdict records one actual confirmation',
            );
            strictAssertSame(
                [$hash, ruTrackerChecker::CHKMSG_DELETING . '|1/1'],
                ruTrackerChecker::callsFor('setMessage')[0]['arguments'],
                'the UI shows one of one, never zero or negative cycles',
            );

            hReset();
            $GLOBALS['rutrackerDeleteCycles'] = $configuredCycles;
            rXMLRPCRequest::queue('d.get_custom', true, false, ['0:1000']);
            rXMLRPCRequest::queue('d.get_custom', true, false, ['999']);
            strictAssertSame(
                false,
                strictInvoke('RuTrackerCheckImpl', 'deletionConfirmedOnce', [$hash]),
                'a zero-count record cannot reaffirm a settled deletion',
            );
        }
    } finally {
        hReset();
    }
});

$suite->test('classifyDump follows the design table order for a found row, and null means the row is missing', function () use ($topicId) {
    $localHash = str_repeat('A', 40);
    $newHash = str_repeat('B', 40);
    $rowOf = function ($status, $hash) use ($topicId) {
        return [$topicId => ['tor_status' => $status, 'info_hash' => $hash, 'seeders' => 1]];
    };
    $classify = function ($rows) use ($topicId, $localHash) {
        return strictInvoke('RuTrackerCheckImpl', 'classifyDump', [$rows, $topicId, $localHash]);
    };

    strictAssertSame(null, $classify([]), 'missing row');
    strictAssertSame(['verdict' => 'absorbed', 'status' => 7], $classify($rowOf(7, $newHash)), 'absorbed');
    strictAssertSame(['verdict' => 'closed', 'status' => 1], $classify($rowOf(1, $newHash)), 'closed (1)');
    strictAssertSame(['verdict' => 'closed', 'status' => 5], $classify($rowOf(5, $newHash)), 'closed (5)');
    strictAssertSame(['verdict' => 'unknown', 'status' => 9], $classify($rowOf(9, $newHash)), 'ambiguous status');
    strictAssertSame(['verdict' => 'unknown', 'status' => 42], $classify($rowOf(42, $newHash)), 'unrecognised status');
    strictAssertSame(['verdict' => 'uptodate', 'status' => 0], $classify($rowOf(0, $localHash)), 'hash matches');
    strictAssertSame(
        ['verdict' => 'updated', 'status' => 0, 'newHash' => $newHash],
        $classify($rowOf(0, $newHash)),
        'valid status, hash differs',
    );
});

// --- download_torrent(): the four-layer flow, end to end --------------------

$suite->test('an unrecognised url is declined without any request', function () {
    ruTrackerChecker::reset();
    $result = RuTrackerCheckImpl::download_torrent('not a rutracker url', str_repeat('A', 40), null);
    strictAssertSame(ruTrackerChecker::STE_DECLINED, $result, 'no topic id -> not this handler');
    strictAssertSame([], rXMLRPCRequest::$requests, 'no request attempted');
});

$suite->test('1: layer1 alive short-circuits with no HTTP requests and resets chk-del', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    hQueueTopicKnown($topicId);
    hQueueLayer1([hAliveRow()]);
    rXMLRPCRequest::queue('d.set_custom', true, false, []); // resetDeletion

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_UPTODATE, $result, 'alive -> up to date');
    strictAssertSame([], Snoopy::$requests, 'layer 1 makes no HTTP requests at all');
    $writes = rXMLRPCRequest::requestsFor('d.set_custom');
    strictAssertSame([$hash, 'chk-del', ''], $writes[0]['commands'][0]->params, 'chk-del reset');
    strictAssertSame('', hMessage(0), 'chk-msg cleared through the checker seam');
});

// The host test that reads a TOPIC url was a fifth hand-written copy of "is
// this RuTracker?", anchored at the start of the host and unaware of
// rutracker.cc. So a comment of the form the site's own links take --
// https://www.rutracker.org/forum/viewtopic.php?t=N -- did not parse, the
// handler answered STE_NOT_NEED, and the scheduler wrote "no need to check"
// permanently for a torrent that was perfectly ordinary.
$suite->test('a topic URL on any of RuTracker\'s own hosts is read, not dismissed', function () use ($hash, $topicId, $announceUrl) {
    foreach ([
        'https://www.rutracker.org/forum/viewtopic.php?t=' . $topicId => 'the www host the site itself links to',
        'https://rutracker.cc/forum/viewtopic.php?t=' . $topicId => 'the .cc domain, which the detector has always known',
        'https://RuTracker.ORG/forum/viewtopic.php?t=' . $topicId => 'and case is not a difference',
    ] as $url => $why) {
        hReset();
        hQueueTopicKnown($topicId);
        hQueueLayer1([hAliveRow()]);
        rXMLRPCRequest::queue('d.set_custom', true, false, []); // resetDeletion

        $torrent = new Torrent(strictTorrentRaw('release name', $announceUrl, $url));
        strictAssertSame(
            ruTrackerChecker::STE_UPTODATE,
            RuTrackerCheckImpl::download_torrent($url, $hash, $torrent),
            $why . ': the check runs',
        );
    }

    // A host that merely looks like one is still refused, and refused before
    // anything is asked of the daemon. The torrent's own comment has to be a
    // look-alike too: the handler falls back to it when the URL it was handed
    // does not parse, and the ordinary fixture carries a real topic URL that
    // would rescue this case and hide what is being tested.
    hReset();
    $lookalike = 'https://rutracker.org.evil.example/forum/viewtopic.php?t=' . $topicId;
    $strangerTorrent = new Torrent(strictTorrentRaw('release name', 'http://bt.t-ru.org/ann?pk=SECRET', $lookalike));
    strictAssertSame(
        ruTrackerChecker::STE_DECLINED,
        RuTrackerCheckImpl::download_torrent($lookalike, $hash, $strangerTorrent),
        'a look-alike host is not a topic URL',
    );
    strictAssertSame([], rXMLRPCRequest::$requests, 'and nothing is asked about it');
});

$suite->test('2: layer1 candidate + layer2 registered -> up to date via exactly one passkey-less announce', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    Snoopy::queueAny(200, hRegisteredBody());
    rXMLRPCRequest::queue('d.set_custom', true, false, []); // resetDeletion

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_UPTODATE, $result, 'registered -> up to date');
    $deletionWrites = rXMLRPCRequest::requestsFor('d.set_custom');
    strictAssertSame(1, count($deletionWrites), 'registered announce resets deletion once');
    strictAssertSame(
        [$hash, 'chk-del', ''],
        $deletionWrites[0]['commands'][0]->params,
        'registered announce clears the deletion count',
    );
    $messages = ruTrackerChecker::callsFor('setMessage');
    strictAssertSame(1, count($messages), 'registered announce clears the prior message once');
    strictAssertSame(
        [$hash, ''],
        $messages[0]['arguments'],
        'registered announce clears chk-msg for the same hash',
    );
    strictAssertSame(1, count(Snoopy::$requests), 'exactly one announce request');
    strictAssertTrue(strpos(Snoopy::$requests[0][1], 'pk=') === false, 'passkey stripped from the probe URL');
    strictAssertTrue(strpos(Snoopy::$requests[0][1], 'event=stopped') !== false, 'probe carries event=stopped');

    // The User-Agent is part of the probe identity, and getting it wrong is
    // not a degraded probe but a dead layer: Cloudflare fronts the announce
    // hosts and answers 403 to browser agents, which is what the shared
    // default sent for six days of log while every probe came back
    // inconclusive and STE_DELETED stayed unreachable.
    //
    // What THIS covers is the handler end of the wiring: that download_torrent
    // asks for the announce agent rather than letting the default stand. It
    // runs against TestLib's own makeClient, so it cannot see the production
    // body -- reverting that to an unconditional browser agent leaves this
    // test green. The other half is
    // CheckerTest::testMakeClientSendsTheAgentItWasGivenAndOtherwiseTheBrowser,
    // which loads the real class; both mutations are covered only by the pair.
    strictAssertSame(
        [RuTrackerAnnounce::PROBE_USER_AGENT],
        ruTrackerChecker::$agents,
        'the probe was asked for with the announce agent, not the browser default',
    );
    strictAssertSame(
        [RuTrackerAnnounce::PROBE_USER_AGENT],
        Snoopy::$agentsLog,
        'and the client that fetched actually carried it',
    );
    strictAssertSame(
        false,
        (bool) preg_match('/Mozilla|Chrome/i', Snoopy::$agentsLog[0]),
        'nothing a browser would send reaches an announce host',
    );

    // The operator's only window into an unattended hourly job, asserted on
    // the scenario that produced it rather than on a second run of the same
    // setup: the log is a contract too, and a replay of an identical fixture
    // proves nothing the original could not.
    $line = strictAssertOneLogMatching(ruTrackerChecker::$logs, 'layer2 verdict=', 'the probe answer is logged');
    strictAssertEnglish($line, 'the layer-2 verdict line');
    strictAssertTrue(strpos($line, 'layer2 verdict=registered') !== false, 'the classified answer: ' . $line);
    strictAssertTrue(strpos($line, 'http=200') !== false, 'the HTTP status the answer came with: ' . $line);
    strictAssertTrue(strpos($line, 'pk=') === false, 'the probe URL never reaches the log: ' . $line);
});

$suite->test('3: layer1 candidate + layer2 unregistered + dump with a new hash begins the metadata fetch', function () use ($hash, $newHash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    rTorrent::$sendResult = $newHash;
    hQueueMetaFetchFlow($hash, $newHash, $topicId);

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_META_PENDING, $result, 'a new hash starts the metadata fetch');
    strictAssertSame(1, count(rTorrent::$magnets), 'exactly one magnet sent');
    strictAssertTrue(
        strpos(rTorrent::$magnets[0]['magnet'], 'magnet:?xt=urn:btih:' . $newHash) === 0,
        'magnet targets the new hash',
    );

    // Layer 4's opening lines, including the topic id -- the only place the
    // handler-to-begin() wiring is pinned at all.
    $line = strictAssertOneLogMatching(ruTrackerChecker::$logs, 'metafetch: begin', 'layer 4 announces itself');
    strictAssertEnglish($line, 'the layer-4 start line');
    strictAssertTrue(strpos($line, $hash) !== false, 'the old hash: ' . $line);
    strictAssertTrue(strpos($line, $newHash) !== false, 'the new hash: ' . $line);
    strictAssertTrue(strpos($line, 'topic=' . $topicId) !== false, 'the topic id: ' . $line);
    $loaded = strictAssertOneLogMatching(
        ruTrackerChecker::$logs,
        'loaded the metadata stub',
        'the successful load is logged',
    );
    strictAssertEnglish($loaded, 'the layer-4 stub load line');
    strictAssertTrue(strpos($loaded, $newHash) !== false, 'the loaded stub hash: ' . $loaded);
});

$suite->test('4: dump row tor_status=7 is absorbed, with the topic id tokenised into chk-msg', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    hQueueForum(1106);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump($topicId, 7, str_repeat('C', 40)));
    rXMLRPCRequest::queue('d.set_custom', true, false, []); // row found: resetDeletion

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_ABSORBED, $result, 'tor_status 7 -> absorbed');
    $writes = rXMLRPCRequest::requestsFor('d.set_custom');
    strictAssertSame(1, count($writes), 'only the handler-owned chk-del reset uses XMLRPC');
    strictAssertSame('', hMessage(0), 'the stale message is cleared first');
    strictAssertSame(
        ruTrackerChecker::CHKMSG_ABSORBED . '|' . $topicId,
        hMessage(1),
        'the bare topic id, not a URL: init.js builds the link itself',
    );
});

$suite->test('4b: a closed/duplicate dump row tokenises its tor_status and is terminal', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    hQueueForum(1106);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump($topicId, 5, str_repeat('C', 40)));
    rXMLRPCRequest::queue('d.set_custom', true, false, []); // row found: resetDeletion

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_NOT_NEED, $result, 'tor_status 5 -> nothing to do');
    strictAssertSame(
        ruTrackerChecker::CHKMSG_TOPIC_STATUS . '|5',
        hMessage(1),
        'the raw tor_status is the only parameter',
    );

    // Layer 3's three log lines, on the run that produced them.
    $joined = implode("\n", ruTrackerChecker::$logs);
    strictAssertTrue(
        strpos($joined, 'layer3 forum=1106 from the chk-forum cache') !== false,
        'the forum id\'s source: ' . $joined,
    );
    strictAssertTrue(
        strpos($joined, 'layer3 dump forum=1106 fetched, 1 rows') !== false,
        'what the dump returned: ' . $joined,
    );
    strictAssertTrue(
        strpos($joined, 'layer3 topic=' . $topicId . ' verdict=closed tor_status=5') !== false,
        'the classification decision: ' . $joined,
    );
    foreach (ruTrackerChecker::$logs as $line) {
        strictAssertEnglish($line, 'every layer-3 log line');
    }
});

$suite->test('5: dump row with an ambiguous tor_status (9) is retried, not acted on, but still resets chk-del', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    hQueueForum(1106);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump($topicId, 9, str_repeat('C', 40)));
    rXMLRPCRequest::queue('d.set_custom', true, false, []); // row found: resetDeletion

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_CANT_REACH_TRACKER, $result, 'ambiguous status is retried, not acted on');
    $writes = rXMLRPCRequest::requestsFor('d.set_custom');
    strictAssertSame(
        [$hash, 'chk-del', ''],
        $writes[0]['commands'][0]->params,
        'row present -> chk-del reset even though the verdict itself is ambiguous',
    );
    strictAssertSame('', hMessage(0), 'stale deletion-progress message cleared');
});

$suite->test('6: dump row with a matching hash is up to date and resets chk-del', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    hQueueForum(1106);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump($topicId, 0, $hash));
    rXMLRPCRequest::queue('d.set_custom', true, false, []); // resetDeletion

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_UPTODATE, $result, 'matching hash -> up to date');
    $writes = rXMLRPCRequest::requestsFor('d.set_custom');
    strictAssertSame([$hash, 'chk-del', ''], $writes[0]['commands'][0]->params, 'chk-del reset');
    strictAssertSame('', hMessage(0), 'chk-msg cleared');
});

$suite->test('7: missing row + tracker-confirmed + a stale chk-del count reaches STE_DELETED', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    $now = time();
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    Snoopy::queueAny(200, hUnregisteredBody());
    hQueueForum(1106);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40))); // our topic absent
    rXMLRPCRequest::queue('d.set_custom', true, false, []);                    // forgetForum (chk-forum)
    rXMLRPCRequest::queue('d.get_custom', true, false, ['2:' . ($now - 7200)]); // confirmDeletion read: old
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);                    // no later healthy verdict
    rXMLRPCRequest::queue('d.set_custom', true, false, []);                    // chk-del write

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_DELETED, $result, 'third stale-row confirmation -> deleted');
    strictAssertTrue(in_array($topicId, RuTrackerForumIndex::takeQueuePeek(), true), 'topic re-queued for forum resolution');
});

$suite->test('8: missing row + tracker-confirmed + a fresh chk-del count does not increment', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    $now = time();
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    Snoopy::queueAny(200, hUnregisteredBody());
    hQueueForum(1106);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40)));
    rXMLRPCRequest::queue('d.get_custom', true, false, ['2:' . ($now - 10)]); // fresh: less than the interval ago
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);                 // no later healthy verdict

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_CANT_REACH_TRACKER, $result, 'still pending, not deleted');
    $writes = rXMLRPCRequest::requestsFor('d.set_custom');
    strictAssertSame(
        0,
        count($writes),
        'a manual re-check within the interval cannot advance chk-del or clear chk-forum',
    );
    strictAssertSame('deleting|2/3', hMessage(0), 'the progress message is restated through the checker seam');
});

$suite->test('9: with layer 2 disabled a missing row can never reach STE_DELETED', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset(); // layer 2 disabled by default
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    hQueueForum(1106);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40)));
    rXMLRPCRequest::queue('d.set_custom', true, false, []); // forgetForum

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_CANT_REACH_TRACKER, $result, 'never deleted without an independent tracker confirmation');
    strictAssertSame(
        [['fetchComplex', RuTrackerForumIndex::DUMP_URL . '1106']],
        Snoopy::$requests,
        'layer 2 disabled: only the dump fetch happens, no announce attempted',
    );
    foreach (rXMLRPCRequest::requestsFor('d.set_custom') as $write) {
        strictAssertTrue($write['commands'][0]->params[1] !== 'chk-del', 'chk-del must never be touched without layer 2');
    }
    // Diagnostics only: nothing here is worth a sentence in the UI, so
    // chk-msg is cleared (never left carrying a stale token) and the reason
    // goes to the debug log instead.
    strictAssertSame('', hMessage(0), 'the unconfirmed-miss notice clears chk-msg instead of writing prose');
    $line = strictAssertOneLogMatching(
        ruTrackerChecker::$logs,
        'row missing from the dump, but the tracker never confirmed deletion',
        'the reason is logged, not shown',
    );
    strictAssertTrue(strpos($line, $hash) !== false, 'the log line names the torrent');
    strictAssertEnglish($line, 'the unconfirmed-miss diagnostic');
});

$suite->test('10: an unresolved forum queues the topic for the crawl and stays retryable', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']); // resolveForum: blank

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_CANT_REACH_TRACKER, $result, 'forum unknown -> retry later');
    strictAssertSame([$topicId], RuTrackerForumIndex::takeQueuePeek(), 'topic queued for the forum crawl');
    strictAssertSame([], Snoopy::$requests, 'no dump fetch is attempted without a forum id');
    strictAssertSame('', hMessage(0), 'a queued-for-sweep notice is diagnostics, so chk-msg is cleared');
    $line = strictAssertOneLogMatching(
        ruTrackerChecker::$logs,
        'forum unknown for topic',
        'the notice is logged instead',
    );
    strictAssertTrue(
        strpos($line, 'queued for a sweep') !== false,
        'the notice still says the topic was queued: ' . $line,
    );
    strictAssertEnglish($line, 'the unknown-forum diagnostic');
});

$suite->test('11: regression -- nothing in the flow ever requests rutracker.org', function () use ($hash, $newHash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    rTorrent::$sendResult = $newHash;
    hQueueMetaFetchFlow($hash, $newHash, $topicId);

    RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertTrue(count(Snoopy::$requests) > 0, 'sanity: the flow actually made HTTP requests');
    foreach (Snoopy::$requests as $request) {
        strictAssertTrue(!preg_match('/rutracker\.org/i', $request[1]), 'no request ever targets rutracker.org: ' . $request[1]);
    }
});

$suite->test('12: layer2 enabled but the announce budget denies the probe -- no announce, no deletion, stays retryable', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    $GLOBALS['rutrackerAnnounceCap'] = 0; // cap exhausted before any probe is attempted
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    hQueueForum(1106);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40))); // our topic absent
    rXMLRPCRequest::queue('d.set_custom', true, false, []); // forgetForum

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_CANT_REACH_TRACKER, $result, 'budget denial cannot conclude deletion, only retry');
    strictAssertSame(
        [['fetchComplex', RuTrackerForumIndex::DUMP_URL . '1106']],
        Snoopy::$requests,
        'budget denied the probe: only the dump fetch happens, no announce request is issued',
    );
    foreach (rXMLRPCRequest::requestsFor('d.set_custom') as $write) {
        strictAssertTrue($write['commands'][0]->params[1] !== 'chk-del', 'chk-del must never be touched without an independent tracker confirmation');
    }
});

// init.js appends chk-msg to whatever chk-state is current, so a token an
// earlier cycle stored describes a verdict that may no longer be the one on
// screen. The sharpest pairing is "No need" under "the topic is missing from
// the forum list; confirmation cycle 2/3" -- two statements that cannot both
// be about the same torrent.
$suite->test('an exit that changes the verdict clears the sentence that explained the old one', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    foreach ([
        // rTorrent itself blames the network. A missing enabled row is the
        // separate H05 no-signal case and preserves the old verdict/message.
        'the tracker cannot be reached at all' => [
            'rows' => [hCandidateRow()],
            'message' => 'Tracker: [Could not connect to server]',
            'state' => ruTrackerChecker::STE_CANT_REACH_TRACKER,
        ],
    ] as $label => $case) {
        hReset();
        hQueueTopicKnown($topicId);
        hQueueLayer1($case['rows'], isset($case['message']) ? $case['message'] : '');

        strictAssertSame(
            $case['state'],
            RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
            $label . ': the verdict changes',
        );
        $writes = rXMLRPCRequest::requestsFor('d.set_custom');
        strictAssertSame(0, count($writes), $label . ': no handler-owned custom write follows');
        strictAssertSame(
            '',
            hMessage(0),
            $label . ': the stale sentence is cleared through the checker seam',
        );
    }
});

// --- S01: an uncertain announce no longer vetoes the independent dump -------
//
// Contract change of 2026-09-05, not a bug fix. The old rule was written down
// on purpose (plan Task 11: "uncertain -> STE_CANT_REACH_TRACKER", repeated by
// its reference implementation), and it is replaced on purpose: layer 3 reads
// a different host, needs neither passkey nor announce budget, and answers a
// question layer 2 was not asked. An announce that taught this cycle nothing
// is no reason to throw that answer away.
//
// What is deliberately NOT relaxed: an uncertain answer confirms nothing. It
// can never start or advance a deletion count, and it re-affirms an already
// settled DELETED only through deletionConfirmedOnce(), which re-reads the
// counter AND chk-stime on this very cycle.

$suite->test(
    'uncertain announce permits an independent absorbed dump row',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        hReset();
        $GLOBALS['rutrackerLayer2Enabled'] = true;
        hQueueTopicKnown($topicId);
        hQueueLayer1([hCandidateRow()]);
        Snoopy::queueAny(403, '');
        hQueueForum(1106);
        Snoopy::queue(
            RuTrackerForumIndex::DUMP_URL . '1106',
            200,
            fiDump($topicId, 7, str_repeat('C', 40)),
        );
        rXMLRPCRequest::queue('d.set_custom', true, false, []);
        $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);
        strictAssertSame(
            ruTrackerChecker::STE_ABSORBED,
            $result,
            'the independent dump row determines absorption',
        );
        strictAssertSame(
            2,
            count(Snoopy::$requests),
            'both the announce and the forum dump really ran',
        );
    },
);

// The rewrite of the old test 13. Its fixture is kept -- a bencode dict with a
// failure reason that is NOT the measured "unregistered" text, e.g. a
// rate-limit notice, which classify() calls 'uncertain' -- but its assertion
// "layer 3 never reached" was never proved by it: with no chk-forum queued the
// old case stopped at an UNREADABLE forum field, so it passed under both the
// old contract and the new one. Now the forum and the dump really are there.
$suite->test(
    '13: an unmatched failure reason confirms nothing, and no longer vetoes layer 3',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        hReset();
        $GLOBALS['rutrackerLayer2Enabled'] = true;
        hQueueTopicKnown($topicId);
        hQueueLayer1([hCandidateRow()]);
        $rateLimited = 'Too many requests, slow down';
        Snoopy::queueAny(200, 'd14:failure reason' . strlen($rateLimited) . ':' . $rateLimited . 'e');
        hQueueForum(1106);
        // The row IS in the dump and up to date, which only layer 3 can know.
        Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump($topicId, 0, $hash));
        rXMLRPCRequest::queue('d.set_custom', true, false, []); // row found: resetDeletion

        $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

        strictAssertSame(
            ruTrackerChecker::STE_UPTODATE,
            $result,
            'the dump answers on its own; the unmatched failure reason is not a veto',
        );
        strictAssertSame(
            2,
            count(Snoopy::$requests),
            'the announce probe ran AND the forum dump was fetched',
        );
        $line = strictAssertOneLogMatching(
            ruTrackerChecker::$logs,
            'layer2 verdict=',
            'the inconclusive classification is still logged',
        );
        strictAssertTrue(
            strpos($line, 'layer2 verdict=uncertain') !== false,
            'and it is named as uncertain: ' . $line,
        );
        strictAssertEnglish($line, 'the layer-2 verdict line');
        foreach (rXMLRPCRequest::requestsFor('d.set_custom') as $write) {
            strictAssertTrue(
                $write['commands'][0]->params[1] !== 'chk-del'
                || $write['commands'][0]->params[2] === '',
                'an uncertain layer 2 never contributes to a deletion count',
            );
        }
    },
);

// Every shape classify() calls 'uncertain': a transport failure, the three
// refusal statuses seen on this fleet, a 200 that is not bencode at all, and a
// 200 dict carrying somebody else's failure reason. None of them may veto the
// dump, and none of them may confirm anything.
$suite->test(
    'every uncertain announce answer reaches the independent dump',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        $foreign = 'Too many requests, slow down';
        foreach ([
            'a transport failure' => [-1, ''],
            'HTTP 403' => [403, ''],
            'HTTP 429' => [429, ''],
            'HTTP 500' => [500, ''],
            'a 200 that is HTML, not bencode' => [200, '<html><body>nope</body></html>'],
            'a 200 dict with somebody else\'s failure reason'
                => [200, 'd14:failure reason' . strlen($foreign) . ':' . $foreign . 'e'],
        ] as $label => $answer) {
            hReset();
            $GLOBALS['rutrackerLayer2Enabled'] = true;
            hQueueTopicKnown($topicId);
            hQueueLayer1([hCandidateRow()]);
            Snoopy::queueAny($answer[0], $answer[1]);
            hQueueForum(1106);
            Snoopy::queue(
                RuTrackerForumIndex::DUMP_URL . '1106',
                200,
                fiDump($topicId, 7, str_repeat('C', 40)),
            );
            rXMLRPCRequest::queue('d.set_custom', true, false, []); // row found: resetDeletion

            strictAssertSame(
                ruTrackerChecker::STE_ABSORBED,
                RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
                $label . ': the dump row decides',
            );
            strictAssertSame(
                2,
                count(Snoopy::$requests),
                $label . ': the announce and the dump each made exactly one request',
            );
            strictAssertTrue(
                strpos(Snoopy::$requests[1][1], RuTrackerForumIndex::DUMP_URL) === 0,
                $label . ': and the second request is the dump: ' . Snoopy::$requests[1][1],
            );
        }
    },
);

// The half of the old test 13 that WAS true, kept as its own case: an
// unreadable chk-forum still ends the cycle before any dump fetch, and still
// queues nothing -- an uncertain announce does not change that.
$suite->test(
    'an uncertain announce whose chk-forum cannot be read concludes and queues nothing',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        hReset();
        $GLOBALS['rutrackerLayer2Enabled'] = true;
        hQueueTopicKnown($topicId);
        hQueueLayer1([hCandidateRow()]);
        Snoopy::queueAny(403, '');
        rXMLRPCRequest::queue('d.get_custom', false, false, []); // resolveForum: the read fails

        strictAssertSame(
            ruTrackerChecker::STE_CANT_REACH_TRACKER,
            RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
            'nothing was learned about the forum, so nothing is concluded',
        );
        strictAssertSame(
            1,
            count(Snoopy::$requests),
            'only the announce ran: no dump can be fetched without a forum id',
        );
        strictAssertSame(
            [],
            RuTrackerForumIndex::takeQueuePeek(),
            'and no tracker-wide crawl is queued on a read that did not happen',
        );
        strictAssertSame(
            [],
            rXMLRPCRequest::requestsFor('d.set_custom'),
            'the stored token stands, exactly as before the contract change',
        );
    },
);

// The positive half of the new contract, verdict by verdict. Each of these was
// previously unreachable on any cycle whose announce came back inconclusive.
$suite->test(
    'after an uncertain announce every dump verdict still decides on its own',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        foreach ([
            'absorbed (7)' => [7, str_repeat('C', 40), ruTrackerChecker::STE_ABSORBED],
            'closed (5)' => [5, str_repeat('C', 40), ruTrackerChecker::STE_NOT_NEED],
            'ambiguous (9)' => [9, str_repeat('C', 40), ruTrackerChecker::STE_CANT_REACH_TRACKER],
            'up to date (0, same hash)' => [0, $hash, ruTrackerChecker::STE_UPTODATE],
        ] as $label => $case) {
            hReset();
            $GLOBALS['rutrackerLayer2Enabled'] = true;
            hQueueTopicKnown($topicId);
            hQueueLayer1([hCandidateRow()]);
            Snoopy::queueAny(403, '');
            hQueueForum(1106);
            Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump($topicId, $case[0], $case[1]));
            rXMLRPCRequest::queue('d.set_custom', true, false, []); // row found: resetDeletion

            strictAssertSame(
                $case[2],
                RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
                $label . ': the dump verdict is the answer',
            );
            $writes = rXMLRPCRequest::requestsFor('d.set_custom');
            strictAssertSame(1, count($writes), $label . ': exactly the stale-counter clear');
            strictAssertSame(
                [$hash, 'chk-del', ''],
                $writes[0]['commands'][0]->params,
                $label . ': and it clears chk-del, because the row is present',
            );
        }
    },
);

// The one verdict that spends a real outgoing action: a new hash has to reach
// RuTrackerMetaFetch::begin() with the successor the dump named, not merely
// pass classifyDump().
$suite->test(
    'an uncertain announce still hands a genuinely new hash to the metadata fetch',
    function () use ($hash, $newHash, $oldTorrent, $topicId, $topicUrl) {
        hReset();
        $GLOBALS['rutrackerLayer2Enabled'] = true;
        rTorrent::$sendResult = $newHash;
        hQueueTopicKnown($topicId);
        hQueueLayer1([hCandidateRow()]);
        Snoopy::queueAny(403, ''); // uncertain, not unregistered
        hQueueForum(1106);
        Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump($topicId, 0, $newHash));
        rXMLRPCRequest::queue('d.set_custom', true, false, []);   // row found: resetDeletion
        ruTrackerChecker::queueResult('torrentExists', false);
        ruTrackerChecker::queueResult('awaitMetadata', false);
        rXMLRPCRequest::queue(
            ['d.get_custom', 'd.get_custom', 'd.get_custom', 'd.is_meta'],
            true,
            false,
            function () use ($hash, $topicId) {
                $deadline = '';
                if (isset(rTorrent::$magnets[0]['addition'])) {
                    foreach (rTorrent::$magnets[0]['addition'] as $addition) {
                        if (strpos($addition, 'chk-meta-until,') !== false) {
                            $deadline = substr($addition, strpos($addition, 'chk-meta-until,') + strlen('chk-meta-until,'));
                        }
                    }
                }
                return [$hash, (string) (int) $topicId, $deadline, 1];
            },
        );
        rXMLRPCRequest::queue('branch', true, false, [RuTrackerAtomicOwnership::SENTINEL_ACTED]);
        rXMLRPCRequest::queue(['d.set_custom', 'd.set_custom'], true, false, []);

        strictAssertSame(
            ruTrackerChecker::STE_META_PENDING,
            RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
            'an inconclusive announce does not stop a superseded topic being replaced',
        );
        strictAssertSame(1, count(rTorrent::$magnets), 'exactly one magnet sent');
        strictAssertTrue(
            strpos(rTorrent::$magnets[0]['magnet'], 'magnet:?xt=urn:btih:' . $newHash) === 0,
            'and it targets the successor the dump named: ' . rTorrent::$magnets[0]['magnet'],
        );
        $line = strictAssertOneLogMatching(
            ruTrackerChecker::$logs,
            'metafetch: begin',
            'layer 4 really was entered',
        );
        strictAssertTrue(strpos($line, $newHash) !== false, 'with the successor hash: ' . $line);
    },
);

// The negative controls. None of these may write chk-del, and none may become
// a deletion verdict, however the counter reads.
$suite->test(
    'an uncertain announce never confirms a new deletion',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        foreach ([
            // No record of any confirmation run at all.
            'no counter yet' => [[true, '']],
            // A spelling confirmDeletion() cannot have written.
            'a malformed counter' => [[true, '03:1000']],
            // The read itself failed: that proves nothing either.
            'an unreadable counter' => [[false, '']],
            // Settled once, but a healthy verdict has landed since, so the run
            // was interrupted and the record no longer stands.
            'a settled counter interrupted by a newer healthy verdict'
                => [[true, '3:1000'], [true, '2000']],
            // Settled once, but this cycle cannot check the stamp at all.
            'a settled counter whose stamp cannot be read'
                => [[true, '3:1000'], [false, '']],
        ] as $label => $reads) {
            hReset();
            $GLOBALS['rutrackerLayer2Enabled'] = true;
            hQueueTopicKnown($topicId);
            hQueueLayer1([hCandidateRow()]);
            Snoopy::queueAny(403, '');
            hQueueForum(1106);
            Snoopy::queue(
                RuTrackerForumIndex::DUMP_URL . '1106',
                200,
                fiDump(99999, 0, str_repeat('C', 40)),
            ); // our topic is absent
            foreach ($reads as $read) {
                rXMLRPCRequest::queue('d.get_custom', $read[0], false, [$read[1]]);
            }

            strictAssertSame(
                ruTrackerChecker::STE_CANT_REACH_TRACKER,
                RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
                $label . ': an uncertain announce cannot make a missing row a deletion',
            );
            strictAssertSame(
                [],
                rXMLRPCRequest::requestsFor('d.set_custom'),
                $label . ': and the counter is never touched',
            );
            strictAssertSame(
                '',
                hMessage(0),
                $label . ': nothing was decided, so nothing is reported',
            );
            strictAssertSame(
                2,
                count(Snoopy::$requests),
                $label . ': the announce and the dump both ran, and still concluded nothing',
            );
        }
    },
);

// The only preservation the new contract allows, and only through the same
// two-field check the settled verdict has always needed.
$suite->test(
    'an uncertain announce re-affirms a settled deletion only via the counter and the stamp',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        $cycle = function ($stimeReadable, $stime) use ($hash, $oldTorrent, $topicId, $topicUrl) {
            hReset();
            $GLOBALS['rutrackerLayer2Enabled'] = true;
            hQueueTopicKnown($topicId);
            hQueueLayer1([hCandidateRow()]);
            Snoopy::queueAny(403, '');
            hQueueForum(1106);
            Snoopy::queue(
                RuTrackerForumIndex::DUMP_URL . '1106',
                200,
                fiDump(99999, 0, str_repeat('C', 40)),
            );
            rXMLRPCRequest::queue('d.get_custom', true, false, ['3:1000']); // chk-del: settled
            rXMLRPCRequest::queue('d.get_custom', $stimeReadable, false, [$stime]);
            return RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);
        };

        strictAssertSame(
            ruTrackerChecker::STE_DELETED,
            $cycle(true, ''),
            'a settled counter with no later healthy verdict stands',
        );
        strictAssertSame('deleting|3/3', hMessage(0), 'and its progress token is re-asserted');
        strictAssertSame(
            2,
            count(Snoopy::$requests),
            'the probe really did run this cycle -- it just confirmed nothing',
        );
        $line = strictAssertOneLogMatching(
            ruTrackerChecker::$logs,
            'verdict stands',
            'the hold is logged',
        );
        strictAssertEnglish($line, 'the verdict-stands line');
        // The line used to say "the probe budget is spent", which is now false on
        // this path: a request went out and came back inconclusive.
        strictAssertTrue(
            strpos($line, 'probe=inconclusive') !== false,
            'and it names the classification rather than guessing at a spent budget: ' . $line,
        );
        strictAssertTrue(
            strpos($line, 'budget is spent') === false,
            'the stale claim is gone: ' . $line,
        );

        // And the gate still refuses: an unreadable stamp cannot re-affirm.
        strictAssertSame(
            ruTrackerChecker::STE_CANT_REACH_TRACKER,
            $cycle(false, ''),
            'an unreadable healthy-verdict stamp still defers the settled verdict',
        );
        strictAssertSame('', hMessage(0), 'and the token goes, exactly as before');
        strictAssertSame(
            ruTrackerChecker::STE_DELETED,
            $cycle(true, '900'),
            'the next readable cycle re-affirms it and restores the token',
        );
        strictAssertSame('deleting|3/3', hMessage(0), 'the token is back');
    },
);

// A present row still has to clear the stale counter before any verdict is
// reported, and an uncertain announce buys no exemption from that.
$suite->test(
    'a positive row after an uncertain announce still defers when the stale counter will not clear',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        hReset();
        $GLOBALS['rutrackerLayer2Enabled'] = true;
        hQueueTopicKnown($topicId);
        hQueueLayer1([hCandidateRow()]);
        Snoopy::queueAny(403, '');
        hQueueForum(1106);
        // tor_status 5 is terminal and never writes chk-stime, so a surviving
        // counter would have nothing to invalidate it later.
        Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump($topicId, 5, str_repeat('C', 40)));
        rXMLRPCRequest::queue('d.set_custom', false, false, []); // the clear is lost

        strictAssertSame(
            ruTrackerChecker::STE_CANT_REACH_TRACKER,
            RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
            'the verdict waits for a cycle that can actually clear the counter',
        );
        strictAssertEnglish(strictAssertOneLogMatching(
            ruTrackerChecker::$logs,
            'could not be cleared',
            'the deferral is logged',
        ), 'the deferral line');
    },
);

// Layer 3 answering nothing is not layer 2 answering something. Every way the
// dump can fail after an uncertain announce is still retryable, and none of
// them invents presence or deletion.
$suite->test(
    'an uncertain announce plus an unusable dump still concludes nothing',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        foreach ([
            'the dump host refuses' => ['forum' => 1106, 'status' => 503, 'body' => ''],
            'the dump is not a dump' => ['forum' => 1106, 'status' => 200, 'body' => 'not json at all'],
            'the forum is unknown' => ['forum' => null],
        ] as $label => $case) {
            hReset();
            $GLOBALS['rutrackerLayer2Enabled'] = true;
            hQueueTopicKnown($topicId);
            hQueueLayer1([hCandidateRow()]);
            Snoopy::queueAny(403, '');
            if ($case['forum'] === null) {
                rXMLRPCRequest::queue('d.get_custom', true, false, ['']); // chk-forum unset
            } else {
                hQueueForum($case['forum']);
                Snoopy::queue(RuTrackerForumIndex::DUMP_URL . $case['forum'], $case['status'], $case['body']);
            }

            strictAssertSame(
                ruTrackerChecker::STE_CANT_REACH_TRACKER,
                RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
                $label . ': still retryable, never a verdict',
            );
            strictAssertSame(
                [],
                rXMLRPCRequest::requestsFor('d.set_custom'),
                $label . ': and no handler-owned custom is written',
            );
            if ($case['forum'] === null) {
                strictAssertSame(
                    [$topicId],
                    RuTrackerForumIndex::takeQueuePeek(),
                    $label . ': an unset forum is queued for the crawl',
                );
            }
        }
    },
);

// The gate the change deliberately did NOT move: a 'registered' answer still
// returns before layer 3, so a healthy topic costs no dump fetch.
$suite->test(
    'a registered announce still decides before layer 3 and fetches no dump',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        hReset();
        $GLOBALS['rutrackerLayer2Enabled'] = true;
        hQueueTopicKnown($topicId);
        hQueueLayer1([hCandidateRow()]);
        Snoopy::queueAny(200, hRegisteredBody());
        hQueueForum(1106);
        // Queued but never expected to be requested: if the early return were
        // moved above the registered gate this dump would answer instead.
        Snoopy::queue(
            RuTrackerForumIndex::DUMP_URL . '1106',
            200,
            fiDump($topicId, 7, str_repeat('C', 40)),
        );
        rXMLRPCRequest::queue('d.set_custom', true, false, []); // resetDeletion

        strictAssertSame(
            ruTrackerChecker::STE_UPTODATE,
            RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
            'a registered hash is up to date on the announce alone',
        );
        strictAssertSame(
            1,
            count(Snoopy::$requests),
            'and no dump is fetched: the absorbed row queued above never decides anything',
        );
    },
);

// --- The superseded short-circuit -------------------------------------------
//
// "The topic's current version is already in the client" can never stop being
// true by itself, yet the full chain used to re-run every cycle: an announce
// probe out of the host's budget, plus a forum dump fetch, forever. The
// recorded chk-msg token is the record, and one existence probe re-verifies it.

$suite->test('14: a recorded superseded token short-circuits the whole chain with one existence probe', function () use ($hash, $newHash, $oldTorrent, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    hQueueSuperseded($newHash);
    ruTrackerChecker::queueResult('torrentExists', true); // the successor is still there

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_NOT_NEED, $result, 'settled: still nothing to replace');
    strictAssertSame([], Snoopy::$requests, 'no announce probe, no dump fetch -- no HTTP at all');
    $keys = array_map(function ($request) {
        return $request['key'];
    }, rXMLRPCRequest::$requests);
    strictAssertSame(
        ['d.get_custom|d.get_custom'],
        $keys,
        'only the token read reaches the XMLRPC transport',
    );
    strictAssertSame(
        [$newHash],
        ruTrackerChecker::callsFor('torrentExists')[0]['arguments'],
        'the successor hash is handed to the existence seam once',
    );
    strictAssertSame([], ruTrackerChecker::callsFor('setMessage'), 'a settled torrent is not rewritten');
});

// check.php's run() writes STE_INPROGRESS immediately before dispatching, so
// STE_INPROGRESS is the state this handler actually sees in production; the
// short-circuit is worthless if it only recognises the stored verdict.
$suite->test('14b: the short-circuit also fires under the in-flight STE_INPROGRESS marker', function () use ($hash, $newHash, $oldTorrent, $topicUrl) {
    hReset();
    hQueueSuperseded($newHash, ruTrackerChecker::STE_INPROGRESS);
    ruTrackerChecker::queueResult('torrentExists', true);

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_NOT_NEED, $result, 'the check-in-progress marker is not another verdict');
    strictAssertSame([], Snoopy::$requests, 'still no HTTP request');
});

$suite->test('15: the short-circuit falls through once the successor is gone and a live answer clears its marker', function () use ($hash, $newHash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    hQueueSuperseded($newHash);
    ruTrackerChecker::queueResult('torrentExists', false);      // the user deleted the successor
    hQueueTopicKnown($topicId);
    hQueueLayer1([hAliveRow()]);
    rXMLRPCRequest::queue('d.set_custom', true, false, []); // resetDeletion

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_UPTODATE, $result, 'the normal flow decides again');
    strictAssertSame(
        [$hash, $newHash],
        ruTrackerChecker::callsFor('recordMissingSuccessor')[0]['arguments'],
        'the absent successor was recorded before the live layer decided',
    );
    strictAssertSame('', hMessage(0), 'the live answer clears the pending retry marker');
    strictAssertSame(
        [$hash, ''],
        ruTrackerChecker::callsFor('setMessage')[0]['arguments'],
        'cleared on the checked torrent',
    );
});

$suite->test('H07: absent successor records a retry marker before a cold answer', function () use ($hash, $newHash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    hQueueSuperseded($newHash);
    ruTrackerChecker::queueResult('torrentExists', false);
    hQueueTopicKnown($topicId);
    hQueueLayer1([hColdRow()]);

    strictAssertSame(
        ruTrackerChecker::STE_UNCHANGED,
        RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
        'a cold tracker does not invent a topic verdict',
    );
    strictAssertSame(
        [$hash, $newHash],
        ruTrackerChecker::callsFor('recordMissingSuccessor')[0]['arguments'] ?? null,
        'the durable marker precedes inconclusive layers',
    );
    strictAssertSame(
        [],
        ruTrackerChecker::callsFor('setMessage'),
        'the old settled token is not merely cleared into an invisible buffer',
    );
});

$suite->test('H07: a persisted missing-successor marker is rearmed without another presence probe', function () use ($hash, $newHash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    rXMLRPCRequest::queue(['d.get_custom', 'd.get_custom'], true, false, [
        (string) ruTrackerChecker::STE_ERROR,
        ruTrackerChecker::CHKMSG_SUCCESSOR_MISSING . '|' . $newHash,
    ]);
    hQueueTopicKnown($topicId);
    hQueueLayer1([hColdRow()]);

    strictAssertSame(
        ruTrackerChecker::STE_UNCHANGED,
        RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
        'a later cold answer still decides nothing',
    );
    strictAssertSame(
        [$hash, $newHash],
        ruTrackerChecker::callsFor('retainMissingSuccessor')[0]['arguments'] ?? null,
        'the marker is revalidated for the current run',
    );
    strictAssertSame(
        [],
        ruTrackerChecker::callsFor('torrentExists'),
        'a confirmed-absent successor is not probed again',
    );
    strictAssertSame(
        [],
        ruTrackerChecker::callsFor('setMessage'),
        'the retry marker stays until a conclusive answer',
    );
});

$suite->test('H05: owned topic without an enabled RuTracker row retains its verdict and message', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    foreach (['missing' => [], 'disabled' => [
        ['http://bt.t-ru.org/ann?pk=x', 0, 6, 0],
    ]] as $label => $rows) {
        hReset();
        hQueueTopicKnown($topicId);
        hQueueLayer1($rows);

        strictAssertSame(
            ruTrackerChecker::STE_UNCHANGED,
            RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
            $label . ': no enabled canonical row supplies a topic verdict',
        );
        strictAssertSame(
            [],
            ruTrackerChecker::callsFor('setMessage'),
            $label . ': the existing verdict explanation remains untouched',
        );
        strictAssertSame(
            [],
            Snoopy::$requests,
            $label . ': no network request can make up for absent local authority',
        );
        strictAssertOneLogMatching(
            ruTrackerChecker::$logs,
            'no-enabled-row',
            $label . ': the no-signal branch is classified',
        );
    }
});

$suite->test('16: a superseded token recorded against another state is stale and never short-circuits', function () use ($hash, $newHash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    rXMLRPCRequest::queue(['d.get_custom', 'd.get_custom'], true, false, [
        (string) ruTrackerChecker::STE_DELETED,
        ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . $newHash,
    ]);
    hQueueTopicKnown($topicId);
    hQueueLayer1([hAliveRow()]);
    rXMLRPCRequest::queue('d.set_custom', true, false, []); // resetDeletion

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_UPTODATE, $result, 'another verdict has since been recorded');
    strictAssertSame(
        [],
        ruTrackerChecker::callsFor('torrentExists'),
        'no existence probe is spent on a stale token',
    );
});

// --- The per-candidate debug log --------------------------------------------
//
// With the debug flag on, one candidate's cycle must be explainable from the
// log alone: which layer decided what, and on what evidence. Every line here is
// English (the log is the maintainer's, not the torrent owner's) and every line
// is per-candidate -- the healthy majority never reaches any of them, which is
// what keeps the log from drowning in hundreds of lines an hour.


$suite->test('18: a candidate logs layer 1\'s verdict together with the counters it came from, and never its passkey', function () use ($hash) {
    ruTrackerChecker::reset();
    hQueueLayer1([hAliveRow()], '');
    strictAssertSame('alive', strictInvoke('RuTrackerCheckImpl', 'layer1Verdict', [$hash]), 'healthy row');
    strictAssertSame(
        [],
        ruTrackerChecker::$logs,
        'the healthy majority logs nothing at all -- hundreds of lines an hour would bury everything else',
    );

    ruTrackerChecker::reset();
    hQueueLayer1([hCandidateRow('bt.t-ru.org', 6)], '');
    strictAssertSame('candidate', strictInvoke('RuTrackerCheckImpl', 'layer1Verdict', [$hash]), 'candidate row');
    $line = strictAssertOneLogMatching(
        ruTrackerChecker::$logs,
        'layer1 verdict=candidate',
        'a candidate logs its verdict',
    );
    strictAssertEnglish($line, 'the layer-1 verdict line');
    strictAssertTrue(strpos($line, 'failed=6') !== false && strpos($line, 'success=0') !== false
        && strpos($line, 'enabled=1') !== false, 'the counters the verdict came from: ' . $line);
    strictAssertTrue(strpos($line, 'bt.t-ru.org') !== false, 'the announce host is named: ' . $line);
    // hCandidateRow()'s URL carries "?pk=x": the host is diagnostics, the
    // passkey never is.
    strictAssertTrue(strpos($line, 'pk=') === false, 'a tracker URL (and its passkey) never reaches the log: ' . $line);
});

$suite->test('20: layer 2 names which of its three skip reasons applied', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    // (a) switched off in the configuration.
    hReset();
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']); // resolveForum: blank, stop here
    RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);
    $line = strictAssertOneLogMatching(ruTrackerChecker::$logs, 'layer2 skipped:', 'a skip is logged');
    strictAssertEnglish($line, 'the layer-2 skip line');
    strictAssertTrue(strpos($line, 'disabled in the configuration') !== false, 'reason (a): ' . $line);

    // (b) the per-host cap is exhausted.
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    $GLOBALS['rutrackerAnnounceCap'] = 0;
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);
    RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);
    $line = strictAssertOneLogMatching(ruTrackerChecker::$logs, 'layer2 skipped:', 'a skip is logged');
    strictAssertEnglish($line, 'the layer-2 skip line');
    strictAssertTrue(
        strpos($line, 'announce cap') !== false && strpos($line, 'exhausted') !== false,
        'reason (b): ' . $line,
    );

    // (c) a 403 cooldown is still running for this host. recordOutcome()
    // with got403 = true is what installs it, exactly as a real 403 would.
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    RuTrackerAnnounce::reserveProbe('bt.t-ru.org', time(), PHP_INT_MAX, 3600);
    RuTrackerAnnounce::recordOutcome('bt.t-ru.org', time(), 403);
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);
    RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);
    $line = strictAssertOneLogMatching(ruTrackerChecker::$logs, 'layer2 skipped:', 'a skip is logged');
    strictAssertEnglish($line, 'the layer-2 skip line');
    strictAssertTrue(strpos($line, 'cooldown') !== false, 'reason (c): ' . $line);
    strictAssertSame([], Snoopy::$requests, 'a cooldown really does stop the probe');
});

$suite->test('22: layer 3 reports an unavailable dump and a missing row distinctly', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    // Unavailable: a non-200 dump fetch tells layer 3 nothing at all.
    hReset();
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    hQueueForum(1106);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 503, '');

    strictAssertSame(
        ruTrackerChecker::STE_CANT_REACH_TRACKER,
        RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
        'an unreadable dump is retryable',
    );
    $line = strictAssertOneLogMatching(
        ruTrackerChecker::$logs,
        'layer3 dump forum=1106',
        'the unavailable dump is logged',
    );
    strictAssertTrue(strpos($line, 'unavailable') !== false, 'named as unavailable: ' . $line);
    // "unavailable" alone sent an operator to read forumindex's own lines to
    // find out WHICH failure it was. fetchDump() classifies it; the consumer
    // that prints the word prints the classification with it.
    strictAssertTrue(
        strpos($line, 'dump-refused') !== false
        && strpos($line, 'http-status=503') !== false,
        'and says which failure it was, in the shared status vocabulary: ' . $line,
    );
    strictAssertSame(
        [],
        strictLogsMatching(ruTrackerChecker::$logs, 'layer3 topic='),
        'no classification is claimed for a dump that was never read',
    );
    strictAssertSame(
        [],
        RuTrackerForumIndex::takeQueuePeek(),
        'a temporary refusal does not launch a tracker-wide crawl',
    );

    // Present but missing our row: that IS a classification outcome.
    hReset();
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    hQueueForum(1106);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40)));
    rXMLRPCRequest::queue('d.set_custom', true, false, []); // forgetForum

    RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);
    $line = strictAssertOneLogMatching(
        ruTrackerChecker::$logs,
        'layer3 topic=' . $topicId,
        'the missing row is logged as a classification outcome',
    );
    strictAssertTrue(strpos($line, 'row missing from the dump') !== false, 'named as missing: ' . $line);
    strictAssertEnglish($line, 'the missing-row classification line');
});

// Live GET to /v1/static/pvc/f/267 returned 404 on 2026-09-26. The feed can
// name this archive forum after a move; a known chk-forum must not exclude
// its topic from the next crawl when that forum has no dump.
$suite->test('a feed-mapped forum without a dump queues its topic for resolution', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    hQueueForum(267);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '267', 404, '');

    strictAssertSame(
        ruTrackerChecker::STE_CANT_REACH_TRACKER,
        RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
        'an absent forum dump is not a verdict about the topic',
    );
    strictAssertSame(
        [$topicId],
        RuTrackerForumIndex::takeQueuePeek(),
        'the queued topic is eligible for a crawl despite its stored chk-forum',
    );
    $line = strictAssertOneLogMatching(
        ruTrackerChecker::$logs,
        'layer3 dump forum=267',
        'the absence and recovery path are visible',
    );
    strictAssertTrue(
        strpos($line, 'http-status=404') !== false
        && strpos($line, 'resolution attempted') !== false,
        'the diagnostic names the absence and recovery request: ' . $line,
    );
});

$suite->test('a new feed forum mapping lifts an old crawl miss before an absent-dump retry', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    RuTrackerForumIndex::markMiss($topicId, time());

    // Control: the same 404 alone does not override a completed crawl's
    // backoff, or this path would request a full sweep on every cycle.
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    hQueueForum(267);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '267', 404, '');
    RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);
    strictAssertSame(
        [],
        RuTrackerForumIndex::takeQueuePeek(),
        'an old 404 without new feed evidence still respects miss backoff',
    );

    // The feed's authoritative write changes chk-forum from 2 to 267. The
    // response queues model the real read and write under the mapping lock.
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(
        ['d.get_custom', 'd.get_custom'],
        true,
        false,
        [(string) $topicId, '2'],
    );
    rXMLRPCRequest::queue('branch', true, false, ['APPLIED']);
    strictAssertSame(
        RuTrackerForumIndex::FORUM_WRITE_WRITTEN,
        RuTrackerForumIndex::writeForumMapping($hash, $topicId, 267, '2', true),
        'the new feed mapping really landed',
    );

    rXMLRPCRequest::reset();
    Snoopy::reset();
    strictSetPrivateStatic('RuTrackerForumIndex', 'memo', []);
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    hQueueForum(267);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '267', 404, '');
    strictAssertSame(
        ruTrackerChecker::STE_CANT_REACH_TRACKER,
        RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
        'the archive dump remains unavailable after the feed correction',
    );
    strictAssertSame(
        [$topicId],
        RuTrackerForumIndex::takeQueuePeek(),
        'the new mapping invalidates the old miss and makes its topic crawlable',
    );
});

// A stopped torrent never announces, so its tracker counters stay at zero and
// layer 1 answers 'cold' -- it has nothing to judge by. That is not the same as
// a tracker that could not be reached, and it must not overwrite the verdict the
// torrent already carries: updatepass.php has always skipped cold rows without
// writing state (see its "no request-worthy signal yet" branch), while a manual
// check went through this handler and turned every stopped torrent's status into
// "error accessing the tracker" -- permanently, because a stopped torrent is not
// in the seeding view the hourly cycle walks.
$suite->test(
    'a cold torrent keeps its previous verdict instead of being reported unreachable',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        hReset();
        hQueueTopicKnown($topicId);
        hQueueLayer1([hColdRow()]);

        $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

        strictAssertSame(
            ruTrackerChecker::STE_UNCHANGED,
            $result,
            'cold means "no data to judge by", so the stored verdict must be left alone',
        );
        strictAssertSame([], Snoopy::$requests, 'a cold verdict costs no HTTP request');
    },
);


// Layer 2's verdict is only meaningful when the announce it probes IS
// RuTracker's. The handler is dispatched by the topic comment and layer 1
// judges the t-ru tracker ROW, so a torrent whose primary announce belongs to
// another tracker gets this far too -- probing that host would both bother a
// tracker that never asked for it and let its answer stand in for RuTracker's.
$suite->test('a chk-forum that could not be READ queues nothing: it is not the same as unset', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    // resolveForum() answered null for "unset", "malformed" and "the read
    // failed" alike, and layer 3 acts on null by queueing the topic for a
    // tracker-wide forum walk. So one transient RPC failure spent a crawl of
    // the whole tracker on a torrent whose forum was very probably cached.
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = false;
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    rXMLRPCRequest::queue('d.get_custom', false, false, []);  // resolveForum: the read fails

    strictAssertSame(
        ruTrackerChecker::STE_CANT_REACH_TRACKER,
        RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
        'nothing was learned, so the row stays retryable',
    );
    strictAssertSame(
        [],
        RuTrackerForumIndex::takeQueuePeek(),
        'and no crawl is queued on the strength of a read that did not happen',
    );
    strictAssertSame(
        [],
        rXMLRPCRequest::requestsFor('d.set_custom'),
        'the stored sentence stands: an unread field explains nothing',
    );
});

$suite->test('the configured announce cap is clamped ON THE WAY INTO the budget, not only in the helper', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    // The round that added RuTrackerAnnounce::probeCap() first shipped it as
    // dead code: the helper existed, its own unit test passed, and layer 2
    // still handed reserveProbe() the raw global. So this case drives the
    // PRODUCTION path -- an absurd configured cap plus a window already at the
    // real ceiling must be refused, which can only happen if the clamp is
    // actually wired in.
    $tmp = sys_get_temp_dir() . '/chk-capwire-' . bin2hex(random_bytes(4));
    strictSetPrivateStatic('RuTrackerState', 'dir', $tmp);
    @mkdir($tmp, 0777, true);
    $previous = isset($GLOBALS['rutrackerAnnounceCap']) ? $GLOBALS['rutrackerAnnounceCap'] : null;
    try {
        hReset();
        $GLOBALS['rutrackerLayer2Enabled'] = true;
        $GLOBALS['rutrackerAnnounceCap'] = 100000;
        // The host has already spent the ceiling this window.
        RuTrackerState::save('announce', ['bt.t-ru.org' => [
            'window_start' => time(), 'window_count' => RuTrackerAnnounce::PROBE_CAP_MAX,
        ]]);
        hQueueTopicKnown($topicId);
        hQueueLayer1([hCandidateRow()]);
        rXMLRPCRequest::queue('d.get_custom', true, false, ['']);  // resolveForum: blank, stop after layer 2

        RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

        strictAssertSame(
            0,
            count(Snoopy::$requests),
            'no announce goes out: the budget is judged on the clamped cap, not the configured one',
        );
    } finally {
        if ($previous === null) {
            unset($GLOBALS['rutrackerAnnounceCap']);
        } else {
            $GLOBALS['rutrackerAnnounceCap'] = $previous;
        }
        strictRemoveTree($tmp);
    }
});

$suite->test('layer 2 refuses a host that merely looks like RuTracker\'s', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    // The broad detector may classify the row as a candidate, but the URL
    // selector must drop it before layer 2 constructs any outgoing action.
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow('rutracker.evil.example')]);
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']); // resolveForum: blank, stop here

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(
        ruTrackerChecker::STE_CANT_REACH_TRACKER,
        $result,
        'no layer may conclude anything from a look-alike host',
    );
    strictAssertSame([], Snoopy::$requests, 'and nothing at all is sent to it');
    $line = strictAssertOneLogMatching(ruTrackerChecker::$logs, 'layer2 skipped:', 'the skip is logged');
    strictAssertEnglish($line, 'the layer-2 skip line');
    strictAssertTrue(
        strpos($line, 'no announce host') !== false,
        'the reason records that no canonical row crossed the URL boundary: ' . $line,
    );
});

$suite->test('layer 2 accepts RuTracker\'s own host written as a fully qualified name', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    // 'bt.t-ru.org.' with the DNS root dot is the same host, and a resolver
    // that hands it back that way is not doing anything unusual. The anchored
    // pattern ends at '$', so the trailing dot has to be normalised away before
    // it is applied -- layer 1 did that and these two outgoing gates did not,
    // which made one torrent RuTracker's for the purpose of being CLASSIFIED
    // and a stranger for the purpose of being CHECKED: layer 2 skipped, and
    // metafetch refused to build the magnet.
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow('bt.t-ru.org.')]);
    Snoopy::queueAny(200, hRegisteredBody());
    rXMLRPCRequest::queue('d.set_custom', true, false, []); // resetDeletion

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_UPTODATE, $result, 'the probe runs and settles the topic');
    strictAssertSame(1, count(Snoopy::$requests), 'exactly one announce request, to the real host');
    strictAssertLogsClean(
        ruTrackerChecker::$logs,
        'layer2 skipped:',
        'and no skip is recorded for a host that is RuTracker\'s',
    );
});

$suite->test('layer 2 probes the torrent\'s RuTracker row, not whatever tracker happens to be primary', function () use ($hash, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    // A torrent whose PRIMARY announce is a third-party tracker, with
    // RuTracker further down its announce-list. announce() would hand layer 2
    // the stranger's URL -- proving nothing about the topic, and asking a
    // tracker that never heard of it.
    $foreignPrimary = new Torrent(strictTorrentRaw('release name', 'http://tracker.example.org/ann?pk=SECRET', $topicUrl));
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    Snoopy::queueAny(200, hRegisteredBody());
    rXMLRPCRequest::queue('d.set_custom', true, false, []); // resetDeletion

    strictAssertSame(
        ruTrackerChecker::STE_UPTODATE,
        RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $foreignPrimary),
        'the RuTracker row answered, so the topic is up to date',
    );
    strictAssertSame(1, count(Snoopy::$requests), 'exactly one probe');
    strictAssertTrue(
        strpos(Snoopy::$requests[0][1], 'bt.t-ru.org') !== false,
        'and it went to the RuTracker row: ' . Snoopy::$requests[0][1],
    );
    strictAssertTrue(
        strpos(Snoopy::$requests[0][1], 'tracker.example.org') === false,
        'never to the primary announce',
    );
});

// The only place a real 403 installs the persisted cooldown is the recordOutcome
// call in download_torrent() -- `(int) $client->status === 403`. Test 20's (c)
// installs the cooldown by calling recordOutcome(403) directly, which pins the
// budget but not this wiring: hardcoding got403=false there would still pass
// it. Drive an actual 403 response through the handler instead.
$suite->test('a real 403 answer from the tracker installs the persisted cooldown', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    Snoopy::queueAny(403, '');
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']); // resolveForum: blank, stop here

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(ruTrackerChecker::STE_CANT_REACH_TRACKER, $result, 'a 403 concludes nothing');
    strictAssertSame(
        'cooldown',
        RuTrackerAnnounce::probeDecision('bt.t-ru.org', time(), 10, 3600),
        'the 403 landed in the persisted cooldown, exactly as recordOutcome(403) would',
    );
    $state = RuTrackerState::load('announce');
    strictAssertTrue(
        (int) $state['bt.t-ru.org']['cooldown_until'] > time(),
        'and the persisted announce state carries cooldown_until in the future',
    );
});

function hCheckLayer2($host, $hash, $topicId, $topicUrl, $forumId = '')
{
    $torrent = new Torrent(strictTorrentRaw('release name', 'http://' . $host . '/ann?pk=SECRET', $topicUrl));
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow($host)]);
    if ($forumId !== null) {
        hQueueForum($forumId);
    }
    return RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $torrent);
}

$suite->test('two layer 2 timeouts stop further probes to the same canonical host within the cycle', function () use ($hash, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;

    $log = testCapturedAppLog(function () use ($hash, $topicId, $topicUrl) {
        foreach ([['bt.t-ru.org', -102], ['BT.T-RU.ORG.', -100], ['bt.t-ru.org', 28],
            ['BT.T-RU.ORG', -100], ['bt.t-ru.org', -102]] as [$host, $status]) {
            Snoopy::queueAny($status, '', [], true);

            strictAssertSame(
                ruTrackerChecker::STE_CANT_REACH_TRACKER,
                hCheckLayer2($host, $hash, $topicId, $topicUrl),
                'A timeout or a skipped probe leaves an unknown forum retryable',
            );
        }
        strictAssertSame(2, count(Snoopy::$requests), 'Only two probes reach the timed-out host this cycle');
    });

    strictAssertOneLogMatching(
        explode("\n", $log),
        'host=bt.t-ru.org reason=timeout-streak',
        'The canonical host is reported once at the default log level',
    );
    strictAssertTrue(strpos($log, 'SECRET') === false, 'The notice contains no announce passkey');
    strictAssertSame([], array_values(array_filter(ruTrackerChecker::$logs, function ($line) {
        return strpos($line, 'layer2 skipped:') !== false;
    })), 'Individual skips add no layer 2 notice even with debug logging');
    strictAssertSame(
        'timeout-streak',
        RuTrackerAnnounce::probeDecision('BT.T-RU.ORG.', time(), 10, 3600),
        'The read-only probe decision sees the same canonical host suspension',
    );

    $state = RuTrackerState::load('announce');
    strictAssertSame(['bt.t-ru.org'], array_keys($state), 'A single host owns the durable window');
    strictAssertSame(
        ['cooldown_until', 'window_start', 'window_count', 'cooldown_length'],
        array_keys($state['bt.t-ru.org']),
        'Timeouts add no keys to the saved host entry',
    );
    strictAssertSame(2, $state['bt.t-ru.org']['window_count'], 'Skipped probes spend no durable slots');
});

$suite->test('a suspended announce host leaves other hosts and the forum dump available', function () use ($hash, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    testCapturedAppLog(function () use ($hash, $topicId, $topicUrl) {
        foreach ([28, -100] as $status) {
            Snoopy::queueAny($status, '', [], true);
            hCheckLayer2('bt.t-ru.org', $hash, $topicId, $topicUrl);
        }
        Snoopy::queueAny(200, hRegisteredBody());
        strictAssertSame(
            ruTrackerChecker::STE_UPTODATE,
            hCheckLayer2('bt2.t-ru.org', $hash, $topicId, $topicUrl, null),
            'A separately keyed announce host can still report a registered torrent',
        );

        $dumpUrl = RuTrackerForumIndex::DUMP_URL . '1106';
        Snoopy::queue($dumpUrl, 200, fiDump($topicId, 7, str_repeat('C', 40)));
        rXMLRPCRequest::queue('d.set_custom', true, false, []);
        strictAssertSame(
            ruTrackerChecker::STE_ABSORBED,
            hCheckLayer2('bt.t-ru.org', $hash, $topicId, $topicUrl, 1106),
            'Missing announce evidence does not block a conclusive forum verdict',
        );
        strictAssertSame(
            ['bt.t-ru.org', 'bt.t-ru.org', 'bt2.t-ru.org', UrlHost::of($dumpUrl)],
            array_map(function ($request) {
                return UrlHost::of($request[1]);
            }, Snoopy::$requests),
            'The suppressed host sends no request while the other sources still do',
        );
    });
});

$suite->test('a non-timeout probe outcome breaks a layer 2 timeout streak', function () use ($hash, $topicId, $topicUrl) {
    foreach ([200 => hRegisteredBody(), -102 => '', -5 => '', -4 => '', 7 => '', 429 => ''] as $status => $body) {
        hReset();
        $GLOBALS['rutrackerLayer2Enabled'] = true;
        $log = testCapturedAppLog(function () use ($hash, $topicId, $topicUrl, $status, $body) {
            foreach ([[-100, '', true], [$status, $body, false], [28, '', true], [-102, '', true],
                [200, hRegisteredBody(), false]] as [$answer, $response, $timedOut]) {
                Snoopy::queueAny($answer, $response, [], $timedOut);
                hCheckLayer2('bt.t-ru.org', $hash, $topicId, $topicUrl, $answer === 200 ? null : '');
            }
        });
        strictAssertSame(4, count(Snoopy::$requests), 'Intervening status ' . $status . ' breaks the streak');
        strictAssertOneLogMatching(explode("\n", $log), 'reason=timeout-streak', 'Only the later pair suspends the host');
    }
});

$suite->test('a redirect charges timeouts only to the host that timed out', function () use ($hash, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    $origin = 'bt.t-ru.org';
    $destination = 'http://BT2.T-RU.ORG./ann';
    $target = 'bt2.t-ru.org';

    $log = testCapturedAppLog(function () use ($hash, $topicId, $topicUrl, $origin, $destination, $target) {
        Snoopy::queueAny(-100, '', [], true);
        hCheckLayer2($origin, $hash, $topicId, $topicUrl);
        foreach ([-100, 28] as $status) {
            Snoopy::queueAny(302, '', [], false, $destination);
            Snoopy::queueAny($status, '', [], true);
            hCheckLayer2($origin, $hash, $topicId, $topicUrl);
        }
        strictAssertSame(
            'timeout-streak',
            RuTrackerAnnounce::probeDecision($target, time(), 10, 3600),
            'The redirect destination reached the timeout limit',
        );
        strictAssertSame(
            'allow',
            RuTrackerAnnounce::probeDecision($origin, time(), 10, 3600),
            'The origin answered the probe and cleared its earlier timeout',
        );

        strictAssertSame(
            ruTrackerChecker::STE_CANT_REACH_TRACKER,
            hCheckLayer2($target, $hash, $topicId, $topicUrl),
            'A direct probe does not reach the suspended destination',
        );
        foreach ([200, 403] as $status) {
            Snoopy::queueAny($status, hRegisteredBody(), [], false, $destination);
            strictAssertSame(
                ruTrackerChecker::STE_CANT_REACH_TRACKER,
                hCheckLayer2($origin, $hash, $topicId, $topicUrl),
                'An incomplete redirect chain provides no announce verdict, regardless of the source status',
            );
        }
        strictAssertSame(
            [$origin, $origin, $target, $origin, $target, $origin, $origin],
            array_map(function ($request) {
                return UrlHost::of($request[1]);
            }, Snoopy::$requests),
            'Only eligible legs are sent, including after the destination is suspended',
        );
        $state = RuTrackerState::load('announce');
        strictAssertSame([$origin], array_keys($state), 'The durable budget belongs to the original probe host');
        strictAssertSame(5, $state[$origin]['window_count'], 'Redirect legs use their original probe slot');
        strictAssertSame(0, $state[$origin]['cooldown_length'], 'The partial 403 cannot install a cooldown');
    });
    strictAssertSame(1, substr_count($log, 'reason=timeout-streak'), 'Further redirects do not repeat the notice');
    strictAssertTrue(
        strpos($log, 'host=' . $target . ' reason=timeout-streak') !== false,
        'The notice names the canonical destination',
    );
});

$suite->test('non-announce redirect hosts remain eligible and a terminal 403 still charges the original probe', function () use ($hash, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    $origin = 'bt.t-ru.org';
    $other = 'bt.t-ru.org.example';
    $log = testCapturedAppLog(function () use ($hash, $topicId, $topicUrl, $origin, $other) {
        foreach ([-100, -100, 403] as $status) {
            Snoopy::queueAny(302, '', [], false, 'http://' . $other . '/ann');
            Snoopy::queueAny($status, '', [], $status === -100);
            strictAssertSame(
                ruTrackerChecker::STE_CANT_REACH_TRACKER,
                hCheckLayer2($origin, $hash, $topicId, $topicUrl),
                'The redirected response supplies no positive announce verdict',
            );
        }
    });
    strictAssertSame(0, substr_count($log, 'reason=timeout-streak'), 'A foreign host does not accrue an announce timeout streak');
    strictAssertSame(6, count(Snoopy::$requests), 'All existing redirects to the foreign host were followed');
    strictAssertSame(
        'cooldown',
        RuTrackerAnnounce::probeDecision($origin, time(), 10, 3600),
        'A terminal 403 still installs the durable cooldown on the original probe host',
    );
    strictAssertSame([$origin], array_keys(RuTrackerState::load('announce')), 'Redirects add no durable host entries');
});

$suite->test('the durable cap and 403 cooldown still gate layer 2 independently of timeouts', function () use ($hash, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    $GLOBALS['rutrackerAnnounceCap'] = 1;
    $host = 'bt.t-ru.org';
    Snoopy::queueAny(-100, '', [], true);
    hCheckLayer2($host, $hash, $topicId, $topicUrl);
    Snoopy::queueAny(403, '');
    hCheckLayer2($host, $hash, $topicId, $topicUrl);
    strictAssertSame(1, count(Snoopy::$requests), 'The first actual timeout spends the only budget slot');

    $GLOBALS['rutrackerAnnounceCap'] = 10;
    hCheckLayer2($host, $hash, $topicId, $topicUrl);
    strictAssertSame(2, count(Snoopy::$requests), 'Increasing the cap permits the queued 403 probe');
    hCheckLayer2($host, $hash, $topicId, $topicUrl);
    strictAssertSame(2, count(Snoopy::$requests), 'The real 403 persists a cooldown and blocks the next probe');
    $cooldown = RuTrackerState::load('announce')[$host];
    strictAssertTrue($cooldown['cooldown_until'] > time(), 'The refusal has a durable deadline');

    RuTrackerState::update('announce', function ($state) use ($host) {
        $state[$host]['cooldown_until'] = time() - 1;
        return $state;
    });
    Snoopy::queueAny(-100, '', [], true);
    hCheckLayer2($host, $hash, $topicId, $topicUrl);
    strictAssertSame(
        'allow',
        RuTrackerAnnounce::probeDecision($host, time(), 10, 3600),
        'A 403 broke the previous timeout streak even though it installed a cooldown',
    );
    strictAssertSame(
        $cooldown['cooldown_length'],
        RuTrackerState::load('announce')[$host]['cooldown_length'],
        'A timeout leaves the durable backoff length in place',
    );
});

$suite->test('the next scheduled pass and manual batch each retry a host without resetting its budget', function () use ($hash, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    require_once(testFindRepoRoot() . '/plugins/rutracker_check/updatepass.php');
    $argv = [__FILE__];
    require_once(testFindRepoRoot() . '/plugins/rutracker_check/batch_check.php');
    $host = 'bt.t-ru.org';

    $check = function ($hash) use ($host, $topicId, $topicUrl) {
        Snoopy::queueAny(-100, '', [], true);
        hCheckLayer2($host, $hash, $topicId, $topicUrl);
    };
    $log = testCapturedAppLog(function () use ($check, $hash, $host) {
        $check($hash);
        $check($hash);
        strictAssertSame(
            'timeout-streak',
            RuTrackerAnnounce::probeDecision($host, time(), 10, 3600),
            'The initial cycle has suspended the host',
        );

        $budget = RuTrackerState::load('announce');
        $GLOBALS['rutrackerForeignMaxRest'] = 86400;
        try {
            RuTrackerUpdatePass::run([]);
        } finally {
            unset($GLOBALS['rutrackerForeignMaxRest']);
        }
        strictAssertSame(
            'allow',
            RuTrackerAnnounce::probeDecision($host, time(), 10, 3600),
            'A scheduled pass clears the cycle suspension',
        );
        strictAssertSame($budget, RuTrackerState::load('announce'), 'Starting a pass preserves the durable budget');
        $check($hash);
        $check($hash);
        strictAssertSame(
            'timeout-streak',
            RuTrackerAnnounce::probeDecision($host, time(), 10, 3600),
            'The next pair suspends the host again',
        );

        $handover = tempnam(sys_get_temp_dir(), 'chk-timeouts');
        try {
            file_put_contents($handover, serialize([$hash, $hash, $hash]));
            ruTrackerBatchCheck::runHandover($handover, $check, function () {});
        } finally {
            if (is_file($handover)) {
                unlink($handover);
            }
        }
        strictAssertSame(6, count(Snoopy::$requests), 'The manual batch sends two probes before suspending the host again');
        strictAssertSame(
            6,
            RuTrackerState::load('announce')[$host]['window_count'],
            'All three cycles share the same durable window',
        );
    });
    strictAssertSame(3, substr_count($log, 'reason=timeout-streak'), 'The host is reported once per cycle');
});


// The other half of verdict stability: on the recheck, a probe the BUDGET
// refused proves nothing, and must not cost a fully-confirmed deletion its
// verdict. chk-del is the durable record that the threshold was reached.
$suite->test('a spent probe budget cannot downgrade a fully-confirmed DELETED verdict', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    $GLOBALS['rutrackerAnnounceCap'] = 0; // the recheck lands on an exhausted budget
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    hQueueForum(1106);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40))); // row still missing
    rXMLRPCRequest::queue('d.set_custom', true, false, []);          // forgetForum
    rXMLRPCRequest::queue('d.get_custom', true, false, ['3:1000']);  // chk-del: confirmed to the threshold
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);        // chk-stime: no healthy verdict since

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(
        ruTrackerChecker::STE_DELETED,
        $result,
        'the settled verdict stands: only a probe that actually ran may move it',
    );
    strictAssertSame(
        ['deleting|3/3'],
        array_map(
            function ($call) {
                return $call['arguments'][1];
            },
            ruTrackerChecker::callsFor('setMessage'),
        ),
        'and its deleting|3/3 message is re-asserted exactly once, never blanked',
    );
    $line = strictAssertOneLogMatching(ruTrackerChecker::$logs, 'verdict stands', 'the hold is logged');
    strictAssertEnglish($line, 'the verdict-stands line');

    // Control: the same denial with the deletion NOT yet fully confirmed
    // still reports "can't reach" -- the shortcut is for settled rows only.
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    $GLOBALS['rutrackerAnnounceCap'] = 0;
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    hQueueForum(1106);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40)));
    rXMLRPCRequest::queue('d.set_custom', true, false, []);          // forgetForum
    rXMLRPCRequest::queue('d.get_custom', true, false, ['2:1000']);  // one confirmation short

    strictAssertSame(
        ruTrackerChecker::STE_CANT_REACH_TRACKER,
        RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
        'an unconfirmed deletion is still just unreachable',
    );
});

// The successor hash arrives from the forum dump -- off the network -- and
// from there it becomes a magnet target and a torrent the client is asked to
// load. Anything that is not a hash must not become a verdict.
$suite->test('a dump row whose info_hash is not a hash starts no metadata fetch', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    foreach (['', 'not-a-hash', str_repeat('F', 39), str_repeat('F', 41),
        'magnet:?xt=urn:btih:' . str_repeat('F', 40)] as $garbage) {
        hReset();
        hQueueTopicKnown($topicId);
        hQueueLayer1([hCandidateRow()]);
        hQueueForum(1106);
        Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump($topicId, 0, $garbage));
        rXMLRPCRequest::queue('d.set_custom', true, false, []); // resetDeletion

        $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

        strictAssertSame(
            ruTrackerChecker::STE_CANT_REACH_TRACKER,
            $result,
            'an unusable hash is "try again later", never a replacement: ' . var_export($garbage, true),
        );
        strictAssertSame(
            0,
            count(rTorrent::$magnets),
            'and nothing is loaded from it: ' . var_export($garbage, true),
        );
    }
});

// chk-forum is what lets layer 3 fetch the dump at all. Clearing it on a
// missing row -- the very case the confirmation counter exists for -- meant
// the next cycle stopped at "forum unknown", the count never passed 1, and a
// genuinely deleted topic (the one no crawl can ever resolve again) could
// never reach STE_DELETED.
$suite->test('a missing row keeps the forum, so the confirmation count can actually advance', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    $GLOBALS['rutrackerDeleteCycles'] = 2;
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    Snoopy::queueAny(200, hUnregisteredBody());
    hQueueForum(1106);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40)));
    rXMLRPCRequest::queue('d.get_custom', true, false, ['1:1000']);  // one confirmation already, long ago
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);        // no later healthy verdict
    rXMLRPCRequest::queue('d.set_custom', true, false, []);          // chk-del -> 2

    strictAssertSame(
        ruTrackerChecker::STE_DELETED,
        RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
        'the second confirmation settles it',
    );
    foreach (rXMLRPCRequest::requestsFor('d.set_custom') as $write) {
        strictAssertTrue(
            $write['commands'][0]->params[1] !== 'chk-forum',
            'chk-forum is never cleared on a missing row',
        );
    }
});

// A transport hiccup reading chk-del must not walk a torrent at 2 of 3 back
// to the start.
$suite->test('an unreadable deletion counter defers instead of restarting the count', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    Snoopy::queueAny(200, hUnregisteredBody());
    hQueueForum(1106);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40)));
    rXMLRPCRequest::queue('d.get_custom', false, false, []); // the counter cannot be read

    strictAssertSame(
        ruTrackerChecker::STE_CANT_REACH_TRACKER,
        RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
        'nothing is concluded from a failed read',
    );
    strictAssertSame(
        0,
        count(rXMLRPCRequest::requestsFor('d.set_custom')),
        'and the counter is left exactly as it was',
    );
    strictAssertEnglish(strictAssertOneLogMatching(
        ruTrackerChecker::$logs,
        'counter unreadable',
        'the deferral is logged',
    ), 'the deferral line');
});

// "N of M CONSECUTIVE cycles" rests entirely on resetDeletion() clearing the
// counter whenever a cycle comes back healthy -- and that write is one
// fire-and-forget d.set_custom. A clear that never landed left a counter for
// the next missing row to resume, so a SINGLE miss could finish a confirmation
// the tracker never gave consecutively. chk-stime is the independent record of
// the last up-to-date verdict, so a count older than it cannot be consecutive.
$suite->test('a deletion count older than the last healthy verdict is restarted, not resumed', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    foreach ([
        // The lost-clear case: two cycles counted, then a healthy cycle whose
        // clear did not land, then the row goes missing again.
        'the healthy verdict is newer than the count' => [
            'chkDel' => '2:1000', 'stime' => '2000', 'expect' => ruTrackerChecker::STE_CANT_REACH_TRACKER,
            'written' => '1:', 'why' => 'the run was broken, so the count starts over'],
        // The genuine run: the count is newer than the last healthy verdict.
        'the count is newer than any healthy verdict' => [
            'chkDel' => '2:3000', 'stime' => '2000', 'expect' => ruTrackerChecker::STE_DELETED,
            'written' => '3:', 'why' => 'an unbroken run still reaches the verdict'],
        // A torrent that was never up to date has no chk-stime at all.
        'there is no healthy verdict on record' => [
            'chkDel' => '2:1000', 'stime' => '', 'expect' => ruTrackerChecker::STE_DELETED,
            'written' => '3:', 'why' => 'an empty chk-stime invalidates nothing'],
    ] as $label => $case) {
        hReset();
        $GLOBALS['rutrackerLayer2Enabled'] = true;
        hQueueTopicKnown($topicId);
        hQueueLayer1([hCandidateRow()]);
        Snoopy::queueAny(200, hUnregisteredBody());
        hQueueForum(1106);
        Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40)));
        rXMLRPCRequest::queue('d.get_custom', true, false, [$case['chkDel']]);   // chk-del
        rXMLRPCRequest::queue('d.get_custom', true, false, [$case['stime']]);    // chk-stime
        rXMLRPCRequest::queue('d.set_custom', true, false, []);                  // the advance

        strictAssertSame(
            $case['expect'],
            RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
            $label . ': ' . $case['why'],
        );

        $counters = [];
        foreach (rXMLRPCRequest::requestsFor('d.set_custom') as $write) {
            if ($write['commands'][0]->params[1] === 'chk-del') {
                $counters[] = $write['commands'][0]->params[2];
            }
        }
        strictAssertSame(1, count($counters), $label . ': the counter is advanced once');
        strictAssertTrue(
            strpos($counters[0], $case['written']) === 0,
            $label . ': it now reads ' . $case['written'] . '..., saw ' . $counters[0],
        );
    }
});

// chk-stime is the independent record the consecutiveness guard rests on, and
// a bare (int) answered 0 for every spelling it could not read -- which is
// smaller than any real last-increment stamp, so the guard silently passed and
// the count stood. A stamp that will not read cannot prove a run consecutive.
$suite->test('a non-canonical healthy-verdict timestamp restarts the deletion count', function () use ($hash) {
    $GLOBALS['rutrackerDeleteCycles'] = 3;
    foreach (['text' => 'garbage', 'leading zero' => '02000', 'padded' => ' 2000',
        'float' => '2000.0', 'plus sign' => '+2000', 'negative' => '-2000'] as $label => $stime) {
        ruTrackerChecker::reset();
        rXMLRPCRequest::queue('d.get_custom', true, false, ['2:3000']); // chk-del at the door
        rXMLRPCRequest::queue('d.get_custom', true, false, [$stime]);   // chk-stime
        rXMLRPCRequest::queue('d.set_custom', true, false, []);         // the restart

        strictAssertSame(
            ruTrackerChecker::STE_CANT_REACH_TRACKER,
            strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, 5000, 1000]),
            $label . ': an unreadable guard is never a deletion verdict',
        );
        $writes = rXMLRPCRequest::requestsFor('d.set_custom');
        strictAssertSame(1, count($writes), $label . ': the count is rewritten');
        strictAssertSame(
            '1:5000',
            $writes[0]['commands'][0]->params[2],
            $label . ': and it starts over rather than reaching the third cycle',
        );
        strictAssertEnglish(strictAssertOneLogMatching(
            ruTrackerChecker::$logs,
            'restarting it',
            $label . ': the restart is logged',
        ), $label . ': the restart line');
        foreach (ruTrackerChecker::$logs as $line) {
            strictAssertTrue(
                strpos($line, $stime) === false,
                $label . ': the unreadable value itself is never echoed back: ' . $line,
            );
        }
    }

    // Control: a canonical stamp older than the count leaves the run standing.
    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['2:3000']);
    rXMLRPCRequest::queue('d.get_custom', true, false, ['2000']);
    rXMLRPCRequest::queue('d.set_custom', true, false, []);
    strictAssertSame(
        ruTrackerChecker::STE_DELETED,
        strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, 5000, 1000]),
        'a canonical older stamp still leaves an unbroken run alone',
    );
});

$suite->test('an unreadable healthy-verdict timestamp cannot advance an existing deletion count', function () use ($hash) {
    $GLOBALS['rutrackerDeleteCycles'] = 3;
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['2:1000']); // chk-del
    rXMLRPCRequest::queue('d.get_custom', false, false, []);       // chk-stime unreadable

    strictAssertSame(
        ruTrackerChecker::STE_CANT_REACH_TRACKER,
        strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, 5000, 3600]),
        'an unreadable consecutiveness guard is retryable, never a deletion verdict',
    );
    strictAssertSame(
        0,
        count(rXMLRPCRequest::requestsFor('d.set_custom')),
        'the old counter is not advanced until chk-stime can be read',
    );
});

// A verdict must not outrun its own durable record: STE_DELETED settles and
// rests for a week, while a later budget-denied cycle asks chk-del -- not this
// run's local count -- whether the deletion was ever fully confirmed.
$suite->test('a deletion verdict whose counter could not be written is deferred', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    Snoopy::queueAny(200, hUnregisteredBody());
    hQueueForum(1106);
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40)));
    rXMLRPCRequest::queue('d.get_custom', true, false, ['2:3000']);  // chk-del, at the threshold's door
    rXMLRPCRequest::queue('d.get_custom', true, false, ['2000']);    // chk-stime, older: the run stands
    rXMLRPCRequest::queue('d.set_custom', false, false, []);         // ...and the advance is lost

    strictAssertSame(
        ruTrackerChecker::STE_CANT_REACH_TRACKER,
        RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
        'a verdict with nothing behind it is deferred, not published',
    );
    strictAssertEnglish(strictAssertOneLogMatching(
        ruTrackerChecker::$logs,
        'could not be advanced',
        'the deferral is logged',
    ), 'the deferral line');
});

// A settled DELETED verdict must survive a probe that did not run -- and the
// guard used to enumerate two of the reasons a probe can be skipped rather
// than testing "it did not run". With layer 2 switched off in the
// configuration the missing case is permanent: $trackerConfirmed can never
// become true again, so a downgraded verdict can never be re-earned, and every
// previously deleted topic costs a dump lookup every hour for ever.
$suite->test('a settled deletion survives every way a probe can fail to run', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    foreach ([
        'the per-host cap is spent' => ['layer2' => true, 'host' => 'bt.t-ru.org', 'cap' => 0],
        'layer 2 is switched off' => ['layer2' => false, 'host' => 'bt.t-ru.org', 'cap' => 10],
    ] as $label => $case) {
        hReset();
        $GLOBALS['rutrackerLayer2Enabled'] = $case['layer2'];
        $GLOBALS['rutrackerAnnounceCap'] = $case['cap'];
        hQueueTopicKnown($topicId);
        hQueueLayer1([hCandidateRow()]);
        hQueueForum(1106);
        Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40)));
        // The counter is already at the threshold and no healthy verdict has
        // landed since: the deletion was fully confirmed once, that record
        // still stands, and only a probe that RAN may overturn it.
        rXMLRPCRequest::queue('d.get_custom', true, false, ['3:1000']);
        rXMLRPCRequest::queue('d.get_custom', true, false, ['']);

        strictAssertSame(
            ruTrackerChecker::STE_DELETED,
            RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
            $label . ': the settled verdict stands rather than being re-litigated hourly',
        );
        strictAssertSame(
            0,
            count(Snoopy::$requests) - 1,
            $label . ': and no announce probe went out to earn it',
        );
    }
    unset($GLOBALS['rutrackerAnnounceCap']);
});

// The row being present in the dump disproves "missing", so the counter is
// stale -- but only if the clear lands. confirmDeletion()'s chk-stime safety
// net does not cover this site: setState() writes chk-stime for STE_UPTODATE
// alone, so on a closed/absorbed/updated row the stale counter would survive
// and one later missing cycle would finish a confirmation never given.
$suite->test('a present row whose stale deletion counter cannot be cleared defers', function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    hQueueTopicKnown($topicId);
    hQueueLayer1([hCandidateRow()]);
    hQueueForum(1106);
    // tor_status 5: a closed topic -- terminal, and NOT an up-to-date verdict,
    // so nothing would write chk-stime to invalidate the counter later.
    Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump($topicId, 5, str_repeat('C', 40)));
    rXMLRPCRequest::queue('d.set_custom', false, false, []);   // the clear is lost

    strictAssertSame(
        ruTrackerChecker::STE_CANT_REACH_TRACKER,
        RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
        'the verdict waits for a cycle that can actually clear the counter',
    );
    strictAssertEnglish(strictAssertOneLogMatching(
        ruTrackerChecker::$logs,
        'could not be cleared',
        'the deferral is logged',
    ), 'the deferral line');
});

$suite->test('an enabled official tracker row feeds both layer 2 and layer 4 after a lookalike', function () use ($hash, $newHash, $oldTorrent, $topicId, $topicUrl) {
    hReset();
    $GLOBALS['rutrackerLayer2Enabled'] = true;
    rTorrent::$sendResult = $newHash;

    // Row 1 is a lookalike; Row 2 is the official RuTracker host
    $rows = [
        ['http://rutracker.evil.example/announce', 1, 0, 0],
        ['http://bt.t-ru.org/announce', 1, 6, 0],
    ];
    hQueueMetaFetchFlow($hash, $newHash, $topicId, 1106, $rows);

    $result = RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);

    strictAssertSame(
        ruTrackerChecker::STE_META_PENDING,
        $result,
        'the official row survives through the updated-topic metadata path',
    );
    strictAssertTrue(count(Snoopy::$requests) >= 1, 'layer 2 issued its announce request');
    strictAssertTrue(
        strpos(Snoopy::$requests[0][1], 'bt.t-ru.org') !== false,
        'probe targeted official bt.t-ru.org host, not evil lookalike',
    );
    strictAssertSame(1, count(rTorrent::$magnets), 'layer 4 sent exactly one metadata magnet');
    strictAssertTrue(
        strpos(
            rTorrent::$magnets[0]['magnet'],
            '&tr=' . rawurlencode('http://bt.t-ru.org/announce'),
        ) !== false,
        'layer 4 receives the same official row selected for layer 2',
    );
    strictAssertTrue(
        strpos(rTorrent::$magnets[0]['magnet'], 'rutracker.evil.example') === false,
        'the preceding lookalike never crosses either outgoing boundary',
    );
});

$suite->test('ruTrackerRowUrl returns empty when every enabled row is a lookalike', function () {
    $rows = [
        ['url' => 'http://rutracker.evil.example/announce', 'enabled' => 1],
        ['url' => 'http://bt.t-ru.org.evil.example/announce', 'enabled' => 1],
    ];

    strictAssertSame(
        '',
        strictInvoke('RuTrackerCheckImpl', 'ruTrackerRowUrl', [$rows]),
        'no noncanonical URL may leave the row-selection boundary',
    );
});

// The per-row counters are read through the same one canonical parser the
// declared row count is, so a non-canonical spelling of a number in range is
// still no evidence at all -- never a counter this handler invents for it.
// Malformed daemon counters are incomplete local evidence, not a candidate
// tracker verdict. The reply array(1, 'http://bt.t-ru.org/ann?pk=x', 1, '6oops',
// 0, '') that used to say so in a case of its own is the 'failed as a digits
// then letters' row below, byte for byte.
$suite->test('layer1Verdict rejects a noncanonical counter in any tracker-row column', function () use ($hash) {
    $bad = ['leading zero' => '01', 'leading plus' => '+1', 'minus zero' => '-0',
        'negative' => '-1', 'padded' => ' 1', 'trailing space' => '1 ',
        'digits then letters' => '6oops', 'decimal string' => '1.0', 'float' => 1.0,
        'bool' => true, 'null' => null, 'object' => new stdClass()];
    // enabled, failed, success are values 2, 3 and 4 of a one-row reply.
    foreach (['enabled' => 2, 'failed' => 3, 'success' => 4] as $column => $slot) {
        foreach ($bad as $label => $value) {
            $reply = [1, 'http://bt.t-ru.org/ann?pk=x', 1, 6, 0, ''];
            $reply[$slot] = $value;
            ruTrackerChecker::reset();
            hQueueRawLayer1($reply);
            strictAssertSame(
                'transport',
                strictInvoke('RuTrackerCheckImpl', 'layer1Verdict', [$hash]),
                $column . ' as a ' . $label . ': an unreadable counter is not a verdict',
            );
        }
    }

    // Control: the canonical int and canonical string spellings of the very
    // same reply still produce the real verdict.
    foreach (['ints' => [1, 'http://bt.t-ru.org/ann?pk=x', 1, 6, 0, ''],
        'strings' => ['1', 'http://bt.t-ru.org/ann?pk=x', '1', '6', '0', '']] as $label => $reply) {
        ruTrackerChecker::reset();
        hQueueRawLayer1($reply);
        strictAssertSame(
            'candidate',
            strictInvoke('RuTrackerCheckImpl', 'layer1Verdict', [$hash]),
            $label . ': a canonical reply still yields the real layer 1 verdict',
        );
    }
});

// --- M02: the confirmation window is measured from a jittery stamp ----------

// The gate is a rate limit whose length is the scheduler PERIOD, but the event
// it measures is the moment this torrent is reached INSIDE a poll, and that
// offset moves from cycle to cycle. On the user's log those 28 neighbouring
// cycle gaps spanned 3582-3618 s around a median of exactly 3600 -- the range
// is the whole population's -- so 12 of them were shorter than the hour, and a
// gap shorter than the interval was dropped: the cycle had already spent its
// dump fetch and its share of the per-host announce budget, and the progress
// line restated the same N/M as if it had advanced. The tolerance is a tenth
// of the interval, so at interval 3600 the gate is exactly
// max(60, 3600 - intdiv(3600, 10)) = 3240 s, and the three cases below pin
// that value rather than a band: 3599 and 3240 must advance, 3239 must not.
// The fourth case pins deletionGate()'s own MIN_DELETE_INTERVAL floor, which
// interval 60 -- what confirmDeletion() floors to when the scheduler is
// disabled -- is the only reachable interval to hit.
$suite->test('a scheduled cycle that arrives seconds early still advances the deletion count', function () use ($hash) {
    $now = 1000000;

    // One second early: this is the production boundary, and until the
    // tolerance existed the only cases pinned here were $now-10 and $now-7200.
    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['1:' . ($now - 3599)]);
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);
    rXMLRPCRequest::queue('d.set_custom', true, false, []);
    strictAssertSame(
        ruTrackerChecker::STE_CANT_REACH_TRACKER,
        strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, $now, 3600]),
        'a cycle one second early is still the next cycle',
    );
    strictAssertSame(
        1,
        count(rXMLRPCRequest::requestsFor('d.set_custom')),
        'the attempt is not silently dropped by sub-minute scheduler jitter',
    );
    strictAssertSame(
        [$hash, 'chk-del', '2:' . $now],
        rXMLRPCRequest::requestsFor('d.set_custom')[0]['commands'][0]->params,
        'and the count it brought is recorded',
    );
    strictAssertSame('deleting|2/3', hMessage(0), 'the progress the UI shows actually moved');

    // The tolerance is bounded: a re-check well inside the window is still a
    // re-check, not a second cycle.
    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['1:' . ($now - 3239)]);
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);
    strictAssertSame(
        ruTrackerChecker::STE_CANT_REACH_TRACKER,
        strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, $now, 3600]),
        'six minutes early is not a cycle boundary',
    );
    strictAssertSame(
        0,
        count(rXMLRPCRequest::requestsFor('d.set_custom')),
        'so chk-del is left exactly as it was',
    );
    strictAssertSame('deleting|1/3', hMessage(0), 'and the unchanged count is restated');

    // The gate itself, not the band around it: 3240 is the first elapsed time
    // the tolerance admits. Without this the pair above passes for any gate in
    // [3240, 3599], so a narrowed tolerance -- a raised divisor -- is
    // invisible, and the defect this case exists for is an 18 s early arrival,
    // not a 1 s one.
    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['1:' . ($now - 3240)]);
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);
    rXMLRPCRequest::queue('d.set_custom', true, false, []);
    strictAssertSame(
        ruTrackerChecker::STE_CANT_REACH_TRACKER,
        strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, $now, 3600]),
        'a full tenth of the interval early is still the next cycle',
    );
    strictAssertSame(
        [$hash, 'chk-del', '2:' . $now],
        rXMLRPCRequest::requestsFor('d.set_custom')[0]['commands'][0]->params,
        'the tolerance ends at 3240 s exactly, and the count it brought is recorded',
    );
    strictAssertSame('deleting|2/3', hMessage(0), 'and the progress the UI shows moved');

    // The floor, which is the one place the subtraction does not apply:
    // gate(60) is max(60, 60 - 6) = 60, so 54 s early is early. Only interval
    // 60 can reach it, because confirmDeletion() floors $interval there.
    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['1:' . ($now - 54)]);
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);
    strictAssertSame(
        ruTrackerChecker::STE_CANT_REACH_TRACKER,
        strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, $now, 60]),
        'at the minimum interval the tolerance is swallowed by the floor',
    );
    strictAssertSame(
        0,
        count(rXMLRPCRequest::requestsFor('d.set_custom')),
        'so a tenth of a 60 s interval early does not advance the count',
    );
    strictAssertSame('deleting|1/3', hMessage(0), 'and that count is restated too');
});

// --- M07: the UI rendered "confirmation cycle 4/3" -------------------------

// A settled deletion is re-confirmed once a week for the life of the torrent
// (STE_DELETED rests for seven days, then the row is checked again). Each
// re-confirmation used to increment a counter that had already reached the
// threshold, so both the stored value and the sentence shown to the user grew
// past the maximum: 4/3, then 5/3, 6/3.
$suite->test('a re-confirmed deletion stops at the threshold instead of reporting 4/3', function () use ($hash) {
    $now = 1000000;

    ruTrackerChecker::reset();
    rXMLRPCRequest::queue('d.get_custom', true, false, ['3:' . ($now - 7200)]); // already settled
    rXMLRPCRequest::queue('d.get_custom', true, false, ['']);                   // no healthy verdict since
    rXMLRPCRequest::queue('d.set_custom', true, false, []);

    strictAssertSame(
        ruTrackerChecker::STE_DELETED,
        strictInvoke('RuTrackerCheckImpl', 'confirmDeletion', [$hash, $now, 3600]),
        're-confirming a settled deletion keeps the verdict',
    );
    strictAssertSame(
        [$hash, 'chk-del', '3:' . $now],
        rXMLRPCRequest::requestsFor('d.set_custom')[0]['commands'][0]->params,
        'the count stays at the threshold, and only its stamp is refreshed',
    );
    strictAssertSame('deleting|3/3', hMessage(0), 'no torrent is ever "confirmation cycle 4 of 3"');
});

// --- M01: a settled verdict re-affirmed from a stale counter ----------------

// chk-del survives the verdict, so a topic that came back (layer 1 'alive' ->
// STE_UPTODATE, which stamps chk-stime) still carries the count that settled
// its earlier deletion. Answering "the deletion was confirmed once" from that
// count alone flagged the torrent deleted again on the next cycle that
// gathered no evidence -- while confirmDeletion(), given the identical two
// fields, restarts the count at zero. One rule, one answer.
$suite->test(
    'a deletion counter older than the last healthy verdict is not a settled deletion',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        // The three causes must not be described by one hard-coded sentence: the
        // helper distinguishes them, and the sibling confirmDeletion() discloses
        // which one it saw, so this call site has to as well. 'says' is the exact
        // clause each cause owes the log, and the collected lines are compared
        // pairwise afterwards, so re-merging any two of them fails here.
        $refusals = [];
        foreach ([
            'a healthy verdict landed after the last increment' => [
                'stime' => '2000', 'readable' => true,
                'says' => 'predates the last up-to-date verdict at 2000'],
            'the healthy-verdict stamp will not parse' => [
                'stime' => '02000', 'readable' => true,
                'says' => 'predates the last up-to-date verdict at a stamp that will not parse'],
            'the healthy-verdict stamp cannot be read at all' => [
                'stime' => '', 'readable' => false,
                'says' => 'cannot be checked against an unreadable healthy-verdict timestamp'],
        ] as $label => $case) {
            hReset();
            $GLOBALS['rutrackerLayer2Enabled'] = true;
            $GLOBALS['rutrackerAnnounceCap'] = 0; // the probe budget denies the recheck
            hQueueTopicKnown($topicId);
            hQueueLayer1([hCandidateRow()]);
            hQueueForum(1106);
            Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40)));
            rXMLRPCRequest::queue('d.get_custom', true, false, ['3:1000']);  // chk-del: at the threshold
            rXMLRPCRequest::queue('d.get_custom', $case['readable'], false, [$case['stime']]);

            strictAssertSame(
                ruTrackerChecker::STE_CANT_REACH_TRACKER,
                RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
                $label . ': a count nothing can prove consecutive is no settled deletion',
            );
            $line = strictAssertOneLogMatching(
                ruTrackerChecker::$logs,
                'not re-affirmed',
                $label . ': the refusal is visible',
            );
            strictAssertEnglish($line, $label . ': the not-re-affirmed line');
            strictAssertTrue(strpos($line, $hash) !== false, $label . ': the line names the torrent');
            strictAssertTrue(
                strpos($line, $case['says']) !== false,
                $label . ': the line names THIS cause and not another one: ' . $line,
            );
            $refusals[$label] = $line;
            // A chk-stime that will not parse is never echoed: only a value
            // canonicalNonnegativeInteger() accepted may reach the log, which is
            // why the first case may (and does) print its stamp and the second
            // must not.
            if ($case['stime'] === '02000') {
                foreach (ruTrackerChecker::$logs as $logged) {
                    strictAssertTrue(
                        strpos($logged, $case['stime']) === false,
                        $label . ': an unparseable stored value is never echoed back: ' . $logged,
                    );
                }
            }
        }
        // Three causes, three sentences. Hard-coding one for all of them is the
        // regression this pins: it told an operator to hunt for a recent healthy
        // verdict when the field was simply corrupt.
        foreach ($refusals as $labelA => $lineA) {
            foreach ($refusals as $labelB => $lineB) {
                if ($labelA !== $labelB) {
                    strictAssertTrue(
                        $lineA !== $lineB,
                        'two different causes must not produce the same refusal line: '
                        . $labelA . ' vs ' . $labelB . ': ' . $lineA,
                    );
                }
            }
        }

        // Control: the same denial with the count NEWER than the healthy verdict
        // is the case the settled-verdict guard exists for, and it still holds.
        hReset();
        $GLOBALS['rutrackerLayer2Enabled'] = true;
        $GLOBALS['rutrackerAnnounceCap'] = 0;
        hQueueTopicKnown($topicId);
        hQueueLayer1([hCandidateRow()]);
        hQueueForum(1106);
        Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40)));
        rXMLRPCRequest::queue('d.get_custom', true, false, ['3:3000']);
        rXMLRPCRequest::queue('d.get_custom', true, false, ['2000']);

        strictAssertSame(
            ruTrackerChecker::STE_DELETED,
            RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
            'an unbroken run still holds its settled verdict against a probe that could not run',
        );
    },
);

// The refusal above is self-healing for the VERDICT -- chk-del is untouched,
// so the next readable cycle re-derives it -- but the UI token is written by
// somebody else. A cycle that answers "cannot tell" falls through to
// setMessage(''), which erases "deleting|3/3" from a row that is still
// settled, and the cycle that re-affirms the verdict wrote no message at all,
// so the token stayed gone until layer 2 next got to run a real probe.
$suite->test(
    'a settled deletion that survives a transient bad read gets its progress token back',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        $cycle = function ($stimeReadable, $stime) use ($hash, $oldTorrent, $topicId, $topicUrl) {
            hReset();
            $GLOBALS['rutrackerLayer2Enabled'] = true;
            $GLOBALS['rutrackerAnnounceCap'] = 0; // the probe budget denies the recheck
            hQueueTopicKnown($topicId);
            hQueueLayer1([hCandidateRow()]);
            hQueueForum(1106);
            Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40)));
            rXMLRPCRequest::queue('d.get_custom', true, false, ['3:1000']); // chk-del: settled
            rXMLRPCRequest::queue('d.get_custom', $stimeReadable, false, [$stime]);
            return RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent);
        };

        // Cycle 1: chk-stime cannot be read, so nothing can be proved about the
        // run and the token goes.
        strictAssertSame(
            ruTrackerChecker::STE_CANT_REACH_TRACKER,
            $cycle(false, ''),
            'an unreadable healthy-verdict stamp defers the settled verdict',
        );
        strictAssertSame('', hMessage(0), 'and clears the token, which is where the loss starts');

        // Cycle 2: the same read succeeds, the run is unbroken, the settled
        // verdict comes back -- and so must the sentence the UI shows for it.
        strictAssertSame(
            ruTrackerChecker::STE_DELETED,
            $cycle(true, '900'),
            'the next readable cycle re-affirms the settled verdict',
        );
        strictAssertSame(
            'deleting|3/3',
            hMessage(0),
            'and restores the progress token that deferral erased',
        );
    },
);

// --- M06: an authorised but never-sent probe read as "the probe ran" --------

// RuTrackerDetector::isTrackerRow() accepts a row by its host, while
// RuTrackerAnnounce::buildUrl() needs a path component too, so a hand-edited
// or magnet-sourced 'udp://bt.t-ru.org:2710' row passes the first and is
// rejected by the second. Zero HTTP happens and the reserved slot is refunded,
// so this is one more way the probe did not run -- and every other one of them
// (disabled, no announce host, a foreign host, the cap, the cooldown, a budget
// that could not be recorded) already falls through as such.
$suite->test(
    'an announce row that cannot become a probe URL does not read as a probe that ran',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        hReset();
        $GLOBALS['rutrackerLayer2Enabled'] = true;
        hQueueTopicKnown($topicId);
        hQueueLayer1([['udp://bt.t-ru.org:2710', 1, 6, 0]]);
        hQueueForum(1106);
        Snoopy::queue(RuTrackerForumIndex::DUMP_URL . '1106', 200, fiDump(99999, 0, str_repeat('C', 40)));
        rXMLRPCRequest::queue('d.get_custom', true, false, ['3:1000']); // chk-del: fully confirmed
        rXMLRPCRequest::queue('d.get_custom', true, false, ['']);       // no healthy verdict on record

        strictAssertSame(
            ruTrackerChecker::STE_DELETED,
            RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
            'a probe that was never sent cannot downgrade the settled verdict',
        );
        strictAssertSame(
            [['fetchComplex', RuTrackerForumIndex::DUMP_URL . '1106']],
            Snoopy::$requests,
            'and no announce request went out to earn that: only the dump was fetched',
        );
        $line = strictAssertOneLogMatching(
            ruTrackerChecker::$logs,
            'cannot be turned into a probe URL',
            'the unusable announce row is logged as a skip',
        );
        strictAssertEnglish($line, 'the unbuildable-probe line');
    },
);

// --- T01: the jitter escaped the only clamp on the sleep path --------------

// Written as probePause($configured) + random_int(0, 3), the jitter was added
// AFTER the clamp, so probePause() was not the last word its docblock and
// EntrypointsTest claim it is: a configured 0 still slept up to 3 seconds and
// the setting had no off position, while a configured maximum could sleep past
// PROBE_PAUSE_MAX.
$suite->test('the probe pause and its jitter both come out of probePause\'s clamp', function () {
    $sleepFor = function ($configured) {
        return strictInvoke('RuTrackerCheckImpl', 'probeSleepSeconds', [$configured]);
    };
    // The jitter is random, so every case is drawn repeatedly rather than once.
    for ($draw = 0; $draw < 40; $draw++) {
        strictAssertSame(0, $sleepFor(0), 'a configured pause of 0 is no pause at all, jitter included');
        strictAssertSame(0, $sleepFor(-1), 'and a negative pause is never a negative sleep');
        $shipped = $sleepFor(5);
        strictAssertTrue(
            $shipped >= 5 && $shipped <= 8,
            'the shipped default is spread upward by the jitter alone: ' . $shipped,
        );
        strictAssertSame(
            RuTrackerAnnounce::PROBE_PAUSE_MAX,
            $sleepFor(RuTrackerAnnounce::PROBE_PAUSE_MAX),
            'and the jitter cannot carry the pause past the maximum probePause allows',
        );
    }
});

// The behavioural half of the same finding, and the reason this suite's own
// wall time bore no relation to its CPU time: the handler test harness selected
// its "no pause" setting through max(0, -3 + random_int(0, 3)) -- arithmetic
// production never performed -- so every probing test slept 0-3 seconds.
$suite->test(
    'a configured pause of 0 costs the probe path no wall-clock time',
    function () use ($hash, $oldTorrent, $topicId, $topicUrl) {
        $started = microtime(true);
        // Five probes: one is 3 chances in 4 of catching an unclamped jitter, five
        // make a green run on the old arithmetic a 1-in-1024 accident.
        for ($probe = 0; $probe < 5; $probe++) {
            hReset();
            $GLOBALS['rutrackerLayer2Enabled'] = true;
            $GLOBALS['rutrackerAnnouncePause'] = 0;
            hQueueTopicKnown($topicId);
            hQueueLayer1([hCandidateRow()]);
            Snoopy::queueAny(200, hRegisteredBody());
            rXMLRPCRequest::queue('d.set_custom', true, false, []); // resetDeletion

            strictAssertSame(
                ruTrackerChecker::STE_UPTODATE,
                RuTrackerCheckImpl::download_torrent($topicUrl, $hash, $oldTorrent),
                'sanity: a probe really was sent, so the paced sleep really was on the path',
            );
        }
        $elapsed = microtime(true) - $started;
        // Two seconds is orders of magnitude above what five stubbed flows cost
        // (the whole file runs in hundredths of a second) and far below what one
        // unclamped jitter draw would add, so a loaded machine cannot fail this
        // and the old arithmetic could not pass it except by a rare accident.
        strictAssertTrue(
            $elapsed < 2.0,
            'five probes at a pause of 0 must not sleep at all, took ' . round($elapsed, 2) . ' s',
        );
    },
);

$exitCode = $suite->run();
strictRemoveTree($GLOBALS['tmpState']);
strictSetPrivateStatic('RuTrackerState', 'dir', null);
exit($exitCode);
