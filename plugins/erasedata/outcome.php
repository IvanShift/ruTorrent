<?php

require_once(__DIR__ . '/../../php/commandargs.php');
require_once(__DIR__ . '/../../php/utility/utf.php');

// A move may have to read the claim again before it knows whether to
// report a fault. Keep the diagnosis as the cause, separate from the
// caller's reason code. Never copy a daemon path or arbitrary fault text.
final class MoveRpcFault extends RuntimeException
{
    public const DIRECTORY_PROTECTED = 'directory-protected';

    // Fixed RPC reasons from rtorrent eb5d13f9: src/stop_intent.h,
    // src/core/session_path.h, src/core/file_jobs.h, src/command_download.cc
    // and src/file_jobs_commands.h. Bare strerror() has no stable key.
    private const REASONS = [
        'autotools: move begin needs Q and incarnation',
        'autotools: move queue changed',
        'autotools: move record-unreadable',
        'autotools: move storage-failed',
        'autotools: move defer needs Q, expected and next retry',
        'autotools: move defer blocked by lease',
        'autotools: move retry CAS changed',
        'autotools: move retry must count once or wait',
        'autotools: move retry due invalid',
        'autotools: move retirement blocked by lease',
        'autotools: move cancel needs Q and reason',
        'autotools: move cancel reason invalid',
        'autotools: move reset requires terminal record',
        'stop claim: expected a 32-character lowercase hex job id',
        'stop claim: session directory required',
        'stop claim: cannot open session path root /',
        'stop claim: cannot inspect session path ancestor',
        'stop claim: unsafe session path ancestor ownership or mode',
        'stop claim: cannot open session path component',
        'stop claim: cannot inspect session path component',
        'stop claim: unsafe session path component ownership or mode',
        'stop claim: cannot inspect session directory',
        'stop claim: unsafe session directory ownership or mode',
        'stop claim: cannot reopen session directory',
        'stop claim: cannot sync intent directory entry',
        'stop claim: cannot create intent directory',
        'stop claim: cannot open stop intent directory',
        'stop claim: cannot inspect stop intent directory',
        'stop claim: unsafe stop intent directory ownership or mode',
        'stop claim: cannot open stop intent journal',
        'stop claim: cannot inspect stop intent journal',
        'stop claim: unsafe stop intent journal ownership or mode',
        'stop claim: partial stop intent journal',
        'stop claim: unreadable stop intent journal',
        'stop claim: malformed stop intent journal',
        'stop claim: stop intent counter exhausted',
        'stop claim: cannot generate stop counter nonce',
        'stop claim: cannot durably stage stop intent',
        'stop claim: cannot durably publish stop intent',
        'stop claim: cannot generate stop claim nonce',
        'stop claim: reserved by another job',
        'stop claim: checker ownership is active',
        'stop claim: RR original claim is active',
        'stop claim: already reserved',
        'stop claim: invalid job or local identity',
        'stop claim: Stop+Close did not quiesce download',
        'stop claim: expected token and directory',
        'stop claim: download is no longer quiescent',
        'stop claim: checker ownership appeared during file operation',
        'stop claim: checker ownership appeared before terminal replay',
        'stop claim: original download was not started',
        'stop claim: original download was not stopped and open',
        'stop claim: terminal replay found a different path',
        'stop claim: DONE open replay found a different path or state',
        'stop claim: DONE open replay did not restore open state',
        'stop claim: terminal start did not restore run state',
        'stop claim: terminal open did not restore open state',
        'stop claim: invalid terminal transition',
        'stop claim: terminal save is not complete',
        'stop claim: stop claim generation is inconsistent',
        'stop claim: cannot durably write stop claim receipt',
        'stop claim: cannot durably publish stop claim receipt',
        'stop claim: cannot durably publish terminal claim',
        'stop claim: cannot durably release stop claim',
        'stop claim: cannot open stop claim file',
        'stop claim: cannot inspect stop claim file',
        'stop claim: unsafe stop claim file ownership or mode',
        'stop claim: invalid stop claim file',
        'stop claim: unreadable stop claim file',
        'stop claim: malformed stop claim file',
        'stop claim: malformed stop claim receipt',
        'stop claim: malformed terminal claim',
        'stop claim: unsafe stop claim links',
        'stop claim: unsafe legacy stop claim links',
        'stop claim: invalid session path or hash',
        'stop claim: invalid stop claim receipt',
        'stop claim: invalid terminal claim phase',
        'stop claim: malformed terminal path length',
        'stop claim: malformed terminal path',
        'stop claim: cannot exclusively publish stop claim receipt',
        'stop claim: cannot recover interrupted stop claim publication',
        'stop claim: download is reserved for a file operation',
    ];

