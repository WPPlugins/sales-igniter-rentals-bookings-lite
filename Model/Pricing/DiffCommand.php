<?php

namespace Sibooking\Model\Pricing;

use Sibooking\Api;
use Sibooking\Model\Clock;
use Sibooking\Model\PriceCalculation;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * `wp sibooking-pricing diff`: what unified pricing changes in this store. Prices sample rentals
 * of every rentable product twice, with the legacy pricing code and with the engine, whatever the
 * store setting says, and lists both. Read-only: nothing is saved, no setting is changed.
 *
 *   wp sibooking-pricing diff [--product=<id>] [--from=<Y-m-d>] [--limit=<n>] [--changed]
 *                             [--format=<table|csv|json|yaml>]
 *
 * Samples start on --from (default: next Monday): date rentals of 1, 2, 3, 7, 14 and 30 days;
 * rentals with a time of day of 2 and 5 hours, a day, a day and 3 hours, and 3 days, from 10:00.
 * Quantity 1, no party, no location: the line PriceCalculation::linePrice() prices.
 */
class DiffCommand {

    const DAYS  = [ 1, 2, 3, 7, 14, 30 ];
    const TIMED = [ '2h' => 120, '5h' => 300, '1d' => 1440, '1d 3h' => 1620, '3d' => 4320 ];

    /** @var bool|null the engine choice compare() forces, null when nothing is forced */
    private static $force = null;
    private static $hooked = false;

