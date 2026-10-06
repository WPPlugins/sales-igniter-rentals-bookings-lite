<?php

namespace Sibooking\Model;

/**
 * One rate limiter for the public shopper calls (review finding SEC-05, the owner's answer
 * to §7 Q10): the calendar data, the price quote, the global widget, the map data and
 * the "Where" search. They must stay open to visitors -- a shopper sees availability and
 * prices without logging in -- but a modest request rate used to pin PHP workers on
 * shared hosting, and these requests bypass page caches.
 *
 * Per client IP, per bucket, in fixed windows: 60 requests a minute by default
 * (`sibooking_rate_limit` filters the limit per bucket; 0 switches a bucket off). Shop
 * staff (`manage_woocommerce`) are never limited. The IP is REMOTE_ADDR; a shop behind a
 * proxy or CDN that rewrites it can say which address to use through
 * `sibooking_client_ip`. Counted in the object cache when there is a persistent one,
 * otherwise in a transient.
 */
final class RateLimit {

    const DEFAULT_LIMIT  = 60;
    const DEFAULT_WINDOW = 60;

    /**
     * Count a request. true while under the limit.
     *
     * @param string $bucket e.g. 'calendar', 'quote', 'map', 'geocode'
     * @return bool
     */
    public static function hit( $bucket, $limit = null, $window = self::DEFAULT_WINDOW ) {
        /**
         * Whether this request is never limited. Shop staff by default.
         *
         * @since 1.0.9
         *
         * @param bool   $exempt
         * @param string $bucket
         */
        if ( apply_filters( 'sibooking_rate_limit_exempt', current_user_can( 'manage_woocommerce' ), $bucket ) ) {
            return true;
        }
        /**
         * Requests per window per client IP for a bucket (0: unlimited).
         *
         * @since 1.0.9
         *
         * @param int    $limit
         * @param string $bucket
         */
        $limit = (int) apply_filters( 'sibooking_rate_limit', null === $limit ? self::DEFAULT_LIMIT : (int) $limit, $bucket );
        if ( $limit <= 0 ) {
            return true;
        }
        $window = max( 1, (int) $window );
        $key    = 'sib_rl_' . sanitize_key( $bucket ) . '_' . md5( self::ip() ) . '_' . (int) floor( time() / $window );
        if ( wp_using_ext_object_cache() ) {
            wp_cache_add( $key, 0, 'sibooking_rate', $window + 5 );
            $count = (int) wp_cache_incr( $key, 1, 'sibooking_rate' );
        } else {
            $count = (int) get_transient( $key ) + 1;
            set_transient( $key, $count, $window + 5 );
        }
        if ( $count > $limit ) {
            if ( $count === $limit + 1 ) {
                Log::info( 'A client went over the rate limit', [ 'bucket' => $bucket, 'limit' => $limit ] );
            }
            return false;
        }
        return true;
    }

    /** Stop an AJAX request that went over the limit: HTTP 429, a JSON error. */
    public static function refuse() {
        wp_send_json_error( [ 'message' => 'too many requests', 'code' => 'rate_limited' ], 429 );
    }

    /** @return string */
    public static function ip() {
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
        /**
         * The client address rate limits count by (behind a proxy, the address it forwards).
         *
         * @since 1.0.9
         *
         * @param string $ip REMOTE_ADDR
         */
        return (string) apply_filters( 'sibooking_client_ip', $ip );
    }
}
