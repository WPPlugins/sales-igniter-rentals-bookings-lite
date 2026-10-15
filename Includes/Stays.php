<?php

namespace Sibooking\Includes;

use Sibooking\Model\Config;
use Sibooking\Model\Stay;

/**
 * Stays of nights ("hotel mode"): the settings and what they change on the storefront.
 *
 * A date-only product can be sold by the night: a stay is [check-in, check-out), the
 * check-out day is free for the next guest, nights = check-out - check-in (at least one),
 * and cleaning time counts in whole days. The rule is Model\Stay; this class is the rest:
 *
 * - the settings, in this plugin's field groups (Model/ACF): "Date-only rentals are booked by"
 *   on the store (Rentals > Settings > Calendar: Days, return day booked | Days, out again on
 *   the return day | Nights) and "Booked by" on each date-only product (its Calendar Rules
 *   tab: store setting | the same three), and the check-in / check-out times as text, shown
 *   for Nights only (Includes\BookedBy has the rest of the screens); a subscription product
 *   is never offered Nights;
 * - what the calendar is told: nights as the length unit, "Check-in" / "Check-out" as the
 *   step labels unless the shop named them, the times; the day states are explained to
 *   screen readers and on a tap (Assets/public/js/sibooking-stay-ui.js);
 * - the cart, checkout, Store API and order lines read Check-in / Check-out / Nights;
 * - the reminder emails' tags {nights} {check_in_date} {check_out_date} {check_in_time}
 *   {check_out_time} and a stay's item line.
 *
 * Nothing here waits for another plugin: the settings are this plugin's and it answers
 * them itself (Model\Stay::nightly()).
 */
class Stays {

    const PRODUCT_GROUP  = 'group_61d28753aedd5';
    const SETTINGS_GROUP = 'group_61d2ba5188b94';

    const KEY_TYPE         = 'field_68f6a00000001';
    const KEY_CHECK_IN     = 'field_68f6a00000002';
    const KEY_CHECK_OUT    = 'field_68f6a00000003';
    const KEY_TYPE_DEFAULT = 'field_68f6a00000011';
    const KEY_IN_DEFAULT   = 'field_68f6a00000012';
    const KEY_OUT_DEFAULT  = 'field_68f6a00000013';

    const TYPE          = Stay::TYPE;
    const TYPE_DEFAULT  = Stay::TYPE_DEFAULT;
    const CHECK_IN      = 'sibooking_check_in_time';
    const CHECK_OUT     = 'sibooking_check_out_time';
    const IN_DEFAULT    = 'sibooking_check_in_time_default';
    const OUT_DEFAULT   = 'sibooking_check_out_time_default';

    /** The key of the Nights row added to a formatted order line. */
    const NIGHTS_META = 'sibooking_nights';

    const DOMAIN = 'sales-igniter-rentals-bookings-lite';

    public function init() {
        add_filter( 'sibooking_calendar_data', [ $this, 'calendar_data' ], 10, 3 );
        add_filter( 'acf/prepare_field/key=' . self::KEY_TYPE, [ $this, 'no_nights_for_subscriptions' ] );
        add_filter( 'acf/load_field/key=' . self::KEY_TYPE, [ $this, 'date_only_types' ] );
        // Check-in / Check-out / Nights on the cart line (classic cart, cart and checkout blocks)
        add_filter( 'sibooking_adjust_startendmeta', [ $this, 'cart_dates' ], 10, 2 );
        // ... and on the order line (order received, My Account, emails); after DatesCart's 20
        add_filter( 'woocommerce_order_item_get_formatted_meta_data', [ $this, 'order_dates' ], 30, 2 );
        add_filter( 'woocommerce_hidden_order_itemmeta', [ $this, 'hide_nights_in_admin' ] );
        // reminder emails
        add_filter( 'sibooking_email_merge_tags', [ $this, 'email_tags' ], 10, 3 );
        add_filter( 'sibooking_email_merge_tag_palette', [ $this, 'email_palette' ] );
        add_filter( 'sibooking_email_merge_tags_sample', [ $this, 'email_sample' ] );
        add_filter( 'sibooking_email_item_labels', [ $this, 'email_item_labels' ], 10, 2 );
        // the Store API cart item: extensions.sibooking_stay { nightly, check_in, check_out, nights }
        add_action( 'woocommerce_blocks_loaded', [ __CLASS__, 'register_store_api_data' ] );
        if ( did_action( 'woocommerce_blocks_loaded' ) ) {
            self::register_store_api_data();
        }
    }

