<?php

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/../../php/PluginEntryDriver.php');
require_once(__DIR__ . '/../../php/TestTree.php');

/**
 * Reading the base path must neither close a running torrent nor open a
 * closed one. Closing after a temporary open can cancel a queued hash check.
 */
class HttprpcGetSavePathTest extends TestCase
{
    public function testAnOpenTorrentIsNeitherOpenedNorClosed()
    {
        $response = $this->post(1, '/frozen/some torrent');
        $this->assertSame(['0', '/frozen/some torrent', '0'], json_decode($response['body'], true));
    }

    public function testAClosedTorrentIsReadWithoutOpeningIt()
    {
        $response = $this->post(0, '');
        $this->assertSame(['0', '/data/some torrent', '0'], json_decode($response['body'], true));
    }

    public function testAnOpenTorrentWithAnEmptyPathIsNotClosed()
    {
        $response = $this->post(1, '');
        $this->assertTrue(
            strpos($response['status'], ' 500 ') !== false,
            'An open torrent with no base path is refused: ' . $response['status'],
        );
    }

    private function post($open, $basePath)
    {
        $base = sys_get_temp_dir() . '/rutorrent-httprpc-savepath-' . bin2hex(random_bytes(8));
        mkdir($base, 0700);
        try {
            // PluginEntryDriver seeds settings without the daemon's method aliases.
            $answers = [
                'd.is_open' => [$open],
                'd.get_base_path' => [$basePath],
                'd.get_directory' => ['/data'],
                'f.get_path' => ['some torrent'],
                'd.is_multi_file' => [0],
            ];
            $daemon = new FakeRtorrentDaemon(new FakeRtorrentMethodReplies($answers), $base . '/calls.log');
            $response = PluginEntryDriver::postForm(
                $base,
                $daemon->port(),
                'plugins/httprpc/action.php',
                'mode=getsavepath&hash=C0FFEE0123456789C0FFEE0123456789C0FFEE01',
            );
            $calls = $daemon->calls();
            $this->assertSame(
                array_keys($answers),
                $calls,
                'Only the path getters run, without d.open or d.close: ' . implode(', ', $calls),
            );
            return $response;
        } finally {
            if (isset($daemon)) {
                $daemon->stop();
            }
            TestTree::remove($base);
        }
    }
}
