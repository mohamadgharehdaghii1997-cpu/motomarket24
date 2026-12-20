<?php
/**
 * MotoMarket Child Theme Functions
 */

add_action( 'wp_enqueue_scripts', 'motomarket_enqueue_styles' );

function motomarket_enqueue_styles() {
    wp_enqueue_style(
        'motomarket-parent-style',
        get_template_directory_uri() . '/style.css'
    );

    // daisyUI 5 + silk theme, built from assets/src/daisy.css (npm run build:css).
    $child_deps = array( 'motomarket-parent-style' );
    $daisy_path = get_stylesheet_directory() . '/assets/css/daisy.css';

    if ( file_exists( $daisy_path ) ) {
        wp_enqueue_style(
            'motomarket-daisyui',
            get_stylesheet_directory_uri() . '/assets/css/daisy.css',
            array( 'motomarket-parent-style' ),
            filemtime( $daisy_path )
        );
        $child_deps[] = 'motomarket-daisyui';
    }

    wp_enqueue_style(
        'motomarket-child-style',
        get_stylesheet_uri(),
        $child_deps,
        filemtime( get_stylesheet_directory() . '/style.css' )
    );
}


/**
 * MotoMarket: Load live product suggestions on every public page, because the
 * header search form ([motomarket_header_search]) is part of the site header.
 */
function motomarket_enqueue_live_suggestions() {
    if ( is_admin() ) {
        return;
    }

    $script_path = get_stylesheet_directory() . '/assets/js/store-suggestions.js';

    if ( file_exists( $script_path ) ) {
        wp_enqueue_script(
            'motomarket-store-suggestions',
            get_stylesheet_directory_uri() . '/assets/js/store-suggestions.js',
            array(),
            filemtime( $script_path ),
            true
        );
    }
}
add_action( 'wp_enqueue_scripts', 'motomarket_enqueue_live_suggestions' );

/**
 * MotoMarket: Automatic WooCommerce product category cards.
 */
if ( ! function_exists( 'motomarket_render_product_categories' ) ) {
    function motomarket_render_product_categories() {
        // Display category cards on the main WooCommerce shop page and the homepage.
        if ( ! function_exists( 'is_shop' ) || ( ! is_shop() && ! is_front_page() ) ) {
            return '';
        }

        $category_ids = array( 17, 18, 19, 20, 21, 22, 23, 24 );

        $output = '<section id="motomarket-shop-categories" class="motomarket-category-section" aria-label="دسته‌بندی قطعات">';
        $output .= '<h2 class="motomarket-category-heading">دسته‌بندی قطعات</h2>';
        $output .= '<div class="motomarket-category-grid">';

        foreach ( $category_ids as $category_id ) {
            $category = get_term( $category_id, 'product_cat' );

            if ( ! $category || is_wp_error( $category ) ) {
                continue;
            }

            $category_link = get_term_link( $category );

            if ( is_wp_error( $category_link ) ) {
                continue;
            }

            $thumbnail_id = get_term_meta( $category_id, 'thumbnail_id', true );

            $output .= '<a class="motomarket-category-card" href="' . esc_url( $category_link ) . '">';

            if ( $thumbnail_id ) {
                $output .= wp_get_attachment_image(
                    $thumbnail_id,
                    'woocommerce_thumbnail',
                    false,
                    array(
                        'class'   => 'motomarket-category-card__image',
                        'alt'     => esc_attr( $category->name ),
                        'loading' => 'lazy',
                    )
                );
            }

            $output .= '<span class="motomarket-category-card__title">' . esc_html( $category->name ) . '</span>';
            $output .= '</a>';
        }

        $output .= '</div></section>';

        return $output;
    }

    add_shortcode( 'motomarket_product_categories', 'motomarket_render_product_categories' );
}

/**
 * MotoMarket: Search products within the currently selected public category.
 */
