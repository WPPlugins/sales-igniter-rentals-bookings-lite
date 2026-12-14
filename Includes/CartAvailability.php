<?php

namespace Sibooking\Includes;

use Sibooking\Model\Bookings;
use Sibooking\Model\CalendarConfig;
use Sibooking\Model\DisabledDates;
use Sibooking\Model\Inventory;
use Sibooking\Model\InventoryArray;
use Sibooking\Model\Log;
use Sibooking\Vendor\Carbon\Carbon;

/**
 * The whole cart is checked against availability before an order is placed
 * (review finding CHK-01, step 1).
 *
 * Availability used to be checked once, at add-to-cart, for the quantity posted, and
 * never again. Raising a quantity in the cart, adding the same dates twice (WooCommerce
 * merges the lines but each add was validated alone), or checking out a cart that had
 * sat open while somebody else took the last unit all sold units that were already
 * out. This runs on `woocommerce_check_cart_items`, which the cart page, the classic
 * checkout and the Store API's block checkout all run (the Store API turns the notices
 * into cart errors), so one hook covers every checkout.
 *
 * Per rental line it re-runs what add-to-cart enforces: the earliest start (a cart
 * left overnight can hold dates that have passed), the closed days, and the stock --
 * the stock for every line of one product TOGETHER: the existing bookings plus the
 * cart's own lines are swept into one timeline (InventoryArray's builder) and each
 * line's buffered window must stay within the product's capacity. Lines that overlap
 * the window but not each other do not add up.
 *
 * Deliberately not counted against the customer:
 * - their own order still waiting for payment (Validation::ownPendingOrderIds());
 *   pending orders hold their units indefinitely (the owner, §7 Q2), so a retried
 *   payment would otherwise be refused by its own reservation;
 * - "buy" lines of a rentable product (`_sibooking-isbookingpurchase`), which carry no dates;
 * - composite and bundle parents: their rentable children are lines of their own
 *   and are checked (and booked) as such.
 * A line whose product stopped being a rental is removed with a notice (CHK-03).
 *
 * Seams:
 * - `sibooking_validate_cart_availability` (bool, true): false switches the check off,
 *   the escape hatch the review asked for.
 * - `sibooking_cart_availability_log_only` (bool, false): log what would be refused
 *   and refuse nothing.
 * - `sibooking_cart_check_line` (bool, $line, $cart_item): false leaves a line to an
 *   add-on that checks it itself (the Multi-Location add-on checks location-bound
 *   products per location), so a customer is refused once, not twice.
 * - `sibooking_cart_line_window` ([start, end], $line, $cart_item): the window a line
 *   will hold, buffered like the booking row Includes\Order writes.
 */
class CartAvailability {

    public function init() {
        add_action( 'woocommerce_check_cart_items', [ $this, 'check' ], 20 );
    }

