<?php

require_once(__DIR__ . '/TestCase.php');
require_once(__DIR__ . '/TestTree.php');
require_once(__DIR__ . '/TestHttpServer.php');
require_once(__DIR__ . '/PhpProcess.php');
require_once(__DIR__ . '/../../php/plugingate.php');

/**
 * A plugin turned off in plugins.ini must not answer requests for its own
 * scripts, while enabled and user-defined plugins, and core scripts that
 * include a disabled plugin's files, keep working.
 */
class DisabledPluginGateTest extends TestCase
{
    private const PLUGINS_INI = <<<'INI'
[default]
enabled = user-defined

[off]
enabled = no

[falsy]
enabled = false

[on]
enabled = yes

[userdef]
enabled = user-defined

[peruser]
enabled = yes
INI;

    private const USER_PLUGINS_INI = <<<'INI'
[default]
enabled = user-defined

[peruser]
enabled = no
INI;

    private $tree;
    private $server;

    public function setUp()
    {
        $this->tree = sys_get_temp_dir() . '/rutorrent-plugin-gate-' . uniqid('', true);
        try {
            $this->buildTree();
        } catch (Throwable $e) {
            $this->tearDown();
            throw $e;
        }
    }

    public function tearDown()
    {
        if ($this->server !== null) {
            $this->server->close();
        }
        TestTree::remove($this->tree);
    }

    public function testDisabledPluginEntryPointsAreRefused()
    {
        foreach (['/plugins/off/action.php' => 'off-ran', '/plugins/off/sub/deep.php' => 'off-deep-ran',
            '/plugins/falsy/action.php' => 'falsy-ran'] as $path => $marker) {
            list($status, $body) = $this->get($path);
            $this->assertEquals(403, $status, "$path is refused: $body");
            $this->assertTrue(strpos($body, $marker) === false, "$path did not run: $body");
        }
    }

    public function testEnabledAndUserDefinedPluginsAnswer()
    {
        foreach (['on', 'userdef', 'unlisted', 'peruser'] as $name) {
            list($status, $body) = $this->get('/plugins/' . $name . '/action.php');
            $this->assertEquals(200, $status, "$name answers: $body");
            $this->assertEquals($name . '-ran', $body, "$name runs");
        }
    }

    public function testPerUserPluginsIniIsHonoured()
    {
        list($status, $body) = $this->get('/plugins/peruser/action.php', 'alice');
        $this->assertEquals(403, $status, "per-user plugins.ini disables peruser for alice: $body");
        $this->assertTrue(is_dir($this->tree . '/share/users/alice/settings'), 'the profile belongs to this fixture');
        list($status, $body) = $this->get('/plugins/on/action.php', 'alice');
        $this->assertEquals(200, $status, "alice still reaches on: $body");
    }

    public function testCoreScriptIncludingADisabledPluginFileRuns()
    {
        list($status, $body) = $this->get('/php/includer-fixture.php');
        $this->assertEquals(200, $status, "core includer answers: $body");
        $this->assertEquals('core-ran', $body, 'core includer loaded the plugin file');
    }

    public function testCommandLineRunsAreNotGated()
    {
        $run = PhpProcess::run(
            array_merge(PhpProcess::sameIni(), [$this->tree . '/plugins/off/action.php']),
            ['cwd' => $this->tree, 'env' => $this->environment()],
        );
        $this->assertEquals(0, $run['code'], "command-line run exits 0: {$run['err']}");
        $this->assertEquals('off-ran', $run['out'], 'a disabled plugin\'s script runs from the command line');
    }

    public function testNothingIsRefusedWithoutPluginsIni()
    {
        $ini = $this->tree . '/conf/plugins.ini';
        rename($ini, $ini . '.away');
        try {
            list($status, $body) = $this->get('/plugins/off/action.php');
            $this->assertEquals(200, $status, "without plugins.ini every plugin loads: $body");
            $this->assertEquals('off-ran', $body, 'off runs without plugins.ini');
        } finally {
            rename($ini . '.away', $ini);
        }
    }

