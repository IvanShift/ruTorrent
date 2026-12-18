<?php

/** Private test trees. Only descend into real directories. */
class TestTree
{
    /** Copy the runtime without deployment overrides, user settings or profiles. */
    public static function copyRuntime($source, $tree, $withHttprpc = false)
    {
        self::copy($source . '/php', $tree . '/php');
        self::copy($source . '/conf', $tree . '/conf', ['config.php', 'access.ini', 'plugins.ini', 'xmlrpc_proxy.php']);
        if ($withHttprpc) {
            self::copy($source . '/plugins/httprpc', $tree . '/plugins/httprpc', [
                'action.php', 'conf.php', 'plugin.info', 'rpccache.php', 'settingspolicy.php',
            ]);
        }
    }

    public static function remove($path)
    {
        if (!is_dir($path) || is_link($path)) {
            return;
        }
        foreach (scandir($path) as $entry) {
            if (($entry !== '.') && ($entry !== '..')) {
                $child = $path . '/' . $entry;
                if (is_dir($child) && !is_link($child)) {
                    self::remove($child);
                } else {
                    @unlink($child);
                }
            }
        }
        @rmdir($path);
    }

    private static function copy($from, $to, $files = null)
    {
        if (is_link($from)) {
            throw new RuntimeException('Refusing to copy linked directory ' . $from);
        }
        $entries = $files ?? scandir($from);
        if ($entries === false) {
            throw new RuntimeException('Could not read ' . $from);
        }
        if (!mkdir($to, 0700, true)) {
            throw new RuntimeException('Could not create ' . $to);
        }
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $source = $from . '/' . $name;
            $target = $to . '/' . $name;
            if ($files === null && is_dir($source)) {
                self::copy($source, $target);
            } elseif (is_link($source) || !is_file($source) || !copy($source, $target)) {
                throw new RuntimeException('Could not copy ' . $source);
            }
        }
    }
}
