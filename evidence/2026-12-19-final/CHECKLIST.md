# Final stage 19 Dec 2026: checklist

Updated for the handover stage (master document v3.0): D21 replaces the "status change confirms the payment" path; D17–D20 added at the end.

Local copy only. "Clone" is never done: the Clone is not reachable from this
machine. Evidence types: HTTP, DB, direct, static (see `../README.md`). Result
files are in `results/` (`<suite>-baseline.json` = before the fix,
`<suite>-final.json` = final code).

## Sections 3–7 of the order

| Item | Code changed | Test | Result (before → after) | Clone | Your decision needed |
|---|---|---|---|---|---|
| H1 REST route case | no (18 Dec) | HTTP 27 cases | 27/27 on final code | NOT TESTED | no |
| L1 wp-admin action | no (18 Dec) | HTTP 19 cases | 19/19 | NOT TESTED | no |
| H3 code on screen | no (18 Dec) | HTTP | H3-1..3 (h3-final.json) | NOT TESTED | no |
| M2 per-number lock | no (18 Dec) | HTTP, 3 parallel PHP processes | before M2: 3 sign-ins with one code → after: 1 | NOT TESTED | no |
| M3 public names | no (18 Dec) | HTTP + DB | existing account unchanged (M3-1); review author display NOT TESTED | NOT TESTED | no |
| L2 suggestions | no (18 Dec) | HTTP AJAX | password/hidden/out-of-stock cases pass (L2-1, L2-2) | NOT TESTED | no |
| H2 manual BACS confirmation | yes (74da516, a012b37) | HTTP + DB + direct | 7/14 → 18/18 (H2-17 found after the first final run: 17/18 → 18/18) | NOT TESTED | D21 (confirm the status-change path) |
| Review pause (D15) | yes (74da516) | HTTP + direct | H2-9..11, 15, 15b pass | NOT TESTED | no |
| L6 pointless actions | yes (74da516) | direct + DB | paid order: 1 → 0 actions | NOT TESTED | no |
| M1 vendor orders | yes (cae9f49) | HTTP + DB | 5/14 → 15/15 (incl. L5) | NOT TESTED | no |
| L5 admin-created orders | yes (cae9f49) | HTTP (REST + order-screen AJAX) + DB | L5-1..3 pass | NOT TESTED | no |
| M4 legacy customers | yes (9efddcb) | HTTP + DB | 4/10 → 10/10 | NOT TESTED | D20 (support process) |
| D6 published stores | yes (e216990) | HTTP | d6 5/11 → 11/11 | NOT TESTED (Q7 first) | no |
| L3 one ownership rule | yes (e216990) | HTTP | L3-1 wp-admin 200 / REST 403 → 200 / 200 | NOT TESTED (Q8 first) | no |
| L4 cart store status | yes (e216990) | HTTP Store API | order created → 409 | NOT TESTED | no |
| D4 Trash only | yes (d046ace) | HTTP + DB | 3/8 → 8/8 | NOT TESTED | no |
| L7 theme backups | yes (5f6ae13) | HTTP + checksum | public PHP source 200 → 404; 62/62 checksums equal | script ready, NOT DONE | run the script on Clone |

## Section 8 (other paths)

