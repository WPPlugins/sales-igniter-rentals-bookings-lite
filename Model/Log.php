<?php

namespace Sibooking\Model;

/**
 * The plugin's log: WooCommerce's logger (WooCommerce > Status > Logs) under the
 * source "sibooking", with the ids that matter (order, product, booking) carried in
 * every line.
 *
 * Errors and warnings are always written: they are the events a support case
 * starts from (a booking row that failed to save, a feature whose init() threw, a
 * cart refused at checkout). Info and debug lines are written only while debug
 * logging is on: Rentals > Settings > Advanced > "Debug logging", the
 * SIBOOKING_DEBUG constant, or the `sibooking_debug_logging` filter.
 *
 * The setting is read from the option row ACF stores it in, not through
 * get_field(): the log must work before a custom-fields plugin has loaded, which
 * is exactly when a boot failure needs recording.
 *
 * Every write also fires `sibooking_logged` ( $level, $message, $context, $source ),
 * which is how the tests watch it without reading log files.
 */
final class Log {

    const SOURCE = 'sibooking';

    /** The option ACF keeps the Advanced > Debug logging switch in. */
    const DEBUG_OPTION = 'options_sibooking_debug_logging';

    /** @var bool|null per-request memo of debugEnabled() */
    private static $debug = null;

    /** @var bool guards against a logger that logs through us */
    private static $writing = false;

    public static function error( $message, array $context = [], $source = self::SOURCE ) {
        self::write( 'error', $message, $context, $source );
    }

    public static function warning( $message, array $context = [], $source = self::SOURCE ) {
        self::write( 'warning', $message, $context, $source );
    }

    /** Written only while debug logging is on. */
    public static function info( $message, array $context = [], $source = self::SOURCE ) {
        if ( self::debugEnabled() ) {
            self::write( 'info', $message, $context, $source );
        }
    }

    /** Written only while debug logging is on. */
    public static function debug( $message, array $context = [], $source = self::SOURCE ) {
        if ( self::debugEnabled() ) {
            self::write( 'debug', $message, $context, $source );
        }
    }

    /** @return bool */
    public static function debugEnabled() {
        if ( null === self::$debug ) {
            $on = ( defined( 'SIBOOKING_DEBUG' ) && SIBOOKING_DEBUG ) || (bool) get_option( self::DEBUG_OPTION );
            /**
             * Whether info and debug lines reach the log. Errors and warnings always do.
             *
             * @since 1.0.9
             *
             * @param bool $on the Advanced > Debug logging setting, or the SIBOOKING_DEBUG constant
             */
            self::$debug = (bool) apply_filters( 'sibooking_debug_logging', $on );
        }
        return self::$debug;
    }

    /** Forget the memo (a settings save, or a test that flips the switch). */
    public static function reset() {
        self::$debug = null;
    }

    /**
     * The line as it is written: the message, then the context as key=value pairs so
     * a log viewer that does not show WooCommerce's context column still has the ids.
     *
     * @return string
     */
    public static function format( $message, array $context = [] ) {
        $pairs = [];
        foreach ( $context as $key => $value ) {
            if ( is_scalar( $value ) || null === $value ) {
                $pairs[] = $key . '=' . ( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value );
            }
        }
        return trim( (string) $message ) . ( $pairs ? ' [' . implode( ' ', $pairs ) . ']' : '' );
    }

    private static function write( $level, $message, array $context, $source ) {
        if ( self::$writing ) {
            return;
        }
        self::$writing = true;
        try {
            $line = self::format( $message, $context );
            if ( function_exists( 'wc_get_logger' ) ) {
                wc_get_logger()->log( $level, $line, [ 'source' => $source ] + $context );
            }
            /**
             * A line was written to the log (whatever the logger did with it).
             *
             * @since 1.0.9
             *
             * @param string $level   error | warning | info | debug
             * @param string $message
             * @param array  $context
             * @param string $source
             */
            do_action( 'sibooking_logged', $level, (string) $message, $context, $source );
        } catch ( \Throwable $e ) {
            // a broken logger must never take a checkout down with it
            unset( $e );
        } finally {
            self::$writing = false;
        }
    }
}
