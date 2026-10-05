<?php

namespace Sibooking\Model;

/**
 * Table upgrades, for the base plugin and its add-ons (review finding BOOT-03).
 *
 * Before this, each plugin ran dbDelta on the first request after an update --
 * whatever request that was, storefront included, several at once on a busy shop --
 * and stamped the version whatever dbDelta did. A host with a strict SQL mode or a
 * lock timeout left the column out and the stamp in, so the column never arrived.
 *
 * ensure() now:
 * - costs one autoloaded option read when the stamp is current (every request);
 * - never runs dbDelta in a storefront, AJAX or REST request: those queue the
 *   migration runner's Action Scheduler action (`sibooking_run_migrations`), which
 *   runs it in the background; an admin page load, WP-Cron, WP-CLI or that action
 *   run it directly;
 * - takes a lock (an add_option() mutex with an expiry), so two admin tabs do not
 *   run the same ALTER at once;
 * - checks the result against the CREATE TABLE statements it was given (every
 *   column and every index) before it writes the stamp. Anything missing is logged,
 *   raised as an admin alert, recorded for System Status, and tried again after an
 *   hour rather than on every request.
 *
 * Code that reads a column an upgrade adds must still work while the upgrade has not
 * run yet (a storefront request in the minute after an update): see
 * Bookings::hasVariationColumn().
 *
 * No init(): InitLoader skips it.
 */
final class Schema {

    const LOCK_PREFIX   = 'sibooking_schema_lock_';
    const FAILED_PREFIX = 'sibooking_schema_failed_';
    const LOCK_SECONDS  = 300;
    const RETRY_AFTER   = HOUR_IN_SECONDS;

    /**
     * Bring one plugin's tables up to $stamp.
     *
     * @param string   $plugin   'lite', or an add-on's slug (lock, failure record, alert key)
     * @param string   $option   the option holding the stamp
     * @param string   $stamp    the value that means "these tables are in place"
     * @param callable $upgrade  runs dbDelta, plus any repair that rides on a new version
     * @param callable $expected returns the CREATE TABLE statements the result is checked against
     * @param bool     $force    run now whatever the request (activation, tests)
     * @return bool true when the tables are known to be in place
     */
    public static function ensure( $plugin, $option, $stamp, callable $upgrade, callable $expected, $force = false ) {
        if ( get_option( $option ) === $stamp ) {
            return true;
        }
        if ( ! $force && ! self::mayRunNow() ) {
            self::queue();
            return false;
        }
        $failed = self::failure( $plugin );
        if ( ! $force && $failed && ( $failed['stamp'] ?? '' ) === $stamp && ( time() - (int) ( $failed['at'] ?? 0 ) ) < self::RETRY_AFTER ) {
            return false;
        }
        if ( ! self::lock( $plugin ) ) {
            return false;
        }
        try {
            global $wpdb;
            call_user_func( $upgrade );
            $missing = self::missing( (string) call_user_func( $expected ) );
            if ( $missing ) {
                $record = [
                    'stamp'   => $stamp,
                    'at'      => time(),
                    'missing' => $missing,
                    'error'   => (string) $wpdb->last_error,
                    'tries'   => (int) ( $failed['tries'] ?? 0 ) + 1,
                ];
                update_option( self::FAILED_PREFIX . $plugin, $record, false );
                Log::error( 'Database upgrade incomplete; it is tried again in an hour', [ 'plugin' => $plugin, 'missing' => implode( ', ', $missing ), 'error' => $record['error'] ] );
                AdminAlerts::raise( 'schema-' . $plugin, sprintf(
                    /* translators: %s: the missing database columns or indexes */
                    __( 'Rentals could not finish upgrading its database tables (missing: %s). Bookings keep working; the upgrade is tried again in an hour. WooCommerce > Status > Logs, source "sibooking", has the database error.', 'sales-igniter-rentals-bookings-lite' ),
                    implode( ', ', array_slice( $missing, 0, 6 ) )
                ) );
                return false;
            }
            update_option( $option, $stamp, false );
            if ( $failed ) {
                delete_option( self::FAILED_PREFIX . $plugin );
                AdminAlerts::clear( 'schema-' . $plugin );
            }
            Log::info( 'Database tables upgraded', [ 'plugin' => $plugin, 'stamp' => $stamp ] );
            return true;
        } finally {
            self::unlock( $plugin );
        }
    }