function motomarket_render_category_search() {
    if ( ! function_exists( 'is_product_category' ) || ! is_product_category() ) {
        return '';
    }

    $category = get_queried_object();

    if ( ! $category || is_wp_error( $category ) || empty( $category->term_id ) ) {
        return '';
    }

    $category_url = get_term_link( $category );

    if ( is_wp_error( $category_url ) ) {
        return '';
    }

    $search = isset( $_GET['s'] )
        ? sanitize_text_field( wp_unslash( $_GET['s'] ) )
        : '';

    $output  = '<form class="motomarket-category-search motomarket-public-search" role="search" method="get" action="' . esc_url( $category_url ) . '" autocomplete="off"';
    $output .= ' data-ajax-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '"';
    $output .= ' data-nonce="' . esc_attr( wp_create_nonce( 'motomarket_public_suggest' ) ) . '"';
    $output .= ' data-category-id="' . esc_attr( (int) $category->term_id ) . '">';
    $output .= '<label class="screen-reader-text" for="motomarket-category-search-input">جست‌وجو در این دسته</label>';
    $output .= '<div class="mm-search__bar tw:join">';
    $output .= '<input id="motomarket-category-search-input" class="tw:input tw:join-item" type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="نام قطعه موردنظر را در این دسته جست‌وجو کن..." />';
    $output .= '<button type="submit" class="mm-search__submit tw:btn tw:btn-primary tw:join-item">جست‌وجو</button>';
    $output .= '</div>';
    $output .= '<input type="hidden" name="post_type" value="product" />';
    $output .= '<div class="motomarket-search-suggestions" role="listbox" aria-label="پیشنهادهای محصولات"></div>';
    $output .= '</form>';

    return $output;
}
add_shortcode( 'motomarket_category_search', 'motomarket_render_category_search' );

/**
 * MotoMarket: Homepage public product search form with live suggestions.
 */
function motomarket_render_home_search_form() {
    $output  = '<form role="search" method="get" class="motomarket-home-search motomarket-public-search" action="' . esc_url( home_url( '/' ) ) . '" autocomplete="off"';
    $output .= ' data-ajax-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '"';
    $output .= ' data-nonce="' . esc_attr( wp_create_nonce( 'motomarket_public_suggest' ) ) . '"';
    $output .= ' data-category-id="0">';
    $output .= '<div class="mm-search__bar tw:join">';
    $output .= '<input class="tw:input tw:input-lg tw:join-item" type="search" name="s" placeholder="مثلاً لنت ترمز..." aria-label="نام قطعه موردنظر" required>';
    $output .= '<button type="submit" class="mm-search__submit tw:btn tw:btn-primary tw:btn-lg tw:join-item">جستجو</button>';
    $output .= '</div>';
    $output .= '<input type="hidden" name="post_type" value="product">';
    $output .= '<div class="motomarket-search-suggestions" role="listbox" aria-label="پیشنهادهای محصولات"></div>';
    $output .= '</form>';

    return $output;
}
add_shortcode( 'motomarket_home_search_form', 'motomarket_render_home_search_form' );

/**
 * MotoMarket: Compact product search for the site header, on every page that
 * uses the header template part except the homepage. Same live suggestions as the
 * homepage form (class motomarket-public-search).
 */
function motomarket_render_header_search() {
    // The homepage hero already has the main search form.
    if ( is_front_page() ) {
        return '';
    }

    $current = ( is_search() && 'product' === get_query_var( 'post_type' ) ) ? get_search_query() : '';

    $output  = '<form role="search" method="get" class="mm-header-search motomarket-public-search" action="' . esc_url( home_url( '/' ) ) . '" autocomplete="off"';
    $output .= ' data-ajax-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '"';
    $output .= ' data-nonce="' . esc_attr( wp_create_nonce( 'motomarket_public_suggest' ) ) . '"';
    $output .= ' data-category-id="0">';
    $output .= '<div class="mm-search__bar tw:join">';
    $output .= '<input class="tw:input tw:join-item" type="search" name="s" value="' . esc_attr( $current ) . '" placeholder="جستجوی قطعه..." aria-label="جستجوی قطعه در همه فروشگاه‌ها" required>';
    $output .= '<button type="submit" class="mm-search__submit tw:btn tw:btn-primary tw:btn-square tw:join-item" aria-label="جستجو">';
    $output .= '<svg class="mm-search__icon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path fill="currentColor" d="M10.5 3a7.5 7.5 0 0 1 5.96 12.06l4.24 4.24-1.4 1.4-4.24-4.24A7.5 7.5 0 1 1 10.5 3Zm0 2a5.5 5.5 0 1 0 0 11 5.5 5.5 0 0 0 0-11Z"/></svg>';
    $output .= '</button>';
    $output .= '</div>';
    $output .= '<input type="hidden" name="post_type" value="product">';
    $output .= '<div class="motomarket-search-suggestions" role="listbox" aria-label="پیشنهادهای محصولات"></div>';
    $output .= '</form>';

    return $output;
}
add_shortcode( 'motomarket_header_search', 'motomarket_render_header_search' );