    /* ------------------------------------------------------------ the times */

    /** @return array{in: string, out: string} the check-in / check-out times as the shop wrote them ('' when not set) */
    public static function times( $productId ) {
        $productId = (int) $productId;
        $in        = $productId > 0 ? trim( (string) Config::field( self::CHECK_IN, $productId ) ) : '';
        $out       = $productId > 0 ? trim( (string) Config::field( self::CHECK_OUT, $productId ) ) : '';
        return [
            'in'  => '' !== $in ? $in : trim( (string) Config::option( self::IN_DEFAULT ) ),
            'out' => '' !== $out ? $out : trim( (string) Config::option( self::OUT_DEFAULT ) ),
        ];
    }

    /**
     * A check-in or check-out time as customers see it: a time the shop typed ("15:00",
     * "3pm", "11:00 am") in the store's time format (Settings > General), so the calendar and
     * the emails read "3:00 pm" like the rest of the shop (filming triage W33). Anything else
     * the shop wrote ("noon", "after 4") is shown as written. times() and Api::stayTimes()
     * keep the text as typed.
     *
     * @param string $time
     * @return string
     */
    public static function shown( $time ) {
        $time = trim( (string) $time );
        if ( '' === $time || ! preg_match( '/^(\d{1,2})(?:[:.](\d{2}))?(?::\d{2})?\s*([ap])?\.?\s*(?:m\.?)?$/i', $time, $m ) ) {
            return $time;
        }
        $hour   = (int) $m[1];
        $minute = isset( $m[2] ) && '' !== $m[2] ? (int) $m[2] : 0;
        $half   = isset( $m[3] ) ? strtolower( $m[3] ) : '';
        if ( '' === $half && ( ! isset( $m[2] ) || '' === $m[2] ) ) {
            return $time; // a bare number is not clearly a time
        }
        if ( '' !== $half ) {
            if ( $hour < 1 || $hour > 12 ) {
                return $time;
            }
            $hour = ( 12 === $hour ? 0 : $hour ) + ( 'p' === $half ? 12 : 0 );
        }
        if ( $hour > 23 || $minute > 59 ) {
            return $time;
        }
        $format = (string) get_option( 'time_format' );
        $utc    = new \DateTimeZone( 'UTC' );
        $shown  = wp_date( '' !== $format ? $format : 'g:i a', gmmktime( $hour, $minute, 0, 1, 1, 2000 ), $utc );
        return is_string( $shown ) && '' !== $shown ? $shown : $time;
    }

    /* --------------------------------------------------------- the calendar */

    /**
     * `sibooking_calendar_data`: nights as the unit, "Check-in" / "Check-out" unless the shop
     * named the steps itself, the times; and the stay scripts for this page.
     *
     * @param array    $data
     * @param int      $productId
     * @param string   $displayType
     */
    public function calendar_data( $data, $productId, $displayType = null ) {
        if ( ! is_array( $data ) || empty( $data['nightly'] ) ) {
            return $data;
        }
        $data['lengthUnit'] = 'night';
        $defaults           = \Sibooking\Model\CalendarStyle::labelDefaults();
        $labels             = isset( $data['ui']['labels'] ) && is_array( $data['ui']['labels'] ) ? $data['ui']['labels'] : [];
        if ( ( $labels['start'] ?? '' ) === ( $defaults['start'] ?? 'Start Date' ) || '' === ( $labels['start'] ?? '' ) ) {
            $labels['start'] = __( 'Check-in', 'sales-igniter-rentals-bookings-lite' );
        }
        if ( ( $labels['end'] ?? '' ) === ( $defaults['end'] ?? 'End Date' ) || '' === ( $labels['end'] ?? '' ) ) {
            $labels['end'] = __( 'Check-out', 'sales-igniter-rentals-bookings-lite' );
        }
        $data['ui']['labels'] = $labels;
        $times                = self::times( (int) $productId );
        $data['stay']         = array_merge( isset( $data['stay'] ) && is_array( $data['stay'] ) ? $data['stay'] : [], [
            'checkIn'  => self::shown( $times['in'] ),
            'checkOut' => self::shown( $times['out'] ),
        ] );
        self::enqueue();
        return $data;
    }

