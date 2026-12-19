<?php

if (!class_exists('JSON', false)) {
    require_once(__DIR__ . '/../../php/utility/json.php');
}

// Importable erasedata collector service. Requiring this file only defines
// symbols: it performs no RPC, no filesystem mutation, no scheduler lock and no
// log line. plugins/erasedata/update.php owns the runtime entry point.
require_once(dirname(__FILE__) . "/filesystem.php");
require_once(dirname(__FILE__) . "/manifest.php");
require_once(dirname(__FILE__) . "/removewithdata.php");

if (!function_exists('eLog')) {
    function eLog($str)
    {
        global $erasedebug_enabled;
        if ($erasedebug_enabled) {
            FileUtil::toLog("erasedata: " . $str);
        }
    }
}
function sortByLevel($a, $b)
{
    return(strrpos($b, "/") - strrpos($a, "/"));
}

function erasedataSamePathIdentity($expected, $current)
{
    return(erasedataSameFilesystemEntry($expected, $current)
        && $expected['path'] === $current['path']);
}

function erasedataDirectoryReservationPrefix($path, $reservationKey, $logicalPath = null)
{
    if ($logicalPath === null) {
        $logicalPath = $path;
    }
    return(dirname($path) . '/.erasedata-rmdir-' . hash(
        'sha256',
        $reservationKey . "\0" . $logicalPath,
    ) . '-');
}

function erasedataLogicalReservationPath($reservation, $logicalPath)
{
    return(dirname($logicalPath) . '/' . basename($reservation));
}

function erasedataDirectoryReservationPath(
    $path,
    $reservationKey,
    $identity,
    $logicalPath = null
) {
    $token = erasedataPrivateToken();
    if ($token === false) {
        return(false);
    }
    return(erasedataDirectoryReservationPrefix($path, $reservationKey, $logicalPath)
        . $identity['lstat']['dev'] . '-' . $identity['lstat']['ino'] . '-' . $token);
}

function erasedataReservationDataPath($reservation)
{
    return($reservation . '/directory');
}

function erasedataDirectoryReservations(
    $path,
    $reservationKey,
    ErasedataFilesystemOps $filesystem,
    $logicalPath = null
) {
    $directory = dirname($path);
    if (!is_dir($directory)) {
        return([]);
    }
    $entries = $filesystem->scanDirectory($directory);
    if ($entries === false) {
        return(false);
    }
    $prefix = basename(erasedataDirectoryReservationPrefix(
        $path,
        $reservationKey,
        $logicalPath,
    ));
    $ret = [];
    foreach ($entries as $entry) {
        if (strpos($entry, $prefix) === 0
            && preg_match(
                '/^[0-9]+-[0-9]+-[a-f0-9]{32}$/D',
                substr($entry, strlen($prefix)),
            )) {
            $root = $directory . '/' . $entry;
            if (!erasedataPrivateMarkerIsValid($root, $reservationKey)) {
                if (erasedataDiscardUninitializedRoot($root, $reservationKey, $filesystem)) {
                    continue;
                }
                FileUtil::toLog('erasedata: private root retained: unsigned or changed ' . basename($root));
                return(false);
            }
            $ret[] = $root;
        }
    }
    return($ret);
}

function erasedataReservationEncodedIdentity(
    $reserved,
    $path,
    $reservationKey,
    $logicalPath = null
) {
    $prefix = erasedataDirectoryReservationPrefix(
        $path,
        $reservationKey,
        $logicalPath,
    );
    if (strpos($reserved, $prefix) !== 0) {
        return(false);
    }
    $suffix = substr($reserved, strlen($prefix));
    if (!preg_match('/^([0-9]+)-([0-9]+)-[a-f0-9]{32}$/D', $suffix, $matches)
        || is_link($reserved) || !is_dir($reserved)) {
        return(false);
    }
    return(['device' => $matches[1], 'inode' => $matches[2]]);
}

function erasedataReservationHasEncodedIdentity(
    $reserved,
    $path,
    $reservationKey,
    $logicalPath = null
) {
    $encoded = erasedataReservationEncodedIdentity(
        $reserved,
        $path,
        $reservationKey,
        $logicalPath,
    );
    if ($encoded === false || !erasedataPrivateMarkerIsValid($reserved, $reservationKey)) {
        return(false);
    }
    $data = erasedataReservationDataPath($reserved);
    $identity = erasedataPathIdentity($data);
    return(is_array($identity) && !empty($identity['exists']) && !is_link($data)
        && is_dir($data)
        && (string) $identity['lstat']['dev'] === $encoded['device']
        && (string) $identity['lstat']['ino'] === $encoded['inode']
        && $identity['lstat']['dev'] === $identity['stat']['dev']
        && $identity['lstat']['ino'] === $identity['stat']['ino']);
}

// The reservation shell of one checked directory. Only the encoded identity is
// verified here; the allowlist, the marker and the removal itself belong to the
// container owner.
function erasedataRemoveReservationContainer(
    $reserved,
    $path,
    $reservationKey,
    ErasedataFilesystemOps $filesystem,
    $logicalPath = null
) {
    if (erasedataReservationEncodedIdentity(
        $reserved,
        $path,
        $reservationKey,
        $logicalPath,
    ) === false
        || !erasedataPrivateMarkerIsValid($reserved, $reservationKey)) {
        return(false);
    }
    return(!erasedataPathExists($reserved)
        || $filesystem->removePrivateContainer($reserved, ['.', '..',
            basename(erasedataPrivateMarkerPath($reserved))]));
}

// The shell survives a PHP process crash, so a missing private directory needs
// an operation phase. An inode number cannot distinguish a restored parent from
// a new directory after rmdir. These flags do not claim power-loss durability:
// PHP 7.4 has no portable directory fsync for their new directory entries.
function erasedataCleanupPhasePath($reservation, $phase)
{
    return($reservation . '/.cleanup-' . $phase . '-intent');
}

function erasedataCleanupPhaseState($reservation)
{
    $present = [];
    foreach (['delete', 'restore'] as $phase) {
        $path = erasedataCleanupPhasePath($reservation, $phase);
        if (!erasedataPathExists($path)) {
            continue;
        }
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0100000
            || $stat['size'] !== 0) {
            return(false);
        }
        $present[$phase] = true;
    }
    // A failed rmdir can be followed by restore. Its later intent wins.
    if (isset($present['restore'])) {
        return('restore');
    }
    if (isset($present['delete'])) {
        return('delete');
    }
    return(null);
}

function erasedataCleanupMarkPhase($reservation, $phase)
{
    if ($phase !== 'delete' && $phase !== 'restore') {
        return(false);
    }
    $path = erasedataCleanupPhasePath($reservation, $phase);
    if (erasedataPathExists($path)) {
        return(erasedataCleanupPhaseState($reservation) !== false);
    }
    $handle = @fopen($path, 'x');
    if ($handle === false) {
        return(false);
    }
    $closed = @fclose($handle);
    @chmod($path, 0600);
    return($closed && erasedataCleanupPhaseState($reservation) !== false);
}

function erasedataCleanupRemoveReservationContainer(
    $reservation,
    $path,
    $reservationKey,
    ErasedataFilesystemOps $filesystem
) {
    if (erasedataCleanupPhaseState($reservation) === false) {
        return(false);
    }
    // Delete first: a crash with only restore-intent remaining stays safe.
    foreach (['delete', 'restore'] as $phase) {
        $flag = erasedataCleanupPhasePath($reservation, $phase);
        if (erasedataPathExists($flag)
            && (!$filesystem->unlink($flag) || erasedataPathExists($flag))) {
            return(false);
        }
    }
    return(erasedataRemoveReservationContainer(
        $reservation,
        $path,
        $reservationKey,
        $filesystem,
    ));
}

function erasedataReservationLinkMatches(
    $path,
    $reserved,
    ErasedataFilesystemOps $filesystem,
    $linkTarget = null
) {
    if ($linkTarget === null) {
        $linkTarget = $reserved;
    }
    return(is_link($path) && $filesystem->readLink($path) === $linkTarget);
}

function erasedataPublishReservationLink(
    $reserved,
    $path,
    ErasedataFilesystemOps $filesystem,
    $linkTarget = null,
    $parentGuard = null
) {
    if (is_callable($parentGuard) && !call_user_func($parentGuard)) {
        return(false);
    }
    if ($linkTarget === null) {
        $linkTarget = $reserved;
    }
    if (erasedataReservationLinkMatches($path, $reserved, $filesystem, $linkTarget)) {
        return(true);
    }
    if (erasedataPathExists($path)) {
        return(false);
    }
    // symlink() is the portable PHP 7.4 filesystem primitive that creates the
    // original name only when it is still absent. Unlike rename(), it cannot
    // replace a concurrently created empty directory.
    if (!$filesystem->makeSymlink($linkTarget, $path)) {
        return(false);
    }
    return(erasedataReservationLinkMatches(
        $path,
        $reserved,
        $filesystem,
        $linkTarget,
    ));
}

function erasedataDropReservationLink(
    $path,
    $reserved,
    $reservationKey,
    ErasedataFilesystemOps $filesystem,
    $linkTarget = null
) {
    if ($linkTarget === null) {
        $linkTarget = $reserved;
    }
    if (!erasedataReservationLinkMatches(
        $path,
        $reserved,
        $filesystem,
        $linkTarget,
    )) {
        return(!erasedataPathExists($path));
    }
    return(erasedataUnlinkRecoveryLink(
        $path,
        $linkTarget,
        $reservationKey,
        $filesystem,
    ));
}

function erasedataRecoveryCapturePrefix($target)
{
    return($target . '.force-');
}

function erasedataRecoveryCaptureRoots($target, ErasedataFilesystemOps $filesystem, $reservationKey)
{
    $directory = dirname($target);
    if (!is_dir($directory)) {
        return([]);
    }
    $entries = $filesystem->scanDirectory($directory);
    if ($entries === false) {
        return(false);
    }
    $prefix = basename(erasedataRecoveryCapturePrefix($target));
    $ret = [];
    foreach ($entries as $entry) {
        if (strpos($entry, $prefix) === 0
            && preg_match('/^[a-f0-9]{32}$/D', substr($entry, strlen($prefix)))) {
            $root = $directory . '/' . $entry;
            if (!erasedataPrivateMarkerIsValid($root, $reservationKey)) {
                if (erasedataDiscardUninitializedRoot($root, $reservationKey, $filesystem)) {
                    continue;
                }
                FileUtil::toLog('erasedata: private root retained: unsigned or changed ' . basename($root));
                return(false);
            }
            $ret[] = $root;
        }
    }
    return($ret);
}

function erasedataNewRecoveryCaptureRoot($target)
{
    $token = erasedataPrivateToken();
    return($token === false ? false : erasedataRecoveryCapturePrefix($target) . $token);
}

function erasedataRecoveryLinkLayout(
    $path,
    ErasedataFilesystemOps $filesystem,
    $logicalPath = null
) {
    if ($logicalPath === null) {
        $logicalPath = $path;
    }
    if (!is_link($path)) {
        return(false);
    }
    $target = $filesystem->readLink($path);
    $logicalParent = dirname($logicalPath);
    if (!is_string($target) || $target === '' || $target[0] !== '/'
        || (dirname($target) !== $logicalParent
            && dirname(dirname($target)) !== $logicalParent)) {
        return(false);
    }
    $relative = substr($target, strlen($logicalParent));
    $boundTarget = rtrim(dirname($path), '/') . '/' . ltrim($relative, '/');
    $reservationRoot = null;
    $reservationName = basename($target);
    if ($reservationName === 'directory') {
        $reservationRoot = dirname($boundTarget);
        $reservationName = basename($reservationRoot);
    }
    if (!preg_match(
        '/^\.erasedata-rmdir-[a-f0-9]{64}-([0-9]+)-([0-9]+)-[a-f0-9]{32}$/D',
        $reservationName,
        $matches,
    )) {
        return(false);
    }
    return([
        'target' => $target,
        'boundTarget' => $boundTarget,
        'reservationRoot' => $reservationRoot,
        'dev' => $matches[1],
        'ino' => $matches[2],
    ]);
}

function erasedataRecoveryLinkTarget(
    $path,
    ErasedataFilesystemOps $filesystem,
    $logicalPath = null,
    $reservationKey = null
) {
    $linkLayout = erasedataRecoveryLinkLayout($path, $filesystem, $logicalPath);
    if ($linkLayout === false) {
        return(false);
    }
    $linkTarget = $linkLayout['target'];
    $target = $linkLayout['boundTarget'];
    $reservationRoot = $linkLayout['reservationRoot'];
    if (!is_null($reservationRoot) && erasedataPathExists($reservationRoot)) {
        if (is_link($reservationRoot) || !is_dir($reservationRoot)) {
            return(['safe' => false, 'linkTarget' => $linkTarget, 'boundTarget' => $target]);
        }
        if (!erasedataPrivateMarkerIsValid($reservationRoot, $reservationKey)) {
            return(['safe' => false, 'linkTarget' => $linkTarget, 'boundTarget' => $target]);
        }
    }
    $layout = ['reservationRoot' => $reservationRoot];
    $captureRoots = erasedataRecoveryCaptureRoots($target, $filesystem, $reservationKey);
    if ($captureRoots === false || count($captureRoots) > 1) {
        return(['safe' => false, 'linkTarget' => $linkTarget, 'boundTarget' => $target] + $layout);
    }
    $captureRoot = count($captureRoots) === 1
        ? $captureRoots[0] : erasedataNewRecoveryCaptureRoot($target);
    if ($captureRoot === false) {
        return(['safe' => false, 'linkTarget' => $linkTarget, 'boundTarget' => $target] + $layout);
    }
    if (count($captureRoots) === 1
        && !erasedataPrivateMarkerIsValid($captureRoot, $reservationKey)) {
        return(['safe' => false, 'linkTarget' => $linkTarget, 'boundTarget' => $target] + $layout);
    }
    if (!is_null($reservationRoot) && erasedataPathExists($reservationRoot)) {
        $reservationEntries = $filesystem->scanDirectory($reservationRoot);
        $allowed = ['.', '..', 'directory',
            basename(erasedataPrivateMarkerPath($reservationRoot))];
        if (count($captureRoots) === 1) {
            $allowed[] = basename($captureRoot);
        }
        if ($reservationEntries === false
            || count(array_diff($reservationEntries, $allowed)) > 0) {
            return(['safe' => false, 'linkTarget' => $linkTarget, 'boundTarget' => $target] + $layout);
        }
    }
    $capture = $captureRoot . '/directory';
    $deleted = $captureRoot . '/deleted';
    // The I/O paths stay under the held parent; link text must survive PHP exit.
    $linkRoot = dirname($linkTarget) . '/' . basename($captureRoot);
    $linkCapture = $linkRoot . '/directory';
    $linkDeleted = $linkRoot . '/deleted';
    $persistentLinks = ['linkCapture' => $linkCapture,
        'linkDeleted' => $linkDeleted];
    $targetExists = erasedataPathExists($target);
    $rootExists = erasedataPathExists($captureRoot);
    if ($rootExists) {
        if (is_link($captureRoot) || !is_dir($captureRoot)
            || !erasedataPrivateMarkerIsValid($captureRoot, $reservationKey)) {
            return(['safe' => false, 'linkTarget' => $linkTarget, 'boundTarget' => $target] + $layout);
        }
        $entries = $filesystem->scanDirectory($captureRoot);
        if ($entries === false || count(array_diff(
            $entries,
            ['.', '..', 'directory',
                basename(erasedataPrivateMarkerPath($captureRoot))],
        )) > 0) {
            return(['safe' => false, 'linkTarget' => $linkTarget, 'boundTarget' => $target] + $layout);
        }
    }
    $captureExists = $rootExists && erasedataPathExists($capture);
    $captured = $rootExists && !$targetExists;
    $candidate = $target;

    if ($targetExists && is_link($target)) {
        if ($filesystem->readLink($target) !== $linkCapture) {
            return(['safe' => false, 'linkTarget' => $linkTarget, 'boundTarget' => $target] + $layout);
        }
        $captured = true;
        $candidate = $capture;
        $targetExists = false;
    }
    if ($captured || !$targetExists) {
        if ($captureExists && is_link($capture)
            && $filesystem->readLink($capture) === $linkDeleted) {
            return(['safe' => true, 'exists' => false, 'captured' => true,
                'linkTarget' => $linkTarget, 'boundTarget' => $target, 'path' => $capture, 'deleted' => $deleted,
                'captureRoot' => $captureRoot] + $layout + $persistentLinks);
        }
        if (!$captureExists) {
            return(['safe' => true, 'exists' => false, 'captured' => $captured,
                'linkTarget' => $linkTarget, 'boundTarget' => $target, 'path' => $candidate, 'deleted' => $deleted,
                'captureRoot' => $captureRoot] + $layout + $persistentLinks);
        }
        $captured = true;
        $candidate = $capture;
    } elseif ($captureExists) {
        return(['safe' => false, 'linkTarget' => $linkTarget, 'boundTarget' => $target] + $layout);
    }

    $identity = $filesystem->pathIdentity($candidate);
    if (!is_array($identity) || empty($identity['exists']) || is_link($candidate)
        || !is_dir($candidate)
        || (string) $identity['lstat']['dev'] !== $linkLayout['dev']
        || (string) $identity['lstat']['ino'] !== $linkLayout['ino']
        || $identity['lstat']['dev'] !== $identity['stat']['dev']
        || $identity['lstat']['ino'] !== $identity['stat']['ino']) {
        return(['safe' => false, 'linkTarget' => $linkTarget, 'boundTarget' => $target] + $layout);
    }
    return(['safe' => true, 'exists' => true, 'captured' => $captured,
        'linkTarget' => $linkTarget, 'boundTarget' => $target, 'path' => $candidate, 'identity' => $identity,
        'deleted' => $deleted, 'captureRoot' => $captureRoot] + $layout + $persistentLinks);
}

function erasedataOpenDirectoryReference($path, $expectedIdentity, ErasedataFilesystemOps $filesystem)
{
    return($filesystem->openDirectoryReference($path, $expectedIdentity));
}

function erasedataCloseDirectoryReference($reference, ErasedataFilesystemOps $filesystem)
{
    $filesystem->closeDirectoryReference($reference);
}

function erasedataUnlinkRecoveryLink(
    $path,
    $target,
    $reservationKey,
    ErasedataFilesystemOps $filesystem
) {
    $expected = $filesystem->entryIdentity($path);
    if (!is_array($expected)) {
        return(!erasedataPathExists($path));
    }
    if (empty($expected['is_link']) || $filesystem->readLink($path) !== $target) {
        return(false);
    }
    return($filesystem->unlinkCapturedEntry(
        $path,
        $expected,
        $reservationKey,
    ));
}

function erasedataCompleteRecoveryLink(
    $path,
    $reservationKey,
    ErasedataFilesystemOps $filesystem,
    $logicalPath = null
) {
    $linkLayout = erasedataRecoveryLinkLayout($path, $filesystem, $logicalPath);
    if (is_array($linkLayout)) {
        $roots = erasedataCapturedEntryRoots(
            $linkLayout['boundTarget'],
            $reservationKey,
            $filesystem,
        );
        if ($roots === false || count($roots) > 1) {
            return(false);
        }
        if (count($roots) === 1 && !$filesystem->unlinkCapturedEntry(
            $linkLayout['boundTarget'],
            null,
            $reservationKey,
            true,
        )) {
            return(false);
        }
    }
    $recovery = erasedataRecoveryLinkTarget($path, $filesystem, $logicalPath, $reservationKey);
    if ($recovery === false) {
        return(null);
    }
    if (empty($recovery['safe']) || !empty($recovery['captured'])) {
        return(false);
    }
    $target = $recovery['boundTarget'];
    $linkTarget = $recovery['linkTarget'];
    if (empty($recovery['exists'])) {
        return(erasedataUnlinkRecoveryLink(
            $path,
            $linkTarget,
            $reservationKey,
            $filesystem,
        ));
    }
    $reference = erasedataOpenDirectoryReference($target, $recovery['identity'], $filesystem);
    if ($reference === false) {
        return(false);
    }
    $entries = $filesystem->scanDirectory($reference['path']);
    if ($entries === false) {
        erasedataCloseDirectoryReference($reference, $filesystem);
        return(false);
    }
    if (count(array_diff($entries, ['.', '..'])) > 0) {
        erasedataCloseDirectoryReference($reference, $filesystem);
        return(true);
    }
    erasedataCloseDirectoryReference($reference, $filesystem);
    $capturedIdentity = [
        'dev' => $recovery['identity']['lstat']['dev'],
        'ino' => $recovery['identity']['lstat']['ino'],
        'mode' => 0040000,
    ];
    if (!$filesystem->unlinkCapturedEntry(
        $target,
        $capturedIdentity,
        $reservationKey,
        true,
    )) {
        return(false);
    }
    return(erasedataUnlinkRecoveryLink(
        $path,
        $linkTarget,
        $reservationKey,
        $filesystem,
    ));
}

