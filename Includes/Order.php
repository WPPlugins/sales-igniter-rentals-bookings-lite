<?php

namespace Sibooking\Includes;

use Sibooking\Model\DataObjects\BookingDataObject;
use Sibooking\Model\Log;

class Order {

    public $bookings;

    public $buffer;

    public $inventoryArray;

    /** @var bool bookIfFree() is writing: a row over the stock is let go, not reported */
    private $holding = false;

    /** @var int[] the rows the last save_booking_after_order( ..., 'heal' ) wrote */
    private $healed = [];

    /**
     * Orders a checkout is placing in this request (note_placing()): by order id, and by object for
     * a classic checkout's new order, which has no id until its first save.
     *
     * @var array<int,true>
     */
    private static $placing = [];

    /** @var \WeakMap<\WC_Order, true>|null */
    private static $placingOrders = null;

    /** @var bool a heal is writing (its own saves do not heal again) */
    private static $healing = false;

    /**
     * Orders saved in this request that heal() looks at when the request ends (flushHeals()).
     *
     * @var array<int,true>
     */
    private static $healQueue = [];

    public function __construct(){
        $this->buffer = new \Sibooking\Model\Buffer();
        $this->bookings = new \Sibooking\Model\Bookings();
        $this->inventoryArray = new \Sibooking\Model\InventoryArray();
    }

