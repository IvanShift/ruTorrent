<?php

require_once(__DIR__ . '/TestCase.php');
require_once(__DIR__ . '/TestTree.php');
require_once(__DIR__ . '/PhpProcess.php');
require_once(__DIR__ . '/RtorrentProbeFixture.php');

/**
 * php/rpcgateways.php: which enabled plugins declare "plugin.gateway: yes",
 * and the notice php/getplugins.php gives when more than one does.
 *
 * Each case runs the registry and getplugins.php in separate processes
 * with isolated configuration. Both apply the same user choices. The page
 * can only use an action whose plugin also completed startup.
 */
class RPCGatewaysTest extends TestCase
{
    // Every way plugins.ini can leave a plugin on or off, one plugin each.
    private const SECTIONS = <<<'INI'
[p_yes]
enabled = yes
[p_no]
enabled = no
[p_true]
enabled = true
[p_false]
enabled = false
[p_on]
enabled = on
[p_off]
enabled = off
[p_one]
enabled = 1
[p_zero]
enabled = 0
[p_ud]
enabled = user-defined
[p_ud_default_off]
enabled = user-defined
enabledByDefault = no
[p_ud_user_off]
enabled = user-defined
[p_ud_user_on]
enabled = user-defined
enabledByDefault = no
[p_unlaunchable]
enabled = user-defined
[p_no_version]
enabled = yes
[p_plain]
enabled = yes
[p_declared_no]
enabled = yes
INI;

    // [default] answers for p_unset, which has no section of its own.
    private const DEFAULTS = [
        'user-defined' => "[default]\nenabled = user-defined\n",
        'yes' => "[default]\nenabled = yes\n",
        'no' => "[default]\nenabled = no\n",
        'absent' => '',
    ];

    // What the user turned on and off from the UI, as plugins.dat holds it.
    private const LAUNCHED = ['p_ud_user_off' => false, 'p_ud_user_on' => true, 'p_unlaunchable' => false];

    private $tree = null;

    public function tearDown()
    {
        if ($this->tree !== null) {
            TestTree::remove($this->tree);
            $this->tree = null;
        }
    }

    public function testTheRegistryAgreesWithGetpluginsOnEveryEnabledValue()
    {
        foreach (self::DEFAULTS as $label => $defaults) {
            $this->build(self::DEFAULTS[$label] . self::SECTIONS);
            $this->launch(null, self::LAUNCHED);
            $loaded = array_values(array_intersect($this->loadedByGetplugins(null), $this->declared()));
            $registry = $this->registry(null);
            $this->assertEquals(
                $loaded,
                $registry,
                '[default] ' . $label . ': the registry lists the gateways getplugins.php loads, '
                    . json_encode($loaded) . ' and ' . json_encode($registry),
            );
            $expected = ['p_on', 'p_one', 'p_true', 'p_ud', 'p_ud_user_on', 'p_unlaunchable', 'p_yes'];
            if ($label !== 'no') {
                $expected[] = 'p_unset';
            }
            sort($expected);
            $this->assertEquals($expected, $registry, '[default] ' . $label . ': and they are these');
            $this->tearDown();
        }
    }

    public function testAUsersOwnPluginsIniIsTheOneRead()
    {
        $all = '';
        foreach ($this->declared() as $name) {
            $all .= '[' . $name . "]\nenabled = yes\n";
        }
        $this->build($all, ['alice' => self::DEFAULTS['user-defined'] . self::SECTIONS]);
        $this->launch('alice', self::LAUNCHED);
        foreach ([null, 'alice', 'bob'] as $user) {
            $loaded = array_values(array_intersect($this->loadedByGetplugins($user), $this->declared()));
            $registry = $this->registry($user);
            $this->assertEquals(
                $loaded,
                $registry,
                'user ' . var_export($user, true) . ': the registry lists the gateways getplugins.php loads, '
                    . json_encode($loaded) . ' and ' . json_encode($registry),
            );
        }
        $this->assertEquals(
            ['p_on', 'p_one', 'p_true', 'p_ud', 'p_ud_user_on', 'p_unlaunchable', 'p_unset', 'p_yes'],
            $this->registry('alice'),
            'alice gets her own plugins.ini and her own choices',
        );
        $this->assertEquals(
            array_values(array_diff($this->declared(), ['p_no_version'])),
            $this->registry('bob'),
            'bob, with no file of his own, gets the shared one',
        );
    }

