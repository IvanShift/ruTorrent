<?php

require_once(__DIR__ . "/../../php/commandargs.php");
require_once(__DIR__ . "/../../php/utility/hashfault.php");

/**
 * One grammar for replacement ownership shared by the real checker, the
 * scheduler sweep and MetaFetch (including its lightweight checker double).
 *
 * A custom value is not ownership merely because it is non-empty. The marker
 * is the 128-bit hexadecimal nonce createTorrent() writes, while the record is
 * a strict predecessor/successor hash, one of three run tokens, and a positive
 * staging epoch. Keeping this standalone avoids copying the security boundary
 * into every class that has to recognize a replacement transaction.
 */
class RuTrackerReplacementRecord
{
    public const RUN_STARTED = 'started';
    public const RUN_OPEN = 'open';
    public const RUN_STOPPED = 'stopped';

    public static function isPluginMarker($value)
    {
        return is_string($value) && preg_match('/^[0-9a-fA-F]{32}$/D', $value) === 1;
    }

    public static function encode($hash, $wasStarted, $wasOpen, $now)
    {
        if (!is_string($hash) || !preg_match('/^[0-9a-fA-F]{40}$/D', $hash)) {
            throw new InvalidArgumentException('Invalid hash in replacement record: ' . var_export($hash, true));
        }
        return strtoupper($hash) . '-'
            . ($wasStarted ? self::RUN_STARTED : ($wasOpen ? self::RUN_OPEN : self::RUN_STOPPED))
            . '-' . intval($now);
    }

    // $shaped answers the weaker question -- does this use the record grammar
    // at all -- because a caller that mistakes corruption for absence goes on
    // to bulldoze the generation it could not read.
    public static function decode($value, &$shaped = null)
    {
        $shaped = false;
        if (!is_string($value)) {
            return null;
        }
        $parts = explode('-', $value);
        if (count($parts) !== 3) {
            return null;
        }
        if (!preg_match('/^[0-9a-fA-F]{40}$/D', $parts[0])) {
            return null;
        }
        if (!in_array($parts[1], [self::RUN_STARTED, self::RUN_OPEN, self::RUN_STOPPED], true)) {
            return null;
        }
        if (!preg_match('/^[0-9]+$/D', $parts[2])) {
            return null;
        }
        $shaped = true;
        // encode() always writes uppercase. A different spelling is corruption,
        // not a second ownership identity that individual consumers may normalize.
        if ($parts[0] !== strtoupper($parts[0])) {
            return null;
        }
        // "03" is not the epoch 3: it is a record encode() cannot reproduce.
        $staged = RuTrackerRpcValue::canonicalNonnegativeInteger($parts[2]);
        if ($staged === null || $staged <= 0) {
            return null;
        }
        return [
            'old' => $parts[0],
            'run' => [
                'started' => $parts[1] === self::RUN_STARTED,
                'open' => $parts[1] === self::RUN_STARTED || $parts[1] === self::RUN_OPEN,
            ],
            'staged' => $staged,
        ];
    }
}

/**
 * Shared XML-RPC scalar value validation and parsing helpers.
 */
