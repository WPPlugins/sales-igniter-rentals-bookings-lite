<?php

namespace Sibooking\Includes;

use Sibooking\ActivateDeactivate;
use Sibooking\Model\AdminAlerts;
use Sibooking\Model\DataRemoval;
use Sibooking\Model\Log;
use Sibooking\Model\Migrations;
use Sibooking\Model\Schema;

/**
 * Support diagnostics (review finding OBS-02): a "Rentals" section in WooCommerce >
 * Status (and so in the system status report a shop pastes into a ticket), the same
 * facts in Site Health > Info, and Site Health tests for what breaks bookings silently.
 *
 * Everything comes from report(), one list of rows [ key, label, value, status ]; an
 * add-on appends its own rows on `sibooking_diagnostics`. The integrity checks are
 * bounded queries (indexes, LIMIT), run only when one of these screens is opened.
 * Nothing here prints a secret: no licence key, no API credential, no customer data
 * beyond order numbers.
 */
class Diagnostics {

    const OK    = 'ok';
    const WARN  = 'warn';
    const ERROR = 'error';

    /** How far back a rental's end may be for its missing booking row to matter. */
    const LOOKBACK_DAYS = 30;

    /** admin-post action and nonce of Rentals > Bookings' "Repair missing bookings". */
    const REPAIR_ACTION = 'sibooking_repair_bookings';

    /** Orders one click of "Repair missing bookings" books (the rest wait for the next click). */
    const REPAIR_BATCH = 25;

    /** The transient (+ user id) that carries a repair's result to the next screen. */
    const REPAIR_NOTICE = 'sibooking_repair_notice_';

    /** The transient holding the missing lines the Bookings screen's notice counts (MISSING_TTL). */
    const MISSING_CACHE = 'sibooking_missing_lines';

    /** How long the Bookings screen's count is kept before it is looked up again. */
    const MISSING_TTL = 900;

    public function init() {
        add_action( 'woocommerce_system_status_report', [ $this, 'wc_status' ] );
        add_action( 'admin_notices', [ $this, 'missing_bookings_notice' ] );
        add_action( 'admin_post_' . self::REPAIR_ACTION, [ $this, 'repair_missing_bookings' ] );
        add_filter( 'debug_information', [ $this, 'site_health_info' ] );
        add_filter( 'site_status_tests', [ $this, 'site_health_tests' ] );
    }

    /* ------------------------------------------------------------ the rows */

    /**
     * The rows, section by section: the base plugin, the custom-fields plugin, the tables,
     * the upgrade steps, the scheduled jobs, the store's clock and checkout, the alerts, the
     * integrity checks and the data-removal switch; then whatever an add-on appends.
     *
     * @return array<int, array{key: string, label: string, value: string, status: string}>
     */
    public static function report() {
        $rows = array_merge(
            [
                self::basePluginRow(),
                // the custom-fields plugin every setting is read through
                self::row( 'custom_fields', __( 'Custom fields plugin', 'sales-igniter-rentals-bookings-lite' ), self::customFields() ),
                self::schemaRow(),
            ],
            self::tableRows(),
            self::migrationRows(),
            self::jobRows(),
            self::storeRows(),
            self::alertRows(),
            self::integrityRows(),
            [ self::dataRemovalRow() ]
        );

        /**
         * Rows of the Rentals diagnostics (WooCommerce > Status, Site Health > Info).
         * Each: key, label, value (plain text), status ok | warn | error. Never a secret.
         *
         * @since 1.0.9
         *
         * @param array $rows
         */
        $rows = (array) apply_filters( 'sibooking_diagnostics', $rows );
        return array_values( array_filter( $rows, static function ( $r ) {
            return is_array( $r ) && isset( $r['key'], $r['label'], $r['value'] );
        } ) );
    }

    /** One row of the report. */
    private static function row( $key, $label, $value, $status = self::OK ) {
        return [ 'key' => $key, 'label' => $label, 'value' => (string) $value, 'status' => $status ];
    }

    /** Which copy of the base plugin is running: its version, bundled or standalone, its folder. */
    private static function basePluginRow() {
        $root    = wp_normalize_path( untrailingslashit( SIBOOKING_PLUGIN_ROOT ) );
        $rel     = ltrim( str_replace( wp_normalize_path( WP_PLUGIN_DIR ), '', $root ), '/' );
        $bundled = function_exists( 'sibooking_lite_is_bundled' ) && sibooking_lite_is_bundled();
        return self::row( 'lite_version', __( 'Base plugin (Lite)', 'sales-igniter-rentals-bookings-lite' ), sprintf(
            /* translators: 1: version, 2: "bundled" or "standalone", 3: folder */
            __( '%1$s, %2$s, in %3$s', 'sales-igniter-rentals-bookings-lite' ),
            SIBOOKING_VERSION,
            $bundled ? __( 'bundled in another plugin', 'sales-igniter-rentals-bookings-lite' ) : __( 'standalone', 'sales-igniter-rentals-bookings-lite' ),
            $rel
        ) );
    }