    public function testAnUnsetFlagStillHonoursTheUsersChoice()
    {
        $this->build('', [], ['gw_a', 'gw_b']);
        $this->launch(null, ['gw_a' => false]);
        $this->assertEquals(['gw_b'], $this->loadedByGetplugins(null), 'the page honours the user choice');
        $this->assertEquals(['gw_b'], $this->registry(null), 'the registry does too');
        $this->launch(null, ['gw_a' => false, 'gw_b' => false]);
        $this->assertEquals([], $this->registry(null), 'a deselected third-party gateway never becomes the default');
    }

    public function testLegacyDeclarationsAlsoWorkWithoutPluginsIni()
    {
        $this->build('', [], []);
        unlink($this->tree . '/conf/plugins.ini');
        foreach (['gw_a' => 'TrUe', 'gw_b' => '1', 'gw_c' => 'no'] as $name => $flag) {
            $this->plugin($name, "version: 1.0\nplugin.gateway: " . $flag . "\n", false, false);
        }
        mkdir($this->tree . '/plugins/no_info', 0700);
        $this->assertEquals(['gw_a', 'gw_b'], $this->registry(null), 'legacy version key and truthy gateway flags');
        $this->assertEquals(['gw_a', 'gw_b', 'gw_c'], $this->loadedByGetplugins(null), 'all versioned plugins load');
        $this->assertTrue(
            strpos($this->getplugins(null), 'reportRPCGatewayConflict(["gw_a","gw_b"])') !== false,
            'the page names the same two gateways',
        );
    }

    public function testTheCliLoaderUsesUserChoicesThenSharedDefaultsAndCanRunWithoutPluginsIni()
    {
        $names = ['fixed', 'locked', 'personal', 'shared', 'switched'];
        $this->build(
            "[default]\nenabled = no\n[shared]\nenabled = yes\n",
            ['alice' => "[default]\nenabled = user-defined\n[fixed]\nenabled = yes\n"
                . "[shared]\nenabled = no\n[switched]\nenabledByDefault = no\n"],
            $names,
        );
        file_put_contents($this->tree . '/plugins/locked/plugin.info', "plugin.may_be_launched: 0\n", FILE_APPEND);
        $this->launch('alice', ['fixed' => false, 'locked' => false, 'personal' => false, 'shared' => true, 'switched' => true]);
        foreach ($names as $name) {
            file_put_contents($this->tree . '/plugins/' . $name . '/init.php', "<?php echo basename(__DIR__) . PHP_EOL;");
        }
        $daemon = new FakeRtorrentDaemon(
            RtorrentProbeFixture::responder(),
            $this->tree . '/daemon.log',
            false,
            RtorrentProbeFixture::replyClassFiles(),
        );
        try {
            $this->assertEquals(['fixed', 'locked', 'switched'], $this->initialized($daemon), 'only launchable user-defined plugins follow plugins.dat');
            unlink($this->tree . '/conf/users/alice/plugins.ini');
            $this->assertEquals(['shared'], $this->initialized($daemon), 'the shared file applies without a user file');
            unlink($this->tree . '/conf/plugins.ini');
            $this->assertEquals($names, $this->initialized($daemon), 'every plugin loads without either plugins.ini');
        } finally {
            $daemon->stop();
        }
    }

