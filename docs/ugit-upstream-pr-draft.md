# Draft: stage and verify updates before installation

Do not submit until hardware testing is complete. Compare against the current
`turfptax/ugit` default branch and adapt the patch and tests to that repository.
This project started from ugit 2.2.0; only the ugit changes belong in that PR.
The lantern-specific change in `main.py` and this document do not.

## Proposed title

Stage and verify repository downloads before updating device files

## Proposed description

Stage all changed files before installing any of them. Check each staged file
against the GitHub tree's size and Git blob SHA-1, and reject truncated trees.
Abort on download, verification, installation, or deletion failure without
requesting a reset. Deletions happen only after installation.

This prevents a failed or incomplete download from installing a partial set of
files, but installation itself is not transactional: a reset, power failure,
or write error during installation can still leave missing or mixed files.
The existing backup is manual and cannot restore every file type.

Compatibility considerations:

- `pull_all()` now raises on failures instead of returning a log after an
  individual download or deletion fails. `safe_pull_all()` continues to return
  `None` for errors it catches, and does not request a reset on those paths.
- Staging requires free space for all changed files simultaneously. The
  existing safe-update preflight estimates this in addition to backup space;
  ordinary `pull_all()` can fail during staging if storage is insufficient.
- `/.ugit-stage` is reserved. If a reset leaves it behind, subsequent updates
  abort before replacing the backup until it is inspected and removed manually.
- File replacement still removes the old file before renaming its replacement;
  rename-over-existing behavior differs by MicroPython filesystem and port.

## Host tests

Run `python3 -m unittest testing.test_ugit -v` in this repository. Tests cover
successful staging and installation, truncated trees, size and hash mismatch,
HTTP errors, installation errors, stale staging, and avoiding resets after
failure. These host mocks do not establish device filesystem, watchdog, network,
or power-loss behavior.

## Hardware testing checklist

Use an accessible spare device and preserve copies of its files before testing.
Record board, MicroPython version, filesystem, available flash, date, and results.
No hardware tests have been completed yet.

- [ ] Start with the original `ugit.py`; deploy `main.py` and
      `ugit_candidate.py` with the old updater. Confirm the candidate is copied
      into `ugit.py` after restart, and recovery works for an invalid candidate.
- [ ] Perform successful updates with multiple changed and new files, including
      nested paths; verify bytes/hashes, obsolete-file removal, and restart.
- [ ] Disconnect Wi-Fi while a later file is downloading; verify existing live
      files remain unchanged, no updater reset occurs, and the app continues.
- [ ] Serve a truncated file and a same-length corrupt file from a controlled
      test source; verify each update aborts before installation.
- [ ] Test insufficient storage and confirm no live files are installed.
- [ ] Interrupt staging and verify the stale staging directory blocks a retry
      until manually inspected and removed.
- [ ] On a recoverable spare, interrupt installation and test manual recovery;
      do not claim atomic updates or automatic recovery.
- [ ] Test watchdog behavior during slow transfers and record reset cause.
- [ ] Repeat on other MicroPython ports/filesystems available to the maintainer.

## Results

Pending hardware testing.
