<?php

namespace Sibooking\Integrations;

class Dokan {

    public function init(){

        add_action( 'dokan_new_product_form',[$this, 'add_acf_fields'],10,2);
        add_action( 'dokan_new_product_added', array( $this, 'process_acf_fields' ), 10, 2 );
        add_filter('acf/pre_save_post',[$this,'fix_post_id'],10,2);
        add_action('dokan_product_updated',[$this, 'process_acf_fields'], 10, 2 );
        add_filter( 'dokan_get_dashboard_nav', [$this, 'add_booking_menu'] );
        add_filter( 'dokan_query_var_filter', array( $this, 'add_dokan_booking_endpoint' ) );
        add_action( 'dokan_load_custom_template', array( $this, 'load_booking_templates' ), 10, 1 );
        add_filter('acf/fields/post_object/query/key=field_61ea29941555a', [$this,'product_only_vendor'], 10, 3);
        add_filter('acf/fields/post_object/query/key=field_61e5111adfebb', [$this,'product_only_vendor'], 10, 3);

    }


    public function product_only_vendor( $args, $field, $post_id ) {

        if ( isset( $_SERVER['HTTP_REFERER'] ) && str_contains( sanitize_text_field( wp_unslash( $_SERVER['HTTP_REFERER'] ) ), 'wpfa_id' ) ) {
            $args['author'] = get_current_user_id();
        }


        return $args;
    }

    public function add_acf_fields($post=null, $post_id=null){
        acf_form_head();
        $postid = (!empty($post_id)) ? $post_id : 'new_post';
        $fieldGroups = ['group_61d28753aedd5'];
        $settings = [
            'field_groups'=>$fieldGroups,
            'form'=>false,
            'return'=>'',
            'post_id' => $postid

        ];
        acf_form( $settings );
        if ( MakeOffer::active() ) {
            $fieldGroups = ['group_621ef06a7fa1a'];
            $settings = [
                'field_groups'=>$fieldGroups,
                'form'=>false,
                'return'=>'',
                'post_id' => $postid

            ];
            acf_form( $settings );
        }
    }

    public function process_acf_fields($product_id, $postdata){
        global $sibooking_productid;
        $sibooking_productid = $product_id;
        acf_form_head();
    }

    public function fix_post_id($post_id,$form){
        if(isset($GLOBALS['sibooking_productid'])){
            $post_id = $GLOBALS['sibooking_productid'];
        }
        return $post_id;
    }

    public function add_booking_menu($urls){
        $urls['bookinginventory1'] = [
                'title' => __('Booking Inventory', 'sales-igniter-rentals-bookings-lite'),
                'icon' => '<i class="fa fa-truck"></i>',
                'url' => dokan_get_navigation_url( 'sibooking/inventory'),
                'pos' => 51,
                'permission' => 'dokan_view_order_menu'
            ];
        $urls['bookingcalendar'] = [
            'title' => __('Booking Calendar', 'sales-igniter-rentals-bookings-lite'),
            'icon' => '<i class="fa fa-calendar"></i>',
            'url' => dokan_get_navigation_url( 'sibooking/calendar'),
            'pos' => 51,
            'permission' => 'dokan_view_order_menu'
            ];
        return $urls;
    }

    public function add_dokan_booking_endpoint($query_var){
        $query_var[] = 'sibooking';
        return $query_var;
    }

    public function load_booking_templates( $args ) {
        if ( isset( $args['sibooking'] )) {
            include(SIBOOKING_PLUGIN_ROOT . 'templates/dokan/dashboard/calendar.php');
        }
    }
}
