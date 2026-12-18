<?php

require_once(__DIR__ . '/plugininfo.php');
require_once(dirname(__FILE__) . '/cache.php');

// A gateway is a plugin that answers ruTorrent's own request vocabulary
// (mode=list, mode=fls, ...) in its action.php, in place of raw XMLRPC: httprpc
// is one, and third-party gateways may offer others. A plugin says it is one
// with a line in its plugin.info:
//
//     plugin.gateway: yes
//
// The browser talks to whichever gateway's init.js loads last, so with two of
// them enabled each serves a different part of the same page, and a client
// that wants the vocabulary cannot know which to ask. Exactly one may be
// enabled. As in getplugins.php, turning off httprpc in the UI leaves its
// server action as the default when no other gateway is selected.
class RPCGateways
{
    // The enabled plugins that declare themselves gateways, sorted by name.
    public static function enabled($root = null)
    {
        $root = is_null($root) ? dirname(__FILE__) . '/..' : $root;
        $permissions = PluginGate::permissions($root);
        $userPermissions = null;
        $names = [];
        $fallback = [];
        $entries = @scandir($root . '/plugins');
        foreach (($entries === false) ? [] : $entries as $name) {
            if (($name === '.') || ($name === '..') || !is_dir($root . '/plugins/' . $name)) {
                continue;
            }
            $file = $root . '/plugins/' . $name . '/plugin.info';
            $lines = is_readable($file) ? file($file) : false;
            if ($lines === false) {
                continue;
            }
            $info = PluginInfo::parse($lines, ['plugin.gateway' => false, 'plugin.may_be_launched' => 1]);
            if (!isset($info['plugin.version']) || !$info['plugin.gateway']
                || ($permissions !== false && !getFlag($permissions, $name, 'enabled'))) {
                continue;
            }
            if (PluginGate::userChoice($name, $permissions, $info['plugin.may_be_launched'], $userPermissions) === false) {
                if ($name === 'httprpc') {
                    $fallback[] = $name;
                }
                continue;
            }
            $names[] = $name;
        }
        sort($names, SORT_STRING);
        return $names ?: $fallback;
    }

    public static function action($name, $root = null, &$error = null)
    {
        $path = ($root ?? dirname(__DIR__)) . '/plugins/' . $name . '/action.php';
        if (!is_file($path) || !is_readable($path)) {
            $error = 'The RPC gateway plugin ' . $name . ' has no action.php.';
            return null;
        }
        $error = null;
        return $path;
    }

    // The one enabled gateway, as [ 'name' => ..., 'action' => path to its
    // action.php ], or null with an explanation of the refusal.
    public static function active(&$error = null, $root = null)
    {
        $root = is_null($root) ? dirname(__FILE__) . '/..' : $root;
        $names = self::enabled($root);
        $error = null;
        if (count($names) === 1) {
            $action = self::action($names[0], $root, $error);
            if ($action === null) {
                return null;
            }
            return([ 'name' => $names[0], 'action' => $action ]);
        }
        $error = (count($names) === 0) ? self::noneMessage() : self::conflictMessage($names);
        return(null);
    }

    public static function noneMessage()
    {
        return("No RPC gateway plugin is enabled; enable exactly one in conf/plugins.ini.");
    }

    public static function conflictMessage($names)
    {
        $last = array_pop($names);
        $list = (count($names) ? implode(", ", $names) . " and " : "") . $last;
        return("RPC gateway plugins " . $list . " are " . (count($names) > 1 ? "all" : "both")
            . " enabled; enable exactly one in conf/plugins.ini.");
    }
}
