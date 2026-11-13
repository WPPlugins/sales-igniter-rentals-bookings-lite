<?php

namespace Sibooking\Ajax;

use Sibooking\Vendor\Carbon\Carbon;
use Sibooking\Model\Bookings;
use Sibooking\Model\Capabilities;
use Sibooking\Model\DailyAvailability;
use Sibooking\Model\Inventory;

class InventoryReport {

    /** This plugin's report view: the seven days from the chosen start date. */
    const VIEW = 'week';

    /** Days in this plugin's view. */
    const DAYS = 7;

    public $inventory;

    public function __construct() {
        $this->inventory = new Inventory();
    }

    public function init( ) {
        add_action( 'wp_ajax_sibooking_inventory_report', [$this, 'sibooking_inventory_report'] );
        add_action( 'wp_ajax_sibooking_inventory_report_day', [$this, 'sibooking_inventory_report_day'] );
        add_action( 'admin_post_sibooking_inventory_report_csv', [$this, 'export_csv'] );
    }

    /**
     * Rentals for one product on one day, shown when a date cell is clicked
     * on the inventory report.
     */
    public function sibooking_inventory_report_day() {
        check_ajax_referer( 'sibooking_inventory_report','nonce' );

        if ( ! current_user_can( Capabilities::cap( Capabilities::VIEW ) ) && ! current_user_can( 'dokan_view_order' ) ) {
            wp_send_json_error( __( 'You are not allowed to view this report', 'sales-igniter-rentals-bookings-lite' ) );
        }

        $productid = !empty($_POST['productid']) ? absint( wp_unslash( $_POST['productid'] ) ) : 0;
        $date = !empty($_POST['date']) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : null;
        // SEC-02: staff may pick a vendor; a vendor is always scoped to themselves
        $vendorid = \Sibooking\Model\VendorScope::forRequest( ! empty( $_POST['vendorid'] ) ? absint( wp_unslash( $_POST['vendorid'] ) ) : 0 );

        if(!$productid || !$date){
            wp_send_json_error( __( 'Missing product or date', 'sales-igniter-rentals-bookings-lite' ) );
        }

        $bookings = (new Bookings())->getBookingsForProductOnDay($productid, $date);

        $dateFormat = wc_date_format() . ' ' . wc_time_format();
        $rows = [];
        // DBQ-02: the day's orders in one go, not one per booking
        $orders = \Sibooking\Model\Prime::orders( wp_list_pluck( (array) $bookings, 'order_id' ) );
        foreach($bookings as $booking){
            $customername = empty($booking->order_id) ? __( 'Manual booking', 'sales-igniter-rentals-bookings-lite' ) : '—';
            $orderurl = '';
            $issubscription = false;
            $isrenewal = false;

            if(!empty($booking->order_id)){
                $order = $orders[ (int) $booking->order_id ] ?? wc_get_order($booking->order_id);
                if($order){
                    // same vendor scoping as the calendar report
                    if ( ! \Sibooking\Model\VendorScope::owns( $order, $vendorid ) ) {
                        continue;
                    }
                    $customername = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
                    if($customername === ''){
                        $customername = __( 'Guest', 'sales-igniter-rentals-bookings-lite' );
                    }
                    $orderurl = $order->get_edit_order_url();

                    $orderitem = !empty($booking->item_id) ? $order->get_item($booking->item_id) : null;
                    /**
                     * Whether a booking belongs to a subscription (the report's Subscription
                     * column shows once a row is one), and whether its order is a renewal.
                     * Nothing in this plugin sells subscriptions, so it answers null.
                     *
                     * @since 1.0.9
                     *
                     * @param array|null          $info      null, or [ 'subscription' => bool, 'renewal' => bool ]
                     * @param object              $booking   the bookings-table row
                     * @param \WC_Order           $order
                     * @param \WC_Order_Item|null $orderitem the booking's order line, when it still exists
                     */
                    $info = apply_filters('sibooking_booking_subscription_info', null, $booking, $order, $orderitem ?: null);
                    if (is_array($info)) {
                        $issubscription = !empty($info['subscription']);
                        $isrenewal      = !empty($info['renewal']);
                    }
                }
            }

            // a row with no order may be another plugin's: its name and link (Format::reference())
            $reference = \Sibooking\Admin\Ui\Format::reference($booking);
            if ($reference) {
                $customername = '' !== $reference['customer'] ? $reference['customer'] : $reference['label'];
            }

            $rows[] = [
                'customer' => $customername,
                'order_id' => !empty($booking->order_id) ? (int) $booking->order_id : null,
                'order_url' => $orderurl,
                'reference' => $reference ? $reference['label'] : '',
                'reference_url' => $reference ? esc_url_raw($reference['url']) : '',
                'is_subscription' => $issubscription,
                'is_renewal' => $isrenewal,
                'quantity' => (int) $booking->quantity,
                'start' => date_i18n($dateFormat, strtotime($booking->start_datetime)),
                'end' => date_i18n($dateFormat, strtotime($booking->end_datetime)),
                'start_with_buffer' => date_i18n($dateFormat, strtotime($booking->start_with_buffer_datetime)),
                'end_with_buffer' => date_i18n($dateFormat, strtotime($booking->end_with_buffer_datetime)),
            ];
        }

        wp_send_json_success($rows);
    }

