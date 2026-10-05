<?php

namespace Sibooking\Admin\Ui;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Sibooking\Vendor\Carbon\Carbon;

/**
 * Cell formatters shared by the admin list tables so every screen renders an order,
 * a date, a state or a quantity the same way. All output is escaped here.
 *
 * Not auto-wired by InitLoader (Admin\Ui\ is excluded) — plain static helpers.
 */
class Format {

    /**
     * A booking's party ("2 adults, 1 child"), read from its order line, or a dash.
     * For the Guests column the lists add when a product counts guests: the crew
     * handing out life jackets reads it off the Send screen.
     *
     * @param object|array $row a booking row (item_id)
     */
    public static function guests( $row ) {
        $itemId = is_array( $row ) ? ( $row['item_id'] ?? 0 ) : ( $row->item_id ?? 0 );
        $party  = \Sibooking\Model\Guests::forItemId( $itemId );
        if ( ! $party || \Sibooking\Model\Guests::isEmpty( $party ) ) {
            return '<span class="sib-muted">—</span>';
        }
        return '<span class="sib-guests-cell">' . esc_html( \Sibooking\Model\Guests::summary( $party ) ) . '</span>';
    }

    /** $columns with a Guests column after $after, when any product counts guests. */
    public static function withGuestsColumn( array $columns, $after = 'quantity' ) {
        if ( ! \Sibooking\Model\Guests::siteUsesGuests() || isset( $columns['guests'] ) ) {
            return $columns;
        }
        $out = [];
        foreach ( $columns as $key => $label ) {
            $out[ $key ] = $label;
            if ( $key === $after ) {
                $out['guests'] = __( 'Guests', 'sales-igniter-rentals-bookings-lite' );
            }
        }
        if ( ! isset( $out['guests'] ) ) {
            $out['guests'] = __( 'Guests', 'sales-igniter-rentals-bookings-lite' );
        }
        return $out;
    }

    /** @var \WC_Abstract_Order[] orders the current list loaded together (prime()) */
    private static $orders = [];

    /**
     * Loads the orders and products of the rows a list is about to show, in one go
     * (DBQ-02): order() then answers from them instead of one order per row.
     *
     * @param int[] $order_ids
     * @param int[] $product_ids
     */
    public static function prime( array $order_ids, array $product_ids = [] ) {
        self::$orders = \Sibooking\Model\Prime::orders( $order_ids );
        \Sibooking\Model\Prime::products( $product_ids );
    }

    /** Order number as a link to the order, with the customer's name underneath. */
    public static function order( $order_id, $with_customer = true ) {
        if ( empty( $order_id ) ) {
            return '<span class="sib-muted">—</span>';
        }
        $order = self::$orders[ (int) $order_id ] ?? wc_get_order( $order_id );
        if ( ! $order ) {
            // deleted / never-existed order: plain text, no dead link
            return '<span class="sib-order sib-muted">#' . esc_html( $order_id ) . '</span>'
                . ( $with_customer ? '<span class="sib-sub">' . esc_html__( 'order not found', 'sales-igniter-rentals-bookings-lite' ) . '</span>' : '' );
        }
        /**
         * Where the admin lists link an order (WooCommerce's edit screen). An add-on may
         * send people who cannot edit orders somewhere they can read it. Nothing in this
         * plugin listens.
         *
         * @since 1.0.9
         *
         * @param string $url
         * @param int    $order_id
         */
        $url   = apply_filters( 'sibooking_admin_order_url', OrderUtil::get_order_admin_edit_url( $order_id ), (int) $order_id );
        $link  = sprintf(
            '<a class="sib-order" href="%s" target="_blank">#%s</a>',
            esc_url( $url ),
            esc_html( $order_id )
        );
        if ( $with_customer && $order ) {
            $name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
            if ( $name === '' ) { $name = $order->get_billing_email(); }
            if ( $name !== '' ) {
                $link .= '<span class="sib-sub">' . esc_html( $name ) . '</span>';
            }
        }
        return $link;
    }

    /** Product name linked to its edit screen, "(deleted)" when it no longer exists. */
    public static function product( $product_id ) {
        if ( empty( $product_id ) ) {
            return '<span class="sib-muted">—</span>';
        }
        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return '<span class="sib-muted">' . esc_html( sprintf( /* translators: %d: product id */ __( 'Product #%d (deleted)', 'sales-igniter-rentals-bookings-lite' ), $product_id ) ) . '</span>';
        }
        $edit_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
        return sprintf( '<a href="%s">%s</a>', esc_url( get_edit_post_link( $edit_id, 'raw' ) ), esc_html( $product->get_name() ) );
    }

    /** Date on the first line, time small on the second, in the store's formats. */
    public static function when( $datetime ) {
        if ( empty( $datetime ) || $datetime === '0000-00-00 00:00:00' ) {
            return '<span class="sib-muted">—</span>';
        }
        $ts = strtotime( $datetime );
        return '<span class="sib-when">' . esc_html( date_i18n( wc_date_format(), $ts ) ) . '<small>' . esc_html( date_i18n( wc_time_format(), $ts ) ) . '</small></span>';
    }

    /**
     * A state pill. $kind: ok | out | bad | up | done.
     */
    public static function pill( $kind, $label ) {
        return '<span class="sib-pill sib-' . esc_attr( $kind ) . '"><i></i>' . esc_html( $label ) . '</span>';
    }

    /**
     * A booking's state, [ pill kind, text ]: the first state of Model\BookingStates
     * (by priority) that applies. This plugin's come from the dates (Upcoming,
     * In progress, Past); another plugin adds its own through `sibooking_booking_states`.
     *
     * @param object $booking a bookings-table row
     * @return array{0: string, 1: string}
     */
    public static function booking_state( $booking ) {
        return \Sibooking\Model\BookingStates::of( $booking );
    }

    public static function booking_state_pill( $booking ) {
        list( $kind, $label ) = self::booking_state( $booking );
        return self::pill( $kind, $label );
    }
}
