<?php

// RuTrackerRpcValue, the one canonical integer parser, for the backoff below.
require_once(__DIR__ . '/runstate.php');

// Shared JSON-backed persistence for rutracker_check's per-layer state files
// (announce.json, forumindex.json, ...). Each name resolves to
// <settings path>/rutracker_check/<name>.json. save() writes atomically
// (temp file + rename), following the precedent in
// plugins/trafic/update.php:37-54 and plugins/trafic/stat.php:49-64.
//
// load()+save() is a read-modify-write over the WHOLE document with no
// locking, which is fine for a read-only caller but unsafe for a
// read-modify-write one: three writers exist by design and overlap in time
// (the hourly update.php, its detached forumcrawl.php, and a detached
// batch_check.php per manual "check" click), so a caller that loads, does
// something slow (e.g. forumindex.php's fetchDump(), a 30s HTTP fetch), and
// only then saves can persist a snapshot that is already stale, silently
// erasing whatever a concurrent writer recorded in between. update() is the
// safe alternative for every such site: see its own docblock below.
class RuTrackerState
{
    // Test-only override for the storage directory, set through
    // strictSetPrivateStatic() in tests/plugins/rutracker_check/TestLib.php.
    private static $dir = null;

    // The SHARED settings path, not the calling profile's. What these
    // documents hold -- the per-host announce budget, the 403 cooldown, the
    // forum sweep cooldown -- exists to bound outbound traffic to a tracker,
    // and a tracker sees one installation however many ruTorrent profiles
    // drive it. Keeping them per-profile multiplied every one of those caps
    // by the number of profiles. Same path, and the same reasoning, as the
    // cycle lock below.
    //
    // makeDirectory() rather than mkdir(): it wraps the call in umask(0) so
    // the requested mode actually takes, and chmods a directory that already
    // exists. A plain mkdir under the usual umask 022 leaves the directory
    // 0755, and then the OTHER OS user of a split scheduler/web-server
    // install cannot create the lock or temp files inside it -- which is
    // exactly the failure the per-file chmod in replace() was added to
    // prevent, undone one level up.
    static private function dir()
    {
        $dir = self::$dir !== null ? self::$dir
            : FileUtil::getSettingsPathEx('') . '/rutracker_check';
        // makeDirectory() also chmods an existing path. An older release may
        // already have created it through umask 022 as 0755/0700, which keeps
        // the other OS user of a split scheduler/web-server install from
        // creating the lock and temporary files inside it.
        FileUtil::makeDirectory($dir);
        return $dir;
    }

    // A whole-cycle mutex, and a different thing from the per-document locks
    // below: those keep one JSON file internally consistent, this keeps two
    // cycles from doing the same outward-facing work twice. Overlapping passes
    // are not merely wasteful. Two of the safeguards that bound outbound
    // traffic cannot see their twin at all, because they are per-process
    // statics: forumindex.php's dump memo ($memo, "at most one dump fetch per
    // forum per cycle") and trackers/kinozal.php's cycle latch
    // ($cycleAbandoned, which stops a run asking again once a locked-out
    // loginmgr account or an unreachable host has been proven so -- documented
    // there as a per-process latch that saved 130 requests a cycle on the
    // live fleet). Two cycles silently
    // double each of those. The announce cap is NOT one of them -- announce.php
    // documents it as the durable per-host budget in announce.json, counted
    // across every process by design -- but a second cycle still spends that
    // one shared allowance on probes the first is already making, so a
    // window's confirmations are bought twice and half of them wasted. They
    // also share one loginmgr cookie jar: a failed request in one erases the
    // stored session for both, the other logs in again, and a tracker that
    // allows a single live session per account keeps knocking the pair out in
    // turn.
    //
    // Non-blocking on purpose: a cycle that cannot get in has nothing useful to
    // wait for, since the running one is already doing exactly its work. The
    // handle is returned for the caller to hold for the process lifetime; the
    // lock is released when the process exits and the descriptor closes, so a
    // cycle killed mid-run cannot wedge the next one.
    //
    // Returns the open handle when the lock is taken, false when another cycle
    // holds it, and true when no lock file could be created at all -- a guard
    // that cannot be built must not stop the cycle, since losing the guard is
    // better than losing every cycle.
    // Deliberately NOT inside the calling profile's own settings path. The
    // live system had two ruTorrent users -- an anonymous one and "torrent" --
    // driving the very same rTorrent. A lock under each one's profile gave
    // each cycle its own file, so neither could see the other and both cycles
    // ran, which is the whole reason the guard did nothing. What needs
    // protecting is the daemon and the trackers behind it, not a profile, so
    // the lock lives in dir() -- the SHARED location documented above, outside
    // every user's profile, and shared for exactly the same reason -- and is
    // keyed by how this ruTorrent reaches its rTorrent: a genuine multiuser
    // install with a daemon per user keeps a lock per daemon and never
    // serialises unrelated cycles.
    static public function daemonKey()
    {
        global $scgi_host, $scgi_port, $XMLRPCMountPoint;
        return md5((isset($scgi_host) ? $scgi_host : '')
            . ':' . (isset($scgi_port) ? $scgi_port : '')
            . ':' . (isset($XMLRPCMountPoint) ? $XMLRPCMountPoint : ''));
    }

