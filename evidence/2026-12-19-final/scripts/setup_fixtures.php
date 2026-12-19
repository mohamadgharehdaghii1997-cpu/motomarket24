<?php
/**
 * LOCAL-ONLY test fixtures for the 2026-12-19 final stage (run with: wp eval-file).
 *
 * - Creates new, prefixed test data (mmfin_*) in the LOCAL copy database only.
 * - Run only after the local AUTO_INCREMENT values were raised to 5000+, so no
 *   test object can share a number with a protected Clone/main-site ID.
 * - Never touches store 36 (protected) or any existing order/product.
 * - Writes test passwords to MM_SECRETS_DIR/creds.json (outside the repository,
 *   never printed) and the fixture IDs to MM_SECRETS_DIR/fixtures.json.
 */
$secrets = getenv( 'MM_SECRETS_DIR' );
if ( ! $secrets || ! is_dir( $secrets ) ) {
	echo "MM_SECRETS_DIR missing\n";
	return;
}
if ( get_option( 'mmfin_fixtures' ) ) {
	echo "fixtures already exist\n";
	return;
}
global $wpdb;
if ( (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ) >= 5000 || ! empty( $wpdb->get_var( "SELECT 1 FROM {$wpdb->posts} WHERE ID BETWEEN 40 AND 4999 LIMIT 1" ) ) ) {
	echo "unexpected posts in the protected range; stop\n";
	return;
}

wp_set_current_user( 1 );
$f     = array();
$creds = array();

// Global attribute and terms.
$attr_id = wc_attribute_taxonomy_id_by_name( 'pa_mmfincolor' );
if ( ! $attr_id ) {
	$attr_id = wc_create_attribute( array( 'name' => 'MMFin Color', 'slug' => 'mmfincolor', 'type' => 'select' ) );
}
register_taxonomy( 'pa_mmfincolor', array( 'product' ) );
$terms = array();
foreach ( array( 'Black', 'Red', 'Blue' ) as $name ) {
	$t = term_exists( $name, 'pa_mmfincolor' );
	if ( ! $t ) {
		$t = wp_insert_term( $name, 'pa_mmfincolor' );
	}
	$terms[ $name ] = (int) $t['term_id'];
}
$f['attr_id'] = (int) $attr_id;
$f['terms']   = $terms;
$cat          = (int) get_option( 'default_product_cat' );
$f['cat']     = term_exists( 17, 'product_cat' ) ? 17 : $cat;

$mkuser = function ( $login, $role, $email = true ) use ( &$creds ) {
	$pass = wp_generate_password( 24, false );
	$uid  = wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => $pass,
			'user_email' => $email ? $login . '@example.invalid' : '',
			'role'       => $role,
		)
	);
	if ( is_wp_error( $uid ) ) {
		echo 'user error ' . $login . ': ' . $uid->get_error_message() . "\n";
		exit( 1 );
	}
	$creds[ $login ] = array( 'login' => $login, 'password' => $pass );
	return (int) $uid;
};

// Vendors.
// a, b: one published store each. c: two published stores (never valid).
// d: one published + one draft store (valid under decision D6).
// e: only a draft store (no valid store).
foreach ( array( 'a', 'b', 'c', 'd', 'e' ) as $k ) {
	$uid = $mkuser( 'mmfin_vendor_' . $k, 'motomarket_vendor' );
	$app = WP_Application_Passwords::create_new_application_password( $uid, array( 'name' => 'mmfin-local-tests' ) );
	$creds[ 'mmfin_vendor_' . $k ]['app'] = $app[0];
	$f[ 'vendor_' . $k ]                  = $uid;
}
$admin_app            = WP_Application_Passwords::create_new_application_password( 1, array( 'name' => 'mmfin-local-tests' ) );
$creds['admin']['app'] = $admin_app[0];
$creds['admin']['login'] = get_userdata( 1 )->user_login;

