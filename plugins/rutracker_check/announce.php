<?php

// The settings directory RuTrackerState writes the announce budget into is
// resolved through FileUtil, which php/util.php's autoloader supplies. This
// file used to pick that up by accident -- its bencode decoder inherited from
// php/Torrent.php, which requires util.php -- and the decoder is gone, so the
// dependency is stated instead of inherited.
require_once(__DIR__ . '/../../php/util.php');
require_once(__DIR__ . '/../../php/urlhost.php');
require_once(__DIR__ . '/bencode.php');
require_once(__DIR__ . '/detector.php');
require_once(__DIR__ . '/state.php');
require_once(__DIR__ . '/runstate.php');

// Layer 2 of the post-API design: passkey-less announce confirmation.
// The probe identity MUST differ from rTorrent's own peer_id/port/key —
// event=stopped removes a peer record and trackers key peers by these.
class RuTrackerAnnounce
{
    public const PEER_PREFIX = '-RC0001-';

    // The User-Agent the probe announces with. NOT the browser agent
    // ruTrackerChecker::makeClient() otherwise sends.
    //
    // Measured live 2026-09-05 against bt4.t-ru.org/ann, one variable at a
    // time, same URL and the same passkey-less identity throughout:
    //
    //   Mozilla/5.0 ... Chrome/120   -> 403  (Cloudflare, server: cloudflare)
    //   no User-Agent at all         -> 403  (same)
    //   rtorrent/0.16.21/0.16.21     -> 200  d8:intervali3600e...5:peers6:...e
    //   qBittorrent/4.6.4            -> 200  (same)
    //   rtorrent                     -> 200  (same)
    //   rutorrent-rutracker_check    -> 200  (same)
    //
    // Cloudflare in front of the announce hosts refuses BROWSER agents --
    // reasonably, a browser has no business announcing -- and the shared
    // browser agent silently disabled this entire layer. Every probe in a
    // six-day log came back 403 on all four t-ru.org mirrors, ten out of ten,
    // while rTorrent's own announces to those same hosts succeeded (its
    // tracker rows showed success counters in the teens). With layer 2 always
    // inconclusive, $trackerConfirmed never became true and a removed topic
    // could never reach STE_DELETED at all.
    //
    // The last two rows are why this is a plain constant and not a version
    // derived from the daemon. There is no client whitelist to satisfy: a
    // token that names no known client at all is accepted, so the version
    // buys nothing. It would also have to come from rTorrentSettings, which
    // answers from the cached rtorrent.dat that only a browser-driven
    // get(true) refreshes -- see ruTrackerChecker::liveVersionLabel(), which
    // documents that it "can report the old version for days". Claiming a
    // release this daemon may not be running, from a source known to be
    // stale, in order to satisfy a check that does not look, is three costs
    // for no benefit.
    //
    // Self-identifying rather than impersonating a client, for the same
    // reason PEER_PREFIX above spells '-RC0001-' instead of copying a real
    // client's prefix: the probe is already fingerprintable by that peer id,
    // so a truthful agent gives away nothing further and lets the tracker's
    // operators see who is actually calling.
    //
    // The browser agent stays correct for the forum and the API, which is why
    // this is a per-call override and not a change to the shared default.
    public const PROBE_USER_AGENT = 'rutorrent-rutracker_check';

    // Measured live 2026-08-07: eight probes to bt4.t-ru.org/ann, this exact
    // probe identity (no passkey, event=stopped, numwant=0, left=0). Three
    // hashes rTorrent was announcing successfully came back with no failure
    // reason at all; three hashes independently known to be genuinely
    // re-uploaded (deregistered) came back with exactly this text. Anything
    // else -- a rate-limit notice, a ban, a malformed-request complaint --
    // has NOT been confirmed to mean "deregistered" and must stay
    // inconclusive; classify() accepts no other text.
    public const UNREGISTERED_FAILURE_REASON = 'Torrent not registered';

