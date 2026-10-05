<?php

namespace Sibooking\Includes;

use Sibooking\ActivateDeactivate;
use Sibooking\Model\Bookings;
use Sibooking\Model\Log;
use Sibooking\Model\Migrations;

/**
 * The base plugin's steps for the migration runner (Model\Migrations).
 *
 * THE VARIATION OF EVERY BOOKING ROW (review finding DATA-03).
 *
 * Rows have always been written with `product_id` = the product, which for a variation
 * is its parent; nothing recorded which variation a row was for, so a variation's pool
 * of stock could not be told from its siblings'. Schema 2 adds `variation_id` (0 for
 * a simple product) and the order writes it from now on. This step fills it in for the
 * rows written before, from the order line's own `_variation_id`:
 *
 * - additive only: `product_id` is never rewritten, so nothing a report, an add-on or a
 *   rollback reads changes, and a wrong value could only ever narrow a variation's pool
 *   -- the review's "a wrong backfill loses bookings" cannot happen;
 * - its first pass is a dry run that only counts what it will change, recorded in
 *   `sibooking_variation_backfill_report` and the log before any row is touched;
 * - batched by booking id with a cursor, so a large table is done over several runs;
 * - idempotent: a row is only updated while its `variation_id` is still 0.
 */
class Upgrades {

    const PLUGIN = 'lite';

    const STEP_VARIATION = '2026-09-27-01-bookings-variation-id';

    const CURSOR = 'sibooking_variation_backfill_cursor';

    const REPORT = 'sibooking_variation_backfill_report';

    const BATCH = 500;

    public function init() {
        add_action( 'sibooking_register_migrations', [ __CLASS__, 'register' ] );
    }

    const STEP_KIT_PAGES = '2026-10-01-01-kit-pages-plain-text';

    public static function register() {
        Migrations::register(
            self::PLUGIN,
            self::STEP_VARIATION,
            [ __CLASS__, 'backfill_variation_ids' ],
            'Bookings: the variation of each row written before 1.0.9, from its order line'
        );
        Migrations::register(
            self::PLUGIN,
            self::STEP_KIT_PAGES,
            [ __CLASS__, 'neutralise_kit_pages' ],
            'Rental themes: pattern pages stored before 1.0.13 renamed to plain text (no .html in the uploads folder)'
        );
    }

    /**
     * The .html patterns of kits installed before 1.0.13 sit in the public uploads folder, where a
     * web server serves them as pages (SEC-09). Kit::file() reads either name, so renaming them
     * changes nothing else.
     *
     * @return bool
     */
    public static function neutralise_kit_pages() {
        $up  = wp_upload_dir( null, false );
        $dir = trailingslashit( $up['basedir'] ) . \Sibooking\Model\Kits\Library::DIR;
        if ( is_dir( $dir ) ) {
            \Sibooking\Model\Kits\Library::neutralise_pages( $dir );
        }
        return true;
    }

    /**
     * What the backfill will change, without changing it.
     *
     * @return array{rows: int, products: int}
     */
    public static function variation_backfill_plan() {
        global $wpdb;
        // One-time upgrade of the plugin's own bookings table, which no WordPress API reads; prepared; nothing to cache.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a one-time migration report
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT COUNT(*) AS n, COUNT(DISTINCT b.product_id) AS p FROM %i b
               JOIN %i im ON im.order_item_id = b.item_id AND im.meta_key = %s
              WHERE b.item_id > 0 AND b.variation_id = 0 AND CAST( im.meta_value AS UNSIGNED ) > 0',
            $wpdb->prefix . 'sibooking_bookings', $wpdb->prefix . 'woocommerce_order_itemmeta', '_variation_id'
        ) );
        return [ 'rows' => $row ? (int) $row->n : 0, 'products' => $row ? (int) $row->p : 0 ];
    }

    /**
     * One batch. true when every row has been looked at, false while there are more.
     *
     * @return bool|\WP_Error
     */
    public static function backfill_variation_ids() {
        global $wpdb;
        if ( ! Bookings::hasVariationColumn() ) {
            ActivateDeactivate::maybe_upgrade_tables( true );
            Bookings::resetColumns();
            if ( ! Bookings::hasVariationColumn() ) {
                return new \WP_Error( 'sibooking_variation_column', 'The variation_id column could not be added to the bookings table.' );
            }
        }

        $report = get_option( self::REPORT );
        if ( ! is_array( $report ) || ! empty( $report['finished_at'] ) ) {
            // the dry run: count, record, and only then write
            $plan   = self::variation_backfill_plan();
            $report = [ 'planned_rows' => $plan['rows'], 'products' => $plan['products'], 'updated' => 0, 'started_at' => gmdate( 'Y-m-d H:i:s' ), 'finished_at' => '' ];
            update_option( self::REPORT, $report, false );
            delete_option( self::CURSOR );
            Log::info( 'Bookings: variation backfill planned', [ 'rows' => $plan['rows'], 'products' => $plan['products'] ] );
            if ( 0 === $plan['rows'] ) {
                $report['finished_at'] = gmdate( 'Y-m-d H:i:s' );
                update_option( self::REPORT, $report, false );
                return true;
            }
            return false;
        }

        $after = (int) get_option( self::CURSOR, 0 );
        // One-time upgrade of the plugin's own bookings table, which no WordPress API reads; prepared; nothing to cache.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery -- a one-time migration of the plugin's own table
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            'SELECT b.booking_id AS id, CAST( im.meta_value AS UNSIGNED ) AS v FROM %i b
               JOIN %i im ON im.order_item_id = b.item_id AND im.meta_key = %s
              WHERE b.booking_id > %d AND b.item_id > 0 AND b.variation_id = 0
              ORDER BY b.booking_id ASC LIMIT %d',
            $wpdb->prefix . 'sibooking_bookings', $wpdb->prefix . 'woocommerce_order_itemmeta', '_variation_id', $after, self::BATCH
        ) );
        $byVariation = [];
        $last        = $after;
        foreach ( $rows as $row ) {
            $last = max( $last, (int) $row->id );
            if ( (int) $row->v > 0 ) {
                $byVariation[ (int) $row->v ][] = (int) $row->id;
            }
        }
        foreach ( $byVariation as $variation => $ids ) {
            $changed = $wpdb->query( $wpdb->prepare(
                'UPDATE %i SET variation_id = %d WHERE variation_id = 0 AND booking_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
                array_merge( [ $wpdb->prefix . 'sibooking_bookings', $variation ], $ids )
            ) );
            if ( false === $changed ) {
                return new \WP_Error( 'sibooking_variation_update', $wpdb->last_error );
            }
            $report['updated'] = (int) $report['updated'] + (int) $changed;
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery
        if ( $byVariation ) {
            \Sibooking\Model\ResponseCache::bump( 'inventory' );
        }

        if ( count( $rows ) < self::BATCH ) {
            $report['finished_at'] = gmdate( 'Y-m-d H:i:s' );
            update_option( self::REPORT, $report, false );
            delete_option( self::CURSOR );
            Log::info( 'Bookings: variation backfill done', [ 'rows' => $report['updated'], 'planned' => $report['planned_rows'] ] );
            return true;
        }
        update_option( self::CURSOR, $last, false );
        update_option( self::REPORT, $report, false );
        return false;
    }
}