    /** The tables' schema stamp, verified before it was written (Model\Schema). */
    private static function schemaRow() {
        $failed  = Schema::failure( 'lite' );
        $stamp   = (string) get_option( 'sibooking_db_version' );
        $current = ActivateDeactivate::schema_stamp();
        $label   = __( 'Base tables', 'sales-igniter-rentals-bookings-lite' );
        if ( $failed ) {
            $noDbError = __( 'no database error recorded', 'sales-igniter-rentals-bookings-lite' );
            return self::row( 'lite_schema', $label, sprintf( /* translators: 1: what is missing, 2: database error */ __( 'upgrade incomplete, missing %1$s (%2$s)', 'sales-igniter-rentals-bookings-lite' ), implode( ', ', (array) $failed['missing'] ), $failed['error'] ? $failed['error'] : $noDbError ), self::ERROR );
        }
        if ( $current === $stamp ) {
            return self::row( 'lite_schema', $label, sprintf( /* translators: %s: schema stamp */ __( 'up to date (%s)', 'sales-igniter-rentals-bookings-lite' ), $stamp ) );
        }
        return self::row( 'lite_schema', $label, sprintf( /* translators: 1: stored stamp, 2: expected stamp */ __( 'upgrade pending (%1$s, expected %2$s)', 'sales-igniter-rentals-bookings-lite' ), $stamp ? $stamp : '-', $current ), self::WARN );
    }

    /** The row count of each table this plugin owns, or "missing". */
    private static function tableRows() {
        $rows = [];
        foreach ( [ 'sibooking_bookings', 'sibooking_reminders' ] as $table ) {
            $count       = self::rows( $table );
            $missingText = __( 'missing', 'sales-igniter-rentals-bookings-lite' );

            $rows[] = self::row( 'table_' . $table, sprintf( /* translators: %s: table name */ __( 'Table %s', 'sales-igniter-rentals-bookings-lite' ), $table ), null === $count ? $missingText : sprintf( /* translators: %s: number of rows */ _n( '%s row', '%s rows', $count, 'sales-igniter-rentals-bookings-lite' ), number_format_i18n( $count ) ), null === $count ? self::ERROR : self::OK );
        }
        return $rows;
    }

    /** The migration runner, one row per plugin that registered steps. */
    private static function migrationRows() {
        $rows = [];
        foreach ( Migrations::steps() as $plugin => $steps ) {
            $rows[] = self::migrationRow( $plugin, $steps );
        }
        return $rows;
    }

    /** Steps done of steps registered; failed steps (an error) or pending ones (a warning). */
    private static function migrationRow( $plugin, $steps ) {
        $state = Migrations::state( $plugin );
        $ids   = array_keys( $steps );
        $done  = array_keys( $state['done'] );
        $label = sprintf( /* translators: %s: plugin slug */ __( 'Upgrade steps (%s)', 'sales-igniter-rentals-bookings-lite' ), $plugin );
        $value = sprintf( /* translators: 1: steps done, 2: steps registered */ __( '%1$d of %2$d steps done', 'sales-igniter-rentals-bookings-lite' ), count( array_intersect( $ids, $done ) ), count( $steps ) );
        if ( $state['failed'] ) {
            $errors = [];
            foreach ( $state['failed'] as $id => $f ) {
                $errors[] = $id . ': ' . ( $f['error'] ?? '' );
            }
            return self::row( 'migrations_' . $plugin, $label, $value . '; ' . sprintf( /* translators: %s: step ids and errors */ __( 'failed: %s', 'sales-igniter-rentals-bookings-lite' ), implode( '; ', $errors ) ), self::ERROR );
        }
        $pending = array_values( array_diff( $ids, $done ) );
        if ( $pending ) {
            return self::row( 'migrations_' . $plugin, $label, $value . '; ' . sprintf( /* translators: %s: step ids */ __( 'pending: %s', 'sales-igniter-rentals-bookings-lite' ), implode( ', ', $pending ) ), self::WARN );
        }
        return self::row( 'migrations_' . $plugin, $label, $value );
    }

    /** The scheduled jobs (next run of each) and the last reminder sweep. */
    private static function jobRows() {
        $missing = Scheduler::missing();
        $jobs    = [];
        if ( function_exists( 'as_next_scheduled_action' ) ) {
            $next   = as_next_scheduled_action( Reminders::HOOK_SWEEP, [], Reminders::GROUP );
            $jobs[] = Reminders::HOOK_SWEEP . ' ' . self::when( is_int( $next ) ? $next : 0 );
        }
        foreach ( Scheduler::cronHooks() as $hook ) {
            $jobs[] = $hook . ' ' . self::when( (int) wp_next_scheduled( $hook ) );
        }
        return [
            self::row( 'jobs', __( 'Reminder jobs (next run)', 'sales-igniter-rentals-bookings-lite' ), implode( '; ', $jobs ), $missing ? self::ERROR : self::OK ),
            self::row( 'last_sweep', __( 'Last reminder sweep', 'sales-igniter-rentals-bookings-lite' ), self::lastSweep() ),
        ];
    }