class RuTrackerRpcValue
{
    /**
     * Parse a value as a canonical nonnegative integer.
     * Accepts nonnegative PHP integer, or canonical decimal string matching
     * /^(?:0|[1-9][0-9]*)$/D that fits in PHP integer range.
     * Rejects booleans, floats, objects, arrays, signs, whitespace, leading zeroes.
     *
     * @param mixed $value
     * @return int|null Canonical integer or null if malformed/non-canonical
     */
    public static function canonicalNonnegativeInteger($value)
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (!is_string($value) || !preg_match('/^(?:0|[1-9][0-9]*)$/D', $value)) {
            return null;
        }
        $parsed = (int) $value;
        return (string) $parsed === $value ? $parsed : null;
    }

    /**
     * Parse a value as a canonical positive 32-bit integer (e.g. topic ID or forum ID).
     * Accepts positive integer in range 1..2147483647 or exact canonical decimal string.
     *
     * @param mixed $value
     * @return int|null Positive int32 or null if invalid
     */
    public static function canonicalPositiveInt32($value)
    {
        if (is_int($value)) {
            return ($value > 0 && $value <= 2147483647) ? $value : null;
        }
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}$/D', $value)) {
            return null;
        }
        $parsed = (int) $value;
        return ($parsed > 0 && $parsed <= 2147483647 && (string) $parsed === $value) ? $parsed : null;
    }

    /**
     * A stored chk-forum, read as a forum id, or null.
     *
     * The rule is canonicalPositiveInt32() over a trimmed value, and it is
     * here because it had been written out twice --
     * RuTrackerCheckImpl::resolveForum() and
     * RuTrackerMetaFetch::registrationTime() -- and the two spellings had
     * drifted. One of them omitted the trim(), so for a single stored
     * value layer 3 resolved the forum, fetched the dump and found the topic
     * while the other answered "no forum" and logged that the cache carried no
     * reg_time: a false diagnosis of a cache that had the answer.
     *
     * Canonical or nothing. ctype_digit() plus a bare (int) would read "007"
     * as forum 7 and "0" as forum 0, and layer 3 would then fetch a dump from
     * a forum the stored value never named -- whose rows go on to decide
     * whether the torrent is deleted. The trim() stays because transport
     * whitespace is not the question; the spelling of the id is.
     *
     * PURE, and deliberately so: it takes the value, never the hash. The RPC
     * read and the "was the field readable at all" answer belong to the
     * callers, which need them to mean different things.
     *
     * NOT for the stored bytes themselves. RuTrackerForumIndex compares
     * chk-forum as raw bytes under a lock (a compare-and-swap); canonicalising
     * there would make " 22" compare equal to "22" and let the swap accept a
     * store that moved under it.
     */
    public static function canonicalForumId($value)
    {
        if ($value === null) {
            return null;
        }
        if (is_int($value)) {
            return self::canonicalPositiveInt32($value);
        }
        if (!is_string($value)) {
            return null;
        }
        return self::canonicalPositiveInt32(trim($value));
    }

    /** Canonical int32 counter domain, 0..2147483647; else null. */
    public static function canonicalNonnegativeInt32($value)
    {
        $parsed = self::canonicalNonnegativeInteger($value);
        return ($parsed !== null && $parsed <= 2147483647) ? $parsed : null;
    }

    /** Canonical signed int32, -2147483648..2147483647; else null. "-0" is not it. */
    public static function canonicalSignedInt32($value)
    {
        if (is_int($value)) {
            return ($value >= -2147483648 && $value <= 2147483647) ? $value : null;
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        $negative = $value[0] === '-';
        $magnitude = self::canonicalNonnegativeInteger($negative ? substr($value, 1) : $value);
        if ($magnitude === null) {
            return null;
        }
        if (!$negative) {
            return $magnitude <= 2147483647 ? $magnitude : null;
        }
        // "-0" is a second spelling of zero, so it is not the canonical form.
        return ($magnitude > 0 && $magnitude <= 2147483648) ? -$magnitude : null;
    }
}

/**
 * Prove a custom-field projection from a complete reply or exact readback.
 * Guarded checker writes use a local-id branch so a same-hash replacement cannot
 * receive the previous torrent's verdict. The legacy parser can still return
 * true after extracting only a prefix of the reply.
 */
class RuTrackerCustomProjection
{
    /** @return bool|null true when complete, null only when target absence is confirmed */
    public static function write($hash, $commands, $context, $localId = null, $expectedCustoms = [])
    {
        if (!is_array($expectedCustoms) || ($expectedCustoms && $localId === null)) {
            return false;
        }
        $expected = [];
        foreach ($commands as $command) {
            $field = self::parameterValue($command->params[1]);
            $expected[$field] = self::parameterValue($command->params[2]);
        }

        if ($localId !== null) {
            $outcome = RuTrackerAtomicOwnership::setFastProjection(
                $hash,
                $localId,
                $expected,
                $expectedCustoms,
            );
            if ($outcome === RuTrackerAtomicOwnership::ACTED) {
                return true;
            }
            if ($outcome === RuTrackerAtomicOwnership::SKIPPED) {
                return false;
            }
        } else {
            $write = new rXMLRPCRequest($commands);
            $write->important = false;
            $writeOk = $write->success();
            if ($writeOk && !$write->fault && is_array($write->val)
                && count($write->val) === count($commands)) {
                return true;
            }
        }

        $reads = [];
        foreach ($expected as $field => $value) {
            $reads[] = new rXMLRPCCommand(getCmd('d.get_custom'), [$hash, $field]);
        }
        if ($localId !== null) {
            $reads[] = new rXMLRPCCommand(getCmd('d.get_local_id'), [$hash]);
        }
        $verify = new rXMLRPCRequest($reads);
        $verify->important = false;
        if ($verify->success() && !$verify->fault && is_array($verify->val)
            && count($verify->val) === count($reads)) {
            // A lost branch reply can only be acknowledged for its original
            // daemon generation, even when a replacement has the same fields.
            if ($localId !== null && (string) $verify->val[count($expected)] !== $localId) {
                return false;
            }
            $mismatches = [];
            $index = 0;
            foreach ($expected as $field => $value) {
                // Daemon bytes against the logical value (parameterValue()).
                if ((string) $verify->val[$index] !== $value) {
                    $mismatches[] = $field;
                }
                $index++;
            }
            if (!count($mismatches)) {
                return true;
            }
            ruTrackerChecker::logDebug($context . ': ' . $hash
                . ' has an incomplete projection; mismatched fields: '
                . implode(', ', $mismatches));
            return false;
        }

        $exists = ruTrackerChecker::torrentExists($hash);
        if ($exists === false) {
            ruTrackerChecker::logDebug($context . ': Torrent ' . $hash
                . ' not found after the unproved write');
            return null;
        }
        ruTrackerChecker::logDebug($context . ': outcome for ' . $hash
            . ' is unknown because the write projection could not be proved while absence was not confirmed');
        return false;
    }
    // Test commands keep raw scalar arguments, while php/xmlrpc.php wraps
    // every production argument in rXMLRPCParam and XML-escapes strings at
    // construction time. Read the original logical value at this boundary:
    // the readback in write() is php/xmlrpc.php's ->val, the daemon's own
    // bytes with the XML entities decoded and nothing escaped, so both sides
    // are compared byte for byte -- never transport markup such as "&amp;".
    // Until 2026-10 ->val carried every '"' and '\' backslash-escaped, and a
    // projection holding either could not be proved.
    private static function parameterValue($parameter)
    {
        if (is_object($parameter) && property_exists($parameter, 'value')) {
            $value = (string) $parameter->value;
            return !property_exists($parameter, 'type') || $parameter->type === 'string'
                ? html_entity_decode($value, ENT_NOQUOTES, 'UTF-8')
                : $value;
        }
        return (string) $parameter;
    }
}