/**
 * MotoMarket: Store taxonomy for WooCommerce products.
 */
function motomarket_register_store_taxonomy() {
    $labels = array(
        'name'              => 'فروشگاه‌ها',
        'singular_name'     => 'فروشگاه',
        'search_items'      => 'جست‌وجوی فروشگاه‌ها',
        'all_items'         => 'همه فروشگاه‌ها',
        'edit_item'         => 'ویرایش فروشگاه',
        'update_item'       => 'به‌روزرسانی فروشگاه',
        'add_new_item'      => 'افزودن فروشگاه جدید',
        'new_item_name'     => 'نام فروشگاه جدید',
        'menu_name'         => 'فروشگاه‌ها',
    );

    register_taxonomy(
        'motomarket_store',
        array( 'product' ),
        array(
            'labels'            => $labels,
            'hierarchical'      => true,
            'public'            => true,
            'show_ui'           => true,
            'show_admin_column' => true,
            'show_in_rest'      => true,
            'query_var'         => true,
            'capabilities'      => array(
                'manage_terms' => 'manage_options',
                'edit_terms'   => 'manage_options',
                'delete_terms' => 'manage_options',
                'assign_terms' => 'manage_options',
            ),
            'rewrite'           => array( 'slug' => 'product-store' ),
        )
    );
}
add_action( 'init', 'motomarket_register_store_taxonomy' );


/**
 * MotoMarket: Independent store content type.
 */
function motomarket_register_store_post_type() {
    $labels = array(
        'name'                  => 'فروشگاه‌ها',
        'singular_name'         => 'فروشگاه',
        'menu_name'             => 'فروشگاه‌ها',
        'add_new'               => 'افزودن فروشگاه',
        'add_new_item'          => 'افزودن فروشگاه جدید',
        'edit_item'             => 'ویرایش فروشگاه',
        'new_item'              => 'فروشگاه جدید',
        'view_item'             => 'مشاهده فروشگاه',
        'search_items'          => 'جست‌وجوی فروشگاه‌ها',
        'not_found'             => 'فروشگاهی پیدا نشد',
        'not_found_in_trash'    => 'فروشگاهی در زباله‌دان نیست',
        'all_items'             => 'همه فروشگاه‌ها',
    );

    register_post_type(
        'motomarket_shop',
        array(
            'labels'             => $labels,
            'public'             => true,
            'show_ui'            => true,
            'show_in_rest'       => true,
            'has_archive'        => true,
            'rewrite'            => array( 'slug' => 'stores', 'with_front' => false ),
            'menu_icon'          => 'dashicons-store',
            'supports'           => array( 'title', 'editor', 'thumbnail', 'excerpt' ),
        )
    );
}
add_action( 'init', 'motomarket_register_store_post_type' );

/**
 * MotoMarket: Connect WooCommerce products to independent stores.
 */
function motomarket_add_product_store_metabox() {
    add_meta_box(
        'motomarket_product_store',
        'فروشگاه مربوط به این محصول',
        'motomarket_render_product_store_metabox',
        'product',
        'side',
        'default'
    );
}
add_action( 'add_meta_boxes', 'motomarket_add_product_store_metabox' );

