<?php

namespace Sibooking\Model\Pricing;

use Sibooking\Model\Config;
use Sibooking\Model\PriceTypes;
use Sibooking\Model\PricingSubject;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Time\Period;

/**
 * A product's settings as the bundled pricing engine's neutral config (unified pricing,
 * docs/unified-pricing.md). Lite maps what Lite stores:
 *
 *  - sibooking_hourly_price / sibooking_daily_price -> points 1h / 1d, sibooking_fixed_price ->
 *    perRentalFee with its cents (plain rates only, as the classic engine);
 *  - the price points of a product stored as "advanced" (rental_period, price, add-on period and
 *    price) -> points with add-ons, priced by cheapest cover even when the add-on that registers
 *    the type is off (PRC-15: the classic fallback derived a per-day rate from the shortest point);
 *  - guests: a per-person product books seats; whether infants take a seat (store setting).
 *
 * Add-ons add their own inputs on `sibooking_pricing_config` (the Regular add-on: date rules as
 * seasons, length rules, guest fees). The engine refuses a Pro input it has no module for
 * (`feature_unavailable`), so Lite never maps one.
 */
final class ConfigFactory {

    /** The product fields Lite maps. */
    const FIELDS = [
        'sibooking_price_type',
        'sibooking_hourly_price',
        'sibooking_daily_price',
        'sibooking_fixed_price',
        'sibooking_advanced_price',
        'sibooking_guests_mode',
    ];

    /**
     * The config for a product (its pricing subject: a variation is priced by its product).
     *
     * @param int|string $productId
     * @param array      $context   PriceCalculation's context, passed to the filter
     * @return array<string,mixed> for PricingConfig::fromArray()
     */
    public static function forProduct( $productId, array $context = [] ) {
        $id     = PricingSubject::of( $productId );
        $fields = [];
        foreach ( self::FIELDS as $name ) {
            $fields[ $name ] = Config::field( $name, $id );
        }
        // without the add-on no field describes the points: the custom-fields plugin answers with
        // the stored row count, so they are read straight from storage (PRC-15)
        if ( 'advanced' === ( $fields['sibooking_price_type'] ?? '' ) && ! is_array( $fields['sibooking_advanced_price'] ) && class_exists( PriceTypes::class ) ) {
            $fields['sibooking_advanced_price'] = PriceTypes::storedPoints( $id );
        }
        $config = self::fromFields( $fields, [ 'sibooking_infants_take_seat' => Config::option( 'sibooking_infants_take_seat' ) ] );

        /**
         * The neutral pricing config of a product, before the engine prices it (unified pricing).
         * An add-on adds the inputs it owns (seasons, length rules, guest fees, departures).
         *
         * @since 1.0.13
         *
         * @param array      $config    see the rental-pricing SPEC, §3
         * @param int        $id        the pricing subject (a variation's product)
         * @param array      $context   see PriceCalculation::calculatePrice()
         */
        $filtered = apply_filters( 'sibooking_pricing_config', $config, $id, $context );
        return is_array( $filtered ) ? $filtered : $config;
    }

    /**
     * @param array $p     the product's fields (ACF names)
     * @param array $store store options: sibooking_infants_take_seat
     * @return array<string,mixed>
     */
    public static function fromFields( array $p, array $store = [] ) {
        $c = [ 'rates' => [] ];
        if ( 'advanced' === ( $p['sibooking_price_type'] ?? 'simple' ) ) {
            foreach ( self::rows( $p['sibooking_advanced_price'] ?? [] ) as $r ) {
                $period = Period::fromWooCommerce( $r['rental_period'] ?? null );
                if ( null === $period || self::blank( $r['price'] ?? null ) ) {
                    continue;
                }
                $row   = [ 'period' => $period->toString(), 'amount' => self::num( $r['price'] ) ];
                $addon = Period::fromWooCommerce( $r['add_on_rental_period'] ?? null );
                if ( null !== $addon && ! self::blank( $r['add_on_price'] ?? null ) ) {
                    $row['addon'] = [ 'period' => $addon->toString(), 'amount' => self::num( $r['add_on_price'] ) ];
                }
                $c['rates'][] = $row;
            }
        } else {
            $c['rates'] = self::plainRates( $p['sibooking_hourly_price'] ?? null, $p['sibooking_daily_price'] ?? null );
            if ( ! self::blank( $p['sibooking_fixed_price'] ?? null ) ) {
                $c['perRentalFee'] = self::num( $p['sibooking_fixed_price'] );
            }
        }
        $mode = $p['sibooking_guests_mode'] ?? null;
        if ( 'person' === $mode || 'unit' === $mode ) {
            $c['guests'] = [ 'mode' => $mode, 'infantsTakeSeat' => self::flag( $store['sibooking_infants_take_seat'] ?? false ) ];
        }
        return $c;
    }

    /**
     * The plain rates as `sibooking_price_rates` passes them (fixed / hourly_price / daily_price),
     * written back into a config after an add-on changed them (a location's own daily rate).
     *
     * @param array $config
     * @param array $rates fixed / hourly_price / daily_price
     * @return array
     */
    public static function withRates( array $config, array $rates ) {
        $config['rates'] = self::plainRates( $rates['hourly_price'] ?? null, $rates['daily_price'] ?? null );
        unset( $config['perRentalFee'] );
        if ( ! self::blank( $rates['fixed'] ?? null ) ) {
            $config['perRentalFee'] = self::num( $rates['fixed'] );
        }
        return $config;
    }

    /**
     * The 1h / 1d rates of a simple price. A product whose only rate is an explicit 0 rents
     * free, as the legacy engine priced it; one with no rate at all has no price.
     *
     * @return list<array{period: string, amount: string}>
     */
    public static function plainRates( $hourly, $daily ) {
        $rates = [];
        if ( ! self::blank( $hourly ) ) {
            $rates[] = [ 'period' => '1h', 'amount' => self::num( $hourly ) ];
        }
        if ( ! self::blank( $daily ) ) {
            $rates[] = [ 'period' => '1d', 'amount' => self::num( $daily ) ];
        }
        if ( ! $rates && ( self::zero( $daily ) || self::zero( $hourly ) ) ) {
            $rates[] = [ 'period' => self::zero( $daily ) ? '1d' : '1h', 'amount' => '0' ];
        }
        return $rates;
    }

    public static function zero( $v ) {
        return is_numeric( $v ) && 0.0 === (float) $v;
    }

    /** @return list<array> */
    public static function rows( $v ) {
        return is_array( $v ) ? array_values( array_filter( $v, 'is_array' ) ) : [];
    }

    public static function blank( $v ) {
        return null === $v || '' === $v || false === $v || ( is_numeric( $v ) && 0.0 === (float) $v );
    }

    public static function flag( $v ) {
        return true === $v || 1 === $v || '1' === $v || 'yes' === $v;
    }

    public static function num( $v ) {
        return trim( is_scalar( $v ) ? (string) $v : '' );
    }
}