/**
 * Shared atomic ownership helper executing daemon-side conditional branch commands
 * (branch + and + equal + cat) to eliminate read/action TOCTOU windows.
 */
class RuTrackerAtomicOwnership
{
    public const ACTED = 'acted';
    public const SKIPPED = 'skipped';
    public const UNCONFIRMED = 'unconfirmed';
    public const SPENT = 'spent';
    public const UNKNOWN = 'unknown';

    public const SENTINEL_ACTED = 'RUT_ATOMIC_ACTED';
    public const SENTINEL_ERASED = 'RUT_ATOMIC_ERASED';
    public const SENTINEL_CLEARED = 'RUT_ATOMIC_CLEARED';
    public const SENTINEL_SKIPPED = 'RUT_ATOMIC_SKIPPED';
    public const SENTINEL_UNCONFIRMED = 'RUT_ATOMIC_UNCONFIRMED';
    public const SENTINEL_SPENT = 'RUT_ATOMIC_SPENT';
    public const SENTINEL_REVIVED = 'RUT_ATOMIC_REVIVED';

    // Exact rTorrent native fault when retrackers holds an original preclaim on
    // the torrent (src/command_download.cc apply_d_custom).
    public const FAULT_RR_ORIGINAL_CLAIM_CHECKER_MARKER = 'RR original claim protects checker marker; use native finish.';

    private static $allowedCustomKeys = [
        'chk-replacement',
        'chk-reuse',
        'chk-replaces',
        'chk-replacing',
        'chk-revived',
        'chk-meta-old',
        'chk-meta-new',
        'chk-meta-until',
        'chk-meta-topic',
    ];

    /** Keys that may carry a checker transaction or its durable revival stamp. */
    public static function ownershipKeys()
    {
        return self::$allowedCustomKeys;
    }

    public static function quoteRtorrentArgument($value)
    {
        return RtorrentCommandArguments::quote((string) $value);
    }

    /**
     * Conditionally erase a download if its ownership customs and state match expectations.
     */
    public static function erase($hash, $expectedCustoms, $expectedValues = [])
    {
        // A reused successor existed before this transaction. No ordinary
        // erase caller may dispose it, even from a stale ownership snapshot.
        if (!is_array($expectedCustoms)
            || (array_key_exists('chk-reuse', $expectedCustoms) && $expectedCustoms['chk-reuse'] !== '')) {
            return self::UNKNOWN;
        }
        $expectedCustoms['chk-reuse'] = '';
        $condStr = self::buildCondition($expectedCustoms, $expectedValues);
        if ($condStr === null) {
            return self::UNKNOWN;
        }

        $trueBody = 'cat="$' . getCmd('d.erase=') . '",' . self::SENTINEL_ERASED;
        $falseBody = 'cat=' . self::SENTINEL_SKIPPED;
        return self::executeBranch($hash, $condStr, $trueBody, $falseBody, [
            self::SENTINEL_ERASED => self::ACTED,
            self::SENTINEL_SKIPPED => self::SKIPPED,
        ]);
    }

