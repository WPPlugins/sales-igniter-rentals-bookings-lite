<?php

namespace Sibooking\Includes;

use Sibooking\Model\BookingStates;
use Sibooking\Model\Bookings;

/**
 * The rental state of each order line (W-31): "Upcoming", "In progress", "Past", or a state
 * another plugin adds through `sibooking_booking_states` ("Out", "Overdue", "Returned"),
 * told from the line's booking rows by Model\BookingStates::of(), as on Rentals > Bookings.
 *
 *  - the order screen: a pill beside the line's dates (AdminOrderDates::editor_html());
 *  - My Account > Orders > an order: a "Rental status" line under each rental line.
 *
 * Not in emails, the order-received page or anything printed: those keep the moment they
 * were made, and a state changes every day.
 */
class LineStates {

    public function init() {
        add_action( 'woocommerce_order_item_meta_end', [ $this, 'account_line' ], 15, 4 );
    }

    /**
     * Whether an order line is a rental that is handed over and comes back: it has a rental
     * status (this class) and can be swapped for another item (Model\ItemSwap). True for
     * every dated line unless a plugin says otherwise: a seat on a tour is used, not lent.
     *
     * @param \WC_Order_Item_Product $item
     * @return bool
     */
    public static function goesOut( \WC_Order_Item_Product $item ) {
        /**
         * Whether an order line is a rental that goes out and comes back. A line that does
         * not (a seat on a tour) has no rental status on the order screen or the customer's
         * order page, and no "Swap item". An add-on that knows more about the line answers.
         *
         * @since 1.0.17
         *
         * @param bool                   $goesOut true
         * @param \WC_Order_Item_Product $item    the order line
         */
        return (bool) apply_filters( 'sibooking_line_goes_out', true, $item );
    }

    /**
     * The states of a line's live booking rows: [ [ pill kind, label ], ... ], one per
     * different label (a line is usually one row), or [] for a line with no live booking
     * or one that does not go out (goesOut()).
     *
     * @param \WC_Order_Item_Product $item
     * @return array<int, array{0: string, 1: string}>
     */
    public static function of( \WC_Order_Item_Product $item ) {
        $orderId = (int) $item->get_order_id();
        if ( $orderId <= 0 || ! $item->get_id() || ! self::goesOut( $item ) ) {
            return [];
        }
        $products = array_values( array_filter( [ (int) $item->get_product_id(), (int) $item->get_variation_id() ] ) );
        $mine     = [];
        $loose    = [];
        foreach ( (array) ( new Bookings() )->getBookingByOrderId( $orderId ) as $row ) {
            if ( 0 !== (int) $row->delete_status || 1 !== (int) $row->is_booked || (int) $row->quantity <= 0 ) {
                continue;
            }
            if ( (int) $row->item_id === (int) $item->get_id() ) {
                $mine[] = $row;
            } elseif ( empty( $row->item_id ) && in_array( (int) $row->product_id, $products, true ) ) {
                // written before rows carried their line id
                $loose[] = $row;
            }
        }
        $out = [];
        foreach ( $mine ? $mine : $loose as $row ) {
            list( $kind, $label ) = BookingStates::of( $row );
            $out[ $label ] = [ $kind, $label ];
        }
        return array_values( $out );
    }

    /**
     * `woocommerce_order_item_meta_end` on My Account's order page: "Rental status: Out".
     *
     * @param int            $item_id
     * @param \WC_Order_Item $item
     * @param \WC_Order      $order
     * @param bool           $plain_text
     */
    public function account_line( $item_id, $item, $order, $plain_text = false ) {
        if ( $plain_text || ! $item instanceof \WC_Order_Item_Product || ! $order instanceof \WC_Order ) {
            return;
        }
        if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'view-order' ) ) {
            return;
        }
        $states = self::of( $item );
        if ( ! $states ) {
            return;
        }
        $labels = array_map( static function ( $s ) {
            return $s[1];
        }, $states );
        echo '<p class="sib-line-state"><strong>' . esc_html__( 'Rental status:', 'sales-igniter-rentals-bookings-lite' ) . '</strong> ' . esc_html( implode( ' · ', $labels ) ) . '</p>';
    }
}
