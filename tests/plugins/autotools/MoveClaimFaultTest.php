<?php

define('MOVE_WORKER_TEST_LIBRARY', true);
require_once __DIR__ . '/MoveWorkerTest.php';

$suite = new StrictTestSuite();
foreach ([
    ['d.replay_stop_close_claim', 'published', 'terminal', 'stop claim: terminal replay found a different path'],
    ['d.ack_stop_close_claim', 'started', 'done', 'stop claim: terminal save is not complete'],
    ['d.stop_close_claim_state', 'intent', 'absent', 'stop claim: reserved by another job'],
    ['d.stop_close_claim_state', 'intent', 'absent', 'stop claim: unsafe stop intent directory ownership or mode',
        ': /data/.session/.rutorrent-stop-intents uid=991 mode=0500 nlink=2; require uid=991 mode=0700 (setgid is allowed)'],
    ['d.autotools.move_begin', 'intent', 'absent', 'autotools: move queue changed'],
    ['d.directory.set_if_stop_close_claim', 'claimed', 'active', 'stop claim: download is no longer quiescent'],
    ['d.directory.set_if_stop_close_claim', 'claimed', 'active', 'directory-protected',
        'raw' => "Download directory is protected: '/data/.session'."],
    ['d.start_if_stop_close_claim', 'claimed', 'active', 'stop claim: original download was not started'],
] as $case) {
    $suite->test('worker keeps the refusal from ' . $case[0] . ': ' . $case[3], function () use ($case) {
        [$method, $phase, $lease, $detail] = $case;
        $state = moveWorkerFixture();
        try {
            moveWorkerSeed($state, $phase, $lease, in_array($lease, ['terminal', 'done'], true));
            $state['replies'] = [[$method, $case['raw'] ?? $detail . ($case[4] ?? '')]];
            [$exit, $after, $calls, $output, $bodies] = moveWorkerRun($state);
            strictAssertSame(1, $exit, 'the failed operation stays held: ' . $output);
            strictAssertSame(1, count(array_keys($calls, $method, true)), 'only one attempt');
            strictAssertSame($lease, $after['lease'], 'ownership is unchanged by the refusal');
            strictAssertTrue($after['queued'], 'the worker leaves recovery possible');
            strictAssertTrue(
                is_file($state['root'] . '/session/.autotools-file-jobs/' . $state['hash'] . '.move.json'),
                'the journal is retained',
            );
            $log = file_get_contents($state['root'] . '/errors.log');
            $logged = $detail . '; journal=.autotools-file-jobs/' . $state['hash'] . '.move.json';
            strictAssertTrue(strpos($log, $logged) !== false, 'the application log names the refusal and recovery journal');
            $written = preg_grep('/x-autotools-outcome/', $bodies);
            strictAssertSame(1, count($written), 'one durable outcome for the held move');
            $notice = (string) reset($written);
            $held = $detail . '; consequence=move-held; retry=automatic-until-limit';
            strictAssertTrue(
                strpos($notice, 'd.message.set') !== false && strpos($notice, ': ' . $held) !== false,
                'the torrent explains the refusal and retry',
            );
            strictAssertTrue(strpos($notice, rawurlencode($held)) !== false, 'the saved notice keeps the same detail');
            strictAssertSame(false, strpos(rawurldecode($notice), 'journal='), 'journal location stays in the log');
            foreach (['/data/.session', 'uid=', 'mode=', 'nlink='] as $private) {
                strictAssertSame(false, strpos($log . rawurldecode($notice), $private), 'no private daemon context');
            }
        } finally {
            strictRemoveTree($state['root']);
        }
    });
}

