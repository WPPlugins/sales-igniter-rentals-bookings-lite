<?php

namespace Sibooking\Admin\Bookings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Utilities\OrderUtil;
use Sibooking\Model\UtilityDate;
use Sibooking\Admin\Ui\Format;
use Sibooking\Admin\Ui\ListShell;

if ( ! class_exists ( 'WP_List_Table' ) ) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * List table class
 */
class Bookings extends \WP_List_Table {

    use ListShell;

    /** Total bookings for the current filters (set in prepare_items). */
    public $shell_total = 0;

    public $bookings;

    public $page_status;

    public $inventory;

    public $per_page;

    const ALLOWED_PER_PAGE = array( 30, 100, 200 );

    function __construct() {
        parent::__construct( array(
            'singular' => 'Booking',
            'plural'   => 'Bookings',
            'ajax'     => false
        ) );
        $this->bookings = new \Sibooking\Model\Bookings();
        $this->inventory = new \Sibooking\Model\InventoryArray();
    }

    function show_table() {
        $this->render_shell( '<input type="hidden" name="per_page" value="' . (int) $this->per_page . '">' );
    }

    protected function shell_title() { return __( 'Bookings', 'sales-igniter-rentals-bookings-lite' ); }

    protected function shell_count() {
        return sprintf( /* translators: %d: number of bookings */ _n( '%d booking', '%d bookings', $this->shell_total, 'sales-igniter-rentals-bookings-lite' ), $this->shell_total );
    }

    protected function shell_search_placeholder() { return __( 'Order #, product or note', 'sales-igniter-rentals-bookings-lite' ); }

    protected function shell_primary() {
        return [ 'label' => __( 'Add booking', 'sales-igniter-rentals-bookings-lite' ), 'url' => admin_url( 'admin.php?page=sibooking-bookings-edit&action=new' ) ];
    }

