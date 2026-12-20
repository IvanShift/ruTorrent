<?php

define('MOVE_WORKER_TEST_LIBRARY', true);
require_once __DIR__ . '/MoveWorkerTest.php';

$suite = new StrictTestSuite();
$blocked = 'autotools: move retirement blocked by lease';
$unreadable = 'autotools: move record-unreadable';
foreach ([
    'state' => ['system.autotools.move_state', $unreadable, 'transport-unavailable', $unreadable],
    'defer' => ['d.autotools.move_defer', 'autotools: move retry CAS changed', 'queue-defer-unconfirmed', 'autotools: move retry CAS changed'],
    'finish' => ['d.autotools.move_finish', $blocked, 'queue-retire-unconfirmed', $blocked],
    'cancel' => ['d.autotools.move_cancel', 'autotools: move cancel reason invalid', 'queue-retire-unconfirmed',
        'autotools: move cancel reason invalid; planning=configuration-declined'],
    'occupied destination' => ['d.autotools.move_defer', 'autotools: move storage-failed', 'queue-defer-unconfirmed',
        'autotools: move storage-failed; planning=destination-occupied'],
    'unknown' => ['system.autotools.move_state', 'unexpected: /private-data', 'transport-unavailable', 'rpc-fault'],
    'read refused' => ['d.autotools.move_finish', null, 'transport-unavailable', $unreadable, $unreadable],
    'both refused' => ['d.autotools.move_finish', $blocked, 'transport-unavailable', $blocked, $unreadable],
    'bad state' => ['d.autotools.move_finish', $blocked, 'queue-state-malformed', $blocked, ['bad']],
] as $case => $scenario) {
    $suite->test('Move queue keeps the code and the first daemon refusal: ' . $case, function () use ($case, $scenario) {
        [$method, $reply, $code, $detail] = $scenario;
        $state = moveWorkerFixture();
        try {
            if ($method === 'd.autotools.move_finish') {
                moveWorkerSeed($state, 'completed', 'absent', true);
            } elseif ($case === 'occupied destination') {
                file_put_contents($state['destination'], 'occupied');
            } elseif ($method === 'd.autotools.move_defer') {
                $state['busy'] = true;
            } elseif ($method === 'd.autotools.move_cancel') {
                $state['autoFilter'] = '/never/';
            }
            $state['replies'] = [[$method, $reply]];
            if (isset($scenario[4])) {
                $state['replies'][] = ['system.autotools.move_state', $scenario[4]];
            }
            [$exit, $after, $calls, $output, $bodies] = moveWorkerRun($state);
            strictAssertSame(1, $exit, 'unconfirmed job stays held: ' . $output);
            strictAssertTrue($after['queued'], 'queue entry remains');
            strictAssertSame(
                $method === 'system.autotools.move_state' ? 2 : 1,
                count(array_keys($calls, $method, true)),
                'only the ownership check may repeat the call',
            );
            $description = $code . ': ' . $detail;
            $notices = preg_grep('/d\.message\.set/', $bodies);
            $notice = (string) end($notices);
            strictAssertTrue(
                strpos($notice, $description . '; consequence=move-held; retry=automatic-until-limit') !== false,
                'the final notice keeps the cause and the retry policy',
            );
            strictAssertTrue(strpos($notice, rawurlencode($description)) !== false, 'the saved outcome keeps the same cause');
            strictAssertTrue(strpos(rawurldecode($notice), '"reason":"' . $code . '"') !== false, 'durable code unchanged');
            $log = file_get_contents($state['root'] . '/errors.log');
            strictAssertTrue(strpos($log, 'held: ' . $description . ';') !== false, 'log names the refusal: ' . $log);
            strictAssertSame(false, strpos($log . rawurldecode(implode('', $notices)), 'private-data'), 'unclassified text stays private');
        } finally {
            strictRemoveTree($state['root']);
        }
    });
}

$suite->test('a lost defer reply leaves the local planning notice in place', function () {
    $state = moveWorkerFixture();
    try {
        file_put_contents($state['destination'], 'occupied');
        $state['replies'] = [['d.autotools.move_defer', null]];
        [$exit, , $calls, , $bodies] = moveWorkerRun($state);
        strictAssertSame(1, $exit, 'the defer is unconfirmed');
        strictAssertSame(1, count(array_keys($calls, 'd.autotools.move_defer', true)), 'one defer');
        $notices = preg_grep('/d\.message\.set/', $bodies);
        strictAssertSame(1, count($notices), 'no new notice without a daemon refusal');
        strictAssertTrue(strpos(reset($notices), 'move refused: destination-occupied') !== false, 'local refusal remains visible');
        $log = file_get_contents($state['root'] . '/errors.log');
        strictAssertTrue(strpos($log, 'held: queue-defer-unconfirmed; planning=destination-occupied;') !== false, 'log keeps both causes');
    } finally {
        strictRemoveTree($state['root']);
    }
});