    /** The store's clock, order storage, checkout page and debug logging. */
    private static function storeRows() {
        $rows   = [];
        $rows[] = self::row( 'timezone', __( 'Store timezone', 'sales-igniter-rentals-bookings-lite' ), sprintf( /* translators: 1: timezone, 2: UTC offset, 3: store date and time now */ __( '%1$s (UTC%2$s), store time now %3$s', 'sales-igniter-rentals-bookings-lite' ), wp_timezone_string(), wp_date( 'P' ), \Sibooking\Model\Clock::nowString() ), '' === (string) get_option( 'timezone_string' ) ? self::WARN : self::OK );
        // (a line between: a translators comment reaches the calls on the next line too)
        $rows[] = self::row( 'hpos', __( 'Order storage', 'sales-igniter-rentals-bookings-lite' ), self::hpos() ? __( 'High-performance order storage (HPOS)', 'sales-igniter-rentals-bookings-lite' ) : __( 'WordPress posts', 'sales-igniter-rentals-bookings-lite' ) );
        $rows[] = self::row( 'checkout', __( 'Checkout page', 'sales-igniter-rentals-bookings-lite' ), self::blockCheckout() ? __( 'Checkout block', 'sales-igniter-rentals-bookings-lite' ) : __( 'Classic shortcode', 'sales-igniter-rentals-bookings-lite' ) );
        $rows[] = self::row( 'debug_logging', __( 'Debug logging', 'sales-igniter-rentals-bookings-lite' ), Log::debugEnabled() ? __( 'on', 'sales-igniter-rentals-bookings-lite' ) : __( 'off (errors and warnings are always logged)', 'sales-igniter-rentals-bookings-lite' ) );
        return $rows;
    }

    /** Problems the plugin raised itself: open alerts, features that failed to start, pricing errors. */
    private static function alertRows() {
        $rows   = [];
        $alerts = AdminAlerts::all();
        $rows[] = self::row( 'alerts', __( 'Open alerts', 'sales-igniter-rentals-bookings-lite' ), $alerts ? implode( ' | ', array_map( static function ( $key, $a ) {
            return $key . ' x' . (int) $a['count'] . ' (' . wp_date( 'Y-m-d H:i', (int) $a['last'] ) . ')';
        }, array_keys( $alerts ), $alerts ) ) : __( 'none', 'sales-igniter-rentals-bookings-lite' ), $alerts ? self::WARN : self::OK );
        $failures = self::initFailures();
        $rows[]   = self::row( 'init_failures', __( 'Features that failed to start (24 h)', 'sales-igniter-rentals-bookings-lite' ), $failures ? implode( ' | ', $failures ) : __( 'none', 'sales-igniter-rentals-bookings-lite' ), $failures ? self::ERROR : self::OK );
        // rentals that could not be priced: refused, taken out of a cart or left without day
        // prices instead of a fatal error (Model\PricingGuard); each one is in the log
        $pricingErrors = \Sibooking\Model\PricingGuard::recent();
        $rows[]        = self::row( 'pricing_errors', __( 'Pricing errors (24 h)', 'sales-igniter-rentals-bookings-lite' ), (string) $pricingErrors, $pricingErrors ? self::WARN : self::OK );
        return $rows;
    }

    /** The integrity checks: lines without a row, rows of deleted orders, reversed rows, double bookings. */
    private static function integrityRows() {
        $rows   = [];
        $noRow  = self::linesWithoutBooking();
        $rows[] = self::row( 'lines_without_booking', __( 'Rental order lines without a booking row', 'sales-igniter-rentals-bookings-lite' ), $noRow ? sprintf( /* translators: 1: count, 2: order numbers */ __( '%1$d (orders %2$s)', 'sales-igniter-rentals-bookings-lite' ), count( $noRow ), implode( ', ', array_slice( array_unique( $noRow ), 0, 10 ) ) ) : '0', $noRow ? self::ERROR : self::OK );
        $orphans  = self::rowsOfDeletedOrders();
        $rows[]   = self::row( 'orphan_rows', __( 'Booking rows of deleted orders', 'sales-igniter-rentals-bookings-lite' ), (string) $orphans, $orphans ? self::WARN : self::OK );
        $reversed = self::rowsEndingBeforeStart();
        $rows[]   = self::row( 'reversed_rows', __( 'Booking rows ending before they start', 'sales-igniter-rentals-bookings-lite' ), (string) $reversed, $reversed ? self::WARN : self::OK );
        $clashes  = self::clashedOrders();
        $rows[]   = self::row( 'clashes', __( 'Orders flagged as double bookings (90 days)', 'sales-igniter-rentals-bookings-lite' ), $clashes ? implode( ', ', $clashes ) : '0', $clashes ? self::WARN : self::OK );
        return $rows;
    }

