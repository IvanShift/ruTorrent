<?php

require_once(__DIR__ . '/../../php/TestCase.php');
umask(0022);
$candidate = __DIR__ . '/../../../plugins/datadir/moveintent.php';
if (is_file($candidate)) {
    require_once($candidate);
}

function dataDirMoveFixture()
{
    $root = (getenv('TMPDIR') ?: sys_get_temp_dir()) . '/datadir-intent-' . bin2hex(random_bytes(8));
    if (!mkdir($root, 0700) || !mkdir($root . '/from', 0700)
        || !mkdir($root . '/to', 0700) || !mkdir($root . '/receipts', 0700)) {
        throw new RuntimeException('Cannot create DataDir intent fixture');
    }
    return $root;
}

function dataDirRemoveFixture($path)
{
    if (!is_dir($path) || is_link($path)) {
        @unlink($path);
        return;
    }
    foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
        dataDirRemoveFixture($path . '/' . $entry);
    }
    rmdir($path);
}

function dataDirNoReplace($source, $destination)
{
    if (@lstat($destination) !== false) {
        return false;
    }
    return @rename($source, $destination);
}

function dataDirReplaceFilesystem($ops)
{
    return Closure::bind(static function ($files) {
        $old = DataDirMoveIntent::$files;
        DataDirMoveIntent::$files = $files;
        return $old;
    }, null, DataDirMoveIntent::class)($ops);
}

function dataDirPrepareFixture($root, $files, $destination = '/to')
{
    return DataDirMoveIntent::prepare(
        $root . '/receipts/job.move',
        str_repeat('b', 32),
        str_repeat('A', 40),
        $root . '/from',
        $root . $destination,
        $files,
        'dataDirNoReplace',
    );
}

function dataDirRejectReceipt($receipt, $data, $reason)
{
    file_put_contents($receipt, json_encode($data));
    try {
        DataDirMoveIntent::load($receipt);
        throw new RuntimeException('unexpectedly accepted the receipt');
    } catch (RuntimeException $error) {
        testAssertSame($reason, $error->getMessage(), 'refuse the changed receipt');
    }
}

