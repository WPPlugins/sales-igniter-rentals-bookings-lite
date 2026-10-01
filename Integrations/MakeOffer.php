<?php

namespace Sibooking\Integrations;

class MakeOffer {

    /** Is the "Make an Offer for WooCommerce" plugin active? (The Dokan dashboard is a storefront page.) */
    public static function active() {
        if ( ! function_exists( 'is_plugin_active' ) ) {
            include_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        return is_plugin_active( 'make-an-offer-for-woocommerce/make-an-offer-for-woocommerce.php' );
    }

    public function init(){
        add_filter( 'dokan_get_dashboard_nav', [$this, 'add_makeoffer_menu'] );
        add_filter( 'dokan_query_var_filter', array( $this, 'add_dokan_makeoffer_endpoint' ) );
        add_action( 'dokan_load_custom_template', array( $this, 'load_makeoffer_templates' ), 10, 1 );
    }

    public function add_makeoffer_menu($urls){
        if ( ! self::active() ) {
            return $urls;
        }
        $urls['makeoffer'] = [
            'title' => __('Offers', 'sales-igniter-rentals-bookings-lite'),
            'icon' => '<i class="fa fa-commenting"></i>',
            'url' => dokan_get_navigation_url( 'makeoffer/main'),
            'pos' => 53,
            'permission' => 'dokan_view_order_menu'
        ];
        return $urls;
    }

    public function add_dokan_makeoffer_endpoint($query_var){
        $query_var[] = 'makeoffer';
        return $query_var;
    }

    public function load_makeoffer_templates( $args ) {
        if ( isset( $args['makeoffer'] )) {
            include(SIBOOKING_PLUGIN_ROOT . 'templates/dokan/dashboard/makeoffer.php');
        }

    }

}
