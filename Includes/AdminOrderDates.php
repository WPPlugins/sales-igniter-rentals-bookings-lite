<?php

namespace Sibooking\Includes;

use Sibooking\Vendor\Carbon\Carbon;
use Sibooking\Ajax\Calendar;
use Sibooking\Model\Bookings;
use Sibooking\Model\Buffer;
use Sibooking\Model\CalendarConfig;
use Sibooking\Model\CalendarStyle;
use Sibooking\Model\Inventory;
use Sibooking\Model\PriceCalculation;
use Sibooking\Model\Guests;
use Sibooking\Model\Utility;

/**
 * Rental date editor on the WooCommerce admin order screen (HPOS and legacy).
 *
 * Each rental line item shows a "Rental: Mon 14 Sep → Wed 16 Sep · 2 days" summary
 * instead of the raw sibooking-from / sibooking-to meta rows, with an "Edit dates"
 * control that opens a real calendar (Assets/admin/js/order-dates.js). Availability
 * shown there excludes the order's own reservations. Changes are written through
 * apply(): item meta, the booking row in place (buffers recalculated, booking id and
 * send / return progress kept), optional line re-pricing and an order note — either
 * straight away over AJAX (Ajax\OrderDates) or with the order's Update button
 * (sibooking_od[item_id] hidden fields, read in save_posted_dates()).
 */
class AdminOrderDates {

    const NONCE = 'sibooking_order_dates';
    const FIELD = 'sibooking_od';

    /** @var Order */
    public $order;
    /** @var Bookings */
    public $bookings;
    /** @var Buffer */
    public $buffer;
    /** @var Inventory */
    public $inventory;
    /** @var Calendar */
    public $calendar;
    /** @var Validation */
    public $validation;

    public function __construct() {
        $this->order      = new Order();
        $this->bookings   = new Bookings();
        $this->buffer     = new Buffer();
        $this->inventory  = new Inventory();
        $this->calendar   = new Calendar();
        $this->validation = new Validation();
    }

