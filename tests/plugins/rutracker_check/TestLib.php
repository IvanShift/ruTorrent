<?php

require_once(__DIR__ . '/../../php/TestCase.php');

/**
 * Shared harness for the rutracker_check test suite.
 *
 * The always-defined part carries the runner, assertions, the XMLRPC test
 * doubles, the identity getCmd() and loadClassDefinition(). Handler-facing
 * stubs (Snoopy, a fake ruTrackerChecker, bencode fixture builders backed by
 * the real Torrent class -- and, transitively through requiring Torrent.php,
 * the real FileUtil) are defined only when the including test sets
 * TESTLIB_HANDLER_STUBS, because CheckerTest loads the real ruTrackerChecker
 * and a fake Torrent instead.
 */

function testFindRepoRoot()
{
    $path = realpath(__DIR__ . '/../../..');
    if ($path !== false && is_file($path . '/plugins/rutracker_check/trackers/rutracker.php')) {
        return $path;
    }
    throw new RuntimeException('Unable to locate the ruTorrent repository root');
}

// The real Snoopy error classifier, not a stand-in.
//
// The suites that need it reach ruTrackerChecker through loadClassDefinition()
// -- they eval the class body out of check.php and never run that file's
// require_once lines -- so the leaf its classifyFetchError() delegates to has
// to be loaded here. It is required rather than restated: a stub copy of the
// token/pattern pairs is exactly the drift this extraction removed, and
// a test suite carrying its own copy could not see the production one change.
// Its dependencies are pure response and URL helpers; loading it does not
// bootstrap application state or configuration.
require_once(testFindRepoRoot() . '/plugins/rutracker_check/fetcherror.php');

// Identity command mapper by default. A focused test may install the real
// production-shaped alias names in $testCommandAliases to prove that nested
// rTorrent DSL remains valid after getCmd() rewrites legacy names.
function getCmd($command)
{
    $suffix = '';
    if ($command !== '' && substr($command, -1) === '=') {
        $command = substr($command, 0, -1);
        $suffix = '=';
    }
    if (isset($GLOBALS['testCommandAliases'])
        && is_array($GLOBALS['testCommandAliases'])
        && array_key_exists($command, $GLOBALS['testCommandAliases'])) {
        return $GLOBALS['testCommandAliases'][$command] . $suffix;
    }
    return $command . $suffix;
}

if (!defined('ERASEDATA_TORRENT_PRESENT')) {
    define('ERASEDATA_TORRENT_PRESENT', 1);
}
if (!defined('ERASEDATA_TORRENT_ABSENT')) {
    define('ERASEDATA_TORRENT_ABSENT', 0);
}
if (!defined('ERASEDATA_TORRENT_UNKNOWN')) {
    define('ERASEDATA_TORRENT_UNKNOWN', -1);
}
if (!defined('ERASEDATA_FILE_ALIAS_SAME')) {
    define('ERASEDATA_FILE_ALIAS_SAME', 1);
}
if (!defined('ERASEDATA_FILE_ALIAS_DISTINCT')) {
    define('ERASEDATA_FILE_ALIAS_DISTINCT', 0);
}
if (!defined('ERASEDATA_FILE_ALIAS_UNKNOWN')) {
    define('ERASEDATA_FILE_ALIAS_UNKNOWN', -1);
}

// The shared run-state primitive, loaded for real. It is a small standalone
// file with no application dependencies, and the suites that eval() only the
// ruTrackerChecker class body out of check.php (see loadClassDefinition below)
// never execute that file's own require_once lines -- so without this the
// class the checker calls would simply not exist under test.
require_once(dirname(__FILE__) . '/../../../plugins/rutracker_check/runstate.php');

// Shared source readers are usable without installing this file's RPC doubles.
require_once(__DIR__ . '/../../php/SourceDefinitionFixture.php');

class StrictTestSuite
{
    private $tests = [];

    public function test($name, $callback)
    {
        $this->tests[] = [$name, $callback];
    }

    // Register every public test* method of an object as a test case.
    public function addFromObject($object)
    {
        foreach (get_class_methods($object) as $method) {
            if (strpos($method, 'test') === 0) {
                $this->tests[] = [$method, [$object, $method]];
            }
        }
    }

    public function run()
    {
        $failures = 0;
        // A PHP warning is a failed test, not noise above a green summary.
        // Round 3 shipped a case that printed four "Undefined array key"
        // warnings and still said ok: its double handed an associative row to
        // a helper the production code indexes numerically, so ZERO tracker
        // rows were parsed and the expected verdict fell out of the empty
        // values by accident. Nothing in the run said so -- the summary counts
        // only thrown Throwables, and the habit of grepping a run for
        // "not ok|Failed|Fatal" cannot see a warning by construction, which is
        // exactly how it survived a commit and two review rounds.
        //
        // '@' is still honoured. The plugin suppresses deliberately in a dozen
        // places (@json_decode, @parse_url, @new Torrent), and under the
        // suppressor PHP 8 leaves a fixed mask in error_reporting() holding
        // none of these bits, so the guard below re-raises exactly what was
        // NOT suppressed and stays silent about what was.
        set_error_handler(function ($errno, $message, $file, $line) {
            if (!(error_reporting() & $errno)) {
                return false;
            }
            throw new ErrorException($message, 0, $errno, $file, $line);
        });
        try {
            foreach ($this->tests as $test) {
                list($name, $callback) = $test;
                $savedGlobals = [
                    'rutrackerLayer2Enabled' => $GLOBALS['rutrackerLayer2Enabled'] ?? null,
                    'rutrackerAnnounceCap' => $GLOBALS['rutrackerAnnounceCap'] ?? null,
                    'ignoreLabels' => $GLOBALS['ignoreLabels'] ?? null,
                    'rutrackerCheckDebug' => $GLOBALS['rutrackerCheckDebug'] ?? null,
                    'rutrackerMetaWait' => $GLOBALS['rutrackerMetaWait'] ?? null,
                    'rutrackerFuseShare' => $GLOBALS['rutrackerFuseShare'] ?? null,
                    'rutrackerFuseFloor' => $GLOBALS['rutrackerFuseFloor'] ?? null,
                    'kinozalHosts' => $GLOBALS['kinozalHosts'] ?? null,
                ];
                try {
                    call_user_func($callback);
                    echo "ok - {$name}\n";
                } catch (Throwable $error) {
                    $failures++;
                    echo "not ok - {$name}\n";
                    echo '  ' . get_class($error) . ': ' . $error->getMessage() . "\n";
                } finally {
                    foreach ($savedGlobals as $k => $v) {
                        if ($v === null) {
                            unset($GLOBALS[$k]);
                        } else {
                            $GLOBALS[$k] = $v;
                        }
                    }
                    if (class_exists('rXMLRPCRequest', false) && method_exists('rXMLRPCRequest', 'reset')) {
                        rXMLRPCRequest::reset();
                    }
                    if (class_exists('ruTrackerChecker', false) && method_exists('ruTrackerChecker', 'reset')) {
                        ruTrackerChecker::reset();
                    }
                    if (class_exists('Snoopy', false) && method_exists('Snoopy', 'reset')) {
                        Snoopy::reset();
                    }
                    if (class_exists('rTorrentSettings', false)
                        && property_exists('rTorrentSettings', 'instance')) {
                        strictSetPrivateStatic('rTorrentSettings', 'instance', null);
                    }
                    if (class_exists('RuTrackerUpdatePass', false)
                        && property_exists('RuTrackerUpdatePass', 'checker')) {
                        strictSetPrivateStatic('RuTrackerUpdatePass', 'checker', null);
                    }
                }
            }
        } finally {
            // Restored rather than left installed: a suite file may do work of
            // its own after run(), and this handler is the loop's policy, not
            // the process's.
            restore_error_handler();
        }
        echo count($this->tests) . ' tests, ' . $failures . " failures\n";
        return $failures === 0 ? 0 : 1;
    }
}

