<?php

namespace Sibooking\Model;

/**
 * A rental price that cannot be worked out must never take a page down (review finding
 * PRC-02).
 *
 * One ordinary admin input -- a monthly rule that crosses a month end, a price point saved
 * without a price -- used to throw from deep inside the pricing code. WooCommerce catches
 * an \Exception on add to cart and printed its raw text ("The ending datepoint must be
 * greater or equal to the starting datepoint"), does not catch a \TypeError at all, and
 * catches nothing while it restores a cart from the session: a shopper who already had the
 * product in the cart got a fatal error on every page. The calendar's day prices failed
 * the whole calendar request.
 *
 * Every pricing entry point that WooCommerce or a shopper reaches runs through run(): the
 * cart add, the cart restore, a quantity change, the calendar's day prices and the
 * Regular add-on's extensions. A failure is logged with the product and the dates
 * (WooCommerce > Status > Logs, source "sibooking"), counted for Diagnostics ("Pricing
 * errors (24 h)"), and the caller decides what the shopper sees: a refused add with a
 * friendly notice, a line taken out of the cart, a calendar without day prices.
 *
 * No init(): InitLoader skips it.
 */
final class PricingGuard {

    /** Timestamps of the pricing failures of the last 24 hours (not autoloaded). */
    const OPTION = 'sibooking_pricing_errors';

    /** At most this many timestamps are kept. */
    const KEEP = 200;

    /**
     * Run a pricing call; on any \Throwable log it and return $fallback instead.
     *
     * @param callable $price    the pricing call
     * @param array    $context  what was being priced: product_id, start, end, path (cart_add,
     *                           cart_restore, quantity, day_prices, extension, ...)
     * @param mixed    $fallback returned on failure; a callable is called with the \Throwable
     * @return mixed
     */
    public static function run( callable $price, array $context, $fallback = null ) {
        try {
            return $price();
        } catch ( \Throwable $e ) {
            self::record( $e, $context );
            return is_callable( $fallback ) ? $fallback( $e ) : $fallback;
        }
    }

    /**
     * Log a pricing failure and count it.
     *
     * @param \Throwable $e
     * @param array      $context
     */
    public static function record( \Throwable $e, array $context = [] ) {
        $line = [
            'path'      => (string) ( $context['path'] ?? '' ),
            'product'   => isset( $context['product_id'] ) ? (int) $context['product_id'] : 0,
            'start'     => (string) ( $context['start'] ?? '' ),
            'end'       => (string) ( $context['end'] ?? '' ),
            'exception' => get_class( $e ),
            'where'     => basename( (string) $e->getFile() ) . ':' . (int) $e->getLine(),
        ];
        Log::error( 'A rental could not be priced: ' . $e->getMessage(), $line );
        self::count();
        /**
         * A rental could not be priced; the shopper was refused or the line removed.
         *
         * @since 1.0.13
         *
         * @param \Throwable $e
         * @param array      $context product_id, start, end, path
         */
        do_action( 'sibooking_pricing_failed', $e, $context );
    }

    /** The pricing failures of the last 24 hours (Diagnostics). @return int */
    public static function recent() {
        $times = get_option( self::OPTION, [] );
        if ( ! is_array( $times ) ) {
            return 0;
        }
        $since = time() - DAY_IN_SECONDS;
        return count( array_filter( $times, static function ( $t ) use ( $since ) {
            return (int) $t >= $since;
        } ) );
    }

    /** The message a shopper sees when a rental cannot be priced. @return string */
    public static function shopperMessage( $productName = '' ) {
        $productName = trim( wp_strip_all_tags( (string) $productName ) );
        if ( '' === $productName ) {
            return __( 'Sorry, we could not work out a price for that rental. Please try other dates, or contact us.', 'sales-igniter-rentals-bookings-lite' );
        }
        /* translators: %s: product name */
        return sprintf( __( 'Sorry, we could not work out a price for %s on those dates. Please try other dates, or contact us.', 'sales-igniter-rentals-bookings-lite' ), $productName );
    }

    private static function count() {
        $times = get_option( self::OPTION, [] );
        $times = is_array( $times ) ? $times : [];
        $since = time() - DAY_IN_SECONDS;
        $times = array_values( array_filter( $times, static function ( $t ) use ( $since ) {
            return (int) $t >= $since;
        } ) );
        $times[] = time();
        if ( count( $times ) > self::KEEP ) {
            $times = array_slice( $times, -self::KEEP );
        }
        update_option( self::OPTION, $times, false );
    }
}
