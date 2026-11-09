<?php

namespace Sibooking\Model;

/**
 * A database read whose failure is logged instead of passing for "nothing there".
 *
 * When the database refuses a statement, $wpdb answers null, an empty list or a zero with
 * $wpdb->last_error set, and the screen above it showed an empty list or a 0 with no reason
 * anywhere (RBS-1010: MySQL 8 refused every read of the Bookings list, which said "0
 * bookings"). Every read of the plugin's own tables is wrapped:
 *
 *     $rows = DbRead::checked( 'Bookings::filtered', $wpdb->get_results( $wpdb->prepare( '...' ) ) );
 *
 * and a refused one writes one error line to WooCommerce > Status > Logs (Model\Log), once
 * per request for each plugin, read and error: the plugin, the read (a name in the code, never the
 * SQL), the database's error and the server's version. Never the statement or a value from
 * it: the error is scrubbed first (scrub()), since a syntax error quotes the statement from
 * where the parser stopped and other errors quote the value they refused. The result is
 * handed back unchanged, so the screen still renders.
 *
 * Add-ons reach it through Sibooking\Api::readChecked() with their own slug and log source.
 *
 * No init(): InitLoader skips it.
 *
 * @since 1.0.23
 */
final class DbRead {

    /** The plugin named in the line when a caller gives none. */
    const PLUGIN = 'sibookinglite';

    /** The line's message (tests and support search for it). */
    const MESSAGE = 'A database read failed: the database refused the query';

    /** What a masked part of the error reads. */
    const MASK = '[value]';

    /** The longest error kept, in characters. */
    const MAX_ERROR = 300;

    /** @var array<string, true> plugin|read|error => true: the failures already logged in this request */
    private static $logged = [];

    /**
     * A read's result, unchanged, after logging it when the database refused it.
     *
     * @param string $read   which read: a name in the code ("Bookings::filtered"), never the SQL or a value
     * @param mixed  $result what $wpdb returned
     * @param string $plugin the plugin whose read it is
     * @param string $source the log source (WooCommerce > Status > Logs)
     * @return mixed $result
     */
    public static function checked( $read, $result, $plugin = self::PLUGIN, $source = Log::SOURCE ) {
        global $wpdb;
        $error = is_object( $wpdb ) && isset( $wpdb->last_error ) ? (string) $wpdb->last_error : '';
        if ( '' === $error ) {
            return $result;
        }
        $plugin  = '' !== (string) $plugin ? (string) $plugin : self::PLUGIN;
        $context = self::context( $plugin, $read, $error );
        $key     = $plugin . '|' . (string) $read . '|' . $context['error'];
        if ( isset( self::$logged[ $key ] ) ) {
            return $result;
        }
        self::$logged[ $key ] = true;
        Log::error( self::MESSAGE, $context, '' !== (string) $source ? (string) $source : Log::SOURCE );
        return $result;
    }

    /**
     * The log line's context: what support needs and nothing a customer typed.
     *
     * @param string $plugin
     * @param string $read
     * @param string $error $wpdb->last_error
     * @return array<string, string>
     */
    public static function context( $plugin, $read, $error ) {
        return [
            'plugin'   => (string) $plugin,
            'read'     => (string) $read,
            'error'    => self::scrub( $error ),
            'database' => self::server(),
        ];
    }

    /**
     * The database's error without the statement or the values in it.
     *
     * A syntax error quotes the statement from where the parser stopped ("... near 'WHERE
     * email = ...' at line 1"): that part is masked whole. Any other quoted part is kept
     * only when it is a name or a date: empty (''), a date or time ('2026-11-04 10:00:00'),
     * a table or column with an underscore or a dot ('wp_sibooking_bookings',
     * 'b.start_datetime'), or the server's own words for a part of the statement ('field
     * list', 'where clause'). Anything else (a refused value, a word that may be a
     * customer's name) becomes [value], an email anywhere becomes [email], and the whole is
     * cut at MAX_ERROR characters.
     *
     * @param string $error
     * @return string
     */
    public static function scrub( $error ) {
        $error = trim( (string) $error );
        $error = (string) preg_replace( "/\\bnear '.*'(?= at line \\d+|\\s*$)/s", "near '" . self::MASK . "'", $error );
        $error = (string) preg_replace_callback( "/'([^']*)'/", static function ( $m ) {
            return self::keeps( $m[1] ) ? $m[0] : "'" . self::MASK . "'";
        }, $error );
        $error = (string) preg_replace( '/[^\s\'"@]+@[^\s\'"@]+\.[A-Za-z]{2,}/', '[email]', $error );
        if ( strlen( $error ) > self::MAX_ERROR ) {
            $error = substr( $error, 0, self::MAX_ERROR ) . '...';
        }
        return $error;
    }

    /** Whether a quoted part of an error is a name or a date (kept), not a value (masked). */
    private static function keeps( $quoted ) {
        if ( '' === $quoted || self::MASK === $quoted ) {
            return true;
        }
        if ( preg_match( '/^[0-9][0-9 :.\-]*$/', $quoted ) ) {
            return true;
        }
        if ( preg_match( '/^[A-Za-z0-9$]*[_.][A-Za-z0-9_.$]*$/', $quoted ) && preg_match( '/[A-Za-z]/', $quoted ) ) {
            return true;
        }
        return (bool) preg_match( '/^(field list|where clause|on clause|order clause|having clause|group statement|IN\/ALL\/ANY subquery|PRIMARY)$/', $quoted );
    }

    /** @return string the database server and its version ("8.0.46", "10.11.8-MariaDB"), '' when unknown */
    public static function server() {
        global $wpdb;
        if ( ! is_object( $wpdb ) ) {
            return '';
        }
        try {
            if ( method_exists( $wpdb, 'db_server_info' ) ) {
                return (string) preg_replace( '/^5\.5\.5-/', '', (string) $wpdb->db_server_info() );
            }
            return method_exists( $wpdb, 'db_version' ) ? (string) $wpdb->db_version() : '';
        } catch ( \Throwable $e ) {
            unset( $e );
            return '';
        }
    }

    /** Forget which failures were logged (a test, or a long-running process between batches). */
    public static function reset() {
        self::$logged = [];
    }
}
