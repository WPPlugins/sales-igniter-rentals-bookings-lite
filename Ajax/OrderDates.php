<?php

namespace Sibooking\Ajax;

use Sibooking\Includes\AdminOrderDates;

/**
 * AJAX side of the admin order rental date editor (Includes\AdminOrderDates).
 *
 *   sibooking_order_dates_calendar  order_id, item_id            -> calendar data for the line
 *   sibooking_order_dates_check     + from, to, from_time, to_time (+ guests_*) -> validation + price for a range
 *   sibooking_order_dates_apply     + reprice (0/1), override (0/1) -> writes the change
 *
 * All three: nonce `sibooking_order_dates` (field `nonce`), capability edit_shop_orders.
 */
class OrderDates {

    /** @var AdminOrderDates */
    public $editor;

    public function __construct() {
        $this->editor = new AdminOrderDates();
    }

    public function init() {
        add_action( 'wp_ajax_sibooking_order_dates_calendar', [ $this, 'calendar' ] );
        add_action( 'wp_ajax_sibooking_order_dates_check', [ $this, 'check' ] );
        add_action( 'wp_ajax_sibooking_order_dates_apply', [ $this, 'apply' ] );
    }

    /**
     * Nonce, then capability, then the request -- every field this endpoint takes,
     * each sanitised as it is read. Every handler starts here.
     *
     * @return array{0:\WC_Order,1:\WC_Order_Item_Product,2:array} order, line, posted fields
     */
    private function verifiedRequest() {
        check_ajax_referer( AdminOrderDates::NONCE, 'nonce' );
        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            wp_send_json_error( [ 'message' => __( 'You are not allowed to edit orders', 'sales-igniter-rentals-bookings-lite' ) ], 403 );
        }
        $order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
        $item_id  = isset( $_POST['item_id'] ) ? absint( wp_unslash( $_POST['item_id'] ) ) : 0;
        $posted   = [
            'from'      => isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '',
            'to'        => isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '',
            'from_time' => isset( $_POST['from_time'] ) ? sanitize_text_field( wp_unslash( $_POST['from_time'] ) ) : '',
            'to_time'   => isset( $_POST['to_time'] ) ? sanitize_text_field( wp_unslash( $_POST['to_time'] ) ) : '',
            'reprice'   => ! empty( $_POST['reprice'] ),
            // "Overbook: save anyway" (MVP-03): only a shortfall of stock is overridden
            'override'  => ! empty( $_POST['override'] ),
        ];
        // the party the order editor posts (guests_guests, guests_adults, ...): a count
        // each, or empty to keep the line's
        foreach ( \Sibooking\Model\Guests::KEYS as $key ) {
            $count = isset( $_POST[ 'guests_' . $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ 'guests_' . $key ] ) ) : '';
            $posted[ 'guests_' . $key ] = '' === $count ? '' : (string) absint( $count );
        }
        $order    = $order_id ? wc_get_order( $order_id ) : null;
        $item     = $order ? $order->get_item( $item_id ) : null;
        if ( ! $order || ! $item instanceof \WC_Order_Item_Product ) {
            wp_send_json_error( [ 'message' => __( 'Order line not found', 'sales-igniter-rentals-bookings-lite' ) ], 404 );
        }
        return [ $order, $item, $posted ];
    }

    /** @return array{0:string,1:string} the stored-format pair, or sends the error */
    private function range( \WC_Order_Item_Product $item, array $posted ) {
        $range = $this->editor->normalize_range(
            $posted['from'], $posted['to'], $posted['from_time'], $posted['to_time'],
            $this->editor->uses_time( $item->get_product_id() )
        );
        if ( is_wp_error( $range ) ) {
            wp_send_json_error( [ 'message' => $range->get_error_message(), 'errors' => [ $range->get_error_message() ] ] );
        }
        return $range;
    }

    /** The party the editor posted (guests_guests, guests_adults, ...), or null to keep the line's. */
    private function guests( array $posted ) {
        return AdminOrderDates::posted_guests( $posted );
    }

    public function calendar() {
        list( $order, $item ) = $this->verifiedRequest();
        // a part of a composite or bundle has no editor of its own: it follows its container
        $follows = $this->editor->follows_message( $order, $item );
        if ( '' !== $follows ) {
            wp_send_json_error( [ 'message' => $follows, 'errors' => [ $follows ] ] );
        }
        wp_send_json_success( $this->editor->calendar_data( $order, $item ) );
    }

    public function check() {
        list( $order, $item, $posted ) = $this->verifiedRequest();
        list( $from, $to )             = $this->range( $item, $posted );
        $result = $this->editor->check( $order, $item, $from, $to, $this->guests( $posted ) );
        unset( $result['price']['snapshot'] ); // the engine's inputs stay on the server
        // a composite's or bundle's line by line prices and snapshots: what apply() writes
        $result = array_diff_key( $result, [ 'lines' => true ] );
        wp_send_json_success( $result );
    }

    public function apply() {
        list( $order, $item, $posted ) = $this->verifiedRequest();
        list( $from, $to )             = $this->range( $item, $posted );
        $result  = $this->editor->apply( $order, $item, $from, $to, $posted['reprice'], get_current_user_id(), $this->guests( $posted ), $posted['override'] );
        if ( is_wp_error( $result ) ) {
            $data = (array) $result->get_error_data();
            wp_send_json_error( [ 'message' => $result->get_error_message(), 'errors' => $data['errors'] ?? [ $result->get_error_message() ] ] );
        }
        wp_send_json_success( $result );
    }
}