    static private function cycleLockPath()
    {
        return self::dir() . '/cycle-' . substr(self::daemonKey(), 0, 8) . '.lock';
    }

    // Open (creating if needed) a lock file that BOTH OS users can take.
    // The umask is narrowed for the create itself so the file never exists
    // with a mode the other user cannot open, and the chmod afterwards repairs
    // a file an earlier version left too tight.
    static private function openShared($path)
    {
        global $profileMask;
        $mask = (isset($profileMask) ? $profileMask : 0777) & 0666;
        $previous = @umask(~$mask & 0777);
        $fp = @fopen($path, 'c');
        @umask($previous);
        if ($fp !== false) @chmod($path, $mask);
        return $fp;
    }

    static public function acquireCycleLock()
    {
        $path = self::cycleLockPath();
        // Whichever OS user gets here first creates the file; the guard is
        // worth nothing unless the other one can open it too, and this
        // function fails OPEN, so a permission problem here would silently let
        // both cycles run -- the exact thing the lock exists to stop.
        //
        // The mask is set for the CREATE rather than chmod'ed afterwards:
        // between fopen() and a later chmod the file exists with whatever the
        // process umask allowed, and the second user arriving inside that
        // window is turned away. The chmod stays as well, for a file an older
        // version already created too tightly.
        $fp = self::openShared($path);
        if ($fp === false) return true;
        if (!@flock($fp, LOCK_EX | LOCK_NB)) {
            @fclose($fp);
            return false;
        }
        return $fp;
    }

    /**
     * A short cross-process lock for one logical resource. Unlike the cycle
     * lock, this one blocks: feed and crawl write the same per-torrent forum
     * mapping, and the loser must re-read after the winner rather than make a
     * decision from a snapshot taken before it acquired the lock.
     *
     * The returned handle owns the lock until releaseScopedLock() is called.
     * false means no guard could be established, so callers must fail closed
     * and leave their durable obligation intact.
     */
    static public function acquireScopedLock($scope, $key)
    {
        $scope = preg_replace('/[^a-z0-9_-]+/i', '-', (string) $scope);
        $path = self::dir() . '/guard-' . trim($scope, '-') . '-'
            . substr(hash('sha256', (string) $key), 0, 16) . '.lock';
        $fp = self::openShared($path);
        if ($fp === false) return false;
        if (!@flock($fp, LOCK_EX)) {
            @fclose($fp);
            return false;
        }
        return $fp;
    }

    static public function releaseScopedLock($fp)
    {
        if (!is_resource($fp)) return;
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }

    /**
     * The stored document, and whether it could actually be READ.
     *
     * @param bool|null $readable out: false only when a document IS there and
     *   could not be read or parsed. An ABSENT document is a readable answer --
     *   "nothing has been stored yet" is a fact, not a failure -- and so is an
     *   empty one written by a previous save().
     *
     * The distinction exists because update() is a read-modify-write over the
     * whole document: handed an empty array for a document it merely failed to
     * read, it wrote back the mutator's single key and destroyed every other
     * one -- announce cooldowns, the crawl queue, the miss backoff, the
     * per-hash claims. Callers that only READ can keep ignoring the flag; the
     * safe direction for them is already "nothing cached, fetch again".
     */
    static public function load($name, &$readable = null)
    {
        $path = self::dir() . '/' . $name . '.json';
        $raw = @file_get_contents($path);
        if ($raw === false) {
            $readable = !@file_exists($path);
            return array();
        }
        $state = @json_decode($raw, true);
        // Every document this class writes is valid JSON produced by
        // json_encode, so bytes that do not decode are a truncated or
        // corrupted write, never a legitimate state.
        $readable = is_array($state);
        return is_array($state) ? $state : array();
    }

    // @return bool -- whether the document on disk now holds $state. Callers
    // that act on the strength of a write having landed must consult it.
    static public function save($name, $state)
    {
        return self::replace(self::dir(), $name, $state);
    }

    // Complete-file replacement, following the trafic precedent named in the
    // header: write a sibling temp file, rename it over the target, then open
    // the result up to the profile mask -- tempnam() creates 0600 files owned
    // by whichever OS user wrote first, and the scheduler's rTorrent user and
    // the web server's are routinely different, so without the chmod the
    // second user of the pair silently loses the document. The write is
    // skipped when json_encode() cannot represent the state: a stale document
    // beats a truncated one. This is also what keeps the lock-free load()
    // safe: a reader always sees a complete old or complete new document,
    // and a writer killed mid-write leaves the old one intact.
    //
    // @return bool -- true only once the rename has published the document.
    static private function replace($dir, $name, $state)
    {
        global $profileMask;
        $json = function_exists('json_encode') ? json_encode($state) : false;
        if (!is_string($json)) {
            self::reportWriteFailure($dir, $name, 'json-encode-failed');
            return false;
        }
        $tmp = @tempnam($dir, $name);
        // tempnam() may silently fall back to the system temp directory. A
        // cross-filesystem rename would lose the atomic publication guarantee.
        // Resolve the parents so a configured symlink to this store still works.
        if ($tmp === false || realpath(dirname($tmp)) !== realpath($dir)) {
            if ($tmp !== false) @unlink($tmp);
            self::reportWriteFailure($dir, $name, 'temp-create-failed');
            return false;
        }
        if (@file_put_contents($tmp, $json) !== strlen($json)) {
            @unlink($tmp);
            self::reportWriteFailure($dir, $name, 'temp-write-failed');
            return false;
        }
        // The mode is set on the TEMP file, before the rename publishes it.
        // Doing it afterwards left the live document at tempnam's 0600 for the
        // window in between, and a second OS user reading in that window gets
        // nothing -- which load() cannot tell apart from "no document at all".
        // A failure here still publishes: the data matters more than the mode,
        // and losing it would be the worse outcome. But it is no longer
        // silent.
        if (!@chmod($tmp, (isset($profileMask) ? $profileMask : 0777) & 0666)
            && class_exists('ruTrackerChecker'))
            ruTrackerChecker::logDebug('state: could not open ' . $name . '.json to the profile mask;'
                . ' another OS user may not be able to read it');
        if (!@rename($tmp, $dir . '/' . $name . '.json')) {
            @unlink($tmp);
            self::reportWriteFailure($dir, $name, 'rename-failed');
            return false;
        }
        return true;
    }

    // Removes a document (and its lock) outright -- for per-forum dumps
    // whose retention has lapsed, where an empty-but-present file would just
    // accumulate. Safe against a concurrent update(): its rename would
    // simply recreate the file, which is the fresher fact anyway.
    static public function drop($name)
    {
        $dir = self::dir();
        @unlink($dir . '/' . $name . '.json');
        @unlink($dir . '/' . $name . '.lock');
    }

    // Atomically promotes a staged document to the target name.
    static public function promote($stagedName, $targetName)
    {
        $dir = self::dir();
        $source = $dir . '/' . $stagedName . '.json';
        $target = $dir . '/' . $targetName . '.json';
        if (!is_file($source)) return false;
        $renamed = @rename($source, $target);
        if ($renamed) {
            global $profileMask;
            $mask = (isset($profileMask) ? $profileMask : 0777) & 0666;
            @chmod($target, $mask);
        }
        return $renamed;
    }

