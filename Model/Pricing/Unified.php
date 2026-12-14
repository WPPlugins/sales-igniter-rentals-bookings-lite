<?php

namespace Sibooking\Model\Pricing;

use Sibooking\Model\Config;
use Sibooking\Model\PricingSubject;
use Sibooking\Model\RentalTypes;
use Sibooking\Model\Stay;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Context;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Time\Period;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Engine;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Line;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Party;
use Sibooking\Vendor\SalesIgniter\RentalPricing\PriceRequest;
use Sibooking\Vendor\SalesIgniter\RentalPricing\PriceResult;
use Sibooking\Vendor\SalesIgniter\RentalPricing\PricingConfig;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Snapshot;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Window;

/**
 * Unified pricing: Model\PriceCalculation priced by the bundled rental-pricing engine (spec 2.0,
 * prefixed Sibooking\Vendor\SalesIgniter\RentalPricing). It is the default; the store setting
 * "Use legacy pricing (deprecated)" (`sibooking_legacy_pricing`, Settings > Advanced, default off)
 * runs the classic arithmetic instead, exactly as before (filter `sibooking_unified_pricing`).
 * The façade keeps its signatures and hooks:
 *
 *  - `sibooking_price_rates`: a changed rate array replaces the product's plain rates;
 *  - `sibooking_calculate_price`: a non-null answer (a fixed departure's own price, another
 *    plugin) is the unit price, as before; the Regular add-on's classic engine stays silent;
 *  - `sibooking_calculated_price` and `sibooking_line_price`: as before, on the finished numbers;
 *  - new: `sibooking_pricing_config` (ConfigFactory), `sibooking_pricing_request` and
 *    `sibooking_price_result`.
 *
 * docs/unified-pricing.md.
 */
final class Unified {

    /**
     * Cart line and order line key of the price the engine worked out for the line (unified
     * pricing): the package's snapshot as JSON (inputs, lines, totals in minor units, spec, a
     * hash of the inputs). Hidden on the order screen (Includes\Order::HIDDEN_LINE_META). It is
     * the ENGINE's price: a `sibooking_calculated_price` / `sibooking_line_price` listener that
     * changed the line's numbers afterwards is not in it, and the order line's own total stays
     * what the customer paid.
     */
    const SNAPSHOT_META = '_sibooking_price';

    /** The store setting "Use legacy pricing (deprecated)" (ACF option, Settings > Advanced). */
    const LEGACY_OPTION = 'sibooking_legacy_pricing';

    /** @var array<string, array<string, mixed>>|null what batch() keeps: kind => product and context => answer; null outside a batch */
    private static $batch = null;

    /**
     * Prices worked out in a row for the same products (a calendar's day prices: a year of days; a
     * tour's departures: hundreds) read each product's pricing setup once instead of once per price
     * (speed audit 2026-11-12: the setup was ~40% of each day price). Inside $fn, request() keeps the
     * product's config (ConfigFactory::forProduct(), add-ons' `sibooking_pricing_config` included)
     * and its stay rule (Stay::nightly()) per product and context, and forgets them when $fn
     * returns or throws. A batch inside a batch shares the outer one's. Only a plain context (no
     * cart or order line objects) is kept. Nothing may change a product or the store's pricing
     * settings while $fn runs; the calendar's price loops only read.
     *
     * @param callable $fn
     * @return mixed what $fn returns
     */
    public static function batch( callable $fn ) {
        $outer       = self::$batch;
        self::$batch = $outer ?? [];
        try {
            return $fn();
        } finally {
            self::$batch = $outer;
        }
    }

    /**
     * $build()'s answer, kept for the rest of the batch (batch()); outside a batch, or for a
     * context that holds an object, $build() every time.
     *
     * @param string     $kind
     * @param int|string $productId
     * @param array      $context
     * @param callable   $build
     * @return mixed
     */
    private static function batched( $kind, $productId, array $context, callable $build ) {
        if ( null === self::$batch ) {
            return $build();
        }
        $plain = true;
        array_walk_recursive( $context, static function ( $value ) use ( &$plain ) {
            if ( is_object( $value ) || is_resource( $value ) ) {
                $plain = false;
            }
        } );
        if ( ! $plain ) {
            return $build();
        }
        $key = (string) $productId . '|' . md5( (string) wp_json_encode( $context ) );
        if ( ! isset( self::$batch[ $kind ] ) || ! array_key_exists( $key, self::$batch[ $kind ] ) ) {
            self::$batch[ $kind ][ $key ] = $build();
        }
        return self::$batch[ $kind ][ $key ];
    }