$mkstore = function ( $title, $status, $owner ) {
	$id = wp_insert_post( array( 'post_type' => 'motomarket_shop', 'post_title' => $title, 'post_status' => $status, 'post_author' => 1 ) );
	update_post_meta( $id, '_motomarket_owner_user_id', $owner );
	return (int) $id;
};
$f['store_a']  = $mkstore( 'MMFin Store A', 'publish', $f['vendor_a'] );
$f['store_b']  = $mkstore( 'MMFin Store B', 'publish', $f['vendor_b'] );
$f['store_c1'] = $mkstore( 'MMFin Store C1', 'publish', $f['vendor_c'] );
$f['store_d1'] = $mkstore( 'MMFin Store D1', 'publish', $f['vendor_d'] );
$f['store_d2'] = $mkstore( 'MMFin Store D2 (draft)', 'draft', $f['vendor_d'] );
// Store E is published while its product is created and becomes a draft at the end
// (a store taken offline after its products were published: the L4 case).
$f['store_e']  = $mkstore( 'MMFin Store E (draft)', 'publish', $f['vendor_e'] );

$mksimple = function ( $title, $author, $store, $status = 'publish', $stock = 10, $extra = null ) use ( $f ) {
	$p = new WC_Product_Simple();
	$p->set_name( $title );
	$p->set_status( $status );
	$p->set_regular_price( '1000' );
	$p->set_sku( sanitize_title( $title ) . '-sku' );
	$p->set_category_ids( array( $f['cat'] ) );
	$p->set_manage_stock( true );
	$p->set_stock_quantity( $stock );
	if ( $extra ) {
		$extra( $p );
	}
	$id = $p->save();
	// Store first, then author: a published vendor product must already be in
	// the vendor's valid store when the author changes (publish rule, 19 Dec).
	update_post_meta( $id, '_motomarket_shop_id', $store );
	wp_update_post( array( 'ID' => $id, 'post_author' => $author ) );
	return (int) $id;
};
$mkvariable = function ( $title, $author, $store, $status = 'publish' ) use ( $f ) {
	$p = new WC_Product_Variable();
	$p->set_name( $title );
	$p->set_status( $status );
	$p->set_category_ids( array( $f['cat'] ) );
	$a = new WC_Product_Attribute();
	$a->set_id( $f['attr_id'] );
	$a->set_name( 'pa_mmfincolor' );
	$a->set_options( array( $f['terms']['Black'], $f['terms']['Red'] ) );
	$a->set_visible( true );
	$a->set_variation( true );
	$p->set_attributes( array( $a ) );
	$id = $p->save();
	update_post_meta( $id, '_motomarket_shop_id', $store );
	wp_update_post( array( 'ID' => $id, 'post_author' => $author ) );
	$vids = array();
	foreach ( array( 'black', 'red', 'black' ) as $slug ) {
		$v = new WC_Product_Variation();
		$v->set_parent_id( $id );
		$v->set_attributes( array( 'pa_mmfincolor' => $slug ) );
		$v->set_regular_price( '500' );
		$v->set_status( 'publish' );
		$v->set_manage_stock( true );
		$v->set_stock_quantity( 5 );
		$vid = $v->save();
		wp_update_post( array( 'ID' => $vid, 'post_author' => $author ) );
		$vids[] = (int) $vid;
	}
	return array( (int) $id, $vids );
};

