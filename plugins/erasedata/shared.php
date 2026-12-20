<?php

// The files of a download can also be the files of another download rtorrent
// holds: the same data seeded under another hash (cross-seeding, the same
// release uploaded to two trackers), one file of a pack seeded on its own, a
// symlink to it. Deleting the data of one then deletes the data of the other,
// which goes on showing as complete until its next hash check. The collector
// (collector.php) and rutracker_check's replacement cleanup keep such files
// out of what they delete.
//
// No answer here carries every path rtorrent holds. It is asked for its
// downloads; once a pass for the sizes of their files, as one string a
// download, about ten bytes a file; and then for the paths of only the files
// that can be ours, those of one of our sizes.
// Paths are asked for in batches, so one answer stays within a few megabytes,
// where rtorrent 0.9.8 aborts on an answer past 100 MiB and PHP's
// memory_limit is often 128 MB.
//
// The caller must have already loaded php/xmlrpc.php.

require_once(dirname(__FILE__) . '/filesystem.php');

// At most this many paths in one request: a path takes at most six times its
// length once escaped, and a path a file can have is at most 4096 bytes long.
if (!defined('ERASEDATA_PATHS_PER_REQUEST')) {
    define('ERASEDATA_PATHS_PER_REQUEST', 256);
}

if (!function_exists('erasedataLoadedDownloads')) {
    // The values rtorrent answers $req with, or null when it will not say;
    // $why then tells which it was: "no-answer" (no connection, no reply, or a
    // reply the transport refused) or "fault" (it refused the question).
    function erasedataAnswer($req, &$why)
    {
        $req->important = false;
        if (!$req->success()) {
            $why = ($req->fault && ($req->transportFailure === null)) ? "fault" : "no-answer";
            return(null);
        }
        return($req->val);
    }

    // The downloads rtorrent holds: hash => [directory, number of files, size]. Or
    // null, with $why as erasedataAnswer() sets it, or "unreadable" for an
    // answer that does not have the shape asked for.
    function erasedataLoadedDownloads(&$why = null)
    {
        $val = erasedataAnswer(new rXMLRPCRequest(new rXMLRPCCommand("d.multicall", [
            "default",
            getCmd("d.get_hash="),
            getCmd("d.get_directory="),
            getCmd("d.get_size_files="),
            getCmd("d.get_size_bytes="),
        ])), $why);
        if ($val === null) {
            return(null);
        }
        // An answer without whole rows was not read from the shape asked
        // for. A row whose hash, file count or single-file size does not match
        // the sizes (erasedataClaimedFiles()) is not read either.
        if (count($val) % 4) {
            $why = "unreadable";
            return(null);
        }
        $ret = [];
        foreach (array_chunk($val, 4) as $row) {
            // run() escapes what it reads for pasting into a command; this is
            // a path to stat().
            $ret[strtoupper($row[0])] = [rXMLRPCRequest::unescapeValue($row[1]), intval($row[2]), $row[3]];
        }
        return($ret);
    }

    // The sizes of the files of every download rtorrent holds, hash =>
    // "size/size/.../" in rtorrent's order of files. Or null, with $why as
    // erasedataLoadedDownloads() sets it.
    function erasedataFileSizes(&$why = null)
    {
        $val = erasedataAnswer(new rXMLRPCRequest(new rXMLRPCCommand("d.multicall", [
            "default",
            getCmd("d.get_hash="),
            getCmd("cat") . '="$' . getCmd("f.multicall=") . ',' . getCmd("f.get_size_bytes=") . ','
                . getCmd("cat=/") . '"',
        ])), $why);
        if ($val === null) {
            return(null);
        }
        if (count($val) % 2) {
            $why = "unreadable";
            return(null);
        }
        $ret = [];
        foreach (array_chunk($val, 2) as $row) {
            // Anything but digits and "/" was not read from the shape asked
            // for either.
            if (strspn($row[1], '0123456789/') != strlen($row[1])) {
                $why = "unreadable";
                return(null);
            }
            $ret[strtoupper($row[0])] = $row[1];
        }
        return($ret);
    }

    // What sizes are compared by: a size modulo 2^32, as a string. A 32-bit
    // PHP reads a size past 2 GiB from stat() as its low 32 bits, signed, so
    // that is all of it there is to compare; a size rtorrent reports, a
    // string, is brought to the same.
    function erasedataSizeKey($size)
    {
        return(sprintf('%.0f', fmod((float) $size + 4294967296.0, 4294967296.0)));
    }

    // Asks for the paths of $files, each [hash, index of the file, size
    // key], and adds to $claimed which of $inodes they reach. A path that
    // cannot be followed may reach any file of ours of its size, so all of
    // those, of $bySize, are claimed. False, with $why as
    // erasedataLoadedDownloads() sets it, when rtorrent will not say.
    function erasedataClaimPaths($files, $downloads, $inodes, $bySize, &$claimed, &$why)
    {
        $req = new rXMLRPCRequest();
        foreach ($files as $file) {
            $req->addCommand(new rXMLRPCCommand(getCmd("f.get_path"), [$file[0], $file[1]]));
        }
        $val = erasedataAnswer($req, $why);
        if ($val === null) {
            return(false);
        }
        if (count($val) != count($files)) {
            $why = "unreadable";
            return(false);
        }
        foreach ($files as $n => $file) {
            $hash = $file[0];
            $path = $downloads[$hash][0] . '/' . rXMLRPCRequest::unescapeValue($val[$n]);
            // stat() for a symlink to one of ours, lstat() for one of ours
            // that is a symlink.
            $keys = [];
            $stat = @stat($path);
            $lstat = @lstat($path);
            foreach ([$stat, $lstat] as $st) {
                if ($st !== false) {
                    $keys[$st['dev'] . ':' . $st['ino']] = true;
                }
            }
            $uncertain = false;
            if ($stat === false && $lstat !== false && ($lstat['mode'] & 0170000) === 0120000) {
                $followed = erasedataFollowSymlink($path);
                if (is_array($followed)) {
                    $keys[$followed['dev'] . ':' . $followed['ino']] = true;
                } elseif ($followed === false) {
                    $uncertain = true;
                }
            }
            if ($uncertain || (!count($keys) && !erasedataLeadsNowhere($path))) {
                foreach ($bySize[$file[2]] ?? [] as $own) {
                    if (!isset($claimed[$own][$hash])) {
                        $claimed[$own][$hash] = false;
                    }
                }
            }
            foreach (array_keys($keys) as $key) {
                foreach ($inodes[$key] ?? [] as $own => $nlink) {
                    if (($nlink == 1) || erasedataSameName($path, $own)) {
                        $claimed[$own][$hash] = true;
                    }
                }
            }
        }
        return(true);
    }

    // Follows a symlink whose stat() failed — on ZTS because TSRM caps symlink
    // chains at 32 hops while Linux follows 40, on any runtime when a target
    // lies behind an unsearchable directory, or when Linux stat() of a chain
    // fails with a transient ELOOP while the mount table changes (seen from 21
    // links): lstat() takes one link at a time. Returns the target's lstat array
    // within Linux's 40-hop limit, null when proven to lead nowhere (dangling
    // target in a searchable directory or >40 hops ELOOP), or false when
    // uncertain (unsearchable target parent, unreadable link, or a ZTS target
    // with ".." that lstat() could collapse across a symlink).
    function erasedataFollowSymlink($path)
    {
        if (!function_exists('readlink')) {
            return(false);
        }
        $current = $path;
        $dotDotPattern = '~(^|/)\.\.(/|$)~';
        for ($hops = 0; $hops < 40; $hops++) {
            $target = @readlink($current);
            if (!is_string($target) || $target === '') {
                return(false);
            }
            $hasDotDot = preg_match($dotDotPattern, $target) === 1;
            if ($target[0] === '/') {
                if (PHP_ZTS && $hasDotDot) {
                    return(false);
                }
                $next = $target;
            } else {
                $parent = dirname($current);
                $realParent = @realpath($parent);
                if (PHP_ZTS && $hasDotDot) {
                    // On ZTS, lstat() collapses ".." lexically without resolving
                    // symlinks before it. Allow ".." only as leading "../"
                    // climbs from a realpath()-resolved (symlink-free) parent,
                    // with no ".." after them.
                    $tail = preg_replace('~^(?:\.\./)+~', '', $target);
                    if (!is_string($realParent)
                        || preg_match($dotDotPattern, $tail) === 1) {
                        return(false);
                    }
                }
                $base = is_string($realParent) ? $realParent : $parent;
                $next = ($base === '/' ? '' : $base) . '/' . $target;
            }
            $st = @lstat($next);
            if ($st === false) {
                return(erasedataLeadsNowhere($next) ? null : false);
            }
            if (($st['mode'] & 0170000) !== 0120000) {
                return($st);
            }
            $current = $next;
        }
        return(null);
    }

    // Whether $path, which neither stat() nor lstat() takes, can be told to
    // reach no file at all, whoever asks: the nearest directory above it that
    // stat() takes can be searched, so the next name in it is missing, a
    // dangling symlink or a loop; or that is not a directory. It cannot be
    // told when a directory above it cannot be searched, or when PHP may be
    // refusing a path the system takes: PHP 8.6 refuses one of
    // PHP_MAXPATHLEN - 1 bytes, which earlier versions and the system take.
    function erasedataLeadsNowhere($path)
    {
        if (strlen($path) >= PHP_MAXPATHLEN - 1) {
            return(false);
        }
        for ($dir = dirname($path); @stat($dir) === false; $dir = $up) {
            $up = dirname($dir);
            if ($up === $dir) {
                return(false);
            }
        }
        return(!is_dir($dir) || erasedataDirectoryLookupsAnswer($dir));
    }

    // Whether $path, which reaches the inode of $own, reaches it through
    // $own's own name rather than through another hard link: the same name in
    // the same directory once symlinks are resolved. The directory is told by
    // its inode, because realpath() gives a directory mounted twice two paths.
    function erasedataSameName($path, $own)
    {
        $real = realpath($path);
        if ($real === false) {
            // Gone since stat() found it: keep ours rather than guess.
            return(true);
        }
        $dir = @stat(dirname($real));
        $ownDir = @stat(dirname($own));
        return(($dir !== false) && ($ownDir !== false)
            && ($dir['dev'] == $ownDir['dev']) && ($dir['ino'] == $ownDir['ino'])
            && erasedataSameEntry(basename($real), $own));
    }

    // Whether $name, in the directory of $own, is the entry of $own rather
    // than another hard link beside it. A case-insensitive directory finds
    // one entry under every spelling that folds to it -- by case on drvfs
    // (NTFS), by case and Unicode normalisation on ext4 or tmpfs with
    // casefold -- so only its listing tells: two hard links are listed under
    // two names, while a folded spelling is not listed at all. Kept when the
    // listing cannot be read.
    function erasedataSameEntry($name, $own)
    {
        if ($name === basename($own)) {
            return(true);
        }
        $names = @scandir(dirname($own));
        return(!is_array($names) || !in_array($name, $names, true) || !in_array(basename($own), $names, true));
    }

    // Which of $ownPaths a download in $downloads still uses: own path =>
    // [hash => true] for witnessed use, or false for a possible use whose
    // path cannot be resolved. Or null, with $why as
    // erasedataLoadedDownloads() sets it, when rtorrent will not say.
    // $downloads is what erasedataLoadedDownloads() answers, without the
    // download being deleted. $sizes keeps what erasedataFileSizes() answered
    // from one call to the next, so a pass asks for it once: start it as
    // null. It is asked for again when a download holds another number of
    // files, or a single file of another size.
    //
    // A file is in use when another download reaches its inode, whichever
    // path it takes: the same path, a symlink, a directory mounted twice. What
    // unlink() removes is the name, so a symlink of ours is in use only when
    // another download reaches the symlink itself.
    //
    // A hard link is not in use: unlinking our name leaves the other download
    // its own name and its data, which is how #833 suggested seeding the same
    // data twice. So a file with more than one link is in use only when the
    // other download reaches it through our very name.
    function erasedataClaimedFiles($ownPaths, $downloads, &$sizes, &$why = null)
    {
        $inodes = [];
        $bySize = [];
        foreach ($ownPaths as $own) {
            // The inode is the one unlink() removes; the size is the one a
            // download reading through the name sees, of a symlink the size
            // of what it points at.
            $st = @lstat($own);
            if ($st === false) {
                continue;
            }
            $inodes[$st['dev'] . ':' . $st['ino']][$own] = $st['nlink'];
            $seen = @stat($own);
            if ($seen !== false) {
                $bySize[erasedataSizeKey($seen['size'])][] = $own;
            }
        }

        // The sizes are asked for again, the old ones dropped first, when a
        // download is new, holds another number of files, or holds a single
        // file of another size. A magnet stub can be replaced under the same
        // hash by another single-file download. If the new answer still
        // disagrees, it changed between the two questions.
        for ($asked = false; ; $asked = true) {
            $stale = false;
            foreach ($downloads as $hash => $download) {
                if (!isset($sizes[$hash]) || (substr_count($sizes[$hash], '/') != $download[1])
                    || (($download[1] == 1) && ($sizes[$hash] !== $download[2] . '/'))) {
                    $stale = true;
                    break;
                }
            }
            if (!$stale) {
                break;
            }
            if ($asked) {
                $why = "unreadable";
                return(null);
            }
            $sizes = null;
            $sizes = erasedataFileSizes($why);
            if ($sizes === null) {
                return(null);
            }
        }

        // A candidate is a file of one of our sizes. A file another download
        // has written to has the size that download declares: libtorrent
        // resizes a file to it when it first opens it for writing.
        $claimed = [];
        $files = [];
        foreach (array_keys($downloads) as $hash) {
            $list = $sizes[$hash];
            for ($i = 0, $at = 0; ($end = strpos($list, '/', $at)) !== false; $i++, $at = $end + 1) {
                $key = erasedataSizeKey(substr($list, $at, $end - $at));
                if (!isset($bySize[$key])) {
                    continue;
                }
                $files[] = [$hash, $i, $key];
                if (count($files) == ERASEDATA_PATHS_PER_REQUEST) {
                    if (!erasedataClaimPaths($files, $downloads, $inodes, $bySize, $claimed, $why)) {
                        return(null);
                    }
                    $files = [];
                }
            }
        }
        if (count($files) && !erasedataClaimPaths($files, $downloads, $inodes, $bySize, $claimed, $why)) {
            return(null);
        }
        return($claimed);
    }

    // Whether $path is $dir or lies under it; $dir without a trailing slash.
    function erasedataInside($path, $dir)
    {
        return(strpos($path . '/', $dir . '/') === 0);
    }

    // The downloads of $downloads that lie under the base path of the one
    // being deleted, hash => true: $real is that base as it is on disk,
    // $listed as its list names it. Such a download can have files there of
    // no size of ours, or none yet, so it is told by its directory, as
    // rtorrent names it -- a path that runs through a symlink under the base
    // goes with the base all the same -- and resolved. A relative directory,
    // which only rtorrent's own working directory places, counts as under it.
    function erasedataDownloadsUnder($real, $listed, $downloads)
    {
        $listed = rtrim($listed, '/');
        $under = [];
        foreach ($downloads as $hash => $download) {
            $dir = $download[0];
            if (($dir === '') || ($dir[0] != '/') || erasedataInside($dir, $listed) || erasedataInside($dir, $real)
                || erasedataInside((string) realpath($dir), $real)) {
                $under[$hash] = true;
            }
        }
        return($under);
    }
}