function strictAssertTrue($condition, $message)
{
    testAssertTrue($condition, $message);
}

// Verify the target and the daemon-side fence in a forum mapping branch.
function testAssertForumBranch($request, $hash, $forum, $message)
{
    $params = $request['commands'][0]->params;
    strictAssertSame($hash, $params[0], $message . ': target hash');
    strictAssertTrue(
        strpos($params[1], 'chk-topic') !== false
        && strpos($params[1], 'less=') !== false
        && strpos($params[1], 'chk-forum-version') !== false,
        $message . ': daemon-side generation fence',
    );
    strictAssertTrue(
        strpos($params[2], 'chk-forum,' . $forum . '"') !== false
        && strpos($params[2], 'chk-forum-version,') !== false,
        $message . ': requested forum in branch body',
    );
}

function strictAssertSame($expected, $actual, $message)
{
    testAssertSame($expected, $actual, $message);
}

// Ownership actions are also nested inside daemon-side branch parameters.
function strictAssertNoRpcCommand($needle, $message)
{
    foreach (rXMLRPCRequest::$requests as $request) {
        $wire = $request['key'];
        foreach ($request['commands'] as $command) {
            if ($command->command === 'branch') {
                $wire .= '|' . implode('|', array_map('strval', $command->params));
            }
        }
        strictAssertTrue(strpos($wire, $needle) === false, $message . ' (saw ' . $request['key'] . ')');
    }
}

// Every log line this plugin writes must be English. The UI text moved into
// plugins/rutracker_check/lang/*.js (the plugin writes a chk-msg token and the
// browser renders it), so what is left in PHP is log lines only, and the log is
// read by whoever maintains the plugin rather than by the torrent's owner.
// Plain printable ASCII is the check: it rejects Cyrillic prose without
// pretending to judge grammar.
function strictAssertEnglish($text, $message)
{
    strictAssertTrue(is_string($text) && $text !== '', $message . '; not a non-empty string');
    strictAssertTrue(
        preg_match('/^[\x09\x20-\x7E]+$/', $text) === 1,
        $message . '; log line is not plain-ASCII English: ' . $text,
    );
}

// Every recorded line is English AND carries no passkey. The pair is one rule,
// asserted together in a dozen places: the log is developer-facing, so it is
// written in English, and it is written to a file the user may hand to anyone,
// so it must never contain the credential the request used.
function strictAssertLogsClean($logs, $secret, $what)
{
    foreach ((array) $logs as $line) {
        strictAssertEnglish($line, 'every ' . $what . ' log line');
        strictAssertTrue(
            strpos((string) $line, $secret) === false,
            'no ' . $what . ' log line carries the passkey: ' . $line,
        );
    }
}

// The recorded log lines containing $needle. Log assertions name the line they
// mean rather than its index, so adding a diagnostic elsewhere in the same
// flow cannot silently retarget an existing assertion.
function strictLogsMatching($logs, $needle)
{
    return array_values(array_filter((array) $logs, function ($line) use ($needle) {
        return strpos((string) $line, $needle) !== false;
    }));
}

function strictAssertOneLogMatching($logs, $needle, $message)
{
    $matched = strictLogsMatching($logs, $needle);
    strictAssertSame(1, count($matched), $message . '; expected exactly one line containing "'
        . $needle . '", saw ' . var_export($logs, true));
    return $matched[0];
}

function strictRemoveTree($path)
{
    if (is_link($path) || (file_exists($path) && !is_dir($path))) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
        strictRemoveTree($path . '/' . $entry);
    }
    @rmdir($path);
}

function strictGetPrivateStatic($class, $property)
{
    $reflection = new ReflectionProperty($class, $property);
    if (PHP_VERSION_ID < 80100) {
        $reflection->setAccessible(true);
    }
    return $reflection->getValue();
}

function strictSetPrivateStatic($className, $property, $value)
{
    $reflection = new ReflectionProperty($className, $property);
    if (PHP_VERSION_ID < 80100) {
        $reflection->setAccessible(true);
    }
    $reflection->setValue(null, $value);
}

// A per-forum dump exactly as RuTracker serves it. It lives here rather than in
// a suite because the SCHEMA is the tracker's, not any one test's: two suites
// need it (the parser's own, and the handler's end-to-end flow) and a schema
// change had to be made in both copies or they would silently disagree.
function fiDump($topicId, $status, $hash, $seeders = 7)
{
    return fiDumpAt($topicId, $status, $hash, $seeders, 1);
}

/** fiDump() with the reg_time column spelled by the caller.
 *
 * Split out so a test can put a value there that does not parse. fiDump()'s
 * own placeholder 1 is a valid one, which is exactly why it cannot exercise
 * the unreadable-column path. */
