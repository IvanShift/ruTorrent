<?php

require_once __DIR__ . '/../../php/TestCase.php';
require_once __DIR__ . '/../../../php/utility/hashfault.php';
require_once __DIR__ . '/../../../plugins/erasedata/outcome.php';

class MoveRpcFaultTest extends TestCase
{
    public function testOnlyCompleteDirectoryRefusalsAllowRollbackAndDropThePath()
    {
        $protected = "Download directory is protected: '/private'.";
        $this->checkFault($protected, 'directory-protected');
        $this->checkFault("Download directory is a child of a protected directory: '/a'b\nc'.", 'directory-protected');
        foreach (['prefix ' . $protected, $protected . "\n", substr($protected, 0, -1),
            "Download directory is protected: ''.", "Download directory is protected: '/private'!"] as $other) {
            $this->checkFault($other, 'rpc-fault');
        }
    }

    public function testClaimStorageErrorsDiscardTheNativeContext()
    {
        $path = '/data/.session/.rutorrent-stop-intents';
        $journal = $path . '/' . str_repeat('A', 40);
        $metadata = ' uid=991 mode=0500 nlink=2; require uid=991 mode=0700 (setgid is allowed)';
        foreach ([
            'cannot sync intent directory entry' => $path . ': Input/output error',
            'cannot create intent directory' => $path . ': Permission denied',
            'cannot open stop intent directory' => $path . ': Permission denied',
            'cannot inspect stop intent directory' => $path . ': Bad file descriptor',
            'unsafe stop intent directory ownership or mode' => $path . $metadata,
            'cannot open stop intent journal' => $journal . ': Permission denied',
            'cannot inspect stop intent journal' => $journal . ': Bad file descriptor',
            'unsafe stop intent journal ownership or mode' => $journal . ' uid=991 mode=0644 nlink=1',
            'partial stop intent journal' => $journal,
            'unreadable stop intent journal' => $journal,
            'malformed stop intent journal' => $journal,
            'stop intent counter exhausted' => $journal,
            'cannot durably stage stop intent' => $journal,
            'cannot durably publish stop intent' => $journal,
            'cannot open session path root /' => 'Too many open files',
            'cannot inspect session path ancestor' => '/data: Input/output error',
            'unsafe session path ancestor ownership or mode' => '/data uid=1 mode=0777 nlink=3',
            'cannot open session path component' => '/data: Permission denied',
            'cannot inspect session path component' => '/data: Bad file descriptor',
            'unsafe session path component ownership or mode' => '/data uid=1 mode=0755 nlink=3',
            'cannot inspect session directory' => '/data/.session: Bad file descriptor',
            'unsafe session directory ownership or mode' => '/data/.session uid=1 mode=0777 nlink=2',
            'cannot reopen session directory' => '/data/.session: Permission denied',
        ] as $reason => $context) {
            $this->checkFault('stop claim: ' . $reason . ': ' . $context, 'stop claim: ' . $reason);
        }
        foreach (['cannot generate stop counter nonce', 'cannot generate stop claim nonce', 'stop intent counter exhausted'] as $reason) {
            $this->checkFault('stop claim: ' . $reason, 'stop claim: ' . $reason);
        }
    }

    public function testQueueFaultsExposeOnlyThePublicNativeReasons()
    {
        foreach ([
            'defer needs Q, expected and next retry', 'defer blocked by lease', 'retry CAS changed',
            'retry must count once or wait', 'retry due invalid', 'retirement blocked by lease',
            'cancel needs Q and reason', 'cancel reason invalid', 'reset requires terminal record',
        ] as $reason) {
            $this->checkFault('autotools: move ' . $reason, 'autotools: move ' . $reason);
        }
        foreach (['record-unsafe', 'record-malformed'] as $internal) {
            $this->checkFault('autotools: move ' . $internal, 'rpc-fault');
        }
        $this->checkFault('stop claim: Permission denied', 'rpc-fault');
    }

    private function checkFault($raw, $expected)
    {
        $fault = MoveRpcFault::fromRequest((object) ['rawFaultString' => $raw]);
        $this->assertSame($expected, MoveRpcFault::detail($fault), $raw);
    }
}
