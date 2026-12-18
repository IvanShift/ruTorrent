<?php

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/../../php/TestTree.php');
require_once(__DIR__ . '/UnpackQuotaFixture.php');

/**
 * unpack.php looks for quotaspace relative to its own file. Copy it into a
 * private tree beside the stand-in so UnpackQuotaMissingTest can run against
 * the checkout at the same time. A symlink to unpack.php would resolve back
 * to the checkout.
 *
 * This is the case that already worked. The guard that stops a missing
 * rquota.php from being fatal -- see UnpackQuotaMissingTest.php -- must not stop
 * a present one from being obeyed.
 */
class UnpackQuotaTest extends TestCase
{
    use UnpackQuotaProbe;

    private static $tree;

    public function setUp()
    {
        $this->beginProbe();
    }

    public function tearDown()
    {
        $this->quotaspaceRegistered(false);
        $this->endProbe();
    }

    public static function prepareUnpack()
    {
        $source = dirname(__DIR__, 3);
        $tree = sys_get_temp_dir() . '/rutorrent-unpack-quota-' . bin2hex(random_bytes(6));
        if (!mkdir($tree, 0700)) {
            throw new RuntimeException('Could not create the private unpack tree');
        }
        self::$tree = $tree;
        register_shutdown_function([TestTree::class, 'remove'], $tree);
        $unpack = '/plugins/unpack/unpack.php';
        if (!mkdir(dirname($tree . $unpack), 0700, true)
            || !symlink($source . '/php', $tree . '/php')
            || !symlink($source . '/plugins/_task', $tree . '/plugins/_task')
            || !copy($source . $unpack, $tree . $unpack)) {
            throw new RuntimeException('Could not prepare the private unpack tree');
        }
        return $tree . $unpack;
    }

    public function setUpClass()
    {
        $file = $this->rquotaPath(self::$tree);
        if (!mkdir(dirname($file), 0700)) {
            throw new RuntimeException('Could not create the quotaspace test directory');
        }
        $stub = $this->pluginSource();
        if (file_put_contents($file, $stub) !== strlen($stub)) {
            throw new RuntimeException('Could not write the quotaspace test stub');
        }
    }

    public function tearDownClass()
    {
        TestTree::remove(self::$tree);
    }

    // Precondition. Every case below is about a quotaspace that is installed.
    public function testThePluginWasPutInPlace()
    {
        $file = $this->rquotaPath(self::$tree);
        $this->assertSame($this->pluginSource(), file_get_contents($file), 'A stand-in quotaspace plugin was installed for this run');
        $this->assertTrue(is_readable($file), 'plugins/quotaspace/rquota.php is readable');
    }

    // Room left: the unpack is none of the quota's business.
    public function testASatisfiedQuotaLetsTheSilentTaskRun()
    {
        $this->quota(true);
        $this->assertTrue($this->silentTaskWasAllowed(), 'A satisfied quota lets the silent unpack proceed');
        $this->assertTrue(class_exists('rQuota', false), 'rQuota was loaded from plugins/quotaspace/rquota.php');
        $this->assertTrue($this->timesLoaded() > 0, 'The quota was actually consulted');
    }

    // Out of room: the autounpack returns before it starts a task.
    public function testAnExceededQuotaStopsTheSilentTask()
    {
        $this->quota(false);
        $this->assertTrue(!$this->silentTaskWasAllowed(), 'An exceeded quota stops the silent unpack');
    }

    public function testASatisfiedQuotaLetsTheManualTaskRun()
    {
        $this->quota(true);
        $this->assertTrue(
            $this->startTaskErrors() != $this->quotaRefusal(),
            'A satisfied quota is not reported as a refusal',
        );
    }

    // The refusal the user sees, unchanged.
    public function testAnExceededQuotaIsReportedToTheManualTask()
    {
        $this->quota(false);
        $this->assertEquals(
            $this->quotaRefusal(),
            $this->startTaskErrors(),
            'An exceeded quota is reported as "Quota limitation was reached. Unpack failed."',
        );
    }

    // The registration is what makes the quota authoritative. An operator who
    // turned quotaspace off must stop being governed by it even though its files
    // are still on disk.
    public function testAnUnregisteredQuotaspaceIsNotConsulted()
    {
        $this->quotaspaceRegistered(false);
        $GLOBALS['rutorrent_test_quota_has_room'] = false;
        $before = $this->timesLoaded();
        $this->assertTrue($this->silentTaskWasAllowed(), 'An unregistered quotaspace does not stop the silent unpack');
        $this->assertEquals($before, $this->timesLoaded(), 'An unregistered quotaspace is never asked');
    }

    // The stand-in reads its answer at call time, so one loaded copy serves both
    // the satisfied and the exceeded case.
    private function pluginSource()
    {
        return "<?php\n\n"
            . "// Written by tests/plugins/unpack/UnpackQuotaTest.php and removed again\n"
            . "// when it finishes. It stands in for the third-party quotaspace plugin,\n"
            . "// which ruTorrent does not ship.\n"
            . "class rQuota\n"
            . "{\n"
            . "\tpublic static \$loads = 0;\n"
            . "\tpublic static function load()\n"
            . "\t{\n"
            . "\t\tself::\$loads++;\n"
            . "\t\treturn new rQuota();\n"
            . "\t}\n"
            . "\tpublic function check()\n"
            . "\t{\n"
            . "\t\treturn !empty(\$GLOBALS['rutorrent_test_quota_has_room']);\n"
            . "\t}\n"
            . "}\n";
    }

    // The stand-in only exists once ruTorrent has loaded it, and a case that
    // asks how often it was loaded must survive its never having been.
    private function timesLoaded()
    {
        return class_exists('rQuota', false) ? rQuota::$loads : 0;
    }

    private function quota($hasRoom)
    {
        $this->quotaspaceRegistered(true);
        $GLOBALS['rutorrent_test_quota_has_room'] = $hasRoom;
    }
}

// Both the core and unpack configuration set globals at file scope.
require_once(UnpackQuotaTest::prepareUnpack());