// Disabled built-ins throw Error starting with PHP 8.
if (PHP_VERSION_ID >= 80000) {
    $suite->test('a failed local notice is not attempted again by the fault handler', function () {
        $state = moveWorkerFixture();
        try {
            file_put_contents($state['destination'], 'occupied');
            $state['disabledFunctions'] = 'rawurlencode';
            [$exit, , $calls] = moveWorkerRun($state);
            strictAssertSame(1, $exit, 'the worker stays held after the encoding error');
            strictAssertSame(2, count(array_keys($calls, 'd.get_directory', true)), 'one planning read and one notice attempt');
            $log = file_get_contents($state['root'] . '/errors.log');
            strictAssertTrue(
                strpos($log, 'rawurlencode') !== false && strpos($log, 'planning=destination-occupied') !== false,
                'the log keeps the encoding error and local cause',
            );
        } finally {
            strictRemoveTree($state['root']);
        }
    });
}

$suite->test('a lost queue reply is not a daemon refusal', function () {
    $state = moveWorkerFixture();
    try {
        $state['replies'] = [['system.autotools.move_state', null]];
        [$exit, , $calls] = moveWorkerRun($state);
        strictAssertSame(1, $exit, 'transport failure holds the worker');
        strictAssertSame(1, count(array_keys($calls, 'system.autotools.move_state', true)), 'no ownership probe');
        strictAssertSame(false, in_array('d.message.set', $calls, true), 'no false refusal');
        $log = file_get_contents($state['root'] . '/errors.log');
        strictAssertTrue(strpos($log, 'held: transport-unavailable;') !== false, 'no invented detail');
    } finally {
        strictRemoveTree($state['root']);
    }
});

$suite->test('a refused file list keeps one notice and one counted retry', function () {
    $state = moveWorkerFixture(true);
    try {
        $reason = 'invalid parameters: info-hash not found';
        $state['replies'] = [['f.multicall', $reason]];
        [$exit, $after, $calls, , $bodies] = moveWorkerRun($state);
        strictAssertSame(0, $exit, 'the existing preflight retry is scheduled');
        strictAssertSame(
            1,
            preg_match('/^r1:' . $state['qid'] . ':1:[0-9]+:preflight-refused$/D', $after['retry']),
            'the retry class and count do not change',
        );
        strictAssertSame(false, in_array('d.autotools.move_begin', $calls, true), 'no claim');
        $description = 'file-list-unconfirmed: ' . $reason;
        strictAssertTrue(strpos(file_get_contents($state['root'] . '/errors.log'), $description) !== false, 'log keeps the reason');
        $written = preg_grep('/d\.message\.set/', $bodies);
        strictAssertSame(1, count($written), 'the generic refusal cannot overwrite the daemon cause');
        $notice = reset($written);
        strictAssertTrue(strpos(rawurldecode($notice), '"reason":"file-list-unconfirmed"') !== false, 'the reason remains a code');
        strictAssertTrue(
            strpos($notice, $description . '; consequence=move-held; retry=automatic-until-limit') !== false,
            'the owner sees the reason and retry policy',
        );
    } finally {
        strictRemoveTree($state['root']);
    }
});