    // Floor for the announce cap's window (reserveProbe()/probeDecision()'s
    // $window, seconds), mirroring RuTrackerCheckImpl::MIN_DELETE_INTERVAL
    // (trackers/rutracker.php): conf.php documents $updateInterval = 0 as
    // "disable the scheduler", but a manual batch_check.php click still
    // computes the window as $updateInterval * 60 -- i.e. 0 -- and without a
    // floor every click would open and instantly close its own window,
    // buying a fresh cap each time. Floored at the smallest legitimate
    // non-zero scheduler interval (1 minute; see plugins/scheduler/conf.php's
    // own "1-6,10,12,15,20,30 or 60" minutes).
    public const MIN_WINDOW = 60;

    // The largest announce answer classify() will decode, and the source of
    // the decoder's byte and integer-digit ceilings (see BENCODE_LIMITS). The
    // decoder in bencode.php is iterative and bounds depth and token count
    // itself, so this caps transfer and decode cost rather than stack depth,
    // but the ceilings are derived from it and move with it.
    // Over a hundred times the size of any answer this probe asks for.
    public const MAX_ANNOUNCE_BODY = 8192;

    // THE budget rule, in one place. It takes an entry that has already been
    // read, so reserveProbe()'s locked read-modify-write judges the very state
    // it is about to write while the lock-free probeDecision() judges a plain
    // load() -- neither carries its own copy of the rule. They used to, and
    // the copies could disagree silently: the tests assert the budget almost
    // entirely through probeDecision(), which production does not call, so a
    // drift in reserveProbe() alone would have left every one of them green.
    // The per-cycle timeout pause is not part of this rule: both callers check
    // suppressedForCycle() before they read the budget.
    //
    // @return array(decision, windowStart, count) -- the window the answer was
    //         computed against, so a caller that takes the slot writes back
    //         that same window instead of re-deriving it.
    // conf.php promises out-of-range configuration is clamped where it is
    // read. These two had no upper bound at all.
    //
    // The cap is probes per window per announce host. RuTracker started
    // answering 403 after roughly forty announces when the design measured it
    // (design 2.6), and the shipped default of 10 is that measurement with a
    // 4x margin. A value above the measured limit does not buy more
    // confirmations, it buys the refusal the cooldown below exists to avoid.
    public const PROBE_CAP_MAX = 40;

    // Seconds between probes. With the cap at 10 a one-minute pause already
    // spends ten minutes of the hour on a single host, so past that the value
    // stops being a politeness setting and starts being a stalled cycle.
    public const PROBE_PAUSE_MAX = 60;

    // The announce schema reads ONE typed tree from the shared grammar
    // (bencode.php). The ceilings below are chosen so the grammar admits every
    // shape the 8192-byte body cap already admits, and nothing more: a token
    // costs at least two bytes ('le', 'de', '0:') and so does a level of
    // nesting, so 8192 bytes can spell at most 4096 of either, and an integer
    // may consume nearly the whole body. Four length digits are likewise the
    // most a string inside the cap can need -- a five-digit length is 10000
    // bytes the body does not have. Tightening any of these would quietly
    // narrow what counts as a decodable answer; loosening them would let the
    // body cap stop being the bound on decoding cost that it exists to be.
    public const BENCODE_LIMITS = [
        'max_bytes' => self::MAX_ANNOUNCE_BODY,
        'max_depth' => 4096,
        'max_tokens' => 4096,
        'max_integer_digits' => self::MAX_ANNOUNCE_BODY,
        'max_length_digits' => 4,
    ];

    private const TIMEOUT_STREAK_LIMIT = 2;
    private static $timeoutStreaks = [];

    public static function resetCycle()
    {
        self::$timeoutStreaks = [];
    }

    public static function configureProbe(Snoopy $client)
    {
        $client->onTransportOutcome = Closure::fromCallable([self::class, 'recordTransportOutcome']);
        $client->redirectAdmission = static function ($host) {
            return !self::suppressedForCycle($host);
        };
    }

