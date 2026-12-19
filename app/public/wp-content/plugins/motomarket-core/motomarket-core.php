<?php
/**
 * Plugin Name: MotoMarket Core
 * Description: Core marketplace functionality for MotoMarket.
 * Version: 1.0.0
 * Author: MotoMarket
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage.
 * Orders are read and written only through WooCommerce CRUD APIs
 * (wc_get_order, wc_get_orders and WC_Order meta methods).
 */
function motomarket_declare_woocommerce_feature_compatibility() {
    if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
    }
}
add_action( 'before_woocommerce_init', 'motomarket_declare_woocommerce_feature_compatibility' );


/**
 * MOTOMARKET PER-STORE SHIPPING
 *
 * Validate store ownership for every cart item and split shipping
 * packages by the assigned MotoMarket store.
 */

/**
 * Check that every cart item belongs to an existing MotoMarket store.
 */
function motomarket_cart_has_valid_store_assignments() {
    if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->cart ) {
        return true;
    }

    foreach ( WC()->cart->get_cart() as $cart_item ) {
        $product_id = isset( $cart_item['product_id'] )
            ? absint( $cart_item['product_id'] )
            : 0;

        $store_id = $product_id
            ? absint( get_post_meta( $product_id, '_motomarket_shop_id', true ) )
            : 0;

        // L4: the store must exist and be published (decision D6).
        if (
            ! $product_id
            || ! $store_id
            || 'motomarket_shop' !== get_post_type( $store_id )
            || 'publish' !== get_post_status( $store_id )
        ) {
            return false;
        }
    }

    return true;
}

/**
 * Return the common validation error for products without a valid store.
 */
function motomarket_invalid_cart_store_message() {
    return 'یکی از محصولات سبد خرید به فروشگاه معتبر متصل نیست. لطفاً آن را از سبد حذف کنید یا با پشتیبانی تماس بگیرید.';
}

/**
 * Prevent checkout when any cart item has no valid store assignment.
 */
function motomarket_validate_cart_store_assignments() {
    if ( motomarket_cart_has_valid_store_assignments() ) {
        return;
    }

    $message = motomarket_invalid_cart_store_message();

    if ( ! wc_has_notice( $message, 'error' ) ) {
        wc_add_notice( $message, 'error' );
    }
}
add_action(
    'woocommerce_check_cart_items',
    'motomarket_validate_cart_store_assignments',
    20
);

/**
 * Validate store assignments again during classic checkout submission.
 *
 * @param array    $data   Posted checkout data.
 * @param WP_Error $errors Checkout validation errors.
 */
function motomarket_validate_checkout_store_assignments( $data, $errors ) {
    if (
        motomarket_cart_has_valid_store_assignments()
        || ! is_wp_error( $errors )
    ) {
        return;
    }

    $errors->add(
        'motomarket_invalid_store_assignment',
        motomarket_invalid_cart_store_message()
    );
}
add_action(
    'woocommerce_after_checkout_validation',
    'motomarket_validate_checkout_store_assignments',
    20,
    2
);

/**
 * Split WooCommerce shipping packages by MotoMarket store.
 *
 * Each store receives a stable package key so WooCommerce can retain
 * its selected shipping method independently in the customer session.
 *
 * @param array $packages Original WooCommerce shipping packages.
 * @return array
 */
function motomarket_split_shipping_packages_by_store( $packages ) {
    if (
        ! is_array( $packages )
        || empty( $packages )
        || ! function_exists( 'WC' )
        || ! WC()
        || ! WC()->cart
    ) {
        return $packages;
    }

    // Keep the original package structure if the cart contains invalid items.
    if ( ! motomarket_cart_has_valid_store_assignments() ) {
        return $packages;
    }

    $split_packages = array();

    foreach ( $packages as $package_key => $package ) {
        if (
            ! is_array( $package )
            || empty( $package['contents'] )
            || ! is_array( $package['contents'] )
        ) {
            $split_packages[ $package_key ] = $package;
            continue;
        }

        $store_groups = array();

        foreach ( $package['contents'] as $cart_item_key => $cart_item ) {
            $product_id = isset( $cart_item['product_id'] )
                ? absint( $cart_item['product_id'] )
                : 0;

            $store_id = $product_id
                ? absint( get_post_meta( $product_id, '_motomarket_shop_id', true ) )
                : 0;

            if (
                ! $product_id
                || ! $store_id
                || 'motomarket_shop' !== get_post_type( $store_id )
            ) {
                // Fail safely: do not silently omit an item from shipping.
                return $packages;
            }

            $store_groups[ $store_id ][ $cart_item_key ] = $cart_item;
        }

        $source_key = sanitize_key( (string) $package_key );

        if ( '' === $source_key ) {
            $source_key = 'default';
        }

        foreach ( $store_groups as $store_id => $store_items ) {
            $new_package_key = 'motomarket_package_' . $source_key . '_store_' . absint( $store_id );

            $store_package = $package;
            $store_package['contents'] = $store_items;
            $store_package['contents_cost'] = array_sum(
                wp_list_pluck( $store_items, 'line_total' )
            );

            // Stable package identity for session selection and rate caching.
            $store_package['package_id'] = $new_package_key;

            $split_packages[ $new_package_key ] = $store_package;
        }
    }

    return ! empty( $split_packages ) ? $split_packages : $packages;
}
add_filter(
    'woocommerce_cart_shipping_packages',
    'motomarket_split_shipping_packages_by_store',
    20,
    1
);

/**
 * Attach the owning MotoMarket store ID to each shipping order item.
 *
 * The store is derived from the actual contents of the package.
 * Ambiguous or invalid packages are deliberately left unassigned.
 *
 * @param WC_Order_Item_Shipping $item        Shipping order item.
 * @param string                 $package_key Package key.
 * @param array                  $package     Shipping package.
 * @param WC_Order               $order       Order being created.
 */
function motomarket_assign_store_to_order_shipping_item( $item, $package_key, $package, $order ) {
    if (
        ! is_object( $item )
        || ! is_a( $item, 'WC_Order_Item_Shipping' )
        || empty( $package['contents'] )
        || ! is_array( $package['contents'] )
    ) {
        return;
    }

    $package_store_ids = array();

    foreach ( $package['contents'] as $cart_item ) {
        $product_id = isset( $cart_item['product_id'] )
            ? absint( $cart_item['product_id'] )
            : 0;

        $store_id = $product_id
            ? absint( get_post_meta( $product_id, '_motomarket_shop_id', true ) )
            : 0;

        if (
            ! $product_id
            || ! $store_id
            || 'motomarket_shop' !== get_post_type( $store_id )
        ) {
            return;
        }

        $package_store_ids[ $store_id ] = $store_id;
    }

    if ( 1 !== count( $package_store_ids ) ) {
        return;
    }

    $store_id = absint( reset( $package_store_ids ) );

    $item->add_meta_data(
        '_motomarket_shop_id',
        $store_id,
        true
    );
}
add_action(
    'woocommerce_checkout_create_order_shipping_item',
    'motomarket_assign_store_to_order_shipping_item',
    20,
    4
);


/**
 * Enable meta capability mapping for WooCommerce product variations.
 */
function motomarket_enable_variation_map_meta_cap( $args ) {
    $args['map_meta_cap'] = true;
    return $args;
}
add_filter(
    'woocommerce_register_post_type_product_variation',
    'motomarket_enable_variation_map_meta_cap',
    10,
    1
);

/**
 * Register the restricted MotoMarket vendor role.
 */
function motomarket_register_vendor_role() {
    if ( ! get_role( 'motomarket_vendor' ) ) {
        add_role(
            'motomarket_vendor',
            'فروشنده موتومارکت',
            array(
                'read' => true,
            )
        );
    }
}
add_action( 'init', 'motomarket_register_vendor_role', 20 );

/**
 * MotoMarket: Admin-only store ownership management.
 */

/**
 * Add the store owner metabox.
 */
function motomarket_add_store_owner_metabox() {
    add_meta_box(
        'motomarket_store_owner',
        'مالک فروشگاه',
        'motomarket_render_store_owner_metabox',
        'motomarket_shop',
        'side',
        'high'
    );
}
add_action( 'add_meta_boxes_motomarket_shop', 'motomarket_add_store_owner_metabox' );

/**
 * Render the store owner selector.
 */
function motomarket_render_store_owner_metabox( $post ) {
    if ( ! current_user_can( 'manage_options' ) ) {
        echo '<p>تعیین مالک فروشگاه فقط توسط مدیر اصلی امکان‌پذیر است.</p>';
        return;
    }

    wp_nonce_field( 'motomarket_save_store_owner', 'motomarket_store_owner_nonce' );

    $owner_id = absint( get_post_meta( $post->ID, '_motomarket_owner_user_id', true ) );

    $vendors = get_users(
        array(
            'role'    => 'motomarket_vendor',
            'orderby' => 'display_name',
            'order'   => 'ASC',
            'fields'  => array( 'ID', 'display_name', 'user_email' ),
        )
    );

    echo '<label for="motomarket_owner_user_id">انتخاب حساب فروشنده:</label>';
    echo '<select name="motomarket_owner_user_id" id="motomarket_owner_user_id" style="width:100%;margin-top:8px;">';
    echo '<option value="0">بدون مالک</option>';

    foreach ( $vendors as $vendor ) {
        printf(
            '<option value="%1$d" %2$s>%3$s — %4$s</option>',
            absint( $vendor->ID ),
            selected( $owner_id, $vendor->ID, false ),
            esc_html( $vendor->display_name ),
            esc_html( $vendor->user_email )
        );
    }

    echo '</select>';

    if ( empty( $vendors ) ) {
        echo '<p>هنوز حسابی با نقش فروشنده موتومارکت ساخته نشده است.</p>';
    }
}

/**
 * Save store ownership only when authorized by the main administrator.
 */
function motomarket_save_store_owner( $post_id ) {
    if (
        ! isset( $_POST['motomarket_store_owner_nonce'] )
        || ! wp_verify_nonce(
            sanitize_text_field( wp_unslash( $_POST['motomarket_store_owner_nonce'] ) ),
            'motomarket_save_store_owner'
        )
    ) {
        return;
    }

    if (
        defined( 'DOING_AUTOSAVE' )
        && DOING_AUTOSAVE
    ) {
        return;
    }

    if ( wp_is_post_revision( $post_id ) ) {
        return;
    }

    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    if ( ! current_user_can( 'edit_post', $post_id ) ) {
        return;
    }

    if ( ! isset( $_POST['motomarket_owner_user_id'] ) ) {
        return;
    }

    $owner_id = absint( wp_unslash( $_POST['motomarket_owner_user_id'] ) );

    if ( 0 === $owner_id ) {
        delete_post_meta( $post_id, '_motomarket_owner_user_id' );
        return;
    }

    $owner = get_userdata( $owner_id );

    if (
        ! $owner
        || ! in_array( 'motomarket_vendor', (array) $owner->roles, true )
    ) {
        return;
    }

    $other_store_ids = array_diff(
        // Every store counts here, published or not (decision D6 note).
        motomarket_get_vendor_store_ids( $owner_id, true ),
        array( absint( $post_id ) )
    );

    if ( ! empty( $other_store_ids ) ) {
        set_transient(
            'motomarket_duplicate_store_owner_error_' . get_current_user_id(),
            1,
            120
        );
        return;
    }

    update_post_meta( $post_id, '_motomarket_owner_user_id', $owner_id );
}
add_action( 'save_post_motomarket_shop', 'motomarket_save_store_owner', 10, 1 );

/**
 * Explain why a second store assignment was rejected.
 */
function motomarket_show_duplicate_store_owner_error_notice() {
    $user_id = get_current_user_id();

    if ( ! $user_id ) {
        return;
    }

    $transient_key = 'motomarket_duplicate_store_owner_error_' . $user_id;

    if ( ! get_transient( $transient_key ) ) {
        return;
    }

    delete_transient( $transient_key );

    echo '<div class="notice notice-error is-dismissible"><p>';
    echo esc_html( 'این فروشنده از قبل یک فروشگاه دارد؛ امکان اختصاص فروشگاه دوم به او وجود ندارد.' );
    echo '</p></div>';
}
add_action( 'admin_notices', 'motomarket_show_duplicate_store_owner_error_notice' );

/**
 * MotoMarket: Restrict vendor product access to their own stores.
 */

/**
 * Get the store IDs a vendor owns.
 *
 * Decision D6 (2026-12-19): only a published store is a valid store. Every
 * permission check therefore counts published stores only (the default). The
 * duplicate-owner check in motomarket_save_store_owner() passes true, so a
 * vendor can never be given a second store through a draft or pending store.
 *
 * @param int  $user_id             Vendor user ID.
 * @param bool $include_unpublished Also return draft, pending and private stores.
 * @return int[]
 */
function motomarket_get_vendor_store_ids( $user_id, $include_unpublished = false ) {
    $stores = get_posts(
        array(
            'post_type'      => 'motomarket_shop',
            'post_status'    => $include_unpublished ? 'any' : 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_key'       => '_motomarket_owner_user_id',
            'meta_value'     => absint( $user_id ),
        )
    );

    return array_map( 'absint', $stores );
}

/**
 * Add only the minimum capabilities needed to access product management.
 */
function motomarket_add_vendor_product_caps() {
    $role = get_role( 'motomarket_vendor' );

    if ( ! $role ) {
        return;
    }

    $role->add_cap( 'edit_products' );
    $role->add_cap( 'publish_products' );
    $role->add_cap( 'assign_product_terms' );
    $role->add_cap( 'upload_files' );
    $role->add_cap( 'motomarket_manage_own_products' );
    $role->add_cap( 'motomarket_delete_own_products' );
    $role->add_cap( 'motomarket_manage_own_orders' );
}
add_action( 'init', 'motomarket_add_vendor_product_caps', 30 );

/**
 * The single ownership rule for vendors (audit finding L3, 2026-12-19).
 *
 * A vendor owns a product, or a variation through its parent product, when:
 * - the product's _motomarket_shop_id points to a published motomarket_shop;
 * - that store's _motomarket_owner_user_id is the vendor; and
 * - the store is the vendor's one and only valid (published) store
 *   (single-store policy, master document section 6.1, unchanged).
 * post_author is not part of the rule: ownership follows the store, as the
 * master document already describes for wp-admin. Used by map_meta_cap
 * (wp-admin and AJAX), the REST preflight and the REST read permission.
 *
 * @param int $product_id Product or variation ID.
 * @param int $user_id    Vendor user ID.
 * @return bool
 */
function motomarket_vendor_owns_product( $product_id, $user_id ) {
    $post = get_post( absint( $product_id ) );

    if ( $post && 'product_variation' === $post->post_type ) {
        $post = get_post( absint( $post->post_parent ) );
    }

    if ( ! $post || 'product' !== $post->post_type ) {
        return false;
    }

    $store_id = absint( get_post_meta( $post->ID, '_motomarket_shop_id', true ) );

    if (
        ! $store_id
        || 'motomarket_shop' !== get_post_type( $store_id )
        || 'publish' !== get_post_status( $store_id )
        || absint( get_post_meta( $store_id, '_motomarket_owner_user_id', true ) ) !== absint( $user_id )
    ) {
        return false;
    }

    $vendor_store_ids = motomarket_get_vendor_store_ids( $user_id );

    return 1 === count( $vendor_store_ids ) && absint( $vendor_store_ids[0] ) === $store_id;
}

/**
 * Enforce store ownership for product editing and deletion.
 */
function motomarket_map_vendor_product_caps( $caps, $cap, $user_id, $args ) {
    if ( ! in_array( $cap, array( 'edit_post', 'delete_post' ), true ) ) {
        return $caps;
    }

    if ( empty( $args[0] ) ) {
        return $caps;
    }

    $post = get_post( absint( $args[0] ) );

    if (
        ! $post
        || ! in_array( $post->post_type, array( 'product', 'product_variation' ), true )
    ) {
        return $caps;
    }

    $user = get_userdata( $user_id );

    if (
        ! $user
        || ! in_array( 'motomarket_vendor', (array) $user->roles, true )
    ) {
        return $caps;
    }

    // Preserve the initial product auto-draft exception: a new product has no
    // store yet. Variations without a parent store are never allowed.
    if (
        'product' === $post->post_type
        && 'edit_post' === $cap
        && 'auto-draft' === $post->post_status
        && ! absint( get_post_meta( $post->ID, '_motomarket_shop_id', true ) )
        && absint( $post->post_author ) === absint( $user_id )
    ) {
        return array( 'motomarket_manage_own_products' );
    }

    // L3: one ownership model for wp-admin, REST and AJAX.
    if ( ! motomarket_vendor_owns_product( $post->ID, $user_id ) ) {
        return array( 'do_not_allow' );
    }

    if ( 'edit_post' === $cap ) {
        return array( 'motomarket_manage_own_products' );
    }

    if ( 'delete_post' === $cap ) {
        return array( 'motomarket_delete_own_products' );
    }

    return $caps;
}
add_filter( 'map_meta_cap', 'motomarket_map_vendor_product_caps', 10, 4 );

/**
 * Restrict the vendor's WordPress product list to their own stores.
 */
function motomarket_filter_vendor_product_admin_list( $query ) {
    if (
        ! is_admin()
        || ! $query->is_main_query()
        || 'product' !== $query->get( 'post_type' )
    ) {
        return;
    }

    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return;
    }

    $store_ids = motomarket_get_vendor_store_ids( $user->ID );

    if ( empty( $store_ids ) ) {
        $query->set( 'post__in', array( 0 ) );
        return;
    }

    $store_conditions = array( 'relation' => 'OR' );

    foreach ( $store_ids as $store_id ) {
        $store_conditions[] = array(
            'key'     => '_motomarket_shop_id',
            'value'   => $store_id,
            'compare' => '=',
            'type'    => 'NUMERIC',
        );
    }

    $query->set( 'meta_query', $store_conditions );
}
add_action( 'pre_get_posts', 'motomarket_filter_vendor_product_admin_list' );


/*
 * Decision D4 (2026-12-19): vendors may move their products to the Trash and
 * restore them, but never delete a product permanently. Variations are not
 * covered: WooCommerce has no Trash for variations and removes them for good
 * by design (variation editor, REST), so blocking that would break editing.
 */

/**
 * Whether the current user is a MotoMarket vendor.
 */
function motomarket_current_user_is_vendor() {
    $user = wp_get_current_user();

    return $user->exists() && in_array( 'motomarket_vendor', (array) $user->roles, true );
}

/**
 * Last line of defence: wp_delete_post() refuses to delete a product while a
 * vendor is the current user, whatever path called it (wp-admin, REST, AJAX,
 * WP Abilities). Scheduled clean-ups run without a user and are not affected.
 */
function motomarket_refuse_vendor_permanent_product_delete( $delete, $post, $force_delete ) {
    if (
        null === $delete
        && $post instanceof WP_Post
        && 'product' === $post->post_type
        && motomarket_current_user_is_vendor()
    ) {
        return false;
    }

    return $delete;
}
add_filter( 'pre_delete_post', 'motomarket_refuse_vendor_permanent_product_delete', 10, 3 );

/**
 * Give vendors a clear answer in wp-admin instead of a generic error:
 * post.php?action=delete and edit.php bulk "Delete permanently" / "Empty Trash".
 */
function motomarket_preflight_vendor_permanent_delete() {
    if ( ! motomarket_current_user_is_vendor() ) {
        return;
    }

    global $pagenow;

    $action  = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
    $action2 = isset( $_REQUEST['action2'] ) && is_string( $_REQUEST['action2'] ) ? sanitize_key( wp_unslash( $_REQUEST['action2'] ) ) : '';
    $refuse  = false;

    if ( 'post.php' === $pagenow && 'delete' === $action ) {
        $post_id = isset( $_REQUEST['post'] ) && is_scalar( $_REQUEST['post'] ) ? absint( $_REQUEST['post'] ) : 0;
        $refuse  = 'product' === get_post_type( $post_id );
    }

    if (
        'edit.php' === $pagenow
        && isset( $_REQUEST['post_type'] ) && 'product' === $_REQUEST['post_type']
        && ( isset( $_REQUEST['delete_all'] ) || isset( $_REQUEST['delete_all2'] ) || 'delete' === $action || 'delete' === $action2 )
    ) {
        $refuse = true;
    }

    if ( $refuse ) {
        wp_die(
            esc_html( 'حذف دائمی محصول برای فروشنده مجاز نیست. محصول را به زباله‌دان منتقل کنید؛ حذف نهایی با مدیر سایت است.' ),
            esc_html( 'عدم دسترسی' ),
            array( 'response' => 403 )
        );
    }
}
add_action( 'admin_init', 'motomarket_preflight_vendor_permanent_delete', 0 );

/**
 * Hide "Delete Permanently" links and the bulk action from vendors.
 */
function motomarket_hide_vendor_permanent_delete_row_action( $actions, $post ) {
    if ( $post instanceof WP_Post && 'product' === $post->post_type && motomarket_current_user_is_vendor() ) {
        unset( $actions['delete'] );
    }

    return $actions;
}
add_filter( 'post_row_actions', 'motomarket_hide_vendor_permanent_delete_row_action', 20, 2 );

function motomarket_hide_vendor_permanent_delete_bulk_action( $actions ) {
    if ( motomarket_current_user_is_vendor() ) {
        unset( $actions['delete'] );
    }

    return $actions;
}
add_filter( 'bulk_actions-edit-product', 'motomarket_hide_vendor_permanent_delete_bulk_action', 20 );


/*
 * Security review 2026-12-19: paths that changed data without passing the
 * ownership and publishing rules. Each was reproduced over real HTTP first.
 */

/**
 * A vendor can never move a product or variation to another parent (or turn
 * it into another post type). Quick Edit, bulk edit and post.php accepted a
 * post_parent, so a vendor's variation could be hung under another vendor's
 * product and sold under that store.
 */
function motomarket_keep_vendor_product_parent( $data, $postarr, $unsanitized_postarr = array(), $update = false ) {
    if (
        empty( $postarr['ID'] )
        || ! in_array( $data['post_type'], array( 'product', 'product_variation' ), true )
        || ! motomarket_current_user_is_vendor()
    ) {
        return $data;
    }

    $stored = get_post( absint( $postarr['ID'] ) );

    if ( $stored && in_array( $stored->post_type, array( 'product', 'product_variation' ), true ) ) {
        $data['post_parent'] = (int) $stored->post_parent;
        $data['post_type']   = $stored->post_type;
    }

    return $data;
}
add_filter( 'wp_insert_post_data', 'motomarket_keep_vendor_product_parent', 99, 4 );

/**
 * Vendors use existing global terms only: no new product categories, tags or
 * attribute values (pa_*), whatever the path (REST /wp/v2/product_tag, Quick
 * Edit or post.php tax_input, ...). Assigning existing terms still works.
 */
function motomarket_refuse_vendor_global_term_creation( $term, $taxonomy, $args = array() ) {
    if (
        ! is_wp_error( $term )
        && ( in_array( $taxonomy, array( 'product_cat', 'product_tag' ), true ) || 0 === strpos( (string) $taxonomy, 'pa_' ) )
        && motomarket_current_user_is_vendor()
    ) {
        return new WP_Error(
            'motomarket_vendor_term_denied',
            'فروشنده فقط می‌تواند از دسته‌ها، برچسب‌ها و مقدارهای ویژگی موجود استفاده کند؛ ساختن مورد جدید با مدیر سایت است.',
            array( 'status' => 403 )
        );
    }

    return $term;
}
add_filter( 'pre_insert_term', 'motomarket_refuse_vendor_global_term_creation', 10, 3 );

/**
 * WooCommerce AJAX actions that only check edit_products: "featured" toggling
 * must respect product ownership; global term ordering is not a vendor task.
 */
function motomarket_preflight_vendor_wc_ajax_actions() {
    if ( ! wp_doing_ajax() || ! motomarket_current_user_is_vendor() || ! isset( $_REQUEST['action'] ) || ! is_string( $_REQUEST['action'] ) ) {
        return;
    }

    $action = sanitize_key( wp_unslash( $_REQUEST['action'] ) );

    // D18: featuring products is for administrators only (own products included).
    if ( 'woocommerce_feature_product' === $action ) {
        wp_die( esc_html( 'ویژه کردن محصول فقط در اختیار مدیر سایت است.' ), '', array( 'response' => 403 ) );
    }

    if ( 'woocommerce_term_ordering' === $action ) {
        wp_die( esc_html( 'ترتیب دسته‌ها و ویژگی‌های سراسری فقط توسط مدیر سایت تغییر می‌کند.' ), '', array( 'response' => 403 ) );
    }
}
add_action( 'admin_init', 'motomarket_preflight_vendor_wc_ajax_actions', 0 );

/**
 * D18 (decision 2026-12-19): only administrators feature products. Whatever
 * the path (product screen checkbox, Quick Edit, Bulk Edit, REST, CSV, AJAX),
 * a product saved while a vendor is the current user keeps the featured flag
 * it had in the database (new products: not featured).
 */
function motomarket_keep_vendor_product_featured_flag( $product ) {
    if (
        ! $product instanceof WC_Product
        || $product instanceof WC_Product_Variation
        || ! motomarket_current_user_is_vendor()
    ) {
        return;
    }

    $stored = $product->get_id() ? has_term( 'featured', 'product_visibility', $product->get_id() ) : false;

    if ( (bool) $product->get_featured() !== (bool) $stored ) {
        $product->set_featured( (bool) $stored );
    }
}
add_action( 'woocommerce_before_product_object_save', 'motomarket_keep_vendor_product_featured_flag', 1 );

/**
 * D18 backstop at term level: product_visibility "featured" can also be set
 * through tax_input (Quick Edit, post.php). Undo such a change by a vendor.
 */
function motomarket_keep_vendor_featured_term( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
    static $busy = false;

    if ( $busy || 'product_visibility' !== $taxonomy || ! motomarket_current_user_is_vendor() ) {
        return;
    }

    $featured = get_term_by( 'slug', 'featured', 'product_visibility' );

    if ( ! $featured ) {
        return;
    }

    $had = in_array( (int) $featured->term_taxonomy_id, array_map( 'intval', (array) $old_tt_ids ), true );
    $has = in_array( (int) $featured->term_taxonomy_id, array_map( 'intval', (array) $tt_ids ), true );

    if ( $had === $has ) {
        return;
    }

    $busy = true;

    if ( $has ) {
        wp_remove_object_terms( $object_id, (int) $featured->term_id, 'product_visibility' );
    } else {
        wp_add_object_terms( $object_id, (int) $featured->term_id, 'product_visibility' );
    }

    $busy = false;
}
add_action( 'set_object_terms', 'motomarket_keep_vendor_featured_term', 10, 6 );

/**
 * Track WooCommerce product object saves, which already run
 * motomarket_validate_vendor_product_category_after_save().
 */
function motomarket_wc_product_save_started() {
    $GLOBALS['motomarket_wc_product_save_depth'] = ( isset( $GLOBALS['motomarket_wc_product_save_depth'] ) ? (int) $GLOBALS['motomarket_wc_product_save_depth'] : 0 ) + 1;
}
add_action( 'woocommerce_before_product_object_save', 'motomarket_wc_product_save_started', 0 );

function motomarket_wc_product_save_finished() {
    $GLOBALS['motomarket_wc_product_save_depth'] = max( 0, ( isset( $GLOBALS['motomarket_wc_product_save_depth'] ) ? (int) $GLOBALS['motomarket_wc_product_save_depth'] : 0 ) - 1 );
}
add_action( 'woocommerce_after_product_object_save', 'motomarket_wc_product_save_finished', PHP_INT_MAX );

