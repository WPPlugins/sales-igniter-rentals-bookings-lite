<?php

namespace Sibooking\Ajax;

use Sibooking\Vendor\Carbon\Carbon;
use Sibooking\Model\Money;
use Sibooking\Model\PriceCalculation;
use Sibooking\Includes\Price as PriceHtml;

/**
 * Rental total for the dates a customer has just picked, shown under the price
 * on the product page by the new date pickers (sibookingCalendarUi.js,
 * refreshPrice()). Same arithmetic as the cart: PriceCalculation::calculatePrice()
 * on the product (or variation) for the exact start / end datetimes, times the
 * quantity. Date-only products get the same end-of-day / start-of-day treatment
 * DatesCart::getDatesPostorGlobal() applies, so the number matches the cart line.
 *
 * Kit containers (composites, bundles, Model\KitTypes) are skipped (their price is the sum of the
 * configured components, which the cart works out per line).
 *
 * The answer also carries `notes` (notes()): short plain-text notes a plugin adds with
 * `sibooking_price_quote_notes`, which the picker prints under the price.
 */
class Price {

    public function init() {
        add_action( 'wp_ajax_sibooking_rental_price', [ $this, 'rental_price' ] );
        add_action( 'wp_ajax_nopriv_sibooking_rental_price', [ $this, 'rental_price' ] );
    }

    /** The longest rental a public quote prices, in days (filter `sibooking_quote_max_days`). */
    const MAX_DAYS = 731;

    public function rental_price() {
        check_ajax_referer( 'sibooking-calendar', 'nonce' );
        // The owner's answer to review Q10: open to visitors, rate limited per client
        if ( ! \Sibooking\Model\RateLimit::hit( 'quote' ) ) {
            \Sibooking\Model\RateLimit::refuse();
        }
        $variation = isset( $_POST['variationid'] ) ? absint( wp_unslash( $_POST['variationid'] ) ) : 0;
        $productid = $variation > 0 ? $variation : ( isset( $_POST['productid'] ) ? absint( wp_unslash( $_POST['productid'] ) ) : 0 );
        $quantity  = max( 1, isset( $_POST['quantity'] ) ? absint( wp_unslash( $_POST['quantity'] ) ) : 1 );
        $from      = isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '';
        $to        = isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '';
        $fromtime  = isset( $_POST['fromtime'] ) ? sanitize_text_field( wp_unslash( $_POST['fromtime'] ) ) : '';
        $totime    = isset( $_POST['totime'] ) ? sanitize_text_field( wp_unslash( $_POST['totime'] ) ) : '';
        // a price a plugin keeps off the storefront gets the "no price" answer (the bar shows no
        // total), before the shared cache: the answer may differ from one visitor to the next
        if ( $productid > 0 && ! PriceHtml::visible( $productid, PriceHtml::SHOWN_BOOKING_BAR ) ) {
            wp_send_json_error( [ 'message' => 'no price', 'code' => 'hidden' ] );
        }
        // the party from the booking bar's guest stepper (sibooking-guests, -adults, ...), each a count
        $party = [];
        foreach ( \Sibooking\Model\Guests::KEYS as $key ) {
            $name = \Sibooking\Model\Guests::PREFIX . $key;
            if ( isset( $_POST[ $name ] ) ) {
                $party[ $name ] = absint( wp_unslash( $_POST[ $name ] ) );
            }
        }
        $guests = \Sibooking\Model\Guests::normalize( $party );
        // SEC-05: the date span is capped, or one request could ask for a price over decades
        if ( self::spanDays( $from, $to ) > self::maxDays() ) {
            wp_send_json_error( [ 'message' => 'too long', 'code' => 'span' ], 400 );
        }
        $guestArg = \Sibooking\Model\Guests::isEmpty( $guests ) ? [] : $guests;
        $result   = self::cachedQuote( $productid, $from, $to, $fromtime, $totime, $quantity, $guestArg );
        if ( $result === null ) {
            wp_send_json_error( [ 'message' => 'no price' ] );
        }
        // the notes are worked out on every request, outside the cache: they may depend on
        // the day, the store's settings or the rest of the request
        $result['notes'] = self::notes( [ self::noteLine( $productid, $result, $from, $to, $fromtime, $totime ) ], [ 'source' => 'product', 'product_id' => $productid ] );
        wp_send_json_success( $result );
    }