    /**
     * A request that may run dbDelta: an admin page (not AJAX), WP-Cron, the command
     * line (WP-CLI, PHPUnit), or the migration runner's background action.
     *
     * @return bool
     */
    public static function mayRunNow() {
        $now = ( defined( 'WP_CLI' ) && WP_CLI )
            || 'cli' === PHP_SAPI
            || wp_doing_cron()
            || doing_action( Migrations::HOOK )
            || ( is_admin() && ! wp_doing_ajax() );
        /**
         * Whether this request may run a table upgrade (dbDelta). Storefront, AJAX and
         * REST requests only queue one.
         *
         * @since 1.0.9
         *
         * @param bool $now
         */
        return (bool) apply_filters( 'sibooking_schema_upgrade_now', $now );
    }

    /** Queue the background run (once), when Action Scheduler is ready. */
    public static function queue() {
        if ( ! function_exists( 'as_enqueue_async_action' ) ) {
            return;
        }
        $enqueue = static function () {
            if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( Migrations::HOOK, [], Migrations::GROUP ) ) {
                return;
            }
            as_enqueue_async_action( Migrations::HOOK, [], Migrations::GROUP );
        };
        if ( did_action( 'action_scheduler_init' ) ) {
            $enqueue();
        } elseif ( ! has_action( 'action_scheduler_init', [ __CLASS__, 'queue' ] ) ) {
            add_action( 'action_scheduler_init', [ __CLASS__, 'queue' ] );
        }
    }

    /** @return array|null the last failed attempt: stamp, at, missing[], error, tries */
    public static function failure( $plugin ) {
        $failed = get_option( self::FAILED_PREFIX . $plugin );
        return is_array( $failed ) ? $failed : null;
    }

    /**
     * What the database lacks of these CREATE TABLE statements: "table" for a missing
     * table, "table.column" for a column, "table KEY name" for an index. The statements
     * are read the way dbDelta reads them: one definition per line.
     *
     * @param string $sql
     * @return string[]
     */
    public static function missing( $sql ) {
        global $wpdb;
        $missing = [];
        foreach ( self::parse( $sql ) as $table => $def ) {
            // Schema check of the plugin's own tables; prepared; never cached, because a check must see the live schema.
            // phpcs:disable WordPress.DB.DirectDatabaseQuery -- a schema check, never cached
            if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
                $missing[] = $table;
                continue;
            }
            $columns = array_map( 'strtolower', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) );
            $indexes = array_map( 'strtolower', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), 2 ) );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery
            foreach ( $def['columns'] as $column ) {
                if ( ! in_array( $column, $columns, true ) ) {
                    $missing[] = $table . '.' . $column;
                }
            }
            foreach ( $def['indexes'] as $index ) {
                if ( ! in_array( $index, $indexes, true ) ) {
                    $missing[] = $table . ' KEY ' . $index;
                }
            }
        }
        return $missing;
    }

    /**
     * @param string $sql one or more CREATE TABLE statements
     * @return array<string, array{columns: string[], indexes: string[]}>
     */
    public static function parse( $sql ) {
        $out    = [];
        $chunks = preg_split( '/CREATE\s+TABLE\s+/i', (string) $sql );
        array_shift( $chunks );
        foreach ( $chunks as $chunk ) {
            if ( ! preg_match( '/^`?([A-Za-z0-9_$]+)`?\s*\(/', $chunk, $m ) ) {
                continue;
            }
            $table = $m[1];
            $body  = substr( $chunk, strpos( $chunk, '(' ) + 1 );
            $def   = [ 'columns' => [], 'indexes' => [] ];
            foreach ( preg_split( '/\r\n|\r|\n/', $body ) as $line ) {
                $line = trim( rtrim( trim( $line ), ',' ) );
                if ( '' === $line || ')' === $line[0] ) {
                    continue;
                }
                if ( preg_match( '/^PRIMARY\s+KEY/i', $line ) ) {
                    $def['indexes'][] = 'primary';
                    continue;
                }
                if ( preg_match( '/^(?:UNIQUE\s+|FULLTEXT\s+|SPATIAL\s+)?(?:KEY|INDEX)\s+`?([A-Za-z0-9_]+)`?/i', $line, $k ) ) {
                    $def['indexes'][] = strtolower( $k[1] );
                    continue;
                }
                if ( preg_match( '/^`?([A-Za-z0-9_]+)`?\s+/', $line, $c ) ) {
                    $def['columns'][] = strtolower( $c[1] );
                }
            }
            $out[ $table ] = $def;
        }
        return $out;
    }

    /** @return bool */
    private static function lock( $plugin ) {
        $name = self::LOCK_PREFIX . $plugin;
        if ( add_option( $name, time() + self::LOCK_SECONDS, '', false ) ) {
            return true;
        }
        if ( (int) get_option( $name ) > time() ) {
            return false;
        }
        // a crashed run left it behind
        delete_option( $name );
        return (bool) add_option( $name, time() + self::LOCK_SECONDS, '', false );
    }

    private static function unlock( $plugin ) {
        delete_option( self::LOCK_PREFIX . $plugin );
    }
}
