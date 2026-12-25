<?php

if (!class_exists('JSON', false)) {
    require_once(__DIR__ . '/../../php/utility/json.php');
}

// ErasedataFilesystemOps::payloadDirectoryTrusted()/payloadFileTrusted() are
// the payload trust rule this file shares with every AutoTools file operation
// (Move, Copy, HardLink, SoftLink).
require_once __DIR__ . '/../erasedata/filesystem.php';

// The one writer of datadir's durable JSON documents: the job journal
// (movejob.php) and the payload move receipt (DataDirMoveIntent below). A
// staging file in the target directory, never in a fallback temporary
// directory, gets mode 0600 and is then linked onto a new name or renamed over
// the current one. Every step is checked, the mode included; a refusal is
// classified under the document's kind.
final class DataDirDocument
{
    public const MAX_BYTES = 16777216;
    // The historical staging prefixes; recovery reports a leftover one in the
    // journal as an unexpected entry.
    public const STAGING_PREFIX = ['job' => '.datadir-job-', 'receipt' => '.datadir-intent-'];

    public static function publish($path, $data, $exclusive, $kind)
    {
        $prefixes = self::STAGING_PREFIX;
        if (!isset($prefixes[$kind])) {
            throw new RuntimeException('document-kind-invalid');
        }
        $json = JSON::encodeBytes($data, JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || strlen($json) > self::MAX_BYTES) {
            throw new RuntimeException($kind . '-too-large');
        }
        $parent = @realpath(dirname($path));
        if ($parent === false || !is_dir($parent)) {
            throw new RuntimeException($kind . '-parent-unavailable');
        }
        // Never tempnam()'s fallback outside $parent: see erasedataStagingFile().
        $staging = erasedataStagingFile($parent, $prefixes[$kind]);
        if ($staging === false) {
            throw new RuntimeException($kind . '-staging-failed');
        }
        $published = @file_put_contents($staging, $json) === strlen($json) && @chmod($staging, 0600)
            && ($exclusive ? @link($staging, $path) : @rename($staging, $path));
        @unlink($staging);
        if (!$published) {
            throw new RuntimeException($kind . '-publish-failed');
        }
    }
}

// The witness hard links keep every original inode allocated across a worker
// crash, so a replacement at the destination cannot reuse its identity.
class DataDirMoveIntent
{
    public const MAX_FILES = 100000;
    private const IDENTITY = '/^[0-9]+:[0-9]+$/D';

    private $receipt;
    private $data;
    private $move;

    // The shared bounded settle of a just-renamed name; a test may install a
    // scripted subclass.
    private static $files = null;

    private function __construct($receipt, $data, $move)
    {
        $this->receipt = $receipt;
        $this->data = $data;
        $this->move = $move;
    }

    // The job journal's rule. A different UID must not be able to replace any
    // component of a journal path: the strict form of the shared rule, while
    // payload paths use its payload form.
    public static function trustedDirectory($path)
    {
        return ErasedataFilesystemOps::stateDirectoryTrusted($path);
    }

    // The request may name a new directory. Validate its existing ancestor
    // before detached worker launch; the worker rechecks the created root.
    public static function destinationReason($path)
    {
        if (!is_string($path) || $path === '' || $path[0] !== '/') {
            return 'destination-root-unavailable';
        }
        $ancestor = rtrim($path, '/') ?: '/';
        while (!is_dir($ancestor)) {
            if (self::statPath($ancestor) !== false || dirname($ancestor) === $ancestor) {
                return 'destination-root-unavailable';
            }
            $ancestor = dirname($ancestor);
        }
        $physical = @realpath($ancestor);
        if ($physical === false) {
            return 'destination-root-unavailable';
        }
        return self::payloadDirectory($physical) ? '' : 'destination-root-untrusted';
    }

