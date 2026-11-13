<?php

namespace Sibooking\Includes;

use Sibooking\Model\Bookings;
use Sibooking\Model\KitLines;
use Sibooking\Model\KitTypes;
use Sibooking\Model\Log;
use Sibooking\Model\Overbooking;
use Sibooking\Model\StockPool;

/**
 * How long a new order that was never created holds its rental units (B10, Lite 1.0.26).
 *
 * A new order on the order screen is an `auto-draft` until staff press Create. Its rental lines get
 * booking rows as soon as the items box is saved (Recalculate, the items' Save, another Add item(s),
 * the rental editor), and until 1.0.26 nothing let them go: a draft nobody created kept its dates
 * taken on the website for good.
 *
 * Now (the owner's decision K2) a draft holds its units for a while, then lets them go:
 * - when a row of a draft is written, the order is stamped with the time the hold ends
 *   (META, now + minutes()) and one Action Scheduler job (HOOK, group GROUP) is planned for it,
 *   the way PendingHold holds and releases unpaid orders; every later write starts the time again;
 * - at that time, if the order is still a draft, its rows are released (is_booked 0, delete_status 1:
 *   kept, not deleted, the way the rows of removed lines are) and each held line keeps its dates
 *   aside as a proposal (Model\Overbooking::PROPOSED_FROM / TO) with LINE_META, so nothing is lost
 *   and the line says "No longer held. Set dates to check them again.";
 * - Create (any move out of the draft statuses) cancels the job and clears the stamp; the rows then
 *   hold as any order's do. Create after the hold ran out puts the kept dates back first and they go
 *   through the overbook-gap path of 1.0.22 like new lines (Includes\AdminOrder): checked under the
 *   products' locks, held back with the "was not booked" notice for someone who may not overbook,
 *   saved and flagged for someone who may;
 * - Set dates on a released line books it again, through the rental editor's checks.
 *
 * `sibooking_draft_hold_minutes` 0 makes a draft hold nothing: its rows are released as soon as they
 * are written, the lines keep their dates, and the units are booked at Create.
 *
 * A kit (bundle, composite) is one order: all its parts are held and released together. Orders made
 * by an add-on to keep units aside for someone (PendingHold::hold(), a quote) are not drafts and are
 * not touched here.
 */
class DraftHold {

    const HOOK  = 'sibooking_release_draft_rentals';
    const GROUP = 'sibooking';

    /** Order meta: when the hold ends, a UTC timestamp. */
    const META = '_sibooking_draft_hold_until';

    /** Line meta: 1 = this rule let go of the line's booking row; the next write that books it brings the row back. */
    const LINE_META = '_sibooking_draft_released';

    /** Minutes a draft holds its units unless `sibooking_draft_hold_minutes` says otherwise. */
    const MINUTES = 120;

    /** The statuses of an order nobody has created yet: auto-draft, and draft while legacy post storage saves one. */
    const DRAFTS = [ 'auto-draft', 'draft' ];

    /** @var array<int,true> orders leaving the draft statuses in the save under way */
    private static $leaving = [];

    /** @var array<int,true> orders whose kept dates were put back in this request (restore()) */
    private static $settled = [];

    public function init() {
        add_action( 'sibooking_booking_saved', [ $this, 'row_written' ], 5, 1 );
        add_action( 'sibooking_booking_updated', [ $this, 'row_written' ], 5, 1 );
        add_action( 'woocommerce_before_order_object_save', [ $this, 'note_leaving' ], 10, 1 );
        add_action( 'woocommerce_after_order_object_save', [ $this, 'order_saved' ], 30, 1 );
        add_action( 'woocommerce_before_delete_order', [ $this, 'forget' ], 10, 1 );
        add_action( 'woocommerce_before_trash_order', [ $this, 'forget' ], 10, 1 );
        add_action( self::HOOK, [ __CLASS__, 'release' ] );
    }