    /** Release a replacement, disposing only a stopped copy created by us. */
    public static function closeReplacement(
        $hash,
        $marker,
        $record,
        $expectedValues = [],
        $discard = false,
        &$detail = null
    ) {
        $detail = null;
        if (!self::validateExpectedValues($expectedValues) || !is_bool($discard)) {
            return self::invalidArguments($detail);
        }
        $pair = ['chk-replacement' => $marker, 'chk-replaces' => $record];
        $reuseValues = $expectedValues;
        unset($reuseValues['state'], $reuseValues['is_open']);
        $reuse = self::buildCondition($pair + ['chk-reuse' => $marker], $reuseValues);
        $ordinary = self::buildCondition(
            $pair + ['chk-reuse' => ''],
            $discard ? array_merge($expectedValues, ['state' => 0, 'is_open' => 0]) : $expectedValues,
        );
        if ($reuse === null || $ordinary === null || !RuTrackerReplacementRecord::isPluginMarker($marker)
            || RuTrackerReplacementRecord::decode($record) === null) {
            return self::invalidArguments($detail);
        }
        // Reuse is written first on claim and cleared last on release: a
        // partially executed command never makes an existing torrent disposable.
        $clear = 'cat=' . self::quoteRtorrentArgument('$' . getCmd('d.set_custom=') . 'chk-replaces,')
            . ',' . self::quoteRtorrentArgument('$' . getCmd('d.set_custom=') . 'chk-replacement,')
            . ',' . self::quoteRtorrentArgument('$' . getCmd('d.set_custom=') . 'chk-reuse,')
            . ',' . self::SENTINEL_CLEARED;
        $ordinaryBody = $discard
            ? 'cat="$' . getCmd('d.erase=') . '",' . self::SENTINEL_ERASED : $clear;
        $fallback = getCmd('branch=') . self::quoteRtorrentArgument($ordinary)
            . ',' . self::quoteRtorrentArgument($ordinaryBody) . ',cat=' . self::SENTINEL_SKIPPED;
        $replies = [
            self::SENTINEL_CLEARED => self::ACTED,
            self::SENTINEL_SKIPPED => self::SKIPPED,
        ];
        if ($discard) {
            $replies[self::SENTINEL_ERASED] = self::ACTED;
        }
        return self::executeBranch($hash, $reuse, $clear, $fallback, $replies, $detail);
    }

    /**
     * Conditionally clear customs on a download in the given order if its ownership matches.
     */
    public static function clearCustoms($hash, $expectedCustoms, $keys, $expectedValues = [])
    {
        if (!is_array($keys) || count($keys) === 0) {
            return self::UNKNOWN;
        }
        foreach ($keys as $k) {
            if (!in_array($k, self::$allowedCustomKeys, true)) {
                return self::UNKNOWN;
            }
        }
        $condStr = self::buildCondition($expectedCustoms, $expectedValues);
        if ($condStr === null) {
            return self::UNKNOWN;
        }

        $parts = [];
        foreach ($keys as $k) {
            $parts[] = '"$' . getCmd('d.set_custom=') . $k . ',"';
        }
        $parts[] = self::SENTINEL_CLEARED;
        $trueBody = 'cat=' . implode(',', $parts);
        $falseBody = 'cat=' . self::SENTINEL_SKIPPED;
        return self::executeBranch($hash, $condStr, $trueBody, $falseBody, [
            self::SENTINEL_CLEARED => self::ACTED,
            self::SENTINEL_SKIPPED => self::SKIPPED,
        ]);
    }

    /**
     * Conditionally set customs on a download in the given order if its ownership matches.
     */
    public static function setCustoms(
        $hash,
        $expectedCustoms,
        $customsToSet,
        $expectedValues = [],
        $saveSession = false
    ) {
        if (!is_bool($saveSession) || !is_array($customsToSet) || count($customsToSet) === 0) {
            return self::UNKNOWN;
        }
        foreach ($customsToSet as $k => $v) {
            if (!self::validateCustomKeyAndValue($k, $v)) {
                return self::UNKNOWN;
            }
        }
        $condStr = self::buildCondition($expectedCustoms, $expectedValues);
        if ($condStr === null) {
            return self::UNKNOWN;
        }

        $parts = [];
        foreach ($customsToSet as $k => $v) {
            // $v is grammar-safe by validateCustomKeyAndValue(). The mutation
            // itself is the one quoted cat argument; quoting $v again would
            // terminate that argument early.
            $parts[] = self::quoteRtorrentArgument(
                '$' . getCmd('d.set_custom=') . $k . ',' . $v,
            );
        }
        // Request the same queued save as ordinary load additions. Consume its
        // version-dependent return value instead of prefixing the exact sentinel.
        if ($saveSession) {
            $parts[] = self::quoteRtorrentArgument('$branch=' . getCmd('d.save_full_session=')
                . ',cat=' . self::SENTINEL_ACTED . ',cat=' . self::SENTINEL_ACTED);
        } else {
            $parts[] = self::SENTINEL_ACTED;
        }
        $trueBody = 'cat=' . implode(',', $parts);
        $falseBody = 'cat=' . self::SENTINEL_SKIPPED;
        return self::executeBranch($hash, $condStr, $trueBody, $falseBody, [
            self::SENTINEL_ACTED => self::ACTED,
            self::SENTINEL_SKIPPED => self::SKIPPED,
        ]);
    }

