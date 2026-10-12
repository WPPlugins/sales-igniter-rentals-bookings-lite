<?php

namespace Sibooking\Includes;

class AdminOrder {

    public $bookings;

    public $buffer;

    public $inventoryArray;

    public $order;

    public function __construct(){
        $this->buffer = new \Sibooking\Model\Buffer();
        $this->bookings = new \Sibooking\Model\Bookings();
        $this->inventoryArray = new \Sibooking\Model\InventoryArray();
        $this->order = new \Sibooking\Includes\Order();
    }

    public function init( ) {
        add_action( 'add_meta_boxes', [$this,'add_booking_calendar'] );
        // Keep the booking rows in step with the line items whenever WooCommerce saves
        // them: woocommerce_saved_order_items fires at the end of wc_save_order_items(),
        // which both the order's Update button (woocommerce_process_shop_order_meta ->
        // WC_Meta_Box_Order_Items::save, HPOS and legacy alike) and the items box's own
        // AJAX "Save" (WC_AJAX::save_order_items) go through. It used to hook
        // woocommerce_process_shop_order_meta at priority 10 -- registered on
        // plugins_loaded, that ran *before* WooCommerce's item save at the same
        // priority, so the row was rebuilt from the old meta, and the AJAX save never
        // reached it at all.
        add_action('woocommerce_saved_order_items', [$this, 'save_booking_after_order_update'], 10, 2);
    }

    /**
     * The booking rows follow the saved lines; then every row this save wrote or changed is checked
     * against the stock (MVP-03). WooCommerce's own quantity field, or two new lines of one
     * product, can book more than there is without anyone being asked; the rental editor's
     * "Overbook" is the confirmed way. Such a save is kept but recorded (Model\Overbooking,
     * 'admin-save': a private order note naming who, the order's double-booking record, an admin
     * alert), unless an override already recorded that row at those dates and quantity.
     */
    public function save_booking_after_order_update($orderid,$items = null){
        $before = \Sibooking\Model\Overbooking::liveRows( (int) $orderid );
        $this->order->save_booking_after_order($orderid,'update');
        $this->flag_rows_over_stock( (int) $orderid, $before );
    }

    /**
     * @param int             $orderId
     * @param array<int,object> $before the order's live rows before the save, by booking id
     */
    private function flag_rows_over_stock( $orderId, array $before ) {
        $changed = [];
        foreach ( \Sibooking\Model\Overbooking::liveRows( $orderId ) as $id => $row ) {
            $was = $before[ $id ] ?? null;
            if ( $was && (int) $was->quantity >= (int) $row->quantity
                && (string) $was->start_with_buffer_datetime === (string) $row->start_with_buffer_datetime
                && (string) $was->end_with_buffer_datetime === (string) $row->end_with_buffer_datetime
                && (int) $was->product_id === (int) $row->product_id
                && (int) ( $was->variation_id ?? 0 ) === (int) ( $row->variation_id ?? 0 ) ) {
                continue; // the same booking, or less of it
            }
            $changed[] = $row;
        }
        if ( ! $changed ) {
            return;
        }
        $order = wc_get_order( $orderId );
        if ( ! $order ) {
            return;
        }
        $record = $order->get_meta( Order::CLASH_META );
        $over   = array_filter( \Sibooking\Model\Overbooking::overRows( $order, $changed ), static function ( $short ) use ( $record ) {
            // an overbooking staff confirmed for this line, these dates and at least this quantity
            foreach ( is_array( $record ) ? $record : [] as $entry ) {
                if ( is_array( $entry ) && \Sibooking\Model\Overbooking::OVERRIDE === ( $entry['source'] ?? '' )
                    && (int) ( $entry['item'] ?? 0 ) === (int) $short['item']
                    && (string) ( $entry['start'] ?? '' ) === $short['start'] && (string) ( $entry['end'] ?? '' ) === $short['end']
                    && (int) ( $entry['quantity'] ?? 0 ) >= (int) $short['needed'] ) {
                    return false;
                }
            }
            return true;
        } );
        if ( $over ) {
            \Sibooking\Model\Overbooking::record( $order, \Sibooking\Model\Overbooking::ADMIN_SAVE, array_values( $over ), get_current_user_id() );
        }
    }

