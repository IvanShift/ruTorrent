<?php

require_once(__DIR__ . '/TestCase.php');
require_once(__DIR__ . '/TestTree.php');

class XMLRPCProxyWordSizeTest extends TestCase
{
    public function testAnUnrepresentableNativeColumnFailsClosed()
    {
        // Sharing bit 31 leaves 0.16.33 (i386) or 0.16.65 (amd64) one column past the sign bit.
        $bits = PHP_INT_SIZE * 8;
        $minor = $bits + 1;
        $version = 0x1000 + $minor;
        $release = '0.16.' . $minor;
        $previous = '0.16.' . ($minor - 1);
        $tree = sys_get_temp_dir() . '/native-mask-' . bin2hex(random_bytes(6));
        if (!mkdir($tree, 0700)) {
            throw new RuntimeException('Could not create the native mask test directory');
        }
        try {
            $source = preg_replace(
                '/const NEWEST_016_MINOR = \d+;/',
                'const NEWEST_016_MINOR = ' . $minor . ';',
                file_get_contents(__DIR__ . '/../../php/xmlrpc_proxy.php'),
                -1,
                $count,
            );
            // -1 covers every representable column, but cannot prove the next one.
            $table = '<?php return ["network.port_open" => 1, "group2." => 32764,'
                . ' "shared.only" => 1 << 31, "next.only" => PHP_INT_SIZE > 4 ? (1 << 32) : 0,'
                . ' "sign.only" => PHP_INT_MIN, "d.name" => -1, "system.client_version" => -1];';
            if ($count !== 1 || file_put_contents($tree . '/xmlrpc_proxy.php', $source) !== strlen($source)
                || file_put_contents($tree . '/xmlrpc_proxy_native.php', $table) !== strlen($table)) {
                throw new RuntimeException('Could not prepare the native mask fixture');
            }
            require($tree . '/xmlrpc_proxy.php');

            $this->assertSame(0x0908, XMLRPCProxy::daemonVersionFromString('0.9.8'));
            $this->assertSame($version - 1, XMLRPCProxy::daemonVersionFromString($previous));
            $this->assertTrue(XMLRPCProxy::nativeOnDaemon('network.port_open', 0x0908));
            $this->assertSame(false, XMLRPCProxy::nativeOnDaemon('shared.only', 0x101D));
            foreach ([0x101E, 0x101F, 0x1020] as $shared) {
                $this->assertTrue(XMLRPCProxy::nativeOnDaemon('shared.only', $shared));
                $this->assertSame(false, XMLRPCProxy::nativeOnDaemon('next.only', $shared));
            }
            $this->assertSame(false, XMLRPCProxy::nativeOnDaemon('shared.only', 0x1021));
            $this->assertSame(PHP_INT_SIZE > 4, XMLRPCProxy::nativeOnDaemon('next.only', 0x1021));
            $this->assertTrue(XMLRPCProxy::nativeOnDaemon('sign.only', $version - 1), 'the sign bit is usable');
            $this->assertSame(false, XMLRPCProxy::nativeOnDaemon('network.port_open', $version - 1));
            foreach (['network.port_open', 'group2.', 'd.name'] as $name) {
                $this->assertSame(false, XMLRPCProxy::nativeOnDaemon($name, $version), $name . ' on ' . $release);
            }
            $this->assertSame(false, XMLRPCProxy::nativeOnDaemon('d.name', null), 'no truncated intersection');
            $reply = '<methodResponse><params><param><value><string>' . $release
                . '</string></value></param></params></methodResponse>';
            $this->assertSame(null, XMLRPCProxy::daemonVersionFromReply($reply));
            $reason = 'native method mask limited to ' . $bits . ' bits';
            $this->assertSame(
                'rTorrent ' . $release . ' is not a supported version (supported: 0.9.8 and 0.16.0 to '
                    . $previous . ') (' . $reason . ')',
                XMLRPCProxy::daemonVersionRefusal($reply),
            );
            $call = XMLRPCProxy::daemonVersionProbe();
            foreach ([0x0908, $version - 1] as $supported) {
                $decision = XMLRPCProxy::decide($call, 'sanitize', [], false, ['rtorrentVersion' => $supported]);
                $this->assertSame('send', $decision['action'], 'the requested column still fits');
                $this->assertSame(
                    'd.name',
                    XMLRPCProxy::sanitizeHttprpcCommandParameter('d.name', 'd.name', 'prp', [], $supported),
                );
            }
            foreach ([['rtorrentVersion' => $version], []] as $options) {
                $decision = XMLRPCProxy::decide($call, 'sanitize', [], false, $options);
                $this->assertSame('reject', $decision['action'], 'no untrusted fallback');
                $this->assertSame(
                    ['rejected (unsupported or unreadable rTorrent version): system.client_version (' . $reason . ')'],
                    XMLRPCProxy::decisionLogLines($decision, []),
                );
                $column = $options['rtorrentVersion'] ?? null;
                $this->assertSame(
                    null,
                    XMLRPCProxy::sanitizeHttprpcCommandParameter('d.name', 'd.name', 'prp', [], $column),
                );
            }
        } finally {
            TestTree::remove($tree);
        }
    }
}