function erasedataCaptureRecoveryDirectory($recovery, ErasedataFilesystemOps $filesystem, $reservationKey)
{
    if (!empty($recovery['captured'])) {
        return($recovery);
    }
    $target = $recovery['boundTarget'];
    $captureRoot = $recovery['captureRoot'];
    $capture = $captureRoot . '/directory';
    if (!erasedataPathExists($captureRoot)) {
        if (!erasedataProtectPrivateParent($captureRoot)
            || !$filesystem->makeDirectory($captureRoot, 0700)) {
            return(false);
        }
        if (!erasedataCreatePrivateMarker($captureRoot, $reservationKey)) {
            $filesystem->removeDirectory($captureRoot);
            return(false);
        }
    }
    if (erasedataPathExists($capture)
        || !$filesystem->rename($target, $capture)) {
        return(false);
    }
    // The rename captures one directory name atomically; only the inode that was
    // validated through the recovery link may cross into recursive deletion.
    $current = $filesystem->renamedPathIdentity($capture);
    if (!erasedataSameFilesystemEntry($recovery['identity'], $current)) {
        if (!erasedataPathExists($target)) {
            $filesystem->makeSymlink($recovery['linkCapture'], $target);
        }
        return(false);
    }
    $recovery['captured'] = true;
    $recovery['path'] = $capture;
    return($recovery);
}

function erasedataRemoveExactLinkOrAbsent(
    $path,
    $target,
    $reservationKey,
    ErasedataFilesystemOps $filesystem
) {
    if (!erasedataPathExists($path)) {
        return(true);
    }
    if (!is_link($path) || $filesystem->readLink($path) !== $target) {
        return(false);
    }
    return(erasedataUnlinkRecoveryLink(
        $path,
        $target,
        $reservationKey,
        $filesystem,
    ));
}

// Both private shells of one recovery layout, capture root first, removed
// through the single container owner. A shell that is already gone is a
// completed removal; a layout without a reservation root has nothing to remove.
function erasedataRemoveRecoveryContainers(
    $recovery,
    ErasedataFilesystemOps $filesystem
) {
    $roots = [$recovery['captureRoot']];
    if (!empty($recovery['reservationRoot'])) {
        $roots[] = $recovery['reservationRoot'];
    }
    foreach ($roots as $root) {
        if (erasedataPathExists($root)
            && !$filesystem->removePrivateContainer($root, ['.', '..',
                basename(erasedataPrivateMarkerPath($root))])) {
            return(false);
        }
    }
    return(true);
}

function erasedataDeleteRecoveryDirectory(
    $path,
    $recovery,
    $reservationKey,
    ErasedataFilesystemOps $filesystem,
    $markPhase = null,
    $reservation = null
) {
    if (empty($recovery['safe'])) {
        return(false);
    }
    $target = $recovery['boundTarget'];
    $linkTarget = $recovery['linkTarget'];
    if (empty($recovery['exists'])) {
        if (!erasedataRemoveExactLinkOrAbsent(
            $recovery['path'],
            $recovery['linkDeleted'],
            $reservationKey,
            $filesystem,
        )) {
            return(false);
        }
        if (erasedataPathExists($recovery['path'])
            || !erasedataRemoveExactLinkOrAbsent(
                $target,
                $recovery['linkCapture'],
                $reservationKey,
                $filesystem,
            )) {
            return(false);
        }
        if (erasedataPathExists($target)) {
            return(false);
        }
        if (!erasedataRemoveRecoveryContainers($recovery, $filesystem)) {
            return(false);
        }
        return(erasedataUnlinkRecoveryLink(
            $path,
            $linkTarget,
            $reservationKey,
            $filesystem,
        ));
    }

    $captured = erasedataCaptureRecoveryDirectory($recovery, $filesystem, $reservationKey);
    if ($captured === false) {
        return(false);
    }
    $capture = $captured['path'];
    $linkCapture = $captured['linkCapture'];
    $linkDeleted = $captured['linkDeleted'];
    if (!erasedataReservationLinkMatches($target, $capture, $filesystem, $linkCapture)) {
        if (erasedataPathExists($target) || !$filesystem->makeSymlink($linkCapture, $target)) {
            return(false);
        }
    }
    $reference = erasedataOpenDirectoryReference($capture, $captured['identity'], $filesystem);
    if ($reference === false) {
        return(false);
    }
    $deleted = erasedataDeleteDirectoryReferenceContents(
        $reference,
        $reservationKey,
        $filesystem,
    );
    erasedataCloseDirectoryReference($reference, $filesystem);
    $current = $filesystem->pathIdentity($capture);
    // This private entry has no other writer under the trusted-UID contract.
    // Record deletion before rmdir so process-exit replay can finish its cleanup.
    if (!$deleted || !erasedataSameFilesystemEntry($captured['identity'], $current)
        || (is_callable($markPhase)
            && !call_user_func($markPhase, $reservation, 'deleting'))
        || !$filesystem->removeDirectory($capture) || erasedataPathExists($capture)) {
        return(false);
    }
    // Occupy the just-deleted name before unlinking the visible chain. A
    // concurrent recreation therefore keeps the chain and manifest intact.
    if (!$filesystem->makeSymlink($linkDeleted, $capture)) {
        return(false);
    }

    if (!erasedataRemoveExactLinkOrAbsent(
        $capture,
        $linkDeleted,
        $reservationKey,
        $filesystem,
    )) {
        return(false);
    }
    if (erasedataPathExists($capture)
        || !erasedataRemoveExactLinkOrAbsent(
            $target,
            $linkCapture,
            $reservationKey,
            $filesystem,
        )) {
        return(false);
    }
    if (erasedataPathExists($target)) {
        return(false);
    }
    if (!erasedataRemoveRecoveryContainers($captured, $filesystem)) {
        return(false);
    }
    return(erasedataUnlinkRecoveryLink(
        $path,
        $linkTarget,
        $reservationKey,
        $filesystem,
    ));
}

function erasedataRecoverNonForceDirectory(
    $path,
    $reservationKey,
    $reservations,
    ErasedataFilesystemOps $filesystem,
    $logicalPath = null,
    $markPhase = null,
    $parentGuard = null
) {
    if ($logicalPath === null) {
        $logicalPath = $path;
    }
    if (is_callable($parentGuard) && !call_user_func($parentGuard)) {
        return(false);
    }
    if (count($reservations) !== 1) {
        return(false);
    }
    $reservation = $reservations[0];
    $reserved = erasedataReservationDataPath($reservation);
    $linkTarget = erasedataReservationDataPath(
        erasedataLogicalReservationPath($reservation, $logicalPath),
    );
    $restoredLink = erasedataReservationLinkMatches(
        $path,
        $reserved,
        $filesystem,
        $linkTarget,
    );
    if (!erasedataPathExists($reserved)) {
        // The shell can disappear after the intent was checked. A captured
        // phase cannot settle without the recorded successful rmdir.
        if (is_callable($markPhase)
            && !call_user_func($markPhase, $reservation, 'verify-missing')) {
            return(false);
        }
        $entries = $filesystem->scanDirectory($reservation);
        $marker = erasedataPrivateMarkerPath($reservation);
        // Both mkdir-before-marker and marker-before-rename crashes contain no
        // data entry. Cleanup is limited to the empty private protocol shell.
        if ($entries === false || count(array_diff(
            $entries,
            ['.', '..', basename($marker)],
        )) > 0
            || (is_callable($markPhase)
                && !call_user_func($markPhase, $reservation, 'finish-missing'))
            || !erasedataRemoveReservationContainer(
                $reservation,
                $path,
                $reservationKey,
                $filesystem,
                $logicalPath,
            )) {
            return(false);
        }
        if ($restoredLink) {
            return(erasedataUnlinkRecoveryLink(
                $path,
                $linkTarget,
                $reservationKey,
                $filesystem,
            ));
        }
        if (erasedataPathExists($path)) {
            return(erasedataCompleteNonForceDirectory(
                $path,
                $reservationKey,
                $filesystem,
                $logicalPath,
                $markPhase,
                $parentGuard,
            ));
        }
        return(true);
    }
    if (erasedataPathExists($path) && !$restoredLink) {
        return(false);
    }
    if (!erasedataReservationHasEncodedIdentity(
        $reservation,
        $path,
        $reservationKey,
        $logicalPath,
    )
        || (is_callable($markPhase)
            && !call_user_func($markPhase, $reservation, 'captured'))) {
        return(false);
    }
    $entries = $filesystem->scanDirectory($reserved);
    if ($entries === false) {
        if (!$restoredLink) {
            erasedataPublishReservationLink(
                $reserved,
                $path,
                $filesystem,
                $linkTarget,
                $parentGuard,
            );
        }
        return(false);
    }
    if (count(array_diff($entries, ['.', '..'])) > 0) {
        return($restoredLink || erasedataPublishReservationLink(
            $reserved,
            $path,
            $filesystem,
            $linkTarget,
            $parentGuard,
        ));
    }

    if (!erasedataReservationHasEncodedIdentity(
        $reservation,
        $path,
        $reservationKey,
        $logicalPath,
    )) {
        return(false);
    }
    if ($restoredLink
        && !erasedataDropReservationLink(
            $path,
            $reserved,
            $reservationKey,
            $filesystem,
            $linkTarget,
        )) {
        return(false);
    }
    if (is_callable($markPhase)
        && !call_user_func($markPhase, $reservation, 'deleting')) {
        return(false);
    }
    $removed = $filesystem->removeDirectory($reserved);
    if ($removed && is_callable($markPhase)
        && !call_user_func($markPhase, $reservation, 'completed')) {
        return(false);
    }
    if ($removed || (!is_callable($markPhase) && !erasedataPathExists($reserved))) {
        return(erasedataRemoveReservationContainer(
            $reservation,
            $path,
            $reservationKey,
            $filesystem,
            $logicalPath,
        ));
    }
    if (!erasedataReservationLinkMatches($path, $reserved, $filesystem, $linkTarget)) {
        erasedataPublishReservationLink(
            $reserved,
            $path,
            $filesystem,
            $linkTarget,
            $parentGuard,
        );
    }
    return(false);
}

function erasedataCompleteNonForceDirectory(
    $path,
    $reservationKey,
    ErasedataFilesystemOps $filesystem,
    $logicalPath = null,
    $markPhase = null,
    $parentGuard = null
) {
    if ($logicalPath === null) {
        $logicalPath = $path;
    }
    if (is_callable($parentGuard) && !call_user_func($parentGuard)) {
        return(false);
    }
    $reservations = erasedataDirectoryReservations(
        $path,
        $reservationKey,
        $filesystem,
        $logicalPath,
    );
    if ($reservations === false) {
        return(false);
    }
    if (count($reservations) > 0) {
        return(erasedataRecoverNonForceDirectory(
            $path,
            $reservationKey,
            $reservations,
            $filesystem,
            $logicalPath,
            $markPhase,
            $parentGuard,
        ));
    }
    if (!erasedataPathExists($path)) {
        return(true);
    }
    $recoveryComplete = erasedataCompleteRecoveryLink(
        $path,
        $reservationKey,
        $filesystem,
        $logicalPath,
    );
    if (!is_null($recoveryComplete)) {
        return($recoveryComplete);
    }
    // A directory alias is not the directory entry the manifest can remove.
    // Listed children are handled separately; leave the symlink itself alone.
    if (is_link($path)) {
        return(true);
    }
    $expected = $filesystem->pathIdentity($path);
    if ($expected === false || empty($expected['exists']) || !is_dir($path)) {
        return(false);
    }
    $entries = $filesystem->scanDirectory($path);
    if ($entries === false) {
        return(false);
    }
    if (count(array_diff($entries, ['.', '..'])) > 0) {
        return(true);
    }

    $current = $filesystem->pathIdentity($path);
    if (!erasedataSamePathIdentity($expected, $current)) {
        return(false);
    }

    // Rename captures one directory entry atomically; verify its identity
    // before passing the private name to rmdir().
    $reservation = erasedataDirectoryReservationPath(
        $path,
        $reservationKey,
        $expected,
        $logicalPath,
    );
    if ($reservation === false || !erasedataProtectPrivateParent($reservation)
        || !$filesystem->makeDirectory($reservation, 0700)) {
        return(false);
    }
    if (!erasedataCreatePrivateMarker($reservation, $reservationKey)) {
        $filesystem->removeDirectory($reservation);
        return(false);
    }
    $reserved = erasedataReservationDataPath($reservation);
    $linkTarget = erasedataReservationDataPath(
        erasedataLogicalReservationPath($reservation, $logicalPath),
    );
    if (!$filesystem->rename($path, $reserved)) {
        $filesystem->unlink(erasedataPrivateMarkerPath($reservation));
        $filesystem->removeDirectory($reservation);
        return(false);
    }
    $reservedIdentity = $filesystem->renamedPathIdentity($reserved);
    if (!erasedataSameFilesystemEntry($expected, $reservedIdentity)) {
        // Publish only through the no-replace link helper. If another directory
        // owns the original name, both objects and the manifest remain untouched.
        erasedataPublishReservationLink(
            $reserved,
            $path,
            $filesystem,
            $linkTarget,
            $parentGuard,
        );
        return(false);
    }
    if (is_callable($markPhase)
        && !call_user_func($markPhase, $reservation, 'captured')) {
        erasedataPublishReservationLink(
            $reserved,
            $path,
            $filesystem,
            $linkTarget,
            $parentGuard,
        );
        return(false);
    }
    if (is_callable($markPhase)
        && !call_user_func($markPhase, $reservation, 'deleting')) {
        return(false);
    }
    $removed = $filesystem->removeDirectory($reserved);
    if ($removed && is_callable($markPhase)
        && !call_user_func($markPhase, $reservation, 'completed')) {
        return(false);
    }
    if ($removed || (!is_callable($markPhase) && !erasedataPathExists($reserved))) {
        return(erasedataRemoveReservationContainer(
            $reservation,
            $path,
            $reservationKey,
            $filesystem,
            $logicalPath,
        ));
    }

    // Restore a failed removal to the manifest's exact path. A nonempty
    // directory contains unrelated data and completes only after restoration;
    // an empty or ambiguous directory remains a retry obligation.
    $after = $filesystem->scanDirectory($reserved);
    $hasUnrelated = is_array($after)
        && count(array_diff($after, ['.', '..'])) > 0;
    if (!erasedataPublishReservationLink(
        $reserved,
        $path,
        $filesystem,
        $linkTarget,
        $parentGuard,
    )) {
        return(false);
    }
    return($hasUnrelated);
}

function erasedataCompleteForcedDirectory(
    $path,
    $reservationKey,
    ErasedataFilesystemOps $filesystem,
    $logicalPath = null,
    $parentGuard = null,
    $markPhase = null
) {
    // Protocol names and link text use the durable logical path; I/O stays bound.
    if ($logicalPath === null) {
        $logicalPath = $path;
    }
    if (is_callable($parentGuard) && !call_user_func($parentGuard)) {
        return(false);
    }
    $reservations = erasedataDirectoryReservations(
        $path,
        $reservationKey,
        $filesystem,
        $logicalPath,
    );
    if (is_callable($parentGuard) && !call_user_func($parentGuard)) {
        return(false);
    }
    if ($reservations === false || count($reservations) > 1) {
        return(false);
    }
    if (count($reservations) === 1) {
        $reservation = $reservations[0];
        $reserved = erasedataReservationDataPath($reservation);
        $linkTarget = erasedataReservationDataPath(
            erasedataLogicalReservationPath($reservation, $logicalPath),
        );
        $restoredLink = erasedataReservationLinkMatches(
            $path,
            $reserved,
            $filesystem,
            $linkTarget,
        );
        $missing = !erasedataPathExists($reserved);
        $deleting = is_callable($markPhase)
            && call_user_func($markPhase, $reservation, 'verify-deleting');
        // In the captured phase, require the same live directory before and
        // after the second rename's link is published in the first slot.
        $resuming = $restoredLink && ($missing || is_link($reserved)) && is_callable($markPhase)
            && call_user_func($markPhase, $reservation, 'verify-captured');
        if ($missing && !$resuming && !($restoredLink && $deleting)) {
            if (is_callable($markPhase)
                && !call_user_func($markPhase, $reservation, 'verify-missing')) {
                return(false);
            }
            if (is_callable($markPhase)
                && !call_user_func($markPhase, $reservation, 'finish-missing')) {
                return(false);
            }
            if (!erasedataRemoveReservationContainer(
                $reservation,
                $path,
                $reservationKey,
                $filesystem,
                $logicalPath,
            )) {
                return(false);
            }
            if ($restoredLink
                && !erasedataUnlinkRecoveryLink(
                    $path,
                    $linkTarget,
                    $reservationKey,
                    $filesystem,
                )) {
                return(false);
            }
            return(erasedataPathExists($path)
                ? erasedataCompleteForcedDirectory(
                    $path,
                    $reservationKey,
                    $filesystem,
                    $logicalPath,
                    $parentGuard,
                    $markPhase,
                )
                : true);
        }
        if (!$deleting && !$resuming && (!erasedataReservationHasEncodedIdentity(
            $reservation,
            $path,
            $reservationKey,
            $logicalPath,
        )
            || (is_callable($markPhase)
                && !call_user_func($markPhase, $reservation, 'captured')))) {
            return(false);
        }
        if (erasedataPathExists($path) && !$restoredLink) {
            return(false);
        }
        if (!$restoredLink && !erasedataPublishReservationLink(
            $reserved,
            $path,
            $filesystem,
            $linkTarget,
            $parentGuard,
        )) {
            return(false);
        }
        $recovery = erasedataRecoveryLinkTarget($path, $filesystem, $logicalPath, $reservationKey);
        // Only the later deleting phase can account for a missing directory.
        if ($resuming && (empty($recovery['captured']) || empty($recovery['exists']))) {
            return(false);
        }
        return($recovery !== false && erasedataDeleteRecoveryDirectory(
            $path,
            $recovery,
            $reservationKey,
            $filesystem,
            $markPhase,
            $reservation,
        ));
    }
    if (!erasedataPathExists($path)) {
        return(true);
    }
    if (is_link($path)) {
        $recovery = erasedataRecoveryLinkTarget($path, $filesystem, $logicalPath, $reservationKey);
        if ($recovery !== false) {
            return(erasedataDeleteRecoveryDirectory(
                $path,
                $recovery,
                $reservationKey,
                $filesystem,
                $markPhase,
            ));
        }
        $expected = $filesystem->entryIdentity($path);
        return($filesystem->unlinkCapturedEntry(
            $path,
            $expected,
            $reservationKey,
        ));
    }
    $expected = $filesystem->pathIdentity($path);
    if ($expected === false || empty($expected['exists']) || !is_dir($path)) {
        return(false);
    }

    $recovery = erasedataRecoveryLinkTarget($path, $filesystem, $logicalPath, $reservationKey);
    if ($recovery !== false) {
        return(erasedataDeleteRecoveryDirectory(
            $path,
            $recovery,
            $reservationKey,
            $filesystem,
            $markPhase,
        ));
    }

    $reservation = erasedataDirectoryReservationPath(
        $path,
        $reservationKey,
        $expected,
        $logicalPath,
    );
    if ($reservation === false || !erasedataProtectPrivateParent($reservation)
        || !$filesystem->makeDirectory($reservation, 0700)) {
        return(false);
    }
    if (!erasedataCreatePrivateMarker($reservation, $reservationKey)) {
        $filesystem->removeDirectory($reservation);
        return(false);
    }
    $reserved = erasedataReservationDataPath($reservation);
    $linkTarget = erasedataReservationDataPath(
        erasedataLogicalReservationPath($reservation, $logicalPath),
    );
    if (is_callable($parentGuard) && !call_user_func($parentGuard)) {
        return(false);
    }
    if (!$filesystem->rename($path, $reserved)) {
        $filesystem->unlink(erasedataPrivateMarkerPath($reservation));
        $filesystem->removeDirectory($reservation);
        return(false);
    }
    $reservedIdentity = $filesystem->renamedPathIdentity($reserved);
    if (!erasedataSameFilesystemEntry($expected, $reservedIdentity)) {
        erasedataPublishReservationLink(
            $reserved,
            $path,
            $filesystem,
            $linkTarget,
            $parentGuard,
        );
        return(false);
    }
    if (is_callable($markPhase)
        && !call_user_func($markPhase, $reservation, 'captured')) {
        return(false);
    }
    if (!erasedataPublishReservationLink(
        $reserved,
        $path,
        $filesystem,
        $linkTarget,
        $parentGuard,
    )) {
        return(false);
    }

    $recovery = erasedataRecoveryLinkTarget($path, $filesystem, $logicalPath, $reservationKey);
    if ($recovery === false) {
        return(false);
    }
    return(erasedataDeleteRecoveryDirectory(
        $path,
        $recovery,
        $reservationKey,
        $filesystem,
        $markPhase,
        $reservation,
    ));
}

function erasedataReadCleanupManifest(
    $path,
    $expectedStat,
    $hash,
    &$artifact = null,
    ?ErasedataFilesystemOps $filesystem = null
) {
    $artifact = null;
    $candidate = erasedataParseCollectorCandidate(dirname($path), basename($path));
    if ($candidate === false || $candidate['operation'] !== ErasedataManifestCodec::OPERATION_CLEANUP_OBSOLETE
        || $candidate['type'] !== 'tmp' || $candidate['path'] !== $path
        || !is_array($expectedStat) || !erasedataSameStatIdentity($candidate['stat'], $expectedStat)) {
        return(false);
    }
    $reason = null;
    $read = erasedataReadExactCleanupArtifact($candidate, $hash, $reason, $filesystem);
    if ($read === false || !erasedataSameStatIdentity($read['candidate']['stat'], $expectedStat)) {
        return(false);
    }
    $artifact = $read;
    return($read['manifest']);
}