$tests = [
    'a successful retry adopts its own pre-receipt markers through existing and missing parents' => function () {
        $root = dataDirMoveFixture();
        try {
            $marker = '/.rutorrent-datadir-' . str_repeat('b', 32);
            mkdir($root . '/from/sub/new', 0700, true);
            file_put_contents($root . '/from/sub/new/file', 'payload');
            mkdir($root . '/to/sub' . $marker, 0700, true);
            mkdir($root . '/to' . $marker . '.root', 0700);
            $intent = dataDirPrepareFixture($root, ['sub/new/file']);
            testAssertSame('complete', $intent->advance(), 'publish payload');
            testAssertTrue($intent->markFinishing() && $intent->markTerminal(), 'finish after retry');
            testAssertTrue(DataDirMoveIntent::load($root . '/receipts/job.move')->markAckPending(), 'clean after restart');
            testAssertSame(['.', '..', 'sub'], scandir($root . '/to'), 'no witness or old root marker');
            testAssertSame(['.', '..', 'new'], scandir($root . '/to/sub'), 'old marker retired');
            testAssertSame(['.', '..', 'file'], scandir($root . '/to/sub/new'), 'new marker retired');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'a retry cancels only parents marked by this job before receipt publication' => function () {
        $root = dataDirMoveFixture();
        try {
            $marker = '/.rutorrent-datadir-' . str_repeat('b', 32);
            $foreign = '/.rutorrent-datadir-' . str_repeat('c', 32);
            $files = ['own/deep/file', 'own/deep/second', 'other/file', 'gap/existing/file', 'own/new/file', 'own/new/second'];
            foreach (['own/deep', 'other', 'gap/existing'] as $name) {
                mkdir($root . '/from/' . $name, 0700, true);
                mkdir($root . '/to/' . $name, 0700, true);
            }
            mkdir($root . '/from/own/new', 0700);
            foreach ($files as $name) {
                file_put_contents($root . '/from/' . $name, $name);
            }
            mkdir($root . '/to/own' . $marker, 0700);
            mkdir($root . '/to/own/deep' . $marker, 0700);
            mkdir($root . '/to/other' . $foreign, 0700);
            mkdir($root . '/to/gap' . $marker, 0700);
            dataDirPrepareFixture($root, $files);
            $receipt = json_decode(file_get_contents($root . '/receipts/job.move'), true);
            testAssertSame(false, array_key_exists('roots', $receipt), 'existing root keeps its original receipt shape');
            testAssertSame([2, null, null, 2, 1, null], array_map(static function ($file) {
                return isset($file['parents']) ? count($file['parents']) : null;
            }, $receipt['files']), 'record each marked directory once at its depth');
            testAssertTrue(DataDirMoveIntent::load($root . '/receipts/job.move')->abortUnmoved(), 'cancel retry');
            testAssertSame(false, file_exists($root . '/to/own'), 'both marked parents removed');
            testAssertTrue(is_dir($root . '/to/other' . $foreign), 'foreign marker kept');
            testAssertSame(['.', '..', 'existing'], scandir($root . '/to/gap'), 'unmarked child kept, old marker retired');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'cleanup leaves a newly untrusted parent and its marker alone' => function () {
        $root = dataDirMoveFixture();
        try {
            mkdir($root . '/from/sub', 0700);
            file_put_contents($root . '/from/sub/file', 'payload');
            $intent = dataDirPrepareFixture($root, ['sub/file']);
            chmod($root . '/to/sub', 0777);
            testAssertTrue($intent->abortUnmoved(), 'untrusted directory does not hold the claim');
            testAssertTrue(is_dir($root . '/to/sub/.rutorrent-datadir-' . str_repeat('b', 32)), 'marker preserved');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'rollback removes the new destination and its new target after a restart' => function () {
        $root = dataDirMoveFixture();
        try {
            $job = ['job' => str_repeat('b', 32), 'hash' => str_repeat('A', 40), 'source' => $root . '/from',
                'destination' => $root . '/to/inbox/name', 'files' => ['sub/file'], 'phase' => 'rollback-pending'];
            mkdir($root . '/from/sub', 0700);
            file_put_contents($root . '/from/sub/file', 'payload');
            $intent = dataDirPrepareFixture($root, $job['files'], '/to/inbox/name');
            testAssertSame('complete', $intent->advance(), 'publish');
            testAssertTrue($intent->markFinishing(), 'before the setter');
            $receipt = $root . '/receipts/job.move';
            $intent = DataDirMoveIntent::load($receipt, 'dataDirNoReplace');
            testAssertSame('complete', $intent->advance(PHP_INT_MAX, $job), 'reverse the move');
            $data = json_decode(file_get_contents($receipt), true);
            testAssertTrue($intent->abortUnmoved(), 'cancel the claim');
            testAssertSame(['.', '..'], scandir($root . '/to'), 'existing ancestor preserved');
            testAssertSame('payload', file_get_contents($root . '/from/sub/file'), 'source restored');
            foreach (['preparing', 'aborting'] as $phase) {
                $data['phase'] = $phase;
                file_put_contents($receipt, json_encode($data));
                testAssertTrue(DataDirMoveIntent::load($receipt)->abortUnmoved(), 'cut after root removal in ' . $phase);
            }
            dataDirRejectReceipt($receipt, array_replace($data, ['phase' => 'ready']), 'receipt-roots-changed');
            dataDirRejectReceipt($receipt, array_replace($data, ['roots' => [null]]), 'receipt-roots-changed');
            mkdir($root . '/to/inbox', 0700);
            symlink($root . '/from', $job['destination']);
            dataDirRejectReceipt($receipt, $data, 'receipt-roots-changed');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'root identities must be a bounded list and cannot authorize unmarked removal' => function () {
        $root = dataDirMoveFixture();
        try {
            $receipt = $root . '/receipts/job.move';
            dataDirPrepareFixture($root, [], '/to/inbox');
            $data = json_decode(file_get_contents($receipt), true);
            $deep = array_fill(0, substr_count($data['destination'], '/') + 1, null);
            foreach ([null, $deep, 'bad', ['wrong' => '1:2'], [1], ['1:2x']] as $invalid) {
                dataDirRejectReceipt($receipt, array_replace($data, ['roots' => $invalid]), 'receipt-corrupt');
            }
            dataDirRejectReceipt($receipt, array_replace($data, ['destination' => '../inbox']), 'receipt-corrupt');
            dataDirRejectReceipt($receipt, $data + ['extra' => []], 'receipt-corrupt');
            file_put_contents($receipt, json_encode($data));
            rmdir($data['witness'] . '.root');
            testAssertTrue(DataDirMoveIntent::load($receipt)->abortUnmoved(), 'abort without the marker');
            testAssertTrue(is_dir($data['destination']), 'the inode alone proves no ownership');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'an alias introduced after snapshot cannot divert destination creation' => function () {
        $root = dataDirMoveFixture();
        try {
            symlink($root . '/receipts', $root . '/to/alias');
            foreach (['/to/alias/new' => 'destination-root-changed', '/to/../receipts/new' => 'invalid-roots'] as $path => $reason) {
                try {
                    dataDirPrepareFixture($root, [], $path);
                    throw new RuntimeException('accepted a changed root ancestor');
                } catch (RuntimeException $error) {
                    testAssertSame($reason, $error->getMessage(), 'stop at the changed ancestor');
                }
            }
            testAssertSame(['.', '..'], scandir($root . '/receipts'), 'no directory or marker through the alias');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'a file marker or an alias of a marked directory grants no ownership' => function () {
        $root = dataDirMoveFixture();
        try {
            $marker = '/.rutorrent-datadir-' . str_repeat('b', 32);
            mkdir($root . '/to/actual' . $marker, 0700, true);
            symlink('actual', $root . '/to/alias');
            mkdir($root . '/to/plain', 0700);
            touch($root . '/to/plain' . $marker);
            foreach (['alias', 'plain'] as $name) {
                mkdir($root . '/from/' . $name, 0700);
                file_put_contents($root . '/from/' . $name . '/one', 'payload');
            }
            $intent = dataDirPrepareFixture($root, ['alias/one', 'plain/one']);
            $receipt = json_decode(file_get_contents($root . '/receipts/job.move'), true);
            testAssertSame([], array_column($receipt['files'], 'parents'), 'no borrowed identity');
            testAssertTrue($intent->abortUnmoved(), 'cancel the move');
            testAssertTrue(is_file($root . '/to/plain' . $marker), 'file unaffected');
            testAssertTrue(is_dir($root . '/to/actual' . $marker), 'no cleanup through an alias of the directory');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'a second spelling of a parent cannot retire its marker ahead of its children' => function () {
        $root = dataDirMoveFixture();
        try {
            mkdir($root . '/to/actual', 0700);
            symlink('actual', $root . '/to/alias');
            $files = ['actual/new/deep/file', 'alias/new/second'];
            foreach ($files as $file) {
                mkdir(dirname($root . '/from/' . $file), 0700, true);
                file_put_contents($root . '/from/' . $file, 'payload');
            }
            foreach ([false, true] as $retry) {
                if ($retry) {
                    mkdir($root . '/to/actual/new/.rutorrent-datadir-' . str_repeat('b', 32), 0700, true);
                }
                $intent = dataDirPrepareFixture($root, $files);
                testAssertTrue($intent->abortUnmoved(), 'cancel the move');
                testAssertSame(['.', '..'], scandir($root . '/to/actual'), 'retire the shared parent last');
            }
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'new roots are checked again after creation and before receipt publication' => function () {
        $root = dataDirMoveFixture();
        $ops = new class extends ErasedataFilesystemOps {
            public $target;
            public $fault;

            public function makeDirectory($path, $mode)
            {
                if ($this->fault === 'blocked') {
                    return false;
                }
                $ok = parent::makeDirectory($path, $mode);
                if ($ok && $mode === 0700) {
                    if ($this->fault === 'alias') {
                        rename($this->target, $this->target . '-saved');
                        symlink($this->target . '-saved', $this->target);
                    } else {
                        chmod($this->target, 0777);
                    }
                }
                return $ok;
            }
        };
        $old = dataDirReplaceFilesystem($ops);
        try {
            foreach (['blocked' => 'destination-root-unavailable', 'alias' => 'destination-root-changed',
                'mode' => 'untrusted-directory'] as $fault => $reason) {
                $ops->target = $root . '/to/' . $fault;
                $ops->fault = $fault;
                try {
                    dataDirPrepareFixture($root, [], '/to/' . $fault);
                    throw new RuntimeException('accepted a failed or replaced root');
                } catch (RuntimeException $error) {
                    testAssertSame($reason, $error->getMessage(), 'stop after ' . $fault);
                }
                testAssertSame(false, file_exists($root . '/receipts/job.move'), 'no receipt published');
            }
            foreach (['alias-saved', 'mode'] as $name) {
                testAssertTrue(is_dir($root . '/to/' . $name . '/.rutorrent-datadir-' . str_repeat('b', 32)
                    . '.root'), 'no cleanup under a changed root');
            }
        } finally {
            dataDirReplaceFilesystem($old);
            dataDirRemoveFixture($root);
        }
    },
    'a marker precedes later parents and failed preparation cleans up through a local alias' => function () {
        $root = dataDirMoveFixture();
        $ops = new class extends ErasedataFilesystemOps {
            public $marked = false;

            public function makeDirectory($path, $mode)
            {
                if (basename($path) === 'second') {
                    $this->marked = (bool) glob(dirname($path) . '/first/.rutorrent-datadir-*');
                    return false;
                }
                return parent::makeDirectory($path, $mode);
            }
        };
        $old = dataDirReplaceFilesystem($ops);
        try {
            mkdir($root . '/from/alias/first', 0700, true);
            mkdir($root . '/from/alias/second', 0700);
            mkdir($root . '/to/real', 0700);
            symlink('real', $root . '/to/alias');
            $files = ['alias/first/one', 'alias/second/two'];
            foreach ($files as $name) {
                file_put_contents($root . '/from/' . $name, $name);
            }
            try {
                dataDirPrepareFixture($root, $files);
                throw new RuntimeException('expected a refused parent');
            } catch (RuntimeException $error) {
                testAssertSame('destination-parent-unavailable', $error->getMessage(), 'refused parent');
            }
            testAssertTrue($ops->marked, 'the first directory was marked immediately');
            testAssertSame(['.', '..'], scandir($root . '/to/real'), 'no leftovers before receipt publication');
        } finally {
            dataDirReplaceFilesystem($old);
            dataDirRemoveFixture($root);
        }
    },
    'a replacement between marker removal and rmdir is left alone' => function () {
        $root = dataDirMoveFixture();
        $ops = new class extends ErasedataFilesystemOps {
            public $parent;
            public $replaced = false;

            public function removeDirectory($path)
            {
                $ok = parent::removeDirectory($path);
                if ($ok && basename($path) !== 'sub') {
                    rename($this->parent, $this->parent . '-saved');
                    $this->replaced = mkdir($this->parent, 0700);
                }
                return $ok;
            }
        };
        $ops->parent = $root . '/to/sub';
        $old = dataDirReplaceFilesystem($ops);
        try {
            mkdir($root . '/from/sub', 0700);
            file_put_contents($root . '/from/sub/file', 'payload');
            $intent = dataDirPrepareFixture($root, ['sub/file']);
            testAssertTrue($intent->abortUnmoved(), 'unmoved cancellation');
            testAssertTrue($ops->replaced && is_dir($ops->parent), 'replacement survives cleanup');
        } finally {
            dataDirReplaceFilesystem($old);
            dataDirRemoveFixture($root);
        }
    },
    'only a recorded rollback may reverse a move and every file must still pass the final proof' => function () {
        $root = dataDirMoveFixture();
        try {
            $receipt = $root . '/receipts/job.move';
            $job = ['job' => str_repeat('b', 32), 'hash' => str_repeat('A', 40), 'source' => $root . '/from',
                'destination' => $root . '/to', 'files' => ['one', 'two'], 'phase' => 'setter-pending'];
            foreach ($job['files'] as $name) {
                file_put_contents($root . '/from/' . $name, $name);
            }
            $intent = dataDirPrepareFixture($root, $job['files']);
            testAssertSame('complete', $intent->advance(), 'forward move');
            testAssertTrue($intent->markFinishing(), 'setter ready');
            testAssertSame('receipt-mismatch', $intent->advance(PHP_INT_MAX, $job), 'no reversal before the journal');
            $job['phase'] = 'rollback-pending';
            $intent = DataDirMoveIntent::load($receipt, function ($source, $destination) use ($root) {
                if ($source === $root . '/to/two') {
                    file_put_contents($root . '/to/one', 'foreign');
                }
                return dataDirNoReplace($source, $destination);
            });
            testAssertSame('unconfirmed', $intent->advance(PHP_INT_MAX, $job), 'the first name changed during rollback');
            testAssertSame('finishing', $intent->phase(), 'keep witnesses for recovery');
            testAssertSame('foreign', file_get_contents($root . '/to/one'), 'preserve foreign file');
            unlink($root . '/to/one');
            testAssertSame('complete', $intent->advance(PHP_INT_MAX, $job), 'prove the restored layout');
            testAssertSame('aborting', $intent->phase(), 'cleanup may start');
            testAssertSame('wrong-phase', $intent->advance(), 'never move forward after a proven rollback');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'terminal cleanup removes the marker but leaves even an empty successful destination in place' => function () {
        $root = dataDirMoveFixture();
        try {
            $receipt = $root . '/receipts/job.move';
            mkdir($root . '/from/sub', 0700);
            file_put_contents($root . '/from/sub/file', 'payload');
            $intent = dataDirPrepareFixture($root, ['sub/file']);
            testAssertSame('complete', $intent->advance(), 'forward move');
            testAssertTrue($intent->markFinishing() && $intent->markTerminal(), 'daemon completed');
            rename($root . '/to/sub/file', $root . '/saved');
            testAssertTrue(DataDirMoveIntent::load($receipt)->markAckPending(), 'clean witnesses');
            testAssertSame(['.', '..'], @scandir($root . '/to/sub'), 'only the marker is removed');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'a new directory cannot be created through an escaped parent or a blocked name' => function () {
        $root = dataDirMoveFixture();
        try {
            mkdir($root . '/from/sub/new', 0700, true);
            file_put_contents($root . '/from/sub/new/file', 'payload');
            mkdir($root . '/to/public');
            chmod($root . '/to/public', 0777);
            foreach ([
                'receipts' => 'destination-outside-root',
                'missing' => 'destination-parent-unavailable',
                'to/public' => 'untrusted-directory',
            ] as $target => $reason) {
                symlink($root . '/' . $target, $root . '/to/sub');
                try {
                    dataDirPrepareFixture($root, ['sub/new/file']);
                    throw new RuntimeException('unexpected directory creation');
                } catch (RuntimeException $error) {
                    testAssertSame($reason, $error->getMessage(), 'stop before moving');
                }
                testAssertSame(false, file_exists($root . '/' . $target . '/new'), 'no directory below an unsafe parent');
                unlink($root . '/to/sub');
            }
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'a two-file receipt resumes after a crash cut without moving either file twice' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/one', 'one');
            file_put_contents($root . '/from/two', 'two');
            $receipt = $root . '/receipts/' . str_repeat('A', 40) . '.json';
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('b', 32),
                str_repeat('A', 40),
                $root . '/from',
                $root . '/to',
                ['one', 'two'],
                'dataDirNoReplace',
            );
            testAssertSame('pending', $intent->advance(1), 'first file moved and receipt remains');
            testAssertSame(false, $intent->markFinishing(), 'partial transfer cannot enter daemon finish');
            testAssertSame(false, file_exists($root . '/from/one'), 'first source is gone');
            testAssertSame('one', file_get_contents($root . '/to/one'), 'first destination has original bytes');
            testAssertSame('two', file_get_contents($root . '/from/two'), 'second source is untouched');
            testAssertSame(true, is_file($receipt), 'the receipt survives the worker');

            $intent = DataDirMoveIntent::load($receipt, 'dataDirNoReplace');
            testAssertSame('complete', $intent->advance(), 'recovery finishes the remaining file');
            testAssertSame('one', file_get_contents($root . '/to/one'), 'first file remains intact');
            testAssertSame('two', file_get_contents($root . '/to/two'), 'second file is published');
            testAssertSame(true, $intent->markFinishing(), 'daemon finish is durably announced');
            testAssertSame(true, $intent->markTerminal(), 'daemon terminal answer is durably recorded');
            testAssertSame(true, $intent->markAckPending(), 'witness cleanup retains ACK receipt');
            testAssertSame(true, $intent->retire(), 'daemon ACK permits receipt removal');
            testAssertSame(false, file_exists($receipt), 'completed receipt is removed');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'an occupied second destination survives and recovery waits without overwriting it' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/one', 'one');
            file_put_contents($root . '/from/two', 'two');
            $receipt = $root . '/receipts/' . str_repeat('C', 40) . '.json';
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('d', 32),
                str_repeat('C', 40),
                $root . '/from',
                $root . '/to',
                ['one', 'two'],
                'dataDirNoReplace',
            );
            file_put_contents($root . '/to/two', 'foreign');
            testAssertSame('occupied-destination', $intent->advance(), 'second path is blocked');
            testAssertSame('foreign', file_get_contents($root . '/to/two'), 'foreign destination is intact');
            testAssertSame('two', file_get_contents($root . '/from/two'), 'second source is intact');
            testAssertSame(true, is_file($receipt), 'blocked intent is retained');
            unlink($root . '/to/two');
            testAssertSame(
                'complete',
                DataDirMoveIntent::load($receipt, 'dataDirNoReplace')->advance(),
                'the same job resumes after the collision is cleared',
            );
            testAssertSame('two', file_get_contents($root . '/to/two'), 'source reaches destination');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'a missing no-replace mover refuses before publishing a job receipt' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/one', 'one');
            $receipt = $root . '/receipts/' . str_repeat('D', 40) . '.json';
            try {
                DataDirMoveIntent::prepare(
                    $receipt,
                    str_repeat('5', 32),
                    str_repeat('D', 40),
                    $root . '/from',
                    $root . '/to',
                    ['one'],
                );
                throw new RuntimeException('expected move-unavailable refusal');
            } catch (RuntimeException $error) {
                testAssertSame(
                    'move-unavailable',
                    $error->getMessage(),
                    'standalone runtime refuses before a daemon claim can use this receipt',
                );
            }
            testAssertSame(false, file_exists($receipt), 'no unexecutable job was published');
            testAssertSame('one', file_get_contents($root . '/from/one'), 'source is untouched');
            testAssertSame(false, file_exists($root . '/to/one'), 'destination stays absent');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'preflight refuses an occupied later path before moving any file' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/one', 'one');
            file_put_contents($root . '/from/two', 'two');
            file_put_contents($root . '/to/two', 'foreign');
            $receipt = $root . '/receipts/' . str_repeat('1', 40) . '.json';
            try {
                DataDirMoveIntent::prepare(
                    $receipt,
                    str_repeat('2', 32),
                    str_repeat('1', 40),
                    $root . '/from',
                    $root . '/to',
                    ['one', 'two'],
                    'dataDirNoReplace',
                );
                throw new RuntimeException('expected occupied-destination refusal');
            } catch (RuntimeException $error) {
                testAssertSame('occupied-destination', $error->getMessage(), 'classified preflight refusal');
            }
            testAssertSame('one', file_get_contents($root . '/from/one'), 'first source never moved');
            testAssertSame('foreign', file_get_contents($root . '/to/two'), 'foreign destination remains');
            testAssertSame(false, file_exists($receipt), 'no receipt was published');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'a replaced source inode cannot be moved under an old receipt' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/one', 'original');
            $receipt = $root . '/receipts/' . str_repeat('3', 40) . '.json';
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('4', 32),
                str_repeat('3', 40),
                $root . '/from',
                $root . '/to',
                ['one'],
                'dataDirNoReplace',
            );
            file_put_contents($root . '/from/replacement', 'foreign');
            rename($root . '/from/replacement', $root . '/from/one');
            testAssertSame('changed-source', $intent->advance(), 'identity mismatch refuses transfer');
            testAssertSame('foreign', file_get_contents($root . '/from/one'), 'new source is intact');
            testAssertSame(false, file_exists($root . '/to/one'), 'nothing is published');
            testAssertSame(true, is_file($receipt), 'receipt stays for diagnosis');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'a source replaced at the native move seam is held on replay, not certified' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/one', 'original');
            file_put_contents($root . '/from/replacement', 'foreign');
            $receipt = $root . '/receipts/' . str_repeat('6', 40) . '.json';
            $mover = function ($source, $destination) use ($root) {
                rename($source, $root . '/from/aside');
                rename($root . '/from/replacement', $source);
                return dataDirNoReplace($source, $destination);
            };
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('7', 32),
                str_repeat('6', 40),
                $root . '/from',
                $root . '/to',
                ['one'],
                $mover,
            );
            testAssertSame(
                'occupied-destination',
                $intent->advance(),
                'the post-move identity check refuses the substituted file',
            );
            testAssertSame(
                'foreign',
                file_get_contents($root . '/to/one'),
                'foreign bytes are held, never deleted by a path rollback',
            );
            testAssertSame(
                'original',
                file_get_contents($root . '/from/aside'),
                'original inode remains available for reconciliation',
            );
            testAssertSame(
                'occupied-destination',
                DataDirMoveIntent::load($receipt, 'dataDirNoReplace')->advance(),
                'a process restart cannot certify the foreign destination',
            );
            testAssertSame(true, is_file($receipt), 'the hold remains visible');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'a changed destination parent is refused before publishing data outside the target' => function () {
        $root = dataDirMoveFixture();
        try {
            mkdir($root . '/from/sub', 0700);
            mkdir($root . '/to/sub', 0700);
            mkdir($root . '/outside', 0700);
            file_put_contents($root . '/from/sub/one', 'one');
            $receipt = $root . '/receipts/' . str_repeat('5', 40) . '.json';
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('6', 32),
                str_repeat('5', 40),
                $root . '/from',
                $root . '/to',
                ['sub/one'],
                'dataDirNoReplace',
            );
            rmdir($root . '/to/sub');
            symlink($root . '/outside', $root . '/to/sub');
            testAssertSame('destination-outside-root', $intent->advance(), 'parent escape is refused');
            testAssertSame('one', file_get_contents($root . '/from/sub/one'), 'source remains');
            testAssertSame(false, file_exists($root . '/outside/one'), 'outside path untouched');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'a retained inode witness prevents ABA and restores a missing destination' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/one', 'original');
            $receipt = $root . '/receipts/' . str_repeat('7', 40) . '.json';
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('8', 32),
                str_repeat('7', 40),
                $root . '/from',
                $root . '/to',
                ['one'],
                'dataDirNoReplace',
            );
            testAssertSame('complete', $intent->advance(), 'original reaches destination');
            clearstatcache(true, $root . '/to/one');
            $originalInode = lstat($root . '/to/one')['ino'];
            unlink($root . '/to/one');
            file_put_contents($root . '/to/one', 'foreign');
            clearstatcache(true, $root . '/to/one');
            testAssertSame(
                false,
                $originalInode === lstat($root . '/to/one')['ino'],
                'witness keeps the original inode allocated',
            );
            $recovered = DataDirMoveIntent::load($receipt, 'dataDirNoReplace');
            testAssertSame('occupied-destination', $recovered->advance(), 'foreign bytes never count as complete');
            testAssertSame('foreign', file_get_contents($root . '/to/one'), 'foreign destination is preserved');
            unlink($root . '/to/one');
            testAssertSame('complete', $recovered->advance(), 'witness restores the missing destination');
            testAssertSame('original', file_get_contents($root . '/to/one'), 'original bytes are recovered');
            testAssertSame(true, $recovered->markFinishing(), 'prepare daemon finalization');
            testAssertSame(true, $recovered->markTerminal(), 'record daemon terminal outcome');
            testAssertSame(
                true,
                DataDirMoveIntent::load($receipt, 'dataDirNoReplace')->markAckPending(),
                'witness cleanup works in a fresh process',
            );
            testAssertSame(
                true,
                DataDirMoveIntent::load($receipt, 'dataDirNoReplace')->retire(),
                'ACKed receipt is retired in a fresh process',
            );
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'a missing witness blocks replay before any source mutation' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/one', 'one');
            $receipt = $root . '/receipts/' . str_repeat('d', 40) . '.json';
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('e', 32),
                str_repeat('d', 40),
                $root . '/from',
                $root . '/to',
                ['one'],
                'dataDirNoReplace',
            );
            $data = json_decode(file_get_contents($receipt), true);
            unlink($data['witness'] . '/0');
            testAssertSame('missing-or-changed-witness', $intent->advance(), 'inode authority is required');
            testAssertSame('one', file_get_contents($root . '/from/one'), 'source is unchanged');
            testAssertSame(false, file_exists($root . '/to/one'), 'destination is untouched');
            testAssertSame(true, is_file($receipt), 'receipt remains visible');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'preparing phase cleans linked witnesses after a preclaim worker cut' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/one', 'one');
            $receipt = $root . '/receipts/' . str_repeat('9', 40) . '.json';
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('a', 32),
                str_repeat('9', 40),
                $root . '/from',
                $root . '/to',
                ['one'],
                'dataDirNoReplace',
            );
            $data = json_decode(file_get_contents($receipt), true);
            $data['phase'] = 'preparing';
            file_put_contents($receipt, json_encode($data));
            $recovered = DataDirMoveIntent::load($receipt, 'dataDirNoReplace');
            testAssertSame('preparing', $recovered->phase(), 'recovery sees the preclaim phase');
            testAssertSame(true, $recovered->abortPreparation(), 'orphan witnesses are removed');
            testAssertSame('one', file_get_contents($root . '/from/one'), 'source link is untouched');
            testAssertSame(false, file_exists($data['witness']), 'private witness root is gone');
            testAssertSame(false, file_exists($receipt), 'preparing receipt is retired');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'terminal cleanup resumes after one witness link was already removed' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/one', 'one');
            file_put_contents($root . '/from/two', 'two');
            $receipt = $root . '/receipts/' . str_repeat('b', 40) . '.json';
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('c', 32),
                str_repeat('b', 40),
                $root . '/from',
                $root . '/to',
                ['one', 'two'],
                'dataDirNoReplace',
            );
            testAssertSame('complete', $intent->advance(), 'payload reaches destination');
            testAssertSame(true, $intent->markFinishing(), 'finish intent is recorded');
            testAssertSame(true, $intent->markTerminal(), 'daemon terminal result is recorded');
            $data = json_decode(file_get_contents($receipt), true);
            unlink($data['witness'] . '/0');
            testAssertSame(
                true,
                DataDirMoveIntent::load($receipt, 'dataDirNoReplace')->markAckPending(),
                'cleanup completes after a process cut',
            );
            testAssertSame(true, is_file($receipt), 'the daemon ACK obligation remains discoverable');
            testAssertSame(
                true,
                DataDirMoveIntent::load($receipt, 'dataDirNoReplace')->retire(),
                'ACKed receipt is removed after cleanup',
            );
            testAssertSame('one', file_get_contents($root . '/to/one'), 'payload remains');
            testAssertSame('two', file_get_contents($root . '/to/two'), 'second payload remains');
            testAssertSame(false, file_exists($data['witness']), 'witness root is gone');
            testAssertSame(false, file_exists($receipt), 'terminal receipt is gone');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'preparing phase cannot retire without a daemon terminal result' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/one', 'one');
            $receipt = $root . '/receipts/' . str_repeat('9', 40) . '.json';
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('a', 32),
                str_repeat('9', 40),
                $root . '/from',
                $root . '/to',
                ['one'],
                'dataDirNoReplace',
            );
            testAssertSame('ready', $intent->phase(), 'published receipt may be claimed');
            testAssertSame(false, $intent->retire(), 'uncommitted ready receipt cannot be retired');
            testAssertSame(true, is_file($receipt), 'receipt remains');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'daemon DONE cleanup keeps a discoverable receipt until ACK' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/one', 'one');
            $receipt = $root . '/receipts/' . str_repeat('F', 40) . '.json';
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('1', 32),
                str_repeat('F', 40),
                $root . '/from',
                $root . '/to',
                ['one'],
                'dataDirNoReplace',
            );
            testAssertSame('complete', $intent->advance(), 'payload is at destination');
            testAssertSame(true, $intent->markFinishing(), 'finish intent is recorded');
            testAssertSame(true, $intent->markTerminal(), 'matched daemon DONE is recorded');
            testAssertSame(false, $intent->retire(), 'receipt cannot vanish before daemon ACK');
            testAssertSame(true, $intent->markAckPending(), 'witness cleanup is completed');
            testAssertSame(true, is_file($receipt), 'receipt remains discoverable for lost ACK response');
            testAssertSame(
                'ack-pending',
                DataDirMoveIntent::load($receipt)->phase(),
                'fresh worker sees ACK obligation',
            );
            testAssertSame(
                true,
                DataDirMoveIntent::load($receipt)->retire(),
                'only a caller with confirmed daemon ACK may remove the receipt',
            );
            testAssertSame(false, file_exists($receipt), 'ACKed receipt is gone');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'ACK cleanup resumes after one witness was removed before a worker cut' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/one', 'one');
            file_put_contents($root . '/from/two', 'two');
            $receipt = $root . '/receipts/' . str_repeat('A', 40) . '.json';
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('2', 32),
                str_repeat('A', 40),
                $root . '/from',
                $root . '/to',
                ['one', 'two'],
                'dataDirNoReplace',
            );
            testAssertSame('complete', $intent->advance(), 'both payload files moved');
            testAssertSame(true, $intent->markFinishing(), 'finish intent recorded');
            testAssertSame(true, $intent->markTerminal(), 'daemon DONE recorded');
            $data = json_decode(file_get_contents($receipt), true);
            unlink($data['witness'] . '/0');
            $recovered = DataDirMoveIntent::load($receipt);
            testAssertSame(true, $recovered->markAckPending(), 'cleanup resumes idempotently');
            testAssertSame(false, file_exists($data['witness']), 'all witness links are removed');
            testAssertSame(true, is_file($receipt), 'ACK obligation survives cleanup');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'a changed destination cannot become daemon DONE under an old witness' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/one', 'original');
            $receipt = $root . '/receipts/' . str_repeat('B', 40) . '.json';
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('3', 32),
                str_repeat('B', 40),
                $root . '/from',
                $root . '/to',
                ['one'],
                'dataDirNoReplace',
            );
            testAssertSame('complete', $intent->advance(), 'original payload moved');
            testAssertSame(true, $intent->markFinishing(), 'finish intent recorded');
            unlink($root . '/to/one');
            file_put_contents($root . '/to/one', 'foreign');
            testAssertSame(false, $intent->markTerminal(), 'foreign destination cannot be certified');
            testAssertSame(
                'finishing',
                DataDirMoveIntent::load($receipt)->phase(),
                'the unproved receipt remains recoverable',
            );
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'ACK receipt remains readable after the empty source root is removed' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/one', 'one');
            $receipt = $root . '/receipts/' . str_repeat('C', 40) . '.json';
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('4', 32),
                str_repeat('C', 40),
                $root . '/from',
                $root . '/to',
                ['one'],
                'dataDirNoReplace',
            );
            testAssertSame('complete', $intent->advance(), 'payload moved');
            testAssertSame(true, $intent->markFinishing(), 'finish intent recorded');
            testAssertSame(true, $intent->markTerminal(), 'daemon DONE recorded');
            testAssertSame(true, $intent->markAckPending(), 'cleanup leaves a receipt');
            rmdir($root . '/from');
            testAssertSame(
                'ack-pending',
                DataDirMoveIntent::load($receipt)->phase(),
                'missing old root cannot strand the ACK',
            );
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'cross-filesystem move refuses before the first file and before receipt publication' => function () {
        $root = dataDirMoveFixture();
        $other = '/dev/shm/datadir-intent-' . bin2hex(random_bytes(8));
        try {
            if (@stat('/dev/shm')['dev'] === @stat($root)['dev']) {
                throw new RuntimeException('Cross-filesystem fixture needs distinct /dev/shm');
            }
            if (!mkdir($other, 0700)) {
                throw new RuntimeException('Cannot create cross-filesystem fixture');
            }
            file_put_contents($root . '/from/one', 'one');
            $receipt = $root . '/receipts/' . str_repeat('E', 40) . '.json';
            try {
                DataDirMoveIntent::prepare(
                    $receipt,
                    str_repeat('f', 32),
                    str_repeat('E', 40),
                    $root . '/from',
                    $other,
                    ['one'],
                    'dataDirNoReplace',
                );
                throw new RuntimeException('expected cross-filesystem refusal');
            } catch (RuntimeException $error) {
                testAssertSame('cross-filesystem', $error->getMessage(), 'classified refusal');
            }
            testAssertSame('one', file_get_contents($root . '/from/one'), 'source remains intact');
            testAssertSame(false, file_exists($other . '/one'), 'destination remains empty');
            testAssertSame(false, file_exists($receipt), 'no pending receipt exists');
        } finally {
            dataDirRemoveFixture($root);
            if (is_dir($other)) {
                dataDirRemoveFixture($other);
            }
        }
    },

    'source writable by another UID refuses before witness publication' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/a', 'A');
            chmod($root . '/from/a', 0666);
            $receipt = $root . '/receipts/' . str_repeat('B', 40) . '.json';
            try {
                DataDirMoveIntent::prepare(
                    $receipt,
                    str_repeat('b', 32),
                    str_repeat('B', 40),
                    $root . '/from',
                    $root . '/to',
                    ['a'],
                    'dataDirNoReplace',
                );
                throw new RuntimeException('unsafe file was accepted');
            } catch (RuntimeException $e) {
                testAssertSame(
                    'untrusted-file',
                    $e->getMessage(),
                    'foreign writer must not mutate a witness inode in place',
                );
            }
            testAssertSame('A', file_get_contents($root . '/from/a'), 'source remains');
            testAssertSame(false, file_exists($receipt), 'no witness was published');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'destination writable by another UID refuses before receipt publication' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/a', 'A');
            chmod($root . '/to', 0777);
            $receipt = $root . '/receipts/' . str_repeat('D', 40) . '.json';
            try {
                DataDirMoveIntent::prepare(
                    $receipt,
                    str_repeat('d', 32),
                    str_repeat('D', 40),
                    $root . '/from',
                    $root . '/to',
                    ['a'],
                    'dataDirNoReplace',
                );
                throw new RuntimeException('unsafe directory was accepted');
            } catch (RuntimeException $e) {
                testAssertSame(
                    'untrusted-directory',
                    $e->getMessage(),
                    'shared writable parent cannot bind a daemon path',
                );
            }
            testAssertSame('A', file_get_contents($root . '/from/a'), 'source remains');
            testAssertSame(false, file_exists($receipt), 'no job receipt was published');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    // R3-OWN-01: inside the configured top the shared payload rule accepts a
    // Windows-like 0777 tree with 0666 files; above it the strict rule stays.
    'below the configured top a Windows-like 0777 tree with 0666 files moves' => function () {
        $root = dataDirMoveFixture();
        try {
            $GLOBALS['topDirectory'] = $root . '/';
            chmod($root . '/from', 0777);
            chmod($root . '/to', 0777);
            mkdir($root . '/from/sub', 0777);
            chmod($root . '/from/sub', 0777);
            file_put_contents($root . '/from/sub/a', 'A');
            chmod($root . '/from/sub/a', 0666);
            testAssertSame(
                '',
                DataDirMoveIntent::destinationReason($root . '/to/new'),
                'the destination preflight accepts the 0777 ancestor',
            );
            $receipt = $root . '/receipts/' . str_repeat('A', 40) . '.json';
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('a', 32),
                str_repeat('A', 40),
                $root . '/from',
                $root . '/to',
                ['sub/a'],
                'dataDirNoReplace',
            );
            testAssertSame('complete', $intent->advance(), 'the payload moves');
            testAssertSame('A', file_get_contents($root . '/to/sub/a'), 'the bytes arrive');
            testAssertSame(false, file_exists($root . '/from/sub/a'), 'the source name is gone');
        } finally {
            unset($GLOBALS['topDirectory']);
            dataDirRemoveFixture($root);
        }
    },
    'above the configured top a writable directory still refuses' => function () {
        $root = dataDirMoveFixture();
        try {
            $GLOBALS['topDirectory'] = $root . '/from/';
            chmod($root . '/to', 0777);
            file_put_contents($root . '/from/a', 'A');
            testAssertSame(
                'destination-root-untrusted',
                DataDirMoveIntent::destinationReason($root . '/to/new'),
                'the destination preflight keeps the strict rule outside the top',
            );
            $receipt = $root . '/receipts/' . str_repeat('B', 40) . '.json';
            try {
                DataDirMoveIntent::prepare(
                    $receipt,
                    str_repeat('b', 32),
                    str_repeat('B', 40),
                    $root . '/from',
                    $root . '/to',
                    ['a'],
                    'dataDirNoReplace',
                );
                throw new RuntimeException('a writable destination outside the top was accepted');
            } catch (RuntimeException $e) {
                testAssertSame('untrusted-directory', $e->getMessage(), 'the move refuses before a receipt');
            }
            testAssertSame(false, file_exists($receipt), 'no receipt was published');
            // '/' is the conf/config.php default outside Docker and no boundary.
            $GLOBALS['topDirectory'] = '/';
            testAssertSame(
                'destination-root-untrusted',
                DataDirMoveIntent::destinationReason($root . '/to/new'),
                'a top of / keeps the strict rule for the destination preflight',
            );
        } finally {
            unset($GLOBALS['topDirectory']);
            dataDirRemoveFixture($root);
        }
    },
    // R4-FS-02: the worker names a vanished source parent as what it is.
    'a vanished source parent is refused as unavailable, not as outside the root' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/a', 'A');
            $receipt = $root . '/receipts/' . str_repeat('C', 40) . '.json';
            try {
                DataDirMoveIntent::prepare(
                    $receipt,
                    str_repeat('c', 32),
                    str_repeat('C', 40),
                    $root . '/from',
                    $root . '/to',
                    ['sub/b', 'a'],
                    'dataDirNoReplace',
                );
                throw new RuntimeException('a missing source parent was accepted');
            } catch (RuntimeException $e) {
                testAssertSame('source-parent-unavailable', $e->getMessage(), 'the refusal says what is missing');
            }
            testAssertSame(false, file_exists($receipt), 'no receipt was published');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    'ready receipt aborts only while all original files remain in place' => function () {
        $root = dataDirMoveFixture();
        try {
            file_put_contents($root . '/from/a', 'A');
            file_put_contents($root . '/from/b', 'B');
            $receipt = $root . '/receipts/' . str_repeat('E', 40) . '.json';
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('e', 32),
                str_repeat('E', 40),
                $root . '/from',
                $root . '/to',
                ['a', 'b'],
                'dataDirNoReplace',
            );
            file_put_contents($root . '/to/b', 'foreign');
            testAssertSame(false, $intent->abortUnmoved(), 'foreign destination holds the receipt');
            testAssertSame(true, is_file($receipt), 'receipt remains discoverable');
            unlink($root . '/to/b');
            testAssertSame(true, $intent->abortUnmoved(), 'unmoved work may be cancelled');
            testAssertSame('A', file_get_contents($root . '/from/a'), 'first source remains');
            testAssertSame('B', file_get_contents($root . '/from/b'), 'second source remains');
            testAssertSame(false, file_exists($receipt), 'cancelled receipt retired');
            $intent = DataDirMoveIntent::prepare(
                $receipt,
                str_repeat('f', 32),
                str_repeat('E', 40),
                $root . '/from',
                $root . '/to',
                ['a', 'b'],
                'dataDirNoReplace',
            );
            testAssertSame('pending', $intent->advance(1), 'first file moved');
            testAssertSame(false, $intent->abortUnmoved(), 'partial move cannot be cancelled');
            testAssertSame(true, is_file($receipt), 'partial receipt remains for recovery');
        } finally {
            dataDirRemoveFixture($root);
        }
    },
    // R4-FS-09: the job journal keeps the strict form of the shared rule,
    // with no relaxed region below the configured top.
    'the job journal rule refuses a writable component even below the top' => function () {
        $root = dataDirMoveFixture();
        $GLOBALS['topDirectory'] = $root . '/';
        try {
            $journal = realpath($root) . '/receipts';
            testAssertSame(true, DataDirMoveIntent::trustedDirectory($journal), 'a private journal is trusted');
            chmod($journal, 0777);
            testAssertSame(
                true,
                ErasedataFilesystemOps::payloadDirectoryTrusted($journal),
                'the payload rule accepts a writable directory below the top',
            );
            testAssertSame(false, DataDirMoveIntent::trustedDirectory($journal), 'the journal rule does not');
            chmod($journal, 01777);
            testAssertSame(true, DataDirMoveIntent::trustedDirectory($journal), 'a sticky one is trusted');
            chmod($journal, 0700);
            symlink($journal, $root . '/alias');
            testAssertSame(
                false,
                DataDirMoveIntent::trustedDirectory(realpath($root) . '/alias'),
                'a link is not a physical journal path',
            );
        } finally {
            unset($GLOBALS['topDirectory']);
            @chmod($root . '/receipts', 0700);
            dataDirRemoveFixture($root);
        }
    },

];

exit(testRunCases($tests));