    /**
     * @param \WC_Order $order
     * @return int minutes a draft holds its rental units; 0 = none (booked at Create only)
     */
    public static function minutes( $order ) {
        /**
         * Minutes a new order that staff have not created yet (an unsaved order on the order screen)
         * holds its rental units, counted from the last time its rentals were saved. When the time is
         * up its units are free again and each line keeps its dates aside, to be checked again at
         * Create. 0: an unsaved order holds nothing and its units are booked only at Create.
         *
         * @since 1.0.26
         *
         * @param int       $minutes default 120
         * @param \WC_Order $order
         */
        return max( 0, (int) apply_filters( 'sibooking_draft_hold_minutes', self::MINUTES, $order ) );
    }

    /** @param \WC_Order|mixed $order @return bool whether nobody has created the order yet */
    public static function isDraft( $order ) {
        return $order instanceof \WC_Order && in_array( $order->get_status(), self::DRAFTS, true );
    }

    /**
     * Whether this request is the Create of a draft: the order screen's button (WooCommerce saves its
     * items, then its status, inside woocommerce_process_shop_order_meta).
     *
     * @param \WC_Order|mixed $order
     * @return bool
     */
    public static function creating( $order ) {
        return self::isDraft( $order ) && doing_action( 'woocommerce_process_shop_order_meta' );
    }

    /** @param \WC_Order $order @return bool whether the order's rows may hold units now */
    public static function holds( $order ) {
        return ! self::isDraft( $order ) || self::creating( $order ) || self::minutes( $order ) > 0;
    }

    /** @param \WC_Order|mixed $order @return int when the draft's hold ends (UTC timestamp), 0 for none */
    public static function until( $order ) {
        return $order instanceof \WC_Order ? (int) $order->get_meta( self::META ) : 0;
    }

    /** @param \WC_Order_Item|mixed $item @return bool whether this rule let go of the line's row */
    public static function marked( $item ) {
        return $item instanceof \WC_Order_Item_Product && '' !== (string) $item->get_meta( self::LINE_META );
    }

    /**
     * A line's row is a draft's row this rule let go of (released, the line marked): the overbook-gap
     * check at Create counts the line as a new one (Includes\AdminOrder).
     *
     * @param \WC_Order_Item_Product $item
     * @param object|null            $row the line's booking row
     * @return bool
     */
    public static function released( $item, $row ) {
        return self::marked( $item ) && is_object( $row ) && 0 !== (int) ( $row->delete_status ?? 0 );
    }

    /**
     * For code that writes a line's booking row (Includes\Order, the rental editor): whether the write
     * brings back a row this rule let go of. True when the line is marked and its order may hold units
     * now; the mark is taken off the line then. The caller writes delete_status 0 with the row.
     *
     * @param \WC_Order|mixed        $order
     * @param \WC_Order_Item_Product $item
     * @return bool
     */
    public static function revives( $order, $item ) {
        if ( ! self::marked( $item ) || ! $order instanceof \WC_Order || ! self::holds( $order ) ) {
            return false;
        }
        $item->delete_meta_data( self::LINE_META );
        $item->save();
        return true;
    }

    /* ------------------------------------------------------------ the hold */

    /**
     * sibooking_booking_saved / sibooking_booking_updated: a row of a draft was written. It holds for
     * minutes() from now (the job is planned again); with 0 minutes it is released at once.
     *
     * @param int $bookingId
     */
    public function row_written( $bookingId ) {
        $row = ( new Bookings() )->getBookingById( (int) $bookingId );
        if ( ! $row || (int) $row->order_id <= 0 || 1 !== (int) $row->is_booked || 0 !== (int) $row->delete_status ) {
            return;
        }
        $order = wc_get_order( (int) $row->order_id );
        if ( ! self::isDraft( $order ) || self::creating( $order ) ) {
            return;
        }
        $item = (int) $row->item_id > 0 ? $order->get_item( (int) $row->item_id ) : null;
        if ( 0 === self::minutes( $order ) ) {
            // nothing is held: the row waits, released, for Create; the line keeps its dates
            ( new Bookings() )->update( (int) $row->booking_id, [ 'is_booked' => 0, 'delete_status' => 1 ] );
            if ( $item instanceof \WC_Order_Item_Product && ! self::marked( $item ) ) {
                $item->update_meta_data( self::LINE_META, '1' );
                $item->save();
            }
            return;
        }
        if ( self::marked( $item ) ) {
            $item->delete_meta_data( self::LINE_META );
            $item->save();
        }
        self::stamp( $order );
    }

