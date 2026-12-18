# Motomarket24

WordPress + WooCommerce site for Motomarket24 (local development copy).

## Structure

- `app/public/` – WordPress web root (core, `wp-content/themes/motomarket`, `wp-content/plugins/motomarket-core`, uploads)
- `app/sql/local.sql` – database dump (sanitized, see below)
- `conf/` – Local (by Flywheel) service config templates
- `logs/` – local runtime logs (not tracked)

## Not tracked by git

- `app/public/wp-config.php` – database settings and WordPress auth keys/salts (machine-specific, secret)
- `app/.envrc` – Local's generated shell environment
- `logs/`, WordPress upgrade/cache folders, WooCommerce logs and `*.log` files
- A few accidentally created empty files in the web root (listed in `.gitignore`)

## Database dump

`app/sql/local.sql` is a sanitized dump:

- WordPress user password hashes are blanked (the admin user cannot log in with a password from this dump).
- `session_tokens` user meta (login sessions) has been removed.
- No WordPress auth keys/salts or database credentials are present (those live in `wp-config.php`, which is not committed).

To import and log in locally:

```bash
wp db import app/sql/local.sql
wp user update motomarket24-admin --user_pass='choose-a-new-password'
```

## Local setup

1. Create a new Local site and copy `app/public` into it.
2. Create `wp-config.php` from `wp-config-sample.php` and set your own DB credentials and salts.
3. Import `app/sql/local.sql` and update the site URL (`wp search-replace 'http://motomarket24.local' 'http://your-site.local'`).
