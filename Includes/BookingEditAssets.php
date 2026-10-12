<?php

namespace Sibooking\Includes;

use Sibooking\Model\CalendarConfig;
use Sibooking\Model\CalendarStyle;

/**
 * The date pickers on the booking add / edit page (admin.php?page=sibooking-bookings-edit).
 *
 * The four date fields (start, start with turnover, end, end with turnover) open the
 * same flatpickr skin the storefront uses (stock 4.6.13, sibooking-calendar-ui.css, the
 * Calendar Styler colour / radius / style), in single-date mode with a time row. The
 * displayed value follows the "Customer Side Date Field Input" and "Customer Side
 * Time Field" settings; the posted value stays the database format (Y-m-d H:i:s).
 * Nothing is copied: once a Start / End date is picked, its still-empty turnover picker
 * opens on that date; a filled turnover is left alone (Assets/admin/js/booking-edit.js).
 */
class BookingEditAssets {

    const SCREEN_SUFFIX = '_page_sibooking-bookings-edit';

    /** The nonce of the pickers' availability request (ajax_days()). */
    const DAYS_NONCE = 'sibooking_booking_edit_days';

    public function init() {
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ], 20 );
        add_action( 'wp_ajax_sibooking_booking_edit_days', [ $this, 'ajax_days' ] );
    }

    /**
     * What the pickers mark for a product (MVP-10, as the order screen's editor): the units other
     * bookings hold on each day they book whole, this booking left out, the stock, and the closed
     * days. Never a refusal: a fully booked day stays a day staff can pick.
     *
     * @param int $productId the product or variation the booking is for
     * @param int $bookingId the booking being edited, 0 for a new one
     * @return array{stock:int,booked:array<string,int>,closed:array}|null null for an unknown product
     */
    public static function days_for( $productId, $bookingId = 0 ) {
        $product = wc_get_product( (int) $productId );
        if ( ! $product ) {
            return null;
        }
        $pool      = \Sibooking\Model\StockPool::id( $product->get_id() );
        $inventory = new \Sibooking\Model\Inventory();
        $stock     = (int) $inventory->getMaxQty( $pool );
        $booked    = [];
        if ( $stock > 0 && $stock < \Sibooking\Model\Inventory::UNLIMITED ) {
            $from      = \Sibooking\Model\Clock::today()->subDays( 31 )->format( \Sibooking\Model\Clock::MYSQL );
            $rows      = ( new \Sibooking\Model\Bookings() )->getReservationsForProduct( $pool, $from, '9999-12-31 23:59:59', [], (int) $bookingId );
            $intervals = ( new \Sibooking\Model\InventoryArray() )->buildInventoryArrayFromReservations( $rows );
            $booked    = AdminOrderDates::booked_days( $inventory->getFullyBookedDays( (int) $pool, $intervals ) );
        } else {
            $stock = 0; // unlimited or unmanaged: nothing to count
        }
        $closedFor = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
        return [
            'stock'  => $stock,
            'booked' => $booked,
            'closed' => array_values( (array) ( new \Sibooking\Model\DisabledDates() )->get_disabled_dates_by_product( $closedFor, true, 'both' ) ),
        ];
    }

    /** wp_ajax_sibooking_booking_edit_days: days_for() for the product the form names. */
    public function ajax_days() {
        check_ajax_referer( self::DAYS_NONCE, 'nonce' );
        if ( ! current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::OPERATE ) ) ) {
            wp_send_json_error( [ 'message' => __( 'You are not allowed to do that.', 'sales-igniter-rentals-bookings-lite' ) ], 403 );
        }
        $productId = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
        $bookingId = isset( $_POST['booking_id'] ) ? absint( wp_unslash( $_POST['booking_id'] ) ) : 0;
        $days      = self::days_for( $productId, $bookingId );
        if ( null === $days ) {
            wp_send_json_error( [ 'message' => __( 'Unknown product.', 'sales-igniter-rentals-bookings-lite' ) ], 404 );
        }
        wp_send_json_success( $days );
    }

    /** @param \WP_Screen|null $screen */
    public static function is_screen( $screen = null ) {
        $screen = $screen ?: ( function_exists( 'get_current_screen' ) ? get_current_screen() : null );
        return (bool) ( $screen && substr( (string) $screen->id, -strlen( self::SCREEN_SUFFIX ) ) === self::SCREEN_SUFFIX );
    }

    public function enqueue() {
        if ( ! self::is_screen() || ! current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::OPERATE ) ) ) {
            return;
        }
        $ver = function ( $path ) {
            $file = SIBOOKING_PLUGIN_ROOT . $path;
            return SIBOOKING_VERSION . ( file_exists( $file ) ? '.' . filemtime( $file ) : '' );
        };
        $style = new CalendarStyle();
        wp_enqueue_style( 'sib-flatpickr-413', SIBOOKING_URL . 'Assets/public/css/flatpickr-4.6.13.css', [], '4.6.13' );
        wp_enqueue_style( 'sibooking-calendar-ui-admin', SIBOOKING_URL . 'Assets/public/css/sibooking-calendar-ui.css', [ 'sib-flatpickr-413' ], $ver( 'Assets/public/css/sibooking-calendar-ui.css' ) );
        LoadAssets::flatpickr_rtl( 'sibooking-calendar-ui-admin' );
        wp_add_inline_style( 'sibooking-calendar-ui-admin', wp_strip_all_tags( $style->getCssVariables() ) );
        wp_enqueue_style( 'sibooking-booking-edit', SIBOOKING_URL . 'Assets/admin/css/booking-edit.css', [ 'sibooking-calendar-ui-admin' ], $ver( 'Assets/admin/css/booking-edit.css' ) );

        // same capture as Includes\AdminOrderDates: stock 4.6.13 in the footer, exposed as
        // window.sibookingFlatpickr413, so the patched 4.6.9 other admin screens load stays untouched
        wp_enqueue_script( 'sib-flatpickr-413', SIBOOKING_URL . 'Assets/public/js/flatpickr-4.6.13.js', [], '4.6.13', true );
        wp_add_inline_script( 'sib-flatpickr-413', 'window.sibookingFlatpickrPrev = window.flatpickr;', 'before' );
        wp_add_inline_script( 'sib-flatpickr-413', 'window.sibookingFlatpickr413 = window.flatpickr; if ( window.sibookingFlatpickrPrev ) { window.flatpickr = window.sibookingFlatpickrPrev; }', 'after' );
        wp_enqueue_script( 'sibooking-booking-edit', SIBOOKING_URL . 'Assets/admin/js/booking-edit.js', [ 'jquery', 'sib-flatpickr-413' ], $ver( 'Assets/admin/js/booking-edit.js' ), true );
        wp_localize_script( 'sibooking-booking-edit', 'sibookingBookingEdit', $this->config() );
    }

    /** Everything booking-edit.js needs. */
    public function config() {
        $style  = new CalendarStyle();
        $config = new CalendarConfig();
        $may    = OverbookAccess::allowed();
        return [
            'dateFormat'      => self::flatpickr_format( (string) $config->getDateInputFormat() ?: 'F j, Y' ),
            'timeFormat'      => self::flatpickr_format( (string) \Sibooking\Model\Config::option( 'sibooking_customer_side_time_field_input' ) ?: 'g:i a' ),
            'time24'          => (bool) preg_match( '/[GH]/', (string) \Sibooking\Model\Config::option( 'sibooking_customer_side_time_field_input' ) ?: 'g:i a' ),
            'minuteIncrement' => (int) $style->getSlotInterval(),
            'storeOpen'       => substr( (string) $config->getStoreOpenTime(), 0, 5 ),
            'storeClose'      => substr( (string) $config->getStoreCloseTime(), 0, 5 ),
            'locale'          => $style->getPickerLocale(),
            'wrapperClasses'  => $style->getWrapperClasses(),
            // the turnover picker that opens (when still empty) after its date is picked
            'follow'          => [
                'start_with_buffer_datetime' => 'start_datetime',
                'end_with_buffer_datetime'   => 'end_datetime',
            ],
            // the field an empty picker opens on (its date and time), see booking-edit.js
            'anchors'         => [
                'start_with_buffer_datetime' => 'start_datetime',
                'end_datetime'               => 'start_datetime',
                'end_with_buffer_datetime'   => 'end_datetime',
            ],
            // MVP-10: the days other bookings fill, marked as on the order screen (ajax_days())
            'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
            'daysNonce'       => wp_create_nonce( self::DAYS_NONCE ),
            'i18n'            => [
                'legendAvail'  => __( 'Available', 'sales-igniter-rentals-bookings-lite' ),
                'legendPart'   => __( 'Partly booked', 'sales-igniter-rentals-bookings-lite' ),
                // staff may book a full day only when they may overbook (MVP-13)
                'legendFull'   => $may ? __( 'Fully booked: staff can still book', 'sales-igniter-rentals-bookings-lite' ) : __( 'Fully booked', 'sales-igniter-rentals-bookings-lite' ),
                'legendClosed' => __( 'Closed', 'sales-igniter-rentals-bookings-lite' ),
                'fullCount'    => $may
                    /* translators: 1: units free, 2: units in stock */
                    ? __( 'Fully booked (%1$s of %2$s free). You can still book it: it will overbook.', 'sales-igniter-rentals-bookings-lite' )
                    /* translators: 1: units free, 2: units in stock */
                    : __( 'Fully booked (%1$s of %2$s free).', 'sales-igniter-rentals-bookings-lite' ),
                /* translators: 1: units free, 2: units in stock */
                'partCount'    => __( 'Partly booked: %1$s of %2$s free', 'sales-igniter-rentals-bookings-lite' ),
                'closed'       => __( 'Closed', 'sales-igniter-rentals-bookings-lite' ),
            ],
        ];
    }

    /**
     * PHP date() tokens to flatpickr's. The date tokens the settings offer (d j D l m n F M Y y)
     * mean the same in both; the time tokens differ and PHP's "jS" is flatpickr's "J".
     *
     * @param string $php
     * @return string
     */
    public static function flatpickr_format( $php ) {
        $map = [
            'jS' => 'J',
            'g'  => 'h', // 12-hour, no leading zero
            'h'  => 'G', // 12-hour, leading zero
            'G'  => 'H', // 24-hour (flatpickr always pads)
            'H'  => 'H',
            'i'  => 'i',
            's'  => 'S',
            'a'  => 'K', // flatpickr has one AM/PM token
            'A'  => 'K',
        ];
        $out = '';
        $len = strlen( $php );
        for ( $i = 0; $i < $len; $i++ ) {
            $c = $php[ $i ];
            if ( $c === '\\' && $i + 1 < $len ) {
                $out .= '\\' . $php[ ++$i ];
                continue;
            }
            if ( $c === 'j' && $i + 1 < $len && $php[ $i + 1 ] === 'S' ) {
                $out .= 'J';
                $i++;
                continue;
            }
            $out .= isset( $map[ $c ] ) ? $map[ $c ] : $c;
        }
        return $out;
    }
}
