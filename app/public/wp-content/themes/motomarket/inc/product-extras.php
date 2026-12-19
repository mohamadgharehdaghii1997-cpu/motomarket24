<?php
/**
 * MotoMarket theme: extra product details and product bookmarks.
 *
 * - Product cards (block grid and classic loop) show the store, the main
 *   category and the stock state, using only data that already exists
 *   (_motomarket_shop_id, product_cat, WooCommerce stock).
 * - Product cards and the single product gallery get a bookmark button in
 *   the top-left corner of the image.
 * - Bookmarks: guests keep them in localStorage; signed-in customers keep
 *   them in user meta (merged from localStorage after sign-in) and see them
 *   under My Account > نشان‌شده‌ها.
 * - Single product page: [motomarket_product_facts] lists the details.
 */

defined( 'ABSPATH' ) || exit;

const MOTOMARKET_BOOKMARKS_META = '_motomarket_bookmarks';
const MOTOMARKET_BOOKMARKS_MAX  = 200;

/* ---------------------------------------------------------------------
 * Data helpers
 * ------------------------------------------------------------------ */

/**
 * The published store (motomarket_shop post) a product belongs to.
 *
 * @param int $product_id Product ID.
 * @return WP_Post|null
 */
function motomarket_product_store( $product_id ) {
    $shop_id = absint( get_post_meta( $product_id, '_motomarket_shop_id', true ) );

    if ( ! $shop_id ) {
        return null;
    }

    $shop = get_post( $shop_id );

    if ( ! $shop || 'motomarket_shop' !== $shop->post_type || 'publish' !== $shop->post_status ) {
        return null;
    }

    return $shop;
}

/**
 * Stock label and state for a product.
 *
 * @param WC_Product $product Product.
 * @return array{label:string,state:string}
 */
function motomarket_product_stock_state( $product ) {
    $status = $product->get_stock_status();

    if ( 'outofstock' === $status ) {
        return array( 'label' => 'ناموجود', 'state' => 'out' );
    }

    if ( 'onbackorder' === $status ) {
        return array( 'label' => 'پیش‌سفارش', 'state' => 'backorder' );
    }

    if ( $product->managing_stock() ) {
        $quantity = (int) $product->get_stock_quantity();

        if ( $quantity > 0 && $quantity <= 3 ) {
            return array(
                'label' => sprintf( 'فقط %s عدد باقی مانده', number_format_i18n( $quantity ) ),
                'state' => 'low',
            );
        }
    }

    return array( 'label' => 'موجود', 'state' => 'in' );
}

/**
 * Stock state as a daisyUI badge.
 *
 * @param array $stock From motomarket_product_stock_state().
 * @return string
 */
function motomarket_stock_badge( $stock ) {
    $variants = array(
        'in'        => 'tw:badge-success',
        'low'       => 'tw:badge-warning',
        'backorder' => 'tw:badge-info',
        'out'       => 'tw:badge-error',
    );
    $variant  = isset( $variants[ $stock['state'] ] ) ? $variants[ $stock['state'] ] : 'tw:badge-neutral';

    return '<span class="mm-stock mm-stock--' . esc_attr( $stock['state'] ) . ' tw:badge tw:badge-sm ' . esc_attr( $variant ) . '">' . esc_html( $stock['label'] ) . '</span>';
}

/**
 * First product category of a product.
 *
 * @param int $product_id Product ID.
 * @return WP_Term|null
 */
function motomarket_product_main_category( $product_id ) {
    $terms = get_the_terms( $product_id, 'product_cat' );

    if ( empty( $terms ) || is_wp_error( $terms ) ) {
        return null;
    }

    foreach ( $terms as $term ) {
        if ( 'uncategorized' !== $term->slug ) {
            return $term;
        }
    }

    return null;
}

/* ---------------------------------------------------------------------
 * Markup
 * ------------------------------------------------------------------ */

/**
 * Bookmark toggle button. Positioned in the top-left corner of the image.
 *
 * @param int    $product_id Product ID.
 * @param string $context    card|gallery.
 * @return string
 */
