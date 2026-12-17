<?php

namespace Sibooking\Includes;

use Sibooking\Model\Bookings;
use Sibooking\Model\Log;

/**
 * How long an unpaid order holds its rental units (review finding DATA-08).
 *
 * The owner's answer to the review's Q2: "this is manual payments. It should hold stock
 * indefinitely for now." So by default nothing here ever runs: a pending or on-hold
 * order keeps its units until it is cancelled, fails, is refunded, trashed or deleted,
 * and none of that is tied to WooCommerce's "Hold stock (minutes)".
 *
 * The filter `sibooking_pending_hold_minutes` is the switch for a later decision:
 * answer a number of minutes and an order that is still unpaid (pending, or a block
 * checkout's draft) that long after checkout has its units released, with an order
 * note. On-hold orders are never released here -- on-hold is how manual payments wait.
 * If the order is paid afterwards, the order-status handling books the units again.
 *
 * hold() is the same thing for an order nobody checked out: code that makes an unpaid order to
 * keep units aside for someone asks it, answers the filter for that order, and the units are
 * booked (only if they are free) and released here like any other unpaid order's.
 */
class PendingHold {

    const HOOK  = 'sibooking_release_pending_rentals';
    const GROUP = 'sibooking';

    /** Statuses an unpaid order is released from. */
    const RELEASABLE = [ 'pending', 'checkout-draft' ];

    public function init() {
        add_action( 'woocommerce_checkout_order_processed', [ $this, 'schedule' ], 99, 1 );
        add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'schedule' ], 99, 1 );
        add_action( self::HOOK, [ __CLASS__, 'release' ] );
    }

    /**
     * @param \WC_Order $order
     * @return int minutes an unpaid order holds its units; 0 = indefinitely (the default)
     */
    public static function minutes( $order ) {
        /**
         * Minutes an unpaid (pending) order holds its rental units after checkout. 0, the
         * default, holds them until the order is cancelled, fails or is refunded (the owner's
         * answer to the stability review's Q2: manual payments).
         *
         * @since 1.0.9
         *
         * @param int       $minutes
         * @param \WC_Order $order
         */
        return max( 0, (int) apply_filters( 'sibooking_pending_hold_minutes', 0, $order ) );
    }

    /** @param int|\WC_Order $order */
    public function schedule( $order ) {
        $order = is_a( $order, 'WC_Order' ) ? $order : wc_get_order( $order );
        if ( ! $order || ! function_exists( 'as_schedule_single_action' ) ) {
            return;
        }
        $minutes = self::minutes( $order );
        if ( 0 === $minutes ) {
            return;
        }
        $args = [ (int) $order->get_id() ];
        if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, $args, self::GROUP ) ) {
            return;
        }
        as_schedule_single_action( time() + $minutes * MINUTE_IN_SECONDS, self::HOOK, $args, self::GROUP );
    }

    /**
     * Keep an unpaid order's rental units aside for the minutes minutes() answers for it: they are
     * booked if they are free (Order::bookIfFree()) and released when the time is up (release()).
     *
     * @param \WC_Order $order
     * @return bool whether the units are held; false leaves no row counting and no release planned
     */
    public static function hold( \WC_Order $order ) {
        if ( 0 === self::minutes( $order ) || ! ( new Order() )->bookIfFree( $order ) ) {
            return false;
        }
        ( new self() )->schedule( $order );
        return true;
    }

    /** @return bool whether the units were released */
    public static function release( $orderId ) {
        $order = wc_get_order( (int) $orderId );
        if ( ! $order || ! in_array( $order->get_status(), self::RELEASABLE, true ) ) {
            return false; // paid, on hold (manual payment), or gone: nothing to do
        }
        $changed = ( new Bookings() )->setBookedByOrderId( $order->get_id(), false, 'unpaid_balance' );
        if ( $changed > 0 ) {
            $order->add_order_note( sprintf(
                /* translators: %d: minutes */
                __( 'Rental units released: the order was not paid within %d minutes of checkout. They are booked again if it is paid.', 'sales-igniter-rentals-bookings-lite' ),
                self::minutes( $order )
            ) );
            Log::info( 'Released the rental units of an unpaid order', [ 'order' => $order->get_id(), 'rows' => $changed ] );
            /**
             * An unpaid order's time ran out and its rental units are free again.
             *
             * @since 1.0.23
             *
             * @param \WC_Order $order
             */
            do_action( 'sibooking_pending_hold_released', $order );
        }
        return $changed > 0;
    }
}