    public function testExactlyOneGatewayIsActive()
    {
        $this->build("[gw_a]\nenabled = no\n[gw_b]\nenabled = no\n[gw_c]\nenabled = no\n", [], ['gw_a', 'gw_b', 'gw_c']);
        list($active, $error) = $this->active();
        $this->assertEquals(null, $active, 'none enabled: no gateway');
        $this->assertEquals('No RPC gateway plugin is enabled; enable exactly one in conf/plugins.ini.', $error, 'and the reason');
        $this->tearDown();

        $this->build("[gw_a]\nenabled = yes\n[gw_b]\nenabled = no\n[gw_c]\nenabled = no\n", [], ['gw_a', 'gw_b', 'gw_c']);
        list($active, $error) = $this->active();
        $this->assertEquals('gw_a', $active['name'] ?? null, 'one enabled: that one');
        $this->assertEquals(
            realpath($this->tree . '/plugins/gw_a/action.php'),
            realpath($active['action'] ?? ''),
            'with its action.php',
        );
        $this->assertEquals(null, $error, 'and no error');
        $this->tearDown();

        $this->build("[gw_a]\nenabled = yes\n[gw_b]\nenabled = yes\n[gw_c]\nenabled = no\n", [], ['gw_a', 'gw_b', 'gw_c']);
        list($active, $error) = $this->active();
        $this->assertEquals(null, $active, 'two enabled: no gateway');
        $this->assertEquals(
            'RPC gateway plugins gw_a and gw_b are both enabled; enable exactly one in conf/plugins.ini.',
            $error,
            'and the error names both',
        );
        $this->tearDown();

        $this->build("[gw_a]\nenabled = yes\n[gw_b]\nenabled = yes\n[gw_c]\nenabled = yes\n", [], ['gw_a', 'gw_b', 'gw_c']);
        list($active, $error) = $this->active();
        $this->assertEquals(null, $active, 'three enabled: no gateway');
        $this->assertEquals(
            'RPC gateway plugins gw_a, gw_b and gw_c are all enabled; enable exactly one in conf/plugins.ini.',
            $error,
            'and the error names all three',
        );
    }

    public function testTheActionMustBeAReadableFileInTheRequestedTree()
    {
        $this->build('', [], ['gw']);
        $root = $this->tree . '/other';
        mkdir($root, 0700);
        rename($this->tree . '/plugins', $root . '/plugins');
        $action = $root . '/plugins/gw/action.php';
        $available = [['name' => 'gw', 'action' => $action], null];
        $unavailable = [null, 'The RPC gateway plugin gw has no action.php.'];
        $this->assertEquals($available, $this->active($root), 'the registry passes the selected root to the action lookup');
        $answer = $this->php(null, '$error = "old"; $path = RPCGateways::action("gw", __DIR__ . "/other", $error);'
            . ' echo json_encode([$path, $error]);', ['rpcgateways.php']);
        $this->assertEquals([$action, null], json_decode($answer, true), 'a successful lookup clears the previous error');

        $this->assertTrue(chmod($action, 0000), 'remove read permissions from the fixture');
        clearstatcache(true, $action);
        // A privileged runner can still read mode 0000. Use the effective access of this process.
        $this->assertEquals(is_readable($action) ? $available : $unavailable, $this->active($root), 'respect read access');
        unlink($action);
        mkdir($action, 0700);
        $this->assertEquals($unavailable, $this->active($root), 'a readable directory is not an action');
    }

    public function testThePageGetsAThirdPartyGatewayURLBeforePluginsStart()
    {
        $this->build("[httprpc]\nenabled = no\n[gw a]\nenabled = yes\n", [], ['httprpc', 'gw a']);
        $output = $this->getplugins(null);
        $this->assertEquals('plugins/gw%20a/action.php', $this->mountPoint($output), 'the plugin is one URL segment');
        $this->assertMountBeforePlugins($output);
        $this->assertEquals(['gw a'], $this->registry(null), 'the same gateway is selected for rpc2.php');
    }

    public function testServerDisabledGatewaySelectsXMLButUserPreferenceKeepsTheFormRoute()
    {
        $this->build("[httprpc]\nenabled = no\n", [], ['httprpc']);
        $this->assertMissingGateway($this->getplugins(null), 'disabled in plugins.ini');
        $this->assertEquals([], $this->registry(null), 'rpc2 observes the administrative ban');
        $this->tearDown();
        $this->build("[httprpc]\nenabled = user-defined\n", [], ['httprpc']);
        $this->launch(null, ['httprpc' => false]);
        $page = $this->getplugins(null);
        $this->assertTrue(strpos($page, 'GatewayMountPoint') === false, 'the server still offers the default form route');
        $this->assertTrue(strpos($page, 'rpcGatewayMissing') === false, 'a UI preference is not a server refusal');
        $this->assertEquals('httprpc', $this->active()[0]['name'] ?? null, 'rpc2 can still serve the default form route');
        unlink($this->tree . '/plugins/httprpc/action.php');
        $this->assertMissingGateway($this->getplugins(null), 'default action absent');
        $this->launch(null, ['httprpc' => true]);
        file_put_contents($this->tree . '/plugins/httprpc/init.js', 'window.replaceXMLRoute = true;');
        $page = $this->getplugins(null);
        $this->assertMissingGateway($page, 'enabled gateway without an action');
        $this->assertTrue(strpos($page, 'replaceXMLRoute') === false, 'a broken plugin cannot replace the XML route');
    }

