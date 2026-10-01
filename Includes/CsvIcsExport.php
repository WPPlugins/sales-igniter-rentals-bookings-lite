<?php

namespace Sibooking\Includes;

use Sibooking\Model\Bookings;
use Sibooking\Vendor\Spatie\IcalendarGenerator\Components\Timezone;

class CsvIcsExport {

    public $bookings;

    public function __construct(){
        $this->bookings = new Bookings();
    }

    public function init(){
        add_action( 'init', [$this,'export_bookings'], 10 );
    }

    /**
     * The ICS feed at /?action=sibooking_export_bookings&key=<secret>.
     *
     * NO NONCE, BY DESIGN. Google Calendar, Outlook and Apple Calendar subscribe to
     * this URL and fetch it on their own schedule, logged out, for months: a nonce
     * would expire within a day and there is no user whose capability could be
     * checked. The URL is authorised by its secret instead -- 32 random characters
     * (FieldGroups::add_ics_export_field()) shown only on the Bookings Calendar
     * screen, compared in constant time. Reading the feed changes nothing.
     */
    public function export_bookings($filters = []){
        $action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- calendar-app feed, authorised by its secret key (see above)
        if ( 'sibooking_export_bookings' !== $action ) {
            return;
        }
        $given = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- calendar-app feed, authorised by its secret key (see above)
        if ( ! self::key_is_valid( $given ) ) {
            wp_die( esc_html__( 'This calendar feed link is not valid. Copy the ICS feed link again from Rentals > Calendar.', 'sales-igniter-rentals-bookings-lite' ), '', [ 'response' => 403 ] );
        }

        $bookings = $this->bookings->getAllBookings();
        $calendar = \Sibooking\Vendor\Spatie\IcalendarGenerator\Components\Calendar::create();

        // timezone follows wordpress timezone in settings > general
        $timezone = Timezone::create(wp_timezone_string());
        $calendar->timezone($timezone);
        //$calendar->withoutTimezone();

        // combine bookings with same order id and convert objects to arrays
        $bookings = $this->combine_bookings($bookings);

        $events = [];
        foreach ($bookings as $booking){
            $order = wc_get_order($booking['order_id']);
            $name = 'reservation';
            $unique = $booking['booking_id'];
            if(is_object($order)){
                $name = $order->get_order_number() . ' ' . $order->get_formatted_billing_full_name();
                $unique = $order->get_order_number();
            }
            $events[] = \Sibooking\Vendor\Spatie\IcalendarGenerator\Components\Event::create()
                ->uniqueIdentifier($unique)
                ->name($name)
                ->description($booking['description'])
                ->startsAt(new \DateTime($booking['start_datetime']),wp_timezone_string())
                ->endsAt(new \DateTime($booking['end_datetime']),wp_timezone_string());
        }
        $calendar->event($events);

        $export_type = 'ical';
        $filename = 'icalexport.ics';
        $headers = apply_filters( 'sibooking_export_bookings_headers', array(
            'Content-type'        => $export_type === 'ical' ? 'text/calendar' : 'text/csv',
            'charset'             => 'utf-8',
            'Content-Disposition' => 'attachment',
            'filename'            => $filename,
            'Cache-Control'       => 'no-cache, must-revalidate',  // HTTP/1.1
            'Expires'             => 'Sat, 26 Dec 1992 00:50:00 GMT'  // Expired date to force third-party apps to refresh soon
        ), $export_type );
        header( 'Content-type: ' . $headers[ 'Content-type' ] . '; charset=' . $headers[ 'charset' ] );
        header( 'Content-Disposition: ' . $headers[ 'Content-Disposition' ] . '; filename=' . $headers[ 'filename' ] );
        header( 'Cache-Control: ' . $headers[ 'Cache-Control' ] );
        header( 'Expires: ' . $headers[ 'Expires' ] );
        // the body is iCalendar, never HTML: no browser may sniff it into a page
        header( 'X-Content-Type-Options: nosniff' );
        // RFC 5545 text. Spatie's generator escapes every value for iCalendar (commas,
        // semicolons, backslashes, line folding); HTML-escaping it on top would turn a
        // product called "Tom & Jerry" into "Tom &amp; Jerry" in the customer's calendar.
        echo $calendar->get(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/calendar download served with nosniff, escaped for iCalendar by the generator
        exit;
    }

    /**
     * @param string $given the key from the feed URL
     * @return bool
     */
    public static function key_is_valid( $given ) {
        if ( ! is_string( $given ) || '' === $given ) {
            return false;
        }
        $keys = \Sibooking\Model\Config::option( 'sibooking_ics_export_secure_keys' );
        foreach ( is_array( $keys ) ? $keys : [] as $row ) {
            $key = isset( $row['sibooking_key'] ) ? (string) $row['sibooking_key'] : '';
            if ( '' !== $key && hash_equals( $key, $given ) ) {
                return true;
            }
        }
        return false;
    }

    public function combine_bookings($bookings){
        $combined_bookings = [];
        foreach ($bookings as $key=>$booking){
            $product = wc_get_product($booking->product_id);
            if(!isset($combined_bookings[$booking->order_id])){
                $combined_bookings[$booking->order_id] = (array)$booking;
                $combined_bookings[$booking->order_id]['description'] = $booking->quantity.' x '.$product->get_name();
            } else {
                $combined_bookings[$booking->order_id]['description'] .= "\n" . $booking->quantity.' x '.$product->get_name();
            }

        }
        return $combined_bookings;
    }


}