    // The per-host announce budget -- a windowed probe count (window_start +
    // window_count) plus the 403 cooldown -- lives entirely in the
    // persisted 'announce' state (RuTrackerState, state.php), keyed one
    // entry per host. Persisting the count, not just the cooldown, is what
    // makes the cap hold across every process that probes: the hourly
    // update.php pass, its detached forumcrawl.php, and a fresh
    // batch_check.php per manual "check" click all share the same file, so
    // ten manual clicks share one window's budget instead of each buying
    // its own the way an in-memory-only counter used to.

    // Compatibility alias for callers of the former public helper.
    // Budget decisions use UrlHost directly.
    public static function hostKey($host)
    {
        return UrlHost::normalize($host);
    }

    // Floored at 0, not 1: zero is a meaningful setting here, the same way
    // $updateInterval = 0 means "disabled" -- judge() answers 'cap' for every
    // probe once the allowance is nothing, which is how layer 2 is switched off
    // per host without touching $rutrackerLayer2Enabled.
    public static function probeCap($configured)
    {
        return min(self::PROBE_CAP_MAX, max(0, (int) $configured));
    }

    public static function probePause($configured)
    {
        return min(self::PROBE_PAUSE_MAX, max(0, (int) $configured));
    }

    // Read-only: why this host may or may not be probed right now, WITHOUT
    // taking a slot. Production does not decide through this -- reserveProbe()
    // below does, because deciding and taking must be one locked write -- so
    // it exists for diagnostics and for the tests that have to ask the same
    // question repeatedly without spending the budget they are measuring.
    //
    // The $readable flag, not a bare load(). load() answers array() for two
    // different documents -- the one that is not there yet, and the one that
    // is there and will not decode -- and reading the second as the first
    // turned a whole corrupt announce.json into an unused allowance here:
    // entryFor() found no key for the host, read four ABSENT fields as zeros,
    // and judge() said 'allow'. reserveProbe() answers 'unstorable' for that
    // same document, so the two views of ONE rule disagreed exactly where the
    // rule matters. An unreadable document is a budget of zero, and it is the
    // permanent kind: nothing in this class rewrites a document it could not
    // read, so the refusal takes logCorruptBudget()'s ungated channel rather
    // than becoming a silent stall (AGENTS.md, "either self-healing or
    // visible").
    public static function probeDecision($host, $now, $cap, $window)
    {
        $host = UrlHost::normalize($host);
        if (self::suppressedForCycle($host)) {
            return 'timeout-streak';
        }
        $window = max((int) $window, self::MIN_WINDOW);
        $readable = true;
        $state = RuTrackerState::load('announce', $readable);
        $judged = self::judge($readable ? self::entryFor($state, $host) : null, $now, $cap, $window);
        if ($judged[0] === 'unstorable') {
            self::logCorruptBudget($host, 'no probe is authorised');
        }
        return $judged[0];
    }

