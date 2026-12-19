# MotoMarket test evidence

Everything in this folder was produced on the **local copy** of the site
(`http://localhost:8080`, PHP built-in server, local MySQL, WordPress 7.2,
WooCommerce 11.3.2 with HPOS). Nothing here was run on the Clone or the main
site. A local result is never a Clone result.

## Folders

| Folder | What it holds |
|---|---|
| `2026-12-18-stabilization/` | Scripts and JSON results of the 18 Dec stabilization (H1 REST, L1 wp-admin, Batch). Moved here from a temporary folder. The H3, M2, M3 and L2 outputs of that day were never saved to files; they exist only in the session report. Those scripts expect the 18 Dec fixtures (`mmstab_*`). |
| `2026-12-19-final/scripts/` | The harness of the final stage (19 Dec). See below. |
| `2026-12-19-final/results/` | One JSON file per suite and run label: `baseline` = before the fix, `final` = on the final code, other labels = intermediate runs. Also `l6-before-after.json`, the L7 manifest and the Clone package hashes. |
| `2026-12-19-final/CHECKLIST.md` | Every item of the 19 Dec order with its status and evidence type. |

## Evidence types used in the results

- `HTTP`: a real HTTP request to the local copy (cookie login or an Application Password).
- `DB`: a read of the database after the request (`probe.php`, read-only).
- `direct`: a direct PHP call of a function on local test data. Not HTTP, and never Action Scheduler.
- `setup`: preparation of local test data, not a test.
- `static`: reading the code only.

## Running the 19 Dec suites (local copy only)

1. Raise the local auto-increments past the protected range (posts, actions, terms, comments, order items to 5000; users to 500), so no test object can share a number with a protected Clone ID.
2. `wp eval-file scripts/setup_fixtures.php` with `MM_SECRETS_DIR` pointing to a folder **outside the repository**. It writes the test passwords there (`creds.json`) and never prints them.
3. Snapshot the database; `run_all.sh <label>` restores it before every suite.
4. Local-only switches used by the tests (not in git, see `.git/info/exclude`):
   - `mu-plugins/mm-local-no-queue-runner.php`: stops the Action Scheduler async runner and queue batches on the local copy.
   - `mu-plugins/mm-local-test-bacs.php`: offers BACS at checkout through a filter (nothing written to the database) while a flag file exists. Removed after the run.
5. `h3_check.py` edits the local `wp-config.php` for a moment and restores it byte for byte.

`mmlib.py` refuses any base URL other than localhost. Running these suites on the
Clone needs a deliberate change there, new test data and the team's decision
(master document section 47).

## What is not in the repository

No password, Application Password, cookie, nonce or real customer data. The test
accounts only ever existed in the local database, which was restored to its
pre-test backup at the end.
