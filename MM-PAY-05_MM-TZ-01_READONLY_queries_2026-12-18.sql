-- =====================================================================
-- MotoMarket — MM-PAY-05 و MM-TZ-01 — Queryهای فقط‌خواندنی
-- تاریخ: 2026-12-18 — تهیه‌کننده: Claude (الحاقیه ۳۶، بخش ۳۶.۵)
--
-- نوع آزمون: Database Verification (فقط‌خواندنی). هیچ INSERT/UPDATE/DELETE ندارد.
-- همه Queryها داخل START TRANSACTION READ ONLY اجرا می‌شوند؛ هر دستور نوشتنی
-- توسط MySQL رد می‌شود. در پایان ROLLBACK اجرا می‌شود.
--
-- محل اجرا: ابتدا فقط Clone (دیتابیس ثبت‌شده: motomarket24_testclone).
-- سایت اصلی: فقط با مجوز صریح و جداگانه کاربر.
-- پیش‌فرض: پیشوند جدول‌ها wp_ است. اگر Q0 پیشوند دیگری نشان داد، اجرا را متوقف کنید.
--
-- نمونه اجرا (از Site Shell محیط Local؛ اتصال را مانند گزارش‌های قبلی تنظیم کنید):
--   mysql -u root -p --default-character-set=utf8mb4 --table motomarket24_testclone \
--     < MM-PAY-05_MM-TZ-01_READONLY_queries_2026-12-18.sql > mm-pay-05_output.txt
-- خروجی کامل (mm-pay-05_output.txt) را بدون ویرایش برای ثبت در الحاقیه ارسال کنید.
--
-- هیچ Action Scheduler، Cron یا Callbackی اجرا نمی‌شود. هیچ سفارشی تغییر نمی‌کند.
-- =====================================================================

SET SESSION time_zone = '+00:00';
START TRANSACTION READ ONLY;

-- Q0 — شناسایی محیط و دیتابیس فعال
SELECT 'Q0_ENV' AS q, DATABASE() AS db_name, @@version AS mysql_version,
       UTC_TIMESTAMP() AS checked_at_utc,
       (SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'wp_wc_orders') AS has_wp_wc_orders;

SELECT 'Q0_OPTIONS' AS q, option_name, option_value
FROM wp_options
WHERE option_name IN (
  'siteurl', 'home', 'timezone_string', 'gmt_offset',
  'woocommerce_version', 'woocommerce_custom_orders_table_enabled',
  'woocommerce_custom_orders_table_data_sync_enabled'
)
ORDER BY option_name;

-- Q1 — MM-TZ-01: مقایسه زمان UTC و محلی برای سفارش‌های 110 و 125
-- (تبدیل محلی فقط برای مقایسه با گزارش‌هاست و به منطقه زمانی Q0 وابسته است.)
SELECT 'Q1_TZ' AS q, o.id AS order_id, od.date_paid_gmt,
       DATE_ADD(od.date_paid_gmt, INTERVAL 180 MINUTE) AS if_plus_0300,
       DATE_ADD(od.date_paid_gmt, INTERVAL 210 MINUTE) AS if_plus_0330,
       (SELECT meta_value FROM wp_wc_orders_meta mm
         WHERE mm.order_id = o.id AND mm.meta_key = '_motomarket_checkout_expiry_timestamp'
         LIMIT 1) AS expiry_ts,
       FROM_UNIXTIME((SELECT meta_value FROM wp_wc_orders_meta mm
         WHERE mm.order_id = o.id AND mm.meta_key = '_motomarket_checkout_expiry_timestamp'
         LIMIT 1)) AS expiry_utc
FROM wp_wc_orders o
LEFT JOIN wp_wc_order_operational_data od ON od.order_id = o.id
WHERE o.id IN (110, 125, 126)
ORDER BY o.id;

-- Q2 — MM-PAY-05: خلاصه سفارش‌های Checkout بر اساس وضعیت و وجود Marker پرداخت
SELECT 'Q2_SUMMARY' AS q, o.status,
       IFNULL(pc.meta_value, '(none)') AS payment_confirmed,
       COUNT(DISTINCT o.id) AS orders
FROM wp_wc_orders o
JOIN wp_wc_orders_meta og
  ON og.order_id = o.id AND og.meta_key = '_motomarket_checkout_origin' AND og.meta_value = 'yes'
LEFT JOIN wp_wc_orders_meta pc
  ON pc.order_id = o.id AND pc.meta_key = '_motomarket_payment_confirmed'
WHERE o.type = 'shop_order'
GROUP BY o.status, IFNULL(pc.meta_value, '(none)')
ORDER BY o.status;