function motomarket_render_product_store_metabox( $post ) {
    $selected_store = absint( get_post_meta( $post->ID, '_motomarket_shop_id', true ) );

    // Vendors can see their assigned store, but cannot change it.
    if ( in_array( 'motomarket_vendor', (array) wp_get_current_user()->roles, true ) ) {
        $store = $selected_store ? get_post( $selected_store ) : null;

        if ( $store && 'motomarket_shop' === $store->post_type ) {
            echo '<p>' . esc_html( $store->post_title ) . '</p>';
        } else {
            echo '<p>هنوز فروشگاهی به این محصول اختصاص داده نشده است.</p>';
        }

        return;
    }

    // Only administrators can change the product's store assignment.
    if ( ! current_user_can( 'manage_options' ) ) {
        echo '<p>تغییر فروشگاه فقط توسط مدیر اصلی امکان‌پذیر است.</p>';
        return;
    }

    wp_nonce_field( 'motomarket_save_product_store', 'motomarket_product_store_nonce' );

    $stores = get_posts( array(
        'post_type'      => 'motomarket_shop',
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'orderby'        => 'title',
        'order'          => 'ASC',
    ) );

    echo '<select name="motomarket_shop_id" style="width:100%;">';
    echo '<option value="">انتخاب فروشگاه</option>';

    foreach ( $stores as $store ) {
        printf(
            '<option value="%s" %s>%s</option>',
            esc_attr( $store->ID ),
            selected( $selected_store, $store->ID, false ),
            esc_html( $store->post_title )
        );
    }

    echo '</select>';
}

function motomarket_save_product_store( $post_id ) {
    // Never allow vendors to change product-store relationships.
    if ( in_array( 'motomarket_vendor', (array) wp_get_current_user()->roles, true ) ) {
        return;
    }

    // Store assignment is restricted to administrators.
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    if ( ! isset( $_POST['motomarket_product_store_nonce'] ) ) {
        return;
    }

    if ( ! wp_verify_nonce(
        sanitize_text_field( wp_unslash( $_POST['motomarket_product_store_nonce'] ) ),
        'motomarket_save_product_store'
    ) ) {
        return;
    }

    if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
        return;
    }

    if ( wp_is_post_revision( $post_id ) || 'product' !== get_post_type( $post_id ) ) {
        return;
    }

    if ( ! current_user_can( 'edit_post', $post_id ) ) {
        return;
    }

    if ( isset( $_POST['motomarket_shop_id'] ) ) {
        $store_id = absint( $_POST['motomarket_shop_id'] );

        if ( $store_id && 'motomarket_shop' === get_post_type( $store_id ) ) {
            update_post_meta( $post_id, '_motomarket_shop_id', $store_id );
        } else {
            delete_post_meta( $post_id, '_motomarket_shop_id' );
        }
    }
}
add_action( 'save_post_product', 'motomarket_save_product_store' );


/**
 * MotoMarket: Store-specific categories, search and product listing.
 */