    public static function fromRequest($request)
    {
        // rawFaultString is set only on a parsed XML-RPC fault.
        if (!isset($request->rawFaultString)) {
            return null;
        }
        if (HashFault::isMissing(null, $request->rawFaultString)) {
            return new self($request->rawFaultString);
        }
        // Only the two complete refusals from Download::validate_directory
        // authorize undoing a move. The protected path stays in the daemon.
        if (preg_match("/^Download directory is (?:protected|a child of a protected directory): '.+'\\.$/sD", $request->rawFaultString) === 1) {
            return new self(self::DIRECTORY_PROTECTED);
        }
        $parts = explode(': ', $request->rawFaultString, 3);
        $reason = $parts[0] . ': ' . ($parts[1] ?? '');
        return new self(in_array($reason, self::REASONS, true) ? $reason : 'rpc-fault');
    }

    public static function detail($error)
    {
        while ($error !== null && !($error instanceof self)) {
            $error = $error->getPrevious();
        }
        return $error === null ? null : $error->getMessage();
    }

    public static function describe($reason, $detail)
    {
        return $detail === null ? $reason : $reason . ': ' . $detail;
    }
}

// The durable outcome of a datadir or AutoTools operation on a download
// (ACC-OWNB-01). rTorrent sets d.message to an empty string on the next
// successful tracker answer -- measured 0.44 s after a datadir warning -- so
// an outcome the user has to act on is also kept in a custom key of the
// download, which tracker traffic does not touch and the session saves.
// Every WebUI session lists the kept outcomes once (each plugin's init.php);
// d.message stays the immediate hint. An outcome is no longer listed once the
// download's directory has changed (the user or a later operation acted) or,
// when it was recorded for a stopped download, once the download runs again;
// a later success of the same plugin clears it. The caller loads
// php/xmlrpc.php.
//
// The kept value is stored URL-encoded, which leaves no quote or backslash
// in it. While rXMLRPCRequest escaped each backslash and double quote of an
// answer, a JSON value read back from 0.9.8 (which answers JSON with literal
// quotes, captured 2026-10-08, L4 evidence lab-autolabel/outcome-debug)
// never decoded. The strings it is compared with or shows are the daemon's
// own bytes as php/xmlrpc.php hands them out, never unescaped again: that
// dropped a byte of every backslash-quote and backslash-backslash (AUD-ESC).
final class FileOperationOutcome
{
    public const KEYS = ['autotools' => 'x-autotools-outcome', 'datadir' => 'x-datadir-outcome'];
    public const LABELS = ['autotools' => 'AutoTools', 'datadir' => 'DataDir'];
    public const CLAIM_INACTIVE = 'directory-protected-rollback-claim-inactive';
    public const PATHS_AMBIGUOUS = 'directory-protected-rollback-paths-ambiguous';
    public const MOVE_MISMATCH = 'directory-protected-rollback-move-mismatch';
    public const DIRECTORY_CHANGED = 'directory-protected-rollback-directory-changed';
    public const DATADIR_MESSAGES = [
        self::CLAIM_INACTIVE => 'theUILang.datadirRollbackClaimInactive',
        self::PATHS_AMBIGUOUS => 'theUILang.datadirRollbackPathsAmbiguous',
        self::MOVE_MISMATCH => 'theUILang.datadirRollbackMoveMismatch',
        self::DIRECTORY_CHANGED => 'theUILang.datadirRollbackDirectoryChanged',
    ];
    // Notices beyond this many are counted, not listed.
    public const NOTICE_LIMIT = 20;