    // Per-process refusal dedupe. A cycle can reach the same bad document or
    // unavailable store once per host or forum; one line per document and
    // cause in that cycle stays visible without flooding the shared log.
    private static $reported = array();

    // A cycle may hit the same unavailable document for several hosts. Keep
    // one visible line for each document and closed failure cause per process.
    static private function reportWriteFailure($dir, $name, $reason)
    {
        if (!class_exists('ruTrackerChecker')) return;
        $path = $dir . '/' . $name . '.json';
        $key = $path . "\0" . $reason;
        if (isset(self::$reported[$key])) return;
        self::$reported[$key] = true;
        ruTrackerChecker::logUnrepairable('state: ' . $path . ' (' . $reason
            . '); write was not published');
    }

    // The one refusal in this class that CANNOT heal. Nothing here ever
    // rewrites a document it could not read -- that is the whole point of
    // update()'s fail-closed guard below, since rebuilding the document from
    // an empty array would erase every key the file held, and save(), the one
    // writer that does not read first, has a single production caller, which
    // gives it a freshly staged name (forumindex.php's dump staging) -- so
    // whatever reads that document stays frozen until somebody repairs or
    // removes the file.
    // That makes it the case AGENTS.md names: a refusal that is neither
    // self-healing nor visible is a silent permanent stall, so this one takes
    // the ungated channel and names the document and the consequence.
    // Deliberately NOT a self-heal: discarding an operator's state document is
    // how the evidence would disappear along with the fault.
    static private function reportUnreadable($dir, $name)
    {
        if (!class_exists('ruTrackerChecker')) return;
        $path = $dir . '/' . $name . '.json';
        if (isset(self::$reported[$path])) return;
        self::$reported[$path] = true;
        ruTrackerChecker::logUnrepairable('state: ' . $path . ' is present and does not decode as'
            . ' JSON, so every update to it is refused and nothing in this plugin will rewrite it;'
            . ' whatever that document holds -- the announce budget, the crawl queue, the forum'
            . ' index -- stays frozen until the file is repaired or removed by hand');
    }

    // Atomic read-modify-write: takes an exclusive lock on <name>.lock,
    // reads whatever is CURRENTLY in <name>.json on disk, applies
    // $mutator to it (a callable taking the current state array and
    // returning the new one), writes the result back, and releases the
    // lock. Because the read happens under the lock and after it is
    // acquired, $mutator's input is always the latest write from any other
    // caller of update(), never a snapshot obtained earlier -- unlike
    // load()+save(), no caller can persist something older than what is on
    // disk at write time.
    //
    // $mutator must stay quick: the lock is held for its entire duration,
    // and every other update() call for the same $name blocks on it.
    // In particular it must never wrap a slow operation like an HTTP fetch
    // -- callers with one (forumindex.php's fetchDump()) do the fetch
    // outside update() entirely and only reach for it to apply the result.
    //
    // @return bool -- whether the mutated state reached the disk. A caller
    // whose next step assumes the write landed (the announce budget spends a
    // slot this way) has to fail closed on false rather than carry on.
    // @param string|null $failure out: why it did not, when it did not --
    //   'unreadable' (the document is there and does not decode),
    //   'unwritable' (the mutator ran and the write did not land) or
    //   'unlockable' (no guard could be established). "It did not happen" is
    //   three facts, and only the first is permanent; reported as one boolean,
    //   the announce budget told an operator its slot "could not be written"
    //   for a document that could not be READ, which points at disk space
    //   rather than at the file that is actually wedging the layer.
    static public function update($name, $mutator, &$failure = null)
    {
        $failure = null;
        $dir = self::dir();
        // The lock lives BESIDE the document, never on it: the write below
        // replaces the document wholesale by rename, and a lock taken on the
        // replaced inode would let the next writer base its mutation on a
        // document the previous writer had already superseded. The lock file
        // itself is never renamed, so every update() for one $name contends
        // on the same inode; it is opened up to the profile mask for the
        // same cross-user reason replace() documents.
        $lock = $dir . '/' . $name . '.lock';
        $fp = self::openShared($lock);
        if ($fp === false) {
            $failure = 'unlockable';
            self::reportWriteFailure($dir, $name, 'lock-open-failed');
            return false;
        }

        try {
            if (!flock($fp, LOCK_EX)) {
                $failure = 'unlockable';
                self::reportWriteFailure($dir, $name, 'lock-acquire-failed');
                return false;
            }
            try {
                $readable = true;
                $current = self::load($name, $readable);
                // Fail closed. Rebuilding the document from an empty array is
                // indistinguishable from a legitimate first write, and it
                // silently discards everything the file held.
                if (!$readable) {
                    $failure = 'unreadable';
                    self::reportUnreadable($dir, $name);
                    return false;
                }
                $state = call_user_func($mutator, $current);
                $stored = self::replace($dir, $name, $state);
                if (!$stored) $failure = 'unwritable';
                return $stored;
            } finally {
                flock($fp, LOCK_UN);
            }
        } finally {
            fclose($fp);
        }
    }
}

