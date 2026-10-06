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
 * Which products are sold by the night is this plugin's own setting, "Booked by" (the owner,
 * 2026-10-05): the product's own (Calendar Rules tab: store setting | days | days_free |
 * nights) and the store's "Date-only rentals are booked by" (Settings > Calendar), stored in
 * the names the older "Stay type" fields used:
 *
 *  - `days`      Days: returned on the last day, entire return day is booked;
 *  - `days_free` Days: can go out again on the return day (Model\Buffer::startOnReturnDay(),
 *                what the store yes/no "Allow rentals to start on the same day as they are
 *                returned" did until 1.0.15; a store that had it on is switched over once,
 *                switchOver());
 *  - `nights`    Nights: same-day check-out and check-in (a stay, this class).
 *
 * Includes\Stays registers the fields. `sibooking_nightly` lets another plugin adjust the
 * Nights answer. The answer is recorded on each booking row (`nightly`) and order line when the
 * order is written, so a product switched between the rules never changes what was already sold.
 *
 * No init(): InitLoader skips it.
 */
final class Stay {

    /** The product's "Booked by": default (the store's) | days | days_free | nights. */
    const TYPE = 'sibooking_stay_type';

    /** The store's "Date-only rentals are booked by": days | days_free | nights. */
    const TYPE_DEFAULT = 'sibooking_stay_type_default';

    /** Days: returned on the last day, entire return day is booked. */
    const DAYS = 'days';

    /** Days: can go out again on the return day. */
    const DAYS_FREE = 'days_free';

    /** Nights: same-day check-out and check-in. */
    const NIGHTS = 'nights';

    /** The three "Booked by" rules, in the order the settings offer them. */
    const RULES = [ self::DAYS, self::DAYS_FREE, self::NIGHTS ];

    /**
     * Set once the store's old yes/no "Allow rentals to start on the same day as they are
     * returned" has been carried over into "Booked by" (switchOver()).
     */
    const SWITCHED_OPTION = 'sibooking_booked_by_switched';

    /** The old store yes/no (kept, no longer read; Model\Buffer::START_ON_RETURN_DAY). */
    const OLD_RETURN_DAY_OPTION = 'sibooking_start_on_return_day';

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
     * The shop's setting for a product: booked by Nights, its own "Booked by" else the store's. A product
     * another plugin rules out (`sibooking_product_allows_stay`) is never a stay.
     *
     * @param int $productId a product (not a variation)
     * @return bool
     */
    public static function configured( $productId ) {
        $productId = (int) $productId;
        if ( ! $productId ) {
            return false;
        }
        return self::NIGHTS === self::rule( $productId );
    }

    /**
     * The store's "Date-only rentals are booked by".
     *
     * @return string days | days_free | nights (days when nothing valid is stored)
     */
    public static function storeRule() {
        $rule = (string) Config::option( self::TYPE_DEFAULT );
        return in_array( $rule, self::RULES, true ) ? $rule : self::DAYS;
    }

    /**
     * A product's "Booked by" as the shop set it: its own choice, else the store's. A product
     * that may not be a stay (allowed()) is never Nights: it is held by the day. Not filtered:
     * Model\Stay::nightly() and Model\Buffer::startOnReturnDay() put their filters on top.
     *
     * @param int $productId a product or variation (a variation answers for its parent)
     * @return string days | days_free | nights
     */
    public static function rule( $productId ) {
        $id   = (int) $productId > 0 ? (int) Guests::fieldsId( (int) $productId ) : 0;
        $own  = $id ? (string) Config::field( self::TYPE, $id ) : '';
        $rule = in_array( $own, self::RULES, true ) ? $own : self::storeRule();
        if ( self::NIGHTS === $rule && $id && ! self::allowed( $id ) ) {
            return self::DAYS;
        }
        return $rule;
    }

    /**
     * Once per site: a store that had the old yes/no "Allow rentals to start on the same day
     * as they are returned" ON while its date-only rentals were booked by the day now has
     * "Booked by" set to the middle choice, "Days: can go out again on the return day" -- the
     * same behaviour, now one of the three choices. A store booked by the night keeps Nights
     * (it already frees the check-out day). The old option is left as it is and no longer read.
     *
     * Runs at plugins_loaded (bootstrap.php) and costs one autoloaded option read once done.
     *
     * @return bool|null true when the store was switched, false when there was nothing to switch,
     *                   null when it had already run
     */
    public static function switchOver() {
        if ( get_option( self::SWITCHED_OPTION ) ) {
            return null;
        }
        $old     = get_option( 'options_' . self::OLD_RETURN_DAY_OPTION, null );
        $on      = in_array( $old, [ 1, '1', true, 'yes' ], true );
        $current = get_option( 'options_' . self::TYPE_DEFAULT, null );
        $days    = null === $current || '' === $current || false === $current || self::DAYS === $current;
        $switch  = $on && $days;
        if ( $switch ) {
            update_option( 'options_' . self::TYPE_DEFAULT, self::DAYS_FREE );
            update_option( '_options_' . self::TYPE_DEFAULT, \Sibooking\Includes\Stays::KEY_TYPE_DEFAULT );
        }
        update_option( self::SWITCHED_OPTION, [
            'time'     => time(),
            'version'  => defined( 'SIBOOKING_VERSION' ) ? SIBOOKING_VERSION : '',
            'switched' => $switch,
        ], true );
        return $switch;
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
        if ( self::NIGHTS === self::storeRule() ) {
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
