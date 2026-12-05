<?php

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/../../php/FakeRtorrentDaemon.php');
require_once(__DIR__ . '/../../../php/rtorrent.php');
define('RETRACKERS_IMPORT_ONLY', true);
require_once(__DIR__ . '/../../../plugins/retrackers/update.php');

class RetrackersSuppressionMigrationTest extends TestCase
{
    public function testABackslashAndAQuoteInATrackerUrlKeepTheirBytesFromTheReadToTheCandidate()
    {
        // rTorrent writes both into XML text as they are.
        $url = 'http://fixture.invalid/a\\b"c/announce';
        $added = 'http://fixture.invalid/d\\e"f/announce';
        $body = '<?xml version="1.0"?><methodResponse><params><param><value><array><data><value><array><data>'
            . '<value><string>' . $url . '</string></value><value><i8>0</i8></value><value><i8>1</i8></value>'
            . '<value><i8>0</i8></value><value><i8>0</i8></value></data></array></value></data></array></value>'
            . '</param></params></methodResponse>';
        $base = sys_get_temp_dir() . '/rsm-' . bin2hex(random_bytes(5));
        mkdir($base, 0700);
        $daemon = new FakeRtorrentDaemon([FakeRtorrentDaemon::raw("Status: 200 OK\r\nContent-Type: text/xml\r\nContent-Length: "
            . strlen($body) . "\r\n\r\n" . $body)], $base . '/calls');
        $GLOBALS['scgi_host'] = '127.0.0.1';
        $GLOBALS['scgi_port'] = $daemon->port();
        try {
            $sample = (new RetrackersDirectRpcAdapter())->sourceTrackerSnapshot(str_repeat('A', 40), $failure);
        } finally {
            $daemon->stop();
            array_map('unlink', glob($base . '/*'));
            rmdir($base);
        }
        $this->assertSame([[$url, '0', '1', '0', '0']], $sample['rows'] ?? $failure, 'the read keeps the bytes rTorrent sent');
        $trackers = self::makeAccessible(new ReflectionMethod('RetrackersStableSourceSnapshot', 'trackers'))
            ->invoke(new RetrackersStableSourceSnapshot(), $sample);
        $this->assertSame([['url' => $url, 'multiplicity' => 1, 'state' => '0']], $trackers['enabled'] ?? null, 'and so does the fold of its rows');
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
                ['name' => $key, 'value' => $url . ' '],
            ],
            'tracker_topology' => $trackers['topology'],
            'tracker_enabled' => $trackers['enabled'],
        ];
        $commands = RetrackersPostEraseObligation::nativeWorkerCommands(
            $snapshot,
            $failure,
            ['announce' => $url, 'announce_list' => [[$url], [$added]]],
            (object) ['suppress' => 1, 'tosuppress' => ['fixture.invalid']],
            'fixture',
        );
        $this->assertSame(null, $failure);
        $commands = is_array($commands) ? $commands : [];
        $this->assertTrue(in_array('d.custom.set=' . rTorrent::quoteCommandArg($key) . ','
            . rTorrent::quoteCommandArg($url . ' ' . $added . ' '), $commands, true), 'the projection owns both URLs in their bytes');
        foreach ([$url, $added] as $disabled) {
            $this->assertTrue(in_array(
                't.multicall=,' . rTorrent::quoteCommandArg(RetrackersTrackerURL::switchAction($disabled, false)),
                $commands,
                true,
            ), 'and keeps them disabled: ' . $disabled);
        }
    }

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

    public function testUnrepresentableAdditionUrlIsRefusedBeforeLoad()
    {
        $badUrl = "http://one.test/a\0b";
        $this->assertTrue(
            RetrackersTrackerURL::additionFailure($badUrl) !== null,
            'a tracker URL carrying a NUL byte is refused as an addition',
        );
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
                ['name' => $key, 'value' => ''],
            ],
            'tracker_topology' => [],
            'tracker_enabled' => [],
        ];
        $failure = null;
        $commands = RetrackersPostEraseObligation::nativeWorkerCommands(
            $snapshot,
            $failure,
            ['announce' => $badUrl, 'announce_list' => [[$badUrl]]],
            (object) ['suppress' => 1, 'tosuppress' => ['one.test']],
            'fixture',
        );
        $this->assertSame(false, $commands, 'an unrepresentable candidate tracker URL plans no load');
    }

    public function testFlagsAndOwnershipAreCarriedToNormalizedLibtorrentUrl()
    {
        $url = 'http://one.test/announce';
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
                ['name' => $key, 'value' => $url . ' '],
            ],
            'tracker_topology' => [
                ['group' => '0', 'url' => $url, 'type' => '1', 'extra' => '0'],
            ],
            'tracker_enabled' => [
                ['url' => $url, 'multiplicity' => 1, 'state' => '0'],
            ],
        ];
        $failure = null;
        $commands = RetrackersPostEraseObligation::nativeWorkerCommands(
            $snapshot,
            $failure,
            ['announce' => ' ' . $url . ' ', 'announce_list' => [[' ' . $url . ' ']]],
            (object) ['suppress' => 1, 'tosuppress' => ['one.test']],
            'fixture',
        );
        $this->assertTrue(is_array($commands) && $failure === null, 'whitespace-padded metainfo URL normalizes cleanly');
        $this->assertTrue(
            in_array(
                't.multicall=,' . rTorrent::quoteCommandArg(RetrackersTrackerURL::switchAction($url, false)),
                $commands,
                true,
            ),
            'disabled flag is carried onto the normalized URL libtorrent reads',
        );
        $this->assertTrue(
            in_array(
                'd.custom.set=' . rTorrent::quoteCommandArg($key) . ',' . rTorrent::quoteCommandArg($url . ' '),
                $commands,
                true,
            ),
            'ownership marker is carried onto the normalized URL libtorrent reads',
        );
    }

    public function testUncarriableSourceStateOrMarkerIsRefusedBeforeLoad()
    {
        $url = 'http://one.test/announce';
        $fold = self::makeAccessible(new ReflectionMethod('RetrackersStableSourceSnapshot', 'trackers'));
        // Row columns are [url, group, type, extra, enabled] with sample family 2.
        $mixed = $fold->invoke(new RetrackersStableSourceSnapshot(), [
            'family' => 2,
            'rows' => [
                [$url, '0', '1', '0', '1'],
                [$url, '1', '1', '0', '0'],
            ],
        ]);
        $this->assertTrue(
            is_array($mixed) && $mixed['ambiguous'] === true,
            'mixed enabled/disabled copies of one URL are flagged ambiguous for observe()/capture() refusal',
        );

        $badFlag = $fold->invoke(new RetrackersStableSourceSnapshot(), [
            'family' => 2,
            'rows' => [
                [$url, '0', '1', '0', 'x'],
            ],
        ]);
        $this->assertSame(false, $badFlag, 'non-boolean enabled flag in row[4] is rejected');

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
                ['name' => $key, 'value' => 'not-a-marker'],
            ],
            'tracker_topology' => [
                ['group' => '0', 'url' => $url, 'type' => '1', 'extra' => '0'],
            ],
            'tracker_enabled' => [
                ['url' => $url, 'multiplicity' => 1, 'state' => '1'],
            ],
        ];
        $failure = null;
        $commands = RetrackersPostEraseObligation::nativeWorkerCommands(
            $snapshot,
            $failure,
            ['announce' => $url, 'announce_list' => [[$url]]],
            (object) ['suppress' => 1, 'tosuppress' => ['one.test']],
            'fixture',
        );
        $this->assertSame(false, $commands, 'an unreadable suppression marker is refused before load');
    }
}
