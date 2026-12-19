# Motomarket24

WordPress + WooCommerce site for Motomarket24 (local development copy).

**Start here: [HANDOVER.md](HANDOVER.md)** (status, decisions, how to run and test, remaining work). Reference: `MOTOMARKET_Master_Document_v3.0_2026-12-19.txt`.

## Structure

- `app/public/` – WordPress web root (core, `wp-content/themes/motomarket`, `wp-content/plugins/motomarket-core`, uploads)
- `app/sql/` – not in git: database dumps are never committed (see below)
- `evidence/` – test harness and results; `archive/theme-backups/` – old theme backups moved out of the web root
- `conf/` – Local (by Flywheel) service config templates
- `logs/` – local runtime logs (not tracked)

## Not tracked by git

- `app/public/wp-config.php` – database settings and WordPress auth keys/salts (machine-specific, secret)
- `app/.envrc` – Local's generated shell environment
- `logs/`, WordPress upgrade/cache folders, WooCommerce logs and `*.log` files
- A few accidentally created empty files in the web root (listed in `.gitignore`)

## Database dump

Database dumps are not kept in git. `app/sql/local.sql` (a sanitized dump of the Local
development site) was removed from the whole git history on 2026-12-19; a copy is kept
outside the repository (`motomarket24-runtime/backups/app-sql-local-from-197599f.sql` on the
development machine). Old commit IDs map to the new ones in
`evidence/git-history-rewrite-commit-map.tsv`.

To import a dump locally:

```bash
wp db import /path/outside/the/repo/local.sql
wp user update motomarket24-admin --user_pass='choose-a-new-password'
```

## Local setup

1. Create a new Local site and copy `app/public` into it.
2. Create `wp-config.php` from `wp-config-sample.php` and set your own DB credentials and salts.
3. Import the dump (kept outside the repository) and update the site URL (`wp search-replace 'http://motomarket24.local' 'http://your-site.local'`).