function motomarket_bookmark_button( $product_id, $context = 'card' ) {
    $icon = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false">'
        . '<path d="M6.5 3h11A1.5 1.5 0 0 1 19 4.5V21l-7-4.2L5 21V4.5A1.5 1.5 0 0 1 6.5 3Z" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"/>'
        . '</svg>';

    return sprintf(
        '<button type="button" class="mm-bookmark mm-bookmark--%1$s tw:btn tw:btn-circle %5$s" data-product-id="%2$d" aria-pressed="false" aria-label="%3$s" title="نشان کردن">%4$s</button>',
        esc_attr( $context ),
        absint( $product_id ),
        esc_attr( 'نشان کردن ' . wp_strip_all_tags( get_the_title( $product_id ) ) ),
        $icon,
        'gallery' === $context ? '' : 'tw:btn-sm'
    );
}

/**
 * Compact details shown on a product card under the price.
 *
 * @param int  $product_id Product ID.
 * @param bool $show_store Whether to show the store (hidden on the store's own page).
 * @return string
 */
function motomarket_product_card_details( $product_id, $show_store = true ) {
    $product = wc_get_product( $product_id );

    if ( ! $product ) {
        return '';
    }

    $output = '<div class="mm-card-details">';

    if ( $show_store ) {
        $store = motomarket_product_store( $product_id );

        if ( $store ) {
            $output .= '<a class="mm-card-details__store" href="' . esc_url( get_permalink( $store ) ) . '">'
                . '<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false"><path fill="currentColor" d="M4 4h16l1 5a3 3 0 0 1-2 2.83V20H5v-8.17A3 3 0 0 1 3 9l1-5Zm2 8v6h4v-4h4v4h4v-6a3 3 0 0 1-2.5-1.34A3 3 0 0 1 12 12a3 3 0 0 1-3.5-1.34A3 3 0 0 1 6 12Z"/></svg>'
                . '<span class="screen-reader-text">فروشگاه: </span>' . esc_html( get_the_title( $store ) ) . '</a>';
        }
    }

    $category = motomarket_product_main_category( $product_id );

    if ( $category ) {
        $output .= '<span class="mm-card-details__category"><span class="screen-reader-text">دسته‌بندی: </span>' . esc_html( $category->name ) . '</span>';
    }

    $output .= motomarket_stock_badge( motomarket_product_stock_state( $product ) );
    $output .= '</div>';

    return $output;
}

/**
 * Whether a rendered block belongs to the main product of a single product page.
 *
 * @param int $product_id Product ID from block context.
 * @return bool
 */
function motomarket_is_main_single_product( $product_id ) {
    return is_singular( 'product' ) && (int) get_queried_object_id() === (int) $product_id;
}

/**
 * Whether block rendering is for the front end (not the editor's REST preview).
 *
 * @return bool
 */
function motomarket_is_front_render() {
    return ! is_admin() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
}

/* ---------------------------------------------------------------------
 * Block grid (product collection): bookmark on the image, details after price
 *
 * On archive templates WooCommerce also fires the classic loop hooks inside
 * the block grid (ArchiveProductTemplatesCompatibility). A counter marks
 * when a product-template block is rendering so the classic-loop callbacks
 * below do not add a second bookmark and second details there.
 * ------------------------------------------------------------------ */

function motomarket_enter_block_product_loop( $pre_render, $parsed_block ) {
    if ( null === $pre_render && isset( $parsed_block['blockName'] ) && 'woocommerce/product-template' === $parsed_block['blockName'] ) {
        $GLOBALS['motomarket_block_product_loop_depth'] = motomarket_block_product_loop_depth() + 1;
    }

    return $pre_render;
}
add_filter( 'pre_render_block', 'motomarket_enter_block_product_loop', PHP_INT_MAX, 2 );

function motomarket_leave_block_product_loop( $content ) {
    $GLOBALS['motomarket_block_product_loop_depth'] = max( 0, motomarket_block_product_loop_depth() - 1 );

    return $content;
}
add_filter( 'render_block_woocommerce/product-template', 'motomarket_leave_block_product_loop', 1 );

function motomarket_block_product_loop_depth() {
    return isset( $GLOBALS['motomarket_block_product_loop_depth'] ) ? (int) $GLOBALS['motomarket_block_product_loop_depth'] : 0;
}

