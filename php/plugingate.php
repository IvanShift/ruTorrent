<?php

require_once(dirname(__FILE__) . '/pluginflags.php');

// getplugins.php leaves a plugin whose plugins.ini "enabled" flag is off out
// of the UI, but the plugin's scripts are still files under the web root and
// answer anyone who requests them by name. util.php calls this on every web
// request, so a script under plugins/<name>/ of a disabled plugin is refused
// before it does any work. Only the requested script counts, even if a
// core script includes a plugin file. A user preference controls startup,
// while an administrative ban also blocks direct web requests.
// Command-line runs are not requests and are not gated.
class PluginGate
{
    // The plugin directory the requested script lives in, or null when the
    // script is not inside one.
    public static function pluginOf($script, $root)
    {
        if (!is_string($script) || ($script === '')) {
            return(null);
        }
        $script = realpath($script);
        $plugins = realpath($root . '/plugins');
        if (($script === false) || ($plugins === false)) {
            return(null);
        }
        $prefix = $plugins . DIRECTORY_SEPARATOR;
        if (strncmp($script, $prefix, strlen($prefix)) !== 0) {
            return(null);
        }
        $rest = substr($script, strlen($prefix));
        $separator = strpos($rest, DIRECTORY_SEPARATOR);
        return(($separator === false) ? null : substr($rest, 0, $separator));
    }

    // All web entry points use the user's own plugins.ini if it exists.
    public static function permissions($root)
    {
        $file = FileUtil::getConfFile('plugins.ini') ?: $root . '/conf/plugins.ini';
        return (is_file($file) && is_readable($file)) ? parse_ini_file($file, true) : false;
    }

    // null means the user cannot choose. A missing flag is true, which
    // historically compares equal to "user-defined" in getplugins.php.
    public static function userChoice($name, $permissions, $mayLaunch, &$userPermissions)
    {
        if ($permissions === false || !$mayLaunch || getFlag($permissions, $name, 'enabled') != 'user-defined') {
            return null;
        }
        if ($userPermissions === null) {
            $userPermissions = ['__hash__' => 'plugins.dat'];
            $cache = new rCache();
            $cache->get($userPermissions);
        }
        return array_key_exists($name, $userPermissions)
            ? (bool) $userPermissions[$name]
            : (bool) getFlag($permissions, $name, 'enabledByDefault');
    }

    public static function isDisabled($name)
    {
        $permissions = self::permissions(dirname(__DIR__));
        return is_array($permissions) && !getFlag($permissions, $name, 'enabled');
    }

    public static function enforce()
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $name = self::pluginOf($_SERVER['SCRIPT_FILENAME'] ?? null, dirname(__FILE__) . '/..');
        if (($name !== null) && self::isDisabled($name)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=UTF-8');
            echo "Plugin is disabled\n";
            exit();
        }
    }
}