    /** Write a checker projection only while this exact daemon torrent exists. */
    public static function setFastProjection($hash, $localId, $fields, $expectedCustoms = [])
    {
        if (!self::isValidHash($hash)
            || !is_string($localId) || preg_match('/^[0-9A-F]{40}$/D', $localId) !== 1
            || !is_array($fields) || !count($fields) || !is_array($expectedCustoms)) {
            return self::UNKNOWN;
        }
        $allowed = ['chk-state', 'chk-time', 'chk-stime', 'chk-msg', 'chk-del', 'chk-topic',
            'chk-meta-new', 'chk-meta-until'];
        $parts = [];
        foreach ($fields as $key => $value) {
            if (!in_array($key, $allowed, true) || !RtorrentCommandArguments::isLiteral($value)) {
                return self::UNKNOWN;
            }
            $parts[] = self::quoteRtorrentArgument('$' . getCmd('d.set_custom=') . $key
                . ',' . self::quoteRtorrentArgument($value));
        }
        $condition = $expectedCustoms
            ? self::buildCondition($expectedCustoms, ['local_id' => $localId])
            : self::localIdCondition($localId);
        if ($condition === null) {
            return self::UNKNOWN;
        }
        $body = 'cat=' . implode(',', $parts) . ',' . self::SENTINEL_ACTED;
        return self::executeBranch(
            $hash,
            $condition,
            $body,
            'cat=' . self::SENTINEL_SKIPPED,
            [
                self::SENTINEL_ACTED => self::ACTED,
                self::SENTINEL_SKIPPED => self::SKIPPED,
            ],
        );
    }

    /**
     * Conditionally open/start a download and verify immediate daemon postcondition.
     */
    public static function runState($hash, $expectedCustoms, $wantStarted, $expectedValues = [], $afterSuccess = [], &$detail = null)
    {
        $detail = null;
        if (!is_bool($wantStarted)) {
            return self::invalidArguments($detail);
        }
        if (!is_array($expectedCustoms)
            || (array_key_exists('chk-reuse', $expectedCustoms) && $expectedCustoms['chk-reuse'] !== '')) {
            return self::invalidArguments($detail);
        }
        $expectedCustoms['chk-reuse'] = '';
        if (!is_array($afterSuccess)) {
            return self::invalidArguments($detail);
        }
        foreach ($afterSuccess as $k => $v) {
            if (!self::validateCustomKeyAndValue($k, $v)) {
                return self::invalidArguments($detail);
            }
        }
        $condStr = self::buildCondition($expectedCustoms, $expectedValues);
        if ($condStr === null) {
            return self::invalidArguments($detail);
        }

        $afterParts = [];
        foreach ($afterSuccess as $k => $v) {
            $afterParts[] = self::quoteRtorrentArgument(
                '$' . getCmd('d.set_custom=') . $k . ',' . $v,
            );
        }
        $afterParts[] = self::SENTINEL_ACTED;
        $successBody = 'cat=' . implode(',', $afterParts);

        $postCmd = $wantStarted ? getCmd('d.get_state=') : getCmd('d.is_open=');
        $nestedBranch = '$branch=' . $postCmd . ','
            . self::quoteRtorrentArgument($successBody)
            . ',cat=' . self::SENTINEL_UNCONFIRMED;

        $parts = [];
        $parts[] = self::quoteRtorrentArgument('$' . getCmd('d.open='));
        if ($wantStarted) {
            $parts[] = self::quoteRtorrentArgument('$' . getCmd('d.start='));
        }
        $parts[] = self::quoteRtorrentArgument($nestedBranch);
        $trueBody = 'cat=' . implode(',', $parts);
        $falseBody = 'cat=' . self::SENTINEL_SKIPPED;
        return self::executeBranch($hash, $condStr, $trueBody, $falseBody, [
            self::SENTINEL_ACTED => self::ACTED,
            self::SENTINEL_SKIPPED => self::SKIPPED,
            self::SENTINEL_UNCONFIRMED => self::UNCONFIRMED,
        ], $detail);
    }

    public static function isRetrackersMarkerProtectionFault($detail)
    {
        return is_array($detail)
            && ($detail['kind'] ?? null) === 'fault'
            && ($detail['summary'] ?? null) === 'rr-original-claim';
    }

    public static function formatDiagnosticDetail($detail)
    {
        if (!is_array($detail) || !isset($detail['kind'], $detail['summary'])) {
            return '';
        }
        return $detail['kind'] . '=' . $detail['summary'];
    }

