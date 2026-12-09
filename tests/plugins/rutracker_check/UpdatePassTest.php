<?php

/**
 * Tests for plugins/rutracker_check/updatepass.php.
 *
 * The scheduler must exercise the real checker claims and atomic projection
 * paths. Load its class body behind the shared RPC doubles without executing
 * check.php's live plugin bootstrap.
 */

require_once(__DIR__ . '/TestLib.php');

eval(loadClassDefinition(
    testFindRepoRoot() . '/plugins/rutracker_check/check.php',
    'ruTrackerChecker'
));

require_once(testFindRepoRoot() . '/plugins/rutracker_check/detector.php');
require_once(testFindRepoRoot() . '/plugins/rutracker_check/forumindex.php');
require_once(testFindRepoRoot() . '/plugins/rutracker_check/announce.php');

if (!defined('ERASEDATA_CLEANUP_NONE')) define('ERASEDATA_CLEANUP_NONE', 'none');
if (!defined('ERASEDATA_CLEANUP_READY')) define('ERASEDATA_CLEANUP_READY', 'ready');
if (!defined('ERASEDATA_CLEANUP_RETRY')) define('ERASEDATA_CLEANUP_RETRY', 'retry');

class UpdatePassErasedataFake
{
    public static $recoverResults = array();
    public static $cancelResults = array();
    public static $kickResults = array();
    public static $recoverCalls = array();
    public static $cancelCalls = array();
    public static $kickCalls = array();
    public static $events = array();

    public static function reset()
    {
        self::$recoverResults = array();
        self::$cancelResults = array();
        self::$kickResults = array();
        self::$recoverCalls = array();
        self::$cancelCalls = array();
        self::$kickCalls = array();
        self::$events = array();
    }

    public static function next(&$results, $default)
    {
        return count($results) ? array_shift($results) : $default;
    }
}

function erasedataRecoverObsoleteCleanup($oldHash, $newHash, $marker, $replacementRecord, &$reason = null)
{
    UpdatePassErasedataFake::$recoverCalls[] = array($oldHash, $newHash, $marker, $replacementRecord);
    UpdatePassErasedataFake::$events[] = 'recover:' . $oldHash;
    return UpdatePassErasedataFake::next(UpdatePassErasedataFake::$recoverResults, ERASEDATA_CLEANUP_NONE);
}

function erasedataCancelObsoleteCleanupGeneration($oldHash, $newHash, $marker, $replacementRecord)
{
    UpdatePassErasedataFake::$cancelCalls[] = array($oldHash, $newHash, $marker, $replacementRecord);
    UpdatePassErasedataFake::$events[] = 'cancel:' . $oldHash;
    return UpdatePassErasedataFake::next(UpdatePassErasedataFake::$cancelResults, ERASEDATA_CLEANUP_NONE);
}

function erasedataKickCollector($oldHash)
{
    UpdatePassErasedataFake::$kickCalls[] = $oldHash;
    UpdatePassErasedataFake::$events[] = 'kick:' . $oldHash;
    return UpdatePassErasedataFake::next(UpdatePassErasedataFake::$kickResults, true);
}

require_once(testFindRepoRoot() . '/plugins/rutracker_check/conf.php');
require_once(testFindRepoRoot() . '/plugins/rutracker_check/updatepass.php');

// The real checker delegates META_PENDING rows to this collaborator. Its own
// state machine is covered by MetaFetchTest; here the small double lets the
// scheduler prove that a pump step does not acknowledge forum-aware work.
class RuTrackerMetaFetch
{
    public static $calls = array();
    public static $result = 9;
    // When set, the step ends the way createTorrent() ends a replacement whose
    // local cleanup was refused: through the checker's own postponement.
    public static $localRefusal = null;

    public static function pump($hash, $now)
    {
        self::$calls[] = array('hash' => $hash, 'now' => $now,
            'scheduledAt' => strictGetPrivateStatic('ruTrackerChecker', 'activeRunIdentity')['scheduledAt'] ?? null);
        if (self::$localRefusal !== null)
            strictInvoke('ruTrackerChecker', 'postponeLocalRefusal',
                array($hash, str_repeat('B', 40), self::$localRefusal));
        return self::$result;
    }
}

// Minimal Snoopy double for RuTrackerUpdatePass::pollFeed()'s default
// (no-$client) branch: a single response queue is enough because pollFeed
// only ever fetches one URL (the feed) through it, and records the raw
// request headers so a test can assert If-None-Match was actually sent.
class Snoopy
{
    // As the real client names its throttle refusal (php/Snoopy.class.inc).
    const REQUEST_THROTTLED = 'request-throttled';
    public static $queue = array();
    public static $requests = array();
    // When set, answers every fetch by URL instead of the queue.
    public static $responder = null;

    public $status = 0;
    public $results = '';
    public $headers = array();
    public $rawheaders = array();
    public $read_timeout = 0;
    public $_fp_timeout = 0;
    public $agent = '';
    public $error = '';

    public static function reset()
    {
        self::$queue = array();
        self::$requests = array();
        self::$responder = null;
    }

    public static function queue($status, $results, $headers = array())
    {
        self::$queue[] = array($status, $results, $headers);
    }

    public function fetchComplex($url, $method = 'GET', $contentType = '', $body = '')
    {
        self::$requests[] = array('url' => $url, 'rawheaders' => $this->rawheaders);
        if (self::$responder !== null) {
            list($this->status, $this->results, $this->headers) = call_user_func(self::$responder, $url);
            return true;
        }
        if (!count(self::$queue))
            throw new RuntimeException("Unexpected feed fetch: {$url}");
        list($this->status, $this->results, $this->headers) = array_shift(self::$queue);
        return true;
    }
}

$suite = new StrictTestSuite();

function upTest($suite, $name, $callback)
{
    $suite->test($name, function () use ($callback) {
        UpdatePassErasedataFake::reset();
        // Pass 0 leaves pass 2 in plain view order; the rotation tests set it.
        strictSetPrivateStatic('RuTrackerUpdatePass', 'rotationPass', 0);
        $hadInterval = array_key_exists('rutrackerKinozalCycleInterval', $GLOBALS);
        $interval = $GLOBALS['rutrackerKinozalCycleInterval'] ?? null;
        $GLOBALS['rutrackerKinozalCycleInterval'] = 0;
        try { return strictWithStateDir('chk-updatepass', $callback); }
        finally {
            strictSetPrivateStatic('RuTrackerUpdatePass', 'rotationPass', null);
            if ($hadInterval) $GLOBALS['rutrackerKinozalCycleInterval'] = $interval;
            else unset($GLOBALS['rutrackerKinozalCycleInterval']);
        }
    });
}

// 9 columns in the current wire-format order (hash, state, time, label,
// message, chk-del, chk-msg, tracker blob, local id). chk-stime was dropped from the
// scan: it was carried to run() and read by nobody. The FIELD still exists and
// the deletion logic still reads it on its own.
function upRow($hash, $failed, $host = 'bt.t-ru.org', $state = '3', $message = '', $label = '', $del = '', $msg = '', $time = '100')
{
    return array($hash, $state, $time, $label, $message, $del, $msg,
        "http://{$host}/ann?pk=x|1|{$failed}|" . ($failed ? '0' : '5') . '#',
        str_repeat('A', 40));
}

// run() no longer writes its fast-path verdicts where it decides them: they are
// buffered and flushed behind ONE fresh scan, so a row a concurrent
// batch_check.php moved since the cycle-start snapshot is left alone (see
// RuTrackerUpdatePass::flushVerdicts). Unless a case is specifically about a row
// that moved, the scan just confirms what the snapshot said.
function upQueueProjection($rows, $callback = null)
{
    if ($callback !== null) {
        rXMLRPCRequest::queue('d.multicall', true, false, $callback);
        return;
    }
    $live = array();
    foreach ($rows as $row)
        $live = array_merge($live, array($row['hash'], (string) $row['state'],
            (string) $row['time'], (string) $row['del'], (string) $row['msg'],
            (string) $row['local_id']));
    rXMLRPCRequest::queue('d.multicall', true, false, $live);
}

function upGuardedWrites()
{
    return array_values(array_filter(rXMLRPCRequest::requestsFor('branch'), function ($request) {
        return strpos((string) $request['commands'][0]->params[1], getCmd('d.get_local_id=')) !== false;
    }));
}

function upAssertGuardedField($request, $key, $value, $message)
{
    $body = (string) $request['commands'][0]->params[2];
    $atom = RuTrackerAtomicOwnership::quoteRtorrentArgument(
        '$' . getCmd('d.set_custom=') . $key . ','
        . RuTrackerAtomicOwnership::quoteRtorrentArgument((string) $value));
    strictAssertTrue(strpos($body, $atom) !== false, $message);
}

function upGuardedActions($commands)
{
    $body = str_replace('\\"', '"', (string) $commands[0]->params[2]);
    preg_match_all('/\$d\.set_custom=([a-z-]+),"([^"]*)"/', $body, $matches, PREG_SET_ORDER);
    $actions = array();
    foreach ($matches as $match) $actions[] = array($match[1], $match[2]);
    return $actions;
}

function upApplyGuardedProjection(&$model, $commands, $prefix = null)
{
    $actions = upGuardedActions($commands);
    $limit = $prefix === null ? count($actions) : min((int) $prefix, count($actions));
    for ($index = 0; $index < $limit; $index++) {
        list($field, $value) = $actions[$index];
        $key = array('chk-state' => 'state', 'chk-time' => 'time',
            'chk-stime' => 'stime', 'chk-msg' => 'msg', 'chk-del' => 'del')[$field];
        $model[$key] = $value;
    }
    return array(RuTrackerAtomicOwnership::SENTINEL_ACTED);
}

function upProjectionValues($model, $commands)
{
    $values = array();
    foreach ($commands as $command) {
        if ($command->command === getCmd('d.get_local_id')) {
            $values[] = str_repeat('A', 40);
            continue;
        }
        $field = array(
            'chk-state' => 'state', 'chk-time' => 'time', 'chk-stime' => 'stime',
            'chk-msg' => 'msg', 'chk-del' => 'del',
        )[$command->params[1]];
        $values[] = (string) $model[$field];
    }
    return $values;
}


function upFeed()
{
    return '<?xml version="1.0" encoding="utf-8"?>'
        . '<feed xmlns="http://www.w3.org/2005/Atom">'
        . '<entry><title>[Обновлено] Topic one</title>'
        . '<link href="https://rutracker.org/forum/viewtopic.php?t=100"/>'
        . '<category term="f-11"/></entry>'
        . '<entry><title>Topic two</title>'
        . '<link href="https://rutracker.org/forum/viewtopic.php?t=200"/>'
        . '<category term="f-22"/></entry>'
        . '</feed>';
}

upTest($suite, 'parseMulticall maps all 9 columns and drops a trailing partial row', function () {
    $values = array_merge(
        array('AAAA', '3', '100', 'lbl', 'msg', '2:150', 'дамп: строки нет, цикл 2/3',
            'http://bt.t-ru.org/ann?pk=x|1|0|5#', 'local-A'),
        array('leftover') // fewer than COLUMNS values left over: must be dropped, not guessed at
    );
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    strictAssertSame(1, count($rows), 'the partial trailing group is dropped');
    strictAssertSame(array(
        'hash' => 'AAAA', 'state' => 3, 'time' => 100, 'label' => 'lbl',
        'message' => 'msg', 'del' => '2:150', 'msg' => 'дамп: строки нет, цикл 2/3',
        'trackers' => array(array('url' => 'http://bt.t-ru.org/ann?pk=x', 'enabled' => 1, 'failed' => 0, 'success' => 5)),
        'trackers_complete' => true, 'local_id' => 'local-A',
    ), $rows[0], 'full field mapping');
});

upTest($suite, 'a malformed tracker frame cannot lend its global message to RuTracker', function () {
    $hash = str_repeat('A', 40);
    $values = array(
        $hash, '3', '100', '', 'Tracker: [Could not resolve hostname]', '', '',
        'http://bt.t-ru.org/ann|1|6|0#http://foreign.example/ann?token=a|b|1|4|0#',
        str_repeat('A', 40),
    );
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    strictAssertSame(false, $rows[0]['trackers_complete'], 'the framing loss survives parseMulticall');

    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($seen) use (&$checked) {
        $checked[] = $seen;
    });
    $GLOBALS['rutrackerFuseShare'] = 0.2;
    $GLOBALS['rutrackerFuseFloor'] = 3;
    rXMLRPCRequest::reset();

    $result = RuTrackerUpdatePass::run($rows);
    strictAssertSame(array($hash), $result['checked'],
        'the uncertain global message cannot suppress the full checker');
    strictAssertSame(array($hash), $checked, 'the checker receives the candidate');
});

upTest($suite, 'isTrackerSupported matches any tracker row, not just the first', function () {
    $filters = array('/t-ru\.org/i');
    strictAssertTrue(RuTrackerUpdatePass::isTrackerSupported(
        array(array('url' => 'dht://'), array('url' => 'http://bt.t-ru.org/ann')), $filters
    ), 'RuTracker row after a leading dht:// row must still match');
    strictAssertTrue(!RuTrackerUpdatePass::isTrackerSupported(
        array(array('url' => 'dht://'), array('url' => 'http://example.com/ann')), $filters
    ), 'no row matches -> unsupported');
    strictAssertTrue(!RuTrackerUpdatePass::isTrackerSupported(array(), $filters), 'no rows at all -> unsupported');
});

upTest($suite, 'candidates go to the checker, alive stay home, fuse trips per host', function () {
    $values = array_merge(
        upRow(str_repeat('A', 40), 0),               // alive
        upRow(str_repeat('B', 40), 6),                // candidate bt
        upRow(str_repeat('C', 40), 6, 'bt2.t-ru.org'),
        upRow(str_repeat('D', 40), 6, 'bt2.t-ru.org'),
        upRow(str_repeat('E', 40), 6, 'bt2.t-ru.org'),
        upRow(str_repeat('F', 40), 0, 'bt2.t-ru.org')  // alive
    );
    // bt2: total 4, candidates 3 -> floor 3 reached -> fuse trips; bt: 1 of 2 -> holds below the floor.
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    strictAssertSame(6, count($rows), 'six torrents parsed');

    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use (&$checked) { $checked[] = $hash; });
    rXMLRPCRequest::reset();
    // A/F carry state+time+stime. C/D/E carry state+time+the fuse message.
    // Both projections are three fields, and each row is written in one bundle.
    for ($i = 0; $i < 5; $i++)
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    upQueueProjection($rows);
    $result = RuTrackerUpdatePass::run($rows);
    strictAssertSame(array(str_repeat('B', 40)), $result['checked'], 'only the bt candidate is checked');
    strictAssertSame(array('bt2.t-ru.org'), $result['fused'], 'bt2 fuse tripped');
    strictAssertSame(2, $result['uptodate'], 'A and F counted as up to date');
    strictAssertSame($checked, $result['checked'], 'checker callback used');

    $writes = upGuardedWrites();
    strictAssertSame(5, count($writes), 'two UPTODATE and three fused verdicts use one guarded branch each');
    $fusedWrites = array_values(array_filter($writes, function ($request) {
        return strpos($request['commands'][0]->params[2], 'chk-msg') !== false;
    }));
    strictAssertSame(3, count($fusedWrites), 'the three fused rows carry their message in the branch');
    foreach ($fusedWrites as $request)
        upAssertGuardedField($request, 'chk-msg', ruTrackerChecker::CHKMSG_FUSE . '|bt2.t-ru.org',
            'the fuse token carries the tripped host');
});

upTest($suite, 'cold torrents are skipped entirely: no checker call, no state write', function () {
    $values = upRow(str_repeat('A', 40), 0);
    // The blob is second from the end, before local_id. Address it relative
    // to the end so a column change cannot silently append another value.
    $values[count($values) - 2] = 'http://bt.t-ru.org/ann?pk=x|1|0|0#'; // failed=0, success=0 -> cold
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) { throw new RuntimeException('must not run'); });
    rXMLRPCRequest::reset();
    $result = RuTrackerUpdatePass::run($rows);
    strictAssertSame(array(), $result['checked'], 'cold not checked');
    strictAssertSame(0, $result['uptodate'], 'cold is not up to date either');
    strictAssertSame(array(), rXMLRPCRequest::$requests, 'no state write for a torrent whose counters never moved');
});

// A share written as 20 instead of 0.2 is the obvious mistake for "20%".
// Clamping it to 1.0 requires every row on a host to fail, which can leave
// the fuse nearly inert. The safe default must take effect visibly.
upTest($suite, 'an out-of-range fuse share uses the safe default and reports the error', function () {
    $saved = array(
        'share' => isset($GLOBALS['rutrackerFuseShare']) ? $GLOBALS['rutrackerFuseShare'] : null,
        'floor' => isset($GLOBALS['rutrackerFuseFloor']) ? $GLOBALS['rutrackerFuseFloor'] : null,
    );
    try {
        $values = array_merge(
            upRow(str_repeat('C', 40), 6, 'bt2.t-ru.org'),
            upRow(str_repeat('D', 40), 6, 'bt2.t-ru.org'),
            upRow(str_repeat('E', 40), 6, 'bt2.t-ru.org'),
            upRow(str_repeat('F', 40), 0, 'bt2.t-ru.org')
        );

        $GLOBALS['rutrackerFuseShare'] = 20;
        $GLOBALS['rutrackerFuseFloor'] = 3;
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) {});
        rXMLRPCRequest::reset();
        for ($i = 0; $i < 4; $i++)
            rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));
        $rows = RuTrackerUpdatePass::parseMulticall($values);
        upQueueProjection($rows);
        $result = null;
        $log = testCapturedAppLog(function () use ($rows, &$result) {
            $result = RuTrackerUpdatePass::run($rows);
        });
        strictAssertSame(array('bt2.t-ru.org'), $result['fused'],
            'invalid 20 uses the default 0.2, so three of four failed rows trip the fuse');
        strictAssertSame(array(), $result['checked'], 'the tripped host is not dispatched');
        strictAssertTrue(strpos($log, 'invalid rutrackerFuseShare > 1; using default 0.2') !== false,
            'the bad configuration is visible with diagnostics disabled');

        // Zero and zero: the floor keeps a host with no candidates at all from
        // fusing, which would otherwise stop the plugin checking anything.
        $GLOBALS['rutrackerFuseShare'] = 0;
        $GLOBALS['rutrackerFuseFloor'] = 0;
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) {});
        rXMLRPCRequest::reset();
        for ($i = 0; $i < 8; $i++) rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));
        $healthy = RuTrackerUpdatePass::parseMulticall(upRow(str_repeat('A', 40), 0, 'bt3.t-ru.org'));
        $result = RuTrackerUpdatePass::run($healthy);
        strictAssertSame(array(), $result['fused'],
            'a host with no candidates is never fused, whatever the floor is set to');
    } finally {
        foreach ($saved as $key => $value) {
            $name = 'rutrackerFuse' . ucfirst($key);
            if ($value === null) unset($GLOBALS[$name]);
            else $GLOBALS[$name] = $value;
        }
    }
});

// The fuse's whole point is that it excludes settled verdicts from its
// statistics: a deleted topic answers 'candidate' for ever by design, so
// counting a few of them would hold their host tripped permanently. But a
// settled row falls through the week-long rest gate once every seven days, and
// overwriting it there would make it un-settled -- so the NEXT cycle counts it.
// Each outage would convert a few more graveyard rows into evidence of an
// outage, and since the fuse branch never dispatches, nothing could put them
// back. The end state is a host that stays tripped on nothing but its own dead
// topics, with every live candidate on it never investigated again.
upTest($suite, 'a fused host defers a settled verdict rather than eating it', function () {
    $past = time() - RuTrackerUpdatePass::SETTLED_RECHECK - 1;
    $values = array_merge(
        // Three live candidates on the host trip the fuse.
        upRow(str_repeat('A', 40), 6, 'bt2.t-ru.org'),
        upRow(str_repeat('B', 40), 6, 'bt2.t-ru.org'),
        upRow(str_repeat('C', 40), 6, 'bt2.t-ru.org'),
        // And one long-settled DELETED row, past its weekly rest, on the same
        // host: it falls through the gate on exactly this cycle.
        upRow(str_repeat('D', 40), 6, 'bt2.t-ru.org', (string) ruTrackerChecker::STE_DELETED,
              '', '', '', '', (string) $past)
    );
    $rows = RuTrackerUpdatePass::parseMulticall($values);

    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use (&$checked) { $checked[] = $hash; });
    rXMLRPCRequest::reset();
    for ($i = 0; $i < 3; $i++)
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    upQueueProjection($rows);
    $result = RuTrackerUpdatePass::run($rows);
    strictAssertSame(array('bt2.t-ru.org'), $result['fused'], 'the three live candidates trip the fuse');

    $written = array();
    foreach (upGuardedWrites() as $write)
        $written[] = $write['commands'][0]->params[0];
    strictAssertTrue(!in_array(str_repeat('D', 40), $written, true),
        'the settled row is left exactly as it was -- rewriting it would un-settle it');
    strictAssertSame(3, count($written), 'only the three live candidates are marked fused');
    strictAssertSame(array(), $checked, 'and a fused host dispatches nothing');
});

// Domain names are case-insensitive, so one host written two ways is one host.
// Keyed on the raw spelling, BT.T-RU.ORG became a fuse group of its own and
// neither half could reach the floor -- a fleet-wide outage would then be
// mistaken for many individual dead torrents. The announce budget already had
// this rule; the fuse now shares it rather than owning a second copy.
upTest($suite, 'the fuse counts one host once, however it is spelled', function () {
    $values = array_merge(
        upRow(str_repeat('C', 40), 6, 'bt2.t-ru.org'),
        upRow(str_repeat('D', 40), 6, 'BT2.T-RU.ORG'),
        upRow(str_repeat('E', 40), 6, 'bt2.t-ru.org.'),
        upRow(str_repeat('F', 40), 0, 'Bt2.T-Ru.Org')   // alive
    );
    $rows = RuTrackerUpdatePass::parseMulticall($values);

    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) {});
    rXMLRPCRequest::reset();
    for ($i = 0; $i < 4; $i++)
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    $result = RuTrackerUpdatePass::run($rows);
    strictAssertSame(array('bt2.t-ru.org'), $result['fused'],
        'four spellings are one group of four, which reaches the floor and trips');
    strictAssertSame(array(), $result['checked'],
        'so nothing is checked: the host is down, not the torrents');
});

// A disabled t-ru row answers 'none' in classify() AND '' in hostOf(): the
// torrent takes the same generic-dispatch path as one with no RuTracker row
// at all. Anything else -- a verdict of 'none' with a reported host -- left
// it stranded between the two paths, frozen at whatever chk-state it last
// carried (a stale "checking..." included), with nothing ever touching it.
upTest($suite, 'a disabled tracker row is handed to the generic dispatch, never frozen between the paths', function () {
    $values = upRow(str_repeat('A', 40), 6);
    // The tracker blob is second from the end, before local_id. A stale fixed
    // index can append a value and leave the original enabled=1 row intact,
    // making this case exercise a candidate under a disabled-row name.
    $values[count($values) - 2] = 'http://bt.t-ru.org/ann?pk=x|0|6|0#'; // enabled=0
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    $ran = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use (&$ran) { $ran[] = $hash; });
    rXMLRPCRequest::reset();
    $result = RuTrackerUpdatePass::run($rows);
    strictAssertSame(array(str_repeat('A', 40)), $ran, 'the generic dispatch runs it, exactly like a no-t-ru-row torrent');
    strictAssertSame(array(str_repeat('A', 40)), $result['checked'], 'and reports it checked');
});

upTest($suite, 'expired settled verdict survives a transport-only announce failure without writes', function () {
    $past = (string) (time() - RuTrackerUpdatePass::SETTLED_RECHECK - 1);
    foreach (array(
        array(ruTrackerChecker::STE_DELETED, 'deleting|3/3'),
        array(ruTrackerChecker::STE_ABSORBED, 'absorbed|123'),
        array(ruTrackerChecker::STE_NOT_NEED, ruTrackerChecker::CHKMSG_TOPIC_STATUS . '|4'),
    ) as $case) {
        $values = upRow(str_repeat('A', 40), 6, 'bt.t-ru.org', (string) $case[0],
            'Tracker: [Could not resolve hostname]', '', '', $case[1], $past);
        $rows = RuTrackerUpdatePass::parseMulticall($values);
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function () {
            throw new RuntimeException('a transport verdict cannot dispatch the checker');
        });
        rXMLRPCRequest::reset();
        upQueueProjection($rows);
        RuTrackerUpdatePass::run($rows);
        upAssertNoCustomWrites('state ' . $case[0] . ' keeps its state, time and message unchanged');
    }
});

upTest($suite, 'a transport-error message marks CANT_REACH_TRACKER without running the checker', function () {
    $values = upRow(str_repeat('A', 40), 6, 'bt.t-ru.org', '3', 'Tracker: [Could not resolve hostname]');
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) { throw new RuntimeException('must not run'); });
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    upQueueProjection($rows);
    $result = RuTrackerUpdatePass::run($rows);
    strictAssertSame(array(), $result['checked'], 'transport candidates are never checked directly');
    strictAssertSame(1, count(upGuardedWrites()), 'CANT_REACH_TRACKER written once');
    strictAssertTrue(strpos(upGuardedWrites()[0]['commands'][0]->params[2], 'chk-msg') === false,
        'no message write is included for transport error');
});

upTest($suite, 'a fast-path verdict is dropped when the row moved since the cycle-start snapshot', function () {
    // The fast paths decide from the snapshot update.php took at the top
    // of the cycle and write without asking again. A "check" click runs through
    // batch_check.php, which takes NO cycle lock, reads state live and can leave
    // STE_META_PENDING behind while this pass still holds the old value --
    // writing UPTODATE over it strands the metadata fetch until the orphan
    // sweep. The verdicts are therefore flushed behind one fresh scan.
    $values = upRow(str_repeat('A', 40), 0);
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    rXMLRPCRequest::reset();
    // The row is no longer what the snapshot said: a click got there first.
    rXMLRPCRequest::queue('d.multicall', true, false,
        array(str_repeat('A', 40), (string) ruTrackerChecker::STE_META_PENDING, '100', '', '', str_repeat('A', 40)));

    $result = RuTrackerUpdatePass::run($rows);

    strictAssertSame(0, $result['uptodate'], 'a verdict that was not written is not counted');
    strictAssertSame(array(), upGuardedWrites(),
        'the newer state a concurrent worker wrote is left alone');
});

upTest($suite, 'a fast-path verdict does not overwrite a same-state row checked again since the snapshot', function () {
    $rows = RuTrackerUpdatePass::parseMulticall(upRow(str_repeat('A', 40), 0));
    rXMLRPCRequest::reset();
    $newer = $rows[0];
    $newer['time']++;
    upQueueProjection(array($newer));
    // Make an accidentally admitted mutation observable rather than letting
    // an unavailable branch reply mask the missing time comparison.
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));
    $result = RuTrackerUpdatePass::run($rows);
    strictAssertSame(0, $result['uptodate'], 'the later check keeps its own clock and verdict');
    strictAssertSame(array(), upGuardedWrites(), 'time alone changing invalidates the stale projection');
});

upTest($suite, 'a fast-path verdict does not cross a same-hash delete and readd', function () {
    $hash = str_repeat('A', 40);
    $GLOBALS['ignoreLabels'] = array('tv-sonarr');
    $rows = RuTrackerUpdatePass::parseMulticall(
        upRow($hash, 0, 'bt.t-ru.org', '0', '', 'tv-sonarr', '', '', '0'));
    $rows[0]['local_id'] = str_repeat('1', 40);
    rXMLRPCRequest::reset();
    // A fresh torrent can have the same infohash and empty chk fields. The
    // local id changes even though the projection still compares equal.
    rXMLRPCRequest::queue('d.multicall', true, false,
        array($hash, '', '', '', '', str_repeat('2', 40)));

    $result = RuTrackerUpdatePass::run($rows);

    strictAssertSame(0, $result['uptodate'], 'the old verdict is not counted for the new generation');
    strictAssertSame(array(), upGuardedWrites(),
        'the newly loaded torrent keeps its own empty state');
});

upTest($suite, 'a same-hash replacement after the fresh scan is refused by the daemon branch', function () {
    $hash = str_repeat('A', 40);
    $GLOBALS['ignoreLabels'] = array('tv-sonarr');
    $rows = RuTrackerUpdatePass::parseMulticall(
        upRow($hash, 0, 'bt.t-ru.org', '0', '', 'tv-sonarr', '', '', '0'));
    $rows[0]['local_id'] = str_repeat('1', 40);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false,
        array($hash, '', '', '', '', str_repeat('1', 40)));
    // The torrent is replaced after the scan: the daemon evaluates the
    // condition against the new local id and refuses the old projection.
    rXMLRPCRequest::queue('branch', true, false,
        array(RuTrackerAtomicOwnership::SENTINEL_SKIPPED));

    $result = RuTrackerUpdatePass::run($rows);

    strictAssertSame(0, $result['uptodate'], 'the refused verdict is not counted');
    $writes = upGuardedWrites();
    strictAssertSame(1, count($writes), 'one conditional action, not a hash-only setter');
    $params = $writes[0]['commands'][0]->params;
    strictAssertSame($hash, $params[0], 'target hash');
    strictAssertTrue(strpos($params[1], getCmd('d.get_local_id=')) !== false
        && strpos($params[1], str_repeat('1', 40)) !== false,
        'the daemon condition binds the write to the old local id');
    upAssertGuardedField($writes[0], 'chk-state', ruTrackerChecker::STE_IGNORED,
        'the refused branch carried the expected old verdict');
    strictAssertSame(array(), rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom'),
        'no unconditional state setter follows a refused branch');
});

upTest($suite, 'a lost guarded reply cannot be confirmed by a new same-hash torrent', function () {
    $hash = str_repeat('A', 40);
    $rows = RuTrackerUpdatePass::parseMulticall(
        upRow($hash, 0, 'bt.t-ru.org', '0', '', '', '', '', '0'));
    $rows[0]['local_id'] = str_repeat('1', 40);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false,
        array($hash, '', '', '', '', str_repeat('1', 40)));
    $written = array();
    rXMLRPCRequest::queue('branch', false, false, function ($commands) use (&$written) {
        foreach (upGuardedActions($commands) as $action) $written[$action[0]] = $action[1];
        return array(); // The daemon reply was lost after the action.
    });
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom', 'd.get_local_id'),
        true, false, function () use (&$written) {
            return array($written['chk-state'], $written['chk-time'],
                $written['chk-stime'], str_repeat('2', 40));
        });

    $result = RuTrackerUpdatePass::run($rows);

    strictAssertSame(0, $result['uptodate'],
        'matching custom fields on a new local id do not confirm the lost old write');
    strictAssertSame(1, count(upGuardedWrites()), 'the action was tried only once');
    strictAssertSame(1, count(rXMLRPCRequest::requestsFor(
        'd.get_custom|d.get_custom|d.get_custom|d.get_local_id')), 'readback included local id');
});

upTest($suite, 'the verification scan runs once for the whole cycle, not once per row', function () {
    // The per-row cost is what this pass exists to avoid: ~340 rows a cycle.
    $values = array();
    foreach (range(1, 5) as $n)
        $values = array_merge($values, upRow(str_repeat(chr(64 + $n), 40), 0));
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    rXMLRPCRequest::reset();
    $live = array();
    foreach (range(1, 5) as $n)
        $live = array_merge($live, array(str_repeat(chr(64 + $n), 40), '3', '100', '', '',
            str_repeat('A', 40)));
    rXMLRPCRequest::queue('d.multicall', true, false, $live);
    foreach (range(1, 5) as $n)
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    $result = RuTrackerUpdatePass::run($rows);

    strictAssertSame(5, $result['uptodate'], 'every unchanged row still gets its verdict');
    strictAssertSame(1, count(rXMLRPCRequest::requestsFor('d.multicall')),
        'one scan for the cycle, whatever the row count');
});

upTest($suite, 'a verification scan that fails writes nothing rather than guessing', function () {
    $values = upRow(str_repeat('A', 40), 0);
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', false, false, array());

    $result = RuTrackerUpdatePass::run($rows);

    strictAssertSame(0, $result['uptodate'], 'nothing is claimed to have been written');
    strictAssertSame(array(), upGuardedWrites(),
        'these verdicts are cheap to derive again next cycle; a blind write is not');
});

upTest($suite, 'an alive row with a leftover deletion counter and message clears both, with no extra read', function () {
    $values = upRow(str_repeat('A', 40), 0, 'bt.t-ru.org', '3', '', '', '2:900', 'deleting|2/3');
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) { throw new RuntimeException('alive rows never reach the checker'); });
    rXMLRPCRequest::reset();
    // Everything needed (chk-del, chk-msg) already rode in on the row. The
    // state, shared timestamp and both clears are one five-field bundle.
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    upQueueProjection($rows);
    $result = RuTrackerUpdatePass::run($rows);

    strictAssertSame(1, $result['uptodate'], 'still counted as up to date');
    strictAssertSame(2, count(rXMLRPCRequest::$requests),
        'the cycle scan and one complete verdict bundle -- and nothing per row');
    strictAssertSame(1, count(rXMLRPCRequest::requestsFor('d.multicall')),
        'one verification scan for the whole cycle, not one read per row');
    $writes = upGuardedWrites();
    strictAssertSame(1, count($writes), 'one guarded verdict branch');
    upAssertGuardedField($writes[0], 'chk-msg', '', 'stale message reset inside the verdict');
    upAssertGuardedField($writes[0], 'chk-del', '', 'deletion counter reset inside the verdict');
});

upTest($suite, 'an alive row with nothing to clear writes only the state, no clearing round trip', function () {
    $values = upRow(str_repeat('A', 40), 0); // chk-del and chk-msg both blank
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    upQueueProjection($rows);
    $result = RuTrackerUpdatePass::run($rows);

    strictAssertSame(1, $result['uptodate'], 'still counted as up to date');
    strictAssertSame(2, count(rXMLRPCRequest::$requests),
        'the cycle scan and the state write; nothing to clear means no clearing request');
    strictAssertSame(1, count(rXMLRPCRequest::requestsFor('d.multicall')),
        'and still just one verification scan');
    strictAssertTrue(strpos(upGuardedWrites()[0]['commands'][0]->params[2], 'chk-msg') === false
        && strpos(upGuardedWrites()[0]['commands'][0]->params[2], 'chk-del') === false,
        'no message or deletion clear rides in the guarded branch');
});

// Finding 4: check.php's run() has always honoured $ignoreLabels; this
// pass's direct setState() writes for alive/transport verdicts must match,
// or an ignored torrent flaps between STE_IGNORED and a scheduler-derived
// state depending on which path last touched it.
upTest($suite, 'an ignored-label row is written STE_IGNORED, never UPTODATE/CANT_REACH_TRACKER, and never reaches the checker', function () {
    $GLOBALS['ignoreLabels'] = array('tv-sonarr');
    try {
        $values = array_merge(
            upRow(str_repeat('A', 40), 0, 'bt.t-ru.org', '3', '', 'tv-sonarr'), // alive verdict
            upRow(str_repeat('B', 40), 6, 'bt.t-ru.org', '3', 'Tracker: [Could not resolve hostname]', 'tv-sonarr') // transport verdict
        );
        $rows = RuTrackerUpdatePass::parseMulticall($values);
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) { throw new RuntimeException('an ignored row must never reach the checker'); });
        rXMLRPCRequest::reset();
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

        upQueueProjection($rows);
        $result = RuTrackerUpdatePass::run($rows);

        strictAssertSame(array(), $result['checked'], 'an ignored row is never dispatched to the checker');
        strictAssertSame(0, $result['uptodate'], 'an ignored row must not count as up to date');
        $writes = upGuardedWrites();
        strictAssertSame(2, count($writes), 'one STE_IGNORED write per ignored row');
        strictAssertSame(str_repeat('A', 40), $writes[0]['commands'][0]->params[0], 'alive row');
        strictAssertSame(str_repeat('B', 40), $writes[1]['commands'][0]->params[0], 'transport row');
        foreach ($writes as $write)
            upAssertGuardedField($write, 'chk-state', ruTrackerChecker::STE_IGNORED,
                'both rows are written IGNORED');
    } finally {
        unset($GLOBALS['ignoreLabels']);
    }
});

upTest($suite, 'META_PENDING torrents are always dispatched to the checker', function () {
    $saved = isset($GLOBALS['ignoreLabels']) ? $GLOBALS['ignoreLabels'] : null;
    $GLOBALS['ignoreLabels'] = array('tv-sonarr');
    try {
        $values = upRow(str_repeat('A', 40), 0, 'bt.t-ru.org', '9', '', 'tv-sonarr');
        $rows = RuTrackerUpdatePass::parseMulticall($values);
        $checked = array();
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use (&$checked) { $checked[] = $hash; });
        rXMLRPCRequest::reset();
        $result = RuTrackerUpdatePass::run($rows);
        strictAssertSame(array(str_repeat('A', 40)), $checked, 'meta-pending dispatched despite alive counters');
        strictAssertSame(array(), rXMLRPCRequest::$requests, 'no quiet state write races the checker for a meta-pending row');
    } finally {
        if ($saved === null) unset($GLOBALS['ignoreLabels']);
        else $GLOBALS['ignoreLabels'] = $saved;
    }
});

upTest($suite, 'an expired INPROGRESS with a live announce reaches the checker before a fast verdict', function () {
    // The scheduler snapshot has no chk-meta-new/until columns. A P row could
    // therefore be a killed begin() worker with owned fetch marks, even when
    // its cached announce says alive; only the checker can read those marks.
    $hash = str_repeat('A', 40);
    $correction = array('topic' => 200, 'forum' => 22, 'at' => time());
    RuTrackerState::save('updatepass', array('forum_corrections' => array($hash => $correction)));
    $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 0, 'bt.t-ru.org',
        (string) ruTrackerChecker::STE_INPROGRESS, '', '', '', '',
        (string) (time() - ruTrackerChecker::MAX_LOCK_TIME - 2)));
    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($candidate) use (&$checked) {
        $checked[] = $candidate;
    });
    rXMLRPCRequest::reset();

    $result = RuTrackerUpdatePass::run($rows);
    strictAssertSame(array($hash), $checked,
        'legacy P plus unscanned owned marks must reach the checker despite a live announce');
    strictAssertSame(0, $result['uptodate'], 'no UPTODATE fast verdict is counted for P');
    strictAssertSame(array(), upGuardedWrites(), 'no fast state write masks the recoverable generation');
    strictAssertSame(array(), rXMLRPCRequest::$requests,
        'no forum mapping is installed while an in-progress worker may own the hash');
    strictAssertSame($correction,
        RuTrackerState::load('updatepass')['forum_corrections'][$hash] ?? null,
        'the correction remains durable for the claimed handler check');
});

upTest($suite, 'the production default checker calls ruTrackerChecker::run with the parsed row', function () {
    $values = upRow(str_repeat('A', 40), 0, 'bt.t-ru.org', '9', 'hello');
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', null); // restore the production default
    rXMLRPCRequest::reset();
    // ruTrackerChecker::run() with a non-null $state probes torrentExists() (d.hash)
    // first; a faulted-but-answered probe means "target gone" and run() returns
    // immediately, so this alone proves the seam reached the real run() with the
    // right hash without also re-verifying run()'s own internals (CheckerTest.php's job).
    rXMLRPCRequest::queue('d.hash', true, true, array());

    $result = RuTrackerUpdatePass::run($rows);
    strictAssertSame(array(str_repeat('A', 40)), $result['checked'], 'dispatched through the real default checker');
    strictAssertSame(0, $result['results']['confirmed'] ?? null,
        'a successful no-op from the real checker is not a confirmed handler verdict');
    strictAssertSame(1, $result['results']['not-observed'] ?? null,
        'the vanished torrent has no observed handler result');
    $probes = rXMLRPCRequest::requestsFor('d.hash');
    strictAssertSame(1, count($probes), 'ruTrackerChecker::run reached its own torrentExists probe');
    strictAssertSame(str_repeat('A', 40), $probes[0]['commands'][0]->params, 'probed the dispatched hash');
});

upTest($suite, 'the default scheduler dispatch gives its aligned slot to the real checker', function () {
    $savedInterval = $GLOBALS['updateInterval'] ?? null;
    $savedRandom = $GLOBALS['schedule_rand'] ?? null;
    try {
        $GLOBALS['updateInterval'] = 60;
        $GLOBALS['schedule_rand'] = 0;
        $hash = str_repeat('A', 40);
        $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 0, 'bt.t-ru.org',
            (string) ruTrackerChecker::STE_META_PENDING));
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', null);
        RuTrackerMetaFetch::$calls = array();
        RuTrackerMetaFetch::$result = ruTrackerChecker::STE_META_PENDING;
        rXMLRPCRequest::reset();
        rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom1',
            'd.get_local_id', 'd.get_custom'), true, false,
            array((string) ruTrackerChecker::STE_META_PENDING, '100', '', str_repeat('A', 40), ''));
        $before = time();
        $result = RuTrackerUpdatePass::run($rows);
        $after = time();
        strictAssertSame(1, $result['results']['not-observed'] ?? null,
            'an early metadata pump is not an ordinary handler observation');
        strictAssertSame(0, $result['results']['confirmed'] ?? null,
            'the pump return value cannot certify a fresh handler verdict');
        strictAssertSame(1, count(RuTrackerMetaFetch::$calls), 'the real checker reached its metadata consumer');
        $slot = RuTrackerMetaFetch::$calls[0]['scheduledAt'];
        strictAssertTrue(is_int($slot), 'default dispatch supplies a slot instead of a manual-call null');
        strictAssertTrue($slot >= strictInvoke('RuTrackerUpdatePass', 'replacementAttemptSlot', array($before))
            && $slot <= strictInvoke('RuTrackerUpdatePass', 'replacementAttemptSlot', array($after)),
            'the configured hourly slot survives default dispatch and the real per-hash claim');
    } finally {
        if ($savedInterval === null) unset($GLOBALS['updateInterval']);
        else $GLOBALS['updateInterval'] = $savedInterval;
        if ($savedRandom === null) unset($GLOBALS['schedule_rand']);
        else $GLOBALS['schedule_rand'] = $savedRandom;
    }
});

// The deadline a scheduled refusal records is the end of the chain the case
// above starts: dispatchChecker() -> ruTrackerChecker::run() -> the checker's
// own postponement. A deadline counted from the refusal instead of the slot
// would hold the row through its intended retry slot.
upTest($suite, 'a default scheduled refusal records its deadline on the aligned dispatch slot', function () {
    $savedInterval = $GLOBALS['updateInterval'] ?? null;
    $savedRandom = $GLOBALS['schedule_rand'] ?? null;
    try {
        $GLOBALS['updateInterval'] = 60;
        $GLOBALS['schedule_rand'] = 0;
        $hash = str_repeat('A', 40);
        $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 0, 'bt.t-ru.org',
            (string) ruTrackerChecker::STE_META_PENDING));
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', null);
        RuTrackerMetaFetch::$calls = array();
        RuTrackerMetaFetch::$result = ruTrackerChecker::STE_META_PENDING;
        RuTrackerMetaFetch::$localRefusal = 'local file operation refused';
        rXMLRPCRequest::reset();
        rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom1',
            'd.get_local_id', 'd.get_custom'), true, false,
            array((string) ruTrackerChecker::STE_META_PENDING, '100', '', str_repeat('A', 40), ''));
        upCapturedLog(function () use ($rows) { RuTrackerUpdatePass::run($rows); });
        strictAssertSame(1, count(RuTrackerMetaFetch::$calls), 'the real checker reached its metadata consumer');
        $slot = RuTrackerMetaFetch::$calls[0]['scheduledAt'];
        strictAssertTrue(is_int($slot), 'the refusal belongs to the scheduled dispatch slot');
        $entry = RuTrackerState::load('updatepass')['replacement_backoff'][RuTrackerState::daemonKey()][$hash] ?? null;
        strictAssertTrue(is_array($entry), 'the refusal inside the scheduled run records a backoff');
        strictAssertSame(3600, $entry['length'], 'the first local refusal waits one hour');
        strictAssertSame($slot + 3600, $entry['until'],
            'the recorded deadline is the hourly dispatch slot plus the backoff, not the refusal time plus it');
    } finally {
        RuTrackerMetaFetch::$localRefusal = null;
        if ($savedInterval === null) unset($GLOBALS['updateInterval']);
        else $GLOBALS['updateInterval'] = $savedInterval;
        if ($savedRandom === null) unset($GLOBALS['schedule_rand']);
        else $GLOBALS['schedule_rand'] = $savedRandom;
    }
});

// Finding 6: chk-feed-upd used to be stamped here even though nothing in the
// plugin ever reads it back; only chk-forum (which download_torrent()'s
// resolveForum() actually reads) is written.
// The feed is the one cheap authoritative source of topic -> forum, and it was
// consulted only for topics that had no forum yet. Nothing else in the plugin
// rewrites chk-forum (see topicsAwaitingForum()'s docblock), so a topic that
// MOVED kept its stale id for good: layer 3 read the wrong forum's dump, found
// nothing, and with layer 2 confirming "unregistered" for the re-uploaded topic
// that path ends in a DELETED verdict for a topic that plainly still exists.
upTest($suite, 'pollFeed corrects a stale chk-forum and leaves a correct one alone', function () {
    $unknown = str_repeat('A', 40);
    $moved = str_repeat('B', 40);
    $current = str_repeat('C', 40);
    rXMLRPCRequest::reset();
    $client = (object) array('status' => 200, 'results' => upFeed());
    rXMLRPCRequest::queue('d.multicall', true, false, array(
        $unknown, '100', '',    // topic 100 known to the feed, forum not yet cached
        $moved, '200', '55',  // topic 200 moved: the feed says f-22, the cache says 55
        'HASH3', '0', '',      // no chk-topic yet
        'HASH4', '999', '',    // chk-topic the feed does not know about
        $current, '100', '11',  // already carries exactly what the feed says
    ));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('100', ''));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue('branch', true, false, array('APPLIED'));
    rXMLRPCRequest::queue('branch', true, false, array('APPLIED'));

    $changed = RuTrackerUpdatePass::pollFeed($client);

    $writes = rXMLRPCRequest::requestsFor('branch');
    strictAssertSame(2, count($writes), 'the unknown one and the stale one, and nothing else');
    testAssertForumBranch($writes[0], $unknown, '11', 'forum id learned from the feed');
    testAssertForumBranch($writes[1], $moved, '22',
        'and the stale id is corrected to where the topic is now');
    strictAssertSame(array($unknown, $moved), $changed,
        'successfully changed rows are returned so this cycle can recheck them');
    // HASH5 is the reason the correction is affordable: asking about known
    // topics would otherwise mean a request per fleet topic per cycle for
    // nothing at all.
    foreach ($writes as $w)
        strictAssertTrue($w['commands'][0]->params[0] !== $current,
            'a row that already carries the right id is not rewritten');
    strictAssertSame(array(), rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom'),
        'chk-feed-upd is no longer written at all');
});

upTest($suite, 'a newer feed correction progresses after an earlier setter reply was lost', function () {
    $hash = str_repeat('B', 40);
    $first = (object) array('status' => 200, 'results' => upFeed());
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array($hash, '200', '55'));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue('branch', false, false, array());
    RuTrackerUpdatePass::pollFeed($first);
    $oldFence = RuTrackerState::load('forumindex')['forum_pending'][200][$hash]['fence'];
    strictAssertSame('22', RuTrackerState::load('forumindex')['forum_pending'][200][$hash]['to'],
        'the first feed target remains uncertain after its lost setter reply');

    $second = (object) array('status' => 200,
        'results' => str_replace('f-22', 'f-33', upFeed()));
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array($hash, '200', '55'));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue('branch', false, false, array());
    RuTrackerUpdatePass::pollFeed($second);
    $state = RuTrackerState::load('forumindex');
    strictAssertSame('33', $state['forum_pending'][200][$hash]['to'] ?? null,
        'the newer target supersedes the uncertain old intent durably');
    strictAssertSame(33, RuTrackerState::load('updatepass')['forum_corrections'][$hash]['forum'],
        'the durable feed obligation and mapping intent now agree');
    strictAssertSame(1, count(rXMLRPCRequest::requestsFor('branch')),
        'a fenced setter for the newer target was sent to rTorrent');
    strictAssertTrue(strcmp($state['forum_pending'][200][$hash]['fence'], $oldFence) > 0,
        'the newer target has a larger daemon fence than the old pending setter');

    // The first setter can still execute after the newer feed was staged.
    // Its lower daemon fence must not strand the latest target.
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array($hash, '200', '22'));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '22'));
    rXMLRPCRequest::queue('d.get_custom', true, false, array($oldFence));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '22'));
    rXMLRPCRequest::queue('branch', true, false, array('APPLIED'));
    RuTrackerUpdatePass::pollFeed($second);
    $confirmed = RuTrackerState::load('forumindex');
    strictAssertSame(array(), $confirmed['forum_pending'],
        'a successful retry retires the newest pending target');
    strictAssertTrue(isset($confirmed['forum_evidence'][200]),
        'the newest target becomes committed positive evidence');
});

upTest($suite, 'a returning feed forum fences a lost setter without rewriting a clean sibling hash', function () {
    $first = str_repeat('B', 40);
    $second = str_repeat('C', 40);
    Snoopy::reset();
    Snoopy::queue(200, upFeed(), array('ETag: "v1"'));
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array($first, '200', '55'));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue('branch', false, false, array());
    RuTrackerUpdatePass::pollFeed();
    $oldFence = RuTrackerState::load('forumindex')['forum_pending'][200][$first]['fence'];
    strictAssertSame(22, RuTrackerState::load('updatepass')['forum_corrections'][$first]['forum'],
        'the old target remains durable after its reply is lost');

    $returning = str_replace('f-22', 'f-55', upFeed());
    Snoopy::queue(200, $returning, array('ETag: "v2"'));
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array(
        $first, '200', '55', $second, '200', '55'));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue('branch', true, false, array('APPLIED'));
    $changed = RuTrackerUpdatePass::pollFeed();
    strictAssertSame(array($first), $changed,
        'only the hash with the uncertain old setter needs a correction');
    $branches = rXMLRPCRequest::requestsFor('branch');
    strictAssertSame(1, count($branches), 'the clean sibling sends no branch');
    testAssertForumBranch($branches[0], $first, '55', 'the returning feed fences the old setter');
    $body = $branches[0]['commands'][0]->params[2];
    strictAssertTrue(preg_match('/chk-forum-version,([0-9]{16})/', $body, $newFence) === 1
        && strcmp($newFence[1], $oldFence) > 0,
        'the returning forum receives a later daemon fence');
    $updateState = RuTrackerState::load('updatepass');
    strictAssertSame(55, $updateState['forum_corrections'][$first]['forum'],
        'the durable checker obligation follows the returning feed');
    strictAssertSame('"v2"', $updateState['feed_etag'] ?? null,
        'the returning feed ETag is committed only after the newer fence lands');
    strictAssertTrue(!isset(RuTrackerState::load('updatepass')['forum_corrections'][$second]),
        'the clean sibling has no unnecessary correction');
    strictAssertSame(array(), RuTrackerState::load('forumindex')['forum_pending'] ?? array(),
        'the new confirmed branch retires the old pending target');
});

upTest($suite, 'a returning feed updates an older correction even after its mapping intent was retired', function () {
    $first = str_repeat('B', 40);
    $second = str_repeat('C', 40);
    RuTrackerState::save('updatepass', array('forum_corrections' => array(
        $first => array('topic' => 200, 'forum' => 22, 'at' => time()),
    )));
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array(
        $first, '200', '55', $second, '200', '55'));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    $feed = str_replace('f-22', 'f-55', upFeed());
    strictAssertSame(array($first), RuTrackerUpdatePass::pollFeed((object) array(
        'status' => 200, 'results' => $feed)),
        'only the old correction requires a fresh checker obligation');
    strictAssertSame(55, RuTrackerState::load('updatepass')['forum_corrections'][$first]['forum'],
        'the old durable target cannot be replayed after the feed returns');
    strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'),
        'the already current daemon forum needs no setter once no intent remains');
});

upTest($suite, 'a current feed forum fences an uncertain crawl setter without a correction row', function () {
    $first = str_repeat('B', 40);
    $second = str_repeat('C', 40);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue('branch', false, false, array());
    strictAssertSame(RuTrackerForumIndex::FORUM_WRITE_FAILED,
        RuTrackerForumIndex::writeForumMapping($first, 200, 22, '55', false),
        'a crawl target has an uncertain setter without an updatepass correction');
    $oldFence = RuTrackerState::load('forumindex')['forum_pending'][200][$first]['fence'];
    strictAssertSame(array(), RuTrackerState::load('updatepass')['forum_corrections'] ?? array(),
        'the crawl does not create a feed correction row');

    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array(
        $first, '200', '55', $second, '200', '55'));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue('branch', true, false, array('APPLIED'));
    $feed = str_replace('f-22', 'f-55', upFeed());
    strictAssertSame(array($first), RuTrackerUpdatePass::pollFeed((object) array(
        'status' => 200, 'results' => $feed)),
        'the feed fences only the hash with an uncertain crawl setter');
    $branches = rXMLRPCRequest::requestsFor('branch');
    strictAssertSame(1, count($branches), 'the clean second hash sends no setter');
    testAssertForumBranch($branches[0], $first, '55', 'feed revokes the uncertain crawl target');
    $body = $branches[0]['commands'][0]->params[2];
    strictAssertTrue(preg_match('/chk-forum-version,([0-9]{16})/', $body, $newFence) === 1
        && strcmp($newFence[1], $oldFence) > 0,
        'the feed installs a newer daemon marker');
});

upTest($suite, 'a feed forum correction rechecks a fresh settled candidate in the same cycle', function () {
    $hash = str_repeat('B', 40);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array($hash, '200', '55'));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue('branch', true, false, array('APPLIED'));
    $changed = RuTrackerUpdatePass::pollFeed((object) array('status' => 200, 'results' => upFeed()));
    strictAssertSame(array($hash), $changed, 'the successful correction is carried into dispatch');

    $rows = RuTrackerUpdatePass::parseMulticall(upRow(
        $hash,
        6,
        'bt.t-ru.org',
        (string) ruTrackerChecker::STE_NOT_NEED,
        '',
        '',
        '',
        ruTrackerChecker::CHKMSG_TOPIC_STATUS . '|5',
        (string) time()
    ));
    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($candidate) use (&$checked) {
        $checked[] = $candidate;
    });
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '22'));

    RuTrackerUpdatePass::run($rows, $changed);

    strictAssertSame(array($hash), $checked,
        'the authoritative new forum mapping outranks the week-long rest gate');
});

upTest($suite, 'pollFeed persists the recheck obligation before committing its ETag', function () {
    $hash = str_repeat('B', 40);
    Snoopy::reset();
    Snoopy::queue(200, upFeed(), array('ETag: "feed-etag-test-123"'));

    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array($hash, '200', '55'));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));

    $mappingChecked = false;
    rXMLRPCRequest::queue('branch', true, false, function ($commands) use ($hash, &$mappingChecked) {
        $state = RuTrackerState::load('updatepass');
        $pending = $state['forum_corrections'][$hash] ?? null;
        strictAssertSame(200, $pending['topic'] ?? null,
            'at mapping time the durable obligation names the topic');
        strictAssertSame(22, $pending['forum'] ?? null,
            'at mapping time the durable obligation names the authoritative target forum');
        strictAssertTrue(!isset($state['feed_etag']),
            'at mapping time the feed ETag has NOT yet been committed');
        $mappingChecked = true;
        return array('APPLIED');
    });

    RuTrackerUpdatePass::pollFeed();

    strictAssertTrue($mappingChecked, 'the mapping write occurred and verified intermediate order');
    $finalState = RuTrackerState::load('updatepass');
    strictAssertSame('"feed-etag-test-123"', $finalState['feed_etag'] ?? null,
        'the fresh feed ETag is committed after durable application');
    $pending = $finalState['forum_corrections'][$hash] ?? null;
    strictAssertSame(200, $pending['topic'] ?? null,
        'the durable obligation names the topic that moved');
    strictAssertSame(22, $pending['forum'] ?? null,
        'the durable obligation names the authoritative target forum');
    strictAssertTrue(isset($pending['at']) && (int) $pending['at'] > 0,
        'the obligation is timestamped so vanished hashes can age out');
});

upTest($suite, 'a durable feed correction survives a later 304 and the torrent leaving seeding', function () {
    $hash = str_repeat('B', 40);
    RuTrackerState::save('updatepass', array('forum_corrections' => array(
        $hash => array('topic' => 200, 'forum' => 22),
    )));
    $rows = RuTrackerUpdatePass::parseMulticall(upRow(
        $hash,
        6,
        'bt.t-ru.org',
        (string) ruTrackerChecker::STE_DELETED,
        '',
        '',
        '',
        ruTrackerChecker::CHKMSG_DELETING . '|3/3',
        (string) time()
    ));
    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($candidate) use (&$checked) {
        $checked[] = $candidate;
    });
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '22'));

    RuTrackerUpdatePass::run($rows); // no in-memory pollFeed() changed-set

    strictAssertSame(array($hash), $checked,
        'the persisted correction bypasses the settled rest gate in a later process');
});

upTest($suite, 'a metadata pump keeps a durable forum correction for a later handler check', function () {
    $hash = str_repeat('E', 40);
    $record = array('topic' => 200, 'forum' => 22, 'at' => time());
    RuTrackerState::save('updatepass', array('forum_corrections' => array($hash => $record)));
    $rows = RuTrackerUpdatePass::parseMulticall(upRow(
        $hash, 0, 'bt.t-ru.org', (string) ruTrackerChecker::STE_META_PENDING
    ));
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', null);
    RuTrackerMetaFetch::$calls = array();
    RuTrackerMetaFetch::$result = ruTrackerChecker::STE_META_PENDING;
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '22'));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom1', 'd.get_local_id', 'd.get_custom'),
        true, false, array((string) ruTrackerChecker::STE_META_PENDING, (string) time(), '',
            str_repeat('1', 40), ''));
    rXMLRPCRequest::queue('branch', true, false,
        array(RuTrackerAtomicOwnership::SENTINEL_ACTED));
    rXMLRPCRequest::queue('branch', true, false,
        array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    RuTrackerUpdatePass::run($rows);

    strictAssertSame(1, count(RuTrackerMetaFetch::$calls),
        'the pending metadata transaction still advances');
    strictAssertSame($record,
        RuTrackerState::load('updatepass')['forum_corrections'][$hash] ?? null,
        'metadata progress cannot retire work that only a tracker handler consumes');
});

upTest($suite, 'a durable feed correction repairs an old mapping left behind by a crash', function () {
    $hash = str_repeat('C', 40);
    RuTrackerState::save('updatepass', array('forum_corrections' => array(
        $hash => array('topic' => 200, 'forum' => 22, 'at' => time()),
    )));
    $rows = RuTrackerUpdatePass::parseMulticall(upRow(
        $hash,
        6,
        'bt.t-ru.org',
        (string) ruTrackerChecker::STE_DELETED,
        '',
        '',
        '',
        ruTrackerChecker::CHKMSG_DELETING . '|3/3',
        (string) time()
    ));
    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($candidate) use (&$checked) {
        $checked[] = $candidate;
    });
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue('branch', true, false, array('APPLIED'));

    RuTrackerUpdatePass::run($rows);

    strictAssertSame(array($hash), $checked,
        'the persisted target is installed and checked even when the feed is unavailable later');
    $writes = rXMLRPCRequest::requestsFor('branch');
    strictAssertSame(1, count($writes), 'the old mapping is repaired once');
    testAssertForumBranch($writes[0], $hash, '22',
        'the durable feed target, not the stale mapping, is restored');
});

upTest($suite, 'a corrupt durable correction writes no forum and dispatches nothing', function () {
    // The fixture above with ONLY the stored spelling changed. Read through a
    // bare (int) every one of these authorised a real d.set_custom of
    // chk-forum: '22abc', '022' and 22.9 all became the forum 22, true became
    // 1, '0x16' became 0 and '-22' stayed -22 -- and 0 and -22 are ids
    // resolveForum() can never accept, so the chk-forum they installed made
    // writeForumMapping() answer FORUM_WRITE_CURRENT for ever and bought a
    // full destructive checker run every cycle with nothing ever clearing it.
    $malformed = array(
        'forum-trailing-text' => array('topic' => 200, 'forum' => '22abc'),
        'forum-leading-zero' => array('topic' => 200, 'forum' => '022'),
        'forum-float' => array('topic' => 200, 'forum' => 22.9),
        'forum-bool' => array('topic' => 200, 'forum' => true),
        'forum-hex' => array('topic' => 200, 'forum' => '0x16'),
        'forum-negative' => array('topic' => 200, 'forum' => '-22'),
        'forum-zero' => array('topic' => 200, 'forum' => '0'),
        'forum-array' => array('topic' => 200, 'forum' => array(22)),
        'topic-leading-zero' => array('topic' => '0200', 'forum' => 22),
        'topic-float' => array('topic' => 200.7, 'forum' => 22),
        'topic-trailing-text' => array('topic' => '200abc', 'forum' => 22),
        'at-leading-zero' => array('topic' => 200, 'forum' => 22, 'at' => '0100'),
        'at-text' => array('topic' => 200, 'forum' => 22, 'at' => 'recently'),
        'at-null' => array('topic' => 200, 'forum' => 22, 'at' => null),
    );
    foreach ($malformed as $label => $stored) {
        // Every case but the two about 'at' carries a perfectly good stamp,
        // so the refusal is provably about the field under test.
        if (!array_key_exists('at', $stored)) $stored['at'] = time();
        $hash = str_repeat('C', 40);
        RuTrackerState::save('updatepass', array('forum_corrections' => array($hash => $stored)));
        $rows = RuTrackerUpdatePass::parseMulticall(upRow(
            $hash,
            6,
            'bt.t-ru.org',
            (string) ruTrackerChecker::STE_DELETED,
            '',
            '',
            '',
            ruTrackerChecker::CHKMSG_DELETING . '|3/3',
            (string) time()
        ));
        $checked = array();
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($candidate) use (&$checked) {
            $checked[] = $candidate;
        });
        rXMLRPCRequest::reset();
        rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
        rXMLRPCRequest::queue('branch', true, false, array('APPLIED'));

        RuTrackerUpdatePass::run($rows);

        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('branch')),
            $label . ': a stored spelling no reader accepts writes no chk-forum');
        strictAssertSame(array(), $checked,
            $label . ': and buys no destructive checker run');
        strictAssertSame($stored,
            RuTrackerState::load('updatepass')['forum_corrections'][$hash] ?? null,
            $label . ': and the bytes nobody could read are RETAINED, byte for byte');
    }

    // The bytes stay because deleting them buys nothing and costs the only
    // copy of the evidence. Nothing is dispatched and nothing is written
    // before this branch, so a retained row costs one log line per cycle
    // rather than a checker run, and rememberForumCorrection()'s prune drops
    // an unreadable row the next time the feed applies anything at all. The
    // same rule the checker's claim store already follows: the hash and the
    // document are named, the value never is.
    $hash = str_repeat('C', 40);
    $log = upCapturedLog(function () use ($hash) {
        RuTrackerState::save('updatepass', array('forum_corrections' => array(
            $hash => array('topic' => 200, 'forum' => '22abc', 'at' => time()),
        )));
        $rows = RuTrackerUpdatePass::parseMulticall(upRow(
            $hash, 6, 'bt.t-ru.org', (string) ruTrackerChecker::STE_DELETED, '', '', '',
            ruTrackerChecker::CHKMSG_DELETING . '|3/3', (string) time()));
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function () {
            throw new RuntimeException('a row no reader accepts must dispatch nothing');
        });
        rXMLRPCRequest::reset();
        rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
        rXMLRPCRequest::queue('branch', true, false, array('APPLIED'));
        RuTrackerUpdatePass::run($rows);
    });
    strictAssertTrue(strpos($log, 'updatepass.json') !== false,
        'the refusal names the document the unreadable row is in');
    strictAssertTrue(strpos($log, $hash) !== false, 'and the hash it is stored under');
    strictAssertTrue(strpos($log, '22abc') === false,
        'and never the stored value itself, which is not the log\'s to render');
    strictAssertSame(array('topic' => 200, 'forum' => '22abc', 'at' => (int) RuTrackerState::load(
            'updatepass')['forum_corrections'][$hash]['at'],),
        RuTrackerState::load('updatepass')['forum_corrections'][$hash] ?? null,
        'and the row an operator would need to diagnose it is still there');

    // Control: the canonical spelling of the same obligation still repairs
    // the stale mapping and still dispatches.
    $hash = str_repeat('C', 40);
    RuTrackerState::save('updatepass', array('forum_corrections' => array(
        $hash => array('topic' => 200, 'forum' => 22, 'at' => time()),
    )));
    $rows = RuTrackerUpdatePass::parseMulticall(upRow(
        $hash, 6, 'bt.t-ru.org', (string) ruTrackerChecker::STE_DELETED, '', '', '',
        ruTrackerChecker::CHKMSG_DELETING . '|3/3', (string) time()));
    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($candidate) use (&$checked) {
        $checked[] = $candidate;
    });
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue('branch', true, false, array('APPLIED'));
    RuTrackerUpdatePass::run($rows);
    strictAssertSame(array($hash), $checked, 'control: the well-formed obligation still dispatches');
    $writes = rXMLRPCRequest::requestsFor('branch');
    strictAssertSame(1, count($writes), 'control: the well-formed obligation still repairs the mapping');
    testAssertForumBranch($writes[0], $hash, '22',
        'control: with the id the feed actually named');
});

upTest($suite, 'an older durable correction cannot overwrite a newer one while it becomes ready', function () {
    $hash = str_repeat('D', 40);
    $old = array('topic' => 200, 'forum' => 22, 'at' => 100);
    $new = array('topic' => 200, 'forum' => 33, 'at' => 200);
    RuTrackerState::save('updatepass', array('forum_corrections' => array($hash => $new)));
    rXMLRPCRequest::reset();
    // The old implementation reaches rTorrent and would accept this old
    // mapping. The guarded implementation rejects the stale obligation
    // from the durable state before issuing any XMLRPC request.
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '22'));

    strictAssertSame(false,
        strictInvoke('RuTrackerUpdatePass', 'installForumCorrection', array($hash, $old)),
        'a superseded obligation is not ready for dispatch');
    strictAssertSame(array(), rXMLRPCRequest::$requests,
        'the stale generation is rejected while holding the shared mapping lock');
    strictAssertSame($new,
        RuTrackerState::load('updatepass')['forum_corrections'][$hash] ?? null,
        'the newer durable obligation remains intact');
});

upTest($suite, 'a durable forum correction survives when checker dispatch fails before consumption', function () {
    $hash = str_repeat('F', 40);
    $record = array('topic' => 200, 'forum' => 22, 'at' => time());
    RuTrackerState::save('updatepass', array('forum_corrections' => array($hash => $record)));
    $rows = RuTrackerUpdatePass::parseMulticall(upRow(
        $hash,
        6,
        'bt.t-ru.org',
        (string) ruTrackerChecker::STE_DELETED,
        '',
        '',
        '',
        ruTrackerChecker::CHKMSG_DELETING . '|3/3',
        (string) time()
    ));

    // Attempt 1: Checker fails during execution (e.g. throwing an error or not completing)
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($candidate) {
        throw new RuntimeException('simulated dispatch failure');
    });
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '22'));

    $thrown = null;
    try {
        RuTrackerUpdatePass::run($rows);
    } catch (RuntimeException $e) {
        $thrown = $e;
    }
    strictAssertTrue($thrown instanceof RuntimeException, 'checker exception must be propagated');
    strictAssertSame('simulated dispatch failure', $thrown->getMessage(), 'exception message matches');

    // Verify the obligation is still present in state
    strictAssertSame($record,
        RuTrackerState::load('updatepass')['forum_corrections'][$hash] ?? null,
        'failed dispatch must not clear durable correction');

    // Attempt 2: Successful check consumes and clears the obligation
    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($candidate) use (&$checked) {
        $checked[] = $candidate;
    });
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '22'));

    RuTrackerUpdatePass::run($rows);

    strictAssertSame(array($hash), $checked, 'retried run dispatches the candidate');
    strictAssertSame(null,
        RuTrackerState::load('updatepass')['forum_corrections'][$hash] ?? null,
        'successful consumption clears durable correction');
});

upTest($suite, 'pollFeed withholds the ETag of a feed it could not read', function () {
    // The readability flag is only half the fix; this is the half that matters
    // in production. An ETag committed for a feed nobody parsed makes every
    // later conditional GET answer 304 for a map that was never applied, and
    // the tracker-wide crawl redoes work the feed had already done. Asserting
    // parseFeed()'s out-parameter alone leaves that unpinned: delete the guard
    // in pollFeed() and only this case notices.
    Snoopy::reset();
    rXMLRPCRequest::reset();
    Snoopy::$queue[] = array(200,
        '<feed xmlns="http://www.w3.org/2005/Atom">'
        . '<entry><link href="https://rutracker.org/forum/viewtopic.php?t=555"/>'
        . '<category term="f-42"/></entry>'
        . '<entry><link href="https://rutracker.org/forum/viewtopic.php?t=556"/></entry>'
        . '</feed>',
        array('ETag: "feed-v2"'));

    RuTrackerUpdatePass::pollFeed();

    strictAssertSame(array(), RuTrackerState::load('updatepass'),
        'nothing is remembered about a feed that could not be read');
    strictAssertSame(array(), rXMLRPCRequest::$requests,
        'and the fleet is never scanned for a map that does not exist');
});

upTest($suite, 'pollFeed is a no-op, not an error, when the feed is unreachable', function () {
    rXMLRPCRequest::reset();
    $client = (object) array('status' => 500, 'results' => '');
    RuTrackerUpdatePass::pollFeed($client);
    strictAssertSame(array(), rXMLRPCRequest::$requests, 'an unreachable feed never even reaches the main-view multicall');
});

upTest($suite, 'pollFeed sends If-None-Match from a cached ETag and treats 304 as unchanged', function () {
    Snoopy::reset();
    rXMLRPCRequest::reset();

    // First poll: no cached ETag yet, empty feed body (so pollFeed returns
    // right after parseFeed without needing a main-view multicall queued).
    Snoopy::queue(200, '<feed xmlns="http://www.w3.org/2005/Atom"></feed>', array('ETag: "v1"'));
    RuTrackerUpdatePass::pollFeed();
    strictAssertTrue(!isset(Snoopy::$requests[0]['rawheaders']['If-None-Match']), 'nothing cached yet on the first poll');
    strictAssertSame('v1', trim(RuTrackerState::load('updatepass')['feed_etag'], '"'), 'ETag persisted');

    // Second poll: the cached ETag must be sent, and a 304 must not blow up
    // or touch the XMLRPC layer at all.
    Snoopy::queue(304, '', array());
    RuTrackerUpdatePass::pollFeed();
    strictAssertSame('"v1"', Snoopy::$requests[1]['rawheaders']['If-None-Match'], 'conditional GET carries the cached ETag');
    strictAssertSame(array(), rXMLRPCRequest::$requests, '304 short-circuits before any XMLRPC request');
});

// reapOrphans: a service download stub
// carries chk-meta-old for as long as pump() manages it off the old
// torrent's own markers. These tests drive the sweep directly against the
// XMLRPC double: a "main" d.multicall scan (hash, chk-meta-old,
// chk-meta-until) followed by, for every marked item, a chk-meta-new AND
// chk-state read off the old hash it names -- claimed only when both
// still point at this stub and META_PENDING (finding 2: a stale
// chk-meta-new alone is not enough once the old torrent has moved to
// another state, e.g. STE_IGNORED, and pump() will never run again).

upTest($suite, 'reapOrphans erases an orphan once its deadline has passed', function () {
    $stub = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array($stub, $old, '500'));
    // old torrent's chk-meta-new points elsewhere (or nowhere); chk-state is irrelevant here.
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom'), true, false, array('', (string) ruTrackerChecker::STE_META_PENDING, '500'));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ERASED));

    RuTrackerUpdatePass::reapOrphans(1000);

    $claims = rXMLRPCRequest::requestsFor('d.get_custom|d.get_custom|d.get_custom');
    strictAssertSame(1, count($claims), 'one claim read');
    strictAssertSame(array($old, 'chk-meta-new'), $claims[0]['commands'][0]->params, 'claim read targets the old torrent named by chk-meta-old');
    strictAssertSame(array($old, 'chk-state'), $claims[0]['commands'][1]->params, 'claim read also checks the old torrent is still META_PENDING');
    strictAssertSame(array($old, 'chk-meta-until'), $claims[0]['commands'][2]->params, 'and how long that claim is good for');

    $erased = rXMLRPCRequest::requestsFor('branch');
    strictAssertSame(1, count($erased), 'past-deadline orphan erased');
    strictAssertSame($stub, $erased[0]['commands'][0]->params[0], 'atomic erase targets the stub, not the old torrent');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.erase')), 'no standalone erase is issued');
});

upTest($suite, 'reapOrphans leaves an orphan alone before its deadline', function () {
    $stub = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array($stub, $old, '99999'));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom'), true, false, array('', (string) ruTrackerChecker::STE_META_PENDING, '500'));

    RuTrackerUpdatePass::reapOrphans(1000);

    strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'), 'deadline not yet passed: no guarded erase');
    strictAssertSame(array(), rXMLRPCRequest::requestsFor('d.erase'), 'no standalone erase either');
});

// A live claim is pump()'s to manage -- but only while it is live. Only pump()
// retires a META_PENDING claim, and the scheduler reaches pump() through
// update.php's "seeding" scan alone, so a predecessor the user stopped (or one
// this plugin's own transaction left stopped) never gets there. An unbounded
// claim would then protect the stub for good, leaving it downloading with
// nobody watching. Past the deadline the fetch is dead whoever holds it.
upTest($suite, 'a claim protects a stub only until the deadline it was made under', function () {
    foreach (array(
        'inside the deadline' => array('until' => '99999', 'erased' => 0),
        'past the deadline'   => array('until' => '500',   'erased' => 1),
        // The two sides can disagree: adoptStub() refreshes the stub's copy.
        // The later one wins, so a fetch pump() would still be nursing is
        // never reaped out from under it.
        'the stub is stale but the old torrent still has time'
                              => array('until' => '500', 'oldUntil' => '99999', 'erased' => 0),
    ) as $label => $case) {
        $stub = str_repeat('A', 40);
        $old = str_repeat('B', 40);
        rXMLRPCRequest::reset();
        rXMLRPCRequest::queue('d.multicall', true, false, array($stub, $old, $case['until']));
        // The old torrent still claims this exact stub AND is still META_PENDING.
        rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom'), true, false,
            array($stub, (string) ruTrackerChecker::STE_META_PENDING,
                  isset($case['oldUntil']) ? $case['oldUntil'] : $case['until']));
        if ($case['erased'])
            rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ERASED));

        RuTrackerUpdatePass::reapOrphans(1000);

        strictAssertSame($case['erased'], count(rXMLRPCRequest::requestsFor('branch')),
            $label . ': the claim is honoured exactly as long as the fetch could still be alive');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.erase')),
            $label . ': ownership cleanup is never a standalone erase');
    }
});

// Finding 2's own scenario: a torrent mid-fetch gains a label listed in
// $ignoreLabels. check.php's run() applies the label check BEFORE the
// META_PENDING short-circuit, writes STE_IGNORED, and pump() never runs
// again -- but chk-meta-new still names this stub. Without the chk-state
// check, reapOrphans() would treat that stale marker as a live claim and
// leave the stub (and its .chk-meta directory) behind forever.
upTest($suite, 'reapOrphans reaps a stub once its old torrent has moved on to STE_IGNORED, even though chk-meta-new still names it', function () {
    $stub = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array($stub, $old, '500'));
    // chk-meta-new is stale-still-pointing-at-the-stub, but the old torrent
    // itself moved to STE_IGNORED: the label check pre-empted pump().
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom'), true, false, array($stub, (string) ruTrackerChecker::STE_IGNORED, '500'));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ERASED));

    RuTrackerUpdatePass::reapOrphans(1000);

    $erased = rXMLRPCRequest::requestsFor('branch');
    strictAssertSame(1, count($erased), 'a stale chk-meta-new marker on a no-longer-META_PENDING old torrent must not be treated as a live claim');
    strictAssertSame($stub, $erased[0]['commands'][0]->params[0], 'atomically erased the stub');
});

upTest($suite, 'reapOrphans never touches an ordinary torrent with no chk-meta-old marker', function () {
    $ordinary = str_repeat('A', 40);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array($ordinary, '', '0'));

    RuTrackerUpdatePass::reapOrphans(1000);

    strictAssertSame(array(), rXMLRPCRequest::requestsFor('d.get_custom|d.get_custom|d.get_custom'),
        'no claim read for a torrent that is not a stub');
    strictAssertNoRpcCommand('d.erase', 'an ordinary torrent cannot be erased by any dispatch form');
});

upTest($suite, 'malformed service deadline remains untouched and visible on every orphan sweep', function () {
    $stub = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array($stub, $old, 'broken'));
    rXMLRPCRequest::queue('d.multicall', true, false, array($stub, $old, 'broken'));

    $log = testCapturedAppLog(function () {
        RuTrackerUpdatePass::reapOrphans(1000);
        RuTrackerUpdatePass::reapOrphans(100000);
    });

    strictAssertSame(2, count(rXMLRPCRequest::requestsFor('d.multicall')),
        'the malformed service item is revisited on the next cycle');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('branch')),
        'an untrusted deadline never authorizes a destructive branch');
    strictAssertSame(2, substr_count($log, 'malformed chk-meta-until'),
        'every permanent refusal reaches the default application log');
    strictAssertTrue(strpos($log, $stub) !== false,
        'the operator can identify the service item that cannot be reaped');
});

upTest($suite, 'reapOrphans reaps a stub whose old torrent no longer exists, once past the deadline', function () {
    $stub = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array($stub, $old, '500'));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom'), true, true, array()); // old torrent is gone entirely: faulted read
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ERASED));

    RuTrackerUpdatePass::reapOrphans(1000);

    $erased = rXMLRPCRequest::requestsFor('branch');
    strictAssertSame(1, count($erased), 'a stub whose old torrent vanished is treated as an orphan and reaped past its deadline');
    strictAssertSame($stub, $erased[0]['commands'][0]->params[0], 'atomically erased the stub');
});

// The fleet row and the predecessor claim are both snapshots. A concurrent
// adopt/harvest may refresh or replace the item at the same hash before the
// sweep reaches d.erase, so a failed claim read may not turn the stale fleet
// deadline into permission to erase whatever is there now.
upTest($suite, 'reapOrphans revalidates the stub identity and deadline inside the erase branch', function () {
    $stub = str_repeat('A', 40);
    $old = str_repeat('B', 40);

    foreach (array(
        'a concurrent adoption refreshed the deadline' => array($old, '2000'),
        'a real replacement took over the same hash' => array('', '0'),
    ) as $label => $fresh) {
        $occupant = array('owner' => $old, 'until' => '500');
        $boundarySwaps = 0;
        rXMLRPCRequest::reset();
        rXMLRPCRequest::queue('d.multicall', true, false, array($stub, $old, '500'));
        rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom'), false, false, array());
        // execute() records the branch request before invoking this callback.
        // Move the daemon-side occupant only now: the fleet snapshot and the
        // last PHP-side probe have already completed, but the branch has not
        // evaluated its byte-exact condition yet.
        rXMLRPCRequest::queue('branch', true, false,
            function ($commands) use (&$occupant, &$boundarySwaps, $fresh, $old) {
                strictAssertSame(array('owner' => $old, 'until' => '500'), $occupant,
                    'the callback starts from the generation PHP observed');
                $occupant = array('owner' => $fresh[0], 'until' => $fresh[1]);
                $boundarySwaps++;
                strictAssertSame(1, count(rXMLRPCRequest::requestsFor('branch')),
                    'the occupant changes only after the atomic request is recorded');
                return array(RuTrackerAtomicOwnership::SENTINEL_SKIPPED);
            });

        RuTrackerUpdatePass::reapOrphans(1000);

        strictAssertSame(1, $boundarySwaps,
            $label . ': the daemon-boundary occupant swap really executed');
        strictAssertSame(array('owner' => $fresh[0], 'until' => $fresh[1]), $occupant,
            $label . ': the model now represents the replacement occupant');
        $branches = rXMLRPCRequest::requestsFor('branch');
        strictAssertSame(1, count($branches), $label . ': one daemon-side ownership decision is made');
        strictAssertTrue(strpos($branches[0]['commands'][0]->params[1], 'chk-meta-old') !== false,
            $label . ': the branch checks the exact owner at the destructive boundary');
        strictAssertTrue(strpos($branches[0]['commands'][0]->params[1], 'chk-meta-until') !== false,
            $label . ': the branch checks the exact raw deadline at the destructive boundary');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.erase')),
            $label . ': a stale scan cannot erase the current occupant');
    }
});

// This pass is the scheduler's ONLY route into ruTrackerChecker::run(), and it
// carries every registered tracker, not just RuTracker. The layer-1 detector
// reads RuTracker tracker rows exclusively, so it answers 'none' for a
// Kinozal/NNMClub/Toloka/tfile torrent -- which must not be read as "no signal
// worth a request", or those handlers stop being called at all.
upTest($suite, 'a torrent from another supported tracker still reaches its handler', function () {
    $kinozal = str_repeat('K', 40);
    $nnmclub = str_repeat('N', 40);
    $rutracker = str_repeat('A', 40);
    $values = array_merge(
        upRow($kinozal, 0, 'tr2.torrent4me.com', '4'),  // left at STE_DELETED by an earlier cycle
        upRow($nnmclub, 3, 'bt.nnmclub.to'),
        upRow($rutracker, 0)                            // alive, takes the fast path
    );
    $rows = RuTrackerUpdatePass::parseMulticall($values);

    $result = upRunPass($rows, $checked);

    strictAssertSame(array($kinozal, $nnmclub), $result['checked'],
        'both foreign-tracker rows are dispatched, in row order');
    strictAssertSame(array($kinozal, $nnmclub), $checked, 'the checker itself received them');
    strictAssertSame(array(), $result['fused'], 'a foreign announce host never feeds the RuTracker fuse');
    strictAssertSame(1, $result['uptodate'], 'only the RuTracker row took the alive fast path');
    strictAssertSame(1, count(upGuardedWrites()),
        'a dispatched row gets no scheduler-side state write -- its own handler decides');
});

// A handler whose tracker unregisters an infohash when its topic is re-uploaded
// can answer "still current" from the announce counters the cycle already
// holds, for no request at all -- which is what the RuTracker rows above have
// always done. Kinozal is the first foreign handler to declare it, and the
// reason is measurable: while Cloudflare walls its details endpoint, the only
// other way to check a topic is to download the whole .torrent, one per due
// topic per hour -- 122 of the 147 held, at roughly 200 KB each.
// The real registration, not a stand-in: what this gate trusts is the anchored
// pattern the handler itself declares, so a test that invented one would prove
// nothing about production.
function upLoadKinozalRegistration()
{
    require_once(testFindRepoRoot() . '/plugins/rutracker_check/trackers/kinozal.php');
}

function upParsedRow($hash, $trackerBlob, $comment, $extra = array())
{
    return array_replace(array(
        'hash' => $hash, 'state' => 3, 'time' => 100, 'label' => '',
        'message' => '', 'del' => '', 'msg' => '',
        'trackers' => RuTrackerDetector::parseTrackerBlob($trackerBlob),
        'trackers_complete' => true, 'comment' => $comment,
        'local_id' => str_repeat('A', 40),
    ), $extra);
}

function upKinozalRow($hash, $failed, $success, $host = 'tr2.torrent4me.com')
{
    return upParsedRow($hash, "http://{$host}/ann?uk=x|1|{$failed}|{$success}#",
        'http://kinozal.tv/details.php?id=12345');
}

upTest($suite, 'each scheduler pass retries Kinozal while keeping its endpoint latch between hashes', function () {
    upLoadKinozalRegistration();
    $handlerState = (new ReflectionClass('KinozalCheckImpl'))->getStaticProperties();
    $responseState = (new ReflectionClass('KinozalResponse'))->getStaticProperties();
    // One configured door, so three refusals have nowhere else to go.
    $GLOBALS['kinozalHosts'] = array('kinozal.jumpingcrab.com');
    try {
        // A previous cycle abandoned the endpoint. The first pass must reset
        // it, then three real refusals must still protect the fourth topic.
        strictSetPrivateStatic('KinozalCheckImpl', 'cycleAbandoned', true);
        $rows = array();
        foreach (array('A', 'B', 'C', 'D') as $letter)
            $rows[] = upKinozalRow(str_repeat($letter, 40), 1, 0);
        $verdicts = array();
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function($hash, $row) use (&$verdicts) {
            $verdicts[] = KinozalCheckImpl::download_torrent($row['comment'], $hash, null);
        });
        rXMLRPCRequest::reset();
        Snoopy::reset();
        for ($failure = 0; $failure < 4; $failure++) Snoopy::queue(503, 'unavailable');
        $first = RuTrackerUpdatePass::run($rows);
        strictAssertSame(array_column($rows, 'hash'), $first['checked'], 'all four hashes reach the handler');
        strictAssertSame(array(ruTrackerChecker::STE_CANT_REACH_TRACKER, ruTrackerChecker::STE_CANT_REACH_TRACKER,
            ruTrackerChecker::STE_CANT_REACH_TRACKER, ruTrackerChecker::STE_UNCHANGED), $verdicts,
            'the three refused topics stay retryable and the one never asked keeps its verdict');
        strictAssertSame(3, count(Snoopy::$requests), 'one endpoint latch suppresses the fourth fetch');
        strictAssertSame(1, count(Snoopy::$queue), 'the fourth topic never consumed its endpoint response');
        strictAssertTrue(strictGetPrivateStatic('KinozalCheckImpl', 'cycleAbandoned'),
            'the first pass really abandoned details after three failures');

        $verdicts = array();
        Snoopy::$queue = array();
        foreach ($rows as $row) Snoopy::queue(200, '<ul><li>' . $row['hash'] . '</li></ul>');
        $second = RuTrackerUpdatePass::run($rows);
        strictAssertSame(array_column($rows, 'hash'), $second['checked'], 'the next pass retries every hash');
        strictAssertSame(array_fill(0, 4, ruTrackerChecker::STE_UPTODATE), $verdicts,
            'fresh topic answers replace the previous endpoint refusal');
        strictAssertSame(7, count(Snoopy::$requests), 'the next pass fetches all four healthy details answers');
        strictAssertSame(array(), Snoopy::$queue, 'every scripted answer was consumed by actual handler work');
    } finally {
        foreach ($handlerState as $property => $value) strictSetPrivateStatic('KinozalCheckImpl', $property, $value);
        foreach ($responseState as $property => $value) strictSetPrivateStatic('KinozalResponse', $property, $value);
        Snoopy::reset();
    }
});

// Queue successful guarded verdict replies when this case needs fast writes.
function upRunPass($rows, &$checked, $writeReplies = 2)
{
    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use (&$checked) { $checked[] = $hash; });
    rXMLRPCRequest::reset();
    for ($reply = 0; $reply < $writeReplies; $reply++)
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));
    upQueueProjection($rows);
    return RuTrackerUpdatePass::run($rows);
}

function upAssertNoCustomWrites($message)
{
    strictAssertNoRpcCommand('d.set_custom', $message);
}

// Require production handler registrations before entering this scope: require_once
// will not recreate a registration removed by restoring a pre-load snapshot.
function upWithRegistry($callback)
{
    $saved = strictGetPrivateStatic('ruTrackerChecker', 'TRACKERS');
    try { $callback($saved); }
    finally { strictSetPrivateStatic('ruTrackerChecker', 'TRACKERS', $saved); }
}

upTest($suite, 'a recent authoritative foreign row rests while cold and failing rows dispatch', function () {
    upLoadKinozalRegistration();
    $alive   = str_repeat('A', 40);
    $cold    = str_repeat('B', 40);
    $failing = str_repeat('C', 40);
    $recent = upKinozalRow($alive, 0, 5);
    $recent['time'] = time();
    $rows = array($recent, upKinozalRow($cold, 0, 0), upKinozalRow($failing, 6, 0));

    $result = upRunPass($rows, $checked);

    strictAssertSame(array($cold, $failing), $checked,
        'only the recent authoritative row rests');
    strictAssertSame(array($cold, $failing), $result['checked'],
        'the cold and failing rows reach the handler');
    strictAssertSame(0, $result['uptodate'], 'no foreign verdict is manufactured');
    upAssertNoCustomWrites('the scheduler does not write any foreign state');
});

upTest($suite, 'authoritative foreign UPTODATE rests without writes then reaches its handler', function () {
    upLoadKinozalRegistration();
    $hash = str_repeat('A', 40);
    $row = upKinozalRow($hash, 0, 5);
    $row['state'] = ruTrackerChecker::STE_UPTODATE;
    $row['time'] = time() - 10;

    $first = upRunPass(array($row), $checked);
    strictAssertSame(array(), $checked, 'a recent authoritative answer postpones the check');
    strictAssertSame(0, $first['uptodate'], 'a postponed row is not counted as a new verdict');
    upAssertNoCustomWrites('postponement does not refresh chk-time or any other custom');

    $second = upRunPass(array($row), $checked);
    strictAssertSame(array(), $second['checked'], 'another cycle does not rewrite the same recent row');
    upAssertNoCustomWrites('rest remains read-only across cycles');

    $row['time'] = time() - 86401;
    $due = upRunPass(array($row), $checked);
    strictAssertSame(array($hash), $due['checked'], 'a due row reaches the real handler');
    strictAssertSame(0, $due['uptodate'], 'a live announce is not a final topic verdict');
    upAssertNoCustomWrites('the scheduler never writes a foreign verdict');
});

upTest($suite, 'zero foreign rest dispatches even on the same second', function () {
    upLoadKinozalRegistration();
    $saved = $GLOBALS['rutrackerForeignMaxRest'] ?? null;
    $GLOBALS['rutrackerForeignMaxRest'] = 0;
    try {
        $hash = str_repeat('F', 40);
        $row = upKinozalRow($hash, 0, 5);
        $row['state'] = ruTrackerChecker::STE_UPTODATE;
        $row['time'] = time();
        $result = upRunPass(array($row), $checked);
        strictAssertSame(array($hash), $result['checked'], 'zero disables the foreign rest window');
        upAssertNoCustomWrites('the handler owns the result even when rest is disabled');
    } finally {
        if ($saved === null) unset($GLOBALS['rutrackerForeignMaxRest']);
        else $GLOBALS['rutrackerForeignMaxRest'] = $saved;
    }
});

upTest($suite, 'authoritative foreign alive signal cannot overwrite a non-UPTODATE verdict', function () {
    upLoadKinozalRegistration();
    $hash = str_repeat('B', 40);
    $row = upKinozalRow($hash, 0, 5);
    $row['state'] = ruTrackerChecker::STE_ERROR;
    $row['time'] = time();
    $row['msg'] = '';

    $result = upRunPass(array($row), $checked);
    strictAssertSame(array($hash), $result['checked'], 'the handler judges the topic');
    strictAssertSame(0, $result['uptodate'], 'no invented UPTODATE');
    upAssertNoCustomWrites('a foreign ERROR row receives no scheduler state write');
});

upTest($suite, 'scheduler bucket follows first registered comment filter', function () {
    upLoadKinozalRegistration();
    upWithRegistry(function ($registry) {
        $comment = 'https://nnmclub.to/forum/viewtopic.php?t=12&source=kinozal.tv';
        $expected = null;
        foreach ($registry as $filter => $handler) {
            if (preg_match($filter, $comment)) { $expected = $filter; break; }
        }
        strictAssertTrue($expected !== null, 'the production registry has a matching filter');
        strictAssertSame($expected, ruTrackerChecker::schedulingBucket($comment),
            'telemetry uses the first asked handler, not an inferred owner');
        strictAssertSame('fallback', ruTrackerChecker::schedulingBucket('https://unrelated.invalid/topic'),
            'an unknown comment has a stable fallback bucket');
    });
});

upTest($suite, 'foreign bucket counts reconcile postponed and dispatched rows', function () {
    upLoadKinozalRegistration();
    $fresh = upKinozalRow(str_repeat('A', 40), 0, 5);
    $fresh['state'] = ruTrackerChecker::STE_UPTODATE;
    $fresh['time'] = time() - 10;
    $due = upKinozalRow(str_repeat('B', 40), 0, 5);
    $due['state'] = ruTrackerChecker::STE_UPTODATE;
    $due['time'] = time() - 86401;
    $settled = upKinozalRow(str_repeat('C', 40), 0, 5);
    $settled['state'] = ruTrackerChecker::STE_NOT_NEED;
    $settled['msg'] = ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . str_repeat('F', 40);
    $settled['time'] = time() - 10;
    $error = upKinozalRow(str_repeat('D', 40), 0, 5);
    $error['state'] = ruTrackerChecker::STE_ERROR;
    $error['time'] = 0;
    $log = upCapturedLog(function () use ($fresh, $due, $settled, $error, &$result, &$checked) {
        $result = upRunPass(array($fresh, $due, $settled, $error), $checked);
    });
    strictAssertSame(array($due['hash'], $error['hash']), $checked,
        'only due rows reach the handler');
    strictAssertTrue(preg_match('/update: metrics (\{[^\r\n]+\})/', $log, $matches) === 1,
        'the cycle has a classified aggregate metrics line');
    $metric = json_decode($matches[1], true);
    strictAssertTrue(is_array($metric), 'the metrics line is machine-readable');
    strictAssertSame(4, $metric['rows'], 'all selected rows are in the denominator');
    strictAssertSame(4, $metric['foreign_rows'], 'all four enter the foreign branch');
    strictAssertSame(3, $metric['eligible'], 'only the active settled rest is excluded');
    strictAssertSame(1, $metric['postponed'], 'a fresh authoritative UPTODATE rests');
    strictAssertSame(2, $metric['dispatched'], 'both due rows were dispatched');
    strictAssertSame(0, $metric['capped'], 'two due rows stay within the Kinozal cycle quota');
    strictAssertSame($metric['eligible'] - $metric['postponed'],
        $metric['dispatched'] + $metric['capped'], 'no eligible row disappears');
    strictAssertSame(1, $metric['error'], 'snapshot ERROR count');
    strictAssertSame('cycle-start', $metric['snapshot'] ?? null, 'ages and states describe the incoming snapshot');
    strictAssertSame($due['hash'], $metric['max_age_hash'] ?? null, 'the oldest row is identifiable');
    strictAssertSame($due['state'], $metric['max_age_state'] ?? null, 'the oldest row retains its snapshot state');
    strictAssertSame(1, $metric['stale_24h'] ?? null, 'only positive clocks older than a day count as stale');
    strictAssertSame(2, $metric['handler_results']['not-observed'] ?? null,
        'void callback calls provide no observed handler verdict');
    strictAssertSame(1, $metric['time_unset'], 'unset time is not an enormous age');
    strictAssertTrue($metric['max_age'] >= 86401 && $metric['max_age'] <= 86403,
        'oldest valid snapshot age is preserved');
    upAssertNoCustomWrites('metrics and postponement do not write custom fields');
});

function upWithKinozalCycleTopics($value, $callback)
{
    $had = array_key_exists('rutrackerKinozalCycleTopics', $GLOBALS);
    $saved = $had ? $GLOBALS['rutrackerKinozalCycleTopics'] : null;
    $GLOBALS['rutrackerKinozalCycleTopics'] = $value;
    try { return $callback(); }
    finally {
        if ($had) $GLOBALS['rutrackerKinozalCycleTopics'] = $saved;
        else unset($GLOBALS['rutrackerKinozalCycleTopics']);
    }
}

function upMetricsByBucket($log)
{
    preg_match_all('/update: metrics (\{[^\r\n]+\})/', $log, $matches);
    $metrics = array();
    foreach ($matches[1] as $encoded) {
        $row = json_decode($encoded, true);
        $metrics[$row['bucket']] = $row;
    }
    return $metrics;
}

function upKinozalRowAt($letter, $state, $time)
{
    // A failing announce: never certified alive, so never postponed.
    $row = upKinozalRow(str_repeat($letter, 40), 1, 0);
    $row['state'] = $state;
    $row['time'] = $time;
    return $row;
}

upTest($suite, 'snapshot oldest identity is stable across row order and excludes invalid clocks', function () {
    upLoadKinozalRegistration();
    $now = time();
    $rows = array(
        upKinozalRowAt('B', ruTrackerChecker::STE_ERROR, $now - 90000),
        upKinozalRowAt('A', ruTrackerChecker::STE_CANT_REACH_TRACKER, $now - 90000),
        upKinozalRowAt('C', ruTrackerChecker::STE_UPTODATE, 0),
        upKinozalRowAt('D', ruTrackerChecker::STE_UPTODATE, $now + 60),
        upKinozalRowAt('E', ruTrackerChecker::STE_UPTODATE, $now - 86390),
    );
    foreach (array($rows, array_reverse($rows)) as $order) {
        $log = upCapturedLog(function () use ($order) { upRunPass($order, $checked); });
        $metric = upMetricsByBucket($log)[ruTrackerChecker::schedulingBucket($rows[0]['comment'])];
        strictAssertSame(str_repeat('A', 40), $metric['max_age_hash'] ?? null,
            'equal oldest clocks choose the lexical first hash, independently of iteration order');
        strictAssertSame(ruTrackerChecker::STE_CANT_REACH_TRACKER, $metric['max_age_state'] ?? null,
            'state follows the chosen oldest hash');
        strictAssertSame(2, $metric['stale_24h'] ?? null, 'unset, future and recent clocks are excluded');
        strictAssertSame(1, $metric['time_unset'], 'zero keeps its own snapshot counter');
        strictAssertSame(1, $metric['time_future'], 'future keeps its own snapshot counter');
        strictAssertSame(5, $metric['handler_results']['not-observed'] ?? null,
            'every actual call has one outcome in the bucket');
        strictAssertSame(array(), rXMLRPCRequest::$requests,
            'snapshot identity and call diagnostics add no RPC reads or writes');
    }
});

upTest($suite, 'snapshot without valid clocks has no oldest identity but a current clock does', function () {
    upLoadKinozalRegistration();
    $rows = array(upKinozalRowAt('A', ruTrackerChecker::STE_ERROR, 0),
        upKinozalRowAt('B', ruTrackerChecker::STE_ERROR, time() + 60));
    $log = upCapturedLog(function () use ($rows) { upRunPass($rows, $checked); });
    $bucket = ruTrackerChecker::schedulingBucket($rows[0]['comment']);
    $metric = upMetricsByBucket($log)[$bucket];
    strictAssertTrue(array_key_exists('max_age_hash', $metric), 'unknown identity is explicit');
    strictAssertSame(null, $metric['max_age_hash'], 'invalid clocks select no hash');
    strictAssertSame(null, $metric['max_age_state'], 'invalid clocks select no state');
    strictAssertSame(0, $metric['max_age'], 'invalid clocks do not inflate the maximum');
    strictAssertSame(0, $metric['stale_24h'], 'invalid clocks are not stale');

    $current = upKinozalRowAt('C', ruTrackerChecker::STE_ERROR, time());
    $log = upCapturedLog(function () use ($current) { upRunPass(array($current), $checked); });
    $metric = upMetricsByBucket($log)[$bucket];
    strictAssertSame($current['hash'], $metric['max_age_hash'], 'a zero-age valid clock still identifies a row');
    strictAssertSame($current['state'], $metric['max_age_state'], 'a zero-age row retains its state');
    strictAssertSame(0, $metric['stale_24h'], 'the new timestamp is not stale');
});

upTest($suite, 'a snapshot exactly one day old is not yet counted as stale', function () {
    upLoadKinozalRegistration();
    // A second may roll over between the fixture and run() taking its clock.
    // Establish the boundary from the observed age, with bounded retries.
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $row = upKinozalRowAt('A', ruTrackerChecker::STE_ERROR, time() - 86400);
        $log = upCapturedLog(function () use ($row) { upRunPass(array($row), $checked); });
        $metric = upMetricsByBucket($log)[ruTrackerChecker::schedulingBucket($row['comment'])];
        if ($metric['max_age'] !== 86400) continue;
        strictAssertSame(0, $metric['stale_24h'], 'stale means strictly older than twenty-four hours');
        return;
    }
    throw new RuntimeException('The snapshot fixture could not establish an exact 86400-second age in three passes');
});

upTest($suite, 'snapshot hash tie-break stays lexical when strcmp is disabled', function () {
    $first = '1' . str_repeat('0', 37) . 'E1';
    $second = '2' . str_repeat('0', 37) . 'E0';
    $rows = array();
    foreach (array($second, $first) as $hash)
        $rows[] = upParsedRow($hash, 'https://diagnostic.invalid/announce|1|1|0#',
            'https://diagnostic.invalid/topic', array('time' => 100));
    $root = testFindRepoRoot();
    $code = 'require ' . var_export(__DIR__ . '/TestLib.php', true) . ';'
        . 'eval(loadClassDefinition(' . var_export($root . '/plugins/rutracker_check/check.php', true) . ',"ruTrackerChecker"));'
        . 'require ' . var_export($root . '/plugins/rutracker_check/conf.php', true) . ';'
        . 'require ' . var_export($root . '/plugins/rutracker_check/updatepass.php', true) . ';'
        . 'strictWithStateDir("no-strcmp",function(){'
        . 'strictSetPrivateStatic("RuTrackerUpdatePass","checker",function(){});'
        . 'strictSetPrivateStatic("RuTrackerUpdatePass","rotationPass",0);'
        . '$log=testCapturedAppLog(function(){ $result=RuTrackerUpdatePass::run(' . var_export($rows, true) . ');'
        . 'strictAssertSame(2,count($result["checked"]),"both calls survive optional hash diagnostics"); },true);'
        . 'strictAssertTrue(strpos($log,' . var_export('"max_age_hash":"' . $first . '"', true)
        . ')!==false,"hashes compare lexically even when they are numeric strings");'
        . '});echo "lexical tie survived";';
    $output = array();
    exec(escapeshellarg(PHP_BINARY) . ' -c ' . escapeshellarg($root . '/tests/php-test.ini')
        . ' -d disable_functions=strcmp -r ' . escapeshellarg($code) . ' 2>&1', $output, $status);
    strictAssertSame(0, $status, 'optional identity diagnostics work without strcmp: ' . implode(' ', $output));
    strictAssertSame(array('lexical tie survived'), $output, 'the child reached its actual dispatch and hash assertions');
});

upTest($suite, 'handler result counters require explicit outcomes and reconcile by bucket', function () {
    upLoadKinozalRegistration();
    $outcomes = array('confirmed', 'unchanged', 'failed', 'pending', 'unconfirmed', 'not-observed',
        true, false, null, 'unexpected', array('confirmed'));
    $rows = array();
    $byHash = array();
    foreach ($outcomes as $index => $outcome) {
        $hash = str_pad(strtoupper(dechex($index + 1)), 40, '0', STR_PAD_LEFT);
        $rows[] = upKinozalRow($hash, 1, 0);
        $byHash[$hash] = $outcome;
    }
    $foreign = upParsedRow(str_repeat('F', 40), 'https://other.example/announce|1|1|0#',
        'https://other.example/topic');
    $rows[] = $foreign;
    $byHash[$foreign['hash']] = 'failed';
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use ($byHash) {
        return $byHash[$hash];
    });
    rXMLRPCRequest::reset();
    $log = upCapturedLog(function () use ($rows, &$result) { $result = RuTrackerUpdatePass::run($rows); });
    $expected = array('confirmed' => 1, 'unchanged' => 1, 'failed' => 2,
        'pending' => 1, 'unconfirmed' => 1, 'not-observed' => 6);
    strictAssertSame($expected, $result['results'] ?? null,
        'boolean, void and unrecognized returns never become confirmed results');
    strictAssertSame(array_column($rows, 'hash'), $result['checked'], 'legacy checked still lists every call');
    strictAssertSame(count($result['checked']), array_sum($result['results']), 'one category per checker call');
    $metrics = upMetricsByBucket($log);
    $expected['failed']--;
    strictAssertSame($expected, $metrics[ruTrackerChecker::schedulingBucket($rows[0]['comment'])]['handler_results'],
        'Kinozal bucket contains only its own calls');
    strictAssertSame(1, $metrics['fallback']['handler_results']['failed'], 'fallback has its own handler outcome');
    strictAssertSame(1, $metrics['fallback']['dispatched'],
        'legacy dispatched still counts calls through the foreign scheduling branch');
    strictAssertSame(array(), rXMLRPCRequest::$requests, 'result counters add no RPC work');
});

upTest($suite, 'every scheduler dispatch branch contributes exactly one handler outcome', function () {
    upLoadKinozalRegistration();
    $pending = upKinozalRowAt('A', ruTrackerChecker::STE_META_PENDING, 100);
    $corrected = upKinozalRowAt('B', ruTrackerChecker::STE_ERROR, 100);
    $ordinary = upKinozalRowAt('C', ruTrackerChecker::STE_ERROR, 100);
    $ruRows = RuTrackerUpdatePass::parseMulticall(array_merge(
        upRow(str_repeat('D', 40), 0),
        upRow(str_repeat('E', 40), 0, 'bt.t-ru.org', '3', '', '', '',
            ruTrackerChecker::CHKMSG_SUCCESSOR_MISSING . '|' . str_repeat('F', 40)),
        upRow(str_repeat('F', 40), 6)));
    foreach ($ruRows as &$row) $row['comment'] = 'https://rutracker.org/forum/viewtopic.php?t=1';
    unset($row);
    $rows = array_merge(array($pending, $corrected, $ordinary), $ruRows);
    $outcomes = array('confirmed', 'unchanged', 'failed', 'pending', 'unconfirmed', 'not-observed');
    $byHash = array_combine(array_column($rows, 'hash'), $outcomes);
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use ($byHash) { return $byHash[$hash]; });
    RuTrackerState::save('updatepass', array('forum_corrections' => array(
        $corrected['hash'] => array('topic' => 200, 'forum' => 22, 'at' => time()))));
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue('branch', true, false, array('APPLIED'));
    $log = upCapturedLog(function () use ($rows, &$result) {
        $result = RuTrackerUpdatePass::run($rows, array(str_repeat('D', 40)));
    });
    strictAssertSame(array_column($rows, 'hash'), $result['checked'], 'all six existing dispatch decisions are preserved');
    strictAssertSame(array_fill_keys($outcomes, 1), $result['results'], 'each branch records its own explicit outcome');
    $metrics = upMetricsByBucket($log);
    $foreign = $metrics[ruTrackerChecker::schedulingBucket($pending['comment'])];
    $ru = $metrics[ruTrackerChecker::schedulingBucket($ruRows[0]['comment'])];
    strictAssertSame(3, array_sum($foreign['handler_results']), 'foreign recovery also contributes to outcomes');
    strictAssertSame(2, $foreign['dispatched'], 'legacy foreign dispatched excludes the unconditional recovery branch');
    strictAssertSame(3, array_sum($ru['handler_results']), 'RuTracker outcomes are counted despite zero foreign dispatched');
    strictAssertSame(0, $ru['dispatched'], 'RuTracker dispatched keeps its existing branch-specific meaning');
    strictAssertSame(array('d.get_custom|d.get_custom', 'branch'), array_column(rXMLRPCRequest::$requests, 'key'),
        'the existing forum correction is the only RPC work');
    strictAssertSame(array(), RuTrackerState::load('updatepass')['forum_corrections'] ?? array(),
        'observations do not change the callback seam correction acknowledgement');
});

upTest($suite, 'the production scheduler counts the real checkers attested handler outcome', function () {
    if (!class_exists('rTorrent', false))
        eval(loadClassDefinition(testFindRepoRoot() . '/php/rtorrent.php', 'rTorrent'));
    $cwd = getcwd();
    try {
        chdir(testFindRepoRoot() . '/php');
        require_once(testFindRepoRoot() . '/php/Torrent.php');
    } finally { chdir($cwd); }
    $url = 'https://diagnostic.invalid/topic/1';
    $raw = strictInvoke('Torrent', 'encode', array(array('comment' => $url,
        'announce' => 'https://diagnostic.invalid/announce',
        'info' => array('length' => 1, 'name' => 'diagnostic', 'piece length' => 16384,
            'pieces' => str_repeat("\0", 20)))));
    $torrent = new Torrent($raw);
    strictAssertSame(false, $torrent->errors(), 'the production source fixture parses');
    $hash = $torrent->hash_info();
    $dir = strictGetPrivateStatic('RuTrackerState', 'dir') . '/';
    strictAssertSame(strlen($raw), file_put_contents($dir . $hash . '.torrent', $raw),
        'the real daemon source is available in the owned test directory');
    $row = upParsedRow($hash, 'https://diagnostic.invalid/announce|1|1|0#', $url);
    upWithRegistry(function () use ($dir, $hash, $row) {
        foreach (array(
            array(ruTrackerChecker::STE_UPTODATE, true, 'confirmed'),
            array(ruTrackerChecker::STE_UNCHANGED, true, 'unchanged'),
            array(ruTrackerChecker::STE_META_PENDING, true, 'pending'),
            array(ruTrackerChecker::STE_UPTODATE, false, 'unconfirmed'),
        ) as $case) {
            $calls = 0;
            strictSetPrivateStatic('ruTrackerChecker', 'TRACKERS', array());
            ruTrackerChecker::registerTracker('~diagnostic\.invalid~', '~diagnostic\.invalid~',
                function () use ($case, &$calls) { $calls++; return $case[0]; });
            strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', null);
            rXMLRPCRequest::reset();
            rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom1',
                'd.get_local_id', 'd.get_custom'), true, false,
                array((string) ruTrackerChecker::STE_UPTODATE, '100', '', str_repeat('A', 40), ''));
            rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));
            rXMLRPCRequest::queue(array('get_session', 'd.get_tied_to_file'), true, false, array($dir, ''));
            rXMLRPCRequest::queue('branch', true, false, $case[1]
                ? array(RuTrackerAtomicOwnership::SENTINEL_ACTED) : array());
            $result = RuTrackerUpdatePass::run(array($row));
            strictAssertSame(1, $calls, $case[2] . ': the real checker invokes the source-selected handler once');
            strictAssertSame(array($hash), $result['checked'], 'the default dispatch retains its legacy checked list');
            strictAssertSame(1, $result['results'][$case[2]], 'the eighth by-reference result reaches the scheduler');
            strictAssertSame(1, array_sum($result['results']), 'one outcome for the real invocation');
            $expectedRequests = array('d.get_custom|d.get_custom|d.get_custom1|d.get_local_id|d.get_custom',
                'branch', 'get_session|d.get_tied_to_file', 'branch');
            if (!$case[1]) $expectedRequests = array_merge($expectedRequests,
                array('d.get_custom|d.get_custom|d.get_custom|d.get_local_id', 'd.hash'));
            strictAssertSame($expectedRequests, array_column(rXMLRPCRequest::$requests, 'key'),
                'only the original claim/source/final-write RPC trace is emitted');
        }
    });
});

upTest($suite, 'cycle summary distinguishes checker calls from fast verdicts and handler results', function () {
    strictAssertTrue(method_exists('RuTrackerUpdatePass', 'logCycleSummary'), 'the driver has one summary formatter');
    $result = array('checked' => array('A', 'B'), 'uptodate' => 3, 'fused' => array('bt.t-ru.org'),
        'results' => array('confirmed' => 1, 'unchanged' => 0, 'failed' => 0,
            'pending' => 0, 'unconfirmed' => 0, 'not-observed' => 1));
    $log = upCapturedLog(function () use ($result) { RuTrackerUpdatePass::logCycleSummary($result); });
    strictAssertTrue(strpos($log, 'update: cycle done checker_calls=2 fast_uptodate=3 handler_results=' . json_encode($result['results'])
        . ' fused=bt.t-ru.org') !== false, 'summary names distinct facts without changing the legacy result keys');
    strictAssertTrue(strpos($log, ' checked=') === false, 'ambiguous checked label is gone');
    $quiet = testCapturedAppLog(function () use ($result) { RuTrackerUpdatePass::logCycleSummary($result); }, false);
    strictAssertSame('', $quiet, 'the aggregate still respects the existing debug setting');
});

upTest($suite, 'cycle summary remains optional when formatting or its log writer fails', function () {
    $result = array('checked' => array(), 'uptodate' => 0, 'fused' => array(), 'results' => array("\xFF" => 1));
    $log = upCapturedLog(function () use ($result) { RuTrackerUpdatePass::logCycleSummary($result); });
    strictAssertSame('', $log, 'failed JSON encoding cannot produce an empty misleading outcome field');
    $code = 'require ' . var_export(__DIR__ . '/TestLib.php', true) . ';'
        . 'eval(loadClassDefinition(' . var_export(testFindRepoRoot() . '/plugins/rutracker_check/updatepass.php', true)
        . ',"RuTrackerUpdatePass"));'
        . 'class ruTrackerChecker { public static function logDebug($message) { throw new RuntimeException("log failed"); } }'
        . 'set_error_handler(function(){return true;});'
        . 'RuTrackerUpdatePass::logCycleSummary(array("checked"=>array(),"uptodate"=>0,"fused"=>array(),"results"=>array()));'
        . 'echo "cycle completed";';
    foreach (array('', ' -d disable_functions=json_encode') as $options) {
        $output = array();
        exec(escapeshellarg(PHP_BINARY) . ' -c ' . escapeshellarg(testFindRepoRoot() . '/tests/php-test.ini')
            . $options . ' -r ' . escapeshellarg($code) . ' 2>&1', $output, $status);
        strictAssertSame(0, $status, 'diagnostic failure cannot escape the completed cycle: ' . implode(' ', $output));
        strictAssertSame(array('cycle completed'), $output, 'the caller still receives control');
    }
});

upTest($suite, 'optional tracker summary cannot fail an empty scheduler pass', function () {
    $root = testFindRepoRoot();
    $code = 'require ' . var_export(__DIR__ . '/TestLib.php', true) . ';'
        . 'eval(loadClassDefinition(' . var_export($root . '/plugins/rutracker_check/check.php', true) . ',"ruTrackerChecker"));'
        . 'require ' . var_export($root . '/plugins/rutracker_check/conf.php', true) . ';'
        . 'require ' . var_export($root . '/plugins/rutracker_check/updatepass.php', true) . ';'
        . 'class KinozalCheckImpl { public static function resetCycle() {}'
        . 'public static function logCycleSummary() { throw new RuntimeException("optional summary failed"); } }'
        . 'set_error_handler(function(){return true;});'
        . 'strictWithStateDir("optional-hook",function(){'
        . 'strictSetPrivateStatic("RuTrackerUpdatePass","rotationPass",0);'
        . '$result=RuTrackerUpdatePass::run(array());'
        . 'strictAssertSame(array(),$result["checked"],"no checker calls");'
        . 'strictAssertSame(0,array_sum($result["results"]),"no handler outcomes");'
        . '});echo "empty pass completed";';
    foreach (array(' -d disable_functions=method_exists', '') as $options) {
        $output = array();
        exec(escapeshellarg(PHP_BINARY) . ' -c ' . escapeshellarg($root . '/tests/php-test.ini')
            . $options . ' -r ' . escapeshellarg($code) . ' 2>&1', $output, $status);
        strictAssertSame(0, $status, 'optional hook failure cannot abort a pass: ' . implode(' ', $output));
        strictAssertSame(array('empty pass completed'), $output, 'the completed pass returns its unchanged result');
    }
});

upTest($suite, 'scheduler emits one real Kinozal summary per pass only when debug is enabled', function () {
    upLoadKinozalRegistration();
    $handlerState = (new ReflectionClass('KinozalCheckImpl'))->getStaticProperties();
    $responseState = (new ReflectionClass('KinozalResponse'))->getStaticProperties();
    $row = upKinozalRow(str_repeat('A', 40), 1, 0);
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash, $row) {
        KinozalCheckImpl::download_torrent($row['comment'], $hash, null);
    });
    try {
        foreach (array(false, true) as $debug) {
            rXMLRPCRequest::reset();
            Snoopy::reset();
            Snoopy::queue(200, '<ul><li>' . $row['hash'] . '</li></ul>');
            $log = testCapturedAppLog(function () use ($row) { RuTrackerUpdatePass::run(array($row)); }, $debug);
            strictAssertSame(1, count(Snoopy::$requests), 'the real handler consumed one scripted response');
            strictAssertSame($debug ? 1 : 0, substr_count($log, 'kinozal: cycle summary '),
                'the end-of-pass summary uses the real checker debug gate exactly once');
            if ($debug) {
                strictAssertSame(1, preg_match('/kinozal: cycle summary (\{[^\r\n]+\})/', $log, $match),
                    'the summary reaches the application log');
                $summary = json_decode($match[1], true);
                strictAssertSame(1, $summary['topic_calls'], 'cycle reset clears the earlier quiet pass');
                strictAssertSame(1, $summary['details_attempt_bodies']['hash_found'], 'the real body outcome is reported');
            } else strictAssertSame('', $log, 'diagnostics do not bypass the default debug-off setting');
        }
    } finally {
        foreach ($handlerState as $property => $value) strictSetPrivateStatic('KinozalCheckImpl', $property, $value);
        foreach ($responseState as $property => $value) strictSetPrivateStatic('KinozalResponse', $property, $value);
        Snoopy::reset();
    }
});

// A simplified chk-state/chk-time store for the handler doubles below:
// STE_UNCHANGED leaves both alone, any other verdict is stamped with the time.
function upStoreVerdict(&$store, $hash, $verdict, &$clock)
{
    if ($verdict === ruTrackerChecker::STE_UNCHANGED) return;
    $store[$hash] = array($verdict, ++$clock);
}

// As ruTrackerChecker::run() stores an answer, terminal rows included: a
// CANT_REACH or ERROR answer for a DELETED/ABSORBED row writes nothing and
// keeps the old clock (CheckerTest: "the original terminal clock is not
// refreshed").
function upStoreAsRun(&$store, $hash, $verdict, &$clock)
{
    $previous = $store[$hash][0];
    if (in_array($previous, array(ruTrackerChecker::STE_DELETED, ruTrackerChecker::STE_ABSORBED), true)
        && in_array($verdict, array(ruTrackerChecker::STE_CANT_REACH_TRACKER, ruTrackerChecker::STE_ERROR), true))
        return;
    upStoreVerdict($store, $hash, $verdict, $clock);
}

function upRowsFromStore($store, $rows)
{
    $current = array();
    foreach ($rows as $row) {
        $row['state'] = $store[$row['hash']][0];
        $row['time'] = $store[$row['hash']][1];
        $current[] = $row;
    }
    return $current;
}

// Production, 2026-10-16 and 2026-10-18: each time Kinozal's mirrors stopped
// answering HTTP 429, the pass sent every due Kinozal topic; 39 topics were
// answered and the 429 came back, with a ban of hours behind it. A handler
// declares a cycle quota when it registers. A row past the quota is left
// exactly as it is.
upTest($suite, 'a declared cycle quota caps ordinary foreign dispatch and leaves the rest untouched', function () {
    upLoadKinozalRegistration();
    upWithKinozalCycleTopics(2, function () {
        $now = time();
        $rows = array();
        foreach (array('A', 'B', 'C', 'D') as $i => $letter)
            $rows[] = upKinozalRowAt($letter, ruTrackerChecker::STE_CANT_REACH_TRACKER, $now - 100 + $i);
        // Ahead of the rows above in the view: none of these spends quota.
        $resting = upKinozalRow(str_repeat('R', 40), 0, 5);   // alive announce, recent UPTODATE
        $resting['state'] = ruTrackerChecker::STE_UPTODATE;
        $resting['time'] = $now - 3600;
        $settled = upKinozalRowAt('S', ruTrackerChecker::STE_NOT_NEED, $now - 3600);
        $settled['msg'] = ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . str_repeat('F', 40);
        $recovering = upKinozalRowAt('I', ruTrackerChecker::STE_INPROGRESS, $now - 5000);
        // Kinozal's loose filter asks first about an NNMClub topic that names
        // kinozal.tv, but Kinozal does not own it: it spends no Kinozal quota.
        $crossSeed = upParsedRow(str_repeat('E', 40), 'http://bt.nnmclub.to/ann?pk=x|1|1|0#',
            'https://nnmclub.to/forum/viewtopic.php?t=12&source=kinozal.tv',
            array('state' => ruTrackerChecker::STE_CANT_REACH_TRACKER, 'time' => $now - 50));
        $owner = ruTrackerChecker::ownerOf($crossSeed['comment']);
        strictAssertTrue($owner === null || $owner['handler'] !== 'KinozalCheckImpl::download_torrent',
            'the cross-seed topic is not Kinozal-owned');
        $all = array_merge(array($resting, $settled, $recovering), $rows, array($crossSeed));
        $log = upCapturedLog(function () use ($all, &$result, &$checked) {
            $result = upRunPass($all, $checked);
        });
        strictAssertSame(array($recovering['hash'], $rows[0]['hash'], $rows[1]['hash'], $crossSeed['hash']), $checked,
            'recovery goes, two Kinozal topics go, two wait, the NNMClub topic is not held back');
        strictAssertSame($checked, $result['checked'], 'capped rows are not reported as checked');
        $metrics = upMetricsByBucket($log);
        $bucket = ruTrackerChecker::schedulingBucket($rows[0]['comment']);
        strictAssertTrue(isset($metrics[$bucket]), 'the Kinozal bucket has a metrics line');
        strictAssertSame(2, $metrics[$bucket]['capped'], 'both rows past the quota are counted as capped');
        strictAssertSame(1, $metrics[$bucket]['postponed'], 'the resting row rests');
        $eligible = 0; $postponed = 0; $dispatched = 0; $capped = 0;
        foreach ($metrics as $line) {
            $eligible += $line['eligible']; $postponed += $line['postponed'];
            $dispatched += $line['dispatched']; $capped += $line['capped'];
        }
        strictAssertSame(3, $dispatched, 'three ordinary rows were dispatched in all buckets');
        strictAssertSame($eligible - $postponed, $dispatched + $capped, 'no eligible row disappears');
        upAssertNoCustomWrites('a capped row keeps its verdict and its chk-time');
    });
});

upTest($suite, 'Kinozal automatic batches wait their interval while NNMClub keeps running', function () {
    upLoadKinozalRegistration();
    $GLOBALS['rutrackerKinozalCycleInterval'] = 3600;
    $topics = array();
    for ($topic = 1; $topic <= 36; $topic++) {
        $row = upKinozalRow(sprintf('%040X', $topic), 1, 0);
        $row['comment'] = 'https://kinozal.tv/details.php?id=' . (10000 + $topic);
        $topics[] = $row;
    }
    $kinozal = $topics[0];
    $nnmclub = upParsedRow(str_repeat('B', 40), 'http://bt.nnmclub.to/ann?pk=x|1|1|0#',
        'https://nnmclub.to/forum/viewtopic.php?t=12',
        array('state' => ruTrackerChecker::STE_CANT_REACH_TRACKER));
    $rows = array_merge($topics, array($nnmclub));
    $expected = array_merge(array_column(array_slice($topics, 0, 35), 'hash'), array($nnmclub['hash']));
    $admittedLog = upCapturedLog(function () use ($rows, &$checked) { upRunPass($rows, $checked); });
    strictAssertSame($expected, $checked,
        'the first batch and the other tracker are admitted');
    $first = RuTrackerState::load('kinozal-cycle');
    strictAssertSame(1, substr_count($admittedLog, 'kinozal: batch admitted; the next ordinary batch is due '
        . gmdate('Y-m-d\TH:i:s\Z', $first['started_at'] + 3600)), 'an admitted batch names when the next is due');
    strictAssertTrue(is_int($first['started_at'] ?? null), 'the admission timestamp is persisted');
    $log = upCapturedLog(function () use ($rows, &$checked) { upRunPass($rows, $checked); });
    strictAssertSame(array($nnmclub['hash']), $checked,
        'a later pass postpones only Kinozal');
    strictAssertSame($first, RuTrackerState::load('kinozal-cycle'),
        'a postponed batch never extends its own wait');
    $metrics = upMetricsByBucket($log);
    $bucket = ruTrackerChecker::schedulingBucket($kinozal['comment']);
    strictAssertSame(36, $metrics[$bucket]['postponed'], 'the interval is visible in cycle metrics');
    upAssertNoCustomWrites('an interval refusal leaves the stored verdict and check time alone');
    RuTrackerState::save('kinozal-cycle', array('started_at' => time() - 3600));
    upRunPass($rows, $checked);
    strictAssertSame($expected, $checked,
        'the first pass at or after the interval admits the next batch');
});

upTest($suite, 'Kinozal interval is optional and a corrupt timestamp visibly refuses only its batch', function () {
    upLoadKinozalRegistration();
    $GLOBALS['rutrackerKinozalCycleInterval'] = 7200;
    $kinozal = upKinozalRow(str_repeat('A', 40), 1, 0);
    $other = upParsedRow(str_repeat('B', 40), 'http://bt.nnmclub.to/ann?pk=x|1|1|0#',
        'https://nnmclub.to/forum/viewtopic.php?t=12',
        array('state' => ruTrackerChecker::STE_CANT_REACH_TRACKER));
    foreach (array('broken', '01', -1, time() + 10000) as $value) {
        RuTrackerState::save('kinozal-cycle', array('started_at' => $value));
        $log = testCapturedAppLog(function () use ($kinozal, $other, &$checked) {
            upRunPass(array($kinozal, $other), $checked);
        });
        strictAssertSame(array($other['hash']), $checked, 'bad state does not stop the other tracker');
        strictAssertTrue(strpos($log, 'kinozal-cycle.json') !== false, 'the refusal names the document to repair');
        strictAssertTrue(strpos($log, 'started_at') !== false, 'the refusal names its invalid key');
    }
    $GLOBALS['rutrackerKinozalCycleInterval'] = 0;
    upRunPass(array($kinozal), $checked);
    strictAssertSame(array($kinozal['hash']), $checked, 'zero turns the interval off');
});

upTest($suite, 'Kinozal interval defaults and exact expiry are independent of hourly slots', function () {
    upLoadKinozalRegistration();
    $admit = function ($now) {
        return strictInvoke('RuTrackerUpdatePass', 'admitKinozalCycle', array($now, KinozalCheckImpl::cycleInterval()));
    };
    $configured = (function () {
        require testFindRepoRoot() . '/plugins/rutracker_check/conf.php';
        return $rutrackerKinozalCycleInterval;
    })();
    $default = KinozalCheckImpl::DEFAULT_CYCLE_INTERVAL;
    strictAssertSame(88200, $default, 'one batch per 24.5 hours: longer than the mirrors\' daily window');
    strictAssertSame($default, $configured, 'conf.php ships the same default the code falls back to');
    foreach (array(null, 7200, '7200', 1800, PHP_INT_MAX) as $value) {
        $GLOBALS['rutrackerKinozalCycleInterval'] = $value;
        RuTrackerState::save('kinozal-cycle', array('started_at' => 10000));
        $interval = $value === null ? $default : (int) $value;
        strictAssertSame(false, $admit(10001), 'an existing admission is read on every invocation');
        if ($interval === PHP_INT_MAX) {
            RuTrackerState::drop('kinozal-cycle');
            strictAssertSame(true, $admit(10001), 'a first batch is admitted however long the interval');
            continue;
        }
        strictAssertSame(false, $admit(10000 + $interval - 1), 'the final second is still inside the interval');
        strictAssertSame(true, $admit(10000 + $interval), 'the exact expiry permits one batch');
        strictAssertSame(10000 + $interval, RuTrackerState::load('kinozal-cycle')['started_at'],
            'the next interval begins only on admission');
    }
    foreach (array(-1, '7200x', '07200', true, 7200.0, array()) as $value) {
        $GLOBALS['rutrackerKinozalCycleInterval'] = $value;
        strictSetPrivateStatic('KinozalCheckImpl', 'invalidCycleIntervalReported', false);
        RuTrackerState::save('kinozal-cycle', array('started_at' => 10000));
        $log = testCapturedAppLog(function () use ($default, $admit) {
            strictAssertSame(false, $admit(10000 + $default - 1), 'invalid configuration uses the default interval');
            strictAssertSame(true, $admit(10000 + $default), 'the fallback admits the exact boundary');
        });
        strictAssertSame(1, substr_count($log, 'config: invalid rutrackerKinozalCycleInterval; using 88200 seconds'),
            'invalid configuration is visible once per process');
    }
    strictSetPrivateStatic('KinozalCheckImpl', 'invalidCycleIntervalReported', false);
});

upTest($suite, 'Kinozal state failures refuse admission and name the repair without changing corrupt bytes', function () {
    $GLOBALS['rutrackerKinozalCycleInterval'] = 7200;
    $dir = strictGetPrivateStatic('RuTrackerState', 'dir');
    file_put_contents($dir . '/kinozal-cycle.json', '{broken');
    $log = testCapturedAppLog(function () {
        strictAssertSame(false, strictInvoke('RuTrackerUpdatePass', 'admitKinozalCycle', array(time(), 7200)),
            'unreadable state cannot authorize a batch');
    });
    strictAssertSame('{broken', file_get_contents($dir . '/kinozal-cycle.json'),
        'an unreadable document is never replaced by an empty reservation');
    strictAssertTrue(strpos($log, 'kinozal-cycle.json') !== false, 'the corrupt document is named');
    unlink($dir . '/kinozal-cycle.json');
    mkdir($dir . '/kinozal-cycle.lock.blocked');
    unlink($dir . '/kinozal-cycle.lock');
    rename($dir . '/kinozal-cycle.lock.blocked', $dir . '/kinozal-cycle.lock');
    $log = testCapturedAppLog(function () {
        strictAssertSame(false, strictInvoke('RuTrackerUpdatePass', 'admitKinozalCycle', array(time(), 7200)),
            'an unavailable lock cannot authorize a batch');
    });
    strictAssertTrue(strpos($log, 'reason=unlockable') !== false, 'an unavailable guard has a classified reason');
    // A builtin disabled on PHP 8 throws inside update() instead of failing.
    rmdir($dir . '/kinozal-cycle.lock');
    $failure = null;
    strictAssertSame(false, strictInvoke('RuTrackerUpdatePass', 'updateKinozalCycle', array(function () {
        throw new Error('Call to undefined function flock()');
    }, &$failure)), 'a throwing state owner cannot authorize a batch');
    strictAssertSame('state-unavailable', $failure, 'and is classified for the refusal line');
});

upTest($suite, 'Kinozal interval does not reserve for resting rows or delay owned recovery', function () {
    upLoadKinozalRegistration();
    $GLOBALS['rutrackerKinozalCycleInterval'] = 7200;
    $resting = upKinozalRow(str_repeat('A', 40), 0, 5);
    $resting['time'] = time();
    upRunPass(array($resting), $checked);
    strictAssertSame(array(), $checked, 'a fresh authoritative row needs no handler');
    strictAssertSame(array(), RuTrackerState::load('kinozal-cycle'), 'a pass with no due topic consumes no admission');
    RuTrackerState::save('kinozal-cycle', array('started_at' => time()));
    $recovering = upKinozalRowAt('B', ruTrackerChecker::STE_INPROGRESS, time() - 5000);
    upRunPass(array($recovering), $checked);
    strictAssertSame(array($recovering['hash']), $checked, 'owned recovery bypasses ordinary batch admission');
});

upTest($suite, 'a slow earlier tracker cannot backdate the Kinozal batch admission', function () {
    upLoadKinozalRegistration();
    $GLOBALS['rutrackerKinozalCycleInterval'] = 7200;
    $other = upParsedRow(str_repeat('A', 40), 'http://bt.nnmclub.to/ann?pk=x|1|1|0#',
        'https://nnmclub.to/forum/viewtopic.php?t=12',
        array('state' => ruTrackerChecker::STE_CANT_REACH_TRACKER));
    $kinozal = upKinozalRow(str_repeat('B', 40), 1, 0);
    $prefixFinished = null;
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use ($other, &$prefixFinished) {
        if ($hash === $other['hash']) {
            // 1.1 s of real time: started_at counts whole seconds.
            usleep(1100000);
            $prefixFinished = time();
        }
    });
    rXMLRPCRequest::reset();
    upQueueProjection(array($other, $kinozal));
    RuTrackerUpdatePass::run(array($other, $kinozal));
    strictAssertTrue(is_int($prefixFinished), 'the legitimate earlier handler actually ran');
    strictAssertTrue(RuTrackerState::load('kinozal-cycle')['started_at'] >= $prefixFinished,
        'the reservation begins at actual admission, after the earlier handler completes');
});

upTest($suite, 'Kinozal interval ownership ignores its name in another tracker topic', function () {
    upLoadKinozalRegistration();
    $GLOBALS['rutrackerKinozalCycleInterval'] = 7200;
    RuTrackerState::save('kinozal-cycle', array('started_at' => time()));
    $other = upParsedRow(str_repeat('A', 40), 'http://bt.nnmclub.to/ann?pk=x|1|1|0#',
        'https://nnmclub.to/forum/viewtopic.php?t=12&source=kinozal.tv',
        array('state' => ruTrackerChecker::STE_CANT_REACH_TRACKER));
    upWithRegistry(function () use ($other) {
        // A declared owner of its own, so the gate has to tell owners apart.
        ruTrackerChecker::registerTracker('/nnmclub\./', '/nnmclub\./', 'NNMClubCheckImpl::download_torrent',
            null, '~^https?://nnmclub\.to/~');
        strictAssertSame('NNMClubCheckImpl::download_torrent', ruTrackerChecker::ownerOf($other['comment'])['handler'],
            'the topic belongs to NNMClub');
        upRunPass(array($other), $checked);
        strictAssertSame(array($other['hash']), $checked,
            'an NNMClub topic mentioning Kinozal does not inherit the Kinozal interval');
    });
});

// Five Kinozal topics (failing announces, so never resting) and one NNMClub
// topic; the checker answers each hash with $answers[$hash] ?? 'confirmed'.
function upKinozalCursorRows()
{
    $rows = array();
    foreach (array('1', '2', '3', '4', '5') as $letter) {
        $row = upKinozalRow(str_repeat($letter, 40), 1, 0);
        $row['comment'] = 'https://kinozal.tv/details.php?id=1000' . $letter;
        $rows[] = $row;
    }
    $rows[] = upParsedRow(str_repeat('B', 40), 'http://bt.nnmclub.to/ann?pk=x|1|1|0#',
        'https://nnmclub.to/forum/viewtopic.php?t=12',
        array('state' => ruTrackerChecker::STE_CANT_REACH_TRACKER));
    return $rows;
}

function upRunCursorPass($rows, $answers = array())
{
    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use (&$checked, $answers) {
        $checked[] = $hash;
        return $answers[$hash] ?? 'confirmed';
    });
    rXMLRPCRequest::reset();
    upQueueProjection($rows);
    RuTrackerUpdatePass::run($rows);
    return $checked;
}

// Lets the next pass admit a batch without touching the cursor.
function upExpireKinozalInterval()
{
    RuTrackerState::save('kinozal-cycle',
        array_merge(RuTrackerState::load('kinozal-cycle'), array('started_at' => time() - 7200)));
}

upTest($suite, 'Kinozal batches continue after the last topic asked, whatever the clock turn', function () {
    upLoadKinozalRegistration();
    $GLOBALS['rutrackerKinozalCycleInterval'] = 7200;
    upWithKinozalCycleTopics(2, function () {
        $rows = upKinozalCursorRows();
        $k = array_column($rows, 'hash');
        $nnm = $k[5];
        strictAssertSame(array($k[0], $k[1], $nnm), upRunCursorPass($rows),
            'the first batch starts at the smallest hash');
        $state = RuTrackerState::load('kinozal-cycle');
        strictAssertSame($k[1], $state['cursors'][RuTrackerState::daemonKey()], 'the last topic asked is kept');
        strictAssertSame(array($nnm), upRunCursorPass($rows), 'a pass inside the interval asks no Kinozal topic');
        strictAssertSame($state, RuTrackerState::load('kinozal-cycle'), 'and leaves the cursor alone');
        foreach (array(array(3, $k[2], $k[3]), array(17, $k[4], $k[0]), array(4, $k[1], $k[2])) as $pass) {
            // fairOrder() would start each of these passes elsewhere.
            strictSetPrivateStatic('RuTrackerUpdatePass', 'rotationPass', $pass[0]);
            upExpireKinozalInterval();
            $checked = upRunCursorPass($rows);
            strictAssertSame(array($pass[1], $pass[2]), array_values(array_diff($checked, array($nnm))),
                'pass ' . $pass[0] . ': the batch continues after the previous one and wraps round');
            strictAssertTrue(in_array($nnm, $checked, true), 'pass ' . $pass[0] . ': the other tracker keeps its turn');
            $state = RuTrackerState::load('kinozal-cycle');
            strictAssertSame($pass[2], $state['cursors'][RuTrackerState::daemonKey()], 'the cursor follows the batch');
            strictAssertTrue($state['started_at'] >= time() - 5,
                'writing the cursor keeps the admission time of its own batch');
        }
    });
});

upTest($suite, 'a Kinozal batch cut short resumes with the first topic it did not ask', function () {
    upLoadKinozalRegistration();
    $GLOBALS['rutrackerKinozalCycleInterval'] = 7200;
    upWithKinozalCycleTopics(4, function () {
        $rows = upKinozalCursorRows();
        $k = array_column($rows, 'hash');
        // A failure was asked; 'unchanged' is a 429 or a pause, never asked.
        upRunCursorPass($rows, array($k[1] => 'failed', $k[2] => 'unchanged', $k[3] => 'unchanged'));
        strictAssertSame($k[1], RuTrackerState::load('kinozal-cycle')['cursors'][RuTrackerState::daemonKey()],
            'a topic that failed is passed, one that was never asked is not');
        upExpireKinozalInterval();
        $refused = array($k[2] => 'unchanged', $k[3] => 'not-observed', $k[4] => 'unchanged', $k[0] => 'unchanged');
        strictAssertSame(array($k[2], $k[3], $k[4], $k[0]), array_slice(upRunCursorPass($rows, $refused), 0, 4),
            'the next batch starts with the first topic not asked');
        $state = RuTrackerState::load('kinozal-cycle');
        strictAssertSame($k[1], $state['cursors'][RuTrackerState::daemonKey()], 'a batch that asked nothing keeps the cursor');
        strictAssertTrue($state['started_at'] >= time() - 5, 'and spends its admission');
    });
});

upTest($suite, 'a pass killed in the middle of a Kinozal batch keeps the topics it asked', function () {
    upLoadKinozalRegistration();
    $GLOBALS['rutrackerKinozalCycleInterval'] = 7200;
    upWithKinozalCycleTopics(4, function () {
        $rows = upKinozalCursorRows();
        $k = array_column($rows, 'hash');
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use ($k) {
            if ($hash === $k[2]) throw new RuntimeException('killed');
            return 'confirmed';
        });
        rXMLRPCRequest::reset();
        upQueueProjection($rows);
        try {
            RuTrackerUpdatePass::run($rows);
            strictAssertTrue(false, 'the checker stopped the pass');
        } catch (RuntimeException $stopped) {
            strictAssertSame('killed', $stopped->getMessage(), 'the pass stopped at the third topic');
        }
        strictAssertSame($k[1], RuTrackerState::load('kinozal-cycle')['cursors'][RuTrackerState::daemonKey()],
            'the next batch starts after the last topic asked before the stop');
    });
});

upTest($suite, 'a vanished Kinozal cursor resumes at the next hash', function () {
    upLoadKinozalRegistration();
    $GLOBALS['rutrackerKinozalCycleInterval'] = 7200;
    upWithKinozalCycleTopics(1, function () {
        $rows = upKinozalCursorRows();
        $rows[0]['hash'] = '0E' . str_repeat('0', 38);
        $k = array_column($rows, 'hash');
        $gone = str_repeat('9', 40);
        foreach (array(
            array(array('cursor' => str_repeat('3', 39) . '4', 'cursor_position' => 0), $k[3], 'a removed cursor resumes at the next hash'),
            array(array('cursor' => $gone, 'cursor_position' => 2), $k[0], 'a removed cursor wraps after the largest hash'),
            array(array('cursor' => $gone, 'cursor_position' => 7), $k[0], 'the legacy position is ignored'),
            array(array('cursor' => $gone, 'cursor_position' => 'x'), $k[0], 'a damaged legacy position does not affect wraparound'),
            array(array('cursor' => $gone), $k[0], 'a missing legacy position does not affect wraparound'),
            array(array('cursor' => 5, 'cursor_position' => 3), $k[0], 'a damaged cursor starts at the head'),
            array(array('cursors' => array(RuTrackerState::daemonKey() => $k[2]), 'cursor' => $k[0]), $k[3],
                'the daemon cursor outranks the legacy one'),
            array(array('cursors' => 'broken', 'cursor' => $k[1]), $k[2], 'a damaged cursor map falls back and is repaired'),
            // '0E' and digits reads as the number zero: == would match k[0].
            array(array('cursor' => '0E' . str_repeat('1', 38), 'cursor_position' => 3), $k[1],
                'a gone hash is compared as a string, not as a number'),
        ) as $case) {
            RuTrackerState::save('kinozal-cycle', array_merge(array('started_at' => time() - 7200), $case[0]));
            strictAssertSame($case[1], upRunCursorPass($rows)[0], $case[2]);
            strictAssertSame($case[1], RuTrackerState::load('kinozal-cycle')['cursors'][RuTrackerState::daemonKey()],
                $case[2] . ': and the next cursor is written in its canonical form');
            strictAssertSame(false, array_key_exists('cursor_position', RuTrackerState::load('kinozal-cycle')),
                $case[2] . ': the obsolete position is removed');
        }
    });
});

upTest($suite, 'Kinozal additions and removals preserve the next hash', function () {
    upLoadKinozalRegistration();
    $GLOBALS['rutrackerKinozalCycleInterval'] = 7200;
    upWithKinozalCycleTopics(2, function () {
        $rows = upKinozalCursorRows();
        $hashes = array_column($rows, 'hash');
        upRunCursorPass($rows);
        $added = upKinozalRow(str_repeat('2', 39) . '3', 1, 0);
        $added['comment'] = 'https://kinozal.tv/details.php?id=10006';
        unset($rows[1]); // Remove the saved cursor.
        $rows[] = $added;
        $rows = array_values(array_reverse($rows));
        upExpireKinozalInterval();
        $checked = upRunCursorPass($rows);
        strictAssertSame(array($added['hash'], $hashes[2]),
            array_values(array_diff($checked, array($hashes[5]))),
            'the added next hash and its successor are reached after removing the cursor');
    });
});

upTest($suite, 'with the Kinozal interval at 0 the clock turn stays and no cursor is kept', function () {
    upLoadKinozalRegistration();
    $GLOBALS['rutrackerKinozalCycleInterval'] = 0;
    upWithKinozalCycleTopics(2, function () {
        $rows = upKinozalCursorRows();
        $k = array_column($rows, 'hash');
        RuTrackerState::save('kinozal-cycle', array('started_at' => time(), 'cursor' => $k[3], 'cursor_position' => 3));
        // Step 2 is made coprime with six foreign rows: 5, so pass 3 starts at row 3.
        strictSetPrivateStatic('RuTrackerUpdatePass', 'rotationPass', 3);
        $checked = upRunCursorPass($rows);
        strictAssertSame(array($k[3], $k[4]), array_values(array_diff($checked, array($k[5]))),
            'pass 3 starts where the clock turn puts it, as before the gate existed');
        strictAssertSame(array('started_at' => RuTrackerState::load('kinozal-cycle')['started_at'],
            'cursor' => $k[3], 'cursor_position' => 3), RuTrackerState::load('kinozal-cycle'),
            'a disabled gate neither reads nor writes its document');
    });
});

upTest($suite, 'the Kinozal cycle quota is read from the configuration and validated', function () {
    upLoadKinozalRegistration();
    $flag = 'invalidCycleTopicsReported';
    $saved = strictGetPrivateStatic('KinozalCheckImpl', $flag);
    try {
        // Unset means conf.php was not loaded; it assigns the default itself.
        foreach (array(array(25, 25), array(1, 1), array('7', 7), array(0, null),
            array(null, KinozalCheckImpl::DEFAULT_CYCLE_TOPICS)) as $case)
            upWithKinozalCycleTopics($case[0], function () use ($case) {
                strictAssertSame($case[1], KinozalCheckImpl::cycleQuota(),
                    'cycle quota for ' . var_export($case[0], true));
            });
        foreach (array(-1, 'many', 2.5, '', '07') as $value) {
            strictSetPrivateStatic('KinozalCheckImpl', $flag, false);
            $log = upCapturedLog(function () use ($value) {
                upWithKinozalCycleTopics($value, function () use ($value) {
                    strictAssertSame(KinozalCheckImpl::DEFAULT_CYCLE_TOPICS, KinozalCheckImpl::cycleQuota(),
                        'an invalid quota ' . var_export($value, true) . ' falls back to the default');
                    KinozalCheckImpl::cycleQuota();
                });
            });
            strictAssertSame(1, substr_count($log, 'config: invalid rutrackerKinozalCycleTopics'),
                'an invalid quota is reported once per process: ' . var_export($value, true));
        }
    } finally {
        strictSetPrivateStatic('KinozalCheckImpl', $flag, $saved);
    }
});

upTest($suite, 'Kinozal dispatches thirty-five due topics by default and preserves explicit quotas', function () {
    upLoadKinozalRegistration();
    require_once(testFindRepoRoot() . '/plugins/rutracker_check/trackers/nnmclub.php');
    $flag = 'invalidCycleTopicsReported';
    $savedFlag = strictGetPrivateStatic('KinozalCheckImpl', $flag);
    try {
        foreach (array(
            'configured default' => array($GLOBALS['rutrackerKinozalCycleTopics'], 35, false),
            'unset configuration' => array(null, 35, false),
            'invalid configuration' => array('many', 35, true),
            'explicit earlier cap' => array(25, 25, false),
            'explicit fifty-topic cap' => array(50, 50, false),
            'custom cap' => array(7, 7, false),
            'unlimited' => array(0, 53, false),
            'largest integer cap' => array(PHP_INT_MAX, 53, false),
        ) as $label => $case) {
            strictSetPrivateStatic('KinozalCheckImpl', $flag, false);
            upWithKinozalCycleTopics($case[0], function () use ($label, $case) {
                $now = time();
                $rows = array();
                for ($topic = 1; $topic <= 53; $topic++) {
                    $row = upKinozalRow(sprintf('%040X', $topic), 1, 0);
                    $row['comment'] = 'https://kinozal.me/details.php?id=' . (2100000 + $topic);
                    $row['state'] = ruTrackerChecker::STE_CANT_REACH_TRACKER;
                    $row['time'] = $now - 3600 - $topic;
                    $rows[] = $row;
                }
                $kinozal = $rows;
                for ($topic = 1; $topic <= 4; $topic++)
                    $rows[] = upParsedRow(sprintf('%040X', 100 + $topic), 'http://bt.nnmclub.to/ann?pk=x|1|1|0#',
                        'https://nnmclub.to/forum/viewtopic.php?t=' . (1200000 + $topic),
                        array('state' => ruTrackerChecker::STE_CANT_REACH_TRACKER, 'time' => $now - 3600));
                $store = array();
                foreach ($rows as $row) $store[$row['hash']] = array($row['state'], $row['time']);
                $before = $store;
                $checked = array();
                $clock = $now;
                strictSetPrivateStatic('RuTrackerUpdatePass', 'checker',
                    function ($hash) use (&$checked, &$store, &$clock) {
                        $checked[] = $hash;
                        upStoreVerdict($store, $hash, ruTrackerChecker::STE_UPTODATE, $clock);
                    });
                rXMLRPCRequest::reset();
                upQueueProjection($rows);
                $log = upCapturedLog(function () use ($rows, &$result) {
                    $result = RuTrackerUpdatePass::run($rows);
                });
                $expected = array_merge(array_column(array_slice($kinozal, 0, $case[1]), 'hash'),
                    array_column(array_slice($rows, 53), 'hash'));
                strictAssertSame($expected, $checked, $label . ': the quota affects Kinozal alone and every NNMClub topic runs');
                strictAssertSame($checked, $result['checked'], $label . ': only dispatched topics are reported as checked');
                foreach (array_slice($kinozal, $case[1]) as $row)
                    strictAssertSame($before[$row['hash']], $store[$row['hash']],
                        $label . ': a capped topic keeps its previous verdict and chk-time');
                $metrics = upMetricsByBucket($log);
                $bucket = ruTrackerChecker::schedulingBucket($kinozal[0]['comment']);
                strictAssertSame(53 - $case[1], $metrics[$bucket]['capped'], $label . ': metrics expose the remaining due topics');
                upAssertNoCustomWrites($label . ': quota handling never writes a new clock for capped topics');
                strictAssertSame(array(), upGuardedWrites(),
                    $label . ': the scheduler publishes no guarded verdict or chk-time writes for these rows');
                strictAssertSame($case[2] ? 1 : 0,
                    substr_count($log, 'config: invalid rutrackerKinozalCycleTopics; using 35 topics per pass'),
                    $label . ': invalid input visibly selects the thirty-five-topic fallback');
            });
        }
    } finally { strictSetPrivateStatic('KinozalCheckImpl', $flag, $savedFlag); }
});

upTest($suite, 'object and object-method cycleQuota callables keep distinct cached buckets', function () {
    upWithRegistry(function () {
        $calls = array('invokable' => 0, 'closure' => 0, 'method' => 0, 'second' => 0);
        $holder = new class($calls) {
            private $calls;
            public function __construct(&$calls)
            {
                $this->calls =& $calls;
            }
            public function __invoke()
            {
                $this->calls['invokable']++;
                return 1;
            }
            public function altQuota()
            {
                $this->calls['method']++;
                return 2;
            }
        };
        $other = new class($calls) {
            private $calls;
            public function __construct(&$calls)
            {
                $this->calls =& $calls;
            }
            public function altQuota()
            {
                $this->calls['second']++;
                return 3;
            }
        };
        $closure = function () use (&$calls) {
            $calls['closure']++;
            return 2;
        };
        ruTrackerChecker::registerTracker('/quota-invokable\./', '/quota-invokable\./', 'noop',
            null, '/^https:\/\/quota-invokable\.example\/t=[0-9]+$/', $holder);
        ruTrackerChecker::registerTracker('/quota-closure\./', '/quota-closure\./', 'noop',
            null, '/^https:\/\/quota-closure\.example\/t=[0-9]+$/', $closure);
        ruTrackerChecker::registerTracker('/quota-method\./', '/quota-method\./', 'noop',
            null, '/^https:\/\/quota-method\.example\/t=[0-9]+$/', array($holder, 'altQuota'));
        ruTrackerChecker::registerTracker('/quota-other\./', '/quota-other\./', 'noop',
            null, '/^https:\/\/quota-other\.example\/t=[0-9]+$/', array($other, 'altQuota'));

        $quotas = array();
        $qInvokable = strictInvoke('RuTrackerUpdatePass', 'cycleQuotaFor', array('https://quota-invokable.example/t=1', &$quotas));
        $qClosure = strictInvoke('RuTrackerUpdatePass', 'cycleQuotaFor', array('https://quota-closure.example/t=1', &$quotas));
        $qMethod = strictInvoke('RuTrackerUpdatePass', 'cycleQuotaFor', array('https://quota-method.example/t=1', &$quotas));
        strictAssertSame(1, $qInvokable['limit'], 'invokable object callable returns its quota');
        strictAssertSame(2, $qClosure['limit'], 'closure callable returns its quota');
        strictAssertSame(2, $qMethod['limit'], 'object-method callable returns its quota');
        strictAssertTrue($qInvokable['key'] !== $qClosure['key'], 'distinct object callables use distinct keys');
        strictAssertTrue($qInvokable['key'] !== $qMethod['key'], 'invokable object and method on same object use distinct keys');

        $calls = array('invokable' => 0, 'closure' => 0, 'method' => 0, 'second' => 0);
        $now = time();
        $rows = array();
        for ($i = 1; $i <= 3; $i++)
            $rows[] = upParsedRow(sprintf('%040X', 200 + $i), 'http://tr.quota-invokable.example/ann|1|1|0#',
                'https://quota-invokable.example/t=' . $i, array('state' => ruTrackerChecker::STE_CANT_REACH_TRACKER, 'time' => $now - 3600));
        for ($i = 1; $i <= 3; $i++)
            $rows[] = upParsedRow(sprintf('%040X', 250 + $i), 'http://tr.quota-closure.example/ann|1|1|0#',
                'https://quota-closure.example/t=' . $i, array('state' => ruTrackerChecker::STE_CANT_REACH_TRACKER, 'time' => $now - 3600));
        for ($i = 1; $i <= 4; $i++)
            $rows[] = upParsedRow(sprintf('%040X', 300 + $i), 'http://tr.quota-method.example/ann|1|1|0#',
                'https://quota-method.example/t=' . $i, array('state' => ruTrackerChecker::STE_CANT_REACH_TRACKER, 'time' => $now - 3600));
        for ($i = 1; $i <= 4; $i++)
            $rows[] = upParsedRow(sprintf('%040X', 400 + $i), 'http://tr.quota-other.example/ann|1|1|0#',
                'https://quota-other.example/t=' . $i, array('state' => ruTrackerChecker::STE_CANT_REACH_TRACKER, 'time' => $now - 3600));

        $checked = array();
        strictSetPrivateStatic('RuTrackerUpdatePass', 'rotationPass', 0);
        upRunPass($rows, $checked);

        strictAssertSame(array('invokable' => 1, 'closure' => 1, 'method' => 1, 'second' => 1), $calls,
            'each object-backed cycleQuota callable is queried once per pass');
        $invChecked = 0; $cloChecked = 0; $methChecked = 0; $otherChecked = 0;
        foreach ($checked as $hash) {
            $n = hexdec($hash);
            if ($n >= 201 && $n <= 203) $invChecked++;
            elseif ($n >= 251 && $n <= 253) $cloChecked++;
            elseif ($n >= 301 && $n <= 304) $methChecked++;
            elseif ($n >= 401 && $n <= 404) $otherChecked++;
        }
        strictAssertSame(array(1, 2, 2, 3), array($invChecked, $cloChecked, $methChecked, $otherChecked),
            'each object and object-method callable enforces its own independent quota');
    });
});

// In view order a handler cut off after a few topics answered the same head
// every time; on 2026-10-18 the 39 Kinozal topics up to date were the first 39
// of 127 in the seeding view. Pass 2 turns the foreign rows round each pass.
upTest($suite, 'each pass the foreign rows start one step further and keep their cyclic order', function () {
    $hosts = array('', 'bt.t-ru.org', '', '', 'bt.t-ru.org', '', '');
    $rows = array_fill(0, count($hosts), array());
    $foreignSlots = array(0, 2, 3, 5, 6);
    foreach (array(1, 2, 5, 25) as $step) {
        $firsts = array();
        $previous = null;
        for ($pass = 1000; $pass < 1000 + count($foreignSlots); $pass++) {
            $order = strictInvoke('RuTrackerUpdatePass', 'fairOrder', array($rows, $hosts, $pass, $step));
            strictAssertSame(1, $order[1], 'step ' . $step . ': a RuTracker row keeps its slot');
            strictAssertSame(4, $order[4], 'step ' . $step . ': so does the other');
            $sequence = array();
            foreach ($foreignSlots as $slot) $sequence[] = $order[$slot];
            $at = array_search($sequence[0], $foreignSlots, true);
            strictAssertSame(array_merge(array_slice($foreignSlots, $at), array_slice($foreignSlots, 0, $at)),
                $sequence, 'step ' . $step . ': the foreign rows are the view order turned round');
            $firsts[] = $sequence[0];
            // Five foreign rows: every step here is already coprime but 5 and
            // 25, which reduce to nothing and move by one.
            $expected = ($step % 5) ?: 1;
            if ($previous !== null)
                strictAssertSame(($previous + $expected) % 5, $at, 'step ' . $step . ': the start moves by the step');
            $previous = $at;
        }
        sort($firsts);
        strictAssertSame($foreignSlots, $firsts,
            'step ' . $step . ': every foreign row is first exactly once in as many passes as there are rows');
    }
});

// PHP_INT_MAX is a canonical integer, and 2^63-1 is a multiple of 7, 73 and
// 127: incrementing it towards a coprime step left a float that never changed.
upTest($suite, 'an enormous quota turns the foreign rows without stalling the pass', function () {
    foreach (array(7, 73, 127, 128) as $count) {
        $hosts = array_fill(0, $count, '');
        $order = strictInvoke('RuTrackerUpdatePass', 'fairOrder',
            array(array_fill(0, $count, array()), $hosts, 3, PHP_INT_MAX));
        $sorted = $order;
        sort($sorted);
        strictAssertSame(range(0, $count - 1), $sorted, $count . ' rows: every row is taken once');
    }
});

upTest($suite, 'consecutive scheduler passes get consecutive rotation numbers', function () {
    strictSetPrivateStatic('RuTrackerUpdatePass', 'rotationPass', null);
    $saved = $GLOBALS['updateInterval'] ?? null;
    try {
        foreach (array(60 => 3600, 240 => 14400, 30 => 1800, 0 => 3600) as $minutes => $seconds) {
            $GLOBALS['updateInterval'] = $minutes;
            foreach (array(0, 1, 7) as $passes)
                strictAssertSame(1000 + $passes,
                    strictInvoke('RuTrackerUpdatePass', 'rotationPass', array((1000 + $passes) * $seconds + 6)),
                    $minutes . ' minutes: the pass ' . $passes . ' cadences on');
        }
        strictSetPrivateStatic('RuTrackerUpdatePass', 'rotationPass', 42);
        strictAssertSame(42, strictInvoke('RuTrackerUpdatePass', 'rotationPass', array(time())),
            'the test seam overrides the clock');
    } finally {
        $GLOBALS['updateInterval'] = $saved;
        strictSetPrivateStatic('RuTrackerUpdatePass', 'rotationPass', 0);
    }
});

// Successive scheduler passes with a handler double: $answer($hash, $served)
// returns the verdict for the $served-th topic dispatched in that pass.
function upSuccessivePasses($rows, $passes, $answer)
{
    $clock = time() - 900;
    $store = array();
    foreach ($rows as $row) $store[$row['hash']] = array($row['state'], $row['time']);
    $answered = array();
    try {
        for ($pass = 0; $pass < $passes; $pass++) {
            strictSetPrivateStatic('RuTrackerUpdatePass', 'rotationPass', 5000 + $pass);
            $served = 0;
            strictSetPrivateStatic('RuTrackerUpdatePass', 'checker',
                function ($hash) use (&$store, &$served, &$answered, &$clock, $answer) {
                    $verdict = $answer($hash, $served++);
                    if ($verdict === ruTrackerChecker::STE_UPTODATE) $answered[$hash] = true;
                    upStoreVerdict($store, $hash, $verdict, $clock);
                });
            rXMLRPCRequest::reset();
            RuTrackerUpdatePass::run(upRowsFromStore($store, $rows));
        }
    } finally {
        strictSetPrivateStatic('RuTrackerUpdatePass', 'rotationPass', 0);
    }
    ksort($answered);
    return array_keys($answered);
}

upTest($suite, 'under the quota every Kinozal topic is reached even when no announce lets one rest', function () {
    upLoadKinozalRegistration();
    upWithKinozalCycleTopics(2, function () {
        $rows = array();
        foreach (array('A', 'B', 'C', 'D', 'E', 'F', 'G') as $letter)
            $rows[] = upKinozalRowAt($letter, ruTrackerChecker::STE_UPTODATE, time() - 3 * 86400);
        // The start moves by the quota, so four passes of two cover seven.
        $answered = upSuccessivePasses($rows, 4, function () { return ruTrackerChecker::STE_UPTODATE; });
        strictAssertSame(array_column($rows, 'hash'), $answered,
            'four passes of two topics each reach all seven topics');
    });
});

upTest($suite, 'a handler cut off after a few topics reaches every topic over successive passes', function () {
    upLoadKinozalRegistration();
    upWithKinozalCycleTopics(0, function () {
        $rows = array();
        foreach (array('A', 'B', 'C', 'D', 'E', 'F') as $letter)
            $rows[] = upKinozalRowAt($letter, ruTrackerChecker::STE_CANT_REACH_TRACKER, time() - 1000);
        // As the Kinozal handler answers after HTTP 429: two topics answered,
        // every later one not asked and left as it was.
        $answered = upSuccessivePasses($rows, 6, function ($hash, $served) {
            return $served < 2 ? ruTrackerChecker::STE_UPTODATE : ruTrackerChecker::STE_UNCHANGED;
        });
        strictAssertSame(array_column($rows, 'hash'), $answered,
            'six passes cut off after two answers reach all six topics');
    });
});

// Two reviews of the first candidates: an order computed from chk-time
// gathered topics that fail at every mirror at the head of each pass -- first
// CANT_REACH rows, then DELETED rows, whose failed checks keep their old clock
// -- where they closed both doors (TRANSPORT_TOLERANCE) and abandoned the
// cycle before any healthy topic was asked, pass after pass. Here healthy due
// topics sit between them in the view, as they did in the reproductions; the
// real handler and both default mirrors, three passes.
upTest($suite, 'failing topics keep their view neighbours instead of gathering at the head of a pass', function () {
    upLoadKinozalRegistration();
    $handlerState = (new ReflectionClass('KinozalCheckImpl'))->getStaticProperties();
    $responseState = (new ReflectionClass('KinozalResponse'))->getStaticProperties();
    $hadHosts = array_key_exists('kinozalHosts', $GLOBALS);
    $savedHosts = $hadHosts ? $GLOBALS['kinozalHosts'] : null;
    unset($GLOBALS['kinozalHosts']);
    strictSetPrivateStatic('KinozalResponse', 'doors', null);
    try {
        $now = time();
        // Failing ids start with 9: HTTP 500, or a reworded missing-topic page
        // that carries neither a hash nor Kinozal's marker.
        $cases = array(
            'unreachable, failed long ago' => array(ruTrackerChecker::STE_CANT_REACH_TRACKER, $now - 4 * 86400,
                array(500, 'Internal Server Error', array())),
            'unreachable, failed last hour' => array(ruTrackerChecker::STE_CANT_REACH_TRACKER, $now - 3600,
                array(500, 'Internal Server Error', array())),
            'deleted, page reworded' => array(ruTrackerChecker::STE_DELETED, $now - 10 * 86400,
                array(200, '<div class="red">gone</div>', array())),
        );
        foreach ($cases as $label => $case) {
            list($failedState, $failedAt, $failure) = $case;
            $rows = array();
            $hashById = array();
            $plan = array(array('A', '101'), array('B', '901'), array('C', '102'), array('D', '902'),
                array('E', '103'), array('F', '903'), array('7', '104'), array('8', '105'), array('9', '106'));
            foreach ($plan as $entry) {
                list($letter, $id) = $entry;
                $failing = $id[0] === '9';
                $row = upKinozalRowAt($letter, $failing ? $failedState : ruTrackerChecker::STE_UPTODATE,
                    $failing ? $failedAt : $now - 3 * 86400);
                $row['comment'] = 'http://kinozal.tv/details.php?id=' . $id;
                $rows[] = $row;
                $hashById[$id] = $row['hash'];
            }
            $store = array();
            foreach ($rows as $row) $store[$row['hash']] = array($row['state'], $row['time']);
            Snoopy::reset();
            Snoopy::$responder = function ($url) use ($hashById, $failure) {
                preg_match('/[?&]id=(\d+)/', $url, $m);
                if ($m[1][0] === '9') return $failure;
                return array(200, '<ul><li>' . $hashById[$m[1]] . '</li></ul>', array());
            };
            $clock = $now - 600;
            $healthyAsked = array();
            for ($pass = 0; $pass < 3; $pass++) {
                strictSetPrivateStatic('RuTrackerUpdatePass', 'rotationPass', 7000 + $pass);
                strictSetPrivateStatic('RuTrackerUpdatePass', 'checker',
                    function ($hash, $row) use (&$store, &$clock) {
                        upStoreAsRun($store, $hash,
                            KinozalCheckImpl::download_torrent($row['comment'], $hash, null), $clock);
                    });
                Snoopy::$requests = array();
                rXMLRPCRequest::reset();
                upCapturedLog(function () use ($store, $rows) {
                    RuTrackerUpdatePass::run(upRowsFromStore($store, $rows));
                });
                $ids = array();
                foreach (Snoopy::$requests as $request)
                    if (preg_match('/get_srv_details\.php.*[?&]id=(1\d+)/', $request['url'], $m)) $ids[$m[1]] = true;
                $healthyAsked[] = count($ids);
            }
            strictAssertSame(array(6, 6, 6), $healthyAsked, $label . ': every healthy topic is asked in every pass');
            foreach ($rows as $row)
                if ($row['state'] === ruTrackerChecker::STE_UPTODATE)
                    strictAssertSame(ruTrackerChecker::STE_UPTODATE, $store[$row['hash']][0],
                        $label . ': healthy topic ' . $row['hash'][0] . ' keeps a real answer');
        }
    } finally {
        strictSetPrivateStatic('RuTrackerUpdatePass', 'rotationPass', 0);
        if ($hadHosts) $GLOBALS['kinozalHosts'] = $savedHosts;
        foreach ($handlerState as $property => $value) strictSetPrivateStatic('KinozalCheckImpl', $property, $value);
        foreach ($responseState as $property => $value) strictSetPrivateStatic('KinozalResponse', $property, $value);
        Snoopy::reset();
    }
});

upTest($suite, 'every selected handler bucket logs even without foreign eligibility', function () {
    upLoadKinozalRegistration();
    $meta = upKinozalRow(str_repeat('E', 40), 0, 5);
    $meta['state'] = ruTrackerChecker::STE_META_PENDING;
    $own = upParsedRow(str_repeat('F', 40), 'http://bt.t-ru.org/ann|1|0|0#',
        'https://rutracker.org/forum/viewtopic.php?t=12');
    $log = upCapturedLog(function () use ($meta, $own, &$result, &$checked) {
        $result = upRunPass(array($meta, $own), $checked);
    });
    strictAssertSame(array($meta['hash']), $checked, 'META_PENDING keeps its separate pump');
    $metrics = upMetricsByBucket($log);
    foreach (array($meta, $own) as $row) {
        $bucket = ruTrackerChecker::schedulingBucket($row['comment']);
        strictAssertTrue(isset($metrics[$bucket]), 'each selected handler has a log line');
        strictAssertSame(1, $metrics[$bucket]['rows'], 'one selected seeding row');
        strictAssertSame(0, $metrics[$bucket]['eligible'], 'neither entered the foreign branch');
        strictAssertSame(0, $metrics[$bucket]['dispatched'], 'the META_PENDING pump is separate');
    }
});

upTest($suite, 'NNMClub has no authority to postpone a fresh UPTODATE row', function () {
    require_once(testFindRepoRoot() . '/plugins/rutracker_check/trackers/nnmclub.php');
    $hash = str_repeat('1', 40);
    $row = upParsedRow($hash, 'http://bt.searchtor.to/announce|1|0|5#',
        'https://nnmclub.to/forum/viewtopic.php?t=12345',
        array('state' => ruTrackerChecker::STE_UPTODATE, 'time' => time()));
    $log = upCapturedLog(function () use ($row, &$result, &$checked) {
        $result = upRunPass(array($row), $checked);
    });
    strictAssertSame(array($hash), $checked, 'the registered NNMClub handler is dispatched');
    preg_match('/update: metrics (\{[^\r\n]+\})/', $log, $matches);
    $metric = json_decode($matches[1] ?? '', true);
    strictAssertSame(0, $metric['postponed'], 'no undeclared announce authority');
    strictAssertSame(1, $metric['dispatched'], 'the bucket records dispatch');
});

upTest($suite, 'foreign rest jitter is stable per hash and spreads due times', function () {
    $values = array();
    for ($i = 0; $i < 16; $i++) {
        $hash = sprintf('%040X', $i);
        $seconds = strictInvoke('RuTrackerUpdatePass', 'foreignRestSeconds', array($hash, 86400));
        strictAssertTrue($seconds >= 43200 && $seconds <= 86400, 'inside half-to-full window');
        strictAssertSame($seconds, strictInvoke('RuTrackerUpdatePass', 'foreignRestSeconds',
            array(strtolower($hash), 86400)), 'case-stable hash jitter');
        $values[$seconds] = true;
    }
    strictAssertTrue(count($values) > 1, 'a fleet does not expire in one scheduler cycle');
});

upTest($suite, 'foreign rest jitter converts only a fixed-width digest prefix', function () {
    strictAssertSame(45029, strictInvoke('RuTrackerUpdatePass', 'foreignRestSeconds',
        array('0123456789abcdef0123456789abcdef01234567', 86400)), 'The first eight digest digits determine the jitter');
    strictAssertSame(60435, strictInvoke('RuTrackerUpdatePass', 'foreignRestSeconds',
        array(str_repeat('not a hex hash! ', 40), 86400)), 'The opaque hash field is digested before numeric conversion');
});

upTest($suite, 'far-future settled chk-time is visible and due', function () {
    upLoadKinozalRegistration();
    $foreign = str_repeat('C', 40);
    $own = str_repeat('D', 40);
    $foreignRow = upKinozalRow($foreign, 0, 5);
    $foreignRow['state'] = ruTrackerChecker::STE_NOT_NEED;
    $foreignRow['msg'] = ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . str_repeat('E', 40);
    $foreignRow['time'] = time() + ruTrackerChecker::MAX_LOCK_TIME + 3600;
    $ownRow = RuTrackerUpdatePass::parseMulticall(upRow($own, 6, 'bt.t-ru.org',
        (string) ruTrackerChecker::STE_DELETED, '', '', '', '', (string) $foreignRow['time']))[0];

    $log = upCapturedLog(function () use ($foreignRow, $ownRow, &$result, &$checked) {
        $result = upRunPass(array($foreignRow, $ownRow), $checked);
    });
    strictAssertSame(array($foreign, $own), $result['checked'],
        'far-future clocks cannot indefinitely postpone either settled class');
    strictAssertTrue(strpos($log, 'chk-time=' . $foreignRow['time']) !== false
        && strpos($log, $foreign) !== false && strpos($log, $own) !== false,
        'the exact bad clock and affected hashes are visible');
    upAssertNoCustomWrites('the scheduler leaves the bad persisted clock untouched');

    $foreignRow['time'] = time() + 30;
    $ownRow['time'] = $foreignRow['time'];
    $near = upRunPass(array($foreignRow, $ownRow), $checked);
    strictAssertSame(array(), $near['checked'], 'small clock skew stays in the rest window');
});

upTest($suite, 'far-future clock warning survives cycles without flooding the log', function () {
    upLoadKinozalRegistration();
    strictWithStateDir('chk-future-clock', function () {
        $row = upKinozalRow(str_repeat('9', 40), 0, 5);
        $row['state'] = ruTrackerChecker::STE_NOT_NEED;
        $row['msg'] = ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . str_repeat('8', 40);
        $row['time'] = time() + ruTrackerChecker::MAX_LOCK_TIME + 3600;
        $log = testCapturedAppLog(function () use ($row) {
            upRunPass(array($row), $checked);
            upRunPass(array($row), $checked);
        });
        strictAssertSame(1, substr_count($log, 'has far-future chk-time=' . $row['time']),
            'the exact bad clock is visible and its repeat is suppressed');
        $notice = RuTrackerState::load('updatepass')['future_chk_time_notices'][$row['hash']] ?? null;
        strictAssertTrue(is_array($notice), 'the suppression evidence is durable state');
        strictAssertSame($row['time'], $notice['time'], 'the exact bad time is recorded');

        $row['time']++;
        $changed = testCapturedAppLog(function () use ($row) {
            upRunPass(array($row), $checked);
        });
        strictAssertSame(1, substr_count($changed, 'has far-future chk-time'),
            'a changed bad value is reported again');
    });
});

upTest($suite, 'future-clock daily reminder preserves forum corrections', function () {
    upLoadKinozalRegistration();
    strictWithStateDir('chk-future-reminder', function () {
        $hash = str_repeat('3', 40);
        $row = upKinozalRow($hash, 0, 5);
        $row['state'] = ruTrackerChecker::STE_NOT_NEED;
        $row['msg'] = ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . str_repeat('2', 40);
        $row['time'] = time() + ruTrackerChecker::MAX_LOCK_TIME + 3600;
        $corrections = array(str_repeat('1', 40) => array('topic' => 12, 'forum' => 34, 'at' => time()));
        RuTrackerState::save('updatepass', array(
            'forum_corrections' => $corrections,
            'future_chk_time_notices' => array($hash => array(
                'time' => $row['time'], 'logged_at' => time() - 86401)),
        ));
        $log = testCapturedAppLog(function () use ($row) {
            upRunPass(array($row), $checked);
        });
        strictAssertSame(1, substr_count($log, 'has far-future chk-time=' . $row['time']),
            'a stale exact notice emits a daily reminder');
        $stored = RuTrackerState::load('updatepass');
        strictAssertSame($corrections, $stored['forum_corrections'],
            'the notice update merges with existing forum work');
        strictAssertSame($row['time'], $stored['future_chk_time_notices'][$hash]['time'],
            'the exact bad clock remains identified');
        strictAssertTrue($stored['future_chk_time_notices'][$hash]['logged_at'] >= time() - 2,
            'the reminder clock was refreshed');
    });
});

upTest($suite, 'far-future warning latch survives a fresh CLI process', function () {
    strictWithStateDir('chk-future-child', function ($dir) {
        $root = testFindRepoRoot();
        $hash = str_repeat('7', 40);
        $future = time() + ruTrackerChecker::MAX_LOCK_TIME + 3600;
        $log = $dir . '/app.log';
        $script = $dir . '/probe.php';
        $code = '<?php' . "\n"
            . 'require_once(' . var_export($root . '/tests/plugins/rutracker_check/TestLib.php', true) . ');' . "\n"
            . 'eval(loadClassDefinition(' . var_export($root . '/plugins/rutracker_check/check.php', true)
            . ', "ruTrackerChecker"));' . "\n"
            . 'require_once(' . var_export($root . '/plugins/rutracker_check/updatepass.php', true) . ');' . "\n"
            . 'strictSetPrivateStatic("RuTrackerState", "dir", ' . var_export($dir, true) . ');' . "\n"
            . '$GLOBALS["log_file"] = ' . var_export($log, true) . ';' . "\n"
            . 'strictInvoke("RuTrackerUpdatePass", "reportFutureClocks", array(array('
            . var_export($hash, true) . ' => ' . var_export($future, true) . '), time()));' . "\n";
        file_put_contents($script, $code);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $output = array();
            exec(escapeshellarg(PHP_BINARY) . ' -c ' . escapeshellarg($root . '/tests/php-test.ini')
                . ' -f ' . escapeshellarg($script) . ' 2>&1', $output, $status);
            strictAssertSame(0, $status, 'fresh process ' . $attempt . ': ' . implode(' ', $output));
        }
        strictAssertSame(1, substr_count((string) file_get_contents($log), 'has far-future chk-time'),
            'the second CLI process reads the same durable warning latch');
    });
});

upTest($suite, 'corrupt future-clock notice store cannot silence or postpone a row', function () {
    upLoadKinozalRegistration();
    strictWithStateDir('chk-future-corrupt', function ($dir) {
        file_put_contents($dir . '/updatepass.json', '{broken');
        $hash = str_repeat('6', 40);
        $row = upKinozalRow($hash, 0, 5);
        $row['state'] = ruTrackerChecker::STE_NOT_NEED;
        $row['msg'] = ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . str_repeat('5', 40);
        $row['time'] = time() + ruTrackerChecker::MAX_LOCK_TIME + 3600;
        $log = testCapturedAppLog(function () use ($row, &$result, &$checked) {
            $result = upRunPass(array($row), $checked);
        });
        strictAssertSame(array($hash), $checked, 'corrupt diagnostic state cannot grant rest');
        strictAssertTrue(strpos($log, 'has far-future chk-time') !== false
            && strpos($log, 'notice was not saved: unreadable') !== false,
            'both bad clock and unsaved latch are visible with debug disabled');
        strictAssertSame('{broken', file_get_contents($dir . '/updatepass.json'),
            'a corrupt state document is not overwritten by one notice');
    });
});

upTest($suite, 'fallback bucket logs but cycle metrics remain debug gated', function () {
    require_once(testFindRepoRoot() . '/plugins/rutracker_check/trackers/nnmclub.php');
    $row = upParsedRow(str_repeat('4', 40), 'http://bt.searchtor.to/announce|1|0|5#', '',
        array('state' => ruTrackerChecker::STE_UPTODATE, 'time' => time()));
    $debugLog = upCapturedLog(function () use ($row, &$checked) {
        upRunPass(array($row), $checked);
    });
    strictAssertSame(array($row['hash']), $checked, 'anonymous foreign row is dispatched');
    strictAssertTrue(strpos($debugLog, '"bucket":"fallback"') !== false,
        'unknown comments still have a visible planning bucket');
    $quietLog = testCapturedAppLog(function () use ($row) {
        upRunPass(array($row), $checked);
    });
    strictAssertTrue(strpos($quietLog, 'update: metrics') === false,
        'routine aggregate metrics obey the shipped debug switch');
});

upTest($suite, 'a look-alike announce host cannot certify a foreign topic alive', function () {
    upLoadKinozalRegistration();
    $lookalike = str_repeat('P', 40);
    // Substring-matches the registry filter 'torrent4me\.com' and is not it.
    $row = upKinozalRow($lookalike, 0, 5, 'tr2.torrent4me.com.attacker.test');
    $row['time'] = time();

    $result = upRunPass(array($row), $checked);

    strictAssertSame(array($lookalike), $checked,
        'a host anyone can register does not get to stop the check');
    strictAssertSame(0, $result['uptodate'], 'and writes no free verdict');
});

// Ownership is decided by the comment everywhere else in this plugin --
// ruTrackerChecker::run() asks matching comment handlers in order and keeps
// going when one declines. The free pass must respect the eventual owner. A cross-seeded
// torrent carries another tracker's announce beside its own, and that
// tracker's counters say nothing about the topic this torrent was taken from.
upTest($suite, "a foreign handler's live announce does not answer for a torrent another handler owns", function () {
    upLoadKinozalRegistration();
    require_once(testFindRepoRoot() . '/plugins/rutracker_check/trackers/nnmclub.php');
    $crossSeed = str_repeat('Q', 40);
    $row = upParsedRow($crossSeed,
        "http://bt.nnmclub.to/ann?pk=x|1|0|0#http://tr2.torrent4me.com/ann?uk=x|1|0|5#",
        'http://nnmclub.to/forum/viewtopic.php?t=12345', array('time' => time()));

    $result = upRunPass(array($row), $checked);

    strictAssertSame(array($crossSeed), $checked,
        'the torrent reaches the handler its comment names: a Kinozal announce says nothing about an NNMClub topic');
    strictAssertSame(0, $result['uptodate'],
        'and no free verdict is written on the strength of the other tracker');
});

upTest($suite, 'a RuTracker topic whose own rows are disabled is not answered by a cross-seed announce', function () {
    upLoadKinozalRegistration();
    $topic = str_repeat('R', 40);
    // The RuTracker row is disabled, so hostOf() answers '' and the row takes
    // the generic path -- the same path a foreign torrent takes.
    $row = upParsedRow($topic,
        "http://bt.t-ru.org/ann?pk=x|0|0|0#http://tr2.torrent4me.com/ann?uk=x|1|0|5#",
        'http://rutracker.org/forum/viewtopic.php?t=12345', array('time' => time()));

    $result = upRunPass(array($row), $checked);

    strictAssertSame(array($topic), $checked,
        'the topic reaches the dispatcher without a free verdict from the Kinozal cross-seed');
    strictAssertSame(0, $result['uptodate'], 'and gets no free verdict from Kinozal');
});

upTest($suite, 'a live kinozal.guru announce can postpone a recent UPTODATE', function () {
    upLoadKinozalRegistration();
    $alive = str_repeat('A', 40);
    $row = upKinozalRow($alive, 0, 5, 'tracker.kinozal.guru');
    $row['time'] = time();
    $result = upRunPass(array($row), $checked);

    strictAssertSame(array(), $checked,
        'the authority list certifies a bounded rest for this host');
    strictAssertSame(0, $result['uptodate'], 'the announce does not write a final verdict');
    upAssertNoCustomWrites('rest is read-only');
});

// This fixture mirrors production order. Both the earlier undeclared owner
// and Kinozal's own topic pattern independently reject a free pass here;
// the conservative early-null branch has its own overlapping-owner case.
upTest($suite, "a RuTracker topic URL that mentions Kinozal is still RuTracker's to check", function () {
    upLoadKinozalRegistration();
    upWithRegistry(function ($saved) {
        strictSetPrivateStatic('ruTrackerChecker', 'TRACKERS', array('/rutracker\./' => array(
            'announceFilter' => '/rutracker\.|t-ru\.org/',
            'handler' => 'RuTrackerCheckImpl::download_torrent',
            'announceAuthority' => null,
        )) + $saved);

        $topic = str_repeat('U', 40);
        $row = upParsedRow($topic,
            "http://bt.t-ru.org/ann?pk=x|1|6|0#http://tr2.torrent4me.com/ann?uk=x|1|0|5#",
            'https://rutracker.org/forum/viewtopic.php?t=12345&source=kinozal.tv',
            array('time' => time()));

        $result = upRunPass(array($row), $checked);

        strictAssertSame(array($topic), $checked,
            'an unknown earlier owner and Kinozal topic rejection independently prevent a free pass');
        strictAssertSame(0, $result['uptodate'], 'and no free verdict is written');
    });
});

// The loose comment filter says who is ASKED first, not who owns the torrent:
// run() moves on when the handler it asked declines, and Kinozal declines any
// comment that is not its own details.php URL. A handler that opts into the
// free pass therefore also states the exact test it applies to a comment, and
// the scheduler grants the pass only when that test accepts -- so a comment
// that merely mentions Kinozal, whatever else it is, earns Kinozal nothing.
upTest($suite, "an NNMClub topic URL that mentions Kinozal is NNMClub's to check", function () {
    upLoadKinozalRegistration();
    require_once(testFindRepoRoot() . '/plugins/rutracker_check/trackers/nnmclub.php');
    $order = array_keys(strictGetPrivateStatic('ruTrackerChecker', 'TRACKERS'));
    $kinozalAt = array_search('/kinozal\\./', $order, true);
    $nnmAt = array_search('/(nnm-club|nnmclub)\\./', $order, true);
    strictAssertTrue(($kinozalAt !== false) && ($nnmAt !== false) && ($kinozalAt < $nnmAt),
        'precondition: both handlers are registered and Kinozal comes first, as check.php registers them');
    $topic = str_repeat('Y', 40);
    $row = upParsedRow($topic,
        "http://bt.nnmclub.to/ann?pk=x|1|6|0#http://tr2.torrent4me.com/ann?uk=x|1|0|5#",
        'https://nnmclub.to/forum/viewtopic.php?t=12345&source=kinozal.tv',
        array('time' => time()));

    $result = upRunPass(array($row), $checked);

    strictAssertSame(array($topic), $checked,
        "Kinozal's filter matches first but Kinozal would decline this URL, so the torrent goes to the dispatcher");
    strictAssertSame(0, $result['uptodate'], 'and the live Kinozal cross-seed announce buys nothing');
});

upTest($suite, 'a comment that only mentions Kinozal in passing earns no free pass', function () {
    upLoadKinozalRegistration();
    $topic = str_repeat('Z', 40);
    $row = upKinozalRow($topic, 0, 5);
    $row['comment'] = 'source: kinozal.tv, see the forum thread';
    $row['time'] = time();

    $result = upRunPass(array($row), $checked);

    strictAssertSame(array($topic), $checked, 'nothing owns this comment, so the handler is asked as before');
    strictAssertSame(0, $result['uptodate'], 'and nothing is written for free');
});

// The opt-in is two declarations or none: an authority list alone would put
// the scheduler back to guessing ownership from the loose filter.
upTest($suite, 'an announce authority declared without a topic test is not honoured', function () {
    upWithRegistry(function ($saved) {
        ruTrackerChecker::registerTracker('/synthetic-tracker\\./', '/synthetic-tracker\\.example/',
            'SyntheticCheckImpl::download_torrent', array('tr.synthetic-tracker.example'));
        $topic = str_repeat('S', 40);
        $row = upParsedRow($topic, 'http://tr.synthetic-tracker.example/ann?uk=x|1|0|5#',
            'http://synthetic-tracker.example/topic/1', array('time' => time()));

        $result = upRunPass(array($row), $checked);

        strictAssertSame(array($topic), $checked, 'half an opt-in is no opt-in: the handler is asked');
        strictAssertSame(0, $result['uptodate'], 'and no free verdict is written');
    });
});

// Through the production comment reader, not a synthetic $row['comment']: the
// cycle multicall carries no comment, so what the gate actually trusts in
// production is the session copy's comment as sessionComment() reads it.
upTest($suite, 'foreign rest reads the owner from the session copy when the row carries no comment', function () {
    upLoadKinozalRegistration();
    // The production Torrent class, the way sessionComment() will read the
    // copy: it includes a helper by a path relative to php/, so it is loaded
    // from there, as the F-01 production case below does.
    $previous = getcwd(); chdir(testFindRepoRoot() . '/php');
    try { require_once(testFindRepoRoot() . '/php/Torrent.php'); } finally { chdir($previous); }
    strictWithStateDir('chk-updatepass-gate-session', function ($tmp) {
        $alive = str_repeat('A', 40);
        $encode = new ReflectionMethod('Torrent', 'encode');
        if (PHP_VERSION_ID < 80100) $encode->setAccessible(true);
        $raw = $encode->invoke(null, array(
            'announce' => 'http://tr2.torrent4me.com/ann?uk=x',
            'comment' => 'http://kinozal.tv/details.php?id=12345',
            'info' => array('length' => 1, 'name' => 'gate.bin', 'piece length' => 16384, 'pieces' => str_repeat("\0", 20)),
        ));
        rTorrentSettings::get()->session = $tmp . '/';
        file_put_contents($tmp . '/' . $alive . '.torrent', $raw);
        $row = upKinozalRow($alive, 0, 5);
        $row['time'] = time();
        unset($row['comment']);

        $result = upRunPass(array($row), $checked);

        strictAssertSame(array(), $checked, 'the session copy names Kinozal, so recent UPTODATE rests');
        strictAssertSame(0, $result['uptodate'], 'the scheduler writes no verdict');
        upAssertNoCustomWrites('the bounded rest keeps the existing checker result');
    });
});

upTest($suite, 'missing comment with foreign and live RuTracker rows cannot take RuTracker free pass', function () {
    upLoadKinozalRegistration();
    strictWithStateDir('chk-updatepass-mixed-nosession', function ($tmp) {
        $hash = str_repeat('W', 40);
        rTorrentSettings::get()->session = $tmp . '/';
        $row = upParsedRow($hash,
            'http://tr2.torrent4me.com/ann?pk=x|1|0|0#'
            . 'http://bt.t-ru.org/ann?pk=x|1|0|5#', '');
        unset($row['comment']);

        $result = upRunPass(array($row), $checked);
        strictAssertSame(array($hash), $checked,
            'unknown ownership with a foreign announce must reach dispatcher');
        strictAssertSame(0, $result['uptodate'], 'RuTracker announce certifies no unknown owner');
    });
});

upTest($suite, 'an empty comment with a disabled foreign row can use its live RuTracker announce', function () {
    upLoadKinozalRegistration();
    $hash = str_repeat('A', 40);
    $row = upParsedRow($hash,
        'http://bt.t-ru.org/ann?pk=x|1|0|5#'
        . 'http://tr2.torrent4me.com/ann?uk=x|0|0|5#', '');

    $result = upRunPass(array($row), $checked);

    strictAssertSame(array(), $checked, 'the disabled cross-seed row cannot claim the torrent');
    strictAssertSame(1, $result['uptodate'], 'the live RuTracker row is enough for a free verdict');
});

upTest($suite, 'an empty comment with an enabled foreign row cannot use RuTracker fast path', function () {
    upLoadKinozalRegistration();
    $hash = str_repeat('Y', 40);
    $row = upParsedRow($hash,
        'http://bt.t-ru.org/ann?pk=x|1|0|5#'
        . 'http://tr2.torrent4me.com/ann?uk=x|1|0|5#', '');

    $result = upRunPass(array($row), $checked);

    strictAssertSame(array($hash), $checked,
        'the unknown owner is dispatched despite the live RuTracker row');
    strictAssertSame(0, $result['uptodate'], 'a cross-seed announce cannot certify the owner');
    upAssertNoCustomWrites('the ambiguous row receives no free verdict');
});

upTest($suite, 'a RuTracker comment keeps its own live pass despite an enabled foreign cross-seed', function () {
    upLoadKinozalRegistration();
    $hash = str_repeat('A', 40);
    $row = upParsedRow($hash,
        'http://bt.t-ru.org/ann?pk=x|1|0|5#'
        . 'http://tr2.torrent4me.com/ann?uk=x|1|0|5#',
        'http://rutracker.org/forum/viewtopic.php?t=12345');

    $result = upRunPass(array($row), $checked);

    strictAssertSame(array(), $checked, 'a foreign cross-seed does not override the RuTracker comment');
    strictAssertSame(1, $result['uptodate'], 'its own live announce writes the free verdict');
});

upTest($suite, 'a row whose session copy cannot be read gets no free pass', function () {
    upLoadKinozalRegistration();
    strictWithStateDir('chk-updatepass-gate-nosession', function ($tmp) {
        $orphan = str_repeat('W', 40);
        rTorrentSettings::get()->session = $tmp . '/';   // exists, holds no copy of this hash
        $row = upKinozalRow($orphan, 0, 5);
        $row['time'] = time();
        unset($row['comment']);

        $result = upRunPass(array($row), $checked);

        strictAssertSame(array($orphan), $checked, 'no owner can be told, so the handler is asked as before');
        strictAssertSame(0, $result['uptodate'], 'and nothing is written for free');
    });
});

// The RuTracker branch puts its free 'alive' path ABOVE its rest gate, on the
// grounds that a succeeding announce on RuTracker is proof a settled verdict
// was wrong. The generic branch does not copy that: its rest gate covers
// 'superseded', while other terminal verdicts still dispatch. This plugin
// writes 'superseded' when it finds the successor already in the client and not its own
// to touch, and whether a foreign tracker stops serving a superseded infohash
// has not been measured. Flipping the
// predecessor back to UPTODATE on an announce that may simply still be
// answered would hand it to the handler again, which would replace it again.
upTest($suite, 'a superseded foreign row rests even while its announce is alive', function () {
    upLoadKinozalRegistration();
    $superseded = str_repeat('T', 40);
    $row = upKinozalRow($superseded, 0, 5);
    $row['state'] = ruTrackerChecker::STE_NOT_NEED;
    $row['msg'] = ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . str_repeat('B', 40);
    $row['time'] = time();

    // Both free-verdict write shapes are answered so an accidental write is visible.
    $result = upRunPass(array($row), $checked);

    strictAssertSame(array(), $checked, 'a superseded predecessor is not re-checked hourly');
    strictAssertSame(0, $result['uptodate'],
        'and its live announce does not flip it back: the rest gate stands ahead of the free pass here');
    upAssertNoCustomWrites('nothing at all is written to a resting row');
});

// And once the rest is over the row goes to its HANDLER, not to the free
// pass: 'superseded' names a successor the plugin FOUND already in the client
// -- the new hash present with no replacement marker of its own, check.php's
// createTorrent() -- which is stronger evidence than an announce whose meaning
// for a superseded infohash was never measured. The base scheduler re-checked
// such a row after the rest;
// writing UPTODATE and blanking the successor pointer instead would be a
// regression, not a saving.
upTest($suite, 'a superseded foreign row whose rest is over is re-checked by its handler, not answered for free', function () {
    upLoadKinozalRegistration();
    $superseded = str_repeat('X', 40);
    $row = upKinozalRow($superseded, 0, 5);
    $row['state'] = ruTrackerChecker::STE_NOT_NEED;
    $row['msg'] = ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . str_repeat('B', 40);
    $row['time'] = time() - RuTrackerUpdatePass::SETTLED_RECHECK - 1;

    $result = upRunPass(array($row), $checked);

    strictAssertSame(array($superseded), $checked, 'the handler is asked, as it was before the gate existed');
    strictAssertSame(0, $result['uptodate'], 'no free verdict');
    upAssertNoCustomWrites('and the successor pointer in chk-msg is left untouched');
});

upTest($suite, 'F-01: foreign authoritative comment with RuTracker cross-seed announce is dispatched to foreign handler', function () {
    $kinozalMixed = str_repeat('K', 40);
    $nnmclubMixed = str_repeat('M', 40);
    $rutracker = str_repeat('A', 40);

    // Kinozal torrent with a RuTracker announce row that is 'alive' (0 failed).
    // Its OWN row carries no signal yet, deliberately: this case is about
    // ownership -- the comment decides which handler a mixed-tracker torrent
    // belongs to -- and a Kinozal row that was also announcing successfully
    // would be answered by the announce gate instead, which is a different
    // rule with its own cases above. Loaded explicitly so that stays true
    // whatever else has registered by the time this runs.
    upLoadKinozalRegistration();
    $kinozalTrackers = "http://tr2.torrent4me.com/ann?pk=x|1|0|0#http://bt.t-ru.org/ann?pk=x|1|0|5#";
    // NNMClub torrent with a RuTracker announce row that is in transport error (6 failed)
    $nnmclubTrackers = "http://bt.nnmclub.to/ann?pk=x|1|0|5#http://bt.t-ru.org/ann?pk=x|1|6|0#";

    $rows = array(
        upParsedRow($kinozalMixed, $kinozalTrackers, 'http://kinozal.tv/details.php?id=12345'),
        upParsedRow($nnmclubMixed, $nnmclubTrackers, 'http://nnmclub.to/forum/viewtopic.php?t=67890',
            array('message' => 'Tracker: [Could not resolve hostname]')),
        upParsedRow($rutracker, "http://bt.t-ru.org/ann?pk=x|1|0|5#",
            'http://rutracker.org/forum/viewtopic.php?t=11111'),
    );

    $result = upRunPass($rows, $checked);

    strictAssertSame(array($kinozalMixed, $nnmclubMixed), $result['checked'],
        'both mixed-tracker foreign-comment torrents are dispatched to checker');
    strictAssertSame(array($kinozalMixed, $nnmclubMixed), $checked, 'checker received both foreign-comment hashes');
    strictAssertSame(1, $result['uptodate'], 'only the genuine RuTracker row took the alive fast path');
});

upTest($suite, 'F-01: production scheduler rows resolve foreign ownership from the session torrent', function () {
    $repo = testFindRepoRoot();
    $code = '$repo=' . var_export($repo, true) . ';'
        . 'require $repo."/tests/plugins/rutracker_check/TestLib.php";'
        . '$previous=getcwd();chdir($repo."/php");require_once $repo."/php/Torrent.php";chdir($previous);'
        . 'class UpdatePassSessionTorrentEncoder extends Torrent {'
        . 'public static function raw($value){return self::encode($value);}}'
        . 'eval(loadClassDefinition($repo."/plugins/rutracker_check/check.php","ruTrackerChecker"));'
        . 'foreach(array("rutracker","anidub","kinozal","nnmclub","tapocheknet","tfile","toloka") as $tracker)'
        . '{require_once $repo."/plugins/rutracker_check/trackers/".$tracker.".php";}'
        . 'require_once $repo."/plugins/rutracker_check/updatepass.php";'
        . 'strictWithStateDir("chk-updatepass-session",function($tmp){'
        . '$hash=str_repeat("B",40);$kinozal="http://tr2.torrent4me.com/ann?pk=x";'
        . '$rutracker="http://bt.t-ru.org/ann?pk=x";'
        . '$raw=UpdatePassSessionTorrentEncoder::raw(array('
        . '"announce"=>$kinozal,"announce-list"=>array(array($kinozal),array($rutracker)),'
        . '"comment"=>"http://kinozal.tv/details.php?id=12345",'
        . '"info"=>array("length"=>1,"name"=>"mixed-owner.bin","piece length"=>16384,'
        . '"pieces"=>str_repeat("\\0",20))));'
        . 'rTorrentSettings::get()->session=$tmp."/";file_put_contents($tmp."/".$hash.".torrent",$raw);'
        . '$torrent=new Torrent($tmp."/".$hash.".torrent");'
        . 'strictAssertSame(false,$torrent->errors(),"the session torrent is readable by production Torrent");'
        . 'strictAssertSame(7,count(ruTrackerChecker::supportedTrackers()),"all production tracker registrations are loaded");'
        // The Kinozal row carries no announce signal yet (0 failed, 0 success)
        // on purpose. This case is about OWNERSHIP -- a torrent announcing to
        // both trackers belongs to the one its comment names -- and a Kinozal
        // row that was also announcing successfully would be answered by the
        // announce gate instead, which is a different rule and has its own
        // cases above. The RuTracker row stays alive: that is the fast path
        // this torrent must not be allowed to take.
        . '$values=array($hash,"3","100","","","","",'
        . '$kinozal."|1|0|0#".$rutracker."|1|0|5#","local-".$hash);'
        . '$rows=RuTrackerUpdatePass::parseMulticall($values);'
        . 'strictAssertSame(1,count($rows),"one actual nine-field scheduler row is parsed");'
        . 'strictAssertTrue(!array_key_exists("comment",$rows[0]),"the scheduler row has no synthetic comment field");'
        . '$checked=array();strictSetPrivateStatic("RuTrackerUpdatePass","checker",'
        . 'function($seen)use(&$checked){$checked[]=$seen;});'
        . '$GLOBALS["rutrackerFuseShare"]=0.2;$GLOBALS["rutrackerFuseFloor"]=3;'
        . 'rXMLRPCRequest::reset();'
        . 'rXMLRPCRequest::queue("branch",true,false,array("RUT_ATOMIC_ACTED"));'
        . 'rXMLRPCRequest::queue("d.multicall",true,false,array($hash,"3","100","","","local-".$hash));'
        . '$result=RuTrackerUpdatePass::run($rows);'
        . 'strictAssertSame(array($hash),$result["checked"],'
        . '"the production session-file owner bypasses the RuTracker alive path");'
        . 'strictAssertSame(array($hash),$checked,"the foreign owner is dispatched exactly once");'
        . '});echo "production session fallback dispatched foreign owner\\n";';

    $output = array();
    $status = 0;
    exec(escapeshellarg(PHP_BINARY).' -d display_errors=1 -r '.escapeshellarg($code).' 2>&1', $output, $status);
    strictAssertSame(0, $status,
        'the production registration/session fallback scheduler route passes: '.implode("\n", $output));
    strictAssertTrue(in_array('production session fallback dispatched foreign owner', $output, true),
        'the subprocess reached the real session-file dispatch assertion');
});

upTest($suite, 'an ignored label still short-circuits a foreign-tracker torrent', function () {
    $GLOBALS['ignoreLabels'] = array('tv-sonarr');
    try {
        $rows = RuTrackerUpdatePass::parseMulticall(
            upRow(str_repeat('C', 40), 0, 'tr2.torrent4me.com', '4', '', 'tv-sonarr'));
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker',
            function ($hash) { throw new RuntimeException('an ignored row must never reach the checker'); });
        rXMLRPCRequest::reset();
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

        upQueueProjection($rows);
        $result = RuTrackerUpdatePass::run($rows);

        strictAssertSame(array(), $result['checked'], 'the ignore list outranks the foreign-tracker dispatch');
        $writes = upGuardedWrites();
        strictAssertSame(1, count($writes), 'one guarded ignored verdict');
        strictAssertSame(str_repeat('C', 40), $writes[0]['commands'][0]->params[0], 'foreign torrent target');
        upAssertGuardedField($writes[0], 'chk-state', ruTrackerChecker::STE_IGNORED,
            'written IGNORED like every other ignored row');
    } finally {
        unset($GLOBALS['ignoreLabels']);
    }
});

// sweepReplacements: the recovery pass for a replacement transaction that
// died between the commit (the predecessor erased) and the activation. Such
// a row is invisible to everything else in the plugin -- it is stopped and
// closed, so it is not in the "seeding" view the cycle scans, and its old
// torrent is gone, so no check will ever reach createTorrent()'s adoption
// path again. The marker and the record it left behind are the only handle.
//
// The sweep's whole safety argument is that it acts on run state ONLY when a
// record this plugin wrote itself decodes AND the recorded predecessor is
// provably gone. Everything else is left exactly as found.

// Rows of (hash, chk-replacement, chk-replaces[, chk-replacing, state,
// is_open, chk-state, chk-time, chk-meta-new, chk-reuse]). Most rows need only the first
// columns; sweepScan fills the rest with empty values.
function sweepFixtureMarker($marker)
{
    // Historical fixtures called genuine plugin generations nonce/nonce2/etc.
    // Turn only those aliases into the real 32-hex grammar. Deliberately leave
    // every other string untouched so non-plugin-marker tests stay hostile.
    return is_string($marker) && strpos($marker, 'nonce') === 0 ? md5($marker) : $marker;
}

function sweepScan($rows)
{
    $flat = array();
    foreach ($rows as $row) {
        $row = array_values($row);
        while (count($row) < RuTrackerUpdatePass::SWEEP_COLUMNS) $row[] = '';
		$row[1] = sweepFixtureMarker($row[1]);
        foreach ($row as $cell) $flat[] = $cell;
    }
    rXMLRPCRequest::queue('d.multicall', true, false, $flat);
}

// state, is_open, chunks_hashed, completed_bytes, complete, message, chk-stime
// The last two columns are the marker and the record, RE-READ at the moment of
// acting: everything the sweep does from here is irreversible, and the values
// it was handed came from a fleet scan several round trips ago. They default
// to the shape sweepScan() uses, so a test only names them when it is about
// the row changing under the sweep.
function sweepDetail($state, $open, $hashed = 0, $bytes = 0, $complete = 0, $message = '', $stime = '0',
                     $marker = 'nonce', $record = null, $reuse = '')
{
    if ($record === null) $record = str_repeat('B', 40) . '-started-1000';
	$marker = sweepFixtureMarker($marker);
    rXMLRPCRequest::queue(
        array('d.get_state', 'd.is_open', 'd.get_chunks_hashed', 'd.get_completed_bytes', 'd.get_complete',
            'd.get_message', 'd.get_custom', 'd.get_custom', 'd.get_custom'),
        true, false, array($state, $open, $hashed, $bytes, $complete, $message, $stime,
            $marker, $record));
    sweepReuseReply($marker, $record, $reuse, $reuse !== null);
}

// The record-less branch writes nothing at all -- its only observable effect
// is a debug line -- so reading the line back is the only way to prove it
// still fires. ruTrackerChecker::logDebug() goes through the real
// FileUtil::toLog(), which appends to $log_file when debugging is on.
function upCapturedLog($body)
{
    return testCapturedAppLog($body, true);
}

// Which of the two irreversible outcomes the branch carries: runState() puts
// d.open (and d.start) in its true body, clearCustoms() only ever puts
// d.set_custom there. Counting branch requests alone cannot tell "the
// replacement was activated" from "its keys were retired and its run state
// left alone", which is exactly the difference this guard decides.
function sweepBranchOpens($hash)
{
    $requests = sweepBranchRequestsForHash($hash);
    if (!count($requests)) return null;
    return strpos((string) $requests[0]['commands'][0]->params[2], 'd.open') !== false;
}

function sweepBranchRequestsForHash($hash)
{
    return array_values(array_filter(rXMLRPCRequest::requestsFor('branch'), function ($request) use ($hash) {
        return isset($request['commands'][0]->params[0])
            && $request['commands'][0]->params[0] === $hash;
    }));
}

function sweepAssertNoStandaloneOwnershipMutation($message)
{
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.erase')), $message . ': no standalone erase');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open')), $message . ': no standalone open');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')), $message . ': no standalone open/start');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom')),
        $message . ': no standalone paired custom write');
}

function sweepReuseReply($marker, $record, $reuse, $available = true)
{
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom'),
        $available, false, array(sweepFixtureMarker($marker), $record, $reuse));
}

function sweepAssertReuseClearOnly($hash, $marker, $message)
{
    $branches = sweepBranchRequestsForHash($hash);
    strictAssertSame(1, count($branches), $message . ': one guarded ownership clear');
    $command = $branches[0]['commands'][0];
    strictAssertTrue(strpos($command->params[1], 'd.get_custom=chk-reuse,cat=' . $marker) !== false,
        $message . ': the reuse discriminator is checked at the mutation boundary');
    strictAssertTrue(strpos($command->params[1] . $command->params[2], $marker) !== false,
        $message . ': the exact reuse generation is retained in the conditional command');
    foreach (array('d.open', 'd.start', 'd.stop', 'd.close', 'd.erase') as $mutation)
        strictAssertTrue(strpos($command->params[2], $mutation) === false,
            $message . ': NEW run state is never changed by ' . $mutation);
}

upTest($suite, 'replacement sweep logs only a confirmed completed transaction', function () {
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $marker = sweepFixtureMarker('nonce');
    foreach (array(
        'new activation' => array('started', 0, 0, 0, '', false, ERASEDATA_CLEANUP_NONE,
            RuTrackerAtomicOwnership::SENTINEL_ACTED, true),
        'already running' => array('started', 1, 1, 0, '', false, ERASEDATA_CLEANUP_READY,
            RuTrackerAtomicOwnership::SENTINEL_CLEARED, true),
        'inherited stop' => array('stopped', 0, 0, 0, '', false, ERASEDATA_CLEANUP_NONE,
            RuTrackerAtomicOwnership::SENTINEL_CLEARED, true),
        'later user stop' => array('started', 0, 0, 100, '', false, ERASEDATA_CLEANUP_NONE,
            RuTrackerAtomicOwnership::SENTINEL_CLEARED, true),
        'existing successor' => array('started', 1, 1, 0, $marker, false, ERASEDATA_CLEANUP_NONE,
            RuTrackerAtomicOwnership::SENTINEL_CLEARED, true),
        'lost activation' => array('started', 0, 0, 0, '', false, ERASEDATA_CLEANUP_NONE,
            null, false),
        'refused clear' => array('stopped', 0, 0, 0, '', false, ERASEDATA_CLEANUP_NONE,
            RuTrackerAtomicOwnership::SENTINEL_SKIPPED, false),
        'refused live clear' => array('started', 1, 1, 0, '', false, ERASEDATA_CLEANUP_NONE,
            RuTrackerAtomicOwnership::SENTINEL_SKIPPED, false),
        'refused later stop clear' => array('started', 0, 0, 100, '', false, ERASEDATA_CLEANUP_NONE,
            RuTrackerAtomicOwnership::SENTINEL_SKIPPED, false),
        'unconfirmed activation' => array('started', 0, 0, 0, '', false, ERASEDATA_CLEANUP_NONE,
            RuTrackerAtomicOwnership::SENTINEL_UNCONFIRMED, false),
        'lost reuse clear' => array('started', 1, 1, 0, $marker, false, ERASEDATA_CLEANUP_NONE,
            null, false),
        'unknown OLD presence' => array('started', 0, 0, 0, '', null, ERASEDATA_CLEANUP_NONE,
            RuTrackerAtomicOwnership::SENTINEL_ACTED, false),
        'cleanup pending' => array('started', 0, 0, 0, '', false, ERASEDATA_CLEANUP_RETRY,
            RuTrackerAtomicOwnership::SENTINEL_ACTED, false),
        'live successor before commit' => array('started', 1, 1, 0, '', true, ERASEDATA_CLEANUP_NONE,
            RuTrackerAtomicOwnership::SENTINEL_CLEARED, false),
    ) as $label => $case) {
        list($run, $state, $open, $bytes, $reuse, $oldPresent, $cleanup, $reply, $completed) = $case;
        rXMLRPCRequest::reset();
        UpdatePassErasedataFake::reset();
        $record = $old . '-' . $run . '-1000';
        sweepScan(array(array($hash, $marker, $record)));
        sweepDetail($state, $open, 0, $bytes, 0, '', '1000', $marker, $record, $reuse);
        rXMLRPCRequest::queue('d.hash', $oldPresent !== null, $oldPresent === false,
            $oldPresent ? array($old) : array());
        UpdatePassErasedataFake::$recoverResults = array($cleanup);
        rXMLRPCRequest::queue('branch', $reply !== null, false, $reply === null ? array() : array($reply));
        $log = testCapturedAppLog(function () {
            RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);
        });
        strictAssertSame($completed ? 1 : 0, substr_count($log, 'replacement complete '),
            $label . ': only a confirmed final ownership transition completes the replacement');
        strictAssertSame($cleanup === ERASEDATA_CLEANUP_RETRY || $oldPresent === null ? 0 : 1,
            count(rXMLRPCRequest::requestsFor('branch')),
            $label . ': the fixture reaches the intended final transition unless an earlier guard retains it');
        if ($completed)
            strictAssertTrue(strpos($log, 'old='.$old.' new='.$hash.' successor='.
                ($reuse === '' ? 'loaded' : 'reused')) !== false,
                $label . ': the log identifies the completed replacement without payload paths');
    }
});

upTest($suite, 'reused successor after commit keeps its current run state', function () {
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $marker = sweepFixtureMarker('nonce');
    foreach (array(array(0, 0), array(0, 1), array(1, 1)) as $state) {
        rXMLRPCRequest::reset();
        UpdatePassErasedataFake::reset();
        $record = $old . '-started-1000';
        sweepScan(array(array($hash, $marker, $record)));
        sweepDetail($state[0], $state[1], 0, 0, 0, '', '1000', $marker, $record, $marker);
        rXMLRPCRequest::queue('d.hash', true, true, array());
        UpdatePassErasedataFake::$recoverResults = array(ERASEDATA_CLEANUP_READY);
        rXMLRPCRequest::queue('branch', true, false, function () use ($hash) {
            UpdatePassErasedataFake::$events[] = 'clear:' . $hash;
            return array(RuTrackerAtomicOwnership::SENTINEL_CLEARED);
        });

        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

        strictAssertSame(array('recover:' . $old, 'kick:' . $old, 'clear:' . $hash),
            UpdatePassErasedataFake::$events, 'committed cleanup precedes reuse ownership retirement');
        sweepAssertReuseClearOnly($hash, $marker, 'committed reuse');
        strictAssertSame(0, count(sweepBranchRequestsForHash($old)), 'an absent OLD is never revived');
    }
});

upTest($suite, 'reused live successor before commit restores OLD before releasing NEW ownership', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $marker = sweepFixtureMarker('nonce');
    $record = $old . '-started-1000';
    sweepScan(array(array($hash, $marker, $record)));
    sweepDetail(1, 1, 100, 500, 1, '', '1000', $marker, $record, $marker);
    rXMLRPCRequest::queue('d.hash', true, false, array($old));
    UpdatePassErasedataFake::$cancelResults = array(ERASEDATA_CLEANUP_READY);
    rXMLRPCRequest::queue('branch', true, false, function () use ($old) {
        UpdatePassErasedataFake::$events[] = 'restore:' . $old;
        return array(RuTrackerAtomicOwnership::SENTINEL_REVIVED);
    });
    rXMLRPCRequest::queue('branch', true, false, function () use ($hash) {
        UpdatePassErasedataFake::$events[] = 'release:' . $hash;
        return array(RuTrackerAtomicOwnership::SENTINEL_CLEARED);
    });

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(array('cancel:' . $old, 'restore:' . $old, 'release:' . $hash),
        UpdatePassErasedataFake::$events, 'NEW already running does not prove that OLD was retired');
    strictAssertSame(1, count(sweepBranchRequestsForHash($old)), 'the interrupted OLD stop is recovered once');
    sweepAssertReuseClearOnly($hash, $marker, 'precommit reuse');
});

upTest($suite, 'reused successor recovery respects a spent OLD revival and subsequent Stop', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $marker = sweepFixtureMarker('nonce');
    $record = $old . '-started-1000';
    sweepScan(array(array($hash, $marker, $record)));
    sweepDetail(1, 1, 100, 500, 1, '', '1000', $marker, $record, $marker);
    rXMLRPCRequest::queue('d.hash', true, false, array($old));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_SPENT));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_CLEARED));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_CLEARED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(2, count(sweepBranchRequestsForHash($old)),
        'spent revival is followed only by the guarded OLD recovery-key clear');
    $oldBranches = sweepBranchRequestsForHash($old);
    strictAssertTrue(strpos($oldBranches[1]['commands'][0]->params[2], 'd.start') === false,
        'a later user Stop is not undone');
    sweepAssertReuseClearOnly($hash, $marker, 'spent OLD revival');
    sweepAssertNoStandaloneOwnershipMutation('reuse after user Stop');
});

upTest($suite, 'unknown or foreign reuse discriminator retains both recovery generations', function () {
    foreach (array('different nonce' => str_repeat('f', 32), 'malformed value' => 'yes',
        'unavailable read' => null) as $label => $reuse) {
        rXMLRPCRequest::reset();
        UpdatePassErasedataFake::reset();
        $hash = str_repeat('A', 40);
        $old = str_repeat('B', 40);
        $marker = sweepFixtureMarker('nonce');
        $record = $old . '-started-1000';
        sweepScan(array(array($hash, $marker, $record)));
        sweepDetail(0, 0, 0, 0, 0, '', '1000', $marker, $record, $reuse);
        rXMLRPCRequest::queue('d.hash', true, true, array());
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

        strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'), $label . ': no mutation is authorized');
        strictAssertSame(array(), UpdatePassErasedataFake::$events, $label . ': cleanup is also retained');
    }
});

upTest($suite, 'lost reused ownership-clear reply never falls back to NEW activation or erase', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $marker = sweepFixtureMarker('nonce');
    $record = $old . '-started-1000';
    sweepScan(array(array($hash, $marker, $record)));
    sweepDetail(0, 0, 0, 0, 0, '', '1000', $marker, $record, $marker);
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', false, false, array());

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    sweepAssertReuseClearOnly($hash, $marker, 'lost clear reply');
    sweepAssertNoStandaloneOwnershipMutation('lost reused clear reply');
});

upTest($suite, 'reused successor rollback preserves NEW state when OLD was already stopped', function () {
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $marker = sweepFixtureMarker('nonce');
    $record = $old . '-stopped-1000';
    foreach (array(array(0, 0), array(0, 1), array(1, 1)) as $state) {
        rXMLRPCRequest::reset();
        UpdatePassErasedataFake::reset();
        sweepScan(array(array($hash, $marker, $record)));
        sweepDetail($state[0], $state[1], 100, 500, 1, '', '1000', $marker, $record, $marker);
        rXMLRPCRequest::queue('d.hash', true, false, array($old));
        rXMLRPCRequest::queue(array('d.get_state', 'd.is_open', 'd.get_custom'), true, false,
            array(0, 0, $hash . '-stopped-1000'));
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_CLEARED));
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_CLEARED));

        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

        strictAssertSame(array('cancel:' . $old), UpdatePassErasedataFake::$events,
            'prepared cleanup is cancelled even when neither torrent needs revival');
        strictAssertSame(false, sweepBranchOpens($old), 'OLD stopped policy is preserved');
        sweepAssertReuseClearOnly($hash, $marker, 'stopped OLD policy');
    }
});

upTest($suite, 'unconfirmed or lost OLD revival retains reused NEW ownership', function () {
    foreach (array('unconfirmed' => true, 'lost reply' => false) as $label => $available) {
        rXMLRPCRequest::reset();
        UpdatePassErasedataFake::reset();
        $hash = str_repeat('A', 40);
        $old = str_repeat('B', 40);
        $marker = sweepFixtureMarker('nonce');
        $record = $old . '-started-1000';
        sweepScan(array(array($hash, $marker, $record)));
        sweepDetail(1, 1, 100, 500, 1, '', '1000', $marker, $record, $marker);
        rXMLRPCRequest::queue('d.hash', true, false, array($old));
        rXMLRPCRequest::queue('branch', $available, false, array(RuTrackerAtomicOwnership::SENTINEL_UNCONFIRMED));

        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

        strictAssertSame(1, count(sweepBranchRequestsForHash($old)), $label . ': one guarded revival attempt');
        strictAssertSame(0, count(sweepBranchRequestsForHash($hash)), $label . ': NEW remains owned for recovery');
        sweepAssertNoStandaloneOwnershipMutation($label);
    }
});

upTest($suite, 'reused successor retains ownership when cleanup or OLD presence is unknown', function () {
    foreach (array(true, false, null) as $oldExists) {
        rXMLRPCRequest::reset();
        UpdatePassErasedataFake::reset();
        $hash = str_repeat('A', 40);
        $old = str_repeat('B', 40);
        $marker = sweepFixtureMarker('nonce');
        $record = $old . '-started-1000';
        sweepScan(array(array($hash, $marker, $record)));
        sweepDetail(1, 1, 100, 500, 1, '', '1000', $marker, $record, $marker);
        rXMLRPCRequest::queue('d.hash', $oldExists !== null, $oldExists === false,
            $oldExists ? array($old) : array());
        UpdatePassErasedataFake::$cancelResults = array(ERASEDATA_CLEANUP_RETRY);
        UpdatePassErasedataFake::$recoverResults = array(ERASEDATA_CLEANUP_RETRY);

        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

        strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'),
            'unknown cleanup or presence cannot release recovery or change either torrent');
        strictAssertSame($oldExists === null ? array() : array(($oldExists ? 'cancel:' : 'recover:') . $old),
            UpdatePassErasedataFake::$events, 'only a known OLD presence selects the cleanup operation');
    }
});

upTest($suite, 'reused successor recovery handles either fleet row order without discarding NEW', function () {
    foreach (array(true, false) as $oldFirst) {
        rXMLRPCRequest::reset();
        UpdatePassErasedataFake::reset();
        $hash = str_repeat('A', 40);
        $old = str_repeat('B', 40);
        $marker = sweepFixtureMarker('nonce');
        $record = $old . '-started-1000';
        $replacing = $hash . '-started-1000';
        $rows = array(array($old, '', '', $replacing), array($hash, $marker, $record));
        sweepScan($oldFirst ? $rows : array_reverse($rows));
        rXMLRPCRequest::queue(array('d.get_custom', 'd.get_state', 'd.is_open'), true, false,
            array($oldFirst ? $replacing : '', $oldFirst ? 0 : 1, $oldFirst ? 0 : 1));
        if ($oldFirst)
            rXMLRPCRequest::queue(array('d.hash', 'd.get_custom', 'd.get_custom'), true, false,
                array($hash, $marker, $record));
        sweepDetail(1, 1, 100, 500, 1, '', '1000', $marker, $record, $marker);
        rXMLRPCRequest::queue('d.hash', true, false, array($old));
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_REVIVED));
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_CLEARED));

        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

        strictAssertSame(1, count(sweepBranchRequestsForHash($old)), 'OLD revival has exactly one owner in either order');
        sweepAssertReuseClearOnly($hash, $marker, 'fleet order');
    }
});

upTest($suite, 'ordinary recovery activation guards against a reuse claim after inspection', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $marker = sweepFixtureMarker('nonce');
    $record = $old . '-started-1000';
    sweepScan(array(array($hash, $marker, $record)));
    sweepDetail(0, 0, 0, 0, 0, '', '1000', $marker, $record);
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, function ($commands) {
        strictAssertTrue(strpos($commands[0]->params[1], 'equal=d.get_custom=chk-reuse,cat=') !== false,
            'ordinary activation must atomically require the empty reuse discriminator');
        return array(RuTrackerAtomicOwnership::SENTINEL_SKIPPED);
    });

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(1, count(sweepBranchRequestsForHash($hash)), 'a changed claim is not retried after conditional refusal');
    sweepAssertNoStandaloneOwnershipMutation('reuse claim after inspection');
});

upTest($suite, 'partial reuse ownership is visible without mutating or rereading the torrent', function () {
    $hash = str_repeat('A', 40);
    $marker = sweepFixtureMarker('nonce');
    $record = str_repeat('B', 40) . '-started-1000';
    foreach (array(
        'reuse alone' => array('', '', $marker),
        'claim without primary marker' => array('', $record, $marker),
        'release without record' => array($marker, '', $marker),
        'foreign reuse nonce' => array($marker, $record, str_repeat('f', 32)),
        'malformed reuse' => array($marker, $record, 'unknown'),
    ) as $label => $tuple) {
        rXMLRPCRequest::reset();
        $log = testCapturedAppLog(function () use ($hash, $tuple) {
            sweepScan(array(array($hash, $tuple[0], $tuple[1], '', '', '', '', '', '', $tuple[2])));
            RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);
        });
        strictAssertTrue(strpos($log, $hash . ' carries incomplete or mismatched reuse ownership') !== false,
            $label . ': a retained partial operation must be visible without debug logging');
        strictAssertSame(1, count(rXMLRPCRequest::$requests),
            $label . ': the fleet observation authorizes only the diagnostic, not another RPC');
        strictAssertTrue(in_array('d.get_custom=chk-reuse', rXMLRPCRequest::$requests[0]['commands'][0]->params, true),
            'the existing fleet scan includes reuse ownership');
    }
});

upTest($suite, 'partial reuse ownership cannot enter an allowlisted legacy revival', function () {
    rXMLRPCRequest::reset();
    $old = 'E6B624DE55F3622EB9551E92A93BCC6F8C4DAC09';
    $successor = '0B0F0F15CBF33BE9741FCADE8BDC51FA7569080A';
    $checkedAt = '1790391624';
    sweepScan(array(array($old, '', '', '', 0, 0, '1', $checkedAt, $successor,
        sweepFixtureMarker('nonce'))));
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('d.get_local_id', true, false, array(str_repeat('A', 40)));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_REVIVED));

    RuTrackerUpdatePass::sweepReplacements((int) $checkedAt + 3601);

    strictAssertSame(1, count(rXMLRPCRequest::$requests),
        'partial reuse is held before even the explicitly allowlisted legacy recovery probe');
    strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'),
        'the older recovery authorization cannot adopt an interrupted reuse operation');
});

upTest($suite, 'testSweepPublishesCommittedTmpBeforeActivationOrClear', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $record = $old . '-started-1000';
    UpdatePassErasedataFake::$recoverResults = array(ERASEDATA_CLEANUP_READY);
    UpdatePassErasedataFake::$kickResults = array(false);
    sweepScan(array(array($hash, 'nonce', $record)));
    sweepDetail(0, 0, 0, 0, 0, '', '1000', 'nonce', $record);
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, function () use ($hash) {
        UpdatePassErasedataFake::$events[] = 'activate:' . $hash;
        return array(RuTrackerAtomicOwnership::SENTINEL_ACTED);
    });

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(array(
        'recover:' . $old,
        'kick:' . $old,
        'activate:' . $hash,
    ), UpdatePassErasedataFake::$events,
        'committed cleanup is recovered and kicked before activation may clear ownership');
    strictAssertSame(array(array($old, $hash, sweepFixtureMarker('nonce'), $record)),
        UpdatePassErasedataFake::$recoverCalls, 'recovery receives the exact marked generation');
});

upTest($suite, 'testSweepPublishRetryKeepsReplacementKeys', function () {
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $record = $old . '-started-1000';
    foreach (array('documented retry' => ERASEDATA_CLEANUP_RETRY, 'unexpected status' => 'unexpected') as $label => $status) {
        rXMLRPCRequest::reset();
        UpdatePassErasedataFake::reset();
        UpdatePassErasedataFake::$recoverResults = array($status);
        sweepScan(array(array($hash, 'nonce', $record)));
        sweepDetail(0, 0, 0, 0, 0, '', '1000', 'nonce', $record);
        rXMLRPCRequest::queue('d.hash', true, true, array());
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

        strictAssertSame(array('recover:' . $old), UpdatePassErasedataFake::$events,
            $label . ': a retained cleanup stops this row before activation or collector kick');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('branch')),
            $label . ': every non-ready/non-none cleanup result keeps both successor ownership keys intact');
    }
});

upTest($suite, 'testSweepCancelsPreparedTmpBeforePredecessorRevival', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $record = $old . '-started-1000';
    UpdatePassErasedataFake::$cancelResults = array(ERASEDATA_CLEANUP_READY);
    sweepScan(array(array($hash, 'nonce', $record)));
    sweepDetail(0, 0, 0, 0, 0, '', '1000', 'nonce', $record);
    rXMLRPCRequest::queue('d.hash', true, false, array($old));
    rXMLRPCRequest::queue('branch', true, false, function () use ($old) {
        UpdatePassErasedataFake::$events[] = 'revive:' . $old;
        return array(RuTrackerAtomicOwnership::SENTINEL_REVIVED);
    });
    rXMLRPCRequest::queue('branch', true, false, function () use ($hash) {
        UpdatePassErasedataFake::$events[] = 'discard:' . $hash;
        return array(RuTrackerAtomicOwnership::SENTINEL_ERASED);
    });

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(array(
        'cancel:' . $old,
        'revive:' . $old,
        'discard:' . $hash,
    ), UpdatePassErasedataFake::$events,
        'prepared cleanup is cancelled before predecessor revival and staged discard');
});

upTest($suite, 'testSweepCancelRetryKeepsBothGenerations', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $record = $old . '-started-1000';
    UpdatePassErasedataFake::$cancelResults = array(ERASEDATA_CLEANUP_RETRY);
    sweepScan(array(array($hash, 'nonce', $record)));
    sweepDetail(0, 0, 0, 0, 0, '', '1000', 'nonce', $record);
    rXMLRPCRequest::queue('d.hash', true, false, array($old));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_REVIVED));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ERASED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(array('cancel:' . $old), UpdatePassErasedataFake::$events,
        'cancellation RETRY stops before predecessor or staged generation mutation');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('branch')),
        'both exact replacement generations remain retryable');
});

upTest($suite, 'testAlreadyLiveMarkedRowStillReconcilesCleanup', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $record = $old . '-started-1000';
    UpdatePassErasedataFake::$recoverResults = array(ERASEDATA_CLEANUP_READY);
    sweepScan(array(array($hash, 'nonce', $record)));
    sweepDetail(1, 1, 100, 500, 1, '', '1000', 'nonce', $record);
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, function () use ($hash) {
        UpdatePassErasedataFake::$events[] = 'clear:' . $hash;
        return array(RuTrackerAtomicOwnership::SENTINEL_CLEARED);
    });

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(array(
        'recover:' . $old,
        'kick:' . $old,
        'clear:' . $hash,
    ), UpdatePassErasedataFake::$events,
        'an already-live successor reconciles durable cleanup before its final key clear');
});

upTest($suite, 'testSweepWithoutCleanupArtifactPreservesExistingBehavior', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $record = $old . '-started-1000';
    UpdatePassErasedataFake::$recoverResults = array(ERASEDATA_CLEANUP_NONE);
    sweepScan(array(array($hash, 'nonce', $record)));
    sweepDetail(0, 0, 0, 0, 0, '', '1000', 'nonce', $record);
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, function () use ($hash) {
        UpdatePassErasedataFake::$events[] = 'activate:' . $hash;
        return array(RuTrackerAtomicOwnership::SENTINEL_ACTED);
    });

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(array('recover:' . $old, 'activate:' . $hash), UpdatePassErasedataFake::$events,
        'NONE follows the pre-existing activation path without a collector kick');
    strictAssertSame(array(), UpdatePassErasedataFake::$kickCalls, 'no artifact means there is nothing to kick');
});

upTest($suite, 'testOneRetainedCleanupDoesNotStopFollowingRows', function () {
    rXMLRPCRequest::reset();
    $firstHash = str_repeat('A', 40);
    $firstOld = str_repeat('B', 40);
    $secondHash = str_repeat('C', 40);
    $secondOld = str_repeat('D', 40);
    $firstRecord = $firstOld . '-started-1000';
    $secondRecord = $secondOld . '-started-1000';
    UpdatePassErasedataFake::$recoverResults = array(ERASEDATA_CLEANUP_RETRY, ERASEDATA_CLEANUP_NONE);
    sweepScan(array(
        array($firstHash, 'nonce-a', $firstRecord),
        array($secondHash, 'nonce-b', $secondRecord),
    ));
    sweepDetail(0, 0, 0, 0, 0, '', '1000', 'nonce-a', $firstRecord);
    sweepDetail(0, 0, 0, 0, 0, '', '1000', 'nonce-b', $secondRecord);
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(array($firstOld, $secondOld), array_map(function ($call) { return $call[0]; },
        UpdatePassErasedataFake::$recoverCalls), 'each marked row gets its own cleanup decision');
    $branches = sweepBranchRequestsForHash($secondHash);
    strictAssertSame(1, count($branches), 'a retained first cleanup does not suppress the following row');
    strictAssertSame(0, count(sweepBranchRequestsForHash($firstHash)), 'the retained row itself keeps its keys');
});

upTest($suite, 'predecessor sweep retains recovery while its marked successor owns the transaction', function () {
    $old = str_repeat('A', 40);
    $successor = str_repeat('B', 40);
    $encoded = $successor . '-started-1000';
    $marker = sweepFixtureMarker('nonce');
    $record = $old . '-started-1000';

    rXMLRPCRequest::reset();
    sweepScan(array(array($old, '', '', $encoded)));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_state', 'd.is_open'), true, false,
        array($encoded, 0, 0));
    rXMLRPCRequest::queue(array('d.hash', 'd.get_custom', 'd.get_custom'), true, false,
        array($successor, $marker, $record));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(array(), UpdatePassErasedataFake::$cancelCalls,
        'cleanup cancellation belongs to the marked-row sweep after it proves ownership');
    strictAssertSame(0, count(sweepBranchRequestsForHash($old)),
        'the predecessor key is still present for marked-row revival');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom')),
        'the predecessor sweep cannot fall back to an unconditional recovery-key clear');
});

function sweepAssertNoncanonicalReplacingPairRetained($label, $encoded, $successorRecord)
{
    rXMLRPCRequest::reset();
    $old = str_repeat('A', 40);
    $successor = str_repeat('B', 40);
    $marker = sweepFixtureMarker('nonce');
    sweepScan(array(array($old, '', '', $encoded)));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_state', 'd.is_open'), true, false,
        array($encoded, 0, 0));
    rXMLRPCRequest::queue(array('d.hash', 'd.get_custom', 'd.get_custom'), true, false,
        array($successor, $marker, $successorRecord));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(array(), UpdatePassErasedataFake::$cancelCalls,
        $label . ': decoded noncanonical bytes cannot cancel the cleanup generation');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('branch')),
        $label . ': neither generation may be cleared, revived, or discarded');
    sweepAssertNoStandaloneOwnershipMutation($label . ': both generations remain intact');
}

upTest($suite, 'testReplacingRowRetainsLowercaseHashPredecessorRecord', function () {
    sweepAssertNoncanonicalReplacingPairRetained('lowercase predecessor hash',
        strtolower(str_repeat('B', 40)) . '-started-1000',
        str_repeat('A', 40) . '-started-1000');
});

upTest($suite, 'testReplacingRowRetainsLeadingZeroEpochPredecessorRecord', function () {
    sweepAssertNoncanonicalReplacingPairRetained('leading-zero predecessor epoch',
        str_repeat('B', 40) . '-started-01000',
        str_repeat('A', 40) . '-started-1000');
});

upTest($suite, 'testReplacingRowRetainsLowercaseHashSuccessorRecord', function () {
    sweepAssertNoncanonicalReplacingPairRetained('lowercase successor hash',
        str_repeat('B', 40) . '-started-1000',
        strtolower(str_repeat('A', 40)) . '-started-1000');
});

upTest($suite, 'testReplacingRowRetainsLeadingZeroEpochSuccessorRecord', function () {
    sweepAssertNoncanonicalReplacingPairRetained('leading-zero successor epoch',
        str_repeat('B', 40) . '-started-1000',
        str_repeat('A', 40) . '-started-01000');
});

upTest($suite, 'sweepReplacements scans main once for replacement and legacy state', function () {
    rXMLRPCRequest::reset();
    sweepScan(array());

    RuTrackerUpdatePass::sweepReplacements(1000);

    $scans = rXMLRPCRequest::requestsFor('d.multicall');
    strictAssertSame(1, count($scans), 'one fleet scan per cycle');
    strictAssertSame(
        array('main', 'd.get_hash=', 'd.get_custom=chk-replacement', 'd.get_custom=chk-replaces',
              'd.get_custom=chk-replacing', 'd.get_state=', 'd.is_open=',
              'd.get_custom=chk-state', 'd.get_custom=chk-time', 'd.get_custom=chk-meta-new',
              'd.get_custom=chk-reuse'),
        $scans[0]['commands'][0]->params,
        'the scan must walk main: BOTH halves of a stranded transaction are stopped and closed,'
        . ' so neither is in seeding -- the staged copy carries chk-replacement, the predecessor chk-replacing'
    );
    strictAssertSame(false, $scans[0]['important'], 'a repair pass may never sink the cycle it runs in');
});

// The window nothing could see into. createTorrent() stops and closes the
// user's torrent, and only a round trip later does a staged copy exist to
// carry the transaction's marker. A death in between left the torrent stopped,
// closed -- so outside the "seeding" view the cycle scans -- carrying neither
// marker either sweep looked for, with nothing anywhere recording why. Now the
// stop and the record are one multicall, and this is what reads it.
upTest($suite, 'a predecessor stopped for a replacement that never staged is put back', function () {
    foreach (array(
        // A 'started' wish atomically sends d.open+d.start; an 'open' one
        // sends d.open alone, because reopening a paused torrent must not start it.
        'it was seeding'          => array('run' => 'started', 'sentinel' => RuTrackerAtomicOwnership::SENTINEL_ACTED),
        'it was paused'           => array('run' => 'open',    'sentinel' => RuTrackerAtomicOwnership::SENTINEL_ACTED),
        // Stopped and closed BEFORE the transaction began: being stopped now
        // is where the user left it, not a strand.
        'it was already stopped'  => array('run' => 'stopped', 'sentinel' => RuTrackerAtomicOwnership::SENTINEL_CLEARED),
    ) as $label => $case) {
        rXMLRPCRequest::reset();
        $old = str_repeat('A', 40);
        $successor = str_repeat('B', 40);
        // No chk-replacement, no chk-replaces -- only the predecessor's own key.
        sweepScan(array(array($old, '', '', $successor . '-' . $case['run'] . '-1000')));
        // The sweep re-reads the recovery key before it acts: everything below
        // is irreversible and the scan's value is already a few round trips old.
        $encoded = $successor . '-' . $case['run'] . '-1000';
        rXMLRPCRequest::queue(array('d.get_custom', 'd.get_state', 'd.is_open'), true, false,
            array($encoded, 0, 0));
        rXMLRPCRequest::queue(array('d.hash', 'd.get_custom', 'd.get_custom'), false, true, array());
        rXMLRPCRequest::queue('d.hash', true, true, array());   // the successor never appeared
        rXMLRPCRequest::queue('branch', true, false, array($case['sentinel']));

        $sweepNow = 1000 + ruTrackerChecker::MAX_LOCK_TIME + 1;
        RuTrackerUpdatePass::sweepReplacements($sweepNow);

        $branches = sweepBranchRequestsForHash($old);
        strictAssertSame(1, count($branches), $label . ': one exact-generation branch settles recovery');
        strictAssertTrue(strpos($branches[0]['commands'][0]->params[1], 'chk-replacing') !== false,
            $label . ': the recovery generation is checked at the action boundary');
        strictAssertTrue(strpos($branches[0]['commands'][0]->params[1], 'd.get_state=') !== false
            && strpos($branches[0]['commands'][0]->params[1], 'd.is_open=') !== false,
            $label . ': observed stopped/closed state is part of the same branch');
        sweepAssertNoStandaloneOwnershipMutation($label);
    }

    // A transaction that DID stage owns itself through the marked-row branch;
    // that branch still needs the predecessor's key to revive it.
    rXMLRPCRequest::reset();
    $old = str_repeat('A', 40);
    $successor = str_repeat('B', 40);
    sweepScan(array(array($old, '', '', $successor . '-started-1000')));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_state', 'd.is_open'), true, false,
        array($successor . '-started-1000', 0, 0));
    rXMLRPCRequest::queue(array('d.hash', 'd.get_custom', 'd.get_custom'), true, false,
        array($successor, str_repeat('d', 32), $old . '-started-1000'));
    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')),
        'a staged transaction is not restored from this branch');
    strictAssertSame(0, count(sweepBranchRequestsForHash($old)),
        'the marked successor still needs the predecessor recovery key');

    // The key moved between the scan and the act: a fresh replacement started
    // under this sweep, and acting on the old record would restart a torrent
    // that live transaction has just deliberately stopped.
    rXMLRPCRequest::reset();
    sweepScan(array(array($old, '', '', $successor . '-started-1000')));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_state', 'd.is_open'), true, false,
        array($successor . '-started-9999', 0, 0));
    // Everything the UNGUARDED path would go on to use, queued so that the
    // guard is the only thing standing between this fixture and a restart.
    // Without them the sweep would stop at an unanswered request and the
    // assertions below would hold for the wrong reason.
    rXMLRPCRequest::queue(array('d.hash', 'd.get_custom', 'd.get_custom'), false, true, array());
    rXMLRPCRequest::queue('d.hash', true, true, array());               // successor absent

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);
    strictAssertSame(array(), rXMLRPCRequest::requestsFor('d.open|d.start'),
        'the sweep stands down instead of restarting a torrent somebody else is holding');
    strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'),
        'and never blanks the recovery key that live transaction is relying on');

    // Still inside the lock window: it may simply be in flight.
    rXMLRPCRequest::reset();
    sweepScan(array(array($old, '', '', $successor . '-started-1000')));
    RuTrackerUpdatePass::sweepReplacements(1000 + 1);
    strictAssertSame(1, count(rXMLRPCRequest::$requests), 'a young transaction is not touched at all');
});

upTest($suite, 'predecessor row keeps its key until the later staged row revives it', function () {
    rXMLRPCRequest::reset();
    $old = str_repeat('A', 40);
    $successor = str_repeat('B', 40);
    $encoded = $successor . '-started-1000';
    $record = $old . '-started-1000';
    sweepScan(array(
        array($old, '', '', $encoded),
        array($successor, 'nonce', $record),
    ));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_state', 'd.is_open'), true, false,
        array($encoded, 0, 0));
    rXMLRPCRequest::queue(array('d.hash', 'd.get_custom', 'd.get_custom'), true, false,
        array($successor, sweepFixtureMarker('nonce'), $record));
    sweepDetail(0, 0, 0, 0, 0, '', '1000', 'nonce', $record);
    rXMLRPCRequest::queue('d.hash', true, false, array($old));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_REVIVED));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ERASED));

    $log = testCapturedAppLog(function () {
        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);
    });

    strictAssertTrue(strpos($log, 'revive status=acted') !== false,
        'confirmed revival reaches the application log even with debug disabled');
    strictAssertTrue(strpos($log, 'discard status=acted') !== false,
        'confirmed staged-copy disposal is visible too');
    strictAssertSame(1, count(sweepBranchRequestsForHash($old)),
        'the first row retains ownership so the second can revive the predecessor');
    strictAssertSame(1, count(sweepBranchRequestsForHash($successor)),
        'the staged copy is discarded after confirmed revival');
    sweepAssertNoStandaloneOwnershipMutation('two-row revival');
});

upTest($suite, 'sweepReplacements restores predecessor when successor hash is foreign or record-less', function () {
    foreach (array(
        'foreign occupant with empty marker' => array('', ''),
        'malformed non-plugin marker'        => array('marker-value', str_repeat('A', 40) . '-started-1000'),
        'unmatched predecessor in record'    => array(str_repeat('d', 32), str_repeat('C', 40) . '-started-1000'),
        'unreadable record'                  => array(str_repeat('d', 32), 'garbage'),
    ) as $label => $succState) {
        list($succMarker, $succRecord) = $succState;
        rXMLRPCRequest::reset();
        $old = str_repeat('A', 40);
        $successor = str_repeat('B', 40);
        sweepScan(array(array($old, '', '', $successor . '-started-1000')));
        rXMLRPCRequest::queue(array('d.get_custom', 'd.get_state', 'd.is_open'), true, false,
            array($successor . '-started-1000', 0, 0));
        rXMLRPCRequest::queue(array('d.hash', 'd.get_custom', 'd.get_custom'), true, false,
            array($successor, $succMarker, $succRecord));
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

        $sweepNow = 1000 + ruTrackerChecker::MAX_LOCK_TIME + 1;
        RuTrackerUpdatePass::sweepReplacements($sweepNow);
        strictAssertSame(1, count(sweepBranchRequestsForHash($old)),
            $label . ': predecessor must be restored and its exact recovery generation cleared atomically');
        sweepAssertNoStandaloneOwnershipMutation($label);
    }
});

upTest($suite, 'predecessor sweep proves successor existence and ownership in one observation', function () {
    rXMLRPCRequest::reset();
    $old = str_repeat('A', 40);
    $successor = str_repeat('B', 40);
    $encoded = $successor . '-started-1000';
    sweepScan(array(array($old, '', '', $encoded)));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_state', 'd.is_open'), true, false,
        array($encoded, 0, 0));
    rXMLRPCRequest::queue(array('d.hash', 'd.get_custom', 'd.get_custom'), true, false,
        array($successor, '', ''));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    $sweepNow = 1000 + ruTrackerChecker::MAX_LOCK_TIME + 1;
    RuTrackerUpdatePass::sweepReplacements($sweepNow);

    strictAssertSame(1, count(rXMLRPCRequest::requestsFor('d.hash|d.get_custom|d.get_custom')),
        'existence and both ownership fields come from one coherent request');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.hash')),
        'there is no separate existence observation to mix with another successor generation');
    strictAssertSame(1, count(sweepBranchRequestsForHash($old)),
        'a coherently foreign successor restores the predecessor and clears the exact generation atomically');
    sweepAssertNoStandaloneOwnershipMutation('coherent foreign successor recovery');

    $after = ruTrackerChecker::claimCheckForWorker($old, $sweepNow);
    strictAssertTrue($after !== false, 'the predecessor claim is released after successful recovery');
    ruTrackerChecker::releaseCheckForWorker($old, $after);

    foreach (array(
        'successor confirmed present after a failed coherent read' => array(true, false, array($successor)),
        'successor existence remains unknown' => array(false, false, array()),
    ) as $label => $existence) {
        rXMLRPCRequest::reset();
        sweepScan(array(array($old, '', '', $encoded)));
        rXMLRPCRequest::queue(array('d.get_custom', 'd.get_state', 'd.is_open'), true, false,
            array($encoded, 0, 0));
        rXMLRPCRequest::queue(array('d.hash', 'd.get_custom', 'd.get_custom'), false, true, array());
        rXMLRPCRequest::queue('d.hash', $existence[0], $existence[1], $existence[2]);

        RuTrackerUpdatePass::sweepReplacements($sweepNow);

        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('branch')),
            $label . ': indeterminate ownership authorizes no restore');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom')),
            $label . ': indeterminate ownership cannot clear the recovery generation');
        $released = ruTrackerChecker::claimCheckForWorker($old, $sweepNow);
        strictAssertTrue($released !== false, $label . ': early return releases the predecessor claim');
        ruTrackerChecker::releaseCheckForWorker($old, $released);
    }
});

upTest($suite, 'predecessor sweep holds and finally releases its claim on callback failure', function () {
    rXMLRPCRequest::reset();
    $old = str_repeat('A', 40);
    $successor = str_repeat('B', 40);
    $encoded = $successor . '-started-1000';
    sweepScan(array(array($old, '', '', $encoded)));
    $sweepNow = 1000 + ruTrackerChecker::MAX_LOCK_TIME + 1;
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_state', 'd.is_open'), true, false,
        function () use ($old, $encoded, $sweepNow) {
        strictAssertSame(false, ruTrackerChecker::claimCheckForWorker($old, $sweepNow),
            'the predecessor claim is held during its generation reread');
        return array($encoded, 0, 0);
    });
    rXMLRPCRequest::queue(array('d.hash', 'd.get_custom', 'd.get_custom'), true, false,
        function () use ($old, $sweepNow) {
            strictAssertSame(false, ruTrackerChecker::claimCheckForWorker($old, $sweepNow),
                'the predecessor claim remains held during successor proof');
            throw new RuntimeException('injected successor probe failure');
        });

    try {
        RuTrackerUpdatePass::sweepReplacements($sweepNow);
        throw new RuntimeException('the injected callback must escape');
    } catch (RuntimeException $error) {
        strictAssertSame('injected successor probe failure', $error->getMessage(),
            'the intended callback failure was observed');
    }
    $after = ruTrackerChecker::claimCheckForWorker($old, $sweepNow);
    strictAssertTrue($after !== false, 'finally releases the predecessor claim after an exception');
    ruTrackerChecker::releaseCheckForWorker($old, $after);
});

upTest($suite, 'marked-row sweep owns the predecessor through reread and irreversible recovery', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $record = $old . '-started-1000';
    $sweepNow = 1000 + ruTrackerChecker::MAX_LOCK_TIME + 1;
    $competing = array();
    $unexpectedTokens = array();
    $attempt = function () use ($old, $sweepNow, &$competing, &$unexpectedTokens) {
        $token = ruTrackerChecker::claimCheckForWorker($old, $sweepNow);
        $competing[] = $token;
        if ($token !== false) $unexpectedTokens[] = $token;
    };

    sweepScan(array(array($hash, 'nonce', $record)));
    rXMLRPCRequest::queue(
        array('d.get_state', 'd.is_open', 'd.get_chunks_hashed', 'd.get_completed_bytes', 'd.get_complete',
            'd.get_message', 'd.get_custom', 'd.get_custom', 'd.get_custom'),
        true, false, function ($commands) use ($attempt, $record) {
            $attempt();
            return array(0, 0, 0, 0, 0, '', '1000', sweepFixtureMarker('nonce'), $record);
        });
    sweepReuseReply('nonce', $record, '');
    rXMLRPCRequest::queue('d.hash', true, true, function ($commands) use ($attempt) {
        $attempt();
        return array();
    });
    rXMLRPCRequest::queue('branch', true, false,
        function ($commands) use ($attempt) {
            $attempt();
            return array(RuTrackerAtomicOwnership::SENTINEL_ACTED);
        });

    RuTrackerUpdatePass::sweepReplacements($sweepNow);

    foreach ($unexpectedTokens as $token)
        ruTrackerChecker::releaseCheckForWorker($old, $token);
    strictAssertSame(array_fill(0, 3, false), $competing,
        'a cooperative predecessor worker is rejected from generation reread through final clear');
    $after = ruTrackerChecker::claimCheckForWorker($old, $sweepNow);
    strictAssertTrue($after !== false, 'the marked-row finally path releases the predecessor claim');
    ruTrackerChecker::releaseCheckForWorker($old, $after);
});

upTest($suite, 'a malformed predecessor recovery record is retained fail closed', function () {
    rXMLRPCRequest::reset();
    $old = str_repeat('A', 40);
    sweepScan(array(array($old, '', '', 'garbage')));
    // These make the former unchecked-clear path fully executable.
    rXMLRPCRequest::queue('d.get_custom', true, false, array('garbage'));
    rXMLRPCRequest::queue('d.set_custom', true, false, array());

    $sweepNow = 1000 + ruTrackerChecker::MAX_LOCK_TIME + 1;
    RuTrackerUpdatePass::sweepReplacements($sweepNow);

    strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'),
        'this refusal authorizes no guarded ownership action');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom')),
        'malformed bytes cannot authorize clearing the only recovery handle');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')),
        'an unreadable run policy authorizes no restoration');
    $after = ruTrackerChecker::claimCheckForWorker($old, $sweepNow);
    strictAssertTrue($after !== false, 'malformed-record early return releases the predecessor claim');
    ruTrackerChecker::releaseCheckForWorker($old, $after);
});

upTest($suite, 'a non-plugin marker never authorizes marked-sweep discard or activation', function () {
    foreach (array('predecessor still exists' => true, 'predecessor is gone' => false) as $label => $present) {
        rXMLRPCRequest::reset();
        $hash = str_repeat('A', 40);
        $old = str_repeat('B', 40);
        $marker = 'not-a-plugin-marker';
        $record = $old . '-started-1000';
        sweepScan(array(array($hash, $marker, $record)));
        sweepDetail(0, 0, 0, 0, 0, '', '1000', $marker, $record);
        if ($present) {
            rXMLRPCRequest::queue('d.hash', true, false, array($old));
            rXMLRPCRequest::queue(array('d.get_state', 'd.is_open', 'd.get_custom'), true, false,
                array(1, 1, ''));
            rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false,
                array($marker, $record));
            rXMLRPCRequest::queue('d.erase', true, false, array(0));
        } else {
            rXMLRPCRequest::queue('d.hash', true, true, array());
            rXMLRPCRequest::queue(array('d.open', 'd.start'), true, false, array(0, 0));
            rXMLRPCRequest::queue(array('d.get_state', 'd.is_open'), true, false, array(1, 1));
            rXMLRPCRequest::queue(array('d.set_custom', 'd.set_custom'), true, false, array(0, 0));
        }

        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

        strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'),
            'this refusal authorizes no guarded ownership action');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.erase')),
            $label . ': foreign marker cannot authorize discarding the occupant');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')),
            $label . ': foreign marker cannot authorize activation');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom')),
            $label . ': foreign marker cannot authorize clearing ownership keys');
    }
});

upTest($suite, 'an unknown marked-row run token is malformed, never record-less legacy', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $marker = '0123456789abcdef0123456789abcdef';
    $record = $old . '-mystery-1000';
    sweepScan(array(array($hash, $marker, $record)));
    // A live row made the old decoder's implicit "stopped" record look
    // finished and therefore authorized clearing both keys.
    sweepDetail(1, 1, 0, 0, 0, '', '1000', $marker, $record);
    rXMLRPCRequest::queue(array('d.set_custom', 'd.set_custom'), true, false, array(0, 0));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'),
        'this refusal authorizes no guarded ownership action');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom')),
        'malformed nonempty bytes retain the recovery keys instead of entering legacy policy');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')),
        'an unknown run policy authorizes no activation');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.erase')),
        'and no staged copy is discarded');
});

upTest($suite, 'legacy stopped checked rows are reported without guessing prior run state', function () {
    rXMLRPCRequest::reset();
    $old = str_repeat('A', 40);
    $new = str_repeat('B', 40);
    $now = 10000;
    sweepScan(array(array($old, '', '', '',
        0, 0, '1', '1000', $new)));
    $log = testCapturedAppLog(function () use ($now) {
        RuTrackerUpdatePass::sweepReplacements($now);
    });

    strictAssertTrue(strpos($log, $old) !== false
        && strpos($log, 'prior run state is unproved') !== false,
        'the candidate is visible at the shipped debug setting');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('branch')),
        'a manually selected stopped torrent has the same old fingerprint, so no restart is authorized');
});

// The 2026-09-26 incident has a known predecessor/successor pair and a
// recorded check generation. It is the only old, unkeyed transaction whose
// restart the owner requested; a similar manually stopped row is not evidence.
upTest($suite, 'the exact Yomi legacy generation is revived once', function () {
    rXMLRPCRequest::reset();
    $old = 'E6B624DE55F3622EB9551E92A93BCC6F8C4DAC09';
    $successor = '0B0F0F15CBF33BE9741FCADE8BDC51FA7569080A';
    $checkedAt = '1790391624';
    sweepScan(array(array($old, '', '', '', 0, 0, '1', $checkedAt, $successor)));
    rXMLRPCRequest::queue('d.hash', true, true, array(), 'invalid parameters: info-hash not found');
    rXMLRPCRequest::queue('d.get_local_id', true, false, array(str_repeat('A', 40)));
    rXMLRPCRequest::queue('branch', true, false, function () use ($old) {
        $readable = false;
        $state = RuTrackerState::load('legacy_revival', $readable);
        strictAssertTrue($readable && isset($state['attempts'][$old]['token']),
            'the exact intent is readable before the daemon receives a start branch');
        return array(RuTrackerAtomicOwnership::SENTINEL_REVIVED);
    });

    $log = testCapturedAppLog(function () use ($checkedAt) {
        RuTrackerUpdatePass::sweepReplacements((int) $checkedAt + 3601);
    });

    $branches = sweepBranchRequestsForHash($old);
    strictAssertSame(1, count($branches), 'the exact legacy pair gets one atomic revival');
    strictAssertTrue(strpos((string)$branches[0]['commands'][0]->params[1],
        'chk-meta-new') !== false, 'revival checks the successor in the same branch');
    strictAssertTrue(strpos((string)$branches[0]['commands'][0]->params[1],
        'chk-time') !== false, 'revival checks the old generation in the same branch');
    strictAssertTrue(strpos((string)$branches[0]['commands'][0]->params[1],
        'state_changed') !== false, 'a later manual start and stop cannot keep the same authority');
    strictAssertTrue(strpos((string)$branches[0]['commands'][0]->params[1],
        'state_counter') !== false, 'revival checks the observed run-state generation');
    $action = (string)$branches[0]['commands'][0]->params[2];
    strictAssertTrue(strpos($action, 'd.start') !== false,
        'the authorized predecessor is reopened and started');
    strictAssertTrue(strpos($action, 'chk-revived') !== false
        && strpos($action, 'd.open') !== false
        && strpos($action, 'chk-revived') < strpos($action, 'd.open'),
        'the one-time latch is reserved before any restart action');
    strictAssertTrue(strpos($log, 'legacy-strand recovery acted') !== false,
        'the recovery result is visible to the operator');
    $intent = RuTrackerState::load('legacy_revival')['attempts'][$old] ?? null;
    strictAssertTrue(is_array($intent), 'the one-shot intent was published before the branch');
    strictAssertSame($successor, $intent['successor'], 'intent binds the approved successor');
    strictAssertSame($checkedAt, $intent['checked_at'], 'intent binds the check generation');
    strictAssertSame('1790391635', $intent['state_changed'], 'intent binds the run generation');
    strictAssertSame('9', $intent['state_counter'], 'intent binds the run counter');
    strictAssertSame(str_repeat('A', 40), $intent['local_id'], 'intent records the daemon object');
    rXMLRPCRequest::reset();
    $heldClaim = ruTrackerChecker::claimCheckForWorker($old, (int) $checkedAt + 3601);
    strictAssertTrue(is_string($heldClaim), 'a killed first worker can leave its checker claim');
    try {
        sweepScan(array(array($old, '', '', '', 0, 0, '1', $checkedAt, $successor)));
        $hold = testCapturedAppLog(function () use ($checkedAt) {
            RuTrackerUpdatePass::sweepReplacements((int) $checkedAt + 3601);
        });
    } finally {
        ruTrackerChecker::releaseCheckForWorker($old, $heldClaim);
    }
    strictAssertSame(0, count(sweepBranchRequestsForHash($old)),
        'a later daemon session with the old empty latch does not re-run revival');
    strictAssertTrue(strpos($hold, 'already-published') !== false
        && strpos($hold, 'manual hold') !== false, 'the spent intent is visible');
    sweepAssertNoStandaloneOwnershipMutation('legacy recovery');
});

// The 2026-09-29 log records this predecessor running immediately before its
// replacement stopped it. The failed transaction left no chk-meta-new key,
// so only its separately approved generation may use the empty-key branch.
upTest($suite, 'the exact second legacy generation with empty meta-new is revived once', function () {
    rXMLRPCRequest::reset();
    $old = '70E211914B5B65D057FD2C491B9501C60ECCB0B3';
    $successor = '6486E11AEBB78DD1BFF732558C0683667497F292';
    $checkedAt = '1790665210';
    sweepScan(array(array($old, '', '', '', 0, 0, '1', $checkedAt, '')));
    rXMLRPCRequest::queue('d.hash', true, true, array(), 'invalid parameters: info-hash not found');
    rXMLRPCRequest::queue('d.get_local_id', true, false, array(str_repeat('B', 40)));
    rXMLRPCRequest::queue('branch', true, false, function () use ($old, $successor) {
        $state = RuTrackerState::load('legacy_revival');
        strictAssertSame($successor, $state['attempts'][$old]['successor'] ?? null,
            'the successor and one-shot intent are durable before the daemon branch');
        return array(RuTrackerAtomicOwnership::SENTINEL_REVIVED);
    });

    $log = testCapturedAppLog(function () use ($checkedAt) {
        RuTrackerUpdatePass::sweepReplacements((int) $checkedAt + 3601);
    });

    $branches = sweepBranchRequestsForHash($old);
    strictAssertSame(1, count($branches), 'the approved empty-key generation gets one branch');
    $condition = (string) $branches[0]['commands'][0]->params[1];
    strictAssertTrue(strpos($condition, 'chk-meta-new,cat=",') !== false,
        'the atomic branch compares the empty observed key, not the intended successor');
    strictAssertTrue(strpos($condition, 'd.get_state_changed=,value=1790665211') !== false
        && strpos($condition, 'd.get_state_counter=,value=2') !== false
        && strpos($condition, 'd.get_local_id=') !== false,
        'the branch binds the observed daemon generation and object identity');
    strictAssertTrue(strpos((string) $branches[0]['commands'][0]->params[2], 'd.start') !== false,
        'the approved predecessor is restarted');
    strictAssertTrue(strpos($log, 'legacy-strand recovery acted') !== false,
        'the recovery outcome is visible');

    rXMLRPCRequest::reset();
    sweepScan(array(array($old, '', '', '', 0, 0, '1', $checkedAt, '')));
    $hold = testCapturedAppLog(function () use ($checkedAt) {
        RuTrackerUpdatePass::sweepReplacements((int) $checkedAt + 3602);
    });
    strictAssertSame(0, count(sweepBranchRequestsForHash($old)),
        'the durable intent prevents a second start after a lost reply or manual stop');
    strictAssertTrue(strpos($hold, 'already-published') !== false,
        'the one-shot hold is visible');
});

upTest($suite, 'second empty-meta recovery refuses changed or unlisted rows', function () {
    $old = '70E211914B5B65D057FD2C491B9501C60ECCB0B3';
    foreach (array(
        'different predecessor' => array(str_repeat('A', 40), '1790665210', ''),
        'later manual check' => array($old, '1790665212', ''),
        'different meta-new' => array($old, '1790665210', str_repeat('C', 40)),
    ) as $label => $row) {
        rXMLRPCRequest::reset();
        sweepScan(array(array($row[0], '', '', '', 0, 0, '1', $row[1], $row[2])));
        RuTrackerUpdatePass::sweepReplacements(1790665210 + 3601);
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('branch')),
            $label . ': an unapproved stopped row cannot be restarted');
        strictAssertSame(array(), RuTrackerState::load('legacy_revival')['attempts'] ?? array(),
            $label . ': an unapproved row does not spend a recovery intent');
    }
});

upTest($suite, 'second empty-meta missing chk-time holds visibly', function () {
    rXMLRPCRequest::reset();
    $old = '70E211914B5B65D057FD2C491B9501C60ECCB0B3';
    sweepScan(array(array($old, '', '', '', 0, 0, '1', '', '')));
    $log = testCapturedAppLog(function () {
        RuTrackerUpdatePass::sweepReplacements(1790665210 + 3601);
    });
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('branch')),
        'missing generation cannot authorize a restart');
    strictAssertSame(array(), RuTrackerState::load('legacy_revival')['attempts'] ?? array(),
        'missing generation cannot spend a recovery intent');
    strictAssertTrue(strpos($log, $old) !== false && strpos($log, 'chk-time') !== false
        && strpos($log, 'no automatic restart') !== false,
        'the exact allowlisted predecessor gets an operator-visible refusal');
});

upTest($suite, 'second allowlisted malformed guards hold visibly', function () {
    $old = '70E211914B5B65D057FD2C491B9501C60ECCB0B3';
    $now = 1790665210 + 3601;
    foreach (array(
        'invalid state' => array(2, 0, '1', '1790665210', '', 'state/is_open'),
        'invalid open' => array(0, 2, '1', '1790665210', '', 'state/is_open'),
        'invalid chk-state' => array(0, 0, 'bad', '1790665210', '', 'chk-state'),
        'invalid meta-new' => array(0, 0, '1', '1790665210', 'bad', 'chk-meta-new'),
        'future chk-time' => array(0, 0, '1', (string) ($now + 3601), '', 'chk-time'),
    ) as $label => $row) {
        rXMLRPCRequest::reset();
        sweepScan(array(array($old, '', '', '', $row[0], $row[1], $row[2], $row[3], $row[4])));
        $log = testCapturedAppLog(function () use ($now) {
            RuTrackerUpdatePass::sweepReplacements($now);
        });
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('branch')),
            $label . ': malformed guards cannot authorize a restart');
        strictAssertSame(array(), RuTrackerState::load('legacy_revival')['attempts'] ?? array(),
            $label . ': malformed guards cannot spend a recovery intent');
        strictAssertTrue(strpos($log, $old) !== false && strpos($log, $row[5]) !== false
            && strpos($log, 'no automatic restart') !== false,
            $label . ': the named predecessor has a classified operator-visible hold');
    }
});

upTest($suite, 'a malformed published legacy intent holds without reattempt', function () {
    rXMLRPCRequest::reset();
    $old = 'E6B624DE55F3622EB9551E92A93BCC6F8C4DAC09';
    $new = '0B0F0F15CBF33BE9741FCADE8BDC51FA7569080A';
    strictAssertTrue(RuTrackerState::save('legacy_revival', array('attempts' => array(
        $old => array('successor' => $new, 'checked_at' => '1790391624',
            'token' => str_repeat('A', 24)),
    ))), 'a prior run published the one-shot intent');
    sweepScan(array(array($old, '', '', '', 0, 0, '1', '1790391624', $new)));
    rXMLRPCRequest::queue('d.hash', true, true, array(), 'invalid parameters: info-hash not found');
    rXMLRPCRequest::queue('branch', true, false,
        array(RuTrackerAtomicOwnership::SENTINEL_REVIVED));
    $log = testCapturedAppLog(function () {
        RuTrackerUpdatePass::sweepReplacements(1790391624 + 3601);
    });
    strictAssertSame(0, count(sweepBranchRequestsForHash($old)),
        'a daemon restart cannot spend the same legacy authorization twice');
    strictAssertTrue(strpos($log, 'legacy_revival.json') !== false
        && strpos($log, 'manual') !== false,
        'the prestart or unknown outcome is an operator-visible hold');
});

upTest($suite, 'a lookalike or changed Yomi generation is not restarted', function () {
    foreach (array(
        'different predecessor' => array(str_repeat('A', 40), '1790391624'),
        'later manual check' => array('E6B624DE55F3622EB9551E92A93BCC6F8C4DAC09', '1790391625'),
    ) as $label => $case) {
        rXMLRPCRequest::reset();
        sweepScan(array(array($case[0], '', '', '', 0, 0, '1', $case[1],
            '0B0F0F15CBF33BE9741FCADE8BDC51FA7569080A')));
        RuTrackerUpdatePass::sweepReplacements(1790391624 + 3601);
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('branch')),
            $label . ': fingerprint alone cannot authorize a restart');
    }
});

upTest($suite, 'a concurrent manual check keeps the Yomi recovery claim', function () {
    rXMLRPCRequest::reset();
    $old = 'E6B624DE55F3622EB9551E92A93BCC6F8C4DAC09';
    $now = 1790391624 + 3601;
    sweepScan(array(array($old, '', '', '', 0, 0, '1', '1790391624',
        '0B0F0F15CBF33BE9741FCADE8BDC51FA7569080A')));
    $token = ruTrackerChecker::claimCheckForWorker($old, $now);
    strictAssertTrue(is_string($token), 'the competing check owns the hash');
    try {
        RuTrackerUpdatePass::sweepReplacements($now);
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.hash')),
            'recovery does not probe a successor while another check owns the predecessor');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('branch')),
            'recovery cannot restart a hash held by a manual check');
    } finally {
        ruTrackerChecker::releaseCheckForWorker($old, $token);
    }
});

upTest($suite, 'a still present Yomi successor leaves the old row stopped', function () {
    rXMLRPCRequest::reset();
    sweepScan(array(array('E6B624DE55F3622EB9551E92A93BCC6F8C4DAC09',
        '', '', '', 0, 0, '1', '1790391624',
        '0B0F0F15CBF33BE9741FCADE8BDC51FA7569080A')));
    rXMLRPCRequest::queue('d.hash', true, false,
        array('0B0F0F15CBF33BE9741FCADE8BDC51FA7569080A'));
    RuTrackerUpdatePass::sweepReplacements(1790391624 + 3601);
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('branch')),
        'a successor still in the client owns the recovery path');
});

upTest($suite, 'a spent Yomi recovery never restarts after a user stop', function () {
    rXMLRPCRequest::reset();
    $old = 'E6B624DE55F3622EB9551E92A93BCC6F8C4DAC09';
    sweepScan(array(array($old, '', '', '', 0, 0, '1', '1790391624',
        '0B0F0F15CBF33BE9741FCADE8BDC51FA7569080A')));
    rXMLRPCRequest::queue('d.hash', true, true, array(), 'invalid parameters: info-hash not found');
    rXMLRPCRequest::queue('d.get_local_id', true, false, array(str_repeat('A', 40)));
    rXMLRPCRequest::queue('branch', true, false,
        array(RuTrackerAtomicOwnership::SENTINEL_SPENT));
    $log = testCapturedAppLog(function () {
        RuTrackerUpdatePass::sweepReplacements(1790391624 + 3601);
    });
    strictAssertSame(1, count(sweepBranchRequestsForHash($old)),
        'the branch checks its durable spent marker');
    strictAssertTrue(strpos($log, 'legacy-strand recovery spent') !== false,
        'a later deliberate stop is reported without restarting');
    sweepAssertNoStandaloneOwnershipMutation('spent legacy recovery');
});

upTest($suite, 'an ambiguous legacy branch leaves a visible one-shot manual hold', function () {
    rXMLRPCRequest::reset();
    $old = 'E6B624DE55F3622EB9551E92A93BCC6F8C4DAC09';
    $new = '0B0F0F15CBF33BE9741FCADE8BDC51FA7569080A';
    sweepScan(array(array($old, '', '', '', 0, 0, '1', '1790391624', $new)));
    rXMLRPCRequest::queue('d.hash', true, true, array(), 'invalid parameters: info-hash not found');
    rXMLRPCRequest::queue('d.get_local_id', true, false, array(str_repeat('A', 40)));
    rXMLRPCRequest::queue('branch', false, false, array());
    $log = testCapturedAppLog(function () {
        RuTrackerUpdatePass::sweepReplacements(1790391624 + 3601);
    });
    strictAssertSame(1, count(sweepBranchRequestsForHash($old)), 'one attempt was sent');
    strictAssertTrue(isset(RuTrackerState::load('legacy_revival')['attempts'][$old]),
        'the uncertain reply does not retire its intent');
    strictAssertTrue(strpos($log, 'recovery unknown') !== false
        && strpos($log, 'legacy_revival.json') !== false
        && strpos($log, 'manual hold') !== false,
        'the ambiguous first response names the persisted manual hold');
});

upTest($suite, 'sweepReplacements ignores a row with no marker', function () {
    rXMLRPCRequest::reset();
    sweepScan(array(array(str_repeat('A', 40), '', '')));

    RuTrackerUpdatePass::sweepReplacements(1000);

    // Asserted on what was sent, not on a spelled-out pipeline key: the key
    // moves whenever a column is added or dropped, and a key that no longer
    // matches makes this assertion pass for the wrong reason -- which is
    // exactly what happened when the dead d.get_directory_base column went.
    strictAssertSame(1, count(rXMLRPCRequest::$requests),
        'an unmarked hash is foreign and must not cost even a read: only the fleet scan was sent');
    strictAssertSame('d.multicall', rXMLRPCRequest::$requests[0]['key'], 'and that one request IS the scan');
});

upTest($suite, 'sweepReplacements leaves a transaction younger than the lock window alone', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME);

    strictAssertSame(1, count(rXMLRPCRequest::$requests),
        'a transaction still inside the lock window may simply be in flight: nothing beyond the scan');
    strictAssertSame('d.multicall', rXMLRPCRequest::$requests[0]['key'], 'and that one request IS the scan');
});

// THE INCIDENT, reproduced: the predecessor is gone, so the commit did
// happen; the copy is stopped and closed with nothing hashed, so the
// activation did not.
upTest($suite, 'sweepReplacements finishes a stranded replacement whose predecessor is gone', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    sweepScan(array(array($hash, 'nonce', $old . '-started-1000')));
    sweepDetail(0, 0);
    // transport ok, daemon faults: torrentExists() reads that as "gone",
    // whereas a dead transport is "unknowable" and must never be acted on.
    rXMLRPCRequest::queue('d.hash', true, true, array());          // the predecessor is gone
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    foreach (rXMLRPCRequest::$requests as $request) {
        foreach ($request['commands'] as $command) {
            strictAssertTrue($command->command !== 'd.get_custom'
                || $command->params !== array($hash, 'chk-state'),
                'marked recovery reads ownership and run state, not an unused checker label');
        }
    }
    $probe = rXMLRPCRequest::requestsFor('d.hash');
    strictAssertSame(1, count($probe), 'the predecessor is probed exactly once');
    strictAssertSame($old, $probe[0]['commands'][0]->params, 'the probe reads the recorded predecessor, and only reads it');
    $act = sweepBranchRequestsForHash($hash);
    strictAssertSame(1, count($act), 'one atomic activation attempt per cycle: the cycle is the retry loop');
    strictAssertTrue(strpos($act[0]['commands'][0]->params[1], 'chk-replacement') !== false
        && strpos($act[0]['commands'][0]->params[1], 'chk-replaces') !== false,
        'activation and ownership-key clear share one exact-generation branch');
    strictAssertTrue(strpos($act[0]['commands'][0]->params[1], 'd.get_state=') !== false
        && strpos($act[0]['commands'][0]->params[1], 'd.is_open=') !== false,
        'the branch includes the observed stopped/closed projection');
    sweepAssertNoStandaloneOwnershipMutation('stranded activation');
});

upTest($suite, 'sweepReplacements opens a recorded paused predecessor without starting it', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $record = str_repeat('B', 40) . '-open-1000';
    sweepScan(array(array($hash, 'nonce', $record)));
    sweepDetail(0, 0, 0, 0, 0, '', '0', 'nonce', $record);
    // transport ok, daemon faults: torrentExists() reads that as "gone",
    // whereas a dead transport is "unknowable" and must never be acted on.
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    $branches = sweepBranchRequestsForHash($hash);
    strictAssertSame(1, count($branches), 'a paused predecessor is restored and its transaction closed atomically');
    strictAssertTrue(strpos($branches[0]['commands'][0]->params[2], 'd.open=') !== false,
        'the atomic action opens the replacement');
    strictAssertTrue(strpos($branches[0]['commands'][0]->params[2], 'd.start=') === false,
        'a paused predecessor policy must never start it');
    sweepAssertNoStandaloneOwnershipMutation('paused replacement activation');
});

upTest($suite, 'sweepReplacements never resurrects a replacement whose predecessor the user had stopped', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $record = str_repeat('B', 40) . '-stopped-1000';
    sweepScan(array(array($hash, 'nonce', $record)));
    sweepDetail(0, 0, 0, 0, 0, '', '0', 'nonce', $record);
    // transport ok, daemon faults: torrentExists() reads that as "gone",
    // whereas a dead transport is "unknowable" and must never be acted on.
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_CLEARED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(false, sweepBranchOpens($hash), 'a stopped predecessor stays stopped through the guarded command');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open')), 'no standalone open either');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')), 'and is certainly never started');
    strictAssertSame(1, count(sweepBranchRequestsForHash($hash)),
        'the exact transaction is finished atomically: leaving it stopped was the intended outcome');
    strictAssertTrue(strpos(sweepBranchRequestsForHash($hash)[0]['commands'][0]->params[3], 'd.get_state=') !== false
        && strpos(sweepBranchRequestsForHash($hash)[0]['commands'][0]->params[3], 'd.is_open=') !== false,
        'the stopped/closed projection is checked in the same clear branch');
});

upTest($suite, 'sweepReplacements does not restart a copy that has been opened since it was staged', function () {
    // hashed chunks, bytes on disk, or the complete flag: each alone proves
    // somebody opened the copy after the crash and stopped it again, so the
    // current run state is their decision, not ours. One case per signal --
    // a combined fixture would let any single disjunct be deleted unnoticed.
    foreach (array(
        'hashed chunks' => array(42, 0, 0),
        'completed bytes' => array(0, 1024, 0),
        'the complete flag' => array(0, 0, 1),
    ) as $signal => $detail) {
        rXMLRPCRequest::reset();
        $hash = str_repeat('A', 40);
        sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));
        sweepDetail(0, 0, $detail[0], $detail[1], $detail[2], '', '1000');
        // transport ok, daemon faults: torrentExists() reads that as "gone",
        // whereas a dead transport is "unknowable" and must never be acted on.
        rXMLRPCRequest::queue('d.hash', true, true, array());
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_CLEARED));

        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

        strictAssertSame(false, sweepBranchOpens($hash),
            $signal . ' alone must stop guarded activation');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')),
            $signal . ' also prevents standalone activation');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open')), 'nor may it be reopened');
        $writes = sweepBranchRequestsForHash($hash);
        strictAssertSame(1, count($writes), 'the transaction is closed all the same');
        strictAssertTrue(strpos($writes[0]['commands'][0]->params[1], 'chk-replacement') !== false,
            'by atomically clearing the exact keys, not by labelling');
    }
});

// A d.get_completed_bytes above PHP_INT_MAX is a WELL-FORMED reading, not a
// corrupt one: on a 32-bit build that is every torrent past 2 GiB, and every
// $req->val slot arrives as a string. Funnelled through the canonical
// nonnegative parser its roundtrip check failed, inspectMarkedRow() returned
// before any branch ran, and the staged row's keys were never retired --
// cycle after cycle, for ever. S06 makes MALFORMED input fail closed; it must
// not make a legitimate byte counter fail at all.
upTest($suite, 'a byte counter wider than the platform integer still finishes the transaction', function () {
    foreach (array(
        'just past a 32-bit signed counter' => '2147483648',
        'just past a 64-bit signed counter' => '9223372036854775808',
        'a genuinely huge library file'     => '18446744073709551615',
    ) as $label => $bytes) {
        rXMLRPCRequest::reset();
        $hash = str_repeat('A', 40);
        sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));
        sweepDetail(0, 0, 0, $bytes, 0, '', '1000');
        // transport ok, daemon faults: torrentExists() reads that as "gone".
        rXMLRPCRequest::queue('d.hash', true, true, array());
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_CLEARED));

        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

        strictAssertSame(false, sweepBranchOpens($hash),
            $label . ': bytes on disk still prevent guarded activation');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')),
            $label . ': no standalone activation either');
        strictAssertSame(1, count(sweepBranchRequestsForHash($hash)),
            $label . ': and the staged replacement keys are retired rather than left for ever');
    }
});

// The record-less branch's whole effect is one diagnostic line, and the case
// it exists for is a row whose readings an operator cannot interpret alone.
// Hoisting the canonical parse of every counter ABOVE that branch silenced it
// exactly then: the sweep returned before the only thing it had to say.
upTest($suite, 'the record-less diagnostic still fires for a row whose counters do not parse', function () {
    foreach (array(
        'an unparsable run state'         => array('state' => 'what', 'bytes' => 0),
        'an unparsable chunk count'       => array('state' => 0, 'bytes' => 0, 'hashed' => '01'),
        'a byte counter past PHP_INT_MAX' => array('state' => 0, 'bytes' => '9223372036854775808'),
    ) as $label => $case) {
        $hash = str_repeat('A', 40);
        $log = upCapturedLog(function () use ($hash, $case) {
            rXMLRPCRequest::reset();
            sweepScan(array(array($hash, 'nonce', '')));
            sweepDetail($case['state'], 0, isset($case['hashed']) ? $case['hashed'] : 0,
                $case['bytes'], 0, '', '1000', 'nonce', '');
            RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);
        });

        strictAssertTrue(strpos($log, 'carries a replacement marker with no record') !== false,
            $label . ': the operator still gets the line, saw: ' . $log);
        strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'),
            'this refusal authorizes no guarded ownership action');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom')),
            $label . ': and it is still only a line -- nothing is written');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom')),
            $label . ': nothing is cleared either');
    }
});

// The live-guard must fire on EITHER half of the reading: open-but-stopped
// (ruTorrent's pause) is just as much somebody's run state as started.
// "Finished" is decided against the RECORD, not against a label or a bare
// "is it running": a row that already answers what its record asked for is
// done, whoever put it in that state.
upTest($suite, 'a row that already answers its record is retired', function () {
    // The predecessor was PAUSED, and the replacement is open: satisfied.
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $record = str_repeat('B', 40) . '-open-1000';
    sweepScan(array(array($hash, 'nonce', $record)));
    sweepDetail(0, 1, 0, 0, 0, '', '1000', 'nonce', $record);
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_CLEARED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);
    strictAssertNoRpcCommand('d.open', 'retiring recovery must preserve the observed run state');
    strictAssertNoRpcCommand('d.start', 'retiring recovery must preserve the observed run state');

    strictAssertSame(1, count(rXMLRPCRequest::requestsFor('d.hash')),
        'a satisfied record still proves commit state before reconciling cleanup');
    strictAssertSame(1, count(sweepBranchRequestsForHash($hash)),
        'its keys are retired exactly like a running row\'s');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')), 'and nothing is started');

    // A record asking for "started", answered by a started row: also done,
    // even though its final clear was evidently lost.
    rXMLRPCRequest::reset();
    sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));
    sweepDetail(1, 1, 0, 0, 0, '', '1000');
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_CLEARED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);
    strictAssertNoRpcCommand('d.open', 'retiring recovery must preserve the observed run state');
    strictAssertNoRpcCommand('d.start', 'retiring recovery must preserve the observed run state');
    strictAssertSame(1, count(sweepBranchRequestsForHash($hash)),
        'a started record answered by a started row is finished');
});

// The activation verdict must be read from the column the record asks about:
// a started-record row confirmed only by d.is_open is NOT done.
upTest($suite, 'sweepReplacements judges a started record on d.get_state, never on d.is_open alone', function () {
    // Open but not started after the atomic activation attempt: keep the keys.
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));
    sweepDetail(0, 0);
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_UNCONFIRMED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(1, count(sweepBranchRequestsForHash($hash)), 'exactly one conditional activation attempt');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom')),
        'open-but-not-started remains owned and retryable; no unguarded error label or key clear');

    // Started but still closed (a scheduler-queued start): that IS satisfied.
    rXMLRPCRequest::reset();
    sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));
    sweepDetail(0, 0);
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(1, count(sweepBranchRequestsForHash($hash)),
        'd.get_state answering 1 lets the same atomic branch clear the exact generation');
});

// The legacy (record-less) branch has its own age gate on chk-stime: a row
// staged recently, or one with no stime at all, may simply be in flight.
upTest($suite, 'sweepReplacements defers the legacy diagnostic until its recorded age is known', function () {
    foreach (array(
        'no stime at all' => '0',
        'staged just inside the window' => (string) (5000),
    ) as $label => $stime) {
        rXMLRPCRequest::reset();
        $hash = str_repeat('A', 40);
        sweepScan(array(array($hash, 'nonce', '')));
        sweepDetail(0, 0, 0, 0, 0, '', $stime, 'nonce', '');

        $log = upCapturedLog(function () {
            RuTrackerUpdatePass::sweepReplacements(5000 + 10);
        });
        strictAssertTrue(strpos($log, 'changed between the fleet scan and now') === false,
            $label . ': the detailed record must agree with the fleet record');
        strictAssertTrue(strpos($log, 'carries a replacement marker with no record') === false,
            $label . ': an absent or recent stamp does not report an aged legacy strand');

        strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'),
            'this refusal authorizes no guarded ownership action');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom')),
            $label . ': nothing may be labelled');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom')),
            $label . ': and nothing cleared');
    }
});

// --- The revive half of the stranded-transaction story -----------------------
//
// A crash BEFORE the commit erase leaves the predecessor in the client but
// stopped and closed -- outside the seeding view, where no check will ever
// find it. The sweep restores its recorded run state (once) so its own check
// can redo the replacement; the staged copy's keys stay untouched throughout.

// The flag is the whole protection, so losing it costs the user's next stop:
// unmarked, that stop reads as the crash signature and gets revived over. A
// blip on one d.set_custom is not a reason to give the protection up.
upTest($suite, 'unconfirmed predecessor revival retains staged recovery without standalone mutations', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    sweepScan(array(array($hash, 'nonce', $old . '-started-1000')));
    sweepDetail(0, 0);
    rXMLRPCRequest::queue('d.hash', true, false, array($old));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_UNCONFIRMED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(1, count(sweepBranchRequestsForHash($old)),
        'the combined revive+stamp operation is attempted exactly once');
    strictAssertSame(0, count(sweepBranchRequestsForHash($hash)),
        'the staged generation remains when revival was not confirmed');
    sweepAssertNoStandaloneOwnershipMutation('unconfirmed revival');
});

// The flag is spent per TRANSACTION, not per torrent: it carries the staging
// stamp of the strand it was spent on. Nothing ever clears it, so testing it
// for mere non-emptiness disabled the revival path on that torrent for good --
// a later, unrelated replacement stranding the same way would be refused on
// evidence about a transaction long gone.
upTest($suite, 'the one revival is spent per transaction, not per torrent', function () {
    foreach (array(
        'the same transaction, revived before' => array('flag' => '1000', 'revived' => 0),
        'a later, unrelated transaction'       => array('flag' => '500',  'revived' => 1),
    ) as $label => $case) {
        rXMLRPCRequest::reset();
        $hash = str_repeat('A', 40);
        $old = str_repeat('B', 40);
        sweepScan(array(array($hash, 'nonce', $old . '-started-1000')));
        sweepDetail(0, 0);
        rXMLRPCRequest::queue('d.hash', true, false, array($old));
        $reviveSentinel = $case['flag'] === '1000'
            ? RuTrackerAtomicOwnership::SENTINEL_SPENT
            : RuTrackerAtomicOwnership::SENTINEL_REVIVED;
        rXMLRPCRequest::queue('branch', true, false, array($reviveSentinel));
        if ($reviveSentinel === RuTrackerAtomicOwnership::SENTINEL_SPENT)
            rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_CLEARED));
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ERASED));

        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

        strictAssertSame($case['revived'] ? 1 : 2, count(sweepBranchRequestsForHash($old)),
            $label . ': a spent strand closes its predecessor generation; a new strand revives once');
        strictAssertSame(1, count(sweepBranchRequestsForHash($hash)),
            $label . ': settled revival outcomes discard the exact staged generation');
        sweepAssertNoStandaloneOwnershipMutation($label);
    }
});

// A staged copy is the marker by which a stranded transaction can be found at
// all -- and nothing more. Once the predecessor is up, it carries everything
// needed to redo the replacement, while the copy sitting at the successor hash
// BLOCKS that redo: begin() finds an item already at the hash it means to
// fetch, sees the replacement marker and hands the transaction back to this
// sweep, which hands it back to the predecessor's check. Neither ever acts.
upTest($suite, 'a staged copy is discarded even when its record says the predecessor was stopped', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    sweepScan(array(array($hash, 'nonce', $old . '-stopped-1000')));
    sweepDetail(0, 0, 0, 0, 0, '', '0', 'nonce', $old . '-stopped-1000');
    rXMLRPCRequest::queue('d.hash', true, false, array($old));   // the predecessor is still there
    rXMLRPCRequest::queue(array('d.get_state', 'd.is_open', 'd.get_custom'), true, false,
        array(0, 0, $hash . '-stopped-1000'));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_CLEARED));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ERASED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);
    strictAssertNoRpcCommand('d.open', 'retiring recovery must preserve the observed run state');
    strictAssertNoRpcCommand('d.start', 'retiring recovery must preserve the observed run state');

    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')),
        'a torrent the user had stopped is not resurrected by its replacement');
    strictAssertSame(1, count(sweepBranchRequestsForHash($old)),
        'the stopped predecessor relinquishes only this exact recovery generation');
    strictAssertSame(1, count(sweepBranchRequestsForHash($hash)),
        'then the exact staged copy goes, or nothing can ever redo it');
    sweepAssertNoStandaloneOwnershipMutation('stopped-policy cleanup');
});

upTest($suite, 'a staged copy whose predecessor is up is discarded, so the redo has a clear field', function () {
    foreach (array(
        'the predecessor was already running' => array('state' => array(1, 1), 'revived' => 0),
        'the sweep had to revive it'          => array('state' => array(0, 0), 'revived' => 1),
    ) as $label => $case) {
        rXMLRPCRequest::reset();
        $hash = str_repeat('A', 40);
        $old = str_repeat('B', 40);
        sweepScan(array(array($hash, 'nonce', $old . '-started-1000')));
        sweepDetail(0, 0);
        rXMLRPCRequest::queue('d.hash', true, false, array($old));
        if ($case['revived']) {
            rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_REVIVED));
        } else {
            rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_SKIPPED));
            rXMLRPCRequest::queue(array('d.get_state', 'd.is_open', 'd.get_custom', 'd.get_custom'), true, false,
                array(1, 1, '', $hash . '-started-1000'));
            rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_CLEARED));
        }
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ERASED));

        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

        strictAssertSame($case['revived'] ? 1 : 2, count(sweepBranchRequestsForHash($old)),
            $label . ': stopped predecessor revives once; running predecessor only closes its generation');
        strictAssertSame(1, count(sweepBranchRequestsForHash($hash)),
            $label . ': the exact staged copy is discarded either way');
        sweepAssertNoStandaloneOwnershipMutation($label);
    }
});

upTest($suite, 'sweepReplacements defers when the predecessor probe cannot be answered', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));
    sweepDetail(0, 0);
    // no d.hash response queued: the transport itself fails

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'),
        'this refusal authorizes no guarded ownership action');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')), 'an unknowable fact is never acted on');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom')), 'and nothing is cleared');
});

// Everything sweepMarkedRow does is irreversible -- it erases the staged copy,
// or starts a download -- and the marker it acts on came from a fleet scan
// several round trips earlier. batch_check.php takes no cycle lock, so a
// concurrent createTorrent() can finish that transaction and stage a NEW one
// at the same hash in between; acting on the stale reading would erase a live
// transaction's only marker.
upTest($suite, 'a row that changed between the scan and the act is left to whoever owns it now', function () {
    foreach (array(
        'the marker is gone'      => array('marker' => '',      'record' => str_repeat('B', 40) . '-started-1000'),
        'a different transaction' => array('marker' => 'other',  'record' => str_repeat('C', 40) . '-started-9999'),
        'the same one, re-staged' => array('marker' => 'nonce',  'record' => str_repeat('B', 40) . '-started-9999'),
        'marker generation only changed' => array('marker' => 'nonce-B', 'record' => str_repeat('B', 40) . '-started-1000'),
        'run token changed in the same second' => array('marker' => 'nonce', 'record' => str_repeat('B', 40) . '-open-1000'),
    ) as $label => $case) {
        rXMLRPCRequest::reset();
        $hash = str_repeat('A', 40);
        $old = str_repeat('B', 40);
        sweepScan(array(array($hash, 'nonce', $old . '-started-1000')));
        sweepDetail(0, 0, 0, 0, 0, '', '1000', $case['marker'], $case['record']);

        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

        strictAssertSame(2, count(rXMLRPCRequest::$requests),
            $label . ': the scan and the re-read, and then nothing');
        foreach (array('d.erase', 'd.open|d.start', 'd.set_custom|d.set_custom') as $key)
            strictAssertSame(0, count(rXMLRPCRequest::requestsFor($key)),
                $label . ': nothing irreversible on a reading that no longer holds');
    }

    // And the row that has NOT changed is acted on exactly as before.
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    sweepScan(array(array($hash, 'nonce', $old . '-started-1000')));
    sweepDetail(0, 0, 0, 0, 0, '', '1000', 'nonce', $old . '-started-1000');
    rXMLRPCRequest::queue('d.hash', true, false, array($old));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_SKIPPED));
    rXMLRPCRequest::queue(array('d.get_state', 'd.is_open', 'd.get_custom', 'd.get_custom'), true, false,
        array(1, 1, '', $hash . '-started-1000'));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_CLEARED));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ERASED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);
    strictAssertSame(1, count(sweepBranchRequestsForHash($hash)), 'an unchanged staged row is still swept atomically');
});

upTest($suite, 'discarding a staged copy revalidates its exact transaction generation', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    sweepScan(array(array($hash, 'nonce-a', $old . '-started-1000')));
    sweepDetail(0, 0, 0, 0, 0, '', '1000', 'nonce-a', $old . '-started-1000');
    rXMLRPCRequest::queue('d.hash', true, false, array($old));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_REVIVED));
    // A concurrent replacement staged a new generation at the same hash
    // after the predecessor revival was confirmed, so the atomic erase skips.
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_SKIPPED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    $cleanup = sweepBranchRequestsForHash($hash);
    strictAssertSame(1, count($cleanup), 'the marker and inheritance record are checked at the final erase boundary');
    strictAssertTrue(strpos($cleanup[0]['commands'][0]->params[1], sweepFixtureMarker('nonce-a')) !== false
        && strpos($cleanup[0]['commands'][0]->params[1], $old . '-started-1000') !== false,
        'the branch is pinned to the exact old generation');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.erase')),
        'the fresh generation is left to the transaction that owns it');
});

upTest($suite, 'sweepReplacements clears the keys of a marked row that is already live', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    $record = $old . '-started-1000';
    sweepScan(array(array($hash, 'nonce', $record)));
    sweepDetail(1, 1, 100, 500, 1, '', '1000', 'nonce', $record);
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_CLEARED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);
    strictAssertNoRpcCommand('d.open', 'retiring recovery must preserve the observed run state');
    strictAssertNoRpcCommand('d.start', 'retiring recovery must preserve the observed run state');

    $writes = sweepBranchRequestsForHash($hash);
    strictAssertSame(1, count($writes),
        'a running marked torrent is a finished replacement whose final clear was lost -- including one a human started by hand');
    strictAssertTrue(strpos($writes[0]['commands'][0]->params[1], 'chk-replacement') !== false
        && strpos($writes[0]['commands'][0]->params[1], 'chk-replaces') !== false,
        'the branch atomically checks and clears both exact ownership values');
    strictAssertTrue(strpos($writes[0]['commands'][0]->params[3], 'd.get_state=') !== false
        && strpos($writes[0]['commands'][0]->params[3], 'd.is_open=') !== false,
        'the observed live projection is checked at the clear boundary');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open')), 'its run state is somebody else\'s decision');
});

upTest($suite, 'a live marker-only row retains ownership keys and performs no run action', function () {
    rXMLRPCRequest::reset();
	$hash = str_repeat('A', 40);
	sweepScan(array(array($hash, 'nonce', '')));
	sweepDetail(1, 1, 100, 500, 1, '', '1000', 'nonce', '');

	RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

	strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'),
	    'this refusal authorizes no guarded ownership action');
	strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom')),
		'marker-only ownership authorizes no write to a possibly re-added occupant');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.erase')),
        'marker-only ownership never authorizes erase');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')),
        'marker-only ownership never authorizes start');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open')),
        'marker-only ownership never authorizes open');
});

// The legacy orphan: marked, but staged before the record existed. Its
// predecessor and intended run state are unrecoverable, so it is observable
// only in the debug log; a post-probe state write could hit a re-added row.
upTest($suite, 'sweepReplacements only logs a record-less stranded row', function () {
	rXMLRPCRequest::reset();
	$hash = str_repeat('A', 40);
	sweepScan(array(array($hash, 'nonce', '')));
	sweepDetail(0, 0, 0, 0, 0, '', '1000', 'nonce', '');

	RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

	strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'),
	    'this refusal authorizes no guarded ownership action');
	strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.hash')), 'there is no predecessor to probe');
	strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open')), 'and no intent to act on');
	strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')), 'nothing is started');
	strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom')),
		'no diagnostic write may race a same-hash replacement after the probe');
});

upTest($suite, 'sweepReplacements retains an owned copy carrying an rTorrent message', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));
    sweepDetail(0, 0, 0, 0, 0, 'Tracker: [Failure reason "torrent not registered"]', '1000');
    // transport ok, daemon faults: torrentExists() reads that as "gone",
    // whereas a dead transport is "unknowable" and must never be acted on.
    rXMLRPCRequest::queue('d.hash', true, true, array());

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')), 'a copy the daemon is already unhappy about is not started blind');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom')),
        'no unguarded error write can race a newer ownership generation');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('branch')),
        'the daemon message authorizes neither activation nor cleanup');
});

upTest($suite, 'a daemon error retains ownership even when opened counters are present', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));
    sweepDetail(0, 0, 1, 0, 0, 'File error: permission denied', '1000');
    rXMLRPCRequest::queue('d.hash', true, true, array());

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom')),
        'the daemon error remains recoverable without an unguarded label write');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('branch')),
        'ownership keys are retained and no run action is attempted');
});

upTest($suite, 'sweepReplacements keeps the keys when the activation cannot be verified', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));
    sweepDetail(0, 0);
    // transport ok, daemon faults: torrentExists() reads that as "gone",
    // whereas a dead transport is "unknowable" and must never be acted on.
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_UNCONFIRMED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(1, count(sweepBranchRequestsForHash($hash)), 'one atomic activation was attempted');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom')),
        'unconfirmed activation keeps the ownership keys without an unguarded error write');
    sweepAssertNoStandaloneOwnershipMutation('unconfirmed stranded activation');
});

// Scoped deliberately: this is the branch where the recorded predecessor is
// GONE. The sweep does erase in another branch -- a staged copy whose
// predecessor is back up is discarded so the redo has a clear field -- so a
// name promising "never erases anything" would be a false universal rule and
// could invite someone to break the correct branch.
upTest($suite, 'with the predecessor gone, the sweep neither erases, stops nor closes', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    sweepScan(array(
        array($hash, 'nonce', str_repeat('B', 40) . '-started-1000'),
        array(str_repeat('C', 40), 'nonce2', ''),
    ));
    sweepDetail(0, 0);
    // transport ok, daemon faults: torrentExists() reads that as "gone",
    // whereas a dead transport is "unknowable" and must never be acted on.
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));
    sweepDetail(0, 0, 0, 0, 0, '', '1000', 'nonce2', '');
    rXMLRPCRequest::queue(array('d.set_custom', 'd.set_custom'), true, false, array());

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    foreach (array('d.erase', 'd.stop', 'd.close') as $command)
        strictAssertNoRpcCommand($command, 'the sweep must never erase, stop or close a download');
});

// Also scoped to the predecessor-gone branch. The recovery branch writes
// chk-revived on the PREDECESSOR by design, so "only ever writes to the hash
// carrying the marker" is not a rule the sweep as a whole obeys.
upTest($suite, 'with the predecessor gone, the sweep writes only to the hash carrying the marker', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $old = str_repeat('B', 40);
    sweepScan(array(array($hash, 'nonce', $old . '-started-1000')));
    sweepDetail(0, 0);
    // transport ok, daemon faults: torrentExists() reads that as "gone",
    // whereas a dead transport is "unknowable" and must never be acted on.
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(1, count(sweepBranchRequestsForHash($hash)),
        'the replacement itself receives the one ownership-sensitive action');
    strictAssertSame(0, count(sweepBranchRequestsForHash($old)),
        'the recorded predecessor is an input to a read, never a write target');
    sweepAssertNoStandaloneOwnershipMutation('predecessor-gone activation target');
});

upTest($suite, 'sweepReplacements writes nothing when the fleet scan itself fails', function () {
    rXMLRPCRequest::reset();
    // A failed scan that nonetheless carries a full, well-formed marked row.
    // Queueing nothing would have proved nothing: the double answers an
    // unqueued request with an EMPTY value list, so the row loop could not
    // run even with the success() guard deleted. In production a faulting
    // member injects faultCode/faultString into the flat list, so values
    // ARE present on a failed scan -- and acting on them would start and
    // label downloads picked out of a fault message.
    $hash = str_repeat('A', 40);
    $record = str_repeat('B', 40) . '-started-1000';
    rXMLRPCRequest::queue('d.multicall', true, true,
        array($hash, sweepFixtureMarker('nonce'), $record, '', '0', '0', '2', '1000', '', ''));
    sweepDetail(0, 0, 0, 0, 0, '', '1000', 'nonce', $record);
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    strictAssertSame(1, count(rXMLRPCRequest::$requests), 'it asks once and gives up');
});


upTest($suite, 'sweepReplacements refuses an incomplete fleet without acting on its complete prefix', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    $record = str_repeat('B', 40) . '-started-1000';
    rXMLRPCRequest::queue('d.multicall', true, false,
        array($hash, sweepFixtureMarker('nonce'), $record, '', '0', '0', '2', '1000', '', '', 'partial'));
    sweepDetail(0, 0, 0, 0, 0, '', '1000', 'nonce', $record);
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    $log = testCapturedAppLog(function () {
        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);
    });

    strictAssertSame(1, count(rXMLRPCRequest::$requests),
        'an incomplete fleet authorizes no per-torrent recovery even for its complete prefix');
    strictAssertTrue(strpos($log, 'fleet scan failed; recovery deferred') !== false,
        'the incomplete scan is visibly deferred without guessing its missing cells');
});


// --- Settled verdicts rest instead of burning the probe budget hourly --------

upTest($suite, 'a settled DELETED/ABSORBED verdict is not re-litigated until its recheck clock runs out', function () {
    foreach (array(ruTrackerChecker::STE_DELETED, ruTrackerChecker::STE_ABSORBED) as $settled) {
        // Fresh verdict: skipped outright -- no dispatch, no state write, and
        // most importantly no announce probe drawn from the shared budget.
        $values = upRow(str_repeat('A', 40), 6, 'bt.t-ru.org', (string) $settled, '', '', '', '', (string) time());
        $rows = RuTrackerUpdatePass::parseMulticall($values);
        $ran = array();
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use (&$ran) { $ran[] = $hash; });
        rXMLRPCRequest::reset();
        $result = RuTrackerUpdatePass::run($rows);
        strictAssertSame(array(), $ran, 'state ' . $settled . ': a fresh settled verdict rests');
        strictAssertSame(array(), rXMLRPCRequest::$requests, 'and costs nothing at all');

        // The same verdict past SETTLED_RECHECK: dispatched again, so a topic
        // that was restored on the tracker (or judged wrongly) heals itself.
        $values = upRow(str_repeat('A', 40), 6, 'bt.t-ru.org', (string) $settled, '', '', '', '',
            (string) (time() - RuTrackerUpdatePass::SETTLED_RECHECK - 1));
        $rows = RuTrackerUpdatePass::parseMulticall($values);
        $ran = array();
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use (&$ran) { $ran[] = $hash; });
        rXMLRPCRequest::reset();
        RuTrackerUpdatePass::run($rows);
        strictAssertSame(array(str_repeat('A', 40)), $ran,
            'state ' . $settled . ': past the recheck clock the full chain runs again');
    }
});

// Opening without starting is an unfinished activation, even when that open
// has already populated the progress counters.
upTest($suite, 'an unfinished activation resumes after opening populated its progress counters', function () {
    rXMLRPCRequest::reset();
    $hash = str_repeat('A', 40);
    sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));
    sweepDetail(0, 1, 42, 1024, 1, '', '1000');
    rXMLRPCRequest::queue('d.hash', true, true, array());
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

    RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

    $act = sweepBranchRequestsForHash($hash);
    strictAssertSame(1, count($act), 'the unfinished activation is retried once atomically');
    strictAssertTrue(strpos($act[0]['commands'][0]->params[1], 'value=0') !== false
        && strpos($act[0]['commands'][0]->params[1], 'value=1') !== false,
        'the exact observed state/open projection guards the retry');
    strictAssertSame(true, sweepBranchOpens($hash), 'progress counters do not retire an unfinished activation');
    strictAssertTrue(strpos($act[0]['commands'][0]->params[2], 'd.start=') !== false,
        'the resumed transaction still needs its recorded started state');
    sweepAssertNoStandaloneOwnershipMutation('unfinished activation');
});

// A label added after a torrent settled must take effect on the next cycle,
// not when the week-long recheck clock happens to run out.
upTest($suite, 'a freshly ignored label beats the settled-verdict gate', function () {
    $GLOBALS['ignoreLabels'] = array('tv-sonarr');
    try {
        $values = upRow(str_repeat('A', 40), 6, 'bt.t-ru.org', (string) ruTrackerChecker::STE_DELETED,
            '', 'tv-sonarr', '', '', (string) time());
        $rows = RuTrackerUpdatePass::parseMulticall($values);
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) { throw new RuntimeException('must not run'); });
        rXMLRPCRequest::reset();
        upQueueProjection($rows);
        RuTrackerUpdatePass::run($rows);

        $writes = upGuardedWrites();
        strictAssertSame(1, count($writes), 'the ignored label is written through');
        upAssertGuardedField($writes[0], 'chk-state', ruTrackerChecker::STE_IGNORED,
            'as STE_IGNORED, not left at DELETED for a week');
    } finally {
        unset($GLOBALS['ignoreLabels']);
    }
});

// A settled DELETED row keeps answering 'candidate' by design -- its announce
// is meant to fail. Counting those into the fuse let a handful of dead topics
// hold their host tripped for good, and a tripped host is one where no REAL
// candidate is ever investigated.
upTest($suite, 'settled verdicts are not evidence of an outage: the fuse ignores them', function () {
    $values = array();
    // Three dead topics, long settled, plus one genuine live candidate.
    for ($i = 0; $i < 3; $i++)
        $values = array_merge($values, upRow(str_repeat(chr(65 + $i), 40), 6, 'bt.t-ru.org',
            (string) ruTrackerChecker::STE_DELETED, '', '', '', '', (string) time()));
    $values = array_merge($values, upRow(str_repeat('Z', 40), 6));
    $rows = RuTrackerUpdatePass::parseMulticall($values);

    $ran = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use (&$ran) { $ran[] = $hash; });
    rXMLRPCRequest::reset();
    $result = RuTrackerUpdatePass::run($rows);

    strictAssertSame(array(), $result['fused'],
        'three dead topics must not trip the host they are dead on');
    strictAssertSame(array(str_repeat('Z', 40)), $ran,
        'and the live candidate is still investigated');
});

// The settled gate is about RuTracker's own verdicts. Other handlers write the
// same state numbers, and their torrents reach this pass too -- they must keep
// getting their own handler every cycle.
upTest($suite, 'the settled gate does not freeze another tracker\'s torrent', function () {
    $values = upRow(str_repeat('A', 40), 6, 'tracker.nnmclub.to',
        (string) ruTrackerChecker::STE_DELETED, '', '', '', '', (string) time());
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    $ran = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use (&$ran) { $ran[] = $hash; });
    rXMLRPCRequest::reset();
    RuTrackerUpdatePass::run($rows);

    strictAssertSame(array(str_repeat('A', 40)), $ran,
        'a non-RuTracker torrent goes to its own handler, settled state or not');
});

upTest($suite, 'the settled gate rests foreign tracker torrent when superseded', function () {
    $values = upRow(str_repeat('A', 40), 6, 'tracker.nnmclub.to',
        (string) ruTrackerChecker::STE_NOT_NEED, '', '', '',
        ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . str_repeat('B', 40), (string) time());
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    $ran = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use (&$ran) { $ran[] = $hash; });
    rXMLRPCRequest::reset();
    RuTrackerUpdatePass::run($rows);

    strictAssertSame(array(), $ran,
        'a superseded foreign tracker torrent rests instead of repeating requests hourly');
});

upTest($suite, 'an ignored label clears the sentence the previous verdict left behind', function () {
    $GLOBALS['ignoreLabels'] = array('tv-sonarr');
    try {
        $values = upRow(str_repeat('A', 40), 6, 'bt.t-ru.org', '3', '', 'tv-sonarr', '', 'deleting|2/3');
        $rows = RuTrackerUpdatePass::parseMulticall($values);
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) { throw new RuntimeException('must not run'); });
        rXMLRPCRequest::reset();
        upQueueProjection($rows);
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));
        RuTrackerUpdatePass::run($rows);

        $writes = upGuardedWrites();
        strictAssertSame(1, count($writes), 'state, time and message are written once');
        upAssertGuardedField($writes[0], 'chk-state', ruTrackerChecker::STE_IGNORED, 'as STE_IGNORED');
        upAssertGuardedField($writes[0], 'chk-msg', '',
            'the same branch clears the stale "deleting|2/3" sentence');
    } finally {
        unset($GLOBALS['ignoreLabels']);
    }
});

// Committing the feed's ETag before the feed has been APPLIED means a cycle
// that dies in between answers every later 304 with "unchanged" while never
// having used the feed -- the map it carried is lost until the tracker's own
// ETag moves, which for this feed is hours.
upTest($suite, 'the feed ETag is committed only once the feed has been applied', function () {
    Snoopy::reset();
    rXMLRPCRequest::reset();

    // The feed arrives and parses, but the fleet cannot be read, so
    // nothing was applied.
    Snoopy::queue(200, upFeed(), array('ETag: "v9"'));
    rXMLRPCRequest::queue('d.multicall', false, false, array());
    RuTrackerUpdatePass::pollFeed();
    strictAssertTrue(!isset(RuTrackerState::load('updatepass')['feed_etag']),
        'an unapplied feed leaves no ETag behind');

    // The same feed applied: now the ETag may stand for it.
    Snoopy::queue(200, upFeed(), array('ETag: "v9"'));
    rXMLRPCRequest::queue('d.multicall', true, false, array(str_repeat('A', 40), '100', ''));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('100', ''));
    rXMLRPCRequest::queue('branch', true, false, array('APPLIED'));
    RuTrackerUpdatePass::pollFeed();
    strictAssertSame('v9', trim(RuTrackerState::load('updatepass')['feed_etag'], '"'),
        'an applied feed records its ETag');

    // A resolution the fleet accepted but could not store is not applied
    // either: the fleet read succeeds, the write does not. Committing the
    // ETag over it would answer every later 304 with "unchanged" for a
    // map that never landed.
    Snoopy::queue(200, upFeed(), array('ETag: "v10"'));
    rXMLRPCRequest::queue('d.multicall', true, false, array(str_repeat('A', 40), '100', ''));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('100', ''));
    rXMLRPCRequest::queue('branch', false, false, array());
    $writesBefore = count(rXMLRPCRequest::requestsFor('branch'));
    RuTrackerUpdatePass::pollFeed();
    strictAssertSame($writesBefore + 1, count(rXMLRPCRequest::requestsFor('branch')),
        'the failed setter is actually sent after its current-mapping read succeeds');
    strictAssertTrue(isset(RuTrackerState::load('forumindex')['forum_pending'][100][str_repeat('A', 40)]),
        'the lost setter reply leaves its mapping intent pending');
    strictAssertSame('v9', trim(RuTrackerState::load('updatepass')['feed_etag'], '"'),
        'a lost write withholds the ETag, so the next cycle may redo it');

    // An empty feed, on the other hand, IS applied -- there was nothing
    // in it to write -- and must still commit, or the plugin refetches
    // the whole feed unconditionally forever.
    Snoopy::queue(200, '<feed xmlns="http://www.w3.org/2005/Atom"></feed>', array('ETag: "v11"'));
    RuTrackerUpdatePass::pollFeed();
    strictAssertSame('v11', trim(RuTrackerState::load('updatepass')['feed_etag'], '"'),
        'an empty feed still records its ETag');
});

// A settled verdict rests -- but an announce that is succeeding again is
// proof the verdict was wrong, costs no request to act on, and must not be
// made to wait out the week.
upTest($suite, 'a settled verdict is healed at once when the tracker answers again', function () {
    $values = upRow(str_repeat('A', 40), 0, 'bt.t-ru.org', (string) ruTrackerChecker::STE_DELETED,
        '', '', '3:1000', 'deleting|3/3', (string) time());   // failed=0 -> alive
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) { throw new RuntimeException('the free path needs no checker'); });
    rXMLRPCRequest::reset();
    upQueueProjection($rows);
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));
    $result = RuTrackerUpdatePass::run($rows);

    strictAssertSame(1, $result['uptodate'], 'the row is healed on the spot');
    $writes = upGuardedWrites();
    strictAssertSame(1, count($writes), 'the state and both cleanup fields land in one guarded verdict');
    upAssertGuardedField($writes[0], 'chk-del', '', 'its deletion counter goes');
    upAssertGuardedField($writes[0], 'chk-msg', '',
        'the sentence that explained the old verdict goes too');
});

// A topic its moderators closed (tor_status 1/4/5) is as final as a deleted
// one, but it is stored as the general-purpose STE_NOT_NEED -- so without a
// rule of its own it bought a paced probe and a dump fetch every hour for
// ever. A BARE NOT_NEED, which many transient paths write, keeps its checks.
upTest($suite, 'H07 missing successor marker dispatches before alive and rest shortcuts', function () {
    $marker = ruTrackerChecker::CHKMSG_SUCCESSOR_MISSING . '|' . str_repeat('F', 40);
    $rows = RuTrackerUpdatePass::parseMulticall(array_merge(
        upRow(str_repeat('A', 40), 0, 'bt.t-ru.org',
            (string) ruTrackerChecker::STE_NOT_NEED, '', '', '', $marker, (string) time()),
        upRow(str_repeat('B', 40), 6, 'bt.t-ru.org',
            (string) ruTrackerChecker::STE_NOT_NEED, '', '', '', $marker, (string) time()),
        upRow(str_repeat('C', 40), 0, 'bt.t-ru.org',
            (string) ruTrackerChecker::STE_NOT_NEED, '', '', '', $marker, (string) time())
    ));
    // C has no local announce evidence, so neither alive nor a candidate
    // may be needed to keep the retry obligation schedulable.
    $rows[2]['trackers'][0]['success'] = 0;
    $rows[2]['trackers'][0]['failed'] = 0;
    $result = upRunPass($rows, $checked);
    strictAssertSame(array(str_repeat('A', 40), str_repeat('B', 40), str_repeat('C', 40)),
        $checked, 'all marker rows reach the claimed handler despite cached announce shortcuts');
    strictAssertSame($checked, $result['checked'], 'the pass reports every dispatch');
    upAssertNoCustomWrites('the scheduler does not replace the retry marker with a fast verdict');
});

upTest($suite, 'a closed topic rests, a bare NOT_NEED does not', function () {
    foreach (array(
        'closed by its moderators' => array(ruTrackerChecker::CHKMSG_TOPIC_STATUS . '|5', false),
        'superseded'               => array(ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . str_repeat('B', 40), false),
        'a bare NOT_NEED'          => array('', true),
        'an unrelated token'       => array(ruTrackerChecker::CHKMSG_FUSE . '|bt.t-ru.org', true),
    ) as $label => $case) {
        list($msg, $expectChecked) = $case;
        $values = upRow(str_repeat('A', 40), 6, 'bt.t-ru.org', (string) ruTrackerChecker::STE_NOT_NEED,
            '', '', '', $msg, (string) time());
        $rows = RuTrackerUpdatePass::parseMulticall($values);
        $ran = array();
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($hash) use (&$ran) { $ran[] = $hash; });
        rXMLRPCRequest::reset();
        RuTrackerUpdatePass::run($rows);
        strictAssertSame($expectChecked ? array(str_repeat('A', 40)) : array(), $ran,
            $label . ': ' . ($expectChecked ? 'still checked' : 'rests'));
    }
});

upTest($suite, 'an unreadable feed withholds its ETag; a well-formed empty one does not', function () {
    // parseFeed() answered the same empty map for "nothing was received",
    // "SimpleXML is missing", "this is not XML" and "a valid feed with no
    // entries". pollFeed() committed the ETag for all four, so a feed it could
    // not read answered every later 304 with "unchanged" for a map nobody ever
    // parsed -- and the tracker-wide crawl redid work the feed had done.
    foreach (array(
        'not xml at all'          => 'this is not a feed',
        'a truncated document'    => '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"><entry>',
        'nothing received'        => '',
    ) as $why => $body) {
        $unreadable = false;
        strictAssertSame(array(), RuTrackerForumIndex::parseFeed($body, $unreadable), $why . ': no map');
        strictAssertSame(true, $unreadable, $why . ': and the caller is told it could not be read');
    }

    // A valid feed with no entries is the feed ANSWERING "nothing new", and it
    // earns its ETag like any other answer.
    $unreadable = true;
    strictAssertSame(array(),
        RuTrackerForumIndex::parseFeed('<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"></feed>', $unreadable),
        'an empty feed maps nothing');
    strictAssertSame(false, $unreadable, 'but it was read perfectly well');
});

upTest($suite, 'flushVerdicts skips overwriting a row claimed by a concurrent worker', function () {
    try {
        $hash = str_repeat('A', 40);
        // Take claim as a manual worker
        $token = ruTrackerChecker::claimCheckForWorker($hash, time());
        strictAssertTrue($token !== false, 'claim taken by manual worker');

        $values = upRow($hash, 6, 'bt.t-ru.org', '3', 'Tracker: [Could not resolve hostname]'); // transport verdict
        $rows = RuTrackerUpdatePass::parseMulticall($values);
        $ran = array();
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($h) use (&$ran) { $ran[] = $h; });
        rXMLRPCRequest::reset();
        upQueueProjection($rows);

        $result = RuTrackerUpdatePass::run($rows);
        strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'),
            'this refusal authorizes no guarded ownership action');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom')),
            'the claimed row must not have its state overwritten by the fast-path');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom')),
            'and no message write is issued');
    } finally {
        if (isset($token) && $token !== false) {
            ruTrackerChecker::releaseCheckForWorker($hash, $token);
        }
    }
});

upTest($suite, 'flushVerdicts never treats claim storage failure as an acquired token', function () {
    $blocked = sys_get_temp_dir() . '/chk-fast-blocked-' . bin2hex(random_bytes(4));
    file_put_contents($blocked, 'not a directory');
    strictSetPrivateStatic('RuTrackerState', 'dir', $blocked . '/rutracker_check');
    try {
        rXMLRPCRequest::reset();
        $deferred = array(array(
            'hash' => str_repeat('A', 40),
            'seenState' => 2,
            'seenTime' => 100,
            'state' => ruTrackerChecker::STE_UPTODATE,
            'msg' => null,
            'rawMsg' => '',
            'del' => '',
            'clearDeletion' => false,
            'counts' => true,
        ));

        strictAssertSame(0,
            strictInvoke('RuTrackerUpdatePass', 'flushVerdicts', array($deferred)),
            'a verdict without a durable claim is left for the next cycle');
        strictAssertSame(array(), rXMLRPCRequest::requestsFor('d.multicall'),
            'the scheduler performs no fresh scan after claim storage failed');
    } finally {
        @unlink($blocked);
        strictSetPrivateStatic('RuTrackerState', 'dir', null);
    }
});

upTest($suite, 'flushVerdicts skips clearing stale deletion when row moved since snapshot', function () {
    $hash = str_repeat('A', 40);
    $values = upRow($hash, 0, 'bt.t-ru.org', '3', '', '', '2:100', 'deleting|2/3', '100'); // alive
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($h) { throw new RuntimeException('no checker'); });
    rXMLRPCRequest::reset();
    // Fresh scan reports a newer state and time (e.g. manual check wrote META_PENDING, time 200)
    rXMLRPCRequest::queue('d.multicall', true, false,
        array($hash, (string) ruTrackerChecker::STE_META_PENDING, '200', '2:100', 'deleting|2/3', str_repeat('A', 40)));

    $result = RuTrackerUpdatePass::run($rows);
    strictAssertSame(0, $result['uptodate'], 'row that moved is not counted');
    strictAssertSame(array(), upGuardedWrites(),
        'stale deletion and state must not be overwritten by a guarded branch');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom')),
        'stale deletion counter and message must not be cleared when row moved');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom')),
        'and state must not be overwritten');
});

upTest($suite, 'flushVerdicts does not count failed state write and skips message update', function () {
    $hash = str_repeat('A', 40);
    $values = upRow($hash, 6, 'bt.t-ru.org', '3', '', '', '', '', '100'); // candidate -> fuse -> transport/fuse message
    $rows = RuTrackerUpdatePass::parseMulticall($values);
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($h) { throw new RuntimeException('no checker'); });
    $GLOBALS['rutrackerFuseShare'] = 0.0;
    $GLOBALS['rutrackerFuseFloor'] = 1; // force fuse trip
    rXMLRPCRequest::reset();
    upQueueProjection($rows);
    // Queue state write failure
    rXMLRPCRequest::queue('branch', false, false, array());
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom', 'd.get_local_id'),
        false, false, array());
    // The integer 0 is not a string, so erasedataTorrentPresence() answers
    // UNKNOWN and torrentExists() answers null: presence is unproved, not
    // proved. That is all this fixture needs -- the projection writer treats
    // every answer other than exactly false as "absence was not confirmed",
    // so setState() returns false either way.
    rXMLRPCRequest::queue('d.hash', true, false, array(0));

    $result = RuTrackerUpdatePass::run($rows);
    strictAssertSame(0, $result['uptodate'], 'failed write is not counted as applied');
    strictAssertSame(1, count(upGuardedWrites()), 'the uncertain guarded write is tried only once');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom')),
        'no unconditional message setter follows the uncertain branch');
});

upTest($suite, 'fast verdict holds the claim and writes one complete daemon bundle', function () {
    $hash = str_repeat('A', 40);
    $model = array('state' => '2', 'time' => '100', 'stime' => '50',
        'msg' => 'deleting|2/3', 'del' => '2:100');
    $rows = RuTrackerUpdatePass::parseMulticall(
        upRow($hash, 0, 'bt.t-ru.org', $model['state'], '', '', $model['del'], $model['msg'], $model['time']));
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function () {
        throw new RuntimeException('the alive fast path must not dispatch the checker');
    });
    rXMLRPCRequest::reset();
    $competing = array();
    upQueueProjection($rows, function () use (&$model, &$competing, $hash) {
        $competing[] = ruTrackerChecker::claimCheckForWorker($hash, time());
        return array($hash, $model['state'], $model['time'], $model['del'], $model['msg'], str_repeat('A', 40));
    });
    rXMLRPCRequest::queue('branch', true, false,
        function ($commands) use (&$model, &$competing, $hash) {
            $competing[] = ruTrackerChecker::claimCheckForWorker($hash, time());
            return upApplyGuardedProjection($model, $commands);
        });

    $result = RuTrackerUpdatePass::run($rows);

    strictAssertSame(array(false, false), $competing,
        'a cooperative competitor is rejected during both the fresh scan and the write');
    strictAssertSame(1, $result['uptodate'], 'the complete alive verdict is counted once');
    $writes = upGuardedWrites();
    strictAssertSame(1, count($writes), 'all selected fields use one guarded branch');
    $actions = upGuardedActions($writes[0]['commands']);
    strictAssertSame(array('chk-state', 'chk-time', 'chk-stime', 'chk-msg', 'chk-del'),
        array_column($actions, 0), 'the branch carries the complete projection in order');
    strictAssertSame($actions[1][1], $actions[2][1],
        'chk-time and chk-stime share one captured timestamp');
    strictAssertSame((string) ruTrackerChecker::STE_UPTODATE, $model['state'], 'state landed');
    strictAssertSame('', $model['msg'], 'stale message cleared in the same bundle');
    strictAssertSame('', $model['del'], 'stale deletion counter cleared in the same bundle');
    $after = ruTrackerChecker::claimCheckForWorker($hash, time());
    strictAssertTrue($after !== false, 'the scheduler claim is released after the bundle');
    ruTrackerChecker::releaseCheckForWorker($hash, $after);
});

upTest($suite, 'fresh projection preserves a completed worker message and deletion generation', function () {
    $hash = str_repeat('A', 40);
    $rows = RuTrackerUpdatePass::parseMulticall(
        upRow($hash, 0, 'bt.t-ru.org', '2', '', '', '2:100', 'deleting|2/3', '100'));
    $model = array('state' => '2', 'time' => '100', 'stime' => '50',
        'msg' => 'deleting|3/3', 'del' => '3:200');
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function () {
        throw new RuntimeException('the alive fast path must not dispatch the checker');
    });
    rXMLRPCRequest::reset();
    upQueueProjection($rows, function () use (&$model, $hash) {
        return array($hash, $model['state'], $model['time'], $model['del'], $model['msg'], str_repeat('A', 40));
    });

    $result = RuTrackerUpdatePass::run($rows);

    strictAssertSame(0, $result['uptodate'], 'a changed message/deletion projection is not counted');
    strictAssertSame('deleting|3/3', $model['msg'], 'the newer worker message survives');
    strictAssertSame('3:200', $model['del'], 'the newer deletion generation survives');
    strictAssertSame(0, count(upGuardedWrites()),
        'no stale verdict bundle is sent');
});

upTest($suite, 'partial fast-verdict replies are read back, not counted, and converge on retry', function () {
    foreach (range(0, 4) as $prefix) {
        $hash = str_repeat('A', 40);
        $model = array('state' => '2', 'time' => '100', 'stime' => '50',
            'msg' => 'deleting|2/3', 'del' => '2:100');
        $makeRows = function () use (&$model, $hash) {
            return RuTrackerUpdatePass::parseMulticall(upRow($hash, 0, 'bt.t-ru.org',
                $model['state'], '', '', $model['del'], $model['msg'], $model['time']));
        };
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function () {
            throw new RuntimeException('the alive fast path must not dispatch the checker');
        });
        rXMLRPCRequest::reset();
        $rows = $makeRows();
        upQueueProjection($rows, function () use (&$model, $hash) {
            return array($hash, $model['state'], $model['time'], $model['del'], $model['msg'], str_repeat('A', 40));
        });
        rXMLRPCRequest::queue('branch', false, true,
            function ($commands) use (&$model, $prefix) {
                return upApplyGuardedProjection($model, $commands, $prefix);
            });
        rXMLRPCRequest::queue(array_merge(array_fill(0, 5, 'd.get_custom'), array('d.get_local_id')), true, false,
            function ($commands) use (&$model) { return upProjectionValues($model, $commands); });

        $diagnostics = upCapturedLog(function () use ($rows, &$first) {
            $first = RuTrackerUpdatePass::run($rows);
        });
        strictAssertSame(0, $first['uptodate'], 'prefix ' . $prefix . ': incomplete projection is not counted');
        $diagnostics = preg_replace('/^\[[^\]]+\]\s*/m', '', $diagnostics);
        $diagnostics = str_replace(array("\r", "\n"), ' ', trim($diagnostics));
        strictAssertEnglish($diagnostics,
            'prefix ' . $prefix . ': mismatches are diagnosed in English');

        rXMLRPCRequest::reset();
        $retryRows = $makeRows();
        upQueueProjection($retryRows, function () use (&$model, $hash) {
            return array($hash, $model['state'], $model['time'], $model['del'], $model['msg'], str_repeat('A', 40));
        });
        rXMLRPCRequest::queue('branch', true, false,
            function ($commands) use (&$model) { return upApplyGuardedProjection($model, $commands); });
        $second = RuTrackerUpdatePass::run($retryRows);
        strictAssertSame(1, $second['uptodate'], 'prefix ' . $prefix . ': next-cycle re-derivation converges');
        strictAssertSame('', $model['msg'], 'prefix ' . $prefix . ': retry completes message cleanup');
        strictAssertSame('', $model['del'], 'prefix ' . $prefix . ': retry completes deletion cleanup');
    }
});

upTest($suite, 'lost fast-verdict response is accepted only after complete readback', function () {
    $hash = str_repeat('A', 40);
    $model = array('state' => '2', 'time' => '100', 'stime' => '50', 'msg' => 'old', 'del' => '1:90');
    $rows = RuTrackerUpdatePass::parseMulticall(
        upRow($hash, 0, 'bt.t-ru.org', '2', '', '', '1:90', 'old', '100'));
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function () { throw new RuntimeException('no checker'); });
    rXMLRPCRequest::reset();
    upQueueProjection($rows, function () use (&$model, $hash) {
        return array($hash, $model['state'], $model['time'], $model['del'], $model['msg'], str_repeat('A', 40));
    });
    rXMLRPCRequest::queue('branch', false, true,
        function ($commands) use (&$model) { return upApplyGuardedProjection($model, $commands); });
    rXMLRPCRequest::queue(array_merge(array_fill(0, 5, 'd.get_custom'), array('d.get_local_id')), true, false,
        function ($commands) use (&$model) { return upProjectionValues($model, $commands); });

    $result = RuTrackerUpdatePass::run($rows);
    strictAssertSame(1, $result['uptodate'],
        'a lost reply after every selected field landed is truthfully accepted once');
    strictAssertSame(1, count(upGuardedWrites()),
        'the ambiguous reply does not trigger a duplicate setter pipeline');
});

upTest($suite, 'short positive fast-verdict replies require exact projection readback', function () {
    foreach (array(
        'only a prefix landed' => array('prefix' => 2, 'expect' => 0),
        'the full projection landed but the reply was truncated' => array('prefix' => null, 'expect' => 1),
    ) as $label => $case) {
        $hash = str_repeat('A', 40);
        $model = array('state' => '2', 'time' => '100', 'stime' => '50', 'msg' => 'old', 'del' => '1:90');
        $rows = RuTrackerUpdatePass::parseMulticall(
            upRow($hash, 0, 'bt.t-ru.org', '2', '', '', '1:90', 'old', '100'));
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function () {
            throw new RuntimeException('the alive fast path must not dispatch the checker');
        });
        rXMLRPCRequest::reset();
        upQueueProjection($rows, function () use (&$model, $hash) {
            return array($hash, $model['state'], $model['time'], $model['del'], $model['msg'], str_repeat('A', 40));
        });
        rXMLRPCRequest::queue('branch', true, false,
            function ($commands) use (&$model, $case) {
                upApplyGuardedProjection($model, $commands, $case['prefix']);
                return array(0); // positive but not an acknowledged sentinel
            });
        rXMLRPCRequest::queue(array_merge(array_fill(0, 5, 'd.get_custom'), array('d.get_local_id')), true, false,
            function ($commands) use (&$model) { return upProjectionValues($model, $commands); });

        $result = RuTrackerUpdatePass::run($rows);

        strictAssertSame($case['expect'], $result['uptodate'],
            $label . ': applied count follows the measured complete projection');
        strictAssertSame(1, count(rXMLRPCRequest::requestsFor(
            'd.get_custom|d.get_custom|d.get_custom|d.get_custom|d.get_custom|d.get_local_id')),
            $label . ': a short positive write reply is always read back');
    }
});

upTest($suite, 'failed fast-verdict readback distinguishes confirmed absence from unknown presence', function () {
    foreach (array(
        'confirmed absent' => array('hashOk' => true, 'hashFault' => true, 'needle' => 'not found'),
        'confirmed present' => array('hashOk' => true, 'hashFault' => false, 'needle' => 'unknown'),
        'transport unknown' => array('hashOk' => false, 'hashFault' => false, 'needle' => 'unknown'),
    ) as $label => $case) {
        $hash = str_repeat('A', 40);
        $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 0, 'bt.t-ru.org', '2', '', '', '', '', '100'));
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function () { throw new RuntimeException('no checker'); });
        rXMLRPCRequest::reset();
        upQueueProjection($rows);
        rXMLRPCRequest::queue('branch', false, true, array());
        rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom', 'd.get_local_id'),
            false, true, array());
        rXMLRPCRequest::queue('d.hash', $case['hashOk'], $case['hashFault'],
            $label === 'confirmed present' ? array($hash) : array());

        $log = upCapturedLog(function () use ($rows, &$result) {
            $result = RuTrackerUpdatePass::run($rows);
        });
        strictAssertSame(0, $result['uptodate'], $label . ': failure is not counted');
        strictAssertTrue(stripos($log, $case['needle']) !== false,
            $label . ': the diagnostic distinguishes the outcome');
        $after = ruTrackerChecker::claimCheckForWorker($hash, time());
        strictAssertTrue($after !== false, $label . ': claim is released even after failed verification');
        ruTrackerChecker::releaseCheckForWorker($hash, $after);
    }
});

upTest($suite, 'verification scan failure releases every fast-verdict claim', function () {
    $hash = str_repeat('A', 40);
    $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 0, 'bt.t-ru.org', '2', '', '', '', '', '100'));
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function () { throw new RuntimeException('no checker'); });
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', false, true, array());
    strictAssertSame(0, RuTrackerUpdatePass::run($rows)['uptodate'], 'nothing is written after an unreadable scan');
    $after = ruTrackerChecker::claimCheckForWorker($hash, time());
    strictAssertTrue($after !== false, 'the scan-failure finally path released the claim');
    ruTrackerChecker::releaseCheckForWorker($hash, $after);
});

upTest($suite, 'unknown orphan branch never falls back to standalone erase', function () {
    $hash = str_repeat('A', 40);
    $oldHash = str_repeat('B', 40);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.multicall', true, false, array($hash, $oldHash, '100'));
    rXMLRPCRequest::queue(
        array('d.get_custom', 'd.get_custom', 'd.get_custom'), false, true, array()
    );
    rXMLRPCRequest::queue('branch', false, false, array());
    // Make the old fallback's final reread look unchanged and expired.
    rXMLRPCRequest::queue(
        array('d.get_custom', 'd.get_custom'), true, false, array($oldHash, '100')
    );
    rXMLRPCRequest::queue('d.erase', true, false, array(0));

    RuTrackerUpdatePass::reapOrphans(200);

    strictAssertSame(1, count(rXMLRPCRequest::requestsFor('branch')),
        'the orphan generation gets one daemon-side ownership decision');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.erase')),
        'an unknown result cannot authorize a separate erase after a reread');
});

upTest($suite, 'unknown generation clear never falls back to a standalone custom write', function () {
    $hash = str_repeat('A', 40);
    $expected = str_repeat('B', 40) . '-started-100';
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('branch', false, false, array());
    rXMLRPCRequest::queue('d.get_custom', true, false, array($expected));
    rXMLRPCRequest::queue('d.set_custom', true, false, array(0));

    strictAssertSame(RuTrackerAtomicOwnership::UNKNOWN,
        strictInvoke('RuTrackerUpdatePass', 'clearReplacingGeneration', array($hash, $expected)),
        'unknown clear remains retryable');
    strictAssertSame(1, count(rXMLRPCRequest::requestsFor('branch')),
        'the generation is evaluated once');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom')),
        'no read-then-unconditional clear is issued');
});

upTest($suite, 'unknown revival never falls back to standalone open or start', function () {
    $stagedHash = str_repeat('A', 40);
    $oldHash = str_repeat('B', 40);
    $marker = str_repeat('c', 32);
    $rawRecord = $oldHash . '-started-100';
    $record = ruTrackerChecker::decodeInheritance($rawRecord);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('branch', false, false, array());
    // The legacy fallback sees a stopped predecessor and would revive it.
    rXMLRPCRequest::queue(
        array('d.get_state', 'd.is_open', 'd.get_custom'), true, false, array(0, 0, '')
    );
    rXMLRPCRequest::queue(array('d.open', 'd.start'), true, false, array(0, 0));
    rXMLRPCRequest::queue(array('d.get_state', 'd.is_open'), true, false, array(1, 1));

    strictInvoke('RuTrackerUpdatePass', 'reviveStrandedPredecessor',
        array($stagedHash, $record, $marker, $rawRecord));

    strictAssertSame(1, count(rXMLRPCRequest::requestsFor('branch')),
        'revival has one conditional mutation attempt');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')),
        'an unknown reply performs no blind predecessor revival');
});

upTest($suite, 'stopped-policy cleanup retains staged ownership when state changes before clear', function () {
    $stagedHash = str_repeat('A', 40);
    $oldHash = str_repeat('B', 40);
    $marker = str_repeat('c', 32);
    $rawRecord = $oldHash . '-stopped-100';
    $record = ruTrackerChecker::decodeInheritance($rawRecord);
    $expectedReplacing = $stagedHash . '-stopped-100';
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_state', 'd.is_open', 'd.get_custom'), true, false,
        array(0, 0, $expectedReplacing));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_SKIPPED));
    // The exact generation remains: SKIPPED came from a state/open interleaving.
    rXMLRPCRequest::queue('d.get_custom', true, false, array($expectedReplacing));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ERASED));

    strictInvoke('RuTrackerUpdatePass', 'reviveStrandedPredecessor',
        array($stagedHash, $record, $marker, $rawRecord));

    strictAssertSame(1, count(sweepBranchRequestsForHash($oldHash)),
        'the stopped predecessor clear is attempted once under exact state/open');
    strictAssertSame(0, count(sweepBranchRequestsForHash($stagedHash)),
        'a state-change skip with the generation still present retains staged recovery');
    sweepAssertNoStandaloneOwnershipMutation('stopped-policy state interleaving');
});

upTest($suite, 'skipped revival with changed predecessor ownership cleans only the exact staged generation', function () {
    $stagedHash = str_repeat('A', 40);
    $oldHash = str_repeat('B', 40);
    $marker = str_repeat('c', 32);
    $rawRecord = $oldHash . '-started-100';
    $record = ruTrackerChecker::decodeInheritance($rawRecord);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_SKIPPED));
    rXMLRPCRequest::queue(array('d.get_state', 'd.is_open', 'd.get_custom', 'd.get_custom'), true, false,
        array(0, 0, '', str_repeat('C', 40) . '-started-200'));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ERASED));

    strictInvoke('RuTrackerUpdatePass', 'reviveStrandedPredecessor',
        array($stagedHash, $record, $marker, $rawRecord));

    strictAssertSame(1, count(sweepBranchRequestsForHash($oldHash)),
        'changed predecessor ownership is never cleared or revived by this generation');
    strictAssertSame(1, count(sweepBranchRequestsForHash($stagedHash)),
        'only the exact stale staged generation is discarded');
    sweepAssertNoStandaloneOwnershipMutation('changed predecessor ownership');
});

upTest($suite, 'unknown staged cleanup never falls back to standalone erase', function () {
    $hash = str_repeat('A', 40);
    $marker = str_repeat('b', 32);
    $record = str_repeat('C', 40) . '-started-100';
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('branch', false, false, array());
    rXMLRPCRequest::queue(
        array('d.get_custom', 'd.get_custom'), true, false, array($marker, $record)
    );
    rXMLRPCRequest::queue('d.erase', true, false, array(0));

    strictInvoke('RuTrackerUpdatePass', 'discardStaged', array($hash, $marker, $record));

    strictAssertSame(1, count(rXMLRPCRequest::requestsFor('branch')),
        'staged cleanup has one conditional erase attempt');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.erase')),
        'unknown cleanup is retained for retry instead of erased blind');
});

upTest($suite, 'unknown stranded activation never falls back to standalone run commands', function () {
    $hash = str_repeat('A', 40);
    $oldHash = str_repeat('B', 40);
    $marker = str_repeat('c', 32);
    $rawRecord = $oldHash . '-started-100';
    $record = ruTrackerChecker::decodeInheritance($rawRecord);
    $projection = array(0, 0, 0, 0, 0, '', '0',
        $marker, $rawRecord);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('branch', false, false, array());
    rXMLRPCRequest::queue(array('d.open', 'd.start'), true, false, array(0, 0));
    rXMLRPCRequest::queue(array('d.get_state', 'd.is_open'), true, false, array(1, 1));

    strictInvoke('RuTrackerUpdatePass', 'finishStrandedReplacement',
        array($hash, $record, $projection, false));

    strictAssertSame(1, count(rXMLRPCRequest::requestsFor('branch')),
        'stranded activation has one conditional run attempt');
    strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.open|d.start')),
        'unknown activation performs no standalone retry');
});

upTest($suite, 'a case may poison scheduler singletons and statics', function () {
    rTorrentSettings::get()->session = '/task-5-poisoned-session/';
    $poisonedChecker = function () {
        throw new RuntimeException('poisoned checker must not survive its case');
    };
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', $poisonedChecker);
    strictAssertSame('/task-5-poisoned-session/', rTorrentSettings::get()->session,
        'the first case actually changes the settings singleton');
    strictAssertSame($poisonedChecker, strictGetPrivateStatic('RuTrackerUpdatePass', 'checker'),
        'the first case actually changes the scheduler static');
});

upTest($suite, 'the next case receives fresh scheduler singletons and statics', function () {
    strictAssertSame('/nonexistent/', rTorrentSettings::get()->session,
        'rTorrentSettings singleton state is isolated per case');

    strictAssertSame(null, strictGetPrivateStatic('RuTrackerUpdatePass', 'checker'),
        'RuTrackerUpdatePass::$checker is isolated per case');
});

// --- Persisted chk-state / chk-time are canonical integers or nothing -------
//
// intval() used to turn every unreadable reading into 0 -- which is exactly
// the value that means "never checked", the state that buys a full
// destructive check. A row whose snapshot cannot be read is now dropped
// WHOLE, before classification, dispatch or any write.

upTest($suite, 'testParseMulticallDropsARowWhoseStoredStateOrTimeIsNotCanonical', function () {
    $hash = str_repeat('A', 40);
    $bad = array('leading zero' => '01', 'leading plus' => '+1', 'negative' => '-1',
        'minus zero' => '-0', 'padded' => ' 3', 'trailing space' => '3 ',
        'digits then letters' => '3oops', 'float string' => '3.0', 'float' => 3.0,
        'bool' => true, 'array' => array(3));
    foreach ($bad as $label => $value) {
        strictAssertSame(array(),
            RuTrackerUpdatePass::parseMulticall(upRow($hash, 0, 'bt.t-ru.org', $value)),
            $label . ': a malformed chk-state drops the whole row');
        strictAssertSame(array(),
            RuTrackerUpdatePass::parseMulticall(upRow($hash, 0, 'bt.t-ru.org', '3', '', '', '', '', $value)),
            $label . ': a malformed chk-time drops the whole row');
    }

    // ...while the two well-formed readings a real daemon produces are still
    // read exactly: an UNSET custom comes back as the empty string, and that
    // is the only spelling of "never checked".
    $never = RuTrackerUpdatePass::parseMulticall(upRow($hash, 0, 'bt.t-ru.org', '', '', '', '', '', ''));
    strictAssertSame(1, count($never), 'an unset chk-state/chk-time is still a readable row');
    strictAssertSame(0, $never[0]['state'], 'an unset chk-state reads as never checked');
    strictAssertSame(0, $never[0]['time'], 'an unset chk-time reads as never checked');
    $set = RuTrackerUpdatePass::parseMulticall(upRow($hash, 0, 'bt.t-ru.org', '3', '', '', '', '', '100'));
    strictAssertSame(3, $set[0]['state'], 'a canonical chk-state is read as the int it is');
    strictAssertSame(100, $set[0]['time'], 'a canonical chk-time is read as the int it is');
});

upTest($suite, 'testMalformedStoredStateNamesThePersistentExclusionInTheOperatorLog', function () {
    $hash = str_repeat('A', 40);
    $logs = testCapturedAppLog(function () use ($hash) {
        strictAssertSame(array(), RuTrackerUpdatePass::parseMulticall(
            upRow($hash, 0, 'bt.t-ru.org', 'bad-state')),
            'an invalid state must stay out of dispatch');
        strictAssertSame(array(), RuTrackerUpdatePass::parseMulticall(
            upRow($hash, 0, 'bt.t-ru.org', '3', '', '', '', '', 'bad-time')),
            'an invalid time must stay out of dispatch');
    });
    strictAssertTrue(strpos($logs, $hash . ' has malformed chk-state') !== false,
        'the operator can identify the torrent and the damaged state key');
    strictAssertTrue(strpos($logs, $hash . ' has malformed chk-time') !== false,
        'the operator can identify the torrent and the damaged time key');
    strictAssertTrue(strpos($logs, 'excluded from tracker checks until the key is repaired') !== false,
        'the log names the permanent consequence');
    strictAssertTrue(strpos($logs, 'bad-state') === false && strpos($logs, 'bad-time') === false,
        'stored bytes do not enter the log');
});

upTest($suite, 'testAMalformedSnapshotRowIsNeverDispatchedAndNeverWritten', function () {
    $hash = str_repeat('A', 40);
    // A 6-failure RuTracker row is the ordinary 'candidate' that WOULD be
    // dispatched; only the unreadable chk-state stops it.
    $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 6, 'bt.t-ru.org', '01'));
    strictAssertSame(array(), $rows, 'the row never becomes a row at all');

    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function () {
        throw new RuntimeException('a row whose snapshot could not be read must never be dispatched');
    });
    rXMLRPCRequest::reset();
    $result = RuTrackerUpdatePass::run($rows);

    strictAssertSame(array(), $result['checked'], 'nothing is checked');
    strictAssertSame(0, $result['uptodate'], 'nothing is counted');
    strictAssertSame(array(), rXMLRPCRequest::$requests,
        'and not one XMLRPC request is made on its behalf');
});

upTest($suite, 'testTheFreshCasScanRefusesToCompareAgainstAnUnreadableRow', function () {
    foreach (array('leading zero state' => array('03', '100'),
                   'leading zero time' => array('3', '0100'),
                   'padded state' => array(' 3', '100'),
                   'letters in time' => array('3', '100x')) as $label => $live) {
        $hash = str_repeat('A', 40);
        // An 'alive' row: the free fast path that buffers an UPTODATE verdict
        // and flushes it behind one fresh scan.
        $rows = RuTrackerUpdatePass::parseMulticall(
            upRow($hash, 0, 'bt.t-ru.org', '3', '', '', '2:100', 'deleting|2/3', '100'));
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function () {
            throw new RuntimeException('the alive fast path must not dispatch the checker');
        });
        rXMLRPCRequest::reset();
        rXMLRPCRequest::queue('d.multicall', true, false,
            array($hash, $live[0], $live[1], '2:100', 'deleting|2/3', str_repeat('A', 40)));

        $result = RuTrackerUpdatePass::run($rows);

        strictAssertSame(0, $result['uptodate'], $label . ': an uncomparable row is not counted');
        strictAssertSame(array(), upGuardedWrites(),
            $label . ': no guarded verdict may overwrite the unreadable row');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom')),
            $label . ': and no standalone write either');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor('d.set_custom|d.set_custom')),
            $label . ': not even the state pair');
        strictAssertSame(0, count(rXMLRPCRequest::requestsFor(
            'd.set_custom|d.set_custom|d.set_custom|d.set_custom|d.set_custom')),
            $label . ': and no complete verdict bundle');
        // The claim the buffer took is still given back, so the next cycle can
        // try again rather than waiting out the lease.
        $after = ruTrackerChecker::claimCheckForWorker($hash, time());
        strictAssertTrue($after !== false, $label . ': the scheduler claim is released');
        ruTrackerChecker::releaseCheckForWorker($hash, $after);
    }

    // Control: the very same row with a canonical fresh reading does land.
    $hash = str_repeat('A', 40);
    $rows = RuTrackerUpdatePass::parseMulticall(
        upRow($hash, 0, 'bt.t-ru.org', '3', '', '', '2:100', 'deleting|2/3', '100'));
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function () {
        throw new RuntimeException('the alive fast path must not dispatch the checker');
    });
    rXMLRPCRequest::reset();
    upQueueProjection($rows);
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));
    strictAssertSame(1, RuTrackerUpdatePass::run($rows)['uptodate'],
        'a canonical fresh reading still lets the buffered verdict through');
});

// The staged copy's own progress counters are read over XMLRPC too, and they
// are what tells "nobody ever opened this" from "somebody did". A reading that
// will not parse authorises neither a blind start nor retiring the ownership
// keys: the exact generation is kept for a later cycle.
// Hashed and complete counts have an int32 domain. Completed bytes are
// validated separately as a canonical decimal string, so a well-formed
// value wider than PHP_INT_MAX remains readable without losing precision.
upTest($suite, 'testMalformedStagedProgressCountersNeverStartOrRetireAReplacement', function () {
    foreach (array('hashed' => 2, 'complete' => 4) as $label => $slot) {
        rXMLRPCRequest::reset();
        $hash = str_repeat('A', 40);
        sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));
        $detail = array(0, 0, 0, 0, 0);
        $detail[$slot] = '0oops';
        sweepDetail($detail[0], $detail[1], $detail[2], $detail[3], $detail[4], '', '1000');
        rXMLRPCRequest::queue('d.hash', true, true, array());   // the predecessor is provably gone

        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

        strictAssertSame(0, count(sweepBranchRequestsForHash($hash)),
            $label . ': an unreadable counter authorises no atomic activation or key clear');
        sweepAssertNoStandaloneOwnershipMutation($label . ': malformed staged progress counters');
    }

    // And the column with no int32 bound is judged in the STRING domain.
    // intval() read every counter it could not parse as 0, which is the
    // fail-OPEN direction for a guard that asks "was this copy ever opened?"
    // -- a wrong "no" starts a download somebody deliberately left stopped.
    // Exactly canonical zero is the only reading that means "never opened",
    // and that also accepts an arbitrarily wide well-formed counter, which is
    // why this column is not funnelled through the int32 parser.
    //
    // It DEFERS on a reading it cannot make, exactly like the four columns
    // beside it, rather than retiring the transaction's ownership keys: that
    // retire is irreversible and it is the only durable handle the next cycle
    // has. A faulting multicall member injects its faultString into the flat
    // value list, so the same transient fault one slot earlier is simply
    // retried while this one used to give up automatic activation for good.
    foreach (array('trailing text' => '0oops', 'leading zero' => '00', 'empty' => '',
        'text' => 'lots', 'float' => 0.0, 'bool' => false, 'negative' => '-0',
        'padded' => ' 0',
        'fault string' => 'Method \'d.get_completed_bytes\' does not exist') as $label => $bytes) {
        rXMLRPCRequest::reset();
        $hash = str_repeat('A', 40);
        sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));
        sweepDetail(0, 0, 0, $bytes, 0, '', '1000');
        rXMLRPCRequest::queue('d.hash', true, true, array());   // the predecessor is provably gone
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));

        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);

        strictAssertSame(0, count(sweepBranchRequestsForHash($hash)),
            $label . ': a byte counter that does not read as a count is no evidence the copy was'
                . ' never opened, so nothing is started -- and the ownership keys the next cycle'
                . ' needs are kept rather than retired on that same unreadable byte');
        sweepAssertNoStandaloneOwnershipMutation($label . ': unreadable completed bytes');
    }

    // The refusal says which reading it could not make, rather than blaming
    // the operator for opening a torrent nobody opened.
    $log = upCapturedLog(function () {
        rXMLRPCRequest::reset();
        $hash = str_repeat('A', 40);
        sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));
        sweepDetail(0, 0, 0, '0oops', 0, '', '1000');
        rXMLRPCRequest::queue('d.hash', true, true, array());
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));
        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);
    });
    strictAssertTrue(strpos($log, 'does not read as a count') !== false,
        'the unreadable byte counter is named rather than reported as a human decision');

    // Controls: canonical zero -- in either spelling rTorrent may answer with
    // -- still finishes the stranded replacement, and a well-formed counter
    // far past int32 is simply not zero and needs no int32 parser to say so.
    foreach (array('int zero' => 0, 'string zero' => '0') as $label => $bytes) {
        rXMLRPCRequest::reset();
        $hash = str_repeat('A', 40);
        sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));
        sweepDetail(0, 0, 0, $bytes, 0, '', '1000');
        rXMLRPCRequest::queue('d.hash', true, true, array());
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));
        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);
        strictAssertSame(true, sweepBranchOpens($hash),
            'control ' . $label . ': canonical zero counters still finish the stranded replacement');
    }
    foreach (array('5 GiB' => '5368709120',
        'past PHP_INT_MAX' => '9223372036854775808') as $label => $bytes) {
        rXMLRPCRequest::reset();
        $hash = str_repeat('A', 40);
        sweepScan(array(array($hash, 'nonce', str_repeat('B', 40) . '-started-1000')));
        sweepDetail(0, 0, 0, $bytes, 0, '', '1000');
        rXMLRPCRequest::queue('d.hash', true, true, array());
        rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ACTED));
        RuTrackerUpdatePass::sweepReplacements(1000 + ruTrackerChecker::MAX_LOCK_TIME + 1);
        strictAssertSame(false, sweepBranchOpens($hash),
            'control ' . $label . ': a well-formed counter wider than int32 is read, not refused');
    }
});

// TestLib loads plugins/erasedata/presence.php itself, so ruTrackerChecker::
// torrentExists() -- the gate in front of every irreversible step of the
// replacement transaction, including the sweep's -- reads the production probe
// here, and there is no copy left to drift from it. Its absence rule is the
// core HashFault leaf: only rTorrent's own missing-hash answers are ABSENT.
upTest($suite, 'the presence probe in this suite is production presence.php with the core absence rule', function () {
    $function = new ReflectionFunction('erasedataTorrentPresence');
    strictAssertSame(realpath(testFindRepoRoot() . '/plugins/erasedata/presence.php'),
        realpath($function->getFileName()), 'erasedataTorrentPresence() is the production function');
    $hash = str_repeat('A', 40);

    // The two daemon answers: the text exact, the code checked whenever the
    // transport carries it (php/xmlrpc.php puts faultCode first in val).
    foreach (array(array(array(), 'invalid parameters: info-hash not found'),
        array(array('-500', 'invalid parameters: info-hash not found'), 'invalid parameters: info-hash not found'),
        array(array(), 'Could not find info-hash.'),
        array(array('-501', 'Could not find info-hash.'), 'Could not find info-hash.')) as $fault) {
        rXMLRPCRequest::reset();
        rXMLRPCRequest::queue('d.hash', true, true, $fault[0], $fault[1]);
        strictAssertSame(ERASEDATA_TORRENT_ABSENT, erasedataTorrentPresence($hash),
            'rTorrent\'s missing-hash answer is ABSENT: ' . json_encode($fault));
    }

    // Every other fault is UNKNOWN, so the transaction waits: a reworded,
    // recased or padded text, a phrase inside a longer refusal, and the right
    // text under the other generation's code.
    foreach (array(array(array(), 'info-hash not found'), array(array(), 'Info-hash not found.'),
        array(array(), 'COULD NOT FIND INFO-HASH'), array(array(), 'could not find info-hash.'),
        array(array(), " invalid parameters: info-hash not found\n"),
        array(array(), 'Access denied: could not find info-hash.'),
        array(array(), 'info-hash not found in session directory'),
        array(array('-501', 'invalid parameters: info-hash not found'), 'invalid parameters: info-hash not found'),
        array(array(), ''), array(array(), 'Some other fault')) as $fault) {
        rXMLRPCRequest::reset();
        rXMLRPCRequest::queue('d.hash', true, true, $fault[0], $fault[1]);
        strictAssertSame(ERASEDATA_TORRENT_UNKNOWN, erasedataTorrentPresence($hash),
            'any other fault is UNKNOWN: ' . json_encode($fault));
    }

    // A clean but empty d.hash answer is UNKNOWN, not ABSENT; erasedata pins
    // that decision too (testPresenceTriStateDirectMatrix).
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.hash', true, false, array(''));
    strictAssertSame(ERASEDATA_TORRENT_UNKNOWN, erasedataTorrentPresence($hash),
        'a clean but empty d.hash answer is UNKNOWN');
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.hash', true, false, array(strtolower($hash)));
    strictAssertSame(ERASEDATA_TORRENT_PRESENT, erasedataTorrentPresence($hash),
        'a matching hash is PRESENT whatever its case');
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.hash', false, false, array());
    strictAssertSame(ERASEDATA_TORRENT_UNKNOWN, erasedataTorrentPresence($hash),
        'a transport failure is UNKNOWN');
});

// The double's own transport modelling, in the shape a reader can check by
// eye; the sequence test at the end of this file compares the same fields with
// the real php/xmlrpc.php running in a subprocess. The presence test above
// cannot see any of this: it runs against the same double, so a fault field the
// double publishes where the real transport leaves it alone is invisible there.
// Production resets fault fields before each run and publishes raw text only
// for an actual RPC fault, preserving its exact boundaries.
upTest($suite, 'the XMLRPC double publishes fault text exactly when the real transport does', function () {
    $hash = str_repeat('A', 40);

    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.hash', true, false, array($hash), 'text a clean answer never carries');
    $clean = new rXMLRPCRequest(new rXMLRPCCommand(getCmd('d.hash'), $hash));
    strictAssertTrue($clean->run(), 'the clean probe ran');
    strictAssertSame(false, $clean->fault, 'a clean answer is not a fault');
    strictAssertSame('', $clean->faultString, 'a clean answer leaves faultString empty');
    strictAssertSame(null, $clean->rawFaultString, 'a clean answer leaves rawFaultString unset');
    strictAssertSame(null, $clean->stringTable(1), 'flat queued fixtures cannot attest XML string-table provenance');

    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue('d.hash', true, true, array(), " info-hash not found\n");
    $faulted = new rXMLRPCRequest(new rXMLRPCCommand(getCmd('d.hash'), $hash));
    strictAssertTrue($faulted->run(), 'the faulting probe ran');
    strictAssertSame(true, $faulted->fault, 'a faulting answer is a fault');
    strictAssertSame(" info-hash not found\n", $faulted->rawFaultString,
        'a fault publishes the decoded text verbatim as rawFaultString');
    strictAssertSame('info-hash not found', $faulted->faultString,
        'a fault publishes the trimmed copy as faultString');
});

// One SCGI answer, in the shape both transports have to agree about. 'clean'
// is a d.hash answer carrying the hash, 'fault' is an rtorrent refusal
// carrying the given text, 'unreachable' is the transport handing back
// nothing.
function upTransportAnswer($kind, $text = '')
{
    return array('kind' => $kind, 'text' => $text);
}

// Drive one rXMLRPCRequest of the REAL php/xmlrpc.php through $answers and
// report what its fault fields held after each run(). The parser needs its own
// include tree (util/settings/scgitransport), so it runs in a separate process
// that gets one JSON scenario file -- the same device
// tests/plugins/erasedata/RemoveWithDataTest.php uses to parse a fault through
// production code. Returns one array(ran, fault, faultString, rawFaultString)
// per answer, in order.
function upRunThroughProductionXMLRPC($dir, $hash, $answers)
{
    $fixture = $dir . '/xmlrpc-transport-fixture';
    if (!is_dir($fixture) && !mkdir($fixture, 0777, true))
        throw new RuntimeException('Unable to create ' . $fixture);
    foreach (array('xmlrpc.php', 'xmlrpc_response.php') as $name)
        if (!copy(testFindRepoRoot() . '/php/' . $name, $fixture . '/' . $name))
            throw new RuntimeException('Unable to copy php/' . $name . ' into ' . $fixture);
    file_put_contents($fixture . '/util.php', '<?php '
        . 'require_once ' . var_export(testFindRepoRoot() . '/php/utility/utf.php', true) . '; '
        . 'class FileUtil{public static function toLog($message){}public static function getTempDirectory(){return null;}}');
    file_put_contents($fixture . '/settings.php', '<?php '
        . 'class rTorrentSettings{public static function get(){static $instance;'
        . 'if(!$instance)$instance=new self();return $instance;}'
        . 'public function patchDeprecatedCommand($command,$name){} '
        . 'public function patchDeprecatedRequest($commands){} '
        . 'public function getCommand($command){return $command;} '
        . 'public function maxContentSize(){return 1048576;}}');
    file_put_contents($fixture . '/scgitransport.php', '<?php '
        . 'class rSCGITransport{const RESPONSE_RAW="raw";public static $raw="";'
        . 'public static function sendConfigured($data,$trusted,$options=array(),&$failure=null,&$connectError=null)'
        . '{return self::$raw;}}');
    $scenario = $fixture . '/scenario.json';
    file_put_contents($scenario, json_encode(array(
        'fixture' => $fixture, 'hash' => $hash, 'answers' => $answers)));
    file_put_contents($fixture . '/run.php', "<?php\n"
        . '$scenario=json_decode(@file_get_contents($argv[1]),true);'
        . 'if(!is_array($scenario)||!isset($scenario["fixture"],$scenario["hash"],$scenario["answers"]))exit(2);'
        . 'set_include_path($scenario["fixture"]);'
        . 'require($scenario["fixture"]."/xmlrpc.php");'
        . '$rpcLogCalls=false;$rpcLogFaults=false;$rpcTimeOut=1;$scgi_host="";$scgi_port=0;'
        . '$hash=$scenario["hash"];'
        . '$request=new rXMLRPCRequest(new rXMLRPCCommand("d.hash",$hash));'
        . '$out=array();'
        . 'foreach($scenario["answers"] as $index=>$answer){'
        . 'if($index>0)$request->addCommand(new rXMLRPCCommand("d.hash",$hash));'
        . 'if($answer["kind"]==="clean")'
        . '$raw="<methodResponse><params><param><value><string>".$hash'
        . '."</string></value></param></params></methodResponse>";'
        . 'elseif($answer["kind"]==="fault")'
        . '$raw="<methodResponse><fault><value><struct>"'
        . '."<member><name>faultCode</name><value><i4>-501</i4></value></member>"'
        . '."<member><name>faultString</name><value><string>"'
        . '.htmlspecialchars($answer["text"],ENT_NOQUOTES,"UTF-8")'
        . '."</string></value></member></struct></value></fault></methodResponse>";'
        . 'else $raw="";'
        . 'rSCGITransport::$raw=$raw;'
        . '$ran=$request->run();'
        . '$out[]=array("ran"=>$ran,"fault"=>$request->fault,'
        . '"faultString"=>$request->faultString,"rawFaultString"=>$request->rawFaultString);}'
        . 'echo json_encode($out);');
    $output = array();
    $status = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -f ' . escapeshellarg($fixture . '/run.php')
        . ' -- ' . escapeshellarg($scenario) . ' 2>&1', $output, $status);
    $text = implode("\n", $output);
    $decoded = json_decode($text, true);
    if ($status !== 0 || !is_array($decoded))
        throw new RuntimeException('the production XMLRPC fixture did not answer (status '
            . $status . '): ' . $text);
    return $decoded;
}

// Run the same answers through the double and report the same four fields.
function upRunThroughDoubleXMLRPC($hash, $answers)
{
    rXMLRPCRequest::reset();
    foreach ($answers as $answer) {
        if ($answer['kind'] === 'clean')
            rXMLRPCRequest::queue('d.hash', true, false, array($hash), '');
        elseif ($answer['kind'] === 'fault')
            rXMLRPCRequest::queue('d.hash', true, true, array(), $answer['text']);
        else
            rXMLRPCRequest::queue('d.hash', false, false, array(), '');
    }
    $request = new rXMLRPCRequest(new rXMLRPCCommand(getCmd('d.hash'), $hash));
    $observed = array();
    foreach ($answers as $answer) {
        $ran = $request->run();
        $observed[] = array('ran' => $ran, 'fault' => $request->fault,
            'faultString' => $request->faultString, 'rawFaultString' => $request->rawFaultString);
    }
    return $observed;
}

function upDescribeTransportAnswer($answer)
{
    if ($answer['kind'] === 'clean') return 'a clean d.hash answer';
    if ($answer['kind'] === 'fault') return 'a fault reading ' . var_export($answer['text'], true);
    return 'an unreachable transport';
}

// The double's transport, compared with the transport rather than with a
// reading of it. The whitelist/verdict test above cannot see this: both
// erasedataTorrentPresence() copies run against the same double, so a fault
// field the double publishes where php/xmlrpc.php leaves it alone is invisible
// there. Compared: run()'s answer and the three fault fields. NOT compared:
// $val, which is the fixture's own payload in the double while php/xmlrpc.php
// fills it from decoded XML scalar leaves; a real fault includes its code and
// text, while fixtures deliberately queue their own payload.
upTest($suite, 'the XMLRPC double models php/xmlrpc.php fault fields across a sequence of answers', function ($dir) {
    $hash = str_repeat('A', 40);
    // One request object driven through six answers, because the divergences
    // that matter are about what a run() leaves behind for the next one.
    $answers = array(
        upTransportAnswer('clean'),
        upTransportAnswer('fault', " info-hash not found\n"),
        upTransportAnswer('clean'),
        upTransportAnswer('unreachable'),
        upTransportAnswer('fault', 'boom'),
        upTransportAnswer('unreachable'),
    );
    $production = upRunThroughProductionXMLRPC($dir, $hash, $answers);
    $double = upRunThroughDoubleXMLRPC($hash, $answers);
    strictAssertSame(count($answers), count($production),
        'the production XMLRPC fixture answered once per queued answer');
    strictAssertSame(count($answers), count($double),
        'the double answered once per queued answer');
    foreach ($answers as $index => $answer) {
        strictAssertSame($production[$index], $double[$index],
            'TestLib.php rXMLRPCRequest diverges from php/xmlrpc.php on answer ' . ($index + 1)
            . ' of ' . count($answers) . ', ' . upDescribeTransportAnswer($answer)
            . ' (php/xmlrpc.php is the expectation)');
    }
    // Both an unqueued command and a queued failed response represent an
    // unavailable transport. Production marks it faulted with a classified
    // reason and clears raw remote text; the double must do the same.
    $fresh = upRunThroughProductionXMLRPC($dir, $hash, array(upTransportAnswer('unreachable')));
    foreach (array('nothing queued', 'a queued fault on an answer that did not run') as $index => $what) {
        rXMLRPCRequest::reset();
        if ($index === 1)
            rXMLRPCRequest::queue('d.hash', false, true, array(), 'info-hash not found');
        $impossible = new rXMLRPCRequest(new rXMLRPCCommand(getCmd('d.hash'), $hash));
        $ran = $impossible->run();
        strictAssertSame($fresh[0],
            array('ran' => $ran, 'fault' => $impossible->fault,
                'faultString' => $impossible->faultString, 'rawFaultString' => $impossible->rawFaultString),
            'with ' . $what . ', the double must look like the unreachable transport it stands for');
    }
});


upTest($suite, 'foreign terminal and failed superseded verdicts never take an announce free pass', function () {
    upLoadKinozalRegistration();
    foreach (array(ruTrackerChecker::STE_DELETED, ruTrackerChecker::STE_ABSORBED,
        ruTrackerChecker::STE_CANT_REACH_TRACKER, ruTrackerChecker::STE_ERROR,
        ruTrackerChecker::STE_INPROGRESS, 0) as $state) {
        $row = upKinozalRow(str_repeat('A', 40), 0, 5);
        $row['state'] = $state;
        $row['time'] = time();
        if (!in_array($state, array(ruTrackerChecker::STE_DELETED, ruTrackerChecker::STE_ABSORBED), true))
            $row['msg'] = ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . str_repeat('B', 40);
        $result = upRunPass(array($row), $checked);
        strictAssertSame(array($row['hash']), $checked, 'state ' . $state . ' still reaches the checker');
        strictAssertSame(0, $result['uptodate'], 'no scheduler verdict replaces stronger evidence');
        upAssertNoCustomWrites('no state or successor pointer write');
    }
});

upTest($suite, 'foreign INPROGRESS rows never take the announce free pass at either age', function () {
    upLoadKinozalRegistration();
    foreach (array('fresh' => time(), 'expired' => time() - ruTrackerChecker::MAX_LOCK_TIME - 1)
        as $age => $timestamp) {
        $row = upKinozalRow(str_repeat('A', 40), 0, 5);
        $row['state'] = ruTrackerChecker::STE_INPROGRESS;
        $row['time'] = $timestamp;
        $checked = array();
        $result = upRunPass(array($row), $checked);
        strictAssertSame(array($row['hash']), $checked, $age . ' row reaches the checker');
        strictAssertSame(0, $result['uptodate'], $age . ' row has no free verdict');
        upAssertNoCustomWrites($age . ' row gets no state write in this pass');
    }
});

upTest($suite, 'every Kinozal topic host is accepted by its declared owner', function () {
    upLoadKinozalRegistration();
    foreach (KinozalCheckImpl::SITE_HOSTS as $host) {
        $url = 'https://' . $host . '/details.php?id=1';
        strictAssertSame(1, preg_match(KinozalCheckImpl::topicPattern(), $url),
            $host . ' is accepted by the topic pattern');
        $owner = ruTrackerChecker::ownerOf($url);
        strictAssertSame('KinozalCheckImpl::download_torrent', isset($owner['handler']) ? $owner['handler'] : null,
            $host . ' belongs to the Kinozal handler');
    }
});

upTest($suite, 'announce authority follows the declared topic owner', function () {
    upLoadKinozalRegistration();
    $comment = 'https://kinozal.tv/details.php?id=1';
    $authority = ruTrackerChecker::announceAuthorityFor($comment);
    strictAssertTrue(is_array($authority) && in_array('kinozal.tv', $authority['authority'], true),
        'the declared owner resolves its trusted announce host');
    strictAssertSame(null,
        ruTrackerChecker::announceAuthorityFor(''),
        'an empty comment has no declared owner');
});

upTest($suite, 'an untimed NOT_NEED successor pointer still reaches its handler', function () {
    upLoadKinozalRegistration();
    $row = upKinozalRow(str_repeat('A', 40), 0, 5);
    $row['state'] = ruTrackerChecker::STE_NOT_NEED;
    $row['time'] = 0;
    $row['msg'] = ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . str_repeat('B', 40);
    $result = upRunPass(array($row), $checked, 0);
    strictAssertSame(array($row['hash']), $checked, 'the untimed successor pointer is not retired by an announce');
    strictAssertSame(0, $result['uptodate'], 'the cached announce does not replace the unresolved verdict');
    upAssertNoCustomWrites('no state or successor pointer write');
});

upTest($suite, 'an undeclared earlier owner prevents a later declared owner from claiming the free pass', function () {
    upLoadKinozalRegistration();
    upWithRegistry(function ($saved) {
        strictSetPrivateStatic('ruTrackerChecker', 'TRACKERS', array('/details\\.php/' => array(
            'handler' => 'SyntheticCheckImpl::download_torrent', 'announceFilter' => '/torrent4me/',
            'announceAuthority' => null, 'topicPattern' => null)) + $saved);
        $row = upKinozalRow(str_repeat('A', 40), 0, 5);
        strictAssertSame(null, ruTrackerChecker::ownerOf($row['comment']), 'the first possible owner is unknown');
        $result = upRunPass(array($row), $checked, 0);
        strictAssertSame(array($row['hash']), $checked, 'ownership uncertainty dispatches the checker');
        strictAssertSame(0, $result['uptodate'], 'no free pass');
    });
});


upTest($suite, 'supported tracker filters follow first registration order without a second registry', function () {
    upLoadKinozalRegistration();
    $priorRegistry = strictGetPrivateStatic('ruTrackerChecker', 'TRACKERS');
    $priorFilters = ruTrackerChecker::supportedTrackers();
    upWithRegistry(function ($saved) {
        $before = ruTrackerChecker::supportedTrackers();
        ruTrackerChecker::registerTracker('/registry-first/', '/announce-first/', 'first');
        ruTrackerChecker::registerTracker('/registry-first/', '/ignored/', 'replacement');
        ruTrackerChecker::registerTracker('/registry-second/', '/announce-second/', 'second');
        strictAssertSame(array_merge($before, array('/announce-first/', '/announce-second/')),
            ruTrackerChecker::supportedTrackers(), 'duplicates are ignored and order is stable');
    });
    strictAssertSame($priorRegistry, strictGetPrivateStatic('ruTrackerChecker', 'TRACKERS'),
        'the scope restores the exact previous registry');
    strictAssertSame($priorFilters, ruTrackerChecker::supportedTrackers(),
        'the scoped registration cannot leak announce filters');
});

upTest($suite, 'a due foreign UPTODATE with stale superseded pointer reaches its handler', function () {
    upLoadKinozalRegistration();
    $row = upKinozalRow(str_repeat('A', 40), 0, 5);
    $row['msg'] = ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . str_repeat('B', 40);
    $row['time'] = time() - 86401;
    $result = upRunPass(array($row), $checked, 1);
    strictAssertSame(array($row['hash']), $checked, 'the handler decides whether the pointer is stale');
    strictAssertSame(0, $result['uptodate'], 'an announce does not settle the topic');
    upAssertNoCustomWrites('the scheduler leaves the pointer to the handler');
});

upTest($suite, 'expired INPROGRESS with a durable correction cannot dispatch against the stale forum', function () {
    $hash = str_repeat('D', 40);
    $record = array('topic' => 200, 'forum' => 22, 'at' => time());
    RuTrackerState::save('updatepass', array('forum_corrections' => array($hash => $record)));
    $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 6, 'bt.t-ru.org',
        (string) ruTrackerChecker::STE_INPROGRESS, '', '', '', '',
        (string) (time() - ruTrackerChecker::MAX_LOCK_TIME - 2)));
    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function ($candidate, $row, $prepare) use (&$checked) {
        strictAssertTrue(is_callable($prepare), 'the scheduler passes a preparation hook to the checker');
        strictAssertSame(true, $prepare($candidate), 'the old mapping is repaired before the handler');
        $checked[] = $candidate;
        strictAssertSame(1, count(rXMLRPCRequest::requestsFor('branch')),
            'the durable forum correction must be installed before a reclaimed P reaches its ordinary handler');
    });
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue('branch', true, false, array('APPLIED'));
    RuTrackerUpdatePass::run($rows);
    strictAssertSame(array($hash), $checked, 'the expired P is checked');
});

upTest($suite, 'unreadable P forum mapping keeps its obligation and skips ordinary handler', function () {
    $hash = str_repeat('D', 40);
    $record = array('topic' => 200, 'forum' => 22, 'at' => time());
    RuTrackerState::save('updatepass', array('forum_corrections' => array($hash => $record)));
    $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 6, 'bt.t-ru.org',
        (string) ruTrackerChecker::STE_INPROGRESS, '', '', '', '',
        (string) (time() - ruTrackerChecker::MAX_LOCK_TIME - 2)));
    $handlerCalls = 0;
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker',
        function ($candidate, $row, $prepare) use (&$handlerCalls) {
            strictAssertTrue(is_callable($prepare), 'the checker receives the pending correction');
            if ($prepare($candidate)) $handlerCalls++;
        });
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), false, false, array());
    $log = testCapturedAppLog(function () use ($rows) { RuTrackerUpdatePass::run($rows); });
    strictAssertSame(0, $handlerCalls, 'uncertain mapping is never used by a handler');
    strictAssertSame($record, RuTrackerState::load('updatepass')['forum_corrections'][$hash] ?? null,
        'the exact durable obligation remains for retry');
    strictAssertTrue(strpos($log, 'chk-forum read unavailable') !== false,
        'the failed RPC is visible in the application log');
});

upTest($suite, 'H07 marker cannot bypass an uninstalled durable forum correction', function () {
    $hash = str_repeat('D', 40);
    $record = array('topic' => 200, 'forum' => 22, 'at' => time());
    $marker = ruTrackerChecker::CHKMSG_SUCCESSOR_MISSING . '|' . str_repeat('F', 40);
    RuTrackerState::save('updatepass', array('forum_corrections' => array($hash => $record)));
    $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 6, 'bt.t-ru.org',
        (string) ruTrackerChecker::STE_NOT_NEED, '', '', '', $marker, (string) time()));
    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function($candidate) use (&$checked) {
        $checked[] = $candidate;
    });
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), false, false, array());
    RuTrackerUpdatePass::run($rows);
    strictAssertSame(array(), $checked,
        'a failed authoritative forum correction cannot authorize the H07 handler on the stale forum');
    strictAssertSame($record,
        RuTrackerState::load('updatepass')['forum_corrections'][$hash] ?? null,
        'the durable forum obligation remains for the next cycle');
});


upTest($suite, 'disabled RuTracker announce cannot bypass a durable forum correction', function () {
    $hash = str_repeat('E', 40);
    $record = array('topic' => 200, 'forum' => 22, 'at' => time());
    RuTrackerState::save('updatepass', array('forum_corrections' => array($hash => $record)));
    $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 6, 'bt.t-ru.org',
        (string) ruTrackerChecker::STE_ERROR, '', '', '', '', (string) time()));
    $rows[0]['trackers'][0]['enabled'] = false;
    $rows[0]['comment'] = 'https://rutracker.org/forum/viewtopic.php?t=200';
    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function($candidate) use (&$checked) {
        $checked[] = $candidate;
    });
    rXMLRPCRequest::reset();
    RuTrackerUpdatePass::run($rows);
    strictAssertSame(array(), $checked,
        'a RuTracker-owned row with no enabled announce must not dispatch before its correction lands');
    strictAssertSame($record,
        RuTrackerState::load('updatepass')['forum_corrections'][$hash] ?? null,
        'the forum obligation remains for retry');
});


upTest($suite, 'disabled RuTracker settled row cannot postpone a durable forum correction', function () {
    $hash = str_repeat('A', 40);
    $record = array('topic' => 200, 'forum' => 22, 'at' => time());
    RuTrackerState::save('updatepass', array('forum_corrections' => array($hash => $record)));
    $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 6, 'bt.t-ru.org',
        (string) ruTrackerChecker::STE_NOT_NEED, '', '', '',
        ruTrackerChecker::CHKMSG_SUPERSEDED . '|' . str_repeat('F', 40), (string) time()));
    $rows[0]['trackers'][0]['enabled'] = false;
    $rows[0]['comment'] = 'https://rutracker.org/forum/viewtopic.php?t=200';
    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function($candidate) use (&$checked) {
        $checked[] = $candidate;
    });
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue('branch', true, false, array('APPLIED'));
    RuTrackerUpdatePass::run($rows);
    strictAssertSame(array($hash), $checked,
        'durable correction is applied before the settled rest even without an enabled RuTracker announce');
    strictAssertSame(1, count(rXMLRPCRequest::requestsFor('branch')),
        'the authoritative forum mapping is written before the handler');
});

upTest($suite, 'failed H07 forum correction retries and dispatches only after mapping install', function () {
    $hash = str_repeat('D', 40);
    $record = array('topic' => 200, 'forum' => 22, 'at' => time());
    $marker = ruTrackerChecker::CHKMSG_SUCCESSOR_MISSING . '|' . str_repeat('F', 40);
    RuTrackerState::save('updatepass', array('forum_corrections' => array($hash => $record)));
    $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 6, 'bt.t-ru.org',
        (string) ruTrackerChecker::STE_NOT_NEED, '', '', '', $marker, (string) time()));
    $checked = array();
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function($candidate) use (&$checked) {
        strictAssertSame(1, count(rXMLRPCRequest::requestsFor('branch')),
            'the authoritative forum mapping is installed before the handler');
        $checked[] = $candidate;
    });

    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), false, false, array());
    $first = RuTrackerUpdatePass::run($rows);
    strictAssertSame(array(), $first['checked'], 'the failed install defers this cycle');
    strictAssertSame(array(), $checked, 'the stale forum is never checked');
    strictAssertSame($record,
        RuTrackerState::load('updatepass')['forum_corrections'][$hash] ?? null,
        'the durable correction survives the failed attempt');
    upAssertNoCustomWrites('the failed attempt preserves state, clock, and H07 marker');

    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom'), true, false, array('200', '55'));
    rXMLRPCRequest::queue('branch', true, false, array('APPLIED'));
    $second = RuTrackerUpdatePass::run($rows);
    strictAssertSame(array($hash), $second['checked'], 'the next cycle retries the same row');
    strictAssertSame(array($hash), $checked, 'handler runs after the forum correction lands');
    strictAssertSame(null,
        RuTrackerState::load('updatepass')['forum_corrections'][$hash] ?? null,
        'the handled correction is acknowledged once');
});

upTest($suite, 'malformed durable forum correction visibly holds ordinary H07 dispatch', function () {
    $hash = str_repeat('D', 40);
    $marker = ruTrackerChecker::CHKMSG_SUCCESSOR_MISSING . '|' . str_repeat('F', 40);
    $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 6, 'bt.t-ru.org',
        (string) ruTrackerChecker::STE_NOT_NEED, '', '', '', $marker, (string) time()));
    foreach (array('null row' => null,
        'noncanonical forum' => array('topic' => 200, 'forum' => '022', 'at' => time())) as $label => $record) {
        RuTrackerState::save('updatepass', array('forum_corrections' => array($hash => $record)));
        $checked = array();
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function($candidate) use (&$checked) {
            $checked[] = $candidate;
        });
        rXMLRPCRequest::reset();
        $log = testCapturedAppLog(function() use ($rows) { RuTrackerUpdatePass::run($rows); });
        strictAssertSame(array(), $checked, $label . ': stale forum cannot reach a handler');
        $stored = RuTrackerState::load('updatepass')['forum_corrections'] ?? array();
        strictAssertTrue(array_key_exists($hash, $stored),
            $label . ': malformed evidence remains inspectable');
        strictAssertTrue(strpos($log, 'updatepass.json') !== false
            && strpos($log, $hash) !== false
            && strpos($log, 'no chk-forum') !== false,
            $label . ': the document, hash and consequence are visible without debug logging');
        upAssertNoCustomWrites($label . ': marker, state and clock are untouched');
    }
});

upTest($suite, 'malformed durable correction cannot bypass claimed P preparation', function () {
    $hash = str_repeat('D', 40);
    $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 6, 'bt.t-ru.org',
        (string) ruTrackerChecker::STE_INPROGRESS, '', '', '', '',
        (string) (time() - ruTrackerChecker::MAX_LOCK_TIME - 2)));
    foreach (array('null row' => null, 'scalar row' => 'invalid') as $label => $record) {
        RuTrackerState::save('updatepass', array('forum_corrections' => array($hash => $record)));
        $handlerCalls = 0;
        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker',
            function($candidate, $row, $prepare) use (&$handlerCalls) {
                if ($prepare === null || $prepare($candidate)) $handlerCalls++;
            });
        rXMLRPCRequest::reset();
        $log = testCapturedAppLog(function() use ($rows) { RuTrackerUpdatePass::run($rows); });
        strictAssertSame(0, $handlerCalls,
            $label . ': P cannot call the handler on an uninstalled forum');
        $stored = RuTrackerState::load('updatepass')['forum_corrections'] ?? array();
        strictAssertTrue(array_key_exists($hash, $stored),
            $label . ': malformed durable evidence remains inspectable');
        strictAssertTrue(strpos($log, 'updatepass.json') !== false
            && strpos($log, $hash) !== false
            && strpos($log, 'no chk-forum') !== false,
            $label . ': the P refusal is visible without debug logging');
    }
});

upTest($suite, 'fresh P with a correction leaves the owning worker and record alone', function () {
    $hash = str_repeat('D', 40);
    $record = array('topic' => 200, 'forum' => 22, 'at' => time());
    RuTrackerState::save('updatepass', array('forum_corrections' => array($hash => $record)));
    $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 6, 'bt.t-ru.org',
        (string) ruTrackerChecker::STE_INPROGRESS, '', '', '', '', (string) time()));
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', null);
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom1',
        'd.get_local_id', 'd.get_custom'), true, false,
        array((string) ruTrackerChecker::STE_INPROGRESS, (string) time(), '',
            str_repeat('1', 40), ''));
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_local_id'),
        true, false, array('', '', str_repeat('1', 40)));
    RuTrackerUpdatePass::run($rows);
    strictAssertSame(array(), rXMLRPCRequest::requestsFor('branch'),
        'a fresh P causes neither forum installation nor a second checker write');
    strictAssertSame($record,
        RuTrackerState::load('updatepass')['forum_corrections'][$hash] ?? null,
        'the active worker retains its correction for later');
});

upTest($suite, 'malformed correction cannot suppress META_PENDING pump', function () {
    $hash = str_repeat('E', 40);
    RuTrackerState::save('updatepass', array('forum_corrections' => array($hash => null)));
    $rows = RuTrackerUpdatePass::parseMulticall(upRow($hash, 0, 'bt.t-ru.org',
        (string) ruTrackerChecker::STE_META_PENDING));
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', null);
    RuTrackerMetaFetch::$calls = array();
    RuTrackerMetaFetch::$result = ruTrackerChecker::STE_META_PENDING;
    rXMLRPCRequest::reset();
    rXMLRPCRequest::queue(array('d.get_custom', 'd.get_custom', 'd.get_custom1',
        'd.get_local_id', 'd.get_custom'), true, false,
        array((string) ruTrackerChecker::STE_META_PENDING, (string) time(), '',
            str_repeat('1', 40), ''));
    $log = testCapturedAppLog(function() use ($rows) { RuTrackerUpdatePass::run($rows); });
    strictAssertSame(1, count(RuTrackerMetaFetch::$calls),
        'owned metadata progresses before any ordinary forum check');
    $stored = RuTrackerState::load('updatepass')['forum_corrections'] ?? array();
    strictAssertTrue(array_key_exists($hash, $stored),
        'the malformed correction is retained for inspection');
    strictAssertTrue(strpos($log, 'updatepass.json') !== false && strpos($log, $hash) !== false,
        'the malformed correction remains visible while M progresses');
});

// The backoff createTorrent() records when a replacement is refused for a
// local file-operation reason, written in its stored shape so these cases do
// not depend on the writer they are checking against.
function upSeedReplacementBackoff($entries)
{
    RuTrackerState::update('updatepass', function ($state) use ($entries) {
        $state['replacement_backoff'][RuTrackerState::daemonKey()] = $entries;
        return $state;
    });
}

// Production evidence (2026-10-11, Docker Desktop 9p): an updated topic re-ran
// layer 2 and the whole BEP-9 metadata fetch every hourly cycle, only for the
// erasedata cleanup admission to refuse the replacement again for the same
// local reason.
upTest($suite, 'a locally refused replacement waits out its backoff instead of redoing the tracker work', function () {
    $refused = str_repeat('A', 40);
    $other = str_repeat('B', 40);
    $error = (string) ruTrackerChecker::STE_ERROR;
    $rows = RuTrackerUpdatePass::parseMulticall(array_merge(
        upRow($refused, 6, 'bt.t-ru.org', $error),
        upRow($other, 6, 'bt.t-ru.org', $error)));

    upSeedReplacementBackoff(array($refused => array('until' => time() + 3600, 'length' => 3600)));
    $result = upRunPass($rows, $checked);
    strictAssertSame(array($other), $checked,
        'the postponed row is not dispatched; an ordinary ERROR row still is');
    strictAssertSame(array($other), $result['checked'], 'the cycle summary counts only the dispatched row');
    upAssertNoCustomWrites('a postponed row keeps its visible ERROR verdict untouched');

    upSeedReplacementBackoff(array($refused => array('until' => time() - 1, 'length' => 3600)));
    $result = upRunPass($rows, $checked);
    strictAssertSame(array($refused, $other), $checked, 'an expired backoff dispatches the row again');
});

upTest($suite, 'replacement backoff holds are counted in every selected handler bucket', function () {
    upLoadKinozalRegistration();
    $foreign = upKinozalRow(str_repeat('A', 40), 6, 0);
    $foreign['state'] = ruTrackerChecker::STE_ERROR;
    $own = upParsedRow(str_repeat('B', 40), 'http://bt.t-ru.org/ann|1|6|0#',
        'https://rutracker.org/forum/viewtopic.php?t=12', array('state' => ruTrackerChecker::STE_ERROR));
    upSeedReplacementBackoff(array(
        $foreign['hash'] => array('until' => time() + 3600, 'length' => 3600),
        $own['hash'] => array('until' => time() + 3600, 'length' => 3600),
    ));
    $log = upCapturedLog(function () use ($foreign, $own, &$checked) {
        upRunPass(array($foreign, $own), $checked);
    });
    strictAssertSame(array(), $checked, 'neither held torrent repeats tracker work');
    $metrics = upMetricsByBucket($log);
    foreach (array($foreign, $own) as $row) {
        $bucket = ruTrackerChecker::schedulingBucket($row['comment']);
        strictAssertSame(1, $metrics[$bucket]['replacement_held'] ?? null,
            'the aggregate identifies its held row, including outside the foreign branch');
        strictAssertSame(1, $metrics[$bucket]['rows'], 'the held row remains in the denominator');
        strictAssertSame(0, $metrics[$bucket]['dispatched'], 'a held row is not a dispatch');
    }
    upAssertNoCustomWrites('counting held rows preserves their visible error');
});

upTest($suite, 'the actual update driver repairs a staged replacement before holding its predecessor', function () {
    upLoadKinozalRegistration();
    $old = str_repeat('A', 40);
    $new = str_repeat('B', 40);
    $now = time();
    $staged = $now - 3600;
    $record = $old . '-started-' . $staged;
    upSeedReplacementBackoff(array($old => array('until' => $now + 86400, 'length' => 86400)));
    RuTrackerState::save('forumindex', array('last_sweep' => $now));
    strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', function () {
        throw new RuntimeException('The held predecessor must not reach tracker work');
    });
    rXMLRPCRequest::queue(array('system.client_version', 'system.api_version'), true, false, array('0.16.25', 15));
    $seedingSawRepairs = null;
    // Reply by the actual scan's columns, so removing the driver's sweep
    // reaches semantic assertions rather than misaligning a scripted queue.
    $scan = function ($commands) use ($old, $new, $record, &$seedingSawRepairs) {
        $params = $commands[0]->params;
        if ($params[0] === 'seeding') {
            $seedingSawRepairs = array(sweepBranchOpens($old), count(sweepBranchRequestsForHash($new)));
            return upRow($old, 6, 'tr2.torrent4me.com', (string) ruTrackerChecker::STE_ERROR);
        }
        if (in_array('d.get_custom=chk-replacement', $params, true))
            return array_pad(array($new, sweepFixtureMarker('nonce'), $record), RuTrackerUpdatePass::SWEEP_COLUMNS, '');
        return array();
    };
    for ($i = 0; $i < 3; $i++) rXMLRPCRequest::queue('d.multicall', true, false, $scan);
    sweepDetail(0, 0, 0, 0, 0, '', (string) $staged, 'nonce', $record);
    rXMLRPCRequest::queue('d.hash', true, false, array($old));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_REVIVED));
    rXMLRPCRequest::queue('branch', true, false, array(RuTrackerAtomicOwnership::SENTINEL_ERASED));
    Snoopy::queue(304, '');
    $driver = file_get_contents(testFindRepoRoot() . '/plugins/rutracker_check/update.php');
    $start = strpos($driver, '$cycleLock = RuTrackerState::acquireCycleLock();');
    strictAssertTrue($start !== false, 'the actual driver retains its cycle lock boundary');
    $result = null;
    $log = upCapturedLog(function () use ($driver, $start, &$result) {
        $argv = array('update.php', '');
        $cycleLock = null;
        eval(substr($driver, $start));
        strictAssertTrue(is_resource($cycleLock), 'the actual driver holds its cycle lock during recovery and dispatch');
    });
    strictAssertSame(array(true, 1), $seedingSawRepairs,
        'the real driver restores the predecessor and discards the staged copy before its seeding scan');
    $newBranches = sweepBranchRequestsForHash($new);
    strictAssertSame(1, count($newBranches), 'confirmed revival permits exactly one staged discard');
    strictAssertTrue(strpos($newBranches[0]['commands'][0]->params[3], '$d.erase=') !== false,
        'the successor mutation is the guarded staged erase');
    strictAssertSame(array(), $result['checked'], 'the active backoff still holds ordinary tracker work');
    strictAssertTrue(strpos($log, '"replacement_held":1') !== false,
        'the actual cycle counts the held predecessor after recovery');
    strictAssertSame(1, substr_count($log, 'update: cycle done checker_calls=0 fast_uptodate=0 handler_results='
        . '{"confirmed":0,"unchanged":0,"failed":0,"pending":0,"unconfirmed":0,"not-observed":0} fused='),
        'the actual driver emits exactly one cycle summary with separate call, fast-verdict and handler-result counts');
    strictAssertSame(array($old => $now + 86400), RuTrackerReplacementBackoff::activeUntil($now),
        'recovery does not consume the independent local-failure backoff');
});

upTest($suite, 'a scheduled refusal retries at its intended slot for hourly and shorter cadences', function () {
    $hash = str_repeat('A', 40);
    foreach (array(3600, 300, 60) as $cadence) {
        RuTrackerState::save('updatepass', array());
        $slot = 1800000000;
        foreach (array(3600, 7200, 14400, 28800, 57600, 86400) as $length) {
            $failure = null;
            $until = RuTrackerReplacementBackoff::postpone($hash, $slot + 10, $failure, $slot);
            strictAssertSame($slot + $length, $until,
                'metadata work after a scheduled start must not buy one extra cycle');
            strictAssertSame(array($hash => $until), RuTrackerReplacementBackoff::activeUntil($until - $cadence),
                'the previous configured slot is still held');
            strictAssertSame(array(), RuTrackerReplacementBackoff::activeUntil($until),
                'the intended retry slot is admitted at its exact boundary');
            $slot = $until;
        }
    }
});

// V4-REPL-1: the deadline names a slot exactly. Without a grace, a cycle that
// started one second early would hold the row for a whole further cadence.
upTest($suite, 'the replacement hold grace admits the last moments before a slot and nothing earlier', function () {
    $savedInterval = $GLOBALS['updateInterval'] ?? null;
    try {
        $hash = str_repeat('A', 40);
        $until = 1800007200;
        foreach (array(60 => 60, 5 => 60, 2 => 60, 1 => 30, 0 => 0) as $minutes => $grace) {
            $GLOBALS['updateInterval'] = $minutes;
            strictAssertSame($grace, strictInvoke('RuTrackerUpdatePass', 'replacementHoldTolerance'),
                'the grace is at most a minute and at most half a cadence: ' . $minutes . ' min');
            RuTrackerState::save('updatepass', array());
            upSeedReplacementBackoff(array($hash => array('until' => $until, 'length' => 7200)));
            $held = array($hash => $until);
            if ($grace > 0) {
                strictAssertSame(array(), RuTrackerReplacementBackoff::activeUntil($until - 1, $grace),
                    'a cycle one second before its slot is due');
                strictAssertSame(array(), RuTrackerReplacementBackoff::activeUntil($until - $grace, $grace),
                    'a cycle exactly one grace before its slot is due');
                strictAssertSame($held, RuTrackerReplacementBackoff::activeUntil($until - $grace - 1, $grace),
                    'a cycle earlier than the grace is still held');
                strictAssertSame($held, RuTrackerReplacementBackoff::activeUntil($until - $minutes * 60, $grace),
                    'the previous configured slot is still held');
            } else {
                strictAssertSame($held, RuTrackerReplacementBackoff::activeUntil($until - 1, $grace),
                    'without an installed schedule nothing is admitted early');
                strictAssertSame(array(), RuTrackerReplacementBackoff::activeUntil($until, $grace),
                    'the deadline itself is admitted');
            }
        }
    } finally {
        if ($savedInterval === null) unset($GLOBALS['updateInterval']);
        else $GLOBALS['updateInterval'] = $savedInterval;
    }
});

// Review of V4-REPL-1: the grace admits a cycle that starts early, and the
// refusal that cycle records must then name the slot it was admitted for.
// Counted toward the previous slot, every doubled hold lasted one cadence less.
upTest($suite, 'refusals in cycles that start early keep every doubled hold whole', function () {
    $savedInterval = $GLOBALS['updateInterval'] ?? null;
    $savedRandom = $GLOBALS['schedule_rand'] ?? null;
    try {
        $GLOBALS['schedule_rand'] = 0;
        $hash = str_repeat('A', 40);
        foreach (array(60 => 3600, 5 => 300) as $minutes => $cadence) {
            $GLOBALS['updateInterval'] = $minutes;
            $grace = strictInvoke('RuTrackerUpdatePass', 'replacementHoldTolerance');
            RuTrackerState::save('updatepass', array());
            $slot = 1800000000;
            foreach (array(3600, 7200, 14400) as $length) {
                $now = $slot - 5;
                strictAssertSame(array(), RuTrackerReplacementBackoff::activeUntil($now, $grace),
                    'the cycle five seconds before its slot is admitted: ' . $length);
                $failure = null;
                $until = RuTrackerReplacementBackoff::postpone($hash, $now, $failure,
                    strictInvoke('RuTrackerUpdatePass', 'replacementAttemptSlot', array($now)));
                strictAssertSame($slot + $length, $until, 'the deadline counts from the admitted slot: ' . $length);
                for ($held = $slot + $cadence; $held < $until; $held += $cadence)
                    strictAssertSame(array($hash => $until), RuTrackerReplacementBackoff::activeUntil($held - 5, $grace),
                        'every early cycle inside the hold stays held: ' . ($held - $slot) . ' of ' . $length);
                $slot = $until;
            }
        }
    } finally {
        if ($savedInterval === null) unset($GLOBALS['updateInterval']);
        else $GLOBALS['updateInterval'] = $savedInterval;
        if ($savedRandom === null) unset($GLOBALS['schedule_rand']);
        else $GLOBALS['schedule_rand'] = $savedRandom;
    }
});

upTest($suite, 'an early refusal at the daily cap survives another hash writing before the slot', function () {
    $hash = str_repeat('A', 40);
    $other = str_repeat('B', 40);
    $slot = 1800000000;
    $now = $slot - 5;
    upSeedReplacementBackoff(array($hash => array('until' => $slot, 'length' => 86400)));

    $failure = null;
    $until = RuTrackerReplacementBackoff::postpone($hash, $now, $failure, $slot);
    strictAssertSame($slot + 86400, $until, 'the capped hold still counts from the admitted future slot');
    strictAssertSame(array($hash => $until), RuTrackerReplacementBackoff::activeUntil($now, 60),
        'the reader accepts the capped deadline written by an early cycle');

    RuTrackerReplacementBackoff::postpone($other, $now + 1);
    strictAssertSame(array('until' => $until, 'length' => 86400),
        RuTrackerState::load('updatepass')['replacement_backoff'][RuTrackerState::daemonKey()][$hash] ?? null,
        'another hash cannot prune the valid capped hold before the nominal slot');
    strictAssertSame(array($hash => $until), RuTrackerReplacementBackoff::activeUntil($slot + 3600 - 5, 60),
        'the next hourly cycle remains held after that interleaved write');

    upSeedReplacementBackoff(array(
        $hash => array('until' => $now + 86400 + 60, 'length' => 86400),
        $other => array('until' => $now + 86400 + 61, 'length' => 86400),
    ));
    strictAssertSame(array($hash => $now + 86400 + 60), RuTrackerReplacementBackoff::activeUntil($now),
        'the maximum early-start horizon is accepted but one second beyond it holds nothing');
});

upTest($suite, 'a retry cycle that starts just before its slot is not held for another cadence', function () {
    $savedInterval = $GLOBALS['updateInterval'] ?? null;
    try {
        $hash = str_repeat('A', 40);
        $rows = RuTrackerUpdatePass::parseMulticall(
            upRow($hash, 6, 'bt.t-ru.org', (string) ruTrackerChecker::STE_ERROR));
        foreach (array(60 => 60, 1 => 30) as $minutes => $grace) {
            $GLOBALS['updateInterval'] = $minutes;
            // A few seconds ahead: the retry slot's cycle started early.
            upSeedReplacementBackoff(array($hash => array('until' => time() + 5, 'length' => 3600)));
            upRunPass($rows, $checked);
            strictAssertSame(array($hash), $checked,
                'the scheduler pass admits a cycle started just before its retry slot: ' . $minutes . ' min');
            // Ten seconds of margin keep a clock tick during the pass harmless.
            upSeedReplacementBackoff(array($hash => array('until' => time() + $grace + 10, 'length' => 3600)));
            upRunPass($rows, $checked);
            strictAssertSame(array(), $checked,
                'a deadline beyond the grace still holds the row: ' . $minutes . ' min');
        }
    } finally {
        if ($savedInterval === null) unset($GLOBALS['updateInterval']);
        else $GLOBALS['updateInterval'] = $savedInterval;
    }
});

upTest($suite, 'replacement attempt slots use the installed scheduler alignment and configured cadence', function () {
    $savedInterval = $GLOBALS['updateInterval'] ?? null;
    $savedRandom = $GLOBALS['schedule_rand'] ?? null;
    try {
        $GLOBALS['schedule_rand'] = 0;
        foreach (array(60 => 3600, 5 => 300, 1 => 60) as $minutes => $cadence) {
            $GLOBALS['updateInterval'] = $minutes;
            $grace = min(60, intdiv($cadence, 2));
            // A cycle within the hold grace before a slot belongs to that slot,
            // the same rule activeUntil() applies to the deadline.
            foreach (array(0 => 0, 1 => 0, $cadence - $grace - 1 => 0, $cadence - $grace => $cadence,
                2 * $cadence + 11 => 2 * $cadence, -$grace => 0, -$grace - 1 => -$cadence) as $delay => $owner) {
                strictAssertSame(1800000000 + $owner,
                    strictInvoke('RuTrackerUpdatePass', 'replacementAttemptSlot', array(1800000000 + $delay)),
                    'a row ' . $delay . ' s from a ' . $cadence . ' s slot uses its owning slot, without a fixed hourly adjustment');
            }
        }
        $GLOBALS['updateInterval'] = 0;
        strictAssertSame(null,
            strictInvoke('RuTrackerUpdatePass', 'replacementAttemptSlot', array(1800000000)),
            'a disabled schedule creates no artificial slot');
    } finally {
        if ($savedInterval === null) unset($GLOBALS['updateInterval']);
        else $GLOBALS['updateInterval'] = $savedInterval;
        if ($savedRandom === null) unset($GLOBALS['schedule_rand']);
        else $GLOBALS['schedule_rand'] = $savedRandom;
    }
});

upTest($suite, 'an unscoped legacy replacement backoff cannot identify the affected daemon', function () {
    $hash = str_repeat('A', 40);
    RuTrackerState::save('updatepass', array('replacement_backoff' => array(
        $hash => array('until' => time() + 86400, 'length' => 86400),
    )));
    strictAssertSame(array(), RuTrackerReplacementBackoff::activeUntil(time()),
        'legacy local refusals cannot grant a hold across unrelated daemons');
});

upTest($suite, 'local replacement backoff cannot hold the same hash on another daemon', function () {
    $savedPort = $GLOBALS['scgi_port'] ?? null;
    $hash = str_repeat('A', 40);
    try {
        $GLOBALS['scgi_port'] = 5000;
        RuTrackerReplacementBackoff::postpone($hash, 1800000000);
        $GLOBALS['scgi_port'] = 6000;
        strictAssertSame(array(), RuTrackerReplacementBackoff::activeUntil(1800000001),
            'another daemon has an independent local filesystem and replacement ownership');
        RuTrackerReplacementBackoff::postpone($hash, 1800000001);
        strictAssertSame(true, RuTrackerReplacementBackoff::clear($hash, 1800000002),
            'the second daemon can clear only its own refusal');
        $GLOBALS['scgi_port'] = 5000;
        strictAssertSame(array($hash => 1800003600), RuTrackerReplacementBackoff::activeUntil(1800000002),
            'the first daemon retains its exact refusal after the other commit');
    } finally {
        if ($savedPort === null) unset($GLOBALS['scgi_port']);
        else $GLOBALS['scgi_port'] = $savedPort;
    }
});

upTest($suite, 'a backoff write prunes legacy and stale daemon maps while preserving valid foreign refusals', function () {
    $now = 1800000000;
    $hash = str_repeat('A', 40);
    $other = str_repeat('b', 32);
    $expired = str_repeat('c', 32);
    $foreignEntries = array(
        str_repeat('D', 40) => array('until' => $now + 7200, 'length' => 7200),
        str_repeat('E', 40) => array('until' => $now - 86400, 'length' => 3600),
    );
    foreach (array('postpone', 'clear') as $write) {
        RuTrackerState::save('updatepass', array('keep' => 'another scheduler owner', 'replacement_backoff' => array(
            $hash => array('until' => $now + 3600, 'length' => 3600),
            $other => $foreignEntries + array(str_repeat('F', 40) => array('until' => $now - 86401, 'length' => 3600)),
            $expired => array($hash => array('until' => $now - 86401, 'length' => 3600)),
            str_repeat('d', 32) => 'malformed',
            RuTrackerState::daemonKey() => array($hash => array('until' => $now, 'length' => 3600)),
        )));
        if ($write === 'postpone') RuTrackerReplacementBackoff::postpone($hash, $now);
        else strictAssertSame(true, RuTrackerReplacementBackoff::clear($hash, $now), 'the own committed refusal is cleared');
        $stored = RuTrackerState::load('updatepass');
        strictAssertSame('another scheduler owner', $stored['keep'], 'pruning retains unrelated document fields');
        strictAssertSame($foreignEntries, $stored['replacement_backoff'][$other],
            'every still-valid foreign entry survives, including the exact retention boundary');
        strictAssertSame(false, isset($stored['replacement_backoff'][$hash]), 'legacy entries have no daemon owner');
        strictAssertSame(false, isset($stored['replacement_backoff'][$expired]), 'an expired daemon map is removed');
        strictAssertSame(false, isset($stored['replacement_backoff'][str_repeat('d', 32)]), 'a malformed map is removed');
    }
    foreach (array(null, 'malformed', 17) as $malformed) {
        RuTrackerState::save('updatepass', array('keep' => true, 'replacement_backoff' => $malformed));
        strictAssertSame($now + 3600, RuTrackerReplacementBackoff::postpone($hash, $now),
            'a malformed root does not prevent a fresh owned refusal');
        strictAssertSame(true, RuTrackerState::load('updatepass')['keep'], 'root repair preserves unrelated fields');
    }
});

upTest($suite, 'a replacement backoff holds only the ERROR verdict it was recorded with', function () {
    $states = array(
        str_repeat('A', 40) => ruTrackerChecker::STE_CANT_REACH_TRACKER,
        str_repeat('B', 40) => ruTrackerChecker::STE_UPDATED,
        str_repeat('C', 40) => ruTrackerChecker::STE_META_PENDING,
        str_repeat('D', 40) => ruTrackerChecker::STE_INPROGRESS,
    );
    $entries = array();
    $values = array();
    $host = 0;
    foreach ($states as $hash => $state) {
        $entries[$hash] = array('until' => time() + 3600, 'length' => 3600);
        // One candidate per host keeps every host below the fuse floor.
        $values = array_merge($values, upRow($hash, 6, 'bt' . (++$host) . '.t-ru.org', (string) $state));
    }
    upSeedReplacementBackoff($entries);
    upRunPass(RuTrackerUpdatePass::parseMulticall($values), $checked);
    strictAssertSame(array_keys($states), $checked,
        'a later verdict, an owned metadata fetch and an in-flight claim are never held by the backoff');
});

upTest($suite, 'a foreign torrent is postponed only by its own local replacement refusal', function () {
    upLoadKinozalRegistration();
    $refused = str_repeat('A', 40);
    $unrelated = str_repeat('B', 40);
    $rutracker = str_repeat('C', 40);
    $rows = array(upKinozalRow($refused, 6, 0), upKinozalRow($unrelated, 6, 0));
    foreach ($rows as &$row) $row['state'] = ruTrackerChecker::STE_ERROR;
    unset($row);
    $rows = array_merge($rows, RuTrackerUpdatePass::parseMulticall(
        upRow($rutracker, 6, 'bt.t-ru.org', (string) ruTrackerChecker::STE_ERROR)));
    upSeedReplacementBackoff(array(
        $refused => array('until' => time() + 3600, 'length' => 3600),
        $rutracker => array('until' => time() + 3600, 'length' => 3600),
    ));
    upRunPass($rows, $checked);
    strictAssertSame(array($unrelated), $checked,
        'a RuTracker backoff never suppresses another torrent; each hash answers for itself');
    upAssertNoCustomWrites('postponement writes no foreign state');
});

upTest($suite, 'an unreadable or out-of-range replacement backoff never holds a torrent', function () {
    $hashes = array();
    $values = array();
    foreach (array('A', 'B', 'C', 'D', 'E', 'F') as $letter) {
        $hashes[] = str_repeat($letter, 40);
        // One candidate per host keeps every host below the fuse floor.
        $values = array_merge($values, upRow(str_repeat($letter, 40), 6, 'bt' . $letter . '.t-ru.org',
            (string) ruTrackerChecker::STE_ERROR));
    }
    upSeedReplacementBackoff(array(
        $hashes[0] => array('until' => 'soon', 'length' => 3600),
        $hashes[1] => array('until' => time() + 10 * 86400, 'length' => 86400),
        $hashes[2] => array('until' => time() + 3600, 'length' => 999999),
        $hashes[3] => array('until' => time() + 3600, 'length' => '03600'),
        $hashes[4] => 'postponed',
        $hashes[5] => array('until' => time() + 3600),
    ));
    upRunPass(RuTrackerUpdatePass::parseMulticall($values), $checked);
    strictAssertSame($hashes, $checked,
        'corrupt, far-future or partial entries fail open to the ordinary dispatch');

    RuTrackerState::save('updatepass', array('replacement_backoff' => 'none'));
    upRunPass(RuTrackerUpdatePass::parseMulticall($values), $checked);
    strictAssertSame($hashes, $checked, 'a non-map backoff key holds nothing');
});

upTest($suite, 'the replacement backoff doubles from one hour to a one-day cap and clears on success', function () {
    $hash = str_repeat('a', 40);
    $now = 1800000000;
    $lengths = array();
    for ($i = 0; $i < 7; $i++) {
        $until = RuTrackerReplacementBackoff::postpone($hash, $now);
        $entry = RuTrackerState::load('updatepass')['replacement_backoff'][RuTrackerState::daemonKey()][strtoupper($hash)];
        strictAssertSame($now + $entry['length'], $until, 'the deadline is the recorded length from now');
        $lengths[] = $entry['length'];
        $now = $until + 60; // the next refusal comes on the first cycle after expiry
    }
    strictAssertSame(array(3600, 7200, 14400, 28800, 57600, 86400, 86400), $lengths,
        'each refusal doubles the wait and the wait never exceeds one day');
    strictAssertSame(array(), RuTrackerReplacementBackoff::activeUntil($now),
        'nothing is active once the last deadline has passed');
    strictAssertSame(array(strtoupper($hash) => $now - 60),
        RuTrackerReplacementBackoff::activeUntil($now - 61), 'an unexpired entry is active');

    // A refusal long after the last one starts over: the earlier streak ended.
    $restart = RuTrackerReplacementBackoff::postpone($hash, $now + 2 * 86400);
    strictAssertSame($now + 2 * 86400 + 3600, $restart, 'a stale streak restarts at one hour');

    strictAssertSame(true, RuTrackerReplacementBackoff::clear($hash, $now),
        'clearing an existing entry reports the removal');
    strictAssertSame(false, array_key_exists('replacement_backoff', RuTrackerState::load('updatepass')),
        'the last entry takes its key with it');
    strictAssertSame(false, RuTrackerReplacementBackoff::clear($hash, $now),
        'clearing an absent entry is a no-op');
});

upTest($suite, 'Kinozal batches cover all topics despite view reordering', function () {
    upLoadKinozalRegistration();
    $GLOBALS['rutrackerKinozalCycleInterval'] = 7200;
    upWithKinozalCycleTopics(35, function () {
        $rows = array();
        for ($i = 0; $i < 124; $i++) {
            $row = upKinozalRow(strtoupper(str_pad(dechex($i + 1), 40, '0', STR_PAD_LEFT)), 1, 0);
            $row['comment'] = 'https://kinozal.tv/details.php?id=' . (10000 + $i);
            $rows[] = $row;
        }
        $visited = array();
        for ($pass = 0; $pass < 4; $pass++) {
            if ($pass) upExpireKinozalInterval();
            $visited = array_merge($visited, upRunCursorPass($rows));
            $rows = array_reverse($rows);
        }
        strictAssertSame(124, count(array_unique($visited)), 'all topics are reached across reordered views');
    });
});

upTest($suite, 'Kinozal cursors advance independently for alternating daemons', function () {
    upLoadKinozalRegistration();
    $GLOBALS['rutrackerKinozalCycleInterval'] = 7200;
    $savedPort = $GLOBALS['scgi_port'] ?? null;
    try {
        upWithKinozalCycleTopics(35, function () {
            $fleets = array(array(), array());
            foreach ($fleets as $who => $_) {
                for ($i = 0; $i < 124; $i++) {
                    $row = upKinozalRow(strtoupper(sha1("$who/$i")), 1, 0);
                    $row['comment'] = 'https://kinozal.tv/details.php?id=' . (100000 * ($who + 1) + $i);
                    $fleets[$who][] = $row;
                }
            }
            $visited = array(array(), array());
            for ($pass = 0; $pass < 8; $pass++) {
                $who = $pass % 2;
                $GLOBALS['scgi_port'] = 5000 + $who;
                if ($pass) upExpireKinozalInterval();
                $visited[$who] = array_merge($visited[$who], upRunCursorPass($fleets[$who]));
            }
            foreach ($visited as $who => $hashes)
                strictAssertSame(124, count(array_unique($hashes)), 'daemon ' . $who . ' reaches all topics in four batches');
        });
    } finally {
        if ($savedPort === null) unset($GLOBALS['scgi_port']);
        else $GLOBALS['scgi_port'] = $savedPort;
    }
});

upTest($suite, 'Kinozal orders numeric-looking hashes as strings', function () {
    upLoadKinozalRegistration();
    $GLOBALS['rutrackerKinozalCycleInterval'] = 7200;
    upWithKinozalCycleTopics(1, function () {
        $rows = array();
        foreach (array('3', '2', '1') as $digit) {
            $row = upKinozalRow('0E' . str_repeat($digit, 38), 1, 0);
            $row['comment'] = 'https://kinozal.tv/details.php?id=1000' . $digit;
            $rows[] = $row;
        }
        RuTrackerState::save('kinozal-cycle', array('started_at' => time() - 7200, 'cursor' => $rows[2]['hash']));
        strictAssertSame($rows[1]['hash'], upRunCursorPass($rows)[0], 'the successor is the lexical next hash');
    });
});

exit($suite->run());