    // Decide AND take the slot in one locked read-modify-write. probeDecision()
    // above only reads, and the request it authorises happens seconds later
    // (a paced sleep, then the announce itself), so two cycles asking at the
    // same moment both saw the last free slot and both spent it. Production
    // asks HERE, and the answer it returns is also what names the refusing
    // budget in trackers/rutracker.php's log line.
    //
    // @return 'allow' (slot taken), 'cap', 'cooldown', 'timeout-streak' (nothing taken), or
    //         'unstorable' (the slot could not be recorded -- see below)
    public static function reserveProbe($host, $now, $cap, $window)
    {
        $host = UrlHost::normalize($host);
        if (self::suppressedForCycle($host)) {
            return 'timeout-streak';
        }
        $window = max((int) $window, self::MIN_WINDOW);
        $decision = 'allow';
        $failure = null;
        $stored = RuTrackerState::update('announce', function ($state) use ($host, $now, $cap, $window, &$decision) {
            $entry = self::entryFor($state, $host);
            list($decision, $windowStart, $count) = self::judge($entry, $now, $cap, $window);
            if ($decision !== 'allow') {
                return $state;
            }

            $entry['window_start'] = $windowStart;
            $entry['window_count'] = $count + 1;
            $state[$host] = $entry;
            return $state;
        }, $failure);

        // A budget that cannot be stored is a budget of zero. The slot is
        // only spent once it is on disk; if the store refused -- an
        // unwritable settings directory, a full disk, a lock that could not
        // be opened -- then nothing is holding it, the next process reads the
        // same untouched allowance, and the cap stops capping exactly when
        // the machine is least healthy. So the refusal is the answer, not a
        // detail to be logged under an 'allow'.
        //
        // WHICH refusal it was is not a detail either. An announce.json that
        // will not decode never reaches the closure at all: update() takes the
        // lock, reads the document, sees it is unreadable and returns false
        // BEFORE calling the mutator (state.php), so judge() is never asked,
        // $decision is still the 'allow' it was initialised to above, and
        // $stored is the only thing that says anything went wrong. Read as a
        // failed write -- all a bare bool could ever say -- this line blamed
        // the disk for a file that could not be READ, which is the one cause a
        // disk fix cannot repair and the one that never heals on its own.
        // $failure names which it was. The ungated line naming the DOCUMENT
        // comes from update() itself (RuTrackerState::reportUnreadable()), so
        // this one stays on the debug channel and merely stops naming the
        // wrong thing.
        //
        // 'unlockable' shares the 'written' wording on purpose: like an
        // unwritable store it is a permissions or disk fault in the same
        // directory, it leaves nothing corrupt behind, and the next cycle
        // succeeds the moment the machine is fixed. Only 'unreadable' is the
        // permanent one, so only it gets its own word.
        if ($decision === 'allow' && !$stored) {
            if (class_exists('ruTrackerChecker')) {
                ruTrackerChecker::logDebug('announce: the budget for ' . $host . ' could not be '
                    . ($failure === 'unreadable' ? 'read' : 'written')
                    . ', so the slot is refused rather than spent unrecorded');
            }
            return 'unstorable';
        }
        // judge() refused an unreadable entry and the closure returned $state
        // untouched, so the corrupted record is still on disk as it was.
        if ($decision === 'unstorable') {
            self::logCorruptBudget($host, 'the slot is refused rather than taken against it');
        }
        return $decision;
    }

    // Gives back a slot reserveProbe() took for a request that never went
    // out. Without it a probe abandoned after the reservation silently
    // shrinks the window's budget.
    //
    // The second argument is the moment the slot was RESERVED, not "now".
    // window_start only ever moves forward, so a start later than the
    // reservation means a fresh window has opened in between and the slot
    // being handed back does not exist in the current count -- refunding it
    // there would give the new window an extra probe out of thin air.
    public static function releaseProbe($host, $reservedAt)
    {
        $host = UrlHost::normalize($host);
        RuTrackerState::update('announce', function ($state) use ($host, $reservedAt) {
            if (!isset($state[$host]) || !is_array($state[$host])) {
                return $state;
            }
            // Refunding into an entry nobody can read would overwrite the
            // corruption with a smaller number invented here, so it is not.
            $read = self::entryFor($state, $host);
            if ($read === null) {
                return $state;
            }
            if ($read['window_start'] > (int) $reservedAt) {
                return $state;
            }
            if ($read['window_count'] > 0) {
                $state[$host]['window_count'] = $read['window_count'] - 1;
            }
            return $state;
        });
    }

