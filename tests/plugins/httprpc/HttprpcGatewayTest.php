<?php

require_once(__DIR__ . '/../../php/TestCase.php');
require_once(__DIR__ . '/../../php/TestTree.php');
require_once(__DIR__ . '/../../php/PhpProcess.php');

/**
 * httprpc is an RPC gateway (see php/rpcgateways.php), and the only one
 * ruTorrent ships, so an install that changes nothing has exactly one.
 *
 * The registry cases copy php/, the shipped settings and all plugin.info files
 * into a fresh tree and ask the registry in a separate process.
 */
class HttprpcGatewayTest extends TestCase
{
    private $tree = null;

    public function tearDown()
    {
        if ($this->tree !== null) {
            TestTree::remove($this->tree);
            $this->tree = null;
        }
    }

    public function testHttprpcDeclaresItself()
    {
        $info = file_get_contents(__DIR__ . '/../../../plugins/httprpc/plugin.info');
        $this->assertTrue(preg_match('/^plugin\.gateway:\s*yes\s*$/m', $info) === 1, 'plugin.info says plugin.gateway: yes');
    }

    public function testItIsTheActiveGatewayOfAnInstallThatChangesNothing()
    {
        $this->build(null);
        $this->assertEquals(['httprpc'], $this->ask('echo json_encode(RPCGateways::enabled());'), 'httprpc is the one gateway shipped');
        list($active, $error) = $this->ask('$active = RPCGateways::active($error); echo json_encode([$active, $error]);');
        $this->assertEquals('httprpc', $active['name'] ?? null, 'and the active one');
        $this->assertEquals(
            realpath($this->tree) . '/plugins/httprpc/action.php',
            realpath($active['action'] ?? ''),
            'answering at its own action.php',
        );
        $this->assertEquals(null, $error, 'with nothing to report');
    }

    public function testTurningItOffLeavesNoGateway()
    {
        $this->build("[httprpc]\nenabled = no\n");
        list($active, $error) = $this->ask('$active = RPCGateways::active($error); echo json_encode([$active, $error]);');
        $this->assertEquals(null, $active, 'no gateway');
        $this->assertEquals('No RPC gateway plugin is enabled; enable exactly one in conf/plugins.ini.', $error, 'and the reason');
    }

    private function build($pluginsIni)
    {
        $this->tree = sys_get_temp_dir() . '/rutorrent-httprpc-gateway-' . uniqid('', true);
        $source = realpath(__DIR__ . '/../../..');
        TestTree::copyRuntime($source, $this->tree);
        if ($pluginsIni !== null) {
            file_put_contents($this->tree . '/conf/plugins.ini', "\n" . $pluginsIni, FILE_APPEND);
        }
        foreach (glob($source . '/plugins/*/plugin.info') as $info) {
            $name = basename(dirname($info));
            mkdir($this->tree . '/plugins/' . $name, 0700, true);
            copy($info, $this->tree . '/plugins/' . $name . '/plugin.info');
        }
        copy($source . '/plugins/httprpc/action.php', $this->tree . '/plugins/httprpc/action.php');
        mkdir($this->tree . '/profile', 0700, true);
    }

    private function ask($code)
    {
        $script = '$_ENV["RU_PROFILE_PATH"] = ' . var_export($this->tree . '/profile', true) . ";\n"
            . '$_ENV["RU_LOG_FILE"] = ' . var_export($this->tree . '/errors.log', true) . ";\n"
            . "require('rpcgateways.php');\n" . $code;
        $run = PhpProcess::run(
            array_merge(PhpProcess::sameIni(), ['-d', 'xdebug.mode=off', '-d', 'display_errors=stderr', '-r', $script]),
            ['cwd' => $this->tree . '/php'],
        );
        if ($run['timedOut'] || $run['code'] !== 0 || $run['err'] !== '') {
            throw new RuntimeException('Gateway registry failed: ' . json_encode($run));
        }
        return json_decode($run['out'], true, 512, JSON_THROW_ON_ERROR);
    }
}
