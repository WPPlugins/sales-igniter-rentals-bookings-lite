<?php

namespace Sibooking\Admin\Ui;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Sibooking\Vendor\Carbon\Carbon;

/**
 * Cell formatters shared by the admin list tables so every screen renders an order,
 * a date, a state or a quantity the same way. All output is escaped here.
 *
 * Not auto-wired by InitLoader (Admin\Ui\ is excluded) — plain static helpers.
 */
class Format {

    /**
     * The page head's end marker, where WordPress puts the admin notices. WordPress moves them
     * there only once the page's scripts run (common.js); on a slow page the screen was already
     * showing by then, so the notices jumped from above the page to inside it and pushed the panel
     * down. The script right after the marker moves them while the page is still being read, the
     * same way WordPress does, so they are drawn in place the first time and nothing moves later.
     */
    public static function header_end() {
        echo '<hr class="wp-header-end">';
        wp_print_inline_script_tag( "(function(){var s=document.currentScript,h=s&&s.previousElementSibling,n,k=[],i;if(!h||!h.parentNode){return;}n=document.querySelectorAll('div.updated,div.error,div.notice');for(i=0;i<n.length;i++){if(!/(^|\\s)(inline|below-h2)(\\s|$)/.test(n[i].className)){k.push(n[i]);}}for(i=k.length-1;i>=0;i--){h.parentNode.insertBefore(k[i],h.nextSibling);}})();" );
    }

    /**
     * A booking's party ("2 adults, 1 child"), read from its order line, or a dash.
     * For the Guests column the lists add when a product counts guests: the crew
     * handing out life jackets reads it off the Send screen.
     *
     * @param object|array $row a booking row (item_id)
     */
    public static function guests( $row ) {
        $itemId = is_array( $row ) ? ( $row['item_id'] ?? 0 ) : ( $row->item_id ?? 0 );
        $party  = \Sibooking\Model\Guests::forItemId( $itemId );
        if ( ! $party || \Sibooking\Model\Guests::isEmpty( $party ) ) {
            return '<span class="sib-muted">—</span>';
        }
        return '<span class="sib-guests-cell">' . esc_html( \Sibooking\Model\Guests::summary( $party ) ) . '</span>';
    }

    /** $columns with a Guests column after $after, when any product counts guests. */
    public static function withGuestsColumn( array $columns, $after = 'quantity' ) {
        if ( ! \Sibooking\Model\Guests::siteUsesGuests() || isset( $columns['guests'] ) ) {
            return $columns;
        }
        $out = [];
        foreach ( $columns as $key => $label ) {
            $out[ $key ] = $label;
            if ( $key === $after ) {
                $out['guests'] = __( 'Guests', 'sales-igniter-rentals-bookings-lite' );
            }
        }
        if ( ! isset( $out['guests'] ) ) {
            $out['guests'] = __( 'Guests', 'sales-igniter-rentals-bookings-lite' );
        }
        return $out;
    }

    /** @var \WC_Abstract_Order[] orders the current list loaded together (prime()) */
    private static $orders = [];

    /**
     * Loads the orders and products of the rows a list is about to show, in one go
     * (DBQ-02): order() then answers from them instead of one order per row.
     *
     * @param int[] $order_ids
     * @param int[] $product_ids
     */
    public static function prime( array $order_ids, array $product_ids = [] ) {
        self::$orders = \Sibooking\Model\Prime::orders( $order_ids );
        \Sibooking\Model\Prime::products( $product_ids );
    }

