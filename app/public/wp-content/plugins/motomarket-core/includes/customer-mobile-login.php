<?php
/**
 * MotoMarket Core: customer sign-in with a mobile number and an SMS code.
 *
 * Customers sign in (and sign up) only with a mobile number and a one-time
 * code; there is no email confirmation and no password for customers.
 *
 * - My Account (logged out) shows the mobile form instead of WooCommerce's
 *   username/email + password login and the email registration form.
 * - A verified number signs in the customer account that has that number,
 *   or creates one (role customer, no email, random unused password).
 * - Password sign-in is refused for customer-only accounts (wp-login.php,
 *   the WooCommerce form, application passwords). Administrators, shop
 *   managers and vendors keep their username + password sign-in at
 *   wp-login.php; a staff account is never signed in by a code.
 * - Account details for these customers: mobile shown read-only, email
 *   optional, no password section.
 * - WooCommerce's email-based account creation is switched off:
 *   My Account registration, "create account" at checkout and account
 *   creation after checkout.
 *
 * SMS: no provider is built in. A provider adapter hooks the filter
 * motomarket_otp_send_sms and returns true when the SMS was accepted:
 *
 *     add_filter( 'motomarket_otp_send_sms', function ( $sent, $mobile, $code ) {
 *         // call the provider's API here
 *         return true;
 *     }, 10, 3 );
 *
 * Without an adapter the code is shown on screen only when wp-config.php
 * defines MOTOMARKET_OTP_DEV_DISPLAY as true and the environment type is
 * not production. Otherwise sending fails and no one can sign in with a
 * code.
 *
 * @package MotoMarket
 */

defined( 'ABSPATH' ) || exit;

const MOTOMARKET_OTP_LENGTH            = 6;
const MOTOMARKET_OTP_TTL               = 180;  // Seconds a code stays valid.
const MOTOMARKET_OTP_RESEND_WAIT       = 60;   // Seconds before a new code can be sent to the same number.
const MOTOMARKET_OTP_MAX_ATTEMPTS      = 5;    // Wrong codes before the code is thrown away.
const MOTOMARKET_OTP_MAX_SENDS_PHONE   = 5;    // Codes per number per hour.
const MOTOMARKET_OTP_MAX_SENDS_IP      = 10;   // Codes per IP address per hour.
const MOTOMARKET_OTP_FLOW_TTL          = 900;  // Seconds the "enter the code" step stays open.
const MOTOMARKET_OTP_COOKIE            = 'motomarket_otp';
const MOTOMARKET_MOBILE_META           = '_motomarket_mobile';

/* ---------------------------------------------------------------------
 * Mobile numbers
 * ------------------------------------------------------------------ */

/**
 * Convert Persian and Arabic-Indic digits to ASCII digits.
 *
 * @param string $value Input.
 * @return string
 */
function motomarket_ascii_digits( $value ) {
    return strtr(
        (string) $value,
        array(
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        )
    );
}

/**
 * Normalize an Iranian mobile number to 09XXXXXXXXX.
 *
 * Accepts +98 / 0098 / 98 prefixes, a missing leading zero, Persian or
 * Arabic digits, spaces, dashes, dots and parentheses.
 *
 * @param string $raw Input.
 * @return string Normalized number, or '' when it is not a valid mobile number.
 */
function motomarket_normalize_mobile( $raw ) {
    $digits = preg_replace( '/[\s\-\.\(\)]+/u', '', motomarket_ascii_digits( $raw ) );

    if ( 0 === strpos( $digits, '+98' ) ) {
        $digits = '0' . substr( $digits, 3 );
    } elseif ( 0 === strpos( $digits, '0098' ) ) {
        $digits = '0' . substr( $digits, 4 );
    } elseif ( 12 === strlen( $digits ) && 0 === strpos( $digits, '98' ) ) {
        $digits = '0' . substr( $digits, 2 );
    } elseif ( 10 === strlen( $digits ) && '9' === substr( $digits, 0, 1 ) ) {
        $digits = '0' . $digits;
    }

    return preg_match( '/^09\d{9}$/', $digits ) ? $digits : '';
}

/**
 * Whether a user signs in only with a mobile number: customer-only accounts.
 *
 * @param WP_User $user User.
 * @return bool
 */
function motomarket_is_mobile_only_user( $user ) {
    if ( ! $user instanceof WP_User || ! $user->exists() ) {
        return false;
    }

    $roles = array_values( (array) $user->roles );

    return array( 'customer' ) === $roles;
}

/**
 * Find the customer account that owns a mobile number.
 *
 * @param string $mobile Normalized number.
 * @return WP_User|null|WP_Error Null when there is no account.
 */