    public function init() {
        if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
            add_action( 'plugins_loaded', [ __CLASS__, 'register' ], 20 );
        }
    }

    /** Add `wp sibooking-pricing` unless another plugin has added it. */
    public static function register() {
        $root = \WP_CLI::get_root_command();
        if ( is_object( $root ) && method_exists( $root, 'get_subcommands' ) && array_key_exists( 'sibooking-pricing', (array) $root->get_subcommands() ) ) {
            return;
        }
        \WP_CLI::add_command( 'sibooking-pricing', __CLASS__ );
    }

    /**
     * Compare legacy and unified prices over sample rentals of every rentable product.
     *
     * ## OPTIONS
     *
     * [--product=<id>]
     * : Only this product.
     *
     * [--from=<date>]
     * : First day of the samples (Y-m-d). Default: next Monday.
     *
     * [--limit=<n>]
     * : At most this many products.
     * ---
     * default: 200
     * ---
     *
     * [--changed]
     * : List only the samples whose price changes.
     *
     * [--format=<format>]
     * : table, csv, json or yaml.
     * ---
     * default: table
     * ---
     *
     * @when after_wp_load
     */
    public function diff( $args, $assoc ) {
        $from = isset( $assoc['from'] ) ? (string) $assoc['from'] : self::nextMonday();
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
            \WP_CLI::error( '--from must be a date, Y-m-d.' );
        }
        $ids = isset( $assoc['product'] ) ? [ (int) $assoc['product'] ] : self::productIds( max( 1, (int) ( $assoc['limit'] ?? 200 ) ) );
        $rows    = [];
        $changed = 0;
        $up      = 0;
        $total   = 0;
        foreach ( $ids as $id ) {
            foreach ( self::rows( $id, $from ) as $row ) {
                $total++;
                if ( $row['change'] !== '' ) {
                    $changed++;
                    $up += is_numeric( $row['change'] ) && (float) $row['change'] > 0 ? 1 : 0;
                } elseif ( ! empty( $assoc['changed'] ) ) {
                    continue;
                }
                $rows[] = $row;
            }
        }
        \WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, [ 'product', 'name', 'rental', 'legacy', 'unified', 'change' ] );
        \WP_CLI::log( sprintf( '%d products, %d samples, %d changed (%d up, %d down or unpriceable). Store setting: %s.', count( $ids ), $total, $changed, $up, $changed - $up, Unified::legacy() ? 'legacy pricing (deprecated)' : 'unified pricing' ) );
    }

    /**
     * One product's samples, both ways: {product, name, rental, legacy, unified, change}; change is
     * the difference (unified - legacy), '' when equal, or 'error' when only one prices it.
     *
     * @param int    $productId
     * @param string $from Y-m-d
     * @return array[]
     */
    public static function rows( $productId, $from ) {
        $product = function_exists( 'wc_get_product' ) ? wc_get_product( $productId ) : null;
        $name    = $product ? $product->get_name() : '';
        $subject = Api::pricingSubject( $productId );
        $rows    = [];
        foreach ( self::windows( Api::rentalTypeUsesTime( Api::rentalType( $subject ) ), $from ) as $w ) {
            $p      = self::compare( $subject, $w[1], $w[2] );
            $rows[] = [
                'product' => (int) $productId,
                'name'    => $name,
                'rental'  => $w[0],
                'legacy'  => $p['legacy'],
                'unified' => $p['unified'],
                'change'  => self::change( $p['legacy'], $p['unified'] ),
            ];
        }
        return $rows;
    }

    /**
     * The sample rentals: [label, start, end] as the date pickers send them.
     *
     * @param bool   $usesTime the product's rental type asks for a time of day
     * @param string $from     Y-m-d
     * @return array[]
     */
    public static function windows( $usesTime, $from ) {
        $start = new \DateTimeImmutable( $from . ' 00:00:00', new \DateTimeZone( 'UTC' ) );
        $out   = [];
        if ( $usesTime ) {
            $at = $start->setTime( 10, 0 );
            foreach ( self::TIMED as $label => $minutes ) {
                $out[] = [ $label . ' from ' . $at->format( 'D Y-m-d H:i' ), $at->format( 'Y-m-d H:i:s' ), $at->modify( '+' . $minutes . ' minutes' )->format( 'Y-m-d H:i:s' ) ];
            }
            return $out;
        }
        foreach ( self::DAYS as $days ) {
            $out[] = [ $days . ( 1 === $days ? ' day' : ' days' ) . ' from ' . $start->format( 'D Y-m-d' ), $start->format( 'Y-m-d' ), $start->modify( '+' . $days . ' days' )->format( 'Y-m-d 00:00:00' ) ];
        }
        return $out;
    }

    /**
     * The unit price of one rental with the legacy code and with the engine; a price that cannot be
     * worked out is 'error: <message>'.
     *
     * @return array{legacy: float|string, unified: float|string}
     */
    public static function compare( $productId, $start, $end ) {
        if ( ! self::$hooked ) {
            add_filter( 'sibooking_unified_pricing', static function ( $on ) {
                return null === self::$force ? $on : self::$force;
            }, PHP_INT_MAX );
            self::$hooked = true;
        }
        $out = [];
        foreach ( [ 'legacy' => false, 'unified' => true ] as $key => $engine ) {
            self::$force = $engine;
            try {
                $line        = ( new PriceCalculation() )->linePrice( $productId, $start, $end, 1, [], [ 'source' => 'pricing_diff' ] );
                $out[ $key ] = round( (float) ( $line['total'] ?? 0 ), 4 );
            } catch ( \Throwable $e ) {
                $out[ $key ] = 'error: ' . $e->getMessage();
            } finally {
                self::$force = null;
            }
        }
        return $out;
    }

    /** @return string '' equal, a signed difference, or 'error' when only one side prices it */
    public static function change( $legacy, $unified ) {
        if ( is_string( $legacy ) || is_string( $unified ) ) {
            return is_string( $legacy ) && is_string( $unified ) ? '' : 'error';
        }
        $d = round( $unified - $legacy, 2 );
        return abs( $d ) < 0.005 ? '' : ( $d > 0 ? '+' : '' ) . number_format( $d, 2, '.', '' );
    }

    /** @return int[] published rentable products, oldest first (composites and bundles have no own price) */
    private static function productIds( $limit ) {
        $ids = wc_get_products( [ 'status' => 'publish', 'limit' => -1, 'return' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ] );
        $out = [];
        foreach ( $ids as $id ) {
            $p = wc_get_product( $id );
            if ( ! $p || in_array( $p->get_type(), [ 'grouped', 'external' ], true ) || \Sibooking\Model\KitTypes::isContainer( $p ) || ! sibooking_is_booking( $p ) ) {
                continue;
            }
            $out[] = (int) $id;
            if ( count( $out ) >= $limit ) {
                break;
            }
        }
        return $out;
    }

    private static function nextMonday() {
        return ( new \DateTimeImmutable( Clock::todayString( Clock::PRICING ) ) )->modify( 'next monday' )->format( 'Y-m-d' );
    }
}
