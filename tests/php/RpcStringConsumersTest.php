<?php

require_once(__DIR__ . '/TestCase.php');

/**
 * Every shipped PHP file that reads rXMLRPCRequest's string accessors has
 * been reviewed for what it does with the daemon's bytes (AUD-ESC, rounds 4
 * and 5), and nothing in the tree escapes them again.
 *
 * Until round 5, run() handed out every string with its quotes and
 * backslashes escaped. Twenty-odd consumers compared such a value with a
 * path, quoted it a second time or put it into JSON, and a few undid the
 * escaping with rXMLRPCRequest::unescapeValue(). ->val now carries the
 * daemon's own bytes and unescapeValue() returns its argument, so code taken
 * from upstream, whose reader still escapes, reads the same bytes here.
 *
 * So this file pins four things over the non-test PHP in conf/, php/,
 * plugins/, tools/ and the top level:
 *  - the files that read ->val or ->strings, keyed by file and by the number
 *    of accesses (not by line). A new file, or a changed count, means code
 *    that reads daemon strings has changed: review what it does with them,
 *    then update REVIEWED_ACCESS_COUNTS from the failure message;
 *  - the typed string-array and string-table owners and their inventory callers;
 *  - the files that name unescapeValue, as a call or as a callable string,
 *    with their counts: each is upstream code reading a value it expects
 *    escaped, and is reviewed like an access;
 *  - no file but php/xmlrpc.php names the deprecated $escapeForScript flag,
 *    which exists for external plugins only.
 *
 * Typed accessor calls, raw semantic properties and Move inventory edges have separate reviewed maps.
 * Accesses through a helper (rTorrent::getFilePath(), getSourceFile(),
 * rTorrentSettings' directory, session and home, AutoTools' rpc() wrapper)
 * are counted where the helper reads ->val, not where its result is used.
 */
class RpcStringConsumersTest extends TestCase
{
    /**
     * Files reading ->val / ->strings, with their access counts, as reviewed
     * on the round-5 integration of all four lanes (E1 core, E2 erasedata/
     * autotools/datadir, E3 rutracker_check, E4 the other plugins). data and
     * unpack now read file paths through rTorrent::getFilePath().
     */
    public const REVIEWED_ACCESS_COUNTS = [
        // The startup marker and acknowledgement are compared to fixed values.
        'php/ratelimits.php' => 4,
        // File paths, and upstream's getSourcePaths() reading every session and tied path.
        'php/rtorrent.php' => 15,
        'php/settings.php' => 13,
        // downloadName(): the live path, size and file count of one file.
        'php/torrentfilenames.php' => 4,
        'php/utility/hashfault.php' => 6,
        'php/xmlrpc.php' => 4,
        'plugins/_getdir/info.php' => 2,
        'plugins/_task/task.php' => 2,
        'plugins/autotools/label.php' => 5,
        'plugins/autotools/move_job_lib.php' => 3,
        'plugins/autotools/move_queue.php' => 5,
        'plugins/autotools/util_rt.php' => 4,
        'plugins/check_port/action.php' => 2,
        // Live listener and configured IP are parsed as scalars before building the cache key.
        'plugins/check_port/result-cache.php' => 1,
        'plugins/datadir/util_setdir.php' => 28,
        // Upstream #3384 (merged 2026-10-18): session and tied-file paths used raw as
        // file names, byte-preserving shell quoting into tasks, display projection in replies.
        'plugins/dump/action.php' => 8,
        'plugins/edit/action.php' => 19,
        // Retain a matching notice by comparing raw directory bytes, state and the decoded custom value.
        // Cleanup quotes the original key contents and checks the daemon's exact acknowledgement.
        'plugins/erasedata/outcome.php' => 18,
        // Physical paths now retain per-command XML types/table rows instead of flat values.
        'plugins/erasedata/removewithdata.php' => 28,
        // The loaded downloads' files (Novik #3514), read by erasedataAnswer():
        // hashes, directories, counts, sizes and paths, the paths in the
        // daemon's own bytes and only stat()ed and compared, never quoted.
        'plugins/erasedata/shared.php' => 1,
        'plugins/extratio/rules.php' => 5,
        // List and files keep rows, settings keep command boundaries and the
        // DHT struct. A names=1 file list reads the session and tied paths.
        'plugins/httprpc/action.php' => 28,
        'plugins/ratio/ratio.php' => 9,
        // The guarded suppression write compares its reply to a fixed success value.
        'plugins/retrackers/suppression.php' => 1,
        'plugins/retrackers/update.php' => 2,
        'plugins/rutracker_check/check.php' => 103,
        'plugins/rutracker_check/forumindex.php' => 16,
        'plugins/rutracker_check/metafetch.php' => 40,
        'plugins/rutracker_check/runstate.php' => 15,
        'plugins/rutracker_check/trackers/rutracker.php' => 7,
        'plugins/rutracker_check/update.php' => 1,
        'plugins/rutracker_check/updatepass.php' => 70,
        'plugins/scheduler/scheduler.php' => 6,
        'plugins/throttle/throttle.php' => 10,
        'plugins/trafic/ratios.php' => 3,
        'plugins/trafic/update.php' => 4,
        'plugins/unpack/unpack.php' => 3,
        'tools/escaped-values-scan.php' => 4,
    ];