/**
 * Add the bookmark button inside the product image wrapper, as a sibling
 * of the image link (never inside the link).
 */
function motomarket_product_image_block_bookmark( $content, $block, $instance ) {
    $product_id = isset( $instance->context['postId'] ) ? (int) $instance->context['postId'] : 0;

    if ( ! $product_id || ! motomarket_is_front_render() || 'product' !== get_post_type( $product_id ) ) {
        return $content;
    }

    $position = strrpos( $content, '</div>' );

    if ( false === $position ) {
        return $content;
    }

    return substr_replace( $content, motomarket_bookmark_button( $product_id ) . '</div>', $position, strlen( '</div>' ) );
}
add_filter( 'render_block_woocommerce/product-image', 'motomarket_product_image_block_bookmark', 10, 3 );

/**
 * Add the card details after the price of products in a product grid.
 */
function motomarket_product_price_block_details( $content, $block, $instance ) {
    $product_id = isset( $instance->context['postId'] ) ? (int) $instance->context['postId'] : 0;

    if (
        ! $product_id
        || ! motomarket_is_front_render()
        || 'product' !== get_post_type( $product_id )
        || motomarket_is_main_single_product( $product_id )
    ) {
        return $content;
    }

    return $content . motomarket_product_card_details( $product_id );
}
add_filter( 'render_block_woocommerce/product-price', 'motomarket_product_price_block_details', 10, 3 );

/* ---------------------------------------------------------------------
 * Classic loop (store page, [products] shortcode)
 * ------------------------------------------------------------------ */

/**
 * Bookmark button before the loop link opens (priority 10), so it is not
 * nested inside the link.
 */