| Path | Status | Evidence |
|---|---|---|
| wc/v4 | closed to vendors in advance (not registered in WC 11.3.2) | HTTP SEC-10 (404); static |
| REST routes and ownership regexes | ok | HTTP 27/27, d6, sec |
| AJAX paths | fixed: featured, term ordering | HTTP SEC-7, SEC-9 |
| Quick Edit / Bulk Edit | fixed: variation re-parenting, term creation; author/store change blocked by WP (static) | HTTP SEC-3, SEC-6 |
| Link All | ok | HTTP J6–J8 |
| Generate Variations | ok | HTTP P6, N4 |
| CSV Import and its AJAX | not reachable by vendors (import capability) | static; HTTP NOT TESTED |
| Trash / Restore / permanent delete | fixed (D4) | HTTP del 8/8, D1–D7 |
| Product and category editing | fixed: publish rule outside the WooCommerce save | HTTP SEC-4 |
| Global attributes and terms | fixed: no new terms for vendors | HTTP SEC-5, SEC-6, N6 |
| Other vendors' variations | ok | HTTP L3-4, N9, N10, J4, J5 |
| Draft and password products | fixed: Abilities API; Store API/REST already safe | HTTP SEC-1, V-1..5, L2-1 |
| Search and suggestions | ok | HTTP L2-1, L2-2 |
| Customer data in orders | fixed (M1) | HTTP M1-2 |
| Vendor access to other vendors' data | fixed (Abilities, featured, images) | HTTP sec 14/14 |
| Mobile login, OTP, rate limit, IP | ok; real concurrency tested | HTTP m4, m2-concurrency |
| Site Editor and silk | pages load without PHP or MotoMarket JavaScript errors | HTTP smoke 19/19; headless Chrome console on 14 guest/admin/vendor pages incl. the Site Editor: 0 MotoMarket errors (others: favicon 404, offline wp.com tracking, wc-admin options 403 for the vendor, TinyMCE unload policy); Site Editor blocks: 18 Dec UI |
| PHP errors | none from MotoMarket code | debug.log after every run (only WordPress.org update checks offline, and WP core `post_view` notices caused by the test's own Quick Edit request) |
| WooCommerce and HPOS | HPOS on locally; all order tests ran on HPOS | HTTP h2, m1 |

## Section 11 (open and optional items)

| Item | Status |
|---|---|
| MM-SEC-07 | done for the paths found (SEC-3, SEC-6) |
| Other Link All branches | J6–J8 locally; more branches: OPEN (Clone) |
| PROD-01 edit paths | covered by d6/L3/sec; OPEN on Clone |
| CSV Import via AJAX | static only (vendors lack the import capability) |
| Front-end vendor dashboard | OPEN (new feature, needs design) |
| Returns and the 7-day text | OPEN (D10) |
| MM-FIN | OPEN (new feature) |
| MM-CUST | mobile login done locally; SMS provider OPEN (D7) |
| Editor preview without silk | OPEN (cosmetic) |
| Bookmarks and product details | unchanged since 18 Dec; smoke pages load |
| Manual-review state | recorded (start time, by, paused seconds, notes) |
| v2.9 and addenda | updated (revision 1) |

## Notes on result labels

- `baseline` means "run on the code as it was before this stage's change to that area". For `l2` and `var` there was no change in this stage: `l2-baseline` already ran on the 18 Dec L2 fix (it completes the cases that were NOT TESTED then), and `var-baseline` shows WooCommerce already blocks variations of a draft parent.
- `sec-baseline` ran after the D4 commit, so SEC-2 (permanent delete through the Abilities API) was already stopped by the D4 backstop (500 "delete failed"); after the security commit it is 403.
- `m2-concurrency-before-m2-9e803e2` ran with `customer-mobile-login.php` temporarily taken from commit 9e803e2 (before M2) and restored right after (git status clean).
- `h2-before-h2-17-fab97da` shows the follow-up bug (an order confirmed before this code flagged and hidden when completed), fixed in a012b37.
- `as-guard-final.tsv`: Action Scheduler log rows from runs and the status of test-created actions, read after each suite before the next restore.
- `legacy-*` are the 18 Dec suites (H1 REST, L1 wp-admin, Batch) re-run on the 19 Dec fixtures.

## Handover stage (owner decisions D7, D10, D17–D21)

| Item | Code changed | Test | Result | Clone |
|---|---|---|---|---|
| D21 only the "confirm payment" action confirms | yes (a7b814c + set_paid fix) | HTTP + DB; real concurrency (3 PHP processes) | h2 22/22 incl. H2-19/19b (REST set_paid no longer confirms; before the fix H2-19b confirmed and reduced stock); 6 simultaneous confirms → 1 confirmation, stock −1 | NOT TESTED |
| D18 featuring admin-only | yes (dfef7e2) | HTTP + DB | D18-1..7 pass (sec 24/24) | NOT TESTED |
| D17 tags admin-only | no new code (pre_insert_term from 0a76dca) | HTTP + DB | D17-1..3 pass | NOT TESTED |
| D20 manual link after identity check | yes (7c08c75) | HTTP + DB | D20-1..5, D20-2b pass (m4 21/21) | NOT TESTED |
| D19 Clone guard | file `MM-CLONE-GUARD_mu-plugin_no-queue-runner.php` (no environment check) | lint + direct WP-CLI check (without: true/false, with: false/true) | ready; install on Clone BLOCKED (no access) | BLOCKED |
| M3 review author / number exposure | no | HTTP + DB | M3-2 pass | NOT TESTED |
| Password reset / registration | no | HTTP | ACC-1..4 pass | NOT TESTED |
| D7 SMS provider | no (none chosen) | — | mobile login not enabled on the main site | — |
| D10 7-day returns text | no (kept) | — | — | — |
| Git history: DB dump removed | history rewritten (filter-branch) | grep/ls-tree checks | 0 commits with app/sql/local.sql; trees identical otherwise | — |

The Clone patch base 197599f is ac0d1a0 in the rewritten history (same code). Commit IDs above are after the history rewrite; old → new: `../git-history-rewrite-commit-map.tsv`.
