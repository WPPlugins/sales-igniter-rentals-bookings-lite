<?php

namespace Sibooking\Includes;

use Sibooking\Model\Bookings;
use Sibooking\Vendor\Spatie\IcalendarGenerator\Components\Timezone;

class CsvIcsExport {

    /** admin-post action of the Bookings Calendar's "Reset link" */
    const RESET_ACTION = 'sibooking_reset_ics_key';

    public $bookings;

    /** @var int booking rows read per query (DEAD-03: the feed used to load the whole table at once) */
    public $pageSize = 500;

    /** @var string[] product id => name, for one feed */
    private $names = [];

    public function __construct(){
        $this->bookings = new Bookings();
    }

    public function init(){
        add_action( 'init', [$this,'export_bookings'], 10 );
        add_action( 'admin_post_' . self::RESET_ACTION, [ $this, 'reset_key' ] );
    }

    /**
     * Who may make a new feed link: the Rentals settings capability (the calendar itself is
     * open to the view capability).
     */
    public static function can_reset() {
        return current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::CONFIGURE ) );
    }

    /**
     * The Bookings Calendar's "Reset link" (W-58): a new secret for the feed. The old link
     * stops working at once, so a link shared by mistake can be withdrawn; calendars
     * subscribed to it have to be given the new one.
     */
    public function reset_key() {
        check_admin_referer( self::RESET_ACTION );
        if ( ! self::can_reset() ) {
            wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'sales-igniter-rentals-bookings-lite' ), '', [ 'response' => 403 ] );
        }
        self::new_key();
        // the calendar says so once (a flag, so its page reads no request field)
        set_transient( self::RESET_ACTION . '_' . get_current_user_id(), 1, 5 * MINUTE_IN_SECONDS );
        wp_safe_redirect( admin_url( 'admin.php?page=sibooking-calendar-report' ) );
        exit;
    }

    /**
     * Replace every feed key with a new one.
     *
     * @return string the new key
     */
    public static function new_key() {
        // not time-derived: this key is the only thing standing between the export URL and the shop's bookings
        $key = wp_generate_password( 32, false );
        update_field( 'sibooking_ics_export_secure_keys', [ [ 'sibooking_key' => $key ] ], 'option' );
        return $key;
    }

    /** True once after a reset by this user: the calendar shows its notice. */
    public static function just_reset() {
        $flag = self::RESET_ACTION . '_' . get_current_user_id();
        if ( ! get_transient( $flag ) ) {
            return false;
        }
        delete_transient( $flag );
        return true;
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

        $calendar = \Sibooking\Vendor\Spatie\IcalendarGenerator\Components\Calendar::create();

        // timezone follows wordpress timezone in settings > general
        $timezone = Timezone::create(wp_timezone_string());
        $calendar->timezone($timezone);
        //$calendar->withoutTimezone();

        // one entry per order (one per booking without an order), the table read a page at a time
        $bookings = $this->feed_bookings();

        $events = [];
        foreach ($bookings as $booking){
            $order = ! empty( $booking['order_id'] ) ? wc_get_order( $booking['order_id'] ) : false;
            $name = 'reservation';
            // never a bare booking id: it could be the number of an order's event
            $unique = 'booking-' . (int) $booking['booking_id'];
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
        /**
         * The HTTP headers of the bookings calendar export download.
         *
         * @since 1.0.2
         *
         * @param array $headers name => value
         */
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

    /**
     * The feed's entries: one per order (its first booking row as an array, its lines
     * joined in 'description'), and one per booking without an order, read from the bookings
     * table a page at a time. Only bookings that hold stock (a cancelled, refunded or failed
     * order's or a released line's are left out) and that ended no more than
     * windowDays() ago (1.0.26: until then every booking ever made, on every poll, and every
     * booking without an order merged into one event).
     *
     * @param int $afterId start after this booking id (0: the whole table)
     * @return array[] order id (or 'booking-<id>') => entry
     */
    public function feed_bookings( $afterId = 0 ) {
        $combined = [];
        $after    = (int) $afterId;
        $from     = \Sibooking\Model\Clock::now()->subDays( self::windowDays() )->format( 'Y-m-d 00:00:00' );
        do {
            $page = $this->bookings->bookingsAfter( $after, $this->pageSize, $from );
            if ( $page ) {
                $after    = (int) end( $page )->booking_id;
                $combined = $this->combine_bookings( $page, $combined );
            }
        } while ( count( $page ) >= $this->pageSize );
        return $combined;
    }

    /**
     * How many days back the feed reaches: bookings that ended earlier are left out.
     *
     * @return int
     */
    public static function windowDays() {
        /**
         * How many days back the bookings calendar feed (.ics) reaches: bookings that ended
         * earlier are not in it. Every booking still to come is.
         *
         * @since 1.0.26
         *
         * @param int $days 30
         */
        return max( 0, (int) apply_filters( 'sibooking_ics_feed_days_back', 30 ) );
    }

    /**
     * Booking rows combined per order id, the order's lines joined in 'description'. A booking
     * without an order is an entry of its own (until 1.0.26 they all merged into one).
     *
     * @param object[] $bookings
     * @param array[]  $combined_bookings entries so far (a page continues the last one)
     * @return array[] order id (or 'booking-<id>') => entry
     */
    public function combine_bookings( $bookings, array $combined_bookings = [] ){
        foreach ( $bookings as $booking ) {
            $line = $booking->quantity . ' x ' . $this->product_name( (int) $booking->product_id );
            $key  = (int) $booking->order_id > 0 ? (int) $booking->order_id : 'booking-' . (int) $booking->booking_id;
            if ( ! isset( $combined_bookings[ $key ] ) ) {
                $combined_bookings[ $key ]                = (array) $booking;
                $combined_bookings[ $key ]['description'] = $line;
            } else {
                $combined_bookings[ $key ]['description'] .= "\n" . $line;
            }
        }
        return $combined_bookings;
    }

    /**
     * A product's name, once per feed. A booking of a deleted product used to stop the
     * whole feed with a fatal error; it shows as "#<id>" now.
     */
    private function product_name( $productId ) {
        if ( ! isset( $this->names[ $productId ] ) ) {
            $product                   = wc_get_product( $productId );
            $this->names[ $productId ] = $product ? $product->get_name() : '#' . $productId;
        }
        return $this->names[ $productId ];
    }


}