    public function testPluginOfNamesTheTopDirectoryUnderPlugins()
    {
        $tree = $this->tree;
        mkdir($tree . '/pluginsx/off', 0700, true);
        file_put_contents($tree . '/pluginsx/off/action.php', "<?php\n");
        file_put_contents($tree . '/plugins/loose.php', "<?php\n");
        $cases = [
            '/plugins/off/action.php' => 'off',
            '/plugins/off/sub/deep.php' => 'off',
            '/plugins/off/sub/../action.php' => 'off',
            '/plugins/on/../off/action.php' => 'off',
            '/plugins/./off//action.php' => 'off',
            '/plugins/off/../../php/util.php' => null,
            '/plugins/loose.php' => null,
            '/plugins/missing/action.php' => null,
            '/pluginsx/off/action.php' => null,
            '/php/util.php' => null,
        ];
        foreach ($cases as $script => $expected) {
            $this->assertTrue(
                PluginGate::pluginOf($tree . $script, $tree) === $expected,
                "$script belongs to " . var_export($expected, true),
            );
        }
        // A web server that does not resolve its document root, as nginx's
        // $document_root does not, names the script by the link.
        $link = $tree . '-link';
        if (@symlink($tree, $link)) {
            try {
                $this->assertTrue(
                    PluginGate::pluginOf($link . '/plugins/off/action.php', $tree) === 'off',
                    'a script named through a linked root belongs to off',
                );
            } finally {
                @unlink($link);
            }
        }
        $this->assertTrue(PluginGate::pluginOf(null, $tree) === null, 'no script, no plugin');
        $this->assertTrue(PluginGate::pluginOf('', $tree) === null, 'empty script, no plugin');
    }

    private function buildTree()
    {
        $source = realpath(__DIR__ . '/../..');
        TestTree::copyRuntime($source, $this->tree);
        mkdir($this->tree . '/conf/users/alice', 0700, true);
        mkdir($this->tree . '/share', 0700, true);
        file_put_contents($this->tree . '/conf/plugins.ini', self::PLUGINS_INI);
        file_put_contents($this->tree . '/conf/users/alice/plugins.ini', self::USER_PLUGINS_INI);
        foreach (['off', 'falsy', 'on', 'userdef', 'peruser', 'unlisted'] as $name) {
            $this->plugin($name, 'action.php', $name . '-ran');
        }
        $this->plugin('off', 'sub/deep.php', 'off-deep-ran');
        file_put_contents($this->tree . '/plugins/off/lib.php', "<?php\n"
            . "require_once(dirname(__FILE__) . '/../../php/util.php');\n"
            . "\$offLibLoaded = true;\n");
        // The core script owns this request even when it includes a plugin file.
        file_put_contents($this->tree . '/php/includer-fixture.php', "<?php\n"
            . "require_once(dirname(__FILE__) . '/../plugins/off/lib.php');\n"
            . "echo \$offLibLoaded ? 'core-ran' : 'core-missed';\n");
        $this->server = TestHttpServer::start($this->tree, $this->environment());
    }

    private function environment()
    {
        return ['RU_PROFILE_PATH' => $this->tree . '/share', 'RU_LOG_FILE' => $this->tree . '/errors.log'];
    }

    private function plugin($name, $relative, $marker)
    {
        $file = $this->tree . '/plugins/' . $name . '/' . $relative;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        $depth = substr_count($relative, '/') + 2;
        file_put_contents($file, "<?php\n"
            . "require_once(dirname(__FILE__) . '" . str_repeat('/..', $depth) . "/php/util.php');\n"
            . "echo " . var_export($marker, true) . ";\n");
    }

    private function get($path, $user = null)
    {
        $headers = $user === null ? [] : ['Authorization: Basic ' . base64_encode($user . ':x')];
        $response = TestHttpServer::request($this->server->port(), $path, 'GET', '', 'text/xml', 10, $headers);
        return [(int) explode(' ', $response['status'])[1], $response['body']];
    }
}