function motomarket_find_user_by_mobile( $mobile ) {
    $ids = get_users(
        array(
            'meta_key'    => MOTOMARKET_MOBILE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value'  => $mobile, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'number'      => 2,
            'fields'      => 'ID',
            'count_total' => false,
        )
    );

    if ( count( $ids ) > 1 ) {
        return new WP_Error( 'motomarket_mobile_duplicate', 'این شماره به بیش از یک حساب وصل است. با پشتیبانی تماس بگیر.' );
    }

    return $ids ? get_userdata( (int) $ids[0] ) : null;
}

/**
 * M4 (decision 2026-12-19): find the e-mail-era customer account a verified
 * mobile number belongs to, through its billing phone.
 *
 * Stored billing phones come in any format (+98, spaces, dashes, Persian
 * digits), so candidates are narrowed with the last two digits in ASCII,
 * Persian and Arabic-Indic forms and then compared after normalization.
 * Exactly one account across ALL users may match. It is linkable only when
 * its role is exactly "customer" and it holds no verified number yet.
 *
 * @param string $mobile Normalized, verified number.
 * @return WP_User|null|WP_Error User to link, null when no account has this
 *                               billing phone, WP_Error when a match exists
 *                               but must not be linked automatically.
 */
function motomarket_find_legacy_customer_by_billing_phone( $mobile ) {
    global $wpdb;

    $tail   = substr( $mobile, -2 );
    $fa     = strtr( $tail, array( '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹' ) );
    $ar     = strtr( $tail, array( '0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤', '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩' ) );
    $cap    = 5000;
    $rows   = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT user_id, meta_value FROM {$wpdb->usermeta}
             WHERE meta_key = 'billing_phone' AND ( meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s )
             LIMIT %d",
            '%' . $wpdb->esc_like( $tail ) . '%',
            '%' . $wpdb->esc_like( $fa ) . '%',
            '%' . $wpdb->esc_like( $ar ) . '%',
            $cap + 1
        )
    );

    if ( count( $rows ) > $cap ) {
        return new WP_Error( 'motomarket_mobile_legacy_unknown', 'بررسی حساب قدیمی این شماره ممکن نشد. با پشتیبانی تماس بگیر.' );
    }

    $ids = array();

    foreach ( $rows as $row ) {
        if ( motomarket_normalize_mobile( $row->meta_value ) === $mobile ) {
            $ids[ (int) $row->user_id ] = true;
        }
    }

    if ( ! $ids ) {
        return null;
    }

    if ( count( $ids ) > 1 ) {
        return new WP_Error( 'motomarket_mobile_legacy_ambiguous', 'این شماره در بیش از یک حساب ثبت شده است و خودکار وصل نمی‌شود. برای اتصال حساب با پشتیبانی تماس بگیر.' );
    }

    $user = get_userdata( (int) key( $ids ) );

    if (
        ! $user
        || ! motomarket_is_mobile_only_user( $user )
        || '' !== (string) get_user_meta( $user->ID, MOTOMARKET_MOBILE_META, true )
    ) {
        return new WP_Error( 'motomarket_mobile_legacy_not_linkable', 'این شماره در حساب دیگری ثبت شده است و خودکار وصل نمی‌شود. با پشتیبانی تماس بگیر.' );
    }

    return $user;
}

/**
 * Link a verified number to an existing customer account. The only write is
 * the verified-number meta (plus its timestamp): password, e-mail, names and
 * addresses of the account stay exactly as they were.
 *
 * @param WP_User $user   Account found by motomarket_find_legacy_customer_by_billing_phone().
 * @param string  $mobile Normalized, verified number.
 * @return WP_User
 */
function motomarket_link_mobile_to_legacy_customer( $user, $mobile ) {
    update_user_meta( $user->ID, MOTOMARKET_MOBILE_META, $mobile );
    update_user_meta( $user->ID, '_motomarket_mobile_linked_at', time() );

    /**
     * Fires after a verified mobile number was linked to an existing account.
     *
     * @param int    $user_id User ID.
     * @param string $mobile  Normalized number.
     */
    do_action( 'motomarket_mobile_linked_to_legacy_customer', $user->ID, $mobile );

    return get_userdata( $user->ID );
}

/**
 * Create a customer account for a verified mobile number.
 *
 * @param string $mobile Normalized number.
 * @return WP_User|WP_Error
 */
function motomarket_create_mobile_customer( $mobile ) {
    $login = $mobile;

    if ( username_exists( $login ) ) {
        $login = 'm' . $mobile . '_' . strtolower( wp_generate_password( 4, false, false ) );
    }

    // The number is the private sign-in identity; WordPress shows
    // display_name publicly (e.g. as a review author) and uses
    // user_nicename in author URLs, so neither may be the number (audit
    // finding M3). The customer can set a name under Account details.
    $user_id = wp_insert_user(
        array(
            'user_login'    => $login,
            'user_pass'     => wp_generate_password( 32, true, true ),
            'user_email'    => '',
            'user_nicename' => 'customer-' . strtolower( wp_generate_password( 10, false, false ) ),
            'display_name'  => 'مشتری موتومارکت',
            'nickname'      => 'مشتری موتومارکت',
            'role'          => 'customer',
        )
    );

    if ( is_wp_error( $user_id ) ) {
        return new WP_Error( 'motomarket_mobile_create_failed', 'ساختن حساب انجام نشد. دوباره امتحان کن.' );
    }

    update_user_meta( $user_id, MOTOMARKET_MOBILE_META, $mobile );
    update_user_meta( $user_id, 'billing_phone', $mobile );
    update_user_meta( $user_id, 'shipping_phone', $mobile );

    /**
     * Fires after a customer account was created from a verified mobile number.
     *
     * @param int    $user_id User ID.
     * @param string $mobile  Normalized number.
     */
    do_action( 'motomarket_mobile_customer_created', $user_id, $mobile );

    return get_userdata( $user_id );
}