    /**
     * Conditionally revive a predecessor torrent: checks the expected chk-replacing value,
     * state=0 and is_open=0, then refuses a spent chk-revived stamp. An exact
     * legacy generation may also require its original metadata/check keys.
     * Ordinary revival stamps success after verifying run state. Legacy
     * revival reserves its one-time stamp before opening or starting.
     */
    public static function revivePredecessor(
        $hash,
        $expectedReplacing,
        $recordedRun,
        $stamp,
        $expectedValues = [],
        $legacyExpected = []
    ) {
        $stampInt = RuTrackerRpcValue::canonicalNonnegativeInteger($stamp);
        if ($stampInt === null || $stampInt <= 0 || !self::validateExpectedValues($expectedValues)) {
            return self::UNKNOWN;
        }
        if (!is_array($recordedRun)
            || count($recordedRun) !== 2
            || !array_key_exists('started', $recordedRun)
            || !array_key_exists('open', $recordedRun)
            || !is_bool($recordedRun['started'])
            || !is_bool($recordedRun['open'])
            || ($recordedRun['started'] && !$recordedRun['open'])
            || (!$recordedRun['started'] && !$recordedRun['open'])) {
            return self::UNKNOWN;
        }

        if (!is_array($legacyExpected) || ($legacyExpected
            && (count($legacyExpected) !== 5 || count(array_diff(
                ['chk-meta-new', 'chk-state', 'chk-time',
                    'chk-replacement', 'chk-replaces'],
                array_keys($legacyExpected),
            )) !== 0))) {
            return self::UNKNOWN;
        }
        $expectedCustoms = array_merge(
            $legacyExpected,
            ['chk-replacing' => $expectedReplacing, 'chk-reuse' => ''],
        );
        // Revival is authorized only for the stopped+closed crash signature.
        // Caller predicates may add is_meta, but can never weaken these two.
        $allExpectedValues = array_merge(
            $expectedValues,
            ['state' => 0, 'is_open' => 0],
        );
        $condStr = self::buildCondition($expectedCustoms, $allExpectedValues);
        if ($condStr === null) {
            return self::UNKNOWN;
        }

        $wantStarted = !empty($recordedRun['started']);
        $postCmd = $wantStarted ? getCmd('d.get_state=') : getCmd('d.is_open=');

        // Legacy recovery has no surviving run-policy key. Reserve its
        // one-time stamp before touching run state: a crash after d.start
        // must never allow a later user stop to trigger another restart.
        $legacyOnce = count($legacyExpected) !== 0;
        $successActions = 'cat=';
        if (!$legacyOnce) {
            $successActions .= self::quoteRtorrentArgument('$' . getCmd('d.set_custom=')
                . 'chk-revived,' . $stampInt) . ',';
        }
        $successActions .= self::quoteRtorrentArgument('$' . getCmd('d.set_custom=')
            . 'chk-replacing,') . ',' . self::SENTINEL_REVIVED;

        $verifyBranch = '$branch=' . $postCmd . ',' . self::quoteRtorrentArgument($successActions)
            . ',cat=' . self::SENTINEL_UNCONFIRMED;

        $runParts = [self::quoteRtorrentArgument('$' . getCmd('d.open='))];
        if ($wantStarted) {
            $runParts[] = self::quoteRtorrentArgument('$' . getCmd('d.start='));
        }
        $runParts[] = self::quoteRtorrentArgument($verifyBranch);
        $runBody = 'cat=' . implode(',', $runParts);

        $spentCheck = 'equal=' . getCmd('d.get_custom=') . 'chk-revived,cat=' . $stampInt;
        if ($legacyOnce) {
            // The set is followed by a read in the same rTorrent evaluation.
            // A failed stamp may leave the old row stopped; it may not start it.
            $latchBranch = '$branch=' . self::quoteRtorrentArgument($spentCheck)
                . ',' . self::quoteRtorrentArgument($runBody)
                . ',' . self::quoteRtorrentArgument('cat=' . self::SENTINEL_UNCONFIRMED);
            $unspentBody = 'cat='
                . self::quoteRtorrentArgument('$' . getCmd('d.set_custom=')
                    . 'chk-revived,' . $stampInt)
                . ',' . self::quoteRtorrentArgument($latchBranch);
        } else {
            $unspentBody = $runBody;
        }

        $spentBranch = 'branch=' . self::quoteRtorrentArgument($spentCheck)
            . ',' . self::quoteRtorrentArgument('cat=' . self::SENTINEL_SPENT)
            . ',' . self::quoteRtorrentArgument($unspentBody);

        $trueBody = $spentBranch;
        $falseBody = 'cat=' . self::SENTINEL_SKIPPED;
        return self::executeBranch($hash, $condStr, $trueBody, $falseBody, [
            self::SENTINEL_REVIVED => self::ACTED,
            self::SENTINEL_SKIPPED => self::SKIPPED,
            self::SENTINEL_UNCONFIRMED => self::UNCONFIRMED,
            self::SENTINEL_SPENT => self::SPENT,
        ]);
    }