function fiDumpAt($topicId, $status, $hash, $seeders, $regTime)
{
    return json_encode([
        'format' => ['topic_id' => ['tor_status', 'seeders', 'reg_time', 'tor_size_bytes',
            'keeping_priority', 'keepers', 'seeder_last_seen', 'info_hash', 'topic_poster', 'leechers']],
        'result' => [(string) $topicId => [$status, $seeders, $regTime, 2, 0, [], 3, $hash, 4, 0]],
    ]);
}

// The Snoopy failure sentences this plugin classifies, each paired with the
// token it must become.
//
// One table, read by three suites: the classifier's own FetchErrorTest and the
// two production callers that log the field -- ruTrackerChecker::makeClient()
// (CheckerTest) and NNMClubCheckImpl::guestFetch() (NNMClubHandlerTest). It
// lives here because "the same message means the same token whichever path
// logged it" is a property of the plugin, and a property no per-suite list can
// state: two lists agreeing is a coincidence that has to be maintained.
//
// The whitespace rows carry the weight. The two callers each normalised the
// message themselves and did it differently -- one collapsed internal runs,
// the other only trimmed -- so a re-spaced or wrapped sentence landed on its
// token down one path and on 'unclassified' down the other.
//
// The cases include errors emitted by php/Snoopy.class.inc.
function fetchErrorParityCases()
{
    return [
        ['invalid-url', 'invalid-url'],
        ['Invalid protocol "gopher"\n', 'invalid-protocol'],
        ['invalid-protocol "gopher"', 'invalid-protocol'],
        ['request-body-not-written', 'request-body-not-written'],
        ['Refusing to fetch: cannot resolve host "nx.invalid".', 'refused-unresolvable-host'],
        ['Refusing to fetch: host "a.invalid" resolves to the non-public address 127.0.0.1.',
            'refused-non-public-address'],
        ['credential-redirect-refused', 'redirect-refused'],
        ['Error: cURL could not retrieve the document, error 6.', 'curl-transfer'],
        ['Error: cURL could not verify the certificate of "tracker.invalid" (error 60). Install the certificate authority that signed it.', 'certificate-verification'],
        ['socket creation failed (-3)', 'socket-create'],
        ['dns lookup failure (-4)', 'dns-lookup'],
        ['dns lookup failure (0)', 'dns-lookup'],
        ['connection refused or timed out (-5)', 'connect-refused'],
        ['connection failed (111)', 'connect-errno'],
        ['too-many-interim-responses', 'too-many-interim-responses'],
        ['missing-final-response', 'missing-final-response'],
        ['unsupported-transfer-encoding', 'unsupported-transfer-encoding'],
        ['invalid-or-oversized-chunked', 'invalid-or-oversized-chunked'],
        ['chunked-decoder-unavailable', 'chunked-decoder-unavailable'],
        ['oversized-response', 'oversized-response'],
        ['invalid-or-oversized-gzip', 'invalid-or-oversized-gzip'],
        ['gzip-decoder-unavailable', 'gzip-decoder-unavailable'],
        ['unreadable-or-oversized-response', 'unreadable-or-oversized-response'],
        ['request-deadline', 'request-deadline'],
        ['request-throttled', 'request-throttled'],
        ['credential-post-failed', 'credential-post-failed'],
        ['login-paused', 'login-paused'],
        // Repeated spaces, a tab and a newline in one message. Under a
        // trim-only normalisation this is 'unclassified'.
        ["  \t connection   failed\t(111)\nhost bt4.t-ru.org  ", 'connect-errno'],
        ["dns   lookup\tfailure (-4)", 'dns-lookup'],
        ["\n socket\r\ncreation  failed (-3) \t", 'socket-create'],
        ["Refusing to fetch:  cannot  resolve\thost \"nx.invalid\".", 'refused-unresolvable-host'],
        // Not one of the known errors. The canary is shaped like an NNMClub passkey:
        // an unrecognised sentence is classified, never quoted, so no merge
        // that teaches the vendored Snoopy to name the URL it failed on can
        // put a credential in this plugin's log.
        ['Refusing to fetch: uk=AbCdEf0123456789AbCdEf0123456789 leaked', 'unclassified'],
        ['something php/Snoopy.class.inc does not say today', 'unclassified'],
    ];
}

// The complete set of answers the classifier is allowed to give: the fixed
// tokens, the catch-all, and '' for "Snoopy wrote no message". A test that
// only checks known messages cannot see a raw-text fallback; one that checks
// membership can.
function fetchErrorTokenVocabulary()
{
    return ['', 'invalid-url', 'invalid-protocol', 'refused-unresolvable-host', 'refused-non-public-address',
        'redirect-refused', 'curl-transfer', 'certificate-verification', 'socket-create', 'dns-lookup', 'connect-refused', 'connect-errno',
        'too-many-interim-responses', 'missing-final-response',
        'unsupported-transfer-encoding', 'invalid-or-oversized-chunked', 'chunked-decoder-unavailable',
        'oversized-response', 'invalid-or-oversized-gzip', 'gzip-decoder-unavailable',
        'unreadable-or-oversized-response', 'request-body-not-written', 'request-deadline', 'request-throttled',
        'credential-post-failed', 'login-paused', 'unclassified'];
}

function strictInvoke($className, $method, $arguments = [])
{
    $reflection = new ReflectionMethod($className, $method);
    if (PHP_VERSION_ID < 80100) {
        $reflection->setAccessible(true);
    }
    return $reflection->invokeArgs(null, $arguments);
}

function strictWithStateDir($prefix, $callback)
{
    $tmp = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
    if (!mkdir($tmp, 0777, true)) {
        throw new RuntimeException('Unable to create temporary state directory: ' . $tmp);
    }
    strictSetPrivateStatic('RuTrackerState', 'dir', $tmp);
    try {
        return $callback($tmp);
    } finally {
        strictRemoveTree($tmp);
        strictSetPrivateStatic('RuTrackerState', 'dir', null);
    }
}

