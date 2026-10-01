<?php

namespace Sibooking\Includes;

class Category {

    public $datesCart;

    public function init( ) {
        add_filter('woocommerce_loop_add_to_cart_link', [$this, 'category_cart_buttons'], 100, 3);
        add_filter('woocommerce_product_add_to_cart_text', [$this, 'reserve_text'], 20, 2);
        add_filter('woocommerce_product_add_to_cart_url', [$this, 'sticky_bar_url'], 20, 2);
    }

    /**
     * `woocommerce_product_add_to_cart_text`: a rental says Reserve wherever WooCommerce
     * or a theme prints the product's button (product blocks, Storefront's sticky bar).
     */
    public function reserve_text($text, $product = null) {
        return $product instanceof \WC_Product && sibooking_is_booking($product) ? __('Reserve', 'sales-igniter-rentals-bookings-lite') : $text;
    }

    /**
     * `woocommerce_product_add_to_cart_url`: the button of a theme's sticky add-to-cart bar
     * (Storefront prints one under the footer) cannot add a rental -- it has no dates, and
     * `?add-to-cart=` always answered "Please enter the booking dates" -- so on the product's
     * own page it goes to the booking form instead.
     */
    public function sticky_bar_url($url, $product = null) {
        if (!$product instanceof \WC_Product || !doing_action('storefront_after_footer') || !sibooking_is_booking($product)) {
            return $url;
        }
        return '#sib-cal';
    }

    public function __construct(){
        $this->datesCart = new DatesCart();
    }


    /**
     * `woocommerce_loop_add_to_cart_link`: a rental's loop button is Reserve and goes to
     * the product page (or adds with the dates the visitor already chose), in the classes
     * the loop gives its buttons (a block theme's product grid passes its own).
     */
    public function category_cart_buttons($text, $product, $args = []) {
        if (!$product instanceof \WC_Product || sibooking_is_booking($product) != true) {
            return $text;
        }
        $args = is_array($args) ? $args : [];
        // with the dates the visitor already chose it adds at once; otherwise it opens the product
        $dates = $this->datesCart->getDatesPostorGlobal();
        $url   = count($dates) == 0 ? get_permalink($product->get_id()) : $product->add_to_cart_url();
        // a block theme's product grid (the Product Button block) hands its whole wrapper
        // through this filter: keep the wrapper and the button's classes, so Reserve is the
        // same pill as Add to cart. The AJAX add-to-cart classes go: Reserve opens a page.
        if (preg_match('/^\s*<div class="([^"]*wc-block-components-product-button[^"]*)"/', (string) $text, $m)) {
            $classes = array_diff(preg_split('/\s+/', trim((string) ($args['class'] ?? 'wp-block-button__link wp-element-button'))), ['ajax_add_to_cart', 'add_to_cart_button', 'wc-interactive']);
            return sprintf(
                '<div class="%1$s"><a href="%2$s" class="%3$s">%4$s</a></div>',
                esc_attr($m[1]),
                esc_url($url),
                esc_attr(implode(' ', $classes)),
                esc_html__('Reserve', 'sales-igniter-rentals-bookings-lite')
            );
        }
        return sprintf(
            '<a href="%s" class="%s">%s</a>',
            esc_url($url),
            'button',
            esc_html__('Reserve', 'sales-igniter-rentals-bookings-lite')
        );
    }

}