foreach (['exhausted', 'replaced', 'different job', 'different reason', 'defer refused', 'defer lost'] as $case) {
    $suite->test('a file list refusal has one final diagnosis: ' . $case, function () use ($case) {
        $state = moveWorkerFixture(true);
        try {
            $reason = 'invalid parameters: info-hash not found';
            $defer = 'autotools: move retry CAS changed';
            $state['retry'] = 'r1:' . $state['qid'] . ':5:123:preflight-refused';
            $terminal = !in_array($case, ['defer refused', 'defer lost'], true);
            $state['replies'] = [['f.multicall', $reason]];
            if ($terminal) {
                $owner = hash('sha256', $case === 'replaced' ? 'new' : 'tester');
                $qid = $case === 'different job' ? str_repeat('c', 32) : $state['qid'];
                $outcome = $case === 'different reason' ? 'worker-exit' : 'preflight-refused';
                $state['replies'][] = ['d.autotools.move_defer', ['deferred']];
                $state['replies'][] = ['system.autotools.move_state', ['terminal:' . $owner . ':' . $qid . ':' . $outcome]];
            } else {
                $state['replies'][] = ['d.autotools.move_defer', $case === 'defer refused' ? $defer : null];
            }
            [$exit, , $calls, $output, $bodies] = moveWorkerRun($state);
            strictAssertSame($terminal ? 0 : 1, $exit, 'worker status: ' . $output);
            strictAssertSame(1, count(array_keys($calls, 'd.autotools.move_defer', true)), 'one defer');
            $notices = preg_grep('/d\.message\.set/', $bodies);
            $stale = $terminal && $case !== 'exhausted';
            strictAssertSame($stale ? 0 : 1, count($notices), 'one outcome only for the current owner');
            $log = file_get_contents($state['root'] . '/errors.log');
            strictAssertTrue(strpos($log, $reason) !== false, 'the log keeps the first refusal');
            if ($stale) {
                return;
            }
            $notice = rawurldecode(reset($notices));
            strictAssertTrue(strpos($notice, 'file-list-unconfirmed: ' . $reason) !== false, 'original refusal survives');
            $code = $terminal ? 'preflight-refused' : 'queue-defer-unconfirmed';
            strictAssertTrue(strpos($notice, '"reason":"' . $code . '"') !== false, 'existing outcome code');
            strictAssertSame(!$terminal, strpos($notice, 'retry=automatic') !== false, 'no retry promised at the limit');
            strictAssertSame($terminal, strpos($notice, 'retries exhausted; reset with') !== false, 'exhaustion is actionable');
            strictAssertSame($case === 'defer refused', strpos($notice, $defer) !== false, 'only a parsed second refusal is shown');
        } finally {
            strictRemoveTree($state['root']);
        }
    });
}

$suite->test('the last local preflight failure still names the reset command', function () {
    $state = moveWorkerFixture(true);
    try {
        $state['retry'] = 'r1:' . $state['qid'] . ':5:123:preflight-refused';
        $state['replies'] = [['f.multicall', null]];
        [$exit, $after, , , $bodies] = moveWorkerRun($state);
        strictAssertSame(0, $exit, 'worker defers');
        strictAssertSame('r1:' . $state['qid'] . ':6:0:preflight-refused', $after['retry'], 'terminal retry');
        $messages = preg_grep('/d\.message\.set/', $bodies);
        strictAssertTrue(
            strpos(end($messages), 'retries exhausted; reset with tools/autotools-move-reset.php ' . $state['hash']) !== false,
            'terminal diagnosis remains available without a daemon fault',
        );
    } finally {
        strictRemoveTree($state['root']);
    }
});

$suite->test('a confirmed retirement wins over a fault without replay or refusal', function () use ($blocked) {
    $state = moveWorkerFixture();
    try {
        moveWorkerSeed($state, 'completed', 'absent', true);
        $state['replies'] = [['d.autotools.move_finish', $blocked], ['system.autotools.move_state', ['none']]];
        [$exit, , $calls] = moveWorkerRun($state);
        strictAssertSame(0, $exit, 'the queue confirms retirement');
        strictAssertSame(1, count(array_keys($calls, 'd.autotools.move_finish', true)), 'no replay');
        strictAssertSame(false, in_array('d.message.set', $calls, true), 'no false refusal');
        strictAssertSame(false, strpos(file_get_contents($state['root'] . '/errors.log'), $blocked), 'no false alarm');
    } finally {
        strictRemoveTree($state['root']);
    }
});

$suite->test('the completed journal sweep logs the queue refusal', function () use ($unreadable) {
    $state = moveWorkerFixture();
    try {
        moveWorkerSeed($state, 'completed', 'absent', true);
        $state['replies'] = [['system.autotools.move_state', $unreadable]];
        [$exit, , $calls] = moveWorkerRun($state, 'sweep');
        strictAssertSame(0, $exit, 'the sweep continues');
        strictAssertTrue(
            strpos(file_get_contents($state['root'] . '/errors.log'), 'transport-unavailable: ' . $unreadable) !== false,
            'recovery logs the daemon cause',
        );
        strictAssertSame(false, in_array('d.message.set', $calls, true), 'no write without an owner');
    } finally {
        strictRemoveTree($state['root']);
    }
});

