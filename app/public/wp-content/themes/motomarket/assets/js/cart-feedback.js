jQuery(function ($) {
    'use strict';

    if (typeof motomarketCartFeedback === 'undefined') {
        return;
    }

    const numberFormatter = new Intl.NumberFormat('fa-IR');

    /**
     * Read product IDs currently displayed in product cards.
     */
    function getProductIds() {
        const ids = [];

        $('.motomarket-cart-feedback').each(function () {
            const id = parseInt($(this).attr('data-product-id'), 10);

            if (id > 0 && !ids.includes(id)) {
                ids.push(id);
            }
        });

        return ids;
    }

    /**
     * Fetch real product quantities from the WooCommerce cart.
     */
    function refreshCartQuantities() {
        const productIds = getProductIds();

        if (!productIds.length) {
            return;
        }

        $.ajax({
            url: motomarketCartFeedback.ajaxUrl,
            type: 'POST',
            dataType: 'json',
            data: {
                action: 'motomarket_get_cart_quantities',
                nonce: motomarketCartFeedback.nonce,
                product_ids: productIds
            }
        }).done(function (response) {
            if (
                !response ||
                !response.success ||
                !response.data ||
                !response.data.quantities
            ) {
                return;
            }

            $('.motomarket-cart-feedback').each(function () {
                const $feedback = $(this);
                const productId = String($feedback.attr('data-product-id'));
                const quantity = parseInt(
                    response.data.quantities[productId] || 0,
                    10
                );

                if (quantity > 0) {
                    $feedback
                        .text(
                            '✓ به سبد خرید اضافه شد | تعداد: ' +
                            numberFormatter.format(quantity)
                        )
                        .addClass('is-in-cart');
                } else {
                    $feedback
                        .text('')
                        .removeClass('is-in-cart');
                }
            });
        });
    }

    // Display quantities already present in the cart on page load.
    refreshCartQuantities();

    // Refresh after WooCommerce successfully adds a product.
    $(document.body).on('added_to_cart', function () {
        refreshCartQuantities();
    });

    // Refresh after cart fragments or cart contents are updated.
    $(document.body).on(
        'wc_fragments_refreshed removed_from_cart updated_wc_div',
        function () {
            refreshCartQuantities();
        }
    );
});