    /**
     * quote() as the booking bar gets it: from the public response cache (Model\ResponseCache,
     * group 'quote') while nothing it depends on has changed. The store's date is part of the
     * key: a length rule is measured from today, so a quote cached before midnight must not
     * answer after it.
     *
     * @return array|null see quote()
     */
    public static function cachedQuote( $productid, $from, $to, $fromtime = '', $totime = '', $quantity = 1, array $guests = [] ) {
        return \Sibooking\Model\ResponseCache::remember( 'quote', [ $productid, $from, $to, $fromtime, $totime, $quantity, $guests, \Sibooking\Model\Clock::todayString( \Sibooking\Model\Clock::PRICING ) ], static function () use ( $productid, $from, $to, $fromtime, $totime, $quantity, $guests ) {
            return self::quote( $productid, $from, $to, $fromtime, $totime, $quantity, $guests );
        }, [ 'pricing' ] );
    }

    /**
     * One priced line as the notes filter receives it: the product (the variation for a
     * variation), the quote's quantity and total, and the start and end the cart will store
     * for the picked dates (Includes\DatesCart::rentalWindow()).
     *
     * @param int    $productid
     * @param array  $quote a quote() answer
     * @return array{product_id: int, quantity: int, total: float, start: string, end: string, guests: array}
     */
    public static function noteLine( $productid, array $quote, $from, $to, $fromtime = '', $totime = '' ) {
        try {
            [ $start, $end ] = \Sibooking\Includes\DatesCart::rentalWindow( $from, $to, $fromtime, $totime );
        } catch ( \Throwable $e ) {
            [ $start, $end ] = [ (string) ( $quote['start'] ?? '' ), (string) ( $quote['end'] ?? '' ) ];
        }
        return [
            'product_id' => (int) $productid,
            'quantity'   => max( 1, (int) ( $quote['quantity'] ?? 1 ) ),
            'total'      => (float) ( $quote['total'] ?? 0 ),
            'start'      => (string) $start,
            'end'        => (string) $end,
            'guests'     => is_array( $quote['guests'] ?? null ) ? $quote['guests'] : [],
        ];
    }

    /**
     * The notes shown under the price once the picked dates are priced (the product page's
     * quote, the grouped page's total), from `sibooking_price_quote_notes`. Each one comes
     * back as {key, text}, plain text, at most five.
     *
     * @param array[] $lines   the priced lines (noteLine())
     * @param array   $context source (product | grouped), product_id (the page's product)
     * @return array[]
     */
    public static function notes( array $lines, array $context = [] ) {
        /**
         * Short notes shown under the price once the picked dates are priced, on the product
         * page and on a grouped product's page: what a plugin wants the customer to know about
         * this price, such as when it is paid. A note is plain text, or {key, text} (the key
         * names it, letters, digits and dashes); the page prints them under the price, in
         * order, and announces them politely. A note is not a price line: the total and its
         * breakdown stay as they are. Nothing in this plugin adds one.
         *
         * Each priced line is what the cart will hold: product_id (the variation for a
         * variation), quantity, total (the line's price for its quantity and party), start and
         * end (as the cart stores them) and guests.
         *
         * @since 1.0.13
         *
         * @param array   $notes   the notes so far (none)
         * @param array[] $lines   the priced lines (one on a product page, the chosen products on a grouped page)
         * @param array   $context source ('product' or 'grouped'), product_id (the page's product)
         */
        $notes = apply_filters( 'sibooking_price_quote_notes', [], $lines, $context );
        $out   = [];
        foreach ( is_array( $notes ) ? $notes : [] as $note ) {
            $text = is_array( $note ) ? ( $note['text'] ?? '' ) : $note;
            $text = is_scalar( $text ) ? trim( wp_strip_all_tags( (string) $text ) ) : '';
            if ( '' === $text ) {
                continue;
            }
            $key   = is_array( $note ) && isset( $note['key'] ) && is_scalar( $note['key'] ) ? sanitize_html_class( (string) $note['key'] ) : '';
            $out[] = [ 'key' => $key, 'text' => $text ];
            if ( count( $out ) >= 5 ) {
                break;
            }
        }
        return $out;
    }

    /** The longest rental a public quote prices, in days (MAX_DAYS, filter `sibooking_quote_max_days`). */
    public static function maxDays() {
        return (int) apply_filters( 'sibooking_quote_max_days', self::MAX_DAYS );
    }

