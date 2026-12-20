<?php

require_once('lfs.php');
require_once('user.php');
require_once(__DIR__ . '/utf.php');

class FileUtil
{
    public const LOG_LOCK_ATTEMPTS = 100;
    public const LOG_LOCK_WAIT_US = 10000;

    private static $profilePathInstance = null;

    /** Shared policy for implicit settings/profile creation during CLI reads. */
    public static function settingsReadOnlyContext()
    {
        return defined('RUTORRENT_SETTINGS_READ_ONLY') && RUTORRENT_SETTINGS_READ_ONLY;
    }

    public static function getFileName($path)
    {
        $arr = explode('/', $path);
        return(end($arr));
    }

    /**
     * A path that is not UTF-8 becomes a display name plus a byte key; the key,
     * never the name, identifies the path. Without a key the path stays as is.
     */
    public static function displayPath($path)
    {
        if (UTF::isValid($path)) {
            return $path;
        }
        try {
            $key = @rawurlencode($path);
        } catch (Throwable $error) {
            $key = null;
        }
        return is_string($key) ? ['name' => UTF::display($path), 'pathKey' => $key] : $path;
    }

    /** Decode a structured form path once, before the caller's usual path checks. */
    public static function requestPath($value)
    {
        if (is_string($value)) {
            return $value;
        }
        if (!is_array($value) || !isset($value['name'], $value['pathKey'])
            || !is_string($value['name']) || !is_string($value['pathKey'])) {
            return null;
        }
        $path = rawurldecode($value['pathKey']);
        return rawurlencode($path) === $value['pathKey'] ? $path : null;
    }

    public static function addslash($str)
    {
        $len = strlen($str);
        return((($len == 0) || ($str[$len - 1] == '/')) ? $str : $str . '/');
    }

    public static function delslash($str)
    {
        $len = strlen($str);
        return((($len == 0) || ($str[$len - 1] != '/')) ? $str : substr($str, 0, $len - 1));
    }

    public static function fullpath($path, $base = '')
    {
        $root = '';
        if (strlen($path) && ($path[0] == '/')) {
            $root = '/';
        } else {
            return(self::fullpath(self::addslash($base) . $path, getcwd()));
        }
        $path = explode('/', $path);
        $newpath = [];
        foreach ($path as $p) {
            if ($p === '' || $p === '.') {
                continue;
            }
            if ($p === '..') {
                array_pop($newpath);
            } else {
                array_push($newpath, $p);
            }
        }
        return($root . implode('/', $newpath));
    }

    public static function getProfilePath()
    {
        if (is_null(self::$profilePathInstance)) {
            self::$profilePathInstance = self::getProfilePathEx();
        }

        return(self::$profilePathInstance);
    }

    public static function getProfilePathEx($user = null, $create = true)
    {
        $create = $create && !self::settingsReadOnlyContext();
        global $profilePath;
        $ret = self::fullpath(isset($profilePath) ? $profilePath : '../../share', dirname(__FILE__));
        if (is_null($user)) {
            $user = User::getUser();
        }
        if ($user != '') {
            $ret .= ('/users/' . $user);
            if ($create && !is_dir($ret)) {
                global $profileMask;
                $protectedMode = (isset($profileMask) ? $profileMask : 0777) | 01000;
                self::makeDirectory([$ret,$ret . '/settings'], $protectedMode, true);
                self::makeDirectory([$ret . '/torrents',$ret . '/tmp'], null, true);
            }
        }
        return $ret;
    }

    public static function getSettingsPath()
    {
        return(self::getProfilePath() . '/settings');
    }

    public static function getSettingsPathEx($user = null)
    {
        return(self::getProfilePathEx($user) . '/settings');
    }

    public static function getUploadsPath()
    {
        return(self::getProfilePath() . '/torrents');
    }

    public static function getUploadsPathEx($user = null)
    {
        return(self::getProfilePathEx($user) . '/torrents');
    }