$suite->test('a lost begin reply is not a daemon refusal', function () {
    $state = moveWorkerFixture();
    try {
        $state['drop'] = 'd.autotools.move_begin';
        [$exit, , $calls] = moveWorkerRun($state);
        strictAssertSame(1, $exit, 'the unknown result stays held');
        strictAssertSame(false, in_array('d.message.set', $calls, true), 'no false refusal on the torrent');
        strictAssertTrue(
            strpos(file_get_contents($state['root'] . '/errors.log'), 'rpc-d.autotools.move_begin-unconfirmed;') !== false,
            'the log retains the unconfirmed result',
        );
    } finally {
        strictRemoveTree($state['root']);
    }
});
$suite->test('planning keeps the native detail and the existing retry classification', function () {
    $state = moveWorkerFixture();
    try {
        $state['replies'] = [['d.get_name', 'invalid parameters: info-hash not found']];
        [$exit, $after, $calls, $output, $bodies] = moveWorkerRun($state);
        strictAssertSame(0, $exit, 'defer the worker: ' . $output);
        strictAssertTrue(in_array('d.autotools.move_defer', $calls, true)
            && strpos($after['retry'], 'transport-unavailable') !== false, 'the retry remains a transport failure');
        $description = 'rpc-d.get_name-unconfirmed: invalid parameters: info-hash not found';
        strictAssertTrue(
            strpos(file_get_contents($state['root'] . '/errors.log'), $description) !== false,
            'the planning log explains the fault',
        );
        $notice = implode('', preg_grep('/x-autotools-outcome/', $bodies));
        strictAssertTrue(
            strpos($notice, 'autotools: ' . $description . '; consequence=move-held; retry=automatic-wait') !== false,
            'waiting for transport does not consume an attempt',
        );
    } finally {
        strictRemoveTree($state['root']);
    }
});
foreach ([
    'second fault' => ['d.replay_stop_close_claim', 'terminal', 'd.stop_close_claim_state', 'stop claim: reserved by another job'],
    'bad receipt' => ['d.replay_stop_close_claim', 'terminal', 'd.stop_close_claim_state', ['bad']],
    'foreign receipt' => ['d.replay_stop_close_claim', 'terminal', 'd.stop_close_claim_state',
        ['active|' . str_repeat('e', 32) . ':' . str_repeat('f', 16) . '|1|1|1|' . str_repeat('A', 40)]],
    'start' => ['d.start_if_stop_close_claim', 'active', 'd.stop_close_claim_state', null],
    'directory' => ['d.directory.set_if_stop_close_claim', 'active', 'd.get_directory', null],
] as $case => [$mutation, $lease, $read, $reply]) {
    $suite->test('a failed readback cannot hide the refusal: ' . $case, function () use ($mutation, $lease, $read, $reply) {
        $state = moveWorkerFixture();
        try {
            moveWorkerSeed($state, $lease === 'terminal' ? 'published' : 'claimed', $lease, $lease === 'terminal');
            $detail = 'stop claim: checker ownership appeared during file operation';
            $state['replies'] = [[$mutation, $detail], [$read, $reply]];
            [$exit, , $calls, , $bodies] = moveWorkerRun($state);
            strictAssertSame(1, $exit, 'hold the unconfirmed transition');
            strictAssertSame(1, count(array_keys($calls, $mutation, true)), 'never retry the mutation');
            strictAssertTrue(
                strpos(file_get_contents($state['root'] . '/errors.log'), $detail) !== false,
                'the first fault stays in the log',
            );
            strictAssertTrue(
                strpos(implode('', preg_grep('/x-autotools-outcome/', $bodies)), $detail) !== false,
                'the first fault stays on the download',
            );
        } finally {
            strictRemoveTree($state['root']);
        }
    });
}
$suite->test('a lost replay reply with a done receipt still completes exactly once', function () {
    $state = moveWorkerFixture();
    try {
        moveWorkerSeed($state, 'published', 'terminal', true);
        $state['drop'] = 'd.replay_stop_close_claim';
        [$exit, $after, $calls] = moveWorkerRun($state);
        strictAssertSame(0, $exit, 'the durable receipt wins');
        strictAssertSame('absent', $after['lease'], 'claim released');
        strictAssertSame(1, count(array_keys($calls, 'd.replay_stop_close_claim', true)), 'one replay');
        strictAssertSame(1, count(array_keys($calls, 'd.ack_stop_close_claim', true)), 'one acknowledgement');
        strictAssertSame(false, in_array('d.message.set', $calls, true), 'no false refusal');
    } finally {
        strictRemoveTree($state['root']);
    }
});
$suite->test('a failed notice leaves the original diagnosis and its delivery status in the log', function () {
    $state = moveWorkerFixture();
    try {
        $reason = 'stop claim: already reserved';
        $state['replies'] = [['d.autotools.move_begin', $reason], ['d.get_directory', null]];
        [$exit, $after, $calls] = moveWorkerRun($state);
        strictAssertSame(1, $exit, 'move still held');
        strictAssertTrue($after['queued'], 'recovery still queued');
        strictAssertSame(false, in_array('d.message.set', $calls, true), 'no message without a directory');
        $log = file_get_contents($state['root'] . '/errors.log');
        strictAssertTrue(
            strpos($log, $reason) !== false && strpos($log, 'refusal not shown') !== false,
            'the log reports both failures',
        );
    } finally {
        strictRemoveTree($state['root']);
    }
});
foreach ([
    'removed' => ['none'],
    'replaced' => ['queued:' . hash('sha256', 'tester') . ':' . str_repeat('d', 32) . ':' . str_repeat('A', 40) . ':'],
    'unconfirmed' => null,
] as $case => $current) {
    $suite->test('a stale worker only logs the refusal when ownership is ' . $case, function () use ($current) {
        $state = moveWorkerFixture();
        try {
            $reason = 'autotools: move queue changed';
            $state['replies'] = [['d.autotools.move_begin', $reason], ['system.autotools.move_state', $current]];
            [$exit, , $calls] = moveWorkerRun($state);
            strictAssertSame(1, $exit, 'the failed move is held');
            strictAssertSame(false, in_array('d.message.set', $calls, true), 'no notice for the new owner');
            strictAssertSame(false, in_array('d.set_custom', $calls, true), 'no durable write for the new owner');
            $log = file_get_contents($state['root'] . '/errors.log');
            strictAssertTrue(strpos($log, $reason) !== false, 'the original refusal remains in the log');
            strictAssertTrue(strpos($log, 'ownership retained') === false, 'the log does not claim ownership');
        } finally {
            strictRemoveTree($state['root']);
        }
    });
}
exit($suite->run());