function motomarket_render_single_store_page() {
    $store_id = get_queried_object_id();

    if ( ! $store_id || 'motomarket_shop' !== get_post_type( $store_id ) ) {
        return '';
    }

    $search = isset( $_GET['shop_search'] )
        ? sanitize_text_field( wp_unslash( $_GET['shop_search'] ) )
        : '';

    $category_slug = isset( $_GET['shop_category'] )
        ? sanitize_title( wp_unslash( $_GET['shop_category'] ) )
        : '';

    $category_ids = array( 17, 18, 19, 20, 21, 22, 23, 24 );
    $base_url     = get_permalink( $store_id );
    $active_category = null;

    if ( '' !== $category_slug ) {
        $active_category = get_term_by( 'slug', $category_slug, 'product_cat' );

        if (
            ! $active_category ||
            is_wp_error( $active_category ) ||
            ! in_array( (int) $active_category->term_id, $category_ids, true )
        ) {
            $category_slug = '';
            $active_category = null;
        }
    }

    $is_filtered = ( '' !== $search || '' !== $category_slug );

    ob_start();

    echo '<div class="motomarket-store-page">';

    // Show management links only to the exact owner of this store.
    $store_owner_id = absint( get_post_meta( $store_id, '_motomarket_owner_user_id', true ) );
    $current_user_id = get_current_user_id();

    if ( $current_user_id && $current_user_id === $store_owner_id ) {
        echo '<nav class="motomarket-store-management" aria-label="مدیریت فروشگاه">';
        echo '<a class="motomarket-store-management__title tw:btn tw:btn-primary tw:btn-sm" href="' . esc_url( admin_url() ) . '">مدیریت فروشگاه من</a>';
        echo '</nav>';
    }


    // Search form. Keep the selected category during searches.
    echo '<form class="motomarket-store-search" method="get" action="' . esc_url( $base_url ) . '" autocomplete="off"';
    echo ' data-ajax-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '"';
    echo ' data-nonce="' . esc_attr( wp_create_nonce( 'motomarket_store_suggest' ) ) . '"';
    echo ' data-store-id="' . esc_attr( $store_id ) . '"';
    echo ' data-category="' . esc_attr( $category_slug ) . '">';

    echo '<div class="mm-search__bar tw:join">';
    echo '<input class="tw:input tw:join-item" type="search" name="shop_search" value="' . esc_attr( $search ) . '" placeholder="نام قطعه موردنظر را جست‌وجو کن..." aria-label="جست‌وجوی محصولات این فروشگاه">';
    echo '<button type="submit" class="mm-search__submit tw:btn tw:btn-primary tw:join-item">جست‌وجو</button>';
    echo '</div>';
    echo '<div class="motomarket-search-suggestions" role="listbox" aria-label="پیشنهادهای محصولات"></div>';

    if ( '' !== $category_slug ) {
        echo '<input type="hidden" name="shop_category" value="' . esc_attr( $category_slug ) . '">';
    }

    echo '</form>';

    // Show the eight category cards only in the main store view.
    if ( ! $is_filtered ) {
        echo '<section class="motomarket-category-section" aria-label="دسته‌بندی قطعات این فروشگاه">';
        echo '<h2 class="motomarket-category-heading">دسته‌بندی قطعات</h2>';
        echo '<div class="motomarket-category-grid">';

        foreach ( $category_ids as $category_id ) {
            $category = get_term( $category_id, 'product_cat' );

            if ( ! $category || is_wp_error( $category ) ) {
                continue;
            }

            $category_url = add_query_arg(
                'shop_category',
                $category->slug,
                $base_url
            );

            $thumbnail_id = get_term_meta( $category_id, 'thumbnail_id', true );

            echo '<a class="motomarket-category-card" href="' . esc_url( $category_url ) . '">';

            if ( $thumbnail_id ) {
                echo wp_get_attachment_image(
                    $thumbnail_id,
                    'woocommerce_thumbnail',
                    false,
                    array(
                        'class'   => 'motomarket-category-card__image',
                        'alt'     => esc_attr( $category->name ),
                        'loading' => 'lazy',
                    )
                );
            }

            echo '<span class="motomarket-category-card__title">' . esc_html( $category->name ) . '</span>';
            echo '</a>';
        }

        echo '</div></section>';
    }

    // Show products only after a category is selected or a search is submitted.
    if ( $is_filtered ) {
        $query_args = array(
            'post_type'      => 'product',
            'post_status'    => 'publish',
            'posts_per_page' => 12,
            'paged'          => isset( $_GET['shop_page'] ) ? max( 1, absint( $_GET['shop_page'] ) ) : 1,
            'meta_query'     => array(
                array(
                    'key'     => '_motomarket_shop_id',
                    'value'   => $store_id,
                    'compare' => '=',
                    'type'    => 'NUMERIC',
                ),
            ),
        );

        if ( '' !== $search ) {
            $query_args['s'] = $search;
        }

        if ( $active_category ) {
            $query_args['tax_query'] = array(
                array(
                    'taxonomy'         => 'product_cat',
                    'field'            => 'term_id',
                    'terms'            => array( $active_category->term_id ),
                    'include_children' => true,
                ),
            );
        }

        $products_query = new WP_Query( $query_args );

        echo '<section class="motomarket-store-products">';

        if ( $active_category ) {
            echo '<h2 class="motomarket-store-products__heading">' . esc_html( $active_category->name ) . '</h2>';
        } elseif ( '' !== $search ) {
            echo '<h2 class="motomarket-store-products__heading">نتایج جست‌وجو برای: ' . esc_html( $search ) . '</h2>';
        }

        echo '<a class="motomarket-store-back tw:link" href="' . esc_url( $base_url ) . '">بازگشت به دسته‌بندی‌ها</a>';

        if ( $products_query->have_posts() ) {
            wc_setup_loop(
                array(
                    'columns'      => 3,
                    'name'         => 'motomarket_store',
                    'motomarket_store_id' => absint( $store_id ),
                    'is_shortcode' => true,
                )
            );

            woocommerce_product_loop_start();

            while ( $products_query->have_posts() ) {
                $products_query->the_post();
                wc_get_template_part( 'content', 'product' );
            }

            woocommerce_product_loop_end();

            wp_reset_postdata();
            wc_reset_loop();

            if ( $products_query->max_num_pages > 1 ) {
                $page_args = array();

                if ( '' !== $search ) {
                    $page_args['shop_search'] = $search;
                }

                if ( '' !== $category_slug ) {
                    $page_args['shop_category'] = $category_slug;
                }

                $pagination_base = add_query_arg(
                    array_merge( $page_args, array( 'shop_page' => '%#%' ) ),
                    $base_url
                );

                echo '<nav class="motomarket-store-pagination" aria-label="صفحه‌بندی محصولات">';
                echo paginate_links(
                    array(
                        'base'      => $pagination_base,
                        'format'    => '',
                        'current'   => max( 1, absint( $query_args['paged'] ) ),
                        'total'     => $products_query->max_num_pages,
                        'prev_text' => 'قبلی',
                        'next_text' => 'بعدی',
                    )
                );
                echo '</nav>';
            }
        } else {
            echo '<p class="motomarket-store-no-products">محصولی با این مشخصات در این فروشگاه پیدا نشد.</p>';
        }

        echo '</section>';

        wp_reset_postdata();
    }

    echo '</div>';

    return ob_get_clean();
}
add_shortcode( 'motomarket_single_store', 'motomarket_render_single_store_page' );

