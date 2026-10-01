<?php

namespace Sibooking\Includes;

class WCProductQuery {

    public function init() {
        add_filter( 'woocommerce_product_data_store_cpt_get_products_query', [$this,'is_booking'], 10, 2 );
    }

    public function is_booking($query, $query_vars){
        if ( ! empty( $query_vars['sibooking_isbooking'] ) ) {
            $query['meta_query'][] = array(
                'key' => 'sibooking_enable_booking',
                'value' => esc_attr( $query_vars['sibooking_isbooking'] ),
            );
        }

        if ( ! empty( $query_vars['sibooking_search'] ) ) {
            $query['s'] = $query_vars['sibooking_search'];
        }


        return $query;
    }

}