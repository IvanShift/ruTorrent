<?php

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/../../../php/rtorrent.php');
define('RETRACKERS_IMPORT_ONLY', true);
require_once(__DIR__ . '/../../../plugins/retrackers/update.php');

class RetrackersSuppressionMigrationTest extends TestCase
{
    public function testNativeMigrationProjectsFlagsAndOwnershipByUrl()
    {
        $removed = 'http://fixture.invalid/drop';
        $owned = 'http://fixture.invalid/retain';
        $manual = 'http://fixture.invalid/manual';
        $added = 'http://fixture.invalid/new';
        $addedOther = 'http://other.invalid/new';
        $unmatched = 'http://other.invalid/announce';
        $enabled = 'http://fixture.invalid/enabled';
        $key = 'retrackers-suppressed-' . hash('sha256', 'fixture');
        $snapshot = [
            'family' => 2,
            'scalar' => [
                'directory_base' => '/synthetic', 'recovery_marker' => '', 'recovery_ack' => '',
                'custom1' => '', 'custom2' => '', 'custom3' => '', 'custom4' => '', 'custom5' => '',
                'throttle_name' => '', 'priority' => '1', 'trackers_use_udp' => '1',
            ],
            'generic_map' => [
                ['name' => 'retrackers-recovery', 'value' => ''],
                ['name' => 'retrackers-recovery-ack', 'value' => ''],
                ['name' => $key, 'value' => $removed . ' ' . $owned . ' '],
            ],
            'tracker_topology' => [],
            'tracker_enabled' => [],
        ];
        foreach ([$removed, $owned, $manual, $unmatched, $enabled] as $group => $url) {
            $snapshot['tracker_topology'][] = ['group' => (string) $group, 'url' => $url, 'type' => '1', 'extra' => '0'];
            $snapshot['tracker_enabled'][] = ['url' => $url, 'multiplicity' => 1,
                'state' => in_array($url, [$unmatched, $enabled], true) ? '1' : '0'];
        }
        $projection = ['announce' => $added,
            'announce_list' => [[$added], [$addedOther], [$manual], [$owned], [$unmatched], [$enabled]]];
        $settings = (object) ['suppress' => 1, 'tosuppress' => ['fixture.invalid']];
        $failure = null;
        $commands = RetrackersPostEraseObligation::nativeWorkerCommands($snapshot, $failure, $projection, $settings, 'fixture');
        $this->assertTrue(is_array($commands) && $failure === null);
        $commands = $commands ?: [];
        $this->assertTrue(in_array(
            'd.custom.set="' . $key . '","' . $owned . ' ' . $added . ' "',
            $commands,
            true,
        ), 'the surviving owned tracker and the new disabled tracker own exact URLs');
        // A matching tracker the source already announces to keeps its flag:
        // a migration projects the policy only onto trackers it adds.
        foreach ([$owned, $manual, $added, $addedOther, $unmatched, $enabled] as $url) {
            $matched = array_values(array_filter($commands, function ($command) use ($url) {
                return(strpos($command, 't.multicall=') === 0 && strpos($command, $url) !== false);
            }));
            $method = in_array($url, [$addedOther, $unmatched, $enabled], true) ? 't.enable=' : 't.disable=';
            $this->assertTrue(
                count($matched) === 1 && strpos($matched[0], $method) !== false,
                'the candidate flag matches the live or projected state for ' . $url,
            );
        }
        $this->assertTrue(strpos(implode("\n", $commands), $removed) === false, 'removed tracker ownership is gone');

        array_pop($snapshot['generic_map']);
        $plain = RetrackersPostEraseObligation::nativeWorkerCommands($snapshot, $failure);
        $this->assertTrue(is_array($plain) && strpos(implode("\n", $plain), 't.multicall') === false);
        $this->assertSame($plain, RetrackersPostEraseObligation::nativeWorkerCommands(
            $snapshot,
            $failure,
            $projection,
            (object) ['suppress' => 0, 'tosuppress' => ['fixture.invalid']],
            'fixture',
        ), 'without a policy or a marker the worker sends the commands it sent before');

        $unowned = RetrackersPostEraseObligation::nativeWorkerCommands(
            $snapshot,
            $failure,
            $projection,
            (object) ['suppress' => 1, 'tosuppress' => ['nothing.invalid']],
            'fixture',
        );
        $this->assertTrue(
            is_array($unowned) && strpos(implode("\n", $unowned), $key) === false,
            'a policy that owns nothing adds no empty marker',
        );
        $this->assertSame(false, RetrackersPostEraseObligation::nativeWorkerCommands(
            $snapshot,
            $failure,
            $projection,
            (object) ['suppress' => 1, 'tosuppress' => ['']],
            'fixture',
        ), 'a stored list the form would refuse, such as an empty pattern that matches every URL, plans no load');
    }
}
