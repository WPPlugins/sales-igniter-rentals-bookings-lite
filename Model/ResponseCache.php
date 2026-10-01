<?php

namespace Sibooking\Model;

/**
 * A short-lived cache for the public shopper calls (review finding SEC-05, Kevin's
 * answer to §7 Q10): the same question -- a product's availability, the price of a
 * rental, the map for an area -- answered from storage while nothing it depends on has
 * changed.
 *
 * Keyed by the call's own parameters plus a generation counter per kind of data:
 * 'inventory' goes up whenever a booking row is written, updated or released, a product
 * is saved or the rental settings are saved; 'pricing' when a product or the settings
 * are saved. A change therefore never waits for the TTL to show.
 *
 * Only for answers that are the same for every visitor. An add-on that makes them
 * depend on something else (a location in scope, say) adds that to the key through
 * `sibooking_cache_vary`, or turns caching off with `sibooking_cache_public_responses`;
 * caching is off by default while the multi-location seams are hooked, so an add-on that
 * does not know about this cache can never be served another location's answer.
 */
final class ResponseCache {

    const GENERATION = 'sibooking_generation_';
    const TTL        = 300;

    public function init() {
        foreach ( [ 'save_post_product', 'save_post_product_variation', 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock' ] as $hook ) {
            add_action( $hook, [ __CLASS__, 'bumpAll' ] );
        }
        add_action( 'acf/save_post', static function ( $postId ) {
            if ( 'options' === $postId ) {
                self::bumpAll();
            }
        }, 30 );
        add_action( 'woocommerce_order_status_changed', static function () {
            self::bump( 'inventory' );
        } );
        add_action( 'sibooking_booking_saved', static function () {
            self::bump( 'inventory' );
        } );
    }

    /** @return bool */
    public static function enabled( $group ) {
        $seams = has_filter( 'sibooking_reservations_counted' ) || has_filter( 'sibooking_reservations' ) || has_filter( 'sibooking_max_qty' ) || has_filter( 'sibooking_price_rates' ) || has_filter( 'sibooking_calculated_price' ) || has_filter( 'sibooking_calendar_data' );
        /**
         * Whether the public shopper calls may be answered from the cache.
         *
         * @param bool   $enabled false while an add-on narrows availability or prices (multi-location seams)
         * @param string $group   'calendar' | 'quote' | 'map'
         */
        return (bool) apply_filters( 'sibooking_cache_public_responses', ! $seams, $group );
    }

    /**
     * The cached answer, or $build()'s (stored for next time). A null answer is not stored.
     *
     * @param string   $group  'calendar' | 'quote' | 'map'
     * @param array    $params everything the answer depends on
     * @param callable $build
     * @param string[] $generations 'inventory', 'pricing'
     * @return mixed
     */
    public static function remember( $group, array $params, callable $build, array $generations = [ 'inventory', 'pricing' ], $ttl = self::TTL ) {
        if ( ! self::enabled( $group ) ) {
            return $build();
        }
        /**
         * More key parts for the cached public answers (a location in scope, a currency...).
         *
         * @param array  $vary
         * @param string $group
         */
        $vary = (array) apply_filters( 'sibooking_cache_vary', [ 'lang' => determine_locale() ], $group );
        $gen  = [];
        foreach ( $generations as $g ) {
            $gen[ $g ] = self::generation( $g );
        }
        $key    = 'sib_rc_' . $group . '_' . md5( (string) wp_json_encode( [ $params, $vary, $gen ] ) );
        $cached = get_transient( $key );
        if ( false !== $cached ) {
            return $cached;
        }
        $value = $build();
        if ( null !== $value ) {
            set_transient( $key, $value, max( 1, (int) $ttl ) );
        }
        return $value;
    }

    /** @return int */
    public static function generation( $group ) {
        return (int) get_option( self::GENERATION . $group, 0 );
    }

    public static function bump( $group ) {
        update_option( self::GENERATION . $group, self::generation( $group ) + 1, true );
    }

    public static function bumpAll() {
        self::bump( 'inventory' );
        self::bump( 'pricing' );
    }
}