/**
 * The scheduler's wait after createTorrent() aborted a replacement before the
 * predecessor erase because a LOCAL file operation was refused: the erasedata
 * cleanup plan or its admission. Seen 2026-10-11 on Docker Desktop 9p storage,
 * where the admission's rename probe logged rename-noreplace-error errno=1:
 * nothing a tracker can answer changes that refusal, yet every hourly cycle
 * re-ran layer 2 and the whole BEP-9 metadata fetch only to be refused again.
 *
 * One entry per daemon and predecessor hash in updatepass.json, {until, length}.
 * Local file-operation failures belong to that daemon, unlike shared tracker
 * budgets. Each refusal doubles the length from one hour to a one-day cap --
 * the shape of the announce 403 cooldown (announce.php recordOutcome()) -- and
 * a committed replacement clears it. Only RuTrackerUpdatePass::run() reads it,
 * so the manual check (batch_check.php -> ruTrackerChecker::run()) retries at
 * once.
 *
 * Self-healing: an entry that does not parse, or whose deadline lies further
 * ahead than the cap plus the scheduler's early-start grace, holds nothing,
 * so a damaged document can at worst restore the old every-cycle retry.
 * Every postpone(), and every clear() whose
 * lock-free read found this hash's entry, rewrites the whole map and keeps only
 * well-formed entries under well-formed daemon keys. That drops legacy
 * unscoped entries, which cannot name the daemon whose filesystem refused, and
 * every entry that lapsed more than a day ago, so the map of a daemon that no
 * longer runs empties and goes with it. Another daemon's entries inside that
 * day are kept: its own scheduler may still be honouring them.
 */
class RuTrackerReplacementBackoff
{
    const DOCUMENT = 'updatepass';
    const KEY = 'replacement_backoff';
    const FIRST_SECONDS = 3600;
    const CAP_SECONDS = 86400;
    const MAX_EARLY_SECONDS = 60;

    // The entries still part of a refusal streak at $now, keyed by upper-case
    // hash, as {until, length}; anything else in the stored map is left out.
    static private function currentEntries($stored, $now)
    {
        $current = array();
        if (!is_array($stored)) return $current;
        foreach ($stored as $hash => $entry) {
            $hash = strtoupper((string) $hash);
            if (!is_array($entry) || !preg_match('/^[0-9A-F]{40}$/D', $hash)) continue;
            $until = RuTrackerRpcValue::canonicalNonnegativeInteger($entry['until'] ?? null);
            $length = RuTrackerRpcValue::canonicalNonnegativeInteger($entry['length'] ?? null);
            if ($until === null || $length === null
                || $length < self::FIRST_SECONDS || $length > self::CAP_SECONDS
                // An early scheduled attempt counts from its upcoming slot,
                // including at the cap. A later deadline is clock drift or
                // a hand edit, rather than a value this writer can produce.
                || $until > $now + self::CAP_SECONDS + self::MAX_EARLY_SECONDS
                // Lapsed for longer than the cap: the refusals stopped, and
                // the next one starts a new streak.
                || $now - $until > self::CAP_SECONDS)
                continue;
            $current[$hash] = array('until' => $until, 'length' => $length);
        }
        return $current;
    }

