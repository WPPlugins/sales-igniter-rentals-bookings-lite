<?php

namespace Sibooking\Includes;

class Calendar {

    public function init( ) {
        add_action( 'woocommerce_before_add_to_cart_button', [$this, 'load_calendar'] );
        add_filter('woocommerce_is_purchasable', [$this, 'booking_purchasable_noprice'], 100, 2);
        add_action( 'woocommerce_after_add_to_cart_button', [$this, 'add_addtocart_button' ] );
        add_filter('woocommerce_product_single_add_to_cart_text', [$this, 'rename_addtocart_button'], 100, 2);
    }

    /**
     * Usually if no regular price is entered product is not purchasable
     * this overrides it
     *
     * @param $bool
     * @param $product
     * @return bool|mixed
     */
    public function booking_purchasable_noprice($bool, $product) {
        if(sibooking_is_booking($product) == '1'){
            $bool = true;
        }
        return $bool;
    }

    public function load_calendar() {
        if ( ! is_product() ) {
            return;
        }
        $product  = wc_get_product();
        $template = '/single-product/add-to-cart/calendar.php';
        if ( $product && sibooking_is_booking( $product ) ) {
            // a variable rental's calendar is its variation's (stock and bookings of its own),
            // a composite's or bundle's its chosen parts' (1.0.13): until the choices are made
            // the area says so, and variation.js / sibooking-selection.js load it
            $gate = self::gateFor( $product );
            if ( $gate ) {
                self::open_options_gate( $gate );
            }
            wc_get_template( $template, [], '', dirname( __FILE__, 2 ) . '/templates/' );
            if ( $gate ) {
                echo '</div>';
            }
        } elseif ( $product && GroupedRentals::isRentalGroup( $product ) ) {
            // a grouped product with rental children: one picker for all of them
            wp_enqueue_script( 'sibooking-grouped' );
            wc_get_template( $template, [ 'calendar_type' => GroupedRentals::DISPLAY ], '', dirname( __FILE__, 2 ) . '/templates/' );
        }
    }

    /**
     * Which script loads a rental's calendar data once its options are chosen: 'variation'
     * (a variable rental, variation.js), a kit kind's id: 'composite' or 'bundle' (WooCommerce
     * Composite Products / Product Bundles), or a kind a plugin registers (Model\KitTypes),
     * each through sibooking-selection.js; or '' (the calendar is the product's own).
     *
     * @param \WC_Product $product
     * @return string
     */
    public static function gateFor( $product ) {
        if ( $product && $product->is_type( 'variable' ) ) {
            return 'variation';
        }
        $kit = \Sibooking\Model\KitTypes::forProduct( $product );
        return $kit ? (string) $kit->id() : '';
    }

    /**
     * Opens the box round a calendar that waits for the product's options: the calendar
     * stays hidden, and the box says "First choose product options to load the booking
     * calendar", until the chosen variation's (variation.js) or the chosen parts'
     * (sibooking-selection.js) availability is loaded. data-sib-gate: choose, loading,
     * ready, error, unavailable (a chosen part has no stock); data-sib-for: which script
     * drives it (gateFor()). load_calendar() closes it.
     *
     * @param string $for 'variation' | 'composite' | 'bundle'
     */
    public static function open_options_gate( $for = 'variation' ) {
        echo '<div class="sib-options-gate" data-sib-gate="choose" data-sib-for="' . esc_attr( $for ) . '">';
        echo '<p class="sib-options-needed" role="status">' . esc_html__( 'First choose product options to load the booking calendar', 'sales-igniter-rentals-bookings-lite' ) . '</p>';
        echo '<p class="sib-options-loading" role="status">' . esc_html__( 'Loading the booking calendar…', 'sales-igniter-rentals-bookings-lite' ) . '</p>';
        if ( 'variation' !== $for ) {
            // filled by sibooking-selection.js with the part that has no stock
            echo '<p class="sib-options-unavailable" role="status"></p>';
        }
    }

    public function add_addtocart_button(){
        global $product;
        $productid = $product->get_id();
        // a product with the Rent / Buy switch has its Add to cart in the Buy view (Includes\RentBuy);
        // one with Allow Purchase but no price above 0 is not for sale: no button (it would add a 0 line)
        if (RentBuy::applies($product) || !RentBuy::sellable($product)) {
            return;
        }
        echo '<button type="submit" id="sibookingpurchase" class="single_add_to_cart_button button alt sibooking-addtocart" name="add-to-cart" value="' . (int) $productid . '">' . esc_html__( 'Add to cart', 'sales-igniter-rentals-bookings-lite' ) . '</button>';
    }

    public function rename_addtocart_button($text, $product) {
        if(sibooking_is_booking($product) == true){
            $text = __('Reserve', 'sales-igniter-rentals-bookings-lite');
        }
        return $text;
    }

}