    public static function getPluginConf($plugin)
    {
        $ret = '';
        $conf = dirname(__FILE__) . '/../../plugins/' . $plugin . '/conf.php';
        if (is_file($conf) && is_readable($conf)) {
            $ret .= 'require("' . $conf . '");';
        }
        $local = dirname(__FILE__) . '/../../plugins/' . $plugin . '/conf.local.php';
        if (is_file($local) && is_readable($local)) {
            $ret .= 'require("' . $local . '");';
        }
        $user = User::getUser();
        if ($user != '') {
            $conf = dirname(__FILE__) . '/../../conf/users/' . $user . '/plugins/' . $plugin . '/conf.php';
            if (is_file($conf) && is_readable($conf)) {
                $ret .= 'require("' . $conf . '");';
            }
        }
        return($ret);
    }

    public static function getConfFile($name)
    {
        $user = User::getUser();
        if ($user != '') {
            $conf = dirname(__FILE__) . '/../../conf/users/' . $user . '/' . $name;
            if (is_file($conf) && is_readable($conf)) {
                return($conf);
            }
        }
        return(false);
    }

    public static function getUniqueFilename($fname)
    {
        while (file_exists($fname)) {
            $ext = '';
            $pos = strrpos($fname, '.');
            if ($pos !== false) {
                $ext = substr($fname, $pos);
                $fname = substr($fname, 0, $pos);
            }
            $pos = preg_match('/.*\((?P<no>\d+)\)$/', $fname, $matches);
            $no = 1;
            if ($pos) {
                $no = intval($matches["no"]) + 1;
                $fname = substr($fname, 0, strrpos($fname, '('));
            }
            $fname = $fname . '(' . $no . ')' . $ext;
        }
        return($fname);
    }

    public static function getUniqueUploadedFilename($fname)
    {
        global $overwriteUploadedTorrents;
        $fname = self::getUploadsPath() . "/" . $fname;
        return($overwriteUploadedTorrents ? $fname : self::getUniqueFilename($fname));
    }

    // Whether $path is an existing directory whose entries this process may
    // look up. Checking "$path/." via file_exists() fails on PHP ZTS because
    // php_stat() routes FS_EXISTS through VCWD_ACCESS/virtual_access(), where
    // TSRM's CWD_REALPATH expansion drops the trailing "/." before access(), so
    // a 0600 directory answers true even though lookups inside it fail EACCES.
    //
    // Mirror of erasedataDirectoryLookupsAnswer() in plugins/erasedata/filesystem.php;
    // core cannot depend on the plugin and plugin tests stub FileUtil.
    public static function isSearchableDirectory($path)
    {
        if (!is_string($path) || $path === '' || strpos($path, "\0") !== false) {
            return(false);
        }
        clearstatcache(true, $path);
        if (!is_dir($path)) {
            return(false);
        }
        if (function_exists('is_executable')) {
            return(@is_executable($path));
        }
        // When is_executable() is disabled, keep the legacy "/." probe on NTS
        // (preserving PHP 7.4 behaviour); on ZTS TSRM drops "/." before
        // access(), so fail closed rather than falsely trusting a 0600 dir.
        return(!PHP_ZTS && @file_exists(self::addslash($path) . '.'));
    }

    public static function getTempDirectory()
    {
        global $tempDirectory;
        global $tempDirectory_init_done;
        if (!$tempDirectory_init_done) {
            if (empty($tempDirectory)) {
                // Auto temp dir.
                // Do not try to create tmp dir in system.
                $directories = [];
                if (ini_get('upload_tmp_dir')) {
                    $directories[] = ini_get('upload_tmp_dir');
                }
                if (function_exists('sys_get_temp_dir')) {
                    $directories[] = sys_get_temp_dir();
                }
                $directories[] = '/tmp';
                $directories[] = '/var/tmp';
                foreach ($directories as $directory) {
                    if (!self::isSearchableDirectory($directory)) {
                        continue;
                    }
                    if (!is_readable($directory) || !is_writable($directory)) {
                        continue;
                    }
                    $tempDirectory = $directory;
                    break;
                }
                // Fallback: create tmp dir inside rutorrent user profile.
                if (empty($tempDirectory)) {
                    $tempDirectory = self::getProfilePath() . '/tmp';
                    self::makeDirectory($tempDirectory, null, true);
                }
            } else {
                // User provided: an existing directory may have a protected mode.
                self::makeDirectory($tempDirectory, null, true);
            }
            // Make sure that temp dir always have trail slash.
            $tempDirectory = self::addslash($tempDirectory);
            $tempDirectory_init_done = true;
        }
        return($tempDirectory);
    }