/**
 * Why a vendor product may not stay published: 'store', 'category' or ''.
 *
 * @param int   $product_id   Product ID.
 * @param int   $vendor_id    Vendor responsible for the product.
 * @param int[] $category_ids Product category IDs.
 * @return string
 */
function motomarket_vendor_product_publish_problem( $product_id, $vendor_id, $category_ids ) {
    $vendor_store_ids  = motomarket_get_vendor_store_ids( $vendor_id );
    $assigned_store_id = absint( get_post_meta( $product_id, '_motomarket_shop_id', true ) );

    if (
        1 !== count( $vendor_store_ids )
        || $assigned_store_id !== absint( $vendor_store_ids[0] )
        || 'motomarket_shop' !== get_post_type( $assigned_store_id )
        || 'publish' !== get_post_status( $assigned_store_id )
        || absint( $vendor_id ) !== absint( get_post_meta( $assigned_store_id, '_motomarket_owner_user_id', true ) )
    ) {
        return 'store';
    }

    $allowed  = array_unique( array_map( 'absint', motomarket_vendor_allowed_product_category_ids() ) );
    $assigned = array_values( array_unique( array_filter( array_map( 'absint', (array) $category_ids ) ) ) );

    if ( empty( $assigned ) || empty( $allowed ) || array_diff( $assigned, $allowed ) ) {
        return 'category';
    }

    return '';
}

/**
 * The store and category rules also apply when a vendor product is published
 * outside a WooCommerce product save: /wp/v2/product, Quick Edit or post.php
 * without the WooCommerce nonce, bulk edit, restore from Trash.
 */
function motomarket_validate_vendor_product_outside_wc_save( $post_id, $post, $update, $post_before ) {
    static $busy = array();

    if (
        ! $post instanceof WP_Post
        || 'product' !== $post->post_type
        || 'publish' !== $post->post_status
        || ! empty( $GLOBALS['motomarket_wc_product_save_depth'] )
        || isset( $busy[ $post_id ] )
        || wp_is_post_revision( $post_id )
        || wp_is_post_autosave( $post_id )
    ) {
        return;
    }

    $author    = get_userdata( absint( $post->post_author ) );
    $vendor_id = 0;

    if ( $author && in_array( 'motomarket_vendor', (array) $author->roles, true ) ) {
        $vendor_id = $author->ID;
    } elseif ( motomarket_current_user_is_vendor() ) {
        $vendor_id = get_current_user_id();
    }

    if ( ! $vendor_id ) {
        return;
    }

    $problem = motomarket_vendor_product_publish_problem(
        $post_id,
        $vendor_id,
        wp_get_post_terms( $post_id, 'product_cat', array( 'fields' => 'ids' ) )
    );

    if ( '' === $problem ) {
        return;
    }

    $busy[ $post_id ] = true;
    wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ) );
    unset( $busy[ $post_id ] );

    set_transient( 'motomarket_vendor_' . $problem . '_error_' . $vendor_id, 1, 120 );
}
add_action( 'wp_after_insert_post', 'motomarket_validate_vendor_product_outside_wc_save', 20, 4 );

/**
 * Restrict products returned through the WooCommerce REST API.
 *
 * Vendors may only query products assigned to their single valid store
 * (L3: ownership follows the store, not post_author).
 */
function motomarket_filter_vendor_rest_products( $args, $request ) {
    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return $args;
    }

    $store_ids = motomarket_get_vendor_store_ids( $user->ID );

    if ( 1 !== count( $store_ids ) || empty( $store_ids[0] ) ) {
        $args['post__in'] = array( 0 );
        return $args;
    }

    // L3: the store scope below is the ownership rule; post_author is not.

    $is_vendor_sku_search = (
        $request instanceof WP_REST_Request
        && preg_match( '#^/wc/v[23]/products/?$#', motomarket_rest_normalized_route( $request ) )
        && '' !== (string) $request->get_param( 'sku' )
    );

    if ( $is_vendor_sku_search ) {
        // The posts_where filter checks product ownership directly and
        // variation ownership through its parent product.
        $args['motomarket_vendor_sku_scope'] = array(
            'store_id' => absint( $store_ids[0] ),
        );

        return $args;
    }

    $store_conditions = array(
        array(
            'key'     => '_motomarket_shop_id',
            'value'   => absint( $store_ids[0] ),
            'compare' => '=',
            'type'    => 'NUMERIC',
        ),
    );

    $args['meta_query'] = isset( $args['meta_query'] )
        ? array(
            'relation' => 'AND',
            $args['meta_query'],
            $store_conditions,
        )
        : $store_conditions;

    return $args;
}

/**
 * Allow the internal vendor SKU scope argument through WooCommerce REST queries.
 */
function motomarket_allow_vendor_sku_scope_query_var( $query_vars ) {
    $query_vars[] = 'motomarket_vendor_sku_scope';

    return array_values( array_unique( $query_vars ) );
}
add_filter( 'woocommerce_rest_query_vars', 'motomarket_allow_vendor_sku_scope_query_var' );

/**
 * Restrict vendor SKU searches to owned products and their variations.
 *
 * Product ownership is checked on the product itself and variation
 * ownership through its parent product (L3: store-based, not post_author).
 */
function motomarket_filter_vendor_sku_scope_posts_where( $where, $query ) {
    $scope = $query->get( 'motomarket_vendor_sku_scope' );

    if ( ! is_array( $scope ) ) {
        return $where;
    }

    $store_id = isset( $scope['store_id'] ) ? absint( $scope['store_id'] ) : 0;

    if ( ! $store_id ) {
        return $where . ' AND 1 = 0';
    }

    global $wpdb;

    $where .= $wpdb->prepare(
        " AND (
            (
                {$wpdb->posts}.post_type = %s
                AND EXISTS (
                    SELECT 1
                    FROM {$wpdb->postmeta} AS motomarket_product_store
                    WHERE motomarket_product_store.post_id = {$wpdb->posts}.ID
                      AND motomarket_product_store.meta_key = %s
                      AND motomarket_product_store.meta_value = %s
                )
            )
            OR
            (
                {$wpdb->posts}.post_type = %s
                AND EXISTS (
                    SELECT 1
                    FROM {$wpdb->posts} AS motomarket_parent
                    INNER JOIN {$wpdb->postmeta} AS motomarket_parent_store
                        ON motomarket_parent_store.post_id = motomarket_parent.ID
                    WHERE motomarket_parent.ID = {$wpdb->posts}.post_parent
                      AND motomarket_parent.post_type = %s
                      AND motomarket_parent_store.meta_key = %s
                      AND motomarket_parent_store.meta_value = %s
                )
            )
        )",
        'product',
        '_motomarket_shop_id',
        (string) $store_id,
        'product_variation',
        'product',
        '_motomarket_shop_id',
        (string) $store_id
    );

    return $where;
}
add_filter( 'posts_where', 'motomarket_filter_vendor_sku_scope_posts_where', 10, 2 );

// WordPress REST API product queries.
add_filter( 'rest_product_query', 'motomarket_filter_vendor_rest_products', 10, 2 );

// WooCommerce REST API V1 product queries.
add_filter( 'woocommerce_rest_product_query', 'motomarket_filter_vendor_rest_products', 10, 2 );

// WooCommerce REST API V2 and V3 product object queries.
add_filter( 'woocommerce_rest_product_object_query', 'motomarket_filter_vendor_rest_products', 10, 2 );

/**
 * Scope WooCommerce REST product read permission to the vendor's own products.
 *
 * Collection permission (object ID 0) only confirms that the vendor owns
 * exactly one store. Individual product permission additionally verifies
 * both product authorship and store ownership.
 */
function motomarket_filter_vendor_rest_product_read_permission( $permission, $context, $object_id, $post_type ) {
    if (
        ! in_array( $post_type, array( 'product', 'product_variation' ), true )
        || 'read' !== $context
    ) {
        return $permission;
    }

    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return $permission;
    }

    $store_ids = motomarket_get_vendor_store_ids( $user->ID );

    if ( 1 !== count( $store_ids ) || empty( $store_ids[0] ) ) {
        return false;
    }

    // Collection-level check. Actual results are restricted by the query filters above.
    if ( empty( $object_id ) ) {
        return true;
    }

    $object = get_post( absint( $object_id ) );

    if ( ! $object || $post_type !== $object->post_type ) {
        return false;
    }

    // L3: the same store-based rule as wp-admin and the REST write preflight.
    return motomarket_vendor_owns_product( $object->ID, $user->ID );
}
add_filter(
    'woocommerce_rest_check_permissions',
    'motomarket_filter_vendor_rest_product_read_permission',
    10,
    4
);


/**
 * Return the product category IDs available to MotoMarket vendors.
 * Includes approved roots and all their descendants.
 */
function motomarket_vendor_allowed_product_category_ids() {
    $root_ids = array( 17, 18, 19, 20, 21, 22, 23, 24 );
    $allowed  = $root_ids;

    foreach ( $root_ids as $root_id ) {
        $children = get_term_children( $root_id, 'product_cat' );

        if ( ! is_wp_error( $children ) ) {
            $allowed = array_merge( $allowed, array_map( 'absint', $children ) );
        }
    }

    return array_values( array_unique( array_filter( array_map( 'absint', $allowed ) ) ) );
}

/**
 * Allow vendors to read approved product categories and registered global
 * attribute taxonomies without granting term-management capabilities.
 */
function motomarket_vendor_readonly_term_permissions( $permission, $context, $object_id, $taxonomy ) {
    $user = wp_get_current_user();

    if (
        ! in_array( 'motomarket_vendor', (array) $user->roles, true )
        || 'read' !== $context
    ) {
        return $permission;
    }

    $store_ids = motomarket_get_vendor_store_ids( $user->ID );

    if ( 1 !== count( $store_ids ) || empty( $store_ids[0] ) ) {
        return false;
    }

    if ( 'attributes' === $taxonomy ) {
        return true;
    }

    if ( 'product_cat' === $taxonomy ) {
        if ( empty( $object_id ) ) {
            return true;
        }

        $term = get_term( absint( $object_id ), 'product_cat' );

        return (
            $term
            && ! is_wp_error( $term )
            && in_array(
                absint( $term->term_id ),
                motomarket_vendor_allowed_product_category_ids(),
                true
            )
        );
    }

    if ( 0 === strpos( $taxonomy, 'pa_' ) ) {
        foreach ( (array) wc_get_attribute_taxonomies() as $attribute ) {
            if ( $taxonomy === wc_attribute_taxonomy_name( $attribute->attribute_name ) ) {
                return true;
            }
        }
    }

    return $permission;
}
add_filter(
    'woocommerce_rest_check_permissions',
    'motomarket_vendor_readonly_term_permissions',
    20,
    4
);

/**
 * Limit vendor REST category collections to the approved category tree.
 */
function motomarket_filter_vendor_rest_product_categories( $args, $request ) {
    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return $args;
    }

    $allowed_ids = motomarket_vendor_allowed_product_category_ids();

    if ( isset( $args['include'] ) && ! empty( $args['include'] ) ) {
        $allowed_ids = array_values(
            array_intersect(
                $allowed_ids,
                array_map( 'absint', (array) $args['include'] )
            )
        );
    }

    $args['include'] = $allowed_ids ? $allowed_ids : array( 0 );

    return $args;
}
add_filter(
    'woocommerce_rest_product_cat_query',
    'motomarket_filter_vendor_rest_product_categories',
    10,
    2
);

/**
 * For vendor term REST requests scoped to a product, require that product
 * to belong to the current vendor and their single owned store.
 */
function motomarket_vendor_rest_term_product_scope( $response, $handler, $request ) {
    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return $response;
    }

    if ( 'GET' !== $request->get_method() ) {
        return $response;
    }

    $route = motomarket_rest_normalized_route( $request );

    if (
        ! preg_match(
            '#^/wc/v[123]/products/(?:categories(?:/\d+)?|attributes(?:/\d+)?(?:/terms(?:/\d+)?)?)$#',
            $route
        )
        || ! $request->get_param( 'product' )
    ) {
        return $response;
    }

    $product_id = absint( $request->get_param( 'product' ) );

    // L3: the same store-based ownership rule as every other vendor path.
    if ( ! motomarket_rest_vendor_owns_product( $product_id, $user->ID ) ) {
        return new WP_Error(
            'motomarket_vendor_product_scope_denied',
            'دسترسی به اطلاعات termهای این محصول مجاز نیست.',
            array( 'status' => 403 )
        );
    }

    return $response;
}
add_filter(
    'rest_request_before_callbacks',
    'motomarket_vendor_rest_term_product_scope',
    10,
    3
);


/**
 * Allow MotoMarket vendors to enter wp-admin without granting broad capabilities.
 */
function motomarket_allow_vendor_admin_access( $prevent_access ) {
    $user = wp_get_current_user();

    if ( in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return false;
    }

    return $prevent_access;
}
add_filter( 'woocommerce_prevent_admin_access', 'motomarket_allow_vendor_admin_access', 10, 1 );




/**
 * Validate a vendor's permission to write the product-store metadata.
 */
function motomarket_vendor_can_write_product_store_meta( $product_id, $store_id ) {
    $user = wp_get_current_user();

    if (
        ! $user->exists()
        || ! in_array( 'motomarket_vendor', (array) $user->roles, true )
        || ! is_scalar( $store_id )
        || '' === trim( (string) $store_id )
    ) {
        return false;
    }

    $product = get_post( absint( $product_id ) );

    if (
        ! $product
        || 'product' !== $product->post_type
        || absint( $product->post_author ) !== absint( $user->ID )
    ) {
        return false;
    }

    $store_ids = motomarket_get_vendor_store_ids( $user->ID );

    return (
        1 === count( $store_ids )
        && absint( $store_ids[0] ) > 0
        && absint( $store_id ) === absint( $store_ids[0] )
    );
}

/**
 * Protect product-store metadata when vendors add it.
 */
function motomarket_guard_add_product_store_meta( $check, $object_id, $meta_key, $meta_value, $unique ) {
    if ( '_motomarket_shop_id' !== $meta_key ) {
        return $check;
    }

    if ( current_user_can( 'manage_options' ) ) {
        return $check;
    }

    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return $check;
    }

    if ( ! motomarket_vendor_can_write_product_store_meta( $object_id, $meta_value ) ) {
        return false;
    }

    // Prevent WooCommerce from adding a duplicate after automatic assignment.
    if ( metadata_exists( 'post', $object_id, '_motomarket_shop_id' ) ) {
        return false;
    }

    return $check;
}

/**
 * Protect product-store metadata when vendors update it by key.
 */
function motomarket_guard_update_product_store_meta( $check, $object_id, $meta_key, $meta_value, $prev_value ) {
    if ( '_motomarket_shop_id' !== $meta_key ) {
        return $check;
    }

    if ( current_user_can( 'manage_options' ) ) {
        return $check;
    }

    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return $check;
    }

    return motomarket_vendor_can_write_product_store_meta( $object_id, $meta_value )
        ? $check
        : false;
}

/**
 * Prevent vendors from deleting the product-store assignment by key.
 */
function motomarket_guard_delete_product_store_meta( $delete, $object_id, $meta_key, $meta_value, $delete_all ) {
    if ( '_motomarket_shop_id' !== $meta_key ) {
        return $delete;
    }

    if ( current_user_can( 'manage_options' ) ) {
        return $delete;
    }

    $user = wp_get_current_user();

    if ( in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return false;
    }

    return $delete;
}

/**
 * Protect product-store metadata when WooCommerce updates metadata by ID.
 */
function motomarket_guard_update_product_store_meta_by_mid( $check, $meta_id, $meta_value, $meta_key ) {
    if ( current_user_can( 'manage_options' ) ) {
        return $check;
    }

    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return $check;
    }

    $meta = get_metadata_by_mid( 'post', $meta_id );

    if ( ! $meta ) {
        return $check;
    }

    $old_is_protected = '_motomarket_shop_id' === $meta->meta_key;
    $new_key = false === $meta_key ? $meta->meta_key : $meta_key;
    $new_is_protected = '_motomarket_shop_id' === $new_key;

    if ( ! $old_is_protected && ! $new_is_protected ) {
        return $check;
    }

    // Vendors must not rename an ordinary meta key to the protected store key.
    if ( ! $old_is_protected && $new_is_protected ) {
        return false;
    }

    // A vendor must not rename the protected key to bypass deletion protection.
    if ( $old_is_protected && ! $new_is_protected ) {
        return false;
    }

    return motomarket_vendor_can_write_product_store_meta( $meta->post_id, $meta_value )
        ? $check
        : false;
}

/**
 * Prevent vendors from deleting protected metadata by metadata ID.
 */
function motomarket_guard_delete_product_store_meta_by_mid( $delete, $meta_id ) {
    if ( current_user_can( 'manage_options' ) ) {
        return $delete;
    }

    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return $delete;
    }

    $meta = get_metadata_by_mid( 'post', $meta_id );

    if ( $meta && '_motomarket_shop_id' === $meta->meta_key ) {
        return false;
    }

    return $delete;
}

add_filter( 'add_post_metadata', 'motomarket_guard_add_product_store_meta', 10, 5 );
add_filter( 'update_post_metadata', 'motomarket_guard_update_product_store_meta', 10, 5 );
add_filter( 'delete_post_metadata', 'motomarket_guard_delete_product_store_meta', 10, 5 );
add_filter( 'update_post_metadata_by_mid', 'motomarket_guard_update_product_store_meta_by_mid', 10, 4 );
add_filter( 'delete_post_metadata_by_mid', 'motomarket_guard_delete_product_store_meta_by_mid', 10, 2 );

/**
 * Automatically assign a new vendor product to their only owned store.
 * Existing store assignments are never overwritten.
 */
function motomarket_assign_vendor_store_after_product_insert( $post_id, $post, $update, $post_before ) {
    if ( ! $post || 'product' !== $post->post_type ) {
        return;
    }

    if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
        return;
    }

    $user = wp_get_current_user();

    if (
        ! $user->exists()
        || ! in_array( 'motomarket_vendor', (array) $user->roles, true )
        || absint( $post->post_author ) !== absint( $user->ID )
    ) {
        return;
    }

    // Never overwrite an existing store assignment.
    $existing_store_id = absint(
        get_post_meta( $post_id, '_motomarket_shop_id', true )
    );

    if ( $existing_store_id ) {
        return;
    }

    $store_ids = motomarket_get_vendor_store_ids( $user->ID );

    // Do not guess if the vendor owns zero or multiple stores.
    if ( 1 !== count( $store_ids ) ) {
        return;
    }

    update_post_meta(
        $post_id,
        '_motomarket_shop_id',
        absint( $store_ids[0] )
    );
}
add_action( 'wp_after_insert_post', 'motomarket_assign_vendor_store_after_product_insert', 10, 4 );


/**
 * Require a valid MotoMarket main category (or its child category)
 * before a vendor product can remain published.
 */
function motomarket_validate_vendor_product_category_after_save( $product, $data_store ) {
    static $processing = array();

    if ( ! $product instanceof WC_Product ) {
        return;
    }

    // Category validation applies to the parent product, never its variations.
    if ( $product instanceof WC_Product_Variation ) {
        return;
    }

    $product_id = absint( $product->get_id() );

    if ( ! $product_id || isset( $processing[ $product_id ] ) ) {
        return;
    }

    $author_id = absint( get_post_field( 'post_author', $product_id ) );
    $author    = get_userdata( $author_id );

    if (
        ! $author
        || ! in_array( 'motomarket_vendor', (array) $author->roles, true )
        || 'publish' !== $product->get_status()
    ) {
        return;
    }

    $vendor_store_ids = motomarket_get_vendor_store_ids( $author_id );
    $assigned_store_id = absint(
        get_post_meta( $product_id, '_motomarket_shop_id', true )
    );

    $has_valid_store = (
        1 === count( $vendor_store_ids )
        && $assigned_store_id === absint( $vendor_store_ids[0] )
        && 'motomarket_shop' === get_post_type( $assigned_store_id )
        && 'publish' === get_post_status( $assigned_store_id )
        && $author_id === absint(
            get_post_meta( $assigned_store_id, '_motomarket_owner_user_id', true )
        )
    );

    if ( ! $has_valid_store ) {
        $processing[ $product_id ] = true;

        $product->set_status( 'draft' );
        $product->save();

        unset( $processing[ $product_id ] );

        set_transient(
            'motomarket_vendor_store_error_' . $author_id,
            1,
            120
        );

        return;
    }

    $allowed_categories = function_exists( 'motomarket_vendor_allowed_product_category_ids' )
        ? array_unique( array_map( 'absint', motomarket_vendor_allowed_product_category_ids() ) )
        : array();

    $assigned_categories = array_values(
        array_unique(
            array_filter(
                array_map( 'absint', $product->get_category_ids() )
            )
        )
    );

    $has_valid_category = (
        ! empty( $assigned_categories )
        && ! empty( $allowed_categories )
        && empty( array_diff( $assigned_categories, $allowed_categories ) )
    );

    if ( $has_valid_category ) {
        return;
    }

    $processing[ $product_id ] = true;

    $product->set_status( 'draft' );
    $product->save();

    unset( $processing[ $product_id ] );

    set_transient(
        'motomarket_vendor_category_error_' . get_current_user_id(),
        1,
        120
    );
}
add_action(
    'woocommerce_after_product_object_save',
    'motomarket_validate_vendor_product_category_after_save',
    20,
    2
);


/**
 * Explain why a vendor product was returned to draft.
 */
function motomarket_show_vendor_category_error_notice() {
    $user_id = get_current_user_id();

    if ( ! $user_id ) {
        return;
    }

    $transient_key = 'motomarket_vendor_category_error_' . $user_id;

    if ( ! get_transient( $transient_key ) ) {
        return;
    }

    delete_transient( $transient_key );

    echo '<div class="notice notice-error is-dismissible"><p>';
    echo esc_html( 'محصول منتشر نشد؛ ابتدا یکی از ۸ دسته‌بندی اصلی فروشگاه یا زیر‌دسته‌های معتبر آن را انتخاب کنید. محصول به‌صورت پیش‌نویس ذخیره شد.' );
    echo '</p></div>';
}
add_action( 'admin_notices', 'motomarket_show_vendor_category_error_notice' );

/**
 * Explain why a vendor product was returned to draft due to invalid store ownership.
 */
function motomarket_show_vendor_store_error_notice() {
    $user_id = get_current_user_id();

    if ( ! $user_id ) {
        return;
    }

    $transient_key = 'motomarket_vendor_store_error_' . $user_id;

    if ( ! get_transient( $transient_key ) ) {
        return;
    }

    delete_transient( $transient_key );

    echo '<div class="notice notice-error is-dismissible"><p>';
    echo esc_html( 'محصول منتشر نشد؛ حساب فروشنده باید دقیقاً یک فروشگاه منتشرشده و متعلق به خودش داشته باشد و محصول به همان فروشگاه متصل باشد. محصول به‌صورت پیش‌نویس ذخیره شد.' );
    echo '</p></div>';
}
add_action( 'admin_notices', 'motomarket_show_vendor_store_error_notice' );


/**
 * Restrict vendor media access to attachments uploaded by that vendor.
 * Administrators retain their normal unrestricted access.
 */
function motomarket_vendor_media_access( $caps, $cap, $user_id, $args ) {
    if ( ! in_array( $cap, array( 'edit_post', 'delete_post' ), true ) || empty( $args[0] ) ) {
        return $caps;
    }

    $post = get_post( absint( $args[0] ) );

    if ( ! $post || 'attachment' !== $post->post_type ) {
        return $caps;
    }

    $user = get_userdata( $user_id );

    if ( ! $user || ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return $caps;
    }

    if ( absint( $post->post_author ) !== absint( $user_id ) ) {
        return array( 'do_not_allow' );
    }

    return array( 'upload_files' );
}
add_filter( 'map_meta_cap', 'motomarket_vendor_media_access', 20, 4 );


/**
 * Show vendors only their own attachments in the media modal.
 */
function motomarket_filter_vendor_media_modal( $query ) {
    $user = wp_get_current_user();

    if ( in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        $query['author'] = absint( $user->ID );
    }

    return $query;
}
add_filter( 'ajax_query_attachments_args', 'motomarket_filter_vendor_media_modal' );


/**
 * Restrict the admin media list to the current vendor's own uploads.
 */
function motomarket_filter_vendor_media_admin_list( $query ) {
    if (
        ! is_admin()
        || ! $query->is_main_query()
        || 'attachment' !== $query->get( 'post_type' )
    ) {
        return;
    }

    $user = wp_get_current_user();

    if ( in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        $query->set( 'author', absint( $user->ID ) );
    }
}
add_action( 'pre_get_posts', 'motomarket_filter_vendor_media_admin_list', 20 );


/**
 * Restrict the REST media collection to the current vendor's own uploads.
 */
function motomarket_filter_vendor_rest_media_query( $args, $request ) {
    $user = wp_get_current_user();

    if ( in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        $args['author'] = absint( $user->ID );
    }

    return $args;
}
add_filter( 'rest_attachment_query', 'motomarket_filter_vendor_rest_media_query', 20, 2 );


/**
 * MotoMarket: Restrict vendors to existing global product attributes.
 *
 * Vendors may assign existing global attributes and their existing terms.
 * They may not create local product attributes or new global attribute terms.
 */

/**
 * Reject local attributes and invalid global attributes for vendors.
 */
function motomarket_restrict_vendor_product_attributes( $attribute, $data, $index ) {
    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return $attribute;
    }

    if ( ! is_a( $attribute, 'WC_Product_Attribute' ) ) {
        return null;
    }

    $attribute_name = $attribute->get_name();
    $attribute_id   = wc_attribute_taxonomy_id_by_name( $attribute_name );

    // Accept only a registered global WooCommerce attribute.
    if (
        empty( $attribute_id )
        || ! $attribute->is_taxonomy()
        || ! taxonomy_exists( $attribute_name )
        || absint( $attribute->get_id() ) !== absint( $attribute_id )
    ) {
        return null;
    }

    // Vendors may select existing terms only.
    $valid_options = array();

    foreach ( (array) $attribute->get_options() as $term_id ) {
        $term_id = absint( $term_id );

        if ( ! $term_id ) {
            continue;
        }

        $term = get_term( $term_id, $attribute_name );

        if ( $term && ! is_wp_error( $term ) ) {
            $valid_options[] = $term_id;
        }
    }

    if ( empty( $valid_options ) ) {
        return null;
    }

    $attribute->set_options( $valid_options );

    return $attribute;
}
add_filter(
    'woocommerce_admin_meta_boxes_prepare_attribute',
    'motomarket_restrict_vendor_product_attributes',
    10,
    3
);

/**
 * MotoMarket: Centrally validate vendor product attributes.
 *
 * Accepts only registered global attributes and their existing terms.
 * Never creates terms. Empty optional attributes are omitted.
 *
 * @param array $attributes Product attributes.
 * @return array|WP_Error Validated attributes or an error.
 */