// What ruTorrent's shared APPLICATION LOG actually received while $body ran.
//
// The only capture that can tell this plugin's two log channels apart.
// ruTrackerChecker::logDebug() is gated on $rutrackerCheckDebug, which
// conf.php ships as FALSE; ruTrackerChecker::logUnrepairable() is not. Both
// end at FileUtil::toLog(), which writes whenever $log_file is set -- so a
// body run at the shipped default reaches this file through the ungated
// channel and no other.
//
// Which is load-bearing, and not a stylistic preference: the handler stub's
// own logDebug() below records into ruTrackerChecker::$logs UNGATED, so a
// test that asserts on that array cannot tell a line that reaches an operator
// from one that says nothing at all in production. That is exactly how a
// permanently wedged refusal stayed silent at the shipped default while its
// test passed.
//
// $debug defaults to that shipped false. Pass true only to read back a line
// that is SUPPOSED to be debug-gated.
function testCapturedAppLog($body, $debug = false)
{
    $file = tempnam(sys_get_temp_dir(), 'chk-app-log');
    $savedFile = array_key_exists('log_file', $GLOBALS) ? $GLOBALS['log_file'] : null;
    $savedDebug = array_key_exists('rutrackerCheckDebug', $GLOBALS)
        ? $GLOBALS['rutrackerCheckDebug'] : null;
    $GLOBALS['log_file'] = $file;
    $GLOBALS['rutrackerCheckDebug'] = $debug;
    try {
        $body();
        return (string) @file_get_contents($file);
    } finally {
        @unlink($file);
        if ($savedFile === null) {
            unset($GLOBALS['log_file']);
        } else {
            $GLOBALS['log_file'] = $savedFile;
        }
        if ($savedDebug === null) {
            unset($GLOBALS['rutrackerCheckDebug']);
        } else {
            $GLOBALS['rutrackerCheckDebug'] = $savedDebug;
        }
    }
}

class rXMLRPCCommand
{
    public const NAME_PATTERN = '/^[a-z0-9_.]+\\z/i';
    public $command;
    public $params;

    public function __construct($command, $params = null)
    {
        $this->command = $command;
        $this->params = $params;
    }
    public static function isValidCommandName($name)
    {
        return is_string($name) && preg_match(self::NAME_PATTERN, $name) === 1;
    }
}

/**
 * XMLRPC test double. Responses are queued per command-name pipeline
 * ('d.hash' or array('d.get_state', 'd.is_open')); every executed request is
 * recorded with its full command objects so tests can assert the parameters
 * (e.g. WHICH hash a d.hash probe targeted), not just the command sequence.
 */
class rXMLRPCRequest
{
    public static $responses = [];
    public static $requests = [];
    public static $defaultLocalProjectionResponse = null;
    public $important = true;
    public $fault = false;
    public $faultString = '';
    // php/xmlrpc.php declares this next to faultString and leaves it null on a
    // clean answer. Consumers that need exact fault boundaries prefer it, so a
    // double that omits it silently reroutes them to the trimmed copy.
    public $rawFaultString = null;
    // Set by php/xmlrpc.php when the transport, not the daemon, failed.
    public $transportFailure = null;
    public $val = [];
    public $responseValues = [];
    public $responseTypes = [];
    public $responseCommandValues = [];
    public $responseCommandTypes = [];
    private $commands = [];
    private $responseStringTableWidths = [];
    private $responseCommandStringTableWidths = [];
    private $wireReply = false;

    public function __construct($commands = null)
    {
        if (is_array($commands)) {
            $this->commands = $commands;
        } elseif ($commands !== null) {
            $this->commands[] = $commands;
        }
    }

    // php/xmlrpc.php: values are already the daemon's bytes.
    public static function unescapeValue($value)
    {
        return $value;
    }

    public function addCommand($command)
    {
        $this->commands[] = $command;
    }

    public static function reset()
    {
        self::$responses = [];
        self::$requests = [];
    }

    public static function queue($commands, $ok, $fault, $values = [], $faultString = null, $transportFailure = null)
    {
        // The real transport (php/xmlrpc.php rXMLRPCRequest::run()) parses
        // the SCGI answer into nested semantic values and flat scalar accessors,
        // however many commands or however deeply nested XMLRPC arrays
        // (e.g. t.multicall's own <array><data>) it contains -- $val stays
        // always a flat list of scalars, never an array of rows. A queued
        // value that nests an array inside $values describes a response the
        // transport cannot produce; reject it here so a test built on that
        // fiction fails loudly at queue time instead of silently passing.
        // A Closure is exempt: it is resolved lazily at execute() time (see
        // CheckerTest's queueLoadConfirmed()), and its own body must still
        // return a flat array when called.
        if (is_array($values)) {
            foreach ($values as $value) {
                if (is_array($value)) {
                    throw new InvalidArgumentException(
                        'rXMLRPCRequest::queue(): nested array value queued for "' . (is_array($commands) ? implode('|', $commands) : $commands)
                        . '" -- the real transport only ever returns a flat list of scalars, flatten the fixture instead',
                    );
                }
            }
        }
        $key = is_array($commands) ? implode('|', $commands) : $commands;
        if ($faultString === null) {
            // rTorrent 0.15+'s own missing-hash answer (php/utility/hashfault.php).
            $faultString = ($ok && $fault && $key === getCmd('d.hash')) ? 'invalid parameters: info-hash not found' : '';
        }
        self::$responses[$key][] = [$ok, $fault, $values, $faultString, $transportFailure];
    }

    /** Typed fixtures use the production XML reader; flat queues prove no table shape. */
    public static function queueRaw($commands, $xml)
    {
        if (!is_string($xml)) {
            throw new InvalidArgumentException('An XMLRPC wire fixture must be a string');
        }
        $key = is_array($commands) ? implode('|', $commands) : $commands;
        self::$responses[$key][] = [true, false, [], '', 'raw' => $xml];
    }

    public static function requestsFor($key)
    {
        $matched = [];
        foreach (self::$requests as $request) {
            if ($request['key'] === $key) {
                $matched[] = $request;
            }
        }
        return $matched;
    }

    public function stringArray()
    {
        // Flat listMethods fixtures already carry semantic string values.
        // Wire-type adversaries use FakeRtorrentDaemon and the real parser.
        if ($this->fault || $this->responseTypes !== ['array'] || count($this->responseValues) !== 1
            || !is_array($this->responseValues[0])) {
            return null;
        }
        foreach ($this->responseValues[0] as $value) {
            if (!is_string($value)) {
                return null;
            }
        }
        return $this->responseValues[0];
    }

