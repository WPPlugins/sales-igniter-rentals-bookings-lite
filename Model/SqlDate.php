<?php

namespace Sibooking\Model;

/**
 * Date values for SQL that compares a DATE / DATETIME / TIMESTAMP column (RBS-1010).
 *
 * MySQL 8 refuses the whole statement when such a column is compared with a string that is
 * not a date, '' included ("Incorrect DATETIME value: ''", ERROR 1525), even inside an
 * "( %d = 0 OR <column> > %s )" filter whose switch is off: the constant is checked anyway.
 * MariaDB accepts it, which is how the bookings list came back empty on MySQL 8 only (Lite
 * 1.0.2 to 1.0.21). So a switched-off date test is handed OFF, never '', and a date from a
 * request or a caller goes through value() first. A pure class: no WordPress needed.
 */
final class SqlDate {

    /** A valid datetime for a date test that is switched off (its switch is 0, so it is never compared). */
    const OFF = '1000-01-01 00:00:00';

    /**
     * The value as 'Y-m-d H:i:s', or null when it is not a date. Takes Y-m-d, Y-m-d H:i and
     * Y-m-d H:i:s, with a "T" or a space between, fractions of a second and a trailing "Z" or
     * UTC offset (dropped: the wall-clock part is what the database compared).
     *
     * @param mixed $value
     * @return string|null
     */
    public static function value( $value ) {
        if ( ! is_string( $value ) ) {
            return null;
        }
        if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?)?(?:Z|[+-]\d{2}:?\d{2})?$/', trim( $value ), $m ) ) {
            return null;
        }
        $h = isset( $m[4] ) ? (int) $m[4] : 0;
        $i = isset( $m[5] ) ? (int) $m[5] : 0;
        $s = isset( $m[6] ) && '' !== $m[6] ? (int) $m[6] : 0;
        if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || $h > 23 || $i > 59 || $s > 59 ) {
            return null;
        }
        return sprintf( '%s-%s-%s %02d:%02d:%02d', $m[1], $m[2], $m[3], $h, $i, $s );
    }

    /**
     * A date filter's switch and value for "( %d = 0 OR <column> <op> %s )": [ 1, the date ] when
     * the value is a date, [ 0, OFF ] otherwise (empty, null, or not a date).
     *
     * @param mixed $value
     * @return array{0: int, 1: string}
     */
    public static function filter( $value ) {
        $date = self::value( $value );
        return null === $date ? [ 0, self::OFF ] : [ 1, $date ];
    }
}