    // What the probe answered. The slot is already spent by reserveProbe();
    // this records only the durable 403 cooldown for the original probe host.
    //
    // The third argument is the HTTP status, not a "was it a 403" boolean.
    // Only a real 200 can reset the cooldown: a 429, a 5xx, or a transport
    // failure are not refusals worth doubling a cooldown for, but they are no
    // evidence the refusal has lifted either. Read as
    // successes they wiped cooldown_length, so the next genuine 403 started
    // the backoff over at one hour instead of continuing to double.
    public static function recordOutcome($host, $now, $status)
    {
        $host = UrlHost::normalize($host);
        $status = (int) $status;
        // Anything that is neither a refusal nor a served answer leaves the
        // host's record exactly as it was -- including untouched on disk.
        if ($status !== 403 && $status !== 200) {
            return;
        }
        RuTrackerState::update('announce', function ($state) use ($host, $now, $status) {
            // The 403 branch DOUBLES the stored backoff and the 200 branch
            // CLEARS it; both need the current one to be true. An entry that
            // will not read is left as it is, not restarted at one hour.
            $entry = self::entryFor($state, $host);
            if ($entry === null) {
                return $state;
            }
            $read = $entry;

            if ($status === 403) {
                $previous = $read['cooldown_length'];
                $length = min(86400, max(3600, $previous * 2));
                $entry['cooldown_until'] = $now + $length;
                $entry['cooldown_length'] = $length;
            } elseif ($now > $read['cooldown_until']) {
                // A success resets the doubling -- but only against a cooldown
                // that has already lapsed. One installed while this probe was
                // in flight belongs to a 403 the tracker answered LATER than
                // the request this success came from, and that is the fresher
                // fact about the host.
                $entry['cooldown_until'] = 0;
                $entry['cooldown_length'] = 0;
            }

            $state[$host] = $entry;
            return $state;
        });
    }

    public static function makePeerId()
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $tail = '';
        for ($i = 0; $i < 12; $i++) {
            $tail .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return self::PEER_PREFIX . $tail;
    }

    public static function buildUrl($announceUrl, $hash, $peerId, $port, $key)
    {
        if (!is_string($hash) || !preg_match('/^[0-9A-Fa-f]{40}$/', $hash)) {
            return null;
        }
        $parts = @parse_url((string) $announceUrl);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'], $parts['path'])) {
            return null;
        }
        // Having a scheme is not the same as having one this probe can be
        // spoken over. Snoopy's scheme switch (php/Snoopy.class.inc:283-318)
        // sends a request for the byte-exact literals 'http' and 'https' and
        // opens no socket for any other, so a hand-edited or magnet-sourced
        // row like 'udp://bt.t-ru.org:2710/announce' -- scheme, host and path
        // all present -- built a probe URL no request was ever made from,
        // while its caller spent a budget slot and then read the reply it
        // never got as an inconclusive answer about the topic. Answering null
        // puts such a row on the same never-ran path as a pathless one.
        if ($parts['scheme'] !== 'http' && $parts['scheme'] !== 'https') {
            return null;
        }