    /** The double opt-in that deletes everything (the owner's answer to review Q8). */
    private static function dataRemovalRow() {
        $warning = DataRemoval::warning();
        return self::row( 'data_removal', __( 'Delete rental data on uninstall', 'sales-igniter-rentals-bookings-lite' ), $warning ? $warning : __( 'off: deleting the plugin keeps the data', 'sales-igniter-rentals-bookings-lite' ), $warning ? self::WARN : self::OK );
    }

    /* ------------------------------------------------------------- screens */

    public function wc_status() {
        $rows = self::report();
        ?>
        <table class="wc_status_table widefat" cellspacing="0" id="status-sibooking">
            <thead>
                <tr><th colspan="3" data-export-label="Rentals"><h2><?php esc_html_e( 'Rentals', 'sales-igniter-rentals-bookings-lite' ); ?></h2></th></tr>
            </thead>
            <tbody>
            <?php foreach ( $rows as $row ) : ?>
                <tr>
                    <td data-export-label="<?php echo esc_attr( $row['key'] ); ?>"><?php echo esc_html( $row['label'] ); ?>:</td>
                    <td class="help">&nbsp;</td>
                    <td>
                        <?php if ( self::ERROR === ( $row['status'] ?? '' ) ) : ?>
                            <mark class="error"><span class="dashicons dashicons-warning"></span> <?php echo esc_html( $row['value'] ); ?></mark>
                        <?php elseif ( self::WARN === ( $row['status'] ?? '' ) ) : ?>
                            <mark class="error" style="color:#996800"><span class="dashicons dashicons-info"></span> <?php echo esc_html( $row['value'] ); ?></mark>
                        <?php else : ?>
                            <?php echo esc_html( $row['value'] ); ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /** @param array $info */
    public function site_health_info( $info ) {
        $fields = [];
        foreach ( self::report() as $row ) {
            $fields[ $row['key'] ] = [
                'label' => $row['label'],
                'value' => ( self::OK === $row['status'] ? '' : ( self::ERROR === $row['status'] ? '[!] ' : '[?] ' ) ) . $row['value'],
            ];
        }
        $info['sibooking'] = [
            'label'  => __( 'Rentals', 'sales-igniter-rentals-bookings-lite' ),
            'fields' => $fields,
        ];
        return $info;
    }

    /** @param array $tests */
    public function site_health_tests( $tests ) {
        $tests['direct']['sibooking_reminder_jobs'] = [ 'label' => __( 'Rental reminder jobs are scheduled', 'sales-igniter-rentals-bookings-lite' ), 'test' => [ $this, 'test_jobs' ] ];
        $tests['direct']['sibooking_tables']        = [ 'label' => __( 'Rental tables are up to date', 'sales-igniter-rentals-bookings-lite' ), 'test' => [ $this, 'test_tables' ] ];
        $tests['direct']['sibooking_init']          = [ 'label' => __( 'Every rental feature started', 'sales-igniter-rentals-bookings-lite' ), 'test' => [ $this, 'test_init' ] ];
        return $tests;
    }

    public function test_jobs() {
        $missing = Scheduler::missing();
        return self::result( 'sibooking_reminder_jobs', $missing ? 'critical' : 'good',
            $missing ? __( 'Some rental reminder jobs are not scheduled', 'sales-igniter-rentals-bookings-lite' ) : __( 'Rental reminder jobs are scheduled', 'sales-igniter-rentals-bookings-lite' ),
            $missing
                ? sprintf( /* translators: %s: job names */ __( 'Missing: %s. Pickup and return reminders are not sent until they are. They are scheduled again automatically on the next admin page load; if this stays, check that WP-Cron and Action Scheduler run.', 'sales-igniter-rentals-bookings-lite' ), implode( ', ', $missing ) )
                : __( 'The hourly reminder sweep and the daily reminder jobs are scheduled.', 'sales-igniter-rentals-bookings-lite' )
        );
    }

    public function test_tables() {
        $problems = [];
        /**
         * The plugins whose tables go through Model\Schema (a plugin built on this one
         * adds its own slug), checked here for a failed upgrade.
         *
         * @since 1.0.9
         *
         * @param string[] $plugins
         */
        $plugins = (array) apply_filters( 'sibooking_schema_plugins', [ 'lite' ] );
        foreach ( array_unique( array_filter( $plugins, 'is_string' ) ) as $plugin ) {
            $failed = Schema::failure( $plugin );
            if ( $failed ) {
                $problems[] = $plugin . ': ' . implode( ', ', (array) $failed['missing'] );
            }
        }
        foreach ( Migrations::steps() as $plugin => $steps ) {
            foreach ( Migrations::state( $plugin )['failed'] as $id => $f ) {
                $problems[] = $plugin . ' ' . $id . ': ' . ( $f['error'] ?? '' );
            }
        }
        foreach ( [ 'sibooking_bookings' ] as $table ) {
            if ( null === self::rows( $table ) ) {
                $problems[] = $table;
            }
        }
        return self::result( 'sibooking_tables', $problems ? 'critical' : 'good',
            $problems ? __( 'The rental tables could not be upgraded', 'sales-igniter-rentals-bookings-lite' ) : __( 'Rental tables are up to date', 'sales-igniter-rentals-bookings-lite' ),
            $problems
                ? sprintf( /* translators: %s: what failed */ __( 'Problem: %s. Bookings keep working; the upgrade is retried every hour. WooCommerce > Status > Logs, source "sibooking", has the database error.', 'sales-igniter-rentals-bookings-lite' ), implode( '; ', $problems ) )
                : __( 'Every rental table, column and index is in place, and no upgrade step has failed.', 'sales-igniter-rentals-bookings-lite' )
        );
    }

    public function test_init() {
        $failures = self::initFailures();
        return self::result( 'sibooking_init', $failures ? 'critical' : 'good',
            $failures ? __( 'Part of the rentals plugin failed to start', 'sales-igniter-rentals-bookings-lite' ) : __( 'Every rental feature started', 'sales-igniter-rentals-bookings-lite' ),
            $failures
                ? sprintf( /* translators: %s: the failures */ __( 'In the last 24 hours: %s. That part is switched off until the cause is fixed; the log (source "sibooking") has the details.', 'sales-igniter-rentals-bookings-lite' ), implode( ' | ', $failures ) )
                : __( 'No rental feature failed to start in the last 24 hours.', 'sales-igniter-rentals-bookings-lite' )
        );
    }

    private static function result( $test, $status, $label, $description ) {
        return [
            'label'       => $label,
            'status'      => $status,
            'badge'       => [ 'label' => __( 'Rentals', 'sales-igniter-rentals-bookings-lite' ), 'color' => 'critical' === $status ? 'red' : 'blue' ],
            'description' => '<p>' . esc_html( $description ) . '</p>',
            'actions'     => '',
            'test'        => $test,
        ];
    }

    /* -------------------------------------------------------------- facts */

    /** @return string e.g. "Secure Custom Fields 6.4.1" */
    public static function customFields() {
        if ( ! class_exists( 'ACF' ) ) {
            return __( 'none', 'sales-igniter-rentals-bookings-lite' );
        }
        $version = function_exists( 'acf_get_setting' ) ? (string) acf_get_setting( 'version' ) : '';
        $file    = wp_normalize_path( ( new \ReflectionClass( 'ACF' ) )->getFileName() );
        if ( false !== strpos( $file, 'secure-custom-fields' ) ) {
            $name = 'Secure Custom Fields';
        } elseif ( defined( 'ACF_PRO' ) && ACF_PRO ) {
            $name = 'ACF Pro';
        } else {
            $name = 'ACF';
        }
        return trim( $name . ' ' . $version );
    }

    /** @return int|null rows, or null when the table is missing */
    public static function rows( $table ) {
        global $wpdb;
        $name = $wpdb->prefix . $table;
        // Diagnostics for WooCommerce > Status: read-only and prepared, run only when that screen is opened; not cached, so it shows the live state.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- diagnostics, run when the status screen is opened
        if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) ) {
            return null;
        }
        return (int) \Sibooking\Model\DbRead::checked( 'Diagnostics::rows', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $name ) ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery
    }

    private static function when( $timestamp ) {
        return $timestamp > 0 ? wp_date( 'Y-m-d H:i', $timestamp ) : __( 'NOT SCHEDULED', 'sales-igniter-rentals-bookings-lite' );
    }

    private static function lastSweep() {
        if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
            return __( 'unknown (no Action Scheduler)', 'sales-igniter-rentals-bookings-lite' );
        }
        $done = as_get_scheduled_actions( [ 'hook' => Reminders::HOOK_SWEEP, 'group' => Reminders::GROUP, 'status' => \ActionScheduler_Store::STATUS_COMPLETE, 'per_page' => 1, 'orderby' => 'date', 'order' => 'DESC' ], 'objects' );
        $last = $done ? reset( $done ) : null;
        if ( ! $last ) {
            return __( 'never', 'sales-igniter-rentals-bookings-lite' );
        }
        $date = $last->get_schedule() && method_exists( $last->get_schedule(), 'get_date' ) ? $last->get_schedule()->get_date() : null;
        return $date ? wp_date( 'Y-m-d H:i', $date->getTimestamp() ) : __( 'done', 'sales-igniter-rentals-bookings-lite' );
    }

    public static function hpos() {
        return class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
    }

    private static function blockCheckout() {
        $page = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'checkout' ) : 0;
        return $page > 0 && has_block( 'woocommerce/checkout', $page );
    }

    /** @return string[] "Class: error (date)" for init failures raised in the last 24 hours */
    public static function initFailures() {
        $out = [];
        foreach ( AdminAlerts::all() as $key => $a ) {
            if ( 0 === strpos( (string) $key, 'init-' ) && (int) $a['last'] > time() - DAY_IN_SECONDS ) {
                $out[] = $a['message'] . ' (' . wp_date( 'Y-m-d H:i', (int) $a['last'] ) . ')';
            }
        }
        return $out;
    }

    /**
     * Order lines with rental dates, on an order that holds its rental (pending, on hold,
     * processing, completed), whose rental has not been over for more than LOOKBACK_DAYS,
     * and that have no booking row: units the shop can sell twice.
     *
     * @return string[] order numbers, one per line found (at most 200 looked at)
     */
    public static function linesWithoutBooking() {
        return array_column( self::missingLines(), 'number' );
    }

    /**
     * The orders linesWithoutBooking() found, newest first (their rentals are the ones still to
     * come): what "Repair missing bookings" books.
     *
     * @return int[] order ids
     */
    public static function ordersWithoutBooking() {
        return array_values( array_unique( array_map( 'intval', array_column( self::missingLines(), 'order' ) ) ) );
    }

    /**
     * The lines behind linesWithoutBooking(). A line with a row in any state has one: a booking
     * released from Rentals > Bookings is released on purpose. Each line found must need a row
     * (Order::lineNeedsBooking(): not a kit's container, still a rental, not a purchase line, not
     * dates its customer already holds through another order's booking).
     *
     * @return array[] [ 'item' => line id, 'order' => order id, 'number' => order number ]
     */
    private static function missingLines() {
        global $wpdb;
        $since    = gmdate( 'Y-m-d', strtotime( \Sibooking\Model\Clock::todayString() . ' -' . self::LOOKBACK_DAYS . ' days' ) );
        $items    = $wpdb->prefix . 'woocommerce_order_items';
        $meta     = $wpdb->prefix . 'woocommerce_order_itemmeta';
        $bookings = $wpdb->prefix . 'sibooking_bookings';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- diagnostics, bounded, run when the status screen is opened
        if ( self::hpos() ) {
            // Diagnostics for WooCommerce > Status: read-only and prepared, run only when that screen is opened; not cached, so it shows the live state.
            $rows = \Sibooking\Model\DbRead::checked( 'Diagnostics::linesWithoutBooking #1', $wpdb->get_results( $wpdb->prepare(
                'SELECT oi.order_item_id AS item, oi.order_id AS o, pm.meta_value AS pid FROM %i oi
                   JOIN %i mt ON mt.order_item_id = oi.order_item_id AND mt.meta_key = %s AND mt.meta_value >= %s
                   JOIN %i pm ON pm.order_item_id = oi.order_item_id AND pm.meta_key = %s
                   JOIN %i o ON o.id = oi.order_id AND o.status IN ( %s, %s, %s, %s )
                   LEFT JOIN %i b ON b.order_id = oi.order_id AND ( b.item_id = oi.order_item_id OR b.item_id = 0 OR b.item_id IS NULL )
                  WHERE oi.order_item_type = %s AND b.booking_id IS NULL
                  ORDER BY oi.order_id DESC
                  LIMIT 200',
                $items, $meta, 'sibooking-to', $since, $meta, '_product_id', $wpdb->prefix . 'wc_orders', 'wc-pending', 'wc-on-hold', 'wc-processing', 'wc-completed', $bookings, 'line_item'
            ) ) );
        } else {
            $rows = \Sibooking\Model\DbRead::checked( 'Diagnostics::linesWithoutBooking #2', $wpdb->get_results( $wpdb->prepare(
                'SELECT oi.order_item_id AS item, oi.order_id AS o, pm.meta_value AS pid FROM %i oi
                   JOIN %i mt ON mt.order_item_id = oi.order_item_id AND mt.meta_key = %s AND mt.meta_value >= %s
                   JOIN %i pm ON pm.order_item_id = oi.order_item_id AND pm.meta_key = %s
                   JOIN %i o ON o.ID = oi.order_id AND o.post_status IN ( %s, %s, %s, %s )
                   LEFT JOIN %i b ON b.order_id = oi.order_id AND ( b.item_id = oi.order_item_id OR b.item_id = 0 OR b.item_id IS NULL )
                  WHERE oi.order_item_type = %s AND b.booking_id IS NULL
                  ORDER BY oi.order_id DESC
                  LIMIT 200',
                $items, $meta, 'sibooking-to', $since, $meta, '_product_id', $wpdb->posts, 'wc-pending', 'wc-on-hold', 'wc-processing', 'wc-completed', $bookings, 'line_item'
            ) ) );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery
        $out = [];
        foreach ( (array) $rows as $row ) {
            $product = wc_get_product( (int) $row->pid );
            // a deleted product cannot be sold twice; a kit's container (composite, bundle:
            // Model\KitTypes) books its children, not itself; a product that stopped being a rental books nothing
            if ( ! $product || \Sibooking\Model\KitTypes::isContainer( $product ) || ! sibooking_is_booking( $product ) ) {
                continue;
            }
            if ( wc_get_order_item_meta( (int) $row->item, '_sibooking-isbookingpurchase', true ) ) {
                continue;
            }
            $order = wc_get_order( (int) $row->o );
            $item  = $order ? $order->get_item( (int) $row->item ) : null;
            // the rules the heal on save follows too (dates the customer already holds, add-ons' answers)
            if ( $order && ! Order::lineNeedsBooking( $item, $order ) ) {
                continue;
            }
            $out[] = [ 'item' => (int) $row->item, 'order' => (int) $row->o, 'number' => $order ? (string) $order->get_order_number() : (string) $row->o ];
        }
        return $out;
    }

    /* ------------------------------------------------- repair missing rows */

    /**
     * Rentals > Bookings: when lines without a booking row are found (missingLines(), kept
     * MISSING_TTL seconds), an error notice with their count and a "Repair missing bookings"
     * button; after a repair, what it did.
     */
    public function missing_bookings_notice() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || ! preg_match( '/_page_sibooking-bookings$/', (string) $screen->id ) ) {
            return;
        }
        if ( ! current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::OPERATE ) ) ) {
            return;
        }
        $key  = self::REPAIR_NOTICE . get_current_user_id();
        $done = get_transient( $key );
        if ( is_array( $done ) ) {
            delete_transient( $key );
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( self::repairMessage( (int) ( $done['lines'] ?? 0 ), (int) ( $done['orders'] ?? 0 ) ) ) . '</p></div>';
        }
        $lines = self::cachedMissingLines();
        if ( ! $lines ) {
            return;
        }
        $orders  = array_values( array_unique( array_column( $lines, 'number' ) ) );
        $more    = count( array_unique( array_column( $lines, 'order' ) ) ) > self::REPAIR_BATCH;
        $message = sprintf(
            /* translators: 1: number of order lines, 2: order numbers */
            _n( '%1$d rental order line has no booking, so its units can be sold twice (orders %2$s).', '%1$d rental order lines have no booking, so their units can be sold twice (orders %2$s).', count( $lines ), 'sales-igniter-rentals-bookings-lite' ),
            count( $lines ),
            implode( ', ', array_slice( $orders, 0, 10 ) ) . ( count( $orders ) > 10 ? ', …' : '' )
        );
        $button = $more
            /* translators: %d: how many orders one click books */
            ? sprintf( __( 'Repair missing bookings (the next %d orders)', 'sales-igniter-rentals-bookings-lite' ), self::REPAIR_BATCH )
            : __( 'Repair missing bookings', 'sales-igniter-rentals-bookings-lite' );
        ?>
        <div class="notice notice-error sib-repair-notice">
            <p><?php echo esc_html( $message ); ?> <?php esc_html_e( 'Repairing adds a booking for each line, with its order\'s dates; a booking that lands over the stock is flagged on its order.', 'sales-igniter-rentals-bookings-lite' ); ?></p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr( self::REPAIR_ACTION ); ?>">
                <?php wp_nonce_field( self::REPAIR_ACTION ); ?>
                <p><button type="submit" class="button button-primary"><?php echo esc_html( $button ); ?></button></p>
            </form>
        </div>
        <?php
    }

    /**
     * admin-post: book the missing lines of up to REPAIR_BATCH orders (Order::heal(), the pools'
     * locks, each line checked again), then back to Rentals > Bookings with the result. Nonce, then
     * the operate capability.
     */
    public function repair_missing_bookings() {
        check_admin_referer( self::REPAIR_ACTION );
        if ( ! current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::OPERATE ) ) ) {
            wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'sales-igniter-rentals-bookings-lite' ), 403 );
        }
        $result = self::repairBatch();
        set_transient( self::REPAIR_NOTICE . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS );
        wp_safe_redirect( admin_url( 'admin.php?page=sibooking-bookings' ) );
        exit;
    }

    /**
     * Book the missing lines of the newest REPAIR_BATCH orders found. Bounded, so a store with
     * thousands of such orders repairs them click by click without a timeout.
     *
     * @return array{lines:int, orders:int} rows written, orders touched
     */
    public static function repairBatch() {
        $lines  = 0;
        $orders = 0;
        $heal   = new Order();
        foreach ( array_slice( self::ordersWithoutBooking(), 0, self::REPAIR_BATCH ) as $orderId ) {
            $order = wc_get_order( $orderId );
            if ( ! $order instanceof \WC_Order ) {
                continue;
            }
            $written = $heal->heal( $order );
            if ( $written > 0 ) {
                $lines += $written;
                $orders++;
            }
        }
        delete_transient( self::MISSING_CACHE );
        Log::info( 'Repair missing bookings', [ 'lines' => $lines, 'orders' => $orders, 'user' => get_current_user_id() ] );
        return [ 'lines' => $lines, 'orders' => $orders ];
    }

    /** The result of a repair, for the notice. */
    public static function repairMessage( $lines, $orders ) {
        if ( $lines <= 0 ) {
            return __( 'No booking was added: the lines found have a booking now, or no longer need one.', 'sales-igniter-rentals-bookings-lite' );
        }
        /* translators: 1: number of bookings, 2: number of orders */
        return sprintf( _n( '%1$d booking added on %2$d order. Each order has a note naming its lines.', '%1$d bookings added on %2$d orders. Each order has a note naming its lines.', $lines, 'sales-igniter-rentals-bookings-lite' ), $lines, $orders );
    }

    /** missingLines(), kept MISSING_TTL seconds for the Bookings screen. */
    private static function cachedMissingLines() {
        $lines = get_transient( self::MISSING_CACHE );
        if ( ! is_array( $lines ) ) {
            $lines = self::missingLines();
            set_transient( self::MISSING_CACHE, $lines, self::MISSING_TTL );
        }
        return $lines;
    }

    /** @return int live booking rows whose order no longer exists */
    public static function rowsOfDeletedOrders() {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- diagnostics
        if ( self::hpos() ) {
            // Diagnostics for WooCommerce > Status: read-only and prepared, run only when that screen is opened; not cached, so it shows the live state.
            return (int) \Sibooking\Model\DbRead::checked( 'Diagnostics::rowsOfDeletedOrders #1', $wpdb->get_var( $wpdb->prepare(
                'SELECT COUNT(*) FROM %i b LEFT JOIN %i o ON o.id = b.order_id WHERE b.order_id > 0 AND b.is_booked = 1 AND b.delete_status = 0 AND o.id IS NULL',
                $wpdb->prefix . 'sibooking_bookings', $wpdb->prefix . 'wc_orders'
            ) ) );
        }
        return (int) \Sibooking\Model\DbRead::checked( 'Diagnostics::rowsOfDeletedOrders #2', $wpdb->get_var( $wpdb->prepare(
            'SELECT COUNT(*) FROM %i b LEFT JOIN %i o ON o.ID = b.order_id WHERE b.order_id > 0 AND b.is_booked = 1 AND b.delete_status = 0 AND o.ID IS NULL',
            $wpdb->prefix . 'sibooking_bookings', $wpdb->posts
        ) ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery
    }

    /** @return int live booking rows whose end is before their start */
    public static function rowsEndingBeforeStart() {
        global $wpdb;
        // Diagnostics for WooCommerce > Status: read-only and prepared, run only when that screen is opened; not cached, so it shows the live state.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- diagnostics
        return (int) \Sibooking\Model\DbRead::checked( 'Diagnostics::rowsEndingBeforeStart', $wpdb->get_var( $wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE delete_status = 0 AND is_booked = 1 AND end_datetime < start_datetime',
            $wpdb->prefix . 'sibooking_bookings'
        ) ) );
    }

    /** @return string[] order numbers of orders the post-write check flagged in the last 90 days */
    public static function clashedOrders() {
        $ids = wc_get_orders( [
            'limit'        => 20,
            'return'       => 'ids',
            'status'       => array_keys( wc_get_order_statuses() ),
            // At most 20 orders, and only when WooCommerce > Status is opened.
            'meta_key'     => Order::CLASH_META, // phpcs:ignore WordPress.DB.SlowDBQuery -- 20 at most, only on the status screen
            'meta_compare' => 'EXISTS',
            'date_created' => '>' . ( time() - 90 * DAY_IN_SECONDS ),
        ] );
        $out = [];
        foreach ( (array) $ids as $id ) {
            $order = wc_get_order( $id );
            $label = $order ? (string) $order->get_order_number() : (string) $id;
            // staff overbooked it with the editor's "Overbook" (Model\Overbooking): not a race
            if ( $order && ! \Sibooking\Model\Overbooking::holds( $order->get_meta( Order::CLASH_META ) ) ) {
                /* translators: %s: order number */
                $label = sprintf( __( '%s (overbooked on purpose)', 'sales-igniter-rentals-bookings-lite' ), $label );
            }
            $out[] = $label;
        }
        return $out;
    }
}
