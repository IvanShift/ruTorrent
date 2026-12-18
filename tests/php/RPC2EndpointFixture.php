<?php

require_once(__DIR__ . '/TestCase.php');
require_once(__DIR__ . '/TestHttpServer.php');
require_once(__DIR__ . '/TestTree.php');
require_once(__DIR__ . '/FakeRtorrentDaemon.php');
require_once(__DIR__ . '/RtorrentProbeFixture.php');

/** Serve the real endpoint with a private profile, gateway tree and SCGI peer. */
abstract class RPC2EndpointFixture extends TestCase
{
    protected const HASH = 'C0FFEE0123456789C0FFEE0123456789C0FFEE01';
    protected const ENABLE_GATEWAYS = false;
    private const VERSION_CALL = '<?xml version="1.0"?><methodCall>'
        . '<methodName>system.client_version</methodName><params></params></methodCall>';

    // What the echo gateway answers with. It is written as a plugin's own
    // action.php is: it loads util.php by a path relative to its directory.
    private const ECHO_ACTION = <<<'PHP'
<?php
require_once('../../php/util.php');
file_put_contents(__DIR__ . '/ran', '.', FILE_APPEND);
file_put_contents(__DIR__ . '/input', file_get_contents('php://input'));
header('Content-Type: application/json');
echo json_encode([
    'raw' => isset($HTTP_RAW_POST_DATA) ? $HTTP_RAW_POST_DATA : null,
    'post' => $_POST,
    'request' => $_REQUEST,
    'type' => isset($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : null,
    'directory' => basename(getcwd()),
    'csrf' => $enableCSRFCheck,
]) . "\n  (answered as written)\n";
PHP;

    protected function basic()
    {
        return 'Authorization: Basic ' . base64_encode('user:secret');
    }

    protected function assertServedXML($result, $what)
    {
        $this->assertStatus($result, '200 OK');
        $this->assertTrue(strpos($result['body'], '<string>0.16.28</string>') !== false, $what . ' gets rTorrent\'s answer');
        $this->assertEquals(
            ['system.client_version', 'system.client_version'],
            $result['calls'],
            $what . ' runs the version probe and then the requested call',
        );
        $this->assertEquals(0, $result['runs'], $what . ' runs no gateway');
    }

    protected function assertStatus($result, $status)
    {
        $this->assertTrue(strpos($result['status'], $status) !== false, 'HTTP status is ' . $status . ': ' . $result['status']
            . ' ' . substr($result['body'], 0, 200));
    }

    protected function request($enabled, $ownURL, $operatorLocation, $headers, $type = 'text/xml', $body = self::VERSION_CALL, $method = 'POST', $rtorrent = false, $policy = [])
    {
        $source = realpath(__DIR__ . '/../..');
        $tree = sys_get_temp_dir() . '/rutorrent-rpc-dispatch-' . uniqid('', true);
        $server = null;
        $daemon = null;
        try {
            mkdir($tree, 0700, true);
            copy($source . '/rpc2.php', $tree . '/rpc2.php');
            TestTree::copyRuntime($source, $tree, true);
            foreach (['echo', 'missing'] as $name) {
                mkdir($tree . '/plugins/' . $name, 0700, true);
                file_put_contents($tree . '/plugins/' . $name . '/plugin.info', "plugin.version: 1.0\nplugin.gateway: yes\n");
            }
            file_put_contents($tree . '/plugins/echo/action.php', self::ECHO_ACTION);
            $ini = "[default]\nenabled = no\n";
            foreach ($enabled as $name) {
                $ini .= '[' . $name . "]\nenabled = yes\n";
            }
            file_put_contents($tree . '/conf/plugins.ini', $ini);
            if (isset($policy['proxy'])) {
                file_put_contents($tree . '/conf/xmlrpc_proxy.php', "\n" . $policy['proxy'], FILE_APPEND);
            }
            mkdir($tree . '/profile', 0700, true);
            $daemon = $rtorrent
                ? new FakeRtorrentDaemon(RtorrentProbeFixture::responder(self::HASH), $tree . '/daemon.log', false, RtorrentProbeFixture::replyClassFiles())
                : new FakeRtorrentDaemon([new FakeRtorrentDirectStringReply('0.16.28'),
                    new FakeRtorrentDirectStringReply('0.16.28')], $tree . '/daemon.log');
            file_put_contents($tree . '/conf/config.local.php', "<?php\n"
                . '$topDirectory = ' . var_export($tree . '/', true) . ";\n"
                . '$log_file = ' . var_export($tree . '/rpc2.log', true) . ";\n"
                . '$profilePath = ' . var_export($tree . '/profile', true) . ";\n"
                . "\$scgi_host = '127.0.0.1';\n"
                . '$scgi_port = ' . $daemon->port() . ";\n"
                . "\$rpcTimeOut = 10;\n"
                . ($ownURL ? "\$XMLRPCEndpointOwnURL = true;\n" : '')
                . (($policy['gateways'] ?? static::ENABLE_GATEWAYS) ? "\$XMLRPCEndpointGateways = true;\n" : '')
                . ($policy['local'] ?? ''));
            if (isset($policy['profile'])) {
                mkdir($tree . '/conf/users/user', 0700, true);
                file_put_contents($tree . '/conf/users/user/config.php', "<?php\n" . $policy['profile']);
            }
            file_put_contents($tree . '/prepend.php', "<?php\n"
                . ($operatorLocation ? "\$_SERVER['RUTORRENT_XMLRPC_ENDPOINT'] = 'on';\n" : ''));
            $arguments = ['-d', 'auto_prepend_file=' . $tree . '/prepend.php'];
            if (isset($policy['disable'])) {
                $arguments[] = '-d';
                $arguments[] = 'disable_functions=' . $policy['disable'];
            }
            $server = TestHttpServer::start($tree, $policy['env'] ?? [], $arguments);
            $result = TestHttpServer::request($server->port(), '/rpc2.php', $method, $body, $type, 20, $headers);
            $result['calls'] = $daemon->calls();
            $result['log'] = is_file($tree . '/rpc2.log') ? file_get_contents($tree . '/rpc2.log') : '';
            $result['runs'] = is_file($tree . '/plugins/echo/ran') ? strlen(file_get_contents($tree . '/plugins/echo/ran')) : 0;
            $result['input'] = is_file($tree . '/plugins/echo/input') ? file_get_contents($tree . '/plugins/echo/input') : null;
            return $result;
        } finally {
            if ($server !== null) {
                $server->close();
            }
            if ($daemon !== null) {
                $daemon->stop();
            }
            TestTree::remove($tree);
        }
    }
}
