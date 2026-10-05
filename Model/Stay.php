<?php

namespace Sibooking\Model;

/**
 * Whether a date-only product's rentals leave their last day free: the "check-out day
 * exclusive" rule, which is what a stay of nights is (hotel mode, proposal
 * ~/research/woo-hotel-mode/PROPOSAL.md).
 *
 * A stay is the half-open date interval [check-in, check-out): both at 00:00, the
 * check-out day is not occupied and can be somebody else's check-in day, and
 * nights = check-out - check-in, at least 1. No clock times anywhere.
 *
 * Which products are sold by the night is this plugin's own setting: the product's "Stay
 * type" (store default | days | nights) and the store's "Stay type for date-only products"
 * (Includes\Stays registers both; days unless a shop picks nights). `sibooking_nightly` then
 * lets another plugin adjust the answer. The answer is recorded on each booking row
 * (`nightly`) when the order is written, so a product switched between the two rules never
 * changes what was already sold.
 *
 * No init(): InitLoader skips it.
 */
final class Stay {

    /** The product's Stay type: default (the store's) | days | nights. */
    const TYPE = 'sibooking_stay_type';

    /** The store's Stay type for date-only products: days | nights. */
    const TYPE_DEFAULT = 'sibooking_stay_type_default';

    /**
     * Is this product's check-out day free for the next rental?
     *
     * @param int   $productId a product or variation (a variation answers for its parent)
     * @param array $context   where it is asked: 'line' (an order / cart line), 'parent' (a
     *                         bundle's or composite's parent product id, whose rule its
     *                         children follow), 'nightly' (the rule a line was already sold
     *                         under, which wins)
     * @return bool
     */
    public static function nightly( $productId, array $context = [] ) {
        if ( isset( $context['nightly'] ) ) {
            // the rule an order line was sold under (Includes\Order::lineNightly()) wins
            return (bool) $context['nightly'];
        }
        $productId = (int) $productId;
        if ( ! $productId ) {
            return false;
        }
        if ( ! empty( $context['parent'] ) ) {
            // a kit's children follow the parent's rule
            $productId = (int) $context['parent'];
        }
        $settingsId = Guests::fieldsId( $productId );
        // a stay of nights applies to date-only rental types (any registered type without a time of day)
        if ( RentalTypes::usesTime( RentalTypes::of( $settingsId ) ) ) {
            return false;
        }
        /**
         * Whether a date-only product's rentals are stays of nights: the check-out day is
         * not occupied (it can be the next check-in), nights = check-out - check-in, at
         * least one, and turnover buffers count in whole days. The value passed in is the
         * shop's own setting (configured()).
         *
         * @since 1.0.9
         *
         * @param bool  $nightly
         * @param int   $productId the product (a variation's parent)
         * @param array $context
         */
        return (bool) apply_filters( 'sibooking_nightly', self::configured( $settingsId ), $settingsId, $context );
    }

    /**
     * The shop's setting for a product: its own Stay type, else the store's. A product
     * another plugin rules out (`sibooking_product_allows_stay`) is never a stay.
     *
     * @param int $productId a product (not a variation)
     * @return bool
     */
    public static function configured( $productId ) {
        $productId = (int) $productId;
        if ( ! $productId || ! self::allowed( $productId ) ) {
            return false;
        }
        $type = (string) Config::field( self::TYPE, $productId );
        if ( 'nights' === $type ) {
            return true;
        }
        if ( 'days' === $type ) {
            return false;
        }
        return 'nights' === (string) Config::option( self::TYPE_DEFAULT );
    }

    /**
     * Whether a product may be sold by the night at all. Every product may; another plugin
     * says no for one whose reservation it manages itself (a recurring rental, say).
     *
     * @param int $productId a product (not a variation)
     * @return bool
     */
    public static function allowed( $productId ) {
        /**
         * Whether a product may be a stay of nights.
         *
         * @since 1.0.9
         *
         * @param bool $allowed   true
         * @param int  $productId
         */
        return (bool) apply_filters( 'sibooking_product_allows_stay', true, (int) $productId );
    }

    /**
     * Does this store sell anything by the night (its default, or any product)?
     *
     * @return bool
     */
    public static function storeUsesNights() {
        if ( 'nights' === (string) Config::option( self::TYPE_DEFAULT ) ) {
            return true;
        }
        $ids = get_posts( [
            'post_type'        => 'product',
            'post_status'      => 'any',
            'posts_per_page'   => 1,
            'fields'           => 'ids',
            'no_found_rows'    => true, // get_posts() already leaves other plugins' query filters out
            // One row (posts_per_page 1), on admin screens only.
            'meta_key'         => self::TYPE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one row (posts_per_page 1), admin screens only
            'meta_value'       => 'nights', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above
        ] );
        return ! empty( $ids );
    }

    /**
     * Nights between two dates (the time of day is ignored).
     *
     * @param string $from Y-m-d[ H:i:s]
     * @param string $to   Y-m-d[ H:i:s]
     * @return int 0 or less for a same-day or reversed pick
     */
    public static function nights( $from, $to ) {
        $a = \DateTime::createFromFormat( '!Y-m-d', substr( (string) $from, 0, 10 ), new \DateTimeZone( 'UTC' ) );
        $b = \DateTime::createFromFormat( '!Y-m-d', substr( (string) $to, 0, 10 ), new \DateTimeZone( 'UTC' ) );
        if ( ! $a || ! $b ) {
            return 0;
        }
        return (int) round( ( $b->getTimestamp() - $a->getTimestamp() ) / DAY_IN_SECONDS );
    }

    /**
     * Is a booking row on hand during a day? A row written under the stay-of-nights rule
     * (bookings.nightly = 1) ends at 00:00 of its check-out day, so it is not counted on
     * that day; every other row counts on its last day too (it runs to 23:59). Reads the
     * row's own flag, never the product's current setting.
     *
     * @param object|array $row      a bookings row (start_datetime, end_datetime, nightly)
     * @param string       $dayStart Y-m-d 00:00:00
     * @param string       $dayEnd   Y-m-d 23:59:00
     * @return bool
     */
    public static function onDay( $row, $dayStart, $dayEnd ) {
        $row   = (object) $row;
        $start = (string) ( $row->start_datetime ?? '' );
        $end   = (string) ( $row->end_datetime ?? '' );
        if ( '' === $start || $start > $dayEnd ) {
            return false;
        }
        return empty( $row->nightly ) ? $end >= $dayStart : $end > $dayStart;
    }

    /**
     * A turnover buffer in whole days: hours and minutes round up, so a 3 hour cleaning
     * time on a nightly product blocks the next day (a date calendar cannot sell part of one).
     *
     * @param int|float|string $quantity
     * @param string           $type minutes | hours | days | weeks | months
     * @return int
     */
    public static function wholeDays( $quantity, $type ) {
        $q = (float) $quantity;
        if ( $q <= 0 ) {
            return 0;
        }
        switch ( strtolower( (string) $type ) ) {
            case 'minute':
            case 'minutes':
                return (int) ceil( $q / 1440 );
            case 'hour':
            case 'hours':
                return (int) ceil( $q / 24 );
            case 'week':
            case 'weeks':
                return (int) ceil( $q * 7 );
            case 'month':
            case 'months':
                return (int) ceil( $q * 30 );
            default:
                return (int) ceil( $q );
        }
    }
}
