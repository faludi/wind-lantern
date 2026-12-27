# Settings Update Interval Reset Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Restore the server-stored Settings Update Interval to 15 minutes after it has remained below 15 for more than 15 days without any settings changes.

**Architecture:** Persist a Unix timestamp for the last actual settings change, update it through both full and autosaved settings writes, and enforce expiry in the authenticated server check-in before returning the settings payload. Routine check-ins do not update this timestamp. A migration initializes existing rows at migration time.

**Tech Stack:** PHP, MySQL, SQLite-backed PHP/Python tests.

**Spec:** [2026-12-27-settings-update-interval-reset-design.md](../specs/2026-12-27-settings-update-interval-reset-design.md)

## Global Constraints

- Start or restart the 15-day period whenever any setting actually changes.
- After strictly more than 15 days below 15 minutes, set the stored interval to 15 at the lantern's next check-in and increment its settings revision.
- Leave intervals of 15 minutes or longer unchanged.
- Track the last settings change separately from general row updates, because check-ins also update the row.
- For existing low intervals, start tracking from the migration time because their settings-change history is unknown.

## Review Focus

- An unrelated settings change must restart the interval timeout. Test in Tasks 1 and 2.
- Saving unchanged settings must not restart the timeout. Test in Task 1.
- Exactly 15 days must not trigger reset; the first second beyond it must. Test in Task 2.
- Intervals of 15 minutes or longer must remain unchanged, even with an old settings timestamp. Test in Task 2.
- Existing rows must receive migration time rather than being treated as already expired. Test in Task 1.

---

### Task 1: Track the last actual settings change

**Files:**
- Modify: `html/schema.sql`
- Create: `html/migrations/20261227_expire_short_settings_update_intervals.sql`
- Modify: `html/settings_actions.php`
- Modify: `testing/test_settings_actions.php`
- Modify: `testing/test_lantern_endpoints.py`
- Modify: `testing/setup.md`

**Interfaces:**
- Add `settings_last_changed_at` as a Unix-seconds database field.
- Full settings saves update it to `time()` only when any setting value actually changes.
- Autosaves update it to `time()` only when any submitted setting value actually changes.
- The migration initializes this field to its execution time for every existing lantern.

- [ ] **Step 1: Write failing setting-write and migration tests**

In `testing/test_settings_actions.php`, add the timestamp column to its SQLite table and test that full saves and autosaves update it when a setting changes, including when the interval itself stays low, and preserve it for unrelated unchanged or identical saves. In `testing/test_lantern_endpoints.py`, apply the migration to a pre-migration SQLite table with a fixed `UNIX_TIMESTAMP()` test function and assert that an existing row receives that timestamp.

- [ ] **Step 2: Run the targeted PHP test and verify it fails**

Run: `php testing/test_settings_actions.php`
Expected: FAIL because the persistence functions do not maintain the last-settings-change timestamp.

- [ ] **Step 3: Add the field, migration, and write-path updates**

Add the field with a zero default to `html/schema.sql`. In the migration, add the field and initialize all existing rows with `UNIX_TIMESTAMP()`. Update both `persist_lantern_settings` and `persist_autosaved_settings` in `html/settings_actions.php` to set the timestamp to `time()` only when actual setting values change. Add the field to the SQLite schema in `testing/test_lantern_endpoints.py`. Document the migration in `testing/setup.md`.

- [ ] **Step 4: Verify setting writes and migration initialization**

Run: `php testing/test_settings_actions.php`
Run: `python3 -m unittest testing.test_lantern_endpoints -v`
Expected: PASS; tests cover both settings write paths, unchanged saves, and migration-time initialization of pre-existing rows.

### Task 2: Reset expired low intervals at check-in

**Files:**
- Modify: `html/lantern_checkin.php`
- Modify: `html/settings_actions.php`
- Modify: `testing/test_settings_actions.php`
- Modify: `testing/test_lantern_endpoints.py`

**Interfaces:**
- The check-in row contains `settings_last_changed_at` from Task 1.
- Before building the GET response, when the interval is below 15 and `time() - settings_last_changed_at > 15 * 24 * 60 * 60`, persist 15 and increment `settings_revision`; update the response row to match.
- `should_reset_settings_update_interval(array $settings, int $now): bool` provides a deterministic strict-boundary predicate for both endpoint behavior and fixed-time tests.

- [ ] **Step 1: Write failing authenticated check-in tests**

Add a fixed-time predicate test proving exactly 15 days is not expired, one second beyond is expired, and intervals of 15 or greater are not expired. Add authenticated endpoint tests proving an expired interval is persisted and returned as 15 with the revision incremented, a recent unrelated settings change prevents reset, and an interval of at least 15 is preserved with an old settings timestamp.

- [ ] **Step 2: Run the targeted endpoint tests and verify they fail**

Run: `php testing/test_settings_actions.php`
Run: `python3 -m unittest testing.test_lantern_endpoints -v`
Expected: FAIL because the expiry predicate is absent and check-in currently returns the stored low interval unchanged.

- [ ] **Step 3: Enforce the expiry before constructing the check-in response**

In `html/settings_actions.php`, add `should_reset_settings_update_interval(array $settings, int $now): bool` using the strict interval `< 15` and elapsed-seconds `> 15 * 24 * 60 * 60` conditions. In `html/lantern_checkin.php`, after authentication and before response construction, call the predicate with `time()`. On expiry, persist 15, set `settings_last_changed_at` to the current Unix time, increment `settings_revision`, and update the in-memory row used for the response.

- [ ] **Step 4: Verify the endpoint behavior**

Run: `bash -c 'php testing/test_settings_actions.php && python3 -m unittest testing.test_lantern_endpoints -v'`
Expected: PASS; the predicate covers the exact boundary, while the endpoint tests verify persisted/returned state after expiry, a recent unrelated setting change, and intervals of 15 or greater.