-- Q3 — MM-PAY-05: سفارش‌های در معرض خطر
-- origin=yes، بدون Marker، در وضعیتی که Callback آن را لغو می‌کند؛
-- چه Action انقضا داشته باشند و چه نه.
SELECT 'Q3_AT_RISK' AS q,
       o.id AS order_id, o.status, o.payment_method, o.date_created_gmt,
       od.date_paid_gmt, od.order_stock_reduced, od.recorded_sales,
       MAX(CASE WHEN m.meta_key = '_motomarket_checkout_expiry_timestamp' THEN m.meta_value END) AS expiry_ts,
       FROM_UNIXTIME(MAX(CASE WHEN m.meta_key = '_motomarket_checkout_expiry_timestamp' THEN m.meta_value END)) AS expiry_utc,
       MAX(CASE WHEN m.meta_key = '_motomarket_bacs_expiry_timestamp' THEN m.meta_value END) AS bacs_expiry_ts,
       MAX(CASE WHEN m.meta_key = '_motomarket_bacs_manual_review' THEN m.meta_value END) AS manual_review,
       (SELECT GROUP_CONCAT(CONCAT(a.action_id, ':', a.hook, ':', a.status, '@', a.scheduled_date_gmt)
                            ORDER BY a.action_id SEPARATOR ' | ')
          FROM wp_actionscheduler_actions a
         WHERE a.hook IN ('motomarket_expire_unpaid_checkout_order', 'motomarket_expire_unpaid_bacs_order')
           AND JSON_VALID(a.args)
           AND CAST(JSON_UNQUOTE(JSON_EXTRACT(a.args, '$.order_id')) AS UNSIGNED) = o.id
       ) AS expiry_actions
FROM wp_wc_orders o
JOIN wp_wc_orders_meta og
  ON og.order_id = o.id AND og.meta_key = '_motomarket_checkout_origin' AND og.meta_value = 'yes'
LEFT JOIN wp_wc_order_operational_data od ON od.order_id = o.id
LEFT JOIN wp_wc_orders_meta m
  ON m.order_id = o.id
 AND m.meta_key IN ('_motomarket_checkout_expiry_timestamp', '_motomarket_bacs_expiry_timestamp',
                    '_motomarket_bacs_manual_review')
WHERE o.type = 'shop_order'
  AND o.status IN ('wc-pending', 'wc-on-hold', 'wc-processing', 'wc-completed')
  AND NOT EXISTS (SELECT 1 FROM wp_wc_orders_meta p
                   WHERE p.order_id = o.id AND p.meta_key = '_motomarket_payment_confirmed'
                     AND p.meta_value = 'yes')
GROUP BY o.id, o.status, o.payment_method, o.date_created_gmt,
         od.date_paid_gmt, od.order_stock_reduced, od.recorded_sales
ORDER BY o.id;

-- Q4 — متاهای MotoMarket سفارش‌های محافظت‌شده (فقط خواندن)
-- برای پاسخ به این سؤال که آیا 85، 86 و 93 متای origin دارند.
SELECT 'Q4_PROTECTED_META' AS q, order_id, meta_key, meta_value
FROM wp_wc_orders_meta
WHERE order_id IN (85, 86, 93, 110, 112, 125, 126)
  AND meta_key LIKE '\_motomarket%'
ORDER BY order_id, meta_key;

-- Q5 — همه Actionهای MotoMarket (فقط خواندن؛ هیچ Action اجرا نمی‌شود)
SELECT 'Q5_ACTIONS' AS q, a.action_id, a.hook, a.status, a.scheduled_date_gmt,
       a.last_attempt_gmt, a.args, g.slug AS group_slug
FROM wp_actionscheduler_actions a
LEFT JOIN wp_actionscheduler_groups g ON g.group_id = a.group_id
WHERE a.hook LIKE 'motomarket%'
ORDER BY a.action_id;

-- Q6 — (برای State Check پیش از Patch MM-PROD-DELETE) تعداد فروشگاه‌های هر مالک به تفکیک وضعیت
SELECT 'Q6_STORES' AS q, pm.meta_value AS owner_user_id, p.post_status,
       COUNT(*) AS stores, GROUP_CONCAT(p.ID ORDER BY p.ID) AS store_ids
FROM wp_posts p
JOIN wp_postmeta pm ON pm.post_id = p.ID AND pm.meta_key = '_motomarket_owner_user_id'
WHERE p.post_type = 'motomarket_shop'
GROUP BY pm.meta_value, p.post_status
ORDER BY pm.meta_value, p.post_status;

ROLLBACK;

-- پایان. علاوه بر این خروجی، این دو مورد را هم فقط‌خواندنی گزارش کنید:
--   1) sha256sum wp-content/plugins/motomarket-core/motomarket-core.php
--   2) grep -n "DISABLE_WP_CRON\|ACTION_SCHEDULER" wp-config.php ; ls wp-content/mu-plugins
-- (برای اینکه مشخص شود صف Action Scheduler در آن محیط می‌تواند خودکار اجرا شود یا نه.)