    /** The meta box id of "Dates for items you add". */
    const DATES_BOX = 'sibooking_booking_calendar';

    /**
     * "Dates for items you add" (W-29: it was "Booking Calendar", and staff read it as the
     * order's own dates), on the order screen with HPOS and with orders stored as posts.
     */
    public function add_booking_calendar() {
        $screens = [ 'woocommerce_page_wc-orders', 'shop_order' ];
        if ( function_exists( 'wc_get_page_screen_id' ) ) {
            $screens[] = wc_get_page_screen_id( 'shop-order' );
        }
        foreach ( array_unique( array_filter( $screens ) ) as $screen ) {
            add_meta_box(
                self::DATES_BOX,
                __( 'Dates for items you add', 'sales-igniter-rentals-bookings-lite' ),
                [ $this, 'booking_calendar' ],
                $screen,
                'advanced',
                'high'
            );
        }
    }

    /**
     * The dates the box opens on: the order's own rental dates (its first rental line that has
     * them), so a rental added with Add item(s) gets the order's dates unless staff pick others.
     * [ from, to ] as the lines store them; [ '', '' ] when the order has no rental line.
     *
     * @param \WC_Order|null $order
     * @return string[]
     */
    public static function order_dates( $order ) {
        if ( ! $order instanceof \WC_Order ) {
            return [ '', '' ];
        }
        foreach ( $order->get_items() as $item ) {
            if ( ! $item instanceof \WC_Order_Item_Product || $item->get_meta( '_sibooking-isbookingpurchase' ) ) {
                continue;
            }
            $from = (string) $item->get_meta( 'sibooking-from' );
            $to   = (string) $item->get_meta( 'sibooking-to' );
            if ( '' !== $from && '' !== $to ) {
                return [ $from, $to ];
            }
        }
        return [ '', '' ];
    }

    /**
     * The order screen's "Dates for items you add" box: the dates a rental line gets when staff
     * add it with Add item(s) (order-dates.js sends what the box shows with WooCommerce's
     * request). It opens on the order's own dates when the order has rental lines, else on the
     * shop's remembered dates. It is always this plugin's popup picker with the pricing layout,
     * whatever the storefront uses -- the box has no room for anything else, and the order
     * screen loads only this plugin's picker (Includes\LoadAssets).
     *
     * @param \WP_Post|\WC_Order|null $object the order (HPOS) or its post
     */
    public function booking_calendar( $object = null ) {
        $order = $object instanceof \WC_Order ? $object : ( $object instanceof \WP_Post ? wc_get_order( $object->ID ) : null );
        list( $from, $to ) = self::order_dates( $order instanceof \WC_Order ? $order : null );
        $picker = static function () {
            return \Sibooking\Model\CalendarStyle::PICKER_POPUP;
        };
        $layout = static function () {
            return \Sibooking\Model\CalendarStyle::LAYOUT_PRICING;
        };
        $dates = static function ( $data, $productId = 0, $display = null ) use ( $from, $to ) {
            if ( 'global' === $display && '' !== $from && is_array( $data ) ) {
                $data['sessionFromDate'] = $from;
                $data['sessionToDate']   = $to;
                // sibooking-fresh.js must not put the shop's remembered dates back over them
                $data['orderDates'] = true;
            }
            return $data;
        };
        add_filter( 'sibooking_date_picker_style', $picker, 999 );
        add_filter( 'sibooking_product_layout', $layout, 999 );
        add_filter( 'sibooking_calendar_data', $dates, 999, 3 );
        try {
            echo '<p class="description">' . esc_html(
                '' !== $from
                    ? __( 'Rental items you add with Add item(s) get these dates. They start as this order\'s dates; pick others before you add an item to change them.', 'sales-igniter-rentals-bookings-lite' )
                    : __( 'Rental items you add with Add item(s) get these dates.', 'sales-igniter-rentals-bookings-lite' )
            ) . '</p>';
            $template = '/single-product/add-to-cart/calendar.php';
            wc_get_template($template, ['calendar_type' => 'global'], '', dirname(__FILE__, 2) . '/templates/');
        } finally {
            remove_filter( 'sibooking_date_picker_style', $picker, 999 );
            remove_filter( 'sibooking_product_layout', $layout, 999 );
            remove_filter( 'sibooking_calendar_data', $dates, 999 );
        }
    }

}
