<?php

namespace Sibooking\Includes;

use Sibooking\Model\Overbooking;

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
        add_action( 'admin_notices', [ $this, 'print_held_notices' ] );
        // the order's General column: why a flagged order cannot be paid yet (Lite 1.0.22)
        add_action( 'woocommerce_admin_order_data_after_order_details', [ $this, 'print_standing' ] );
    }

    /** The transient (+ user id) with the "was not booked" lines a save leaves for the next screen. */
    const HELD_NOTICE = 'sibooking_held_notice_';

    /**
     * The booking rows follow the saved lines; then every row this save wrote or changed is checked
     * against the stock (MVP-03). WooCommerce's own quantity field, or two new lines of one
     * product, can book more than there is without anyone being asked; the rental editor's
     * "Overbook" is the confirmed way. Such a save is kept but recorded (Model\Overbooking,
     * 'admin-save': a private order note naming who, the order's double-booking record, an admin
     * alert), unless an override already recorded that row at those dates and quantity.
     */
    public function save_booking_after_order_update($orderid,$items = null){
        // Lite 1.0.26: Create on an unsaved order whose hold ran out (Includes\DraftHold) puts the dates
        // its lines kept aside back first; they are checked and booked below as lines added here are.
        $draft = wc_get_order( $orderid );
        if ( $draft && DraftHold::creating( $draft ) ) {
            DraftHold::restore( $draft );
        }
        $before = \Sibooking\Model\Overbooking::liveRows( (int) $orderid );
        // Lite 1.0.22, the overbook gap: someone who may not overbook (Rentals > Settings > "Who can
        // overbook") never books a new line over the stock with Create / Update. Its units are checked
        // under the products' locks, which the write below takes again (GET_LOCK is re-entrant), so a
        // checkout cannot take the last unit between the check and the write.
        $order = OverbookAccess::allowed() ? null : wc_get_order( $orderid );
        $locks = $order ? Order::lockProducts( $this->pools( $order ) ) : [];
        $held  = [];
        try {
            if ( $order ) {
                $held = $this->hold_back_short_lines( $order );
            }
            $this->order->save_booking_after_order($orderid,'update');
        } finally {
            Order::unlockProducts( $locks );
        }
        $this->flag_rows_over_stock( (int) $orderid, $before );
        if ( $held ) {
            $this->tell_held( (int) $orderid, $held );
        }
    }

    /**
     * The pools of stock of the order's dated rental lines, as Order::save_booking_after_order() locks them.
     *
     * @return int[]
     */
    private function pools( \WC_Order $order ) {
        $pools = [];
        foreach ( $order->get_items() as $item ) {
            if ( $item instanceof \WC_Order_Item_Product && '' !== (string) $item->get_meta( 'sibooking-from' )
                && ! \Sibooking\Model\KitTypes::isContainer( $item->get_product() ) ) {
                $pools[] = (int) \Sibooking\Model\StockPool::forItem( $item );
            }
        }
        return array_values( array_unique( $pools ) );
    }

    /**
     * The new rental lines (dates, no booking row yet, or only the row an unsaved order let go of when
     * its hold ran out: Includes\DraftHold) the stock cannot cover now, in the order's line
     * order, each counted with the lines before it: their dates are kept aside on the line as a proposal
     * (Model\Overbooking::PROPOSED_*, what "Add item(s)" does when the unit is short at that moment), so
     * the save books nothing over the stock and nothing is flagged. A kit's part held back holds back the
     * kit's other new parts too (a kit is rented whole or not at all). "Set dates" then opens the line's
     * rental editor on those dates with the reason.
     *
     * @return array[] item id => [ 'name' => string, 'text' => string, 'own' => bool ] for the lines held back
     */
    private function hold_back_short_lines( \WC_Order $order ) {
        $lines = [];
        foreach ( $order->get_items() as $id => $item ) {
            if ( ! $item instanceof \WC_Order_Item_Product || '' === (string) $item->get_meta( 'sibooking-from' ) || '' === (string) $item->get_meta( 'sibooking-to' )
                || \Sibooking\Model\KitTypes::isContainer( $item->get_product() ) ) {
                continue;
            }
            $row = $this->bookings->getBookingByOrderItemId( $order->get_id(), $item->get_id() )
                ?: $this->bookings->getUnclaimedBookingByOrderIdandProductId( $order->get_id(), $item->get_product_id() );
            if ( $row && ! DraftHold::released( $item, $row ) ) {
                continue; // booked already: a save never takes a booking back
            }
            // (a row an unsaved order let go of when its hold ran out holds nothing: the line is checked as a new one)
            $kit          = \Sibooking\Model\KitLines::of( $order, $item );
            $lines[ $id ] = [ $item, $kit ? (int) $kit->lines()[0]->get_id() : 0 ];
        }
        if ( ! $lines ) {
            return [];
        }
        $dates   = new AdminOrderDates();
        $shorts  = [];
        $heldKit = [];
        do {
            // a kit's part found short: count again without the kit's other parts holding units
            $again = false;
            $taken = [];
            $held  = [];
            foreach ( $lines as $id => list( $item, $kit ) ) {
                if ( $kit && isset( $heldKit[ $kit ] ) ) {
                    $held[ $id ] = $shorts[ $id ] ?? $heldKit[ $kit ];
                    continue;
                }
                $short = $dates->save_shortfall( $order, $item, $taken );
                if ( ! $short ) {
                    continue;
                }
                $shorts[ $id ] = $held[ $id ] = [ 'name' => (string) $item->get_name(), 'text' => (string) $short['text'], 'own' => ! empty( $short['own'] ) ];
                if ( $kit ) {
                    $heldKit[ $kit ] = [ 'name' => (string) $item->get_name(), 'text' => (string) $short['text'], 'own' => ! empty( $short['own'] ), 'kit' => true ];
                    $again           = true;
                    break;
                }
            }
        } while ( $again );
        foreach ( $held as $id => $why ) {
            $item = $lines[ $id ][0];
            $item->update_meta_data( Overbooking::PROPOSED_FROM, (string) $item->get_meta( 'sibooking-from' ) );
            $item->update_meta_data( Overbooking::PROPOSED_TO, (string) $item->get_meta( 'sibooking-to' ) );
            $item->update_meta_data( Overbooking::PROPOSED_WHY, $why['text'] );
            $item->delete_meta_data( 'sibooking-from' );
            $item->delete_meta_data( 'sibooking-to' );
            $item->save();
            if ( ! empty( $why['kit'] ) ) {
                $held[ $id ]['name'] = (string) $item->get_name();
            }
        }
        return $held;
    }

    /**
     * The order note and the next screen's notice for the lines a save held back.
     *
     * @param int     $orderId
     * @param array[] $held hold_back_short_lines()
     */
    private function tell_held( $orderId, array $held ) {
        $order = wc_get_order( $orderId );
        if ( ! $order ) {
            return;
        }
        $messages = [];
        foreach ( $held as $why ) {
            if ( ! empty( $why['kit'] ) ) {
                /* translators: 1: the order line's name, 2: what the stock lacks, as "Booth B1: 1 needed, 0 free." */
                $text = __( '%1$s was not booked: another part of its kit is not free for those dates. %2$s Its dates are kept aside on the line: Set dates to pick other dates.', 'sales-igniter-rentals-bookings-lite' );
            } elseif ( ! empty( $why['own'] ) ) {
                /* translators: 1: the order line's name, 2: what the stock lacks, as "Booth B1: 1 needed, 0 free." */
                $text = __( '%1$s was not booked: this order\'s other lines already take every unit for those dates. %2$s Its dates are kept aside on the line: Set dates to pick other dates.', 'sales-igniter-rentals-bookings-lite' );
            } else {
                /* translators: 1: the order line's name, 2: what the stock lacks, as "Booth B1: 1 needed, 0 free." */
                $text = __( '%1$s was not booked: another order booked it after it was added. %2$s Its dates are kept aside on the line: Set dates to pick other dates.', 'sales-igniter-rentals-bookings-lite' );
            }
            $messages[] = sprintf( $text, $why['name'], $why['text'] );
        }
        foreach ( $messages as $message ) {
            $order->add_order_note( $message, 0, true );
        }
        $key   = self::HELD_NOTICE . get_current_user_id();
        $shown = get_transient( $key );
        set_transient( $key, array_merge( is_array( $shown ) ? $shown : [], $messages ), 10 * MINUTE_IN_SECONDS );
    }

    /** admin_notices on the order screen: the lines the last Create / Update held back. */
    public function print_held_notices() {
        if ( ! LoadAssets::is_order_edit_screen() ) {
            return;
        }
        $key      = self::HELD_NOTICE . get_current_user_id();
        $messages = get_transient( $key );
        if ( ! is_array( $messages ) || ! $messages ) {
            return;
        }
        delete_transient( $key );
        foreach ( $messages as $message ) {
            echo '<div class="notice notice-error is-dismissible sib-held-notice"><p>' . esc_html( (string) $message ) . '</p></div>';
        }
    }

    /**
     * The order screen's General column, while a line's double booking stands (Model\Overbooking::standing()):
     * what is short and that the order cannot be paid until the line is fixed (Includes\PayAvailability refuses
     * the pay link meanwhile).
     *
     * @param \WC_Order|mixed $order
     */
    public function print_standing( $order ) {
        if ( ! $order instanceof \WC_Order ) {
            return;
        }
        $standing = Overbooking::standing( $order );
        if ( ! $standing ) {
            return;
        }
        $texts = array_values( array_unique( array_map( static function ( $short ) {
            return (string) ( $short['text'] ?? '' );
        }, $standing ) ) );
        $items = count( array_unique( array_map( static function ( $short ) {
            return (int) ( $short['item'] ?? 0 );
        }, $standing ) ) );
        $line = sprintf(
            /* translators: %s: what the stock lacks, as "Booth B1: 1 needed, 0 free." */
            _n(
                'This order is flagged as a double booking: %s It cannot be paid until the line is fixed: Edit dates to a free time, or Swap item to a free unit.',
                'This order is flagged as a double booking: %s It cannot be paid until the lines are fixed: Edit dates to a free time, or Swap item to a free unit.',
                max( 1, $items ),
                'sales-igniter-rentals-bookings-lite'
            ),
            implode( ' ', $texts )
        );
        echo '<div class="notice notice-error inline sib-od-standing" style="clear:both;margin:12px 0 0;"><p>' . esc_html( $line ) . '</p></div>';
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