    private static function localIdCondition($localId)
    {
        return 'equal=' . self::quoteRtorrentArgument(getCmd('d.get_local_id='))
            . ',' . self::quoteRtorrentArgument('cat=' . self::quoteRtorrentArgument($localId));
    }

    private static function isValidHash($hash)
    {
        return is_string($hash) && preg_match('/^[0-9a-fA-F]{40}$/D', $hash) === 1;
    }

    private static function validateCustomKeyAndValue($key, $value)
    {
        if (!is_string($key) || !in_array($key, self::$allowedCustomKeys, true)) {
            return false;
        }
        if ($value === '') {
            return true; // clearing key is allowed
        }
        if ($key === 'chk-replacement' || $key === 'chk-reuse') {
            return RuTrackerReplacementRecord::isPluginMarker($value);
        }
        if ($key === 'chk-replaces' || $key === 'chk-replacing') {
            return RuTrackerReplacementRecord::decode($value) !== null;
        }
        if ($key === 'chk-revived' || $key === 'chk-meta-until' || $key === 'chk-meta-topic') {
            $int = RuTrackerRpcValue::canonicalNonnegativeInteger($value);
            return $int !== null && $int > 0;
        }
        if ($key === 'chk-meta-old' || $key === 'chk-meta-new') {
            return self::isValidHash($value);
        }
        return false;
    }

    // These two fields can guard a one-time legacy recovery, but callers
    // must never write them through the generic ownership setters.
    private static function validateExpectedCustomKeyAndValue($key, $value)
    {
        if ($key === 'chk-state' || $key === 'chk-time') {
            $number = RuTrackerRpcValue::canonicalNonnegativeInteger($value);
            return $number !== null && $number > 0 && (string) $number === (string) $value;
        }
        return self::validateCustomKeyAndValue($key, $value);
    }

    private static function validateExpectedValues($expectedValues)
    {
        if (!is_array($expectedValues)) {
            return false;
        }
        foreach ($expectedValues as $k => $v) {
            if (in_array($k, ['state_changed', 'state_counter'], true)) {
                if (RuTrackerRpcValue::canonicalNonnegativeInteger($v) === null) {
                    return false;
                }
            } elseif (in_array($k, ['state', 'is_open', 'is_meta'], true)) {
                if ($v !== 0 && $v !== 1 && $v !== '0' && $v !== '1') {
                    return false;
                }
            } elseif ($k === 'local_id') {
                if (!is_string($v) || preg_match('/^[0-9A-F]{40}$/D', $v) !== 1) {
                    return false;
                }
            } else {
                return false;
            }
        }
        return true;
    }

    private static function buildCondition($expectedCustoms, $expectedValues)
    {
        if (!is_array($expectedCustoms) || !self::validateExpectedValues($expectedValues)) {
            return null;
        }
        $conditions = [];
        foreach ($expectedCustoms as $k => $v) {
            if (!self::validateExpectedCustomKeyAndValue($k, $v)) {
                return null;
            }
            // Every accepted value is deliberately comma/quote/backslash-free.
            // Keeping it raw inside cat= lets the whole condition atom be
            // quoted exactly once when it becomes an and= argument. Quoting
            // both levels produces invalid grammar such as cat="VALUE" inside
            // an already quoted atom.
            $conditions[] = 'equal=' . getCmd('d.get_custom=') . $k . ',cat=' . $v;
        }
        foreach ($expectedValues as $k => $v) {
            if ($k === 'local_id') {
                $conditions[] = self::localIdCondition($v);
                continue;
            }
            // Through the one canonical parser, not a second weaker cast.
            $intVal = RuTrackerRpcValue::canonicalNonnegativeInteger($v);
            if ($intVal === null || (in_array($k, ['state', 'is_open', 'is_meta'], true)
                && !in_array($intVal, [0, 1], true))) {
                return null;
            }
            if ($k === 'state') {
                $conditions[] = 'equal=' . getCmd('d.get_state=') . ',value=' . $intVal;
            } elseif ($k === 'is_open') {
                $conditions[] = 'equal=' . getCmd('d.is_open=') . ',value=' . $intVal;
            } elseif ($k === 'state_changed') {
                $conditions[] = 'equal=' . getCmd('d.get_state_changed=') . ',value=' . $intVal;
            } elseif ($k === 'state_counter') {
                $conditions[] = 'equal=' . getCmd('d.get_state_counter=') . ',value=' . $intVal;
            } elseif ($k === 'is_meta') {
                $conditions[] = 'equal=' . getCmd('d.is_meta=') . ',value=' . $intVal;
            }
        }
        if (count($conditions) === 0) {
            return null;
        }
        if (count($conditions) === 1) {
            return $conditions[0];
        }
        return 'and=' . implode(',', array_map(function ($condition) {
            return self::quoteRtorrentArgument($condition);
        }, $conditions));
    }