    public function stringTable($columns, $resultIndex = null)
    {
        // Flat queued fixtures carry no XML row-type provenance. Table consumers
        // use queueRaw or FakeRtorrentDaemon instead of inventing it.
        if (!$this->wireReply) {
            return null;
        }
        static $reader = null;
        if ($reader === null) {
            $definition = loadFunctionDefinition(testFindRepoRoot() . '/php/xmlrpc.php', 'stringTable');
            $reader = eval('return ' . preg_replace('/^function\s+stringTable\s*/', 'function ', $definition, 1) . ';');
        }
        return $reader->call($this, $columns, $resultIndex);
    }

    public function run($trusted = true)
    {
        return $this->execute();
    }

    public function success($trusted = true)
    {
        return $this->execute() && !$this->fault;
    }

    private function execute()
    {
        $key = implode('|', array_map(function ($command) {
            return $command->command;
        }, $this->commands));
        self::$requests[] = ['key' => $key, 'important' => $this->important, 'commands' => $this->commands];
        // Nothing queued stands for an unavailable transport response.
        $response = (isset(self::$responses[$key]) && count(self::$responses[$key]))
            ? array_shift(self::$responses[$key]) : null;
        if ($response === null && self::$defaultLocalProjectionResponse !== null
            && $key === 'branch' && isset($this->commands[0]->params[1], $this->commands[0]->params[2])
            && strpos($this->commands[0]->params[1], getCmd('d.get_local_id=')) !== false
            && strpos($this->commands[0]->params[2], '$' . getCmd('d.set_custom=')) !== false) {
            $response = [true, false, [self::$defaultLocalProjectionResponse], ''];
        }
        if ($response === null) {
            $response = [false, false, [], ''];
        }
        // Match the production request's reset and unavailable-response rules.
        // UpdatePassTest compares these fields against the real parser over
        // fault/clean/unavailable sequences on the same request object.
        $queuedFault = isset($response[3]) ? (string) $response[3] : '';
        $this->fault = false;
        $this->faultString = '';
        $this->rawFaultString = null;
        $this->transportFailure = isset($response[4]) ? $response[4] : null;
        $this->wireReply = false;
        $this->responseCommandValues = $this->responseCommandTypes = [];
        $this->responseStringTableWidths = $this->responseCommandStringTableWidths = [];
        if (!$response[0]) {
            $this->fault = true;
            $this->faultString = 'rpc-response-unavailable';
        } elseif ($response[1]) {
            $this->fault = true;
            $this->rawFaultString = $queuedFault;
            $this->faultString = trim($queuedFault);
        }
        if (isset($response['raw'])) {
            require_once testFindRepoRoot() . '/php/xmlrpc_response.php';
            $this->wireReply = true;
            $this->val = $this->responseValues = $this->responseTypes = [];
            try {
                $parsed = (new rXMLRPCResponse($response['raw'], count($this->commands) > 1 || $key === 'system.multicall'))->read();
                $this->fault = $parsed->fault;
                $this->rawFaultString = $parsed->fault ? $parsed->faultString : null;
                $this->faultString = trim($parsed->faultString);
                $this->responseValues = $parsed->values;
                $this->responseTypes = $parsed->valueTypes;
                $this->responseStringTableWidths = $parsed->stringTableWidths;
                $this->responseCommandValues = $parsed->commandValues;
                $this->responseCommandTypes = $parsed->commandTypes;
                $this->responseCommandStringTableWidths = $parsed->commandStringTableWidths;
                foreach ($parsed->scalars as $scalar) {
                    $this->val[] = $scalar[1];
                }
            } catch (UnexpectedValueException $error) {
                $this->fault = true;
                $this->faultString = 'rpc-' . $error->getMessage();
            }
            self::$requests[count(self::$requests) - 1]['values'] = $this->val;
            return true;
        }
        // A lazily-computed value is queued as a Closure (see CheckerTest's
        // queueLoadConfirmed()); every other value is a plain literal, most
        // often a two-element array of strings. is_callable() would treat
        // that shape as a ['Class', 'method'] callable and probe the
        // autoloader for a class named after the first element -- harmless
        // (the probe fails and the literal array is used regardless) but
        // noisy when $al_diagnostic is on (conf/config.php default), and
        // wasted work either way. Closure is the only callable this double
        // ever needs to recognise.
        // A peer can perform its write and then lose the reply. Resolve the
        // scripted daemon action even when its response cannot be published.
        $values = ($response[2] instanceof Closure)
            ? call_user_func($response[2], $this->commands) : $response[2];
        $this->val = $response[0] ? $values : [];
        // A successful d.set_custom returns one scalar per command in the real
        // XMLRPC response. Most legacy fixtures used [] merely because they
        // did not inspect those scalars; make that shorthand realistic while
        // preserving every explicitly nonempty short list (e.g. [0] for a
        // truncated two-command response).
        self::$requests[count(self::$requests) - 1]['values'] = $this->val;
        if ($response[0] && !$response[1] && is_array($this->val) && !count($this->val)
            && count($this->commands)) {
            $settersOnly = true;
            foreach ($this->commands as $command) {
                if ($command->command !== getCmd('d.set_custom')) {
                    $settersOnly = false;
                    break;
                }
            }
            if ($settersOnly) {
                $this->val = array_fill(0, count($this->commands), 0);
            }
        }
        // This flat fixture API models the one array returned by listMethods.
        // Malformed semantic responses use FakeRtorrentDaemon and the real parser.
        $this->responseTypes = $response[0] && !$this->fault && $key === 'system.listMethods' ? ['array'] : [];
        $this->responseValues = $response[0] && !$this->fault && $key === 'system.listMethods'
            ? [$this->val] : [];
        return $response[0];
    }
}

// The production presence probe itself, not a double: plugins/erasedata/
// presence.php is small, needs only the rXMLRPCRequest above and the core
// HashFault leaf, and ruTrackerChecker::torrentExists() -- the gate in front
// of every irreversible step of the replacement transaction -- must answer
// here exactly as it does in production.
require_once(testFindRepoRoot() . '/plugins/erasedata/presence.php');