// The identity of one cleanup artifact, plus the size and mtime the exact
// cleanup protocol compares on top of it.
//
// A name that is ABSENT is an ordinary answer here, not an uncertainty: the
// exact protocol's whole job is to record "this name was absent, twice, with
// nothing changing in between", and rTorrent names files that do not exist yet
// all the time. erasedataPathIdentity() answers false for a missing name whose
// canonical location it cannot PROVE -- one below a regular file, a dangling
// link or a directory this uid cannot search -- so this falls back, for a name
// it has itself just proven absent, to an observation carrying the name AS
// GIVEN.
//
// That fallback is sound HERE and nowhere else, and the reason is what the
// value is used for. This 'path' is only ever compared for EQUALITY against
// another observation of the SAME input name
// (erasedataCleanupSuccessorObservationMatches, erasedataCleanupIdentityMatches
// against a manifest's recorded canonical name, which is only reached when the
// name exists). It is never compared for CONTAINMENT. Containment is
// erasedataPathsOverlap()'s question -- the one that authorises a deletion --
// and that reads erasedataPathIdentity() directly and stays fail closed on
// exactly the names this falls back for.
function erasedataCleanupCurrentIdentity($path)
{
    $identity = erasedataPathIdentity($path);
    if ($identity === false) {
        if (!is_string($path) || $path === '' || $path[0] !== '/'
            || strpos($path, "\0") !== false) {
            return(false);
        }
        clearstatcache(true, $path);
        // Only a name proven absent. Anything that is THERE and could not be
        // identified stays an uncertainty and fails closed.
        if (file_exists($path) || is_link($path)) {
            return(false);
        }
        return(['exists' => false, 'path' => $path,
            'lstat' => null, 'stat' => null]);
    }
    if (empty($identity['exists'])) {
        return($identity);
    }
    $lstat = @lstat($path);
    $stat = @stat($path);
    if (!is_array($lstat) || !is_array($stat)) {
        return(false);
    }
    $identity['size'] = $stat['size'];
    $identity['mtime'] = $stat['mtime'];
    return($identity);
}

function erasedataCleanupExactIdentityKey($identity)
{
    if (!is_array($identity) || empty($identity['exists'])
        || !isset($identity['stat']['dev'], $identity['stat']['ino'])) {
        return(false);
    }
    return('i:' . $identity['stat']['dev'] . ':' . $identity['stat']['ino']);
}

function erasedataCleanupSuccessorObservation(
    $path,
    ErasedataFilesystemOps $filesystem,
    &$failureReason = null
) {
    $failureReason = null;
    // One observation performs three checks of the same name: seam reads
    // (entryIdentity/targetIdentity, covering a name that is still absent),
    // the canonical identity read (erasedataCleanupCurrentIdentity), and a
    // final lstat/stat mode check when the entry exists.
    $entry = $filesystem->entryIdentity($path);
    $target = $filesystem->targetIdentity($path);
    $identity = erasedataCleanupCurrentIdentity($path);
    if ($identity === false) {
        if (is_array($entry) && is_array($target)
            && isset($entry['lstat']['mode'], $target['stat']['mode'])
            && (($entry['lstat']['mode'] & 0170000) === 0100000
                || ($entry['lstat']['mode'] & 0170000) === 0120000)
            && (($target['stat']['mode'] & 0170000) === 0100000)) {
            $failureReason = 'successor-changing';
        } else {
            $failureReason = 'unsafe-path';
        }
        return(false);
    }
    if (empty($identity['exists'])) {
        return($identity);
    }
    clearstatcache(true, $path);
    $lstat = $entry === false ? false : $entry['lstat'];
    $stat = $target === false ? false : $target['stat'];
    $currentLstat = @lstat($path);
    $currentStat = @stat($path);
    if (!is_array($currentLstat) || !is_array($currentStat)) {
        // Read 2 just saw an existing file, and it vanished before the mode check.
        $failureReason = 'successor-changing';
        return(false);
    }
    $currentValid = is_file($path)
        && isset($currentLstat['mode'], $currentStat['mode'])
        && (($currentLstat['mode'] & 0170000) === 0100000
            || ($currentLstat['mode'] & 0170000) === 0120000)
        && (($currentStat['mode'] & 0170000) === 0100000);
    if (!$currentValid) {
        $failureReason = 'unsafe-path';
        return(false);
    }
    if (!is_array($lstat) || !is_array($stat)) {
        // Read 2 observed a valid regular file (or symlink to one), while Read 1
        // saw the name absent or partially created/replaced by rTorrent. Only a
        // non-file/non-symlink type in Read 1 counts as unsafe-path.
        $entryTypeOk = $entry === false
            || (is_array($lstat) && isset($lstat['mode'])
                && (($lstat['mode'] & 0170000) === 0100000
                    || ($lstat['mode'] & 0170000) === 0120000));
        $targetTypeOk = $target === false
            || (is_array($stat) && isset($stat['mode'])
                && (($stat['mode'] & 0170000) === 0100000));
        $failureReason = ($entryTypeOk && $targetTypeOk)
            ? 'successor-changing' : 'unsafe-path';
        return(false);
    }
    if (!isset($lstat['mode'], $stat['mode'], $lstat['dev'], $lstat['ino'], $stat['dev'], $stat['ino'])
        || (($lstat['mode'] & 0170000) !== 0100000 && ($lstat['mode'] & 0170000) !== 0120000)
        || (($stat['mode'] & 0170000) !== 0100000)) {
        $failureReason = 'unsafe-path';
        return(false);
    }
    if (!isset($identity['lstat']['dev'], $identity['lstat']['ino'],
        $identity['stat']['dev'], $identity['stat']['ino'])
        || $identity['lstat']['dev'] !== $lstat['dev'] || $identity['lstat']['ino'] !== $lstat['ino']
        || $identity['stat']['dev'] !== $stat['dev'] || $identity['stat']['ino'] !== $stat['ino']) {
        $failureReason = 'successor-changing';
        return(false);
    }
    return($identity);
}

function erasedataCleanupSuccessorSnapshot(
    $paths,
    ErasedataFilesystemOps $filesystem,
    &$failureReason = null
) {
    $failureReason = null;
    if (!is_array($paths)) {
        $failureReason = 'unsafe-path';
        return(false);
    }
    $seen = [];
    $observations = [];
    $byIdentity = [];
    foreach ($paths as $path) {
        if (!is_string($path) || $path === '') {
            $failureReason = 'unsafe-path';
            return(false);
        }
        if (isset($seen["p\0" . $path])) {
            continue;
        }
        $seen["p\0" . $path] = true;
        $obsReason = null;
        $identity = erasedataCleanupSuccessorObservation($path, $filesystem, $obsReason);
        if ($identity === false) {
            $failureReason = $obsReason === null ? 'unsafe-path' : $obsReason;
            return(false);
        }
        $observationKey = "p\0" . $path;
        $observations[$observationKey] = ['path' => $path, 'identity' => $identity];
        if (!empty($identity['exists'])) {
            $key = erasedataCleanupExactIdentityKey($identity);
            if ($key === false) {
                $failureReason = 'unsafe-path';
                return(false);
            }
            if (!isset($byIdentity[$key])) {
                $byIdentity[$key] = [];
            }
            $byIdentity[$key][] = $observationKey;
        }
    }
    return(['observations' => $observations, 'by_identity' => $byIdentity]);
}

function erasedataCleanupSuccessorObservationMatches($expected, $current)
{
    if (!is_array($expected) || !is_array($current)
        || !array_key_exists('exists', $expected) || !array_key_exists('exists', $current)
        || (bool) $expected['exists'] !== (bool) $current['exists']
        || !isset($expected['path'], $current['path']) || $expected['path'] !== $current['path']) {
        return(false);
    }
    if (empty($expected['exists'])) {
        return(true);
    }
    return(erasedataSameStatIdentity($expected['lstat'], $current['lstat'])
        && erasedataSameStatIdentity($expected['stat'], $current['stat']));
}

function erasedataCleanupSuccessorSnapshotStillMatches(
    $snapshot,
    ErasedataFilesystemOps $filesystem,
    &$failureReason = null
) {
    $failureReason = null;
    if (!is_array($snapshot) || !isset($snapshot['observations']) || !is_array($snapshot['observations'])) {
        $failureReason = 'unsafe-path';
        return(false);
    }
    foreach ($snapshot['observations'] as $observation) {
        if (!is_array($observation) || !isset($observation['path'], $observation['identity'])) {
            $failureReason = 'unsafe-path';
            return(false);
        }
        $obsReason = null;
        $current = erasedataCleanupSuccessorObservation($observation['path'], $filesystem, $obsReason);
        if ($current === false) {
            $failureReason = $obsReason === null ? 'unsafe-path' : $obsReason;
            return(false);
        }
        if (!erasedataCleanupSuccessorObservationMatches($observation['identity'], $current)) {
            $failureReason = 'successor-changing';
            return(false);
        }
    }
    return(true);
}

function erasedataCleanupIdentityMatches($expected, $current)
{
    return(is_array($expected) && is_array($current) && !empty($current['exists'])
        && isset($expected['canonical'], $expected['lstat'], $expected['stat'], $expected['size'], $expected['mtime'])
        && $expected['canonical'] === $current['path'] && erasedataSameStatIdentity($expected['lstat'], $current['lstat'])
        && erasedataSameStatIdentity($expected['stat'], $current['stat'])
        && $expected['size'] === $current['size'] && $expected['mtime'] === $current['mtime']);
}

// A cleanup capture has a different authority from ordinary forced deletion:
// recovery restores it before another ownership decision, and never publishes
// a public symlink to private bytes.
function erasedataCleanupRestoreCapturedFile(
    $path,
    $info,
    ErasedataFilesystemOps $filesystem,
    &$reason
) {
    $entry = $info['entry'];
    $captured = $filesystem->entryIdentity($entry);
    if (!is_array($captured)) {
        $reason = 'capture-missing';
        return(false);
    }
    if (erasedataCapturedEntryBridgeMatches($path, $entry, $filesystem)
        && !erasedataRemoveCapturedEntryBridge(
            $path,
            $entry,
            $info['root'],
            $filesystem,
            false,
        )) {
        $reason = 'legacy-bridge-retained';
        return(false);
    }
    if (erasedataPathExists($path)) {
        $reason = 'restore-occupied';
        return(false);
    }
    if (!$filesystem->renameNoReplace($entry, $path)) {
        $reason = erasedataPathExists($path) ? 'restore-occupied' : 'restore-failed';
        return(false);
    }
    $restored = $filesystem->renamedEntryIdentity($path);
    if (!erasedataSameEntryIdentity($captured, $restored)
        || erasedataPathExists($entry)) {
        $reason = 'restore-unverified';
        return(false);
    }
    if (!erasedataRemoveCapturedEntryRoot($info['root'], $filesystem)) {
        $reason = 'capture-root-retained';
        return(false);
    }
    return(true);
}

function erasedataCleanupCaptureReferencedByName(
    $entry,
    $public,
    $successorSnapshot,
    $otherSnapshot
) {
    // The previous release published a bridge at $public. A torrent naming
    // that bridge keeps working after exact restoration; any other name that
    // reaches the private file would break, so keep the capture. $otherSnapshot
    // was taken for both: through the bridge a torrent uses both, through
    // another name only the private file.
    foreach ($otherSnapshot['claimed'][$entry] ?? [] as $hash => $witnessed) {
        if ($witnessed !== true || ($otherSnapshot['claimed'][$public][$hash] ?? false) !== true) {
            return(true);
        }
    }
    foreach ($successorSnapshot['observations'] as $observation) {
        if (!empty($observation['identity']['exists'])
            && $observation['identity']['path'] === $entry
            && $observation['path'] !== $public) {
            return(true);
        }
    }
    return(false);
}

function erasedataCleanupCapturedFileMatches(
    $entry,
    $expected,
    $original,
    ErasedataFilesystemOps $filesystem,
    $renamed = false
) {
    $current = $renamed ? $filesystem->renamedEntryIdentity($entry)
        : $filesystem->entryIdentity($entry);
    if (!erasedataSameEntryIdentity($original, $current)
        || !isset($expected['lstat']['dev'], $expected['lstat']['ino'])
        || $current['dev'] !== $expected['lstat']['dev']
        || $current['ino'] !== $expected['lstat']['ino']) {
        return(false);
    }
    if (!empty($current['is_link'])) {
        // Moving a relative symlink changes how stat() resolves its target.
        // Its own inode and link text are the properties that remain stable.
        return(isset($original['link']) && $filesystem->readLink($entry) === $original['link']);
    }
    if (empty($current['is_file'])) {
        return(false);
    }
    $target = $filesystem->targetIdentity($entry);
    return(is_array($target) && !empty($target['is_file'])
        && $target['dev'] === $expected['stat']['dev']
        && $target['ino'] === $expected['stat']['ino']
        && $target['size'] === $expected['size']
        && $target['mtime'] === $expected['mtime']);
}

function erasedataCleanupParents($manifest)
{
    $dirs = [];
    foreach ($manifest['files'] as $file) {
        $parent = dirname($file);
        while ($parent !== $manifest['base'] && erasedataPathContains($manifest['base'], $parent)) {
            $dirs[$parent] = $parent;
            $next = dirname($parent);
            if ($next === $parent) {
                break;
            }
            $parent = $next;
        }
    }
    $dirs = array_values($dirs);
    usort($dirs, 'sortByLevel');
    return($dirs);
}

// 'claimed' while another download lies in the directory $path, $real on
// disk (erasedataDownloadsUnder()); 'unknown' without a snapshot.
function erasedataCleanupParentOwnerState($snapshot, $path, $real)
{
    if (!is_array($snapshot)) {
        return('unknown');
    }
    return(count(erasedataDownloadsUnder($real, $path, $snapshot['downloads'])) ? 'claimed' : 'unclaimed');
}

// Legacy cleanup used a public symlink to a reserved directory. Move only
// that exact link to a private tombstone and remove it; never publish a new
// bridge while restoring the directory itself.
function erasedataCleanupDropReservationBridge(
    $path,
    $reserved,
    $reservation,
    ErasedataFilesystemOps $filesystem,
    &$reason
) {
    $entries = $filesystem->scanDirectory($reservation);
    if ($entries === false) {
        $reason = 'legacy-capture-retained';
        return(false);
    }
    $tombstones = array_values(array_filter($entries, function ($name) {
        return((bool) preg_match('/^\.bridge-[0-9]+-[0-9]+$/D', $name));
    }));
    if (count($tombstones) > 1) {
        $reason = 'legacy-capture-retained';
        return(false);
    }
    $renamed = false;
    if (!count($tombstones)) {
        if (!erasedataReservationLinkMatches($path, $reserved, $filesystem)) {
            if (erasedataPathExists($path)) {
                $reason = 'restore-occupied';
                return(false);
            }
            return(true);
        }
        $identity = $filesystem->entryIdentity($path);
        if (!is_array($identity) || empty($identity['is_link'])) {
            $reason = 'legacy-capture-retained';
            return(false);
        }
        $tombstone = $reservation . '/.bridge-' . $identity['dev'] . '-' . $identity['ino'];
        if (!$filesystem->renameNoReplace($path, $tombstone)) {
            $reason = 'legacy-capture-retained';
            return(false);
        }
        $renamed = true;
    } else {
        $tombstone = $reservation . '/' . $tombstones[0];
    }
    if (!preg_match(
        '/^\.bridge-([0-9]+)-([0-9]+)$/D',
        basename($tombstone),
        $matches,
    )) {
        $reason = 'legacy-capture-retained';
        return(false);
    }
    $current = $renamed ? $filesystem->renamedEntryIdentity($tombstone)
        : $filesystem->entryIdentity($tombstone);
    if (!is_array($current) || empty($current['is_link'])
        || (string) $current['dev'] !== $matches[1]
        || (string) $current['ino'] !== $matches[2]
        || $filesystem->readLink($tombstone) !== $reserved
        || !$filesystem->unlink($tombstone)) {
        $reason = 'legacy-capture-retained';
        return(false);
    }
    return(!erasedataPathExists($tombstone));
}

function erasedataCleanupRestoreReservation(
    $path,
    $reservation,
    $reservationKey,
    ErasedataFilesystemOps $filesystem,
    &$reason,
    &$skipParent
) {
    $reserved = erasedataReservationDataPath($reservation);
    if (!erasedataPathExists($reserved)) {
        if (erasedataReservationEncodedIdentity(
            $reservation,
            $path,
            $reservationKey,
        ) === false
            || !erasedataPrivateMarkerIsValid($reservation, $reservationKey)) {
            $reason = 'capture-identity';
            return(false);
        }
        $phase = erasedataCleanupPhaseState($reservation);
        if ($phase !== 'delete') {
            // After restore, even matching dev:ino cannot prove that the public
            // name still holds the old directory. Retain both job and shell.
            $reason = ($phase === 'restore' ? 'restore-uncertain' : 'phase-unknown')
                . ' parent-key=' . substr(hash('sha256', $path), 0, 16);
            return(false);
        }
        if ((!erasedataPathExists($path)
                || erasedataReservationLinkMatches($path, $reserved, $filesystem))
            && !erasedataCleanupDropReservationBridge(
                $path,
                $reserved,
                $reservation,
                $filesystem,
                $reason,
            )) {
            return(false);
        }
        if (!erasedataCleanupRemoveReservationContainer(
            $reservation,
            $path,
            $reservationKey,
            $filesystem,
        )) {
            $reason = 'legacy-capture-retained';
            return(false);
        }
        $skipParent = true;
        return(true);
    }
    $encoded = erasedataReservationEncodedIdentity(
        $reservation,
        $path,
        $reservationKey,
    );
    if ($encoded === false || !erasedataPrivateMarkerIsValid($reservation, $reservationKey)) {
        $reason = 'capture-identity';
        return(false);
    }
    $captured = $filesystem->entryIdentity($reserved);
    if (!is_array($captured) || empty($captured['is_dir'])
        || !erasedataCleanupDropReservationBridge(
            $path,
            $reserved,
            $reservation,
            $filesystem,
            $reason,
        )) {
        if ($reason === null) {
            $reason = 'capture-identity';
        }
        return(false);
    }
    if (!erasedataCleanupMarkPhase($reservation, 'restore')) {
        $reason = 'phase-write-failed';
        return(false);
    }
    if (!$filesystem->renameNoReplace($reserved, $path)) {
        $reason = erasedataPathExists($path) ? 'restore-occupied' : 'restore-failed';
        return(false);
    }
    $restored = $filesystem->renamedEntryIdentity($path);
    if (!erasedataSameEntryIdentity($captured, $restored)
        || erasedataPathExists($reserved)
        || !erasedataCleanupRemoveReservationContainer(
            $reservation,
            $path,
            $reservationKey,
            $filesystem,
        )) {
        $reason = 'restore-unverified';
        return(false);
    }
    if ((string) $captured['dev'] !== $encoded['device']
        || (string) $captured['ino'] !== $encoded['inode']) {
        $skipParent = true;
    }
    return(true);
}

// $sizes: erasedataClaimedFiles()'s, kept for the caller's pass.
function erasedataResumeCleanupCapturedTargets(
    $manifest,
    $reservationKey,
    $successorSnapshot,
    ErasedataFilesystemOps $filesystem,
    &$reason,
    &$sizes = null
) {
    if (!is_array($successorSnapshot)
        || !isset($successorSnapshot['observations'])
        || !is_array($successorSnapshot['observations'])) {
        $reason = 'rpc-unknown';
        return(false);
    }
    $parents = [];
    $targets = [];
    foreach ($manifest['files'] as $file) {
        if (!erasedataPathContains($manifest['base'], $file)
            || $file === $manifest['base']) {
            $reason = 'unsafe-path';
            return(false);
        }
        $parents["p\0" . dirname($file)] = dirname($file);
        $targets["p\0" . $file] = $file;
    }
    // Refuse an unknown capture in a job parent; otherwise a later missing
    // public name could retire a job while its private payload is still there.
    foreach ($parents as $parent) {
        $entries = $filesystem->scanDirectory($parent);
        if ($entries === false) {
            if (!erasedataPathExists($parent)) {
                continue;
            }
            $reason = 'capture-scan-failed';
            return(false);
        }
        foreach ($entries as $name) {
            if (strpos($name, '.erasedata-entry-') !== 0) {
                continue;
            }
            $root = $parent . '/' . $name;
            $original = erasedataCapturedEntryName($root);
            if ($original !== false) {
                $candidate = $parent . '/' . $original;
                if (isset($targets["p\0" . $candidate])
                    && strpos($root, erasedataCapturedEntryPrefix($candidate, $reservationKey)) === 0) {
                    continue;
                }
            } else {
                // An interrupted metadata write or removal may leave no name.
                // Only recover a shell bound to one of this job's targets.
                foreach ($targets as $target) {
                    if (strpos($root, erasedataCapturedEntryPrefix($target, $reservationKey)) === 0
                        && erasedataDiscardCompletedCapturedRoot($root, $reservationKey, $filesystem)) {
                        continue 2;
                    }
                }
            }
            $reason = 'capture-unbound';
            return(false);
        }
    }
    foreach ($targets as $file) {
        $roots = erasedataCapturedEntryRoots($file, $reservationKey, $filesystem);
        if ($roots === false || count($roots) > 1) {
            $reason = 'capture-ambiguous';
            return(false);
        }
        if (!count($roots)) {
            continue;
        }
        $info = erasedataCapturedEntryRootInfo(
            $roots[0],
            $file,
            $reservationKey,
            $filesystem,
        );
        if ($info === false) {
            $reason = 'capture-unbound';
            return(false);
        }
        $captured = $filesystem->entryIdentity($info['entry']);
        if ($captured === false) {
            // A crash after restore or after private unlink leaves this shell.
            // Never infer a new deletion from a public inode seen here.
            if ((!erasedataPathExists($file)
                    || erasedataCapturedEntryBridgeMatches(
                        $file,
                        $info['entry'],
                        $filesystem,
                    ))
                && !erasedataRemoveCapturedEntryBridge(
                    $file,
                    $info['entry'],
                    $info['root'],
                    $filesystem,
                    false,
                )) {
                $reason = 'legacy-bridge-retained';
                return(false);
            }
            if (!erasedataRemoveCapturedEntryRoot($info['root'], $filesystem)) {
                $reason = 'capture-root-retained';
                return(false);
            }
            continue;
        }
        $otherSnapshot = erasedataCleanupOtherOwnerSnapshot(
            $manifest['hash'],
            $manifest['new_hash'],
            $manifest['marker'],
            $manifest['replacement_record'],
            $reason,
            [$info['entry'], $file],
            $sizes,
        );
        if ($otherSnapshot === false) {
            return(false);
        }
        if (erasedataCleanupCaptureReferencedByName(
            $info['entry'],
            $file,
            $successorSnapshot,
            $otherSnapshot,
        )) {
            $reason = 'capture-aliased';
            return(false);
        }
        if (!erasedataCleanupRestoreCapturedFile($file, $info, $filesystem, $reason)) {
            return(false);
        }
    }
    return(true);
}

