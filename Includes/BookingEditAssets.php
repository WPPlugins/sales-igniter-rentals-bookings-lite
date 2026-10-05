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

    public function init() {
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ], 20 );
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