    public function testASelectedGatewayTakesPrecedenceOverHttprpcDisabledOnlyInTheUI()
    {
        $this->build("[httprpc]\nenabled = user-defined\n[other]\nenabled = yes\n", [], ['httprpc', 'other']);
        $this->launch(null, ['httprpc' => false]);
        $this->assertEquals('plugins/other/action.php', $this->mountPoint($this->getplugins(null)));
        $this->assertEquals(['other'], $this->registry(null));
    }

    public function testThePageOnlyRoutesToAGatewayThatStarted()
    {
        foreach (['php.version: 99.0.0', 'php.extensions.error: no_such_extension', 'plugin.dependencies: missing'] as $requirement) {
            $this->build("[httprpc]\nenabled = no\n", [], ['httprpc']);
            $this->plugin('unavailable', $requirement . "\n", true);
            $disabled = $this->getplugins(null);
            $this->assertTrue(strpos($disabled, 'plugin.disable()') !== false, $requirement . ' prevents startup');
            $this->assertMissingGateway($disabled, $requirement);
            $this->plugin('working', '', true);
            $page = $this->getplugins(null);
            $this->assertEquals('plugins/working/action.php', $this->mountPoint($page), 'only the running gateway supplies the URL');
            $this->assertTrue(strpos($page, 'rpcGatewayMissing') === false, 'a gateway is available');
            $this->tearDown();
        }
        $this->build('', [], ['unavailable']);
        $plugin = $this->tree . '/plugins/unavailable';
        file_put_contents($plugin . '/init.php', "<?php\n");
        $this->assertMissingGateway($this->getplugins(null), 'init.php did not register the plugin');
        unlink($plugin . '/init.php');
        unlink($plugin . '/action.php');
        $this->plugin('ordinary', '', true, false);
        unlink($this->tree . '/plugins/ordinary/action.php');
        file_put_contents($this->tree . '/plugins/ordinary/init.js', 'window.ordinaryStarted = true;');
        $page = $this->getplugins(null);
        $this->assertMissingGateway($page, 'the gateway has no action');
        $this->assertMountBeforePlugins($page);
        $this->assertTrue(strpos($page, 'ordinaryStarted') !== false, 'an ordinary plugin can load without an action');
        $this->assertTrue(strpos($page, 'plugin.disable()') !== false, 'the broken gateway stays visible as disabled');
        $this->assertTrue(
            strpos($this->log(), 'The RPC gateway plugin unavailable has no action.php.') !== false,
            'the log names the broken gateway',
        );
    }

    public function testThePageIsToldWhenMoreThanOneGatewayIsEnabled()
    {
        foreach ([
            [['gw_a', 'gw_b'], '/theWebUI\\.reportRPCGatewayConflict\\(\\["gw_a","gw_b"\\]\\)/',
                'RPC gateway plugins gw_a and gw_b are both enabled'],
            [['gw_a', 'httprpc'], '/theWebUI\\.reportRPCGatewayConflict\\(\\["gw_a","httprpc"\\]\\)/',
                'RPC gateway plugins gw_a and httprpc are both enabled'],
            [['httprpc'], null, null],
        ] as list($enabled, $call, $logged)) {
            $ini = '';
            foreach (['gw_a', 'gw_b', 'httprpc'] as $name) {
                $ini .= '[' . $name . "]\nenabled = " . (in_array($name, $enabled, true) ? 'yes' : 'no') . "\n";
            }
            $this->build($ini, [], ['gw_a', 'gw_b', 'httprpc']);
            $output = $this->getplugins(null);
            $what = count($enabled) . ' enabled';
            $this->assertTrue(strpos($output, 'theWebUI.systemInfo') !== false, $what . ': getplugins.php ran');
            $this->assertTrue(strpos($output, 'rpcGatewayMissing') === false, 'a conflict is not a missing gateway');
            if (!in_array('httprpc', $enabled, true)) {
                $this->assertEquals(1, preg_match('/GatewayMountPoint\s*=\s*null;/', $output), 'a conflict without httprpc leaves XML reads');
            } else {
                $this->assertTrue(strpos($output, 'GatewayMountPoint') === false, $what . ': preserve the default form route');
            }
            $log = $this->log();
            if ($call === null) {
                $this->assertTrue(strpos($output, 'reportRPCGatewayConflict') === false, $what . ': no notice');
                $this->assertTrue(strpos($log, 'RPC gateway') === false, $what . ': nothing logged');
            } else {
                $this->assertTrue(preg_match($call, $output) === 1, $what . ': the page is told, with the names');
                $this->assertTrue(strpos($log, $logged) !== false, $what . ': and the log says so');
            }
            $this->tearDown();
        }
    }