final class ErasedataCollector
{
    private $filesystem;
    private $presenceProbe;
    private $pathCollector;
    private $logger;
    private $enableForceDeletion;
    private $blockingHashLocks;
    private $nativeCapability = null;
    private $nativeIntent = null;
    private $nativeRetry = ['jobs' => [],'cursor' => '','overflow' => false];
    private $nativeAttempts = 0;
    private $nativeCursor = null;
    private $nativeFailure = null;
    private $nativeDocument = null;
    private $cleanupLogState = ['completed' => [], 'retained' => []];
    private $manifestLogState = [];
    // Set by reportRetentionsTo(); null means log directly, as the ordinary
    // schedule does.
    private $retentionSink = null;
    // The files of the list in hand that loaded downloads still use, as
    // erasedataClaimedFiles() answers, and those deleteBoundFile() kept.
    private $claimedFiles = [];
    private $keptFiles = [];
    // erasedataClaimedFiles()'s sizes of the loaded downloads' files, asked
    // once a pass.
    private $fileSizes = null;

    public function __construct(
        ErasedataFilesystemOps $filesystem,
        $presenceProbe,
        $pathCollector,
        $logger,
        $enableForceDeletion,
        $blockingHashLocks = false
    ) {
        $this->filesystem = $filesystem;
        $this->presenceProbe = $presenceProbe;
        $this->pathCollector = $pathCollector;
        $this->logger = $logger;
        $this->enableForceDeletion = $enableForceDeletion;
        $this->blockingHashLocks = $blockingHashLocks;
    }

    // Hand the retentions to the caller instead of logging them.
    //
    // Called as $sink($kind, $hash, $generation, $reason) with $kind 'manifest'
    // or 'cleanup' -- the two halves of the one rule this class states in
    // manifestLog() below. The sink belongs to the caller for the life of this
    // object; run() does not clear it, and the drain builds a fresh collector per
    // tick, so the buffer behind it is per-tick by construction.
    //
    // This object's own deduplication is per-run and both memories are cleared at
    // the top of every run(), so one pass says one line per condition. That is
    // enough only if the passes are far apart. The drain is the other shape: it
    // builds a collector on EVERY tick, ERASEDATA_DRAIN_INTERVAL apart, for as
    // long as the condition lasts, and an unchanged retention was reported again
    // on each -- about 17k identical lines a day per retained job.
    //
    // The drain already owns the answer -- erasedataDrainReportGroup() over a
    // digest it persists across ticks -- and already gives it to retirement for
    // exactly this reason. A sink lets it give the same treatment to retention
    // without this class learning anything about drain state.
    //
    // This sink preserves the legacy ordinary collector's reporting contract.
    // Native-bound records instead share the advisory native_retry memory across
    // ordinary collection, drain collection and the native-owned worker.
    public function reportRetentionsTo($sink)
    {
        $this->retentionSink = is_callable($sink) ? $sink : null;
    }

    // One hash, discovered and indexed by this call. Callers that already hold a
    // queue index use run() so the directory is scanned exactly once.
    public function collectHash($listPath, $hash)
    {
        $this->collectHashIndexed($listPath, $hash, null, null);
    }

    public function runNative($listPath, $hash, array $intent)
    {
        $this->nativeCapability = 'available';
        $intent = ErasedataManifestCodec::canonicalNativeIntent($intent);
        if ($intent === false) {
            return(false);
        }
        $this->nativeIntent = $intent;
        $this->nativeFailure = null;
        $this->nativeDocument = null;
        $result = false;
        $lock = erasedataAcquireHashLock($listPath, $hash);
        if ($lock === false) {
            return(false);
        }
        try {
            $blocker = $listPath;
            if (!erasedataResumeCapturedEntries($listPath, 'manifest-consumption', $this->filesystem, $blocker)) {
                $this->nativeFailure = 'queue-root-unresolved';
                erasedataNativeTerminalDiagnostic($blocker, $this->nativeFailure);
                return(false);
            }
            $terminalReport = function ($path, $stat, $bytes, $reason) {
                if (is_array($stat)) {
                    $this->nativeDocument = ['path' => $path,'stat' => $stat];
                }
                $this->nativeFailure = $reason;
            };
            $completed = erasedataNativeCompletedCandidates($listPath, $hash, $intent, $terminalReport, $this->filesystem);
            if (count($completed) > 1) {
                return(false);
            }
            if (!count($completed)) {
                $index = erasedataBuildCollectorIndex($listPath, $hash, $this->filesystem);
                $items = is_array($index) && isset($index[$hash]['legacy']) ? $index[$hash]['legacy'] : [];
                $matched = [];
                foreach ($items as $item) {
                    $bytes = ErasedataManifestCodec::readBoundedFile($item['path']);
                    $m = is_string($bytes) ? ErasedataManifestCodec::decodeBytes($bytes, $hash) : false;
                    if (is_array($m) && isset($m['native_intent']) && $m['native_intent'] === $intent) {
                        $matched[] = $item;
                    }
                }
                if (count($matched)) {
                    $this->nativeDocument = $matched[0];
                }
                if (count($matched) !== 1 || $matched[0]['type'] !== 'list') {
                    return(false);
                }
                $item = $matched[0];
                $this->nativeDocument = $item;
                if (!$this->consumeManifest($item['path'], $item['stat'], null)) {
                    return(false);
                }
                $completed = erasedataNativeCompletedCandidates($listPath, $hash, $intent, $terminalReport, $this->filesystem);
            }
            if (count($completed) !== 1) {
                return(false);
            }
            $this->nativeDocument = $completed[0];
            if (!erasedataNativeSyncQueue($listPath)) {
                $this->nativeFailure = 'directory-sync-failed';
                return(false);
            }
            // Incapacitate the exact application replay record before E retires.
            $result = erasedataNativeRetireJournal($listPath, $hash, $intent, $completed[0]) ? $completed[0] : false;
            return($result);
        } finally {
            if ($result === false && is_array($this->nativeDocument)) {
                $item = $this->nativeDocument;
                $bytes = isset($item['bytes']) ? $item['bytes'] : ErasedataManifestCodec::readBoundedFile($item['path']);
                $this->nativeRetention(
                    $listPath,
                    $hash,
                    $item,
                    $bytes,
                    $intent,
                    $this->nativeFailure ?? 'payload-or-terminal-metadata-unresolved',
                );
            } elseif ($result === false && $this->nativeFailure === null) {
                erasedataNativeTerminalDiagnostic($listPath . '/' . $hash . '.' . $intent['generation'], 'native-binding-unavailable');
            }
            erasedataReleaseHashLock($lock);
        }
    }

    public function run($listPath, $onlyHash = null)
    {
        $this->cleanupLogState = ['completed' => [], 'retained' => []];
        $this->manifestLogState = [];
        $this->nativeCapability = erasedataNativeCapability();
        $this->nativeAttempts = 0;
        $this->nativeCursor = null;
        $this->nativeRetry = $this->nativeCapability === 'available'
            ? erasedataNativeRetrySnapshot($listPath, User::getUser()) : ['jobs' => [],'cursor' => '','overflow' => false];
        // Seeded so the report below always names something real even if a
        // future refusal in there forgets to.
        $blocker = $listPath;
        if (!erasedataResumeCapturedEntries(
            $listPath,
            'manifest-consumption',
            $this->filesystem,
            $blocker,
            $failure,
        )) {
            // Never recommend manual cleanup of a live capture or of the queue itself.
            if ($blocker === $listPath) {
                $reason = 'the queue could not be read. Check directory access.';
            } elseif ($failure === 'busy') {
                $reason = 'the capture lock is busy. The next collection will retry.';
            } elseif ($failure === 'refused') {
                $reason = 'inspect this unresolved capture before removal.'
                    . ' Nothing in the queue runs until that directory is removed by hand.';
            } else {
                $reason = 'the capture could not be resumed.';
                $reason .= $failure === 'retry' ? ' The next collection will retry.'
                    : ' Inspect it before any manual removal. Nothing in the queue runs until the capture is resolved.';
            }
            FileUtil::toLog('erasedata: no manifest was collected for any'
                . ' torrent and no payload was deleted. key=manifest-consumption directory='
                . erasedataLogPath($blocker) . ' - ' . $reason);
            return;
        }
        if ($this->nativeCapability === 'legacy') {
            foreach (erasedataNativeLegacyStagingCandidates($listPath, $onlyHash) as $item) {
                $this->manifestLog($item['hash'], $item['path'], 'native-authority-unavailable');
            }
        }
        $index = erasedataBuildCollectorIndex($listPath, $onlyHash, $this->filesystem);
        if ($index === false) {
            return;
        }
        $terminal = [];
        $terminalReport = function ($path, $stat, $bytes, $reason) {
            $this->nativeTerminalRetention($path, $stat, $bytes, $reason);
        };
        foreach (erasedataNativeCompletedCandidates($listPath, $onlyHash, null, $terminalReport, $this->filesystem) as $completed) {
            if ($this->nativeCapability === 'available') {
                $terminal[$completed['manifest']['hash']][] = $completed;
            } else {
                $this->nativeTerminalRetention(
                    $completed['path'],
                    $completed['stat'],
                    ErasedataManifestCodec::readBoundedFile($completed['path']),
                    $this->nativeCapability === 'unconfirmed' ? 'native-capability-unconfirmed' : 'native-authority-unavailable',
                );
            }
        }
        $hashes = array_keys($index);
        if ($this->nativeCapability === 'available') {
            $hashes = erasedataNativeRetryOrder(
                array_values(array_unique(array_merge($hashes, array_keys($terminal)))),
                $this->nativeRetry['cursor'],
                time(),
            );
        }
        foreach ($hashes as $hash) {
            foreach (isset($terminal[$hash]) ? $terminal[$hash] : [] as $completed) {
                $intent = $completed['manifest']['native_intent'];
                $lock = erasedataAcquireHashLock($listPath, $hash);
                if ($lock === false) {
                    continue;
                }
                try {
                    $state = erasedataNativeCall('state', $hash, $intent);
                    if (is_array($state) && $state['phase'] === 'committed' && $state['live_relation'] === 'absent') {
                        $this->nativeStart($listPath, $hash, $completed, ErasedataManifestCodec::readBoundedFile($completed['path']), $intent);
                    } elseif (is_array($state) && in_array($state['phase'], ['missing','mismatch'], true)) {
                        $bytes = ErasedataManifestCodec::readBoundedFile($completed['path']);
                        if (erasedataNativeRemoveCompleted($completed, $this->filesystem)) {
                            erasedataNativeRetryForgetCompleted($completed, $intent['user'], true, $bytes);
                        } else {
                            $this->nativeTerminalRetention(
                                $completed['path'],
                                $completed['stat'],
                                $bytes,
                                'terminal-metadata-unlink-refused',
                                true,
                            );
                        }
                    } else {
                        $this->nativeTerminalRetention(
                            $completed['path'],
                            $completed['stat'],
                            ErasedataManifestCodec::readBoundedFile($completed['path']),
                            $state === false ? 'rpc-unknown' : 'native-not-committed',
                            true,
                        );
                    }
                } finally {
                    erasedataReleaseHashLock($lock);
                }
            }
            if (isset($index[$hash])) {
                $this->collectHashIndexed($listPath, $hash, $index[$hash], $index);
            }
        }
        if ($this->nativeCursor !== null) {
            erasedataNativeRetryCursorWrite($listPath, User::getUser(), $this->nativeCursor);
        }
        // A full pass has seen the whole queue: forget hints whose exact record
        // has left it, whichever route removed that record.
        if ($onlyHash === null && count($this->nativeRetry['jobs'])) {
            erasedataNativeRetryPruneOrphans($listPath, User::getUser());
        }
    }

    private function log($str)
    {
        if (is_callable($this->logger)) {
            call_user_func($this->logger, $str);
        }
    }

    // One unconditional, bounded, classified line per physical job that ends
    // RETAINED: the canonical hash, the generation its manifest is bound under
    // and the reason. Native rename refusals also carry a safely encoded path
    // and numeric errno. Never manifest bytes or raw rTorrent response text.
    //
    // Retention on the payload side used to go out through $this->log(), which
    // is eLog(), which the shipped $erasedebug_enabled = false silences: a
    // queue that retained every job for ever said nothing at any level an
    // operator ever looks at, and the only way to find out was to turn a debug
    // flag on and wait for it to happen again. The cleanup side of this same
    // collector already reports its retentions through the channel debug cannot
    // silence (cleanupLog() above); this is the payload side of that one rule.
    //
    // Bounded by construction: one line per hash, generation and reason, so a
    // queue holding many items of one job cannot turn one refusal into many
    // lines.
    private function manifestLog($hash, $path, $reason)
    {
        if ($reason === 'incomplete' && ErasedataFilesystemOps::lastRenameRefusalContext() !== '') {
            $reason = ErasedataFilesystemOps::lastRenameRefusalContext();
        }
        if ($this->nativeIntent !== null) {
            // The native worker persists this exact classified failure once. Do
            // not also produce a legacy daily unsafe-path notice for the same job.
            if ($this->nativeFailure === null || $this->nativeFailure === 'incomplete') {
                $this->nativeFailure = $reason;
            }
            return;
        }
        if (!is_array($this->manifestLogState)) {
            $this->manifestLogState = [];
        }
        // The generation comes out of the NAME, which carries the hash and the
        // generation and nothing else; a legacy name that carries neither
        // reports 'none' rather than leaking what it does carry.
        $parts = explode('.', basename(is_string($path) ? $path : ''));
        $generation = isset($parts[1]) && erasedataGenerationIsValid($parts[1])
            ? $parts[1] : 'none';
        $key = $hash . '|' . $generation . '|' . $reason;
        if (isset($this->manifestLogState[$key])) {
            return;
        }
        $this->manifestLogState[$key] = true;
        // The report belongs to whoever was scheduled BECAUSE of the condition.
        //
        // Two schedules run this collector and they have opposite lifetimes. The
        // ordinary one (erasedata, $garbageCheckInterval) is registered at plugin
        // init unconditionally and fires for ever, in a fresh process each time,
        // whether or not anything is retained -- so no memory this object could
        // keep would bound anything, and an un-silenceable line here is one line
        // every 15 seconds for the life of the installation. The drain
        // (erasedata-drain<User>) is armed only while an obligation exists and is
        // retired when it does not: a retained published manifest classifies as
        // 'final', keeps the retirement scan non-empty, and therefore keeps that
        // schedule alive exactly as long as there is something to say.
        //
        // So the drain reports retention and the ordinary pass says nothing --
        // which is also what this plugin did before the sink existed: there was
        // no payload retention line at all on the ordinary path.
        //
        // Publication failures retain the codec's direct report on the ordinary
        // path: legacy staging may have no drain to report for it. With a sink,
        // the codec stays quiet and this classified note goes through its memory.
        if ($this->retentionSink === null && $reason === 'native-authority-unavailable') {
            erasedataNativeTerminalDiagnostic($path, $reason);
        }
        if ($this->retentionSink !== null) {
            // The per-run key above still runs, so one tick offers one note per
            // condition; the caller decides whether the tick says anything at all.
            call_user_func(
                $this->retentionSink,
                'manifest',
                $hash,
                $generation,
                $reason,
            );
        }
    }

    private function probePresence($hash)
    {
        return(call_user_func($this->presenceProbe, $hash));
    }

    private function collectPaths($hash, $physicalOnly = false)
    {
        return(call_user_func($this->pathCollector, $hash, $physicalOnly));
    }

    // Which files of this list loaded downloads still use, asked right before
    // it is applied, and whether Delete Path removes its base whole ('force'),
    // or null when the daemon does not say: then nothing of the list is
    // applied and it is retained, classified. Delete Path is narrowed to the
    // download's own files while a loaded download lies in its base, as it
    // is or would be on disk, or uses one of its files, and while the base
    // cannot be resolved. An interrupted forced removal keeps its decision.
    // The same hash loaded again is among them; its owned paths
    // (collectPaths()) retain what it uses before a file counts as kept.
    private function sharedFiles($item, $manifest, &$reason)
    {
        $this->registerFatalReport();
        $owners = erasedataLoadedOwners($manifest['files'], $this->fileSizes, $reason);
        if ($owners === false) {
            return(null);
        }
        $requested = $manifest['force'] === 2;
        $force = $requested && $this->enableForceDeletion && !empty($manifest['multi']);
        // ErasedataManifestCodec owns the base-directory rule via keep_base.
        $ownDir = !empty($manifest['multi']) && empty($manifest['keep_base']);
        $intent = $force ? $this->readDirectoryIntent($item) : null;
        $sharedBase = $force && !$ownDir && $intent === null;
        $narrowed = false;
        if ($force && !$sharedBase && $intent === null) {
            $base = $this->filesystem->pathIdentity($manifest['base']);
            $narrowed = count($owners['claimed']) || !is_array($base)
                || count(erasedataDownloadsUnder($base['path'], $manifest['base'], $owners['downloads']));
        }
        return([
            'claimed' => $owners['claimed'],
            'force' => $force && !$sharedBase && !$narrowed,
            'force_disabled' => $requested && !$force && $ownDir,
            'narrowed' => $narrowed,
            'shared_base' => $sharedBase,
            'own_dir' => $ownDir,
        ]);
    }

    // A fatal error while the loaded downloads are read -- an exhausted
    // memory_limit above all -- would end the pass with its lists queued and
    // say nothing. Say it once, from this process only. Both readers,
    // sharedFiles() and consumeCleanupManifest(), register it. Some PHP
    // builds run no shutdown function after an exhausted memory_limit: Ondřej
    // Surý's 7.4.33-31 and 8.1.34-9 exit 1 at once. There the lists wait
    // without this line.
    private function registerFatalReport()
    {
        static $registered = false;
        if ($registered) {
            return;
        }
        $registered = true;
        $pid = getmypid();
        register_shutdown_function(function () use ($pid) {
            $error = error_get_last();
            if (getmypid() === $pid && is_array($error) && $error['type'] === E_ERROR) {
                FileUtil::toLog('erasedata: the collector stopped on a fatal error; its lists stay queued'
                    . ' reason=collector-fatal memory_limit=' . ini_get('memory_limit'));
            }
        });
    }

    // Resolve intermediate directories from owned descriptors. File deletion
    // uses the bound path; directory reservations need their own race guard.
    // A missing component is distinct from an unprovable lookup: old jobs whose
    // parents are already gone still finish as no-ops.
    private function containedParent($path, $base, $baseReference, $physicalBase, $item)
    {
        if ($baseReference === false) {
            $missing = $this->filesystem->pathIdentity($path);
            return(is_array($missing) && empty($missing['exists'])
                ? ['state' => 'missing'] : ['state' => 'unsafe']);
        }
        if ($base === '/' ? ($path === '/' || $path[0] !== '/')
            : (!erasedataPathContains($base, $path) || $path === $base)) {
            return(['state' => 'unsafe']);
        }
        $relative = substr($path, $base === '/' ? 1 : strlen($base) + 1);
        $pieces = explode('/', $relative);
        array_pop($pieces);
        $reference = $baseReference;
        $owned = false;
        $logicalParent = $base;
        foreach ($pieces as $piece) {
            $logicalParent .= '/' . $piece;
            $candidate = $reference['path'] . '/' . $piece;
            $identity = $this->filesystem->entryIdentity($candidate);
            if (is_array($identity) && !empty($identity['is_link'])) {
                $recovery = $this->trustedNonForceRecoveryLink($logicalParent, $item);
                if ($owned) {
                    $this->filesystem->closeDirectoryReference($reference);
                }
                $missing = $this->filesystem->pathIdentity($path);
                return($recovery && is_array($missing) && empty($missing['exists'])
                    ? ['state' => 'missing'] : ['state' => 'unsafe']);
            }
            if (!is_array($identity)) {
                $absent = $this->filesystem->pathIdentity($candidate);
                if ($owned) {
                    $this->filesystem->closeDirectoryReference($reference);
                }
                $logical = $this->filesystem->pathIdentity($path);
                return(is_array($absent) && empty($absent['exists'])
                    && is_array($logical) && empty($logical['exists'])
                    ? ['state' => 'missing'] : ['state' => 'unsafe']);
            }
            if (empty($identity['is_dir']) || !empty($identity['is_link'])) {
                if ($owned) {
                    $this->filesystem->closeDirectoryReference($reference);
                }
                return(['state' => 'unsafe']);
            }
            $next = $this->filesystem->openDirectoryReference($candidate, $identity);
            if (!is_array($next) || !isset($next['path'])) {
                if ($owned) {
                    $this->filesystem->closeDirectoryReference($reference);
                }
                return(['state' => 'unsafe']);
            }
            if ($owned) {
                $this->filesystem->closeDirectoryReference($reference);
            }
            $reference = $next;
            $owned = true;
            $bound = $this->filesystem->pathIdentity($reference['path']);
            if (!is_array($bound) || empty($bound['exists'])
                || !erasedataSameStatIdentity($bound['stat'], $identity['lstat'])
                || ($physicalBase !== '/'
                    && !erasedataPathContains($physicalBase, $bound['path']))) {
                $this->filesystem->closeDirectoryReference($reference);
                return(['state' => 'unsafe']);
            }
        }
        $bound = $this->filesystem->pathIdentity($reference['path']);
        if (!is_array($bound) || empty($bound['exists'])
            || ($physicalBase !== '/'
                && !erasedataPathContains($physicalBase, $bound['path']))) {
            if ($owned) {
                $this->filesystem->closeDirectoryReference($reference);
            }
            return(['state' => 'unsafe']);
        }
        return(['state' => 'pinned', 'reference' => $reference,
            'owned' => $owned, 'path' => $reference['path'] . '/' . FileUtil::getFileName($path)]);
    }

