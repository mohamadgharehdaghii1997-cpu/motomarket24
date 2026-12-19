# MotoMarket — راهنمای تحویل و ادامه کار (۱۹ دسامبر ۲۰۲۶)

این فایل نقطه شروع کسی است که کار را ادامه می‌دهد (مالک پروژه، تیم یا ChatGPT). مرجع کامل: `MOTOMARKET_Master_Document_v3.0_2026-12-19.txt` (وضعیت جاری §42، داده‌های محافظت‌شده §43، تصمیم‌ها §44، روال Clone §47، کار ۱۹ دسامبر §48 و §50).

## ۱. وضعیت در یک نگاه

- همه کارهای کد این مرحله روی **نسخه محلی** پیاده و با HTTP واقعی آزمایش شده‌اند. **روی Clone و سایت اصلی هیچ چیز منتقل یا آزمایش نشده است** (Clone از کامپیوتر توسعه در دسترس نبود). بنابراین هیچ مورد محلی COMPLETE نیست؛ وضعیت آن‌ها PARTIALLY VERIFIED است.
- Main و Production تغییر نکرده‌اند. Action Scheduler اجرا نشد؛ داده‌های محافظت‌شده دست نخوردند.
- شاخه اصلی: `main`. آخرین Commit: Commit سند همین مرحله پس از 35d5f7c (با `git log -1` ببینید؛ پس از پاک‌سازی تاریخچه، شناسه‌های قدیمی در `evidence/git-history-rewrite-commit-map.tsv`).
- Repository خصوصی: https://github.com/GreatRedem/motomarket24 (PRIVATE، شاخه `main`؛ remote محلی با نام `private`). Push تأیید شد (سند مادر §50.9-ب). مخزن قدیمی تیم (`origin`) **عمومی (Public)** است و این حساب فقط اجازه خواندن دارد؛ main آن تغییر نکرد. به تصمیم یک‌باره کاربر، همه کار به‌صورت PR عمومی از Fork ارسال شد: https://github.com/mohamadgharehdaghii1997-cpu/motomarket24/pull/1 (سند مادر §50.9-ج).
- هش LF فایل‌های اصلی: `motomarket-core.php` `576dfae8a0882e05dced65532ff81248896379a9c0354987ee81c752383fb21b`؛ `customer-mobile-login.php` `cfeac1ea9f04725d3a1035dd547d89bab5f8381779335de95ed59799db7db856`.

## ۲. نقشه مخزن

| مسیر | محتوا |
|---|---|
| `app/public/wp-content/plugins/motomarket-core/` | افزونه اصلی (فروشنده، فروشگاه، سفارش، پرداخت، REST، ورود موبایل در `includes/customer-mobile-login.php`) |
| `app/public/wp-content/themes/motomarket/` | قالب فرزند (Block theme، daisyUI 5 «silk» با پیشوند `tw:`) |
| `MOTOMARKET_Master_Document_v3.0_2026-12-19.txt` | سند مادر جاری (فارسی) |
| `MOTOMARKET_Master_Document_v2.9_…` و `MOTOMARKET_Addendum_36..40_…` | سابقه |
| `MM-CLONE-DEPLOY_2026-12-19_*`، `MM-CLONE-PRECHECK_READONLY_queries_2026-12-19.sql`، `MM-CLONE-GUARD_mu-plugin_no-queue-runner.php` | بسته انتقال به Clone (§47) |
| `evidence/` | اسکریپت‌های آزمون و خروجی‌ها؛ `evidence/README.md` و `evidence/2026-12-19-final/CHECKLIST.md` |
| `archive/theme-backups/` | ۶۲ فایل backup قدیمی قالب (بیرون از web root) |
| `package.json` | ساخت CSS: `npm install` سپس `npm run build:css` → `themes/motomarket/assets/css/daisy.css` |

`app/sql/local.sql` از مخزن و از تاریخچه Git حذف شده است (§50). نسخه محلی آن بیرون از مخزن در `motomarket24-runtime/backups/` نگه داشته می‌شود.

## ۳. اجرای محلی (ویندوز)

پیش‌نیاز: پوشه کناری `motomarket24-runtime` (PHP 8.3 و MySQL 8.4 قابل‌حمل؛ در مخزن نیست).

```
motomarket24-runtime\start-site.bat      (MySQL + سرور PHP روی http://localhost:8080)
motomarket24-runtime\stop-site.bat
php wp-cli.phar --path=app/public ...    (WP-CLI)
```

Push فقط شاخه `main` به remote `private` (هرگز `--mirror` یا `--all`).

در `wp-config.php` محلی (در git نیست): `WP_ENVIRONMENT_TYPE` = `local`، `DISABLE_WP_CRON`، `MOTOMARKET_OTP_DEV_DISPLAY` = true (نمایش کد ورود روی صفحه؛ هرگز روی سایت اصلی). mu-plugin محلی `mm-local-no-queue-runner.php` (در git نیست) اجرای خودکار Action Scheduler را می‌بندد؛ آن را نگه دارید.

## ۴. آزمون‌ها

همه فقط روی نسخه محلی. روش کامل: `evidence/README.md`.

1. AUTO_INCREMENT جدول‌های posts، actionscheduler_actions، terms، comments و order_items را به ۵۰۰۰ و users را به ۵۰۰ برسانید (تا شناسه آزمون هرگز با شناسه محافظت‌شده یکی نشود).
2. `wp eval-file evidence/2026-12-19-final/scripts/setup_fixtures.php` با `MM_SECRETS_DIR` بیرون از مخزن.
3. Snapshot دیتابیس، سپس `bash evidence/2026-12-19-final/scripts/run_all.sh <label>`.
4. برای H2 و پرداخت: mu-plugin محلی BACS با فایل پرچم (§48.1). COD دست نمی‌خورد.

