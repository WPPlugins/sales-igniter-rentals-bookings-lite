<?php

namespace Sibooking\Model;

use Sibooking\Vendor\Carbon\Carbon;

class Bookings {

    // phpcs:disable WordPress.DB.DirectDatabaseQuery -- the repository for the plugin's own bookings table; its rows change with every booking, so nothing here is cached
    //
    // Direct queries, on purpose: this class is the repository for the plugin's own
    // bookings table ({prefix}sibooking_bookings), which no WordPress API reads. Nothing
    // is cached, because availability changes with every order.
    //
    // Every query below is one literal string handed to $wpdb->prepare(): table names
    // through %i, every value through %d / %s, an IN () list as one %d per id built
    // inline. An optional filter is written into the literal as "( <off> OR <test> )",
    // with the switch passed as a value -- MariaDB / MySQL fold the constant half away,
    // so the index use is the same as a hand-built WHERE. A date test that is off still
    // gets a real datetime (SqlDate::OFF), never '': MySQL 8 refuses the whole statement
    // when a datetime column meets '', switch or no switch (RBS-1010), and every read
    // goes through checked() / DbRead::checked(), which log a refused one.

    public function init() {

    }

    /** @return string the bookings table name with prefix */
    private function table() {
        global $wpdb;
        return $wpdb->prefix . 'sibooking_bookings';
    }

