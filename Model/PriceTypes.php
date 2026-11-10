<?php

namespace Sibooking\Model;

/**
 * How a product is priced. This plugin prices on a fixed amount plus daily and
 * hourly rates ("simple"), the rates on the product's Pricing tab.
 *
 * The list is open: another plugin may register a pricing type of its own
 * through `sibooking_price_types`, store it as the product's
 * `sibooking_price_type` and price it through `sibooking_calculate_price`. A
 * product whose stored type is not registered on this site is priced on a
 * daily or hourly rate derived from the price points stored with it (rates()),
 * so a value saved while such a plugin was active never leaves a product priced
 * at nothing.
 *
 * No init(): InitLoader skips it.
 */
class PriceTypes {

    const SIMPLE = 'simple';

    /** The meta key price points are stored under by a plugin that prices by period. */
    const POINTS_META = 'sibooking_advanced_price';

    /**
     * Every registered pricing type: type => label.
     *
     * @return array<string, string>
     */
    public static function all() {
        $types = [ self::SIMPLE => __( 'Simple - Day Hour Only', 'sales-igniter-rentals-bookings-lite' ) ];
        /**
         * The pricing types a product can use. The plugin that adds one prices it,
         * through `sibooking_calculate_price`.
         *
         * @since 1.0.9
         *
         * @param array $types type => label
         */
        $filtered = apply_filters( 'sibooking_price_types', $types );
        $out      = [];
        foreach ( is_array( $filtered ) ? $filtered : [] as $type => $label ) {
            if ( is_string( $type ) && '' !== $type ) {
                $out[ $type ] = (string) $label;
            }
        }
        return $out + $types;
    }

    /**
     * The pricing type a product uses on this site: the stored one when it is
     * registered, otherwise simple.
     *
     * @param int|string $productId
     * @return string
     */
    public static function of( $productId ) {
        $type = (string) Config::field( 'sibooking_price_type', $productId );
        return '' !== $type && isset( self::all()[ $type ] ) ? $type : self::SIMPLE;
    }

    /**
     * The product's rates: fixed, hourly and daily.
     *
     * A product saved with a pricing type that is not registered on this site was
     * priced by its price points, so those are the rates the store meant to charge:
     * the shortest point becomes a per-day (or per-hour) rate, even when older rates
     * are still stored on the product (a leftover $5 daily rate must not undercut a
     * $1,199 price point). The derived rate is never lower than that point charged for
     * its period. Only a product with no usable point keeps its stored rates.
     *
     * @param int|string $productId
     * @return array{fixed:mixed,hourly:mixed,daily:mixed}
     */
    public static function rates( $productId ) {
        $rates = [
            'fixed'  => Config::field( 'sibooking_fixed_price', $productId ),
            'hourly' => Config::field( 'sibooking_hourly_price', $productId ),
            'daily'  => Config::field( 'sibooking_daily_price', $productId ),
        ];
        $stored = (string) Config::field( 'sibooking_price_type', $productId );
        if ( '' === $stored || isset( self::all()[ $stored ] ) ) {
            return $rates;
        }
        $perUnit  = [ 'h' => 60, 'd' => 1440, 'w' => 10080, 'm' => 43200, 'y' => 525600 ];
        $shortest = null;
        foreach ( self::storedPoints( $productId ) as $row ) {
            if ( ! preg_match( '/(\d+)([hdwmy])/', (string) ( $row['rental_period'] ?? '' ), $m ) || (float) ( $row['price'] ?? 0 ) <= 0 ) {
                continue;
            }
            $minutes = (int) $m[1] * $perUnit[ $m[2] ];
            if ( $minutes > 0 && ( null === $shortest || $minutes < $shortest['minutes'] ) ) {
                $shortest = [ 'minutes' => $minutes, 'price' => (float) $row['price'] ];
            }
        }
        if ( ! $shortest ) {
            return $rates;
        }
        $rates['fixed'] = null;
        if ( $shortest['minutes'] < 1440 ) {
            $rates['hourly'] = round( Money::settle( $shortest['price'] / ( $shortest['minutes'] / 60 ) ), 2 );
            $rates['daily']  = round( $rates['hourly'] * 24, 2 );
        } else {
            $rates['daily']  = round( Money::settle( $shortest['price'] / ( $shortest['minutes'] / 1440 ) ), 2 );
            $rates['hourly'] = null;
        }
        /**
         * The rates a product is priced on when its stored pricing type is not
         * registered on this site.
         *
         * @since 1.0.2
         *
         * @param array $rates fixed / hourly / daily
         * @param int   $productId
         */
        return apply_filters( 'sibooking_lite_fallback_rates', $rates, $productId );
    }

    /**
     * The price points stored with a product (a repeater: the row count under the
     * meta key, each row's values under <key>_<row>_rental_period / _price), read
     * straight from storage because no field on this site describes them.
     *
     * @param int|string $productId
     * @return array[] rows with rental_period and price
     */
    public static function storedPoints( $productId ) {
        $count = (int) get_post_meta( (int) $productId, self::POINTS_META, true );
        $rows  = [];
        for ( $i = 0; $i < min( $count, 200 ); $i++ ) {
            $rows[] = [
                'rental_period' => (string) get_post_meta( (int) $productId, self::POINTS_META . '_' . $i . '_rental_period', true ),
                'price'         => (string) get_post_meta( (int) $productId, self::POINTS_META . '_' . $i . '_price', true ),
            ];
        }
        return $rows;
    }
}
