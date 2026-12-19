<?php
/**
 * LOCAL-ONLY fixtures for the 2026-12-18 stabilization tests (wp eval-file).
 * Creates new, prefixed test data (mmstab_*) in the local copy DB only.
 * The DB is restored from backups/local-before-stabilization-*.sql afterwards.
 * Writes test credentials to creds.json next to this file (never printed).
 */
if ( get_option( 'mmstab_fixtures' ) ) {
    echo "fixtures already exist\n";
    return;
}

wp_set_current_user( 1 );
$f   = array();
$dir = __DIR__;

// Global attribute + terms.
$attr_id = wc_attribute_taxonomy_id_by_name( 'pa_mmstabcolor' );
if ( ! $attr_id ) {
    $attr_id = wc_create_attribute( array( 'name' => 'MMStab Color', 'slug' => 'mmstabcolor', 'type' => 'select' ) );
}
register_taxonomy( 'pa_mmstabcolor', array( 'product' ) );
$terms = array();
foreach ( array( 'Black', 'Red', 'Blue' ) as $name ) {
    $t = term_exists( $name, 'pa_mmstabcolor' );
    if ( ! $t ) {
        $t = wp_insert_term( $name, 'pa_mmstabcolor' );
    }
    $terms[ $name ] = (int) $t['term_id'];
}
$f['attr_id'] = (int) $attr_id;
$f['terms']   = $terms;

// Vendors: a and b have exactly one published store; c has a second draft store.
$creds = array();
foreach ( array( 'a', 'b', 'c' ) as $k ) {
    $pass = wp_generate_password( 24, false );
    $uid  = wp_insert_user(
        array(
            'user_login' => 'mmstab_vendor_' . $k,
            'user_pass'  => $pass,
            'user_email' => 'mmstab_vendor_' . $k . '@example.invalid',
            'role'       => 'motomarket_vendor',
        )
    );
    $app = WP_Application_Passwords::create_new_application_password( $uid, array( 'name' => 'mmstab-local-tests' ) );
    if ( is_wp_error( $uid ) || is_wp_error( $app ) ) {
        echo "user/app password error\n";
        return;
    }
    $f[ 'vendor_' . $k ] = $uid;
    $creds[ $k ]         = array(
        'login'    => 'mmstab_vendor_' . $k,
        'password' => $pass,
        'app'      => $app[0],
    );
}

$mkstore = function ( $title, $status, $owner ) {
    $id = wp_insert_post( array( 'post_type' => 'motomarket_shop', 'post_title' => $title, 'post_status' => $status, 'post_author' => 1 ) );
    update_post_meta( $id, '_motomarket_owner_user_id', $owner );
    return $id;
};
$f['store_a']  = $mkstore( 'MMStab Store A', 'publish', $f['vendor_a'] );
$f['store_b']  = $mkstore( 'MMStab Store B', 'publish', $f['vendor_b'] );
$f['store_c1'] = $mkstore( 'MMStab Store C1', 'publish', $f['vendor_c'] );
$f['store_c2'] = $mkstore( 'MMStab Store C2 (draft)', 'draft', $f['vendor_c'] );

$mksimple = function ( $title, $author, $store, $status = 'publish' ) {
    $p = new WC_Product_Simple();
    $p->set_name( $title );
    $p->set_status( $status );
    $p->set_regular_price( '1000' );
    $p->set_sku( sanitize_title( $title ) . '-sku' );
    $p->set_category_ids( array( 17 ) );
    $id = $p->save();
    wp_update_post( array( 'ID' => $id, 'post_author' => $author ) );
    update_post_meta( $id, '_motomarket_shop_id', $store );
    return $id;
};
$mkvariable = function ( $title, $author, $store, $attr_id, $terms ) {
    $p = new WC_Product_Variable();
    $p->set_name( $title );
    $p->set_status( 'publish' );
    $p->set_category_ids( array( 17 ) );
    $a = new WC_Product_Attribute();
    $a->set_id( $attr_id );
    $a->set_name( 'pa_mmstabcolor' );
    $a->set_options( array( $terms['Black'], $terms['Red'] ) );
    $a->set_visible( true );
    $a->set_variation( true );
    $p->set_attributes( array( $a ) );
    $id = $p->save();
    wp_update_post( array( 'ID' => $id, 'post_author' => $author ) );
    update_post_meta( $id, '_motomarket_shop_id', $store );
    $vids = array();
    foreach ( array( 'black', 'red' ) as $slug ) {
        $v = new WC_Product_Variation();
        $v->set_parent_id( $id );
        $v->set_attributes( array( 'pa_mmstabcolor' => $slug ) );
        $v->set_regular_price( '500' );
        $v->set_status( 'publish' );
        $vid = $v->save();
        wp_update_post( array( 'ID' => $vid, 'post_author' => $author ) );
        $vids[] = $vid;
    }
    // One duplicate "unmatched" variation (same attributes as the first).
    $v = new WC_Product_Variation();
    $v->set_parent_id( $id );
    $v->set_attributes( array( 'pa_mmstabcolor' => 'black' ) );
    $v->set_regular_price( '500' );
    $v->set_status( 'publish' );
    $dup = $v->save();
    wp_update_post( array( 'ID' => $dup, 'post_author' => $author ) );
    $vids[] = $dup;
    return array( $id, $vids );
};

$f['a_simple']        = $mksimple( 'MMStab A Simple', $f['vendor_a'], $f['store_a'] );
$f['a_simple_2']      = $mksimple( 'MMStab A Simple 2', $f['vendor_a'], $f['store_a'] );
list( $f['a_var'], $f['a_var_variations'] ) = $mkvariable( 'MMStab A Variable', $f['vendor_a'], $f['store_a'], $attr_id, $terms );
$f['b_simple']        = $mksimple( 'MMStab B Simple', $f['vendor_b'], $f['store_b'] );
$f['b_draft']         = $mksimple( 'MMStab B Secret Draft', $f['vendor_b'], $f['store_b'], 'draft' );
list( $f['b_var'], $f['b_var_variations'] ) = $mkvariable( 'MMStab B Variable', $f['vendor_b'], $f['store_b'], $attr_id, $terms );

update_option( 'mmstab_fixtures', $f, false );
file_put_contents( $dir . '/creds.json', wp_json_encode( $creds ) );
file_put_contents( $dir . '/fixtures.json', wp_json_encode( $f ) );
echo "fixtures created\n";
echo wp_json_encode( $f ) . "\n";