/**
 * MotoMarket: Footer brand for the dark bottom banner. On a single store page
 * (every existing and future store) it shows and links to that store; on all
 * other pages it keeps the marketplace brand and home link.
 */
function motomarket_render_footer_brand() {
    $name = 'موتومارکت';
    $url  = home_url( '/' );
    $rel  = ' rel="home"';

    if ( is_singular( 'motomarket_shop' ) ) {
        $store = get_queried_object();

        if ( $store instanceof WP_Post && 'motomarket_shop' === $store->post_type ) {
            $name = get_the_title( $store );
            $url  = get_permalink( $store );
            $rel  = '';
        }
    }

    return '<p class="mm-brand mm-brand--footer"><a href="' . esc_url( $url ) . '"' . $rel . '>' . esc_html( $name ) . '</a></p>';
}
add_shortcode( 'motomarket_footer_brand', 'motomarket_render_footer_brand' );


/**
 * MotoMarket: product_visibility terms that WooCommerce keeps out of search
 * results; live suggestions follow the same rules (audit finding L2).
 */
function motomarket_suggestion_visibility_exclusions() {
    $names = array( 'exclude-from-search' );

    if ( 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
        $names[] = 'outofstock';
    }

    return array(
        'taxonomy' => 'product_visibility',
        'field'    => 'name',
        'terms'    => $names,
        'operator' => 'NOT IN',
    );
}

/**
 * MotoMarket: AJAX live product suggestions for a specific store.
 */