function motomarket_validate_vendor_product_attributes( $attributes ) {
    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return $attributes;
    }

    if ( ! is_array( $attributes ) ) {
        return new WP_Error(
            'motomarket_invalid_attributes',
            'ساختار ویژگی‌های محصول معتبر نیست.'
        );
    }

    $registered_attributes = wc_get_attribute_taxonomy_ids();
    $validated_attributes  = array();

    foreach ( $attributes as $attribute ) {
        if ( ! is_a( $attribute, 'WC_Product_Attribute' ) ) {
            return new WP_Error(
                'motomarket_invalid_attribute_object',
                'یکی از ویژگی‌های ارسالی معتبر نیست.'
            );
        }

        $attribute_name = $attribute->get_name();
        $attribute_id   = $attribute->get_id();
        $matched        = false;
        $taxonomy       = '';

        foreach ( $registered_attributes as $registered_slug => $registered_id ) {
            $expected_taxonomy = wc_attribute_taxonomy_name( $registered_slug );

            if (
                $attribute_name === $expected_taxonomy
                && $attribute->is_taxonomy()
                && $attribute_id === $registered_id
            ) {
                $matched  = true;
                $taxonomy = $expected_taxonomy;
                break;
            }
        }

        if ( ! $matched || ! taxonomy_exists( $taxonomy ) ) {
            return new WP_Error(
                'motomarket_unregistered_attribute',
                'فقط ویژگی‌های سراسری تعریف‌شده توسط مدیر قابل استفاده هستند.'
            );
        }

        $options = $attribute->get_options();

        if ( ! is_array( $options ) ) {
            return new WP_Error(
                'motomarket_invalid_attribute_options',
                'مقادیر یکی از ویژگی‌ها معتبر نیستند.'
            );
        }

        $valid_term_ids = array();

        foreach ( $options as $option ) {
            if ( null === $option || '' === $option ) {
                continue;
            }

            if ( is_int( $option ) && $option > 0 ) {
                $term = get_term( $option, $taxonomy );
            } elseif ( is_string( $option ) && '' !== trim( $option ) ) {
                $term = get_term_by( 'name', trim( $option ), $taxonomy );

                if ( ! $term || is_wp_error( $term ) ) {
                    $term = get_term_by( 'slug', $option, $taxonomy );
                }
            } else {
                return new WP_Error(
                    'motomarket_invalid_attribute_value',
                    'یکی از مقادیر ویژگی دارای قالب نامعتبر است.'
                );
            }

            if ( ! $term || is_wp_error( $term ) ) {
                return new WP_Error(
                    'motomarket_unknown_attribute_term',
                    'یکی از مقادیر انتخاب‌شده در فهرست مقادیر مجاز این ویژگی وجود ندارد.'
                );
            }

            $valid_term_ids[] = (int) $term->term_id;
        }

        $valid_term_ids = array_values( array_unique( $valid_term_ids ) );

        // Optional attributes without values are not stored.
        if ( empty( $valid_term_ids ) ) {
            continue;
        }

        $attribute->set_options( $valid_term_ids );
        $validated_attributes[] = $attribute;
    }

    return $validated_attributes;
}

/**
 * MotoMarket: Preflight validation of raw vendor product attributes.
 *
 * Runs before WordPress processes the normal product save request.
 * Rejects the entire request if any submitted attribute is invalid.
 */
function motomarket_preflight_vendor_product_attribute_request() {
    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return;
    }

    /*
     * Resolve the action the way wp-admin/post.php does: it dispatches on
     * $_REQUEST['action'] (so the action may sit in the query string), a
     * "deletepost" field turns the request into a delete and "dopreview"
     * into a preview, which also saves a draft. edit_post() takes the post
     * type from the stored post, so $_POST['post_type'] is not trusted
     * either; the stored post type is checked below (audit finding L1).
     */
    if ( empty( $_POST ) || ! isset( $_REQUEST['action'] ) || ! is_string( $_REQUEST['action'] ) ) {
        return;
    }

    if ( isset( $_POST['deletepost'] ) ) {
        return;
    }

    $action = sanitize_key( wp_unslash( $_REQUEST['action'] ) );

    if ( isset( $_POST['wp-preview'] ) && 'dopreview' === $_POST['wp-preview'] ) {
        $action = 'editpost';
    }

    if ( ! in_array( $action, array( 'post', 'editpost' ), true ) ) {
        return;
    }

    if (
        ! isset( $_POST['post_ID'] )
        || ! is_scalar( $_POST['post_ID'] )
    ) {
        return;
    }

    $raw_post_id = (string) wp_unslash( $_POST['post_ID'] );

    if ( ! preg_match( '/^[1-9][0-9]*$/D', $raw_post_id ) ) {
        return;
    }

    $post_id = (int) $raw_post_id;
    $post    = get_post( $post_id );

    if ( ! $post || 'product' !== $post->post_type ) {
        return;
    }

    // Let WordPress handle invalid nonces through its normal security checks.
    if ( ! isset( $_POST['_wpnonce'] ) || ! is_string( $_POST['_wpnonce'] ) ) {
        return;
    }

    $nonce_action = 'post' === $action
        ? 'add-product'
        : 'update-post_' . $post_id;

    if ( ! wp_verify_nonce( wp_unslash( $_POST['_wpnonce'] ), $nonce_action ) ) {
        return;
    }

    // The existing MotoMarket ownership rules remain authoritative.
    if ( ! current_user_can( 'edit_post', $post_id ) ) {
        return;
    }

    $has_names  = isset( $_POST['attribute_names'] );
    $has_values = isset( $_POST['attribute_values'] );

    if ( ! $has_names && ! $has_values ) {
        return;
    }

    if (
        ( $has_names && ! is_array( $_POST['attribute_names'] ) )
        || ( $has_values && ! is_array( $_POST['attribute_values'] ) )
    ) {
        wp_die(
            'ساختار اطلاعات ویژگی‌های محصول معتبر نیست. هیچ تغییری ذخیره نشد.',
            'اطلاعات ویژگی نامعتبر',
            array( 'response' => 400 )
        );
    }

    $names  = $has_names ? wp_unslash( $_POST['attribute_names'] ) : array();
    $values = $has_values ? wp_unslash( $_POST['attribute_values'] ) : array();

    $seen_attributes = array();

    foreach ( $names as $index => $raw_name ) {
        if ( ! is_string( $raw_name ) ) {
            wp_die(
                'نام یکی از ویژگی‌های ارسالی معتبر نیست. هیچ تغییری ذخیره نشد.',
                'ویژگی نامعتبر',
                array( 'response' => 400 )
            );
        }

        $attribute_name = trim( $raw_name );

        if ( '' === $attribute_name ) {
            $empty_values = $values[ $index ] ?? array();

            if ( '' !== $empty_values && array() !== $empty_values && null !== $empty_values ) {
                wp_die(
                    'برای یکی از مقادیر ارسالی، نام ویژگی مشخص نشده است. هیچ تغییری ذخیره نشد.',
                    'ویژگی نامعتبر',
                    array( 'response' => 400 )
                );
            }

            continue;
        }

        // Local attributes and unknown names are never accepted for vendors.
        if ( ! preg_match( '/^pa_[a-zA-Z0-9_-]+$/D', $attribute_name ) ) {
            wp_die(
                'فقط ویژگی‌های سراسری تعریف‌شده توسط مدیر قابل استفاده هستند. هیچ تغییری ذخیره نشد.',
                'ویژگی غیرمجاز',
                array( 'response' => 400 )
            );
        }

        $attribute_id = wc_attribute_taxonomy_id_by_name( $attribute_name );

        if ( ! $attribute_id || ! taxonomy_exists( $attribute_name ) ) {
            wp_die(
                'یکی از ویژگی‌های انتخاب‌شده در فهرست ویژگی‌های مجاز وجود ندارد. هیچ تغییری ذخیره نشد.',
                'ویژگی ناشناخته',
                array( 'response' => 400 )
            );
        }

        if ( isset( $seen_attributes[ $attribute_name ] ) ) {
            wp_die(
                'یک ویژگی بیش از یک بار ارسال شده است. هیچ تغییری ذخیره نشد.',
                'ویژگی تکراری',
                array( 'response' => 400 )
            );
        }

        $seen_attributes[ $attribute_name ] = true;

        // An optional attribute without values is allowed and will not be stored.
        if ( ! array_key_exists( $index, $values ) ) {
            continue;
        }

        $raw_options = $values[ $index ];

        if ( '' === $raw_options || array() === $raw_options || null === $raw_options ) {
            continue;
        }

        if ( ! is_array( $raw_options ) ) {
            wp_die(
                'ساختار مقادیر یکی از ویژگی‌ها معتبر نیست. هیچ تغییری ذخیره نشد.',
                'مقدار ویژگی نامعتبر',
                array( 'response' => 400 )
            );
        }

        foreach ( $raw_options as $raw_term_id ) {
            if (
                ! is_string( $raw_term_id )
                && ! is_int( $raw_term_id )
            ) {
                wp_die(
                    'یکی از مقادیر ویژگی قالب معتبری ندارد. هیچ تغییری ذخیره نشد.',
                    'مقدار ویژگی نامعتبر',
                    array( 'response' => 400 )
                );
            }

            $raw_term_id = (string) $raw_term_id;

            if ( ! preg_match( '/^[1-9][0-9]*$/D', $raw_term_id ) ) {
                wp_die(
                    'شناسه یکی از مقادیر ویژگی معتبر نیست. هیچ تغییری ذخیره نشد.',
                    'شناسه مقدار نامعتبر',
                    array( 'response' => 400 )
                );
            }

            $term = get_term( (int) $raw_term_id, $attribute_name );

            if ( ! $term || is_wp_error( $term ) ) {
                wp_die(
                    'یکی از مقادیر انتخاب‌شده متعلق به این ویژگی نیست یا در فهرست مقادیر مجاز وجود ندارد. هیچ تغییری ذخیره نشد.',
                    'مقدار غیرمجاز',
                    array( 'response' => 400 )
                );
            }
        }
    }

    // Reject values submitted without a corresponding attribute name.
    foreach ( $values as $index => $raw_options ) {
        if ( ! array_key_exists( $index, $names ) ) {
            if ( '' !== $raw_options && array() !== $raw_options && null !== $raw_options ) {
                wp_die(
                    'برای یکی از مقادیر ارسالی، ویژگی متناظر وجود ندارد. هیچ تغییری ذخیره نشد.',
                    'ساختار ویژگی نامعتبر',
                    array( 'response' => 400 )
                );
            }
        }
    }
}
add_action( 'admin_init', 'motomarket_preflight_vendor_product_attribute_request', 0 );



/**
 * MotoMarket: Strict preflight for vendor AJAX product attribute saves.
 *
 * Validates both WooCommerce attribute AJAX endpoints before any product
 * attributes are saved or variations are generated.
 */
function motomarket_preflight_vendor_ajax_product_attributes() {
    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return;
    }

    // admin-ajax.php dispatches on $_REQUEST['action'] (audit finding L1).
    if (
        ! wp_doing_ajax()
        || ! isset( $_REQUEST['action'] )
        || ! is_string( $_REQUEST['action'] )
    ) {
        return;
    }

    $action = wp_unslash( $_REQUEST['action'] );

    $nonce_actions = array(
        'woocommerce_save_attributes'               => 'save-attributes',
        'woocommerce_add_attributes_and_variations'  => 'add-attributes-and-variations',
    );

    if ( ! isset( $nonce_actions[ $action ] ) ) {
        return;
    }

    $reject = static function ( $message ) {
        wp_die(
            $message,
            'اطلاعات ویژگی نامعتبر',
            array( 'response' => 400 )
        );
    };

    // WooCommerce performs its own nonce check too. Do not bypass that check.
    if (
        ! isset( $_POST['security'] )
        || ! is_string( $_POST['security'] )
        || ! wp_verify_nonce(
            wp_unslash( $_POST['security'] ),
            $nonce_actions[ $action ]
        )
    ) {
        return;
    }

    if (
        ! isset( $_POST['post_id'] )
        || ! is_scalar( $_POST['post_id'] )
    ) {
        $reject( 'شناسه محصول معتبر نیست. هیچ تغییری ذخیره نشد.' );
    }

    $raw_post_id = (string) wp_unslash( $_POST['post_id'] );

    if ( ! preg_match( '/^[1-9][0-9]*$/D', $raw_post_id ) ) {
        $reject( 'شناسه محصول معتبر نیست. هیچ تغییری ذخیره نشد.' );
    }

    $post_id = (int) $raw_post_id;
    $post    = get_post( $post_id );

    if ( ! $post || 'product' !== $post->post_type ) {
        $reject( 'محصول موردنظر معتبر نیست. هیچ تغییری ذخیره نشد.' );
    }

    if ( ! current_user_can( 'edit_product', $post_id ) ) {
        $reject( 'شما اجازه ویرایش این محصول را ندارید.' );
    }

    // Variation generation is allowed only for a registered variable product type.
    // Do not compare against the saved type: the editor may not have saved it yet.
    if ( 'woocommerce_add_attributes_and_variations' === $action ) {
        if ( ! isset( $_POST['product_type'] ) || ! is_string( $_POST['product_type'] ) ) {
            $reject( 'نوع محصول برای ساخت تنوع‌ها مشخص نشده است.' );
        }

        $requested_product_type = sanitize_key( wp_unslash( $_POST['product_type'] ) );
        $registered_product_types = wc_get_product_types();

        if (
            0 !== strpos( $requested_product_type, 'variable' )
            || ! isset( $registered_product_types[ $requested_product_type ] )
        ) {
            $reject( 'ساخت تنوع فقط برای نوع محصول متغیر مجاز است.' );
        }
    }

    if ( ! isset( $_POST['data'] ) || ! is_string( $_POST['data'] ) ) {
        $reject( 'ساختار اطلاعات ویژگی‌های محصول معتبر نیست.' );
    }

    $data = array();
    parse_str( wp_unslash( $_POST['data'] ), $data );

    $has_names  = array_key_exists( 'attribute_names', $data );
    $has_values = array_key_exists( 'attribute_values', $data );

    if ( $has_names !== $has_values ) {
        $reject( 'ساختار نام و مقادیر ویژگی‌ها کامل نیست.' );
    }

    // An empty attribute form is allowed, for example when removing all attributes.
    if ( ! $has_names && ! $has_values ) {
        return;
    }

    if (
        ! is_array( $data['attribute_names'] )
        || ! is_array( $data['attribute_values'] )
    ) {
        $reject( 'ساختار ویژگی‌های محصول معتبر نیست.' );
    }

    // Prevent PHP 8 errors in WooCommerce when max(array_keys()) receives
    // an empty array, and reject unreasonable attribute payloads.
    if ( empty( $data['attribute_names'] ) ) {
        $reject( 'فهرست ویژگی‌ها خالی یا ناقص است.' );
    }

    if ( count( $data['attribute_names'] ) > 100 ) {
        $reject( 'تعداد ویژگی‌های ارسالی بیش از حد مجاز است.' );
    }

    foreach ( array( 'attribute_position', 'attribute_visibility', 'attribute_variation' ) as $field ) {
        if ( isset( $data[ $field ] ) && ! is_array( $data[ $field ] ) ) {
            $reject( 'ساختار تنظیمات یکی از ویژگی‌ها معتبر نیست.' );
        }
    }

    $names  = $data['attribute_names'];
    $values = $data['attribute_values'];
    $seen   = array();

    foreach ( $names as $index => $raw_name ) {
        // WooCommerce loops from zero to the largest submitted index.
        if (
            ! preg_match( '/^(0|[1-9][0-9]?)$/D', (string) $index )
            || (int) $index > 99
        ) {
            $reject( 'شماره ردیف یکی از ویژگی‌ها معتبر نیست.' );
        }

        if ( ! is_string( $raw_name ) ) {
            $reject( 'نام یکی از ویژگی‌های ارسالی معتبر نیست.' );
        }

        $attribute_name = trim( $raw_name );
        $raw_options    = $values[ $index ] ?? array();

        if ( '' === $attribute_name ) {
            if (
                ! ( '' === $raw_options
                    || null === $raw_options
                    || ( is_array( $raw_options ) && empty( $raw_options ) ) )
            ) {
                $reject( 'برای یکی از مقادیر ارسالی، نام ویژگی مشخص نشده است.' );
            }

            continue;
        }

        // Local/custom attributes are never accepted from vendors.
        if ( ! preg_match( '/^pa_[a-zA-Z0-9_-]+$/D', $attribute_name ) ) {
            $reject( 'فقط ویژگی‌های سراسری تعریف‌شده توسط مدیر قابل استفاده هستند.' );
        }

        $attribute_id = wc_attribute_taxonomy_id_by_name( $attribute_name );

        if ( ! $attribute_id || ! taxonomy_exists( $attribute_name ) ) {
            $reject( 'یکی از ویژگی‌های انتخاب‌شده در فهرست ویژگی‌های مجاز وجود ندارد.' );
        }

        if ( isset( $seen[ $attribute_name ] ) ) {
            $reject( 'یک ویژگی بیش از یک بار ارسال شده است.' );
        }

        $seen[ $attribute_name ] = true;

        // WooCommerce reads this index while preparing the attribute object.
        if (
            ! isset( $data['attribute_position' ][ $index ] )
            || ! is_scalar( $data['attribute_position'][ $index ] )
            || ! preg_match( '/^[0-9]+$/D', (string) $data['attribute_position'][ $index ] )
        ) {
            $reject( 'ترتیب یکی از ویژگی‌ها معتبر نیست.' );
        }

        // Empty optional attributes remain allowed.
        if ( '' === $raw_options || null === $raw_options || array() === $raw_options ) {
            continue;
        }

        // Global taxonomy attributes must use existing term IDs, not free text.
        if ( ! is_array( $raw_options ) ) {
            $reject( 'مقادیر ویژگی سراسری باید از فهرست مقادیر موجود انتخاب شوند.' );
        }

        foreach ( $raw_options as $raw_term_id ) {
            if ( ! is_string( $raw_term_id ) && ! is_int( $raw_term_id ) ) {
                $reject( 'قالب یکی از مقادیر ویژگی معتبر نیست.' );
            }

            $raw_term_id = (string) $raw_term_id;

            if ( ! preg_match( '/^[1-9][0-9]*$/D', $raw_term_id ) ) {
                $reject( 'شناسه یکی از مقادیر ویژگی معتبر نیست.' );
            }

            $term = get_term( (int) $raw_term_id, $attribute_name );

            if ( ! $term || is_wp_error( $term ) ) {
                $reject( 'یکی از مقادیر انتخاب‌شده متعلق به این ویژگی نیست یا در فهرست مقادیر مجاز وجود ندارد.' );
            }
        }
    }

    // Reject non-empty values that have no matching attribute name.
    foreach ( $values as $index => $raw_options ) {
        if (
            ! preg_match( '/^(0|[1-9][0-9]?)$/D', (string) $index )
            || (int) $index > 99
        ) {
            $reject( 'شماره ردیف یکی از مقادیر ویژگی معتبر نیست.' );
        }

        if ( ! array_key_exists( $index, $names ) ) {
            if (
                ! ( '' === $raw_options
                    || null === $raw_options
                    || ( is_array( $raw_options ) && empty( $raw_options ) ) )
            ) {
                $reject( 'برای یکی از مقادیر ارسالی، ویژگی متناظر وجود ندارد.' );
            }
        }
    }
}
add_action( 'admin_init', 'motomarket_preflight_vendor_ajax_product_attributes', 0 );


/**
 * MotoMarket: Preflight validation for vendor variation attribute saves.
 *
 * Rejects invalid variation attributes before WooCommerce saves the parent
 * product or any variation.
 */
function motomarket_preflight_vendor_variation_attribute_request() {
    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return;
    }

    // admin-ajax.php dispatches on $_REQUEST['action'] (audit finding L1).
    if ( ! wp_doing_ajax() || ! isset( $_REQUEST['action'] ) || ! is_string( $_REQUEST['action'] ) ) {
        return;
    }

    if ( 'woocommerce_save_variations' !== wp_unslash( $_REQUEST['action'] ) ) {
        return;
    }

    $reject = static function( $message, $title = 'اطلاعات تنوع نامعتبر' ) {
        wp_die(
            $message . ' هیچ تغییری ذخیره نشد.',
            $title,
            array( 'response' => 400 )
        );
    };

    // Validate the same nonce used by WooCommerce.
    if (
        ! isset( $_POST['security'] )
        || ! is_string( $_POST['security'] )
        || ! wp_verify_nonce( wp_unslash( $_POST['security'] ), 'save-variations' )
    ) {
        return; // WooCommerce will handle the invalid nonce.
    }

    // Validate the parent product ID without normalizing malformed input.
    if (
        ! isset( $_POST['product_id'] )
        || ! is_scalar( $_POST['product_id'] )
    ) {
        $reject( 'شناسه محصول معتبر نیست.' );
    }

    $raw_product_id = (string) wp_unslash( $_POST['product_id'] );

    if ( ! preg_match( '/^[1-9][0-9]*$/D', $raw_product_id ) ) {
        $reject( 'شناسه محصول معتبر نیست.' );
    }

    $product_id = (int) $raw_product_id;

    if ( ! current_user_can( 'edit_product', $product_id ) ) {
        $reject( 'شما اجازه ویرایش این محصول را ندارید.' );
    }

    $parent = wc_get_product( $product_id );

    if ( ! $parent || ! $parent->is_type( 'variable' ) ) {
        $reject( 'محصول والد معتبر یا از نوع متغیر نیست.' );
    }

    // Validate all submitted variation IDs and their parent relationship.
    if (
        ! isset( $_POST['variable_post_id'] )
        || ! is_array( $_POST['variable_post_id'] )
        || empty( $_POST['variable_post_id'] )
    ) {
        $reject( 'فهرست تنوع‌های ارسالی معتبر نیست.' );
    }

    $raw_variation_ids = wp_unslash( $_POST['variable_post_id'] );
    $variation_indexes = array();

    foreach ( $raw_variation_ids as $index => $raw_variation_id ) {
        if (
            ! is_int( $index )
            && ! ( is_string( $index ) && preg_match( '/^[0-9]+$/D', $index ) )
        ) {
            $reject( 'ساختار شناسه تنوع‌ها معتبر نیست.' );
        }

        if ( ! is_scalar( $raw_variation_id ) ) {
            $reject( 'یکی از شناسه‌های تنوع معتبر نیست.' );
        }

        $raw_variation_id = (string) $raw_variation_id;

        if ( ! preg_match( '/^[1-9][0-9]*$/D', $raw_variation_id ) ) {
            $reject( 'یکی از شناسه‌های تنوع معتبر نیست.' );
        }

        $variation_id = (int) $raw_variation_id;
        $variation    = get_post( $variation_id );

        if (
            ! $variation
            || 'product_variation' !== $variation->post_type
            || (int) $variation->post_parent !== $product_id
        ) {
            $reject( 'یکی از تنوع‌ها متعلق به این محصول نیست.' );
        }

        $variation_indexes[ (string) $index ] = true;
    }

    // Reuse the central MotoMarket validator for registered global attributes.
    $validated_attributes = motomarket_validate_vendor_product_attributes(
        $parent->get_attributes()
    );

    if ( is_wp_error( $validated_attributes ) ) {
        $reject( $validated_attributes->get_error_message() );
    }

    $allowed_variation_attributes = array();

    foreach ( $parent->get_attributes() as $attribute ) {
        if ( ! $attribute->get_variation() ) {
            continue;
        }

        $name = $attribute->get_name();

        if ( isset( $allowed_variation_attributes[ $name ] ) ) {
            $reject( 'یک ویژگی تنوع بیش از یک بار تعریف شده است.' );
        }

        $validated_attribute = null;

        foreach ( $validated_attributes as $candidate ) {
            if ( $candidate->get_name() === $name ) {
                $validated_attribute = $candidate;
                break;
            }
        }

        if ( ! $validated_attribute || ! $validated_attribute->is_taxonomy() ) {
            $reject( 'ویژگی انتخاب‌شده برای ساخت تنوع معتبر نیست.' );
        }

        $taxonomy   = $validated_attribute->get_name();
        $valid_slugs = array();

        foreach ( $validated_attribute->get_options() as $term_id ) {
            $term = get_term( (int) $term_id, $taxonomy );

            if ( ! $term || is_wp_error( $term ) ) {
                $reject( 'یکی از مقادیر ویژگی تنوع دیگر معتبر نیست.' );
            }

            $valid_slugs[] = $term->slug;
        }

        $valid_slugs = array_values( array_unique( $valid_slugs ) );

        if ( empty( $valid_slugs ) ) {
            $reject( 'برای ویژگی مورد استفاده در تنوع‌ها هیچ مقدار مجازی ثبت نشده است.' );
        }

        $allowed_variation_attributes[ $name ] = $valid_slugs;
    }

    if ( empty( $allowed_variation_attributes ) ) {
        $reject( 'این محصول ویژگی فعالی برای ساخت تنوع ندارد.' );
    }

    // Validate default attribute selections. Empty means no default selection.
    foreach ( $allowed_variation_attributes as $name => $valid_slugs ) {
        $field = 'default_attribute_' . sanitize_title( $name );

        if ( ! array_key_exists( $field, $_POST ) ) {
            continue;
        }

        $value = wp_unslash( $_POST[ $field ] );

        if ( ! is_string( $value ) ) {
            $reject( 'ساختار مقدار پیش‌فرض یکی از ویژگی‌ها معتبر نیست.' );
        }

        if ( '' !== $value && ! in_array( $value, $valid_slugs, true ) ) {
            $reject( 'مقدار پیش‌فرض یکی از ویژگی‌ها در فهرست مقادیر مجاز آن وجود ندارد.' );
        }
    }

    // Reject default fields that do not belong to an active variation attribute.
    foreach ( array_keys( $_POST ) as $field ) {
        if ( 0 !== strpos( (string) $field, 'default_attribute_' ) ) {
            continue;
        }

        $matched = false;

        foreach ( array_keys( $allowed_variation_attributes ) as $name ) {
            if ( $field === 'default_attribute_' . sanitize_title( $name ) ) {
                $matched = true;
                break;
            }
        }

        if ( ! $matched ) {
            $reject( 'یک ویژگی پیش‌فرض ارسالی متعلق به ویژگی‌های مجاز این محصول نیست.' );
        }
    }

    // Validate each submitted variation attribute value by its exact term slug.
    foreach ( array_keys( $_POST ) as $field ) {
        if ( 0 !== strpos( (string) $field, 'attribute_' ) ) {
            continue;
        }

        $matched_name = null;

        foreach ( array_keys( $allowed_variation_attributes ) as $name ) {
            if ( $field === 'attribute_' . sanitize_title( $name ) ) {
                $matched_name = $name;
                break;
            }
        }

        if ( null === $matched_name ) {
            $reject( 'یک ویژگی ارسالی برای تنوع‌ها در فهرست ویژگی‌های مجاز محصول وجود ندارد.' );
        }

        $values = wp_unslash( $_POST[ $field ] );

        if ( ! is_array( $values ) ) {
            $reject( 'ساختار مقادیر یکی از ویژگی‌های تنوع معتبر نیست.' );
        }

        foreach ( $values as $index => $value ) {
            if ( ! isset( $variation_indexes[ (string) $index ] ) ) {
                $reject( 'برای یکی از مقادیر ویژگی، تنوع متناظر وجود ندارد.' );
            }

            if ( ! is_string( $value ) ) {
                $reject( 'قالب یکی از مقادیر ویژگی تنوع معتبر نیست.' );
            }

            // WooCommerce uses an empty value to mean "Any".
            if (
                '' !== $value
                && ! in_array( $value, $allowed_variation_attributes[ $matched_name ], true )
            ) {
                $reject( 'یکی از مقادیر انتخاب‌شده برای تنوع در فهرست مقادیر مجاز آن ویژگی وجود ندارد.' );
            }
        }
    }
}
add_action( 'admin_init', 'motomarket_preflight_vendor_variation_attribute_request', 0 );

/**
 * MotoMarket: Preflight validation before vendors link all variations.
 *
 * Rejects invalid parent product attributes before WooCommerce generates
 * variations from the saved product attributes.
 */
