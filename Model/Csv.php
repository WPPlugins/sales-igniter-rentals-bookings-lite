<?php

namespace Sibooking\Model;

/**
 * CSV exports without formula injection (review finding SEC-07).
 *
 * A customer name, a product name or a note is written into the report exports as it
 * was typed, and a spreadsheet runs a cell that starts with = + - @ (or a tab or a
 * carriage return, which some programs strip first) as a formula: a customer who books
 * as `=HYPERLINK("https://…")` gets a link into the shop owner's spreadsheet. Such a
 * text cell is written with a leading apostrophe, which spreadsheets show as text.
 * Numbers, and strings that are plain numbers ("-5", "12.50"), are left alone so the
 * columns still sum.
 */
final class Csv {

    /** @param mixed $value @return mixed */
    public static function cell( $value ) {
        if ( ! is_string( $value ) || '' === $value || is_numeric( $value ) ) {
            return $value;
        }
        return in_array( $value[0], [ '=', '+', '-', '@', "\t", "\r" ], true ) ? "'" . $value : $value;
    }

    /** @param array $row @return array */
    public static function row( array $row ) {
        return array_map( [ __CLASS__, 'cell' ], $row );
    }

    /**
     * fputcsv() of a guarded row. The escape character is named (a backslash, PHP's default up to 8.3) so PHP 8.4
     * prints no deprecation and the file stays byte for byte what it was.
     *
     * @param resource $handle
     */
    public static function put( $handle, array $row ) {
        return fputcsv( $handle, self::row( $row ), ',', '"', '\\' );
    }
}