    public function check() {
        /**
         * Whether the cart's rental lines are re-checked before checkout.
         *
         * @since 1.0.9
         *
         * @param bool $enabled
         */
        if ( ! apply_filters( 'sibooking_validate_cart_availability', true ) ) {
            return;
        }
        if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->cart ) {
            return;
        }
        /**
         * Log the refusals the whole-cart check would make and refuse nothing.
         *
         * @since 1.0.9
         *
         * @param bool $logOnly
         */
        $logOnly = (bool) apply_filters( 'sibooking_cart_availability_log_only', false );
        foreach ( self::problems( WC()->cart ) as $problem ) {
            Log::warning( 'Cart refused at checkout: ' . $problem['reason'], [
                'line'    => $problem['key'],
                'product' => $problem['product'],
                'start'   => $problem['start'],
                'end'     => $problem['end'],
                'qty'     => $problem['qty'],
                'free'    => $problem['free'] ?? '',
                'logOnly' => $logOnly,
                'error'   => $problem['error'] ?? '',
            ] );
            if ( ! $logOnly ) {
                wc_add_notice( $problem['message'], 'error' );
            }
        }
    }

    /**
     * What is wrong with the cart's rental lines. A line whose product stopped being a
     * rental is removed from the cart here (and reported).
     *
     * @param \WC_Cart $cart
     * @return array[] each: key, product, reason (stock|start|closed|not-rental|dates|a length rule), message, start, end, qty, free
     */
    public static function problems( $cart ) {
        $problems  = [];
        $byProduct = [];
        foreach ( self::lines( $cart, $problems ) as $line ) {
            $dateProblem = self::dateProblem( $line, (array) $cart->get_cart_item( $line['key'] ) );
            if ( $dateProblem ) {
                $problems[] = $dateProblem;
                continue;
            }
            // lines are checked per pool of stock: a variation with its own stock is its own
            // pool, variations managed by their parent share the parent's (DATA-03)
            $byProduct[ $line['stock'] ][] = $line;
        }
        foreach ( $byProduct as $pid => $lines ) {
            $problem = self::stockProblem( (int) $pid, $lines );
            if ( $problem ) {
                $problems[] = $problem;
            }
        }
        return $problems;
    }

    /**
     * The cart's rental lines, as the booking rows they will write.
     *
     * @param \WC_Cart $cart
     * @param array    $problems lines removed because they are no longer rentals are reported here
     * @return array[] key, pid, variation, stock, name, from, to, start, end (buffered), qty
     */
    public static function lines( $cart, array &$problems = [] ) {
        $lines = [];
        foreach ( (array) $cart->get_cart() as $key => $item ) {
            if ( empty( $item['sibooking-from'] ) || empty( $item['sibooking-to'] ) || ! empty( $item['_sibooking-isbookingpurchase'] ) ) {
                continue;
            }
            $pid     = (int) ( $item['product_id'] ?? 0 );
            $product = $pid ? wc_get_product( $pid ) : false;
            if ( ! $product ) {
                continue; // WooCommerce removes lines of deleted products itself
            }
            if ( \Sibooking\Model\KitTypes::isContainer( $product ) ) {
                continue; // a kit's rentable children are lines of their own (Includes\Order books them, not the parent)
            }
            $name = ( isset( $item['data'] ) && $item['data'] instanceof \WC_Product ) ? $item['data']->get_name() : $product->get_name();
            if ( ! sibooking_is_booking( $product ) ) {
                // CHK-03: the line kept its dates after the product stopped being a rental,
                // and Includes\Order would still have written a booking for it
                $cart->remove_cart_item( $key );
                $problems[] = [
                    'key'     => $key,
                    'product' => $pid,
                    'reason'  => 'not-rental',
                    /* translators: %s: product name */
                    'message' => sprintf( __( '%s can no longer be rented for dates, so it has been removed from your cart.', 'sales-igniter-rentals-bookings-lite' ), $name ),
                    'start'   => (string) $item['sibooking-from'],
                    'end'     => (string) $item['sibooking-to'],
                    'qty'     => (int) $item['quantity'],
                ];
                continue;
            }
            $vid  = (int) ( $item['variation_id'] ?? 0 );
            $line = [
                'key'       => $key,
                'pid'       => $pid,
                'variation' => $vid,
                'stock'     => \Sibooking\Model\StockPool::id( $vid ? $vid : $pid ),
                'name'      => $name,
                'from' => (string) $item['sibooking-from'],
                'to'   => (string) $item['sibooking-to'],
                'qty'  => max( 1, (int) $item['quantity'] ),
            ];
            /**
             * Whether the base plugin checks this cart line. An add-on that checks some
             * lines itself answers false for them, so the customer is refused once.
             *
             * @since 1.0.9
             *
             * @param bool  $check
             * @param array $line      key, pid, variation, stock (the pool id), name, from, to, qty
             * @param array $cart_item
             */
            if ( ! apply_filters( 'sibooking_cart_check_line', true, $line, $item ) ) {
                continue;
            }
            try {
                $window = Validation::bufferedWindow( $pid, $line['from'], $line['to'] );
            } catch ( \Throwable $e ) {
                // ERR-02: a line whose dates cannot be read is refused, not skipped -- skipping
                // let it through the whole-cart check unchecked (add-to-cart validation should
                // never have let it in, so something else wrote it)
                $problems[] = self::problem( $line, 'dates', sprintf(
                    /* translators: 1: product name, 2: the rule, e.g. "The minimum rental length is 2 days" */
                    __( 'The dates chosen for %1$s can no longer be booked: %2$s. Remove it from your cart and choose new dates.', 'sales-igniter-rentals-bookings-lite' ),
                    $name,
                    __( 'Those dates could not be read', 'sales-igniter-rentals-bookings-lite' )
                ) ) + [ 'error' => $e->getMessage() ];
                continue;
            }
            /**
             * The window a cart line will hold once booked, as [ start, end ] (Y-m-d H:i:s),
             * buffered the way Includes\Order writes the booking row.
             *
             * @since 1.0.9
             *
             * @param string[] $window
             * @param array    $line
             * @param array    $cart_item
             */
            $window = (array) apply_filters( 'sibooking_cart_line_window', $window, $line, $item );
            if ( count( $window ) < 2 ) {
                continue;
            }
            $line['start'] = (string) $window[0];
            $line['end']   = (string) $window[1];
            $lines[]       = $line;
        }
        return $lines;
    }

    /**
     * The earliest start, the closed days and the length, as add-to-cart enforces them
     * (Model\Availability; the stock is counted for all the product's lines at once below).
     *
     * @return array|null
     */
    private static function dateProblem( array $line, array $cartItem = [] ) {
        $reasons = \Sibooking\Model\Availability::check( $line['pid'], $line['from'], $line['to'], $line['qty'], [
            'source'   => 'cart_check',
            'skip'     => [ \Sibooking\Model\Availability::STOCK ],
            'stock_id' => $line['variation'] ? $line['variation'] : $line['pid'],
            // the cart item, for `sibooking_availability_reasons` listeners that read their own line data
            'line'     => $cartItem ?: null,
        ] );
        if ( isset( $reasons[ \Sibooking\Model\Availability::TOO_EARLY ] ) ) {
            return self::problem( $line, 'start', sprintf(
                /* translators: 1: product name, 2: the rental's start */
                __( 'The dates chosen for %1$s start on %2$s, which can no longer be booked. Remove it from your cart and choose new dates.', 'sales-igniter-rentals-bookings-lite' ),
                $line['name'],
                \Sibooking\Model\UtilityDate::localizeDate( $line['from'] )
            ) );
        }
        if ( isset( $reasons[ \Sibooking\Model\Availability::CLOSED ] ) ) {
            $closed = \Sibooking\Model\Availability::closedDetails( $line['pid'], $line['from'], $line['to'] );
            $reason = is_array( $closed ) ? (string) ( $closed['reason'] ?? '' ) : '';
            $msg    = '' !== $reason
                ? sprintf(
                    /* translators: 1: product name, 2: closed-day reason, e.g. "Public holiday" */
                    __( 'That start or return date is closed for %1$s (%2$s). Remove it from your cart and choose new dates.', 'sales-igniter-rentals-bookings-lite' ),
                    $line['name'],
                    $reason
                )
                : sprintf(
                    /* translators: %s: product name */
                    __( 'That start or return date is closed for %s. Remove it from your cart and choose new dates.', 'sales-igniter-rentals-bookings-lite' ),
                    $line['name']
                );
            return self::problem( $line, 'closed', $msg );
        }
        foreach ( $reasons as $reason => $message ) {
            // the length (AVAIL-03) or a reason an add-on added: the rule's own words
            return self::problem( $line, $reason, sprintf(
                /* translators: 1: product name, 2: the rule, e.g. "The minimum rental length is 2 days" */
                __( 'The dates chosen for %1$s can no longer be booked: %2$s. Remove it from your cart and choose new dates.', 'sales-igniter-rentals-bookings-lite' ),
                $line['name'],
                rtrim( $message, '.' )
            ) );
        }
        return null;
    }

    /**
     * The stock for every cart line of one product at once: existing bookings plus the
     * cart's lines in one sweep, each line's window within the capacity.
     *
     * @return array|null the first line that does not fit
     */
    private static function stockProblem( $pid, array $lines ) {
        $inventory = new Inventory();
        $capacity  = (int) $inventory->getMaxQty( $pid );
        $from      = min( array_column( $lines, 'start' ) );
        $to        = max( array_column( $lines, 'end' ) );
        $existing  = ( new Bookings() )->getReservationsForProduct( $pid, $from, $to, Validation::ownPendingOrderIds() );
        $cartRows  = array_map( static function ( $l ) {
            return [ 's' => $l['start'], 'e' => $l['end'], 'q' => (int) $l['qty'], 't' => 'o' ];
        }, $lines );
        $builder   = new InventoryArray();
        $together  = $builder->buildInventoryArrayFromReservations( array_merge( $existing, $cartRows ) );
        $booked    = $builder->buildInventoryArrayFromReservations( $existing );
        foreach ( $lines as $line ) {
            $needed = (int) $inventory->getBookedQty( $pid, $line['start'], $line['end'], [], $together );
            if ( $needed <= $capacity ) {
                continue;
            }
            $free = max( 0, $capacity - (int) $inventory->getBookedQty( $pid, $line['start'], $line['end'], [], $booked ) );
            $inCart = $needed - ( $capacity - $free );
            $problem = self::problem( $line, 'stock', 0 === $free
                ? sprintf(
                    /* translators: 1: product name, 2: rental dates */
                    __( '%1$s is no longer available for %2$s. Remove it from your cart or choose other dates.', 'sales-igniter-rentals-bookings-lite' ),
                    $line['name'],
                    self::period( $line )
                )
                : sprintf(
                    /* translators: 1: units free, 2: product name, 3: rental dates, 4: units in the cart */
                    _n( 'Only %1$d %2$s is free for %3$s, and your cart has %4$d. Change the quantity or the dates.', 'Only %1$d of %2$s are free for %3$s, and your cart has %4$d. Change the quantity or the dates.', $free, 'sales-igniter-rentals-bookings-lite' ),
                    $free,
                    $line['name'],
                    self::period( $line ),
                    $inCart
                )
            );
            $problem['free'] = $free;
            return $problem;
        }
        return null;
    }

    /**
     * A line's rental dates as the customer reads them ("20 Nov 2026 → 22 Nov 2026"); also the
     * checkout refusal's (Order::refuseCheckout()) and the pay link's (PayAvailability).
     *
     * @param array $line `from` and `to`
     * @return string
     */
    public static function period( array $line ) {
        return \Sibooking\Model\UtilityDate::localizeDate( $line['from'] ) . ' ' . sibooking_onward_arrow() . ' ' . \Sibooking\Model\UtilityDate::localizeDate( $line['to'] );
    }

    private static function problem( array $line, $reason, $message ) {
        return [
            'key'     => $line['key'],
            'product' => (int) $line['pid'],
            'reason'  => $reason,
            'message' => $message,
            'start'   => $line['from'],
            'end'     => $line['to'],
            'qty'     => (int) $line['qty'],
        ];
    }
}