function motomarket_preflight_vendor_link_all_variations() {
    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return;
    }

    if (
        ! wp_doing_ajax()
        || ! isset( $_REQUEST['action'] )
        || ! is_string( $_REQUEST['action'] )
        || 'woocommerce_link_all_variations' !== wp_unslash( $_REQUEST['action'] )
    ) {
        return;
    }

    $reject = static function( $message ) {
        wp_die(
            $message . ' هیچ تنوعی ساخته نشد.',
            'اطلاعات ویژگی‌های محصول نامعتبر',
            array( 'response' => 400 )
        );
    };

    // WooCommerce handles invalid nonces in its own AJAX handler.
    if (
        ! isset( $_POST['security'] )
        || ! is_string( $_POST['security'] )
        || ! wp_verify_nonce( wp_unslash( $_POST['security'] ), 'link-variations' )
    ) {
        return;
    }

    // Validate the parent product ID without normalizing malformed input.
    if (
        ! isset( $_POST['post_id'] )
        || ! is_scalar( $_POST['post_id'] )
    ) {
        $reject( 'شناسه محصول معتبر نیست.' );
    }

    $raw_product_id = (string) wp_unslash( $_POST['post_id'] );

    if ( ! preg_match( '/^[1-9][0-9]*$/D', $raw_product_id ) ) {
        $reject( 'شناسه محصول معتبر نیست.' );
    }

    $product_id = (int) $raw_product_id;

    if ( ! current_user_can( 'edit_product', $product_id ) ) {
        $reject( 'شما اجازه ویرایش این محصول را ندارید.' );
    }

    $parent = wc_get_product( $product_id );

    if ( ! $parent || ! $parent->is_type( 'variable' ) ) {
        $reject( 'محصول والد معتبر یا از نوع متغیر نیست.' );
    }

    // Reuse the central MotoMarket validator.
    $validated_attributes = motomarket_validate_vendor_product_attributes(
        $parent->get_attributes()
    );

    if ( is_wp_error( $validated_attributes ) ) {
        $reject( $validated_attributes->get_error_message() );
    }

    $has_valid_variation_attribute = false;

    foreach ( $validated_attributes as $attribute ) {
        if (
            ! $attribute instanceof WC_Product_Attribute
            || ! $attribute->get_variation()
            || ! $attribute->is_taxonomy()
            || ! taxonomy_exists( $attribute->get_name() )
            || empty( $attribute->get_options() )
        ) {
            continue;
        }

        $has_valid_variation_attribute = true;
        break;
    }

    if ( ! $has_valid_variation_attribute ) {
        $reject( 'این محصول هیچ ویژگی معتبر و دارای مقدار برای ساخت تنوع ندارد.' );
    }
}
add_action( 'admin_init', 'motomarket_preflight_vendor_link_all_variations', 0 );


/**
 * MotoMarket: Validate vendor parent attributes before saving a variation.
 *
 * Protects both newly added and updated vendor variations.
 */
function motomarket_validate_vendor_variation_before_save( $product ) {
    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return;
    }

    if ( ! $product instanceof WC_Product_Variation ) {
        return;
    }

    $reject = static function( $message ) {
        wp_die(
            $message . ' هیچ تنوعی ذخیره نشد.',
            'اطلاعات ویژگی‌های محصول نامعتبر',
            array( 'response' => 400 )
        );
    };

    $parent_id = absint( $product->get_parent_id() );

    if ( ! $parent_id ) {
        $reject( 'محصول والد تنوع معتبر نیست.' );
    }

    if ( ! current_user_can( 'edit_product', $parent_id ) ) {
        $reject( 'شما اجازه ویرایش محصول والد را ندارید.' );
    }

    $parent = wc_get_product( $parent_id );

    if ( ! $parent || ! $parent->is_type( 'variable' ) ) {
        $reject( 'محصول والد معتبر یا از نوع متغیر نیست.' );
    }

    // Clone attributes because the central validator normalizes their options.
    $attributes_for_validation = array_map(
        static function( $attribute ) {
            return is_object( $attribute ) ? clone $attribute : $attribute;
        },
        $parent->get_attributes()
    );

    $validated_attributes = motomarket_validate_vendor_product_attributes(
        $attributes_for_validation
    );

    if ( is_wp_error( $validated_attributes ) ) {
        $reject( $validated_attributes->get_error_message() );
    }

    // Build the exact allowed term slugs for each variation-enabled taxonomy.
    $allowed_variation_values = array();

    foreach ( $validated_attributes as $attribute ) {
        if (
            ! $attribute instanceof WC_Product_Attribute
            || ! $attribute->get_variation()
            || ! $attribute->is_taxonomy()
            || ! taxonomy_exists( $attribute->get_name() )
            || empty( $attribute->get_options() )
        ) {
            continue;
        }

        $taxonomy = $attribute->get_name();
        $allowed_slugs = array();

        foreach ( $attribute->get_options() as $term_id ) {
            $term = get_term( $term_id, $taxonomy );

            if ( ! $term || is_wp_error( $term ) ) {
                $reject( 'یکی از مقادیر ویژگی تنوع در محصول والد معتبر نیست.' );
            }

            $allowed_slugs[ $term->slug ] = true;
        }

        if ( ! empty( $allowed_slugs ) ) {
            $allowed_variation_values[ $taxonomy ] = $allowed_slugs;
        }
    }

    if ( empty( $allowed_variation_values ) ) {
        $reject( 'محصول والد هیچ ویژگی سراسری معتبر و دارای مقدار برای تنوع ندارد.' );
    }

    // Reject unknown variation keys and values outside the parent's allowed terms.
    $variation_attributes = $product->get_attributes( 'edit' );

    if ( ! is_array( $variation_attributes ) ) {
        $reject( 'ساختار ویژگی‌های این تنوع معتبر نیست.' );
    }

    foreach ( $variation_attributes as $taxonomy => $value ) {
        if (
            ! is_string( $taxonomy )
            || ! array_key_exists( $taxonomy, $allowed_variation_values )
        ) {
            $reject( 'این تنوع شامل ویژگی‌ای است که در محصول والد مجاز نیست.' );
        }

        if ( ! is_string( $value ) ) {
            $reject( 'مقدار یکی از ویژگی‌های تنوع قالب معتبری ندارد.' );
        }

        // An empty value is WooCommerce's "Any" variation value.
        if ( '' === $value ) {
            continue;
        }

        if ( ! isset( $allowed_variation_values[ $taxonomy ][ $value ] ) ) {
            $reject( 'مقدار یکی از ویژگی‌های تنوع در فهرست مقادیر مجاز محصول والد نیست.' );
        }
    }
}
add_action( 'woocommerce_before_product_object_save', 'motomarket_validate_vendor_variation_before_save', 0, 1 );


/**
 * Hide attribute-creation buttons for vendors on product edit screens.
 * The global attribute selector remains available.
 */
function motomarket_hide_vendor_attribute_creation_buttons() {
    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return;
    }

    $screen = get_current_screen();

    if (
        ! $screen
        || 'product' !== $screen->post_type
        || ! in_array( $screen->base, array( 'post', 'post-new' ), true )
    ) {
        return;
    }

    echo '<style>
        #product_attributes .add_custom_attribute,
        #product_attributes .add_new_attribute {
            display: none !important;
        }
    </style>';
}
add_action( 'admin_head', 'motomarket_hide_vendor_attribute_creation_buttons' );


/**
 * Save the MotoMarket store ID permanently on each order line item.
 * This preserves the original store assignment even if the product
 * is transferred to another store after the order is placed.
 */
function motomarket_save_order_item_store_id( $item, $cart_item_key, $values, $order ) {
    if ( ! $item instanceof WC_Order_Item_Product ) {
        return;
    }

    // WooCommerce stores the parent product ID for variation line items.
    $product_id = absint( $item->get_product_id() );

    if ( ! $product_id ) {
        return;
    }

    $store_id = absint(
        get_post_meta( $product_id, '_motomarket_shop_id', true )
    );

    if (
        ! $store_id
        || 'motomarket_shop' !== get_post_type( $store_id )
    ) {
        return;
    }

    // Add a store-specific index to the order for HPOS-compatible queries.
    if ( $order instanceof WC_Order ) {
        $order->update_meta_data( '_motomarket_store_' . $store_id, 'yes' );
    }

    // Preserve the original store ID on the individual order item.
    $item->add_meta_data( '_motomarket_shop_id', $store_id, true );
}
add_action(
    'woocommerce_checkout_create_order_line_item',
    'motomarket_save_order_item_store_id',
    10,
    4
);

/**
 * L5 (2026-12-19): line items created outside checkout - the WooCommerce order
 * screen ("Add item"), the REST API, manual orders - get the same store ID and
 * the order gets the same store index and 'new' store status as at checkout.
 *
 * Item-level only: it runs when a NEW line item is inserted, so existing items
 * of existing orders are never touched (no backfill of old or protected orders).
 * Checkout items already carry the store ID and are skipped.
 */
function motomarket_assign_store_to_new_order_item( $item_id, $item, $order_id ) {
    if (
        ! $item instanceof WC_Order_Item_Product
        || '' !== (string) $item->get_meta( '_motomarket_shop_id', true )
    ) {
        return;
    }

    $order = wc_get_order( absint( $order_id ) );

    if ( ! $order instanceof WC_Order ) {
        return; // Refund line items are not store sales.
    }

    $store_id = absint( get_post_meta( absint( $item->get_product_id() ), '_motomarket_shop_id', true ) );

    if ( ! $store_id || 'motomarket_shop' !== get_post_type( $store_id ) ) {
        return;
    }

    $item->add_meta_data( '_motomarket_shop_id', $store_id, true );
    $item->save_meta_data();

    $changed = false;

    if ( 'yes' !== $order->get_meta( '_motomarket_store_' . $store_id, true ) ) {
        $order->update_meta_data( '_motomarket_store_' . $store_id, 'yes' );
        $changed = true;
    }

    if ( '' === (string) $order->get_meta( '_motomarket_store_status_' . $store_id, true ) ) {
        $order->update_meta_data( '_motomarket_store_status_' . $store_id, 'new' );
        $changed = true;
    }

    if ( $changed ) {
        // Meta only: no full order save from inside another save.
        $order->save_meta_data();
    }
}
add_action( 'woocommerce_new_order_item', 'motomarket_assign_store_to_new_order_item', 10, 3 );


/**
 * Initialize each store's workflow status on newly created checkout orders.
 * Existing statuses are never overwritten; old orders are not backfilled.
 */
function motomarket_initialize_new_order_store_statuses( $order ) {
    if ( ! $order instanceof WC_Order ) {
        return;
    }

    $changed = false;
    $processed_store_ids = array();

    foreach ( $order->get_items( 'line_item' ) as $item ) {
        $store_id = absint( $item->get_meta( '_motomarket_shop_id', true ) );

        if (
            ! $store_id
            || isset( $processed_store_ids[ $store_id ] )
            || 'motomarket_shop' !== get_post_type( $store_id )
        ) {
            continue;
        }

        $processed_store_ids[ $store_id ] = true;
        $status_meta_key = '_motomarket_store_status_' . $store_id;

        // Preserve every non-empty status, including any existing custom value.
        if ( '' !== (string) $order->get_meta( $status_meta_key, true ) ) {
            continue;
        }

        $order->update_meta_data( $status_meta_key, 'new' );
        $changed = true;
    }

    if ( $changed ) {
        $order->save();
    }
}

add_action(
    'woocommerce_checkout_order_created',
    'motomarket_initialize_new_order_store_statuses',
    10,
    1
);

add_action(
    'woocommerce_store_api_checkout_order_processed',
    'motomarket_initialize_new_order_store_statuses',
    10,
    1
);


/**
 * Restrict access to the dedicated MotoMarket order management page.
 * Vendors use their custom capability; administrators use manage_options.
 */
function motomarket_map_order_management_access( $caps, $cap, $user_id, $args ) {
    if ( 'motomarket_access_order_management' !== $cap ) {
        return $caps;
    }

    $user = get_userdata( $user_id );

    if ( ! $user ) {
        return array( 'do_not_allow' );
    }

    if ( user_can( $user, 'manage_options' ) ) {
        return array( 'manage_options' );
    }

    if (
        in_array( 'motomarket_vendor', (array) $user->roles, true )
        && user_can( $user, 'motomarket_manage_own_orders' )
    ) {
        return array( 'motomarket_manage_own_orders' );
    }

    return array( 'do_not_allow' );
}
add_filter( 'map_meta_cap', 'motomarket_map_order_management_access', 10, 4 );

/**
 * Order statuses a vendor may see and work on (M1, decision 2026-12-19).
 */
function motomarket_vendor_visible_order_statuses() {
    return array( 'processing', 'completed' );
}

/**
 * Whether a vendor may see / work on this order at all (status and payment).
 */
function motomarket_order_visible_to_vendor( $order ) {
    return $order instanceof WC_Order
        && $order->has_status( motomarket_vendor_visible_order_statuses() )
        && 'yes' !== $order->get_meta( '_motomarket_payment_unconfirmed_paid_status', true );
}

/**
 * Render the dedicated MotoMarket order management page.
 */
function motomarket_render_vendor_orders_page() {
    if ( ! current_user_can( 'motomarket_access_order_management' ) ) {
        wp_die( esc_html( 'شما اجازه دسترسی به این صفحه را ندارید.' ) );
    }

    if ( ! function_exists( 'wc_get_orders' ) ) {
        wp_die( esc_html( 'ووکامرس در دسترس نیست.' ) );
    }

    $is_admin = current_user_can( 'manage_options' );
    $user_id  = get_current_user_id();
    $store_ids = array();

    if ( ! $is_admin ) {
        $store_ids = motomarket_get_vendor_store_ids( $user_id );

        if ( empty( $store_ids ) ) {
            echo '<div class="wrap"><h1>مدیریت سفارش‌ها</h1>';
            echo '<p>هنوز فروشگاهی به حساب شما اختصاص داده نشده است.</p></div>';
            return;
        }
    }

    $paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;

    $args = array(
        'limit'    => 20,
        'page'     => $paged,
        'paginate' => true,
        'orderby'  => 'date',
        'order'    => 'DESC',
        'return'   => 'objects',
    );

    if ( ! $is_admin ) {
        $store_queries = array();

        foreach ( $store_ids as $store_id ) {
            $store_queries[] = array(
                'key'     => '_motomarket_store_' . absint( $store_id ),
                'value'   => 'yes',
                'compare' => '=',
            );
        }

        // M1 (decision 2026-12-19): vendors see paid work only - Processing and
        // Completed - and never an order whose status was changed without a
        // confirmed payment (see motomarket_flag_unconfirmed_paid_status, D21).
        $args['status']     = motomarket_vendor_visible_order_statuses();
        $args['meta_query'] = array(
            'relation' => 'AND',
            array_merge( array( 'relation' => 'OR' ), $store_queries ),
            array(
                'key'     => '_motomarket_payment_unconfirmed_paid_status',
                'compare' => 'NOT EXISTS',
            ),
        );
    }

    $orders = wc_get_orders( $args );

    echo '<div class="wrap">';
    echo '<h1>مدیریت سفارش‌ها</h1>';
    echo $is_admin
        ? '<p>در این بخش، سفارش‌های مربوط به فروشگاه‌ها نمایش داده می‌شوند.</p>'
        : '<p>در این بخش، سفارش‌های پرداخت‌شده فروشگاه شما (در حال انجام و تکمیل‌شده) نمایش داده می‌شوند.</p>';

    if ( $is_admin ) {
        if ( isset( $_GET['motomarket_backfill'] ) ) {
            $updated = absint( $_GET['motomarket_backfill'] );
            echo '<div class="notice notice-success is-dismissible"><p>';
            echo esc_html( sprintf( 'بازیابی انجام شد؛ شاخص فروشگاهی %d سفارش تکمیل شد.', $updated ) );
            echo '</p></div>';
        }

        echo '<div class="notice notice-info inline"><p>';
        echo 'این عملیات فقط سفارش‌های قدیمی دارای شناسه فروشگاه در اقلام سفارش را بررسی می‌کند.';
        echo '</p></div>';

        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:15px 0;">';
        echo '<input type="hidden" name="action" value="motomarket_backfill_order_store_indexes">';
        wp_nonce_field( 'motomarket_backfill_order_store_indexes' );
        submit_button( 'بازیابی شاخص سفارش‌های قدیمی', 'secondary', 'submit', false );
        echo '</form>';
    }

    if ( isset( $_GET['motomarket_status_updated'] ) ) {
        echo '<div class="notice notice-success is-dismissible"><p>وضعیت اختصاصی فروشگاه با موفقیت به‌روزرسانی شد.</p></div>';
    }

    if (
        $is_admin
        && isset( $_GET['motomarket_bacs_review_updated'] )
        && 1 === absint( wp_unslash( $_GET['motomarket_bacs_review_updated'] ) )
    ) {
        echo '<div class="notice notice-success is-dismissible"><p>تنظیم بررسی دستی سفارش BACS با موفقیت به‌روزرسانی شد.</p></div>';
    }

    if ( $is_admin && isset( $_GET['motomarket_payment_confirmed'] ) ) {
        echo '<div class="notice notice-success is-dismissible"><p>';
        echo esc_html( sprintf( 'پرداخت سفارش #%d تأیید شد و موجودی یک‌بار کم شد.', absint( $_GET['motomarket_payment_confirmed'] ) ) );
        echo '</p></div>';
    }

    if ( empty( $orders->orders ) ) {
        echo '<p>هنوز سفارشی برای نمایش وجود ندارد.</p>';
        echo '</div>';
        return;
    }

    echo '<table class="widefat striped">';
    echo '<thead><tr>';
    echo '<th>شماره سفارش</th>';
    echo '<th>تاریخ</th>';
    echo '<th>گیرنده و نشانی ارسال</th>';
    echo '<th>محصولات فروشگاه</th>';
    echo '<th>مجموع محصولات</th>';
    echo '<th>هزینه ارسال فروشگاه</th>';
    echo '<th>وضعیت فروشگاه</th>';
    if ( $is_admin ) {
        echo '<th>مهلت پرداخت و بررسی مدیر</th>';
    }
    echo '</tr></thead><tbody>';

    foreach ( $orders->orders as $order ) {
        if ( ! $order instanceof WC_Order ) {
            continue;
        }

        $visible_items = array();
        $visible_store_ids = array();
        $store_subtotal = 0;

        foreach ( $order->get_items( 'line_item' ) as $item ) {
            $item_store_id = absint(
                $item->get_meta( '_motomarket_shop_id', true )
            );

            if ( ! $is_admin && ! in_array( $item_store_id, $store_ids, true ) ) {
                continue;
            }

            $visible_items[] = $item;

            if (
                $item_store_id
                && 'motomarket_shop' === get_post_type( $item_store_id )
            ) {
                $visible_store_ids[] = $item_store_id;
            }

            $store_subtotal += (float) $item->get_total();
            $store_subtotal += (float) $item->get_total_tax();
        }

        if ( empty( $visible_items ) ) {
            continue;
        }

        $visible_store_ids = array_values( array_unique( $visible_store_ids ) );
        $store_shipping_total = 0;
        $shipping_item_count = 0;
        $unassigned_shipping_items = 0;

        foreach ( $order->get_items( 'shipping' ) as $shipping_item ) {
            $shipping_store_id = absint(
                $shipping_item->get_meta( '_motomarket_shop_id', true )
            );

            if ( ! $shipping_store_id ) {
                $unassigned_shipping_items++;
                continue;
            }

            if ( ! in_array( $shipping_store_id, $visible_store_ids, true ) ) {
                continue;
            }

            $shipping_item_count++;
            $store_shipping_total += (float) $shipping_item->get_total();
            $store_shipping_total += (float) $shipping_item->get_total_tax();
        }

        $recipient = trim(
            $order->get_shipping_first_name() . ' ' .
            $order->get_shipping_last_name()
        );

        if ( '' === $recipient ) {
            $recipient = trim(
                $order->get_billing_first_name() . ' ' .
                $order->get_billing_last_name()
            );
        }

        $address = $order->get_formatted_shipping_address();

        $phone = $order->get_billing_phone();
        $date  = $order->get_date_created();

        echo '<tr>';

        echo '<td>#' . esc_html( $order->get_order_number() ) . '</td>';

        echo '<td>';
        if ( $date ) {
            echo esc_html(
                wp_date(
                    get_option( 'date_format' ) . ' ' . get_option( 'time_format' ),
                    $date->getTimestamp()
                )
            );
        } else {
            echo '—';
        }
        echo '</td>';

        echo '<td>';
        echo '<strong>' . esc_html( $recipient ?: '—' ) . '</strong><br>';

        if ( $phone ) {
            echo 'تلفن: ' . esc_html( $phone ) . '<br>';
        }

        if ( $address ) {
            echo wp_kses_post( $address );
        } else {
            echo 'نشانی ارسال ثبت نشده است.';
        }
        echo '</td>';

        echo '<td>';

        foreach ( $visible_items as $item ) {
            echo '<div style="margin-bottom:8px;">';
            echo esc_html( $item->get_name() );
            echo ' × ';
            echo esc_html( $item->get_quantity() );
            echo '</div>';
        }

        echo '</td>';

        echo '<td>';
        echo wp_kses_post(
            wc_price(
                $store_subtotal,
                array( 'currency' => $order->get_currency() )
            )
        );
        echo '</td>';

        echo '<td>';

        if ( $unassigned_shipping_items > 0 ) {
            echo 'اطلاعات تفکیک ارسال ثبت نشده است.';
        } elseif ( $shipping_item_count > 0 ) {
            echo wp_kses_post(
                wc_price(
                    $store_shipping_total,
                    array( 'currency' => $order->get_currency() )
                )
            );
        } else {
            echo 'بدون هزینه ارسال';
        }

        echo '</td>';

        echo '<td>';

        $status_options = motomarket_get_store_order_statuses();

        foreach ( $visible_store_ids as $visible_store_id ) {
            $status_meta_key = '_motomarket_store_status_' . absint( $visible_store_id );
            $current_status = $order->get_meta( $status_meta_key, true );

            if ( ! isset( $status_options[ $current_status ] ) ) {
                $current_status = 'new';
            }

            echo '<div style="border-bottom:1px solid #ddd;padding:8px 0;margin-bottom:8px;">';
            echo '<strong>' . esc_html( get_the_title( $visible_store_id ) ) . '</strong><br>';
            echo 'وضعیت فعلی: ' . esc_html( $status_options[ $current_status ] ) . '<br>';

            if ( in_array( $order->get_status(), array( 'cancelled', 'refunded', 'failed' ), true ) ) {
                echo '<span>این سفارش نهایی شده و امکان تغییر وضعیت آن وجود ندارد.</span>';
                echo '</div>';
                continue;
            }

            echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:8px;">';
            echo '<input type="hidden" name="action" value="motomarket_update_store_order_status">';
            echo '<input type="hidden" name="order_id" value="' . esc_attr( $order->get_id() ) . '">';
            echo '<input type="hidden" name="store_id" value="' . esc_attr( $visible_store_id ) . '">';

            wp_nonce_field(
                'motomarket_update_store_order_status_' . $order->get_id() . '_' . $visible_store_id
            );

            if ( $is_admin ) {
                echo '<select name="target_status">';
                foreach ( $status_options as $status_key => $status_label ) {
                    echo '<option value="' . esc_attr( $status_key ) . '"' . selected( $current_status, $status_key, false ) . '>';
                    echo esc_html( $status_label );
                    echo '</option>';
                }
                echo '</select> ';
                echo '<button type="submit" class="button button-primary">ثبت وضعیت</button>';
            } else {
                $status_keys = array_keys( $status_options );
                $current_index = array_search( $current_status, $status_keys, true );

                if ( false !== $current_index && isset( $status_keys[ $current_index + 1 ] ) ) {
                    $next_status = $status_keys[ $current_index + 1 ];

                    echo '<input type="hidden" name="target_status" value="' . esc_attr( $next_status ) . '">';
                    echo '<button type="submit" class="button button-primary">';
                    echo 'انتقال به «' . esc_html( $status_options[ $next_status ] ) . '»';
                    echo '</button>';
                } else {
                    echo '<span>فرایند سفارش تکمیل شده است.</span>';
                }
            }

            echo '</form>';
            echo '</div>';
        }

        if ( empty( $visible_store_ids ) ) {
            echo 'شناسه فروشگاه برای این اقلام ثبت نشده است.';
        }

        echo '</td>';

        if ( $is_admin ) {
            echo '<td>';

            $checkout_expiry = absint(
                $order->get_meta( '_motomarket_checkout_expiry_timestamp', true )
            );
            $legacy_bacs_expiry = absint(
                $order->get_meta( '_motomarket_bacs_expiry_timestamp', true )
            );
            $is_bacs = 'bacs' === $order->get_payment_method();
            $manual_review = $is_bacs && 'yes' === $order->get_meta(
                '_motomarket_bacs_manual_review',
                true
            );
            $payment_confirmed = motomarket_order_payment_is_confirmed( $order )
                || ( ! $is_bacs && $order->get_date_paid() );
            $deadline = motomarket_order_payment_deadline( $order );

            if ( $checkout_expiry || ( $legacy_bacs_expiry && $is_bacs ) ) {
                echo esc_html( $checkout_expiry ? 'مهلت پرداخت: سه ساعت از زمان ثبت سفارش' : 'مهلت قدیمی پرداخت BACS: ۲۴ ساعت از زمان ثبت سفارش' );

                if ( $deadline && ! $payment_confirmed ) {
                    echo esc_html( ' (تا ' . wp_date( 'Y-m-d H:i', $deadline ) . ')' );
                }

                echo '<br>';

                if ( $manual_review ) {
                    echo '<strong>بررسی دستی فعال است؛ مهلت پرداخت تا پایان بررسی متوقف است.</strong><br>';
                } elseif ( ! $payment_confirmed ) {
                    echo 'لغو خودکار پس از پایان مهلت فعال است.<br>';
                }
            } else {
                echo '—';
            }

            if ( 'yes' === $order->get_meta( '_motomarket_payment_unconfirmed_paid_status', true ) && ! $payment_confirmed ) {
                echo '<div class="notice notice-warning inline"><p>وضعیت این سفارش بدون تأیید پرداخت تغییر کرده و موجودی کم نشده است. یادداشت‌های سفارش را ببینید.</p></div>';
            }

            if ( $is_bacs && ! $payment_confirmed && null === motomarket_bacs_confirmation_error( $order ) ) {
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:8px;">';
                echo '<input type="hidden" name="action" value="motomarket_confirm_bacs_payment">';
                echo '<input type="hidden" name="order_id" value="' . esc_attr( $order->get_id() ) . '">';
                wp_nonce_field( 'motomarket_confirm_bacs_payment_' . $order->get_id() );
                echo '<button type="submit" class="button button-primary">تأیید پرداخت</button>';
                echo '</form>';
            }

            if (
                $is_bacs
                && ( $checkout_expiry || $legacy_bacs_expiry )
                && 'on-hold' === $order->get_status()
                && ! $payment_confirmed
            ) {
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:8px;">';
                echo '<input type="hidden" name="action" value="motomarket_toggle_bacs_manual_review">';
                echo '<input type="hidden" name="order_id" value="' . esc_attr( $order->get_id() ) . '">';
                echo '<input type="hidden" name="manual_review" value="' . ( $manual_review ? 'no' : 'yes' ) . '">';

                wp_nonce_field(
                    'motomarket_bacs_manual_review_' . $order->get_id()
                );

                if ( $manual_review ) {
                    echo '<button type="submit" class="button">برداشتن علامت بررسی دستی</button>';
                } else {
                    echo '<button type="submit" class="button">ثبت علامت بررسی مدیر</button>';
                }

                echo '</form>';
            } elseif ( $payment_confirmed ) {
                echo '<span>پرداخت تأیید شده؛ مهلت لغو دیگر اعمال نمی‌شود.</span>';
            }

            echo '</td>';
        }

        echo '</tr>';
    }

    echo '</tbody></table>';

    if ( $orders->max_num_pages > 1 ) {
        echo '<div class="tablenav"><div class="tablenav-pages">';
        echo wp_kses_post(
            paginate_links(
                array(
                    'base'      => add_query_arg( 'paged', '%#%' ),
                    'format'    => '',
                    'current'   => $paged,
                    'total'     => $orders->max_num_pages,
                    'prev_text' => 'قبلی',
                    'next_text' => 'بعدی',
                )
            )
        );
        echo '</div></div>';
    }

    echo '</div>';
}

