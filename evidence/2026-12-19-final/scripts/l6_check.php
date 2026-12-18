<?php
/**
 * LOCAL-ONLY L6 check (wp eval-file). Builds two throw-away test orders with
 * wc_create_order() and counts the expiry actions that status changes leave
 * behind. Nothing is run: actions are only counted (label: direct + DB).
 */
$count = function ( $id ) {
	return count( as_get_scheduled_actions( array( 'hook' => 'motomarket_expire_unpaid_checkout_order', 'args' => array( 'order_id' => $id ), 'status' => 'pending' ), 'ids' ) );
};
$mk = function ( $status, $confirmed ) {
	$o = wc_create_order();
	$o->set_payment_method( 'bacs' );
	$o->set_status( $status );
	$o->save();
	$o->update_meta_data( '_motomarket_checkout_origin', 'yes' );
	$o->update_meta_data( '_motomarket_checkout_expiry_timestamp', time() - 3600 );
	if ( $confirmed ) {
		$o->update_meta_data( '_motomarket_payment_confirmed', 'yes' );
	}
	$o->save();
	return $o;
};
$out = array();
// A paid order moves processing -> completed -> refunded.
$o = $mk( 'processing', true );
$o->update_status( 'completed' );
$a = $count( $o->get_id() );
$o->update_status( 'refunded' );
$out['paid_order_actions_after_completed_and_refunded'] = array( $a, $count( $o->get_id() ) );
// An unpaid cancelled order is reopened to on-hold: one action is right (it expires at once).
$o = $mk( 'cancelled', false );
$o->update_status( 'on-hold' );
$out['reopened_unpaid_on_hold_actions'] = $count( $o->get_id() );
echo 'R=' . wp_json_encode( $out );