    /**
     * The hold starts again: META = now + minutes(), and the one job of this order is planned for then.
     *
     * @param \WC_Order $order
     */
    public static function stamp( \WC_Order $order ) {
        $id    = (int) $order->get_id();
        $until = time() + self::minutes( $order ) * MINUTE_IN_SECONDS;
        if ( self::until( $order ) >= $until - 5 ) {
            return; // stamped a moment ago: a save writes every line's row
        }
        $order->update_meta_data( self::META, $until );
        $order->save_meta_data();
        if ( function_exists( 'as_unschedule_all_actions' ) && function_exists( 'as_schedule_single_action' ) ) {
            as_unschedule_all_actions( self::HOOK, [ $id ], self::GROUP );
            as_schedule_single_action( $until, self::HOOK, [ $id ], self::GROUP );
        }
    }

    /**
     * The job: an order still not created when its hold ends lets go of its units. Its rows are
     * released (kept, not deleted, so their ids and what add-ons hang on them survive) under the
     * products' locks, and each held line keeps its dates aside, marked (LINE_META). A kit's parts go
     * together: every row of the order is released, and a kit's own line keeps its dates aside too.
     *
     * @param int $orderId
     * @return bool whether units were released
     */
    public static function release( $orderId ) {
        $order = wc_get_order( (int) $orderId );
        if ( ! $order ) {
            return false;
        }
        if ( ! self::isDraft( $order ) ) {
            self::clear( $order );
            return false; // created meanwhile: its rows hold as any order's
        }
        if ( self::until( $order ) > time() ) {
            return false; // saved again since: the job planned with that save does it
        }
        $locks = Order::lockProducts( self::pools( $order ) );
        try {
            // read again under the locks: a Create may have moved it on meanwhile
            $order = wc_get_order( (int) $orderId );
            if ( ! self::isDraft( $order ) ) {
                if ( $order ) {
                    self::clear( $order );
                }
                return false;
            }
            $bookings = new Bookings();
            $held     = [];
            foreach ( (array) $bookings->getBookingByOrderId( $order->get_id() ) as $row ) {
                if ( 0 !== (int) $row->delete_status ) {
                    continue;
                }
                $bookings->update( (int) $row->booking_id, [ 'is_booked' => 0, 'delete_status' => 1 ] );
                if ( (int) $row->item_id > 0 ) {
                    $held[ (int) $row->item_id ] = true;
                }
            }
            $lines = [];
            foreach ( $order->get_items( 'line_item' ) as $id => $item ) {
                if ( ! $item instanceof \WC_Order_Item_Product || ! isset( $held[ (int) $id ] ) ) {
                    continue;
                }
                $lines[ (int) $id ] = $item;
                $kit = KitLines::of( $order, $item );
                if ( $kit ) {
                    $lines[ (int) $kit->parent->get_id() ] = $kit->parent;
                }
            }
            foreach ( $lines as $item ) {
                self::keepAside( $item );
            }
            self::clear( $order );
            if ( ! $held ) {
                return false;
            }
            $order->add_order_note( sprintf(
                /* translators: %d: minutes */
                __( 'Rental units released: this order was not created within %d minutes. Its dates are kept on the lines: Set dates to check them again, or click Create to book them if they are still free.', 'sales-igniter-rentals-bookings-lite' ),
                self::minutes( $order )
            ) );
            Log::info( 'Released the rental units of an order nobody created', [ 'order' => (int) $order->get_id(), 'lines' => array_keys( $held ) ] );
            /**
             * A new order that staff never created let go of its rental units: its hold ran out
             * (`sibooking_draft_hold_minutes`). Its booking rows are released (kept, not deleted) and
             * each line keeps its dates aside until Set dates or Create.
             *
             * @since 1.0.26
             *
             * @param \WC_Order $order
             * @param int[]     $itemIds the lines whose rows were released
             */
            do_action( 'sibooking_draft_hold_released', $order, array_keys( $held ) );
            return true;
        } finally {
            Order::unlockProducts( $locks );
        }
    }