آخرین اجرای کامل (برچسب final، روی Commit نهایی کد): h2 22/22، pay-concurrency 4/4، m1 15/15، m4 21/21، d6 11/11، l4 2/2، var 5/5، del 8/8، l2 2/2، sec 24/24، m2-concurrency 5/5، h3 3/3، smoke 19/19، console 15/15، H1 REST 27/27، L1 wp-admin 19/19، Batch 8/8 (همه HTTP واقعی روی نسخه محلی؛ جزئیات `evidence/2026-12-19-final/results/*-final.json`).

## ۵. قواعد غیرقابل تغییر

- فقط Clone و محلی؛ Main و Production دست نخورند.
- Action Scheduler اجرا نشود: نه QueueRunner، نه run()، نه do_batch()، نه process_action، نه action_scheduler_run_queue، نه WP-Cron، نه Async Runner. روی Clone فایل Guard (D19) نصب بماند.
- داده‌های محافظت‌شده (§43): Actionهای 751، 753، 755، 777، 778؛ سفارش‌های 85، 86، 93، 110، 112، 125، 126؛ محصولات 46، 74، 77، 111، 122، 127، 68؛ Variationهای 80 و 113؛ فروشگاه‌های 36 و 44. اجرا، تغییر، حذف، لغو، پاک‌سازی یا استفاده برای آزمون ممنوع است.
- آزمون ایستا را آزمون Runtime، فراخوانی مستقیم را HTTP، و آزمون محلی را آزمون Clone معرفی نکنید.
- هیچ اطلاعات محرمانه، Dump دیتابیس یا داده مشتری در Git قرار نگیرد.

## ۶. تصمیم‌های نهایی مالک (۱۹ دسامبر) — دوباره نپرسید

COD غیرفعال؛ فروشنده فقط Trash (حذف دائمی ممنوع)؛ Batch حداکثر ۱۰۰؛ فقط فروشگاه Published معتبر است؛ Variation تابع والد؛ ایمیل Checkout می‌ماند؛ فروشنده فقط Processing و Completed؛ بررسی دستی مهلت را متوقف می‌کند؛ مرجوعی ۷ روزه می‌ماند (D10)؛ سرویس پیامک انتخاب نشده و ورود موبایل روی سایت اصلی فعال نمی‌شود (D7)؛ تگ فقط با مدیر (D17)؛ ویژه کردن فقط با مدیر (D18)؛ Guard روی Clone (D19)؛ اتصال خودکار فقط برای شماره یکتا، بقیه فقط دستی پس از احراز هویت (D20)؛ فقط عملیات «تأیید پرداخت» پرداخت را تأیید می‌کند، تغییر وضعیت نه (D21).

## ۷. کارهای باقی‌مانده (به ترتیب پیشنهادی)

1. **Clone (BLOCKED تا دسترسی):** روی Clone به ترتیب §47 سند مادر: نصب Guard (D19) و بررسی آن با `wp eval` (باید `bool(false) bool(true)`) → Q9 → Q0 تا Q13 (فقط‌خواندنی) → Backup → اعمال Patch افزونه و قالب → مقایسه هش → آزمون‌های `evidence` با داده آزمایشی جدید → در صورت تأیید، L7 با اسکریپت آن. تا آن زمان همه موارد محلی PARTIALLY VERIFIED می‌مانند.
2. **مخزن قدیمی تیم (فوری):** عمومی است و `app/sql/local.sql` تاریخچه قدیمی آن بدون ورود قابل دریافت است (اطلاعات محرمانه‌ای در آن پیدا نشد؛ تعویض اعتبارنامه لازم نیست). مالک PR شماره ۱ را بررسی و Merge کند؛ Merge تاریخچه را پاک نمی‌کند، پس مخزن را خصوصی یا حذف کند، یا تاریخچه آن را با تاریخچه پاک‌شده جایگزین کند (سند مادر §50.9-ج).
3. **سرویس پیامک (D7):** انتخاب سرویس، نوشتن Adapter روی فیلتر `motomarket_otp_send_sms` (کلید فقط در wp-config.php)، آزمون روی Clone، سپس تصمیم فعال‌سازی روی سایت اصلی.
4. **BLOCKED با مجوز مستقل:** Callback مربوط به Action 777 (MM-PAY-02) و MM-PAY-03 (Order 110).
5. **توسعه جدید (OPEN):** داشبورد فرانت‌اند فروشنده، MM-FIN (تسویه)، فرایند مرجوعی (متن ۷ روزه می‌ماند)، بقیه MM-CUST، بارگذاری daisy.css در پیش‌نمایش ویرایشگر.
6. **کم‌اولویت:** حساب‌های ساخته‌شده پیش از M3 هنوز display_name شماره‌ای دارند (تغییر فقط با تصمیم مالک)؛ آزمون HTTP اختیاری CSV Import با AJAX.

## ۸. بررسی سریع وضعیت

```
git log --oneline -15
git status
sha256sum app/public/wp-content/plugins/motomarket-core/motomarket-core.php   (LF؛ روی ویندوز: git show HEAD:<path> | sha256sum)
bash evidence/2026-12-19-final/scripts/run_all.sh check     (پس از گام‌های ۱ تا ۳ بخش ۴)
```