    protected function shell_filters() {
        // Read-only: the current list filters (sanitised) pick what this screen shows; nothing is saved, and the bulk actions check their nonce.
        $current = isset( $_REQUEST['sib_state'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['sib_state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
        $states  = \Sibooking\Model\Bookings::listStates();
        $counts  = $this->bookings->getBookingsStateCounts( array_keys( $states ) );
        $labels  = [ '' => __( 'All', 'sales-igniter-rentals-bookings-lite' ) ] + wp_list_pluck( $states, 'label' );
        $out = [];
        foreach ( $labels as $state => $label ) {
            $out[] = [
                'label'   => $label,
                'url'     => $this->shell_url( [ 'sib_state' => $state === '' ? null : $state ] ),
                'current' => $current === $state,
                'count'   => $counts[ $state === '' ? 'all' : $state ],
            ];
        }
        return $out;
    }

    protected function shell_extra_toolbar() {
        $html = '<label class="sib-field sib-field-select"><select name="per_page" data-sib-autosubmit="1" aria-label="' . esc_attr__( 'Rows per page', 'sales-igniter-rentals-bookings-lite' ) . '">';
        foreach ( self::ALLOWED_PER_PAGE as $option ) {
            $html .= '<option value="' . (int) $option . '"' . selected( $this->per_page, $option, false ) . '>' . esc_html( sprintf( /* translators: %d: rows per page */ __( '%d per page', 'sales-igniter-rentals-bookings-lite' ), $option ) ) . '</option>';
        }
        return $html . '</select></label>';
    }

    protected function shell_footer() {
        $html = '<div class="sib-panelfoot"><div class="sib-legend">';
        foreach ( \Sibooking\Model\Bookings::listStates() as $state ) {
            $html .= '<span>' . Format::pill( $state['pill'], $state['label'] ) . '</span>';
        }
        return $html . '</div></div>';
    }

    function get_table_classes() {
        return array( 'widefat', 'fixed', 'striped', $this->_args['plural'] );
    }

    /**
     * Message to show if no designation found
     *
     * @return void
     */
    function no_items() {
        esc_html_e( 'No Bookings Found', 'sales-igniter-rentals-bookings-lite' );
    }

    /**
     * Default column values if no callback found
     *
     * @param  object  $item
     * @param  string  $column_name
     *
     * @return string
     */
    function column_default( $item, $column_name ) {

        switch ( $column_name ) {
            case 'start_datetime':
                return $item->start_datetime;

            case 'end_datetime':
                return $item->end_datetime;

//            case 'rental_duration':
//                return $item->rental_duration;

            case 'product_id':
                return $item->product_id;

            case 'order_id':
                return $item->order_id;

//            case 'notes':
//                return $item->notes;

            default:
                return isset( $item->$column_name ) ? $item->$column_name : '';
        }
    }

    /**
     * Get the column names
     *
     * @return array
     */
    function get_columns() {
        // a Guests column after the quantity once any product counts guests
        return Format::withGuestsColumn( array(
            'cb'             => '<input type="checkbox" />',
            'start_datetime' => __( 'Start', 'sales-igniter-rentals-bookings-lite' ),
            'end_datetime'   => __( 'End', 'sales-igniter-rentals-bookings-lite' ),
            'product_id'     => __( 'Product', 'sales-igniter-rentals-bookings-lite' ),
            'quantity'       => __( 'Qty', 'sales-igniter-rentals-bookings-lite' ),
            'order_id'       => __( 'Order', 'sales-igniter-rentals-bookings-lite' ),
            'state'          => __( 'State', 'sales-igniter-rentals-bookings-lite' ),
            'notes'          => __( 'Notes', 'sales-igniter-rentals-bookings-lite' ),
        ) );
    }

    function column_guests( $item ) {
        return Format::guests( $item );
    }

    function column_start_datetime( $item ) {
        $actions           = array();
        $actions['edit']   = sprintf( '<a href="%s" data-id="%d" title="%s">%s</a>', admin_url( 'admin.php?page=sibooking-bookings-edit&action=edit&id=' . $item->booking_id ), $item->booking_id, __( 'Edit this booking', 'sales-igniter-rentals-bookings-lite' ), __( 'Edit', 'sales-igniter-rentals-bookings-lite' ) );
        $actions['delete'] = sprintf( '<a href="%s" class="submitdelete" data-id="%d" title="%s">%s</a>', admin_url( 'admin.php?page=sibooking-bookings&action=delete&booking_id=' . $item->booking_id ), $item->booking_id, __( 'Delete this booking', 'sales-igniter-rentals-bookings-lite' ), __( 'Delete', 'sales-igniter-rentals-bookings-lite' ) );
        // on a phone the other columns are hidden: what, how many, its state and until when (W-19)
        $until = ! empty( $item->end_datetime ) && '0000-00-00 00:00:00' !== $item->end_datetime
            ? '<span class="sib-mono">' . esc_html( sibooking_onward_arrow() . ' ' . date_i18n( wc_date_format(), strtotime( $item->end_datetime ) ) ) . '</span>'
            : '';
        $line  = Format::booking_state_pill( $item )
            . '<span>' . Format::product( $item->product_id, (int) $item->order_id, (int) ( $item->item_id ?? 0 ) ) . ' <span class="sib-mono">&times;' . (int) $item->quantity . '</span></span>'
            . $until;
        return Format::when( $item->start_datetime ) . '<span class="sib-sub sib-mono">#' . (int) $item->booking_id . '</span>' . $this->shell_phone_line( $line ) . $this->row_actions( $actions );
    }


    function column_end_datetime( $item ) {
        return Format::when( $item->end_datetime );
    }

    function column_quantity( $item ) {
        return '<span class="sib-mono">' . (int) $item->quantity . '</span>';
    }

    function column_state( $item ) {
        return Format::booking_state_pill( $item );
    }

    function column_notes( $item ) {
        return $item->notes !== '' && $item->notes !== null ? '<span class="sib-muted">' . esc_html( $item->notes ) . '</span>' : '<span class="sib-muted">—</span>';
    }

    function column_product_id( $item ) {
        return Format::product( $item->product_id, (int) $item->order_id, (int) ( $item->item_id ?? 0 ) );
    }

    function column_order_id( $item ) {
        return Format::order( $item->order_id );
    }


    /**
     * Render the checkbox column
     *
     * @param  object  $item
     *
     * @return string
     */
    function column_cb( $item ) {
        return sprintf(
            '<input type="checkbox" name="booking_id[]" value="%d" />', $item->booking_id
        );
    }


    /**
     * Get sortable columns
     *
     * @return array
     */
    function get_sortable_columns() {
        return array(
            'start_datetime' => array( 'start_datetime', false ),
            'end_datetime'   => array( 'end_datetime', false ),
            'quantity'       => array( 'quantity', false ),
            'order_id'       => array( 'order_id', false ),
        );
    }

    /**
     * Set the bulk actions
     *
     * @return array
     */
    function get_bulk_actions() {
        $actions = array(
            'delete'  => __( 'Delete', 'sales-igniter-rentals-bookings-lite' ),
        );
        return $actions;
    }

    public function process_bulk_action() {
        // Detect when a bulk action is being triggered.

        if ( 'delete' === $this->current_action() ) {
            check_admin_referer( 'bulk-' . $this->_args['plural'] );
            if ( ! current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::OPERATE ) ) ) {
                return;
            }
            $ids = isset( $_REQUEST['booking_id'] ) ? array_map( 'absint', (array) wp_unslash( $_REQUEST['booking_id'] ) ) : array();
            if(!is_array($ids)){
                $ids = array($ids);
            }
            foreach($ids as $id){
                $this->bookings->delete($id);
            }

            $message = sprintf( /* translators: %s: number of bookings */ _n( '%s booking has been deleted.', '%s bookings have been deleted.', count($ids), 'sales-igniter-rentals-bookings-lite' ), count($ids) );
            echo '<div class="updated"><p>' . esc_html( $message ) . '</p></div>';
        }
    }

    /**
     * Set the views
     *
     * @return array
     */
    public function get_views_() {
        $status_links   = array();
        $base_link      = admin_url( 'admin.php?page=sample-page' );

        foreach ($this->counts as $key => $value) {
            $class = ( $key == $this->page_status ) ? 'current' : 'status-' . $key;
            $status_links[ $key ] = sprintf( '<a href="%s" class="%s">%s <span class="count">(%s)</span></a>', add_query_arg( array( 'status' => $key ), $base_link ), $class, $value['label'], $value['count'] );
        }

        return $status_links;
    }

    /**
     * Prepare the class items
     *
     * @return void
     */
    function prepare_items() {

        $this->process_bulk_action();
        $columns               = $this->get_columns();
        $hidden                = array( );
        $sortable              = $this->get_sortable_columns();
        $this->_column_headers = array( $columns, $hidden, $sortable );

        // Read-only: the current list filters (sanitised) pick what this screen shows; nothing is saved, and the bulk actions check their nonce.
        $requested_per_page     = isset( $_REQUEST['per_page'] ) ? intval( $_REQUEST['per_page'] ) : 30; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
        $per_page               = in_array( $requested_per_page, self::ALLOWED_PER_PAGE, true ) ? $requested_per_page : 30;
        $this->per_page         = $per_page;
        $current_page          = $this->get_pagenum();
        $offset                = ( $current_page -1 ) * $per_page;
        $this->page_status     = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( $_GET['status'] ) ) : '2'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change

        // only necessary because we have sample data
        $args = array(
            'offset' => $offset,
            'number' => $per_page,
        );

        if ( isset( $_REQUEST['orderby'] ) && isset( $_REQUEST['order'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
            $args['orderby'] = sanitize_key( wp_unslash( $_REQUEST['orderby'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
            $args['order']   = sanitize_key( wp_unslash( $_REQUEST['order'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
        }

        $search = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
        if ( $search !== '' ) {
            $args['s'] = $search;
        }
        if ( ! empty( $_REQUEST['sib_state'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
            $args['state'] = sanitize_text_field( wp_unslash( $_REQUEST['sib_state'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
        }
        $this->items       = $this->bookings->getBookings( $args );
        // DBQ-02: the page's orders and products in one go, not one per row
        Format::prime( wp_list_pluck( (array) $this->items, 'order_id' ), wp_list_pluck( (array) $this->items, 'product_id' ) );
        $total_items       = $this->bookings->getBookingsCount( $args );
        $this->shell_total = $total_items;
        $this->set_pagination_args( array(
            'total_items' => $total_items,
            'per_page'    => $per_page
        ) );
    }
}
