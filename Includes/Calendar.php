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
        if ( is_product() ) {
            if(sibooking_is_booking(wc_get_product()) == '1'){
                $template = '/single-product/add-to-cart/calendar.php';
                wc_get_template($template, $args = [], $template_path = '', dirname(__FILE__, 2) . '/templates/');
            }
        }
    }

    public function add_addtocart_button(){
        global $product;
        $productid = $product->get_id();
        $isbooking = sibooking_is_booking($product);
        $isbookingpurchase = \Sibooking\Model\Config::field('sibooking_allow_purchase', $productid);
        // a product with the Rent / Buy switch has its Add to cart in the Buy view (Includes\RentBuy)
        if (RentBuy::applies($product)) {
            return;
        }
        if($isbooking == true && $isbookingpurchase == true) {
            echo '<button type="submit" id="sibookingpurchase" class="single_add_to_cart_button button alt sibooking-addtocart" name="add-to-cart" value="' . (int) $productid . '">' . esc_html__( 'Add to cart', 'sales-igniter-rentals-bookings-lite' ) . '</button>';
        }
    }

    public function rename_addtocart_button($text, $product) {
        if(sibooking_is_booking($product) == true){
            $text = __('Reserve', 'sales-igniter-rentals-bookings-lite');
        }
        return $text;
    }

}