foreach ([
    ['readiness', 'system.autotools.move_state', 'autotools: move record-unreadable'],
    ['readiness', 'd.multicall', 'rpc-fault'],
    ['readiness', 'd.custom.items', 'invalid parameters: info-hash not found'],
    ['cold-reset', 'system.autotools.move_state', 'autotools: move record-unreadable'],
    ['cold-reset', 'system.autotools.move_owner', 'autotools: move record-unreadable'],
    ['reset-apply', 'branch', 'autotools: move reset requires terminal record'],
] as [$actor, $method, $reason]) {
    $suite->test('Move CLI reports the queue refusal: ' . $actor . ' ' . $method, function () use ($actor, $method, $reason) {
        $state = moveWorkerFixture();
        try {
            $state['inventoryLoaded'] = true;
            $state['nativeState'] = $method === 'system.autotools.move_owner'
                ? 'held:record-malformed' : 'terminal:' . hash('sha256', 'tester') . ':' . $state['qid'] . ':worker-exit';
            $state['replies'] = [[$method, $reason === 'rpc-fault' ? 'unknown: /private-data' : $reason]];
            [$exit, , $calls, , , , $err] = moveWorkerRun($state, $actor);
            strictAssertSame(2, $exit, 'unconfirmed status is unchanged: ' . $err);
            strictAssertSame(1, count(array_keys($calls, $method, true)), 'no replay');
            strictAssertTrue(strpos($err, ': ' . $reason . ';') !== false, 'classified CLI reason: ' . $err);
            strictAssertSame(false, strpos($err, 'private-data'), 'no raw RPC text');
        } finally {
            strictRemoveTree($state['root']);
        }
    });
}

$suite->test('a refused inventory leaves the terminal count unknown without outcome.php', function () {
    $state = moveWorkerFixture();
    try {
        $state['replies'] = [['d.multicall', 'autotools: move record-unreadable']];
        [$exit, , $calls, $output] = moveWorkerRun($state, 'terminal-count-no-outcome');
        strictAssertSame(0, $exit, 'the optional outcome file is not required: ' . $output);
        strictAssertSame(['d.multicall'], $calls, 'only the inventory was requested');
        strictAssertSame([false, null], json_decode($output, true), 'MoveRpcFault is absent and the count is unknown');
    } finally {
        strictRemoveTree($state['root']);
    }
});

foreach ([
    'reset' => ['reset'],
    'CHANGED' => ['CHANGED'],
    'lost reply' => null,
    'changed owner' => null,
    'changed queue' => null,
    'pending retry' => null,
] as $case => $reply) {
    $suite->test('Move reset checks the receipt without replay: ' . $case, function () use ($case, $reply) {
        $state = moveWorkerFixture();
        try {
            $owner = hash('sha256', 'tester');
            $state['nativeState'] = 'terminal:' . $owner . ':' . $state['qid'] . ':worker-exit';
            $qid = $case === 'changed queue' ? str_repeat('c', 32) : $state['qid'];
            $user = $case === 'changed owner' ? hash('sha256', 'other') : $owner;
            $retry = $case === 'pending retry' ? 'r1:' . $qid . ':1:123:worker-exit' : '';
            $after = $case === 'CHANGED' ? $state['nativeState']
                : 'queued:' . $user . ':' . $qid . ':' . $state['hash'] . ':' . $retry;
            $state['replies'] = [['branch', $reply], ['system.autotools.move_state', [$after]]];
            [$exit, , $calls, $output] = moveWorkerRun($state, 'reset-apply');
            $confirmed = in_array($case, ['reset', 'lost reply'], true);
            strictAssertSame($confirmed ? 0 : 2, $exit, 'reset status: ' . $output);
            strictAssertSame($confirmed, strpos($output, 'will retry automatically') !== false, 'only confirmed resets report success');
            strictAssertSame(!$confirmed, strpos($output, 'AutoTools reset refused: state unconfirmed') !== false, 'unconfirmed resets report refusal');
            strictAssertSame(1, count(array_keys($calls, 'branch', true)), 'one mutation');
            strictAssertSame(
                $case === 'reset' ? 1 : 2,
                count(array_keys($calls, 'system.autotools.move_state', true)),
                'read back only an unconfirmed reset',
            );
        } finally {
            strictRemoveTree($state['root']);
        }
    });
}
exit($suite->run());
