<?php

require_once(__DIR__ . '/TestCase.php');
require_once(__DIR__ . '/../../php/xmlrpc_proxy.php');

class XMLRPCProxyEditedLoadTest extends TestCase
{
    private const EDITED = [
        'load.edited' => 'load.normal',
        'load.start_edited' => 'load.start',
        'load.verbose_edited' => 'load.verbose',
        'load.start_verbose_edited' => 'load.start_verbose',
        'load.raw_edited' => 'load.raw',
        'load.raw_start_edited' => 'load.raw_start',
        'load.raw_verbose_edited' => 'load.raw_verbose',
        'load.raw_start_verbose_edited' => 'load.raw_start_verbose',
    ];

    public function testAHygienicEditedCallStillNeedsTrustedProgress()
    {
        foreach (self::EDITED as $edited => $plain) {
            $data = strpos($plain, 'load.raw') === 0
                ? '<base64>' . base64_encode('d4:infod4:name4:demoee') . '</base64>'
                : '<string>https://example.invalid/demo.torrent</string>';
            $ordinary = $this->decide($plain, $data, 0x101C);
            $this->assertSame('send', $ordinary['action'], $plain . ' is an ordinary load with a valid envelope');
            $decision = $this->decide($edited, $data);
            $this->assertSame('reject', $decision['action'], $edited . ' cannot elevate imported progress');
            $this->assertTrue(strpos(implode("\n", $decision['log']), 'edited load requires trusted resume') !== false, $edited . ' reports the trust decision');
            $older = $this->decide($edited, $data, 0x101C);
            $this->assertSame('reject', $older['action']);
            $this->assertTrue(strpos(implode("\n", $older['log']), 'not native') !== false, $edited . ' requires a version that registers it');
        }
    }

    public function testAnEditedRawCallStillRequiresBase64()
    {
        $decision = $this->decide('load.raw_edited', '<string>ordinary torrent data</string>');
        $this->assertSame('reject', $decision['action']);
        $this->assertTrue(strpos(implode("\n", $decision['log']), 'malformed load call') !== false);
    }

    private function decide($method, $argument, $version = 0x101D)
    {
        $xml = '<?xml version="1.0"?><methodCall><methodName>' . $method . '</methodName><params>'
            . '<param><value><string></string></value></param><param><value>' . $argument . '</value></param>'
            . '</params></methodCall>';
        return XMLRPCProxy::decide($xml, 'sanitize', [], false, ['rtorrentVersion' => $version]);
    }
}