    /**
     * The store asked for the legacy (classic) pricing code: deprecated, kept for checking a price a
     * customer questions.
     */
    public static function legacy() {
        return (bool) (int) Config::option( self::LEGACY_OPTION );
    }

    /**
     * @param int|string|null $productId
     */
    public static function enabled( $productId = null ) {
        $on = ! self::legacy();
        /**
         * Whether the bundled pricing engine prices this product (unified pricing, the default).
         * False runs the legacy pricing code (deprecated).
         *
         * @since 1.0.13
         *
         * @param bool            $on        the store setting "Use legacy pricing" is off
         * @param int|string|null $productId
         */
        return (bool) apply_filters( 'sibooking_unified_pricing', $on, $productId );
    }

    /**
     * The engine's window for a start and end as the date pickers build them: a date-only pick
     * has a bare start date and ends at 00:00 of the return day (or 23:59 of the same day): a day
     * window, the return day not charged (SPEC K5). A stay is nights. Anything else is timed.
     */
    public static function window( $start, $end, $nightly = false ) {
        $start = trim( (string) $start );
        $end   = trim( (string) $end );
        $sd    = substr( $start, 0, 10 );
        $ed    = substr( $end, 0, 10 );
        if ( $nightly ) {
            return Window::nights( $sd, $ed );
        }
        $endTime = substr( $end, 11, 5 );
        if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start ) && ( '' === $endTime || '00:00' === $endTime || ( '23:59' === $endTime && $ed === $sd ) ) ) {
            return Window::days( $sd, $ed );
        }
        return Window::time( substr( $start, 0, 16 ), substr( $end, 0, 16 ) );
    }

    /**
     * @param int|string $productId
     * @param array      $guests   Model\Guests::normalize() shape, or []
     * @param array      $context  PriceCalculation's context; `nightly` overrides the stay rule
     * @param array|null $rates    the plain rates after `sibooking_price_rates`, when an add-on changed them
     */
    public static function request( $productId, $start, $end, $qty = 1, array $guests = [], array $context = [], $rates = null ) {
        $config = self::batched( 'config', $productId, $context, static function () use ( $productId, $context ) {
            return ConfigFactory::forProduct( $productId, $context );
        } );
        if ( is_array( $rates ) ) {
            $config = ConfigFactory::withRates( $config, $rates );
        }
        $nightly = isset( $context['nightly'] ) ? (bool) $context['nightly']
            : ( class_exists( Stay::class ) ? self::batched( 'nightly', $productId, $context, static function () use ( $productId, $context ) {
                return Stay::nightly( $productId, $context );
            } ) : false );
        // a day's price on the calendars is a one-day date pick
        if ( ! $nightly && 'day_prices' === ( $context['source'] ?? '' ) && preg_match( '/^(\d{4}-\d{2}-\d{2}) 00:00(:00)?$/', trim( (string) $start ), $m ) && substr( trim( (string) $end ), 0, 16 ) === $m[1] . ' 23:59' ) {
            $start = $m[1];
        }
        // a date-only product's dates written out as midnight to midnight (an admin reprice, an
        // order's stored dates) are days, not 24-hour blocks: per-night fees count the days
        if ( ! $nightly && preg_match( '/^(\d{4}-\d{2}-\d{2})[ T]00:00(:00)?$/', trim( (string) $start ), $m ) && in_array( substr( trim( (string) $end ), 11, 5 ), [ '', '00:00' ], true ) && self::dateOnly( $productId ) ) {
            $start = $m[1];
        }
        $party = null;
        if ( $guests ) {
            $parts = array_intersect_key( $guests, array_flip( [ 'guests', 'adults', 'children', 'seniors', 'students', 'infants', 'pets' ] ) );
            // the store's own types are the engine's custom types, by their key (type1 ...)
            $custom = [];
            foreach ( \Sibooking\Model\Guests::OWN as $own ) {
                if ( ! empty( $guests[ $own ] ) ) {
                    $custom[ $own ] = (int) $guests[ $own ];
                }
            }
            if ( $custom ) {
                $parts['custom'] = $custom;
            }
            $party = Party::fromArray( $parts );
        }
        $ctx = new Context(
            function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : 'USD',
            function_exists( 'wc_get_price_decimals' ) ? max( 0, min( 4, (int) wc_get_price_decimals() ) ) : 2,
            null,
            null,
            (string) ( $context['source'] ?? ( isset( $context['cart_item'] ) ? 'cart' : ( isset( $context['order_item'] ) ? 'order' : 'quote' ) ) )
        );
        $request = new PriceRequest( PricingConfig::fromArray( $config ), self::window( $start, $end, $nightly ), max( 1, (int) $qty ), $party, $ctx );

        /**
         * The engine request for a rental (unified pricing). An add-on sets what belongs to the
         * line, not the product: the pick-up location's price rule and a one-way fee
         * (`$request->withContext()`).
         *
         * @since 1.0.13
         *
         * @param PriceRequest $request
         * @param int          $subject   the pricing subject
         * @param array        $context   see PriceCalculation::calculatePrice()
         * @param int          $productId the product or variation of the line
         */
        $filtered = apply_filters( 'sibooking_pricing_request', $request, PricingSubject::of( $productId ), $context, (int) $productId );
        return $filtered instanceof PriceRequest ? $filtered : $request;
    }

    /** A product rented by the day (its rental type asks for no time of day). */
    private static function dateOnly( $productId ) {
        if ( ! class_exists( RentalTypes::class ) ) {
            return false;
        }
        return ! RentalTypes::usesTime( RentalTypes::of( PricingSubject::of( $productId ) ) );
    }

    /**
     * @param PriceRequest $request
     * @param array        $context
     * @return PriceResult
     */
    public static function price( PriceRequest $request, array $context = [] ) {
        $result = Engine::standard()->price( $request );
        /**
         * The engine's answer for a rental (unified pricing), before the façade turns it into numbers.
         *
         * @since 1.0.13
         *
         * @param PriceResult  $result
         * @param PriceRequest $request
         * @param array        $context see PriceCalculation::calculatePrice()
         */
        $filtered = apply_filters( 'sibooking_price_result', $result, $request, $context );
        return $filtered instanceof PriceResult ? $filtered : $result;
    }

    /**
     * An engine answer that is not a price, as the exception the classic engine threw (the cart
     * paths turn it into a notice: Model\PricingGuard). PriceCalculation throws its own with the
     * message escaped (Plugin Check: ExceptionNotEscaped).
     */
    public static function failure( PriceResult $r ) {
        return new \RuntimeException( self::failureMessage( $r ) );
    }

    /** The text of that exception: "No price for these dates: <the engine's error code>". */
    public static function failureMessage( PriceResult $r ) {
        return 'No price for these dates: ' . ( $r->error ? $r->error->code : 'error' );
    }

    /** Minor units -> a float in the store's currency. */
    public static function major( $minor, $decimals ) {
        return (int) $minor / ( 10 ** (int) $decimals );
    }

    /**
     * [per-unit lines, line-level lines]: what one unit costs, and what the line adds on top of
     * its units (guest fees, free infants, a one-way fee, rounding).
     *
     * @return array{0: list<Line>, 1: list<Line>}
     */
    public static function split( PriceResult $r ) {
        $unit = [];
        $line = [];
        foreach ( $r->lines as $l ) {
            if ( null !== $l->unitAmount && ! in_array( $l->code, [ 'route_fee', 'rounding' ], true ) ) {
                $unit[] = $l;
            } else {
                $line[] = $l;
            }
        }
        return [ $unit, $line ];
    }

    /**
     * The booking bar's rate lines for one unit from the engine's answer (unified pricing):
     * every per-unit line with its own text, so the lines add up to the engine's unit price
     * (Ajax\Price::breakdown() adds the catch-all line for whatever `sibooking_calculated_price`
     * changed). Each is {label, amount, amount_html, kind: rate | discount | adjustment | info, code}; an
     * `info` line (the engine's kind info, amount 0) has no amount_html: its text says it all.
     *
     * @param PriceResult $r
     * @param int         $productId
     * @param callable    $line ( $label, $amount, $kind ) as Ajax\Price::breakdown() builds them
     * @return array[]
     */
    public static function breakdownLines( PriceResult $r, $productId, callable $line ) {
        [ $unitLines ] = self::split( $r );
        // the price block the hire does not fill ("Up to 5 days" for 1 day on a 5-day price)
        $upTo = self::upToLine( $r, $unitLines );
        $out  = [];
        foreach ( $unitLines as $i => $l ) {
            $amount = self::major( (int) $l->unitAmount, $r->decimals );
            // a group price (engine R56: one price for the whole party) is the rate itself
            $kind   = in_array( $l->code, [ 'rate', 'increment', 'addon', 'prorata', 'departure', 'group' ], true ) ? 'rate' : ( $amount < 0 ? 'discount' : 'adjustment' );
            /**
             * The text of one engine line in the booking bar and the quote (unified pricing).
             * An add-on names what it owns: a departure, a location's price, a guest fee.
             *
             * @since 1.0.13
             *
             * @param string $label   the base plugin's text
             * @param array  $line    the engine line (Line::toArray(): code, kind, labelKey, params, amount, unitAmount, basis)
             * @param int    $productId
             */
            $label = (string) apply_filters( 'sibooking_price_line_label', self::unitLabel( $l, $productId, $i === $upTo ), $l->toArray(), (int) $productId );
            $row   = $line( $label, $amount, $kind );
            if ( 'info' === $l->kind ) {
                // a line that says something about the price and charges nothing (engine 1.20.0:
                // closed days not charged): its text only, no amount
                $row['kind']        = 'info';
                $row['amount_html'] = '';
            }
            $row['code'] = $l->code;
            $out[] = $row;
        }
        return $out;
    }

    /**
     * The base plugin's text of a per-unit engine line ("5 days", "Up to 5 days", "10 days (2 × $250.00)",
     * "3 days × $50.00", "2 days extra × $10.00", "Seasonal price (+20%)").
     *
     * A rate, billing increment or pro-rata line (RBS-1022, 2026-11-19):
     *  - one block: its length only ("5 days", "1 day", "4 hours"); the amount column shows its price;
     *  - several blocks of a longer period: the length they cover and the blocks ("10 days (2 × $250.00)");
     *  - a unit rate: the length and the rate ("3 days × $50.00");
     *  - $upTo (the block the hire does not fill, upToLine()): "Up to 5 days", "Up to 10 days (2 × $250.00)",
     *    "Up to 2 weeks × $300.00".
     * An add-on period line stays "2 days extra × $10.00".
     *
     * @param Line       $l
     * @param int|string $productId
     * @param bool       $upTo      the line covers more than the hire
     */
    public static function unitLabel( Line $l, $productId = 0, $upTo = false ) {
        $p     = $l->params;
        $basis = $l->basis;
        switch ( $l->code ) {
            case 'rate':
            case 'increment':
            case 'addon':
            case 'prorata':
                if ( $basis ) {
                    $rate = \Sibooking\Includes\Price::priceText( (float) $basis['rate'] );
                    if ( 'addon' === $l->code ) {
                        /* translators: 1: "2 days", 2: a price */
                        return sprintf( __( '%1$s extra × %2$s', 'sales-igniter-rentals-bookings-lite' ), self::periodText( $basis['count'], (string) $basis['unit'], $productId ), $rate );
                    }
                    $text = self::blockText( $l, $productId, $rate );
                    /* translators: %s: how long the price lasts, such as "5 days" or "10 days (2 × $250.00)"; the rental is shorter than that */
                    return $upTo ? sprintf( __( 'Up to %s', 'sales-igniter-rentals-bookings-lite' ), $text ) : $text;
                }
                return __( 'Rental', 'sales-igniter-rentals-bookings-lite' );
            case 'departure':
                return __( 'Departure', 'sales-igniter-rentals-bookings-lite' );
            case 'season_percent':
                /* translators: %s: a signed percentage such as +20 */
                return sprintf( __( 'Seasonal price (%s%%)', 'sales-igniter-rentals-bookings-lite' ), self::signed( $p['percent'] ?? 0 ) );
            case 'season_amount':
                return __( 'Seasonal price', 'sales-igniter-rentals-bookings-lite' );
            case 'weekday_percent':
                // engine 1.18.0 (R29): a price for chosen days of the week, priced by the add-on's rules
                /* translators: %s: a signed percentage such as +20 */
                return sprintf( __( 'Weekday price (%s%%)', 'sales-igniter-rentals-bookings-lite' ), self::signed( $p['percent'] ?? 0 ) );
            case 'weekday_amount':
                return __( 'Weekday price', 'sales-igniter-rentals-bookings-lite' );
            case 'length_percent':
                /* translators: %s: a signed percentage such as -10 */
                return sprintf( __( 'Rental length (%s%%)', 'sales-igniter-rentals-bookings-lite' ), self::signed( $p['percent'] ?? 0 ) );
            case 'length_amount':
                return __( 'Rental length', 'sales-igniter-rentals-bookings-lite' );
            case 'location_percent':
                /* translators: %s: a signed percentage such as +15 */
                return sprintf( __( 'Location price (%s%%)', 'sales-igniter-rentals-bookings-lite' ), self::signed( $p['percent'] ?? 0 ) );
            case 'location_amount':
                return __( 'Location charge', 'sales-igniter-rentals-bookings-lite' );
            case 'minimum':
                return __( 'Minimum charge', 'sales-igniter-rentals-bookings-lite' );
            case 'fee':
                return __( 'Booking fee', 'sales-igniter-rentals-bookings-lite' );
            default:
                return __( 'Adjustment', 'sales-igniter-rentals-bookings-lite' );
        }
    }

    /** "3 days", "2 × 3 hours", "4 hours" (one block of 4h, never "1 × 4 hours"), "1 week", "90 minutes" for $count of an engine period ("1d", "3h", "1w", "90min"). */
    public static function periodText( $count, $period, $productId = 0 ) {
        $count = (int) $count;
        if ( ! preg_match( '/^(\d+)(min|h|d|w|mo|y)$/', (string) $period, $m ) ) {
            return (string) $count . ' × ' . $period;
        }
        $size = (int) $m[1];
        $unit = $m[2];
        // one block of a longer period is that period: "4 hours × $29.00", not "1 × 4 hours" (W09)
        return 1 === $size || 1 === $count ? self::lengthText( 1 === $size ? $count : $size, $unit, $productId ) : $count . ' × ' . self::lengthText( $size, $unit, $productId );
    }

    /** "3 days" (or "3 nights" for a product rented by the night), "4 hours", "1 week" for $n of an engine unit (min, h, d, w, mo, y). */
    private static function lengthText( $n, $unit, $productId = 0 ) {
        $n = (int) $n;
        switch ( $unit ) {
            case 'min':
                /* translators: %d: number of minutes */
                return sprintf( _n( '%d minute', '%d minutes', $n, 'sales-igniter-rentals-bookings-lite' ), $n );
            case 'h':
                /* translators: %d: number of hours */
                return sprintf( _n( '%d hour', '%d hours', $n, 'sales-igniter-rentals-bookings-lite' ), $n );
            case 'd':
                return \Sibooking\Includes\Price::lengthText( $n, $productId ? \Sibooking\Includes\Price::lengthUnit( $productId ) : 'day' );
            case 'w':
                /* translators: %d: number of weeks */
                return sprintf( _n( '%d week', '%d weeks', $n, 'sales-igniter-rentals-bookings-lite' ), $n );
            case 'mo':
                /* translators: %d: number of months */
                return sprintf( _n( '%d month', '%d months', $n, 'sales-igniter-rentals-bookings-lite' ), $n );
            default:
                /* translators: %d: number of years */
                return sprintf( _n( '%d year', '%d years', $n, 'sales-igniter-rentals-bookings-lite' ), $n );
        }
    }

    /**
     * The length text of a rate, increment or pro-rata line, without "Up to" (unitLabel()):
     * one block "5 days"; several blocks of a longer period "10 days (2 × $250.00)"; a unit
     * rate "3 days × $50.00". A pro-rata part of a block covers the hire exactly: "6 days (1.2 ×
     * $250.00)"; one capped at a single price point is that point ("5 days").
     *
     * @param Line       $l
     * @param int|string $productId
     * @param string     $rate      the price of one block, as text
     */
    private static function blockText( Line $l, $productId, $rate ) {
        $unit  = (string) $l->basis['unit'];
        $count = (float) $l->basis['count'];
        if ( 'prorata' === $l->code && ! empty( $l->params['cappedAt'] ) && preg_match( '/^(\d+)(min|h|d|w|mo|y)$/', (string) $l->params['cappedAt'], $c ) ) {
            // capped: the price is that one point's
            return self::lengthText( (int) $c[1], $c[2], $productId );
        }
        if ( ! preg_match( '/^(\d+)(min|h|d|w|mo|y)$/', $unit, $m ) ) {
            /* translators: 1: a length such as "3 days", 2: the price of one day, hour or week */
            return sprintf( __( '%1$s × %2$s', 'sales-igniter-rentals-bookings-lite' ), self::periodText( $count, $unit, $productId ), $rate );
        }
        $size  = (int) $m[1];
        $whole = abs( $count - round( $count ) ) < 0.00005;
        if ( $whole && 1 === (int) round( $count ) ) {
            return self::lengthText( $size, $m[2], $productId );
        }
        if ( $whole && 1 === $size ) {
            /* translators: 1: a length such as "3 days", 2: the price of one day, hour or week */
            return sprintf( __( '%1$s × %2$s', 'sales-igniter-rentals-bookings-lite' ), self::lengthText( (int) round( $count ), $m[2], $productId ), $rate );
        }
        $covers = $whole ? self::lengthText( (int) round( $count ) * $size, $m[2], $productId ) : self::minutesText( (int) ( $l->params['length'] ?? round( $count * self::minutes( $unit ) ) ), $m[2], $productId );
        $times  = $whole ? (string) (int) round( $count ) : rtrim( rtrim( number_format( $count, 4, '.', '' ), '0' ), '.' );
        /* translators: 1: the length the blocks cover, such as "10 days", 2: how many blocks (2, or 1.2 for part of one), 3: the price of one block */
        return sprintf( __( '%1$s (%2$s × %3$s)', 'sales-igniter-rentals-bookings-lite' ), $covers, $times, $rate );
    }

    /** $minutes in $unit when it divides evenly ("6 days"), else in hours, else in minutes. */
    private static function minutesText( $minutes, $unit, $productId = 0 ) {
        $minutes = (int) $minutes;
        foreach ( [ $unit, 'h', 'min' ] as $u ) {
            $size = self::minutes( '1' . $u );
            if ( $size > 0 && 0 === $minutes % $size ) {
                return self::lengthText( intdiv( $minutes, $size ), $u, $productId );
            }
        }
        return self::lengthText( $minutes, 'min', $productId );
    }

    /** Minutes of an engine period ("5d" = 7,200; a month is 30 days), 0 when it is not one. */
    private static function minutes( $period ) {
        $p = Period::parse( (string) $period );
        return $p ? $p->minutes() : 0;
    }

    /**
     * Which per-unit line covers more than the hire (unitLabel()'s "Up to"), as an index into
     * $lines, or null. The engine prices the cheapest cover of the rental, so a price block can
     * be longer than what is left of it: 1 day booked on a 5-day price is one 5-day block, 9 days
     * two. The rate, increment and add-on lines together cover more minutes than the billable
     * length (PriceResult::billable, after unbilled days); the line whose last block is the part
     * used is the one with the shortest block longer than that overshoot (12 days on a weekly
     * rate the engine charges as two weeks: "Up to 2 weeks × $300.00"). A group of lines with an
     * add-on period keeps its words (the add-on runs after a full block). Pro-rata covers the
     * hire exactly unless it is capped at a longer point.
     *
     * @param PriceResult $r
     * @param Line[]      $lines the per-unit lines (split())
     * @return int|null
     */
    private static function upToLine( PriceResult $r, array $lines ) {
        $hire = (int) $r->billable->minutes;
        if ( $hire <= 0 ) {
            return null;
        }
        $covered = 0;
        $blocks  = [];
        $addons  = [];
        foreach ( $lines as $i => $l ) {
            if ( ! $l->basis || ! in_array( $l->code, [ 'rate', 'increment', 'addon', 'prorata' ], true ) ) {
                continue;
            }
            // the lines one rate table priced share their params but for their own period, count and amount
            $group = $l->kind . '|' . wp_json_encode( array_diff_key( $l->params, array_flip( [ 'period', 'count', 'amount', 'after', 'length', 'cappedAt' ] ) ) );
            if ( 'prorata' === $l->code ) {
                $cap   = empty( $l->params['cappedAt'] ) ? 0 : self::minutes( $l->params['cappedAt'] );
                $mins  = $cap ? $cap : (int) ( $l->params['length'] ?? 0 );
                if ( $mins <= 0 ) {
                    return null;
                }
                $covered += $mins;
                if ( $cap ) {
                    $blocks[] = [ $i, $cap, 1, $group ];
                }
                continue;
            }
            $size  = self::minutes( $l->basis['unit'] );
            $count = (int) $l->basis['count'];
            if ( $size <= 0 || $count < 1 ) {
                return null;
            }
            $covered += $size * $count;
            if ( 'addon' === $l->code ) {
                $addons[ $group ] = true;
                continue;
            }
            $blocks[] = [ $i, $size, $count, $group ];
        }
        $over = $covered - $hire;
        if ( $over <= 0 ) {
            return null;
        }
        $pick = null;
        foreach ( $blocks as $b ) {
            if ( empty( $addons[ $b[3] ] ) && $b[1] > $over && ( null === $pick || $b[1] <= $pick[1] ) ) {
                $pick = $b;
            }
        }
        return null === $pick ? null : $pick[0];
    }

    private static function signed( $v ) {
        $s = rtrim( rtrim( number_format( (float) $v, 2, '.', '' ), '0' ), '.' );
        return ( (float) $v > 0 ? '+' : '' ) . $s;
    }

    /** The cart / booking bar text of a line-level engine line. */
    public static function label( Line $l ) {
        $p = $l->params;
        switch ( $l->code ) {
            case 'infants':
                $n = (int) ( $p['infants'] ?? 0 );
                /* translators: %d: number of infants */
                return sprintf( _n( '%d infant, free', '%d infants, free', $n, 'sales-igniter-rentals-bookings-lite' ), $n );
            case 'extra_guests':
                $n = (int) ( $p['guests'] ?? 0 );
                /* translators: %d: number of extra guests */
                return sprintf( _n( '%d extra guest', '%d extra guests', $n, 'sales-igniter-rentals-bookings-lite' ), $n );
            case 'pets':
                return __( 'Pet fee', 'sales-igniter-rentals-bookings-lite' );
            case 'children':
                return __( 'Children', 'sales-igniter-rentals-bookings-lite' );
            case 'seniors':
                return __( 'Seniors', 'sales-igniter-rentals-bookings-lite' );
            case 'students':
                return __( 'Students', 'sales-igniter-rentals-bookings-lite' );
            case 'guest_type':
                $name = \Sibooking\Model\Guests::ownLabel( (string) ( $p['guestType'] ?? '' ) );
                return '' !== $name ? $name : __( 'Other guests', 'sales-igniter-rentals-bookings-lite' );
            case 'route_fee':
                return __( 'One-way fee', 'sales-igniter-rentals-bookings-lite' );
            case 'rounding':
                return __( 'Rounding', 'sales-igniter-rentals-bookings-lite' );
            default:
                return __( 'Adjustment', 'sales-igniter-rentals-bookings-lite' );
        }
    }

    /**
     * The snapshot (JSON) of an engine answer, from a PriceResult or a linePrice() array that
     * carries one (`engine`); null when the engine did not price it (classic pricing, an
     * override price, a failure).
     *
     * @param PriceResult|array|null $line
     * @return string|null
     */
    public static function snapshotJson( $line ) {
        $r = is_array( $line ) ? ( $line['engine'] ?? null ) : $line;
        if ( ! $r instanceof PriceResult || ! $r->ok ) {
            return null;
        }
        return Snapshot::fromResult( $r )->toJson();
    }

    /**
     * A stored snapshot read back (a cart line value, an order line's meta), or null when there is
     * none or it does not parse. Whether it can still be priced against is the caller's question
     * (Snapshot::usableUnder()).
     *
     * @param mixed $stored JSON string, an array, or an order line
     * @return Snapshot|null
     */
    public static function snapshot( $stored ) {
        if ( $stored instanceof \WC_Order_Item ) {
            $stored = $stored->get_meta( self::SNAPSHOT_META, true );
        }
        if ( is_array( $stored ) ) {
            return Snapshot::fromArray( $stored );
        }
        if ( is_string( $stored ) && '' !== $stored ) {
            return Snapshot::fromJson( $stored );
        }
        return null;
    }

    /**
     * How many days the engine charged for a rental booked by the day: the billable days of its
     * day window ("Also charge the return day" on: the 1st to the 3rd is 3, off: 2; a same-day
     * rental 1). Every length a customer or staff member reads beside a price ("3 days" in the
     * booking bar, the cart's Length row, the order screen) takes this number, so the label and
     * the price are one answer. Null when the engine did not price it by the day: a timed
     * rental, a stay of nights, classic pricing, an override price, a failure; the caller then
     * words the length itself.
     *
     * With $from / $to (the line's dates as stored), a snapshot only answers for those dates: a
     * line whose dates were changed without a new price still carries the old dates' snapshot.
     *
     * @param PriceResult|Snapshot|array|string|\WC_Order_Item|null $priced an engine answer, a
     *        linePrice() array (`engine`), a cart line (SNAPSHOT_META), a snapshot (JSON or array)
     *        or an order line
     * @param string|null $from
     * @param string|null $to
     * @return int|null
     */
    public static function chargedDays( $priced, $from = null, $to = null ) {
        if ( is_array( $priced ) && array_key_exists( 'engine', $priced ) ) {
            $priced = $priced['engine'];
        } elseif ( is_array( $priced ) && array_key_exists( self::SNAPSHOT_META, $priced ) ) {
            $priced = $priced[ self::SNAPSHOT_META ];
        }
        if ( $priced instanceof PriceResult ) {
            if ( ! $priced->ok ) {
                return null;
            }
            $window = is_array( $priced->inputs['window'] ?? null ) ? $priced->inputs['window'] : [];
            $days   = $priced->billable->days;
        } else {
            $snapshot = $priced instanceof Snapshot ? $priced : self::snapshot( $priced );
            if ( ! $snapshot ) {
                return null;
            }
            $window = $snapshot->window ?: ( is_array( $snapshot->inputs['window'] ?? null ) ? $snapshot->inputs['window'] : [] );
            $days   = (int) ( $snapshot->billable['days'] ?? 0 );
        }
        if ( Window::DAY !== ( $window['type'] ?? '' ) || $days < 1 ) {
            return null;
        }
        if ( null !== $from && substr( (string) $from, 0, 10 ) !== (string) ( $window['from'] ?? '' ) ) {
            return null;
        }
        if ( null !== $to && substr( (string) $to, 0, 10 ) !== (string) ( $window['to'] ?? '' ) ) {
            return null;
        }
        return (int) $days;
    }

    /**
     * A cart line with the snapshot of the price just worked out for it, or without one when the
     * engine did not price it (so a line priced before the store switched back to classic carries
     * no stale snapshot into the order).
     *
     * @param array                  $item
     * @param PriceResult|array|null $line
     * @return array
     */
    public static function withSnapshot( array $item, $line ) {
        $json = self::snapshotJson( $line );
        if ( null === $json ) {
            unset( $item[ self::SNAPSHOT_META ] );
        } else {
            $item[ self::SNAPSHOT_META ] = $json;
        }
        return $item;
    }
}
