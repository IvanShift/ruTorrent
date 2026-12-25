<?php

require_once(__DIR__ . '/TestCase.php');
require_once(__DIR__ . '/GetpluginsHarness.php');
require_once(__DIR__ . '/../../php/settings.php');

class TrackerStatusCapabilityTest extends TestCase
{
    private const COUNTERS = ['t.success_counter', 't.failed_counter', 't.success_time_last', 't.failed_time_last'];
    private const MESSAGES = ['t.error_message', 't.warning_message'];

    public function testTrackerStatusCommandsAdvertiseOnlyAvailableGetters()
    {
        $counters = self::COUNTERS;
        $all = array_merge($counters, self::MESSAGES);
        foreach ([0x0908, 0x101c] as $version) {
            $this->assertEquals($counters, rTorrentSettings::getTrackerStatusCommands($version, $all));
        }
        $this->assertEquals($counters, rTorrentSettings::getTrackerStatusCommands(0x101d, $counters));
        $this->assertEquals($all, rTorrentSettings::getTrackerStatusCommands(0x101d, $all));
        $this->assertEquals(
            array_merge($counters, ['t.warning_message']),
            rTorrentSettings::getTrackerStatusCommands(0x101d, array_merge($counters, ['t.warning_message'])),
        );
        foreach ($counters as $missing) {
            $this->assertEquals([], rTorrentSettings::getTrackerStatusCommands(0x101d, array_diff($all, [$missing])));
        }
        $this->assertEquals([], rTorrentSettings::getTrackerStatusCommands(0x101d, null));
    }

    public function testBrowserBootstrapIncludesTrackerStatusCommandsFromTheDaemon()
    {
        $modern = array_merge(self::COUNTERS, self::MESSAGES);
        foreach ([
            'modern' => ['0.16.29', array_reverse($modern), $modern],
            '0.16.30' => ['0.16.30', array_reverse($modern), $modern],
            '0.16.31' => ['0.16.31', array_reverse($modern), $modern],
            '0.16.32' => ['0.16.32', array_reverse($modern), $modern],
            'legacy' => ['0.9.8', self::COUNTERS, self::COUNTERS],
            // Before 0.16.29 the proxy refuses both message getters even when listed.
            'pre-0.16.29-listed' => ['0.16.28', $modern, self::COUNTERS],
            'absent' => ['0.16.29', [], []],
            'invalid inventory' => ['0.16.29', array_merge($modern, [1]), []],
        ] as $case => [$version, $methods, $expected]) {
            $harness = new GetpluginsHarness('tracker-status');
            try {
                $harness->withRtorrent(1000, '1000 1001', $version, $methods);
                $output = $harness->run(['RU_TEMP_DIRECTORY' => $harness->directory('temp', 0700)]);
                $this->assertSame(1, preg_match(
                    '/\btheWebUI\.systemInfo\.rTorrent\s*=\s*\{[^}]*?\btrackerStatusCommands\s*:\s*(\[[^\]]*\])/',
                    $output,
                    $found,
                ), 'The bootstrap emits trackerStatusCommands as an array for the ' . $case . ' case.');
                $this->assertSame($expected, json_decode($found[1] ?? 'null'), 'Tracker getters for the ' . $case . ' case.');
            } finally {
                $harness->release();
            }
        }
    }
}
