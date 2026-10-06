<?php

namespace Sibooking\Includes;

use Sibooking\Model\DataObjects\BookingDataObject;
use Sibooking\Model\Log;

class Order {

    public $bookings;

    public $buffer;

    public $inventoryArray;

    public function __construct(){
        $this->buffer = new \Sibooking\Model\Buffer();
        $this->bookings = new \Sibooking\Model\Bookings();
        $this->inventoryArray = new \Sibooking\Model\InventoryArray();
    }

    public function init( ) {
        add_action('woocommerce_checkout_order_processed', [$this, 'save_booking_after_order'], 10, 1);
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'save_booking_after_order'], 10, 1);
        // orders written through the WooCommerce REST API (POST/PUT /wc/v3/orders) fire
        // neither checkout hook; a line item carrying sibooking-from / sibooking-to meta
        // is booked (or its booking row updated) the same way a checkout would
        add_action('woocommerce_rest_insert_shop_order_object', [$this, 'save_booking_after_rest_order'], 10, 3);
        add_filter( 'woocommerce_can_reduce_order_stock',[$this,'can_reduce_stock'], 10, 2 );
        // an order whose rentals clashed with another order's at the moment of writing (a
        // true race, CHK-01 step 3) goes on hold instead of processing when it is paid
        add_filter( 'woocommerce_payment_complete_order_status', [$this, 'hold_clashed_order'], 20, 3 );
        // release / re-reserve when the order's status changes, drop the rows when the order is gone.
        // Hooked on the save, not only on woocommerce_order_status_changed: WooCommerce runs the
        // transition emails first and abandons the remaining transition hooks if one of them
        // throws, which would leave the reservation out of step with the order.
        add_action('woocommerce_after_order_object_save', [$this, 'sync_bookings_with_saved_order'], 10, 1);
        add_action('woocommerce_order_status_changed', [$this, 'sync_bookings_with_order_status'], 10, 3);
        add_action('woocommerce_before_trash_order', [$this, 'release_bookings_for_order'], 10, 1);
        add_action('woocommerce_untrash_order', [$this, 'restore_bookings_for_order'], 10, 1);
        add_action('woocommerce_before_delete_order', [$this, 'delete_bookings_for_order'], 10, 1);
        add_action('before_delete_post', [$this, 'delete_bookings_for_order_post'], 10, 2);
        // the admin order screen prints every line meta key WooCommerce is not told to hide
        add_filter('woocommerce_hidden_order_itemmeta', [$this, 'hide_line_meta']);
    }

    /** Line meta: the rule a line was sold under, 1 = a stay of nights (see lineNightly()). */
    const NIGHTLY_META = '_sibooking_nightly';

    /**
     * Line meta: 1 = sold under "Booked by" "Days: can go out again on the return day" (its
     * return day free for the next rental), 0 = not (see lineReturnDayFree()).
     */
    const RETURN_DAY_META = '_sibooking_return_day_free';

    /**
     * Line meta this class writes for its own use, never for a person to read or edit.
     * The admin order screen shows a line's meta keys raw unless they are hidden here, and
     * what they mean is already on that screen: the rental editor under each line counts
     * the nights of a stay. Under unified pricing a line also carries the engine's snapshot of
     * its price (`_sibooking_price`, Model\Pricing\Unified::SNAPSHOT_META).
     */
    const HIDDEN_LINE_META = [ self::NIGHTLY_META, self::RETURN_DAY_META, \Sibooking\Model\Pricing\Unified::SNAPSHOT_META ];

    /**
     * woocommerce_hidden_order_itemmeta: read by the admin order screen and the orders
     * list preview only; the customer's order, My Account and emails never print a key
     * that starts with an underscore.
     *
     * @param string[] $hidden
     * @return string[]
     */
    public function hide_line_meta( $hidden ) {
        return array_values( array_unique( array_merge( (array) $hidden, self::HIDDEN_LINE_META ) ) );
    }

    /** @return string[] statuses without the wc- prefix (releasedStatuses()) */
    public function released_statuses() {
        return self::releasedStatuses();
    }

    /**
     * Order statuses that no longer hold a reservation. Anything else (pending,
     * on-hold, processing, completed, custom paid statuses) keeps or restores it.
     * Add-ons ask Api::releasedOrderStatuses().
     *
     * @return string[] statuses without the wc- prefix
     */
    public static function releasedStatuses() {
        /**
         * Order statuses that no longer hold a reservation: a booking of an order in one of
         * them is released (and restored when the order leaves it). Without the wc- prefix.
         *
         * @since 1.0.2
         *
         * @param string[] $statuses default cancelled, refunded, failed, trash
         */
        return (array) apply_filters( 'sibooking_released_order_statuses', [ 'cancelled', 'refunded', 'failed', 'trash' ] );
    }

    /**
     * A booking row is the reservation; is_booked says whether it currently counts.
     * Cancelling / refunding / failing an order clears the flag so the units are free
     * again but the row (and its send / return history) is kept; moving the order back
     * to a live status sets it again.
     */
    public function sync_bookings_with_order_status($order_id, $from = '', $to = '') {
        $to = str_replace('wc-', '', (string) $to);
        if (in_array($to, $this->released_statuses(), true)) {
            $this->bookings->setBookedByOrderId($order_id, 0);
        } else {
            $this->bookings->setBookedByOrderId($order_id, 1);
        }
    }

    /** @param \WC_Order $order */
    public function sync_bookings_with_saved_order($order) {
        if (!$order instanceof \WC_Order || !$order->get_id()) {
            return;
        }
        $this->sync_bookings_with_order_status($order->get_id(), '', $order->get_status());
    }

    public function release_bookings_for_order($order_id) {
        $this->bookings->setBookedByOrderId($order_id, 0);
    }

    public function restore_bookings_for_order($order_id) {
        $order = wc_get_order($order_id);
        if ($order && !in_array($order->get_status(), $this->released_statuses(), true)) {
            $this->bookings->setBookedByOrderId($order_id, 1);
        }
    }

    public function delete_bookings_for_order($order_id) {
        $this->bookings->deleteByOrderId($order_id);
    }

    /** Same as above for sites that still store orders as posts. */
    public function delete_bookings_for_order_post($post_id, $post = null) {
        $post = $post ?: get_post($post_id);
        if ($post && $post->post_type === 'shop_order') {
            $this->bookings->deleteByOrderId($post_id);
        }
    }



    /**
     * @param $order_item
     * @param $start_date
     * @param $end_date
     * @return void
     */
    public function update_order_item_dates($order_item, $start_date, $end_date){
        $order_item->update_meta_data('sibooking-from', $start_date);
        $order_item->update_meta_data('sibooking-to', $end_date);
        $order_item->save();
    }

    /**
     * @param \WC_Order        $order
     * @param \WP_REST_Request $request
     * @param bool             $creating
     */
    public function save_booking_after_rest_order($order, $request, $creating){
        $this->save_booking_after_order($order->get_id(), $creating ? 'new' : 'update');
    }

    public function save_booking_after_order($order_id,$newOrUpdate = 'new'){

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }
        $order_items = $order->get_items();
        if ( ! $order_items ) {
            return;
        }

        $lines = [];
        foreach ( $order_items as $order_item_id => $order_item ) {
            if ( ! $order_item->is_type( 'line_item' ) || empty( $order_item->get_meta( 'sibooking-from' ) ) ) {
                continue;
            }
            $product = $order_item->get_product();
            if ( $product && ( $product->is_type( 'composite' ) || $product->is_type( 'bundle' ) ) ) {
                continue; // their rentable children are lines of their own
            }
            $lines[] = $order_item;
        }

        // Rows of lines that are no longer on the order. WooCommerce re-creates every line
        // (new item ids) when a customer retries a failed or pending order, so the first
        // attempt's rows stayed and the customer's units were held twice; an admin removing
        // a line left its row too. Released, not deleted: send / return history keeps its row.
        $this->releaseRowsOfRemovedLines( $order );

        if ( ! $lines ) {
            return;
        }

        /*
         * CHK-01 steps 2 and 3. The whole-cart check refused anything unavailable before
         * payment; two checkouts in the same moment can still both pass it. So each rental
         * product of the order is locked (MySQL GET_LOCK, in id order so two orders never
         * wait on each other), the rows are written, the result is checked, and the locks
         * are released -- only around the write, never during payment. A database without
         * named locks (some Galera / PXC clusters) still gets the post-write check.
         */
        // one lock per pool of stock: a variation with its own stock is its own pool,
        // a variation managed by its parent shares the parent's (Model\StockPool, DATA-03)
        $productIds = array_values( array_unique( array_map( static function ( $item ) {
            return \Sibooking\Model\StockPool::forItem( $item );
        }, $lines ) ) );
        $locks = self::lockProducts( $productIds );
        try {
            foreach ( $lines as $order_item ) {
                // check for existing booking for this order line
                $existingBooking = $this->bookingForLine($order_item);
                // a repeated checkout hook must not create a second row; an admin order
                // edit ('update') must fall through so changed dates reach the row
                if ( ! empty( $existingBooking ) && $newOrUpdate !== 'update' ) {
                    continue;
                }

                // Allows another plugin (a subscriptions plugin, say) to override the end date used
                // for the turnover-buffer calculation -- subscription rentals only pick a
                // start date, so their real reservation end date isn't sibooking-to itself.
                /**
                 * The end date the turnover buffer is counted from when a booking is saved (a subscription
                 * rental only picks a start, so its real end is not the line's sibooking-to).
                 *
                 * @since 1.0.2
                 *
                 * @param string                 $end        the line's sibooking-to
                 * @param \WC_Order_Item_Product $order_item
                 */
                $endDate = apply_filters('sibooking_end_datetime_for_buffer', $order_item->get_meta('sibooking-to'), $order_item);

                // a kit's children follow the parent's rule (a stay of nights frees the kayak
                // on the cabin's check-out day too, Model\Stay)
                $stayContext = [ 'line' => $order_item, 'parent' => self::kitParentId( $order_item ), 'nightly' => self::lineNightly( $order_item ), 'returnDayFree' => self::lineReturnDayFree( $order_item ) ];
                $startDateWithBuffer = $this->buffer->calculateBufferBeforeStartDate($order_item->get_product_id(),$order_item->get_meta('sibooking-from'), $stayContext);
                // the start tells a date-only rental's end whether its return day is held (Model\Buffer)
                $endDateWithBuffer = $this->buffer->calculateBufferAfterEndDate($order_item->get_product_id(),$endDate, $stayContext + [ 'start' => $order_item->get_meta('sibooking-from') ]);

                $this->saveOrUpdateBookings($order_item,$startDateWithBuffer,$endDateWithBuffer,$newOrUpdate);

                // The bookings row saved above is the reservation. Availability is built
                // from the bookings table on read (InventoryArray::getInventoryArrayForProductId),
                // so there is no cached array to maintain any more.
            }
            if ( 'new' === $newOrUpdate ) {
                $this->checkForClash( $order, $productIds );
            }
        } finally {
            self::unlockProducts( $locks );
        }
    }

    /**
     * The product a composite or bundle child line belongs to, 0 for any other line.
     *
     * @param \WC_Order_Item_Product $item
     * @return int
     */
    public static function kitParentId( $item ) {
        if ( ! is_object( $item ) || ! is_callable( [ $item, 'get_order' ] ) ) {
            return 0;
        }
        $order = $item->get_order();
        if ( ! $order ) {
            return 0;
        }
        foreach ( [ '_composite_parent' => '_composite_cart_key', '_bundled_by' => '_bundle_cart_key' ] as $childKey => $parentKey ) {
            $ref = (string) $item->get_meta( $childKey, true );
            if ( '' === $ref ) {
                continue;
            }
            foreach ( $order->get_items( 'line_item' ) as $other ) {
                if ( (string) $other->get_meta( $parentKey, true ) === $ref ) {
                    return (int) $other->get_product_id();
                }
            }
        }
        return 0;
    }

    /**
     * Is this line a stay of nights? Recorded on the line (`_sibooking_nightly`) the first
     * time it is booked, so an order edit after the product switched keeps what was sold.
     *
     * @param \WC_Order_Item_Product $item
     * @return bool
     */
    public static function lineNightly( $item ) {
        $stored = $item->get_meta( self::NIGHTLY_META, true );
        if ( '' !== $stored && null !== $stored ) {
            return (bool) (int) $stored;
        }
        $nightly = \Sibooking\Model\Stay::nightly( $item->get_product_id(), [ 'line' => $item, 'parent' => self::kitParentId( $item ) ] );
        if ( $item->get_id() ) {
            $item->update_meta_data( self::NIGHTLY_META, $nightly ? '1' : '0' );
            $item->save_meta_data();
        }
        return $nightly;
    }

    /**
     * Was this line sold with its return day free for the next rental ("Booked by" "Days: can
     * go out again on the return day", Model\Buffer::startOnReturnDay())? Recorded on the line
     * (`_sibooking_return_day_free`) the first time it is booked, like lineNightly(), so an
     * order edit after the product or the store changed "Booked by" keeps what was sold.
     *
     * A line booked before 1.0.15 has no record: its booking row tells (a row held to its return
     * day's 00:00 plus the turnover was written under the rule), else the current rule answers,
     * which is what such a line was always edited under.
     *
     * @param \WC_Order_Item_Product $item
     * @return bool
     */
    public static function lineReturnDayFree( $item ) {
        $stored = $item->get_meta( self::RETURN_DAY_META, true );
        if ( '' !== $stored && null !== $stored ) {
            return (bool) (int) $stored;
        }
        $parent = self::kitParentId( $item );
        $free   = self::returnDayFreeFromRow( $item, $parent );
        if ( null === $free ) {
            $ruleId = $parent ? $parent : (int) $item->get_product_id();
            $free   = \Sibooking\Model\Buffer::startOnReturnDay( \Sibooking\Model\PricingSubject::of( $ruleId ) );
        }
        if ( $item->get_id() ) {
            $item->update_meta_data( self::RETURN_DAY_META, $free ? '1' : '0' );
            $item->save_meta_data();
        }
        return $free;
    }

    /**
     * The rule an older line's booking row was written under, from its buffered end: the end
     * worked out with the return day free, or held. Null when the row cannot tell (no row, a
     * stay of nights, a same-day rental, or a buffer changed since).
     *
     * @return bool|null
     */
    private static function returnDayFreeFromRow( $item, $parent ) {
        if ( ! $item->get_id() || ! $item->get_order_id() ) {
            return null;
        }
        $row = ( new \Sibooking\Model\Bookings() )->getBookingByOrderItemId( $item->get_order_id(), $item->get_id() );
        if ( ! $row || ! empty( $row->nightly ) || empty( $row->start_datetime ) || empty( $row->end_datetime ) || empty( $row->end_with_buffer_datetime ) ) {
            return null;
        }
        $buffer  = new \Sibooking\Model\Buffer();
        $context = [ 'nightly' => false, 'parent' => $parent, 'start' => (string) $row->start_datetime ];
        $free    = $buffer->calculateBufferAfterEndDate( $item->get_product_id(), (string) $row->end_datetime, $context + [ 'returnDayFree' => true ] );
        $held    = $buffer->calculateBufferAfterEndDate( $item->get_product_id(), (string) $row->end_datetime, $context + [ 'returnDayFree' => false ] );
        if ( $free === $held ) {
            return null;
        }
        $stored = substr( (string) $row->end_with_buffer_datetime, 0, 19 );
        if ( $stored === $free ) {
            return true;
        }
        return $stored === $held ? false : null;
    }

    /** Seconds a checkout waits for another checkout of the same product to finish writing. */
    const LOCK_WAIT = 5;

    /** Order meta that marks an order whose rentals clashed with another order's (a race). */
    const CLASH_META = '_sibooking_booking_clash';

    /** @return string the server-wide lock name of one product on this site */
    public static function lockName( $productId ) {
        global $wpdb;
        return substr( 'sib_' . md5( DB_NAME . '|' . $wpdb->prefix ) . '_p' . (int) $productId, 0, 64 );
    }

    /**
     * @param int[] $productIds
     * @return string[] the lock names taken
     */
    public static function lockProducts( array $productIds ) {
        global $wpdb;
        sort( $productIds, SORT_NUMERIC );
        /**
         * How long a checkout waits for another checkout of the same product to finish
         * writing its booking, in seconds (0 to not wait: the post-write check still runs).
         *
         * @since 1.0.9
         *
         * @param int $seconds
         */
        $wait  = max( 0, (int) apply_filters( 'sibooking_booking_lock_wait', self::LOCK_WAIT ) );
        $taken = [];
        foreach ( $productIds as $pid ) {
            $name = self::lockName( $pid );
            // A MySQL named lock (GET_LOCK) around the booking write, not a data read; prepared; nothing to cache.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a named lock, not a data read
            $got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, $wait ) );
            if ( '1' === (string) $got ) {
                $taken[] = $name;
            } else {
                Log::warning( 'Could not lock the product while saving a booking; relying on the check after the write', [ 'product' => (int) $pid, 'result' => null === $got ? 'null' : (string) $got ] );
            }
        }
        return $taken;
    }

    /** @param string[] $names */
    public static function unlockProducts( array $names ) {
        global $wpdb;
        foreach ( array_reverse( $names ) as $name ) {
            // Releases the named locks taken by lockProducts(); prepared.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a named lock, not a data read
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
        }
    }

    /**
     * After the write: does any product of this order now hold more units than it has,
     * anywhere this order's rows reach? Only a true race gets here (the cart was checked
     * before payment), so the order is kept -- the customer may already have paid -- and
     * flagged: an order note, an admin email, and on-hold instead of processing when the
     * payment completes (the owner's default for §7 Q1).
     *
     * @param \WC_Order $order
     * @param int[]     $productIds
     */
    private function checkForClash( $order, array $productIds ) {
        global $wpdb;
        $clashes   = [];
        $inventory = new \Sibooking\Model\Inventory();
        // this order's live rows, read back after the write, grouped by pool of stock
        $byPool = [];
        foreach ( $order->get_items( 'line_item' ) as $itemId => $item ) {
            $byPool[ (int) $itemId ] = \Sibooking\Model\StockPool::forItem( $item );
        }
        // Own table ({prefix}sibooking_bookings), which no WordPress API reads; prepared, and not cached because availability changes with every order.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own bookings table, one prepared literal
        $orderRows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT item_id, product_id, start_with_buffer_datetime s, end_with_buffer_datetime e, quantity q FROM %i WHERE order_id = %d AND is_booked = 1 AND delete_status = 0', $wpdb->prefix . 'sibooking_bookings', $order->get_id() ) );
        foreach ( $productIds as $pid ) {
            $rows = array_values( array_filter( $orderRows, static function ( $row ) use ( $byPool, $pid ) {
                $pool = isset( $byPool[ (int) $row->item_id ] ) ? $byPool[ (int) $row->item_id ] : (int) $row->product_id;
                return (int) $pool === (int) $pid;
            } ) );
            if ( ! $rows ) {
                continue;
            }
            $capacity = (int) $inventory->getMaxQty( $pid );
            $from     = min( array_column( $rows, 's' ) );
            $to       = max( array_column( $rows, 'e' ) );
            $array    = $this->inventoryArray->getInventoryArrayForProductId( $pid, $from, $to );
            foreach ( $rows as $row ) {
                $booked = (int) $inventory->getBookedQty( $pid, $row->s, $row->e, [], $array );
                if ( $booked > $capacity ) {
                    $clashes[] = [ 'product' => (int) $pid, 'start' => $row->s, 'end' => $row->e, 'booked' => $booked, 'capacity' => $capacity ];
                    break;
                }
            }
        }
        /**
         * The clashes the post-write check found (an add-on that splits stock may add its
         * own, at a location). Each: product, start, end, booked, capacity.
         *
         * @since 1.0.9
         *
         * @param array[]   $clashes
         * @param \WC_Order $order
         */
        $clashes = (array) apply_filters( 'sibooking_order_booking_clashes', $clashes, $order );
        if ( ! $clashes ) {
            return;
        }
        $order->update_meta_data( self::CLASH_META, $clashes );
        $order->save_meta_data();
        $names = [];
        foreach ( $clashes as $c ) {
            $product = wc_get_product( $c['product'] );
            $names[] = ( $product ? $product->get_name() : '#' . $c['product'] ) . ' (' . $c['start'] . ' ' . sibooking_onward_arrow() . ' ' . $c['end'] . ')';
        }
        $list = implode( ', ', $names );
        /* translators: %s: products and dates */
        $order->add_order_note( sprintf( __( 'Another order booked the same units at the same moment: %s is now booked beyond its stock. The order will be put on hold when it is paid. Contact the customer to change the dates, or free a unit.', 'sales-igniter-rentals-bookings-lite' ), $list ) );
        Log::error( 'Two orders booked the same units at the same moment', [ 'order' => $order->get_id(), 'clashes' => $list ] );
        \Sibooking\Model\AdminAlerts::raise( 'booking-clash', sprintf(
            /* translators: %d: order number */
            __( 'Order #%d was booked at the same moment as another order and some of its rentals are over the stock. It will be on hold; see the order note.', 'sales-igniter-rentals-bookings-lite' ),
            $order->get_id()
        ) );
        $to = (string) get_option( 'admin_email' );
        if ( is_email( $to ) ) {
            /* translators: %d: order number */
            $subject = sprintf( __( 'Rental double booking on order #%d', 'sales-igniter-rentals-bookings-lite' ), $order->get_id() );
            /* translators: 1: order number, 2: products and dates, 3: link to the order */
            $body = sprintf( __( "Order #%1\$d was placed at the same moment as another order for the same units: %2\$s.\n\nThe order is kept and will be put on hold when it is paid. Contact the customer to change the dates, or free a unit.\n\n%3\$s", 'sales-igniter-rentals-bookings-lite' ), $order->get_id(), $list, $order->get_edit_order_url() );
            wp_mail( $to, $subject, $body );
        }
    }

    /**
     * A paid order that clashed goes on hold instead of processing (see checkForClash()).
     *
     * @param string         $status
     * @param int            $order_id
     * @param \WC_Order|null $order
     * @return string
     */
    public function hold_clashed_order( $status, $order_id, $order = null ) {
        $order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
        return ( $order && $order->get_meta( self::CLASH_META ) ) ? 'on-hold' : $status;
    }

    /**
     * Release the rows of lines that are no longer on the order (see save_booking_after_order()).
     *
     * @param \WC_Order $order
     * @return int rows released
     */
    private function releaseRowsOfRemovedLines( $order ) {
        global $wpdb;
        $itemIds = array_map( 'intval', array_keys( $order->get_items( 'line_item' ) ) );
        $ids     = $itemIds ? $itemIds : [ 0 ];
        // Own table ({prefix}sibooking_bookings), which no WordPress API reads; prepared, and not cached because availability changes with every order.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the plugin's own bookings table, one prepared literal
        $released = (int) $wpdb->query( $wpdb->prepare(
            'UPDATE %i SET is_booked = 0, delete_status = 1 WHERE order_id = %d AND item_id > 0 AND delete_status = 0 AND item_id NOT IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
            array_merge( [ $wpdb->prefix . 'sibooking_bookings', $order->get_id() ], $ids )
        ) );
        if ( $released > 0 ) {
            \Sibooking\Model\ResponseCache::bump( 'inventory' );
            Log::info( 'Released booking rows of lines no longer on the order', [ 'order' => $order->get_id(), 'rows' => $released ] );
        }
        return $released;
    }

    /**
     * The booking row of one order line, matched on the line's item id. A row written
     * before rows carried their line id is adopted by the first line of its product that
     * asks, and a row another line owns is never taken. Matching on order + product, as
     * this did until 2026-09-24, left a second line of the same product (other dates, or
     * later another location) with no row at all, so that unit could be sold twice, and an
     * admin edit of that line rewrote the first line's dates.
     */
    private function bookingForLine($order_item){
        $row = $this->bookings->getBookingByOrderItemId($order_item->get_order_id(), $order_item->get_id());
        if(!$row){
            $row = $this->bookings->getUnclaimedBookingByOrderIdandProductId($order_item->get_order_id(), $order_item->get_product_id());
            if($row){
                $this->bookings->update($row->booking_id, ['item_id' => $order_item->get_id()]);
                $row->item_id = $order_item->get_id();
            }
        }
        return $row;
    }

    /**
     * Writes an order line's booking row: a new row, or with 'update' the line's existing row
     * rewritten in place (insertLineBooking() / updateLineBooking()). An 'update' for a line
     * that has no row yet writes a new one.
     *
     * @param \WC_Order_Item $order_item          a product line
     * @param string         $startDateWithBuffer Y-m-d H:i:s, the start widened by the turnover buffer
     * @param string         $endDateWithBuffer   Y-m-d H:i:s, the end widened by the turnover buffer
     * @param string         $newOrUpdate         'new' | 'update'
     */
    public function saveOrUpdateBookings($order_item,$startDateWithBuffer,$endDateWithBuffer,$newOrUpdate = 'new'){
        if ($newOrUpdate == 'update') {
            $existing = $this->bookingForLine($order_item);
            if (!empty($existing)) {
                $this->updateLineBooking($existing, $order_item, $startDateWithBuffer, $endDateWithBuffer);
                return;
            }
        }
        $this->insertLineBooking($order_item, $startDateWithBuffer, $endDateWithBuffer);
    }

    /**
     * A new booking row for the line. When the database refuses it the order and the admin
     * are told (reportFailedBooking()).
     */
    private function insertLineBooking($order_item, $startDateWithBuffer, $endDateWithBuffer) {
        $item = [
            'quantity' => $order_item->get_quantity(),
            'start_datetime' => $order_item->get_meta('sibooking-from'),
            'start_with_buffer_datetime' => $startDateWithBuffer,
            'end_datetime' => $order_item->get_meta('sibooking-to'),
            'end_with_buffer_datetime' => $endDateWithBuffer,
            'rental_duration' => '',
            'product_id' => $order_item->get_product_id(),
            // the variation, 0 for a simple product; product_id stays the product (DATA-03)
            'variation_id' => (int) $order_item->get_variation_id(),
            // written under the stay-of-nights rule: the check-out day is free (Model\Stay).
            // Recorded on the row, so switching the product later never changes what was sold
            'nightly' => self::lineNightly( $order_item ) ? 1 : 0,
            'inventory_id' => '',
            'order_id' => $order_item->get_order_id(),
            'item_id' => $order_item->get_id(),
            'lang' => '',
            'created_at' => '',
            'updated_at' => '',
            'notes' => '',
            'block_by' => '',
            'delete_status' => '',
            'is_booked' => '1'
        ];
        /**
         * The booking row an order line is about to write: every column of a new row,
         * or the changed dates and quantity of an existing one. An add-on may adjust the
         * values (a wider turnover buffer, say) before they are stored; keys that are not
         * columns are dropped by the repository. Nothing in this plugin listens.
         *
         * @since 1.0.9
         *
         * @param array                  $row        column => value
         * @param \WC_Order_Item_Product $order_item the line the row belongs to
         * @param string                 $mode       'new' (insert) | 'update' (an existing row)
         */
        $item = (array) apply_filters('sibooking_booking_row', $item, $order_item, 'new');
        $bookingId = $this->bookings->insert($item);
        if ($bookingId <= 0) {
            // the paid line has no reservation: availability cannot see it, so the unit
            // could be sold again. Say so on the order and to the admin (DATA-04);
            // Bookings::insert() has already logged the database's error.
            $this->reportFailedBooking($order_item);
            return;
        }
        /**
         * A line's booking row has been written (inserted, or re-saved by an order
         * edit), so an add-on can keep its own data about the booking in step with
         * the line. Fires for every save, whether or not a column changed.
         *
         * @since 1.0.9
         *
         * @param int                         $booking_id
         * @param \WC_Order_Item_Product|null $order_item null for a row written without an order line (Api::writeBooking(), e.g. a Subscriptions queue send)
         * @param string                      $mode 'new' | 'update'
         */
        do_action('sibooking_booking_saved', $bookingId, $order_item, 'new');
    }

    /**
     * The line's existing row, updated in place rather than deleted and inserted again, so the
     * booking id and its send / return progress survive an admin order edit. Nothing is written
     * when no value changed; the saved action fires either way.
     */
    private function updateLineBooking($existing, $order_item, $startDateWithBuffer, $endDateWithBuffer) {
        $changes = [
            'quantity'                   => $order_item->get_quantity(),
            'start_datetime'             => $order_item->get_meta('sibooking-from'),
            'start_with_buffer_datetime' => $startDateWithBuffer,
            'end_datetime'               => $order_item->get_meta('sibooking-to'),
            'end_with_buffer_datetime'   => $endDateWithBuffer,
            // the variation (DATA-03): an admin edit can change it; 0 for a simple product
            'variation_id'               => (int) $order_item->get_variation_id(),
            // the rule the row's dates were written under (Model\Stay)
            'nightly'                    => self::lineNightly( $order_item ) ? 1 : 0,
        ];
        /**
         * This filter is documented in insertLineBooking().
         *
         * @since 1.0.9
         */
        $changes = (array) apply_filters('sibooking_booking_row', $changes, $order_item, 'update');
        if ($this->rowDiffers($existing, $changes)) {
            $this->bookings->update($existing->booking_id, $changes);
        }
        /**
         * This action is documented in insertLineBooking().
         *
         * @since 1.0.9
         */
        do_action('sibooking_booking_saved', (int) $existing->booking_id, $order_item, 'update');
    }

    /** Whether any of $values differs from the row's column, compared as strings (a missing column is null). */
    private function rowDiffers($row, array $values) {
        foreach ($values as $column => $value) {
            $current = property_exists($row, $column) ? $row->$column : null;
            if ((string) $current !== (string) $value) {
                return true;
            }
        }
        return false;
    }

    /**
     * A booking row the database refused: an order note naming the line and its dates,
     * and an admin alert that stays up until someone dismisses it.
     *
     * @param \WC_Order_Item_Product $order_item
     */
    private function reportFailedBooking($order_item) {
        $order = $order_item->get_order();
        $dates = trim($order_item->get_meta('sibooking-from') . ' - ' . $order_item->get_meta('sibooking-to'), ' -');
        if ($order) {
            /* translators: 1: product name, 2: the rental dates */
            $order->add_order_note(sprintf(__('The rental booking for %1$s (%2$s) could not be saved, so these dates are not reserved. Add the booking by hand under Rentals > Bookings, or edit the dates on this order to try again.', 'sales-igniter-rentals-bookings-lite'), $order_item->get_name(), $dates));
        }
        \Sibooking\Model\AdminAlerts::raise('booking-write', sprintf(
            /* translators: %d: order number */
            __('A rental booking could not be saved for order #%d, so its dates are not reserved. The order has a note with the details.', 'sales-igniter-rentals-bookings-lite'),
            (int) $order_item->get_order_id()
        ));
    }

    /**
     * Pass WooCommerce's answer through. This had an empty body from 1.0.0 to
     * 1.0.5, so it returned null -- which WooCommerce reads as "no" -- and no
     * order ever reduced stock, rental or not: a shop selling ordinary products
     * next to its rentals never saw their stock go down. Keeping rental lines
     * out of the reduction is PreventStockDeduction's job, line by line.
     */
    public function can_reduce_stock($canApply, $order) {
        return $canApply;
    }

}