    private function assertMountBeforePlugins($page)
    {
        $first = strpos($page, 'new rPlugin(');
        $mount = strpos($page, 'theURLs.GatewayMountPoint');
        $this->assertTrue($first !== false && $mount !== false && $mount < $first, 'set before the first plugin');
    }

    private function mountPoint($page)
    {
        preg_match('/theURLs\.GatewayMountPoint\s*=\s*("[^"]+")/', $page, $match);
        return json_decode($match[1] ?? '', true);
    }

    private function assertMissingGateway($page, $reason)
    {
        $this->assertEquals(1, preg_match('/theURLs\.GatewayMountPoint\s*=\s*null;/', $page), $reason . ': use XML reads');
        $this->assertTrue(strpos($page, 'noty(theUILang.rpcGatewayMissing') !== false, $reason . ': visible on the page');
        $this->assertTrue(
            strpos($this->log(), 'Check conf/plugins.ini and the gateway action.php.') !== false,
            $reason . ': visible to the operator',
        );
    }

    /** The fixture plugins that declare "plugin.gateway: yes". */
    private function declared()
    {
        $names = ['p_yes', 'p_no', 'p_true', 'p_false', 'p_on', 'p_off', 'p_one', 'p_zero', 'p_ud',
            'p_ud_default_off', 'p_ud_user_off', 'p_ud_user_on', 'p_unlaunchable', 'p_no_version', 'p_unset'];
        sort($names);
        return $names;
    }

    private function build($pluginsIni, $userInis = [], $gateways = null)
    {
        $this->tree = sys_get_temp_dir() . '/rutorrent-rpc-gateways-' . uniqid('', true);
        $source = realpath(__DIR__ . '/../..');
        TestTree::copyRuntime($source, $this->tree);
        file_put_contents($this->tree . '/conf/plugins.ini', $pluginsIni);
        foreach ($userInis as $user => $ini) {
            mkdir($this->tree . '/conf/users/' . $user, 0700, true);
            file_put_contents($this->tree . '/conf/users/' . $user . '/plugins.ini', $ini);
        }
        mkdir($this->tree . '/profile', 0700, true);
        if ($gateways === null) {
            foreach ($this->declared() as $name) {
                $this->plugin($name, ($name === 'p_unlaunchable') ? "plugin.may_be_launched: 0\n" : '', $name !== 'p_no_version');
            }
            $this->plugin('p_plain', '', true, false);
            $this->plugin('p_declared_no', "plugin.gateway: no\n", true, false);
        } else {
            foreach ($gateways as $name) {
                $this->plugin($name, '', true);
            }
        }
    }

    private function plugin($name, $extra, $versioned, $gateway = true)
    {
        mkdir($this->tree . '/plugins/' . $name, 0700, true);
        file_put_contents($this->tree . '/plugins/' . $name . '/plugin.info', ($versioned ? "plugin.version: 1.0\n" : '')
            . "plugin.runlevel: 10\nrtorrent.need: 0\n" . ($gateway ? "plugin.gateway: yes\n" : '') . $extra);
        file_put_contents($this->tree . '/plugins/' . $name . '/action.php', "<?php\n");
    }

    /** Stores the choices a user made from the UI, the way ruTorrent stores them. */
    private function launch($user, $choices)
    {
        $result = $this->php($user, '$cache = new rCache();' . "\n"
            . '$choices = array_merge(["__hash__" => "plugins.dat"], ' . var_export($choices, true) . ");\n"
            . 'echo $cache->set($choices) ? "stored" : "failed";' . "\n", ['cache.php']);
        $this->assertEquals('stored', $result, 'saved the user choices');
    }