function motomarket_loop_bookmark_button() {
    global $product;

    if ( motomarket_block_product_loop_depth() > 0 ) {
        return;
    }

    if ( $product instanceof WC_Product ) {
        echo motomarket_bookmark_button( $product->get_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the builder.
    }
}
add_action( 'woocommerce_before_shop_loop_item', 'motomarket_loop_bookmark_button', 5 );

/**
 * Card details after the loop link closes (priority 5) and before the
 * add-to-cart button (priority 10).
 */
function motomarket_loop_card_details() {
    global $product;

    if ( motomarket_block_product_loop_depth() > 0 || ! $product instanceof WC_Product ) {
        return;
    }

    // On a store's own page every product is from that store.
    $show_store = 'motomarket_store' !== wc_get_loop_prop( 'name' );

    echo motomarket_product_card_details( $product->get_id(), $show_store ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the builder.
}
add_action( 'woocommerce_after_shop_loop_item', 'motomarket_loop_card_details', 7 );

/* ---------------------------------------------------------------------
 * Single product: bookmark on the gallery, facts list
 * ------------------------------------------------------------------ */

/**
 * Add the bookmark button to the single product gallery block wrapper.
 */
function motomarket_product_gallery_block_bookmark( $content ) {
    if ( ! motomarket_is_front_render() || ! is_singular( 'product' ) ) {
        return $content;
    }

    $position = strrpos( $content, '</div>' );

    if ( false === $position ) {
        return $content;
    }

    return substr_replace( $content, motomarket_bookmark_button( get_queried_object_id(), 'gallery' ) . '</div>', $position, strlen( '</div>' ) );
}
add_filter( 'render_block_woocommerce/product-image-gallery', 'motomarket_product_gallery_block_bookmark', 10, 1 );

/**
 * [motomarket_product_facts]: details list on the single product page.
 */
function motomarket_render_product_facts() {
    $product = is_singular( 'product' ) ? wc_get_product( get_queried_object_id() ) : null;

    if ( ! $product ) {
        return '';
    }

    $rows  = array();
    $store = motomarket_product_store( $product->get_id() );

    if ( $store ) {
        $rows['فروشگاه'] = '<a href="' . esc_url( get_permalink( $store ) ) . '">' . esc_html( get_the_title( $store ) ) . '</a>';
    }

    $categories = wc_get_product_category_list( $product->get_id(), '، ' );

    if ( $categories ) {
        $rows['دسته‌بندی'] = wp_kses_post( $categories );
    }

    $rows['موجودی'] = motomarket_stock_badge( motomarket_product_stock_state( $product ) );

    if ( $product->get_sku() ) {
        $rows['شناسه کالا'] = '<span dir="ltr">' . esc_html( $product->get_sku() ) . '</span>';
    }

    if ( $product->has_weight() ) {
        $rows['وزن'] = esc_html( wc_format_weight( $product->get_weight() ) );
    }

    if ( $product->has_dimensions() ) {
        $rows['ابعاد'] = esc_html( wc_format_dimensions( $product->get_dimensions( false ) ) );
    }

    $tags = wc_get_product_tag_list( $product->get_id(), '، ' );

    if ( $tags ) {
        $rows['برچسب‌ها'] = wp_kses_post( $tags );
    }

    $output = '<dl class="mm-facts">';

    foreach ( $rows as $label => $value ) {
        $output .= '<div class="mm-facts__row"><dt>' . esc_html( $label ) . '</dt><dd>' . $value . '</dd></div>';
    }

    $output .= '</dl>';

    return $output;
}
add_shortcode( 'motomarket_product_facts', 'motomarket_render_product_facts' );

/* ---------------------------------------------------------------------
 * Bookmark storage
 * ------------------------------------------------------------------ */

/**
 * Whether a product can be bookmarked (published product).
 *
 * @param int $product_id Product ID.
 * @return bool
 */
function motomarket_bookmark_product_is_valid( $product_id ) {
    $post = get_post( absint( $product_id ) );

    return $post && 'product' === $post->post_type && 'publish' === $post->post_status;
}

/**
 * Bookmarked product IDs of a user, newest first.
 *
 * @param int $user_id User ID.
 * @return int[]
 */
function motomarket_get_user_bookmarks( $user_id ) {
    $ids = get_user_meta( $user_id, MOTOMARKET_BOOKMARKS_META, true );

    if ( ! is_array( $ids ) ) {
        return array();
    }

    return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
}

/**
 * AJAX: toggle one bookmark for the signed-in user.
 */
function motomarket_ajax_toggle_bookmark() {
    check_ajax_referer( 'motomarket_bookmark', 'nonce' );

    $user_id = get_current_user_id();

    if ( ! $user_id ) {
        wp_send_json_error( array( 'message' => 'برای نشان کردن وارد حساب شو.' ), 403 );
    }

    $product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
    $ids        = motomarket_get_user_bookmarks( $user_id );
    $index      = array_search( $product_id, $ids, true );

    if ( false !== $index ) {
        // Removing is always allowed, even if the product is gone.
        unset( $ids[ $index ] );
        $bookmarked = false;
    } else {
        if ( ! motomarket_bookmark_product_is_valid( $product_id ) ) {
            wp_send_json_error( array( 'message' => 'این محصول پیدا نشد.' ), 404 );
        }

        if ( count( $ids ) >= MOTOMARKET_BOOKMARKS_MAX ) {
            wp_send_json_error( array( 'message' => 'تعداد نشان‌شده‌ها به حداکثر رسیده است.' ), 400 );
        }

        array_unshift( $ids, $product_id );
        $bookmarked = true;
    }

    $ids = array_values( $ids );
    update_user_meta( $user_id, MOTOMARKET_BOOKMARKS_META, $ids );

    wp_send_json_success(
        array(
            'bookmarked' => $bookmarked,
            'ids'        => $ids,
        )
    );
}
add_action( 'wp_ajax_motomarket_toggle_bookmark', 'motomarket_ajax_toggle_bookmark' );

/**
 * AJAX: merge guest (localStorage) bookmarks into the signed-in user's list.
 */
function motomarket_ajax_merge_bookmarks() {
    check_ajax_referer( 'motomarket_bookmark', 'nonce' );

    $user_id = get_current_user_id();

    if ( ! $user_id ) {
        wp_send_json_error( array( 'message' => 'برای نشان کردن وارد حساب شو.' ), 403 );
    }

    $raw      = isset( $_POST['ids'] ) ? sanitize_text_field( wp_unslash( $_POST['ids'] ) ) : '';
    $incoming = array_slice( array_filter( array_map( 'absint', explode( ',', $raw ) ) ), 0, MOTOMARKET_BOOKMARKS_MAX );
    $ids      = motomarket_get_user_bookmarks( $user_id );

    foreach ( $incoming as $product_id ) {
        if ( count( $ids ) >= MOTOMARKET_BOOKMARKS_MAX ) {
            break;
        }

        if ( ! in_array( $product_id, $ids, true ) && motomarket_bookmark_product_is_valid( $product_id ) ) {
            $ids[] = $product_id;
        }
    }

    update_user_meta( $user_id, MOTOMARKET_BOOKMARKS_META, $ids );

    wp_send_json_success( array( 'ids' => $ids ) );
}
add_action( 'wp_ajax_motomarket_merge_bookmarks', 'motomarket_ajax_merge_bookmarks' );

/**
 * Front-end script for the bookmark buttons.
 */
function motomarket_enqueue_bookmarks_script() {
    if ( is_admin() ) {
        return;
    }

    $script_path = get_stylesheet_directory() . '/assets/js/bookmarks.js';

    if ( ! file_exists( $script_path ) ) {
        return;
    }

    wp_enqueue_script(
        'motomarket-bookmarks',
        get_stylesheet_directory_uri() . '/assets/js/bookmarks.js',
        array(),
        filemtime( $script_path ),
        true
    );

    $user_id = get_current_user_id();

    wp_localize_script(
        'motomarket-bookmarks',
        'motomarketBookmarks',
        array(
            'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
            'nonce'    => $user_id ? wp_create_nonce( 'motomarket_bookmark' ) : '',
            'loggedIn' => $user_id ? 1 : 0,
            'ids'      => $user_id ? motomarket_get_user_bookmarks( $user_id ) : array(),
        )
    );
}
add_action( 'wp_enqueue_scripts', 'motomarket_enqueue_bookmarks_script' );

/* ---------------------------------------------------------------------
 * My Account > نشان‌شده‌ها
 * Needs one rewrite flush after deployment (Settings > Permalinks > Save,
 * or `wp rewrite flush`).
 * ------------------------------------------------------------------ */

function motomarket_bookmarks_query_var( $vars ) {
    $vars['bookmarks'] = 'bookmarks';

    return $vars;
}
add_filter( 'woocommerce_get_query_vars', 'motomarket_bookmarks_query_var' );

function motomarket_bookmarks_account_menu_item( $items ) {
    $result = array();

    foreach ( $items as $key => $label ) {
        $result[ $key ] = $label;

        if ( 'orders' === $key ) {
            $result['bookmarks'] = 'نشان‌شده‌ها';
        }
    }

    if ( ! isset( $result['bookmarks'] ) ) {
        $result['bookmarks'] = 'نشان‌شده‌ها';
    }

    return $result;
}
add_filter( 'woocommerce_account_menu_items', 'motomarket_bookmarks_account_menu_item' );

function motomarket_bookmarks_endpoint_title() {
    return 'نشان‌شده‌ها';
}
add_filter( 'woocommerce_endpoint_bookmarks_title', 'motomarket_bookmarks_endpoint_title' );

function motomarket_render_account_bookmarks() {
    $ids = array_values( array_filter( motomarket_get_user_bookmarks( get_current_user_id() ), 'motomarket_bookmark_product_is_valid' ) );

    if ( ! $ids ) {
        echo '<div class="mm-empty-state">';
        echo '<p>هنوز محصولی نشان نکرده‌ای. روی آیکن نشان، گوشه عکس هر محصول، بزن تا اینجا ذخیره شود.</p>';
        echo '<a class="tw:btn tw:btn-outline" href="' . esc_url( wc_get_page_permalink( 'shop' ) ) . '">رفتن به فروشگاه</a>';
        echo '</div>';

        return;
    }

    // Reuse the store page card styles (.motomarket-store-products).
    echo '<div class="motomarket-store-products mm-bookmarks">';
    echo do_shortcode( '[products ids="' . esc_attr( implode( ',', $ids ) ) . '" orderby="post__in" columns="3" limit="' . (int) MOTOMARKET_BOOKMARKS_MAX . '"]' );
    echo '</div>';
}
add_action( 'woocommerce_account_bookmarks_endpoint', 'motomarket_render_account_bookmarks' );