function motomarket_ajax_store_suggestions() {
    check_ajax_referer( 'motomarket_store_suggest', 'nonce' );

    $store_id = isset( $_POST['store_id'] ) ? absint( $_POST['store_id'] ) : 0;
    $term     = isset( $_POST['term'] ) ? sanitize_text_field( wp_unslash( $_POST['term'] ) ) : '';
    $category_slug = isset( $_POST['category'] )
        ? sanitize_title( wp_unslash( $_POST['category'] ) )
        : '';

    if (
        ! $store_id ||
        'motomarket_shop' !== get_post_type( $store_id ) ||
        'publish' !== get_post_status( $store_id ) ||
        '' === $term
    ) {
        wp_send_json_success( array() );
    }

    $args = array(
        'post_type'      => 'product',
        'post_status'    => 'publish',
        'posts_per_page' => 6,
        's'              => $term,
        'no_found_rows'  => true,
        'has_password'   => false,
        'tax_query'      => array( motomarket_suggestion_visibility_exclusions() ),
        'meta_query'     => array(
            array(
                'key'     => '_motomarket_shop_id',
                'value'   => $store_id,
                'compare' => '=',
                'type'    => 'NUMERIC',
            ),
        ),
    );

    if ( '' !== $category_slug ) {
        $category = get_term_by( 'slug', $category_slug, 'product_cat' );
        $allowed_category_ids = array( 17, 18, 19, 20, 21, 22, 23, 24 );

        if (
            $category &&
            ! is_wp_error( $category ) &&
            in_array( (int) $category->term_id, $allowed_category_ids, true )
        ) {
            $args['tax_query'] = array(
                motomarket_suggestion_visibility_exclusions(),
                array(
                    'taxonomy'         => 'product_cat',
                    'field'            => 'term_id',
                    'terms'            => array( $category->term_id ),
                    'include_children' => true,
                ),
            );
        }
    }

    $query = new WP_Query( $args );
    $suggestions = array();

    while ( $query->have_posts() ) {
        $query->the_post();

        $category_name = '';
        $product_categories = get_the_terms( get_the_ID(), 'product_cat' );
        $allowed_category_ids = array( 17, 18, 19, 20, 21, 22, 23, 24 );

        if ( $product_categories && ! is_wp_error( $product_categories ) ) {
            foreach ( $product_categories as $product_category ) {
                if ( in_array( (int) $product_category->term_id, $allowed_category_ids, true ) ) {
                    $category_name = $product_category->name;
                    break;
                }
            }
        }

        $suggestions[] = array(
            'title'    => get_the_title(),
            'url'      => get_permalink(),
            'category' => $category_name,
        );
    }

    wp_reset_postdata();

    wp_send_json_success( $suggestions );
}
add_action( 'wp_ajax_motomarket_store_suggest', 'motomarket_ajax_store_suggestions' );
add_action( 'wp_ajax_nopriv_motomarket_store_suggest', 'motomarket_ajax_store_suggestions' );


/**
 * MotoMarket: Public live suggestions across all marketplace stores.
 */
function motomarket_ajax_public_suggestions() {
    check_ajax_referer( 'motomarket_public_suggest', 'nonce' );

    $term = isset( $_POST['term'] )
        ? sanitize_text_field( wp_unslash( $_POST['term'] ) )
        : '';

    $category_id = isset( $_POST['category_id'] )
        ? absint( $_POST['category_id'] )
        : 0;

    $allowed_category_ids = array( 17, 18, 19, 20, 21, 22, 23, 24 );

    if ( mb_strlen( $term ) < 2 ) {
        wp_send_json_success( array() );
    }

    $tax_query = array(
        motomarket_suggestion_visibility_exclusions(),
        array(
            'taxonomy'         => 'product_cat',
            'field'            => 'term_id',
            'terms'            => $allowed_category_ids,
            'include_children' => true,
        ),
    );

    if ( $category_id ) {
        if ( ! in_array( $category_id, $allowed_category_ids, true ) ) {
            wp_send_json_success( array() );
        }

        $tax_query = array(
            motomarket_suggestion_visibility_exclusions(),
            array(
                'taxonomy'         => 'product_cat',
                'field'            => 'term_id',
                'terms'            => array( $category_id ),
                'include_children' => true,
            ),
        );
    }

    $query = new WP_Query(
        array(
            'post_type'      => 'product',
            'post_status'    => 'publish',
            'posts_per_page' => 6,
            's'              => $term,
            'no_found_rows'  => true,
            'has_password'   => false,
            'tax_query'      => $tax_query,
            'meta_query'     => array(
                array(
                    'key'     => '_motomarket_shop_id',
                    'compare' => 'EXISTS',
                ),
            ),
        )
    );

    $suggestions = array();

    while ( $query->have_posts() ) {
        $query->the_post();

        $product_id = get_the_ID();
        $product_categories = get_the_terms( $product_id, 'product_cat' );
        $category_name = '';

        if ( $product_categories && ! is_wp_error( $product_categories ) ) {
            foreach ( $product_categories as $product_category ) {
                if ( in_array( (int) $product_category->term_id, $allowed_category_ids, true ) ) {
                    $category_name = $product_category->name;
                    break;
                }
            }
        }

        $store_id = absint( get_post_meta( $product_id, '_motomarket_shop_id', true ) );
        $store_name = '';

        if ( $store_id && 'motomarket_shop' === get_post_type( $store_id ) && 'publish' === get_post_status( $store_id ) ) {
            $store_name = get_the_title( $store_id );
        }

        $suggestions[] = array(
            'title'    => get_the_title(),
            'url'      => get_permalink(),
            'category' => $category_name,
            'store'    => $store_name,
        );
    }

    wp_reset_postdata();

    wp_send_json_success( $suggestions );
}
add_action( 'wp_ajax_motomarket_public_suggest', 'motomarket_ajax_public_suggestions' );
add_action( 'wp_ajax_nopriv_motomarket_public_suggest', 'motomarket_ajax_public_suggestions' );



