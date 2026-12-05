<?php

$_ENV['RU_PROFILE_PATH'] = sys_get_temp_dir() . '/rutorrent-suppression-lock-' . getmypid();
define('RETRACKERS_RELOAD_LOCK_WAIT', 1);

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/../../php/TestTree.php');
require_once(__DIR__ . '/../../../plugins/retrackers/retrackers.php');

class RetrackersSuppressionTest extends TestCase
{
    public function testNewSettingsHaveNeverSwitchedSuppressionOn()
    {
        $settings = new rRetrackers();
        $this->assertTrue($settings->suppress === 0);
        $this->assertTrue(!$settings->hasSuppressionSettings());
        $this->assertTrue($settings->tosuppress === []);
    }

    public function testAWorkerWithoutTheLockGetsFalseAndTheReason()
    {
        $settings = FileUtil::getSettingsPath();
        mkdir($settings, 0700, true);
        $path = $settings . '/retrackers-suppression.lock';
        // flock() locks of two opens conflict, in one process too.
        $lock = fopen($path, 'c');
        $cancelled = null;
        try {
            $this->assertTrue(flock($lock, LOCK_EX));
            $this->assertTrue(RetrackersSuppression::runWorker(
                static function () {
                    return(true);
                },
                static function ($reason) use (&$cancelled) {
                    $cancelled = $reason;
                },
            ) === false);
            $this->assertTrue($cancelled === RetrackersSuppression::BUSY);
        } finally {
            fclose($lock);
            TestTree::remove(dirname($settings));
        }
    }

    public function testLockUsesTheSettingsModeInsteadOfTheProcessUmask()
    {
        global $profileMask;
        $previous = $profileMask;
        $profileMask = 0770;
        $settings = FileUtil::getSettingsPath();
        mkdir($settings, 0700, true);
        $mask = umask(0077);
        try {
            $path = $settings . '/retrackers-suppression.lock';
            $this->assertTrue(RetrackersSuppression::withLock(static function () {
                return(true);
            }, true));
            $this->assertTrue((fileperms($path) & 0777) === 0660);
            $this->assertTrue(umask() === 0077, 'the process umask is restored');
        } finally {
            umask($mask);
            $profileMask = $previous;
            TestTree::remove(dirname($settings));
        }
    }
}