    private function pinnedBaseParent($path)
    {
        $logicalParent = dirname($path);
        $public = $this->filesystem->pathIdentity($logicalParent);
        $entry = $this->filesystem->entryIdentity($logicalParent);
        if (!is_array($public) || empty($public['exists']) || !is_array($entry)) {
            return(['state' => 'unsafe']);
        }
        $expected = !empty($entry['is_link'])
            ? $this->filesystem->targetIdentity($logicalParent) : $entry;
        if (!is_array($expected) || empty($expected['is_dir'])) {
            return(['state' => 'unsafe']);
        }
        $reference = $this->filesystem->openDirectoryReference(
            $logicalParent,
            $expected,
        );
        if (!is_array($reference) || !isset($reference['path'])) {
            return(['state' => 'unsafe']);
        }
        $bound = $this->filesystem->pathIdentity($reference['path']);
        $expectedStat = isset($expected['stat'])
            ? $expected['stat'] : $expected['lstat'];
        if (!is_array($bound) || empty($bound['exists'])
            || !erasedataSameStatIdentity($bound['stat'], $expectedStat)
            || $bound['path'] !== $public['path']) {
            $this->filesystem->closeDirectoryReference($reference);
            return(['state' => 'unsafe']);
        }
        return(['state' => 'pinned', 'reference' => $reference,
            'owned' => true, 'path' => $reference['path'] . '/' . FileUtil::getFileName(rtrim($path, '/'))]);
    }

    private function publicParentMatchesReference($path, $reference)
    {
        $public = $this->filesystem->pathIdentity(dirname($path));
        $bound = $this->filesystem->pathIdentity($reference['path']);
        return(is_array($public) && !empty($public['exists'])
            && is_array($bound) && !empty($bound['exists'])
            && erasedataSameStatIdentity($public['stat'], $bound['stat'])
            && $public['path'] === $bound['path']);
    }

    private function trustedNonForceRecoveryLink($path, $item)
    {
        $layout = erasedataRecoveryLinkLayout($path, $this->filesystem);
        if (!is_array($layout) || !isset($layout['reservationRoot'])
            || !is_string($layout['reservationRoot'])
            || strpos(
                basename($layout['reservationRoot']),
                basename(erasedataDirectoryReservationPrefix($path, $item)),
            ) !== 0) {
            return(false);
        }
        $recovery = erasedataRecoveryLinkTarget($path, $this->filesystem, null, $item);
        return(is_array($recovery) && !empty($recovery['safe']));
    }

    // This marker is outside the obligation queue, whose scan treats any
    // unfamiliar entry as a reason to keep the drain armed.
    private function unsafeManifestReportDirectory($item)
    {
        return(dirname(dirname($item)));
    }

    private function unsafeManifestReportName($item)
    {
        return('.erasedata-unsafe-' . hash('sha256', $item) . '-');
    }

    private function unsafeManifestReportPrefix($item)
    {
        return($this->unsafeManifestReportDirectory($item) . '/' . $this->unsafeManifestReportName($item));
    }

    private function clearUnsafeManifestReports($item, $except = null)
    {
        $prefix = $this->unsafeManifestReportPrefix($item);
        // The directory is the profile's own bytes: list it, never glob() it.
        $paths = erasedataDirectoryMatches(
            $this->unsafeManifestReportDirectory($item),
            $this->unsafeManifestReportName($item),
            '.notice',
        );
        if (!is_array($paths)) {
            return;
        }
        foreach ($paths as $path) {
            if ($path !== $except
                && preg_match('/^(?:intent-|escaped-)?[0-9]{8}\.notice$/D', substr($path, strlen($prefix)))) {
                @unlink($path);
            }
        }
    }