/**
 * Register the dedicated order management menu.
 */
function motomarket_register_vendor_orders_menu() {
    add_menu_page(
        'مدیریت سفارش‌ها',
        'مدیریت سفارش‌ها',
        'motomarket_access_order_management',
        'motomarket-orders',
        'motomarket_render_vendor_orders_page',
        'dashicons-clipboard',
        56
    );
}
add_action( 'admin_menu', 'motomarket_register_vendor_orders_menu', 20 );


/**
 * Backfill missing order-level store indexes from historical order-item metadata.
 * Admin-only, manually triggered, and HPOS compatible.
 */
function motomarket_backfill_order_store_indexes() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html( 'شما اجازه اجرای این عملیات را ندارید.' ) );
    }

    check_admin_referer( 'motomarket_backfill_order_store_indexes' );

    if ( ! function_exists( 'wc_get_orders' ) ) {
        wp_die( esc_html( 'ووکامرس در دسترس نیست.' ) );
    }

    $page             = 1;
    $updated_orders   = 0;
    $order_statuses   = array_keys( wc_get_order_statuses() );
    $order_types      = wc_get_order_types( 'view-orders' );

    do {
        $result = wc_get_orders(
            array(
                'status'   => $order_statuses,
                'type'     => $order_types,
                'limit'    => 100,
                'page'     => $page,
                'paginate' => true,
                'orderby'  => 'date',
                'order'    => 'DESC',
                'return'   => 'objects',
            )
        );

        if ( empty( $result->orders ) ) {
            break;
        }

        foreach ( $result->orders as $order ) {
            if ( ! $order instanceof WC_Order ) {
                continue;
            }

            $changed = false;

            foreach ( $order->get_items( 'line_item' ) as $item ) {
                $store_id = absint(
                    $item->get_meta( '_motomarket_shop_id', true )
                );

                if (
                    ! $store_id
                    || 'motomarket_shop' !== get_post_type( $store_id )
                ) {
                    continue;
                }

                $meta_key = '_motomarket_store_' . $store_id;
                $existing = $order->get_meta( $meta_key, true );

                // Never overwrite an existing order-level value.
                if ( '' !== (string) $existing ) {
                    continue;
                }

                $order->update_meta_data( $meta_key, 'yes' );
                $changed = true;
            }

            if ( $changed ) {
                $order->save();
                $updated_orders++;
            }
        }

        $page++;
    } while ( $page <= (int) $result->max_num_pages );

    $redirect = add_query_arg(
        array(
            'page'                => 'motomarket-orders',
            'motomarket_backfill' => $updated_orders,
        ),
        admin_url( 'admin.php' )
    );

    wp_safe_redirect( $redirect );
    exit;
}
add_action(
    'admin_post_motomarket_backfill_order_store_indexes',
    'motomarket_backfill_order_store_indexes'
);


/**
 * Return the approved per-store order workflow labels.
 */
function motomarket_get_store_order_statuses() {
    return array(
        'new'          => 'سفارش جدید',
        'preparing'    => 'در حال آماده‌سازی',
        'ready_to_ship'=> 'آماده ارسال',
        'shipped'      => 'ارسال شده',
        'delivered'    => 'تحویل شده',
    );
}

/**
 * Update one store's order status.
 * Vendors may move one step forward; administrators have full control.
 * This only changes store-specific order metadata, not WooCommerce order/payment status.
 */
function motomarket_update_store_order_status() {
    if ( ! current_user_can( 'motomarket_access_order_management' ) ) {
        wp_die( esc_html( 'شما اجازه انجام این عملیات را ندارید.' ) );
    }

    $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
    $store_id = isset( $_POST['store_id'] ) ? absint( $_POST['store_id'] ) : 0;
    $target_status = isset( $_POST['target_status'] )
        ? sanitize_key( wp_unslash( $_POST['target_status'] ) )
        : '';

    check_admin_referer(
        'motomarket_update_store_order_status_' . $order_id . '_' . $store_id
    );

    if ( ! $order_id || ! $store_id || 'motomarket_shop' !== get_post_type( $store_id ) ) {
        wp_die( esc_html( 'اطلاعات سفارش یا فروشگاه معتبر نیست.' ) );
    }

    if ( ! function_exists( 'wc_get_order' ) ) {
        wp_die( esc_html( 'ووکامرس در دسترس نیست.' ) );
    }

    $order = wc_get_order( $order_id );

    if ( ! $order instanceof WC_Order ) {
        wp_die( esc_html( 'سفارش موردنظر پیدا نشد.' ) );
    }

    if ( in_array( $order->get_status(), array( 'cancelled', 'refunded', 'failed' ), true ) ) {
        wp_die( esc_html( 'سفارش لغو، مسترد یا ناموفق است و امکان تغییر وضعیت فروشگاه را ندارد.' ) );
    }

    $store_has_order_item = false;

    foreach ( $order->get_items( 'line_item' ) as $item ) {
        if (
            absint( $item->get_meta( '_motomarket_shop_id', true ) )
            === $store_id
        ) {
            $store_has_order_item = true;
            break;
        }
    }

    if ( ! $store_has_order_item ) {
        wp_die( esc_html( 'این فروشگاه در سفارش موردنظر کالایی ندارد.' ) );
    }

    $is_admin = current_user_can( 'manage_options' );

    if ( ! $is_admin ) {
        $user = wp_get_current_user();
        $owned_store_ids = motomarket_get_vendor_store_ids( $user->ID );

        if (
            ! in_array( 'motomarket_vendor', (array) $user->roles, true )
            || ! in_array( $store_id, $owned_store_ids, true )
            || ! user_can( $user, 'motomarket_manage_own_orders' )
        ) {
            wp_die( esc_html( 'شما اجازه مدیریت سفارش این فروشگاه را ندارید.' ), '', array( 'response' => 403 ) );
        }

        // M1: a vendor works only on paid orders it may see.
        if ( ! motomarket_order_visible_to_vendor( $order ) ) {
            wp_die( esc_html( 'این سفارش هنوز پرداخت‌شده و قابل پردازش نیست؛ فروشنده فقط سفارش‌های در حال انجام و تکمیل‌شده را مدیریت می‌کند.' ), '', array( 'response' => 403 ) );
        }
    }

    $status_options = motomarket_get_store_order_statuses();

    if ( ! isset( $status_options[ $target_status ] ) ) {
        wp_die( esc_html( 'وضعیت انتخاب‌شده معتبر نیست.' ) );
    }

    $meta_key = '_motomarket_store_status_' . $store_id;
    $current_status = $order->get_meta( $meta_key, true );

    if ( ! isset( $status_options[ $current_status ] ) ) {
        $current_status = 'new';
    }

    if ( ! $is_admin ) {
        $status_keys = array_keys( $status_options );
        $current_index = array_search( $current_status, $status_keys, true );
        $expected_next_status = (
            false !== $current_index && isset( $status_keys[ $current_index + 1 ] )
        ) ? $status_keys[ $current_index + 1 ] : '';

        if ( ! $expected_next_status || $target_status !== $expected_next_status ) {
            wp_die( esc_html( 'فروشنده فقط مجاز است سفارش را دقیقاً یک مرحله به جلو منتقل کند.' ) );
        }
    }

    $order->update_meta_data( $meta_key, $target_status );
    $order->save();

    $redirect = add_query_arg(
        array(
            'page'                    => 'motomarket-orders',
            'motomarket_status_updated' => 1,
        ),
        admin_url( 'admin.php' )
    );

    wp_safe_redirect( $redirect );
    exit;
}
add_action(
    'admin_post_motomarket_update_store_order_status',
    'motomarket_update_store_order_status'
);


/* MotoMarket: checkout origin, 3-hour payment deadline and reserved stock. */

function motomarket_mark_checkout_origin( $order ) {
    if ( ! $order instanceof WC_Order ) {
        return;
    }

    $order->update_meta_data( '_motomarket_checkout_origin', 'yes' );
    $order->save();
}
add_action( 'woocommerce_checkout_order_created', 'motomarket_mark_checkout_origin', 10, 1 );
add_action( 'woocommerce_store_api_checkout_order_processed', 'motomarket_mark_checkout_origin', 10, 1 );


/* Reserve stock internally for 180 minutes without changing WooCommerce's global setting. */
function motomarket_checkout_stock_reservation_minutes( $minutes, $order ) {
    if (
        $order instanceof WC_Order
        && in_array( $order->get_created_via(), array( 'checkout', 'store-api' ), true )
    ) {
        return 180;
    }

    return $minutes;
}
add_filter( 'woocommerce_order_hold_stock_minutes', 'motomarket_checkout_stock_reservation_minutes', 10, 2 );


/* Prevent WooCommerce's default unpaid-order cancellation only for marked MotoMarket orders. */
function motomarket_keep_checkout_order_until_custom_expiry( $should_cancel, $order ) {
    if (
        $order instanceof WC_Order
        && 'yes' === $order->get_meta( '_motomarket_checkout_origin', true )
    ) {
        return false;
    }

    return $should_cancel;
}
add_filter( 'woocommerce_cancel_unpaid_order', 'motomarket_keep_checkout_order_until_custom_expiry', 10, 2 );


/*
 * Payment deadline helpers (H2, L6 and the manual-review pause, 2026-12-19).
 *
 * The deadline is stored in _motomarket_checkout_expiry_timestamp (new orders)
 * or _motomarket_bacs_expiry_timestamp (legacy BACS orders). While an
 * administrator reviews a BACS payment (_motomarket_bacs_manual_review = yes)
 * the clock is paused: the expiry callback does not cancel. When the review
 * ends, the stored deadline moves forward by the paused time, so the order
 * keeps exactly the time it had left. Existing scheduled actions are never
 * cancelled, deleted or run by this code; an action that fires before the
 * moved deadline only schedules one follow-up action at the new deadline.
 */
function motomarket_order_payment_deadline_key( $order ) {
    if ( absint( $order->get_meta( '_motomarket_checkout_expiry_timestamp', true ) ) ) {
        return '_motomarket_checkout_expiry_timestamp';
    }

    if (
        'bacs' === $order->get_payment_method()
        && absint( $order->get_meta( '_motomarket_bacs_expiry_timestamp', true ) )
    ) {
        return '_motomarket_bacs_expiry_timestamp';
    }

    return '';
}

function motomarket_order_payment_deadline( $order ) {
    $key = motomarket_order_payment_deadline_key( $order );

    return $key ? absint( $order->get_meta( $key, true ) ) : 0;
}

function motomarket_order_in_manual_review( $order ) {
    return 'bacs' === $order->get_payment_method()
        && 'yes' === $order->get_meta( '_motomarket_bacs_manual_review', true );
}

function motomarket_order_payment_is_confirmed( $order ) {
    return 'yes' === $order->get_meta( '_motomarket_payment_confirmed', true );
}

/**
 * Make sure one pending expiry action exists at the order's current deadline.
 * Only schedules; it never runs, cancels or deletes an action.
 */
function motomarket_ensure_order_expiry_action( $order ) {
    if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
        return;
    }

    $key = motomarket_order_payment_deadline_key( $order );

    if ( ! $key ) {
        return;
    }

    $hook = '_motomarket_checkout_expiry_timestamp' === $key
        ? 'motomarket_expire_unpaid_checkout_order'
        : 'motomarket_expire_unpaid_bacs_order';
    $args = array( 'order_id' => $order->get_id() );

    $pending = as_get_scheduled_actions(
        array(
            'hook'     => $hook,
            'args'     => $args,
            'group'    => 'motomarket',
            'status'   => ActionScheduler_Store::STATUS_PENDING,
            'per_page' => 1,
        ),
        'ids'
    );

    if ( ! empty( $pending ) ) {
        return;
    }

    as_schedule_single_action( max( time(), motomarket_order_payment_deadline( $order ) ), $hook, $args, 'motomarket' );
}


/* New checkout orders receive one fixed deadline: creation time + 180 minutes. */
function motomarket_schedule_checkout_order_expiry( $order ) {
    if (
        ! $order instanceof WC_Order
        || 'yes' !== $order->get_meta( '_motomarket_checkout_origin', true )
        || ! function_exists( 'as_schedule_single_action' )
        // L6: nothing to expire once paid, outside the unpaid states, or while paused.
        || motomarket_order_payment_is_confirmed( $order )
        || ! $order->has_status( array( 'pending', 'on-hold' ) )
        || motomarket_order_in_manual_review( $order )
    ) {
        return;
    }

    $expiry = absint(
        $order->get_meta( '_motomarket_checkout_expiry_timestamp', true )
    );

    // Preserve legacy BACS orders that already have their original 24-hour deadline.
    if (
        ! $expiry
        && 'bacs' === $order->get_payment_method()
        && absint( $order->get_meta( '_motomarket_bacs_expiry_timestamp', true ) )
    ) {
        return;
    }

    if ( ! $expiry ) {
        $created = $order->get_date_created();

        if ( ! $created ) {
            return;
        }

        $expiry = $created->getTimestamp() + ( 180 * MINUTE_IN_SECONDS );
        $order->update_meta_data( '_motomarket_checkout_expiry_timestamp', $expiry );
        $order->save();
    }

    $hook  = 'motomarket_expire_unpaid_checkout_order';
    $args  = array( 'order_id' => $order->get_id() );
    $group = 'motomarket';

    if (
        function_exists( 'as_has_scheduled_action' )
        && as_has_scheduled_action( $hook, $args, $group )
    ) {
        return;
    }

    as_schedule_single_action(
        max( time(), $expiry ),
        $hook,
        $args,
        $group,
        true
    );
}
add_action( 'woocommerce_checkout_order_created', 'motomarket_schedule_checkout_order_expiry', 20, 1 );
add_action( 'woocommerce_store_api_checkout_order_processed', 'motomarket_schedule_checkout_order_expiry', 20, 1 );


/*
 * Schedule defensively after later status transitions, using the original
 * creation timestamp. L6: only a move into an unpaid state (pending, on-hold)
 * of an unconfirmed order outside manual review can need an expiry action;
 * every other transition (paid, completed, cancelled, refunded, ...) used to
 * leave a pointless action behind and is now ignored.
 */
function motomarket_handle_checkout_order_status_change( $order_id, $from, $to, $order ) {
    if ( ! function_exists( 'wc_get_order' ) || ! in_array( $to, array( 'pending', 'on-hold' ), true ) ) {
        return;
    }

    $order = wc_get_order( $order_id );

    if (
        $order instanceof WC_Order
        && ! motomarket_order_payment_is_confirmed( $order )
        && ! motomarket_order_in_manual_review( $order )
    ) {
        motomarket_schedule_checkout_order_expiry( $order );

        if (
            'on-hold' === $to
            && 'bacs' === $order->get_payment_method()
            && ! absint( $order->get_meta( '_motomarket_checkout_expiry_timestamp', true ) )
        ) {
            motomarket_schedule_bacs_order_expiry( $order );
        }
    }
}
add_action( 'woocommerce_order_status_changed', 'motomarket_handle_checkout_order_status_change', 20, 4 );


/*
 * Expire unpaid marked orders at their deadline (MM-PAY-05: pending and on-hold
 * only). The manual-review flag pauses the clock (decision 2026-12-19); a
 * deadline moved forward after a review gets one follow-up action.
 */
function motomarket_expire_unpaid_checkout_order( $order_id ) {
    if ( ! function_exists( 'wc_get_order' ) ) {
        return;
    }

    $order = wc_get_order( absint( $order_id ) );

    if ( ! $order instanceof WC_Order ) {
        return;
    }

    $expiry = absint(
        $order->get_meta( '_motomarket_checkout_expiry_timestamp', true )
    );

    if (
        'yes' !== $order->get_meta( '_motomarket_checkout_origin', true )
        || ! $expiry
        || 'yes' === $order->get_meta( '_motomarket_payment_confirmed', true )
        // Only unpaid states are cancelled. Processing/completed orders may have been
        // confirmed manually (BACS) or be unpaid by design (COD); never cancel them here.
        || ! in_array( $order->get_status(), array( 'pending', 'on-hold' ), true )
        // Paused while an administrator reviews the BACS payment.
        || motomarket_order_in_manual_review( $order )
    ) {
        return;
    }

    if ( time() < $expiry ) {
        // The deadline was moved forward (review ended): wait for the new one.
        motomarket_ensure_order_expiry_action( $order );
        return;
    }

    $order->update_status(
        'cancelled',
        'لغو خودکار: مهلت سه‌ساعته پرداخت سفارش بدون ثبت پرداخت موفق پایان یافت.'
    );
}
add_action( 'motomarket_expire_unpaid_checkout_order', 'motomarket_expire_unpaid_checkout_order', 10, 1 );


/* Mark payment only when WooCommerce accepts the order for payment completion. */
function motomarket_mark_checkout_payment_confirmed( $valid_statuses, $order ) {
    if (
        $order instanceof WC_Order
        && 'yes' === $order->get_meta( '_motomarket_checkout_origin', true )
    ) {
        $allowed_checkout_payment_statuses = array( 'pending', 'on-hold' );

        if ( ! $order->has_status( $allowed_checkout_payment_statuses ) ) {
            return array();
        }

        // D21: a BACS payment is confirmed only by the dedicated action
        // (motomarket_confirm_bacs_payment_for_order). BACS never calls
        // payment_complete() itself, so any other caller (REST set_paid,
        // another plugin) must not mark the order as paid or reduce stock.
        if (
            'bacs' === $order->get_payment_method()
            && (
                ! isset( $GLOBALS['motomarket_manual_payment_confirmation'] )
                || absint( $GLOBALS['motomarket_manual_payment_confirmation'] ) !== $order->get_id()
            )
        ) {
            return array();
        }

        $expiry = absint(
            $order->get_meta( '_motomarket_checkout_expiry_timestamp', true )
        );

        if ( ! $expiry && 'bacs' === $order->get_payment_method() ) {
            $expiry = absint(
                $order->get_meta( '_motomarket_bacs_expiry_timestamp', true )
            );
        }

        if ( ! $expiry ) {
            $created = $order->get_date_created();

            if ( ! $created ) {
                return array();
            }

            $expiry = $created->getTimestamp() + ( 180 * MINUTE_IN_SECONDS );
        }

        // An administrator's manual BACS confirmation was already checked by
        // motomarket_bacs_confirmation_error() (deadline or active review).
        $manual = isset( $GLOBALS['motomarket_manual_payment_confirmation'] )
            && absint( $GLOBALS['motomarket_manual_payment_confirmation'] ) === $order->get_id();

        if ( time() >= $expiry && ! $manual ) {
            return array();
        }

        $order->update_meta_data( '_motomarket_payment_confirmed', 'yes' );

        return $allowed_checkout_payment_statuses;
    }

    return $valid_statuses;
}
add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', 'motomarket_mark_checkout_payment_confirmed', 1000, 2 );


/* Actual stock reduction is allowed only after WooCommerce records successful payment. */
function motomarket_gate_checkout_order_stock_reduction( $reduce_stock, $order_id ) {
    if ( ! $reduce_stock || ! function_exists( 'wc_get_order' ) ) {
        return $reduce_stock;
    }

    $order = wc_get_order( absint( $order_id ) );

    if (
        ! $order instanceof WC_Order
        || 'yes' !== $order->get_meta( '_motomarket_checkout_origin', true )
    ) {
        return $reduce_stock;
    }

    return 'yes' === $order->get_meta( '_motomarket_payment_confirmed', true );
}
add_filter( 'woocommerce_payment_complete_reduce_order_stock', 'motomarket_gate_checkout_order_stock_reduction', 10, 2 );


/* Keep WooCommerce's reserved-stock rows alive for unpaid MotoMarket checkout orders. */
function motomarket_release_stock_for_order_with_reservation_policy( $order ) {
    if ( ! function_exists( 'wc_get_order' ) || ! function_exists( 'wc_release_stock_for_order' ) ) {
        return;
    }

    $order = $order instanceof WC_Order ? $order : wc_get_order( $order );

    if ( ! $order instanceof WC_Order ) {
        return;
    }

    $hook = current_filter();

    if ( 'yes' === $order->get_meta( '_motomarket_checkout_origin', true ) ) {
        $always_release = in_array(
            $hook,
            array(
                'woocommerce_checkout_order_exception',
                'woocommerce_order_status_cancelled',
                'woocommerce_order_status_failed',
            ),
            true
        );

        $payment_confirmed = 'yes' === $order->get_meta( '_motomarket_payment_confirmed', true );

        if ( ! $always_release && ! $payment_confirmed ) {
            return;
        }
    }

    wc_release_stock_for_order( $order );
}


/* WooCommerce registers its stock hooks before woocommerce_loaded; replace only its release callbacks. */
function motomarket_install_reserved_stock_release_policy() {
    $hooks = array(
        'woocommerce_checkout_order_exception' => 10,
        'woocommerce_payment_complete'         => 11,
        'woocommerce_order_status_cancelled'   => 11,
        'woocommerce_order_status_failed'      => 11,
        'woocommerce_order_status_completed'   => 11,
        'woocommerce_order_status_processing'  => 11,
        'woocommerce_order_status_on-hold'     => 11,
    );

    foreach ( $hooks as $hook => $priority ) {
        remove_action( $hook, 'wc_release_stock_for_order', $priority );
        add_action( $hook, 'motomarket_release_stock_for_order_with_reservation_policy', $priority, 1 );
    }
}
add_action( 'woocommerce_loaded', 'motomarket_install_reserved_stock_release_policy', 20 );


/* Legacy BACS 24-hour expiry is retained only for old orders without the new 3-hour deadline. */
function motomarket_schedule_bacs_order_expiry( $order ) {
    if (
        ! $order instanceof WC_Order
        || 'yes' !== $order->get_meta( '_motomarket_checkout_origin', true )
        || 'bacs' !== $order->get_payment_method()
        || 'on-hold' !== $order->get_status()
        || $order->is_paid()
        || $order->get_date_paid()
        || motomarket_order_payment_is_confirmed( $order )
        || motomarket_order_in_manual_review( $order )
        || absint( $order->get_meta( '_motomarket_checkout_expiry_timestamp', true ) )
        || ! function_exists( 'as_schedule_single_action' )
    ) {
        return;
    }

    $expiry = absint( $order->get_meta( '_motomarket_bacs_expiry_timestamp', true ) );

    if ( ! $expiry ) {
        $created = $order->get_date_created();

        if ( ! $created ) {
            return;
        }

        $expiry = $created->getTimestamp() + DAY_IN_SECONDS;
        $order->update_meta_data( '_motomarket_bacs_expiry_timestamp', $expiry );
        $order->save();
    }

    $hook  = 'motomarket_expire_unpaid_bacs_order';
    $args  = array( 'order_id' => $order->get_id() );
    $group = 'motomarket';

    if (
        function_exists( 'as_has_scheduled_action' )
        && as_has_scheduled_action( $hook, $args, $group )
    ) {
        return;
    }

    as_schedule_single_action( max( time(), $expiry ), $hook, $args, $group, true );
}


function motomarket_expire_unpaid_bacs_order( $order_id ) {
    if ( ! function_exists( 'wc_get_order' ) ) {
        return;
    }

    $order = wc_get_order( absint( $order_id ) );

    if ( ! $order instanceof WC_Order ) {
        return;
    }

    $expiry = absint( $order->get_meta( '_motomarket_bacs_expiry_timestamp', true ) );

    if (
        'yes' !== $order->get_meta( '_motomarket_checkout_origin', true )
        || ! $expiry
        || absint( $order->get_meta( '_motomarket_checkout_expiry_timestamp', true ) )
        || 'bacs' !== $order->get_payment_method()
        || 'on-hold' !== $order->get_status()
        || $order->is_paid()
        || $order->get_date_paid()
        || motomarket_order_payment_is_confirmed( $order )
        || motomarket_order_in_manual_review( $order )
    ) {
        return;
    }

    if ( time() < $expiry ) {
        motomarket_ensure_order_expiry_action( $order );
        return;
    }

    $order->update_status(
        'cancelled',
        'لغو خودکار: مهلت ۲۴ ساعته پرداخت سفارش قدیمی BACS بدون تأیید پرداخت پایان یافت.'
    );
}
add_action( 'motomarket_expire_unpaid_bacs_order', 'motomarket_expire_unpaid_bacs_order', 10, 1 );


/*
 * Administrator review of a BACS payment (decision 2026-12-19): while the flag
 * is set the payment deadline is paused; when it is removed the deadline moves
 * forward by the paused time. Starting a review is only possible before the
 * deadline. Existing scheduled actions are never cancelled or run here.
 */
function motomarket_toggle_bacs_manual_review() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html( 'شما اجازه انجام این عملیات را ندارید.' ), '', array( 'response' => 403 ) );
    }

    $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

    check_admin_referer( 'motomarket_bacs_manual_review_' . $order_id );

    if ( ! $order_id || ! function_exists( 'wc_get_order' ) ) {
        wp_die( esc_html( 'شناسه سفارش معتبر نیست.' ), '', array( 'response' => 400 ) );
    }

    $order    = wc_get_order( $order_id );
    $deadline = $order instanceof WC_Order ? motomarket_order_payment_deadline( $order ) : 0;

    if (
        ! $order instanceof WC_Order
        || ! $deadline
        || 'yes' !== $order->get_meta( '_motomarket_checkout_origin', true )
        || 'bacs' !== $order->get_payment_method()
        || 'on-hold' !== $order->get_status()
        || $order->is_paid()
        || $order->get_date_paid()
        || motomarket_order_payment_is_confirmed( $order )
    ) {
        wp_die( esc_html( 'این سفارش شرایط تغییر وضعیت بررسی دستی را ندارد.' ), '', array( 'response' => 409 ) );
    }

    $manual_review = isset( $_POST['manual_review'] )
        ? sanitize_key( wp_unslash( $_POST['manual_review'] ) )
        : '';
    $in_review     = motomarket_order_in_manual_review( $order );
    $user          = wp_get_current_user();

    if ( 'yes' === $manual_review && ! $in_review ) {
        if ( time() >= $deadline ) {
            wp_die( esc_html( 'مهلت پرداخت این سفارش تمام شده است؛ بررسی دستی فقط پیش از پایان مهلت شروع می‌شود.' ), '', array( 'response' => 409 ) );
        }

        $order->update_meta_data( '_motomarket_bacs_manual_review', 'yes' );
        $order->update_meta_data( '_motomarket_manual_review_started', time() );
        $order->update_meta_data( '_motomarket_manual_review_by', $user->ID );
        $order->add_order_note( sprintf( 'بررسی دستی پرداخت BACS توسط %s شروع شد؛ مهلت پرداخت تا پایان بررسی متوقف است.', $user->user_login ) );
        $order->save();
    } elseif ( 'no' === $manual_review && $in_review ) {
        motomarket_end_manual_review( $order, sprintf( 'بررسی دستی پرداخت BACS توسط %s پایان یافت', $user->user_login ) );
    } else {
        wp_die( esc_html( 'درخواست بررسی دستی معتبر نیست.' ), '', array( 'response' => 400 ) );
    }

    $redirect = add_query_arg(
        array(
            'page' => 'motomarket-orders',
            'motomarket_bacs_review_updated' => 1,
        ),
        admin_url( 'admin.php' )
    );

    wp_safe_redirect( $redirect );
    exit;
}
add_action( 'admin_post_motomarket_toggle_bacs_manual_review', 'motomarket_toggle_bacs_manual_review' );