/* ---------------------------------------------------------------------
 * One-time codes
 * ------------------------------------------------------------------ */

function motomarket_otp_storage_key( $mobile ) {
    return 'mm_otp_' . substr( hash_hmac( 'sha256', 'code|' . $mobile, wp_salt( 'nonce' ) ), 0, 32 );
}

function motomarket_otp_code_hash( $mobile, $code ) {
    return hash_hmac( 'sha256', $code . '|' . $mobile, wp_salt( 'auth' ) );
}

/**
 * Whether codes may be shown on screen instead of being sent by SMS.
 *
 * Only when the site owner opts in with
 * define( 'MOTOMARKET_OTP_DEV_DISPLAY', true ) in wp-config.php, and never
 * when the environment type is production. The environment type alone no
 * longer enables it: a copied local wp-config.php on a public site must
 * not let anyone sign in as any customer (audit finding H3).
 *
 * @return bool
 */
function motomarket_otp_dev_display_enabled() {
    if ( 'production' === wp_get_environment_type() ) {
        return false;
    }

    return defined( 'MOTOMARKET_OTP_DEV_DISPLAY' ) && true === MOTOMARKET_OTP_DEV_DISPLAY;
}

/**
 * Send a code. Returns 'sms', 'screen' (development display) or false.
 *
 * @param string $mobile Normalized number.
 * @param string $code   Code.
 * @return string|false
 */
function motomarket_otp_deliver( $mobile, $code ) {
    /**
     * Send the sign-in code by SMS. Return true when the provider accepted it.
     *
     * @param bool|null $sent   Null when no provider handled it.
     * @param string    $mobile Normalized number, 09XXXXXXXXX.
     * @param string    $code   The code to send.
     */
    $sent = apply_filters( 'motomarket_otp_send_sms', null, $mobile, $code );

    if ( true === $sent ) {
        return 'sms';
    }

    if ( null === $sent && motomarket_otp_dev_display_enabled() ) {
        return 'screen';
    }

    return false;
}

function motomarket_otp_client_ip() {
    $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';

    /**
     * Client IP used for the per-IP code limit. REMOTE_ADDR is the only
     * value that cannot be forged; behind a trusted reverse proxy or CDN,
     * return the real client address taken from that proxy's header,
     * otherwise every customer shares the proxy's limit.
     *
     * @param string $ip REMOTE_ADDR.
     */
    return (string) apply_filters( 'motomarket_otp_client_ip', $ip );
}

/**
 * Per-number lock so that code checks (and sends) for one number run one
 * at a time; the attempt counter is a read-then-write transient and would
 * otherwise allow more than MOTOMARKET_OTP_MAX_ATTEMPTS guesses under
 * parallel requests (audit finding M2). INSERT IGNORE on the unique
 * option_name is atomic; add_option() is not (it upserts).
 *
 * @param string $mobile Normalized number.
 * @return string Lock name, or '' when another request holds the lock.
 */
function motomarket_otp_lock( $mobile ) {
    global $wpdb;

    $name   = 'mm_otp_lock_' . substr( hash_hmac( 'sha256', 'lock|' . $mobile, wp_salt( 'nonce' ) ), 0, 32 );
    $now    = time();
    $insert = $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $name, (string) $now );

    if ( 1 === (int) $wpdb->query( $insert ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
        return $name;
    }

    // Take over a lock left behind by a request that died (older than 15 s).
    $since = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );

    if ( $since && ( $now - $since ) > 15 ) {
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, (string) $since ) );

        if ( 1 === (int) $wpdb->query( $insert ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
            return $name;
        }
    }

    return '';
}

function motomarket_otp_unlock( $name ) {
    global $wpdb;

    if ( '' !== $name ) {
        $wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
    }
}

function motomarket_otp_busy_error() {
    return new WP_Error( 'motomarket_otp_busy', 'درخواست قبلی برای این شماره هنوز در حال بررسی است. چند ثانیه دیگر دوباره امتحان کن.' );
}

function motomarket_otp_rate_key( $bucket ) {
    return 'mm_otp_rl_' . substr( hash_hmac( 'sha256', $bucket, wp_salt( 'nonce' ) ), 0, 32 );
}