$f['a_simple']   = $mksimple( 'MMFin A Simple', $f['vendor_a'], $f['store_a'] );
$f['a_simple_2'] = $mksimple( 'MMFin A Simple 2', $f['vendor_a'], $f['store_a'] );
list( $f['a_var'], $f['a_var_variations'] ) = $mkvariable( 'MMFin A Variable', $f['vendor_a'], $f['store_a'] );
list( $f['a_draft_var'], $f['a_draft_var_variations'] ) = $mkvariable( 'MMFin A Draft Variable', $f['vendor_a'], $f['store_a'], 'draft' );
$f['b_simple'] = $mksimple( 'MMFin B Simple', $f['vendor_b'], $f['store_b'] );
$f['b_draft']  = $mksimple( 'MMFin B Secret Draft', $f['vendor_b'], $f['store_b'], 'draft' );
list( $f['b_var'], $f['b_var_variations'] ) = $mkvariable( 'MMFin B Variable', $f['vendor_b'], $f['store_b'] );
$f['c_simple'] = $mksimple( 'MMFin C Simple', $f['vendor_c'], $f['store_c1'] );
$f['d_simple'] = $mksimple( 'MMFin D Simple', $f['vendor_d'], $f['store_d1'] );
$f['e_simple'] = $mksimple( 'MMFin E Simple In Draft Store', $f['vendor_e'], $f['store_e'] );
// L3: product in store A whose author is the administrator, not vendor A.
$f['a_admin_authored'] = $mksimple( 'MMFin A Admin Authored', 1, $f['store_a'] );

// L2: live-search visibility.
$f['zeta_visible'] = $mksimple( 'Zetafin Visible', $f['vendor_a'], $f['store_a'] );
$f['zeta_hidden']  = $mksimple( 'Zetafin Hidden', $f['vendor_a'], $f['store_a'], 'publish', 10, function ( $p ) { $p->set_catalog_visibility( 'catalog' ); } );
$f['zeta_locked']  = $mksimple( 'Zetafin Locked', $f['vendor_a'], $f['store_a'] );
wp_update_post( array( 'ID' => $f['zeta_locked'], 'post_password' => wp_generate_password( 12, false ) ) );
$f['zeta_out']     = $mksimple( 'Zetafin Out', $f['vendor_a'], $f['store_a'], 'publish', 0, function ( $p ) { $p->set_stock_status( 'outofstock' ); } );

// After the products: vendor C gets a second published store, store E goes offline.
$f['store_c2'] = $mkstore( 'MMFin Store C2', 'publish', $f['vendor_c'] );
wp_update_post( array( 'ID' => $f['store_e'], 'post_status' => 'draft' ) );

// M4: legacy (e-mail era) customers and look-alikes.
$legacy = array(
	'legacy_unique'  => '0912 555 0701',
	'legacy_plus98'  => '+98 912 555 0702',
	'legacy_fa'      => '۰۹۱۲۵۵۵۰۷۰۳',
	'legacy_dup1'    => '09125550704',
	'legacy_dup2'    => '0912-555-0704',
	'legacy_hasmob'  => '09125550706',
);
foreach ( $legacy as $k => $phone ) {
	$uid = $mkuser( 'mmfin_' . $k, 'customer' );
	update_user_meta( $uid, 'billing_phone', $phone );
	update_user_meta( $uid, 'first_name', 'Legacy' );
	$f[ $k ] = $uid;
}
update_user_meta( $f['legacy_hasmob'], '_motomarket_mobile', '09125550796' );
$f['staff_phone'] = $mkuser( 'mmfin_staff_phone', 'shop_manager' );
update_user_meta( $f['staff_phone'], 'billing_phone', '09125550705' );

// M3: an account created before M3 (number in display_name / nicename).
$old = wp_insert_user(
	array(
		'user_login'    => '09125550708',
		'user_pass'     => wp_generate_password( 32, true, true ),
		'user_email'    => '',
		'user_nicename' => '09125550708',
		'display_name'  => '09125550708',
		'role'          => 'customer',
	)
);
update_user_meta( $old, '_motomarket_mobile', '09125550708' );
$f['old_mobile_customer'] = (int) $old;

update_option( 'mmfin_fixtures', $f, false );
file_put_contents( $secrets . '/creds.json', wp_json_encode( $creds ) );
file_put_contents( $secrets . '/fixtures.json', wp_json_encode( $f ) );
echo "fixtures created\n" . wp_json_encode( $f ) . "\n";
