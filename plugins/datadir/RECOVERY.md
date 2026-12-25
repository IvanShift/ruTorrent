# Recovering a held directory change

A held job's recovery document blocks another directory change. An active
daemon Stop/Close claim also blocks Start. The job's
`x-datadir-outcome` notice and server log name the protected JSON document,
the torrent hash (the key), and the refusal. A `.move` receipt beside the
document records the payload identities and witness directory.

Preserve the document, receipt, witnesses, session, and both payload roots,
including any `.rutorrent-datadir-*` directories inside them.
Do not delete a journal entry, clear a daemon claim, rewrite paths, unescape
stored bytes, or remove unknown workspace files to bypass a refusal.

After repairing an unavailable filesystem, permissions, or another reported
cause, retry one job as the service Unix user with its actual PHP binary.

```sh
php85 /rutorrent/app/plugins/datadir/recover.php --retry HASH USER
```

Use the 40 hexadecimal torrent hash and its ruTorrent profile name. Pass
`''` for the default profile. The command acquires the same profile lock as
scheduled recovery and reuses the exact job, native lease and filesystem
proofs. Exit 0 means completion or proven cancellation. Exit 1 retains the
job and reports its document and cause. An unavailable or busy lock also
leaves the job intact. This command does not force a lease release.

`directory-protected` means rTorrent rejected the target. After confirming
the original directory, datadir returns the files to their original names
and releases the claim. Choose a different target for a new request.
A successful change clears the previous datadir outcome and its matching
message. An unrelated tracker message stays in place.

## When the daemon refuses a protected directory

A lost setter reply leaves the job in `setter-pending`. Retry after
restoring RPC access. Only an explicit protection fault can start rollback.
Keep the job on this release until it finishes. If a check fails, preserve
the evidence above and retry only after resolving the cause.

| Reason | What stopped and how to recover |
| --- | --- |
| `directory-protected-rollback-claim-inactive` | A terminal or completed claim leaves files to return. Follow the inactive claim procedure below. Never take a replacement claim. |
| `directory-protected-rollback-paths-ambiguous` | A version 2 job contains a backslash in a daemon path. Stop and establish the original bytes and inode layout offline. Automatic reversal is unsafe. |
| `directory-protected-rollback-move-mismatch` | Receipt presence disagrees with the payload move flag, or a rollback lacks its receipt. Reconcile the original journal and receipt from the same job offline. |
| `directory-protected-daemon-d-directory-unconfirmed` | The daemon directory could not be read. Restore RPC access and verify the session before retrying. |
| `directory-protected-rollback-directory-changed` | The daemon directory differs from the original. Reversal or restart is blocked. Verify the session and restore the confirmed original mapping before retrying. |
| `directory-protected-rollback-receipt-mismatch` | Job ID, hash, roots, ordered file list or phase disagree. Check the matching receipt and mounts offline. Reversal requires a finishing or aborting receipt. |

During `rollback-pending` some files may already be back. In the reasons
below, **source** is the rejected target and **destination** is the
original location. Retry continues in reverse using the same witnesses.

| Reason | What stopped and how to recover |
| --- | --- |
| `directory-protected-rollback-source-outside-root` | A parent in the rejected target is missing or resolves outside it. Restore the correct mount and parent path. |
| `directory-protected-rollback-destination-outside-root` | A parent in the original location is missing or resolves outside it. Restore the original mount and parent path. |
| `directory-protected-rollback-untrusted-directory` | A root or parent failed the directory checks. Verify paths, ownership and permissions on both trees. |
| `directory-protected-rollback-untrusted-file` | A payload file or witness failed the file checks. Verify its identity, ownership and permissions. |
| `directory-protected-rollback-missing-or-changed-witness` | A witness no longer proves the recorded inode. Check the mount and original hard link offline. A copy cannot prove identity. |
| `directory-protected-rollback-changed-source` | A different entry occupies the rejected target name. Identify and preserve it separately before retrying. |
| `directory-protected-rollback-occupied-destination` | A different entry blocks the original name. Identify and preserve it separately before retrying. |
| `directory-protected-rollback-duplicate-owned-inode` | Both names refer to the witnessed inode. Reconcile the links offline and verify which name should remain. |
| `directory-protected-rollback-move-unavailable` | No move callback is available. Restore the service's move implementation. |
| `directory-protected-rollback-move-refused` | A rename or witness link failed. Check the helper, mount and write permissions, then verify both names. |
| `directory-protected-rollback-move-incomplete` | A reported success left an unexpected layout. Check filesystem visibility and both names against the witness. |
| `directory-protected-rollback-unconfirmed` | The final check of all original names, rejected names and witnesses failed. Reconcile the entire layout before retrying. Older releases also used this code for the claim, path, move flag and directory checks above. |

