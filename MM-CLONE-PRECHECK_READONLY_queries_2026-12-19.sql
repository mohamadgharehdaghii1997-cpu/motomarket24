-- =====================================================================
-- MM-CLONE-PRECHECK — 2026-12-19 (جایگزین فایل 2026-12-18 برای انتقال جدید)
-- Q0 تا Q6 بدون تغییر از فایل 2026-12-18 آمده‌اند. Q7 تا Q13 جدیدند (سند مادر §47).
-- همه پرس‌وجوها فقط SELECT هستند، داخل START TRANSACTION READ ONLY و با ROLLBACK.
-- فقط روی Clone اجرا شود. روی سایت اصلی فقط با مجوز صریح کاربر.
-- =====================================================================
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

-- Q7 — D6: فروشندگانی که با قاعده «فقط فروشگاه منتشرشده معتبر است» وضعیتشان فرق می‌کند
-- (فروشگاه غیرمنتشرشده دارند یا تعداد فروشگاه منتشرشده‌شان ۱ نیست).
SELECT 'Q7_D6_VALID_STORES' AS q, pm.meta_value AS owner_user_id,
       SUM(p.post_status = 'publish') AS published_stores,
       SUM(p.post_status <> 'publish') AS other_stores,
       GROUP_CONCAT(CONCAT(p.ID, ':', p.post_status) ORDER BY p.ID) AS stores
FROM wp_posts p
JOIN wp_postmeta pm ON pm.post_id = p.ID AND pm.meta_key = '_motomarket_owner_user_id'
WHERE p.post_type = 'motomarket_shop' AND p.post_status <> 'trash'
GROUP BY pm.meta_value
HAVING other_stores > 0 OR published_stores <> 1;

-- Q8 — L3: محصولاتی که نویسنده‌شان مالک فروشگاهشان نیست (پس از انتقال، ملاک فقط فروشگاه است).
SELECT 'Q8_L3_AUTHOR_NE_STORE_OWNER' AS q, p.ID, p.post_status, p.post_author,
       sm.meta_value AS store_id, om.meta_value AS store_owner
FROM wp_posts p
JOIN wp_postmeta sm ON sm.post_id = p.ID AND sm.meta_key = '_motomarket_shop_id'
LEFT JOIN wp_postmeta om ON om.post_id = sm.meta_value AND om.meta_key = '_motomarket_owner_user_id'
WHERE p.post_type = 'product' AND (om.meta_value IS NULL OR om.meta_value <> p.post_author)
ORDER BY p.ID;

-- Q9 — خطر اجرای خودکار: Actionهای pending که زمانشان گذشته است. هر بازدید از wp-admin
-- می‌تواند با Async Request Runner آن‌ها را اجرا کند (سند مادر §47). ستون protected را ببینید.
SELECT 'Q9_PENDING_DUE' AS q, a.action_id, a.hook, a.status, a.scheduled_date_gmt,
       (a.action_id IN (751, 753, 755, 777, 778)) AS protected
FROM wp_actionscheduler_actions a
WHERE a.status IN ('pending', 'in-progress') AND a.scheduled_date_gmt <= UTC_TIMESTAMP()
ORDER BY a.action_id;
SELECT 'Q9b_PROTECTED_ACTIONS' AS q, action_id, hook, status, scheduled_date_gmt, last_attempt_gmt, args
FROM wp_actionscheduler_actions
WHERE action_id IN (751, 753, 755, 777, 778)
ORDER BY action_id;

-- Q10 — H2 و توقف مهلت: سفارش‌های BACS و سفارش‌های محافظت‌شده با مهلت، بررسی دستی و نشانگر پرداخت.
SELECT 'Q10_BACS_AND_PROTECTED' AS q, o.id, o.status, o.payment_method, o.date_created_gmt,
       MAX(CASE WHEN m.meta_key = '_motomarket_checkout_expiry_timestamp' THEN FROM_UNIXTIME(m.meta_value) END) AS checkout_expiry_utc,
       MAX(CASE WHEN m.meta_key = '_motomarket_bacs_expiry_timestamp' THEN FROM_UNIXTIME(m.meta_value) END) AS legacy_bacs_expiry_utc,
       MAX(CASE WHEN m.meta_key = '_motomarket_bacs_manual_review' THEN m.meta_value END) AS manual_review,
       MAX(CASE WHEN m.meta_key = '_motomarket_payment_confirmed' THEN m.meta_value END) AS payment_confirmed
FROM wp_wc_orders o
LEFT JOIN wp_wc_orders_meta m ON m.order_id = o.id
WHERE o.type = 'shop_order' AND (o.payment_method = 'bacs' OR o.id IN (85, 86, 93, 110, 112, 125, 126))
GROUP BY o.id, o.status, o.payment_method, o.date_created_gmt
ORDER BY o.id;

-- Q11 — M1: تعداد سفارش‌های دارای شاخص فروشگاه به تفکیک وضعیت (پس از انتقال فروشنده فقط processing و completed را می‌بیند).
SELECT 'Q11_M1_STORE_ORDERS_BY_STATUS' AS q, o.status, COUNT(DISTINCT o.id) AS orders
FROM wp_wc_orders o
JOIN wp_wc_orders_meta m ON m.order_id = o.id
WHERE m.meta_key LIKE '\_motomarket\_store\_%' AND m.meta_key NOT LIKE '\_motomarket\_store\_status\_%' AND m.meta_value = 'yes'
GROUP BY o.status
ORDER BY o.status;

-- Q12 — M4: تعداد مشتری‌های دارای تلفن صورتحساب و بدون شماره تأییدشده (فقط تعداد؛ هیچ داده شخصی برنمی‌گردد).
SELECT 'Q12_M4_LEGACY_CUSTOMERS' AS q, COUNT(*) AS customers_with_billing_phone_without_verified_mobile
FROM wp_users u
JOIN wp_usermeta c ON c.user_id = u.ID AND c.meta_key = 'wp_capabilities' AND c.meta_value LIKE '%"customer"%'
JOIN wp_usermeta b ON b.user_id = u.ID AND b.meta_key = 'billing_phone' AND b.meta_value <> ''
LEFT JOIN wp_usermeta mm ON mm.user_id = u.ID AND mm.meta_key = '_motomarket_mobile'
WHERE mm.umeta_id IS NULL;

-- Q13 — قالب‌های ذخیره‌شده Theme motomarket در دیتابیس (اگر باشند، تغییر فایل‌های قالب دیده نمی‌شود).
SELECT 'Q13_SAVED_TEMPLATES' AS q, p.ID, p.post_type, p.post_name, p.post_status, p.post_modified_gmt
FROM wp_posts p
JOIN wp_term_relationships tr ON tr.object_id = p.ID
JOIN wp_term_taxonomy tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'wp_theme'
JOIN wp_terms t ON t.term_id = tt.term_id AND t.slug = 'motomarket'
WHERE p.post_type IN ('wp_template', 'wp_template_part')
ORDER BY p.post_type, p.post_name;

ROLLBACK;

-- پایان. علاوه بر این خروجی، این دو مورد را هم فقط‌خواندنی گزارش کنید:
--   1) sha256sum wp-content/plugins/motomarket-core/motomarket-core.php
--   2) grep -n "DISABLE_WP_CRON\|ACTION_SCHEDULER\|WP_ENVIRONMENT_TYPE" wp-config.php ; ls wp-content/mu-plugins
--   3) sha256sum همه فایل‌های جدول §47 (پیش‌شرط Patch)
-- (برای اینکه مشخص شود صف Action Scheduler در آن محیط می‌تواند خودکار اجرا شود یا نه.)