    public static function prepare($receipt, $jobId, $hash, $sourceRoot, $destinationRoot, $files, $move = null)
    {
        if (!is_string($receipt) || $receipt === '' || !is_string($jobId)
            || preg_match('/^[0-9a-f]{32}$/D', $jobId) !== 1
            || !is_string($hash) || preg_match('/^[0-9A-Fa-f]{40}$/D', $hash) !== 1
            || !is_array($files) || count($files) > self::MAX_FILES) {
            throw new RuntimeException('invalid-intent');
        }
        if (!is_callable($move)) {
            throw new RuntimeException('move-unavailable');
        }
        $sourceRoot = @realpath($sourceRoot);
        if ($sourceRoot === false || !is_dir($sourceRoot)
            || !ErasedataManifestCodec::isValidAbsolutePath($destinationRoot)
            || $sourceRoot === $destinationRoot) {
            throw new RuntimeException('invalid-roots');
        }
        if (!self::payloadDirectory($sourceRoot)) {
            throw new RuntimeException('untrusted-directory');
        }

        $witness = $destinationRoot . '/.rutorrent-datadir-' . $jobId;
        $intent = new self($receipt, ['version' => 2, 'phase' => 'preparing', 'job' => $jobId,
            'hash' => strtoupper($hash), 'source' => $sourceRoot,
            'destination' => $destinationRoot, 'witness' => $witness, 'files' => []], $move);
        try {
            $intent->prepareFiles($files);
            if (self::statPath($witness) !== false) {
                throw new RuntimeException('occupied-witness');
            }
            DataDirDocument::publish($receipt, $intent->data, true, 'receipt');
        } catch (Throwable $error) {
            $intent->cleanParents();
            throw $error;
        }
        if (!@mkdir($witness, 0700)) {
            throw new RuntimeException('witness-create-failed');
        }
        foreach ($intent->data['files'] as $index => $entry) {
            $source = self::path($sourceRoot, $entry['path']);
            $link = $intent->witnessPath($index);
            if (!@link($source, $link)) {
                throw new RuntimeException('witness-link-failed');
            }
            $identity = self::identity($link);
            if ($identity === false || $identity === 'nonregular' || self::identity($source) !== $identity) {
                throw new RuntimeException('witness-source-changed');
            }
            $intent->data['files'][$index]['identity'] = $identity;
        }
        $intent->updatePhase('ready');
        return $intent;
    }

    public static function load($receipt, $move = null)
    {
        if (!is_string($receipt) || !is_file($receipt) || is_link($receipt)) {
            throw new RuntimeException('receipt-unavailable');
        }
        $json = @file_get_contents($receipt, false, null, 0, DataDirDocument::MAX_BYTES + 1);
        if (!is_string($json) || strlen($json) > DataDirDocument::MAX_BYTES) {
            throw new RuntimeException('receipt-unreadable');
        }
        $data = JSON::decodeBytes($json);
        $keys = ['version', 'phase', 'job', 'hash', 'source', 'destination', 'witness', 'files'];
        if (is_array($data) && array_key_exists('roots', $data)) {
            $keys[] = 'roots';
        }
        if (!is_array($data) || array_keys($data) !== $keys
            || $data['version'] !== 2 || !in_array($data['phase'], ['preparing', 'ready', 'aborting', 'finishing', 'terminal', 'ack-pending'], true)
            || !is_string($data['job']) || preg_match('/^[0-9a-f]{32}$/D', $data['job']) !== 1
            || !is_string($data['hash']) || preg_match('/^[0-9A-F]{40}$/D', $data['hash']) !== 1
            || !is_string($data['source']) || !ErasedataManifestCodec::isValidAbsolutePath($data['destination'])
            || !is_string($data['witness']) || !is_array($data['files'])
            || count($data['files']) > self::MAX_FILES) {
            throw new RuntimeException('receipt-corrupt');
        }
        if (array_key_exists('roots', $data)) {
            self::validateParents($data['roots'], $data['destination']);
        }
        $sourceRoot = @realpath($data['source']);
        if (($sourceRoot !== $data['source']
                && !($data['phase'] === 'ack-pending' && self::statPath($data['source']) === false))
            // A crash after removing a marked root can precede receipt retirement.
            || (@realpath($data['destination']) !== $data['destination']
                && !(isset($data['roots'][0]) && in_array($data['phase'], ['preparing', 'aborting'], true)
                    && self::statPath($data['destination']) === false))
            || $data['witness'] !== $data['destination'] . '/.rutorrent-datadir-' . $data['job']) {
            throw new RuntimeException('receipt-roots-changed');
        }
        $seen = [];
        foreach ($data['files'] as $entry) {
            if (!is_array($entry)
                || !in_array(array_keys($entry), [['path', 'identity'], ['path', 'identity', 'parents']], true)
                || !is_string($entry['identity'])
                || ($data['phase'] !== 'preparing'
                    && preg_match(self::IDENTITY, $entry['identity']) !== 1)) {
                throw new RuntimeException('receipt-corrupt');
            }
            self::path($data['source'], $entry['path']);
            if (array_key_exists('parents', $entry)) {
                self::validateParents($entry['parents'], $entry['path']);
            }
            if (isset($seen[$entry['path']])) {
                throw new RuntimeException('receipt-corrupt');
            }
            $seen[$entry['path']] = true;
        }
        return new self($receipt, $data, $move);
    }