        // Rebuild scheme+host+path only: an existing query string (RuTracker
        // announce URLs carry ?pk=<passkey>) must never reach the probe.
        $base = $parts['scheme'] . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '') . $parts['path'];
        return $base . '?info_hash=' . rawurlencode(hex2bin($hash))
            . '&peer_id=' . rawurlencode($peerId)
            . '&port=' . (int) $port
            . '&uploaded=0&downloaded=0&left=0&compact=1&numwant=0'
            . '&event=stopped&key=' . rawurlencode($key);
    }

    public static function classify($status, $body)
    {
        if ((int) $status !== 200 || !is_string($body) || $body === '') {
            return 'uncertain';
        }

        // Bencode dictionaries start with 'd'. Reject any other top-level
        // type (lists, ints, raw strings) before decoding: an empty list
        // ('le') and an empty dictionary ('de') both mean "nothing here" to a
        // reader that has thrown the types away, and only the raw bytes -- or
        // the typed tree below -- can tell them apart.
        if ($body[0] !== 'd') {
            return 'uncertain';
        }
        // A legitimate announce reply to THIS probe is a few hundred bytes:
        // numwant=0 and compact=1 mean no peer list, so the answer is a
        // handful of integers or a failure reason. The cap is a bound on the
        // cost of decoding as much as on the transfer: the worst body it
        // admits is nothing but nesting, roughly one container per two bytes,
        // and 8 KiB admits at most ~4k of them -- a few megabytes of nodes,
        // which survives even the 8M memory_limit of a small install. The
        // previous 64 KiB allowed ~32k levels and did not. It is checked here
        // as well as inside the grammar so an oversized answer is refused
        // without being read at all.
        if (strlen($body) > self::MAX_ANNOUNCE_BODY) {
            return 'uncertain';
        }

        $root = RuTrackerBencode::decode($body, self::BENCODE_LIMITS);
        // One decode, one tree. This used to be two passes over the same
        // bytes -- a schema scanner and an inherited Torrent::decode() -- and
        // the pair had to agree about what "valid" meant to be worth anything.
        if ($root === false || $root['type'] !== 'dictionary' || empty($root['value'])) {
            return 'uncertain';
        }

        $reason = RuTrackerBencode::entry($root, 'failure reason');
        if ($reason !== null) {
            if ($reason['type'] !== 'string'
                || $reason['value'] !== self::UNREGISTERED_FAILURE_REASON) {
                return 'uncertain';
            }
            return 'unregistered';
        }

        return self::hasValidSuccessSchema($root) ? 'registered' : 'uncertain';
    }

    private static function suppressedForCycle($host)
    {
        return (self::$timeoutStreaks[$host] ?? 0) >= self::TIMEOUT_STREAK_LIMIT;
    }

    private static function recordTransportOutcome($host, $timedOut)
    {
        if (!RuTrackerDetector::isTrackerHost($host) || self::suppressedForCycle($host)) {
            return;
        }
        if (!$timedOut) {
            unset(self::$timeoutStreaks[$host]);
            return;
        }
        self::$timeoutStreaks[$host] = (self::$timeoutStreaks[$host] ?? 0) + 1;
        if (self::suppressedForCycle($host) && class_exists('ruTrackerChecker', false)) {
            ruTrackerChecker::logUnrepairable('announce: host=' . $host
                . ' reason=timeout-streak; layer 2 probes suspended for this cycle');
        }
    }

    // The host's four budget fields through the one canonical parser, or null
    // when the stored entry cannot be believed. An ABSENT field is the fresh
    // host, so zero is the reading rather than a guess; one that is present
    // but not canonical is corruption, and every direction the old casts
    // rounded it was dangerous -- "abc" a lapsed cooldown, "01" a smaller
    // counter, 1.5 a fresh window.
    private static function entryFor($state, $host)
    {
        // A host PRESENT whose value is not an entry is corruption, not
        // absence: read as four absent fields it became a fresh allowance and
        // the reservation overwrote the bytes nobody could read.
        // array_key_exists(), because a stored null is present too.
        if (!is_array($state) || (array_key_exists($host, $state) && !is_array($state[$host]))) {
            return null;
        }
        $entry = isset($state[$host]) ? $state[$host] : [];
        $read = [];
        foreach (['cooldown_until', 'window_start', 'window_count', 'cooldown_length'] as $f) {
            $v = array_key_exists($f, $entry) ? RuTrackerRpcValue::canonicalNonnegativeInteger($entry[$f]) : 0;
            if ($v === null) {
                return null;
            }
            $read[$f] = $v;
        }
        return $read;
    }

    // Ungated, and deliberately not the same channel as the write failure in
    // reserveProbe(). Nothing here ever rewrites an entry it could not
    // read -- the reservation returns the document untouched, releaseProbe()
    // and recordOutcome() both bail on this same null -- so the host is
    // refused every probe from now to the end of time and no cycle repairs
    // it. A budget that could not be WRITTEN is the opposite: an unwritable
    // settings directory or a full disk, nothing corrupt on disk, and the
    // very next cycle succeeds the moment the machine is fixed. That one
    // stays on the debug channel; this one cannot heal, so it has to be
    // visible. See ruTrackerChecker::logUnrepairable(). It names the document,
    // the key and the consequence because that is what AGENTS.md requires of a
    // refusal that can only be repaired by hand -- probeDecision() reaches this
    // for a whole unreadable announce.json and never calls update(), so
    // RuTrackerState::reportUnreadable()'s line naming the path is not
    // guaranteed to be there beside it.
    private static function logCorruptBudget($host, $what)
    {
        if (class_exists('ruTrackerChecker')) {
            ruTrackerChecker::logUnrepairable('announce: the stored budget for ' . $host
                . ' in announce.json is not readable, so ' . $what
                . ', and nothing will rewrite it');
        }
    }

    // Takes entryFor()'s already-canonical reading, and answers 'unstorable'
    // when that reading is null: a budget that cannot be READ is a budget of
    // zero, exactly as one that cannot be WRITTEN is.
    private static function judge($read, $now, $cap, $window)
    {
        if ($read === null) {
            return ['unstorable', 0, 0];
        }
        if ($now <= $read['cooldown_until']) {
            return ['cooldown', 0, 0];
        }

        $windowStart = $read['window_start'];
        $count = $read['window_count'];
        if ($windowStart === 0 || $now - $windowStart >= $window) {
            $windowStart = $now;
            $count = 0;
        }
        return [$count < $cap ? 'allow' : 'cap', $windowStart, $count];
    }

    // Duplicate keys no longer need checking here: the shared grammar rejects
    // a repeated raw key outright, so a node that reached this point is the
    // only one the answer spelled under that name.
    private static function isCanonicalNonnegativeInteger($node)
    {
        return is_array($node)
            && $node['type'] === 'integer'
            && preg_match('/^(?:0|[1-9][0-9]*)$/D', $node['value']) === 1;
    }

    private static function isValidPeerPort($node)
    {
        if (!is_array($node)
            || $node['type'] !== 'integer'
            || !preg_match('/^[1-9][0-9]*$/D', $node['value'])) {
            return false;
        }
        if (strlen($node['value']) > 5
            || (strlen($node['value']) === 5 && strcmp($node['value'], '65535') > 0)) {
            return false;
        }
        return true;
    }

    private static function hasValidPeers($node)
    {
        if (!is_array($node)) {
            return false;
        }
        // compact=1 asks for the packed form -- six bytes per peer -- but the
        // tracker is free to answer with the dictionary list instead, and an
        // EMPTY list is a valid answer to numwant=0. An empty dictionary is
        // not: that is a different type, which is why the grammar has to keep
        // 'le' and 'de' apart.
        if ($node['type'] === 'string') {
            return strlen($node['value']) % 6 === 0;
        }
        if ($node['type'] !== 'list') {
            return false;
        }

        foreach ($node['value'] as $peer) {
            if ($peer['type'] !== 'dictionary') {
                return false;
            }
            $ip = RuTrackerBencode::entry($peer, 'ip');
            if (!is_array($ip) || $ip['type'] !== 'string') {
                return false;
            }
            if (!self::isValidPeerPort(RuTrackerBencode::entry($peer, 'port'))) {
                return false;
            }
        }
        return true;
    }

    private static function hasValidSuccessSchema($root)
    {
        if (!self::isCanonicalNonnegativeInteger(RuTrackerBencode::entry($root, 'interval'))
            || !self::hasValidPeers(RuTrackerBencode::entry($root, 'peers'))) {
            return false;
        }

        foreach (['complete', 'incomplete', 'min interval'] as $counter) {
            $node = RuTrackerBencode::entry($root, $counter);
            if ($node !== null && !self::isCanonicalNonnegativeInteger($node)) {
                return false;
            }
        }
        return true;
    }
}