function motomarket_otp_rate_allowed( $bucket, $limit ) {
    $data = get_transient( motomarket_otp_rate_key( $bucket ) );

    return ! is_array( $data ) || (int) $data['reset'] <= time() || (int) $data['count'] < $limit;
}

function motomarket_otp_rate_add( $bucket, $window ) {
    $key  = motomarket_otp_rate_key( $bucket );
    $data = get_transient( $key );
    $now  = time();

    if ( ! is_array( $data ) || (int) $data['reset'] <= $now ) {
        $data = array(
            'count' => 0,
            'reset' => $now + $window,
        );
    }

    $data['count'] = (int) $data['count'] + 1;
    set_transient( $key, $data, max( 1, (int) $data['reset'] - $now ) );
}

/**
 * Create and send a new code for a number.
 *
 * @param string $mobile Normalized number.
 * @return true|WP_Error
 */
function motomarket_otp_issue( $mobile ) {
    $lock = motomarket_otp_lock( $mobile );

    if ( '' === $lock ) {
        return motomarket_otp_busy_error();
    }

    try {
        return motomarket_otp_issue_locked( $mobile );
    } finally {
        motomarket_otp_unlock( $lock );
    }
}

/**
 * Body of motomarket_otp_issue(); call only while holding the number's lock.
 *
 * @param string $mobile Normalized number.
 * @return true|WP_Error
 */
function motomarket_otp_issue_locked( $mobile ) {
    $key    = motomarket_otp_storage_key( $mobile );
    $record = get_transient( $key );
    $now    = time();

    if ( is_array( $record ) && ( $now - (int) $record['sent'] ) < MOTOMARKET_OTP_RESEND_WAIT ) {
        $wait = MOTOMARKET_OTP_RESEND_WAIT - ( $now - (int) $record['sent'] );

        return new WP_Error( 'motomarket_otp_wait', sprintf( 'کد قبلی همین الان فرستاده شد. %s ثانیه دیگر دوباره امتحان کن.', number_format_i18n( $wait ) ) );
    }

    $ip_bucket    = 'ip|' . motomarket_otp_client_ip();
    $phone_bucket = 'mobile|' . $mobile;

    if ( ! motomarket_otp_rate_allowed( $phone_bucket, MOTOMARKET_OTP_MAX_SENDS_PHONE ) || ! motomarket_otp_rate_allowed( $ip_bucket, MOTOMARKET_OTP_MAX_SENDS_IP ) ) {
        return new WP_Error( 'motomarket_otp_rate', 'درخواست کد زیاد بوده است. یک ساعت دیگر دوباره امتحان کن.' );
    }

    motomarket_otp_rate_add( $phone_bucket, HOUR_IN_SECONDS );
    motomarket_otp_rate_add( $ip_bucket, HOUR_IN_SECONDS );

    $code    = str_pad( (string) random_int( 0, ( 10 ** MOTOMARKET_OTP_LENGTH ) - 1 ), MOTOMARKET_OTP_LENGTH, '0', STR_PAD_LEFT );
    $channel = motomarket_otp_deliver( $mobile, $code );

    if ( ! $channel ) {
        delete_transient( $key );

        return new WP_Error( 'motomarket_otp_send_failed', 'ارسال پیامک فعلاً ممکن نیست. چند دقیقه دیگر دوباره امتحان کن.' );
    }

    set_transient(
        $key,
        array(
            'hash'        => motomarket_otp_code_hash( $mobile, $code ),
            'sent'        => $now,
            'expires'     => $now + MOTOMARKET_OTP_TTL,
            'attempts'    => 0,
            // Only in development display mode; never stored when an SMS was sent.
            'screen_code' => 'screen' === $channel ? $code : '',
        ),
        MOTOMARKET_OTP_TTL
    );

    return true;
}

/**
 * Check a code. The code is used up on success.
 *
 * @param string $mobile Normalized number.
 * @param string $code   Code as typed.
 * @return true|WP_Error
 */
function motomarket_otp_check( $mobile, $code ) {
    $lock = motomarket_otp_lock( $mobile );

    if ( '' === $lock ) {
        return motomarket_otp_busy_error();
    }

    try {
        return motomarket_otp_check_locked( $mobile, $code );
    } finally {
        motomarket_otp_unlock( $lock );
    }
}

/**
 * Body of motomarket_otp_check(); call only while holding the number's lock.
 *
 * @param string $mobile Normalized number.
 * @param string $code   Code as typed.
 * @return true|WP_Error
 */