    /** A held line's dates go aside as a proposal, marked as this rule's. */
    private static function keepAside( \WC_Order_Item_Product $item ) {
        $from = (string) $item->get_meta( 'sibooking-from' );
        $to   = (string) $item->get_meta( 'sibooking-to' );
        if ( '' !== $from && '' !== $to ) {
            $item->update_meta_data( Overbooking::PROPOSED_FROM, $from );
            $item->update_meta_data( Overbooking::PROPOSED_TO, $to );
            $item->delete_meta_data( Overbooking::PROPOSED_WHY );
            $item->delete_meta_data( 'sibooking-from' );
            $item->delete_meta_data( 'sibooking-to' );
        }
        $item->update_meta_data( self::LINE_META, '1' );
        $item->save();
    }

    /**
     * Create after the hold ran out: the dates kept aside come back on their lines, before the save
     * checks and books them as it does lines added on this screen (Includes\AdminOrder). A line with
     * no row of its own (a kit's own line) has nothing to bring back, so its mark goes now.
     *
     * @param \WC_Order $order
     * @return int lines whose dates came back
     */
    public static function restore( \WC_Order $order ) {
        self::$settled[ (int) $order->get_id() ] = true;
        $back     = 0;
        $bookings = new Bookings();
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            if ( ! self::marked( $item ) ) {
                continue;
            }
            $from = (string) $item->get_meta( Overbooking::PROPOSED_FROM );
            $to   = (string) $item->get_meta( Overbooking::PROPOSED_TO );
            if ( '' === (string) $item->get_meta( 'sibooking-from' ) && '' !== $from && '' !== $to ) {
                $item->update_meta_data( 'sibooking-from', $from );
                $item->update_meta_data( 'sibooking-to', $to );
                foreach ( [ Overbooking::PROPOSED_FROM, Overbooking::PROPOSED_TO, Overbooking::PROPOSED_WHY ] as $key ) {
                    $item->delete_meta_data( $key );
                }
                $back++;
            }
            if ( KitTypes::isContainer( $item->get_product() ) || ! $bookings->getBookingByOrderItemId( $order->get_id(), $item->get_id() ) ) {
                $item->delete_meta_data( self::LINE_META );
            }
            $item->save();
        }
        return $back;
    }

    /** The pools of stock of the order's dated rental lines (the locks a booking write takes). @return int[] */
    private static function pools( \WC_Order $order ) {
        $pools = [];
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            if ( $item instanceof \WC_Order_Item_Product && '' !== (string) $item->get_meta( 'sibooking-from' )
                && ! KitTypes::isContainer( $item->get_product() ) ) {
                $pools[] = (int) StockPool::forItem( $item );
            }
        }
        return array_values( array_unique( $pools ) );
    }

    /* ------------------------------------------------------------ Create */

    /**
     * woocommerce_before_order_object_save: an order leaving the draft statuses in this save.
     *
     * @param \WC_Order $order
     */
    public function note_leaving( $order ) {
        if ( ! $order instanceof \WC_Order || ! $order->get_id() ) {
            return;
        }
        $changes = $order->get_changes();
        $data    = $order->get_data();
        if ( array_key_exists( 'status', $changes ) && in_array( (string) ( $data['status'] ?? '' ), self::DRAFTS, true )
            && ! in_array( (string) $changes['status'], self::DRAFTS, true ) ) {
            self::$leaving[ (int) $order->get_id() ] = true;
        }
    }

    /**
     * woocommerce_after_order_object_save: a created order has no hold to end (the stamp and the job
     * go). One that left the draft statuses some other way than the order screen's Create, with dates
     * still kept aside by this rule, gets them checked and booked the same way now.
     *
     * @param \WC_Order $order
     */
    public function order_saved( $order ) {
        if ( ! $order instanceof \WC_Order || ! $order->get_id() || self::isDraft( $order ) ) {
            return;
        }
        $id      = (int) $order->get_id();
        $leaving = isset( self::$leaving[ $id ] );
        unset( self::$leaving[ $id ] );
        if ( self::until( $order ) > 0 ) {
            self::clear( $order );
        }
        if ( ! $leaving || isset( self::$settled[ $id ] ) ) {
            return;
        }
        $marked = false;
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            $marked = $marked || self::marked( $item );
        }
        if ( $marked ) {
            self::restore( $order );
            ( new AdminOrder() )->save_booking_after_order_update( $id );
        }
    }

    /** The hold is over: no stamp, no job. */
    public static function clear( \WC_Order $order ) {
        $id = (int) $order->get_id();
        if ( '' !== (string) $order->get_meta( self::META ) ) {
            $order->delete_meta_data( self::META );
            $order->save_meta_data();
        }
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::HOOK, [ $id ], self::GROUP );
        }
    }

    /** An order deleted or trashed: its job goes (its rows go with the order, Includes\Order). @param int $orderId */
    public function forget( $orderId ) {
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::HOOK, [ (int) $orderId ], self::GROUP );
        }
    }

    /* ------------------------------------------------------------ the order screen */

    /**
     * What the order screen says under a line of a draft about its hold (Includes\AdminOrderDates):
     * "Held for you until 3:45 pm. Click Create to keep it." while its rows hold, "No longer held. Set
     * dates to check them again." once this rule let them go. For a kit's own line, its parts count.
     *
     * @param \WC_Order|mixed          $order
     * @param \WC_Order_Item_Product[] $lines the line, or a kit's lines
     * @param string                   $from  the dates the line shows ('' for none)
     * @return array{state: string, text: string}|array{} [] when there is nothing to say
     */
    public static function lineNote( $order, array $lines, $from ) {
        if ( ! self::isDraft( $order ) ) {
            return [];
        }
        if ( '' === (string) $from ) {
            foreach ( $lines as $line ) {
                if ( self::marked( $line ) ) {
                    return [ 'state' => 'released', 'text' => __( 'No longer held. Set dates to check them again.', 'sales-igniter-rentals-bookings-lite' ) ];
                }
            }
            return [];
        }
        $until = self::until( $order );
        if ( $until <= time() || 0 === self::minutes( $order ) ) {
            return [];
        }
        $bookings = new Bookings();
        foreach ( $lines as $line ) {
            $row = $bookings->getBookingByOrderItemId( $order->get_id(), $line->get_id() );
            if ( $row && 1 === (int) $row->is_booked && 0 === (int) $row->delete_status ) {
                $time = wp_date( wc_time_format(), $until );
                if ( wp_date( 'Y-m-d', $until ) !== \Sibooking\Model\Clock::todayString( \Sibooking\Model\Clock::RECORD ) ) {
                    $time = wp_date( 'D j M', $until ) . ' ' . $time;
                }
                return [ 'state' => 'held', 'text' => sprintf(
                    /* translators: %s: the time the hold ends in the store's time format, e.g. "3:45 pm" (with the day in front when it is not today) */
                    __( 'Held for you until %s. Click Create to keep it.', 'sales-igniter-rentals-bookings-lite' ),
                    $time
                ) ];
            }
        }
        return [];
    }
}
