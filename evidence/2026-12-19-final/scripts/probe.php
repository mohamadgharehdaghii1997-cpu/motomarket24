<?php
/**
 * LOCAL-ONLY read helper for the test harness (run with: wp eval-file probe.php).
 * Reads MM_PROBE (JSON list of [kind, id] pairs) and prints one JSON object.
 * Read-only: it never writes to the database and never runs Action Scheduler.
 */
global $wpdb;
$queries = json_decode( (string) getenv( 'MM_PROBE' ), true );
$out     = array();
foreach ( (array) $queries as $q ) {
	list( $kind, $id ) = $q;
	$key = $kind . ':' . $id;
	switch ( $kind ) {
		case 'order':
			$o = wc_get_order( (int) $id );
			if ( ! $o ) {
				$out[ $key ] = 'GONE';
				break;
			}
			$meta = array();
			foreach ( $o->get_meta_data() as $m ) {
				$d = $m->get_data();
				if ( 0 === strpos( $d['key'], '_motomarket' ) ) {
					$meta[ $d['key'] ] = $d['value'];
				}
			}
			$items = array();
			foreach ( $o->get_items() as $item ) {
				$items[] = array(
					'product' => $item->get_product_id(),
					'qty'     => $item->get_quantity(),
					'store'   => $item->get_meta( '_motomarket_shop_id', true ),
					'reduced' => $item->get_meta( '_reduced_stock', true ),
				);
			}
			$out[ $key ] = array(
				'status'        => $o->get_status(),
				'payment'       => $o->get_payment_method(),
				'created_via'   => $o->get_created_via(),
				'date_paid'     => $o->get_date_paid() ? $o->get_date_paid()->getTimestamp() : null,
				'stock_reduced' => (bool) $o->get_data_store()->get_stock_reduced( $o->get_id() ),
				'meta'          => (object) $meta,
				'items'         => $items,
				'notes'         => array_map(
					function ( $n ) {
						return $n->content;
					},
					wc_get_order_notes( array( 'order_id' => $o->get_id(), 'limit' => 20 ) )
				),
			);
			break;
		case 'product':
			$p = wc_get_product( (int) $id );
			$post = get_post( (int) $id );
			$out[ $key ] = $p ? array( 'status' => $post->post_status, 'stock' => $p->get_stock_quantity(), 'stock_status' => $p->get_stock_status() ) : 'GONE';
			break;
		case 'reserved':
			$out[ $key ] = $wpdb->get_results( $wpdb->prepare( "SELECT product_id, stock_quantity, expires FROM {$wpdb->prefix}wc_reserved_stock WHERE order_id = %d", (int) $id ), ARRAY_A );
			break;
		case 'actions':
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT action_id, hook, status, scheduled_date_gmt FROM {$wpdb->prefix}actionscheduler_actions WHERE args LIKE %s ORDER BY action_id",
					'%"order_id":' . (int) $id . '}%'
				),
				ARRAY_A
			);
			$out[ $key ] = $rows;
			break;
		case 'users_by_mobile':
			$out[ $key ] = array_map(
				'intval',
				get_users( array( 'meta_key' => '_motomarket_mobile', 'meta_value' => (string) $id, 'fields' => 'ID' ) )
			);
			break;
		case 'user':
			$u = get_userdata( (int) $id );
			$out[ $key ] = $u ? array(
				'login'        => $u->user_login,
				'email_set'    => '' !== $u->user_email,
				'display_name' => $u->display_name,
				'nicename'     => $u->user_nicename,
				'nickname'     => get_user_meta( $u->ID, 'nickname', true ),
				'roles'        => array_values( $u->roles ),
				'mobile_meta'  => get_user_meta( $u->ID, '_motomarket_mobile', true ),
				'linked_at'    => get_user_meta( $u->ID, '_motomarket_mobile_linked_at', true ),
				'pass_hash_fp' => substr( hash( 'sha256', $u->user_pass ), 0, 12 ),
				'billing'      => get_user_meta( $u->ID, 'billing_phone', true ),
			) : 'GONE';
			break;
		case 'user_count':
			$out[ $key ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
			break;
		case 'post':
			$p = get_post( (int) $id );
			$out[ $key ] = $p ? array( 'status' => $p->post_status, 'type' => $p->post_type, 'parent' => $p->post_parent ) : 'GONE';
			break;
		case 'option':
			$out[ $key ] = get_option( (string) $id );
			break;
	}
}
echo wp_json_encode( $out, JSON_UNESCAPED_UNICODE );
