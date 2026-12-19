<?php
/** LOCAL-ONLY read of the test-data state after a REST run (wp eval-file). */
$f = get_option( 'mmstab_fixtures' );
global $wpdb;
$copies = $wpdb->get_results( "SELECT ID, post_title, post_status, post_author FROM {$wpdb->posts} WHERE post_type='product' AND post_title LIKE 'MMStab%' ORDER BY ID" );
foreach ( $copies as $p ) {
    printf( "product %d [%s] author=%d shop=%s :: %s\n", $p->ID, $p->post_status, $p->post_author, get_post_meta( $p->ID, '_motomarket_shop_id', true ), $p->post_title );
}
foreach ( array( 'MMStab Injected Upper', 'MMStab Injected Lower' ) as $t ) {
    printf( "term '%s' exists: %s\n", $t, term_exists( $t, 'pa_mmstabcolor' ) ? 'YES' : 'no' );
}
$bv = wc_get_product( $f['b_var'] );
printf( "B variable children: %s (fixture had %s)\n", implode( ',', $bv->get_children() ), implode( ',', $f['b_var_variations'] ) );
printf( "B simple name: %s price: %s\n", get_the_title( $f['b_simple'] ), get_post_meta( $f['b_simple'], '_regular_price', true ) );
printf( "B var v0 price: %s\n", get_post_meta( $f['b_var_variations'][0], '_regular_price', true ) );