    public function sibooking_inventory_report() {
        check_ajax_referer( 'sibooking_inventory_report','nonce' );
        if ( ! current_user_can( Capabilities::cap( Capabilities::VIEW ) ) && ! current_user_can( 'dokan_view_order' ) ) {
            wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
        }
        // DataTables' parameters and the filter form, read here after the nonce and
        // capability checks, each value sanitised as it is read
        $request = [
            'draw'               => isset( $_POST['draw'] ) ? absint( wp_unslash( $_POST['draw'] ) ) : 0,
            // DataTables sends search[value] / search[regex]; only a plain string is a search
            'search'             => isset( $_POST['search'] ) && is_string( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '',
            'start'              => isset( $_POST['start'] ) ? absint( wp_unslash( $_POST['start'] ) ) : 0,
            'length'             => isset( $_POST['length'] ) ? intval( wp_unslash( $_POST['length'] ) ) : 25,
            'vendorid'           => (int) \Sibooking\Model\VendorScope::forRequest( isset( $_POST['vendorid'] ) ? absint( wp_unslash( $_POST['vendorid'] ) ) : 0 ),
            'product_ids'        => isset( $_POST['product_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['product_ids'] ) ) : [],
            'product_categories' => isset( $_POST['product_categories'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['product_categories'] ) ) : [],
            'order'              => isset( $_POST['order'][0]['dir'] ) ? sanitize_key( wp_unslash( $_POST['order'][0]['dir'] ) ) : 'asc',
            'startdate'          => isset( $_POST['startdate'] ) ? sanitize_text_field( wp_unslash( $_POST['startdate'] ) ) : '',
            'view'               => isset( $_POST['view'] ) ? sanitize_key( wp_unslash( $_POST['view'] ) ) : '',
        ];
        // DataTables reads draw / recordsTotal / data at the top level, so this is
        // not the wp_send_json_success() envelope
        $result = self::build( $request );
        $result['success'] = true;
        wp_send_json( $result );
    }

    /**
     * The visible window as a CSV download (admin-post.php?action=sibooking_inventory_report_csv).
     * Takes the same filter parameters as the AJAX report, from the query string.
     */
    public function export_csv() {
        check_admin_referer( 'sibooking_inventory_report', 'nonce' );
        if ( ! current_user_can( Capabilities::cap( Capabilities::VIEW ) ) && ! current_user_can( 'dokan_view_order' ) ) {
            wp_die( esc_html__( 'You are not allowed to export this report', 'sales-igniter-rentals-bookings-lite' ) );
        }

        // the same filters as the grid, from the link's query string: every row, one file
        $request = [
            'search'             => isset( $_GET['search'] ) && is_string( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '',
            'start'              => 0,
            'length'             => -1,
            'vendorid'           => (int) \Sibooking\Model\VendorScope::forRequest( isset( $_GET['vendorid'] ) ? absint( wp_unslash( $_GET['vendorid'] ) ) : 0 ),
            'product_ids'        => isset( $_GET['product_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_GET['product_ids'] ) ) : [],
            'product_categories' => isset( $_GET['product_categories'] ) ? array_map( 'absint', (array) wp_unslash( $_GET['product_categories'] ) ) : [],
            'order'              => isset( $_GET['order'] ) && is_string( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'asc',
            'startdate'          => isset( $_GET['startdate'] ) ? sanitize_text_field( wp_unslash( $_GET['startdate'] ) ) : '',
            'view'               => isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '',
        ];

        $data = self::build( $request );

        $filename = 'inventory-report-' . $data['window']['start'] . '-' . $data['window']['days'] . 'd.csv';
        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

        $out = fopen( 'php://output', 'w' );
        $header = [ __( 'Product', 'sales-igniter-rentals-bookings-lite' ), __( 'Units', 'sales-igniter-rentals-bookings-lite' ) ];
        foreach ( $data['dates'] as $d ) {
            $header[] = $d['date'];
        }
        \Sibooking\Model\Csv::put( $out, $header );
        foreach ( $data['data'] as $row ) {
            $product = array_shift( $row );
            $line = [ $product['name'], $product['total'] === null ? __( 'unlimited', 'sales-igniter-rentals-bookings-lite' ) : $product['total'] ];
            foreach ( $row as $cell ) {
                $line[] = $cell['total'] === null ? $cell['booked'] . ' out' : $cell['qty'] . '/' . $cell['total'];
            }
            \Sibooking\Model\Csv::put( $out, $line );
        }
        $totals = [ __( 'Units out', 'sales-igniter-rentals-bookings-lite' ), '' ];
        foreach ( $data['totals'] as $t ) {
            $totals[] = $t;
        }
        \Sibooking\Model\Csv::put( $out, $totals );
        // the php://output stream (the download itself, not a file) closes with the request
        exit;
    }

    public function getInitialData() {
        $data['ajax_url'] = admin_url( 'admin-ajax.php' );
        $data['csv_url'] = admin_url( 'admin-post.php' );
        $data['nonce'] = wp_create_nonce( 'sibooking_inventory_report' );
        // Site-timezone "today" (not the viewing admin's browser-local date):
        // InventoryReport.js uses this to seed its column dates instead of
        // moment() (browser-local), so the header labels always match the
        // same "today" getInventoryReportData() falls back to below when no
        // startdate is submitted -- otherwise a browser timezone behind the
        // site's shows the previous day's label over data that's already
        // rolled to the next day.
        $data['today'] = current_time( 'Y-m-d' );
        // the report's views (the picker shows when there is more than one) and the one it opens on
        $data['views'] = [];
        foreach ( self::views() as $key => $view ) {
            $data['views'][] = [ 'key' => $key, 'label' => $view['label'], 'days' => $view['days'] ];
        }
        $data['view'] = self::defaultView();
        $data['i18n'] = [
            'product'      => __( 'Product', 'sales-igniter-rentals-bookings-lite' ),
            'unitsOut'     => __( 'Units out', 'sales-igniter-rentals-bookings-lite' ),
            'rentals'      => __( 'rentals', 'sales-igniter-rentals-bookings-lite' ),
            'rental'       => __( 'rental', 'sales-igniter-rentals-bookings-lite' ),
            'available'    => __( 'available', 'sales-igniter-rentals-bookings-lite' ),
            /* translators: %d: how many units are currently out on hire. */
            'outCount'     => __( '%d out', 'sales-igniter-rentals-bookings-lite' ),
            /* translators: 1: units still available, 2: the product's total stock. */
            'availableOf'  => __( '%1$d available of %2$d', 'sales-igniter-rentals-bookings-lite' ),
            'unlimited'    => __( 'Stock not managed — unlimited', 'sales-igniter-rentals-bookings-lite' ),
            'noRentals'    => __( 'No rentals on this day', 'sales-igniter-rentals-bookings-lite' ),
            'loadFailed'   => __( 'Failed to load rentals for this day', 'sales-igniter-rentals-bookings-lite' ),
            'customer'     => __( 'Customer', 'sales-igniter-rentals-bookings-lite' ),
            'order'        => __( 'Order', 'sales-igniter-rentals-bookings-lite' ),
            'subscription' => __( 'Subscription', 'sales-igniter-rentals-bookings-lite' ),
            'qty'          => __( 'Qty', 'sales-igniter-rentals-bookings-lite' ),
            'start'        => __( 'Start', 'sales-igniter-rentals-bookings-lite' ),
            'end'          => __( 'End', 'sales-igniter-rentals-bookings-lite' ),
            'buffer'       => __( 'with buffer', 'sales-igniter-rentals-bookings-lite' ),
            'yes'          => __( 'Yes', 'sales-igniter-rentals-bookings-lite' ),
            'yesRenewal'   => __( 'Yes (renewal)', 'sales-igniter-rentals-bookings-lite' ),
            'no'           => __( 'No', 'sales-igniter-rentals-bookings-lite' ),
            'editProduct'  => __( 'Edit product', 'sales-igniter-rentals-bookings-lite' ),
            'units'        => __( 'units', 'sales-igniter-rentals-bookings-lite' ),
            'products'     => __( 'products', 'sales-igniter-rentals-bookings-lite' ),
            'onPage'       => __( 'on this page', 'sales-igniter-rentals-bookings-lite' ),
        ];
        // Read-only: Dokan's vendor-dashboard flag picks the admin-ajax URL for this screen; nothing is saved.
        if(isset($_GET['vgfa_source'])){ // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Dokan vendor dashboard flag, read-only
            $data['vendorid'] = dokan_get_current_user_id();
        }
        return $data;
    }

    /**
     * The report's views: key => [ label, days, build ]. This plugin has one, the seven
     * days from the chosen start date. `build` is a callable taking the request (see
     * getInventoryReportData()) and returning the grid in the same shape.
     *
     * @return array<string, array{label: string, days: int, build: callable}>
     */
    public static function views() {
        $views = [
            self::VIEW => [
                'label' => sprintf( /* translators: %d: days */ _n( '%d day', '%d days', self::DAYS, 'sales-igniter-rentals-bookings-lite' ), self::DAYS ),
                'days'  => self::DAYS,
                'build' => [ new self(), 'getInventoryReportData' ],
            ],
        ];
        /**
         * The Inventory Report's views. A plugin adds one as
         * `$views['myview'] = [ 'label' => 'My view', 'days' => 10, 'build' => callable ]`,
         * where the callable takes the report request and returns the grid in the shape
         * Ajax\InventoryReport::getInventoryReportData() returns. The view picker shows
         * when there is more than one view.
         *
         * @since 1.0.9
         *
         * @param array $views key => [ 'label' => string, 'days' => int, 'build' => callable ]
         */
        $filtered = apply_filters( 'sibooking_inventory_report_views', $views );
        $out      = [ self::VIEW => $views[ self::VIEW ] ];
        foreach ( is_array( $filtered ) ? $filtered : [] as $key => $view ) {
            if ( self::VIEW === $key || ! is_string( $key ) || '' === $key || ! is_array( $view ) ) {
                continue;
            }
            if ( empty( $view['label'] ) || empty( $view['days'] ) || (int) $view['days'] < 1 || empty( $view['build'] ) || ! is_callable( $view['build'] ) ) {
                continue;
            }
            $out[ sanitize_key( $key ) ] = [ 'label' => (string) $view['label'], 'days' => (int) $view['days'], 'build' => $view['build'] ];
        }
        return $out;
    }

    /**
     * The view the report opens on: this plugin's, unless a plugin names another
     * registered view.
     *
     * @return string
     */
    public static function defaultView() {
        $views = self::views();
        /**
         * The Inventory Report view the screen opens on (a key of the registered views).
         *
         * @since 1.0.9
         *
         * @param string $key
         * @param array  $views
         */
        $key = (string) apply_filters( 'sibooking_inventory_report_default_view', self::VIEW, $views );
        return isset( $views[ $key ] ) ? $key : self::VIEW;
    }

    /**
     * The grid for a request, from the view it names; a view that is not registered
     * (a remembered choice from a plugin no longer active) is the default one.
     *
     * @param array $request see getInventoryReportData(); `view` picks the view
     * @return array
     */
    public static function build( array $request ) {
        $views = self::views();
        $key   = isset( $request['view'] ) && isset( $views[ $request['view'] ] ) ? $request['view'] : self::defaultView();
        $data  = call_user_func( $views[ $key ]['build'], $request );
        if ( ! is_array( $data ) ) {
            $data = ( new self() )->getInventoryReportData( $request );
            $key  = self::VIEW;
        }
        $data['view'] = $key;
        return $data;
    }

    /**
     * @param array $request draw, search, start, length, vendorid, product_ids,
     *                       product_categories, order, startdate, days -- read and
     *                       sanitised by sibooking_inventory_report() / export_csv()
     * @return array
     */
    public function getInventoryReportData( array $request = [] ){
        $result = [];
        $draw   = ! empty( $request['draw'] ) ? (string) $request['draw'] : null;

        $startDate = ! empty( $request['startdate'] ) ? (string) $request['startdate'] : null;
        // if start date is blank assume initial page load: anchor to
        // midnight of site "today" so every visible column is a full day.
        if ( is_null( $startDate ) ) {
            $startDate = new Carbon( current_time( 'Y-m-d' ) . ' 00:00:00' );
        } else {
            $startDate = new Carbon( $startDate );
            $startDate->setTime( 0, 0, 0 );
        }
        $today = current_time( 'Y-m-d' );

        // the seven days, with store-wide closed days and today marked
        $ymds   = [];
        $cursor = $startDate->clone();
        for ( $i = 0; $i < self::DAYS; $i++ ) {
            $ymds[] = $cursor->format( 'Y-m-d' );
            $cursor->addDay();
        }
        $closed = DailyAvailability::storeClosedDays( $ymds );
        $dates  = [];
        foreach ( $ymds as $ymd ) {
            $dates[] = [ 'date' => $ymd, 'closed' => in_array( $ymd, $closed, true ), 'today' => $ymd === $today ];
        }

        // `start` is DataTables' zero-based row offset (it used to default to 1 and skip
        // the first product); a vendor sees only their own products
        $page = DailyAvailability::products( [
            'search'             => $request['search'] ?? '',
            'start'              => $request['start'] ?? 0,
            'length'             => $request['length'] ?? 25,
            'vendorid'           => $request['vendorid'] ?? 0,
            'product_ids'        => $request['product_ids'] ?? [],
            'product_categories' => $request['product_categories'] ?? [],
            'order'              => $request['order'] ?? 'asc',
        ] );

        $totals   = array_fill( 0, self::DAYS, 0 );
        $summary  = [ 'units_out_today' => 0, 'units_total_today' => 0, 'full_days' => 0, 'overbooked_products' => 0, 'due_back' => 0 ];
        $todayIdx = array_search( $today, $ymds, true );

        foreach ( $page['products'] as $product ) {
            $pid   = $product->get_id();
            $daily = DailyAvailability::forProduct( $product, $ymds );
            $row   = [ [
                'id'       => $pid,
                'name'     => $product->get_name(),
                'sku'      => $product->get_sku(),
                'type'     => $product->get_type(),
                'total'    => $daily['capacity'],
                'edit_url' => get_edit_post_link( $product->is_type( 'variation' ) ? $product->get_parent_id() : $pid, 'raw' ),
            ] ];
            $overbooked = false;
            foreach ( $daily['days'] as $i => $cell ) {
                $totals[ $i ] += $cell['booked'];
                if ( $cell['qty'] !== null && $cell['qty'] === 0 ) { $summary['full_days']++; }
                if ( $cell['qty'] !== null && $cell['qty'] < 0 )   { $overbooked = true; }
                if ( $todayIdx !== false && $i === $todayIdx ) {
                    $summary['units_out_today'] += $cell['booked'];
                    if ( $daily['capacity'] !== null ) { $summary['units_total_today'] += $daily['capacity']; }
                }
                $row[] = $cell;
            }
            if ( $overbooked ) { $summary['overbooked_products']++; }
            $summary['due_back'] += $daily['due_back'];
            $result['data'][] = $row;
        }
        if ( empty( $result['data'] ) ) { $result['data'] = []; }

        $result['draw']            = (int) $draw;
        $result['recordsTotal']    = $page['total'];
        $result['recordsFiltered'] = $page['total'];
        $result['dates']           = $dates;
        $result['totals']          = $totals;
        $result['summary']         = $summary;
        $result['window']          = [ 'start' => $startDate->format( 'Y-m-d' ), 'days' => self::DAYS, 'today' => $today ];

        return $result;
    }

}