    // True when the daemon confirms both the custom value and d.message,
    // or when an applicable notice matching $keepContext is kept unchanged.
    // A failed read never grants replacement. $whileStopped limits the
    // notice to the time the download stays stopped.
    public static function record($plugin, $hash, $reason, $message, $whileStopped = false, $keepContext = null)
    {
        if (!isset(self::KEYS[$plugin]) || !is_string($hash) || preg_match('/^[0-9A-F]{40}$/D', $hash) !== 1
            || !is_string($reason) || !is_string($message)) {
            return(false);
        }
        $commands = [new rXMLRPCCommand(getCmd('d.get_directory'), $hash)];
        if ($keepContext !== null) {
            $commands[] = new rXMLRPCCommand(getCmd('d.get_state'), $hash);
            $commands[] = new rXMLRPCCommand(getCmd('d.get_custom'), [$hash, self::KEYS[$plugin]]);
        }
        $read = new rXMLRPCRequest($commands);
        $read->important = false;
        if (!$read->success() || !is_array($read->val) || count($read->val) !== count($commands) || !is_string($read->val[0])) {
            return(false);
        }
        if ($keepContext !== null) {
            if (!in_array((string) $read->val[1], ['0', '1'], true) || !is_string($read->val[2])) {
                return false;
            }
            $previous = self::applicable($read->val[0], $read->val[1], $read->val[2]);
            if ($previous !== null && strpos($previous['message'], $keepContext) !== false) {
                return true;
            }
        }
        try {
            if (!@function_exists('base64_encode')) {
                return false;
            }
            $directory = @base64_encode($read->val[0]);
        } catch (Throwable $error) {
            return false;
        }
        if (!UTF::isString($directory) || self::directoryBytes($directory) !== $read->val[0]) {
            return false;
        }
        $message = UTF::display($message);
        $value = json_encode(['version' => 2, 'at' => time(), 'reason' => UTF::display($reason), 'message' => $message,
            'directory_encoding' => 'base64', 'directory' => $directory,
            'while_stopped' => (bool) $whileStopped], JSON_UNESCAPED_SLASHES);
        if (!is_string($value)) {
            return(false);
        }
        $value = rawurlencode($value);
        $write = new rXMLRPCRequest([
            new rXMLRPCCommand(getCmd('d.set_custom'), [$hash, self::KEYS[$plugin], $value]),
            new rXMLRPCCommand(getCmd('d.message.set'), [$hash, $message])]);
        $write->important = false;
        if (!$write->success()) {
            return(false);
        }
        // The custom key survives a restart once the session is saved.
        $save = new rXMLRPCRequest(new rXMLRPCCommand(getCmd('d.save_full_session'), $hash));
        $save->important = false;
        $save->success();
        return(true);
    }

    public static function clear($plugin, $hash)
    {
        if (!isset(self::KEYS[$plugin]) || !is_string($hash) || preg_match('/^[0-9A-F]{40}$/D', $hash) !== 1) {
            return(false);
        }
        if ($plugin === 'datadir') {
            return self::clearDataDir($hash);
        }
        $request = new rXMLRPCRequest(new rXMLRPCCommand(
            getCmd('d.set_custom'),
            [$hash, self::KEYS[$plugin], ''],
        ));
        $request->important = false;
        return($request->success());
    }

    // The kept outcomes that still apply, as array(hash, name, outcome) rows;
    // false when the daemon does not answer.
    public static function pending($plugin)
    {
        if (!isset(self::KEYS[$plugin])) {
            return(false);
        }
        $request = new rXMLRPCRequest(new rXMLRPCCommand('d.multicall', ['main',
            getCmd('d.get_hash='), getCmd('d.get_name='), getCmd('d.get_directory='),
            getCmd('d.get_state='), getCmd('d.get_custom=') . self::KEYS[$plugin]]));
        $request->important = false;
        if (!$request->success() || !is_array($request->val) || count($request->val) % 5 !== 0) {
            return(false);
        }
        $rows = [];
        for ($index = 0; $index < count($request->val); $index += 5) {
            list($hash, $name, $directory, $state, $value) = array_slice($request->val, $index, 5);
            $outcome = self::applicable($directory, $state, $value);
            if ($outcome === null) {
                continue;
            }
            $rows[] = [(string) $hash, (string) $name, $outcome];
        }
        return($rows);
    }