    public function init( ) {
        add_action('woocommerce_checkout_order_processed', [$this, 'save_booking_after_checkout'], 10, 3);
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'save_booking_after_order'], 10, 1);
        // orders written through the WooCommerce REST API (POST/PUT /wc/v3/orders) fire
        // neither checkout hook; a line item carrying sibooking-from / sibooking-to meta
        // is booked (or its booking row updated) the same way a checkout would
        add_action('woocommerce_rest_insert_shop_order_object', [$this, 'save_booking_after_rest_order'], 10, 3);
        // an order an express payment button builds from the cart and pays at once ("pay now"
        // from the product or cart page) fires no checkout hook: it is booked on its save, before
        // the gateway runs (MVP-14, book_cart_order())
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'note_cart_order'], 30, 4);
        add_action('woocommerce_after_order_object_save', [$this, 'book_cart_order'], 20, 1);
        add_filter( 'woocommerce_can_reduce_order_stock',[$this,'can_reduce_stock'], 10, 2 );
        // an order whose rentals clashed with another order's at the moment of writing (a
        // true race, CHK-01 step 3) goes on hold instead of processing when it is paid
        add_filter( 'woocommerce_payment_complete_order_status', [$this, 'hold_clashed_order'], 20, 3 );
        // lines staff delete on the order screen let go of their rows at once (release_removed_lines())
        add_action( 'woocommerce_ajax_order_items_removed', [$this, 'release_removed_lines'], 20, 4 );
        // release / re-reserve when the order's status changes, drop the rows when the order is gone.
        // Hooked on the save, not only on woocommerce_order_status_changed: WooCommerce runs the
        // transition emails first and abandons the remaining transition hooks if one of them
        // throws, which would leave the reservation out of step with the order.
        add_action('woocommerce_before_order_object_save', [$this, 'note_status_left'], 10, 1);
        add_action('woocommerce_after_order_object_save', [$this, 'sync_bookings_with_saved_order'], 10, 1);
        add_action('woocommerce_order_status_changed', [$this, 'sync_bookings_with_order_status'], 10, 4);
        add_action('woocommerce_before_trash_order', [$this, 'release_bookings_for_order'], 10, 1);
        add_action('woocommerce_untrash_order', [$this, 'restore_bookings_for_order'], 10, 1);
        add_action('woocommerce_before_delete_order', [$this, 'delete_bookings_for_order'], 10, 1);
        add_action('before_delete_post', [$this, 'delete_bookings_for_order_post'], 10, 2);
        // a live order saved with a rental line that has no booking row at all (an order another
        // plugin or an import wrote, a booking the database refused) gets one (heal_saved_order());
        // an order a checkout is placing is left to the checkout, which books it itself (MVP-11)
        add_action('woocommerce_checkout_create_order', [$this, 'note_placing'], 1, 1);
        add_action('woocommerce_store_api_checkout_update_order_meta', [$this, 'note_placing'], 1, 1);
        add_action('woocommerce_store_api_checkout_update_order_from_request', [$this, 'note_placing'], 1, 1);
        add_action('woocommerce_after_order_object_save', [$this, 'heal_saved_order'], 30, 1);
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
     * its price (`_sibooking_price`, Model\Pricing\Unified::SNAPSHOT_META). A line added on the
     * order screen with dates the stock could not cover keeps them aside (Model\Overbooking::
     * PROPOSED_*), shown by the rental editor; so does a line of an unsaved order whose hold ran
     * out, marked (Includes\DraftHold::LINE_META).
     */
    const HIDDEN_LINE_META = [
        self::NIGHTLY_META,
        self::RETURN_DAY_META,
        \Sibooking\Model\Pricing\Unified::SNAPSHOT_META,
        \Sibooking\Model\Overbooking::PROPOSED_FROM,
        \Sibooking\Model\Overbooking::PROPOSED_TO,
        \Sibooking\Model\Overbooking::PROPOSED_WHY,
        DraftHold::LINE_META,
    ];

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
     * The status each order being saved had before this save, when the save changes it: set on
     * woocommerce_before_order_object_save, read once by the after-save sync (rebook()).
     *
     * @var array<int,string>
     */
    private static $statusLeft = [];

    /**
     * Orders whose lines this request built from the cart with rental dates (note_cart_order()),
     * waiting for the save that books them when no checkout does (book_cart_order()).
     *
     * @var \WeakMap<\WC_Order, true>|null
     */
    private static $cartOrders = null;

    /**
     * woocommerce_checkout_create_order_line_item, 30: remember an order whose line got a
     * cart item's rental dates (DatesCart::add_booking_meta_to_order_item(), 10). The checkout
     * fires it, and so does code that builds an order from the cart without the checkout.
     *
     * @param \WC_Order_Item_Product $item
     * @param string                 $cartItemKey
     * @param array                  $values the cart item
     * @param \WC_Order|null         $order
     */
    public function note_cart_order( $item, $cartItemKey, $values, $order = null ) {
        if ( ! $order instanceof \WC_Order || ! is_array( $values ) || empty( $values['sibooking-from'] ) ) {
            return;
        }
        if ( null === self::$cartOrders ) {
            self::$cartOrders = new \WeakMap();
        }
        self::$cartOrders[ $order ] = true;
    }

    /**
     * woocommerce_after_order_object_save, 20: book an order built from the cart that no checkout
     * books (MVP-14). An express payment button's "pay now" (a wallet button on the product or cart
     * page with no review step) creates the order from the cart, copies the lines (their rental
     * dates included) and calls the gateway at once: no checkout hook runs, so the order
     * had no booking row and its units stayed free for everyone else. Its first save with its
     * lines writes the rows here, before the gateway, the way a checkout does
     * (save_booking_after_order(): the products' locks, the post-write clash check). Nothing is
     * refused here (WooCommerce logs and swallows an error thrown from a save hook, and the
     * button pays the order whatever it is told): a clash is recorded as for any write outside a
     * checkout (checkForClash(): order note, admin alert, email, WooCommerce > Status) and the
     * order goes on hold, not processing, when it is paid (hold_clashed_order()).
     *
     * A classic or Store API checkout (created via "checkout" / "store-api") is left to its own
     * hooks: they book it once it is placed, and refuse a lost last unit before payment (MVP-11).
     *
     * @param \WC_Order $order
     */
    public function book_cart_order( $order ) {
        if ( null === self::$cartOrders || ! $order instanceof \WC_Order || ! isset( self::$cartOrders[ $order ] ) ) {
            return;
        }
        if ( in_array( $order->get_created_via(), [ 'checkout', 'store-api' ], true ) ) {
            unset( self::$cartOrders[ $order ] );
            return;
        }
        if ( ! $order->get_id() || ! $order->get_items( 'line_item' ) ) {
            return; // not filled yet: the save that adds the lines comes later
        }
        unset( self::$cartOrders[ $order ] );
        Log::info( 'Booking an order built from the cart outside the checkout', [ 'order' => (int) $order->get_id(), 'payment_method' => $order->get_payment_method() ] );
        $this->save_booking_after_order( $order );
    }

    /**
     * A booking row is the reservation; is_booked says whether it currently counts.
     * Cancelling / refunding / failing an order clears the flag so the units are free
     * again but the row (and its send / return history) is kept; moving the order back
     * to a live status sets it again. Bookings that come back that way are checked against
     * the stock (rebook(), MVP-04): other orders may have booked the units meanwhile.
     *
     * @param int            $order_id
     * @param string         $from  the status it left ('' when not known)
     * @param string         $to
     * @param \WC_Order|null $order
     */
    public function sync_bookings_with_order_status($order_id, $from = '', $to = '', $order = null) {
        $to      = str_replace('wc-', '', (string) $to);
        $from    = str_replace('wc-', '', (string) $from);
        $release = in_array($to, $this->released_statuses(), true);
        /**
         * Whether this save of an order releases its booking rows (true) or keeps them booked (false):
         * by default, whether its status is one of sibooking_released_order_statuses. Every save of an
         * order asks, so an add-on that keeps a failed order's units for a while (a payment retried
         * before a deadline) or lets an unpaid order's units go while it stays unpaid (a pay link
         * whose time ran out) answers here for that order. Rows that come back are checked against
         * the stock as usual.
         *
         * @since 1.0.27
         *
         * @param bool           $release  whether the rows are released
         * @param int            $order_id
         * @param string         $to       the order's status, without the wc- prefix
         * @param \WC_Order|null $order    the order, when the caller has it
         */
        $release = (bool) apply_filters('sibooking_order_releases_rows', $release, (int) $order_id, $to, $order instanceof \WC_Order ? $order : null);
        if ($release) {
            $reasons = array('refunded' => 'order_refunded', 'failed' => 'order_failed', 'trash' => 'order_trashed');
            $this->bookings->setBookedByOrderId($order_id, 0, $reasons[$to] ?? 'order_cancelled');
        } elseif ($this->mayHaveReleased($from)) {
            // WooCommerce restores a trashed order's status and then checks that it did: no hold
            $this->rebook($order_id, $order, 'trash' !== $from);
        } else {
            $this->bookings->setBookedByOrderId($order_id, 1);
        }
    }

    /**
     * woocommerce_before_order_object_save: the status the order leaves, when this save changes
     * it. WooCommerce fires woocommerce_order_status_changed only after the save, so the
     * after-save sync below would otherwise restore a cancelled order's bookings unchecked.
     *
     * @param \WC_Order $order
     */
    public function note_status_left($order) {
        if (!$order instanceof \WC_Order || !$order->get_id()) {
            return;
        }
        $changes = $order->get_changes();
        if (array_key_exists('status', $changes)) {
            $data = $order->get_data();
            self::$statusLeft[(int) $order->get_id()] = (string) ($data['status'] ?? '');
        }
    }

    /** @param \WC_Order $order */
    public function sync_bookings_with_saved_order($order) {
        if (!$order instanceof \WC_Order || !$order->get_id()) {
            return;
        }
        $id   = (int) $order->get_id();
        $from = self::$statusLeft[$id] ?? '';
        unset(self::$statusLeft[$id]);
        $this->sync_bookings_with_order_status($id, $from, $order->get_status(), $order);
    }

    /**
     * A checkout is placing this order (the classic checkout's woocommerce_checkout_create_order,
     * before the order's first save; the Store API's draft and request hooks, before it goes to
     * pending): the checkout books it through its own hook, under the locks, and refuses a lost
     * last unit before payment (MVP-11). The heal must not write its rows first.
     *
     * @param \WC_Order $order
     */
    public function note_placing( $order ) {
        if ( ! $order instanceof \WC_Order ) {
            return;
        }
        if ( null === self::$placingOrders ) {
            self::$placingOrders = new \WeakMap();
        }
        self::$placingOrders[ $order ] = true;
        if ( $order->get_id() ) {
            self::$placing[ (int) $order->get_id() ] = true;
        }
    }

    /** Whether a checkout is placing this order in this request (note_placing()). */
    private static function placing( \WC_Order $order ) {
        if ( null !== self::$placingOrders && isset( self::$placingOrders[ $order ] ) ) {
            if ( $order->get_id() ) {
                // later copies of the order in this request (a gateway's) are known by id
                self::$placing[ (int) $order->get_id() ] = true;
            }
            return true;
        }
        return $order->get_id() && isset( self::$placing[ (int) $order->get_id() ] );
    }

    /**
     * woocommerce_after_order_object_save, 30: a saved order is looked at when the request ends
     * (flushHeals(), on shutdown), and heal() books its rental lines that have no booking row (item
     * 12 of the 2026-11-12 review). At the end, not on the save: code that makes an order and then
     * books it itself (a waitlist hold that keeps a unit aside only if it is free, a quote turned
     * into an order, a renewal that moves the first order's booking on) has done so by then, and a
     * checkout has booked its order through its own hook. Not an order a checkout is placing
     * (note_placing()); heal() leaves drafts and released statuses alone.
     *
     * @param \WC_Order $order
     */
    public function heal_saved_order( $order ) {
        if ( self::$healing || ! $order instanceof \WC_Order || ! $order->get_id() || self::placing( $order ) ) {
            return;
        }
        if ( ! self::$healQueue ) {
            add_action( 'shutdown', [ __CLASS__, 'flushHeals' ], 1 );
        }
        self::$healQueue[ (int) $order->get_id() ] = true;
    }

    /**
     * shutdown, 1: heal() the orders saved in this request (heal_saved_order()), as they are now.
     *
     * @return int rows written
     */
    public static function flushHeals() {
        $queue           = array_keys( self::$healQueue );
        self::$healQueue = [];
        remove_action( 'shutdown', [ __CLASS__, 'flushHeals' ], 1 );
        $written = 0;
        $heal    = null;
        foreach ( $queue as $orderId ) {
            if ( isset( self::$placing[ $orderId ] ) ) {
                continue;
            }
            $order = wc_get_order( $orderId );
            if ( ! $order instanceof \WC_Order ) {
                continue; // deleted meanwhile (a waitlist hold that found no free unit)
            }
            $heal     = $heal ? $heal : new self();
            $written += $heal->heal( $order );
        }
        return $written;
    }

    /**
     * Write the booking rows an order's rental lines are missing: lines with rental dates that have
     * no row at all (an order another plugin or an import wrote with the dates on its lines, a
     * row the database refused, DATA-04) while the order holds its units. Through
     * save_booking_after_order( ..., 'heal' ): the pools' locks, each line checked again under them.
     *
     * Never for a released status or a draft; never a second row for a line: a row in any state
     * counts, so a booking released from Rentals > Bookings stays released. Only lines that need
     * one (lineNeedsBooking()). A healed row over the stock is recorded (Model\Overbooking::HEALED),
     * the order is not refused or put on hold here.
     *
     * @param \WC_Order $order
     * @return int rows written
     */
    public function heal( \WC_Order $order ) {
        $status = (string) $order->get_status();
        if ( in_array( $status, $this->released_statuses(), true ) || in_array( $status, array_merge( DraftHold::DRAFTS, [ 'checkout-draft', 'trash' ] ), true ) ) {
            return 0;
        }
        if ( ! $this->missingLines( $order ) ) {
            return 0;
        }
        self::$healing = true;
        $this->healed  = [];
        try {
            $this->save_booking_after_order( $order->get_id(), 'heal' );
        } finally {
            self::$healing = false;
        }
        return count( $this->healed );
    }

    /**
     * The order's lines that need a booking row and have none (no row of their own in any state,
     * and no row of the order written before rows carried their line, for their product).
     *
     * @param \WC_Order $order
     * @return \WC_Order_Item_Product[]
     */
    private function missingLines( \WC_Order $order ) {
        $candidates = [];
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            if ( $item instanceof \WC_Order_Item_Product && '' !== (string) $item->get_meta( 'sibooking-from' ) ) {
                $candidates[] = $item;
            }
        }
        if ( ! $candidates ) {
            return [];
        }
        $items       = [];
        $unclaimed   = [];
        foreach ( (array) $this->bookings->getBookingByOrderId( (int) $order->get_id() ) as $row ) {
            if ( (int) $row->item_id > 0 ) {
                $items[ (int) $row->item_id ] = true;
            } else {
                $unclaimed[ (int) $row->product_id ] = true;
            }
        }
        $out = [];
        foreach ( $candidates as $item ) {
            if ( isset( $items[ (int) $item->get_id() ] ) || isset( $unclaimed[ (int) $item->get_product_id() ] ) ) {
                continue;
            }
            if ( self::lineNeedsBooking( $item, $order ) ) {
                $out[] = $item;
            }
        }
        return $out;
    }

    /**
     * Whether an order line with rental dates needs a booking row of its own: what the heal on save,
     * Rentals > Bookings' "Repair missing bookings" and WooCommerce > Status ("Rental order lines
     * without a booking row") agree on. Not a kit's container (its parts are lines of their own),
     * not a product that is gone or no longer a rental, not a purchase line, not a rental that has
     * been over for more than Diagnostics::LOOKBACK_DAYS (nothing left to hold), and not a line
     * whose dates the same customer's booking on another order already holds for the product (a
     * renewal or a copy of that order: booking it again would hold the units twice).
     *
     * @param \WC_Order_Item_Product $item
     * @param \WC_Order              $order
     * @return bool
     */
    public static function lineNeedsBooking( $item, $order ) {
        $needs = false;
        if ( $item instanceof \WC_Order_Item_Product && $order instanceof \WC_Order && $item->is_type( 'line_item' ) ) {
            // real dates only: a line an import wrote with dates the database cannot store would
            // fail its insert (and say so on the order) at every save
            $from    = \Sibooking\Model\SqlDate::value( (string) $item->get_meta( 'sibooking-from' ) );
            $to      = \Sibooking\Model\SqlDate::value( (string) $item->get_meta( 'sibooking-to' ) );
            $product = $item->get_product();
            $since   = gmdate( 'Y-m-d', strtotime( \Sibooking\Model\Clock::todayString() . ' -' . Diagnostics::LOOKBACK_DAYS . ' days' ) );
            $needs   = null !== $from && null !== $to && $from <= $to
                && substr( $to, 0, 10 ) >= $since
                && $product
                && ! \Sibooking\Model\KitTypes::isContainer( $product )
                && sibooking_is_booking( wc_get_product( $item->get_product_id() ) )
                && ! $item->get_meta( '_sibooking-isbookingpurchase' )
                && ! self::heldByCustomer( $item, $order, $from, $to );
        }
        /**
         * Whether an order line with rental dates needs a booking row of its own when its order is
         * saved without one: the heal on save, Rentals > Bookings' "Repair missing bookings" and
         * the WooCommerce > Status count follow the answer. A plugin whose lines hold their dates
         * through another booking row (a renewal that moves the first order's booking on) answers
         * false for them.
         *
         * @since 1.0.26
         *
         * @param bool                   $needs the base plugin's answer
         * @param \WC_Order_Item_Product $item
         * @param \WC_Order              $order
         */
        return (bool) apply_filters( 'sibooking_line_needs_booking', $needs, $item, $order );
    }

    /**
     * Whether the order's customer already holds this product over (or right up to) the line's
     * dates through a live booking of another order: a renewal order whose line carries the period
     * it pays for, or a copy of an order, while the first order's booking holds the units.
     *
     * @param \WC_Order_Item_Product $item
     * @param \WC_Order              $order
     * @param string                 $from
     * @param string                 $to
     * @return bool
     */
    private static function heldByCustomer( $item, $order, $from, $to ) {
        $customer = (int) $order->get_customer_id();
        $email    = strtolower( trim( (string) $order->get_billing_email() ) );
        if ( ! $customer && '' === $email ) {
            return false;
        }
        $seen = [];
        foreach ( (array) ( new \Sibooking\Model\Bookings() )->getBookingsForProductInRange( (int) $item->get_product_id(), $from, $to ) as $row ) {
            $other = (int) $row->order_id;
            if ( $other <= 0 || $other === (int) $order->get_id() || isset( $seen[ $other ] ) || count( $seen ) >= 20 ) {
                continue;
            }
            $seen[ $other ] = true;
            $theirs         = wc_get_order( $other );
            if ( ! $theirs instanceof \WC_Order ) {
                continue;
            }
            if ( ( $customer && (int) $theirs->get_customer_id() === $customer )
                || ( '' !== $email && strtolower( trim( (string) $theirs->get_billing_email() ) ) === $email ) ) {
                return true;
            }
        }
        return false;
    }

    public function release_bookings_for_order($order_id) {
        $this->bookings->setBookedByOrderId($order_id, 0);
    }

    public function restore_bookings_for_order($order_id) {
        $order = wc_get_order($order_id);
        if ($order && !in_array($order->get_status(), $this->released_statuses(), true)) {
            $this->rebook($order_id, $order, false);
        }
    }

    /**
     * Statuses an order's units may have been released in: the released statuses, and an unpaid
     * order whose hold ran out (Includes\PendingHold, off by default).
     */
    private function mayHaveReleased($status) {
        return $status !== '' && in_array($status, array_merge($this->released_statuses(), PendingHold::RELEASABLE), true);
    }

    /**
     * Book an order's rows again after it went live (MVP-04). Until then this was a plain
     * is_booked = 1: a cancelled or failed order that came back took its units over whatever
     * other orders had booked meanwhile, and nothing told anyone. The rows still come back
     * (the order and its bookings are kept), but those that are now over the stock are
     * reported as Model\Overbooking::REOPENED: entries in CLASH_META (WooCommerce > Status),
     * a private order note, an admin alert and a log line; with $hold a paid order goes on hold,
     * as one that clashed at checkout does (hold_clashed_order()), and an unpaid one is held
     * when it is paid. A rental that has ended is not checked: there is nothing left to change.
     *
     * @param int            $orderId
     * @param \WC_Order|null $order
     * @param bool           $hold   put a paid order on hold (not for one restored from the trash)
     */
    private function rebook($orderId, $order = null, $hold = true) {
        $back = [];
        foreach ((array) $this->bookings->getBookingByOrderId((int) $orderId) as $row) {
            if ((int) $row->is_booked === 0 && (int) $row->delete_status === 0) {
                $back[] = $row;
            }
        }
        $this->bookings->setBookedByOrderId($orderId, 1);
        if (!$back) {
            return;
        }
        $order = $order instanceof \WC_Order ? $order : wc_get_order($orderId);
        if (!$order) {
            return;
        }
        $now  = \Sibooking\Model\Clock::nowString();
        $back = array_values(array_filter($back, static function ($row) use ($now) {
            return (string) $row->end_with_buffer_datetime > $now;
        }));
        $shorts = $back ? \Sibooking\Model\Overbooking::overRows($order, $back) : [];
        if (!$shorts) {
            return;
        }
        \Sibooking\Model\Overbooking::record($order, \Sibooking\Model\Overbooking::REOPENED, $shorts, get_current_user_id());
        if ($hold && $order->is_paid()) {
            // the nested save sees no released rows, so it does not come back here
            $order->update_status('on-hold', __('Put on hold: its rentals are over the stock since it went live again.', 'sales-igniter-rentals-bookings-lite'));
        }
    }

    public function delete_bookings_for_order($order_id) {
        $this->bookings->deleteByOrderId($order_id);
    }

    /** Same as above for sites that still store orders as posts. */
    public function delete_bookings_for_order_post($post_id, $post = null) {
        $post = $post ?: get_post($post_id);
        if ($post && $post->post_type === 'shop_order') {
            $this->bookings->deleteByOrderId($post_id, 'deleted');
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
    /**
     * The classic checkout's hook. A refused checkout is cancelled on WooCommerce's own order
     * object: WooCommerce saves that object again after the hook, also after a refusal, and while
     * it still held the old status that save booked the rows again (sync_bookings_with_saved_order()).
     *
     * @param int            $order_id
     * @param array          $posted_data
     * @param \WC_Order|null $order
     */
    public function save_booking_after_checkout($order_id, $posted_data = [], $order = null){
        $this->save_booking_after_order( $order instanceof \WC_Order && (int) $order->get_id() === (int) $order_id ? $order : $order_id );
    }

    public function save_booking_after_rest_order($order, $request, $creating){
        $this->save_booking_after_order($order->get_id(), $creating ? 'new' : 'update');
    }

    /**
     * Write the booking rows of an order's rental lines (a checkout, a REST order, an admin save).
     *
     * A checkout that took a unit another checkout took at the same moment is refused before its
     * payment (MVP-11, refuseCheckout()). The rows are read from a fresh copy of the order; a refusal
     * cancels the checkout's own object when one is handed in (the Store API's, the classic
     * checkout's), the one WooCommerce saves again afterwards.
     *
     * 'heal' (heal()) writes only the rows of lines that have none and need one (lineNeedsBooking()),
     * checked again under the locks; a healed row over the stock is recorded, never refused.
     *
     * @param int|\WC_Order $order_id
     * @param string        $newOrUpdate 'new' | 'update' | 'heal'
     * @throws \Exception when a checkout is refused (a RouteException in the Store API)
     */
    public function save_booking_after_order($order_id,$newOrUpdate = 'new'){

        $own   = $order_id instanceof \WC_Order ? $order_id : null;
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }
        // An order with no line left goes on: its rows are released below, as a removed line's are
        // (until 1.0.26 it returned here and every row kept holding the stock). Not on a failed read.
        $order_items = $this->linesOf( $order );
        if ( null === $order_items ) {
            return;
        }

        $lines = [];
        foreach ( $order_items as $order_item_id => $order_item ) {
            if ( ! $order_item->is_type( 'line_item' ) || empty( $order_item->get_meta( 'sibooking-from' ) ) ) {
                continue;
            }
            if ( \Sibooking\Model\KitTypes::isContainer( $order_item->get_product() ) ) {
                continue; // a kit's rentable parts are lines of their own (Model\KitTypes)
            }
            if ( 'heal' === $newOrUpdate && ! self::lineNeedsBooking( $order_item, $order ) ) {
                continue;
            }
            $lines[] = $order_item;
        }

        // Rows of lines that are no longer on the order. WooCommerce re-creates every line
        // (new item ids) when a customer retries a failed or pending order, so the first
        // attempt's rows stayed and the customer's units were held twice; an admin removing
        // a line left its row too, and one removing every line (or a REST edit that did) left
        // all of them. Released, not deleted: send / return history keeps its row.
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
        $locks   = self::lockProducts( $productIds );
        $written = 0;
        $refused = [];
        $healed  = [];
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

                if ( 'heal' === $newOrUpdate ) {
                    $bookingId = $this->insertLineBooking( $order_item, $startDateWithBuffer, $endDateWithBuffer );
                    if ( $bookingId > 0 ) {
                        $healed[ $bookingId ] = $order_item;
                    }
                } else {
                    $this->saveOrUpdateBookings($order_item,$startDateWithBuffer,$endDateWithBuffer,$newOrUpdate);
                }
                $written++;

                // The bookings row saved above is the reservation. Availability is built
                // from the bookings table on read (InventoryArray::getInventoryArrayForProductId),
                // so there is no cached array to maintain any more.
            }
            if ( 'new' === $newOrUpdate && ! $this->holding ) {
                $clashes = $this->clashes( $order, $productIds );
                if ( $clashes && $written > 0 && $this->refusesCheckout( $order, $productIds ) ) {
                    // MVP-11: this checkout took units that are no longer there; its rows let go of
                    // them under the same lock (released, not deleted, as a failed order's are)
                    $this->bookings->setBookedByOrderId( $order->get_id(), 0 );
                    $refused = $clashes;
                } elseif ( $clashes ) {
                    $this->checkForClash( $order, $clashes );
                }
            }
            // counted under the same locks: the healed rows over the stock (Model\Overbooking::overRows())
            $over = [];
            if ( $healed ) {
                $rows = array_values( array_filter( array_map( [ $this->bookings, 'getBookingById' ], array_keys( $healed ) ) ) );
                $over = $rows ? \Sibooking\Model\Overbooking::overRows( $order, $rows ) : [];
            }
        } finally {
            self::unlockProducts( $locks );
        }
        if ( $refused ) {
            $this->refuseCheckout( $order, $refused, $own );
        }
        if ( $healed ) {
            $this->healed = array_keys( $healed );
            $this->noteHealed( $order, $healed, $over );
        }
    }

    /**
     * The trail of a heal: a private order note naming each line that got its booking row, a log
     * line, and for rows over the stock the double-booking record (Model\Overbooking::HEALED: the
     * order is listed in WooCommerce > Status, an admin alert, and on hold when it is paid).
     *
     * @param \WC_Order                                $order
     * @param array<int, \WC_Order_Item_Product>        $healed booking id => line
     * @param array[]                                  $over   Model\Overbooking::overRows()
     */
    private function noteHealed( \WC_Order $order, array $healed, array $over ) {
        $lines = [];
        foreach ( $healed as $item ) {
            $useTime = \Sibooking\Model\RentalTypes::usesTime( \Sibooking\Model\RentalTypes::of( (int) $item->get_product_id() ) );
            /* translators: 1: product name, 2: quantity, 3: the rental period */
            $lines[] = sprintf( __( '%1$s × %2$d, %3$s', 'sales-igniter-rentals-bookings-lite' ), $item->get_name(), (int) $item->get_quantity(), \Sibooking\Model\Overbooking::period( (string) $item->get_meta( 'sibooking-from' ), (string) $item->get_meta( 'sibooking-to' ), $useTime ) );
        }
        /* translators: %s: the lines, e.g. "Kayak × 1, Fri 20 Nov → Sun 22 Nov" */
        $order->add_order_note( sprintf( __( 'Booking added for %s: the line had no booking, so its units were free for other orders (an order made outside the checkout, imported, or a booking the database refused).', 'sales-igniter-rentals-bookings-lite' ), implode( '; ', $lines ) ) );
        Log::info( 'Booked order lines that had no booking row', [ 'order' => (int) $order->get_id(), 'bookings' => array_keys( $healed ) ] );
        if ( $over ) {
            \Sibooking\Model\Overbooking::record( $order, \Sibooking\Model\Overbooking::HEALED, $over, get_current_user_id() );
        }
    }

    /**
     * Book an unpaid order only if its units are free: the way a checkout books (the pools' locks,
     * save_booking_after_order()), with the count made under the same locks and each line read at
     * its own share of the stock (Model\Overbooking::overRows()). Rows that do not fit are let go
     * under those locks, so nobody ever sees them over the stock for longer than the write, and
     * nothing is reported: this is a question, not a double booking.
     *
     * @param \WC_Order $order
     * @return bool whether the order's rows are booked; false leaves none of them counting
     */
    public function bookIfFree( \WC_Order $order ) {
        $pools = [];
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            if ( ! empty( $item->get_meta( 'sibooking-from' ) ) ) {
                $pools[] = \Sibooking\Model\StockPool::forItem( $item );
            }
        }
        if ( ! $pools ) {
            return false;
        }
        $locks         = self::lockProducts( array_values( array_unique( $pools ) ) );
        $this->holding = true;
        try {
            $this->save_booking_after_order( $order );
            $rows = \Sibooking\Model\Overbooking::liveRows( $order->get_id() );
            if ( $rows && ! \Sibooking\Model\Overbooking::overRows( $order, $rows ) ) {
                return true;
            }
            $this->bookings->setBookedByOrderId( $order->get_id(), 0, 'other' );
            return false;
        } finally {
            $this->holding = false;
            self::unlockProducts( $locks );
        }
    }

    /**
     * Whether a clash found after the write stops this checkout before its payment (MVP-11): the
     * write is a checkout's (classic or Store API), of an order nobody has paid, the whole-cart check
     * is on and refuses (not log-only), and the clash is not only with the customer's own other unpaid
     * order (Validation::ownPendingOrderIds(), which the cart check leaves out too: a changed cart that
     * starts a new order while the earlier one still holds the unit is flagged, not refused). Any other
     * clash is flagged as before (checkForClash()): a REST or admin write, a paid order.
     *
     * @param \WC_Order $order
     * @param int[]     $productIds
     * @return bool
     */
    private function refusesCheckout( \WC_Order $order, array $productIds ) {
        if ( ! doing_action( 'woocommerce_checkout_order_processed' ) && ! doing_action( 'woocommerce_store_api_checkout_order_processed' ) ) {
            return false;
        }
        if ( ! $order->has_status( [ 'pending', 'checkout-draft', 'failed' ] ) ) {
            return false;
        }
        // documented in Includes/CartAvailability.php
        if ( ! apply_filters( 'sibooking_validate_cart_availability', true ) ) {
            return false;
        }
        // documented in Includes/CartAvailability.php
        if ( (bool) apply_filters( 'sibooking_cart_availability_log_only', false ) ) {
            return false;
        }
        $own = array_values( array_diff( Validation::ownPendingOrderIds(), [ (int) $order->get_id() ] ) );
        // without the customer's own unpaid orders: still over? (an add-on's own clashes are not
        // recounted this way, so with an own unpaid order around they are flagged, never refused)
        return ! $own || (bool) $this->clashes( $order, $productIds, $own );
    }

    /**
     * Stop a checkout that lost its units to another checkout at the same moment (MVP-11). Called
     * after the write, its rows already released: the order is cancelled with a private note, so it
     * can never be paid (a failed order keeps a pay link; a retry starts a new order, which the cart
     * check refuses), and the checkout ends here with "<item> is no longer available for <dates>.
     * Choose other dates.", before any gateway: the classic checkout prints it as an error notice,
     * the Store API answers 400 (card gateways take the money in process_payment(), or in the
     * browser after it answered, so none of them is reached).
     *
     * @param \WC_Order      $order
     * @param array[]        $clashes clashes()
     * @param \WC_Order|null $own     the checkout's own order object, cancelled in place of $order
     * @throws \Exception always
     */
    private function refuseCheckout( \WC_Order $order, array $clashes, $own = null ) {
        $parts = [];
        foreach ( $clashes as $clash ) {
            $found = false;
            foreach ( $order->get_items( 'line_item' ) as $item ) {
                if ( ! $item instanceof \WC_Order_Item_Product || '' === (string) $item->get_meta( 'sibooking-from' ) || (int) \Sibooking\Model\StockPool::forItem( $item ) !== (int) $clash['product'] ) {
                    continue;
                }
                $found   = true;
                $parts[] = sprintf(
                    /* translators: 1: product name, 2: rental dates */
                    __( '%1$s is no longer available for %2$s. Choose other dates.', 'sales-igniter-rentals-bookings-lite' ),
                    $item->get_name(),
                    CartAvailability::period( [ 'from' => (string) $item->get_meta( 'sibooking-from' ), 'to' => (string) $item->get_meta( 'sibooking-to' ) ] )
                );
            }
            if ( ! $found ) {
                $product = wc_get_product( (int) $clash['product'] );
                $parts[] = sprintf(
                    /* translators: 1: product name, 2: rental dates */
                    __( '%1$s is no longer available for %2$s. Choose other dates.', 'sales-igniter-rentals-bookings-lite' ),
                    $product ? $product->get_name() : '#' . (int) $clash['product'],
                    CartAvailability::period( [ 'from' => (string) $clash['start'], 'to' => (string) $clash['end'] ] )
                );
            }
        }
        $message = implode( ' ', array_values( array_unique( $parts ) ) );
        $target = $own instanceof \WC_Order && (int) $own->get_id() === (int) $order->get_id() ? $own : $order;
        $target->update_status( 'cancelled', sprintf(
            /* translators: %s: what is no longer available, e.g. "Kayak is no longer available for 20 Nov → 22 Nov. Choose other dates." */
            __( 'Checkout stopped before payment: %s Another order booked the last units at the same moment. The order is cancelled so it can never be paid; the customer was asked to choose other dates.', 'sales-igniter-rentals-bookings-lite' ),
            $message
        ) );
        Log::warning( 'A checkout was refused before payment: another order booked the same units at the same moment', [ 'order' => (int) $order->get_id(), 'clashes' => $clashes ] );
        if ( doing_action( 'woocommerce_store_api_checkout_order_processed' ) && class_exists( '\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException' ) ) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'sibooking_unavailable', esc_html( $message ), 400 );
        }
        throw new \Exception( esc_html( $message ) );
    }

    /**
     * The product a kit's part line belongs to (a composite's or bundle's child, or any kit kind's:
     * Model\KitTypes), 0 for any other line.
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
        foreach ( \Sibooking\Model\KitTypes::keys() as $keys ) {
            $childKey  = $keys['child'];
            $parentKey = $keys['key'];
            $ref       = (string) $item->get_meta( $childKey, true );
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

    /**
     * Order meta that marks an order whose rentals are booked beyond the stock: a list of
     * { product, start, end, booked, capacity }. A race at checkout (checkForClash()) writes
     * entries without a `source`; Model\Overbooking adds 'override' (staff overbooked on
     * purpose), 'admin-save' (an order save went over without that) and 'reopened' (a failed or
     * cancelled order came back over the stock), with who and which line. Diagnostics lists
     * every order that has it.
     */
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
     * anywhere this order's rows reach? Each clash: product (the pool), start, end, booked,
     * capacity.
     *
     * @param \WC_Order $order
     * @param int[]     $productIds
     * @param int[]     $exclude orders whose rows are not counted (refusesCheckout()); add-ons
     *                           are only asked when nothing is left out
     * @return array[]
     */
    private function clashes( $order, array $productIds, array $exclude = [] ) {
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
        $orderRows = (array) \Sibooking\Model\DbRead::checked( 'Order::clashes', $wpdb->get_results( $wpdb->prepare( 'SELECT item_id, product_id, start_with_buffer_datetime s, end_with_buffer_datetime e, quantity q FROM %i WHERE order_id = %d AND is_booked = 1 AND delete_status = 0', $wpdb->prefix . 'sibooking_bookings', $order->get_id() ) ) );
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
            $array    = $this->inventoryArray->getInventoryArrayForProductId( $pid, $from, $to, $exclude );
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
        return $exclude ? $clashes : (array) apply_filters( 'sibooking_order_booking_clashes', $clashes, $order );
    }

    /**
     * A clash that is not refused (refusesCheckout()): a write outside a checkout, a paid order,
     * the customer's own earlier unpaid order. The order is kept -- the customer may already have
     * paid -- and flagged: an order note, an admin email, and on-hold instead of processing when
     * the payment completes (the owner's default for §7 Q1).
     *
     * @param \WC_Order $order
     * @param array[]   $clashes clashes()
     */
    private function checkForClash( $order, array $clashes ) {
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
     * A paid order that clashed goes on hold instead of processing (see checkForClash()), while its
     * double booking still stands (Model\Overbooking::holdsNow()). An order whose only record is a
     * staff override is not held: staff chose it on purpose (Model\Overbooking::holds()). Nor is one
     * that was fixed before it was paid (other dates, another item, the unit freed meanwhile): the
     * record stays as its history, but no longer holds it (until Lite 1.0.21 it always did).
     *
     * @param string         $status
     * @param int            $order_id
     * @param \WC_Order|null $order
     * @return string
     */
    public function hold_clashed_order( $status, $order_id, $order = null ) {
        $order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
        return ( $order && \Sibooking\Model\Overbooking::holdsNow( $order ) ) ? 'on-hold' : $status;
    }

    /**
     * woocommerce_ajax_order_items_removed, 20: staff deleted lines on the order screen (the items
     * box's delete button, or its bulk "Delete selected row(s)"). WooCommerce deletes them at once and
     * saves only the totals, so nothing reached save_booking_after_order() until the order's next
     * Update: their rows kept holding the stock meanwhile, all of the order's when every line went.
     *
     * Only the rows of the lines this request deleted are released (is_booked 0, delete_status 1,
     * through Bookings::update(), as Includes\DraftHold releases), and only rows that still hold
     * (delete_status 0: a row an unsaved order's hold already let go of is left as it is). A deleted
     * line with no row (not a rental) changes nothing. The next save finds nothing more to release.
     * WooCommerce names only the last line it deleted; the request lists them all, read after its
     * nonce and capability are checked again here.
     *
     * @param int                  $itemId       the last line deleted
     * @param \WC_Order_Item|false $item
     * @param mixed                $changedStock
     * @param mixed                $order        the order, read again after the deletion
     * @return int rows released
     */
    public function release_removed_lines( $itemId = 0, $item = false, $changedStock = false, $order = false ) {
        if ( ! $order instanceof \WC_Order ) {
            return 0;
        }
        $deleted = [ (int) $itemId ];
        if ( wp_doing_ajax() && false !== check_ajax_referer( 'order-item', 'security', false ) && current_user_can( 'edit_shop_orders' ) && isset( $_POST['order_item_ids'] ) ) {
            $deleted = array_merge( $deleted, array_map( 'absint', (array) wp_unslash( $_POST['order_item_ids'] ) ) );
        }
        // a line still on the order was not deleted, whatever the request said
        $deleted = array_diff( array_filter( array_unique( $deleted ) ), array_map( 'intval', array_keys( $order->get_items( 'line_item' ) ) ) );
        if ( ! $deleted ) {
            return 0;
        }
        $released = [];
        foreach ( (array) $this->bookings->getBookingByOrderId( (int) $order->get_id() ) as $row ) {
            if ( 0 === (int) $row->delete_status && in_array( (int) $row->item_id, $deleted, true )
                && $this->bookings->update( (int) $row->booking_id, [ 'is_booked' => 0, 'delete_status' => 1 ] ) ) {
                $released[] = (int) $row->booking_id;
            }
        }
        if ( $released ) {
            Log::info( 'Released booking rows of lines deleted on the order screen', [ 'order' => (int) $order->get_id(), 'bookings' => $released ] );
        }
        return count( $released );
    }

    /**
     * The order's lines, or null when the database refused to read them. WooCommerce answers a
     * refused read with no lines, and an order that only seems empty must not release its rows:
     * an empty answer from a read that ran just now with the database's error is a failed read
     * (logged once, Model\DbRead).
     *
     * @param \WC_Order $order
     * @return \WC_Order_Item[]|null
     */
    private function linesOf( \WC_Order $order ) {
        global $wpdb;
        $queries = (int) $wpdb->num_queries;
        $items   = $order->get_items();
        if ( ! $items && (int) $wpdb->num_queries > $queries && '' !== (string) $wpdb->last_error ) {
            \Sibooking\Model\DbRead::checked( 'Order::linesOf', $items );
            return null;
        }
        return $items;
    }

    /**
     * Release the rows of lines that are no longer on the order (see save_booking_after_order()).
     * With no line left that is every row of the order's lines; a row written without a line
     * (item_id 0: a booking written for the order without a line of its own) is never touched.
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
     *
     * @return int the new row's id, 0 when the database refused it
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
            return 0;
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
        return (int) $bookingId;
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
        // a row an unsaved order let go of when its hold ran out (Includes\DraftHold) counts again
        $order = $order_item->get_order();
        if ( DraftHold::revives( $order, $order_item ) ) {
            $changes['delete_status'] = 0;
            $changes['is_booked']     = in_array( $order->get_status(), $this->released_statuses(), true ) ? 0 : 1;
        }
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