    public static function getTempFilename($purpose = '', $extension = null)
    {
        do {
            $fname = uniqid(self::getTempDirectory() . implode('-', array_filter(
                [
                    "rutorrent",
                    $purpose,
                    User::getLogin(),
                    getmypid(),
                ],
            )), true) . (is_null($extension) ? '' : ".$extension");
        } while (file_exists($fname));	// this is no guarantee, of course...
        return($fname);
    }

    public static function makeDirectory($dirs, $perms = null, $preserveExisting = false)
    {
        global $profileMask;
        if (is_null($perms)) {
            $perms = isset($profileMask) ? $profileMask : 0777;
        }
        $oldMask = umask(0);
        foreach (is_array($dirs) ? $dirs : [$dirs] as $dir) {
            // A directory that is already there keeps the mode it has: only a
            // missing one is created, and with the mode the caller asked for.
            if ($preserveExisting) {
                if (!is_dir($dir)) {
                    @mkdir($dir, $perms, true);
                }
            } else {
                (file_exists(self::addslash($dir) . '.') && @chmod($dir, $perms)) || @mkdir($dir, $perms, true);
            }
        }
        @umask($oldMask);
    }

    // [fixme] hidden files doesn't processed
    public static function deleteDirectory($dir)
    {
        $dir = self::addslash($dir);
        $files = array_diff(scandir($dir), ['.','..']);
        foreach ($files as $file) {
            $path = $dir . $file;
            is_dir($path) ? self::deleteDirectory($path) : unlink($path);
        }
        return(rmdir($dir));
    }

    /** Local filesystem target for a process that cannot use PHP streams. */
    public static function logFilePath()
    {
        global $log_file;
        $path = $log_file ?? null;
        return(self::filesystemLogPath($path, self::logFileStreamScheme($path)));
    }

    public static function logFileMode()
    {
        global $profileMask;
        return(($profileMask ?? 0777) & 0666);
    }

    public static function toLog($str)
    {
        global $log_file;
        if ($log_file && strlen($log_file) > 0) {
            $streamScheme = self::logFileStreamScheme($log_file);
            $isFileStream = !is_null($streamScheme) && (strcasecmp($streamScheme, 'file') == 0);
            $isFilesystem = is_null($streamScheme) || $isFileStream;
            $filesystemPath = self::filesystemLogPath($log_file, $streamScheme);
            if ($isFilesystem && $filesystemPath === null) {
                trigger_error('$log_file must be an absolute path or stream URI; the log line was not written.', E_USER_WARNING);
                return;
            }
            $logTarget = $isFilesystem ? $filesystemPath : $log_file;
            $exists = $isFilesystem ? file_exists($logTarget) : @file_exists($logTarget);
            // dmrom: set proper permissions (need if rtorrent user differs from www user)
            if (!$exists && $isFilesystem) {
                touch($logTarget);
                chmod($logTarget, self::logFileMode());
            }
            $line = "[" . date_create()->format('Y-m-d H:i:s') . "] {$str}\n";
            $isRegular = $isFilesystem && is_file($logTarget);
            // O_APPEND puts each line at the end as it is written, so lines that
            // other processes append without the lock, error_log()'s included,
            // stay whole.
            $w = $isRegular ? @fopen($logTarget, "ab") : false;
            // fs.protected_regular refuses an open that may create the file when
            // another user owns it in a sticky directory such as /tmp, whatever
            // its mode, so when that open is refused the log is opened without O_CREAT.
            if ($isRegular && !$w && self::appendToExistingLog($logTarget, $line)) {
                return;
            }
            // Regular and unstatable stream logs only need write access. Keep the
            // old mode for FIFOs, where a write-only open blocks until a reader appears.
            if (!$w) {
                $w = fopen($logTarget, (!$isFilesystem && !$exists) || is_file($logTarget) ? "ab" : "ab+");
            }
            if ($w) {
                try {
                    if ($isRegular) {
                        self::lockLog($w);
                    }
                    fputs($w, $line);
                } finally {
                    fclose($w);
                }
            }
        }
    }