    /**
     * The stay scripts load only where a calendar of a stay renders: this runs when its
     * data is built (the template, a widget, the fresh-data call), after the picker's own
     * handles are registered, and prints in the footer, deferred like them (LoadAssets).
     */
    public static function enqueue() {
        if ( ! defined( 'SIBOOKING_URL' ) || wp_doing_ajax() ) {
            return;
        }
        if ( ! wp_script_is( 'sibooking-stay-ui', 'registered' ) ) {
            wp_register_style( 'sibooking-stay-ui', LoadAssets::url( 'Assets/public/css/sibooking-stay-ui.css' ), [], SIBOOKING_VERSION );
            wp_register_script( 'sibooking-stay-ui', LoadAssets::url( 'Assets/public/js/sibooking-stay-ui.js' ), [ 'jquery', 'wp-i18n' ], SIBOOKING_VERSION, LoadAssets::FRONT_SCRIPT_ARGS );
            wp_set_script_translations( 'sibooking-stay-ui', self::DOMAIN, SIBOOKING_PLUGIN_ROOT . 'Languages' );
        }
        wp_enqueue_style( 'sibooking-stay-ui' );
        wp_enqueue_script( 'sibooking-stay-ui' );
    }

    /**
     * "Booked by" shows for every date-only rental type (`sibooking_rental_types` entries
     * with no time of day), not only the plain Date type the field group names.
     *
     * @param array $field
     * @return array
     */
    public function date_only_types( $field ) {
        if ( ! is_array( $field ) ) {
            return $field;
        }
        $rows = [];
        foreach ( self::dateOnlyTypes() as $type ) {
            $rows[] = [ [ 'field' => 'field_61d28a385f491', 'operator' => '==', 'value' => $type ] ];
        }
        if ( $rows ) {
            $field['conditional_logic'] = $rows;
        }
        return $field;
    }

    /** @return string[] the registered rental types with no time of day (`sibooking_rental_types`) */
    public static function dateOnlyTypes() {
        $types = [];
        foreach ( \Sibooking\Model\RentalTypes::all() as $type => $def ) {
            if ( empty( $def['time'] ) ) {
                $types[] = (string) $type;
            }
        }
        return $types;
    }

    /** A product that may not be a stay (a subscription rental, `sibooking_product_allows_stay`): its Booked by offers no Nights. */
    public function no_nights_for_subscriptions( $field ) {
        $post = get_post(); // the product being edited
        if ( is_array( $field ) && $post && 'product' === $post->post_type && ! Stay::allowed( $post->ID ) ) {
            unset( $field['choices']['nights'] );
            $field['instructions'] = __( 'Subscription rentals always count in days.', 'sales-igniter-rentals-bookings-lite' );
        }
        return $field;
    }

    /* ------------------------------------------------------- cart and order */

    /**
     * The cart line of a stay: "Check-in", "Check-out" and "Nights" instead of
     * "Start Date" / "End Date". The Store API reads the same item data, so the cart and
     * checkout blocks follow.
     *
     * @param array $pair     the two rows (start, end) DatesCart built
     * @param array $cartItem
     * @return array
     */
    public function cart_dates( $pair, $cartItem ) {
        if ( ! is_array( $pair ) || count( $pair ) < 2 || empty( $cartItem['sibooking-from'] ) ) {
            return $pair;
        }
        $pid = ! empty( $cartItem['variation_id'] ) ? (int) $cartItem['variation_id'] : (int) ( $cartItem['product_id'] ?? 0 );
        if ( ! Stay::nightly( $pid ) ) {
            return $pair;
        }
        $pair           = array_values( $pair );
        $nights         = max( 0, Stay::nights( $cartItem['sibooking-from'], $cartItem['sibooking-to'] ?? '' ) );
        $pair[0]['key'] = __( 'Check-in', 'sales-igniter-rentals-bookings-lite' );
        $pair[1]['key'] = __( 'Check-out', 'sales-igniter-rentals-bookings-lite' );
        $pair[]         = [
            'key'     => __( 'Nights', 'sales-igniter-rentals-bookings-lite' ),
            'value'   => (string) $nights,
            'display' => esc_html( number_format_i18n( $nights ) ),
        ];
        return $pair;
    }