/**
 * MotoMarket: Real WooCommerce cart quantity feedback for product cards.
 */

/**
 * Add a feedback container after each loop add-to-cart button.
 */
function motomarket_add_cart_feedback_container( $link, $product, $args ) {
    if ( ! $product instanceof WC_Product ) {
        return $link;
    }

    $product_id = $product->get_id();

    $feedback = sprintf(
        '<span class="motomarket-cart-feedback" data-product-id="%1$d" aria-live="polite" aria-atomic="true"></span>',
        absint( $product_id )
    );

    return $link . $feedback;
}
add_filter( 'woocommerce_loop_add_to_cart_link', 'motomarket_add_cart_feedback_container', 20, 3 );


/**
 * Return real cart quantities for requested product IDs.
 */
function motomarket_ajax_get_cart_quantities() {
    check_ajax_referer( 'motomarket_cart_quantities', 'nonce' );

    if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
        wp_send_json_error( array( 'message' => 'Cart is unavailable.' ) );
    }

    $product_ids = isset( $_POST['product_ids'] ) && is_array( $_POST['product_ids'] )
        ? array_values( array_unique( array_filter( array_map( 'absint', wp_unslash( $_POST['product_ids'] ) ) ) ) )
        : array();

    $quantities = array_fill_keys( $product_ids, 0 );

    if ( ! empty( $product_ids ) ) {
        foreach ( WC()->cart->get_cart() as $cart_item ) {
            $product_id = absint( $cart_item['product_id'] ?? 0 );

            if ( isset( $quantities[ $product_id ] ) ) {
                $quantities[ $product_id ] += absint( $cart_item['quantity'] ?? 0 );
            }
        }
    }

    wp_send_json_success(
        array(
            'quantities' => $quantities,
        )
    );
}
add_action( 'wp_ajax_motomarket_get_cart_quantities', 'motomarket_ajax_get_cart_quantities' );
add_action( 'wp_ajax_nopriv_motomarket_get_cart_quantities', 'motomarket_ajax_get_cart_quantities' );


/**
 * Load cart feedback script only on product listing pages.
 */
function motomarket_enqueue_cart_feedback_script() {
    if (
        ! function_exists( 'is_shop' )
        || ( ! is_shop() && ! is_product_category() && ! is_singular( 'motomarket_shop' ) )
    ) {
        return;
    }

    $script_path = get_stylesheet_directory() . '/assets/js/cart-feedback.js';

    if ( ! file_exists( $script_path ) ) {
        return;
    }

    wp_enqueue_script(
        'motomarket-cart-feedback',
        get_stylesheet_directory_uri() . '/assets/js/cart-feedback.js',
        array( 'jquery', 'wc-add-to-cart' ),
        filemtime( $script_path ),
        true
    );

    wp_localize_script(
        'motomarket-cart-feedback',
        'motomarketCartFeedback',
        array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'motomarket_cart_quantities' ),
        )
    );
}
add_action( 'wp_enqueue_scripts', 'motomarket_enqueue_cart_feedback_script', 30 );


/**
 * MotoMarket: product card details, product facts and bookmarks.
 */
require_once get_stylesheet_directory() . '/inc/product-extras.php';