    public function phase()
    {
        return $this->data['phase'];
    }

    // Only the job that journalled the reversal can select the other
    // direction. Callers never supply the roots to the transfer loop.
    public function advance($maxFiles = PHP_INT_MAX, ?array $rollbackJob = null)
    {
        if (!is_int($maxFiles) || $maxFiles < 0) {
            throw new RuntimeException('invalid-step-limit');
        }
        $sourceRoot = $this->data['source'];
        $destinationRoot = $this->data['destination'];
        if ($rollbackJob !== null) {
            if (!$this->matchesRollback($rollbackJob)) {
                return 'receipt-mismatch';
            }
            [$sourceRoot, $destinationRoot] = [$destinationRoot, $sourceRoot];
        } elseif ($this->data['phase'] !== 'ready' && $this->data['phase'] !== 'finishing') {
            return 'wrong-phase';
        }
        if (!self::payloadDirectory($sourceRoot) || !self::payloadDirectory($destinationRoot)) {
            return 'untrusted-directory';
        }
        $trusted = [];
        $moved = 0;
        foreach ($this->data['files'] as $index => $entry) {
            $source = self::path($sourceRoot, $entry['path']);
            $destination = self::path($destinationRoot, $entry['path']);
            $sourceParent = @realpath(dirname($source));
            $destinationParent = @realpath(dirname($destination));
            if ($sourceParent === false || !self::inside($sourceParent, $sourceRoot)) {
                return 'source-outside-root';
            }
            if (!isset($trusted[$sourceParent]) && !self::payloadDirectory($sourceParent)) {
                return 'untrusted-directory';
            }
            $trusted[$sourceParent] = true;
            if ($destinationParent === false || !self::inside($destinationParent, $destinationRoot)) {
                return 'destination-outside-root';
            }
            if (!isset($trusted[$destinationParent]) && !self::payloadDirectory($destinationParent)) {
                return 'untrusted-directory';
            }
            $trusted[$destinationParent] = true;
            $expected = $entry['identity'];
            if (self::identity($this->witnessPath($index)) !== $expected) {
                return 'missing-or-changed-witness';
            }
            if (!self::trustedFile($this->witnessPath($index))) {
                return 'untrusted-file';
            }
            $sourceIdentity = self::identity($source);
            $destinationIdentity = self::identity($destination);
            if ($destinationIdentity !== false && $destinationIdentity !== $expected) {
                return 'occupied-destination';
            }
            if ($sourceIdentity !== false && $sourceIdentity !== $expected) {
                return 'changed-source';
            }
            if (($sourceIdentity === $expected && !self::trustedFile($source))
                || ($destinationIdentity === $expected && !self::trustedFile($destination))) {
                return 'untrusted-file';
            }
            if ($sourceIdentity === false && $destinationIdentity === $expected) {
                continue;
            }
            if ($destinationIdentity === $expected) {
                return 'duplicate-owned-inode';
            }
            if ($moved >= $maxFiles) {
                return 'pending';
            }
            $renamed = false;
            if ($sourceIdentity === false) {
                $ok = @link($this->witnessPath($index), $destination);
            } else {
                if (!is_callable($this->move)) {
                    return 'move-unavailable';
                }
                $ok = call_user_func($this->move, $source, $destination);
                $renamed = (bool) $ok;
            }
            $sourceAfter = self::identity($source);
            // Read as missing, a destination renamed a moment ago would turn
            // a finished move into move-incomplete and hold the whole job.
            $destinationAfter = $renamed ? self::renamedIdentity($destination) : self::identity($destination);
            if ($sourceAfter === false && $destinationAfter === $expected) {
                $moved++;
                continue;
            }
            if ($destinationAfter !== false && $destinationAfter !== $expected) {
                return 'occupied-destination';
            }
            if ($sourceAfter !== false && $sourceAfter !== $expected) {
                return 'changed-source';
            }
            return $ok ? 'move-incomplete' : 'move-refused';
        }
        if ($rollbackJob !== null && !$this->proveUnmoved()) {
            return 'unconfirmed';
        }
        return 'complete';
    }

