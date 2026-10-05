<?php

namespace Sibooking\Model;

use Sibooking\Vendor\Carbon\Carbon;

/**
 * One clock for the whole plugin: "now" in the store's timezone (Settings > General).
 *
 * Booking dates are stored as the store's wall-clock time ("2026-10-03 09:00:00"
 * means nine in the morning where the shop is), and the code parses them with
 * `new Carbon( $string )`, which WordPress's pinned PHP default timezone makes a
 * UTC-labelled value. Those "floating" values only compare correctly with a "now"
 * of the same kind. Before 1.0.9 the calendar, validation, fixed dates, date-based
 * pricing and the send / return records used `new Carbon()` -- the real UTC time --
 * while the reminders used the store's time, so a shop in Sydney could take a
 * booking for a slot that had already passed and a shop in Chicago refused the rest
 * of the day's slots after 18:00.
 *
 * `now()` is therefore the store's wall-clock time as a floating value: the same
 * representation as a parsed booking date, so every comparison and every
 * `->format()` is right without anyone thinking about zones. It honours
 * `Carbon::setTestNow()` (the tests move the real instant; the store's timezone
 * decides the wall clock).
 *
 * Contexts: AVAILABILITY (what can be booked), PRICING (which date rules apply) and
 * RECORD (a moment written down, such as a hand-over). For one release a shop can
 * keep the pre-1.0.9 UTC behaviour of the first two with
 * `add_filter( 'sibooking_legacy_utc_clock', '__return_true' );`. RECORD always uses
 * the store's time: the send / return history is converted to it once
 * (the migration of the plugin that keeps it) and a UTC value written after that would be
 * misread.
 *
 * A source guard (tests/unit/Model/ClockSourceGuardTest.php) fails on an
 * argument-less `new Carbon()`, `Carbon::now()`, `Carbon::today()` or
 * `gmdate( 'Y-m-d' )` "today" anywhere else in the plugin.
 */
final class Clock {

    const AVAILABILITY = 'availability';
    const PRICING      = 'pricing';
    const RECORD       = 'record';

    const MYSQL = 'Y-m-d H:i:s';

    /**
     * The store's wall-clock time now, as a floating (UTC-labelled) Carbon.
     *
     * @param string $context self::AVAILABILITY | self::PRICING | self::RECORD
     * @return Carbon
     */
    public static function now( $context = self::AVAILABILITY ) {
        $instant = Carbon::now( 'UTC' ); // honours Carbon::setTestNow()
        if ( self::legacyUtc( $context ) ) {
            return $instant;
        }
        $wall = $instant->copy()->setTimezone( self::timezone() )->format( self::MYSQL );
        return Carbon::createFromFormat( self::MYSQL, $wall, 'UTC' );
    }

    /** The start of the store's current day, floating. @return Carbon */
    public static function today( $context = self::AVAILABILITY ) {
        return self::now( $context )->startOfDay();
    }

    /** `now()` formatted, Y-m-d H:i:s by default. @return string */
    public static function nowString( $format = self::MYSQL, $context = self::AVAILABILITY ) {
        return self::now( $context )->format( $format );
    }

    /** The store's date today, Y-m-d. @return string */
    public static function todayString( $context = self::AVAILABILITY ) {
        return self::now( $context )->format( 'Y-m-d' );
    }

    /** @return \DateTimeZone */
    public static function timezone() {
        return function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
    }

    /**
     * The store's wall-clock time of a real UTC moment ("2026-10-03 07:00:00" UTC is
     * "2026-10-03 17:00:00" in Sydney). Used by the one-time conversion of the send /
     * return history, which older releases wrote in UTC.
     *
     * @param string $utc Y-m-d H:i:s in UTC
     * @return string Y-m-d H:i:s store time, or '' for an empty / zero value
     */
    public static function siteFromUtc( $utc ) {
        $utc = (string) $utc;
        if ( '' === $utc || 0 === strpos( $utc, '0000-00-00' ) ) {
            return '';
        }
        $dt = date_create_immutable( $utc, new \DateTimeZone( 'UTC' ) );
        if ( ! $dt ) {
            return '';
        }
        return $dt->setTimezone( self::timezone() )->format( self::MYSQL );
    }

    /**
     * The pre-1.0.9 behaviour (UTC "now") for availability and pricing, kept for one
     * release as an escape hatch. Never for RECORD.
     *
     * @return bool
     */
    public static function legacyUtc( $context ) {
        if ( self::RECORD === $context ) {
            return false;
        }
        /**
         * Keep the pre-1.0.9 clock for one release: availability (earliest bookable
         * day, lead time, maximum future date, fixed dates) and date-based pricing
         * follow UTC instead of the store's timezone. Deprecated; removed in the
         * release after 1.0.9.
         *
         * @since 1.0.9
         *
         * @param bool   $legacy
         * @param string $context Clock::AVAILABILITY | Clock::PRICING
         */
        return (bool) apply_filters( 'sibooking_legacy_utc_clock', false, (string) $context );
    }
}