    // Method names retain their opaque wire bytes through the typed array owner.
    public const REVIEWED_ARRAY_COUNTS = ['php/xmlrpc.php' => 1];

    // Physical-file and Move inventories retain row/cell provenance at the shared RPC owner.
    public const REVIEWED_TABLE_COUNTS = [
        'plugins/autotools/file_paths.php' => 1,
        'plugins/autotools/hook_lib.php' => 1,
        'plugins/autotools/move_queue.php' => 1,
        'plugins/erasedata/removewithdata.php' => 1,
        // Suppression's download filter: a hash, its marker and whether to read its trackers.
        'plugins/retrackers/suppression.php' => 1,
    ];
    // Move's three inventory consumers delegate to that typed owner.
    // Keep these edges visible even though they no longer read flat ->val.
    public const REVIEWED_MOVE_ROW_COUNTS = [
        'plugins/autotools/move_queue.php' => 1,
        'tools/autotools-move-readiness.php' => 1,
        'tools/autotools-move-reset.php' => 1,
    ];

    // Raw semantic values retain XML provenance; these consumers must not flatten it.
    public const REVIEWED_SEMANTIC_COUNTS = [
        // Claims require typed daemon marker and boot identity scalars.
        'php/ratelimits.php' => 2,
        // A missing load method must be proven by a structured fault.
        'php/rtorrent.php' => 1,
        'php/xmlrpc.php' => 12,
        // Exact version/incarnation strings and typed state fields are compared without flattening.
        'plugins/erasedata/native.php' => 14,
        // Feed rows are one typed response, read without flattening.
        'plugins/feeds/action.php' => 4,
        // httprpcRows() checks the list and the file list row by row: rtorrent
        // sends numbers as <i8>, which a string table refuses.
        'plugins/httprpc/action.php' => 6,
        'tools/autotools-move-readiness.php' => 4,
    ];

    // Callers of unescapeValue(), all of them upstream code: it returns its
    // argument (XMLRPCStringBytesTest), so each still reads the daemon's bytes.
    public const REVIEWED_UNESCAPE_COUNTS = [
        // getSourceFile() and getSourcePaths(): the session and tied paths.
        'php/rtorrent.php' => 3,
        // downloadName(): the live path.
        'php/torrentfilenames.php' => 1,
        // The directory of a loaded download and the path of its file.
        'plugins/erasedata/shared.php' => 2,
        // A title that needs metadata.
        'plugins/feeds/action.php' => 1,
        // A list title and a file row that need metadata.
        'plugins/httprpc/action.php' => 2,
    ];