    public function markFinishing()
    {
        return $this->data['phase'] === 'ready' && $this->advance(0) === 'complete'
            ? $this->updatePhase('finishing') : false;
    }

    // Caller must first confirm a job-matched durable daemon DONE outcome.
    public function markTerminal()
    {
        return $this->data['phase'] === 'finishing' && $this->advance(0) === 'complete'
            ? $this->updatePhase('terminal') : false;
    }

    // Preparing has no payload move. Ready may be cancelled only while every
    // original inode is still at source and every destination is absent.
    public function abortPreparation()
    {
        if ($this->data['phase'] !== 'preparing' || !$this->cleanWitness(false)) {
            return false;
        }
        return @unlink($this->receipt);
    }

    // Publish the proof before deleting any witness. Recovery may then finish
    // cleanup without mistaking its own missing links for unknown payload.
    public function beginAbortUnmoved()
    {
        if ($this->data['phase'] === 'aborting') {
            return true;
        }
        return $this->data['phase'] === 'ready' && $this->proveUnmoved();
    }

    public function abortUnmoved()
    {
        if ($this->data['phase'] === 'preparing') {
            return $this->abortPreparation();
        }
        if (!$this->beginAbortUnmoved()) {
            return false;
        }
        return $this->cleanWitness(true) && @unlink($this->receipt);
    }

    // Keep the receipt discoverable after witness cleanup until daemon ACK.
    public function markAckPending()
    {
        if ($this->data['phase'] === 'ack-pending') {
            return self::statPath($this->data['witness']) === false;
        }
        return $this->data['phase'] === 'terminal' && $this->cleanWitness(true)
            ? $this->updatePhase('ack-pending') : false;
    }

    // Caller invokes this only after the daemon has ACKed this job's DONE.
    public function retire()
    {
        if ($this->data['phase'] !== 'ack-pending'
            || self::statPath($this->data['witness']) !== false) {
            return false;
        }
        return @unlink($this->receipt);
    }

