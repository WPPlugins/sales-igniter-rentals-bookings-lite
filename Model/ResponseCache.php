<?php

namespace Sibooking\Model;

/**
 * A short-lived cache for the public shopper calls (review finding SEC-05, the owner's
 * answer to §7 Q10): the same question -- a product's availability, the price of a
 * rental, the map for an area -- answered from storage while nothing it depends on has
 * changed.
 *
 * Keyed by the call's own parameters plus a generation counter per kind of data:
 * 'inventory' goes up whenever a booking row is written, updated or released, a product
 * is saved or the rental settings are saved; 'pricing' when a product or the settings
 * are saved. A change therefore never waits for the TTL to show.
 *
 * Only for answers that are the same for every visitor with the same key. The key is the
 * call's parameters, the language and the currency (`sibooking_cache_vary`). An add-on
 * that makes an answer depend on something else adds that to the key -- the Multi Location
 * plugin adds the location in scope and the return location -- or turns caching off with
 * `sibooking_cache_public_responses` (review finding PERF-07).
 *
 * Until 1.0.13 the cache switched itself off whenever ANY callback was hooked on one of the
 * seams it feeds (`has_filter()`), and the plugin's own stays code always hooks
 * `sibooking_calendar_data`, so it never ran on any site: every visitor recomputed the
 * calendar, the quote and 366 day prices. Each opt-out is explicit now.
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
        // a rental setting changed without the product editor or the Settings screen (WP-CLI, an
        // import, the REST API, Theme Import / Export, a plugin's own update_field()): B07, a quote
        // cached before "Also charge the return day" was switched on kept pricing 2 days for up
        // to TTL seconds while the page counted 3
        foreach ( [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ] as $hook ) {
            add_action( $hook, [ __CLASS__, 'productMetaChanged' ], 10, 3 );
        }
        foreach ( [ 'added_option', 'updated_option', 'deleted_option' ] as $hook ) {
            add_action( $hook, [ __CLASS__, 'optionChanged' ], 10, 1 );
        }
    }

    /** bumpAll() ran in this request and nothing was cached by it since. */
    private static $fresh = false;

    /** A shutdown bumpAll() is queued (settingChanged()). */
    private static $queued = false;

    /**
     * `added_post_meta` / `updated_post_meta` / `deleted_post_meta`: a product's or a variation's
     * rental setting (a field named `sibooking_*`, or its closed-days switch) changed.
     *
     * @param mixed      $metaId
     * @param int        $objectId
     * @param string     $key
     */
    public static function productMetaChanged( $metaId, $objectId, $key ) {
        if ( ! is_string( $key ) || ! self::rentalSetting( $key ) ) {
            return;
        }
        $type = get_post_type( (int) $objectId );
        if ( 'product' === $type || 'product_variation' === $type ) {
            self::settingChanged();
        }
    }

    /**
     * `added_option` / `updated_option` / `deleted_option`: a store setting (Rentals > Settings,
     * stored by the custom-fields plugin as `options_sibooking_*`) changed.
     *
     * @param string $option
     */
    public static function optionChanged( $option ) {
        if ( is_string( $option ) && 0 === strpos( $option, 'options_' ) && self::rentalSetting( substr( $option, 8 ) ) ) {
            self::settingChanged();
        }
    }

    /** A field name this plugin and its add-ons price, show or check rentals by. */
    private static function rentalSetting( $name ) {
        return 0 === strpos( $name, 'sibooking_' ) || 0 === strpos( $name, 'use_default_store_closed_days' );
    }

    /**
     * Both generations go up once per change; a save that writes many fields in one request bumps
     * once, then once more when the request ends, so an answer another request cached between
     * the first field and the last is not served either.
     */
    private static function settingChanged() {
        if ( ! self::$fresh ) {
            self::bumpAll();
            return;
        }
        if ( ! self::$queued ) {
            self::$queued = true;
            add_action( 'shutdown', static function () {
                self::$queued = false;
                self::bumpAll();
            } );
        }
    }

    /** @return bool */
    public static function enabled( $group ) {
        /**
         * Whether the public shopper calls may be answered from the cache. On by default.
         * Return false from code that makes availability or prices differ per visitor in a
         * way `sibooking_cache_vary` cannot express.
         *
         * @since 1.0.13 on by default (it followed has_filter() on the availability seams before)
         * @param bool   $enabled
         * @param string $group   'calendar' | 'quote' | 'map'
         */
        return (bool) apply_filters( 'sibooking_cache_public_responses', true, $group );
    }

    /**
     * Everything besides the call's own parameters that a cached answer depends on.
     *
     * @param string $group
     * @return array
     */
    public static function vary( $group ) {
        $vary = [
            'lang'     => determine_locale(),
            'currency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
        ];
        /**
         * More key parts for the cached public answers: a location in scope, a customer group...
         * Whatever an add-on makes the calendar, the quote or the map depend on goes here.
         *
         * @since 1.0.9
         *
         * @param array  $vary  lang, currency
         * @param string $group 'calendar' | 'quote' | 'map'
         */
        return (array) apply_filters( 'sibooking_cache_vary', $vary, $group );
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
        $vary = self::vary( $group );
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
            self::$fresh = false;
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
        self::$fresh = true;
    }
}
