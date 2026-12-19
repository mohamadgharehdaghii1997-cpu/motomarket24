<?php
/**
 * Plugin Name: MotoMarket Clone guard - no automatic Action Scheduler runs
 * Description: Decision D19 (2026-12-19). Copy to wp-content/mu-plugins/ on the Clone ONLY.
 *
 * Why: WooCommerce's Action Scheduler runs every pending action that is due
 * whenever someone opens wp-admin (Async Request Runner). DISABLE_WP_CRON does
 * not stop that. On the Clone the protected actions 751, 753, 777 and 778 must
 * never run by accident while the team tests.
 *
 * What it does: stops the async request runner and gives the queue runner zero
 * batches, so nothing runs automatically. Actions can still be scheduled and
 * are only listed, never executed, cancelled or deleted by this file.
 * Targeted, authorised tests of a single action are a separate decision.
 *
 * Never install on the main site / production: there WooCommerce needs its
 * queue. The file deliberately does NOT look at WP_ENVIRONMENT_TYPE: WordPress
 * reports "production" whenever that constant is missing, so an environment
 * check could silently switch the guard off on the Clone. It is copied by hand
 * to the Clone only. Remove it from the Clone only with the owner's decision.
 *
 * Check after copying it, BEFORE opening any wp-admin page (must print
 * bool(false) bool(true)):
 *   wp eval 'var_dump(apply_filters("action_scheduler_allow_async_request_runner", true), ActionScheduler::runner()->has_maximum_concurrent_batches());'
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'action_scheduler_allow_async_request_runner', '__return_false', PHP_INT_MAX );
add_filter( 'action_scheduler_queue_runner_concurrent_batches', '__return_zero', PHP_INT_MAX );

/**
 * Show administrators that the guard is active (so nobody wonders why the
 * queue does not move on the Clone).
 */
add_action(
	'admin_notices',
	function () {
		if ( current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( 'Clone guard فعال است: Action Scheduler به‌صورت خودکار اجرا نمی‌شود (تصمیم D19).' ) . '</p></div>';
		}
	}
);