    private function prepareFiles($files)
    {
        $sourceRoot = $this->data['source'];
        $destinationRoot = $this->data['destination'];
        // Cache absolute paths for the walk and dev:ino for aliases of a
        // marked directory. A second record could retire its marker too early.
        $checked = [];
        $this->createParents($destinationRoot, $this->data, 'roots', $checked);
        if (@realpath($destinationRoot) !== $destinationRoot) {
            throw new RuntimeException('destination-root-changed');
        }
        if (!self::payloadDirectory($destinationRoot)) {
            throw new RuntimeException('untrusted-directory');
        }
        $seen = [];
        $mounts = self::mounts();
        $trusted = [];
        foreach ($files as $relative) {
            $source = self::path($sourceRoot, $relative);
            $destination = self::path($destinationRoot, $relative);
            if (isset($seen[$relative])) {
                throw new RuntimeException('duplicate-file-path');
            }
            $seen[$relative] = true;
            $sourceParent = @realpath(dirname($source));
            if ($sourceParent === false) {
                throw new RuntimeException('source-parent-unavailable');
            }
            if (!self::inside($sourceParent, $sourceRoot)) {
                throw new RuntimeException('source-outside-root');
            }
            if (!isset($trusted[$sourceParent]) && !self::payloadDirectory($sourceParent)) {
                throw new RuntimeException('untrusted-directory');
            }
            $trusted[$sourceParent] = true;
            $sourceIdentity = self::identity($source);
            if ($sourceIdentity === false || $sourceIdentity === 'nonregular') {
                throw new RuntimeException('missing-or-nonregular-source');
            }
            if (!self::trustedFile($source)) {
                throw new RuntimeException('untrusted-file');
            }
            $index = count($this->data['files']);
            $this->data['files'][] = ['path' => $relative, 'identity' => ''];
            $parent = dirname($destination);
            $this->createParents($parent, $this->data['files'][$index], 'parents', $checked);
            $destinationParent = @realpath($parent);
            if ($destinationParent === false || !self::inside($destinationParent, $destinationRoot)) {
                throw new RuntimeException('destination-outside-root');
            }
            if (!isset($trusted[$destinationParent]) && !self::payloadDirectory($destinationParent)) {
                throw new RuntimeException('untrusted-directory');
            }
            $trusted[$destinationParent] = true;
            if (self::identity($destination) !== false) {
                throw new RuntimeException('occupied-destination');
            }
            $sourceStat = @stat($sourceParent);
            $destinationStat = @stat($destinationParent);
            if ($sourceStat === false || $destinationStat === false) {
                throw new RuntimeException('unreadable-parent');
            }
            if ($sourceStat['dev'] !== $destinationStat['dev']
                || self::mountId($sourceParent . '/' . basename($source), $mounts)
                    !== self::mountId($destinationParent, $mounts)) {
                throw new RuntimeException('cross-filesystem');
            }
        }
    }

    private function matchesRollback($job)
    {
        if ($job['phase'] !== 'rollback-pending'
            || $this->data['job'] !== $job['job'] || $this->data['hash'] !== $job['hash']
            || $this->data['source'] !== @realpath($job['source'])
            || $this->data['destination'] !== $job['destination']
            || count($this->data['files']) !== count($job['files'])
            || !in_array($this->data['phase'], ['finishing', 'aborting'], true)) {
            return false;
        }
        foreach ($this->data['files'] as $index => $entry) {
            if (($job['files'][$index] ?? null) !== $entry['path']) {
                return false;
            }
        }
        return true;
    }

    private function proveUnmoved()
    {
        foreach ($this->data['files'] as $index => $entry) {
            $source = self::path($this->data['source'], $entry['path']);
            $destination = self::path($this->data['destination'], $entry['path']);
            if (self::identity($this->witnessPath($index)) !== $entry['identity']
                || self::identity($source) !== $entry['identity']
                || self::identity($destination) !== false) {
                return false;
            }
        }
        return $this->updatePhase('aborting');
    }

    private static function validateParents($parents, $path)
    {
        if (!is_array($parents) || array_values($parents) !== $parents
            || count($parents) > substr_count($path, '/')) {
            throw new RuntimeException('receipt-corrupt');
        }
        foreach ($parents as $identity) {
            if ($identity !== null && (!is_string($identity) || preg_match(self::IDENTITY, $identity) !== 1)) {
                throw new RuntimeException('receipt-corrupt');
            }
        }
    }

    private function markerName($key)
    {
        // At the destination itself the unsuffixed name holds the witness links.
        return '/' . basename($this->data['witness']) . ($key === 'roots' ? '.root' : '');
    }