    /**
     * The order line of a stay: relabelled the same way, plus a Nights row after the
     * check-out. Reads the rule the line was SOLD under (`_sibooking_nightly`, written with
     * the booking row), never the product's current setting, so a product switched to days
     * later does not relabel a stay already sold.
     *
     * @param array          $meta formatted meta (id => object with key, value, display_key, display_value)
     * @param \WC_Order_Item $item
     * @return array
     */
    public function order_dates( $meta, $item ) {
        if ( ! is_array( $meta ) || ! $item instanceof \WC_Order_Item_Product || '1' !== (string) $item->get_meta( '_sibooking_nightly' ) ) {
            return $meta;
        }
        $from = (string) $item->get_meta( 'sibooking-from' );
        $to   = (string) $item->get_meta( 'sibooking-to' );
        $out  = [];
        foreach ( $meta as $id => $m ) {
            if ( ! is_object( $m ) ) {
                $out[ $id ] = $m;
                continue;
            }
            if ( 'sibooking-from' === $m->key ) {
                $m->display_key = __( 'Check-in', 'sales-igniter-rentals-bookings-lite' );
            }
            $out[ $id ] = $m;
            if ( 'sibooking-to' === $m->key ) {
                $m->display_key          = __( 'Check-out', 'sales-igniter-rentals-bookings-lite' );
                $nights                  = max( 0, Stay::nights( $from, $to ) );
                $out[ self::NIGHTS_META ] = (object) [
                    'key'           => self::NIGHTS_META,
                    'value'         => (string) $nights,
                    'display_key'   => __( 'Nights', 'sales-igniter-rentals-bookings-lite' ),
                    'display_value' => esc_html( number_format_i18n( $nights ) ),
                ];
            }
        }
        return $out;
    }

    /** The order screen has its own rental summary (it already counts nights): no second row there. */
    public function hide_nights_in_admin( $hidden ) {
        $hidden[] = self::NIGHTS_META;
        return $hidden;
    }

    /* ------------------------------------------------------------ Store API */

    /** Registered once; the namespace is this feature's own, so nothing else can clash with it. */
    public static function register_store_api_data() {
        static $done = false;
        if ( $done || ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! class_exists( '\\Automattic\\WooCommerce\\StoreApi\\Schemas\\V1\\CartItemSchema' ) ) {
            return;
        }
        $done = true;
        woocommerce_store_api_register_endpoint_data( [
            'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema::IDENTIFIER,
            'namespace'       => 'sibooking_stay',
            'data_callback'   => [ __CLASS__, 'store_api_item' ],
            'schema_callback' => [ __CLASS__, 'store_api_schema' ],
            'schema_type'     => ARRAY_A,
        ] );
    }

    /** @return array the stay of one cart line, or nightly=false */
    public static function store_api_item( $cartItem ) {
        $from = (string) ( $cartItem['sibooking-from'] ?? '' );
        $pid  = ! empty( $cartItem['variation_id'] ) ? (int) $cartItem['variation_id'] : (int) ( $cartItem['product_id'] ?? 0 );
        if ( '' === $from || ! Stay::nightly( $pid ) ) {
            return [ 'nightly' => false, 'check_in' => null, 'check_out' => null, 'nights' => null ];
        }
        $to = (string) ( $cartItem['sibooking-to'] ?? '' );
        return [
            'nightly'   => true,
            'check_in'  => substr( $from, 0, 10 ),
            'check_out' => substr( $to, 0, 10 ),
            'nights'    => max( 0, Stay::nights( $from, $to ) ),
        ];
    }

    public static function store_api_schema() {
        return [
            'nightly'   => [ 'description' => __( 'Whether the line is a stay of nights.', 'sales-igniter-rentals-bookings-lite' ), 'type' => 'boolean', 'context' => [ 'view', 'edit' ], 'readonly' => true ],
            'check_in'  => [ 'description' => __( 'Check-in date (Y-m-d).', 'sales-igniter-rentals-bookings-lite' ), 'type' => [ 'string', 'null' ], 'context' => [ 'view', 'edit' ], 'readonly' => true ],
            'check_out' => [ 'description' => __( 'Check-out date (Y-m-d), the morning the stay ends.', 'sales-igniter-rentals-bookings-lite' ), 'type' => [ 'string', 'null' ], 'context' => [ 'view', 'edit' ], 'readonly' => true ],
            'nights'    => [ 'description' => __( 'Number of nights.', 'sales-igniter-rentals-bookings-lite' ), 'type' => [ 'integer', 'null' ], 'context' => [ 'view', 'edit' ], 'readonly' => true ],
        ];
    }

