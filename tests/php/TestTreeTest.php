<?php

require_once(__DIR__ . '/TestCase.php');
require_once(__DIR__ . '/TestTree.php');

class TestTreeTest extends TestCase
{
    public function testGatewayFixturesLeaveDeploymentFilesAtTheSource()
    {
        $base = sys_get_temp_dir() . '/rutorrent-test-tree-' . bin2hex(random_bytes(8));
        $source = $base . '/source';
        $tree = $base . '/copy';
        try {
            foreach (['php/utility', 'conf/users/alice', 'conf/profile', 'plugins/httprpc'] as $dir) {
                mkdir($source . '/' . $dir, 0700, true);
            }
            $shipped = ['php/utility/fileutil.php', 'conf/config.php', 'conf/access.ini', 'conf/plugins.ini',
                'conf/xmlrpc_proxy.php', 'plugins/httprpc/action.php', 'plugins/httprpc/conf.php',
                'plugins/httprpc/plugin.info', 'plugins/httprpc/rpccache.php', 'plugins/httprpc/settingspolicy.php'];
            $local = ['conf/config.local.php', 'conf/users/alice/config.php', 'conf/profile/settings', 'conf/.private',
                'plugins/httprpc/conf.local.php'];
            foreach (array_merge($shipped, $local) as $file) {
                file_put_contents($source . '/' . $file, $file);
            }
            TestTree::copyRuntime($source, $tree, true);
            foreach ($shipped as $file) {
                $this->assertSame($file, file_get_contents($tree . '/' . $file));
            }
            foreach ($local as $file) {
                $this->assertTrue(!file_exists($tree . '/' . $file), $file . ' stays outside the fixture');
            }
            foreach (['conf', 'conf/config.php'] as $i => $name) {
                $link = $source . '/' . $name;
                rename($link, $base . '/original');
                if (!function_exists('symlink') || !@symlink($base . '/original', $link)) {
                    break;
                }
                $refused = false;
                try {
                    TestTree::copyRuntime($source, $base . '/copy-' . $i);
                } catch (RuntimeException $error) {
                    $refused = strpos($error->getMessage(), $link) !== false;
                }
                $this->assertTrue($refused, 'a linked ' . $name . ' is refused');
                unlink($link);
                rename($base . '/original', $link);
            }
        } finally {
            TestTree::remove($base);
        }
    }
}