if (!function_exists('erasedataExactFileAlias')) {
    function erasedataExactFileAlias($leftIdentity, $rightIdentity)
    {
        if (!is_array($leftIdentity) || !is_array($rightIdentity)) {
            return ERASEDATA_FILE_ALIAS_UNKNOWN;
        }
        if (empty($leftIdentity['exists']) || empty($rightIdentity['exists'])) {
            return ERASEDATA_FILE_ALIAS_DISTINCT;
        }
        if (!isset($leftIdentity['stat']['dev'], $leftIdentity['stat']['ino'],
            $rightIdentity['stat']['dev'], $rightIdentity['stat']['ino'])) {
            return ERASEDATA_FILE_ALIAS_UNKNOWN;
        }
        return $leftIdentity['stat']['dev'] === $rightIdentity['stat']['dev']
            && $leftIdentity['stat']['ino'] === $rightIdentity['stat']['ino']
            ? ERASEDATA_FILE_ALIAS_SAME : ERASEDATA_FILE_ALIAS_DISTINCT;
    }
}

class rTorrentSettings
{
    public $session = '/nonexistent/';
    // The daemon's own default download directory (rTorrent's get_directory).
    // Empty by default, which is what a settings object that never reached
    // the daemon looks like; metafetch falls back to $topDirectory then.
    public $directory = '';
    private static $instance;

    public static function getAlignedStart($name, $interval, $now = null)
    {
        // Exercise the production slot calculation instead of maintaining a
        // second scheduler formula in this double.
        static $align = null;
        if ($align === null) {
            require_once(testFindRepoRoot() . '/php/utility/user.php');
            $definition = loadFunctionDefinition(testFindRepoRoot() . '/php/settings.php', 'getAlignedStart');
            $align = eval('return ' . preg_replace('/^function getAlignedStart/', 'function', $definition) . ';');
        }
        return $align($name, $interval, $now);
    }