    // Bind each marked suffix once, nearest directory first. A restarted
    // preparation can find this job's markers before it has a receipt.
    private function createParents($parent, &$entry, $key, &$checked)
    {
        $root = $key === 'roots' ? '/' : $this->data['destination'];
        if ($parent === $root || isset($checked[$parent])) {
            return;
        }
        $missing = [];
        while ($parent !== $root && !is_dir($parent)) {
            $missing[] = $parent;
            $parent = dirname($parent);
        }
        $physical = @realpath($parent);
        if ($key === 'roots' && $physical !== $parent) {
            throw new RuntimeException('destination-root-changed');
        }
        if ($physical === false || ($key === 'parents' && !self::inside($physical, $root))) {
            throw new RuntimeException('destination-outside-root');
        }
        if (!self::payloadDirectory($physical)) {
            throw new RuntimeException('untrusted-directory');
        }
        $depth = count($missing);
        $parents = array_fill(0, $depth, null);
        $marker = $this->markerName($key);
        while ($parent !== $root && !isset($checked[$parent])) {
            $checked[$parent] = true;
            $stat = self::statPath($parent . $marker);
            if ($stat !== false && ($stat['mode'] & 0170000) === 0040000) {
                $identity = self::identity($parent, 0040000);
                if ($identity !== false && $identity !== 'nonregular' && !isset($checked[$identity])) {
                    $checked[$identity] = true;
                    // A cut between mkdir and marking can leave a gap.
                    $parents = array_pad($parents, $depth, null);
                    $parents[] = $identity;
                }
            }
            $depth++;
            $parent = dirname($parent);
        }
        if (!$parents) {
            return;
        }
        $entry[$key] = $parents;
        $failure = $key === 'roots' ? 'destination-root-unavailable' : 'destination-parent-unavailable';
        foreach (array_reverse($missing, true) as $index => $path) {
            $physical = rtrim($physical, '/') . '/' . basename($path);
            if (!self::files()->makeDirectory($physical, 0755)) {
                throw new RuntimeException($failure);
            }
            $identity = self::identity($physical, 0040000);
            if ($identity === false || $identity === 'nonregular') {
                throw new RuntimeException($failure);
            }
            // An empty replacement can reuse a directory inode immediately.
            // A failed marker leaves no permission to remove this parent.
            if ($this->parentMarker($physical, $identity, $marker, true)) {
                $entry[$key][$index] = $identity;
                $checked[$identity] = true;
            }
            $checked[$path] = true;
        }
    }

    private function cleanParents()
    {
        // Later files may have created children of the first file's parents.
        $root = $this->data['destination'];
        foreach (array_reverse($this->data['files']) as $entry) {
            if (isset($entry['parents'])) {
                $this->cleanSuffix(dirname($root . '/' . $entry['path']), $entry['parents'], 'parents');
            }
        }
        $this->cleanSuffix($root, $this->data['roots'] ?? [], 'roots');
    }

    private function cleanSuffix($path, $parents, $key)
    {
        $root = $this->data['destination'];
        foreach ($parents as $identity) {
            $physical = @realpath($path);
            if ($identity !== null && $physical !== false
                && ($key === 'roots' ? $physical === $path && $physical !== '/'
                    : $physical !== $root && self::inside($physical, $root))
                && self::payloadDirectory($physical)) {
                $this->parentMarker($physical, $identity, $this->markerName($key), false);
            }
            $path = dirname($path);
        }
    }

    // Pin one directory across the marker operation. Only rmdir decides
    // emptiness, and a failed cleanup must not hold the daemon claim.
    private function parentMarker($directory, $identity, $marker, $create)
    {
        $files = self::files();
        [$dev, $ino] = explode(':', $identity);
        $reference = $files->openDirectoryReference($directory, ['dev' => $dev, 'ino' => $ino]);
        if ($reference === false) {
            return false;
        }
        try {
            $marker = $reference['path'] . $marker;
            if ($create) {
                return $files->makeDirectory($marker, 0700);
            }
            if ($files->removeDirectory($marker) && $this->data['phase'] !== 'terminal'
                && self::identity($directory, 0040000) === $identity) {
                return $files->removeDirectory($directory);
            }
            return false;
        } finally {
            $files->closeDirectoryReference($reference);
        }
    }

    private static function statPath($path)
    {
        clearstatcache(true, $path);
        return @lstat($path);
    }

    private static function identity($path, $type = 0100000)
    {
        $stat = self::statPath($path);
        if ($stat === false) {
            return false;
        }
        if (($stat['mode'] & 0170000) !== $type) {
            return 'nonregular';
        }
        return (string) $stat['dev'] . ':' . (string) $stat['ino'];
    }