/**
 * End a manual review. Unless the payment was confirmed, move the deadline
 * forward by the paused time and make sure an expiry action exists for it.
 */
function motomarket_end_manual_review( $order, $note_prefix, $confirmed = false ) {
    $started = absint( $order->get_meta( '_motomarket_manual_review_started', true ) );
    $key     = motomarket_order_payment_deadline_key( $order );
    $paused  = $started ? max( 0, time() - $started ) : 0;

    $order->delete_meta_data( '_motomarket_bacs_manual_review' );
    $order->delete_meta_data( '_motomarket_manual_review_started' );
    $order->delete_meta_data( '_motomarket_manual_review_by' );

    if ( ! $confirmed && $key && $paused ) {
        $deadline = absint( $order->get_meta( $key, true ) );

        if ( '' === (string) $order->get_meta( '_motomarket_original_expiry_timestamp', true ) ) {
            $order->update_meta_data( '_motomarket_original_expiry_timestamp', $deadline );
        }

        $order->update_meta_data( $key, $deadline + $paused );
        $order->update_meta_data(
            '_motomarket_manual_review_paused_seconds',
            absint( $order->get_meta( '_motomarket_manual_review_paused_seconds', true ) ) + $paused
        );
        $order->add_order_note(
            sprintf(
                '%s؛ مهلت پرداخت به اندازه زمان توقف (%d دقیقه) جلو رفت و تا %s ادامه دارد.',
                $note_prefix,
                (int) ceil( $paused / MINUTE_IN_SECONDS ),
                wp_date( 'Y-m-d H:i', $deadline + $paused )
            )
        );
    } elseif ( ! $confirmed ) {
        $order->add_order_note( $note_prefix . '.' );
    }

    $order->save();

    if ( ! $confirmed ) {
        motomarket_ensure_order_expiry_action( $order );
    }
}


/*
 * H2 + D21 (decisions 2026-12-19): manual confirmation of a BACS payment.
 *
 * The ONLY way to confirm a BACS payment is the dedicated "تأیید پرداخت"
 * action of an authorised manager (manage_woocommerce + nonce): the button on
 * the MotoMarket orders page or the order action on the WooCommerce order
 * screen. A manual status change to Processing/Completed is NOT a payment
 * confirmation (D21): it is recorded with a warning flag, stock is not
 * reduced, the order stays hidden from vendors and can be confirmed later
 * with the dedicated action. Confirmation runs under a per-order lock, so a
 * double click or simultaneous requests confirm once and reduce stock once.
 * COD is not involved and stays disabled.
 */

/**
 * Per-order lock for payment confirmation (atomic INSERT IGNORE on a unique
 * option_name, the same technique as the OTP lock). Returns the lock name, or
 * '' when another request holds it. A lock older than 30 seconds is stale.
 */
function motomarket_payment_lock( $order_id ) {
    global $wpdb;

    $name = 'motomarket_lock_pay_' . absint( $order_id );
    $now  = time();

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    $got = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $name, (string) $now ) );

    if ( 1 === (int) $got ) {
        return $name;
    }

    // Take over a stale lock left by a crashed request (compare-and-swap on the old value).
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    $held = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );

    if ( $held && $now - $held > 30 ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $swapped = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $now, $name, (string) $held ) );

        if ( 1 === (int) $swapped ) {
            return $name;
        }
    }

    return '';
}

function motomarket_payment_unlock( $name ) {
    global $wpdb;

    if ( $name ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
    }
}

/**
 * Load an order from the database, not from this request's object cache.
 */
function motomarket_fresh_order( $order_id ) {
    $order_id = absint( $order_id );

    if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) && function_exists( 'wc_get_container' ) ) {
        try {
            wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
        } catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
            // Cache not available: fall through.
        }
    }

    wp_cache_delete( $order_id, 'posts' );
    wp_cache_delete( $order_id, 'post_meta' );
    wp_cache_delete( 'order-' . $order_id, 'orders' );

    return wc_get_order( $order_id );
}

/**
 * Whether the order's status was moved to a paid status by hand without a
 * confirmed payment (D21 warning flag).
 */
function motomarket_order_has_unconfirmed_paid_status( $order ) {
    return 'yes' === $order->get_meta( '_motomarket_payment_unconfirmed_paid_status', true );
}

/**
 * Why this order cannot be confirmed now, or null when it can.
 *
 * Confirmable: a checkout BACS order, not yet confirmed, either
 * - pending or on-hold: deadline not passed, or the manual review is active; or
 * - processing or completed with the "status changed without confirmation"
 *   flag (D21; such an order is no longer subject to the unpaid-order expiry);
 * and in both cases with enough stock when backorders are not allowed.
 *
 * @param WC_Order $order Order.
 * @return WP_Error|null
 */
function motomarket_bacs_confirmation_error( $order ) {
    if ( ! $order instanceof WC_Order ) {
        return new WP_Error( 'motomarket_payment_no_order', 'سفارش پیدا نشد.', array( 'status' => 404 ) );
    }

    if (
        'yes' !== $order->get_meta( '_motomarket_checkout_origin', true )
        || 'bacs' !== $order->get_payment_method()
    ) {
        return new WP_Error( 'motomarket_payment_not_bacs', 'تأیید دستی فقط برای سفارش‌های BACS ثبت‌شده از صفحه پرداخت است.', array( 'status' => 409 ) );
    }

    if ( motomarket_order_payment_is_confirmed( $order ) ) {
        return new WP_Error( 'motomarket_payment_already_confirmed', 'پرداخت این سفارش قبلاً تأیید شده است.', array( 'status' => 409 ) );
    }

    $flagged_paid_status = $order->has_status( array( 'processing', 'completed' ) ) && motomarket_order_has_unconfirmed_paid_status( $order );

    if ( ! $flagged_paid_status ) {
        if ( ! $order->has_status( array( 'pending', 'on-hold' ) ) ) {
            return new WP_Error(
                'motomarket_payment_wrong_status',
                sprintf( 'این سفارش در وضعیت «%s» قابل تأیید پرداخت نیست.', wc_get_order_status_name( $order->get_status() ) ),
                array( 'status' => 409 )
            );
        }

        if ( $order->get_date_paid() ) {
            return new WP_Error( 'motomarket_payment_already_confirmed', 'پرداخت این سفارش قبلاً ثبت شده است.', array( 'status' => 409 ) );
        }

        $deadline = motomarket_order_payment_deadline( $order );

        if ( $deadline && time() >= $deadline && ! motomarket_order_in_manual_review( $order ) ) {
            return new WP_Error( 'motomarket_payment_deadline_passed', 'مهلت پرداخت این سفارش تمام شده و علامت بررسی دستی ندارد؛ تأیید پرداخت ممکن نیست.', array( 'status' => 409 ) );
        }
    }

    // The stock reservation may have lapsed: never confirm into negative stock.
    foreach ( $order->get_items( 'line_item' ) as $item ) {
        $product = $item->get_product();

        if (
            $product instanceof WC_Product
            && $product->managing_stock()
            && ! $product->backorders_allowed()
            && (float) $product->get_stock_quantity() < (float) $item->get_quantity()
        ) {
            return new WP_Error(
                'motomarket_payment_no_stock',
                sprintf( 'موجودی کافی نیست: %1$s (موجودی %2$s، تعداد سفارش %3$s). پرداخت تأیید نشد.', $product->get_name(), wc_stock_amount( $product->get_stock_quantity() ), wc_stock_amount( $item->get_quantity() ) ),
                array( 'status' => 409 )
            );
        }
    }

    return null;
}

/**
 * Confirm a BACS payment (the dedicated action). Locked per order, re-reads
 * the order from the database inside the lock, then:
 * - pending / on-hold: WooCommerce payment_complete() (status -> processing,
 *   date_paid, stock reduced once, reservation released);
 * - processing / completed with the D21 flag: the status is kept; the payment
 *   marker is set and WooCommerce reduces stock once and releases the
 *   reservation.
 *
 * @param int|WC_Order $order_or_id Order or order ID.
 * @param string       $via         Where the confirmation came from (order note).
 * @return true|WP_Error
 */
function motomarket_confirm_bacs_payment_for_order( $order_or_id, $via ) {
    $order_id = $order_or_id instanceof WC_Order ? $order_or_id->get_id() : absint( $order_or_id );

    if ( ! $order_id ) {
        return new WP_Error( 'motomarket_payment_no_order', 'سفارش پیدا نشد.', array( 'status' => 404 ) );
    }

    $lock = motomarket_payment_lock( $order_id );

    if ( '' === $lock ) {
        return new WP_Error( 'motomarket_payment_busy', 'درخواست دیگری برای تأیید پرداخت همین سفارش در حال انجام است. چند ثانیه بعد صفحه را تازه کنید.', array( 'status' => 409 ) );
    }

    try {
        $order = motomarket_fresh_order( $order_id );
        $error = motomarket_bacs_confirmation_error( $order );

        if ( $error ) {
            return $error;
        }

        $user    = wp_get_current_user();
        $flagged = $order->has_status( array( 'processing', 'completed' ) );

        $order->update_meta_data( '_motomarket_payment_confirmed_by', $user->ID );
        $order->update_meta_data( '_motomarket_payment_confirmed_at', time() );
        $order->update_meta_data( '_motomarket_payment_confirmed_via', $via );

        if ( $flagged ) {
            $order->update_meta_data( '_motomarket_payment_confirmed', 'yes' );
            $order->delete_meta_data( '_motomarket_payment_unconfirmed_paid_status' );

            if ( ! $order->get_date_paid( 'edit' ) ) {
                $order->set_date_paid( time() );
            }

            $order->save();
            wc_maybe_reduce_stock_levels( $order_id );

            if ( function_exists( 'wc_release_stock_for_order' ) ) {
                wc_release_stock_for_order( $order_id );
            }
        } else {
            $GLOBALS['motomarket_manual_payment_confirmation'] = $order_id;
            $order->payment_complete();
            unset( $GLOBALS['motomarket_manual_payment_confirmation'] );
        }

        $order = motomarket_fresh_order( $order_id );

        // payment_complete() returns true even when it refused the status change.
        if (
            ! $order instanceof WC_Order
            || ! motomarket_order_payment_is_confirmed( $order )
            || ! $order->has_status( wc_get_is_paid_statuses() )
            || ! $order->get_data_store()->get_stock_reduced( $order_id )
        ) {
            if ( $order instanceof WC_Order ) {
                $order->add_order_note( sprintf( 'تأیید دستی پرداخت BACS توسط %s کامل نشد؛ وضعیت، نشانگر پرداخت یا کاهش موجودی ثبت نشد. یادداشت‌های قبلی را بررسی کنید.', $user->user_login ) );
            }

            return new WP_Error( 'motomarket_payment_not_completed', 'تأیید پرداخت انجام نشد. یادداشت سفارش را ببینید.', array( 'status' => 500 ) );
        }

        $order->add_order_note(
            sprintf(
                'پرداخت BACS توسط %1$s به‌صورت دستی تأیید شد (مسیر: %2$s%3$s). موجودی یک‌بار و طبق روال WooCommerce کم شد.',
                $user->user_login,
                $via,
                $flagged ? '؛ وضعیت سفارش پیش‌تر بدون تأیید تغییر کرده بود و تغییر نکرد' : ''
            )
        );

        if ( motomarket_order_in_manual_review( $order ) ) {
            motomarket_end_manual_review( $order, 'بررسی دستی با تأیید پرداخت پایان یافت', true );
        }

        return true;
    } finally {
        motomarket_payment_unlock( $lock );
    }
}

/**
 * admin-post handler of the "confirm payment" button.
 */
function motomarket_handle_confirm_bacs_payment() {
    $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        wp_die( esc_html( 'شما اجازه تأیید پرداخت را ندارید.' ), '', array( 'response' => 403 ) );
    }

    check_admin_referer( 'motomarket_confirm_bacs_payment_' . $order_id );

    // The order is loaded inside the lock (fresh from the database).
    $result = motomarket_confirm_bacs_payment_for_order( $order_id, 'دکمه تأیید پرداخت (مدیریت سفارش‌ها)' );

    if ( is_wp_error( $result ) ) {
        $data = $result->get_error_data();
        wp_die( esc_html( $result->get_error_message() ), esc_html( 'تأیید پرداخت' ), array( 'response' => isset( $data['status'] ) ? (int) $data['status'] : 409, 'back_link' => true ) );
    }

    wp_safe_redirect( add_query_arg( array( 'page' => 'motomarket-orders', 'motomarket_payment_confirmed' => $order_id ), admin_url( 'admin.php' ) ) );
    exit;
}
add_action( 'admin_post_motomarket_confirm_bacs_payment', 'motomarket_handle_confirm_bacs_payment' );

/**
 * The same confirmation from the WooCommerce order screen ("Order actions").
 */
function motomarket_add_confirm_bacs_order_action( $actions, $order = null ) {
    if (
        $order instanceof WC_Order
        && current_user_can( 'manage_woocommerce' )
        && null === motomarket_bacs_confirmation_error( $order )
    ) {
        $actions['motomarket_confirm_bacs_payment'] = 'تأیید پرداخت BACS (کاهش یک‌باره موجودی)';
    }

    return $actions;
}
add_filter( 'woocommerce_order_actions', 'motomarket_add_confirm_bacs_order_action', 10, 2 );

function motomarket_run_confirm_bacs_order_action( $order ) {
    if ( ! current_user_can( 'manage_woocommerce' ) || ! $order instanceof WC_Order ) {
        return;
    }

    $result = motomarket_confirm_bacs_payment_for_order( $order->get_id(), 'Order actions صفحه سفارش' );

    if ( is_wp_error( $result ) && class_exists( 'WC_Admin_Meta_Boxes' ) ) {
        WC_Admin_Meta_Boxes::add_error( $result->get_error_message() );
    }
}
add_action( 'woocommerce_order_action_motomarket_confirm_bacs_payment', 'motomarket_run_confirm_bacs_order_action' );

/**
 * D21: a status change to Processing/Completed of an unconfirmed checkout BACS
 * order (order screen, list button, bulk action, REST, any actor) is NOT a
 * payment confirmation. The order gets a warning note and the flag
 * _motomarket_payment_unconfirmed_paid_status; stock is not reduced; vendors
 * do not see it until the dedicated action confirms the payment. Moving
 * between paid statuses (processing <-> completed) is not a payment event and
 * is ignored, so orders confirmed by hand before this code are not flagged.
 */
function motomarket_flag_unconfirmed_paid_status( $order_id, $order = null, $transition = array() ) {
    if ( ! $order instanceof WC_Order ) {
        $order = wc_get_order( $order_id );
    }

    if (
        ! $order instanceof WC_Order
        || 'yes' !== $order->get_meta( '_motomarket_checkout_origin', true )
        || 'bacs' !== $order->get_payment_method()
        || motomarket_order_payment_is_confirmed( $order )
    ) {
        return;
    }

    $from = is_array( $transition ) && isset( $transition['from'] ) ? (string) $transition['from'] : '';

    if ( in_array( $from, wc_get_is_paid_statuses(), true ) ) {
        return;
    }

    $order->update_meta_data( '_motomarket_payment_unconfirmed_paid_status', 'yes' );
    $order->add_order_note(
        sprintf(
            'هشدار: وضعیت سفارش BACS از «%1$s» به «%2$s» تغییر کرد. تغییر وضعیت تأیید پرداخت نیست؛ پرداخت تأیید نشد و موجودی کم نشد. پس از بررسی پرداخت، از «تأیید پرداخت» استفاده کنید.',
            $from ? wc_get_order_status_name( $from ) : '-',
            wc_get_order_status_name( $order->get_status() )
        )
    );
    $order->save();
}
add_action( 'woocommerce_order_status_processing', 'motomarket_flag_unconfirmed_paid_status', 5, 3 );
add_action( 'woocommerce_order_status_completed', 'motomarket_flag_unconfirmed_paid_status', 5, 3 );

/* MotoMarket: Store-scoped related products context. */
function motomarket_add_store_context_to_product_link( $link, $product ) {
    if ( ! $product instanceof WC_Product ) {
        return $link;
    }

    $store_id = 0;

    if ( function_exists( 'wc_get_loop_prop' ) ) {
        $store_id = absint( wc_get_loop_prop( 'motomarket_store_id', 0 ) );
    }

    if ( ! $store_id && isset( $_GET['mm_store_context'] ) ) {
        $store_id = absint( wp_unslash( $_GET['mm_store_context'] ) );
    }

    if (
        ! $store_id
        || 'motomarket_shop' !== get_post_type( $store_id )
        || absint( get_post_meta( $product->get_id(), '_motomarket_shop_id', true ) ) !== $store_id
    ) {
        return $link;
    }

    return add_query_arg( 'mm_store_context', $store_id, $link );
}
add_filter( 'woocommerce_loop_product_link', 'motomarket_add_store_context_to_product_link', 20, 2 );


/* Preserve store context in product permalinks, including related products. */
function motomarket_add_store_context_to_product_permalink( $post_link, $post, $leavename, $sample ) {
    if (
        ! $post instanceof WP_Post
        || 'product' !== $post->post_type
        || ! isset( $_GET['mm_store_context'] )
    ) {
        return $post_link;
    }

    $store_id = absint( wp_unslash( $_GET['mm_store_context'] ) );

    if (
        ! $store_id
        || 'motomarket_shop' !== get_post_type( $store_id )
        || absint( get_post_meta( $post->ID, '_motomarket_shop_id', true ) ) !== $store_id
    ) {
        return $post_link;
    }

    return add_query_arg( 'mm_store_context', $store_id, $post_link );
}
add_filter( 'post_type_link', 'motomarket_add_store_context_to_product_permalink', 20, 4 );

function motomarket_filter_related_products_by_store_context( $related_posts, $product_id, $args ) {
    if ( ! isset( $_GET['mm_store_context'] ) ) {
        return $related_posts;
    }

    $store_id = absint( wp_unslash( $_GET['mm_store_context'] ) );

    if (
        ! $store_id
        || 'motomarket_shop' !== get_post_type( $store_id )
        || absint( get_post_meta( $product_id, '_motomarket_shop_id', true ) ) !== $store_id
        || ! is_array( $related_posts )
    ) {
        return array();
    }

    $store_related_posts = array();

    foreach ( $related_posts as $related_product_id ) {
        $related_product_id = absint( $related_product_id );

        if (
            $related_product_id
            && 'publish' === get_post_status( $related_product_id )
            && absint( get_post_meta( $related_product_id, '_motomarket_shop_id', true ) ) === $store_id
        ) {
            $store_related_posts[] = $related_product_id;
        }
    }

    return $store_related_posts;
}
add_filter( 'woocommerce_related_products', 'motomarket_filter_related_products_by_store_context', 20, 3 );


/* MotoMarket: Restrict the block-based related product collection to its source store. */
function motomarket_filter_related_collection_query_by_store( $query, $block, $page ) {
    if (
        ! is_object( $block )
        || ! isset( $block->context['collection'] )
        || 'woocommerce/product-collection/related' !== $block->context['collection']
        || ! isset( $_GET['mm_store_context'] )
    ) {
        return $query;
    }

    $store_id   = absint( wp_unslash( $_GET['mm_store_context'] ) );
    $location   = $block->context['productCollectionLocation'] ?? array();
    $product_id = absint( $location['sourceData']['productId'] ?? 0 );

    if (
        ! $store_id
        || ! $product_id
        || 'product' !== get_post_type( $product_id )
        || 'publish' !== get_post_status( $product_id )
        || 'motomarket_shop' !== get_post_type( $store_id )
        || absint( get_post_meta( $product_id, '_motomarket_shop_id', true ) ) !== $store_id
    ) {
        $query['post__in'] = array( -1 );
        return $query;
    }

    if ( empty( $query['post__in'] ) || ! is_array( $query['post__in'] ) ) {
        $query['post__in'] = array( -1 );
        return $query;
    }

    $store_related_ids = array();

    foreach ( $query['post__in'] as $related_product_id ) {
        $related_product_id = absint( $related_product_id );

        if (
            $related_product_id
            && 'product' === get_post_type( $related_product_id )
            && 'publish' === get_post_status( $related_product_id )
            && absint( get_post_meta( $related_product_id, '_motomarket_shop_id', true ) ) === $store_id
        ) {
            $store_related_ids[] = $related_product_id;
        }
    }

    $query['post__in'] = ! empty( $store_related_ids )
        ? $store_related_ids
        : array( -1 );

    return $query;
}
add_filter(
    'query_loop_block_query_vars',
    'motomarket_filter_related_collection_query_by_store',
    20,
    3
);


/**
 * MotoMarket REST ownership protection - stage 1
 *
 * Validate vendor ownership before WooCommerce REST callbacks execute.
 * This does not grant capabilities or replace WooCommerce permission checks.
 */

/**
 * Resolve a registered WooCommerce global attribute by its exact numeric ID.
 */
function motomarket_rest_get_global_attribute( $attribute_id, $submitted_name = null ) {
    $attribute_id = absint( $attribute_id );

    if ( ! $attribute_id || ! function_exists( 'wc_get_attribute_taxonomies' ) ) {
        return false;
    }

    foreach ( (array) wc_get_attribute_taxonomies() as $attribute ) {
        if ( absint( $attribute->attribute_id ) !== $attribute_id ) {
            continue;
        }

        $taxonomy = wc_attribute_taxonomy_name( $attribute->attribute_name );

        if (
            ! $taxonomy
            || ! taxonomy_exists( $taxonomy )
            || wc_attribute_taxonomy_name_by_id( $attribute_id ) !== $taxonomy
        ) {
            return false;
        }

        if ( null !== $submitted_name ) {
            $allowed_names = array(
                (string) $attribute->attribute_label,
                (string) $attribute->attribute_name,
                (string) $taxonomy,
            );

            if ( ! is_string( $submitted_name ) || ! in_array( $submitted_name, $allowed_names, true ) ) {
                return false;
            }
        }

        return array(
            'id'       => $attribute_id,
            'taxonomy' => $taxonomy,
            'name'     => (string) $attribute->attribute_name,
            'label'    => (string) $attribute->attribute_label,
        );
    }

    return false;
}

/**
 * Check that a submitted option is the exact name of an existing global term.
 */
function motomarket_rest_global_term_exists( $taxonomy, $value ) {
    if (
        ! is_string( $value )
        || '' === $value
        || ! taxonomy_exists( $taxonomy )
    ) {
        return false;
    }

    $term = get_term_by( 'name', $value, $taxonomy );

    return (
        $term
        && ! is_wp_error( $term )
        && isset( $term->name )
        && (string) $term->name === $value
    );
}

/**
 * Build the effective global attribute map from a product REST payload.
 * Empty-option attributes are omitted because WooCommerce does not persist them.
 */
function motomarket_rest_validate_product_attribute_payload( $payload ) {
    if ( ! is_array( $payload ) ) {
        return motomarket_rest_ownership_error( 'ساختار ویژگی‌های محصول معتبر نیست.' );
    }

    $validated = array();
    $seen      = array();

    foreach ( $payload as $attribute ) {
        if ( ! is_array( $attribute ) || ! isset( $attribute['id'] ) ) {
            return motomarket_rest_ownership_error( 'هر ویژگی محصول باید شناسه ویژگی سراسری معتبر داشته باشد.' );
        }

        $resolved = motomarket_rest_get_global_attribute(
            $attribute['id'],
            array_key_exists( 'name', $attribute ) ? $attribute['name'] : null
        );

        if ( ! $resolved ) {
            return motomarket_rest_ownership_error( 'شناسه یا نام یکی از ویژگی‌های سراسری معتبر نیست.' );
        }

        $taxonomy = $resolved['taxonomy'];

        if ( isset( $seen[ $taxonomy ] ) ) {
            return motomarket_rest_ownership_error( 'ارسال یک ویژگی تکراری برای محصول مجاز نیست.' );
        }
        $seen[ $taxonomy ] = true;

        if ( ! isset( $attribute['options'] ) || ! is_array( $attribute['options'] ) ) {
            return motomarket_rest_ownership_error( 'گزینه‌های یکی از ویژگی‌های محصول باید آرایه معتبر باشد.' );
        }

        $has_option      = false;
        $allowed_options = array();

        foreach ( $attribute['options'] as $option ) {
            if ( ! is_string( $option ) ) {
                return motomarket_rest_ownership_error( 'مقدار گزینه ویژگی باید متن معتبر باشد.' );
            }

            if ( '' === $option ) {
                continue;
            }

            if ( ! motomarket_rest_global_term_exists( $taxonomy, $option ) ) {
                return motomarket_rest_ownership_error( 'یکی از گزینه‌های ویژگی در فهرست مقادیر مجاز وجود ندارد.' );
            }

            $has_option      = true;
            $allowed_options[] = $option;
        }

        if ( $has_option ) {
            $validated[ $taxonomy ] = array(
                'id'        => $resolved['id'],
                'taxonomy'  => $taxonomy,
                'variation' => ! empty( $attribute['variation'] ),
                'options'   => $allowed_options,
            );
        }
    }

    return $validated;
}

/**
 * Read the effective global variation attributes from a saved product.
 */
function motomarket_rest_get_saved_product_variation_attributes( $product_id ) {
    $product = wc_get_product( absint( $product_id ) );

    if ( ! $product ) {
        return array();
    }

    $validated = array();

    foreach ( $product->get_attributes() as $taxonomy => $attribute ) {
        if ( ! is_object( $attribute ) || ! $attribute->is_taxonomy() ) {
            continue;
        }

        $attribute_id = wc_attribute_taxonomy_id_by_name( $taxonomy );
        $resolved     = motomarket_rest_get_global_attribute( $attribute_id );

        if ( ! $resolved || $resolved['taxonomy'] !== $taxonomy ) {
            continue;
        }

        $allowed_options = array();

        foreach ( (array) $attribute->get_options() as $option_id ) {
            if (
                ! is_scalar( $option_id )
                || ! ctype_digit( (string) $option_id )
                || 0 === absint( $option_id )
            ) {
                return motomarket_rest_ownership_error(
                    'ساختار گزینه‌های ذخیره‌شده یکی از ویژگی‌های محصول والد معتبر نیست.'
                );
            }

            $term = get_term( absint( $option_id ), $taxonomy );

            if (
                ! $term
                || is_wp_error( $term )
                || ! isset( $term->name, $term->taxonomy )
                || $term->taxonomy !== $taxonomy
            ) {
                return motomarket_rest_ownership_error(
                    'یکی از گزینه‌های ذخیره‌شده محصول والد معتبر نیست.'
                );
            }

            $allowed_options[] = (string) $term->name;
        }

        $validated[ $taxonomy ] = array(
            'id'        => $attribute_id,
            'taxonomy'  => $taxonomy,
            'variation' => (bool) $attribute->get_variation(),
            'options'   => $allowed_options,
        );
    }

    return $validated;
}