    static private function currentDaemons($state, $now)
    {
        $current = array();
        $stored = $state[self::KEY] ?? null;
        if (!is_array($stored)) return $current;
        foreach ($stored as $daemon => $entries) {
            // Legacy hash keys cannot identify the daemon whose local
            // filesystem refused the operation. Drop them on the next write.
            if (!is_string($daemon) || preg_match('/^[0-9a-f]{32}$/D', $daemon) !== 1) continue;
            $entries = self::currentEntries($entries, $now);
            if (count($entries)) $current[$daemon] = $entries;
        }
        return $current;
    }

    // hash => deadline for every entry still in force. A lock-free read: the
    // scheduler takes it once per cycle and a stale answer costs one cycle.
    // A deadline at most $tolerance seconds ahead is already due: a cycle
    // that close before the slot belongs to it
    // (RuTrackerUpdatePass::replacementHoldTolerance()).
    static public function activeUntil($now, $tolerance = 0)
    {
        $active = array();
        $tolerance = max(0, (int) $tolerance);
        $state = RuTrackerState::load(self::DOCUMENT);
        foreach (self::currentEntries($state[self::KEY][RuTrackerState::daemonKey()] ?? null, $now) as $hash => $entry)
            if ($now + $tolerance < $entry['until']) $active[$hash] = $entry['until'];
        return $active;
    }

    // Record one more local refusal for $hash. Returns the new deadline, or
    // null when the store refused the write ($failure says why).
    static public function postpone($hash, $now, &$failure = null, $scheduledAt = null)
    {
        $hash = strtoupper((string) $hash);
        $daemon = RuTrackerState::daemonKey();
        $until = null;
        $stored = RuTrackerState::update(self::DOCUMENT, function ($state) use ($hash, $now, $daemon, $scheduledAt, &$until) {
            $daemons = self::currentDaemons($state, $now);
            $entries = $daemons[$daemon] ?? array();
            $length = isset($entries[$hash])
                ? min(self::CAP_SECONDS, $entries[$hash]['length'] * 2) : self::FIRST_SECONDS;
            // Scheduled attempts own an aligned slot. Counting slow metadata
            // work again would miss the intended next slot by a few seconds
            // and add a whole configured cycle to every backoff interval.
            $until = $scheduledAt === null ? $now + $length : max($now, $scheduledAt + $length);
            $entries[$hash] = array('until' => $until, 'length' => $length);
            $daemons[$daemon] = $entries;
            $state[self::KEY] = $daemons;
            return $state;
        }, $failure);
        return $stored ? $until : null;
    }

    // Forget $hash's backoff once its replacement has committed. Answers
    // whether an entry was there and its removal landed.
    static public function clear($hash, $now)
    {
        $hash = strtoupper((string) $hash);
        $daemon = RuTrackerState::daemonKey();
        // Read first: almost every commit has no entry, and must not pay a
        // locked rewrite of the scheduler's document for nothing.
        $stored = RuTrackerState::load(self::DOCUMENT)[self::KEY][$daemon] ?? null;
        if (!is_array($stored) || !array_key_exists($hash, $stored)) return false;
        $removed = false;
        $written = RuTrackerState::update(self::DOCUMENT, function ($state) use ($hash, $now, $daemon, &$removed) {
            // Another hash can prune this entry and its whole daemon map
            // between the cheap read above and acquisition of the lock.
            if (!isset($state[self::KEY][$daemon]) || !is_array($state[self::KEY][$daemon]))
                return $state;
            $removed = array_key_exists($hash, $state[self::KEY][$daemon]);
            $daemons = self::currentDaemons($state, $now);
            $entries = $daemons[$daemon] ?? array();
            unset($entries[$hash]);
            if (count($entries)) $daemons[$daemon] = $entries;
            else unset($daemons[$daemon]);
            if (count($daemons)) $state[self::KEY] = $daemons;
            else unset($state[self::KEY]);
            return $state;
        });
        return $written && $removed;
    }
}