    public static function getMinFilePerms($file, $chmod = 0755)
    {
        $code = fileperms($file);

        if ($code !== false) {
            return(($code & 0777) >= $chmod);
        }

        return false;
    }

    private static function logFileStreamScheme($path)
    {
        if (!is_string($path)
            || !preg_match('/^([A-Za-z][A-Za-z0-9+.-]*):\/\//', $path, $matches)) {
            return(null);
        }
        return($matches[1]);
    }

    private static function filesystemLogPath($path, $scheme)
    {
        if ($scheme !== null) {
            if (strcasecmp($scheme, 'file') !== 0) {
                return(null);
            }
            $path = self::fileUriFilesystemPath($path);
        }
        return(self::isAbsoluteLogPath($path) ? $path : null);
    }

    private static function fileUriFilesystemPath($path)
    {
        $parts = parse_url($path);
        if (!is_array($parts) || !isset($parts['scheme'])
            || (strcasecmp($parts['scheme'], 'file') != 0) || !isset($parts['path'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || isset($parts['query']) || isset($parts['fragment'])) {
            return(null);
        }
        $host = isset($parts['host']) ? $parts['host'] : '';
        if (($host === '') || (strcasecmp($host, 'localhost') == 0)) {
            return($parts['path']);
        }
        return((DIRECTORY_SEPARATOR == '\\')
            ? '\\\\' . $host . str_replace('/', '\\', $parts['path']) : null);
    }

    private static function isAbsoluteLogPath($path)
    {
        if (!is_string($path) || ($path === '')) {
            return(false);
        }
        if ($path[0] == '/') {
            return(true);
        }
        return((DIRECTORY_SEPARATOR == '\\')
            && (preg_match('/^[A-Za-z]:[\\\\\/]/', $path) || (strncmp($path, '\\\\', 2) == 0)));
    }

    // PHP has no append mode without O_CREAT, so a seek places the line, and a
    // line that another writer appends after the seek, without the lock or past
    // an expired wait, is overwritten. A disabled function throws on PHP 8 and
    // only warns on 7.4, where a skipped seek would write over the start of the
    // log, so this path is not taken without flock(), fseek() and usleep().
    // Closing the handle releases the lock even when the write throws.
    private static function appendToExistingLog($path, $line)
    {
        foreach ([ 'flock', 'fseek', 'usleep' ] as $function) {
            if (!function_exists($function)) {
                return false;
            }
        }
        $w = @fopen($path, "r+b");
        if (!$w) {
            return false;
        }
        try {
            self::lockLog($w);
            fseek($w, 0, SEEK_END);
            fputs($w, $line);
        } finally {
            fclose($w);
        }
        return true;
    }

    // Waits a bounded time, so a writer stopped while holding the lock cannot
    // hang every request that logs; the line is written either way, and also
    // without flock() or usleep(), rather than throwing on PHP 8.
    private static function lockLog($w)
    {
        if (!function_exists('flock') || !function_exists('usleep')) {
            return;
        }
        for ($attempt = 0; $attempt < self::LOG_LOCK_ATTEMPTS; $attempt++) {
            if (flock($w, LOCK_EX | LOCK_NB, $wouldBlock) || !$wouldBlock) {
                return;
            }
            usleep(self::LOG_LOCK_WAIT_US);
        }
    }
}
