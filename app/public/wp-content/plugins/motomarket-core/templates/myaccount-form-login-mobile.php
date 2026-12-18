<?php
/**
 * MotoMarket: My Account sign-in with a mobile number and an SMS code.
 * Replaces WooCommerce's myaccount/form-login.php (see
 * includes/customer-mobile-login.php).
 *
 * @package MotoMarket
 */

defined( 'ABSPATH' ) || exit;

$motomarket_state  = motomarket_otp_view_state();
$motomarket_action = wc_get_page_permalink( 'myaccount' );

do_action( 'woocommerce_before_customer_login_form' );
?>
<div class="mm-auth tw:card tw:card-border tw:bg-base-100" id="customer_login">
<div class="tw:card-body">
    <h2 class="mm-auth__title">ورود یا ثبت‌نام</h2>

    <?php if ( 'code' === $motomarket_state['step'] ) : ?>

        <p class="mm-auth__lead">
            کد <?php echo esc_html( number_format_i18n( MOTOMARKET_OTP_LENGTH ) ); ?> رقمی پیامک‌شده به
            <strong dir="ltr"><?php echo esc_html( $motomarket_state['mobile'] ); ?></strong>
            را وارد کن.
        </p>

        <?php if ( '' !== $motomarket_state['screen_code'] ) : ?>
            <p class="mm-auth__dev tw:alert tw:alert-warning" role="note">
                <span>محیط آزمایشی است و پیامکی فرستاده نشد. کد:
                <strong dir="ltr"><?php echo esc_html( $motomarket_state['screen_code'] ); ?></strong></span>
            </p>
        <?php endif; ?>

        <form class="mm-auth__form" method="post" action="<?php echo esc_url( $motomarket_action ); ?>">
            <label class="mm-auth__label" for="mm_otp_code">کد تأیید</label>
            <input class="mm-auth__input mm-auth__input--code tw:input tw:input-lg tw:w-full" type="text" id="mm_otp_code" name="mm_otp_code"
                inputmode="numeric" autocomplete="one-time-code" maxlength="<?php echo esc_attr( MOTOMARKET_OTP_LENGTH + 4 ); ?>"
                dir="ltr" required autofocus>
            <input type="hidden" name="mm_otp_action" value="verify">
            <?php wp_nonce_field( 'motomarket_otp_verify', 'mm_otp_nonce', false ); ?>
            <button type="submit" class="mm-auth__submit tw:btn tw:btn-primary tw:btn-lg tw:btn-block">ورود</button>
        </form>

        <div class="mm-auth__secondary">
            <form method="post" action="<?php echo esc_url( $motomarket_action ); ?>">
                <input type="hidden" name="mm_otp_action" value="resend">
                <?php wp_nonce_field( 'motomarket_otp_send', 'mm_otp_nonce', false ); ?>
                <button type="submit" class="mm-auth__link tw:btn tw:btn-ghost tw:btn-sm" data-mm-otp-wait="<?php echo esc_attr( (int) $motomarket_state['wait'] ); ?>">ارسال دوباره کد</button>
            </form>
            <a class="mm-auth__link tw:link" href="<?php echo esc_url( add_query_arg( 'mm_otp', 'change', $motomarket_action ) ); ?>">تغییر شماره</a>
        </div>

        <script>
        (function () {
            var button = document.querySelector("[data-mm-otp-wait]");
            var wait = button ? parseInt(button.getAttribute("data-mm-otp-wait"), 10) : 0;
            if (!button || !wait) { return; }
            var label = button.textContent;
            button.disabled = true;
            var timer = setInterval(function () {
                wait -= 1;
                if (wait <= 0) {
                    clearInterval(timer);
                    button.disabled = false;
                    button.textContent = label;
                    return;
                }
                button.textContent = label + " (" + wait.toLocaleString("fa-IR") + " ثانیه)";
            }, 1000);
            button.textContent = label + " (" + wait.toLocaleString("fa-IR") + " ثانیه)";
        })();
        </script>

    <?php else : ?>

        <p class="mm-auth__lead">شماره موبایلت را وارد کن تا کد تأیید برایت پیامک شود. اگر حساب نداری، با همین شماره ساخته می‌شود.</p>

        <form class="mm-auth__form" method="post" action="<?php echo esc_url( $motomarket_action ); ?>">
            <label class="mm-auth__label" for="mm_mobile">شماره موبایل</label>
            <input class="mm-auth__input tw:input tw:input-lg tw:w-full" type="tel" id="mm_mobile" name="mm_mobile"
                inputmode="tel" autocomplete="tel" placeholder="09121234567" dir="ltr" required
                value="<?php echo esc_attr( $motomarket_state['mobile'] ); ?>">
            <input type="hidden" name="mm_otp_action" value="send">
            <?php if ( '' !== $motomarket_state['redirect'] ) : ?>
                <input type="hidden" name="redirect_to" value="<?php echo esc_url( $motomarket_state['redirect'] ); ?>">
            <?php endif; ?>
            <?php wp_nonce_field( 'motomarket_otp_send', 'mm_otp_nonce', false ); ?>
            <button type="submit" class="mm-auth__submit tw:btn tw:btn-primary tw:btn-lg tw:btn-block">دریافت کد تأیید</button>
        </form>

        <div class="mm-auth__privacy">
            <?php wc_registration_privacy_policy_text(); ?>
        </div>

    <?php endif; ?>

    <p class="mm-auth__staff">
        فروشنده یا مدیر سایت هستی؟
        <a class="tw:link" href="<?php echo esc_url( wp_login_url( admin_url() ) ); ?>">ورود کارکنان</a>
    </p>
</div>
</div>
<?php
do_action( 'woocommerce_after_customer_login_form' );
