<?php

namespace Sibooking\Admin;


use Sibooking\Model\UtilityDate;

/**
 * Rental Start / End columns on the WooCommerce orders list.
 *
 * Both list screens (review finding DATA-09): the legacy posts screen (`edit-shop_order`)
 * and the HPOS one (`woocommerce_page_wc-orders`), which lost the columns when a shop
 * switched to high-performance order storage. The dates are the earliest start and the
 * latest end of the order's live booking rows, read in one query per order (it was two
 * per row, one for each column) and, on the posts screen, for the whole page at once.
 * The columns are not sortable: nothing ever implemented the ordering the flag promised.
 */
class AddOrderColumns {

    /** @var array<int, array{s: string|null, e: string|null}> */
    private $dates = [];

    public function init() {
        add_filter( 'manage_edit-shop_order_columns', [ $this, 'add_order_columns' ] );
        add_action( 'manage_shop_order_posts_custom_column', [ $this, 'add_order_columns_content' ] );
        // HPOS
        add_filter( 'manage_woocommerce_page_wc-orders_columns', [ $this, 'add_order_columns' ] );
        add_action( 'manage_woocommerce_page_wc-orders_custom_column', [ $this, 'hpos_column' ], 10, 2 );
    }

    public function add_order_columns( $columns ) {
        $columns['sibooking-startdate'] = __( 'Start Date', 'sales-igniter-rentals-bookings-lite' );
        $columns['sibooking-enddate']   = __( 'End Date', 'sales-igniter-rentals-bookings-lite' );
        return $columns;
    }

    /** The posts screen: WooCommerce's global order, or the post. */
    public function add_order_columns_content( $column ) {
        global $post, $the_order;
        if ( 'sibooking-startdate' !== $column && 'sibooking-enddate' !== $column ) {
            return;
        }
        // WooCommerce's orders-list global is read, never assigned
        $order = is_a( $the_order, 'WC_Order' ) ? $the_order : ( $post ? wc_get_order( $post->ID ) : null );
        if ( ! $order ) {
            return;
        }
        if ( ! $this->dates ) {
            global $wp_query;
            $ids = ( $wp_query && ! empty( $wp_query->posts ) ) ? wp_list_pluck( (array) $wp_query->posts, 'ID' ) : [];
            $this->prefetch( array_map( 'intval', $ids ) );
        }
        $this->cell( $column, $order->get_id() );
    }

    /** The HPOS screen passes the order. */
    public function hpos_column( $column, $order ) {
        if ( ( 'sibooking-startdate' !== $column && 'sibooking-enddate' !== $column ) || ! is_a( $order, 'WC_Order' ) ) {
            return;
        }
        $this->cell( $column, $order->get_id() );
    }

    private function cell( $column, $orderId ) {
        $d = $this->datesOf( (int) $orderId );
        $value = 'sibooking-startdate' === $column ? $d['s'] : $d['e'];
        if ( $value ) {
            echo esc_html( UtilityDate::localizeDate( $value ) );
        }
    }

    /** @return array{s: string|null, e: string|null} */
    public function datesOf( $orderId ) {
        if ( ! isset( $this->dates[ $orderId ] ) ) {
            $this->prefetch( [ (int) $orderId ] );
        }
        return $this->dates[ $orderId ];
    }

    /** @param int[] $ids */
    private function prefetch( array $ids ) {
        global $wpdb;
        $ids = array_values( array_filter( array_unique( $ids ) ) );
        if ( ! $ids ) {
            return;
        }
        // Own table ({prefix}sibooking_bookings), which no WordPress API reads; prepared, and not cached because availability changes with every order.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own bookings table, one prepared literal per page
        $rows = (array) \Sibooking\Model\DbRead::checked( 'AddOrderColumns::prefetch', $wpdb->get_results( $wpdb->prepare(
            'SELECT order_id, MIN( start_datetime ) AS s, MAX( end_datetime ) AS e FROM %i
              WHERE delete_status = 0 AND order_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')
              GROUP BY order_id',
            array_merge( [ $wpdb->prefix . 'sibooking_bookings' ], $ids )
        ) ) );
        foreach ( $ids as $id ) {
            $this->dates[ $id ] = [ 's' => null, 'e' => null ];
        }
        foreach ( $rows as $row ) {
            $this->dates[ (int) $row->order_id ] = [ 's' => $row->s, 'e' => $row->e ];
        }
    }
}