function motomarket_otp_check_locked( $mobile, $code ) {
    $key    = motomarket_otp_storage_key( $mobile );
    $record = get_transient( $key );

    if ( ! is_array( $record ) || (int) $record['expires'] < time() ) {
        return new WP_Error( 'motomarket_otp_expired', 'کد منقضی شده است. «ارسال دوباره کد» را بزن.' );
    }

    if ( (int) $record['attempts'] >= MOTOMARKET_OTP_MAX_ATTEMPTS ) {
        delete_transient( $key );

        return new WP_Error( 'motomarket_otp_locked', 'کد چند بار اشتباه وارد شد. کد جدید بگیر.' );
    }

    $code = preg_replace( '/\D+/', '', motomarket_ascii_digits( $code ) );

    if ( strlen( $code ) !== MOTOMARKET_OTP_LENGTH || ! hash_equals( (string) $record['hash'], motomarket_otp_code_hash( $mobile, $code ) ) ) {
        $record['attempts'] = (int) $record['attempts'] + 1;
        $left               = MOTOMARKET_OTP_MAX_ATTEMPTS - $record['attempts'];

        if ( $left > 0 ) {
            set_transient( $key, $record, max( 1, (int) $record['expires'] - time() ) );

            return new WP_Error( 'motomarket_otp_wrong', sprintf( 'کد درست نیست. %s بار دیگر می‌توانی امتحان کنی.', number_format_i18n( $left ) ) );
        }

        delete_transient( $key );

        return new WP_Error( 'motomarket_otp_locked', 'کد چند بار اشتباه وارد شد. کد جدید بگیر.' );
    }

    delete_transient( $key );

    return true;
}

/* ---------------------------------------------------------------------
 * Pending sign-in (the "enter the code" step), kept in a signed cookie
 * ------------------------------------------------------------------ */

function motomarket_otp_cookie_signature( $payload ) {
    return hash_hmac( 'sha256', $payload, wp_salt( 'logged_in' ) );
}

/**
 * Remember the number waiting for its code, and where to go afterwards.
 *
 * @param string $mobile   Normalized number.
 * @param string $redirect Validated redirect URL or ''.
 */