/**
 * Get effective parent attributes for a vendor REST write.
 */
function motomarket_rest_get_effective_parent_attributes( $product_id, $params, $creating ) {
    if ( array_key_exists( 'attributes', $params ) ) {
        return motomarket_rest_validate_product_attribute_payload( $params['attributes'] );
    }

    if ( $creating ) {
        return array();
    }

    return motomarket_rest_get_saved_product_variation_attributes( $product_id );
}

/**
 * Check whether an exact option belongs to the parent's configured options.
 */
function motomarket_rest_parent_attribute_option_is_allowed( $parent_attributes, $taxonomy, $option ) {
    return (
        isset( $parent_attributes[ $taxonomy ]['options'] )
        && is_array( $parent_attributes[ $taxonomy ]['options'] )
        && in_array( $option, $parent_attributes[ $taxonomy ]['options'], true )
    );
}

/**
 * Validate already-saved default attributes against the effective parent attributes.
 * Stored WooCommerce values are global term slugs, not term names.
 */
function motomarket_rest_validate_saved_default_attributes( $product_id, $parent_attributes ) {
    $product = wc_get_product( absint( $product_id ) );

    if ( ! $product ) {
        return motomarket_rest_ownership_error( 'محصول والد برای بررسی ویژگی‌های پیش‌فرض پیدا نشد.' );
    }

    $defaults = $product->get_default_attributes();

    if ( ! is_array( $defaults ) ) {
        return motomarket_rest_ownership_error( 'ساختار ویژگی‌های پیش‌فرض ذخیره‌شده معتبر نیست.' );
    }

    foreach ( $defaults as $taxonomy => $value ) {
        if ( ! is_string( $taxonomy ) || '' === $taxonomy || ! is_string( $value ) || '' === $value ) {
            return motomarket_rest_ownership_error( 'یکی از ویژگی‌های پیش‌فرض ذخیره‌شده ساختار معتبری ندارد.' );
        }

        $attribute_id = wc_attribute_taxonomy_id_by_name( $taxonomy );
        $resolved     = motomarket_rest_get_global_attribute( $attribute_id );

        if ( ! $resolved || $resolved['taxonomy'] !== $taxonomy ) {
            return motomarket_rest_ownership_error( 'یکی از ویژگی‌های پیش‌فرض ذخیره‌شده، ویژگی سراسری معتبر نیست.' );
        }

        if (
            ! isset( $parent_attributes[ $taxonomy ] )
            || empty( $parent_attributes[ $taxonomy ]['variation'] )
        ) {
            return motomarket_rest_ownership_error( 'ویژگی پیش‌فرض ذخیره‌شده دیگر جزو ویژگی‌های تنوع‌پذیر محصول والد نیست.' );
        }

        $term = get_term_by( 'slug', $value, $taxonomy );

        if (
            ! $term
            || is_wp_error( $term )
            || ! isset( $term->name, $term->taxonomy, $term->slug )
            || $term->taxonomy !== $taxonomy
            || $term->slug !== $value
        ) {
            return motomarket_rest_ownership_error( 'مقدار یکی از ویژگی‌های پیش‌فرض ذخیره‌شده، ترم سراسری معتبر ندارد.' );
        }

        if ( ! motomarket_rest_parent_attribute_option_is_allowed( $parent_attributes, $taxonomy, (string) $term->name ) ) {
            return motomarket_rest_ownership_error( 'مقدار پیش‌فرض ذخیره‌شده دیگر در گزینه‌های انتخاب‌شده همان ویژگی محصول والد وجود ندارد.' );
        }
    }

    return true;
}

/**
 * Validate default attributes against the effective parent attribute map.
 */
function motomarket_rest_validate_default_attribute_payload( $payload, $parent_attributes ) {
    if ( ! is_array( $payload ) ) {
        return motomarket_rest_ownership_error( 'ساختار ویژگی‌های پیش‌فرض محصول معتبر نیست.' );
    }

    $seen = array();

    foreach ( $payload as $attribute ) {
        if ( ! is_array( $attribute ) || ! isset( $attribute['id'] ) ) {
            return motomarket_rest_ownership_error( 'هر ویژگی پیش‌فرض باید شناسه ویژگی سراسری داشته باشد.' );
        }

        $resolved = motomarket_rest_get_global_attribute(
            $attribute['id'],
            array_key_exists( 'name', $attribute ) ? $attribute['name'] : null
        );

        if ( ! $resolved ) {
            return motomarket_rest_ownership_error( 'ویژگی پیش‌فرض ارسالی معتبر نیست.' );
        }

        $taxonomy = $resolved['taxonomy'];

        if ( isset( $seen[ $taxonomy ] ) ) {
            return motomarket_rest_ownership_error( 'ویژگی پیش‌فرض تکراری مجاز نیست.' );
        }
        $seen[ $taxonomy ] = true;

        if (
            ! isset( $parent_attributes[ $taxonomy ] )
            || empty( $parent_attributes[ $taxonomy ]['variation'] )
        ) {
            return motomarket_rest_ownership_error( 'ویژگی پیش‌فرض باید یکی از ویژگی‌های تنوع‌پذیر همین محصول باشد.' );
        }

        $option = isset( $attribute['option'] ) ? $attribute['option'] : '';

        if ( ! is_string( $option ) ) {
            return motomarket_rest_ownership_error( 'مقدار ویژگی پیش‌فرض باید متن معتبر باشد.' );
        }

        if (
            '' === $option
            || '0' === $option
            || ! motomarket_rest_global_term_exists( $taxonomy, $option )
            || ! motomarket_rest_parent_attribute_option_is_allowed( $parent_attributes, $taxonomy, $option )
        ) {
            return motomarket_rest_ownership_error( 'مقدار ویژگی پیش‌فرض باید دقیقاً یکی از گزینه‌های انتخاب‌شده برای همان ویژگی در محصول والد باشد.' );
        }
    }

    return true;
}

/**
 * Validate variation attributes against their parent's effective global attributes.
 */
function motomarket_rest_validate_variation_attribute_payload( $payload, $parent_attributes ) {
    if ( ! is_array( $payload ) ) {
        return motomarket_rest_ownership_error( 'ساختار ویژگی‌های تنوع معتبر نیست.' );
    }

    $seen = array();

    foreach ( $payload as $attribute ) {
        if ( ! is_array( $attribute ) || ! isset( $attribute['id'] ) ) {
            return motomarket_rest_ownership_error( 'هر ویژگی تنوع باید شناسه ویژگی سراسری داشته باشد.' );
        }

        $resolved = motomarket_rest_get_global_attribute(
            $attribute['id'],
            array_key_exists( 'name', $attribute ) ? $attribute['name'] : null
        );

        if ( ! $resolved ) {
            return motomarket_rest_ownership_error( 'شناسه یا نام ویژگی تنوع معتبر نیست.' );
        }

        $taxonomy = $resolved['taxonomy'];

        if ( isset( $seen[ $taxonomy ] ) ) {
            return motomarket_rest_ownership_error( 'ارسال ویژگی تکراری برای یک تنوع مجاز نیست.' );
        }
        $seen[ $taxonomy ] = true;

        if (
            ! isset( $parent_attributes[ $taxonomy ] )
            || empty( $parent_attributes[ $taxonomy ]['variation'] )
        ) {
            return motomarket_rest_ownership_error( 'ویژگی تنوع باید در ویژگی‌های تنوع‌پذیر محصول والد وجود داشته باشد.' );
        }

        $option = isset( $attribute['option'] ) ? $attribute['option'] : '';

        if ( ! is_string( $option ) ) {
            return motomarket_rest_ownership_error( 'مقدار ویژگی تنوع باید متن معتبر باشد.' );
        }

        // An empty option is WooCommerce's intentional wildcard value.
        if (
            '' !== $option
            && (
                ! motomarket_rest_global_term_exists( $taxonomy, $option )
                || ! motomarket_rest_parent_attribute_option_is_allowed( $parent_attributes, $taxonomy, $option )
            )
        ) {
            return motomarket_rest_ownership_error( 'مقدار ویژگی تنوع باید دقیقاً یکی از گزینه‌های انتخاب‌شده برای همان ویژگی در محصول والد باشد.' );
        }
    }

    return true;
}

/**
 * Reject inventory deltas and validate variation attributes when supplied.
 */
function motomarket_rest_validate_variation_write_payload( $payload, $parent_attributes ) {
    if ( ! is_array( $payload ) ) {
        return motomarket_rest_ownership_error( 'ساختار اطلاعات تنوع معتبر نیست.' );
    }

    if ( array_key_exists( 'inventory_delta', $payload ) ) {
        return motomarket_rest_ownership_error( 'تغییر نسبی موجودی مجاز نیست؛ موجودی نهایی را با stock_quantity ارسال کنید.' );
    }

    /*
     * Vendors may reference shared images, but may only change the
     * alt text or title of attachments they are allowed to edit.
     */
    if (
        isset( $payload['image'] )
        && is_array( $payload['image'] )
        && (
            ! empty( $payload['image']['alt'] )
            || ! empty( $payload['image']['name'] )
        )
    ) {
        $image_id = isset( $payload['image']['id'] )
            ? absint( $payload['image']['id'] )
            : 0;

        if (
            $image_id
            && ! current_user_can( 'edit_post', $image_id )
        ) {
            return motomarket_rest_ownership_error(
                'شما مجاز به تغییر عنوان یا متن جایگزین این تصویر نیستید.'
            );
        }
    }

    if ( array_key_exists( 'attributes', $payload ) ) {
        return motomarket_rest_validate_variation_attribute_payload(
            $payload['attributes'],
            $parent_attributes
        );
    }

    return true;
}

/**
 * Check whether a product belongs to the vendor and their sole owned store.
 */
function motomarket_rest_vendor_owns_product( $product_id, $user_id ) {
    // REST routes name the parent product; a variation ID is not accepted here.
    return 'product' === get_post_type( absint( $product_id ) )
        && motomarket_vendor_owns_product( $product_id, $user_id );
}

/**
 * Block vendors from duplicating products they do not own.
 *
 * WooCommerce performs its own nonce validation in the duplicate callback.
 * This preflight only enforces source-product ownership.
 */
function motomarket_preflight_vendor_admin_product_duplicate() {
    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return;
    }

    if (
        ! isset( $_REQUEST['action'] )
        || ! is_string( $_REQUEST['action'] )
        || 'duplicate_product' !== sanitize_key( wp_unslash( $_REQUEST['action'] ) )
    ) {
        return;
    }

    if (
        ! isset( $_REQUEST['post'] )
        || ! is_scalar( $_REQUEST['post'] )
        || ! preg_match( '/^[1-9][0-9]*$/D', (string) wp_unslash( $_REQUEST['post'] ) )
    ) {
        wp_die(
            'درخواست کپی محصول نامعتبر است.',
            'عدم دسترسی',
            array( 'response' => 403 )
        );
    }

    $product_id = absint( wp_unslash( $_REQUEST['post'] ) );

    if ( ! motomarket_rest_vendor_owns_product( $product_id, $user->ID ) ) {
        wp_die(
            'شما اجازه کپی‌کردن این محصول را ندارید.',
            'عدم دسترسی',
            array( 'response' => 403 )
        );
    }
}
add_action( 'admin_init', 'motomarket_preflight_vendor_admin_product_duplicate', 0 );

/**
 * Validate an existing variation ID against its exact parent product.
 */
function motomarket_rest_variation_belongs_to_product( $variation_id, $product_id ) {
    $variation = get_post( absint( $variation_id ) );

    return (
        $variation
        && 'product_variation' === $variation->post_type
        && absint( $variation->post_parent ) === absint( $product_id )
    );
}

/**
 * Return a REST error for an invalid vendor write request.
 */
function motomarket_rest_ownership_error( $message ) {
    return new WP_Error(
        'motomarket_rest_ownership_denied',
        $message,
        array( 'status' => 403 )
    );
}

/**
 * Validate variation IDs submitted through a V1 product request.
 */
function motomarket_rest_validate_v1_variations( $variations, $product_id, $creating, $parent_attributes ) {
    if ( ! is_array( $variations ) ) {
        return motomarket_rest_ownership_error(
            'ساختار تنوع‌های ارسالی معتبر نیست.'
        );
    }

    foreach ( $variations as $variation_data ) {
        if ( ! is_array( $variation_data ) ) {
            return motomarket_rest_ownership_error(
                'ساختار یکی از تنوع‌های ارسالی معتبر نیست.'
            );
        }

        if ( array_key_exists( 'id', $variation_data ) ) {
            $variation_id = absint( $variation_data['id'] );

            if ( ! $variation_id ) {
                return motomarket_rest_ownership_error(
                    'شناسه یکی از تنوع‌های ارسالی معتبر نیست.'
                );
            }

            if ( $creating ) {
                return motomarket_rest_ownership_error(
                    'در زمان ایجاد محصول جدید، ارسال شناسه تنوع موجود مجاز نیست.'
                );
            }

            if (
                ! $product_id
                || ! motomarket_rest_variation_belongs_to_product(
                    $variation_id,
                    $product_id
                )
            ) {
                return motomarket_rest_ownership_error(
                    'تنوع ارسالی متعلق به این محصول نیست.'
                );
            }
        }

        $result = motomarket_rest_validate_variation_write_payload(
            $variation_data,
            $parent_attributes
        );

        if ( is_wp_error( $result ) ) {
            return $result;
        }
    }

    return true;
}

/**
 * Validate variation batch entries against their parent product.
 */
function motomarket_rest_validate_variation_batch( $params, $product_id, $parent_attributes ) {
    foreach ( array( 'create', 'update', 'delete' ) as $group ) {
        if ( ! array_key_exists( $group, $params ) ) {
            continue;
        }

        if ( ! is_array( $params[ $group ] ) ) {
            return motomarket_rest_ownership_error(
                'ساختار درخواست گروهی تنوع‌ها معتبر نیست.'
            );
        }

        foreach ( $params[ $group ] as $item ) {
            if ( 'create' === $group ) {
                if ( ! is_array( $item ) ) {
                    return motomarket_rest_ownership_error(
                        'ساختار یکی از تنوع‌های جدید معتبر نیست.'
                    );
                }

                if ( array_key_exists( 'id', $item ) ) {
                    return motomarket_rest_ownership_error(
                        'در بخش ایجاد تنوع، ارسال شناسه تنوع موجود مجاز نیست.'
                    );
                }

                $result = motomarket_rest_validate_variation_write_payload(
                    $item,
                    $parent_attributes
                );

                if ( is_wp_error( $result ) ) {
                    return $result;
                }

                continue;
            }

            if ( 'update' === $group ) {
                if ( ! is_array( $item ) ) {
                    return motomarket_rest_ownership_error(
                        'ساختار یکی از تنوع‌های در حال ویرایش معتبر نیست.'
                    );
                }

                $variation_id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;

                if (
                    ! $variation_id
                    || ! motomarket_rest_variation_belongs_to_product(
                        $variation_id,
                        $product_id
                    )
                ) {
                    return motomarket_rest_ownership_error(
                        'یکی از تنوع‌های درخواست گروهی متعلق به این محصول نیست.'
                    );
                }

                $result = motomarket_rest_validate_variation_write_payload(
                    $item,
                    $parent_attributes
                );

                if ( is_wp_error( $result ) ) {
                    return $result;
                }

                continue;
            }

            $variation_id = is_array( $item )
                ? ( isset( $item['id'] ) ? absint( $item['id'] ) : 0 )
                : absint( $item );

            if (
                ! $variation_id
                || ! motomarket_rest_variation_belongs_to_product(
                    $variation_id,
                    $product_id
                )
            ) {
                return motomarket_rest_ownership_error(
                    'یکی از تنوع‌های درخواست گروهی متعلق به این محصول نیست.'
                );
            }
        }
    }

    return true;
}

/**
 * Return an error unless the vendor has exactly one valid, published, owned store.
 * Mirrors the single product create rules of the ownership preflight.
 */
function motomarket_rest_vendor_create_store_error( $user_id ) {
    $vendor_store_ids = motomarket_get_vendor_store_ids( $user_id );

    if ( 1 !== count( $vendor_store_ids ) ) {
        return motomarket_rest_ownership_error(
            'برای ایجاد محصول، حساب فروشنده باید دقیقاً یک فروشگاه داشته باشد.'
        );
    }

    $vendor_store_id = absint( $vendor_store_ids[0] );

    if (
        'motomarket_shop' !== get_post_type( $vendor_store_id )
        || 'publish' !== get_post_status( $vendor_store_id )
        || absint(
            get_post_meta( $vendor_store_id, '_motomarket_owner_user_id', true )
        ) !== absint( $user_id )
    ) {
        return motomarket_rest_ownership_error(
            'فروشگاه معتبر و منتشرشده‌ای برای این حساب فروشنده یافت نشد.'
        );
    }

    return null;
}

/**
 * Validate a vendor product batch request item by item.
 *
 * Create items: no existing ID, vendor has exactly one published store.
 * Update/delete items: the vendor must own the product (single-store rule).
 * Attribute, default attribute and V1 nested variation payloads are validated
 * exactly as on the single product routes. Any invalid item rejects the whole
 * request before WooCommerce processes anything.
 */
function motomarket_rest_validate_vendor_product_batch( $params, $user_id, $version ) {
    foreach ( array( 'create', 'update', 'delete' ) as $group ) {
        if ( ! array_key_exists( $group, $params ) ) {
            continue;
        }

        if ( ! is_array( $params[ $group ] ) ) {
            return motomarket_rest_ownership_error(
                'ساختار درخواست گروهی محصولات معتبر نیست.'
            );
        }

        foreach ( $params[ $group ] as $item ) {
            if ( 'delete' === $group ) {
                $product_id = is_array( $item )
                    ? ( isset( $item['id'] ) ? absint( $item['id'] ) : 0 )
                    : absint( $item );

                if ( ! $product_id || ! motomarket_rest_vendor_owns_product( $product_id, $user_id ) ) {
                    return motomarket_rest_ownership_error(
                        'شما مالک یکی از محصولات درخواست گروهی یا فروشگاه مربوط به آن نیستید.'
                    );
                }

                continue;
            }

            if ( ! is_array( $item ) ) {
                return motomarket_rest_ownership_error(
                    'ساختار یکی از محصولات درخواست گروهی معتبر نیست.'
                );
            }

            $creating = 'create' === $group;

            if ( $creating ) {
                if ( array_key_exists( 'id', $item ) ) {
                    return motomarket_rest_ownership_error(
                        'در بخش ایجاد محصول، ارسال شناسه محصول موجود مجاز نیست.'
                    );
                }

                $store_error = motomarket_rest_vendor_create_store_error( $user_id );

                if ( is_wp_error( $store_error ) ) {
                    return $store_error;
                }

                $product_id = 0;
            } else {
                $product_id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;

                if ( ! $product_id || ! motomarket_rest_vendor_owns_product( $product_id, $user_id ) ) {
                    return motomarket_rest_ownership_error(
                        'شما مالک یکی از محصولات درخواست گروهی یا فروشگاه مربوط به آن نیستید.'
                    );
                }
            }

            $needs_attribute_validation = (
                array_key_exists( 'attributes', $item )
                || array_key_exists( 'default_attributes', $item )
                || ( '1' === (string) $version && array_key_exists( 'variations', $item ) )
            );

            if ( ! $needs_attribute_validation ) {
                continue;
            }

            $parent_attributes = motomarket_rest_get_effective_parent_attributes(
                $product_id,
                $item,
                $creating
            );

            if ( is_wp_error( $parent_attributes ) ) {
                return $parent_attributes;
            }

            if ( array_key_exists( 'default_attributes', $item ) ) {
                $result = motomarket_rest_validate_default_attribute_payload(
                    $item['default_attributes'],
                    $parent_attributes
                );
            } elseif ( array_key_exists( 'attributes', $item ) && ! $creating ) {
                $result = motomarket_rest_validate_saved_default_attributes(
                    $product_id,
                    $parent_attributes
                );
            } else {
                $result = true;
            }

            if ( is_wp_error( $result ) ) {
                return $result;
            }

            if ( '1' === (string) $version && array_key_exists( 'variations', $item ) ) {
                $result = motomarket_rest_validate_v1_variations(
                    $item['variations'],
                    $product_id,
                    $creating,
                    $parent_attributes
                );

                if ( is_wp_error( $result ) ) {
                    return $result;
                }
            }
        }
    }

    return true;
}

/**
 * MotoMarket: REST route for MotoMarket's own route checks.
 *
 * WordPress dispatches REST routes case-insensitively
 * (WP_REST_Server::match_request_to_handler() uses the "i" flag), so
 * "/wc/v3/products/12/DUPLICATE" reaches the WooCommerce duplicate handler.
 * Every MotoMarket check compares against this lowercase copy, so a route
 * cannot skip a check by changing letter case (audit finding H1, 18 Dec 2026).
 * The request itself is not changed.
 *
 * @param WP_REST_Request $request Request.
 * @return string
 */
function motomarket_rest_normalized_route( $request ) {
    return strtolower( (string) $request->get_route() );
}

/**
 * Preflight vendor ownership for WooCommerce product and variation REST writes.
 *
 * Runs before endpoint permission callbacks and mutation callbacks.
 * WooCommerce's own permission checks remain active afterward.
 */