After proof, `cancel-pending` finishes cleanup and restores the daemon
state. An active claim requires another check of the original directory.
In `ack-pending`, retry finishes acknowledgement and retires the job.
Neither phase starts a new transfer.

## Recovering an inactive claim

For a `rollback-pending` job with a `terminal` or `done` claim, the same
`--retry` command can confirm a completed reversal. It checks the download
generation (`d.local_id`), original `d.directory`, job, receipt and file
identities. It cannot rename or link payload files under an inactive claim.
If the original names are already restored, skip to step 4.

1. Stop other writers of both trees. Scheduled recovery may keep running:
   under an inactive claim it only verifies and renames nothing. Stop and close the download,
   keep the same session and verify it stays closed. Check that the hash,
   `local_id` and `previous_directory` match the download. Preserve the
   journal and both trees, including the empty directories.
2. Read the matching `.move` receipt with the application's `JSON::decodeBytes`.
   For each zero-based entry `files[i]`, resolve its exact `path` under
   `source` (original) and `destination` (rejected). Verify the mounts and
   parents. The hard link `witness/i` and exactly one of those two names
   must be regular files with the recorded `identity`. Compare device and
   inode with `stat -c '%d:%i' -- "$witness" "$existing"`. Stop and investigate
   any missing proof, link substitution, collision or other discrepancy.
3. Leave returned files alone. For each file still at the rejected name,
   verify that the original name is free and both names are on the same
   mount. Run GNU `mv -nT -- "$rejected" "$original"` as the service user.
   Recheck each original identity against its witness and verify the
   rejected name is absent. Do not overwrite, copy or remove any witness.
4. Run `recover.php --retry HASH USER` as above. A proven reversal permits
   cleanup, replay of a terminal daemon action and acknowledgement. Replay
   may restore the previous run state. Expect exit 0 and
   `exact job cancelled reason=directory-protected`. Check the download before resuming normal
   operation. On any hold, preserve all evidence and follow its reason.

## Directory cleanup

Payload moves mark new subdirectories with `.rutorrent-datadir-<job>`.
New destination roots and their missing ancestors use the same name with
a `.root` suffix to distinguish it from the witness directory. If the
worker exits before publishing a receipt, retry of the same job can adopt
its own markers. Keep them in place. Success removes the markers. Rollback
also tries a nonrecursive `rmdir` after checking trust, device, inode and
marker. A directory created just before a crash can lack a marker and will
remain. Foreign markers, replaced directories and nonempty directories are
preserved. Older receipts lack some or all directory identities and leave
those directories in place. Readers predating `parents` reject receipts
with that field. Readers predating `roots` reject receipts with `roots`.

## Older jobs and downgrades

`job-paths-ambiguous-unmoved-unproven` means an old release stored escaped
paths and at least one payload file is no longer proven unmoved. Neither
stored spelling identifies the intended payload by itself. An operator
must establish the real payload and receipt-bound device/inode identities
before restoring any interrupted movement. Retry can cancel only after
every source file again has its receipt-bound identity and its destination
has no published file. If that cannot be established, keep the job and
payloads and investigate offline. A generic force-cleanup is unsafe.

Before rolling back to a release with the old XML-RPC string parser,
finish or safely cancel all jobs on this release. Raw quote/backslash jobs
and cancellations with a persisted refusal use version 3 and old readers
retain them. Do not downgrade their version to make an old reader accept
them. Its path comparisons can change bytes or select a neighbouring file.
