<?php

namespace Sibooking\Model;

use Sibooking\Vendor\Carbon\Carbon;

/**
 * Availability day by day: the rentable products a report lists, and for one product the
 * units booked and free on each of a list of days, from the bookings table (the same
 * engine the calendar uses). The Inventory Report builds its grid from this; another
 * plugin's report reads it through Sibooking\Api.
 *
 * No init(): InitLoader skips it.
 */
class DailyAvailability {

    /**
     * One page of the rentable products (simple and variable, plus each variable
     * product's stock-managed variations right after it).
     *
     * @param array $filter search, start (offset), length (0 = 25, -1 = all), vendorid,
     *                      product_ids, product_categories, order (asc | desc)
     * @return array{products: \WC_Product[], total: int}
     */
    public static function products( array $filter ) {
        $search = ! empty( $filter['search'] ) ? (string) $filter['search'] : null;
        $offset = isset( $filter['start'] ) ? absint( $filter['start'] ) : 0;
        $limit  = isset( $filter['length'] ) ? (int) $filter['length'] : 25;
        if ( 0 === $limit ) {
            $limit = 25;
        }
        $args = [
            'type'                => [ 'simple', 'variable' ],
            'status'              => 'publish',
            'category'            => array_values( array_filter( array_map( 'absint', (array) ( $filter['product_categories'] ?? [] ) ) ) ) ?: null,
            'include'             => array_values( array_filter( array_map( 'absint', (array) ( $filter['product_ids'] ?? [] ) ) ) ) ?: null,
            'offset'              => $offset,
            'limit'               => $limit,
            'paginate'            => true,
            'orderby'             => 'name',
            'order'               => strtoupper( (string) ( $filter['order'] ?? 'ASC' ) ) === 'DESC' ? 'DESC' : 'ASC',
            'sibooking_isbooking' => '1',
            'sibooking_search'    => $search,
            // null means every author; a vendor sees only their own products
            'author'              => ! empty( $filter['vendorid'] ) ? (int) $filter['vendorid'] : null,
        ];
        $results  = wc_get_products( $args );
        $products = [];
        $total    = (int) $results->total;
        foreach ( $results->products as $product ) {
            $products[] = $product;
            if ( $product->is_type( 'variable' ) ) {
                foreach ( $product->get_available_variations() as $variation ) {
                    $productVar = wc_get_product( $variation['variation_id'] );
                    if ( $productVar && $productVar->get_manage_stock() ) {
                        $products[] = $productVar;
                        $total++;
                    }
                }
            }
        }
        return [ 'products' => $products, 'total' => $total ];
    }

    /**
     * Units booked and free on each day, the number of rentals touching it, and the
     * bookings that end within the days.
     *
     * @param \WC_Product $product
     * @param string[]    $dates   consecutive Y-m-d days
     * @return array{capacity: int|null, days: array[], due_back: int}
     *         days: one [ qty (free, null = stock not managed), booked, total, rentals ] per date
     */
    public static function forProduct( $product, array $dates ) {
        $out = [ 'capacity' => null, 'days' => [], 'due_back' => 0 ];
        if ( ! $product || ! $dates ) {
            return $out;
        }
        $pid      = $product->get_id();
        $manages  = $product->get_manage_stock() === true || $product->get_manage_stock() === 'yes';
        $capacity = $manages ? (int) $product->get_stock_quantity() : null;
        $from     = reset( $dates ) . ' 00:00:00';
        $to       = ( new Carbon( end( $dates ) . ' 00:00:00' ) )->addDay()->format( 'Y-m-d H:i:s' );

        // one booking query and one inventory-array read per product, reused per day
        $bookings  = ( new Bookings() )->getBookingsForProductInRange( $pid, $from, $to );
        $inventory = ( new InventoryArray() )->getInventoryArrayForProductId( $pid );
        $engine    = new Inventory();

        foreach ( $dates as $ymd ) {
            $dayStart = $ymd . ' 00:00:00';
            $dayEnd   = $ymd . ' 23:59:00';
            $booked   = $engine->getBookedQty( $pid, $dayStart, $dayEnd, [], $inventory );
            $rentals  = 0;
            foreach ( $bookings as $booking ) {
                // a stay of nights is not counted on its check-out day (Model\Stay::onDay())
                if ( Stay::onDay( $booking, $dayStart, $dayEnd ) ) {
                    $rentals++;
                }
            }
            $out['days'][] = [
                'qty'     => $capacity === null ? null : $capacity - $booked,
                'booked'  => $booked,
                'total'   => $capacity,
                'rentals' => $rentals,
            ];
        }
        foreach ( $bookings as $booking ) {
            if ( $booking->end_datetime >= $from && $booking->end_datetime < $to ) {
                $out['due_back']++;
            }
        }
        $out['capacity'] = $capacity;
        return $out;
    }

    /**
     * Which of the days are store-wide closed days that apply to both the start and the
     * end of a rental (per-product closed days are not considered).
     *
     * @param string[] $dates consecutive Y-m-d days
     * @return string[] Y-m-d
     */
    public static function storeClosedDays( array $dates ) {
        if ( ! $dates ) {
            return [];
        }
        $start  = new Carbon( reset( $dates ) . ' 00:00:00' );
        $end    = ( new Carbon( end( $dates ) . ' 00:00:00' ) )->addDay();
        $closed = [];
        $rules  = Config::option( 'sibooking_store_closed_days_holidays' );
        if ( ! is_array( $rules ) ) {
            return [];
        }
        $dd = new DisabledDates();
        foreach ( $rules as $rule ) {
            if ( isset( $rule['applies_to'] ) && $rule['applies_to'] !== 'both' ) {
                continue;
            }
            if ( empty( $rule['from'] ) || empty( $rule['to'] ) || empty( $rule['repeats'] ) ) {
                continue;
            }
            foreach ( $dd->calculateRepeatDates( $rule, true ) as $period ) {
                $from = Carbon::parse( $period['from'] )->startOfDay();
                $to   = Carbon::parse( $period['to'] )->endOfDay();
                if ( $to < $start || $from >= $end ) {
                    continue;
                }
                $cursor = $from->copy();
                while ( $cursor <= $to ) {
                    if ( $cursor >= $start && $cursor < $end ) {
                        $closed[ $cursor->format( 'Y-m-d' ) ] = true;
                    }
                    $cursor->addDay();
                }
            }
        }
        return array_keys( $closed );
    }
}