    /* --------------------------------------------------------------- emails */

    /**
     * The stay tags for a stay from $start to $end ('' tags when there is none, so a
     * paragraph made only of them drops out). Shared with add-ons that send the same
     * reminders by another channel (Sibooking\Api::stayTags()).
     *
     * @param string   $start
     * @param string   $end
     * @param int      $productId whose own times win over the store's
     * @param callable $date      formats a date
     * @return array<string,string>
     */
    public static function stayTags( $start, $end, $productId, callable $date ) {
        if ( '' === (string) $start || '' === (string) $end ) {
            return [ 'nights' => '', 'check_in_date' => '', 'check_out_date' => '', 'check_in_time' => '', 'check_out_time' => '' ];
        }
        $times = self::times( (int) $productId );
        return [
            'nights'         => (string) max( 1, Stay::nights( $start, $end ) ),
            'check_in_date'  => (string) $date( $start ),
            'check_out_date' => (string) $date( $end ),
            'check_in_time'  => self::shown( $times['in'] ),
            'check_out_time' => self::shown( $times['out'] ),
        ];
    }

    /**
     * `sibooking_email_merge_tags`: the stays on this reminder (rows sold under the stay rule),
     * earliest check-in to latest check-out.
     */
    public function email_tags( $vars, $order, $items ) {
        $start = '';
        $end   = '';
        $pid   = 0;
        foreach ( (array) $items as $row ) {
            if ( empty( $row['nightly'] ) ) {
                continue;
            }
            $s = (string) ( $row['start_datetime'] ?? '' );
            $e = (string) ( $row['end_datetime'] ?? '' );
            if ( '' !== $s && ( '' === $start || $s < $start ) ) {
                $start = $s;
            }
            if ( '' !== $e && $e > $end ) {
                $end = $e;
            }
            $pid = $pid ? $pid : (int) ( $row['product_id'] ?? 0 );
        }
        return array_merge( (array) $vars, self::stayTags( $start, $end, $pid, [ '\\Sibooking\\Model\\Emails\\MergeTags', 'date' ] ) );
    }

    public function email_palette( $palette ) {
        return array_merge( (array) $palette, [
            'nights'         => __( 'For a stay of nights: how many nights; empty otherwise', 'sales-igniter-rentals-bookings-lite' ),
            'check_in_date'  => __( 'For a stay of nights: the check-in date', 'sales-igniter-rentals-bookings-lite' ),
            'check_out_date' => __( 'For a stay of nights: the check-out date', 'sales-igniter-rentals-bookings-lite' ),
            'check_in_time'  => __( 'The check-in time you set (Rentals > Settings), e.g. 3:00 pm', 'sales-igniter-rentals-bookings-lite' ),
            'check_out_time' => __( 'The check-out time you set, e.g. 11:00 am', 'sales-igniter-rentals-bookings-lite' ),
        ] );
    }

    public function email_sample( $vars ) {
        $in    = \Sibooking\Model\Clock::todayString();
        $out   = gmdate( 'Y-m-d', strtotime( $in . ' +3 days' ) );
        $times = self::times( 0 );
        return array_merge( (array) $vars, [
            'nights'         => '3',
            'check_in_date'  => \Sibooking\Model\Emails\MergeTags::date( $in ),
            'check_out_date' => \Sibooking\Model\Emails\MergeTags::date( $out ),
            'check_in_time'  => self::shown( '' !== $times['in'] ? $times['in'] : '15:00' ),
            'check_out_time' => self::shown( '' !== $times['out'] ? $times['out'] : '11:00' ),
        ] );
    }

    /** A stay's item line in a reminder email reads "Check-in: ..." / "Check-out: ...". */
    public function email_item_labels( $labels, $line ) {
        if ( empty( $line['nightly'] ) ) {
            return $labels;
        }
        return [
            /* translators: %s: the check-in date */
            'from' => __( 'Check-in: %s', 'sales-igniter-rentals-bookings-lite' ),
            /* translators: %s: the check-out date */
            'to'   => __( 'Check-out: %s', 'sales-igniter-rentals-bookings-lite' ),
        ];
    }
}
