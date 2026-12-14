<?php

namespace Sibooking\Ajax;

use Sibooking\Vendor\Carbon\Carbon;
use Sibooking\Model\BookingStates;
use Sibooking\Model\Bookings;
use Sibooking\Model\Capabilities;

class CalendarReport {

    public function init( ) {
        add_action( 'wp_ajax_sibooking_full_calendar', [$this, 'sibooking_full_calendar'] );
        add_action( 'wp_ajax_sibooking_full_calendar_order', [$this, 'sibooking_full_calendar_order'] );
        add_action( 'wp_ajax_sibooking_calendar_counts', [$this, 'sibooking_calendar_counts'] );
        add_action( 'wp_ajax_sibooking_calendar_day', [$this, 'sibooking_calendar_day'] );

        // add nonce not working not sure why
    }

    public function sibooking_full_calendar() {
        check_ajax_referer( 'sibooking_full_calendar','nonce' );
        if ( ! current_user_can( Capabilities::cap( Capabilities::VIEW ) ) && ! current_user_can( 'dokan_view_order' ) ) {
            wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
        }
        // the filter form, read here after the nonce and capability checks and each value
        // sanitised as it is read; getBookingsFullCalendar() takes them as plain values
        $filters = [
            // SEC-02: staff may pick a vendor; a vendor is always scoped to themselves
            'vendorid'           => (int) \Sibooking\Model\VendorScope::forRequest( isset( $_POST['vendorid'] ) ? absint( wp_unslash( $_POST['vendorid'] ) ) : 0 ),
            'product_ids'        => isset( $_POST['product_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['product_ids'] ) ) : [],
            'product_categories' => isset( $_POST['product_categories'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['product_categories'] ) ) : [],
            'start'              => isset( $_POST['start'] ) ? sanitize_text_field( wp_unslash( $_POST['start'] ) ) : '',
            'end'                => isset( $_POST['end'] ) ? sanitize_text_field( wp_unslash( $_POST['end'] ) ) : '',
        ];
        wp_send_json_success( $this->getBookingsFullCalendar( $filters ) );
    }

    public function getAjaxUrlOnly() {
        $result['ajax_url'] = admin_url( 'admin-ajax.php' );
        // Read-only: Dokan's vendor-dashboard flag picks the admin-ajax URL for this screen; nothing is saved.
        if(isset($_GET['vgfa_source'])){ // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Dokan vendor dashboard flag, read-only
            $result['vendorid'] = dokan_get_current_user_id();
        }
        return $result;
    }


    /**
     * A FullCalendar range bound ("2026-09-28", "2026-09-28T00:00:00", "2026-09-28T00:00:00+08:00")
     * as the floating wall-clock "Y-m-d H:i:s" the bookings are stored in: the offset is the
     * browser's and is dropped, as the dates on screen are the store's.
     *
     * @param string $value
     * @param string $time  the time of day when the value has none
     * @return string
     */
    public static function wallClock( $value, $time = '00:00:00' ) {
        if ( preg_match( '/^(\d{4}-\d{2}-\d{2})(?:[T ](\d{2}:\d{2})(:\d{2})?)?/', (string) $value, $m ) ) {
            return $m[1] . ' ' . ( isset( $m[2] ) ? $m[2] . ( isset( $m[3] ) && '' !== $m[3] ? $m[3] : ':00' ) : $time );
        }
        return \Sibooking\Model\Clock::nowString();
    }

    /**
     * @param array $filters vendorid, product_ids, product_categories, start, end
     *                       (sibooking_full_calendar() reads them from the request)
     * @return array
     */
    public function getBookingsFullCalendar( array $filters = [] ){
        $result = [];

        $vendorid     = ! empty( $filters['vendorid'] ) ? (int) $filters['vendorid'] : null;
        $product_ids  = array_values( array_filter( array_map( 'absint', (array) ( $filters['product_ids'] ?? [] ) ) ) ) ?: null;
        $product_cats = array_values( array_filter( array_map( 'absint', (array) ( $filters['product_categories'] ?? [] ) ) ) ) ?: null;
        $startDate    = ! empty( $filters['start'] ) ? (string) $filters['start'] : null;
        $endDate      = ! empty( $filters['end'] ) ? (string) $filters['end'] : null;

        // if start and end date are blank assume initial page load so should be current month
        if(is_null($startDate)){
            $startDate = \Sibooking\Model\Clock::now()->startOfMonth()->setTime(0,0,0)->format('Y-m-d H:i:s');
        }
        if(is_null($endDate)){
            $endDate = \Sibooking\Model\Clock::now()->endOfMonth()->setTime(23,59,0)->format('Y-m-d H:i:s');
        }


        // only the bookings the month (or week) on screen shows: this read every booking ever
        // made, and then loaded each one's order (DBQ-01)
        $bookings = ( new Bookings() )->getBookingsOverlapping( self::wallClock( $startDate ), self::wallClock( $endDate, '23:59:59' ), $product_ids, $product_cats );

        $skippedOrders = [];
        // DBQ-02: the month's orders in one go, not one per booking
        $orders = \Sibooking\Model\Prime::orders( wp_list_pluck( (array) $bookings, 'order_id' ) );

        // group by same dates and same order id
        foreach($bookings as $booking){
            // a booking that no longer holds stock (cancelled, refunded or failed order, a line
            // taken off its order or released from Rentals > Bookings) is not on the calendar:
            // until 1.0.26 it showed as a live booking here (the Out / In view never counted it)
            if ( \Sibooking\Model\BookingStates::isReleased( $booking ) ) {
                continue;
            }
            $test = '';
            $customername = '';
            // a booking whose product post has since gone still has to render
            $productTitle = isset($booking->post_title) ? (string) $booking->post_title : '';
            if ( '' === $productTitle && ! empty( $booking->product_id ) ) {
                // ... and is named by its order line, "(deleted)" (W-13)
                $productTitle = \Sibooking\Admin\Ui\Format::productName( $booking->product_id, (int) $booking->order_id, (int) ( $booking->item_id ?? 0 ) );
            }
            $labelPrefix = '';
            $title = $booking->quantity . ' x ' . $productTitle;

            // covers cases where there is no order id (manually added booking)
            if(!empty($booking->order_id)){
                $order = $orders[ (int) $booking->order_id ] ?? wc_get_order( $booking->order_id );

                // wc_get_order() returns FALSE when the order has been deleted, or
                // when a row points at an id that never existed. Every line below
                // used to call a method on it regardless, so ONE such row emptied
                // the whole calendar with a fatal rather than losing one event.
                if( ! $order ){
                    // Nothing can be attributed to a vendor without the order, so a
                    // vendor's calendar must not show it. Everyone else still sees
                    // the booking, labelled with the product and no customer.
                    if( ! is_null($vendorid) ){
                        continue;
                    }
                } else {
                    // integers on both sides (SEC-02): the meta is a string, and `!==` against
                    // an int matched nothing
                    if ( ! \Sibooking\Model\VendorScope::owns( $order, $vendorid ) ) {
                        continue;
                    }

                    if($this->skipOrder($order, $skippedOrders)) {
                        continue;
                    }

                    $customername = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
                    $labelPrefix = 'Order: ' . $booking->order_id . ' ' . $customername . ' ';
                    $title = $labelPrefix . $booking->quantity . ' x ' . $productTitle;
                }
            }

            // if end date is start of day then set to end of day so calendar shows end day as reserved
            $enddate = new Carbon($booking->end_datetime);
            if($enddate->isStartOfDay()){
                $enddate->endOfDay();
            }

            $result['events'][] = [
                'title'=> $title,
                'start'=> $booking->start_datetime,
                'end'=> $enddate->format('Y-m-d H:i:s'),
                'orderid'=> $booking->order_id,
                'booking_id'=> isset($booking->booking_id) ? (int) $booking->booking_id : 0,
                'product_name'=> $productTitle,
                'product_names'=>[$productTitle],
                'quantity' => $booking->quantity,
                // what the label says before the rental lines, so combining can
                // rebuild the title instead of appending to it
                'label_prefix' => $labelPrefix,
            ];
        }

        // once, on the finished list -- it used to run inside the loop above, which
        // re-merged the whole array on every booking
        $result['events'] = $this->combineSameDateOrders($result['events']);

        $result['ajax_url'] = admin_url( 'admin-ajax.php' );

        return $result;
    }

    /**
     * Whether an order's bookings stay off the Bookings Calendar's "By order" view, once
     * per order per request. Nothing in this plugin leaves an order out; another plugin
     * may (orders that sell memberships rather than rentals, say).
     *
     * @param \WC_Order $order
     * @param array     $cache order id => bool
     * @return bool
     */
    private function skipOrder($order, array &$cache) {
        $orderId = $order->get_id();
        if (!isset($cache[$orderId])) {
            /**
             * Leave an order's bookings off the Bookings Calendar's "By order" view.
             *
             * @since 1.0.9
             *
             * @param bool      $skip  false
             * @param \WC_Order $order
             */
            $cache[$orderId] = (bool) apply_filters('sibooking_calendar_report_skip_order', false, $order);
        }
        return $cache[$orderId];
    }

    /**
     * Units going out / coming back per day for the visible month, plus the marks of
     * the booking states that have one (Model\BookingStates::calendar()).
     * The default "Out / In" calendar view; one grouped query per direction.
     */
    public function sibooking_calendar_counts() {
        check_ajax_referer( 'sibooking_full_calendar', 'nonce' );
        if ( ! current_user_can( Capabilities::cap( Capabilities::VIEW ) ) && ! current_user_can( 'dokan_view_order' ) ) {
            wp_send_json_error( __( 'You are not allowed to view this calendar', 'sales-igniter-rentals-bookings-lite' ) );
        }
        $start = ! empty( $_POST['start'] ) ? sanitize_text_field( wp_unslash( $_POST['start'] ) ) : null;
        $end   = ! empty( $_POST['end'] ) ? sanitize_text_field( wp_unslash( $_POST['end'] ) ) : null;
        $start = $start ? Carbon::parse( $start )->startOfDay() : \Sibooking\Model\Clock::now()->startOfMonth();
        $end   = $end ? Carbon::parse( $end )->endOfDay() : \Sibooking\Model\Clock::now()->endOfMonth();
        $ids   = isset( $_POST['product_ids'] ) ? array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['product_ids'] ) ) ) ) : [];
        $cats  = isset( $_POST['product_categories'] ) ? array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['product_categories'] ) ) ) ) : [];
        // SEC-02: a vendor counts only their own products' rentals
        $ids   = \Sibooking\Model\VendorScope::narrowProducts( $ids ?: null, \Sibooking\Model\VendorScope::forRequest( isset( $_POST['vendorid'] ) ? absint( wp_unslash( $_POST['vendorid'] ) ) : 0 ) );
        wp_send_json_success( $this->getDayCounts( $start, $end, $ids ?: null, $cats ?: null ) );
    }

    /**
     * The bookings behind one day's counts, for the popover.
     */
    public function sibooking_calendar_day() {
        check_ajax_referer( 'sibooking_full_calendar', 'nonce' );
        if ( ! current_user_can( Capabilities::cap( Capabilities::VIEW ) ) && ! current_user_can( 'dokan_view_order' ) ) {
            wp_send_json_error( __( 'You are not allowed to view this calendar', 'sales-igniter-rentals-bookings-lite' ) );
        }
        $date = ! empty( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : null;
        if ( ! $date ) {
            wp_send_json_error( __( 'Missing date', 'sales-igniter-rentals-bookings-lite' ) );
        }
        $ids   = isset( $_POST['product_ids'] ) ? array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['product_ids'] ) ) ) ) : [];
        $cats  = isset( $_POST['product_categories'] ) ? array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['product_categories'] ) ) ) ) : [];
        // SEC-02: a vendor sees only their own products' rentals (these rows carry customer names)
        $ids   = \Sibooking\Model\VendorScope::narrowProducts( $ids ?: null, \Sibooking\Model\VendorScope::forRequest( isset( $_POST['vendorid'] ) ? absint( wp_unslash( $_POST['vendorid'] ) ) : 0 ) );
        $day   = Carbon::parse( $date );
        $rows  = $this->dayRows( $day, $ids ?: null, $cats ?: null );
        wp_send_json_success( $rows );
    }


    /**
     * @return array date => ['out' => int, 'in' => int] plus, for each booking state with
     *               a calendar mark (Model\BookingStates::calendar()), state => int
     */
    // phpcs:disable WordPress.DB.DirectDatabaseQuery -- reads of the plugin's own bookings table; every statement below is a literal prepared with %i / %d / %s
    public function getDayCounts( Carbon $start, Carbon $end, ?array $product_ids = null, ?array $product_cats = null ) {
        global $wpdb;
        $t    = $wpdb->prefix . 'sibooking_bookings';
        $ids  = $product_ids ? array_map( 'intval', $product_ids ) : [ 0 ];
        $cats = $product_cats ? array_map( 'intval', $product_cats ) : [ 0 ];
        // the product and category filters, in placeholder order, for every statement below
        $filter = array_merge( [ $product_ids ? 1 : 0 ], $ids, [ $product_cats ? 1 : 0, $wpdb->term_relationships ], $cats );
        $from = $start->format( 'Y-m-d H:i:s' );
        $to   = $end->format( 'Y-m-d H:i:s' );

        // Own table ({prefix}sibooking_bookings), which no WordPress API reads; prepared, and not cached because availability changes with every order.
        $out = \Sibooking\Model\DbRead::checked( 'CalendarReport::getDayCounts #1', $wpdb->get_results( $wpdb->prepare(
            'SELECT DATE(b.start_datetime) d, SUM(b.quantity) n FROM %i b
              WHERE b.is_booked = 1 AND b.delete_status = 0 AND b.start_datetime BETWEEN %s AND %s
                AND ( %d = 0 OR b.product_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') )
                AND ( %d = 0 OR EXISTS ( SELECT 1 FROM %i tr WHERE tr.object_id = b.product_id AND tr.term_taxonomy_id IN (' . implode( ',', array_fill( 0, count( $cats ), '%d' ) ) . ') ) )
              GROUP BY DATE(b.start_datetime)',
            array_merge( [ $t, $from, $to ], $filter ) ) ) );
        $in = \Sibooking\Model\DbRead::checked( 'CalendarReport::getDayCounts #2', $wpdb->get_results( $wpdb->prepare(
            'SELECT DATE(b.end_datetime) d, SUM(b.quantity) n FROM %i b
              WHERE b.is_booked = 1 AND b.delete_status = 0 AND b.end_datetime BETWEEN %s AND %s
                AND ( %d = 0 OR b.product_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') )
                AND ( %d = 0 OR EXISTS ( SELECT 1 FROM %i tr WHERE tr.object_id = b.product_id AND tr.term_taxonomy_id IN (' . implode( ',', array_fill( 0, count( $cats ), '%d' ) ) . ') ) )
              GROUP BY DATE(b.end_datetime)',
            array_merge( [ $t, $from, $to ], $filter ) ) ) );
        $days  = [];
        $blank = [ 'out' => 0, 'in' => 0 ];
        foreach ( [ 'out' => $out, 'in' => $in ] as $key => $rows ) {
            foreach ( $rows as $r ) {
                if ( ! isset( $days[ $r->d ] ) ) { $days[ $r->d ] = $blank; }
                $days[ $r->d ][ $key ] = (int) $r->n;
            }
        }
        // the marks another plugin's booking states put on the calendar, counted by that plugin
        $now = current_time( 'mysql' );
        foreach ( BookingStates::calendar() as $state => $def ) {
            foreach ( $days as $d => $counts ) {
                $days[ $d ][ $state ] = 0;
            }
            $blank[ $state ] = 0;
            $marks = call_user_func( $def['calendar']['counts'], $from, $to, $product_ids, $product_cats, $now );
            foreach ( is_array( $marks ) ? $marks : [] as $d => $n ) {
                if ( ! is_string( $d ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) || (int) $n <= 0 ) {
                    continue;
                }
                if ( ! isset( $days[ $d ] ) ) { $days[ $d ] = $blank; }
                $days[ $d ][ $state ] = (int) $n;
            }
        }
        foreach ( $days as $d => $counts ) {
            $days[ $d ] = $counts + $blank;
        }
        return $days;
    }

    /** Bookings starting or ending on one day, each tagged out / in or with a booking state's mark. */
    private function dayRows( Carbon $day, ?array $product_ids = null, ?array $product_cats = null ) {
        global $wpdb;
        $ids  = $product_ids ? array_map( 'intval', $product_ids ) : [ 0 ];
        $cats = $product_cats ? array_map( 'intval', $product_cats ) : [ 0 ];
        $from = $day->copy()->startOfDay()->format( 'Y-m-d H:i:s' );
        $to   = $day->copy()->endOfDay()->format( 'Y-m-d H:i:s' );
        $now  = current_time( 'mysql' );
        // Own table ({prefix}sibooking_bookings), which no WordPress API reads; prepared, and not cached because availability changes with every order.
        $rows = \Sibooking\Model\DbRead::checked( 'CalendarReport::dayRows', $wpdb->get_results( $wpdb->prepare(
            'SELECT b.*, p.post_title AS product_name,
                    (b.start_datetime BETWEEN %s AND %s) AS is_out,
                    (b.end_datetime BETWEEN %s AND %s) AS is_in
               FROM %i b LEFT JOIN %i p ON p.ID = b.product_id
              WHERE b.is_booked = 1 AND b.delete_status = 0
                AND (b.start_datetime BETWEEN %s AND %s OR b.end_datetime BETWEEN %s AND %s)
                AND ( %d = 0 OR b.product_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') )
                AND ( %d = 0 OR EXISTS ( SELECT 1 FROM %i tr WHERE tr.object_id = b.product_id AND tr.term_taxonomy_id IN (' . implode( ',', array_fill( 0, count( $cats ), '%d' ) ) . ') ) )
              ORDER BY b.start_datetime',
            array_merge(
                [ $from, $to, $from, $to, $wpdb->prefix . 'sibooking_bookings', $wpdb->posts, $from, $to, $from, $to ],
                [ $product_ids ? 1 : 0 ], $ids,
                [ $product_cats ? 1 : 0, $wpdb->term_relationships ], $cats
            ) ) ) );
        $out    = [];
        $fmt    = wc_time_format();
        $marked = array_filter( BookingStates::calendar(), static function ( $def ) {
            return null !== $def['calendar']['row'];
        } );
        // DBQ-02: the window's orders in one go, not one per booking
        $orders = \Sibooking\Model\Prime::orders( wp_list_pluck( (array) $rows, 'order_id' ) );
        foreach ( $rows as $b ) {
            $dir = $b->is_out ? 'out' : 'in';
            foreach ( $marked as $state => $def ) {
                if ( call_user_func( $def['calendar']['row'], $b, $now ) ) {
                    $dir = $state;
                    break;
                }
            }
            $customer = __( 'Manual booking', 'sales-igniter-rentals-bookings-lite' );
            $url = '';
            if ( ! empty( $b->order_id ) ) {
                $order = $orders[ (int) $b->order_id ] ?? wc_get_order( $b->order_id );
                if ( $order ) {
                    $customer = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ?: __( 'Guest', 'sales-igniter-rentals-bookings-lite' );
                    $url = $order->get_edit_order_url();
                }
            }
            $row_dt  = $b->is_out ? $b->start_datetime : $b->end_datetime;
            $pid     = (int) $b->product_id;
            $time    = \Sibooking\Admin\Ui\Format::showTime( $row_dt, $pid ) ? date_i18n( $fmt, strtotime( $row_dt ) ) : '';
            $in_time = \Sibooking\Admin\Ui\Format::showTime( $b->end_datetime, $pid ) ? date_i18n( $fmt, strtotime( $b->end_datetime ) ) : '';
            $out[] = [
                'dir'      => $dir,
                'is_out'   => (bool) $b->is_out,
                'is_in'    => (bool) $b->is_in,
                'time'     => $time,
                'in_time'  => $in_time,
                'order_id' => $b->order_id ? (int) $b->order_id : null,
                'order_url'=> $url,
                'customer' => $customer,
                'product'  => $b->product_name ?: \Sibooking\Admin\Ui\Format::productName( $b->product_id, (int) $b->order_id, (int) ( $b->item_id ?? 0 ) ),
                'quantity' => (int) $b->quantity,
                'due'      => date_i18n( wc_date_format(), strtotime( $b->end_datetime ) ),
            ];
        }
        return $out;
    }

    // phpcs:enable WordPress.DB.DirectDatabaseQuery

    /**
     * One bar per order per rental period.
     *
     * This used to match on the start and end date ALONE, so four different
     * customers whose rentals happened to run 22 Sep to 22 Oct became a single
     * bar carrying the first order's id and a title that repeated the product
     * once per order. Three orders disappeared from a view whose whole purpose
     * is to show orders, and clicking the survivor opened the wrong one.
     *
     * The key is now the order, so only lines of the SAME order share a bar.
     * A booking with no order (added by hand in the admin) is never merged into
     * anything, because there is no order to merge it by.
     *
     * Repeated products are counted rather than repeated: two lines of one
     * order read "3 x Kayak", not "1 x Kayak 2 x Kayak".
     *
     * @param array $Events events built by getBookingsFullCalendar()
     * @return array
     */
    public function combineSameDateOrders($Events) {
        $out  = [];
        $seen = [];

        foreach ((array) $Events as $event) {
            $orderId = isset($event['orderid']) ? (int) $event['orderid'] : 0;
            $start   = isset($event['start']) ? (string) $event['start'] : '';
            $end     = isset($event['end']) ? (string) $event['end'] : '';

            $key = $orderId > 0
                ? 'order:' . $orderId . '|' . $start . '|' . $end
                : 'booking:' . (isset($event['booking_id']) ? (int) $event['booking_id'] : count($out));

            $name = isset($event['product_name']) ? (string) $event['product_name'] : '';
            $qty  = isset($event['quantity']) ? (int) $event['quantity'] : 0;

            if (!isset($seen[$key])) {
                $seen[$key]        = count($out);
                $event['lines']    = $name === '' ? [] : [$name => $qty];
                $out[]             = $event;
                continue;
            }

            $at = $seen[$key];
            $out[$at]['product_names'][] = $name;
            if ($name !== '') {
                $out[$at]['lines'][$name] = (isset($out[$at]['lines'][$name]) ? $out[$at]['lines'][$name] : 0) + $qty;
            }
        }

        foreach ($out as $i => $event) {
            $prefix = isset($event['label_prefix']) ? (string) $event['label_prefix'] : '';
            $lines  = isset($event['lines']) && is_array($event['lines']) ? $event['lines'] : [];

            if ($lines) {
                $parts = [];
                foreach ($lines as $name => $qty) {
                    $parts[] = $qty . ' x ' . $name;
                }
                $out[$i]['title']    = $prefix . implode(', ', $parts);
                $out[$i]['quantity'] = array_sum($lines);
            }

            $out[$i]['product_names'] = array_values(array_unique(array_filter((array) $out[$i]['product_names'], 'strlen')));
            unset($out[$i]['lines'], $out[$i]['label_prefix']);
        }

        return $out;
    }

    /** The order popup behind a calendar event: order header, the rental lines with their periods, totals and the actions. */
    public function sibooking_full_calendar_order(){
        check_ajax_referer( 'sibooking_full_calendar', 'nonce' );
        if ( ! current_user_can( Capabilities::cap( Capabilities::OPERATE ) ) ) { wp_send_json_error(); }
        $orderid = isset( $_POST['orderid'] ) ? absint( wp_unslash( $_POST['orderid'] ) ) : 0;
        $order   = $orderid ? wc_get_order( $orderid ) : null;
        if ( ! $order ) {
            wp_send_json_success( '<div class="modal sib-order-modal"><header class="sib-om-head"><h3>' . esc_html( sprintf( /* translators: %d: order id */ __( 'Order #%d', 'sales-igniter-rentals-bookings-lite' ), $orderid ) ) . '</h3></header><div class="sib-om-empty">' . esc_html__( 'This order no longer exists.', 'sales-igniter-rentals-bookings-lite' ) . '</div></div>' );
        }
        $status_map = [ 'completed' => 'ok', 'processing' => 'ok', 'on-hold' => 'warn', 'pending' => 'warn', 'cancelled' => 'bad', 'refunded' => 'bad', 'failed' => 'bad' ];
        $status = $order->get_status();
        $pill   = \Sibooking\Admin\Ui\Format::pill( $status_map[ $status ] ?? 'done', wc_get_order_status_name( $status ) );
        $name   = trim( $order->get_formatted_billing_full_name() ) ?: __( 'Guest', 'sales-igniter-rentals-bookings-lite' );
        $html   = '<div class="modal sib-order-modal">';
        $html  .= '<header class="sib-om-head"><div><h3>' . esc_html( sprintf( /* translators: %s: order number */ __( 'Order #%s', 'sales-igniter-rentals-bookings-lite' ), $order->get_order_number() ) ) . '</h3><div class="sib-om-sub">' . esc_html( $name ) . ' · ' . esc_html( date_i18n( wc_date_format(), $order->get_date_created()->getTimestamp() ) ) . ( $order->get_billing_email() ? ' · <a href="mailto:' . esc_attr( $order->get_billing_email() ) . '">' . esc_html( $order->get_billing_email() ) . '</a>' : '' ) . '</div></div>' . $pill . '</header>';
        $html  .= '<table class="sib-om-items"><thead><tr><th>' . esc_html__( 'Item', 'sales-igniter-rentals-bookings-lite' ) . '</th><th>' . esc_html__( 'Rental period', 'sales-igniter-rentals-bookings-lite' ) . '</th><th class="sib-r">' . esc_html__( 'Qty', 'sales-igniter-rentals-bookings-lite' ) . '</th><th class="sib-r">' . esc_html__( 'Total', 'sales-igniter-rentals-bookings-lite' ) . '</th></tr></thead><tbody>';
        foreach ( $order->get_items() as $item ) {
            $from = $item->get_meta( 'sibooking-from' );
            $to   = $item->get_meta( 'sibooking-to' );
            $pid  = $item instanceof \WC_Order_Item_Product ? ( $item->get_variation_id() ?: $item->get_product_id() ) : 0;
            if ( $from ) {
                $from_time = \Sibooking\Admin\Ui\Format::showTime( $from, $pid )
                    ? ' <span class="sib-muted">' . esc_html( date_i18n( wc_time_format(), strtotime( $from ) ) ) . '</span>'
                    : '';
                $to_time   = \Sibooking\Admin\Ui\Format::showTime( $to, $pid )
                    ? ' <span class="sib-muted">' . esc_html( date_i18n( wc_time_format(), strtotime( $to ) ) ) . '</span>'
                    : '';
                $period = '<span class="sib-om-when">' . esc_html( date_i18n( wc_date_format(), strtotime( $from ) ) ) . $from_time . '<br>→ ' . esc_html( date_i18n( wc_date_format(), strtotime( $to ) ) ) . $to_time . '</span>';
            } else {
                $period = '<span class="sib-muted">—</span>';
            }
            $edit = $item->get_product_id() ? get_edit_post_link( $item->get_product_id(), 'raw' ) : '';
            // another product for the same dates (MVP-08): the order screen opens its swap dialog on this line
            $swap = $from && $item instanceof \WC_Order_Item_Product && true === \Sibooking\Model\ItemSwap::swappable( $order, $item )
                ? ' <a class="sib-om-swap" href="' . esc_url( \Sibooking\Includes\AdminOrderSwap::url( $order, $item->get_id() ) ) . '">' . esc_html__( 'Swap item', 'sales-igniter-rentals-bookings-lite' ) . '</a>'
                : '';
            $html .= '<tr><td>' . ( $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $item->get_name() ) . '</a>' : esc_html( $item->get_name() ) ) . ( $from ? '' : '<span class="sib-om-tag">' . esc_html__( 'not a rental', 'sales-igniter-rentals-bookings-lite' ) . '</span>' ) . $swap . '</td><td>' . $period . '</td><td class="sib-r sib-mono">×' . (int) $item->get_quantity() . '</td><td class="sib-r sib-mono">' . wp_kses_post( wc_price( $item->get_total(), [ 'currency' => $order->get_currency() ] ) ) . '</td></tr>';
        }
        $html  .= '</tbody></table>';
        $html  .= '<footer class="sib-om-foot"><div class="sib-om-total">' . esc_html__( 'Order total', 'sales-igniter-rentals-bookings-lite' ) . ' <strong>' . wp_kses_post( $order->get_formatted_order_total() ) . '</strong>' . ( $order->get_payment_method_title() ? ' <span class="sib-muted">· ' . esc_html( $order->get_payment_method_title() ) . '</span>' : '' ) . '</div>';
        /**
         * Extra buttons for the order window of the Bookings Calendar, before "Open order":
         * label => admin URL. Another plugin adds the screens it has for an order.
         *
         * @since 1.0.9
         *
         * @param array     $actions label => URL
         * @param \WC_Order $order
         */
        $actions = apply_filters( 'sibooking_order_modal_actions', [], $order );
        $moves   = '';
        foreach ( is_array( $actions ) ? $actions : [] as $label => $url ) {
            if ( is_string( $label ) && is_string( $url ) && '' !== $url ) {
                $moves .= '<a class="sib-btn" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
            }
        }
        $html  .= '<div class="sib-om-actions">' . $moves . '<a class="sib-btn sib-primary" href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html__( 'Open order', 'sales-igniter-rentals-bookings-lite' ) . '</a></div></footer>';
        $html  .= '</div>';
        wp_send_json_success( $html );
    }

}