    public static function get()
    {
        if (!self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
}

if (defined('TESTLIB_HANDLER_STUBS')) {

    $testLibRepoRoot = testFindRepoRoot();
    $testLibPrevCwd = getcwd();
    chdir($testLibRepoRoot . '/php');
    require_once($testLibRepoRoot . '/php/Torrent.php');
    chdir($testLibPrevCwd);

    // FileUtil itself needs no stub here: requiring Torrent.php above already
    // pulls in the real php/util.php, which autoloads the real FileUtil
    // (util.php:59's own FileUtil::getProfilePath() call) before this point.

    // Fixtures use the production encoder, so they are byte-identical to what
    // the plugin itself produces and re-parses.
    class TorrentEncoder extends Torrent
    {
        public static function raw($value)
        {
            return self::encode($value);
        }
    }

    function strictTorrentRaw($name, $announce, $comment = '', $announceList = null, $extra = [])
    {
        $root = [
            'announce' => $announce,
            'info' => [
                'length' => 1,
                'name' => $name,
                'piece length' => 16384,
                'pieces' => str_repeat("\0", 20),
            ],
        ];
        if ($comment !== '') {
            $root['comment'] = $comment;
        }
        if ($announceList !== null) {
            $root['announce-list'] = $announceList;
        }
        foreach ($extra as $key => $value) {
            $root[$key] = $value;
        }
        return TorrentEncoder::raw($root);
    }

    // Built by hand: Torrent::encode drops dictionary keys that start with a
    // NUL byte, and scrape dictionaries are keyed by raw 20-byte hashes.
    function strictScrapePayload($hash, $found)
    {
        if (!$found) {
            return 'd5:filesdee';
        }
        return 'd5:filesd20:' . hex2bin($hash)
            . 'd8:completei1e10:downloadedi1e10:incompletei0eee'
            . 'e';
    }

    class Snoopy
    {
        public const RESPONSE_BODY_FAILED = -101;
        public const REQUEST_THROTTLED = 'request-throttled';
        public static $responses = [];
        // Catch-all queue, consulted only when $url has no exact match.
        // RuTracker's layer-2 probe URL carries a random peer_id tail and a
        // random key (RuTrackerAnnounce::makePeerId()/random_bytes()), so a
        // test can never know the exact URL in advance the way it does for
        // every other (deterministic) request this suite makes.
        public static $any = [];
        public static $requests = [];
        public static $rawheadersLog = [];
        public static $agentsLog = [];
        public static $beforeFetchSnapshots = [];

        public $lastredirectaddr = '';
        public $status = -1;
        public $results = '';
        public $headers = [];
        public $error = '';
        public $rawheaders = [];
        public $read_timeout = 0;
        public $_fp_timeout = 0;
        public $timed_out = false;
        public $onTransportOutcome = null;
        public $redirectAdmission = null;
        public $agent = '';
        // The URL whose answer the client holds, as real Snoopy records it;
        // a queued answer may name another one (a credential POST that
        // loginmgr sent on the way, a redirect target Snoopy followed).
        public $lastResponseURL = '';

        public static function reset()
        {
            self::$responses = [];
            self::$any = [];
            self::$requests = [];
            self::$rawheadersLog = [];
            self::$agentsLog = [];
            self::$beforeFetchSnapshots = [];
        }

        // $headers models the response headers real Snoopy collects into
        // $this->headers (raw "Name: value" lines, see
        // php/Snoopy.class.inc:596). The request side ($rawheaders) is
        // recorded per request into $rawheadersLog, index-parallel to
        // $requests, for the tests that pin conditional-GET behaviour.
        public static function queue(
            $url,
            $status,
            $results,
            $headers = [],
            $redirect = null,
            $error = '',
            $answeredUrl = null
        ) {
            if (!isset(self::$responses[$url])) {
                self::$responses[$url] = [];
            }
            self::$responses[$url][] = [$status, $results, $headers, $redirect, $error, $answeredUrl];
        }

        // A refusal before Snoopy receives a response leaves status/results
        // from the previous fetch on this same client, but returns false.
        public static function queueEarlyFailure($url, $error)
        {
            if (!isset(self::$responses[$url])) {
                self::$responses[$url] = [];
            }
            self::$responses[$url][] = ['earlyFailure' => $error];
        }

        // Model a fetchComplex() refusal after fresh HTTP bytes were recorded.
        public static function queueAnsweredFailure(
            $url,
            $status,
            $results,
            $headers = [],
            $redirect = null,
            $answeredUrl = null
        ) {
            if (!isset(self::$responses[$url])) {
                self::$responses[$url] = [];
            }
            self::$responses[$url][] = ['answeredFailure' => [$status, $results, $headers, $redirect,
                $answeredUrl]];
        }

        // loginmgr may refuse before it reaches Snoopy::fetch(), preserving
        // metadata from the preceding request on this reused client.
        public static function queueBeforeFetchFailure($url, $lastStatus = null, $lastBody = '')
        {
            if (!isset(self::$responses[$url])) {
                self::$responses[$url] = [];
            }
            self::$responses[$url][] = ['beforeFetchFailure' => [$lastStatus, $lastBody]];
        }

        public static function queueAny($status, $results, $headers = [], $timedOut = false, $redirect = null)
        {
            self::$any[] = [$status, $results, $headers, $timedOut, $redirect];
        }

        public function fetch($url, $method = 'GET', $contentType = '', $body = '')
        {
            return $this->respond('fetch', $url);
        }

        public function fetchComplex($url, $method = 'GET', $contentType = '', $body = '')
        {
            return $this->respond('fetchComplex', $url);
        }

        public function setcookies() {}

        private function respond($method, $url)
        {
            if (isset(self::$responses[$url][0]['beforeFetchFailure'])) {
                self::$beforeFetchSnapshots[] = [$this->status, $this->results,
                    $this->headers, $this->error, $this->lastredirectaddr];
                $queued = array_shift(self::$responses[$url]);
                list($lastStatus, $lastBody) = $queued['beforeFetchFailure'];
                if ($lastStatus !== null) {
                    $this->status = $lastStatus;
                    $this->results = $lastBody;
                }
                self::$requests[] = [$method, $url];
                self::$rawheadersLog[] = $this->rawheaders;
                self::$agentsLog[] = (string) $this->agent;
                return false;
            }
            // A fresh top-level Snoopy fetch clears the previous redirect and
            // error, even when it fails before a new HTTP response is received.
            $this->lastredirectaddr = '';
            $this->error = '';
            $this->lastResponseURL = '';
            $this->timed_out = false;
            self::$requests[] = [$method, $url];
            self::$rawheadersLog[] = $this->rawheaders;
            // The agent the client actually held when it fetched. Recorded
            // beside the URL because for an announce probe the User-Agent
            // decides whether the request is answered at all: Cloudflare
            // refuses browser agents on the announce hosts, so a probe sent
            // with the wrong one is not a weaker probe, it is a 403.
            self::$agentsLog[] = (string) $this->agent;
            if (isset(self::$responses[$url]) && count(self::$responses[$url])) {
                $response = array_shift(self::$responses[$url]);
                if (isset($response['earlyFailure'])) {
                    $this->error = $response['earlyFailure'];
                    return false;
                }
                if (isset($response['answeredFailure'])) {
                    list($this->status, $this->results, $this->headers, $redirect, $answered) = $response['answeredFailure'];
                    $this->error = '';
                    if ($redirect !== null) {
                        $this->lastredirectaddr = $redirect;
                    }
                    $this->lastResponseURL = $answered !== null ? $answered : $url;
                    return false;
                }
                list($this->status, $this->results, $this->headers, $redirect, $this->error, $answered) = $response;
                $this->lastResponseURL = $answered !== null ? $answered : ($this->error === '' ? $url : '');
                // A top-level fetch clears the previous redirect above; only
                // a new redirect sets this field.
                if ($redirect !== null) {
                    $this->lastredirectaddr = $redirect;
                }
                return true;
            }
            if (count(self::$any)) {
                list($this->status, $this->results, $this->headers, $this->timed_out, $redirect) = array_shift(self::$any);
                $this->lastResponseURL = $url;
                if ($this->onTransportOutcome !== null) {
                    ($this->onTransportOutcome)(UrlHost::of($url), $this->timed_out);
                }
                if ($redirect === null) {
                    return true;
                }
                if ($this->redirectAdmission !== null && !($this->redirectAdmission)(UrlHost::of($redirect))) {
                    $this->status = self::RESPONSE_BODY_FAILED;
                    $this->results = '';
                    $this->headers = [];
                    return false;
                }
                return $this->respond($method, $redirect);
            }
            throw new RuntimeException("Unexpected {$method} request: {$url}");
        }
    }

    class ruTrackerChecker
    {
        public const STE_INPROGRESS = 1;
        public const STE_UPDATED = 2;
        public const STE_UPTODATE = 3;
        public const STE_DELETED = 4;
        public const STE_CANT_REACH_TRACKER = 5;
        public const STE_ERROR = 6;
        public const STE_NOT_NEED = 7;
        public const STE_IGNORED = 8;
        public const STE_META_PENDING = 9;
        public const STE_ABSORBED = 10;
        // Not a status but a handler answer: "no data to judge by, keep the
        // stored verdict". Mirrors check.php's own constant.
        public const STE_UNCHANGED = -1;
        public const STE_DECLINED = -2;

        // Mirrors check.php's chk-msg token vocabulary; the tests assert on
        // these constants rather than on the literals, exactly like the
        // production call sites do.
        public const CHKMSG_SUPERSEDED = 'superseded';
        public const CHKMSG_SUCCESSOR_MISSING = 'successor-missing';
        public const CHKMSG_DELETING = 'deleting';
        // Mirrors check.php: metafetch reads it to tell an activation the
        // replacement confirmed from one it left unfinished.
        public const REPLACEMENT_MARKER_KEY = 'chk-replacement';

        public const CHKMSG_TOPIC_STATUS = 'topic-status';
        public const CHKMSG_FUSE = 'fuse';
        public const CHKMSG_ABSORBED = 'absorbed';

        public const USER_AGENT = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) "
            . "AppleWebKit/537.36 (KHTML, like Gecko) "
            . "Chrome/120.0.0.0 Safari/537.36";

        public static $logs = [];
        public static $messages = [];
        public static $calls = [];
        public static $runLocalId = null;
        // Mirrors the real accountOrigin() lookup without loading loginmgr
        // and its real Snoopy behind the strict transport double.
        public static $accountOrigins = [];

        // Every User-Agent this double was asked to send, in order. Without
        // it the double silently swallowed the production signature's fifth
        // argument and never set Snoopy::$agent, so the whole point of the
        // layer 2 fix -- that the probe does NOT go out as a browser -- had
        // no assertion anywhere: a refactor dropping the argument, or one
        // restoring the old unconditional browser agent, would have left every
        // suite green while layer 2 went back to answering 403 for ever.
        public static $agents = [];
        private static $results = [];

        public static function queueResult($method, $result)
        {
            if (!array_key_exists($method, self::$results)) {
                self::$results[$method] = [];
            }
            self::$results[$method][] = $result;
        }

        public static function callsFor($method)
        {
            return array_values(array_filter(self::$calls, function ($call) use ($method) {
                return $call['method'] === $method;
            }));
        }

        public static function activeRunLocalId($hash)
        {
            return self::$runLocalId;
        }

        public static function writeHandlerCustom($hash, $field, $value)
        {
            self::$calls[] = ['method' => __FUNCTION__,
                'arguments' => [$hash, $field, $value],
                'xmlrpc_count' => count(rXMLRPCRequest::$requests)];
            $req = new rXMLRPCRequest(new rXMLRPCCommand(
                getCmd('d.set_custom'),
                [$hash, $field, (string) $value],
            ));
            $req->important = false;
            return $req->success();
        }

        public static function awaitMetadata($hash)
        {
            return self::answer(__FUNCTION__, [$hash]);
        }

        public static function reset()
        {
            self::$logs = [];
            self::$messages = [];
            self::$calls = [];
            self::$runLocalId = null;
            self::$results = [];
            self::$agents = [];
            self::$accountOrigins = [];
            Snoopy::reset();
            rXMLRPCRequest::reset();
        }

        public static function registerTracker($commentFilter, $announceFilter, $handler) {}

        public static function makeClient(
            $url,
            $method = 'GET',
            $contentType = '',
            $body = '',
            $agent = self::USER_AGENT,
            ?callable $configure = null
        ) {
            self::$agents[] = (string) $agent;
            $client = new Snoopy();
            $client->agent = (string) $agent;
            if ($configure !== null) {
                $configure($client);
            }
            $client->fetchComplex($url, $method, $contentType, $body);
            return $client;
        }

        // Kept byte-identical to the production text in check.php. A double
        // that formats a log line differently from the class it stands in for
        // lets an assertion pass here and fail there.
        public static function transportFailureDetail($status)
        {
            $status = (int) $status;
            if ($status === Snoopy::RESPONSE_BODY_FAILED) {
                return 'transport=client status=' . $status;
            }
            if ($status < 0) {
                $reasons = [-100 => 'timeout', -5 => 'connect', -4 => 'dns', -3 => 'socket-create'];
                $reason = isset($reasons[$status]) ? $reasons[$status] : 'socket';
                return 'transport=socket status=' . $status . ' reason=' . $reason;
            }
            if ($status === 0) {
                return 'transport=no-status reason=unset';
            }
            $reasons = [
                5 => 'proxy-dns', 6 => 'dns', 7 => 'connect', 28 => 'timeout',
                35 => 'tls', 51 => 'tls-certificate', 52 => 'empty-reply',
                56 => 'receive', 60 => 'tls-certificate',
            ];
            $reason = isset($reasons[$status]) ? $reasons[$status] : 'curl';
            return 'transport=curl-exit code=' . $status . ' reason=' . $reason;
        }

        public static function fetchStatusDetail($status)
        {
            if ($status === null || $status === '') {
                return '';
            }
            $status = (int) $status;
            return $status < 100 ? self::transportFailureDetail($status) : 'http-status=' . $status;
        }

        public static function torrentExists($hash)
        {
            return self::answer(__FUNCTION__, [$hash]);
        }

        public static function isPluginReplacementMarker($value)
        {
            return RuTrackerReplacementRecord::isPluginMarker($value);
        }

        public static function encodeInheritance($oldHash, $wasStarted, $wasOpen, $now)
        {
            return RuTrackerReplacementRecord::encode($oldHash, $wasStarted, $wasOpen, $now);
        }

        public static function decodeInheritance($value)
        {
            return RuTrackerReplacementRecord::decode($value);
        }

        public static function recordMissingSuccessor($hash, $successor)
        {
            self::$calls[] = [
                'method' => __FUNCTION__,
                'arguments' => [$hash, $successor],
                'xmlrpc_count' => count(rXMLRPCRequest::$requests),
            ];
            return true;
        }

        public static function retainMissingSuccessor($hash, $successor)
        {
            self::$calls[] = [
                'method' => __FUNCTION__,
                'arguments' => [$hash, $successor],
                'xmlrpc_count' => count(rXMLRPCRequest::$requests),
            ];
            return true;
        }

        public static function setMessage($hash, $message)
        {
            self::$messages[] = ['hash' => $hash, 'message' => $message];
            self::$calls[] = [
                'method' => __FUNCTION__,
                'arguments' => [$hash, $message],
                'xmlrpc_count' => count(rXMLRPCRequest::$requests),
            ];
            return true;
        }

        // Torrent|null, exactly like the real one: the single place downloaded
        // bytes are decoded. A handler under test queues the parsed object it
        // expects to travel on, or null for "these bytes are not metainfo".
        public static function parseMetainfo($payload)
        {
            return self::answer(__FUNCTION__, [$payload]);
        }

        public static function createTorrentFromDownload($client, $hash, $oldTorrent = null)
        {
            return self::answer(__FUNCTION__, [$client, $hash, $oldTorrent]);
        }

        // $torrent is an already parsed Torrent, never bytes.
        public static function createTorrent($torrent, $oldHash, $oldTorrent = null)
        {
            return self::answer(__FUNCTION__, [$torrent, $oldHash, $oldTorrent]);
        }

        public static function accountOrigin($name)
        {
            return isset(self::$accountOrigins[$name]) ? self::$accountOrigins[$name] : '';
        }

        public static function logDebug($message)
        {
            self::$logs[] = $message;
        }

        // Deliberately NOT recorded beside logDebug() above, and deliberately
        // the real ungated write: this is the channel whose whole purpose is
        // reaching ruTorrent's application log at conf.php's shipped
        // $rutrackerCheckDebug = false. Recording it into the same array as
        // the gated one would make the two indistinguishable to every test
        // that reads it -- which is the fault this stub already caused once.
        // testCapturedAppLog() is how a test reads this channel back.
        public static function logUnrepairable($message)
        {
            FileUtil::toLog('rutracker_check: ' . preg_replace('/[\r\n]+/', ' ', (string) $message));
        }

        private static function answer($method, $arguments)
        {
            self::$calls[] = [
                'method' => $method,
                'arguments' => $arguments,
                'xmlrpc_count' => count(rXMLRPCRequest::$requests),
            ];
            if (!array_key_exists($method, self::$results) || !count(self::$results[$method])) {
                throw new RuntimeException('No TestLib result queued for ruTrackerChecker::' . $method);
            }
            return array_shift(self::$results[$method]);
        }
    }
}