    private static function files()
    {
        if (self::$files === null) {
            self::$files = new ErasedataFilesystemOps();
        }
        return self::$files;
    }

    // identity() of a name the move callable has just renamed into place. On
    // drvfs over 9p (cache=0x5, the owner's Docker Desktop volumes) lstat of a
    // new name once answered ENOENT right after a successful rename. Only that
    // negative answer is asked again, within the shared bound; the first
    // present answer is classified as identity() does and compared exactly.
    private static function renamedIdentity($path)
    {
        $entry = self::files()->renamedEntryIdentity($path);
        if ($entry === false) {
            return false;
        }
        if (($entry['mode'] & 0170000) !== 0100000) {
            return 'nonregular';
        }
        return (string) $entry['dev'] . ':' . (string) $entry['ino'];
    }

    private static function inside($path, $root)
    {
        return $path === $root || strpos($path, $root . '/') === 0;
    }

    private static function path($root, $relative)
    {
        if (!is_string($relative) || $relative === '' || $relative[0] === '/'
            || strpos($relative, "\0") !== false || strlen($relative) > 4096) {
            throw new RuntimeException('invalid-file-path');
        }
        foreach (explode('/', $relative) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new RuntimeException('invalid-file-path');
            }
        }
        return $root . '/' . $relative;
    }

    private static function trustedFile($path)
    {
        return ErasedataFilesystemOps::payloadFileTrusted($path);
    }

    private static function payloadDirectory($path)
    {
        return ErasedataFilesystemOps::payloadDirectoryTrusted($path);
    }

    private static function mounts()
    {
        $lines = @file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES);
        if (!is_array($lines) || count($lines) > 20000) {
            throw new RuntimeException('mount-identity-unavailable');
        }
        $mounts = [];
        foreach ($lines as $line) {
            $fields = explode(' ', $line);
            if (count($fields) < 5 || !ctype_digit($fields[0])) {
                throw new RuntimeException('mount-identity-unavailable');
            }
            $path = strtr($fields[4], ['\\040' => ' ', '\\011' => "\t",
                '\\012' => "\n", '\\134' => '\\']);
            $mounts[] = [$path, $fields[0]];
        }
        return $mounts;
    }

    private static function mountId($path, $mounts)
    {
        $best = -1;
        $id = false;
        foreach ($mounts as $mount) {
            $prefix = rtrim($mount[0], '/') . '/';
            if ($path === $mount[0] || strpos($path, $prefix) === 0) {
                $length = strlen($mount[0]);
                if ($length > $best) {
                    $best = $length;
                    $id = $mount[1];
                }
            }
        }
        return $id;
    }

    private function updatePhase($phase)
    {
        $next = $this->data;
        $next['phase'] = $phase;
        DataDirDocument::publish($this->receipt, $next, false, 'receipt');
        $this->data = $next;
        return true;
    }

    private function witnessPath($index)
    {
        return $this->data['witness'] . '/' . $index;
    }

    private function cleanWitness($checkIdentity)
    {
        if (!$this->removeWitnessLinks($checkIdentity)) {
            return false;
        }
        $this->cleanParents();
        return true;
    }

    private function removeWitnessLinks($checkIdentity)
    {
        $witness = $this->data['witness'];
        $directory = self::statPath($witness);
        if ($directory === false) {
            return true;
        }
        if (($directory['mode'] & 0170000) !== 0040000
            || @realpath($witness) !== $witness) {
            return false;
        }
        $entries = @scandir($witness);
        if (!is_array($entries)) {
            return false;
        }
        foreach (array_diff($entries, ['.', '..']) as $name) {
            if (!ctype_digit($name) || (string) (int) $name !== $name
                || !isset($this->data['files'][(int) $name])) {
                return false;
            }
            $path = $witness . '/' . $name;
            $identity = self::identity($path);
            if ($identity === false || $identity === 'nonregular'
                || ($checkIdentity && $identity !== $this->data['files'][(int) $name]['identity'])) {
                return false;
            }
            if (!@unlink($path)) {
                return false;
            }
        }
        return @rmdir($witness);
    }
}