    /** Order number as a link to the order, with the customer's name underneath. */
    public static function order( $order_id, $with_customer = true ) {
        if ( empty( $order_id ) ) {
            return '<span class="sib-muted">—</span>';
        }
        $order = self::$orders[ (int) $order_id ] ?? wc_get_order( $order_id );
        if ( ! $order ) {
            // deleted / never-existed order: plain text, no dead link
            return '<span class="sib-order sib-muted">#' . esc_html( $order_id ) . '</span>'
                . ( $with_customer ? '<span class="sib-sub">' . esc_html__( 'order not found', 'sales-igniter-rentals-bookings-lite' ) . '</span>' : '' );
        }
        /**
         * Where the admin lists link an order (WooCommerce's edit screen). An add-on may
         * send people who cannot edit orders somewhere they can read it. Nothing in this
         * plugin listens.
         *
         * @since 1.0.9
         *
         * @param string $url
         * @param int    $order_id
         */
        $url   = apply_filters( 'sibooking_admin_order_url', OrderUtil::get_order_admin_edit_url( $order_id ), (int) $order_id );
        $link  = sprintf(
            '<a class="sib-order" href="%s" target="_blank">#%s</a>',
            esc_url( $url ),
            esc_html( $order_id )
        );
        if ( $with_customer && $order ) {
            $name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
            if ( $name === '' ) { $name = $order->get_billing_email(); }
            if ( $name !== '' ) {
                $link .= '<span class="sib-sub">' . esc_html( $name ) . '</span>';
            }
        }
        return $link;
    }

    /**
     * What a booking row with no order stands for, when the plugin that wrote it names it
     * (another plugin's stock hold, say): [ label, url, customer ], or null.
     *
     * @param object $booking a bookings-table row
     * @return array{label: string, url: string, customer: string}|null
     */
    public static function reference( $booking ) {
        if ( ! is_object( $booking ) || ! empty( $booking->order_id ) ) {
            return null;
        }
        /**
         * What a booking row without an order stands for in the admin lists and reports
         * (the Bookings list's Order column, the inventory report's day list; Regular's
         * dashboard, send and return lists and usage report). A plugin that wrote the row
         * (a stock hold for a quote, say) may name it and link it, for the current user.
         * Nothing in this plugin listens: with no answer the row shows as before ("—",
         * "Manual booking"). The label and customer are printed escaped, the url through
         * esc_url().
         *
         * @since 1.0.26
         *
         * @param array|null $reference null, or [ 'label' => string, 'url' => string (optional),
         *                              'customer' => string (optional) ]
         * @param object     $booking   the bookings-table row (booking_id, product_id, notes, block_by, ...)
         */
        $reference = apply_filters( 'sibooking_booking_reference', null, $booking );
        if ( ! is_array( $reference ) || ! isset( $reference['label'] ) || ! is_scalar( $reference['label'] ) || '' === trim( (string) $reference['label'] ) ) {
            return null;
        }
        return [
            'label'    => (string) $reference['label'],
            'url'      => isset( $reference['url'] ) && is_string( $reference['url'] ) ? $reference['url'] : '',
            'customer' => isset( $reference['customer'] ) && is_scalar( $reference['customer'] ) ? (string) $reference['customer'] : '',
        ];
    }

    /**
     * A booking row's Order cell: its order (order()), else what it stands for
     * (reference()), else "—".
     *
     * @param object $booking       a bookings-table row
     * @param bool   $with_customer the customer's name under it
     * @return string HTML
     */
    public static function bookingOrder( $booking, $with_customer = true ) {
        if ( is_object( $booking ) && ! empty( $booking->order_id ) ) {
            return self::order( $booking->order_id, $with_customer );
        }
        $reference = self::reference( $booking );
        if ( null === $reference ) {
            return '<span class="sib-muted">—</span>';
        }
        $html = '' !== $reference['url']
            ? sprintf( '<a class="sib-order sib-reference" href="%s">%s</a>', esc_url( $reference['url'] ), esc_html( $reference['label'] ) )
            : '<span class="sib-order sib-reference">' . esc_html( $reference['label'] ) . '</span>';
        if ( $with_customer && '' !== $reference['customer'] ) {
            $html .= '<span class="sib-sub">' . esc_html( $reference['customer'] ) . '</span>';
        }
        return $html;
    }