    private function initialized($daemon)
    {
        $run = PhpProcess::run(
            array_merge(PhpProcess::sameIni(), ['-d', 'xdebug.mode=off', $this->tree . '/php/initplugins.php', 'alice']),
            ['cwd' => $this->tree, 'env' => [
                'RU_PROFILE_PATH' => $this->tree . '/profile',
                'RU_LOG_FILE' => $this->tree . '/errors.log',
                'RU_SCGI_HOST' => '127.0.0.1',
                'RU_SCGI_PORT' => (string) $daemon->port(),
            ]],
        );
        $this->assertEquals(0, $run['code'], 'initplugins.php exited successfully: ' . $run['err']);
        return explode(PHP_EOL, trim($run['out']));
    }

    private function registry($user)
    {
        $output = $this->php($user, 'echo json_encode(RPCGateways::enabled());' . "\n", ['rpcgateways.php']);
        $names = json_decode($output, true);
        if (!is_array($names)) {
            throw new Exception('the registry did not answer: ' . $output);
        }
        return $names;
    }

    private function active($root = null)
    {
        $output = $this->php(null, '$active = RPCGateways::active($error, ' . var_export($root, true) . ');' . "\n"
            . 'echo json_encode([$active, $error]);' . "\n", ['rpcgateways.php']);
        $answer = json_decode($output, true);
        if (!is_array($answer)) {
            throw new Exception('the registry did not answer: ' . $output);
        }
        return $answer;
    }

    private function getplugins($user)
    {
        // A previous page load in the same test must not satisfy a logging assertion.
        file_put_contents($this->tree . '/errors.log', '');
        return $this->php($user, '', ['getplugins.php']);
    }

    private function log()
    {
        return file_get_contents($this->tree . '/errors.log');
    }

    /** The plugins getplugins.php set up enabled, sorted by name. */
    private function loadedByGetplugins($user)
    {
        $output = $this->getplugins($user);
        if (strpos($output, 'theWebUI.systemInfo') === false) {
            throw new Exception('getplugins.php did not run: ' . substr($output, 0, 500));
        }
        // The script may be minified ($pluginMinification), so spacing is not relied on.
        preg_match_all('/new\s+rPlugin\(\s*\'([^\']+)\'(.*?)\}\)\(\);/s', $output, $blocks, PREG_SET_ORDER);
        $loaded = [];
        foreach ($blocks as $block) {
            if (!preg_match('/plugin\.disable\(\)/', $block[2])) {
                $loaded[] = $block[1];
            }
        }
        sort($loaded);
        return $loaded;
    }

    /** Runs $code from the tree's php/ directory, as $user, after $requires. */
    private function php($user, $code, $requires)
    {
        $source = "<?php\n"
            . '$_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["REQUEST_SCHEME"] = "http";' . "\n"
            . '$_SERVER["HTTP_HOST"] = "localhost"; $_SERVER["HTTP_ORIGIN"] = "http://localhost";' . "\n"
            . '$_SERVER["HTTP_X_REQUESTED_WITH"] = "XMLHttpRequest";' . "\n"
            . '$_ENV["RU_PROFILE_PATH"] = ' . var_export($this->tree . '/profile', true) . ";\n"
            . '$_ENV["RU_LOG_FILE"] = ' . var_export($this->tree . '/errors.log', true) . ";\n"
            . '$_ENV["RU_SCGI_HOST"] = ' . var_export('unix://' . $this->tree . '/absent.sock', true) . ";\n"
            . '$_ENV["RU_SCGI_PORT"] = "0";' . "\n"
            . (($user !== null) ? '$_SERVER["REMOTE_USER"] = ' . var_export($user, true) . ";\n" : '')
            . 'chdir(' . var_export($this->tree . '/php', true) . ");\n";
        foreach ($requires as $file) {
            $source .= 'require(' . var_export($file, true) . ");\n";
        }
        $script = $this->tree . '/run-' . uniqid() . '.php';
        file_put_contents($script, $source . $code);
        $run = PhpProcess::run(array_merge(PhpProcess::sameIni(), ['-d', 'xdebug.mode=off', '-d', 'display_errors=stderr', $script]));
        if ($run['code'] !== 0) {
            throw new RuntimeException('PHP fixture failed: ' . $run['err']);
        }
        return $run['out'];
    }
}