    private static function invalidArguments(&$detail)
    {
        $detail = ['kind' => 'invalid-arguments', 'summary' => 'invalid-arguments'];
        return self::UNKNOWN;
    }

    // Map known native/rTorrent faults to fixed diagnostic labels and collapse
    // everything else to code + length so raw daemon text never reaches logs.
    private static function classifyFault($rawFault, $code)
    {
        if (strpos($rawFault, self::FAULT_RR_ORIGINAL_CLAIM_CHECKER_MARKER) !== false) {
            return 'rr-original-claim';
        }
        if (strpos($rawFault, 'stop claim:') === 0) {
            return 'stop-claim';
        }
        if (HashFault::isMissing(null, $rawFault)) {
            return 'info-hash-not-found';
        }
        if ($rawFault === 'The download was erased by an earlier command.') {
            return 'download-erased';
        }
        if (preg_match('/^Command "[^"]+" does not exist\.$/D', $rawFault) === 1) {
            return 'unknown-command';
        }
        if ($rawFault === 'Exceeded max line length.') {
            return 'max-line-length';
        }
        if ($code === -507) {
            return 'rpc-unsafe-command';
        }
        return 'fault-unclassified code=' . ($code !== null ? (string) $code : 'unknown') . ' len=' . strlen($rawFault);
    }

    private static function classifyTransportFailure($transport)
    {
        return preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $transport) === 1
            ? $transport : 'transport-error';
    }

    private static function classifyRpcFailure($faultString)
    {
        if ($faultString === 'rpc-response-unavailable') {
            return 'rpc-response-unavailable';
        }
        if (strpos($faultString, 'Refused:') === 0) {
            return 'rpc-request-refused';
        }
        if (preg_match('/^rpc-[a-z0-9][a-z0-9-]{0,63}$/D', $faultString) === 1) {
            return $faultString;
        }
        return 'rpc-failed';
    }

    private static function executeBranch($hash, $condStr, $trueBody, $falseBody, $allowedReplies, &$detail = null)
    {
        $detail = null;
        if (!self::isValidHash($hash) || $condStr === null || !is_array($allowedReplies)) {
            return self::invalidArguments($detail);
        }
        $cmd = new rXMLRPCCommand('branch', [$hash, $condStr, $trueBody, $falseBody]);
        $req = new rXMLRPCRequest([$cmd]);
        $req->important = false;
        if (!$req->success() || $req->fault) {
            $transport = is_string($req->transportFailure) && $req->transportFailure !== ''
                ? $req->transportFailure : null;
            $rawFault = is_string($req->rawFaultString) && trim($req->rawFaultString) !== ''
                ? trim($req->rawFaultString) : null;
            $faultString = is_string($req->faultString) && trim($req->faultString) !== ''
                ? trim($req->faultString) : null;
            if ($transport !== null) {
                $detail = ['kind' => 'transport', 'summary' => self::classifyTransportFailure($transport)];
            } elseif ($req->fault && $rawFault !== null) {
                $faultCode = is_array($req->val) && isset($req->val[0])
                    ? RuTrackerRpcValue::canonicalSignedInt32($req->val[0]) : null;
                $detail = [
                    'kind' => 'fault',
                    'summary' => self::classifyFault($rawFault, $faultCode),
                ];
            } elseif ($faultString !== null) {
                $detail = ['kind' => 'rpc-failure', 'summary' => self::classifyRpcFailure($faultString)];
            } else {
                $detail = ['kind' => 'rpc-failure', 'summary' => 'rpc-failed'];
            }
            return self::UNKNOWN;
        }
        if (!is_array($req->val) || count($req->val) !== 1) {
            $detail = [
                'kind' => 'reply',
                'summary' => 'unexpected-value-count=' . (is_array($req->val) ? count($req->val) : gettype($req->val)),
            ];
            return self::UNKNOWN;
        }
        $sentinel = $req->val[0];
        if (!is_string($sentinel) || !array_key_exists($sentinel, $allowedReplies)) {
            $detail = [
                'kind' => 'reply',
                'summary' => is_string($sentinel)
                    ? 'unexpected-reply len=' . strlen($sentinel)
                    : 'unexpected-reply-type=' . gettype($sentinel),
            ];
            return self::UNKNOWN;
        }
        return $allowedReplies[$sentinel];
    }
}