    // JavaScript for one WebUI session init: one notice per kept outcome that
    // still applies; '' when there is none or the daemon does not answer, in
    // which case the next session reads again. noty() escapes the text.
    public static function sessionNotice($plugin)
    {
        $rows = self::pending($plugin);
        if (!is_array($rows) || !count($rows)) {
            return('');
        }
        $script = '';
        foreach (array_slice($rows, 0, self::NOTICE_LIMIT) as $row) {
            $message = json_encode(self::LABELS[$plugin] . ': ' . UTF::display($row[1]) . ' (' . $row[0] . '): '
                . UTF::display($row[2]['message']), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
            $reason = $row[2]['reason'] ?? null;
            // showError waits for the plugin language. Only a fixed key may be evaluated.
            $key = $plugin === 'datadir' && is_string($reason) ? (self::DATADIR_MESSAGES[$reason] ?? null) : null;
            $script .= $key === null ? "noty(" . $message . ",'error');\n"
                : "plugin.showError('" . $key . "'," . $message . ");\n";
        }
        if (count($rows) > self::NOTICE_LIMIT) {
            $script .= 'noty(' . json_encode(self::LABELS[$plugin] . ': ' . (count($rows) - self::NOTICE_LIMIT)
                . ' more downloads keep an outcome (custom key ' . self::KEYS[$plugin] . ')') . ",'error');\n";
        }
        return($script);
    }

    private static function clearDataDir($hash)
    {
        $key = self::KEYS['datadir'];
        $read = new rXMLRPCRequest(new rXMLRPCCommand(getCmd('d.get_custom'), [$hash, $key]));
        $read->important = false;
        if (!$read->success() || count($read->val) !== 1 || !RtorrentCommandArguments::isLiteral($read->val[0])) {
            return false;
        }
        $value = $read->val[0];
        if ($value === '') {
            return true;
        }

        // The old directory and state no longer apply after a move. Compare both
        // fields in one daemon callback: a tracker can replace just d.message,
        // another worker can replace the entire outcome.
        $message = self::decode($value)['message'] ?? '';
        $commands = [];
        if (strpos($message, 'datadir: ') === 0 && RtorrentCommandArguments::isLiteral($message)) {
            $same = RtorrentCommandArguments::equals(getCmd('d.get_message='), $message);
            $commands[] = '$branch=' . RtorrentCommandArguments::quote($same) . ','
                . RtorrentCommandArguments::quote('d.message.set=""') . ',cat=';
        }
        $commands[] = '$' . getCmd('d.set_custom=') . $key . ',';
        $commands[] = '$branch=' . getCmd('d.save_full_session=') . ',cat=cleared,cat=cleared';
        $clear = new rXMLRPCRequest(new rXMLRPCCommand('branch', [
            $hash, RtorrentCommandArguments::equals(getCmd('d.get_custom=') . $key, $value),
            'cat=' . implode(',', array_map([RtorrentCommandArguments::class, 'quote'], $commands)), 'cat=changed',
        ]));
        $clear->important = false;
        return $clear->success() && $clear->val === ['cleared'];
    }

    private static function applicable($directory, $state, $value)
    {
        $outcome = self::decode($value);
        if ($outcome === null || $outcome['directory'] !== $directory
            || (!empty($outcome['while_stopped']) && (string) $state !== '0')) {
            return null;
        }
        return $outcome;
    }

    private static function decode($value)
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $outcome = json_decode(rawurldecode($value), true);
        if (is_array($outcome) && array_key_exists('version', $outcome)) {
            if ($outcome['version'] !== 2 || !isset($outcome['directory_encoding'], $outcome['directory'])
                || $outcome['directory_encoding'] !== 'base64' || !is_string($outcome['directory'])) {
                return null;
            }
            $raw = self::directoryBytes($outcome['directory']);
            if ($raw === false) {
                return null;
            }
            $outcome['directory'] = $raw;
            unset($outcome['version'], $outcome['directory_encoding']);
        }
        if (!is_array($outcome) || !isset($outcome['message'], $outcome['directory'])
            || !is_string($outcome['message']) || !is_string($outcome['directory'])) {
            return null;
        }
        return $outcome;
    }

    private static function directoryBytes($encoded)
    {
        try {
            if (!@function_exists('base64_encode') || !@function_exists('base64_decode')) {
                return false;
            }
            $raw = @base64_decode($encoded, true);
            return UTF::isString($raw) && @base64_encode($raw) === $encoded ? $raw : false;
        } catch (Throwable $error) {
            return false;
        }
    }
}
