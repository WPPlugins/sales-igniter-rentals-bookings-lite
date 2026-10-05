<?php

namespace Sibooking\Model;

use Sibooking\Vendor\Carbon\Carbon;

/**
 * A turnover (the buffer before a rental starts and after it ends) in EXACT minutes.
 *
 * One conversion and one walk serve everything that widens a rental by its turnover:
 * the stored reservation (Includes\Order, the order-date editor, the add-on's REST and
 * extensions, all through Model\Buffer), the add-to-cart check (Includes\Validation::
 * bufferedWindow(), the same Model\Buffer), and the calendar payload the slot grid,
 * the calendar greying and the first available pick-up are computed from
 * (Ajax\Calendar: turnoverBeforeMinutes / turnoverAfterMinutes).
 *
 * Until 1.0.10 the buffer was added with Carbon's addHours() / addDays(), which drop a
 * fraction: 1.5 hours was 1 hour. The store could not ask for 90 minutes at all
 * (the unit was hours or days). Whole hours and days mean exactly what they did.
 *
 * A stay of nights (Model\Stay) is not measured here: its turnover is whole days.
 */
class Turnover {

    /**
     * Minutes per unit, by the unit's first letters (minutes, min, hours, h, days ...).
     * An unknown unit is days, the field's default.
     */
    const MINUTES_PER = [
        'min' => 1,
        'mo'  => 43200, // a month is 30 days, as Stay::wholeDays() counts one
        'h'   => 60,
        'd'   => 1440,
        'w'   => 10080,
    ];

    /** The units the buffer fields offer (Model/ACF), in the order they are listed. */
    const UNITS = [ 'minutes', 'hours', 'days' ];

    /**
     * A buffer setting in exact minutes: 90 minutes = 90, 1.5 hours = 90, 1 day = 1440.
     * A fraction of a minute rounds to the nearest minute (the calendar has no seconds);
     * empty, zero, negative or not a number is no turnover.
     *
     * @param mixed $quantity the number the shop entered
     * @param mixed $type     minutes | hours | days (singular accepted)
     * @return int
     */
    public static function minutes( $quantity, $type ) {
        if ( is_string( $quantity ) ) {
            // a comma decimal typed by hand (1,5) is still one and a half
            $quantity = str_replace( ',', '.', trim( $quantity ) );
        }
        if ( ! is_numeric( $quantity ) ) {
            return 0;
        }
        $q = (float) $quantity;
        if ( $q <= 0 ) {
            return 0;
        }
        return (int) round( $q * self::perUnit( $type ) );
    }

    /** Minutes in one unit of $type. @return int */
    public static function perUnit( $type ) {
        $type = strtolower( trim( (string) $type ) );
        foreach ( self::MINUTES_PER as $unit => $per ) {
            if ( 0 === strpos( $type, $unit ) ) {
                return $per;
            }
        }
        return self::MINUTES_PER['d'];
    }

    /**
     * A [ 'quantity' => …, 'type' => … ] buffer (Model\Buffer::getBufferBefore() / After(),
     * after the `sibooking_buffer_before` / `_after` filters) in exact minutes.
     *
     * @param mixed $buffer
     * @return int
     */
    public static function ofBuffer( $buffer ) {
        if ( ! is_array( $buffer ) ) {
            return 0;
        }
        return self::minutes( $buffer['quantity'] ?? 0, $buffer['type'] ?? 'days' );
    }

    /** The product's turnover before a rental starts, in minutes. @return int */
    public static function beforeMinutes( $productId ) {
        return self::ofBuffer( ( new Buffer() )->getBufferBefore( $productId ) );
    }

    /** The product's turnover after a rental ends, in minutes. @return int */
    public static function afterMinutes( $productId ) {
        return self::ofBuffer( ( new Buffer() )->getBufferAfter( $productId ) );
    }

    /**
     * The walk: $at moved by exactly $minutes, back for the turnover before a start
     * ($direction -1), forward for the turnover after an end ($direction 1). Minutes,
     * never whole units, so nothing is rounded; 0 minutes leaves $at where it is.
     *
     * @param Carbon $at        moved and returned
     * @param int    $minutes
     * @param int    $direction -1 back, 1 forward
     * @return Carbon
     */
    public static function walk( Carbon $at, $minutes, $direction ) {
        $minutes = (int) $minutes;
        if ( $minutes <= 0 ) {
            return $at;
        }
        return $direction < 0 ? $at->subMinutes( $minutes ) : $at->addMinutes( $minutes );
    }
}