function motomarket_otp_set_cookie( $mobile, $redirect ) {
    $payload = base64_encode(
        wp_json_encode(
            array(
                'm' => $mobile,
                'e' => time() + MOTOMARKET_OTP_FLOW_TTL,
                'r' => $redirect,
            )
        )
    );
    $value   = $payload . '.' . motomarket_otp_cookie_signature( $payload );

    setcookie(
        MOTOMARKET_OTP_COOKIE,
        $value,
        array(
            'expires'  => time() + MOTOMARKET_OTP_FLOW_TTL,
            'path'     => COOKIEPATH ? COOKIEPATH : '/',
            'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        )
    );
    $_COOKIE[ MOTOMARKET_OTP_COOKIE ] = $value;
}

function motomarket_otp_clear_cookie() {
    setcookie(
        MOTOMARKET_OTP_COOKIE,
        '',
        array(
            'expires'  => time() - YEAR_IN_SECONDS,
            'path'     => COOKIEPATH ? COOKIEPATH : '/',
            'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        )
    );
    unset( $_COOKIE[ MOTOMARKET_OTP_COOKIE ] );
}

/**
 * The pending sign-in from the cookie.
 *
 * @return array{mobile:string,redirect:string}|null
 */
function motomarket_otp_pending() {
    if ( empty( $_COOKIE[ MOTOMARKET_OTP_COOKIE ] ) ) {
        return null;
    }

    $parts = explode( '.', sanitize_text_field( wp_unslash( $_COOKIE[ MOTOMARKET_OTP_COOKIE ] ) ), 2 );

    if ( 2 !== count( $parts ) || ! hash_equals( motomarket_otp_cookie_signature( $parts[0] ), $parts[1] ) ) {
        return null;
    }

    $data = json_decode( base64_decode( $parts[0] ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

    if ( ! is_array( $data ) || empty( $data['m'] ) || (int) $data['e'] < time() ) {
        return null;
    }

    $mobile = motomarket_normalize_mobile( $data['m'] );

    if ( ! $mobile ) {
        return null;
    }

    return array(
        'mobile'   => $mobile,
        'redirect' => isset( $data['r'] ) ? wp_validate_redirect( (string) $data['r'], '' ) : '',
    );
}

/**
 * Where to go after signing in, from the form or the link (validated).
 *
 * @return string
 */
function motomarket_otp_requested_redirect() {
    $raw = '';

    if ( isset( $_REQUEST['redirect_to'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = wp_unslash( $_REQUEST['redirect_to'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    } elseif ( isset( $_REQUEST['redirect'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = wp_unslash( $_REQUEST['redirect'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    }

    return is_string( $raw ) ? wp_validate_redirect( esc_url_raw( $raw ), '' ) : '';
}

/* ---------------------------------------------------------------------
 * Form handling
 * ------------------------------------------------------------------ */

/**
 * Handle the mobile sign-in forms. Errors are shown on the same request;
 * success redirects (post/redirect/get).
 */
function motomarket_otp_handle_request() {
    if ( is_admin() || wp_doing_ajax() || is_user_logged_in() ) {
        return;
    }

    $account_url = wc_get_page_permalink( 'myaccount' );

    // "Change number" link.
    if ( isset( $_GET['mm_otp'] ) && 'change' === $_GET['mm_otp'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        motomarket_otp_clear_cookie();
        wp_safe_redirect( $account_url );
        exit;
    }

    if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || empty( $_POST['mm_otp_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
        return;
    }

    $action = sanitize_key( wp_unslash( $_POST['mm_otp_action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
    $nonce  = isset( $_POST['mm_otp_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['mm_otp_nonce'] ) ) : '';

    if ( 'send' === $action || 'resend' === $action ) {
        if ( ! wp_verify_nonce( $nonce, 'motomarket_otp_send' ) ) {
            wc_add_notice( 'زمان صفحه تمام شده است. صفحه را تازه کن و دوباره امتحان کن.', 'error' );
            return;
        }

        $pending = motomarket_otp_pending();

        if ( 'resend' === $action ) {
            $mobile   = $pending ? $pending['mobile'] : '';
            $redirect = $pending ? $pending['redirect'] : '';
        } else {
            $mobile   = motomarket_normalize_mobile( isset( $_POST['mm_mobile'] ) ? sanitize_text_field( wp_unslash( $_POST['mm_mobile'] ) ) : '' );
            $redirect = motomarket_otp_requested_redirect();
        }

        if ( ! $mobile ) {
            if ( 'resend' === $action ) {
                wc_add_notice( 'زمان ورود تمام شد. شماره موبایل را دوباره وارد کن.', 'error' );
            } else {
                wc_add_notice( 'شماره موبایل درست نیست. شماره را مثل 09121234567 وارد کن.', 'error' );
            }
            return;
        }

        $issued = motomarket_otp_issue( $mobile );

        if ( is_wp_error( $issued ) ) {
            wc_add_notice( $issued->get_error_message(), 'error' );

            // Keep the code step open when a code was already sent to this number.
            if ( 'motomarket_otp_wait' === $issued->get_error_code() ) {
                motomarket_otp_set_cookie( $mobile, $redirect );
            }
            return;
        }

        motomarket_otp_set_cookie( $mobile, $redirect );
        wp_safe_redirect( $account_url );
        exit;
    }

    if ( 'verify' === $action ) {
        if ( ! wp_verify_nonce( $nonce, 'motomarket_otp_verify' ) ) {
            wc_add_notice( 'زمان صفحه تمام شده است. صفحه را تازه کن و دوباره امتحان کن.', 'error' );
            return;
        }

        $pending = motomarket_otp_pending();

        if ( ! $pending ) {
            wc_add_notice( 'زمان ورود تمام شد. شماره موبایل را دوباره وارد کن.', 'error' );
            return;
        }

        $checked = motomarket_otp_check( $pending['mobile'], isset( $_POST['mm_otp_code'] ) ? sanitize_text_field( wp_unslash( $_POST['mm_otp_code'] ) ) : '' );

        if ( is_wp_error( $checked ) ) {
            wc_add_notice( $checked->get_error_message(), 'error' );
            return;
        }

        $user = motomarket_find_user_by_mobile( $pending['mobile'] );

        if ( null === $user ) {
            // M4: an e-mail-era customer with this billing phone is linked, never duplicated.
            $legacy = motomarket_find_legacy_customer_by_billing_phone( $pending['mobile'] );

            if ( $legacy instanceof WP_User ) {
                $user = motomarket_link_mobile_to_legacy_customer( $legacy, $pending['mobile'] );
            } elseif ( is_wp_error( $legacy ) ) {
                $user = $legacy;
            } else {
                $user = motomarket_create_mobile_customer( $pending['mobile'] );
            }
        }

        if ( is_wp_error( $user ) ) {
            motomarket_otp_clear_cookie();
            wc_add_notice( $user->get_error_message(), 'error' );
            return;
        }

        if ( ! motomarket_is_mobile_only_user( $user ) ) {
            // Staff accounts never sign in with a code.
            motomarket_otp_clear_cookie();
            wc_add_notice( 'این شماره برای ورود مشتری قابل استفاده نیست. کارکنان و فروشندگان از «ورود کارکنان» وارد شوند.', 'error' );
            return;
        }

        motomarket_otp_clear_cookie();

        if ( function_exists( 'wc_set_customer_auth_cookie' ) ) {
            wc_set_customer_auth_cookie( $user->ID );
        } else {
            wp_set_current_user( $user->ID );
            wp_set_auth_cookie( $user->ID, true );
        }

        do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.

        wp_safe_redirect( $pending['redirect'] ? $pending['redirect'] : $account_url );
        exit;
    }
}
add_action( 'wp_loaded', 'motomarket_otp_handle_request', 20 );

/**
 * State for the sign-in template.
 *
 * @return array
 */
function motomarket_otp_view_state() {
    $pending = motomarket_otp_pending();

    if ( ! $pending ) {
        return array(
            'step'     => 'mobile',
            'mobile'   => isset( $_POST['mm_mobile'] ) ? sanitize_text_field( wp_unslash( $_POST['mm_mobile'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing
            'redirect' => motomarket_otp_requested_redirect(),
        );
    }

    $record = get_transient( motomarket_otp_storage_key( $pending['mobile'] ) );
    $wait   = 0;

    if ( is_array( $record ) ) {
        $wait = max( 0, MOTOMARKET_OTP_RESEND_WAIT - ( time() - (int) $record['sent'] ) );
    }

    return array(
        'step'        => 'code',
        'mobile'      => $pending['mobile'],
        'redirect'    => $pending['redirect'],
        'wait'        => $wait,
        'screen_code' => ( is_array( $record ) && motomarket_otp_dev_display_enabled() ) ? (string) $record['screen_code'] : '',
    );
}

/**
 * Use the mobile sign-in template for WooCommerce's My Account login form.
 */
function motomarket_otp_login_template( $template, $template_name ) {
    if ( 'myaccount/form-login.php' === $template_name ) {
        return __DIR__ . '/../templates/myaccount-form-login-mobile.php';
    }

    // Account details without email requirement or password section.
    if ( 'myaccount/form-edit-account.php' === $template_name && motomarket_is_mobile_only_user( wp_get_current_user() ) ) {
        return __DIR__ . '/../templates/myaccount-form-edit-account-mobile.php';
    }

    return $template;
}
add_filter( 'wc_get_template', 'motomarket_otp_login_template', 10, 2 );

/* ---------------------------------------------------------------------
 * No password or email paths for customers
 * ------------------------------------------------------------------ */

/**
 * Refuse password sign-in for customer-only accounts.
 */
function motomarket_refuse_customer_password_login( $user ) {
    if ( $user instanceof WP_User && motomarket_is_mobile_only_user( $user ) ) {
        return new WP_Error( 'motomarket_mobile_login_only', 'ورود مشتریان فقط با شماره موبایل و کد پیامکی است.' );
    }

    return $user;
}
add_filter( 'authenticate', 'motomarket_refuse_customer_password_login', 99 );

/**
 * No password reset for customer-only accounts.
 */
function motomarket_refuse_customer_password_reset( $allow, $user_id ) {
    $user = get_userdata( $user_id );

    return ( $user && motomarket_is_mobile_only_user( $user ) ) ? false : $allow;
}
add_filter( 'allow_password_reset', 'motomarket_refuse_customer_password_reset', 10, 2 );

/**
 * Switch off WooCommerce's email-based account creation.
 */
function motomarket_mobile_login_option_no() {
    return 'no';
}
add_filter( 'pre_option_woocommerce_enable_myaccount_registration', 'motomarket_mobile_login_option_no' );
add_filter( 'pre_option_woocommerce_enable_signup_and_login_from_checkout', 'motomarket_mobile_login_option_no' );
add_filter( 'pre_option_woocommerce_enable_delayed_account_creation', 'motomarket_mobile_login_option_no' );

/**
 * Email is optional in "Account details" for customer-only accounts.
 */
function motomarket_account_email_optional( $fields ) {
    if ( motomarket_is_mobile_only_user( wp_get_current_user() ) ) {
        unset( $fields['account_email'] );
    }

    return $fields;
}
add_filter( 'woocommerce_save_account_details_required_fields', 'motomarket_account_email_optional' );

/* ---------------------------------------------------------------------
 * D20 (decision 2026-12-19): manual linking by an administrator
 *
 * Numbers that are never linked automatically (shared by several accounts,
 * a staff number, an account that already has another number) are linked
 * only after the customer's identity was checked by hand. An administrator
 * sets the verified number on the customer's profile and must tick the
 * confirmation box. The number must be valid and held by no other account;
 * the account must be a customer-only account. Nothing else is changed and
 * accounts are never merged.
 * ------------------------------------------------------------------ */

/**
 * Field on the user profile screen (administrators only, customer accounts only).
 *
 * @param WP_User $user Profile being edited.
 */
function motomarket_mobile_manual_link_field( $user ) {
    if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_user', $user->ID ) || ! motomarket_is_mobile_only_user( $user ) ) {
        return;
    }

    $current = (string) get_user_meta( $user->ID, MOTOMARKET_MOBILE_META, true );
    $method  = (string) get_user_meta( $user->ID, '_motomarket_mobile_link_method', true );

    echo '<h2>' . esc_html( 'شماره موبایل ورود (اتصال دستی)' ) . '</h2>';
    echo '<table class="form-table" role="presentation"><tr><th><label for="mm_manual_mobile">' . esc_html( 'شماره تأییدشده' ) . '</label></th><td>';
    wp_nonce_field( 'motomarket_manual_mobile_' . $user->ID, 'mm_manual_mobile_nonce' );
    echo '<input type="text" dir="ltr" class="regular-text" id="mm_manual_mobile" name="mm_manual_mobile" value="' . esc_attr( $current ) . '">';
    echo '<p class="description">' . esc_html( 'فقط پس از بررسی هویت مشتری. شماره نباید در حساب دیگری ثبت باشد. خالی کردن، اتصال را برمی‌دارد.' ) . '</p>';
    if ( $method ) {
        echo '<p class="description">' . esc_html( 'روش اتصال فعلی: ' . $method ) . '</p>';
    }
    echo '<label><input type="checkbox" name="mm_manual_mobile_confirm" value="1"> ' . esc_html( 'هویت مشتری و مالکیت این شماره را بررسی کرده‌ام.' ) . '</label>';
    echo '</td></tr></table>';
}
add_action( 'edit_user_profile', 'motomarket_mobile_manual_link_field' );

/**
 * Validate and save the manual link. Errors are reported through
 * user_profile_update_errors (WordPress then keeps the profile unsaved).
 *
 * @param int $user_id User ID.
 */
function motomarket_mobile_manual_link_save( $user_id ) {
    if ( ! isset( $_POST['mm_manual_mobile_nonce'], $_POST['mm_manual_mobile'] ) ) {
        return;
    }

    $errors = new WP_Error();

    if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_user', $user_id ) ) {
        $errors->add( 'mm_manual_mobile_denied', 'فقط مدیر سایت می‌تواند شماره ورود را دستی وصل کند.' );
    } elseif ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['mm_manual_mobile_nonce'] ) ), 'motomarket_manual_mobile_' . $user_id ) ) {
        $errors->add( 'mm_manual_mobile_nonce', 'زمان صفحه تمام شده است؛ دوباره امتحان کنید.' );
    }

    $user    = get_userdata( $user_id );
    $raw     = trim( sanitize_text_field( wp_unslash( $_POST['mm_manual_mobile'] ) ) );
    $current = (string) get_user_meta( $user_id, MOTOMARKET_MOBILE_META, true );
    $mobile  = '' === $raw ? '' : motomarket_normalize_mobile( $raw );

    if ( ! $errors->has_errors() && $mobile === $current ) {
        return; // Nothing changed.
    }

    if ( ! $errors->has_errors() ) {
        if ( ! $user || ! motomarket_is_mobile_only_user( $user ) ) {
            $errors->add( 'mm_manual_mobile_role', 'شماره ورود فقط به حساب مشتری وصل می‌شود.' );
        } elseif ( empty( $_POST['mm_manual_mobile_confirm'] ) ) {
            $errors->add( 'mm_manual_mobile_confirm', 'برای اتصال یا برداشتن شماره، تأیید بررسی هویت لازم است.' );
        } elseif ( '' !== $raw && '' === $mobile ) {
            $errors->add( 'mm_manual_mobile_invalid', 'شماره موبایل معتبر نیست (مثال: 09121234567).' );
        } elseif ( '' !== $mobile ) {
            $holders = get_users( array( 'meta_key' => MOTOMARKET_MOBILE_META, 'meta_value' => $mobile, 'fields' => 'ID', 'exclude' => array( $user_id ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery

            if ( $holders ) {
                $errors->add( 'mm_manual_mobile_taken', 'این شماره به حساب دیگری وصل است؛ ادغام حساب‌ها انجام نمی‌شود.' );
            }
        }
    }

    if ( $errors->has_errors() ) {
        $GLOBALS['motomarket_manual_mobile_errors'] = $errors;
        return;
    }

    if ( '' === $mobile ) {
        delete_user_meta( $user_id, MOTOMARKET_MOBILE_META );
        update_user_meta( $user_id, '_motomarket_mobile_link_method', 'manual-removed' );
    } else {
        update_user_meta( $user_id, MOTOMARKET_MOBILE_META, $mobile );
        update_user_meta( $user_id, '_motomarket_mobile_link_method', 'manual' );
        update_user_meta( $user_id, '_motomarket_mobile_linked_at', time() );
    }

    update_user_meta( $user_id, '_motomarket_mobile_linked_by', get_current_user_id() );

    /**
     * Fires after an administrator linked or unlinked a verified number by hand.
     *
     * @param int    $user_id User ID.
     * @param string $mobile  Normalized number, '' when removed.
     */
    do_action( 'motomarket_mobile_manually_linked', $user_id, $mobile );
}
add_action( 'edit_user_profile_update', 'motomarket_mobile_manual_link_save' );

function motomarket_mobile_manual_link_errors( $errors ) {
    if ( ! empty( $GLOBALS['motomarket_manual_mobile_errors'] ) && $GLOBALS['motomarket_manual_mobile_errors'] instanceof WP_Error ) {
        foreach ( $GLOBALS['motomarket_manual_mobile_errors']->get_error_messages() as $message ) {
            $errors->add( 'mm_manual_mobile', $message );
        }
    }

    return $errors;
}
add_filter( 'user_profile_update_errors', 'motomarket_mobile_manual_link_errors' );