    /**
     * Product name linked to its edit screen. A product deleted since is named by the order
     * line it was booked as ("Harbour kayak (deleted)", W-13), not by its id: pass the row's
     * order and line when the list has them (see productName()).
     *
     * @param int $product_id
     * @param int $order_id the booking's order, when known
     * @param int $item_id  the booking's order line, when known
     */
    public static function product( $product_id, $order_id = 0, $item_id = 0 ) {
        if ( empty( $product_id ) ) {
            return '<span class="sib-muted">—</span>';
        }
        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return '<span class="sib-muted">' . esc_html( self::productName( $product_id, $order_id, $item_id ) ) . '</span>';
        }
        $edit_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
        return sprintf( '<a href="%s">%s</a>', esc_url( get_edit_post_link( $edit_id, 'raw' ) ), esc_html( $product->get_name() ) );
    }

    /** @var string[] product id => the order line name a deleted product was last booked as */
    private static $deletedNames = [];

    /**
     * A product's name as plain text: its own name, or for a product deleted since, the name
     * of the order line it was sold as plus "(deleted)", or "Product #12 (deleted)" when no
     * order line names it (W-13: the lists showed "Product #99871" and bare ids).
     *
     * The line is the booking's own ($item_id), else the order's line of that product
     * ($order_id), else the line of that product's latest booking (remembered for the request).
     *
     * @param int $product_id
     * @param int $order_id
     * @param int $item_id
     * @return string
     */
    public static function productName( $product_id, $order_id = 0, $item_id = 0 ) {
        $product_id = (int) $product_id;
        $product    = $product_id ? wc_get_product( $product_id ) : false;
        if ( $product ) {
            return (string) $product->get_name();
        }
        $name = self::lineName( $product_id, (int) $order_id, (int) $item_id );
        return '' !== $name
            /* translators: %s: the product's name as the order line recorded it */
            ? sprintf( __( '%s (deleted)', 'sales-igniter-rentals-bookings-lite' ), $name )
            /* translators: %d: product id */
            : sprintf( __( 'Product #%d (deleted)', 'sales-igniter-rentals-bookings-lite' ), $product_id );
    }

    /**
     * The order line name a (deleted) product was booked as, '' when none. @see productName()
     *
     * @param bool $latest without a line of this order: the line of the product's latest bookings
     */
    private static function lineName( $product_id, $order_id, $item_id, $latest = true ) {
        if ( $item_id ) {
            $line = \WC_Order_Factory::get_order_item( $item_id );
            if ( $line && '' !== (string) $line->get_name() ) {
                return (string) $line->get_name();
            }
        }
        $order = $order_id ? ( self::$orders[ $order_id ] ?? wc_get_order( $order_id ) ) : false;
        if ( $order && $product_id ) {
            foreach ( $order->get_items() as $line ) {
                if ( $line instanceof \WC_Order_Item_Product && in_array( $product_id, self::lineProductIds( $line ), true ) ) {
                    return (string) $line->get_name();
                }
            }
        }
        if ( ! $product_id || ! $latest ) {
            return '';
        }
        if ( ! isset( self::$deletedNames[ $product_id ] ) ) {
            // the product's latest bookings name it: their own line, or their order's line of it
            $found = '';
            $rows  = ( new \Sibooking\Model\Bookings() )->query( [ 'product_id' => $product_id, 'number' => 5, 'orderby' => 'booking_id', 'order' => 'DESC' ] );
            foreach ( (array) $rows['items'] as $row ) {
                $found = self::lineName( $product_id, (int) $row->order_id, (int) ( $row->item_id ?? 0 ), false );
                if ( '' !== $found ) {
                    break;
                }
            }
            self::$deletedNames[ $product_id ] = $found;
        }
        return self::$deletedNames[ $product_id ];
    }

    /**
     * The product and variation ids an order line was sold as. A line read back after its
     * product was deleted says 0 (WooCommerce refuses to set the id of a post that is gone),
     * so the ids it stored are read too.
     *
     * @return int[]
     */
    public static function lineProductIds( \WC_Order_Item_Product $line ) {
        $ids = [ (int) $line->get_product_id(), (int) $line->get_variation_id() ];
        if ( $line->get_id() ) {
            $ids[] = (int) wc_get_order_item_meta( $line->get_id(), '_product_id', true );
            $ids[] = (int) wc_get_order_item_meta( $line->get_id(), '_variation_id', true );
        }
        return array_values( array_unique( array_filter( $ids ) ) );
    }

    /** @var \Sibooking\Includes\AdminOrderDates|null */
    private static $datesEditor = null;

    /**
     * Whether a booking's stored datetime carries a meaningful time of day to display.
     *
     * Date-only rentals store midnight / end-of-day sentinels (00:00:00, 23:59:00, 23:59:59).
     * When the product uses time of day (or a set-departure add-on says so), the time is always
     * shown. When the product is date-only (or deleted), those sentinels are hidden while any
     * real non-sentinel time (e.g. 09:30:00 from an older order before switching to date-only)
     * is still displayed.
     *
     * @param string $datetime
     * @param int    $product_id
     * @return bool
     */
    public static function showTime( $datetime, $product_id = 0 ) {
        if ( empty( $datetime ) || '0000-00-00 00:00:00' === $datetime ) {
            return false;
        }
        $ts = strtotime( $datetime );
        if ( false === $ts ) {
            return false;
        }
        $pid = (int) $product_id;
        if ( $pid <= 0 ) {
            return true;
        }
        $settings_id = $pid;
        if ( function_exists( 'wc_get_product' ) ) {
            $product = wc_get_product( $pid );
            if ( $product && $product->get_parent_id() ) {
                $settings_id = (int) $product->get_parent_id();
            }
        }
        if ( null === self::$datesEditor ) {
            self::$datesEditor = new \Sibooking\Includes\AdminOrderDates();
        }
        if ( self::$datesEditor->uses_time( $settings_id ) ) {
            return true;
        }
        $raw = trim( (string) $datetime );
        if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
            return false;
        }
        if ( preg_match( '/\b(\d{2}:\d{2}(?::\d{2})?)\b/', $raw, $m ) ) {
            $hms = 5 === strlen( $m[1] ) ? $m[1] . ':00' : $m[1];
            return ! in_array( $hms, [ '00:00:00', '23:59:00', '23:59:59' ], true );
        }
        return ! in_array( gmdate( 'H:i:s', $ts ), [ '00:00:00', '23:59:00', '23:59:59' ], true );
    }

    /** Date on the first line, time small on the second (hidden for date-only sentinels when $product_id is given), in the store's formats. */
    public static function when( $datetime, $product_id = 0 ) {
        if ( empty( $datetime ) || $datetime === '0000-00-00 00:00:00' ) {
            return '<span class="sib-muted">—</span>';
        }
        $ts   = strtotime( $datetime );
        $time = self::showTime( $datetime, $product_id )
            ? '<small>' . esc_html( date_i18n( wc_time_format(), $ts ) ) . '</small>'
            : '';
        return '<span class="sib-when">' . esc_html( date_i18n( wc_date_format(), $ts ) ) . $time . '</span>';
    }

    /**
     * A state pill. $kind: ok | out | bad | up | done.
     */
    public static function pill( $kind, $label ) {
        return '<span class="sib-pill sib-' . esc_attr( $kind ) . '"><i></i>' . esc_html( $label ) . '</span>';
    }

    /**
     * A booking's state, [ pill kind, text ]: the first state of Model\BookingStates
     * (by priority) that applies. This plugin's are Released (the booking holds no stock any
     * more, first whatever the dates, 1.0.26) and from the dates Upcoming, In progress and Past;
     * another plugin adds its own through `sibooking_booking_states`.
     *
     * @param object $booking a bookings-table row
     * @return array{0: string, 1: string}
     */
    public static function booking_state( $booking ) {
        return \Sibooking\Model\BookingStates::of( $booking );
    }

    public static function booking_state_pill( $booking ) {
        list( $kind, $label ) = self::booking_state( $booking );
        return self::pill( $kind, $label );
    }
}