    public function init() {
        add_action( 'woocommerce_after_order_itemmeta', [ $this, 'render_item_editor' ], 10, 3 );
        add_filter( 'woocommerce_hidden_order_itemmeta', [ $this, 'hide_date_meta' ], 30 );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ], 20 );
        // Update button: dates picked in the editor but not yet applied travel as
        // sibooking_od[item_id][from|to|reprice]. Priority 20 so WooCommerce's own
        // item save (WC_Meta_Box_Order_Items::save at 10) has already run.
        add_action( 'woocommerce_process_shop_order_meta', [ $this, 'save_posted_dates' ], 20, 2 );
        add_action( 'admin_notices', [ $this, 'print_notices' ] );
    }

    /* ------------------------------------------------------------------ screen */

    /** True on the order edit screen, whichever storage WooCommerce uses. */
    public function is_order_screen() {
        if ( ! function_exists( 'get_current_screen' ) ) {
            return false;
        }
        $screen = get_current_screen();
        if ( ! $screen ) {
            return false;
        }
        // the editor, never the HPOS orders list (same screen id)
        return LoadAssets::is_order_edit_screen();
    }

    public function enqueue() {
        if ( ! $this->is_order_screen() || ! current_user_can( 'edit_shop_orders' ) ) {
            return;
        }
        $ver = function ( $path ) {
            $file = SIBOOKING_PLUGIN_ROOT . $path;
            return SIBOOKING_VERSION . ( file_exists( $file ) ? '.' . filemtime( $file ) : '' );
        };
        wp_enqueue_style( 'sib-flatpickr-413', SIBOOKING_URL . 'Assets/public/css/flatpickr-4.6.13.css', [], '4.6.13' );
        wp_enqueue_style( 'sibooking-order-dates', SIBOOKING_URL . 'Assets/admin/css/order-dates.css', [ 'sib-flatpickr-413' ], $ver( 'Assets/admin/css/order-dates.css' ) );
        LoadAssets::flatpickr_rtl( 'sibooking-order-dates' );
        // The "Booking Calendar" box loads flatpickr in the <head>. This editor's copy goes
        // in the footer, is captured as window.sibookingFlatpickr413 and the earlier global is
        // put back, so each keeps the instance it was set up with.
        wp_enqueue_script( 'sib-flatpickr-413', SIBOOKING_URL . 'Assets/public/js/flatpickr-4.6.13.js', [], '4.6.13', true );
        wp_add_inline_script( 'sib-flatpickr-413', 'window.sibookingFlatpickrPrev = window.flatpickr;', 'before' );
        wp_add_inline_script( 'sib-flatpickr-413', 'window.sibookingFlatpickr413 = window.flatpickr; if ( window.sibookingFlatpickrPrev ) { window.flatpickr = window.sibookingFlatpickrPrev; }', 'after' );
        wp_enqueue_script( 'sibooking-order-dates', SIBOOKING_URL . 'Assets/admin/js/order-dates.js', [ 'jquery', 'sib-flatpickr-413' ], $ver( 'Assets/admin/js/order-dates.js' ), true );
        wp_localize_script( 'sibooking-order-dates', 'sibookingOrderDates', [
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( self::NONCE ),
            'field'    => self::FIELD,
            'i18n'     => [
                'loading'     => __( 'Loading calendar…', 'sales-igniter-rentals-bookings-lite' ),
                'checking'    => __( 'Checking availability…', 'sales-igniter-rentals-bookings-lite' ),
                'saving'      => __( 'Saving…', 'sales-igniter-rentals-bookings-lite' ),
                'saved'       => __( 'Dates saved', 'sales-igniter-rentals-bookings-lite' ),
                'failed'      => __( 'Could not save — try again', 'sales-igniter-rentals-bookings-lite' ),
                'start'       => __( 'Start', 'sales-igniter-rentals-bookings-lite' ),
                'end'         => __( 'End', 'sales-igniter-rentals-bookings-lite' ),
                /* Not a word, so not translated: sibooking_onward_arrow() is the single
                   source of truth for which way the arrow points. See its docblock. */
                'arrow'       => sibooking_onward_arrow(),
                'pickEnd'     => __( 'Now pick the end date', 'sales-igniter-rentals-bookings-lite' ),
                'pickStart'   => __( 'Pick the start date', 'sales-igniter-rentals-bookings-lite' ),
                'pickTimes'   => __( 'Set the start and end times', 'sales-igniter-rentals-bookings-lite' ),
                'apply'       => __( 'Apply dates', 'sales-igniter-rentals-bookings-lite' ),
                'cancel'      => __( 'Cancel', 'sales-igniter-rentals-bookings-lite' ),
                'priceFor'    => __( 'Price for these dates:', 'sales-igniter-rentals-bookings-lite' ),
                'current'     => __( 'currently', 'sales-igniter-rentals-bookings-lite' ),
                'reprice'     => __( 'Update the line total', 'sales-igniter-rentals-bookings-lite' ),
                'paidNote'    => __( 'The order is paid — totals are left unchanged unless you tick this.', 'sales-igniter-rentals-bookings-lite' ),
                'legendFull'  => __( 'Fully booked by other orders', 'sales-igniter-rentals-bookings-lite' ),
                'legendClosed'=> __( 'Closed', 'sales-igniter-rentals-bookings-lite' ),
                'legendOwn'   => __( 'Current dates', 'sales-igniter-rentals-bookings-lite' ),
                'full'        => __( 'Fully booked by other orders', 'sales-igniter-rentals-bookings-lite' ),
                'closed'      => __( 'Closed', 'sales-igniter-rentals-bookings-lite' ),
                'pending'     => __( 'Will be saved with Update', 'sales-igniter-rentals-bookings-lite' ),
                'unavailable' => __( 'Not available', 'sales-igniter-rentals-bookings-lite' ),
                'unchanged'   => __( 'These are the current dates', 'sales-igniter-rentals-bookings-lite' ),
                'orderTotal'  => __( 'Order total', 'sales-igniter-rentals-bookings-lite' ),
                'sameDay'     => __( 'Same day', 'sales-igniter-rentals-bookings-lite' ),
            ],
        ] );
    }

    /* --------------------------------------------------------------- display */

    /**
     * Keep the raw date rows out of the admin item meta table -- the editor shows
     * them. The order-preview modal on the orders list keeps them (it has no editor).
     */
    public function hide_date_meta( $hidden ) {
        // the filter is only read by WooCommerce's admin item templates, so no is_admin() guard
        // Read-only: which WooCommerce admin request this is (the order preview); nothing is saved.
        if ( wp_doing_ajax() && isset( $_REQUEST['action'] ) && 'woocommerce_get_order_details' === sanitize_key( wp_unslash( $_REQUEST['action'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which WooCommerce screen is asking decides which meta keys to hide; WooCommerce checked its own nonce for that request
            return $hidden;
        }
        $hidden[] = 'sibooking-from';
        $hidden[] = 'sibooking-to';
        return $hidden;
    }

    /**
     * @param int                     $item_id
     * @param \WC_Order_Item          $item
     * @param \WC_Product|null|false  $product
     */
    public function render_item_editor( $item_id, $item, $product ) {
        if ( ! $item instanceof \WC_Order_Item_Product ) {
            return;
        }
        $from = (string) $item->get_meta( 'sibooking-from' );
        $to   = (string) $item->get_meta( 'sibooking-to' );
        $bookable = $product && sibooking_is_booking( $product ) && empty( $item->get_meta( '_sibooking-isbookingpurchase' ) );
        if ( $from === '' && ! $bookable ) {
            return;
        }
        $parent   = $product && ( $product->is_type( 'composite' ) || $product->is_type( 'bundle' ) );
        $editable = $bookable && ! $parent && current_user_can( 'edit_shop_orders' );
        $useTime  = $this->uses_time( $item->get_product_id() );
        echo wp_kses( $this->editor_html( $item, $from, $to, $useTime, $editable ), self::editor_allowed_html() );
    }

    /** What editor_html() builds; the panel inside it is filled in by order-dates.js. */
    public static function editor_allowed_html() {
        return [
            'div'    => [ 'class' => true, 'hidden' => true, 'data-item' => true, 'data-order' => true, 'data-product' => true, 'data-editable' => true ],
            'span'   => [ 'class' => true ],
            'strong' => [],
            'button' => [ 'type' => true, 'class' => true ],
            'svg'    => [ 'width' => true, 'height' => true, 'viewbox' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'aria-hidden' => true ],
            'rect'   => [ 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true ],
            'path'   => [ 'd' => true ],
        ];
    }

    /** @return string */
    public function editor_html( \WC_Order_Item_Product $item, $from, $to, $useTime, $editable ) {
        $icon = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 9h18M8 2v4M16 2v4"/></svg>';
        $html  = '<div class="sib-od' . ( $from === '' ? ' sib-od--empty' : '' ) . '" data-item="' . (int) $item->get_id() . '" data-order="' . (int) $item->get_order_id() . '" data-product="' . (int) $item->get_product_id() . '" data-editable="' . ( $editable ? '1' : '0' ) . '">';
        $html .= '<div class="sib-od-summary">' . $icon . '<span class="sib-od-text">' . $this->summary_html( $from, $to, $useTime, $item->get_product_id() ) . '</span>';
        // "· 3 guests": the party is part of what was booked (guest mode, Guests tab)
        $guests = \Sibooking\Model\Guests::fromOrderItem( $item );
        if ( $guests && ! \Sibooking\Model\Guests::isEmpty( $guests ) ) {
            $html .= ' <span class="sib-od-guests">· ' . esc_html( \Sibooking\Model\Guests::summary( $guests, \Sibooking\Model\Guests::config( $item->get_product_id() ) ) ) . '</span>';
        }
        if ( $editable ) {
            $label = $from === '' ? __( 'Set dates', 'sales-igniter-rentals-bookings-lite' ) : __( 'Edit dates', 'sales-igniter-rentals-bookings-lite' );
            $html .= '<button type="button" class="button sib-od-edit">' . esc_html( $label ) . '</button>';
        }
        $html .= '</div><div class="sib-od-panel" hidden></div></div>';
        return $html;
    }

    /**
     * "Rental: Mon 14 Sep 10:00 → Wed 16 Sep 10:00 · 2 days" (dates as text, no tags inside);
     * "· 3 nights" for a product priced per night, as the storefront words it.
     */
    public function summary_html( $from, $to, $useTime, $productId = 0 ) {
        if ( $from === '' || $to === '' ) {
            return '<strong>' . esc_html__( 'Rental:', 'sales-igniter-rentals-bookings-lite' ) . '</strong> <span class="sib-od-none">' . esc_html__( 'no dates set yet', 'sales-igniter-rentals-bookings-lite' ) . '</span>';
        }
        return '<strong>' . esc_html__( 'Rental:', 'sales-igniter-rentals-bookings-lite' ) . '</strong> '
            . '<span class="sib-od-from">' . esc_html( $this->short_date( $from, $useTime ) ) . '</span>'
            . ' <span class="sib-od-arrow">' . esc_html( sibooking_onward_arrow() ) . '</span> '
            . '<span class="sib-od-to">' . esc_html( $this->short_date( $to, $useTime ) ) . '</span>'
            . ' <span class="sib-od-len">· ' . esc_html( $this->length_label( $from, $to, $useTime, $productId ) ) . '</span>';
    }

    /** Mon 14 Sep [2027] [10:00 am] */
    public function short_date( $datetime, $useTime ) {
        $ts = strtotime( $datetime );
        if ( ! $ts ) {
            return (string) $datetime;
        }
        $format = 'D j M' . ( gmdate( 'Y', $ts ) !== \Sibooking\Model\Clock::now()->format( 'Y' ) ? ' Y' : '' );
        if ( $useTime ) {
            $format .= ' ' . wc_time_format();
        }
        return date_i18n( $format, $ts );
    }

    /** "2 days", "1 day", "4 hours"; "3 nights" when the product is priced per night (Price::lengthUnit()). */
    public function length_label( $from, $to, $useTime, $productId = 0 ) {
        $unit    = $productId ? Price::lengthUnit( $productId ) : 'day';
        $seconds = strtotime( $to ) - strtotime( $from );
        if ( $seconds <= 0 ) {
            return Price::lengthText( 1, $unit );
        }
        if ( $useTime && $seconds < DAY_IN_SECONDS ) {
            $hours = max( 1, (int) round( $seconds / HOUR_IN_SECONDS ) );
            return sprintf( /* translators: %d: hours */ _n( '%d hour', '%d hours', $hours, 'sales-igniter-rentals-bookings-lite' ), $hours );
        }
        $days = max( 1, (int) ceil( $seconds / DAY_IN_SECONDS ) );
        return Price::lengthText( $days, $unit );
    }

    /* ----------------------------------------------------------------- rules */

    public function rental_type( $product_id ) {
        return \Sibooking\Model\RentalTypes::of( $product_id );
    }

    public function uses_time( $product_id ) {
        return \Sibooking\Model\RentalTypes::usesTime( $this->rental_type( $product_id ) );
    }

    /**
     * Compose the stored 'Y-m-d H:i:s' pair from the editor's date / time fields,
     * following the cart's conventions (DatesCart::getDatesPostorGlobal): a date-only
     * rental runs 00:00 → 00:00 of the last day, or → 23:59 when it is a single day.
     *
     * @return array{0:string,1:string}|\WP_Error
     */
    public function normalize_range( $fromDate, $toDate, $fromTime, $toTime, $useTime ) {
        $fromDate = trim( (string) $fromDate );
        $toDate   = trim( (string) $toDate );
        // accept a full datetime in the date field too (the save path posts what apply() stored)
        if ( preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{1,2}:\d{2})/', $fromDate, $m ) ) {
            $fromDate = $m[1];
            $fromTime = $fromTime !== '' ? $fromTime : $m[2];
        }
        if ( preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{1,2}:\d{2})/', $toDate, $m ) ) {
            $toDate = $m[1];
            $toTime = $toTime !== '' ? $toTime : $m[2];
        }
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $fromDate ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $toDate ) ) {
            return new \WP_Error( 'sibooking_dates', __( 'Pick a start and an end date', 'sales-igniter-rentals-bookings-lite' ) );
        }
        try {
            if ( $useTime ) {
                if ( $fromTime === '' || $toTime === '' ) {
                    return new \WP_Error( 'sibooking_dates', __( 'Set the start and end times', 'sales-igniter-rentals-bookings-lite' ) );
                }
                $from = $fromDate . ' ' . Carbon::parse( $fromTime )->format( 'H:i:00' );
                $to   = $toDate . ' ' . Carbon::parse( $toTime )->format( 'H:i:00' );
            } else {
                $from = $fromDate . ' 00:00:00';
                $to   = Carbon::parse( $toDate )->diffInDays( Carbon::parse( $fromDate ) ) < 1 ? $toDate . ' 23:59:00' : $toDate . ' 00:00:00';
            }
            if ( Carbon::parse( $to )->lessThanOrEqualTo( Carbon::parse( $from ) ) ) {
                return new \WP_Error( 'sibooking_dates', __( 'The end must be after the start', 'sales-igniter-rentals-bookings-lite' ) );
            }
        } catch ( \Throwable $e ) {
            return new \WP_Error( 'sibooking_dates', __( 'Those dates could not be read', 'sales-igniter-rentals-bookings-lite' ) );
        }
        return [ $from, $to ];
    }

    /**
     * What the editor's calendar needs for one line: rental type, the line's current
     * dates and quantity, closed days, the days fully booked by OTHER orders for the
     * line's quantity, and the current line total.
     */
    public function calendar_data( \WC_Order $order, \WC_Order_Item_Product $item ) {
        return $this->for_line( $order, $item, function () use ( $order, $item ) {
            return $this->line_calendar_data( $order, $item );
        } );
    }

    /**
     * Run an availability read for one order line between `sibooking_order_line_begin`
     * and `sibooking_order_line_end` ( $item, $order ), so an add-on that splits stock
     * (by location, say) can answer for the line's own share. Nothing in this plugin
     * listens; the end action fires however the read ends.
     */
    private function for_line( \WC_Order $order, \WC_Order_Item_Product $item, callable $fn ) {
        do_action( 'sibooking_order_line_begin', $item, $order );
        try {
            return $fn();
        } finally {
            do_action( 'sibooking_order_line_end', $item, $order );
        }
    }

    private function line_calendar_data( \WC_Order $order, \WC_Order_Item_Product $item ) {
        $pid  = $item->get_product_id();
        $qty  = max( 1, (int) $item->get_quantity() );
        // Ajax\Calendar excludes the order's own reservations from the inventory
        // (third argument), so the line's current days are not greyed out
        // a variation's line reads its own pool of stock (DATA-03)
        $data = $this->calendar->getCalendarData( null, $pid, [ $order->get_id() ], (int) $item->get_variation_id() );
        $full = $this->inventory->removeQuantityBelow( (array) $data['fullybooked_dates'], (int) $data['inventoryQuantity'], $qty );
        $fullDays = array_values( array_unique( array_map( function ( $d ) { return $d['date']; }, $full ) ) );
        sort( $fullDays );
        $config  = new CalendarConfig();
        $useTime = $this->uses_time( $pid );
        $from    = (string) $item->get_meta( 'sibooking-from' );
        $to      = (string) $item->get_meta( 'sibooking-to' );
        return [
            'item_id'         => $item->get_id(),
            'order_id'        => $order->get_id(),
            'product_id'      => $pid,
            'type'            => $data['calendarType'],
            'use_time'        => $useTime,
            'from'            => $from,
            'to'              => $to,
            'quantity'        => $qty,
            'stock'           => (int) $data['inventoryQuantity'],
            'full'            => $fullDays,
            'closed'          => array_values( (array) $data['disabled_dates'] ),
            'closed_start'    => array_values( (array) $data['disabled_dates_start'] ),
            'closed_end'      => array_values( (array) $data['disabled_dates_end'] ),
            'store_open'      => $data['storeopen'],
            'store_close'     => $data['storeclose'],
            'slot'            => (int) ( new CalendarStyle() )->getSlotInterval(),
            'min_length'      => $config->getMinBookingLength( $pid ),
            'max_length'      => $config->getMaxBookingLength( $pid ),
            'max_future'      => $data['maxFutureDaysDate'],
            'time_format'     => wc_time_format(),
            'line_total'      => (float) $item->get_total(),
            'line_total_html' => wc_price( (float) $item->get_total(), [ 'currency' => $order->get_currency() ] ),
            'paid'            => $order->is_paid(),
            'reprice_default' => ! $order->is_paid(),
            'summary'         => $this->summary_html( $from, $to, $useTime, $pid ),
            'guests'          => $this->guest_editor_data( $item ),
        ];
    }

    /**
     * The line's party for the editor, or null when the product counts no guests:
     * the rows to show (label, min, max) and the values now on the line.
     */
    private function guest_editor_data( \WC_Order_Item_Product $item ) {
        $config = Guests::config( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() );
        if ( Guests::MODE_OFF === $config['mode'] ) {
            return null;
        }
        $party = Guests::fromOrderItem( $item );
        if ( ! $party || Guests::isEmpty( $party ) ) {
            $party = Guests::resolve( $config, [], (int) $item->get_quantity() );
        }
        $rows = [];
        foreach ( $config['rows'] as $key => $row ) {
            $value = 'guests' === $key || 'adults' === $key
                ? ( 'adults' === $key && ( $party['adults'] || $party['children'] ) ? $party['adults'] : $party['guests'] )
                : $party[ $key ];
            $rows[] = [ 'key' => $key, 'label' => $row['label'], 'min' => (int) $row['min'], 'max' => null === $row['max'] ? null : (int) $row['max'], 'value' => (int) $value ];
        }
        return [
            'mode'    => $config['mode'],
            'rows'    => $rows,
            'label'   => __( 'Guests', 'sales-igniter-rentals-bookings-lite' ),
            'summary' => Guests::summary( $party ),
        ];
    }

    /**
     * A posted party for the editor (guests_guests, guests_adults, ...), or null when
     * none was posted (keep the line's own).
     *
     * @param array $fields
     * @return array<string,int>|null
     */
    public static function posted_guests( array $fields ) {
        $raw = [];
        foreach ( Guests::KEYS as $key ) {
            if ( isset( $fields[ 'guests_' . $key ] ) && '' !== $fields[ 'guests_' . $key ] && is_scalar( $fields[ 'guests_' . $key ] ) ) {
                $raw[ $key ] = (int) $fields[ 'guests_' . $key ];
            }
        }
        return $raw ? Guests::normalize( $raw ) : null;
    }

    /**
     * Validate a proposed range for a line and price it. Availability is checked
     * against every other order's reservations (this order's rows are excluded) for
     * the line's quantity, with the product's buffers applied to the new range the
     * way they will be stored.
     *
     * @return array{ok:bool,errors:string[],from:string,to:string,available:int,price:array|null}
     */
    public function check( \WC_Order $order, \WC_Order_Item_Product $item, $from, $to, $guests = null ) {
        return $this->for_line( $order, $item, function () use ( $order, $item, $from, $to, $guests ) {
            return $this->line_check( $order, $item, $from, $to, $guests );
        } );
    }

    private function line_check( \WC_Order $order, \WC_Order_Item_Product $item, $from, $to, $guests = null ) {
        $pid   = $item->get_product_id();
        $qty   = max( 1, (int) $item->get_quantity() );
        // the party: the one posted by the editor, else the line's own. Seats are the
        // quantity, so a new party of a seats product books that many units
        $gConfig = Guests::config( $item->get_variation_id() ? $item->get_variation_id() : $pid );
        $party   = [];
        if ( Guests::MODE_OFF !== $gConfig['mode'] ) {
            $party = is_array( $guests ) ? Guests::resolve( $gConfig, $guests, $qty ) : Guests::fromOrderItem( $item );
            if ( ! $party || Guests::isEmpty( $party ) ) {
                $party = Guests::resolve( $gConfig, [], $qty );
            }
            if ( Guests::MODE_PERSON === $gConfig['mode'] ) {
                $qty = Guests::seats( $gConfig, $party );
            }
        }
        $range = $this->normalize_range( $from, $to, '', '', $this->uses_time( $pid ) );
        if ( is_wp_error( $range ) ) {
            return [ 'ok' => false, 'errors' => [ $range->get_error_message() ], 'from' => $from, 'to' => $to, 'available' => 0, 'price' => null ];
        }
        list( $from, $to ) = $range;
        $errors = [];
        // a stay of nights is at least one night (Model\Stay), whatever the staff member picks
        if ( \Sibooking\Includes\Order::lineNightly( $item ) && \Sibooking\Model\Stay::nights( $from, $to ) < 1 ) {
            $errors[] = __( 'Choose at least one night: the check-out day must be after the check-in day.', 'sales-igniter-rentals-bookings-lite' );
        }
        if ( $party ) {
            foreach ( Guests::errors( $gConfig, $party, $qty ) as $message ) {
                $errors[] = $message;
            }
        }

        // closed days: a rental may run through one but cannot start or end on one
        $data = $this->calendar->getCalendarData( null, $pid, [ $order->get_id() ] );
        $closed = $this->validation->validate_disabled_dates( [ $from, $to ], $pid, (array) $data['disabled_dates'] );
        if ( ! $closed && ! empty( $data['disabled_dates_start'] ) ) {
            $closed = $this->validation->validate_disabled_dates( [ $from, $from ], $pid, (array) $data['disabled_dates_start'] );
        }
        if ( ! $closed && ! empty( $data['disabled_dates_end'] ) ) {
            $closed = $this->validation->validate_disabled_dates( [ $to, $to ], $pid, (array) $data['disabled_dates_end'] );
        }
        if ( $closed ) {
            $errors[] = __( 'The start or end date falls on a closed day', 'sales-igniter-rentals-bookings-lite' );
        }

        // minimum / maximum length
        $config = new CalendarConfig();
        $min = $config->getMinBookingLength( $pid );
        if ( ! empty( $min['quantity'] ) && ! empty( $min['type'] ) ) {
            $minEnd = Utility::addCarbonInterval( new Carbon( $from ), $min['quantity'], $min['type'] );
            if ( ( new Carbon( $to ) )->lessThan( $minEnd->copy()->subMinutes( 2 ) ) ) {
                $errors[] = sprintf( /* translators: 1: number, 2: unit (hours or days) */ __( 'The minimum rental length is %1$s %2$s', 'sales-igniter-rentals-bookings-lite' ), $min['quantity'], $min['type'] );
            }
        }
        $max = $config->getMaxBookingLength( $pid );
        if ( ! empty( $max['quantity'] ) && ! empty( $max['type'] ) ) {
            $maxEnd = Utility::addCarbonInterval( new Carbon( $from ), $max['quantity'], $max['type'] );
            if ( ( new Carbon( $to ) )->greaterThan( $maxEnd->copy()->addMinutes( 2 ) ) ) {
                $errors[] = sprintf( /* translators: 1: number, 2: unit (hours or days) */ __( 'The maximum rental length is %1$s %2$s', 'sales-igniter-rentals-bookings-lite' ), $max['quantity'], $max['type'] );
            }
        }

        // units free for the buffered range, this order's own rows left out
        $endForBuffer = apply_filters( 'sibooking_end_datetime_for_buffer', $to, $item );
        // the line's own rule (a stay of nights frees its check-out day, Model\Stay)
        $stay = [ 'nightly' => \Sibooking\Includes\Order::lineNightly( $item ) ];
        $sb = $this->buffer->calculateBufferBeforeStartDate( $pid, $from, $stay );
        $eb = $this->buffer->calculateBufferAfterEndDate( $pid, $endForBuffer, $stay );
        // the line's pool of stock: its variation's (own or the parent's), else the product's (DATA-03)
        $stockId   = (int) $item->get_variation_id() > 0 ? (int) $item->get_variation_id() : $pid;
        $available = (int) $this->inventory->getAvailableQuantity( $stockId, $sb, $eb, [ $order->get_id() ] );
        if ( $available < $qty ) {
            $errors[] = sprintf(
                /* translators: 1: units available, 2: units needed */
                _n( 'Only %1$d of the %2$d units needed is free for these dates', 'Only %1$d of the %2$d units needed are free for these dates', max( 0, $available ), 'sales-igniter-rentals-bookings-lite' ),
                max( 0, $available ), $qty
            );
        }

        $price = null;
        try {
            $product = $item->get_product();
            if ( $product ) {
                $dates = apply_filters( 'sibooking_adjustdates_beforeadminorder', [ 'start' => $from, 'end' => $to ], $item );
                // the whole line, party and guest fees included (PriceCalculation::linePrice)
                $line  = ( new PriceCalculation() )->linePrice( $pid, $dates['start'], $dates['end'], $qty, $party, [ 'order_item' => $item ] );
                $unit  = PriceCalculation::averageUnit( $line );
                $total = round( (float) $line['total'], wc_get_price_decimals() );
                $cur   = (float) $item->get_total();
                $price = [
                    'unit'            => $unit,
                    'quantity'        => $qty,
                    'total'           => $total,
                    'total_html'      => wc_price( $total, [ 'currency' => $order->get_currency() ] ),
                    'line_total'      => $cur,
                    'line_total_html' => wc_price( $cur, [ 'currency' => $order->get_currency() ] ),
                    'diff'            => round( $total - $cur, wc_get_price_decimals() ),
                    'diff_html'       => ( $total - $cur >= 0 ? '+' : '−' ) . wc_price( abs( $total - $cur ), [ 'currency' => $order->get_currency() ] ),
                ];
            }
        } catch ( \Throwable $e ) {
            $price = null;
        }

        return [
            'ok'        => empty( $errors ),
            'errors'    => $errors,
            'from'      => $from,
            'to'        => $to,
            'available' => $available,
            'price'     => $price,
            'summary'   => $this->summary_html( $from, $to, $this->uses_time( $pid ), $pid ),
            'unchanged' => $from === (string) $item->get_meta( 'sibooking-from' ) && $to === (string) $item->get_meta( 'sibooking-to' )
                && ( ! $party || Guests::toMeta( $party ) === Guests::toMeta( Guests::fromOrderItem( $item ) ) ),
            'guests'    => $party ? Guests::normalize( $party ) : null,
            'quantity'  => $qty,
        ];
    }

    /**
     * Change a line's rental dates: item meta, booking row in place (buffers
     * recalculated; a line without a row yet gets one), optional re-pricing, order
     * note. Nothing is written when check() refuses.
     *
     * @param  bool     $reprice  set the line total to the price for the new dates
     * @param  int|null $user_id  who is changing them (defaults to the current user)
     * @return array|\WP_Error
     */
    public function apply( \WC_Order $order, \WC_Order_Item_Product $item, $from, $to, $reprice = true, $user_id = null, $guests = null ) {
        $result = $this->check( $order, $item, $from, $to, $guests );
        if ( ! $result['ok'] ) {
            return new \WP_Error( 'sibooking_dates', implode( ' ', $result['errors'] ), $result );
        }
        $from = $result['from'];
        $to   = $result['to'];
        $pid  = $item->get_product_id();
        $oldFrom = (string) $item->get_meta( 'sibooking-from' );
        $oldTo   = (string) $item->get_meta( 'sibooking-to' );
        $datesChanged = $oldFrom !== $from || $oldTo !== $to;
        $oldParty     = Guests::fromOrderItem( $item );
        $partyChanged = ! empty( $result['guests'] ) && Guests::toMeta( $result['guests'] ) !== Guests::toMeta( $oldParty );
        $priceChanged = $reprice && $result['price'] && abs( $result['price']['diff'] ) >= 0.005;
        if ( $partyChanged ) {
            // the party is part of what was booked: its meta, and a seats line's quantity
            foreach ( Guests::KEYS as $key ) {
                $item->delete_meta_data( Guests::PREFIX . $key );
            }
            foreach ( Guests::toMeta( $result['guests'] ) as $name => $value ) {
                $item->add_meta_data( $name, $value );
            }
            if ( (int) $result['quantity'] !== (int) $item->get_quantity() ) {
                $item->set_quantity( (int) $result['quantity'] );
            }
            $item->save();
        }
        if ( ! $datesChanged && ! $priceChanged && ! $partyChanged ) {
            return [ 'changed' => false, 'from' => $from, 'to' => $to, 'summary' => $result['summary'], 'booking_id' => $this->booking_row( $order, $item )->booking_id ?? 0 ];
        }

        // 1. item meta
        $this->order->update_order_item_dates( $item, $from, $to );

        // 2. booking row -- in place, so the booking id and its send / return progress survive
        $endForBuffer = apply_filters( 'sibooking_end_datetime_for_buffer', $to, $item );
        $stay = [ 'nightly' => \Sibooking\Includes\Order::lineNightly( $item ) ];
        $sb  = $this->buffer->calculateBufferBeforeStartDate( $pid, $from, $stay );
        $eb  = $this->buffer->calculateBufferAfterEndDate( $pid, $endForBuffer, $stay );
        $row = $this->booking_row( $order, $item );
        if ( $row ) {
            $this->bookings->update( $row->booking_id, [
                'quantity'                   => $item->get_quantity(),
                'start_datetime'             => $from,
                'start_with_buffer_datetime' => $sb,
                'end_datetime'               => $to,
                'end_with_buffer_datetime'   => $eb,
                'is_booked'                  => in_array( $order->get_status(), $this->order->released_statuses(), true ) ? 0 : 1,
            ] );
            $bookingId = (int) $row->booking_id;
        } else {
            $this->order->saveOrUpdateBookings( $item, $sb, $eb, 'new' );
            $new       = $this->booking_row( $order, $item );
            $bookingId = $new ? (int) $new->booking_id : 0;
        }

        // 3. price
        $oldTotal = (float) $item->get_total();
        $newTotal = $oldTotal;
        if ( $priceChanged ) {
            $newTotal = (float) $result['price']['total'];
            $item->set_subtotal( $newTotal );
            $item->set_total( $newTotal );
            $item->save();
            $order->calculate_totals();
        }

        // 4. note
        $user = $user_id ? get_userdata( $user_id ) : wp_get_current_user();
        $who  = $user && $user->exists() ? $user->display_name : __( 'the system', 'sales-igniter-rentals-bookings-lite' );
        $useTime = $this->uses_time( $pid );
        if ( $partyChanged ) {
            // "... party changed from 2 guests to 3 guests ..."; the dates part, if any, follows
            $partyNote = sprintf(
                /* translators: 1: line item name, 2: old party, 3: new party, 4: user */
                __( 'Guests for %1$s changed from %2$s to %3$s by %4$s.', 'sales-igniter-rentals-bookings-lite' ),
                $item->get_name(),
                $oldParty ? Guests::summary( $oldParty ) : __( '(none)', 'sales-igniter-rentals-bookings-lite' ),
                Guests::summary( $result['guests'] ),
                $who
            );
        }
        if ( $datesChanged ) {
            $note = sprintf(
                /* translators: 1 item name, 2 old dates, 3 new dates, 4 user */
                __( 'Rental dates for %1$s changed from %2$s to %3$s by %4$s.', 'sales-igniter-rentals-bookings-lite' ),
                $item->get_name(),
                $oldFrom !== '' ? $this->short_date( $oldFrom, $useTime ) . ' ' . sibooking_onward_arrow() . ' ' . $this->short_date( $oldTo, $useTime ) : __( '(no dates)', 'sales-igniter-rentals-bookings-lite' ),
                $this->short_date( $from, $useTime ) . ' ' . sibooking_onward_arrow() . ' ' . $this->short_date( $to, $useTime ),
                $who
            );
        } elseif ( $partyChanged ) {
            $note = $partyNote;
            $partyNote = '';
        } else {
            $note = sprintf( /* translators: 1: line item name, 2: user name */ __( 'Rental line %1$s re-priced by %2$s.', 'sales-igniter-rentals-bookings-lite' ), $item->get_name(), $who );
        }
        if ( ! empty( $partyNote ) ) {
            $note = $partyNote . ' ' . $note;
        }
        if ( $priceChanged ) {
            $note .= ' ' . sprintf( /* translators: 1: old total, 2: new total */ __( 'Line total %1$s → %2$s.', 'sales-igniter-rentals-bookings-lite' ), wc_price( $oldTotal ), wc_price( $newTotal ) );
        } elseif ( $result['price'] && abs( $result['price']['diff'] ) >= 0.005 ) {
            $note .= ' ' . sprintf( /* translators: 1: current total, 2: price for the new dates */ __( 'Line total left at %1$s (price for the new dates would be %2$s).', 'sales-igniter-rentals-bookings-lite' ), wc_price( $oldTotal ), wc_price( $result['price']['total'] ) );
        }
        $order->add_order_note( wp_strip_all_tags( html_entity_decode( $note, ENT_QUOTES, 'UTF-8' ) ), 0, (bool) ( $user && $user->exists() ) );

        do_action( 'sibooking_admin_order_dates_changed', $order, $item, $from, $to, $oldFrom, $oldTo );

        return [
            'changed'     => true,
            'from'        => $from,
            'to'          => $to,
            'booking_id'  => $bookingId,
            'repriced'    => $priceChanged,
            'line_total'  => $newTotal,
            'order_total' => (float) $order->get_total(),
            'summary'     => $this->summary_html( $from, $to, $useTime, $item->get_product_id() ),
            'guests'      => $result['guests'],
        ];
    }

    /** The line's booking row: by item id first, then an older row no line has claimed yet. */
    public function booking_row( \WC_Order $order, \WC_Order_Item_Product $item ) {
        $row = $this->bookings->getBookingByOrderItemId( $order->get_id(), $item->get_id() );
        if ( ! $row ) {
            // an old row without its line id; never the row of another line of the same product
            $row = $this->bookings->getUnclaimedBookingByOrderIdandProductId( $order->get_id(), $item->get_product_id() );
        }
        return $row ?: null;
    }

    /* ------------------------------------------------------------ save path */

    /**
     * Dates picked in the editor and left for the order's Update button:
     * sibooking_od[item_id] = [ from, to, from_time, to_time, reprice ].
     */
    public function save_posted_dates( $order_id, $order = null ) {
        if ( empty( $_POST[ self::FIELD ] ) || ! is_array( $_POST[ self::FIELD ] ) ) {
            return;
        }
        // WooCommerce checks this nonce before it fires the hook; checked again here so
        // this handler stands on its own, then the capability
        $nonce = isset( $_POST['woocommerce_meta_nonce'] ) ? sanitize_key( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ) : '';
        if ( ! wp_verify_nonce( $nonce, 'woocommerce_save_data' ) ) {
            return;
        }
        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            return;
        }
        $order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }
        $posted = map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'sanitize_text_field' );
        $errors = [];
        $done   = 0;
        foreach ( $posted as $item_id => $fields ) {
            $item = $order->get_item( (int) $item_id );
            if ( ! $item instanceof \WC_Order_Item_Product || ! is_array( $fields ) ) {
                continue;
            }
            $fromDate = sanitize_text_field( $fields['from'] ?? '' );
            $toDate   = sanitize_text_field( $fields['to'] ?? '' );
            if ( $fromDate === '' || $toDate === '' ) {
                continue;
            }
            $range = $this->normalize_range( $fromDate, $toDate, sanitize_text_field( $fields['from_time'] ?? '' ), sanitize_text_field( $fields['to_time'] ?? '' ), $this->uses_time( $item->get_product_id() ) );
            if ( is_wp_error( $range ) ) {
                $errors[] = $item->get_name() . ': ' . $range->get_error_message();
                continue;
            }
            $result = $this->apply( $order, $item, $range[0], $range[1], ! empty( $fields['reprice'] ), null, self::posted_guests( array_map( 'sanitize_text_field', $fields ) ) );
            if ( is_wp_error( $result ) ) {
                $errors[] = $item->get_name() . ': ' . $result->get_error_message();
            } elseif ( ! empty( $result['changed'] ) ) {
                $done++;
            }
        }
        if ( $errors || $done ) {
            set_transient( $this->notice_key(), [ 'errors' => $errors, 'done' => $done ], 120 );
        }
    }

    private function notice_key() {
        return 'sibooking_od_notice_' . get_current_user_id();
    }

    public function print_notices() {
        if ( ! $this->is_order_screen() ) {
            return;
        }
        $notice = get_transient( $this->notice_key() );
        if ( ! $notice ) {
            return;
        }
        delete_transient( $this->notice_key() );
        if ( ! empty( $notice['done'] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( /* translators: %d: number of order lines */ _n( 'Rental dates updated on %d line.', 'Rental dates updated on %d lines.', $notice['done'], 'sales-igniter-rentals-bookings-lite' ), $notice['done'] ) ) . '</p></div>';
        }
        foreach ( (array) $notice['errors'] as $error ) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( __( 'Rental dates not changed —', 'sales-igniter-rentals-bookings-lite' ) . ' ' . $error ) . '</p></div>';
        }
    }
}