    /**
     * Every booking row at once.
     *
     * @deprecated 1.0.13 Read the table a page at a time with bookingsAfter() (DEAD-03).
     *
     * @return object[]
     */
    public function getAllBookings(){
        _deprecated_function( __METHOD__, '1.0.13', __CLASS__ . '::bookingsAfter()' );
        global $wpdb;
        // Own table, prepared, not cached (see the note at the top of this class).
        return \Sibooking\Model\DbRead::checked( 'Bookings::getAllBookings', $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $this->table() ) ) );
    }

    /**
     * One page of booking rows in id order, for a reader that walks the whole table
     * without holding all of it at once (the ICS feed). With $endsFrom (1.0.26), only the rows
     * that hold stock (is_booked 1, delete_status 0) and end on or after that moment: the feed
     * read every row ever written, released ones included, on every poll.
     *
     * @param int         $afterId  the last booking_id of the previous page (0 for the first)
     * @param int         $limit    rows per page
     * @param string|null $endsFrom 'Y-m-d H:i:s' site time, or null for every row
     * @return object[]
     */
    public function bookingsAfter( $afterId, $limit = 500, $endsFrom = null ) {
        global $wpdb;
        // switched off with a real datetime (MySQL 8 refuses '' against a datetime column, SqlDate)
        $window = null === $endsFrom ? [ 0, SqlDate::OFF ] : [ 1, SqlDate::value( (string) $endsFrom ) ?? SqlDate::OFF ];
        // Own table, prepared, not cached (see the note at the top of this class).
        return (array) \Sibooking\Model\DbRead::checked( 'Bookings::bookingsAfter', $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM %i WHERE booking_id > %d AND ( %d = 0 OR ( is_booked = 1 AND delete_status = 0 AND end_datetime >= %s ) ) ORDER BY booking_id ASC LIMIT %d',
            $this->table(),
            max( 0, (int) $afterId ),
            $window[0],
            $window[1],
            max( 1, (int) $limit )
        ) ) );
    }

    /**
     * Reservations for one product as [ 's', 'e', 'q', 't', 'b' ] rows ready for
     * InventoryArray::buildInventoryArrayFromReservations() (`b`: the booking id, on rows
     * from a booking). Uses the with-buffer dates
     * (turnover time is part of the reservation), only live rows, and when a window is
     * given only the rows that overlap it.
     *
     * @param int         $productId
     * @param string|null $start             Y-m-d H:i[:s]
     * @param string|null $end               Y-m-d H:i[:s]
     * @param int[]       $excludeOrderIds
     * @param int         $excludeBookingId
     * @param bool        $withoutBuffers    the rentals' stored own dates instead (start_datetime /
     *                                       end_datetime). The window still matches the with-buffer
     *                                       dates. Mind that a date-only rental stores its return
     *                                       day at 00:00 there though it holds that day (so
     *                                       Ajax\Calendar's preparation days no longer read them).
     * @return array
     */
    public function getReservationsForProduct($productId, $start = null, $end = null, array $excludeOrderIds = [], $excludeBookingId = 0, $withoutBuffers = false) {
        global $wpdb;
        // The window as real datetimes. Without one (or with half of one) every row counts,
        // and the window's test gets a real datetime anyway: MySQL 8 refuses the whole
        // statement over '' even with the test switched off (RBS-1010), and every
        // availability read then saw no bookings at all. A bound that is not a date counts
        // as no window, which counts more rows, never fewer.
        $from     = null === $start ? null : SqlDate::value( is_object( $start ) && method_exists( $start, '__toString' ) ? (string) $start : $start );
        $to       = null === $end ? null : SqlDate::value( is_object( $end ) && method_exists( $end, '__toString' ) ? (string) $end : $end );
        $inWindow = ( null !== $from && null !== $to ) ? 1 : 0;
        if ( ! $inWindow && ( ( null !== $start && null === $from ) || ( null !== $end && null === $to ) ) ) {
            Log::warning( 'An availability read was given a window that is not a date: every booking of the product counts', [
                'product_id' => (int) $productId,
                'start'      => is_scalar( $start ) ? (string) $start : gettype( $start ),
                'end'        => is_scalar( $end ) ? (string) $end : gettype( $end ),
            ] );
        }
        $excludeOrderIds = array_values(array_filter(array_map('intval', $excludeOrderIds)));
        // the rows that share this product's pool of stock: a variation with its own
        // stock, a parent's pool, or a plain product (Model\StockPool, review DATA-03)
        $scope   = StockPool::scope( (int) $productId, self::hasVariationColumn() );
        $orders  = $excludeOrderIds ? $excludeOrderIds : [ 0 ];
        if ( self::hasVariationColumn() ) {
            // Own table, prepared, not cached (see the note at the top of this class).
            $rows = self::checked( 'reservations', $wpdb->get_results( $wpdb->prepare(
                'SELECT booking_id, start_with_buffer_datetime, end_with_buffer_datetime, start_datetime, end_datetime, quantity FROM %i
                  WHERE ( product_id IN (' . implode( ',', array_fill( 0, count( $scope['ids'] ), '%d' ) ) . ')
                          OR ( product_id = %d
                               AND ( ( %d = 1 AND ( variation_id IN (' . implode( ',', array_fill( 0, count( $scope['variations'] ), '%d' ) ) . ') OR ( variation_id = 0 AND COALESCE( order_id, 0 ) = 0 ) ) )
                                  OR ( %d = 2 AND variation_id NOT IN (' . implode( ',', array_fill( 0, count( $scope['exclude'] ), '%d' ) ) . ') ) ) ) )
                    AND is_booked = 1 AND delete_status = 0 AND booking_id <> %d
                    AND ( %d = 0 OR ( start_with_buffer_datetime < %s AND end_with_buffer_datetime > %s ) )
                    AND ( %d = 0 OR order_id NOT IN (' . implode( ',', array_fill( 0, count( $orders ), '%d' ) ) . ') )
                  ORDER BY start_with_buffer_datetime ASC',
                array_merge(
                    [ $this->table() ],
                    $scope['ids'],
                    [ $scope['parent'], $scope['mode'] ],
                    $scope['variations'],
                    [ $scope['mode'] ],
                    $scope['exclude'],
                    [ (int) $excludeBookingId, $inWindow, $inWindow ? $to : SqlDate::OFF, $inWindow ? $from : SqlDate::OFF, count( $excludeOrderIds ) ],
                    $orders
                )
            ) ) );
        } else {
            $rows = self::checked( 'reservations', $wpdb->get_results( $wpdb->prepare(
                'SELECT booking_id, start_with_buffer_datetime, end_with_buffer_datetime, start_datetime, end_datetime, quantity FROM %i
                  WHERE product_id IN (' . implode( ',', array_fill( 0, count( $scope['ids'] ), '%d' ) ) . ')
                    AND is_booked = 1 AND delete_status = 0 AND booking_id <> %d
                    AND ( %d = 0 OR ( start_with_buffer_datetime < %s AND end_with_buffer_datetime > %s ) )
                    AND ( %d = 0 OR order_id NOT IN (' . implode( ',', array_fill( 0, count( $orders ), '%d' ) ) . ') )
                  ORDER BY start_with_buffer_datetime ASC',
                array_merge(
                    [ $this->table() ],
                    $scope['ids'],
                    [ (int) $excludeBookingId, $inWindow, $inWindow ? $to : SqlDate::OFF, $inWindow ? $from : SqlDate::OFF, count( $excludeOrderIds ) ],
                    $orders
                )
            ) ) );
        }
        // rows booked on a kit's container alone hold its parts (Model\KitHolds): a row on a bundle
        // with no lines of its parts takes the units its fixed parts would. They go through the same
        // seam below as the part's own rows, so an add-on that narrows them (by location) narrows these too.
        $held  = KitHolds::reservationsFor( (int) $productId, $start, $end, $excludeOrderIds, (int) $excludeBookingId, $withoutBuffers );
        $found = array_map( static function ( $row ) {
            return (int) $row->booking_id;
        }, (array) $rows );
        foreach ( $held as $h ) {
            $found[] = (int) $h['b'];
        }
        $found = array_values( array_unique( $found ) );
        /**
         * Say which of the bookings this read found count against the product's stock,
         * for an add-on that splits one product's stock (between locations, say): answer
         * with the booking ids to keep. Every availability read goes through here: the
         * calendars, add-to-cart validation, the order-date editor and the REST checks.
         * Nothing in this plugin listens, so without an add-on every row counts. (An
         * answer, never SQL: the query above stays one prepared literal.)
         *
         * @since 1.0.9
         *
         * @param int[]       $bookingIds the bookings the read found
         * @param int         $productId
         * @param string|null $start
         * @param string|null $end
         */
        $keep  = apply_filters( 'sibooking_reservations_counted', $found, (int) $productId, $start, $end );
        if ( is_array( $keep ) && $keep !== $found ) {
            $keep = array_flip( array_map( 'intval', $keep ) );
            $rows = array_filter( (array) $rows, static function ( $row ) use ( $keep ) {
                return isset( $keep[ (int) $row->booking_id ] );
            } );
            $held = array_filter( $held, static function ( $h ) use ( $keep ) {
                return isset( $keep[ (int) $h['b'] ] );
            } );
        }
        $out = [];
        foreach ((array) $rows as $row) {
            $out[] = [
                's' => $withoutBuffers && $row->start_datetime ? $row->start_datetime : $row->start_with_buffer_datetime,
                'e' => $withoutBuffers && $row->end_datetime ? $row->end_datetime : $row->end_with_buffer_datetime,
                'q' => (int) $row->quantity,
                't' => 'o',
                'b' => (int) $row->booking_id,
            ];
        }
        if ( $held ) {
            $out = array_merge( $out, $held );
            usort( $out, static function ( $a, $b ) {
                return strcmp( (string) $a['s'], (string) $b['s'] );
            } );
        }
        // days closed "for stays": nothing may be rented over them, so they count as sold out
        // (every reader of this method -- calendars, validation, the cart check, REST -- then
        // refuses a rental covering them; a stay may still check out on one)
        $out = self::withClosedNights($out, (int) $productId, $start, $end);
        /**
         * Replace or extend the reservations an availability read counts, for an add-on
         * whose answer is not a subset of this table (a one-way rental leaves one place
         * and arrives at another, so a location's balance also rises). Each row is
         * [ 's' => start, 'e' => end, 'q' => quantity, 't' => type ], site time, sorted by
         * start; a row from a booking also says which, `b` => booking id (since 1.0.23: a
         * closed night or an add-on's own row has none). Nothing in this plugin listens, so
         * without an add-on the rows are exactly the query's.
         *
         * @since 1.0.9
         *
         * @param array       $out             the rows
         * @param int         $productId
         * @param string|null $start
         * @param string|null $end
         * @param int[]       $excludeOrderIds orders the read leaves out (the order-date editor's own)
         * @param int         $excludeBookingId
         */
        $filtered = apply_filters('sibooking_reservations', $out, (int) $productId, $start, $end, $excludeOrderIds, (int) $excludeBookingId);
        return is_array($filtered) ? array_values($filtered) : $out;
    }



    /** A quantity no stock reaches: a closed night is sold out whatever the stock. */
    const CLOSED_QUANTITY = 1000000;

    /**
     * The product's closures that apply to "stays" (the night itself: nothing may be
     * rented across it), as reservations of every unit, sorted into the rows.
     *
     * @param array[]     $rows
     * @param int         $productId
     * @param string|null $start
     * @param string|null $end
     * @return array[]
     */
    private static function withClosedNights(array $rows, $productId, $start, $end) {
        $settingsId = Guests::fieldsId($productId);
        $closed = (new DisabledDates())->get_disabled_dates_by_product($settingsId, true, 'stays');
        if (!$closed) {
            return $rows;
        }
        foreach ($closed as $c) {
            if (empty($c['from']) || empty($c['to'])) {
                continue;
            }
            $s = substr((string) $c['from'], 0, 10) . ' 00:00:00';
            $e = gmdate('Y-m-d', strtotime(substr((string) $c['to'], 0, 10) . ' +1 day')) . ' 00:00:00';
            if ($start !== null && $end !== null && !($s < $end && $e > $start)) {
                continue;
            }
            $rows[] = ['s' => $s, 'e' => $e, 'q' => self::CLOSED_QUANTITY, 't' => 'c'];
        }
        usort($rows, static function ($a, $b) {
            return strcmp((string) $a['s'], (string) $b['s']);
        });
        return $rows;
    }

    /**
     * One page of bookings for the admin list. Filters: s (order id / product / customer
     * name via the order's billing name), state (a filter of Model\BookingStates::tabs()).
     */
    public function getBookings($args) {
        $args = wp_parse_args( $args, [ 'number' => 20, 'offset' => 0, 'orderby' => 'booking_id', 'order' => 'DESC', 's' => '', 'state' => '' ] );
        // the list's own filters only, as before; query() is the one that takes the rest
        return $this->filtered( 'rows', array_intersect_key( $args, array_flip( [ 'number', 'offset', 'orderby', 'order', 's', 'state' ] ) ) );
    }

    /**
     * Total bookings matching getBookings()'s filters -- the list table's pagination
     * needs the full count, not the size of the current page.
     */
    public function getBookingsCount($args = []) {
        $args = wp_parse_args( $args, [ 's' => '', 'state' => '' ] );
        return (int) $this->filtered( 'count', array_intersect_key( $args, array_flip( [ 's', 'state' ] ) ) );
    }

    /**
     * The booking states the list filters by: state => [ label, pill ] (pill: up | out |
     * bad | done, the Format::pill() kinds). This plugin's are Upcoming and Out, from the
     * dates; `sibooking_booking_states` adds others (Model\BookingStates).
     *
     * @return array<string, array{label: string, pill: string}>
     */
    public static function listStates() {
        return BookingStates::tabs();
    }

    /**
     * Counts per state, for the filter segments on the bookings list.
     *
     * @param string[]|null $states the states to count (default: every filter of listStates())
     */
    public function getBookingsStateCounts( ?array $states = null ) {
        $tabs = array_keys( self::listStates() );
        $out  = [];
        foreach ( null === $states ? $tabs : array_intersect( $states, $tabs ) as $state ) {
            $out[$state] = $this->getBookingsCount(['state' => $state]);
        }
        $out['all'] = $this->getBookingsCount();
        return $out;
    }

    /**
     * The one query behind getBookings(), getBookingsCount(), query() and
     * ordersInRange(). Every filter is always in the SQL and is switched off by its
     * value (see filterValues()), so the statement itself never changes shape. A state
     * filter (Model\BookingStates::filter()) is its dates test, its booked test (whether the
     * booking holds stock, 1.0.26) plus its booking-id lists.
     *
     * @param string $what rows | count | orders | order_count
     * @param array  $args number, offset, orderby, order, s, state, product_id,
     *                     order_id, after, before, is_booked, with_order
     * @return mixed rows for rows / orders, an int-like string for the counts
     */
    private function filtered( $what, array $args ) {
        global $wpdb;
        $tables = [ $this->table(), $wpdb->posts ];
        // the state filter (Model\BookingStates): its dates and its three id lists
        $st     = BookingStates::filter( isset( $args['state'] ) && is_scalar( $args['state'] ) ? (string) $args['state'] : '', current_time( 'mysql' ) );
        $values = $this->filterValues( $args, $st );
        $dir    = isset( $args['order'] ) && is_scalar( $args['order'] ) ? strtoupper( (string) $args['order'] ) : '';
        // the two defaults differ and always have: a list of bookings is newest first
        // unless ASC is asked for, a list of orders is by first start unless DESC is
        $asc    = in_array( $what, [ 'orders', 'order_count' ], true ) ? ( 'DESC' === $dir ? 0 : 1 ) : ( 'ASC' === $dir ? 1 : 0 );
        $page   = [ (int) ( $args['offset'] ?? 0 ), (int) ( $args['number'] ?? 20 ) ];
        // an add-on's narrowing by booking id (listScope()): two IN () lists, one %d per
        // id, built inline in each literal below
        list( $inOn, $inIds, $notOn, $notIds ) = $this->listScope( $args );
        $values = array_merge( $values, [ $inOn ], $inIds, [ $notOn ], $notIds );

        if ( 'count' === $what ) {
            // Own table, prepared, not cached (see the note at the top of this class).
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the values come as one array, built by filterValues() and listScope() in placeholder order
            return self::checked( 'bookings list (' . $what . ')', $wpdb->get_var( $wpdb->prepare(
                'SELECT COUNT(*) FROM %i b LEFT JOIN %i p ON p.ID = b.product_id
                  WHERE ( %s = \'\' OR b.order_id LIKE %s OR p.post_title LIKE %s OR b.notes LIKE %s )
                    AND ( %s = \'\'
                       OR ( ( %d = 0 OR ( %d = 1 AND b.start_datetime >= %s ) OR ( %d = 2 AND b.start_datetime < %s AND b.end_datetime >= %s ) OR ( %d = 3 AND b.end_datetime < %s ) )
                            AND ( %d = 0 OR ( %d = 1 AND b.is_booked = 1 AND b.delete_status = 0 ) OR ( %d = 2 AND ( b.is_booked = 0 OR b.delete_status = 1 ) ) )
                            AND ( %d = 0 OR b.booking_id IN (' . implode( ',', array_fill( 0, count( $st['in'][1] ), '%d' ) ) . ') )
                            AND ( %d = 0 OR b.booking_id NOT IN (' . implode( ',', array_fill( 0, count( $st['not_in'][1] ), '%d' ) ) . ') ) )
                       OR ( %d = 1 AND b.booking_id IN (' . implode( ',', array_fill( 0, count( $st['or_in'][1] ), '%d' ) ) . ') ) )
                    AND ( %d = 0 OR b.product_id = %d )
                    AND ( %d = 0 OR b.order_id = %d )
                    AND ( %d = 0 OR b.end_with_buffer_datetime > %s )
                    AND ( %d = 0 OR b.start_with_buffer_datetime < %s )
                    AND ( %d < 0 OR b.is_booked = %d )
                    AND ( %d = 0 OR b.order_id > 0 )
                    AND ( %d = 0 OR b.booking_id IN (' . implode( ',', array_fill( 0, count( $inIds ), '%d' ) ) . ') )
                    AND ( %d = 0 OR b.booking_id NOT IN (' . implode( ',', array_fill( 0, count( $notIds ), '%d' ) ) . ') )',
                array_merge( $tables, $values )
            ) ) );
        }
        if ( 'order_count' === $what ) {
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the values come as one array, built by filterValues() and listScope() in placeholder order
            return self::checked( 'bookings list (' . $what . ')', $wpdb->get_var( $wpdb->prepare(
                'SELECT COUNT(DISTINCT b.order_id) FROM %i b LEFT JOIN %i p ON p.ID = b.product_id
                  WHERE ( %s = \'\' OR b.order_id LIKE %s OR p.post_title LIKE %s OR b.notes LIKE %s )
                    AND ( %s = \'\'
                       OR ( ( %d = 0 OR ( %d = 1 AND b.start_datetime >= %s ) OR ( %d = 2 AND b.start_datetime < %s AND b.end_datetime >= %s ) OR ( %d = 3 AND b.end_datetime < %s ) )
                            AND ( %d = 0 OR ( %d = 1 AND b.is_booked = 1 AND b.delete_status = 0 ) OR ( %d = 2 AND ( b.is_booked = 0 OR b.delete_status = 1 ) ) )
                            AND ( %d = 0 OR b.booking_id IN (' . implode( ',', array_fill( 0, count( $st['in'][1] ), '%d' ) ) . ') )
                            AND ( %d = 0 OR b.booking_id NOT IN (' . implode( ',', array_fill( 0, count( $st['not_in'][1] ), '%d' ) ) . ') ) )
                       OR ( %d = 1 AND b.booking_id IN (' . implode( ',', array_fill( 0, count( $st['or_in'][1] ), '%d' ) ) . ') ) )
                    AND ( %d = 0 OR b.product_id = %d )
                    AND ( %d = 0 OR b.order_id = %d )
                    AND ( %d = 0 OR b.end_with_buffer_datetime > %s )
                    AND ( %d = 0 OR b.start_with_buffer_datetime < %s )
                    AND ( %d < 0 OR b.is_booked = %d )
                    AND ( %d = 0 OR b.order_id > 0 )
                    AND ( %d = 0 OR b.booking_id IN (' . implode( ',', array_fill( 0, count( $inIds ), '%d' ) ) . ') )
                    AND ( %d = 0 OR b.booking_id NOT IN (' . implode( ',', array_fill( 0, count( $notIds ), '%d' ) ) . ') )',
                array_merge( $tables, $values )
            ) ) );
        }
        if ( 'orders' === $what ) {
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the values come as one array, built by filterValues() and listScope() in placeholder order
            return self::checked( 'bookings list (' . $what . ')', $wpdb->get_results( $wpdb->prepare(
                'SELECT b.order_id, MIN(b.start_datetime) AS first_start FROM %i b LEFT JOIN %i p ON p.ID = b.product_id
                  WHERE ( %s = \'\' OR b.order_id LIKE %s OR p.post_title LIKE %s OR b.notes LIKE %s )
                    AND ( %s = \'\'
                       OR ( ( %d = 0 OR ( %d = 1 AND b.start_datetime >= %s ) OR ( %d = 2 AND b.start_datetime < %s AND b.end_datetime >= %s ) OR ( %d = 3 AND b.end_datetime < %s ) )
                            AND ( %d = 0 OR ( %d = 1 AND b.is_booked = 1 AND b.delete_status = 0 ) OR ( %d = 2 AND ( b.is_booked = 0 OR b.delete_status = 1 ) ) )
                            AND ( %d = 0 OR b.booking_id IN (' . implode( ',', array_fill( 0, count( $st['in'][1] ), '%d' ) ) . ') )
                            AND ( %d = 0 OR b.booking_id NOT IN (' . implode( ',', array_fill( 0, count( $st['not_in'][1] ), '%d' ) ) . ') ) )
                       OR ( %d = 1 AND b.booking_id IN (' . implode( ',', array_fill( 0, count( $st['or_in'][1] ), '%d' ) ) . ') ) )
                    AND ( %d = 0 OR b.product_id = %d )
                    AND ( %d = 0 OR b.order_id = %d )
                    AND ( %d = 0 OR b.end_with_buffer_datetime > %s )
                    AND ( %d = 0 OR b.start_with_buffer_datetime < %s )
                    AND ( %d < 0 OR b.is_booked = %d )
                    AND ( %d = 0 OR b.order_id > 0 )
                    AND ( %d = 0 OR b.booking_id IN (' . implode( ',', array_fill( 0, count( $inIds ), '%d' ) ) . ') )
                    AND ( %d = 0 OR b.booking_id NOT IN (' . implode( ',', array_fill( 0, count( $notIds ), '%d' ) ) . ') )
                  GROUP BY b.order_id
                  ORDER BY CASE WHEN %d = 1 THEN MIN(b.start_datetime) END ASC, CASE WHEN %d = 0 THEN MIN(b.start_datetime) END DESC, b.order_id ASC
                  LIMIT %d, %d',
                array_merge( $tables, $values, [ $asc, $asc ], $page )
            ) ) );
        }
        // rows: ORDER BY one of the whitelisted columns (%i), in the asked direction
        $allowed = [ 'booking_id', 'start_datetime', 'end_datetime', 'product_id', 'quantity', 'order_id' ];
        $orderby = in_array( $args['orderby'] ?? '', $allowed, true ) ? $args['orderby'] : 'booking_id';
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the values come as one array, built by filterValues() and listScope() in placeholder order
        return self::checked( 'bookings list (' . $what . ')', $wpdb->get_results( $wpdb->prepare(
            'SELECT b.*, p.post_title AS product_name FROM %i b LEFT JOIN %i p ON p.ID = b.product_id
              WHERE ( %s = \'\' OR b.order_id LIKE %s OR p.post_title LIKE %s OR b.notes LIKE %s )
                AND ( %s = \'\'
                   OR ( ( %d = 0 OR ( %d = 1 AND b.start_datetime >= %s ) OR ( %d = 2 AND b.start_datetime < %s AND b.end_datetime >= %s ) OR ( %d = 3 AND b.end_datetime < %s ) )
                        AND ( %d = 0 OR ( %d = 1 AND b.is_booked = 1 AND b.delete_status = 0 ) OR ( %d = 2 AND ( b.is_booked = 0 OR b.delete_status = 1 ) ) )
                        AND ( %d = 0 OR b.booking_id IN (' . implode( ',', array_fill( 0, count( $st['in'][1] ), '%d' ) ) . ') )
                        AND ( %d = 0 OR b.booking_id NOT IN (' . implode( ',', array_fill( 0, count( $st['not_in'][1] ), '%d' ) ) . ') ) )
                   OR ( %d = 1 AND b.booking_id IN (' . implode( ',', array_fill( 0, count( $st['or_in'][1] ), '%d' ) ) . ') ) )
                AND ( %d = 0 OR b.product_id = %d )
                AND ( %d = 0 OR b.order_id = %d )
                AND ( %d = 0 OR b.end_with_buffer_datetime > %s )
                AND ( %d = 0 OR b.start_with_buffer_datetime < %s )
                AND ( %d < 0 OR b.is_booked = %d )
                AND ( %d = 0 OR b.order_id > 0 )
                AND ( %d = 0 OR b.booking_id IN (' . implode( ',', array_fill( 0, count( $inIds ), '%d' ) ) . ') )
                AND ( %d = 0 OR b.booking_id NOT IN (' . implode( ',', array_fill( 0, count( $notIds ), '%d' ) ) . ') )
              ORDER BY CASE WHEN %d = 1 THEN b.%i END ASC, CASE WHEN %d = 0 THEN b.%i END DESC
              LIMIT %d, %d',
            array_merge( $tables, $values, [ $asc, $orderby, $asc, $orderby ], $page )
        ) ) );
    }

    /**
     * A read's result, with its failure logged (Model\DbRead). A statement the database refuses
     * comes back as null / an empty list with $wpdb->last_error set, and the Bookings list then
     * said "0 bookings" with no reason anywhere (RBS-1010: MySQL 8 refused every list read). The
     * error goes to WooCommerce > Status > Logs (source sibooking), once per request for each
     * read and error.
     *
     * @param string $read   which read failed, for the log line
     * @param mixed  $result what $wpdb returned
     * @return mixed the result, unchanged
     */
    private static function checked( $read, $result ) {
        return DbRead::checked( $read, $result );
    }

    /**
     * The bookings list's narrowing by booking id, for an add-on that shows staff only
     * their own share (the bookings of their locations, say). The filter answers null
     * (no narrowing), or [ 'in' => int[] ] (only these bookings) and / or
     * [ 'not_in' => int[] ] (none of these). It applies wherever filtered() reads: the
     * admin list, its counts, query() and ordersInRange(). Nothing in this plugin
     * listens. An empty "in" list shows nothing; an empty "not_in" list hides nothing.
     *
     * @param array $args the read's filters (s, state, ...)
     * @return array [ int $inOn, int[] $inIds, int $notOn, int[] $notIds ], each list at
     *               least [ 0 ] so its IN () is valid SQL whether switched on or not
     */
    private function listScope( array $args ) {
        /**
         * Narrows a bookings list read to booking ids, for an add-on that scopes the lists (by location, say):
         * null for no narrowing.
         *
         * @since 1.0.13
         *
         * @param array|null $scope null, or [ 'in' => int[] ] / [ 'not_in' => int[] ]
         * @param array      $args  the read's filters
         */
        $scope = apply_filters( 'sibooking_bookings_list_ids', null, $args );
        $list  = static function ( $key ) use ( $scope ) {
            if ( ! is_array( $scope ) || ! isset( $scope[ $key ] ) || ! is_array( $scope[ $key ] ) ) {
                return null;
            }
            return array_values( array_unique( array_filter( array_map( 'intval', $scope[ $key ] ) ) ) );
        };
        $in  = $list( 'in' );
        $not = $list( 'not_in' );
        return [ null === $in ? 0 : 1, $in ?: [ 0 ], null === $not ? 0 : 1, $not ?: [ 0 ] ];
    }

    /**
     * The values for filtered()'s WHERE, in the order its placeholders appear. A filter
     * that is not asked for gets the value that switches its test off: '' for the
     * search and the state, 0 for the product and order, -1 for is_booked, and for the
     * dates a 0 switch with a real datetime (SqlDate::OFF): MySQL 8 refuses the whole
     * statement when a datetime column is compared with '', even in a test that is
     * switched off (RBS-1010; MariaDB accepts it). A date that is not a date is no filter.
     *
     * @param array $args
     * @param array $st   Model\BookingStates::filter() for the read's state
     * @return array
     */
    private function filterValues( array $args, array $st ) {
        global $wpdb;
        // a value that is not a string or number (an array from a crafted request) is
        // no filter, never "Array"
        $scalar = static function ( $key ) use ( $args ) {
            return ( ! empty( $args[ $key ] ) && is_scalar( $args[ $key ] ) ) ? (string) $args[ $key ] : '';
        };
        $search = $scalar( 's' );
        $like   = '%' . $wpdb->esc_like( $search ) . '%';
        $now    = current_time( 'mysql' );
        $booked = ( isset( $args['is_booked'] ) && $args['is_booked'] !== null && $args['is_booked'] !== '' ) ? ( $args['is_booked'] ? 1 : 0 ) : -1;
        $pid    = ! empty( $args['product_id'] ) ? (int) $args['product_id'] : 0;
        $oid    = ! empty( $args['order_id'] ) ? (int) $args['order_id'] : 0;
        $after  = SqlDate::filter( $scalar( 'after' ) );
        $before = SqlDate::filter( $scalar( 'before' ) );
        return array_merge( [
            $search, $like, $like, $like,
            $st['state'], $st['dates'], $st['dates'], $now, $st['dates'], $now, $now, $st['dates'], $now,
            $st['booked'], $st['booked'], $st['booked'],
        ], [ $st['in'][0] ], $st['in'][1], [ $st['not_in'][0] ], $st['not_in'][1], [ $st['or_in'][0] ], $st['or_in'][1], [
            $pid, $pid,
            $oid, $oid,
            $after[0], $after[1],
            $before[0], $before[1],
            $booked, $booked,
            ! empty( $args['with_order'] ) ? 1 : 0,
        ] );
    }

    /**
     * Booking rows of products with the product's post_title, one per booking: unbooked rows
     * too unless $isBooked says otherwise, deleted rows always. Every argument left null is no
     * filter; the date bounds are inclusive. The reports and UtilityDate read this.
     *
     * @return object[]
     */
    public function getBookingsMultiFilter(
        ?string $product_name = null,
        ?array $product_ids = null,
        ?array $product_cats = null,
        ?string $startDate = null,
        ?string $endDate = null,
        ?string $startDateWithBuffer = null,
        ?string $endDateWithBuffer = null,
               $isBooked = null,
        ?int $orderid = null
    ){
        return $this->productBookings( [
            'name'                => $product_name,
            'product_ids'         => $product_ids,
            'product_cats'        => $product_cats,
            'start_from'          => $startDate,
            'end_until'           => $endDate,
            'buffered_start_from' => $startDateWithBuffer,
            'buffered_end_until'  => $endDateWithBuffer,
            'is_booked'           => $isBooked,
            'order_id'            => $orderid,
        ] );
    }

    /**
     * The bookings that overlap a window -- what the admin Bookings Calendar shows for one month
     * (review finding DBQ-01: it read every booking ever made, then loaded each one's order).
     * A booking that starts before the window or ends after it is included: it is on the
     * calendar for the days inside. Same rows and columns as getBookingsMultiFilter(); neither
     * is_booked nor delete_status is read.
     *
     * @param string     $start        Y-m-d H:i:s, inclusive
     * @param string     $end          Y-m-d H:i:s, inclusive
     * @param int[]|null $product_ids
     * @param int[]|null $product_cats
     * @return object[]
     */
    public function getBookingsOverlapping( $start, $end, ?array $product_ids = null, ?array $product_cats = null ) {
        return $this->productBookings( [
            'overlaps'     => [ (string) $start, (string) $end ],
            'product_ids'  => $product_ids,
            'product_cats' => $product_cats,
        ] );
    }

    /**
     * The one statement behind getBookingsMultiFilter() and getBookingsOverlapping(). Every
     * filter is in the literal and switched off by its value (see the note at the top of this
     * class): a null filter, or an empty product / category list, is no filter.
     *
     * @param array $filters name, product_ids, product_cats, start_from, end_until,
     *                       buffered_start_from, buffered_end_until, overlaps ([ start, end ]),
     *                       is_booked, order_id
     * @return object[]
     */
    private function productBookings( array $filters ) {
        global $wpdb;
        $f = array_merge( array_fill_keys( [ 'name', 'product_ids', 'product_cats', 'start_from', 'end_until', 'buffered_start_from', 'buffered_end_until', 'overlaps', 'is_booked', 'order_id' ], null ), $filters );
        $on = static function ( $value ) {
            return is_null( $value ) ? 0 : 1;
        };
        // an empty IN () list is not SQL: pass a harmless 0 and switch that test off
        $ids      = $f['product_ids'] ? array_map( 'intval', $f['product_ids'] ) : [ 0 ];
        $cats     = $f['product_cats'] ? array_map( 'intval', $f['product_cats'] ) : [ 0 ];
        // a date test that is off (null, or not a date) gets a real datetime, never '': MySQL 8
        // refuses the whole statement over '' even with the test switched off (RBS-1010)
        $date     = static function ( $value ) {
            return SqlDate::filter( is_object( $value ) && method_exists( $value, '__toString' ) ? (string) $value : $value );
        };
        $over     = is_array( $f['overlaps'] ) ? [ $date( $f['overlaps'][0] ?? null ), $date( $f['overlaps'][1] ?? null ) ] : [ [ 0, SqlDate::OFF ], [ 0, SqlDate::OFF ] ];
        $overOn   = $over[0][0] && $over[1][0] ? 1 : 0;

        // post_title is what every caller labels the booking with -- the calendar's
        // event title, the reports' product column. It was never selected, so
        // $booking->post_title was undefined on every row on every site, which is
        // both an empty product name and four PHP warnings per booking per request.
        // Own table, prepared, not cached (see the note at the top of this class).
        return self::checked( 'bookings by product', $wpdb->get_results( $wpdb->prepare(
            'SELECT b.*, p.post_title FROM %i b
               LEFT JOIN %i p ON b.product_id = p.ID
               LEFT JOIN %i tr ON p.ID = tr.object_id
              WHERE p.post_type = \'product\'
                AND ( %d = 0 OR p.post_title LIKE %s )
                AND ( %d = 0 OR b.product_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') )
                AND ( %d = 0 OR tr.term_taxonomy_id IN (' . implode( ',', array_fill( 0, count( $cats ), '%d' ) ) . ') )
                AND ( %d = 0 OR b.start_datetime >= %s )
                AND ( %d = 0 OR b.start_with_buffer_datetime >= %s )
                AND ( %d = 0 OR b.end_datetime <= %s )
                AND ( %d = 0 OR b.end_with_buffer_datetime <= %s )
                AND ( %d = 0 OR ( b.start_datetime <= %s AND b.end_datetime >= %s ) )
                AND ( %d = 0 OR b.order_id = %d )
                AND ( %d = 0 OR b.is_booked = %d )
              GROUP BY b.booking_id',
            array_merge(
                [ $this->table(), $wpdb->posts, $wpdb->term_relationships ],
                [ $on( $f['name'] ), '%' . $wpdb->esc_like( (string) $f['name'] ) . '%' ],
                [ $f['product_ids'] ? 1 : 0 ], $ids,
                [ $f['product_cats'] ? 1 : 0 ], $cats,
                $date( $f['start_from'] ),
                $date( $f['buffered_start_from'] ),
                $date( $f['end_until'] ),
                $date( $f['buffered_end_until'] ),
                [ $overOn, $over[1][1], $over[0][1] ],
                [ $on( $f['order_id'] ), (int) $f['order_id'] ],
                [ $on( $f['is_booked'] ), (int) $f['is_booked'] ]
            )
        ) ) );
    }

    public function getBookingsByStartDate($startDate){
        global $wpdb;
        $endDay = Carbon::parse($startDate)->endOfDay()->toDateTimeString();
        // Own table, prepared, not cached (see the note at the top of this class).
        return \Sibooking\Model\DbRead::checked( 'Bookings::getBookingsByStartDate', $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE start_datetime >= %s AND start_datetime <= %s GROUP BY order_id',
            $this->table(), $startDate, $endDay
        )) );
    }

    public function getBookingsByEndDate($endDate){
        global $wpdb;
        $endDay = Carbon::parse($endDate)->endOfDay()->toDateTimeString();
        // Own table, prepared, not cached (see the note at the top of this class).
        return \Sibooking\Model\DbRead::checked( 'Bookings::getBookingsByEndDate', $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE end_datetime >= %s AND end_datetime <= %s GROUP BY order_id',
            $this->table(), $endDate, $endDay
        )) );
    }

    public function getBookingsOut($date){
        global $wpdb;
        $endDay = Carbon::parse($date)->endOfDay()->toDateTimeString();
        // Own table, prepared, not cached (see the note at the top of this class).
        return \Sibooking\Model\DbRead::checked( 'Bookings::getBookingsOut', $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE start_datetime <= %s AND end_datetime >= %s GROUP BY order_id',
            $this->table(), $date, $endDay
        )) );
    }

    /**
     * Bookings for a product that overlap any part of the given datetime range.
     *
     * @param $productid int
     * @param $start string Y-m-d H:i:s
     * @param $end string Y-m-d H:i:s
     * @return array
     */
    public function getBookingsForProductInRange($productid, $start, $end){
        global $wpdb;
        // Own table, prepared, not cached (see the note at the top of this class).
        return \Sibooking\Model\DbRead::checked( 'Bookings::getBookingsForProductInRange', $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE product_id = %d AND delete_status = 0 AND is_booked = 1
             AND start_datetime <= %s AND end_datetime >= %s ORDER BY start_datetime ASC',
            $this->table(), (int) $productid, $end, $start
        )) );
    }

    /**
     * Bookings for a product that are active at any point during the given day.
     *
     * @param $productid int
     * @param $date string any Carbon-parseable date, e.g. 2026-08-03
     * @return array
     */
    public function getBookingsForProductOnDay($productid, $date){
        $dayStart = Carbon::parse($date)->startOfDay()->toDateTimeString();
        $dayEnd = Carbon::parse($date)->endOfDay()->toDateTimeString();
        return $this->getBookingsForProductInRange($productid, $dayStart, $dayEnd);
    }

    /**
     * Generic filtered query for the REST API and reports.
     *
     * @param array $args number, offset, product_id, order_id, state, after, before, s, is_booked, orderby, order
     * @return array{items: array, total: int}
     */
    public function query(array $args) {
        $args = wp_parse_args($args, ['number' => 20, 'offset' => 0, 'orderby' => 'booking_id', 'order' => 'DESC', 's' => '', 'state' => '']);
        return [
            'items' => $this->filtered( 'rows', $args ),
            'total' => (int) $this->filtered( 'count', $args ),
        ];
    }

    /**
     * The orders that have a rental overlapping a window, newest start first.
     * Same filters as query(); rows with no order (rental-queue checkouts and
     * reservations created through the API) are left out, since the question is
     * which orders to pick, pack or chase.
     *
     * @param array $args after, before, product_id, state, s, is_booked, number, offset, order
     * @return array{order_ids: int[], total: int}
     */
    public function ordersInRange(array $args) {
        $args = wp_parse_args($args, ['number' => 20, 'offset' => 0, 'order' => 'ASC', 's' => '', 'state' => '']);
        // the question is which orders to pick, pack or chase: rows with no order are left out
        $args['with_order'] = true;
        unset( $args['order_id'] );
        $rows  = $this->filtered( 'orders', $args );
        $total = (int) $this->filtered( 'order_count', $args );
        return ['order_ids' => array_map(function ($r) { return (int) $r->order_id; }, (array) $rows), 'total' => $total];
    }

    public function getBookingById($id){
        global $wpdb;
        // Own table, prepared, not cached (see the note at the top of this class).
        return \Sibooking\Model\DbRead::checked( 'Bookings::getBookingById', $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE booking_id = %d LIMIT 1', $this->table(), (int) $id)) );
    }

    public function getBookingByOrderId($orderid){
        global $wpdb;
        // Own table, prepared, not cached (see the note at the top of this class).
        return \Sibooking\Model\DbRead::checked( 'Bookings::getBookingByOrderId', $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE order_id = %d', $this->table(), (int) $orderid)) );
    }

    /** One booking row for an order line. Used to filter on order_id only; now honours the product too. */
    public function getBookingByOrderIdandProductId($orderid,$productid){
        global $wpdb;
        // Own table, prepared, not cached (see the note at the top of this class).
        return \Sibooking\Model\DbRead::checked( 'Bookings::getBookingByOrderIdandProductId', $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE order_id = %d AND product_id = %d LIMIT 1',
            $this->table(), (int) $orderid, (int) $productid
        )) );
    }

    /**
     * A row of this order and product that no order line has claimed (item_id 0 or NULL):
     * one written before rows carried their line id. Never a row another line owns.
     */
    public function getUnclaimedBookingByOrderIdandProductId($orderid,$productid){
        global $wpdb;
        // Own table, prepared, not cached (see the note at the top of this class).
        return \Sibooking\Model\DbRead::checked( 'Bookings::getUnclaimedBookingByOrderIdandProductId', $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE order_id = %d AND product_id = %d AND (item_id IS NULL OR item_id = 0) ORDER BY booking_id LIMIT 1',
            $this->table(), (int) $orderid, (int) $productid
        )) );
    }

    /** The row written for one order line (item_id), or null. */
    public function getBookingByOrderItemId($orderid,$itemid){
        global $wpdb;
        // Own table, prepared, not cached (see the note at the top of this class).
        return \Sibooking\Model\DbRead::checked( 'Bookings::getBookingByOrderItemId', $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE order_id = %d AND item_id = %d LIMIT 1',
            $this->table(), (int) $orderid, (int) $itemid
        )) );
    }

    /**
     * Write a booking row.
     *
     * Checked (review finding DATA-04): `$wpdb->insert_id` still holds the id of the
     * previous successful insert on the connection after a failed one -- often an
     * order item meta row -- so returning it unchecked handed callers, and the
     * `sibooking_booking_saved` listeners, somebody else's id while the paid order had
     * no booking at all. A failure is logged with the database's own error and 0 is
     * returned; Includes\Order turns that into an order note and an admin alert.
     *
     * `created_at` was written as '' (stored as 0); it is the store's time now.
     *
     * @return int the new booking_id, 0 when the database refused the row
     */
    public function insert($item){
        global $wpdb;
        $row = $this->onlyColumns($item);
        if (array_key_exists('created_at', $row) && empty($row['created_at'])) {
            $row['created_at'] = Clock::nowString(Clock::MYSQL, Clock::RECORD);
        }
        if (array_key_exists('updated_at', $row) && empty($row['updated_at'])) {
            unset($row['updated_at']); // the column keeps itself current
        }
        // Own table, prepared, not cached (see the note at the top of this class).
        $ok = $wpdb->insert($this->table(), $row);
        if (false === $ok) {
            Log::error('A booking row could not be saved', [
                'order'    => (int) ($row['order_id'] ?? 0),
                'item'     => (int) ($row['item_id'] ?? 0),
                'product'  => (int) ($row['product_id'] ?? 0),
                'start'    => (string) ($row['start_datetime'] ?? ''),
                'end'      => (string) ($row['end_datetime'] ?? ''),
                'db_error' => (string) $wpdb->last_error,
            ]);
            return 0;
        }
        $id = (int) $wpdb->insert_id;
        ResponseCache::bump('inventory');
        /**
         * A booking row was created, from any path (checkout, admin, REST, POS, booking request paid).
         *
         * @since 1.0.35
         *
         * @param int   $id  the new booking
         * @param array $row the columns written
         */
        do_action('sibooking_booking_created', $id, $row);
        Log::debug('Booking row saved', ['booking' => $id, 'order' => (int) ($row['order_id'] ?? 0), 'product' => (int) ($row['product_id'] ?? 0)]);
        return $id;
    }

    /** Flag every row of an order as reserving (1) or released (0). @return int rows changed */
    public function setBookedByOrderId($orderId, $booked, $reason = 'order_cancelled'){
        global $wpdb;
        $releasing = array();
        if (!$booked && has_action('sibooking_booking_cancelled')) {
            foreach ((array) $this->getBookingByOrderId((int) $orderId) as $row) {
                if ((int) $row->is_booked === 1) {
                    $releasing[] = (int) $row->booking_id;
                }
            }
        }
        // Own table, prepared, not cached (see the note at the top of this class).
        $changed = (int) $wpdb->update($this->table(), ['is_booked' => $booked ? 1 : 0], ['order_id' => (int) $orderId], ['%d'], ['%d']);
        if ($changed > 0) {
            ResponseCache::bump('inventory');
        }
        foreach ($releasing as $bookingId) {
            self::fireCancelled($bookingId, $reason);
        }
        return $changed;
    }

    private static function fireCancelled($bookingId, $reason){
        /**
         * A booking stopped holding stock (order cancelled, refunded, failed, trashed, line removed, deleted).
         *
         * @since 1.0.35
         *
         * @param int    $bookingId the booking
         * @param string $reason    order_cancelled|order_refunded|order_failed|order_trashed|line_removed|deleted|unpaid_balance|api|admin|other
         */
        do_action('sibooking_booking_cancelled', (int) $bookingId, (string) $reason);
    }

    public function deleteByOrderId($id, $reason = 'deleted'){
        global $wpdb;
        $gone = array();
        if (has_action('sibooking_booking_cancelled')) {
            foreach ((array) $this->getBookingByOrderId((int) $id) as $row) {
                if ((int) $row->is_booked === 1 && (int) $row->delete_status === 0) {
                    $gone[] = (int) $row->booking_id;
                }
            }
        }
        // Own table, prepared, not cached (see the note at the top of this class).
        $wpdb->delete($this->table(), ['order_id' => (int) $id], ['%d']);
        ResponseCache::bump('inventory');
        foreach ($gone as $bookingId) {
            self::fireCancelled($bookingId, $reason);
        }
    }

    public function deleteByOrderIdandProductId($orderid,$productid){
        global $wpdb;
        // Own table, prepared, not cached (see the note at the top of this class).
        $wpdb->delete($this->table(), ['order_id' => (int) $orderid, 'product_id' => (int) $productid], ['%d', '%d']);
        ResponseCache::bump('inventory');
    }

    /**
     * Release one booking row: it stays (its order's send / return history keeps it) but stops
     * holding stock, the way a line removed from its order is released (`is_booked = 0`,
     * `delete_status = 1`; availability reads only `is_booked = 1 AND delete_status = 0`). Its order
     * going live again later does not bring it back: `delete_status` stays 1.
     *
     * @since 1.0.26
     *
     * @param int $id the booking
     * @return bool false when the row is missing, already released or the database refused it
     */
    public function release($id){
        $row = $this->getBookingById((int) $id);
        if (!$row || (int) $row->delete_status === 1) {
            return false;
        }
        $ok = $this->update((int) $id, ['is_booked' => 0, 'delete_status' => 1]);
        if ($ok) {
            self::fireCancelled((int) $id, 'line_removed');
        }
        return $ok;
    }

    public function delete($id){
        global $wpdb;
        $row = has_action('sibooking_booking_cancelled') ? $this->getBookingById((int) $id) : null;
        // Own table, prepared, not cached (see the note at the top of this class).
        $wpdb->delete($this->table(), ['booking_id' => (int) $id], ['%d']);
        ResponseCache::bump('inventory');
        if ($row && (int) $row->is_booked === 1 && (int) $row->delete_status === 0) {
            self::fireCancelled((int) $id, 'deleted');
        }
    }

    /**
     * Update a booking row. Checked like insert(): a refused update is logged.
     *
     * @return bool false when the database refused the change (0 rows changed is not a failure)
     */
    public function update($id,$item){
        global $wpdb;
        // Own table, prepared, not cached (see the note at the top of this class).
        $ok = $wpdb->update($this->table(), $this->onlyColumns($item), ['booking_id' => (int) $id], null, ['%d']);
        if (false === $ok) {
            Log::error('A booking row could not be updated', ['booking' => (int) $id, 'db_error' => (string) $wpdb->last_error]);
            return false;
        }
        ResponseCache::bump('inventory');
        /**
         * A booking's row changed: its dates, quantity or line, from any screen. `sibooking_booking_saved` says the
         * same for rows written from an order line; this one also hears the order date editor and Bookings > Edit.
         *
         * @since 1.0.2 Fires for every updated row since 1.0.23.
         *
         * @param int $id the booking
         */
        do_action('sibooking_booking_updated', (int) $id);
        return true;
    }

    /**
     * Keep only real columns of the bookings table so a caller passing an extra key
     * (the old query builder ignored them) does not turn into a failed write.
     */
    private function onlyColumns(array $item) {
        return array_intersect_key($item, array_flip(self::columns()));
    }

    /** @var string[]|null */
    private static $columns = null;

    /** @return string[] the bookings table's columns (read once per request) */
    public static function columns() {
        if (self::$columns === null) {
            global $wpdb;
            // Own table, prepared, not cached (see the note at the top of this class).
            self::$columns = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $wpdb->prefix . 'sibooking_bookings' ), 0 );
        }
        return self::$columns;
    }

    /**
     * Has the table got `variation_id` yet (review DATA-03)? A storefront request in the
     * minute after an update can run before the table upgrade does (Model\Schema never
     * runs it there). Answered from the schema stamp when it is current -- the stamp is
     * only written once every column is really there -- so this costs no query then.
     *
     * @return bool
     */
    public static function hasVariationColumn() {
        if (self::$columns === null && get_option('sibooking_db_version') === \Sibooking\ActivateDeactivate::schema_stamp()) {
            return true;
        }
        return in_array('variation_id', self::columns(), true);
    }

    /** For tests, and after a table upgrade in the same request. */
    public static function resetColumns() {
        self::$columns = null;
    }

    /**
     * The live booking rows of one order, as arrays (the reminder emails and their
     * templates index them by key). getBookingByOrderId() returns objects and includes
     * rows that were cancelled or deleted, so it cannot be used for this.
     *
     * @return array[]
     */
    public function getLiveBookingsForOrder($orderId) {
        global $wpdb;
        // Own table, prepared, not cached (see the note at the top of this class).
        return \Sibooking\Model\DbRead::checked( 'Bookings::getLiveBookingsForOrder', $wpdb->get_results($wpdb->prepare(
            'SELECT *
               FROM %i
              WHERE order_id = %d AND is_booked = 1 AND delete_status = 0 AND quantity > 0
              ORDER BY booking_id ASC', $this->table(),
            (int) $orderId
        ), ARRAY_A) );
    }

    /**
     * Bookings whose start or end falls inside a window, for the reminder sweep.
     *
     * Loading every outstanding booking and filtering in PHP is fine at 200 rentals a
     * month and not fine at 20,000. Both datetime columns are
     * indexed (see ActivateDeactivate::create_tables), so this is a range scan over
     * the rows in the window -- one query per reminder rule per sweep.
     *
     * @param string $anchorColumn start_datetime or end_datetime
     * @param string $from         'Y-m-d H:i:s', site time, inclusive
     * @param string $to           'Y-m-d H:i:s', site time, inclusive
     * @return array[]
     */
    public function getForReminderWindow($anchorColumn, $from, $to) {
        global $wpdb;
        if (!in_array($anchorColumn, ['start_datetime', 'end_datetime'], true)) {
            return [];
        }
        // the anchor column is whitelisted just above and passed as an identifier (%i)
        // Own table, prepared, not cached (see the note at the top of this class).
        return \Sibooking\Model\DbRead::checked( 'Bookings::getForReminderWindow', $wpdb->get_results($wpdb->prepare(
            'SELECT *
               FROM %i
              WHERE is_booked = 1 AND delete_status = 0 AND quantity > 0 AND order_id > 0
                AND %i BETWEEN %s AND %s
              ORDER BY order_id ASC', $this->table(),
            $anchorColumn,
            $from,
            $to
        ), ARRAY_A) );
    }

    public function searchBookings($searchTerm) {
        global $wpdb;
        $searchPattern = '%' . $wpdb->esc_like($searchTerm) . '%';
        // Own table, prepared, not cached (see the note at the top of this class).
        return \Sibooking\Model\DbRead::checked( 'Bookings::searchBookings', $wpdb->get_results( $wpdb->prepare(
            'SELECT b.*, p.post_title as product_name
               FROM %i b
               LEFT JOIN %i p ON b.product_id = p.ID
              WHERE p.post_title LIKE %s OR b.order_id LIKE %s',
            $this->table(), $wpdb->posts, $searchPattern, $searchPattern
        ), OBJECT ) );
    }

}