    private function logUnsafeManifestPath($item, $reason = 'unsafe-path')
    {
        $intent = $reason === 'directory-intent-unresolved';
        $escaped = $reason === 'escaped-path-ambiguous';
        if (!$intent && !$escaped) {
            $reason = 'unsafe-path';
        }
        $hash = preg_match('/^([0-9A-Fa-f]{40})/D', basename($item), $matches)
            ? strtoupper($matches[1]) : '';
        $this->manifestLog($hash, $item, $reason);
        $this->log('Retain ' . $reason . ' manifest ' . basename($item));
        if ($this->retentionSink !== null || $this->nativeIntent !== null) {
            return;
        }

        // A legacy manifest can have no drain. The ordinary 15-second pass must
        // report its refusal without writing the same line on every tick. An
        // exclusive day marker is durable across processes and retries tomorrow.
        $prefix = $this->unsafeManifestReportPrefix($item);
        $marker = $prefix . ($intent ? 'intent-' : ($escaped ? 'escaped-' : '')) . gmdate('Ymd') . '.notice';
        if ($intent) {
            $line = 'erasedata: directory-intent-unresolved ' . basename($item)
                . ' retained; inspect ' . basename($this->directoryIntentPath($item));
        } elseif ($escaped) {
            $line = 'erasedata: escaped-path-ambiguous ' . basename($item) . ' for ' . $hash
                . ' retained; an unmarked manifest path with a backslash may be an older release\'s'
                . ' escaped spelling, so no file is deleted; remove the payload by hand, then this manifest';
        } else {
            $line = 'erasedata: unsafe-path ' . basename($item)
                . ' retained; cannot verify the listed parent or a private capture within the base';
        }
        $handle = @fopen($marker, 'xb');
        if (is_resource($handle)) {
            FileUtil::toLog($line);
            // A zero-byte marker after a crash is retried, never treated as a
            // successful report that could hide this refusal until tomorrow.
            @fwrite($handle, '1');
            @fflush($handle);
            @fclose($handle);
            $this->clearUnsafeManifestReports($item, $marker);
            return;
        }
        $stat = @lstat($marker);
        if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0100000
            || $stat['size'] !== 1) {
            FileUtil::toLog($line . '; diagnostic marker unavailable');
        }
    }

    // One outstanding directory capture per manifest. The queue marker survives a
    // process exit even when a renamed parent makes the private shell unreachable
    // through the public path on the next pass.
    private function directoryIntentPath($item)
    {
        return(dirname($item) . '/.erasedata-rmdir-intent-' . hash('sha256', $item));
    }

    private function readDirectoryIntent($item)
    {
        $path = $this->directoryIntentPath($item);
        $before = $this->filesystem->entryIdentity($path);
        if ($before === false) {
            $missing = $this->filesystem->pathIdentity($path);
            return(is_array($missing) && empty($missing['exists']) ? null : false);
        }
        if (empty($before['is_file']) || !empty($before['is_link'])) {
            return(false);
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return(false);
        }
        $opened = @fstat($handle);
        $bytes = ErasedataManifestCodec::readBoundedHandle($handle, 16384);
        $closed = @fclose($handle);
        $after = $this->filesystem->entryIdentity($path);
        if (!is_array($opened) || !is_array($after) || !$closed
            || !erasedataSameStatIdentity($before['lstat'], $opened)
            || !erasedataSameEntryIdentity($before, $after)
            || !is_string($bytes)) {
            return(false);
        }
        $record = JSON::decodeBytes($bytes);
        if (!is_array($record) || array_keys($record) !== [
            'version', 'manifest', 'logical', 'parent', 'parentDev', 'parentIno',
            'targetDev', 'targetIno', 'phase', 'reservation']
            || !in_array($record['version'], [1, 2], true)
            || !is_string($record['manifest']) || strlen($record['manifest']) !== 64
            || !is_string($record['logical']) || $record['logical'] === ''
            || !is_string($record['parent']) || $record['parent'] === ''
            || !is_string($record['parentDev']) || !is_string($record['parentIno'])
            || !(is_null($record['targetDev']) || is_string($record['targetDev']))
            || !(is_null($record['targetIno']) || is_string($record['targetIno']))
            || !in_array($record['phase'], $record['version'] === 1
                ? ['prepared', 'captured', 'completed']
                : ['prepared', 'captured', 'deleting', 'completed'], true)
            || !(is_null($record['reservation'])
                || (is_string($record['reservation'])
                    && preg_match(
                        '/^\.erasedata-rmdir-[a-f0-9]{64}-[0-9]+-[0-9]+-[a-f0-9]{32}$/D',
                        $record['reservation'],
                    ) === 1))
            || ($record['phase'] === 'prepared' && $record['reservation'] !== null)
            || ($record['phase'] === 'captured' && $record['reservation'] === null)
            || ($record['version'] === 1 && $record['phase'] === 'completed'
                && $record['reservation'] === null)) {
            return(false);
        }
        return($record);
    }

    private function prepareDirectoryIntent($item, $manifestDigest, $logical, $parent, $forced = false)
    {
        $boundParent = $this->filesystem->pathIdentity($parent['reference']['path']);
        if (!is_array($boundParent) || empty($boundParent['exists'])) {
            return(false);
        }
        $current = $this->readDirectoryIntent($item);
        if ($current === false) {
            return(false);
        }
        $entry = $this->filesystem->entryIdentity($parent['path']);
        if (is_array($current)) {
            $reservations = erasedataDirectoryReservations(
                $parent['path'],
                $item,
                $this->filesystem,
                $logical,
            );
            if ($reservations === false || count($reservations) > 1
                || ($current['reservation'] !== null && count($reservations) === 1
                    && basename($reservations[0]) !== $current['reservation'])) {
                return(false);
            }
            // A forced capture can still hold the directory in its second slot.
            // The forced replay checks that slot before accepting a missing first one.
            if ($current['phase'] === 'captured'
                && (count($reservations) === 0
                    || (!$forced && !erasedataPathExists(
                        erasedataReservationDataPath($reservations[0]),
                    )))) {
                return(false);
            }
            if ($current['phase'] === 'completed'
                && (is_array($entry)
                    || (count($reservations) === 1 && erasedataPathExists(
                        erasedataReservationDataPath($reservations[0]),
                    )))) {
                return(false);
            }
            if ($current['phase'] === 'prepared'
                && ((count($reservations) === 0
                    && ($current['targetDev'] === null ? is_array($entry)
                        : (!is_array($entry)
                            || $current['targetDev'] !== (string) $entry['dev']
                            || $current['targetIno'] !== (string) $entry['ino'])))
                    || (count($reservations) === 1
                        && !erasedataPathExists(erasedataReservationDataPath(
                            $reservations[0],
                        )) && $current['targetDev'] !== null
                        && !is_array($entry)))) {
                return(false);
            }
            if ($current['manifest'] !== $manifestDigest
                || $current['logical'] !== $logical
                || $current['parent'] !== $boundParent['path']
                || $current['parentDev'] !== (string) $boundParent['stat']['dev']
                || $current['parentIno'] !== (string) $boundParent['stat']['ino']) {
                return(false);
            }
            if (is_array($entry)) {
                if (!empty($entry['is_link'])) {
                    $forcedLinkMatches = $current['targetDev'] === (string) $entry['dev']
                        && $current['targetIno'] === (string) $entry['ino'];
                    if ($forced && !$forcedLinkMatches
                        && $current['version'] === 2
                        && in_array($current['phase'], ['captured', 'deleting'], true)
                        && $current['reservation'] !== null) {
                        $layout = erasedataRecoveryLinkLayout(
                            $parent['path'],
                            $this->filesystem,
                            $logical,
                        );
                        $forcedLinkMatches = is_array($layout)
                            && $layout['reservationRoot'] === dirname($parent['path'])
                                . '/' . $current['reservation']
                            && $layout['dev'] === $current['targetDev']
                            && $layout['ino'] === $current['targetIno'];
                    }
                    if ($current['targetDev'] === null
                        || ($forced ? !$forcedLinkMatches
                            : !$this->trustedNonForceRecoveryLink($logical, $item))) {
                        return(false);
                    }
                } elseif ($current['targetDev'] === null
                    || $current['targetDev'] !== (string) $entry['dev']
                    || $current['targetIno'] !== (string) $entry['ino']) {
                    return(false);
                }
            }
            return(true);
        }
        $record = ['version' => 2, 'manifest' => $manifestDigest,
            'logical' => $logical, 'parent' => $boundParent['path'],
            'parentDev' => (string) $boundParent['stat']['dev'],
            'parentIno' => (string) $boundParent['stat']['ino'],
            'targetDev' => is_array($entry) ? (string) $entry['dev'] : null,
            'targetIno' => is_array($entry) ? (string) $entry['ino'] : null,
            'phase' => 'prepared', 'reservation' => null];
        $bytes = JSON::encodeBytes($record, JSON_UNESCAPED_SLASHES);
        return(is_string($bytes)
            && erasedataWriteDurableFile($this->directoryIntentPath($item), $bytes)
            && $this->readDirectoryIntent($item) === $record);
    }

    private function markDirectoryIntentPhase(
        $item,
        $manifestDigest,
        $logical,
        $reservation,
        $phase
    ) {
        $record = $this->readDirectoryIntent($item);
        if (!is_array($record) || $record['manifest'] !== $manifestDigest
            || $record['logical'] !== $logical) {
            return(false);
        }
        $name = is_null($reservation) ? null : basename($reservation);
        if ($phase === 'verify-missing') {
            if ($record['reservation'] !== null
                && $record['reservation'] !== $name) {
                return(false);
            }
            $path = $record['parent'] . '/' . FileUtil::getFileName($logical);
            $entry = $this->filesystem->entryIdentity($path);
            $observed = $this->filesystem->pathIdentity($path);
            if ($entry === false
                && (!is_array($observed) || !empty($observed['exists']))) {
                return(false);
            }
            if ($record['phase'] === 'completed') {
                return($entry === false);
            }
            if ($record['phase'] === 'deleting') {
                $private = is_null($reservation) ? null
                    : erasedataReservationDataPath($reservation);
                $linkTarget = is_null($reservation) ? null
                    : erasedataReservationDataPath(
                        erasedataLogicalReservationPath($reservation, $logical),
                    );
                return($entry === false || ($private !== null
                    && erasedataReservationLinkMatches(
                        $path,
                        $private,
                        $this->filesystem,
                        $linkTarget,
                    )));
            }
            if ($record['phase'] !== 'prepared') {
                return(false);
            }
            return($record['targetDev'] === null ? $entry === false
                : is_array($entry) && empty($entry['is_link'])
                    && $record['targetDev'] === (string) $entry['dev']
                    && $record['targetIno'] === (string) $entry['ino']);
        }
        // An old captured record never passes verify-missing; only a v2
        // deleting record may advance after its private name has disappeared.
        if ($phase === 'finish-missing') {
            return($record['phase'] !== 'deleting'
                || $this->markDirectoryIntentPhase(
                    $item,
                    $manifestDigest,
                    $logical,
                    $reservation,
                    'completed',
                ));
        }
        if ($record['phase'] === $phase
            || ($phase === 'captured' && $record['phase'] === 'deleting')) {
            return($record['reservation'] === $name);
        }
        if ($phase === 'verify-deleting' || $phase === 'verify-captured') {
            return($record['version'] === 2
                && 'verify-' . $record['phase'] === $phase
                && $record['reservation'] === $name);
        }
        if ($record['reservation'] !== null && $record['reservation'] !== $name) {
            return(false);
        }
        if (($phase === 'captured' && $record['phase'] !== 'prepared')
            || ($phase === 'deleting'
                && !($record['phase'] === 'captured'
                    || ($record['phase'] === 'prepared' && $name === null)))
            || ($phase === 'completed'
                && !in_array($record['phase'], ['captured', 'deleting'], true))) {
            return(false);
        }
        if ($phase === 'deleting') {
            $record['version'] = 2;
        }
        $record['phase'] = $phase;
        $record['reservation'] = $name;
        $bytes = JSON::encodeBytes($record, JSON_UNESCAPED_SLASHES);
        return(is_string($bytes)
            && erasedataWriteDurableFile($this->directoryIntentPath($item), $bytes)
            && $this->readDirectoryIntent($item) === $record);
    }

    private function clearDirectoryIntent($item, $manifestDigest, $logical)
    {
        $record = $this->readDirectoryIntent($item);
        if (!is_array($record) || $record['manifest'] !== $manifestDigest
            || $record['logical'] !== $logical) {
            return(false);
        }
        $path = $this->directoryIntentPath($item);
        return($this->filesystem->unlink($path)
            && $this->readDirectoryIntent($item) === null);
    }

    private function completeBoundDirectory(
        $item,
        $manifestDigest,
        $logical,
        $parent,
        $ownedPaths
    ) {
        $logicalEntry = $this->filesystem->entryIdentity($logical);
        $boundEntry = $this->filesystem->entryIdentity($parent['path']);
        if ((is_array($logicalEntry) !== is_array($boundEntry))
            || (is_array($logicalEntry)
                && !erasedataSameEntryIdentity($logicalEntry, $boundEntry))
            || !$this->publicParentMatchesReference($logical, $parent['reference'])) {
            $this->logUnsafeManifestPath($item);
            return(false);
        }
        if (erasedataPathTouchesOwnedPaths($logical, $ownedPaths)
            || erasedataPathTouchesOwnedPaths($parent['path'], $ownedPaths)) {
            $this->log('Retain active dir ' . $logical);
            return(false);
        }
        if (!$this->prepareDirectoryIntent(
            $item,
            $manifestDigest,
            $logical,
            $parent,
        )) {
            $this->logUnsafeManifestPath($item, 'directory-intent-unresolved');
            return(false);
        }
        $existed = erasedataPathExists($parent['path']);
        $markPhase = function ($reservation, $phase) use ($item, $manifestDigest, $logical) {
            return($this->markDirectoryIntentPhase(
                $item,
                $manifestDigest,
                $logical,
                $reservation,
                $phase,
            ));
        };
        $parentGuard = function () use ($logical, $parent) {
            return($this->publicParentMatchesReference(
                $logical,
                $parent['reference'],
            ));
        };
        $finished = erasedataCompleteNonForceDirectory(
            $parent['path'],
            $item,
            $this->filesystem,
            $logical,
            $markPhase,
            $parentGuard,
        );
        if (!$this->publicParentMatchesReference($logical, $parent['reference'])) {
            $this->logUnsafeManifestPath($item, 'directory-intent-unresolved');
            return(false);
        }
        if (!$finished || !$this->clearDirectoryIntent(
            $item,
            $manifestDigest,
            $logical,
        )) {
            $this->logUnsafeManifestPath($item, 'directory-intent-unresolved');
            $this->log('FAIL delete dir ' . $logical);
            return(false);
        }
        $this->log($existed && erasedataPathExists($parent['path'])
            ? 'Leave unrelated dir ' . $logical
            : 'Successfully delete dir ' . $logical);
        return(true);
    }

    private function completeBoundForcedDirectory(
        $item,
        $manifestDigest,
        $logical,
        $parent,
        $ownedPaths
    ) {
        $logicalEntry = $this->filesystem->entryIdentity($logical);
        $boundEntry = $this->filesystem->entryIdentity($parent['path']);
        if ((is_array($logicalEntry) !== is_array($boundEntry))
            || (is_array($logicalEntry)
                && !erasedataSameEntryIdentity($logicalEntry, $boundEntry))
            || !$this->publicParentMatchesReference($logical, $parent['reference'])) {
            $this->logUnsafeManifestPath($item);
            return(false);
        }
        if (erasedataPathTouchesOwnedPaths($logical, $ownedPaths)
            || erasedataPathTouchesOwnedPaths($parent['path'], $ownedPaths)) {
            $this->log('Retain active forced directory ' . $logical);
            return(false);
        }
        if (!$this->prepareDirectoryIntent(
            $item,
            $manifestDigest,
            $logical,
            $parent,
            true,
        )) {
            $this->logUnsafeManifestPath($item, 'directory-intent-unresolved');
            return(false);
        }
        $guard = function () use ($logical, $parent) {
            return($this->publicParentMatchesReference(
                $logical,
                $parent['reference'],
            ));
        };
        $markPhase = function ($reservation, $phase) use ($item, $manifestDigest, $logical) {
            return($this->markDirectoryIntentPhase(
                $item,
                $manifestDigest,
                $logical,
                $reservation,
                $phase,
            ));
        };
        $finished = erasedataCompleteForcedDirectory(
            $parent['path'],
            $item,
            $this->filesystem,
            $logical,
            $guard,
            $markPhase,
        );
        if ($finished && erasedataPathExists($parent['path'])) {
            $finished = false;
        }
        if ($finished) {
            $intent = $this->readDirectoryIntent($item);
            if (!is_array($intent) || (in_array($intent['phase'], ['captured', 'deleting'], true)
                && !$markPhase($intent['reservation'], 'completed'))) {
                $finished = false;
            }
        }
        // Completion is tied to the bound target, even if the public parent
        // changed after traversal began. Retain the manifest until it returns.
        if (!$guard()) {
            $this->logUnsafeManifestPath($item, 'directory-intent-unresolved');
            return(false);
        }
        if (!$finished || !$this->clearDirectoryIntent(
            $item,
            $manifestDigest,
            $logical,
        )) {
            $this->logUnsafeManifestPath($item, 'directory-intent-unresolved');
            $this->log('FAIL force delete dir ' . $logical);
            return(false);
        }
        $this->log('Successfully forced delete dir ' . $logical);
        return(true);
    }

    // A bridge left by an interrupted capture names a private entry. Only
    // the existing signed capture for this item can resume through that link.
    private function contributionState($bound, $entry, $item, $expected)
    {
        if (erasedataContributionFile($entry) === $expected) {
            return 'match';
        }
        $roots = erasedataCapturedEntryRoots($bound, $item, $this->filesystem);
        if ($roots === []) {
            return 'changed';
        }
        if (!is_array($roots) || count($roots) !== 1 || empty($entry['is_link'])) {
            return 'unresolved';
        }
        $info = erasedataCapturedEntryRootInfo($roots[0], $bound, $item, $this->filesystem);
        if (!is_array($info) || !erasedataCapturedEntryBridgeMatches($bound, $info['entry'], $this->filesystem)) {
            return 'unresolved';
        }
        $captured = $this->filesystem->entryIdentity($info['entry']);
        return ($captured === false || erasedataContributionFile($captured) === $expected) ? 'match' : 'unresolved';
    }

    // Null is a terminal keep of a replaced contribution. A failed capture
    // still returns false, so it remains queued under its original binding.
    private function deleteBoundFile($logical, $bound, $item, $ownedPaths, $expectedFile)
    {
        $entry = $this->filesystem->entryIdentity($bound);
        $publicEntry = $this->filesystem->entryIdentity($logical);
        if ((is_array($entry) !== is_array($publicEntry))
            || (is_array($entry) && !erasedataSameEntryIdentity($entry, $publicEntry))) {
            $this->log('Retain changed public file ' . $logical);
            return(false);
        }
        if (!is_array($entry)) {
            if (erasedataPathExists($bound)) {
                $this->log('Retain unresolved file ' . $logical);
                return(false);
            }
            if ($this->filesystem->unlinkCapturedEntry($bound, null, $item)) {
                $this->log('Successfully delete file ' . $logical);
                return(true);
            }
            $this->log('FAIL resume captured file ' . $logical);
            return(false);
        }
        if ($expectedFile !== null) {
            $state = $this->contributionState($bound, $entry, $item, $expectedFile);
            if ($state === 'changed') {
                return(null);
            }
            if ($state === 'unresolved') {
                $this->logUnsafeManifestPath($item);
                return(false);
            }
        }
        if (erasedataPathTouchesOwnedPaths($logical, $ownedPaths)
            || erasedataPathTouchesOwnedPaths($bound, $ownedPaths)) {
            $this->log('Retain active file ' . $logical);
            return(false);
        }
        // Another loaded download uses this file: keeping it completes the
        // entry, or the job would be retried for as long as that one stays.
        if (array_key_exists($logical, $this->claimedFiles)) {
            $this->log('Keep shared file ' . $logical);
            $this->keptFiles[$logical] = true;
            return(true);
        }
        if (empty($entry['is_link'])) {
            $identity = $this->filesystem->pathIdentity($bound);
            if ($identity === false) {
                $this->log('Retain unresolved file ' . $logical);
                return(false);
            }
            if (empty($identity['exists'])) {
                $this->log('Retain identity-changed file ' . $logical);
                return(false);
            }
            if (!empty($entry['is_dir'])) {
                $this->log('Retain directory in file manifest ' . $logical);
                return(false);
            }
        }
        if ($this->filesystem->unlinkCapturedEntry($bound, $entry, $item)) {
            $this->log('Successfully delete file ' . $logical);
            return(true);
        }
        $this->log('FAIL Delete file ' . $logical);
        return(false);
    }

    private function parseOneItem($item, $manifest, $ownedPaths, $manifestDigest, array $shared)
    {
        $this->log('*** Parse item ' . $item);
        // Callers hand over a record the codec already normalized; nothing here
        // reassembles or re-parses the physical manifest bytes.
        if (!is_array($manifest) || !isset($manifest['version'])) {
            return(false);
        }
        // An unknown or unreadable owned-path set is an empty one here; every
        // caller below hands the same normalized array to the owned-path owner.
        if (!is_array($ownedPaths)) {
            $ownedPaths = [];
        }

        $dirs = [];
        $complete = true;
        $force_delete = $shared['force'];
        $is_multi = !empty($manifest['multi']);
        $bindings = $manifest['contributions'] ?? [];
        $base_path = $bindings ? rtrim($manifest['base'], '/') : $manifest['base'];
        $keptContributions = [];
        $files = $manifest['files'];
        $this->claimedFiles = $shared['claimed'];
        $this->keptFiles = [];

        $baseReference = false;
        $physicalBase = null;
        $baseState = 'unsafe';
        if (!$force_delete && $is_multi) {
            $baseIdentity = $this->filesystem->pathIdentity($base_path);
            $baseEntry = $this->filesystem->entryIdentity($base_path);
            if (is_array($baseIdentity) && empty($baseIdentity['exists'])
                && $baseEntry === false) {
                $baseState = 'missing';
            } elseif (is_array($baseEntry) && !empty($baseEntry['is_link'])
            && !is_array($baseIdentity)) {
                $recovery = erasedataRecoveryLinkTarget($base_path, $this->filesystem, null, $item);
                if (is_array($recovery) && !empty($recovery['safe'])
                    && empty($recovery['exists'])) {
                    $baseState = 'recovery';
                }
            } elseif (is_array($baseIdentity) && !empty($baseIdentity['exists'])
                && is_array($baseEntry)) {
                $expected = !empty($baseEntry['is_link'])
                    ? $this->filesystem->targetIdentity($base_path) : $baseEntry;
                if (is_array($expected) && !empty($expected['is_dir'])) {
                    $baseReference = $this->filesystem->openDirectoryReference(
                        $base_path,
                        $expected,
                    );
                    if (is_array($baseReference) && isset($baseReference['path'])) {
                        $boundBase = $this->filesystem->pathIdentity($baseReference['path']);
                        $expectedStat = isset($expected['stat'])
                            ? $expected['stat'] : $expected['lstat'];
                        if (is_array($boundBase) && !empty($boundBase['exists'])
                            && erasedataSameStatIdentity($boundBase['stat'], $expectedStat)
                            && $boundBase['path'] === $baseIdentity['path']) {
                            $physicalBase = $boundBase['path'];
                            $baseState = 'pinned';
                        } else {
                            $this->filesystem->closeDirectoryReference($baseReference);
                            $baseReference = false;
                        }
                    }
                }
            }
        } elseif (!$is_multi) {
            $rootEntry = $this->filesystem->entryIdentity('/');
            if (is_array($rootEntry) && !empty($rootEntry['is_dir'])
                && empty($rootEntry['is_link'])) {
                $baseReference = $this->filesystem->openDirectoryReference('/', $rootEntry);
                if (is_array($baseReference) && isset($baseReference['path'])) {
                    $boundRoot = $this->filesystem->pathIdentity($baseReference['path']);
                    if (is_array($boundRoot) && !empty($boundRoot['exists'])
                        && erasedataSameStatIdentity($boundRoot['stat'], $rootEntry['lstat'])
                        && $boundRoot['path'] === '/') {
                        $physicalBase = '/';
                        $baseState = 'pinned';
                    } else {
                        $this->filesystem->closeDirectoryReference($baseReference);
                        $baseReference = false;
                    }
                }
            }
        }
        if (!$force_delete || !$is_multi) {
            foreach ($files as $index => $file) {
                $binding = $bindings[$index] ?? null;
                if ($binding !== null) {
                    $directory = erasedataContributionDirectory($manifest, $this->filesystem, $unresolved);
                    $identity = erasedataContributionParent($file, $directory, $this->filesystem, $unresolved);
                    if ($unresolved) {
                        // A temporary lookup failure can hide our own unfinished capture.
                        $this->logUnsafeManifestPath($item);
                        $complete = false;
                        continue;
                    }
                    if ($binding['parent'] !== $identity) {
                        $keptContributions[] = $file;
                        continue;
                    }
                }
                if ($is_multi) {
                    $dir = $base_path;
                    $relative = substr($file, strlen($base_path) + 1);
                    $pieces = explode('/', $relative);
                    for ($i = 0; $i < count($pieces) - 1; $i++) {
                        $dir .= '/' . $pieces[$i];
                        $dirs[] = $dir;
                    }
                    if ($baseState === 'unsafe') {
                        $parent = ['state' => 'unsafe'];
                    } elseif ($baseState === 'recovery') {
                        $missing = $this->filesystem->pathIdentity($file);
                        $parent = is_array($missing) && empty($missing['exists'])
                            ? ['state' => 'missing'] : ['state' => 'unsafe'];
                    } else {
                        $parent = $this->containedParent(
                            $file,
                            $base_path,
                            $baseReference,
                            $physicalBase,
                            $item,
                        );
                    }
                    if ($parent['state'] === 'unsafe') {
                        $this->logUnsafeManifestPath($item);
                        $complete = false;
                        continue;
                    }
                    if ($parent['state'] === 'missing') {
                        $this->log('Successfully delete file ' . $file);
                        continue;
                    }
                    $bound = $parent['path'];
                } else {
                    $parent = $baseState === 'pinned'
                        ? $this->containedParent($file, '/', $baseReference, '/', $item)
                        : ['state' => 'unsafe'];
                    if ($parent['state'] === 'unsafe') {
                        $this->logUnsafeManifestPath($item);
                        $complete = false;
                        continue;
                    }
                    if ($parent['state'] === 'missing') {
                        $this->log('Successfully delete file ' . $file);
                        continue;
                    }
                    $bound = $parent['path'];
                }
                $deleted = $this->deleteBoundFile($file, $bound, $item, $ownedPaths, $binding['file'] ?? null);
                if ($deleted === null) {
                    $keptContributions[] = $file;
                } elseif (!$deleted) {
                    $complete = false;
                    // Later directory probes reset the shared operation context.
                    // Preserve the first actual refusal at this failure boundary.
                    if ($this->nativeIntent !== null) {
                        $this->manifestLog($manifest['hash'], $item, 'incomplete');
                    }
                }
                if (!empty($parent['owned'])) {
                    $this->filesystem->closeDirectoryReference($parent['reference']);
                }
            }
        }
        if ($is_multi) {
            if ($force_delete) {
                $parent = $this->pinnedBaseParent($base_path);
                if ($parent['state'] !== 'pinned') {
                    $missing = $this->filesystem->pathIdentity($base_path);
                    if (is_array($missing) && empty($missing['exists'])
                        && $this->readDirectoryIntent($item) === null) {
                        $this->log('Successfully forced delete dir ' . $base_path);
                    } else {
                        $this->logUnsafeManifestPath($item);
                        $complete = false;
                    }
                } else {
                    if (!$this->completeBoundForcedDirectory(
                        $item,
                        $manifestDigest,
                        $base_path,
                        $parent,
                        $ownedPaths,
                    )) {
                        $complete = false;
                    }
                    $this->filesystem->closeDirectoryReference($parent['reference']);
                }
            } else {
                // A replaced tree is no longer ours to clean up, even if a
                // daemon path also contributed one of its empty parents.
                $preserve = [];
                $pending = $keptContributions ? $this->readDirectoryIntent($item) : null;
                $resume = $pending['logical'] ?? null;
                foreach ($keptContributions as $key => $file) {
                    $parents = [];
                    for ($dir = dirname($file); $dir !== $base_path && $dir !== '/'; $dir = dirname($dir)) {
                        $parents[$dir] = true;
                    }
                    if ($resume !== null && ($resume === $base_path || isset($parents[$resume]))) {
                        // This job already captured the directory. Resume through
                        // the bound intent checks before cleaning its ancestors.
                        unset($keptContributions[$key]);
                        for ($dir = $resume; $dir !== $base_path; $dir = dirname($dir)) {
                            $dirs[] = $dir;
                        }
                    } else {
                        $preserve += $parents;
                    }
                }
                $dirs = array_diff(array_unique($dirs), array_keys($preserve));
                usort($dirs, "sortByLevel");
                foreach ($dirs as $dir) {
                    $parent = $baseState === 'pinned'
                        ? $this->containedParent(
                            $dir,
                            $base_path,
                            $baseReference,
                            $physicalBase,
                            $item,
                        )
                        : ['state' => $baseState === 'missing' ? 'missing' : 'unsafe'];
                    if ($parent['state'] === 'unsafe') {
                        $this->logUnsafeManifestPath($item);
                        $complete = false;
                        continue;
                    }
                    if ($parent['state'] === 'missing') {
                        if ($this->readDirectoryIntent($item) !== null) {
                            $this->logUnsafeManifestPath($item, 'directory-intent-unresolved');
                            $complete = false;
                        }
                        continue;
                    }
                    if (!$this->completeBoundDirectory(
                        $item,
                        $manifestDigest,
                        $dir,
                        $parent,
                        $ownedPaths,
                    )) {
                        $complete = false;
                    }
                    if (!empty($parent['owned'])) {
                        $this->filesystem->closeDirectoryReference($parent['reference']);
                    }
                }
                if ($keptContributions) {
                    $this->log('Kept dir ' . $base_path . ' after a changed plugin file');
                } elseif (empty($shared['own_dir'])) {
                    $this->log('Kept dir ' . $base_path . ', not a directory of its own');
                } elseif ($baseState === 'unsafe') {
                    $this->logUnsafeManifestPath($item);
                    $complete = false;
                } elseif (erasedataPathTouchesOwnedPaths($base_path, $ownedPaths)) {
                    $this->log('Retain active dir ' . $base_path);
                    $complete = false;
                } else {
                    $parent = $this->pinnedBaseParent($base_path);
                    if ($parent['state'] !== 'pinned') {
                        $this->logUnsafeManifestPath($item);
                        $complete = false;
                    } else {
                        if (!$this->completeBoundDirectory(
                            $item,
                            $manifestDigest,
                            $base_path,
                            $parent,
                            $ownedPaths,
                        )) {
                            $complete = false;
                        }
                        $this->filesystem->closeDirectoryReference($parent['reference']);
                    }
                }
            }
        }
        if (is_array($baseReference)) {
            $this->filesystem->closeDirectoryReference($baseReference);
        }
        if ($complete && $bindings && $this->readDirectoryIntent($item) !== null) {
            $this->logUnsafeManifestPath($item, 'directory-intent-unresolved');
            $complete = false;
        }
        if ($complete) {
            if ($keptContributions) {
                FileUtil::toLog('erasedata: kept ' . count($keptContributions) . ' plugin file(s) for ' . $manifest['hash']
                    . ' reason=contribution-identity-changed');
            }
            $this->reportSharedFiles($manifest['hash'], $shared);
        }
        $this->claimedFiles = $this->keptFiles = [];
        return($complete);
    }

    // One unconditional classified line per kind of keep, once the job is
    // complete: counts and hashes, never a path (paths go to eLog()).
    private function reportSharedFiles($hash, array $shared)
    {
        if (!empty($shared['shared_base'])) {
            FileUtil::toLog('erasedata: the base path of ' . $hash . ' is not a directory of its own;'
                . ' only its own files are deleted reason=shared-base-path');
        }
        if ($shared['narrowed']) {
            FileUtil::toLog('erasedata: Delete Path of ' . $hash . ' removed only its own files, because another'
                . ' loaded torrent lies in its directory or uses its files reason=delete-path-narrowed');
        }
        if (!count($this->keptFiles)) {
            return;
        }
        $users = [];
        foreach (array_intersect_key($shared['claimed'], $this->keptFiles) as $hashes) {
            $users += $hashes;
        }
        FileUtil::toLog('erasedata: kept ' . count($this->keptFiles) . ' file(s) of ' . $hash
            . ' claimed by ' . count($users) . ' loaded torrent(s) reason=shared-with-loaded-torrent');
    }

    private function quarantineUnverifiedManifest($path, $expectedStat, $hash)
    {
        $token = erasedataPrivateToken();
        $aside = $token === false ? false : $path . '.' . $token . '.unverified';
        $current = $this->filesystem->entryIdentity($path);
        $stat = is_array($current) ? $current['lstat'] : false;
        if ($aside === false || is_link($path) || !is_array($stat)
            || !erasedataSameStatIdentity($expectedStat, $stat)
            || !$this->filesystem->renameNoReplace($path, $aside)) {
            FileUtil::toLog('erasedata: unverified-legacy-list ' . basename($path)
                . ' for ' . $hash . ' could not be quarantined; original manifest and payload retained');
            return(false);
        }
        $quarantined = $this->filesystem->renamedEntryIdentity($aside);
        $asideStat = is_array($quarantined) ? $quarantined['lstat'] : false;
        if (!is_array($asideStat) || !erasedataSameStatIdentity($expectedStat, $asideStat)
            || erasedataPathExists($path)) {
            FileUtil::toLog('erasedata: unverified-legacy-list ' . basename($path)
                . ' for ' . $hash . ' has uncertain quarantine state; payload retained; inspect '
                . basename($aside));
            return(false);
        }
        FileUtil::toLog('erasedata: unverified-legacy-list ' . basename($path)
            . ' for ' . $hash . ' moved to ' . basename($aside)
            . '; payload retained for manual inspection');
        return(true);
    }

    private function quarantinePlaintextCandidate($item)
    {
        if ($item['type'] !== 'list') {
            return(null);
        }
        $path = $item['path'];
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return(null);
        }
        $stat = @fstat($handle);
        $identity = $this->filesystem->entryIdentity($path);
        $current = is_array($identity) ? $identity['lstat'] : false;
        if (is_link($path) || !is_array($stat) || !is_array($current)
            || !erasedataSameStatIdentity($stat, $item['stat'])
            || !erasedataSameStatIdentity($stat, $current)) {
            @fclose($handle);
            return(null);
        }
        // Every current writer starts JSON with '{'. A one-byte peek keeps
        // normal jobs on their existing single-read path.
        $first = @fread($handle, 1);
        if ($first === '{') {
            @fclose($handle);
            return(null);
        }
        @rewind($handle);
        $bytes = ErasedataManifestCodec::readBoundedHandle($handle);
        if (!is_string($bytes) || !ErasedataManifestCodec::isUnverifiedPlaintext($bytes)) {
            @fclose($handle);
            return(null);
        }
        $result = $this->quarantineUnverifiedManifest($path, $stat, $item['hash']);
        @fclose($handle);
        return($result);
    }

    private function consumeManifest($path, $expectedStat, $ownedPaths)
    {
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            return(false);
        }
        $stat = @fstat($handle);
        $pathIdentity = $this->filesystem->entryIdentity($path);
        $pathStat = is_array($pathIdentity) ? $pathIdentity['lstat'] : false;
        if (is_link($path) || !is_array($stat) || !is_array($pathStat) || !is_array($expectedStat)
            || $stat['dev'] !== $expectedStat['dev'] || $stat['ino'] !== $expectedStat['ino']
            || $stat['dev'] !== $pathStat['dev'] || $stat['ino'] !== $pathStat['ino']) {
            @fclose($handle);
            return(false);
        }
        $hash = preg_match('/^([0-9A-Fa-f]{40})/D', basename($path), $m) ? $m[1] : '';
        $bytes = ErasedataManifestCodec::readBoundedHandle($handle);
        if (is_string($bytes) && ErasedataManifestCodec::isUnverifiedPlaintext($bytes)) {
            // Keep the inode open while moving the exact entry out of the
            // collector namespace. A missing no-replace helper retains it.
            $quarantined = $this->quarantineUnverifiedManifest($path, $stat, $hash);
            @fclose($handle);
            return($quarantined);
        }
        $manifest = is_string($bytes)
            ? ErasedataManifestCodec::decodeBytes($bytes, $hash) : false;
        if ($manifest === false || !isset($manifest['operation'])
            || $manifest['operation'] !== ErasedataManifestCodec::OPERATION_REMOVE_PAYLOAD) {
            @fclose($handle);
            return(false);
        }
        if ($this->nativeCapability === 'legacy'
            && $manifest['version'] === ErasedataManifestCodec::BOUND_PAYLOAD_VERSION) {
            $this->manifestLog($hash, $path, 'native-authority-unavailable');
            @fclose($handle);
            return(false);
        }
        if ($this->nativeCapability !== 'legacy'
            && (!erasedataNativeManifestStatSafe($stat) || $manifest['version'] !== ErasedataManifestCodec::BOUND_PAYLOAD_VERSION
                || $this->nativeIntent === null || $manifest['native_intent'] !== $this->nativeIntent)) {
            $this->manifestLog($hash, $path, erasedataNativeManifestStatRefusal($stat) ?? 'native-binding-mismatch');
            @fclose($handle);
            return(false);
        }
        // Written before manifests said their paths are the daemon's own bytes
        // and holding a backslash: the path may be the parser's escaped spelling
        // of a '"' or '\' (AUD-ESC-03), which can name a sibling spelled that
        // way rather than the payload, and the owned paths of a returning
        // download no longer share that spelling. No spelling is deleted and
        // nothing is unescaped; the manifest stays and is reported.
        if (!empty($manifest['paths_ambiguous'])) {
            $this->logUnsafeManifestPath($path, 'escaped-path-ambiguous');
            @fclose($handle);
            return(false);
        }
        $reason = null;
        $shared = $this->sharedFiles($path, $manifest, $reason);
        if ($shared === null) {
            $this->manifestLog($hash, $path, $reason);
            @fclose($handle);
            return(false);
        }
        $complete = $this->parseOneItem($path, $manifest, $ownedPaths, hash('sha256', $bytes), $shared);
        if (!$complete && $this->nativeIntent !== null && $this->nativeFailure === null) {
            $this->manifestLog($hash, $path, 'incomplete');
        }
        // $stat is the fstat of the handle this function still holds open, so the
        // deletion below is bound to the exact inode that was decoded.
        if ($this->nativeIntent !== null) {
            // Keep authority bytes through journal retirement and a lost finish
            // reply. This terminal name is never a payload-consumption candidate.
            $terminal = $path . '.completed';
            $renamed = $complete && erasedataSameStatIdentity($stat, @lstat($path))
                && $this->filesystem->renameNoReplace($path, $terminal);
            $published = $renamed ? $this->filesystem->renamedEntryIdentity($terminal) : false;
            $ret = is_array($published) && erasedataSameStatIdentity($stat, $published['lstat'])
                && erasedataNativeSyncQueue(dirname($path));
            // Once renamed, the document lives under its terminal name. The
            // retention key is computed from the bytes this handle decoded, so it
            // is the key the next pass and the finished worker use for this record
            // even if the new name cannot be read back now.
            if ($renamed && is_array($this->nativeDocument) && $this->nativeDocument['path'] === $path) {
                $this->nativeDocument = ['path' => $terminal, 'stat' => $stat, 'bytes' => $bytes];
            }
            if (!$ret && $complete) {
                $reason = !$renamed && erasedataPathExists($terminal)
                    ? 'terminal-publication-destination-occupied' : 'terminal-publication-unresolved';
                $this->nativeFailure = $reason;
                // Name the document where it now lives.
                erasedataNativeTerminalDiagnostic($renamed ? $terminal : $path, $reason);
            }
        } else {
            $ret = $complete && $this->filesystem->unlinkCapturedEntry($path, $stat, 'manifest-consumption');
        }
        @fclose($handle);
        // Only a pending list can repeat the fallback. Native recovery after
        // a successful rename handles the terminal record without this pass.
        if ($shared['force_disabled'] && ($this->nativeIntent !== null ? $renamed : $ret)) {
            FileUtil::toLog('erasedata: Delete Path of ' . $hash
                . ' used file-by-file removal reason=contribution-force-disabled');
        }
        if ($ret) {
            $this->clearUnsafeManifestReports($path);
        }
        return($ret);
    }

    private function cleanupSuccessorPaths($newHash)
    {
        $presence = $this->probePresence($newHash);
        if ($presence === ERASEDATA_TORRENT_ABSENT) {
            return([]);
        }
        if ($presence !== ERASEDATA_TORRENT_PRESENT) {
            return(false);
        }
        $paths = $this->collectPaths($newHash, true);
        return($paths === false || !isset($paths['files']) || !is_array($paths['files']) ? false : $paths['files']);
    }

    private function cleanupLog($hash, $state, $reason = null, $jobPath = '', $jobKey = null, $manifest = null)
    {
        if ($reason === 'capture-failed' && ErasedataFilesystemOps::lastRenameRefusalContext() !== '') {
            $reason = ErasedataFilesystemOps::lastRenameRefusalContext();
        }
        if (!is_array($this->cleanupLogState)) {
            $this->cleanupLogState = ['completed' => [], 'retained' => []];
        }
        $key = $hash . '|' . ($jobKey === null ? $jobPath : $jobKey);
        if ($state === 'complete') {
            if (isset($this->cleanupLogState['completed'][$key])) {
                return;
            }
            $this->cleanupLogState['completed'][$key] = true;
            // Retired obligations are useful at the normal log level. The plan
            // size includes missing or protected entries, not only deleted files.
            try {
                FileUtil::toLog('erasedata: cleanup complete old=' . $hash
                    . (is_array($manifest) ? ' new=' . $manifest['new_hash'] . ' planned_entries=' . count($manifest['files'])
                        : ' recovered=token-only')
                    . ' job=' . $jobKey);
            } catch (Throwable $e) {
                // A failed diagnostic cannot interrupt collection of later jobs.
            }
            return;
        }
        if (isset($this->cleanupLogState['retained'][$key])) {
            return;
        }
        $this->cleanupLogState['retained'][$key] = true;
        if (is_string($reason) && ($reason === 'restore-unverified'
            || strpos($reason, 'restore-uncertain') === 0
            || strpos($reason, 'phase-unknown') === 0)) {
            $reason .= ' job=' . basename($jobPath);
        }
        // The cleanup half of the one rule manifestLog() names. 'unreadable-manifest'
        // and 'generation-mismatch' are healed by no retry and pruned by nothing, so
        // on the drain's schedule this line repeated for the life of the daemon.
        if ($this->retentionSink !== null) {
            // 'none', and not a parse that happens to fail: a cleanup job is named
            // <hash>.cleanup.<digits>.<token>, and that number is not a manifest
            // generation -- erasedataParseCollectorCandidate() matches it as
            // [0-9]+ where a generation is 16 lowercase hex. There is no
            // generation to report here, so the note says so.
            call_user_func(
                $this->retentionSink,
                'cleanup',
                $hash,
                'none',
                $reason === null ? 'unspecified' : $reason,
            );
            return;
        }
        FileUtil::toLog('erasedata: cleanup retained ' . $hash . ' ' . $reason);
    }

    private function cleanupEmptyParent($dir, $reservationKey, $manifest, &$reason)
    {
        $reservations = erasedataDirectoryReservations(
            $dir,
            $reservationKey,
            $this->filesystem,
        );
        if ($reservations === false || count($reservations) > 1) {
            $reason = 'legacy-capture-retained';
            return(false);
        }
        $restoredIdentity = null;
        if (count($reservations)) {
            $encoded = erasedataReservationEncodedIdentity(
                $reservations[0],
                $dir,
                $reservationKey,
            );
            $skipParent = false;
            if (!erasedataCleanupRestoreReservation(
                $dir,
                $reservations[0],
                $reservationKey,
                $this->filesystem,
                $reason,
                $skipParent,
            )) {
                return(false);
            }
            if ($skipParent) {
                return(true);
            }
            $restoredIdentity = $encoded;
        }
        if (is_link($dir)) {
            $target = $this->filesystem->readLink($dir);
            if (is_string($target) && strpos(
                $target,
                erasedataDirectoryReservationPrefix($dir, $reservationKey),
            ) === 0) {
                $reason = 'legacy-bridge-retained';
                return(false);
            }
            return(true);
        }
        if (!erasedataPathExists($dir)) {
            return(true);
        }
        // Resolved once: the reservation below moves the directory away.
        $expected = $this->filesystem->pathIdentity($dir);
        if (!is_dir($dir) || !is_array($expected) || empty($expected['exists'])) {
            $reason = 'unsafe-path';
            return(false);
        }
        $owners = erasedataCleanupOtherOwnerSnapshot(
            $manifest['hash'],
            $manifest['new_hash'],
            $manifest['marker'],
            $manifest['replacement_record'],
            $ownerRefusal,
            [],
            $this->fileSizes,
        );
        $state = erasedataCleanupParentOwnerState($owners, $dir, $expected['path']);
        if ($state === 'unknown') {
            $reason = $ownerRefusal === null ? 'rpc-unknown' : $ownerRefusal;
            return(false);
        }
        if ($state === 'claimed') {
            return(true);
        }
        $entries = $this->filesystem->scanDirectory($dir);
        if ($entries === false) {
            $reason = 'unsafe-path';
            return(false);
        }
        if (count(array_diff($entries, ['.', '..'])) > 0) {
            return(true);
        }
        $before = $this->filesystem->entryIdentity($dir);
        if (!is_array($before) || empty($before['is_dir'])
            || ($restoredIdentity !== null
                && (!is_array($restoredIdentity)
                    || (string) $before['dev'] !== $restoredIdentity['device']
                    || (string) $before['ino'] !== $restoredIdentity['inode']))
            || $before['dev'] !== $expected['lstat']['dev']
            || $before['ino'] !== $expected['lstat']['ino']
            || !erasedataSameFilesystemEntry(
                $expected,
                $this->filesystem->pathIdentity($dir),
            )) {
            $reason = 'unsafe-path';
            return(false);
        }
        $reservation = erasedataDirectoryReservationPath($dir, $reservationKey, $expected);
        if ($reservation === false || !erasedataProtectPrivateParent($reservation)
            || !$this->filesystem->makeDirectory($reservation, 0700)) {
            $reason = 'capture-failed';
            return(false);
        }
        if (!erasedataCreatePrivateMarker($reservation, $reservationKey)) {
            $this->filesystem->removeDirectory($reservation);
            $reason = 'capture-failed';
            return(false);
        }
        $reserved = erasedataReservationDataPath($reservation);
        if (!$this->filesystem->rename($dir, $reserved)) {
            erasedataRemoveReservationContainer(
                $reservation,
                $dir,
                $reservationKey,
                $this->filesystem,
            );
            $reason = 'capture-failed';
            return(false);
        }
        $captured = $this->filesystem->renamedEntryIdentity($reserved);
        if (!is_array($captured) || !erasedataSameEntryIdentity($before, $captured)
            || !erasedataReservationHasEncodedIdentity(
                $reservation,
                $dir,
                $reservationKey,
            )) {
            $skipParent = false;
            if (!erasedataCleanupRestoreReservation(
                $dir,
                $reservation,
                $reservationKey,
                $this->filesystem,
                $reason,
                $skipParent,
            )) {
                return(false);
            }
            return(true); // A different directory is not this job's parent.
        }
        $postOwners = erasedataCleanupOtherOwnerSnapshot(
            $manifest['hash'],
            $manifest['new_hash'],
            $manifest['marker'],
            $manifest['replacement_record'],
            $ownerRefusal,
            [],
            $this->fileSizes,
        );
        $postState = erasedataCleanupParentOwnerState($postOwners, $dir, $expected['path']);
        if ($postState !== 'unclaimed') {
            $skipParent = false;
            if (!erasedataCleanupRestoreReservation(
                $dir,
                $reservation,
                $reservationKey,
                $this->filesystem,
                $reason,
                $skipParent,
            )) {
                return(false);
            }
            if ($postState === 'claimed') {
                return(true);
            }
            $reason = $ownerRefusal === null ? 'rpc-unknown' : $ownerRefusal;
            return(false);
        }
        $after = $this->filesystem->scanDirectory($reserved);
        if (!is_array($after) || count(array_diff($after, ['.', '..'])) > 0
            || erasedataPathExists($dir)
            || !erasedataSameEntryIdentity(
                $captured,
                $this->filesystem->entryIdentity($reserved),
            )) {
            if (!erasedataPathExists($dir)) {
                $skipParent = false;
                if (!erasedataCleanupRestoreReservation(
                    $dir,
                    $reservation,
                    $reservationKey,
                    $this->filesystem,
                    $reason,
                    $skipParent,
                )) {
                    return(false);
                }
            }
            $reason = 'unsafe-path';
            return(false);
        }
        if (!erasedataCleanupMarkPhase($reservation, 'delete')) {
            $reason = 'phase-write-failed';
            return(false);
        }
        if (!$this->filesystem->removeDirectory($reserved)) {
            $skipParent = false;
            if (!erasedataCleanupRestoreReservation(
                $dir,
                $reservation,
                $reservationKey,
                $this->filesystem,
                $reason,
                $skipParent,
            )) {
                return(false);
            }
            $reason = 'rmdir-failure';
            return(false);
        }
        if (!erasedataCleanupRemoveReservationContainer(
            $reservation,
            $dir,
            $reservationKey,
            $this->filesystem,
        )) {
            $reason = 'capture-root-retained';
            return(false);
        }
        return(true);
    }

    // $downloads: the other downloads the file was found unclaimed among.
    private function cleanupCapturedFile(
        $file,
        $current,
        $expected,
        $reservationKey,
        $manifest,
        $successorFiles,
        $downloads,
        &$reason
    ) {
        $original = $this->filesystem->entryIdentity($file);
        if (!is_array($original) || (empty($original['is_file']) && empty($original['is_link']))) {
            $reason = 'capture-identity';
            return(false);
        }
        if (!empty($original['is_link'])) {
            $original['link'] = $this->filesystem->readLink($file);
            if (!is_string($original['link'])) {
                $reason = 'capture-identity';
                return(false);
            }
        }
        $root = erasedataCreateCapturedEntryRoot(
            $file,
            $reservationKey,
            $original,
            $this->filesystem,
        );
        if ($root === false) {
            $reason = 'capture-failed';
            return(false);
        }
        $entry = erasedataCapturedEntryDataPath($root);
        if (!$this->filesystem->rename($file, $entry)) {
            erasedataRemoveCapturedEntryRoot($root, $this->filesystem);
            $reason = 'capture-failed';
            return(false);
        }
        $info = erasedataCapturedEntryRootInfo(
            $root,
            $file,
            $reservationKey,
            $this->filesystem,
        );
        if ($info === false) {
            $reason = 'capture-unbound';
            return(false);
        }
        if (!erasedataCleanupCapturedFileMatches(
            $entry,
            $expected,
            $original,
            $this->filesystem,
            true,
        )) {
            if (!erasedataCleanupRestoreCapturedFile($file, $info, $this->filesystem, $reason)) {
                return(false);
            }
            $reason = 'capture-identity';
            return(false);
        }

        // Rebuild both authorities while the public name is absent. The old
        // snapshots were only permission to begin capture, never to unlink.
        $postOwners = erasedataCleanupOtherOwnerSnapshot(
            $manifest['hash'],
            $manifest['new_hash'],
            $manifest['marker'],
            $manifest['replacement_record'],
            $ownerRefusal,
            [],
            $this->fileSizes,
        );
        $postPaths = $this->cleanupSuccessorPaths($manifest['new_hash']);
        $postSuccessorReason = null;
        $postSuccessor = is_array($postPaths) && $postPaths === $successorFiles
            ? erasedataCleanupSuccessorSnapshot($postPaths, $this->filesystem, $postSuccessorReason) : false;
        $owner = $postOwners === false ? 'unknown' : 'unclaimed';
        // While the file is captured no stat() reaches it through its public
        // name, so no download can be seen using it. One that came, or changed
        // its directory or number of files, since the file was found unclaimed
        // may: the file is restored and asked about again.
        foreach ($owner === 'unclaimed' ? $postOwners['downloads'] : [] as $hash => $download) {
            if (!isset($downloads[$hash]) || $downloads[$hash] !== $download) {
                $owner = 'changed';
            }
        }
        if ($postSuccessor === false) {
            $owner = 'unknown';
        } else {
            foreach ($postSuccessor['observations'] as $observation) {
                $alias = erasedataExactFileAlias($current, $observation['identity']);
                if ($alias === ERASEDATA_FILE_ALIAS_SAME) {
                    $owner = 'claimed';
                } elseif ($alias === ERASEDATA_FILE_ALIAS_UNKNOWN) {
                    $owner = 'unknown';
                }
            }
        }
        if ($owner !== 'unclaimed') {
            if (!erasedataCleanupRestoreCapturedFile(
                $file,
                $info,
                $this->filesystem,
                $reason,
            )) {
                return(false);
            }
            if ($owner === 'changed') {
                $owner = erasedataCleanupOtherOwnerState(erasedataCleanupOtherOwnerSnapshot(
                    $manifest['hash'],
                    $manifest['new_hash'],
                    $manifest['marker'],
                    $manifest['replacement_record'],
                    $ownerRefusal,
                    [$file],
                    $this->fileSizes,
                ), $file);
                if ($owner === 'unclaimed') {
                    $ownerRefusal = erasedataOwnerRefusal('changed');
                }
            }
            if ($owner === 'claimed') {
                return(true);
            }
            $reason = $ownerRefusal !== null
                ? $ownerRefusal
                : ($postSuccessorReason === 'successor-changing' ? 'successor-changing' : 'rpc-unknown');
            return(false);
        }
        $matchReason = null;
        if (erasedataPathExists($file)
            || !erasedataCleanupSuccessorSnapshotStillMatches(
                $postSuccessor,
                $this->filesystem,
                $matchReason,
            )
            || !erasedataCleanupCapturedFileMatches(
                $entry,
                $expected,
                $original,
                $this->filesystem,
            )) {
            if (!erasedataPathExists($file)
                && !erasedataCleanupRestoreCapturedFile($file, $info, $this->filesystem, $reason)) {
                return(false);
            }
            $reason = $matchReason === null ? 'unsafe-path' : $matchReason;
            return(false);
        }
        if (!$this->filesystem->unlink($entry) || erasedataPathExists($entry)) {
            if (!erasedataCleanupRestoreCapturedFile($file, $info, $this->filesystem, $reason)) {
                return(false);
            }
            $reason = 'unlink-failure';
            return(false);
        }
        if (!erasedataRemoveCapturedEntryRoot($root, $this->filesystem)) {
            $reason = 'capture-root-retained';
            return(false);
        }
        return(true);
    }

    private function consumeCleanupManifest($path, $expectedStat, $hash, $token, $jobKey = null)
    {
        $this->registerFatalReport();
        $artifact = null;
        $manifest = erasedataReadCleanupManifest(
            $path,
            $expectedStat,
            $hash,
            $artifact,
            $this->filesystem,
        );
        if ($manifest === false || !erasedataCleanupCommittedPairStillMatches(
            $artifact,
            $token,
            $hash,
            $this->filesystem,
        )) {
            $this->cleanupLog($hash, 'retained', 'unreadable-manifest', $path, $jobKey);
            return(false);
        }
        if (!erasedataRepairExactCleanupTokenMode($token['candidate']['path'], $token['candidate']['stat'])
            || !erasedataCleanupCommittedPairStillMatches($artifact, $token, $hash, $this->filesystem)) {
            $this->cleanupLog($hash, 'retained', 'unreadable-manifest', $path, $jobKey);
            return(false);
        }
        $successorFiles = $this->cleanupSuccessorPaths($manifest['new_hash']);
        if ($successorFiles === false) {
            $this->cleanupLog($hash, 'retained', 'rpc-unknown', $path, $jobKey);
            return(false);
        }
        $snapshotReason = null;
        $successorSnapshot = erasedataCleanupSuccessorSnapshot($successorFiles, $this->filesystem, $snapshotReason);
        if ($successorSnapshot === false) {
            $this->cleanupLog($hash, 'retained', $snapshotReason === null ? 'unsafe-path' : $snapshotReason, $path, $jobKey);
            return(false);
        }
        // The successor probe can take long enough for a same-inode manifest rewrite.
        // Re-read exact bytes before an obsolete target can be authorized from them.
        if (!erasedataCleanupCommittedPairStillMatches($artifact, $token, $hash, $this->filesystem)) {
            $this->cleanupLog($hash, 'retained', 'unreadable-manifest', $path, $jobKey);
            return(false);
        }
        // Cleanup captures live beside payload targets, not in the queue directory.
        // Preflight their aliases against the stable successor snapshot before a
        // missing public name can satisfy the exact job.
        $resumeReason = null;
        if (!erasedataResumeCleanupCapturedTargets(
            $manifest,
            $path,
            $successorSnapshot,
            $this->filesystem,
            $resumeReason,
            $this->fileSizes,
        )) {
            $this->cleanupLog(
                $hash,
                'retained',
                $resumeReason === null ? 'unlink-failure' : $resumeReason,
                $path,
                $jobKey,
            );
            return(false);
        }
        // Recovery can restore a public inode. Read other ownership after it,
        // while keeping the original successor observation as the comparison
        // baseline: accepting a changed successor here would authorize stale
        // deletion.
        $otherSnapshot = erasedataCleanupOtherOwnerSnapshot(
            $manifest['hash'],
            $manifest['new_hash'],
            $manifest['marker'],
            $manifest['replacement_record'],
            $ownerRefusal,
            $manifest['files'],
            $this->fileSizes,
        );
        if ($otherSnapshot === false) {
            $this->cleanupLog($hash, 'retained', $ownerRefusal, $path, $jobKey);
            return(false);
        }
        $complete = true;
        $reason = null;
        $actions = [];
        foreach ($manifest['files'] as $file) {
            if (!erasedataPathContains($manifest['base'], $file) || $file === $manifest['base']) {
                $complete = false;
                $reason = 'unsafe-path';
                break;
            }
            $current = erasedataCleanupCurrentIdentity($file);
            if ($current === false) {
                $complete = false;
                $reason = 'unsafe-path';
                break;
            }
            if (empty($current['exists'])) {
                continue;
            }
            $expected = isset($manifest['identities'][$file]) ? $manifest['identities'][$file] : null;
            if (!is_array($expected) || !isset($expected['canonical'])) {
                $complete = false;
                $reason = 'unreadable-manifest';
                break;
            }
            if ($current['path'] !== $expected['canonical']) {
                $complete = false;
                $reason = 'unsafe-path';
                break;
            }
            if (!erasedataCleanupIdentityMatches($expected, $current)) {
                continue;
            } // A replacement object satisfies the old object's obligation.
            if (erasedataCleanupOtherOwnerState($otherSnapshot, $file) === 'claimed') {
                continue;
            } // A present third-owner claim intentionally protects this path.
            $key = erasedataCleanupExactIdentityKey($current);
            if ($key === false) {
                $complete = false;
                $reason = 'unsafe-path';
                break;
            }
            $aliasObservation = null;
            if (isset($successorSnapshot['by_identity'][$key])) {
                foreach ($successorSnapshot['by_identity'][$key] as $observationKey) {
                    if (!isset($successorSnapshot['observations'][$observationKey]['identity'])) {
                        $complete = false;
                        $reason = 'unsafe-path';
                        break 2;
                    }
                    $alias = erasedataExactFileAlias(
                        $current,
                        $successorSnapshot['observations'][$observationKey]['identity'],
                    );
                    if ($alias === ERASEDATA_FILE_ALIAS_UNKNOWN) {
                        $complete = false;
                        $reason = 'unsafe-path';
                        break 2;
                    }
                    if ($alias === ERASEDATA_FILE_ALIAS_SAME) {
                        $aliasObservation = $observationKey;
                    }
                }
            }
            $actions[] = ['file' => $file, 'expected' => $expected,
                'alias_observation' => $aliasObservation];
        }
        // Revalidate every successor before starting the batch. Each capture also
        // rebuilds ownership while the obsolete file's public name is absent.
        $matchReason = null;
        if ($complete && !erasedataCleanupSuccessorSnapshotStillMatches(
            $successorSnapshot,
            $this->filesystem,
            $matchReason,
        )) {
            $complete = false;
            $reason = $matchReason === null ? 'unsafe-path' : $matchReason;
        }
        if ($complete) {
            foreach ($actions as $action) {
                $current = erasedataCleanupCurrentIdentity($action['file']);
                if (!erasedataCleanupIdentityMatches($action['expected'], $current)) {
                    $complete = false;
                    $reason = 'unlink-failure';
                    break;
                }
                if (!is_null($action['alias_observation'])) {
                    $observation = $successorSnapshot['observations'][$action['alias_observation']];
                    $supporterReason = null;
                    $supporter = erasedataCleanupSuccessorObservation(
                        $observation['path'],
                        $this->filesystem,
                        $supporterReason,
                    );
                    if ($supporter === false) {
                        $complete = false;
                        $reason = $supporterReason === null ? 'unsafe-path' : $supporterReason;
                        break;
                    }
                    if (!erasedataCleanupSuccessorObservationMatches($observation['identity'], $supporter)
                        || erasedataExactFileAlias($current, $supporter) !== ERASEDATA_FILE_ALIAS_SAME) {
                        $complete = false;
                        $reason = 'successor-changing';
                        break;
                    }
                    continue;
                }
                $captured = $this->filesystem->entryIdentity($action['file']);
                if (!is_array($captured)
                    || !erasedataSameStatIdentity($captured['lstat'], $current['lstat'])
                    || !$this->cleanupCapturedFile(
                        $action['file'],
                        $current,
                        $action['expected'],
                        $path,
                        $manifest,
                        $successorFiles,
                        $otherSnapshot['downloads'],
                        $reason,
                    )) {
                    $complete = false;
                    if ($reason === null) {
                        $reason = 'unlink-failure';
                    }
                    break;
                }
            }
        }
        if ($complete) {
            foreach (erasedataCleanupParents($manifest) as $dir) {
                if (!$this->cleanupEmptyParent($dir, $path, $manifest, $reason)) {
                    $complete = false;
                    break;
                }
            }
        }
        if (!$complete) {
            $this->cleanupLog($hash, 'retained', ($reason === null ? 'unsafe-path' : $reason), $path, $jobKey);
            return(false);
        }
        $filesystem = $this->filesystem;
        $consumed = erasedataUnlinkExactStagedFile(
            $path,
            $artifact['candidate']['stat'],
            function () use ($artifact, $token, $hash, $filesystem) {
                return(erasedataCleanupCommittedPairStillMatches($artifact, $token, $hash, $filesystem));
            },
            $filesystem,
        );
        if (!$consumed) {
            $this->cleanupLog($hash, 'retained', 'unreadable-manifest', $path, $jobKey);
            return(false);
        }
        $consumed = erasedataUnlinkExactStagedFile(
            $token['candidate']['path'],
            $token['candidate']['stat'],
            function () use ($token, $filesystem) {
                return(erasedataCleanupTokenStillMatches($token, $filesystem));
            },
            $filesystem,
        );
        if (!$consumed) {
            $this->cleanupLog($hash, 'retained', 'unreadable-manifest', $path, $jobKey);
            return(false);
        }
        $this->cleanupLog($hash, 'complete', null, $path, $jobKey, $manifest);
        return(true);
    }

    // The queue index is read before this hash's lock. A checker replacement
    // that held the lock publishes its cleanup token, and another collector
    // may finish a job, in between. Only the cleanup entries are compared: a
    // staged cleanup (tmp) or a published token (list) that changed, or a
    // staged cleanup whose token now exists, makes the view stale. Legacy
    // candidates and malformed entries are not compared.
    private function hashIndexStale($hashIndex)
    {
        $cleanup = isset($hashIndex['cleanup']) && is_array($hashIndex['cleanup'])
            ? $hashIndex['cleanup'] : [];
        foreach ($cleanup as $items) {
            $staged = isset($items['tmp']) && is_array($items['tmp']) ? $items['tmp'] : [];
            $tokens = isset($items['list']) && is_array($items['list']) ? $items['list'] : [];
            // Plain lstat: this only decides whether to read the hash again,
            // and keeps the scripted identity seam's call order unchanged.
            foreach (array_merge($staged, $tokens) as $item) {
                clearstatcache(true, $item['path']);
                if (!erasedataSameStatIdentity($item['stat'], @lstat($item['path']))) {
                    return(true);
                }
            }
            if (count($staged) === 1 && !count($tokens)
                && erasedataPathExists(substr($staged[0]['path'], 0, -4) . '.list')) {
                return(true);
            }
        }
        return(false);
    }

    private function collectHashIndexed($listPath, $hash, $hashIndex, $index)
    {
        if ($this->nativeCapability === null) {
            $this->nativeCapability = erasedataNativeCapability();
        }
        ErasedataFilesystemOps::clearRenameRefusal();
        $lock = erasedataAcquireHashLock($listPath, $hash, !$this->blockingHashLocks);
        if ($lock === false) {
            return;
        }
        // Read a stale hash again under its lock; an unchanged one keeps the
        // single queue scan of this pass.
        if (is_array($hashIndex) && $this->hashIndexStale($hashIndex)) {
            $index = erasedataBuildCollectorIndex($listPath, $hash, $this->filesystem);
            $hashIndex = is_array($index) && isset($index[$hash]) ? $index[$hash] : false;
        }
        if ($index === null) {
            $index = erasedataBuildCollectorIndex($listPath, $hash, $this->filesystem);
        }
        if ($hashIndex === null && is_array($index) && isset($index[$hash])) {
            $hashIndex = $index[$hash];
        }
        if (!is_array($hashIndex)) {
            erasedataReleaseHashLock($lock);
            return;
        }

        $legacyItems = isset($hashIndex['legacy']) && is_array($hashIndex['legacy']) ? $hashIndex['legacy'] : [];
        // Refuse plaintext independent of rTorrent's current presence answer.
        $processable = [];
        foreach ($legacyItems as $item) {
            if ($this->quarantinePlaintextCandidate($item) === null) {
                $processable[] = $item;
            }
        }
        $legacyItems = $processable;
        if ($this->nativeCapability === 'legacy') {
            $compatible = [];
            foreach ($legacyItems as $item) {
                $bytes = ErasedataManifestCodec::readBoundedFile($item['path']);
                $manifest = is_string($bytes) ? ErasedataManifestCodec::decodeBytes($bytes, $hash) : false;
                if (is_array($manifest) && $manifest['version'] === ErasedataManifestCodec::BOUND_PAYLOAD_VERSION) {
                    $this->manifestLog($hash, $item['path'], 'native-authority-unavailable');
                } else {
                    $compatible[] = $item;
                }
            }
            $legacyItems = $compatible;
        }

        if ($this->nativeCapability !== 'legacy') {
            // A presence probe cannot revoke an old incarnation permanently.
            // Only the native owner may authorize a bound payload worker.
            foreach ($legacyItems as $item) {
                // An outage must not turn a retryable stock intent into permanent
                // quarantine. Only a positively attested modern owner may do so.
                if ($this->nativeCapability !== 'available') {
                    $reason = 'native-capability-' . ($this->nativeCapability === 'unsupported' ? 'unsupported' : 'unconfirmed');
                    $bytes = ErasedataManifestCodec::readBoundedFile($item['path']);
                    $manifest = is_string($bytes) ? ErasedataManifestCodec::decodeBytes($bytes, $hash) : false;
                    if (is_array($manifest) && isset($manifest['native_intent'])) {
                        $this->nativeRetention($listPath, $hash, $item, $bytes, $manifest['native_intent'], $reason);
                    } else {
                        erasedataNativeTerminalDiagnostic($item['path'], $reason);
                    }
                    continue;
                }
                $bytes = ErasedataManifestCodec::readBoundedFile($item['path']);
                $manifest = is_string($bytes) ? ErasedataManifestCodec::decodeBytes($bytes, $hash) : false;
                if (!is_array($manifest)) {
                    $this->nativeRetention($listPath, $hash, $item, $bytes, null, 'unreadable-manifest');
                    continue;
                }
                if ($manifest['operation'] !== ErasedataManifestCodec::OPERATION_REMOVE_PAYLOAD) {
                    continue;
                }
                if ($manifest['version'] !== ErasedataManifestCodec::BOUND_PAYLOAD_VERSION) {
                    $this->quarantineUnverifiedManifest($item['path'], $item['stat'], $hash);
                    continue;
                }
                // A staged V4 may still belong to its live producer. Drain alone
                // publishes it after exact native commit; never adopt it here.
                if ($item['type'] !== 'list') {
                    continue;
                }
                $intent = $manifest['native_intent'];
                $refusal = erasedataNativeManifestStatRefusal($item['stat']);
                if ($refusal !== null) {
                    $this->nativeRetention($listPath, $hash, $item, $bytes, $intent, $refusal);
                    continue;
                }
                $state = erasedataNativeCall('state', $hash, $intent);
                if (is_array($state) && (in_array($state['phase'], ['missing', 'mismatch'], true)
                    || $state['live_relation'] === 'different')) {
                    $bound = ['path' => $item['path'],'stat' => $item['stat'],'manifest' => $manifest];
                    if (!erasedataNativeCancelRevoked($listPath, $hash, $bound, $this->filesystem)) {
                        $this->nativeRetention(
                            $listPath,
                            $hash,
                            $item,
                            $bytes,
                            $intent,
                            'native-authority-revoked recovery-unresolved manual-inspection-required',
                        );
                    }
                } elseif (is_array($state) && $state['phase'] === 'committed' && $state['live_relation'] === 'absent') {
                    $this->nativeStart($listPath, $hash, $item, $bytes, $intent);
                } else {
                    $this->nativeRetention(
                        $listPath,
                        $hash,
                        $item,
                        $bytes,
                        $intent,
                        $state === false ? 'rpc-unknown' : 'native-not-committed',
                    );
                }
            }
            $legacyItems = [];
        }

        if (count($legacyItems)) {
            $presence = $this->probePresence($hash);
            $ownedPaths = null;
            if ($presence === ERASEDATA_TORRENT_PRESENT) {
                $ownedPaths = $this->collectPaths($hash);
            }
            if ($presence === ERASEDATA_TORRENT_UNKNOWN
                || ($presence === ERASEDATA_TORRENT_PRESENT && $ownedPaths === false)) {
                // The whole job is retained on an answer nobody could read.
                // Unknown is not absence: it says so, once per job, at a level
                // the shipped configuration cannot silence.
                foreach ($legacyItems as $item) {
                    $this->manifestLog(
                        $hash,
                        $item['path'],
                        $presence === ERASEDATA_TORRENT_UNKNOWN
                            ? 'rpc-unknown' : 'owned-paths-unknown',
                    );
                }
            } else {
                foreach ($legacyItems as $item) {
                    $path = $item['path'];
                    if (!is_file($path)) {
                        continue;
                    }
                    if ($item['type'] === 'tmp') {
                        // An operation-mismatched v3 payload under a legacy-looking name
                        // must remain untouched rather than entering the legacy promotion.
                        $bytes = ErasedataManifestCodec::readBoundedFile($path);
                        $decoded = is_string($bytes) ? ErasedataManifestCodec::decodeBytes($bytes, $hash) : false;
                        $identity = $this->filesystem->entryIdentity($path);
                        $current = is_array($identity) ? $identity['lstat'] : false;
                        if (is_array($decoded) && isset($decoded['operation'])
                            && $decoded['operation'] !== $item['operation'] && is_array($current)
                            && erasedataSameStatIdentity($item['stat'], $current)) {
                            continue;
                        }
                        if (!ErasedataManifestCodec::publishStaging(
                            $path,
                            $hash,
                            $this->filesystem,
                            $this->retentionSink === null,
                        )) {
                            $this->manifestLog($hash, $path, 'publish-refused');
                            continue;
                        }
                        $path = substr($path, 0, -4) . '.list';
                    }
                    if (!$this->consumeManifest($path, $item['stat'], $ownedPaths)) {
                        $this->manifestLog($hash, $path, 'incomplete');
                    }
                }
            }
        }
        $cleanupItems = isset($hashIndex['cleanup']) && is_array($hashIndex['cleanup']) ? $hashIndex['cleanup'] : [];
        foreach ($cleanupItems as $stem => $items) {
            $jobKey = $stem;
            $tmpItems = isset($items['tmp']) && is_array($items['tmp']) ? $items['tmp'] : [];
            $tokenItems = isset($items['list']) && is_array($items['list']) ? $items['list'] : [];
            $malformed = isset($items['malformed']) && is_array($items['malformed']) ? $items['malformed'] : [];
            $analysis = isset($items['analysis']) && is_array($items['analysis']) ? $items['analysis'] : [];
            if (!empty($analysis['duplicate'])) {
                $this->cleanupLog($hash, 'retained', 'generation-mismatch', '', $jobKey);
                continue;
            }
            if (!count($tmpItems)) {
                if (count($tokenItems) === 1 && !count($malformed)) {
                    $tokenReason = null;
                    $token = erasedataReadExactCleanupToken($tokenItems[0], $tokenReason, $this->filesystem);
                    if ($token === false) {
                        $this->cleanupLog(
                            $hash,
                            'retained',
                            $tokenReason === null ? 'unreadable-manifest' : $tokenReason,
                            $tokenItems[0]['path'],
                            $jobKey,
                        );
                        continue;
                    }
                    $filesystem = $this->filesystem;
                    if (!erasedataRepairExactCleanupTokenMode($token['candidate']['path'], $token['candidate']['stat'])
                        || !erasedataCleanupTokenStillMatches($token, $filesystem)
                        || !erasedataUnlinkExactStagedFile(
                            $token['candidate']['path'],
                            $token['candidate']['stat'],
                            function () use ($token, $filesystem) {
                                return(erasedataCleanupTokenStillMatches($token, $filesystem));
                            },
                            $filesystem,
                        )) {
                        $this->cleanupLog($hash, 'retained', 'unreadable-manifest', $token['candidate']['path'], $jobKey);
                    } else {
                        $this->cleanupLog($hash, 'complete', null, $token['candidate']['path'], $jobKey);
                    }
                    continue;
                }
                if (count($tokenItems) || count($malformed)) {
                    $this->cleanupLog($hash, 'retained', 'generation-mismatch', '', $jobKey);
                }
                continue;
            }
            if (count($tmpItems) !== 1 || count($tokenItems) > 1 || count($malformed)) {
                $this->cleanupLog($hash, 'retained', 'generation-mismatch', '', $jobKey);
                continue;
            }
            $tmpReason = null;
            $tmp = erasedataReadExactCleanupArtifact($tmpItems[0], $hash, $tmpReason, $this->filesystem);
            if ($tmp === false) {
                $this->cleanupLog(
                    $hash,
                    'retained',
                    $tmpReason === null ? 'unreadable-manifest' : $tmpReason,
                    $tmpItems[0]['path'],
                    $jobKey,
                );
                continue;
            }
            if (isset($analysis['transaction_key']) && $analysis['transaction_key'] !== null
                && erasedataCleanupTransactionKey($tmp['manifest']) !== $analysis['transaction_key']) {
                $this->cleanupLog($hash, 'retained', 'unreadable-manifest', $tmp['candidate']['path'], $jobKey);
                continue;
            }
            $token = null;
            if (count($tokenItems)) {
                $tokenReason = null;
                $token = erasedataReadExactCleanupToken($tokenItems[0], $tokenReason, $this->filesystem);
                if ($token === false || !erasedataCleanupCommittedPairStillMatches(
                    $tmp,
                    $token,
                    $hash,
                    $this->filesystem,
                )) {
                    $this->cleanupLog(
                        $hash,
                        'retained',
                        $tokenReason === null ? 'unreadable-manifest' : $tokenReason,
                        $tmp['candidate']['path'],
                        $jobKey,
                    );
                    continue;
                }
            } else {
                $recoveryReason = null;
                if (erasedataRecoverObsoleteCleanupLocked(
                    $listPath,
                    $hash,
                    $tmp['manifest']['new_hash'],
                    $tmp['manifest']['marker'],
                    $tmp['manifest']['replacement_record'],
                    $recoveryReason,
                    $index,
                    $this->filesystem,
                ) !== ERASEDATA_CLEANUP_READY) {
                    $this->cleanupLog(
                        $hash,
                        'retained',
                        $recoveryReason === null ? 'generation-mismatch' : $recoveryReason,
                        $tmp['candidate']['path'],
                        $jobKey,
                    );
                    continue;
                }
                $tmpCandidate = erasedataParseCollectorCandidate($listPath, basename($tmp['candidate']['path']));
                $tokenCandidate = erasedataParseCollectorCandidate($listPath, basename(substr($tmp['candidate']['path'], 0, -4) . '.list'));
                $recoveredReason = null;
                $tmp = $tmpCandidate === false ? false : erasedataReadExactCleanupArtifact(
                    $tmpCandidate,
                    $hash,
                    $recoveredReason,
                    $this->filesystem,
                );
                $token = $tokenCandidate === false ? false : erasedataReadExactCleanupToken(
                    $tokenCandidate,
                    $recoveredReason,
                    $this->filesystem,
                );
                if ($tmp === false || $token === false || !erasedataCleanupCommittedPairStillMatches(
                    $tmp,
                    $token,
                    $hash,
                    $this->filesystem,
                )) {
                    $this->cleanupLog($hash, 'retained', 'unreadable-manifest', '', $jobKey);
                    continue;
                }
            }
            $this->consumeCleanupManifest(
                $tmp['candidate']['path'],
                $tmp['candidate']['stat'],
                $hash,
                $token,
                $jobKey,
            );
        }
        // The lock file is deliberately persistent; only the descriptor is released.
        erasedataReleaseHashLock($lock);
    }

    private function nativeRetention($listPath, $hash, array $item, $bytes, ?array $intent, $reason)
    {
        $key = erasedataNativeRetryKey($hash, $item['path'], $item['stat'], is_string($bytes) ? $bytes : '', $intent);
        $user = $intent === null ? User::getUser() : $intent['user'];
        if (is_string($key)) {
            erasedataNativeRetryRecordLocked($listPath, $user, $key, $item['path'], $reason);
        }
    }

    private function nativeStart($listPath, $hash, array $item, $bytes, array $intent)
    {
        $key = erasedataNativeRetryKey($hash, $item['path'], $item['stat'], $bytes, $intent);
        if ($this->nativeAttempts >= ERASEDATA_NATIVE_RETRY_ATTEMPTS_PER_PASS
            || !erasedataNativeRetryDue($this->nativeRetry, $key, time())) {
            return;
        }
        $this->nativeAttempts++;
        $this->nativeCursor = $hash;
        $answer = erasedataNativeCall('collect_start', $hash, $intent);
        if (!in_array($answer, ['spawned','active'], true)) {
            $this->nativeRetention(
                $listPath,
                $hash,
                $item,
                $bytes,
                $intent,
                in_array($answer, ['busy','full'], true) ? 'collector-' . $answer : 'rpc-unknown',
            );
        }
    }

    private function nativeTerminalRetention($path, $stat, $bytes, $reason, $hashLocked = false)
    {
        if (!is_array($stat) || !preg_match('/^([A-F0-9]{40})\./D', basename($path), $match)) {
            erasedataNativeTerminalDiagnostic($path, $reason);
            return;
        }
        $hash = $match[1];
        $listPath = dirname($path);
        $m = is_string($bytes) ? ErasedataManifestCodec::decodeBytes($bytes, $hash) : false;
        $intent = is_array($m) && isset($m['native_intent']) ? $m['native_intent'] : null;
        $lock = $hashLocked ? null : erasedataAcquireHashLock($listPath, $hash);
        if (!$hashLocked && $lock === false) {
            return;
        }
        try {
            $this->nativeRetention($listPath, $hash, ['path' => $path,'stat' => $stat], $bytes, $intent, $reason);
        } finally {
            if (!$hashLocked) {
                erasedataReleaseHashLock($lock);
            }
        }
    }
}