    // The one file allowed to define unescapeValue and to name the flag.
    public const PARSER = 'php/xmlrpc.php';
    public const PARSER_FLAG_MENTIONS = 2;

    /**
     * Count, in PHP source, the property reads of ->val / ->strings (also
     * inside interpolated strings and through ?->, never a method call, a
     * comment or a plain string), typed stringArray/stringTable/shared Move downloadRows
     * calls, and mentions of unescapeValue (excluding its definition) and
     * escapeForScript.
     */
    public static function scan($source)
    {
        $tokens = token_get_all($source);
        $count = count($tokens);
        $operators = [T_OBJECT_OPERATOR];
        if (defined('T_NULLSAFE_OBJECT_OPERATOR')) {
            $operators[] = constant('T_NULLSAFE_OBJECT_OPERATOR');
        }
        $next = function ($from, $step) use ($tokens, $count) {
            for ($at = $from + $step; $at >= 0 && $at < $count; $at += $step) {
                if (!is_array($tokens[$at])
                    || !in_array($tokens[$at][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    return $at;
                }
            }
            return -1;
        };
        $result = ['access' => 0, 'unescape' => 0, 'flag' => 0, 'table' => 0, 'array' => 0, 'moveRows' => 0, 'semantic' => 0];
        foreach ($tokens as $at => $token) {
            if (!is_array($token)) {
                continue;
            }
            if (in_array($token[0], $operators, true)) {
                $name = $next($at, 1);
                $after = $name >= 0 ? $next($name, 1) : -1;
                if ($name >= 0 && is_array($tokens[$name]) && $tokens[$name][0] === T_STRING
                    && in_array($tokens[$name][1], ['stringTable', 'stringArray'], true)
                    && $after >= 0 && $tokens[$after] === '(') {
                    $result[$tokens[$name][1] === 'stringTable' ? 'table' : 'array']++;
                }
                if ($name >= 0 && is_array($tokens[$name]) && $tokens[$name][0] === T_STRING
                    && in_array($tokens[$name][1], ['responseTypes', 'responseValues'], true)
                    && ($after < 0 || $tokens[$after] !== '(')) {
                    $result['semantic']++;
                }
                if ($name >= 0 && is_array($tokens[$name]) && $tokens[$name][0] === T_STRING
                    && in_array($tokens[$name][1], ['val', 'strings'], true)) {
                    if ($after < 0 || $tokens[$after] !== '(') {
                        $result['access']++;
                    }
                }
            } elseif ($token[0] === T_DOUBLE_COLON) {
                $owner = $next($at, -1);
                $name = $next($at, 1);
                $after = $name >= 0 ? $next($name, 1) : -1;
                if ($owner >= 0 && is_array($tokens[$owner])
                    && in_array($tokens[$owner][1], ['AutoToolsMoveQueue', 'self'], true)
                    && $name >= 0 && is_array($tokens[$name]) && $tokens[$name][0] === T_STRING
                    && $tokens[$name][1] === 'downloadRows' && $after >= 0 && $tokens[$after] === '(') {
                    $result['moveRows']++;
                }
            } elseif (($token[0] === T_STRING && $token[1] === 'unescapeValue')
                || ($token[0] === T_CONSTANT_ENCAPSED_STRING && strpos($token[1], 'unescapeValue') !== false)) {
                $before = $next($at, -1);
                if ($before < 0 || !is_array($tokens[$before]) || $tokens[$before][0] !== T_FUNCTION) {
                    $result['unescape']++;
                }
            } elseif (($token[0] === T_STRING && $token[1] === 'escapeForScript')
                || ($token[0] === T_VARIABLE && $token[1] === '$escapeForScript')
                || ($token[0] === T_CONSTANT_ENCAPSED_STRING && strpos($token[1], 'escapeForScript') !== false)) {
                $result['flag']++;
            }
        }
        return $result;
    }

    public function testTheExtractorCountsEveryShapeOfAccessAndNothingElse()
    {
        $fixture = <<<'PHP'
<?php
$a = $req->val[0];
$b = $this->val;
$c = $r->strings[1];
$d = "x {$req->val[2]} y";
$e = "x $req->val y";
$f = $req -> val [3];
$g = $o?->strings;
$h = $o->value;
$i = $o->vals;
$j = '$req->val';
$k = $o->val();
// $req->val[0] and rXMLRPCRequest::unescapeValue($x) in a comment
/* $req->strings */
$l = rXMLRPCRequest::unescapeValue($a);
$m = method_exists('rXMLRPCRequest', 'unescapeValue');
$n = array_map(array('rXMLRPCRequest', 'unescapeValue'), $b);
$req->escapeForScript = true;
class X { static public function unescapeValue($v) { return $v; } public $escapeForScript = false;
 public function stringTable($columns) {} public function stringArray() {} public static function downloadRows() {} }
$req->stringTable(3);
$req?->stringTable(2);
$req->stringArray();
$req?->stringArray();
AutoToolsMoveQueue::downloadRows();
self :: downloadRows();
Other::downloadRows();
$req->stringTable;
$req->stringArray;
$req->responseTypes; $req?->responseValues;
$req->responseValues(); $plainTypes = '$req->responseTypes';
// $req->responseValues;
$plain = '$req->stringTable(1); $req->stringArray(); AutoToolsMoveQueue::downloadRows();';
// $req->stringTable(1); $req->stringArray(); AutoToolsMoveQueue::downloadRows();
PHP;
        $this->assertSame(
            ['access' => 7, 'unescape' => 3, 'flag' => 2, 'table' => 2, 'array' => 2, 'moveRows' => 2, 'semantic' => 2],
            self::scan($fixture),
            'seven reads (plain, $this, strings, both interpolations, spaced, ?->), three unescapeValue '
            . 'mentions besides the definition, two flags, two typed table calls, two typed array calls, two Move edges and two semantic property accesses: ' . json_encode(self::scan($fixture)),
        );
    }

    public function testCommentsBetweenTokensCannotHideDaemonReads()
    {
        $fixture = <<<'PHP'
<?php
$a = $r /* receiver */ -> /* property */ val;
$b = $r-> /** property */ strings;
$r-> /* method */ stringArray /* arguments */ ();
$r-> /* method */ stringTable /* arguments */ (2);
$r-> /* semantic value */ responseValues;
AutoToolsMoveQueue /* owner */ :: /* method */ downloadRows /* arguments */ ();
class X { static function /* definition */ unescapeValue() {} }
$r->val /* method, not a property */ ();
PHP;
        $this->assertSame(
            ['access' => 2, 'unescape' => 0, 'flag' => 0,
                'table' => 1, 'array' => 1, 'moveRows' => 1, 'semantic' => 1],
            self::scan($fixture),
            'comments are trivia between PHP tokens, including method arguments and definitions',
        );
    }

    public function testEveryFileReadingDaemonStringsHasBeenReviewed()
    {
        $tree = self::tree();
        $found = [];
        foreach ($tree as $file => $counts) {
            if ($counts['access'] > 0) {
                $found[$file] = $counts['access'];
            }
        }
        $this->assertTrue(count($tree) >= 300, 'the scan reads the shipped PHP tree: ' . count($tree) . ' files');
        $this->assertTrue(
            array_sum($found) > 0 && isset($found[self::PARSER], $found['php/rtorrent.php']),
            'the extractor finds accesses, the parser\'s own among them; a zero count means it is broken',
        );
        $this->assertSame(
            array_sum(self::REVIEWED_ACCESS_COUNTS),
            array_sum($found),
            'the tree reads ->val/->strings as often as reviewed: ' . array_sum($found)
            . ' against ' . array_sum(self::REVIEWED_ACCESS_COUNTS),
        );
        $changed = [];
        foreach ($found + self::REVIEWED_ACCESS_COUNTS as $file => $unused) {
            $now = $found[$file] ?? 0;
            $then = self::REVIEWED_ACCESS_COUNTS[$file] ?? 0;
            if ($now !== $then) {
                $changed[] = $file . ' ' . $then . ' -> ' . $now;
            }
        }
        $this->assertSame([], $changed, 'every file reading daemon strings is reviewed at its current '
            . 'count; review what the changed files do with the daemon\'s bytes, then set: '
            . self::entries($found));
    }

    public function testTypedInventoriesKeepReviewedOwnersAndConsumerEdges()
    {
        $tables = $arrays = $consumers = $semantic = [];
        foreach (self::tree() as $file => $counts) {
            if ($counts['semantic'] > 0) {
                $semantic[$file] = $counts['semantic'];
            }
            if ($counts['table'] > 0) {
                $tables[$file] = $counts['table'];
            }
            if ($counts['array'] > 0) {
                $arrays[$file] = $counts['array'];
            }
            if ($counts['moveRows'] > 0) {
                $consumers[$file] = $counts['moveRows'];
            }
        }
        $this->assertSame(
            self::REVIEWED_SEMANTIC_COUNTS,
            $semantic,
            'raw semantic values and their XML types have reviewed consumers',
        );
        $this->assertSame(
            self::REVIEWED_TABLE_COUNTS,
            $tables,
            'typed string-table consumers are reviewed at their canonical RPC owner',
        );
        $this->assertSame(
            self::REVIEWED_ARRAY_COUNTS,
            $arrays,
            'the method inventory retains its reviewed typed string-array edge',
        );
        $this->assertSame(
            self::REVIEWED_MOVE_ROW_COUNTS,
            $consumers,
            'all three Move inventory callers retain the reviewed shared-owner edge',
        );
    }

    public function testEveryUnescapeValueCallerIsReviewed()
    {
        $found = [];
        foreach (self::tree() as $file => $counts) {
            if ($counts['unescape'] > 0 && $file !== self::PARSER) {
                $found[$file] = $counts['unescape'];
            }
        }
        $this->assertSame(
            self::REVIEWED_UNESCAPE_COUNTS,
            $found,
            'every caller of unescapeValue() is reviewed: it must take the value from run(), whose '
            . 'bytes it returns unchanged. Now: ' . self::entries($found),
        );
    }

    public function testOnlyTheParserNamesTheDeprecatedEscapeFlag()
    {
        $found = [];
        foreach (self::tree() as $file => $counts) {
            if ($counts['flag'] > 0) {
                $found[$file] = $counts['flag'];
            }
        }
        $this->assertSame(
            [self::PARSER => self::PARSER_FLAG_MENTIONS],
            $found,
            '$escapeForScript is declared and read in php/xmlrpc.php and set by no shipped code: '
            . self::entries($found),
        );
    }

    /** Relative path => scan() of every shipped PHP file. */
    private static function tree()
    {
        $root = dirname(__DIR__, 2);
        $files = [];
        foreach (['conf', 'php', 'plugins', 'tools'] as $directory) {
            $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
                $root . '/' . $directory,
                FilesystemIterator::SKIP_DOTS,
            ));
            foreach ($entries as $entry) {
                $file = substr($entry->getPathname(), strlen($root) + 1);
                // conf/users ships empty; tests running beside this one create
                // and remove per-user configs there.
                if ($entry->isFile() && !$entry->isLink() && $entry->getExtension() === 'php'
                    && strpos($file, 'conf/users/') !== 0) {
                    $files[] = $file;
                }
            }
        }
        foreach (glob($root . '/*.php') as $path) {
            $files[] = basename($path);
        }
        sort($files);
        $scanned = [];
        foreach ($files as $file) {
            $scanned[$file] = self::scan(file_get_contents($root . '/' . $file));
        }
        return $scanned;
    }

    /** The map entries a reviewer would paste, for a failure message. */
    private static function entries($map)
    {
        $lines = [];
        foreach ($map as $file => $count) {
            $lines[] = var_export($file, true) . ' => ' . $count . ',';
        }
        return implode(' ', $lines);
    }
}