    /** Days between two Y-m-d dates, or PHP_INT_MAX for something that is not a pair of dates. */
    public static function spanDays( $from, $to ) {
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $to ) ) {
            return 0; // quote() refuses these itself
        }
        return (int) abs( ( strtotime( $to . ' 00:00:00 UTC' ) - strtotime( $from . ' 00:00:00 UTC' ) ) / DAY_IN_SECONDS );
    }

    /**
     * Besides the total, the reply carries what the booking bar prints as the
     * breakdown: `days` / `hours` of the rental and `lines[]`, each
     * {label, amount, amount_html, kind: rate|discount|adjustment}. The rate
     * lines mirror PriceCalculation's own arithmetic (daily x days + hourly x
     * hours); whatever an add-on's engine adds on top of that is one
     * "adjustment" / "discount" line, so the lines always sum to the unit
     * price and the bar never shows a breakdown that disagrees with the total.
     *
     * With a party ($guests, Model\Guests shape) the party's extra lines (free infants, a
     * plugin's guest fees) come back as
     * `extra_lines`, printed after the quantity line, and are in the total: the whole
     * line is priced by PriceCalculation::linePrice(), the same call the cart makes.
     *
     * @return array{total: float, total_html: string, unit: float, unit_html: string, quantity: int, start: string, end: string, days: int, hours: float, lines: array, extra_lines: array, guests: array, length_unit: string, nights: int|null}|null
     */
    public static function quote( $productid, $from, $to, $fromtime = '', $totime = '', $quantity = 1, array $guests = [] ) {
        $product = $productid ? wc_get_product( $productid ) : null;
        if ( ! $product || ! sibooking_is_booking( $product ) ) {
            return null;
        }
        // a variation is priced by its product's rates and settings, as the cart prices it
        if ( $product->is_type( 'variation' ) && $product->get_parent_id() ) {
            $product = wc_get_product( $product->get_parent_id() );
            if ( ! $product ) {
                return null;
            }
        }
        if ( \Sibooking\Model\KitTypes::isContainer( $product ) ) {
            return null; // a kit (Model\KitTypes): the cart prices its parts' lines
        }
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
            return null;
        }
        if ( $guests ) {
            // the units the party takes, as the cart books them: its seats, or at least
            // the rooms it needs -- never whatever quantity the page happened to send
            $config = \Sibooking\Model\Guests::config( $product->get_id() );
            if ( \Sibooking\Model\Guests::MODE_OFF !== $config['mode'] ) {
                $party    = \Sibooking\Model\Guests::resolve( $config, $guests, $quantity );
                $quantity = \Sibooking\Model\Guests::unitsNeeded( $config, $party, $quantity );
            }
        }
        // a stay of nights is at least one night: the check-out day after the check-in day
        $nightly = \Sibooking\Model\Stay::nightly( $product->get_id() );
        if ( $nightly && \Sibooking\Model\Stay::nights( $from, $to ) < 1 ) {
            return null;
        }
        try {
            $start = $from . ( $fromtime !== '' ? ' ' . Carbon::parse( $fromtime )->format( 'H:i:s' ) : '' );
            if ( $totime !== '' ) {
                $end = $to . ' ' . Carbon::parse( $totime )->format( 'H:i:s' );
            } else {
                // date-only rentals run to the end of the last day when it is the same day, else to midnight (as the cart does)
                $end = Carbon::parse( $to )->diffInDays( Carbon::parse( $from ) ) < 1 ? $to . ' 23:59:00' : $to . ' 00:00:00';
            }
            if ( Carbon::parse( $end )->lessThan( Carbon::parse( $start ) ) ) {
                return null;
            }
            $dates = apply_filters( 'sibooking_adjustdates_beforeproductprice', [ 'start' => $start, 'end' => $end ], $product );
            $line  = ( new PriceCalculation() )->linePrice( $product->get_id(), $dates['start'], $dates['end'], $quantity, $guests, [ 'source' => 'quote' ] );
        } catch ( \Throwable $e ) {
            return null;
        }
        $unit  = (float) $line['unit'];
        $total = (float) $line['total'];
        $breakdown = self::breakdown( $product, $dates['start'], $dates['end'], $unit, $line['engine'] ?? null );
        // the length the customer reads is the length the price charged (B07): a rental the
        // engine priced by the day says the days it charged ("Also charge the return day": the
        // 1st to the 3rd is 3 days, else 2), never a count worked out beside the price
        if ( ( $line['engine'] ?? null ) instanceof \Sibooking\Vendor\SalesIgniter\RentalPricing\PriceResult ) {
            $charged = \Sibooking\Model\Pricing\Unified::chargedDays( $line );
            if ( ! $nightly && null !== $charged ) {
                $breakdown['days'] = $charged;
            }
        } elseif ( ! $nightly && '' === $totime && $to > $from && \Sibooking\Model\Pricing\ConfigFactory::countsReturnDay( $product->get_id() ) ) {
            // not priced by the engine (another plugin's price): the store's rule for the return day
            $breakdown['days'] = max( 1, \Sibooking\Model\Stay::nights( $from, $to ) ) + 1;
        }
        $extra = [];
        foreach ( $line['lines'] as $l ) {
            $amount  = round( (float) ( $l['amount'] ?? 0 ), 2 );
            $extra[] = [
                'label'       => (string) ( $l['label'] ?? '' ),
                'amount'      => $amount,
                'amount_html' => wc_price( $amount ),
                'kind'        => in_array( $l['kind'] ?? '', [ 'fee', 'discount' ], true ) ? $l['kind'] : ( $amount < 0 ? 'discount' : 'fee' ),
            ];
        }
        // what the total holds besides the rental itself, for the whole quantity: the booking fee
        // (a per-unit engine line) and the fees and discounts of the line (W08: "Total for your
        // dates" showed $5 more than the rental, with no word of the booking fee)
        $totalLines = [];
        foreach ( $breakdown['lines'] as $l ) {
            if ( 'fee' === ( $l['code'] ?? '' ) ) {
                $amount       = round( (float) $l['amount'] * max( 1, (int) $line['quantity'] ), 2 );
                $totalLines[] = [ 'label' => (string) $l['label'], 'amount' => $amount, 'amount_html' => wc_price( $amount ), 'kind' => 'fee' ];
            }
        }
        $totalLines = array_merge( $totalLines, $extra );
        return [
            'total'       => $total,
            'total_html'  => wc_price( $total ),
            'unit'        => $unit,
            'unit_html'   => wc_price( $unit ),
            'quantity'    => (int) $line['quantity'],
            'start'       => $dates['start'],
            'end'         => $dates['end'],
            'days'        => $breakdown['days'],
            'hours'       => $breakdown['hours'],
            'lines'       => $breakdown['lines'],
            'extra_lines' => $extra,
            // the booking fee for the whole quantity, then extra_lines: listed above the total
            'total_lines' => $totalLines,
            'guests'      => $line['guests'],
            'length_unit' => PriceHtml::lengthUnit( $product->get_id() ),
            // stays of nights (Model\Stay): the nights between the two dates, else null
            'nights'      => $nightly ? \Sibooking\Model\Stay::nights( $from, $to ) : null,
        ];
    }

    /**
     * @return array{days:int, hours:float, lines:array}
     */
    public static function breakdown( $product, $start, $end, $unit, $engine = null ) {
        $id      = $product->get_id();
        $from    = Carbon::parse( $start );
        $to      = Carbon::parse( $end );
        $minutes = max( 0, $from->diffInMinutes( $to ) );
        $hours   = round( $minutes / 60, 2 );
        $days    = $minutes >= 1440 ? (int) ceil( $minutes / 1440 ) : ( $minutes > 0 ? 1 : 0 );
        $lines   = [];
        $html    = new PriceHtml();
        $line    = function ( $label, $amount, $kind = 'rate' ) {
            // settled: legacy pricing's rate lines (an hour and a half at 6.67 is 10.004999999999999) show the same cent on PHP 8.4 as on 8.1 to 8.3
            $amount = Money::settle( $amount );
            return [ 'label' => $label, 'amount' => round( $amount, 2 ), 'amount_html' => wc_price( $amount ), 'kind' => $kind ];
        };
        $lengthUnit = PriceHtml::lengthUnit( $id );
        $nDays  = function ( $n ) use ( $lengthUnit ) { return PriceHtml::lengthText( $n, $lengthUnit ); };
        $nHours = function ( $h ) { return sprintf( /* translators: %s: hours */ _n( '%s hour', '%s hours', (int) ceil( $h ), 'sales-igniter-rentals-bookings-lite' ), rtrim( rtrim( number_format( $h, 2, '.', '' ), '0' ), '.' ) ); };

        if ( $engine instanceof \Sibooking\Vendor\SalesIgniter\RentalPricing\PriceResult ) {
            // unified pricing: the engine's own lines (Model\Pricing\Unified::breakdownLines())
            $addon = \Sibooking\Model\Pricing\Unified::breakdownLines( $engine, $id, $line );
        } else {
            /**
             * Lets an add-on supply the breakdown lines for its own pricing (price
             * points, say). Each line is {label, amount,
             * amount_html, kind}; null leaves the daily / hourly lines below. Not run
             * under unified pricing: the engine's lines are the breakdown.
             *
             * @param array|null  $lines
             * @param \WC_Product $product
             * @param int         $minutes length of the rental
             * @param callable    $line    builds a line: ( $label, $amount, $kind = 'rate' )
             * @param string      $start   the rental's start, Y-m-d H:i:s
             * @param string      $end     its end
             * @param float       $unit    the unit price the lines add up to
             * @deprecated legacy pricing: use the unified engine; kept for debugging client price complaints. Runs only while "Use legacy pricing (deprecated)" is on (Model\Pricing\Unified::legacy()).
             */
            $addon = apply_filters( 'sibooking_price_breakdown_lines', null, $product, $minutes, $line, $start, $end, (float) $unit );
        }
        if ( is_array( $addon ) ) {
            $lines = $addon;
        } else {
            // the legacy pricing code's daily / hourly lines (deprecated: use the unified engine; kept
            // for debugging client price complaints; reached only while legacy pricing is on)
            $rates  = \Sibooking\Model\PriceTypes::rates( $id );
            $daily  = $rates['daily'];
            $hourly = $rates['hourly'];
            $totalDays = $minutes / 1440;
            $left      = $minutes;
            if ( $daily !== '' && $daily !== null && $daily !== false && (float) $daily > 0 ) {
                // as PriceCalculation::calculateRegularPriceRule(): whole days, rounded up when there is no hourly price
                $d = ( empty( $hourly ) && floor( $totalDays ) != $totalDays ) ? ceil( $totalDays ) : round( $totalDays );
                if ( $d > 0 ) {
                    $lines[] = $line( sprintf( '%1$s × %2$s', $nDays( (int) $d ), PriceHtml::priceText( $daily ) ), $d * (float) $daily );
                    $left = max( 0, $minutes - $d * 1440 );
                }
            }
            if ( ! empty( $hourly ) && $left >= 60 ) {
                $h = $left / 60;
                $lines[] = $line( sprintf( '%1$s × %2$s', $nHours( $h ), PriceHtml::priceText( $hourly ) ), $h * (float) $hourly );
            }
        }
        /**
         * Lines an add-on accounts for inside the unit price on top of the rate lines
         * above -- a location's price adjustment, a one-way fee -- each built with
         * $line( $label, $amount, $kind ). They are listed before the catch-all
         * adjustment line, which then covers only what nobody named, so the lines
         * still sum to the unit price. Nothing in this plugin listens.
         *
         * @param array[]     $extra   lines to append
         * @param \WC_Product $product
         * @param string      $start
         * @param string      $end
         * @param float       $unit    the unit price the lines must add up to
         * @param callable    $line    builds a line: ( $label, $amount, $kind = 'rate' )
         */
        $extra = apply_filters( 'sibooking_price_breakdown_extra_lines', [], $product, $start, $end, (float) $unit, $line );
        foreach ( is_array( $extra ) ? $extra : [] as $l ) {
            if ( is_array( $l ) && isset( $l['label'], $l['amount'] ) ) {
                $lines[] = $l;
            }
        }
        $sum  = 0.0;
        foreach ( $lines as $l ) {
            $sum += $l['amount'];
        }
        $diff = round( (float) $unit - $sum, 2 );
        if ( abs( $diff ) >= 0.005 ) {
            if ( ! $lines ) {
                $lines[] = $line( __( 'Rental', 'sales-igniter-rentals-bookings-lite' ), $diff );
            } else {
                $lines[] = $line( $diff < 0 ? __( 'Discount', 'sales-igniter-rentals-bookings-lite' ) : __( 'Rate adjustment', 'sales-igniter-rentals-bookings-lite' ), $diff, $diff < 0 ? 'discount' : 'adjustment' );
            }
        }
        return [ 'days' => $days, 'hours' => $hours, 'lines' => $lines ];
    }
}