function motomarket_rest_vendor_ownership_preflight( $response, $handler, $request ) {
    // A batch grant is valid only for the request validated below.
    unset( $GLOBALS['motomarket_rest_vendor_batch_scope'] );

    if ( is_wp_error( $response ) ) {
        return $response;
    }

    $user = wp_get_current_user();

    if (
        ! $user->exists()
        || ! in_array( 'motomarket_vendor', (array) $user->roles, true )
    ) {
        return $response;
    }

    $method = strtoupper( $request->get_method() );
    $route  = motomarket_rest_normalized_route( $request );

    /*
     * Security review 2026-12-19: WooCommerce abilities (WP Abilities API) run
     * unscoped product queries and writes (products-query returned every
     * vendor's drafts to any vendor). wc/v4 is not registered in this
     * WooCommerce version and the ownership regexes below do not know it.
     * Both are closed to vendors for every method.
     */
    if (
        preg_match( '#^/wp-abilities/v[0-9]+/abilities/woocommerce/#', $route )
        || preg_match( '#^/wc/v4(?:/|$)#', $route )
    ) {
        return motomarket_rest_ownership_error( 'این مسیر برای فروشندگان در دسترس نیست.' );
    }

    if ( ! in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
        return $response;
    }

    /*
     * Require exactly one valid published store before vendor product creation
     * through the native WordPress REST product endpoint.
     */
    if ( 'POST' === $method && '/wp/v2/product' === $route ) {
        $vendor_store_ids = motomarket_get_vendor_store_ids( $user->ID );

        if ( 1 !== count( $vendor_store_ids ) ) {
            return motomarket_rest_ownership_error(
                'برای ایجاد محصول، حساب فروشنده باید دقیقاً یک فروشگاه داشته باشد.'
            );
        }

        $vendor_store_id = absint( $vendor_store_ids[0] );

        if (
            'motomarket_shop' !== get_post_type( $vendor_store_id )
            || 'publish' !== get_post_status( $vendor_store_id )
            || absint(
                get_post_meta( $vendor_store_id, '_motomarket_owner_user_id', true )
            ) !== absint( $user->ID )
        ) {
            return motomarket_rest_ownership_error(
                'فروشگاه معتبر و منتشرشده‌ای برای این حساب فروشنده یافت نشد.'
            );
        }
    }

    /*
     * Block WooCommerce onboarding product imports for MotoMarket vendors.
     * Administrators and all other REST routes remain unaffected.
     */
    if (
        'POST' === $method
        && in_array(
            $route,
            array(
                '/wc-admin/onboarding/tasks/import_sample_products',
                '/wc-admin/onboarding/tasks/create_product_from_template',
            ),
            true
        )
    ) {
        return motomarket_rest_ownership_error(
            'فروشندگان مجاز به استفاده از مسیرهای واردسازی محصولات ووکامرس نیستند.'
        );
    }

    $params = $request->get_params();

    /*
     * Decision D4: no permanent product delete for vendors. WooCommerce batch
     * deletes are always permanent (force=true), so a vendor batch may not
     * delete; a single DELETE may only move the product to the Trash.
     */
    /*
     * Security review 2026-12-19: images[] entries with alt or name rewrite the
     * attachment itself (title and alt text), so the vendor must be allowed to
     * edit that attachment (its own media).
     */
    $image_lists = array();

    if ( preg_match( '#^/wc/v[123]/products(?:/[0-9]+)?/?$#', $route ) && isset( $params['images'] ) ) {
        $image_lists[] = $params['images'];
    }

    if ( preg_match( '#^/wc/v[123]/products/batch/?$#', $route ) ) {
        foreach ( array( 'create', 'update' ) as $group ) {
            if ( ! empty( $params[ $group ] ) && is_array( $params[ $group ] ) ) {
                foreach ( $params[ $group ] as $item ) {
                    if ( is_array( $item ) && isset( $item['images'] ) ) {
                        $image_lists[] = $item['images'];
                    }
                }
            }
        }
    }

    // D18: a vendor REST request may not change the featured flag.
    $featured_items = array();

    if ( preg_match( '#^/wc/v[123]/products(?:/([0-9]+))?/?$#', $route, $fm ) && array_key_exists( 'featured', $params ) ) {
        $featured_items[] = array( isset( $fm[1] ) ? absint( $fm[1] ) : 0, $params['featured'] );
    }

    if ( preg_match( '#^/wc/v[123]/products/batch/?$#', $route ) ) {
        foreach ( array( 'create', 'update' ) as $group ) {
            if ( ! empty( $params[ $group ] ) && is_array( $params[ $group ] ) ) {
                foreach ( $params[ $group ] as $item ) {
                    if ( is_array( $item ) && array_key_exists( 'featured', $item ) ) {
                        $featured_items[] = array( 'update' === $group && isset( $item['id'] ) ? absint( $item['id'] ) : 0, $item['featured'] );
                    }
                }
            }
        }
    }

    foreach ( $featured_items as $featured_item ) {
        $stored = $featured_item[0] ? has_term( 'featured', 'product_visibility', $featured_item[0] ) : false;

        if ( (bool) rest_sanitize_boolean( $featured_item[1] ) !== (bool) $stored ) {
            return motomarket_rest_ownership_error( 'ویژه کردن محصول فقط در اختیار مدیر سایت است.' );
        }
    }

    foreach ( $image_lists as $images ) {
        foreach ( is_array( $images ) ? $images : array() as $image ) {
            if (
                is_array( $image )
                && ! empty( $image['id'] )
                && ( ! empty( $image['alt'] ) || ! empty( $image['name'] ) )
                && ! current_user_can( 'edit_post', absint( $image['id'] ) )
            ) {
                return motomarket_rest_ownership_error(
                    'تغییر عنوان یا متن جایگزین تصویری که متعلق به شما نیست مجاز نیست.'
                );
            }
        }
    }

    if (
        preg_match( '#^/wc/v[123]/products/batch/?$#', $route )
        && ! empty( $params['delete'] )
    ) {
        return motomarket_rest_ownership_error(
            'حذف دائمی محصول برای فروشنده مجاز نیست؛ محصولات را یکی‌یکی به زباله‌دان منتقل کنید.'
        );
    }

    if (
        'DELETE' === $method
        && preg_match( '#^/(?:wc/v[123]/products|wp/v2/product)/[0-9]+/?$#', $route )
        && rest_sanitize_boolean( $request->get_param( 'force' ) )
    ) {
        return motomarket_rest_ownership_error(
            'حذف دائمی محصول برای فروشنده مجاز نیست؛ بدون force=true آن را به زباله‌دان منتقل کنید.'
        );
    }

    /*
     * WooCommerce V1/V2/V3 product batch route: validate every item with the
     * same rules as the single create/update/delete routes below.
     */
    if ( preg_match( '#^/wc/v([123])/products/batch/?$#', $route, $matches ) ) {
        $result = motomarket_rest_validate_vendor_product_batch( $params, $user->ID, $matches[1] );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        motomarket_rest_set_vendor_batch_scope( $user->ID, 'product', $route );

        return $response;
    }

    /*
     * WooCommerce V1/V2/V3 product create/update/delete routes.
     */
    if ( preg_match( '#^/wc/v([123])/products(?:/([0-9]+)(?:/duplicate)?)?/?$#', $route, $matches ) ) {
        $product_id = isset( $matches[2] ) ? absint( $matches[2] ) : 0;
        $creating   = 0 === $product_id;

        if ( $creating ) {
            $vendor_store_ids = motomarket_get_vendor_store_ids( $user->ID );

            if ( 1 !== count( $vendor_store_ids ) ) {
                return motomarket_rest_ownership_error(
                    'برای ایجاد محصول، حساب فروشنده باید دقیقاً یک فروشگاه داشته باشد.'
                );
            }

            $vendor_store_id = absint( $vendor_store_ids[0] );

            if (
                'motomarket_shop' !== get_post_type( $vendor_store_id )
                || 'publish' !== get_post_status( $vendor_store_id )
                || absint(
                    get_post_meta( $vendor_store_id, '_motomarket_owner_user_id', true )
                ) !== absint( $user->ID )
            ) {
                return motomarket_rest_ownership_error(
                    'فروشگاه معتبر و منتشرشده‌ای برای این حساب فروشنده یافت نشد.'
                );
            }
        }

        if ( ! $creating && ! motomarket_rest_vendor_owns_product( $product_id, $user->ID ) ) {
            return motomarket_rest_ownership_error(
                'شما مالک این محصول یا فروشگاه مربوط به آن نیستید.'
            );
        }

        if ( in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) ) {
            $needs_attribute_validation = (
                array_key_exists( 'attributes', $params )
                || array_key_exists( 'default_attributes', $params )
                || ( '1' === $matches[1] && array_key_exists( 'variations', $params ) )
            );

            if ( $needs_attribute_validation ) {
                $parent_attributes = motomarket_rest_get_effective_parent_attributes(
                    $product_id,
                    $params,
                    $creating
                );

                if ( is_wp_error( $parent_attributes ) ) {
                    return $parent_attributes;
                }

                if ( array_key_exists( 'default_attributes', $params ) ) {
                    $result = motomarket_rest_validate_default_attribute_payload(
                        $params['default_attributes'],
                        $parent_attributes
                    );

                    if ( is_wp_error( $result ) ) {
                        return $result;
                    }
                } elseif ( array_key_exists( 'attributes', $params ) && ! $creating ) {
                    $result = motomarket_rest_validate_saved_default_attributes(
                        $product_id,
                        $parent_attributes
                    );

                    if ( is_wp_error( $result ) ) {
                        return $result;
                    }
                }

                if ( '1' === $matches[1] && array_key_exists( 'variations', $params ) ) {
                    $result = motomarket_rest_validate_v1_variations(
                        $params['variations'],
                        $product_id,
                        $creating,
                        $parent_attributes
                    );

                    if ( is_wp_error( $result ) ) {
                        return $result;
                    }
                }
            }
        }

        return $response;
    }

    /*
     * WooCommerce V2/V3 nested variation routes, including batch and V3 generate.
     */
    if (
        preg_match(
            '#^/wc/v([23])/products/([0-9]+)/variations(?:/([0-9]+|batch|generate))?/?$#',
            $route,
            $matches
        )
    ) {
        $product_id = absint( $matches[2] );
        $endpoint   = isset( $matches[3] ) ? $matches[3] : '';

        if ( ! motomarket_rest_vendor_owns_product( $product_id, $user->ID ) ) {
            return motomarket_rest_ownership_error(
                'شما مالک محصول والد یا فروشگاه مربوط به آن نیستید.'
            );
        }

        /*
         * Strict preflight for vendor V3 bulk variation generation.
         * Do not allow destructive deletion or arbitrary metadata writes.
         */
        if ( '3' === $matches[1] && 'generate' === $endpoint && 'POST' === $method ) {
            if (
                array_key_exists( 'delete', $params )
                && rest_sanitize_boolean( $params['delete'] )
            ) {
                return motomarket_rest_ownership_error(
                    'فروشنده مجاز به حذف گروهی تنوع‌های موجود نیست.'
                );
            }

            if ( array_key_exists( 'meta_data', $params ) ) {
                return motomarket_rest_ownership_error(
                    'ارسال متادیتا در تولید گروهی تنوع‌ها برای فروشنده مجاز نیست.'
                );
            }

            if ( array_key_exists( 'default_values', $params ) ) {
                if ( ! is_array( $params['default_values'] ) ) {
                    return motomarket_rest_ownership_error(
                        'ساختار مقادیر پیش‌فرض تنوع‌ها معتبر نیست.'
                    );
                }

                $allowed_default_values = array(
                    'regular_price',
                    'sale_price',
                    'manage_stock',
                    'stock_quantity',
                    'stock_status',
                );

                foreach ( $params['default_values'] as $key => $value ) {
                    if ( ! in_array( $key, $allowed_default_values, true ) ) {
                        return motomarket_rest_ownership_error(
                            'یکی از فیلدهای مقادیر پیش‌فرض تنوع‌ها مجاز نیست: ' . sanitize_key( $key )
                        );
                    }

                    if (
                        in_array( $key, array( 'regular_price', 'sale_price', 'stock_quantity' ), true )
                        && null !== $value
                        && '' !== $value
                        && ( ! is_scalar( $value ) || ! is_numeric( $value ) || (float) $value < 0 )
                    ) {
                        return motomarket_rest_ownership_error(
                            'مقدار قیمت یا موجودی تنوع معتبر نیست.'
                        );
                    }

                    if (
                        'manage_stock' === $key
                        && ! in_array( $value, array( true, false, 1, 0, '1', '0', 'yes', 'no', 'true', 'false' ), true )
                    ) {
                        return motomarket_rest_ownership_error(
                            'مقدار مدیریت موجودی تنوع معتبر نیست.'
                        );
                    }

                    if (
                        'stock_status' === $key
                        && ! in_array( $value, array( 'instock', 'outofstock' ), true )
                    ) {
                        return motomarket_rest_ownership_error(
                            'وضعیت موجودی تنوع باید instock یا outofstock باشد.'
                        );
                    }
                }
            }
        }

        $parent_attributes = array();

        if ( 'generate' !== $endpoint && 'DELETE' !== $method ) {
            $parent_attributes = motomarket_rest_get_saved_product_variation_attributes(
                $product_id
            );

            if ( is_wp_error( $parent_attributes ) ) {
                return $parent_attributes;
            }
        }

        // Direct update/delete: the variation must belong to this exact parent.
        if ( '' !== $endpoint && ctype_digit( $endpoint ) ) {
            if (
                ! motomarket_rest_variation_belongs_to_product(
                    absint( $endpoint ),
                    $product_id
                )
            ) {
                return motomarket_rest_ownership_error(
                    'این تنوع متعلق به محصول والد ارسالی نیست.'
                );
            }
        }

        // Validate direct variation updates, but do not validate deletion payloads.
        if (
            '' !== $endpoint
            && ctype_digit( $endpoint )
            && 'DELETE' !== $method
        ) {
            $result = motomarket_rest_validate_variation_write_payload(
                $params,
                $parent_attributes
            );

            if ( is_wp_error( $result ) ) {
                return $result;
            }
        }

        // Collection create: an existing variation ID must not be adopted.
        if (
            '' === $endpoint
            && 'POST' === $method
            && array_key_exists( 'id', $params )
        ) {
            return motomarket_rest_ownership_error(
                'در زمان ایجاد تنوع جدید، ارسال شناسه تنوع موجود مجاز نیست.'
            );
        }

        // Validate collection variation writes; preserve the existing no-adoption rule.
        if ( '' === $endpoint && in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) ) {
            $result = motomarket_rest_validate_variation_write_payload(
                $params,
                $parent_attributes
            );

            if ( is_wp_error( $result ) ) {
                return $result;
            }
        }

        if ( 'batch' === $endpoint ) {
            $result = motomarket_rest_validate_variation_batch(
                $params,
                $product_id,
                $parent_attributes
            );

            if ( is_wp_error( $result ) ) {
                return $result;
            }

            motomarket_rest_set_vendor_batch_scope( $user->ID, 'product_variation', $route );
        }

        return $response;
    }

    return $response;
}
add_filter(
    'rest_request_before_callbacks',
    'motomarket_rest_vendor_ownership_preflight',
    10,
    3
);

/**
 * Record that the current vendor REST batch request passed the ownership preflight.
 */
function motomarket_rest_set_vendor_batch_scope( $user_id, $post_type, $route ) {
    $GLOBALS['motomarket_rest_vendor_batch_scope'] = array(
        'user_id'   => absint( $user_id ),
        'post_type' => (string) $post_type,
        'route'     => (string) $route,
    );
}

/**
 * Grant WooCommerce's general "batch" REST permission to a vendor only for the
 * exact request that motomarket_rest_vendor_ownership_preflight validated.
 *
 * WooCommerce maps the batch context to edit_others_products, which vendors must
 * not receive. Per-item create/edit/delete permission checks and the ownership
 * mapping in motomarket_map_vendor_product_caps still apply to every item.
 */
function motomarket_rest_vendor_batch_permission( $permission, $context, $object_id, $post_type ) {
    if ( $permission || 'batch' !== $context ) {
        return $permission;
    }

    $scope = isset( $GLOBALS['motomarket_rest_vendor_batch_scope'] )
        ? $GLOBALS['motomarket_rest_vendor_batch_scope']
        : null;

    if (
        ! is_array( $scope )
        || empty( $scope['user_id'] )
        || $scope['post_type'] !== $post_type
        || absint( $scope['user_id'] ) !== get_current_user_id()
    ) {
        return $permission;
    }

    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return $permission;
    }

    return true;
}
add_filter(
    'woocommerce_rest_check_permissions',
    'motomarket_rest_vendor_batch_permission',
    30,
    4
);

/**
 * Clear the validated batch scope once the request has been handled.
 */
function motomarket_rest_clear_vendor_batch_scope( $response ) {
    unset( $GLOBALS['motomarket_rest_vendor_batch_scope'] );

    return $response;
}
add_filter( 'rest_request_after_callbacks', 'motomarket_rest_clear_vendor_batch_scope', 10, 1 );


/**
 * Restrict product category terms shown in the vendor product editor.
 * This affects both the full and popular category checklists.
 * Administrators and all other screens remain unchanged.
 */
function motomarket_filter_vendor_admin_product_category_terms( $args, $taxonomies ) {
    if ( ! is_admin() ) {
        return $args;
    }

    $user = wp_get_current_user();

    if ( ! in_array( 'motomarket_vendor', (array) $user->roles, true ) ) {
        return $args;
    }

    if ( ! function_exists( 'get_current_screen' ) ) {
        return $args;
    }

    $screen = get_current_screen();

    if (
        ! $screen
        || ! in_array( $screen->base, array( 'post', 'post-new' ), true )
        || 'product' !== $screen->post_type
    ) {
        return $args;
    }

    $taxonomies = array_map( 'sanitize_key', (array) $taxonomies );

    // Apply category restrictions only to product_cat-only requests.
    // Mixed taxonomy queries must remain unrestricted.
    if ( 1 !== count( $taxonomies ) || 'product_cat' !== reset( $taxonomies ) ) {
        return $args;
    }

    $allowed_ids = motomarket_vendor_allowed_product_category_ids();

    if ( empty( $allowed_ids ) ) {
        $args['include'] = array( 0 );
        return $args;
    }

    // Preserve any narrower include restriction already supplied by the caller.
    if ( ! empty( $args['include'] ) ) {
        $existing_ids = array_map( 'absint', (array) $args['include'] );
        $allowed_ids  = array_values( array_intersect( $allowed_ids, $existing_ids ) );
    }

    $args['include'] = $allowed_ids ? $allowed_ids : array( 0 );

    return $args;
}
add_filter(
    'get_terms_args',
    'motomarket_filter_vendor_admin_product_category_terms',
    20,
    2
);


/**
 * Validate MotoMarket product refund quantities before WooCommerce saves a refund.
 * Historical store ownership is read from the order item, never from the current product.
 */
function motomarket_validate_refund_before_create( $refund, $args ) {
    if ( ! is_array( $args ) || ! isset( $args['line_items'] ) || ! is_array( $args['line_items'] ) ) {
        throw new Exception( 'ساختار اقلام درخواست بازپرداخت معتبر نیست.' );
    }

    // Amount-only refunds and WooCommerce internal refunds remain supported.
    if ( empty( $args['line_items'] ) ) {
        return;
    }

    $order = wc_get_order( $refund->get_parent_id() );

    if ( ! $order ) {
        throw new Exception( 'سفارش مربوط به بازپرداخت معتبر نیست.' );
    }

    $order_items = $order->get_items( array( 'line_item', 'fee', 'shipping' ) );

    foreach ( $args['line_items'] as $raw_item_id => $line_data ) {
        $item_id = absint( $raw_item_id );

        if ( ! $item_id || ! isset( $order_items[ $item_id ] ) || ! is_array( $line_data ) ) {
            throw new Exception( 'یکی از اقلام بازپرداخت متعلق به این سفارش نیست.' );
        }

        $item = $order_items[ $item_id ];

        // Fees and shipping are not seller product lines.
        if ( ! $item->is_type( 'line_item' ) ) {
            continue;
        }

        $store_id = absint( $item->get_meta( '_motomarket_shop_id', true ) );

        if ( ! $store_id || 'motomarket_shop' !== get_post_type( $store_id ) ) {
            throw new Exception( 'فروشگاه ثبت‌شده برای یکی از اقلام سفارش معتبر نیست؛ بازپرداخت متوقف شد.' );
        }

        if ( ! array_key_exists( 'qty', $line_data ) ) {
            continue;
        }

        if ( ! is_numeric( $line_data['qty'] ) || ! is_finite( (float) $line_data['qty'] ) ) {
            throw new Exception( 'تعداد بازپرداخت‌شده معتبر نیست.' );
        }

        $requested_qty = (float) $line_data['qty'];

        if ( $requested_qty < 0 ) {
            throw new Exception( 'تعداد بازپرداخت نمی‌تواند منفی باشد.' );
        }

        $already_refunded = abs( (float) $order->get_qty_refunded_for_item( $item_id ) );
        $remaining_qty    = max( 0, (float) $item->get_quantity() - $already_refunded );

        if ( $requested_qty > $remaining_qty + 0.00000001 ) {
            throw new Exception( 'تعداد درخواستی بیشتر از تعداد باقی‌مانده قابل بازپرداخت است.' );
        }
    }
}
add_action( 'woocommerce_create_refund', 'motomarket_validate_refund_before_create', 10, 2 );

/**
 * Prevent unsafe all-or-nothing stock restoration for MotoMarket refunds.
 */
function motomarket_validate_refund_restock( $can_restock, $order, $refunded_line_items ) {
    if ( ! $can_restock ) {
        return false;
    }

    if ( ! is_a( $order, 'WC_Order' ) || ! is_array( $refunded_line_items ) ) {
        return false;
    }

    if ( empty( $refunded_line_items ) ) {
        return true;
    }

    $order_items = $order->get_items( 'line_item' );

    foreach ( $refunded_line_items as $raw_item_id => $refund_data ) {
        $item_id = absint( $raw_item_id );

        if ( ! $item_id || ! isset( $order_items[ $item_id ] ) || ! is_array( $refund_data ) || ! array_key_exists( 'qty', $refund_data ) ) {
            return false;
        }

        $item     = $order_items[ $item_id ];
        $store_id = absint( $item->get_meta( '_motomarket_shop_id', true ) );

        if ( ! $store_id || 'motomarket_shop' !== get_post_type( $store_id ) ) {
            return false;
        }

        if ( ! is_numeric( $refund_data['qty'] ) || ! is_finite( (float) $refund_data['qty'] ) ) {
            return false;
        }

        $requested_qty = (float) $refund_data['qty'];

        if ( $requested_qty < 0 ) {
            return false;
        }

        if ( 0.0 === $requested_qty ) {
            continue;
        }

        $reduced_stock = $item->get_meta( '_reduced_stock', true );
        $product       = $item->get_product();

        if (
            ! is_numeric( $reduced_stock ) ||
            $requested_qty > (float) $reduced_stock ||
            ! $product ||
            ! $product->managing_stock()
        ) {
            return false;
        }
    }

    return true;
}
add_filter( 'woocommerce_can_restock_refunded_items', 'motomarket_validate_refund_restock', 10, 3 );

/**
 * Track the refund currently being processed when stock restoration is requested.
 */
function motomarket_track_refund_for_restock( $refund, $args ) {
    if (
        ! is_a( $refund, 'WC_Order_Refund' ) ||
        empty( $args['restock_items'] ) ||
        empty( $args['line_items'] ) ||
        ! is_array( $args['line_items'] )
    ) {
        return;
    }

    $order_id = absint( $refund->get_parent_id() );

    if ( ! $order_id ) {
        return;
    }

    $GLOBALS['motomarket_active_refunds_for_restock'][ $order_id ] = $refund;
}
add_action( 'woocommerce_create_refund', 'motomarket_track_refund_for_restock', 20, 2 );

/**
 * Mark a refund only after an actual stock increase has occurred.
 */
function motomarket_mark_refund_as_restocked( $product_id, $old_stock, $new_stock, $order, $product ) {
    if (
        ! is_a( $order, 'WC_Order' ) ||
        ! is_numeric( $old_stock ) ||
        ! is_numeric( $new_stock ) ||
        (float) $new_stock <= (float) $old_stock
    ) {
        return;
    }

    $order_id = absint( $order->get_id() );
    $refund   = $GLOBALS['motomarket_active_refunds_for_restock'][ $order_id ] ?? null;

    if (
        ! is_a( $refund, 'WC_Order_Refund' ) ||
        absint( $refund->get_parent_id() ) !== $order_id
    ) {
        return;
    }

    $refund->update_meta_data( '_motomarket_restocked_stock', 'yes' );
    $refund->save();
}
add_action( 'woocommerce_restock_refunded_item', 'motomarket_mark_refund_as_restocked', 10, 5 );

/**
 * Release the request-local refund reference after refund processing.
 */
function motomarket_clear_active_refund_restock_reference( $order_id, $refund_id ) {
    $order_id = absint( $order_id );
    $refund   = $GLOBALS['motomarket_active_refunds_for_restock'][ $order_id ] ?? null;

    if ( is_a( $refund, 'WC_Order_Refund' ) && absint( $refund->get_id() ) === absint( $refund_id ) ) {
        unset( $GLOBALS['motomarket_active_refunds_for_restock'][ $order_id ] );
    }
}
add_action( 'woocommerce_order_partially_refunded', 'motomarket_clear_active_refund_restock_reference', PHP_INT_MAX, 2 );
add_action( 'woocommerce_order_fully_refunded', 'motomarket_clear_active_refund_restock_reference', PHP_INT_MAX, 2 );

/**
 * Prevent deletion of refunds that have actually restored stock.
 */
function motomarket_prevent_deleting_restocked_refund( $check, $refund, $force_delete ) {
    if (
        is_a( $refund, 'WC_Order_Refund' ) &&
        'yes' === $refund->get_meta( '_motomarket_restocked_stock', true )
    ) {
        return false;
    }

    return $check;
}
add_filter( 'woocommerce_pre_delete_order_refund', 'motomarket_prevent_deleting_restocked_refund', 10, 3 );



/**
 * Collect remote image URLs only from WooCommerce image payload fields.
 */
function motomarket_collect_vendor_rest_image_urls( $data, &$urls, $inside_image = false ) {
    if ( ! is_array( $data ) ) {
        return;
    }

    foreach ( $data as $key => $value ) {
        $key = (string) $key;

        if ( 'src' === $key && $inside_image && is_string( $value ) ) {
            $urls[] = $value;
            continue;
        }

        $nested_image_context = $inside_image || in_array( $key, array( 'image', 'images' ), true );

        if ( is_array( $value ) ) {
            motomarket_collect_vendor_rest_image_urls(
                $value,
                $urls,
                $nested_image_context
            );
        }
    }
}

/**
 * Prepare request-scoped remote image URL allowlist for vendor product writes.
 * WooCommerce permission checks and the existing ownership preflight remain authoritative.
 */
function motomarket_prepare_vendor_rest_image_download_limits( $response, $handler, $request ) {
    if ( is_wp_error( $response ) ) {
        return $response;
    }

    $user = wp_get_current_user();

    if (
        ! $user->exists()
        || ! in_array( 'motomarket_vendor', (array) $user->roles, true )
        || ! in_array( strtoupper( $request->get_method() ), array( 'POST', 'PUT', 'PATCH' ), true )
    ) {
        return $response;
    }

    $route = motomarket_rest_normalized_route( $request );

    $is_product_route = preg_match(
        '#^/wc/v[123]/products(?:/[0-9]+|/batch)?/?$#',
        $route
    );

    $is_variation_route = preg_match(
        '#^/wc/v[23]/products/[0-9]+/variations(?:/[0-9]+|/batch|/generate)?/?$#',
        $route
    );

    if ( ! $is_product_route && ! $is_variation_route ) {
        return $response;
    }

    $urls = array();
    motomarket_collect_vendor_rest_image_urls( $request->get_params(), $urls );

    if ( empty( $urls ) ) {
        return $response;
    }

    if ( ! isset( $GLOBALS['motomarket_vendor_rest_image_download_urls'] ) ) {
        $GLOBALS['motomarket_vendor_rest_image_download_urls'] = array();
    }

    foreach ( $urls as $url ) {
        $url = esc_url_raw( $url );

        if ( '' === $url ) {
            continue;
        }

        $parts = wp_parse_url( $url );

        if (
            ! is_array( $parts )
            || empty( $parts['host'] )
            || empty( $parts['scheme'] )
            || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true )
        ) {
            continue;
        }

        $GLOBALS['motomarket_vendor_rest_image_download_urls'][ hash( 'sha256', $url ) ] = true;
    }

    return $response;
}
add_filter(
    'rest_request_before_callbacks',
    'motomarket_prepare_vendor_rest_image_download_limits',
    20,
    3
);

/**
 * Apply a timeout and response-size cap only to marked WooCommerce image downloads.
 */
function motomarket_limit_vendor_rest_image_download_args( $args, $url ) {
    if (
        empty( $args['stream'] )
        || empty( $args['filename'] )
        || 'GET' !== strtoupper( $args['method'] ?? 'GET' )
    ) {
        return $args;
    }

    $url  = esc_url_raw( $url );
    $hash = hash( 'sha256', $url );

    if ( empty( $GLOBALS['motomarket_vendor_rest_image_download_urls'][ $hash ] ) ) {
        return $args;
    }

    $args['timeout']             = 30;
    $args['limit_response_size'] = 10 * 1024 * 1024;

    $GLOBALS['motomarket_vendor_rest_image_download_active_url'] = $hash;

    return $args;
}
add_filter(
    'http_request_args',
    'motomarket_limit_vendor_rest_image_download_args',
    20,
    2
);

/**
 * Do not allow a marked vendor image download to fall back to Streams transport.
 */
function motomarket_require_curl_for_vendor_rest_image_download( $preempt, $args, $url ) {
    if ( false !== $preempt ) {
        return $preempt;
    }

    if (
        empty( $args['stream'] )
        || empty( $args['filename'] )
        || 'GET' !== strtoupper( $args['method'] ?? 'GET' )
    ) {
        return $preempt;
    }

    $url  = esc_url_raw( $url );
    $hash = hash( 'sha256', $url );

    if ( empty( $GLOBALS['motomarket_vendor_rest_image_download_urls'][ $hash ] ) ) {
        return $preempt;
    }

    if (
        ! function_exists( 'curl_init' )
        || ! defined( 'CURLOPT_XFERINFOFUNCTION' )
        || ! defined( 'CURLOPT_NOPROGRESS' )
        || ! defined( 'CURLOPT_MAXFILESIZE_LARGE' )
    ) {
        return new WP_Error(
            'motomarket_vendor_image_curl_required',
            'دانلود تصویر از راه دور برای فروشندگان به پشتیبانی cURL نیاز دارد.'
        );
    }

    return $preempt;
}
add_filter(
    'pre_http_request',
    'motomarket_require_curl_for_vendor_rest_image_download',
    10,
    3
);

/**
 * Enforce the 10 MiB transfer ceiling on the cURL download, including redirects.
 */
function motomarket_limit_vendor_rest_image_download_curl( &$handle, $parsed_args, $url ) {
    $url_hash = hash( 'sha256', esc_url_raw( $url ) );

    if (
        empty( $GLOBALS['motomarket_vendor_rest_image_download_active_url'] )
        || $GLOBALS['motomarket_vendor_rest_image_download_active_url'] !== $url_hash
        || empty( $parsed_args['stream'] )
        || empty( $parsed_args['filename'] )
        || 'GET' !== strtoupper( $parsed_args['method'] ?? 'GET' )
    ) {
        return;
    }

    $max_bytes = 10 * 1024 * 1024;

    curl_setopt( $handle, CURLOPT_NOPROGRESS, false );
    curl_setopt( $handle, CURLOPT_MAXFILESIZE_LARGE, $max_bytes );
    curl_setopt(
        $handle,
        CURLOPT_XFERINFOFUNCTION,
        static function ( $curl_handle, $download_total, $downloaded, $upload_total, $uploaded ) use ( $max_bytes ) {
            return $downloaded > $max_bytes ? 1 : 0;
        }
    );
}
add_action(
    'http_api_curl',
    'motomarket_limit_vendor_rest_image_download_curl',
    10,
    3
);

/**
 * Clear the active cURL marker when the HTTP request finishes.
 */
function motomarket_clear_vendor_rest_image_download_active( $response, $context, $class, $parsed_args, $url ) {
    $url_hash = hash( 'sha256', esc_url_raw( $url ) );

    if (
        isset( $GLOBALS['motomarket_vendor_rest_image_download_active_url'] )
        && $GLOBALS['motomarket_vendor_rest_image_download_active_url'] === $url_hash
    ) {
        unset( $GLOBALS['motomarket_vendor_rest_image_download_active_url'] );
    }
}
add_action(
    'http_api_debug',
    'motomarket_clear_vendor_rest_image_download_active',
    10,
    5
);

/**
 * Clear request-scoped image URL state after the REST endpoint callback.
 */
function motomarket_clear_vendor_rest_image_download_limits( $response, $handler, $request ) {
    unset(
        $GLOBALS['motomarket_vendor_rest_image_download_urls'],
        $GLOBALS['motomarket_vendor_rest_image_download_active_url']
    );

    return $response;
}
add_filter(
    'rest_request_after_callbacks',
    'motomarket_clear_vendor_rest_image_download_limits',
    20,
    3
);

/**
 * Customer sign-in with mobile number and SMS code (MM-CUST-AUTH).
 */
require_once __DIR__ . '/includes/customer-mobile-login.php';
