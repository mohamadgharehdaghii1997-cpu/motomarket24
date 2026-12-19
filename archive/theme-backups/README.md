# Old theme backup copies (moved out of the web root)

These 62 files were `*.backup*` copies inside `app/public/wp-content/themes/motomarket/`.
Being under the web root, the web server served them as plain text: for example
`functions.php.backup-...` returned the full PHP source with HTTP 200 (checked on the
local copy on 2026-12-19). They are not used by WordPress or by the build.

On 2026-12-19 (audit item L7) they were moved here with `git mv`, keeping their
content and history. The same folder structure as the theme is kept.

- Manifest with sizes and SHA-256 before/after the move:
  `evidence/2026-12-19-final/results/l7-theme-backups-manifest.tsv` (0 mismatches).
- No password, key or token was found in them (pattern scan).
- The public GitHub repository already contained them; moving them does not change
  who can see them there. It only takes them off the website.
- Clone/production: use `MM-CLONE-DEPLOY_2026-12-19_L7-move-theme-backups.sh`
  (moves only files whose checksum matches, never deletes).

فارسی: این ۶۲ فایل پشتیبان قدیمی قالب بودند که از داخل پوشه عمومی وب در دسترس بودند
(مثلاً سورس کامل functions.php با پاسخ ۲۰۰). در ۱۹ دسامبر ۲۰۲۶ بدون تغییر محتوا به این
پوشه بیرون از web root منتقل شدند. فهرست و Checksum قبل و بعد در فایل manifest بالا است.
