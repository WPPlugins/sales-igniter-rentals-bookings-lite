<?php

namespace Sibooking\Model;

use Sibooking\Includes\Order;

/**
 * Bookings over the stock that are not a checkout race (that one is Includes\Order::checkForClash()):
 *
 *  - OVERRIDE ('override'): staff picked dates the stock cannot cover and confirmed it with
 *    "Overbook: save anyway", in the order screen's rental editor (a line, or a whole
 *    composite or bundle: Includes\AdminOrderDates) or on Rentals > Bookings (Admin\Bookings\
 *    BookingsEdit). The order screen informs, it never blocks (the owner): a rule the dates break (a
 *    closed day, the rental length) is confirmed the same way and noted on the order
 *    (recordRules()), but only a shortfall of stock is an overbooking. The storefront and the
 *    checkout never override anything.
 *  - ADMIN_SAVE ('admin-save'): an order-screen save wrote a booking over the stock without that
 *    confirmation (WooCommerce's own quantity field raised, two lines of one product), found right
 *    after the save (Includes\AdminOrder).
 *  - REOPENED ('reopened'): a failed, cancelled, refunded or trashed order went live again and its
 *    bookings came back over the stock (Includes\Order::rebook(), MVP-04). One that went back to a
 *    paid status is put on hold there; one restored from the trash keeps the status WooCommerce
 *    restores (it checks that it did).
 *  - HEALED ('healed'): a live order saved with a rental line that had no booking row got one
 *    (Includes\Order::heal(), item 12 of the 2026-11-12 review), and the units were no longer free.
 *    Recorded only: the order is not refused or put on hold by the save, but on hold when it is paid.
 *
 * Each is reported where a race is: entries in the order's Order::CLASH_META, each with its
 * `source` (WooCommerce > Status lists the order under "Orders flagged as double bookings"), a
 * private order note naming who and what, an admin alert and a log line. A paid order goes on hold
 * for every kind but an override, which staff chose (holds()).
 */
class Overbooking {

    const OVERRIDE   = 'override';
    const ADMIN_SAVE = 'admin-save';
    const REOPENED   = 'reopened';
    const HEALED     = 'healed';

    /** How many of the bookings in the way a message names. */
    const BUSY_SHOWN = 4;

    /** Line meta: the dates a rental line was added with on the order screen that the stock could not cover (Includes\DatesCart). */
    const PROPOSED_FROM = '_sibooking_proposed_from';
    const PROPOSED_TO   = '_sibooking_proposed_to';
    /** Line meta: why those dates were not set, one sentence (text()). */
    const PROPOSED_WHY  = '_sibooking_proposed_why';

    /**
     * What another plugin offers beside "Overbook: save anyway" when the stock falls short.
     * Nothing in this plugin listens, so without one there are no buttons and the screens read as
     * they always did.
     *
     * @param array[] $shorts  shortfall()s
     * @param array   $context `source` (order, kit or booking), `order` (\WC_Order|null), `item`
     *                         (\WC_Order_Item_Product|null), `booking` (the row, 0 for a new one), `from`, `to`
     * @return array[] each: id, label, data
     */
    public static function actions( array $shorts, array $context ) {
        if ( ! $shorts ) {
            return [];
        }
        /**
         * The buttons beside "Overbook: save anyway" for a shortfall of stock, a way of finding the
         * units instead of overbooking them. Each is [ 'id' => key, 'label' => text, 'data' =>
         * array ]. A click raises the `sibooking:shortfall-action` event on the document on the
         * order screen; on Rentals > Bookings > Edit the button carries `data-action` and the JSON
         * of `data` in `data-shortfall`. They show even to staff who may not overbook.
         *
         * @since 1.0.23
         *
         * @param array[] $actions none
         * @param array[] $shorts  Model\Overbooking::shortfall()s, one per pool of stock that is short
         * @param array   $context `source` (order, kit or booking), `order`, `item`, `booking`, `from`, `to`
         */
        $raw = apply_filters( 'sibooking_shortfall_actions', [], $shorts, $context );
        $out = [];
        foreach ( is_array( $raw ) ? $raw : [] as $action ) {
            if ( ! is_array( $action ) || '' === (string) ( $action['id'] ?? '' ) || '' === (string) ( $action['label'] ?? '' ) ) {
                continue;
            }
            $out[] = [
                'id'    => sanitize_key( (string) $action['id'] ),
                'label' => (string) $action['label'],
                'data'  => isset( $action['data'] ) && is_array( $action['data'] ) ? $action['data'] : [],
            ];
        }
        return $out;
    }

    /**
     * Does another plugin answer for the units the stock lacks? Then the save goes ahead as if the
     * stock were there: no overbooking, no record, no capability to overbook needed.
     *
     * @param array[] $shorts  shortfall()s
     * @param array   $context as actions()
     * @return bool
     */
    public static function confirmed( array $shorts, array $context ) {
        if ( ! $shorts ) {
            return false;
        }
        /**
         * Answer for the units a save lacks, on the signed-in user's behalf. Answer true only after
         * checking your own capability and that you can supply every unit in `$shorts`: nothing
         * here checks that for you. Runs before anything is written; a rule the dates break (a
         * closed day, the rental length) still needs its own confirm.
         *
         * @since 1.0.23
         *
         * @param bool    $confirmed false
         * @param array[] $shorts    Model\Overbooking::shortfall()s
         * @param array   $context   as `sibooking_shortfall_actions`
         */
        return true === apply_filters( 'sibooking_shortfall_confirmed', false, $shorts, $context );
    }

    /**
     * The save `sibooking_shortfall_confirmed` answered for is written.
     *
     * @param \WC_Order_Item_Product|null $item       the line (a composite's or bundle's own line for a kit), null for a booking with no order
     * @param array<int,int>              $bookingIds order line id => booking id (key 0 with no line)
     * @param array[]                     $shorts     shortfall()s
     * @param array                       $context    as actions()
     */
    public static function covered( $item, array $bookingIds, array $shorts, array $context ) {
        /**
         * A save `sibooking_shortfall_confirmed` answered for is written: put the units in place now,
         * in this request, so what reads the stock next finds them.
         *
         * @since 1.0.23
         *
         * @param \WC_Order_Item_Product|null $item       the line (a composite's or bundle's own line for a kit), null for a booking with no order
         * @param array<int,int>              $bookingIds order line id => booking id (key 0 with no line)
         * @param array[]                     $shorts     Model\Overbooking::shortfall()s
         * @param array                       $context    as `sibooking_shortfall_actions`
         */
        do_action( 'sibooking_shortfall_covered', $item, $bookingIds, $shorts, $context );
    }

    /**
     * Take out of the order's double-booking record every entry that fits the stock again: the
     * line still has that window and its rows are no longer over. Fixed by moving the line to other
     * dates needs no clearing (the badge reads the dates); this is for stock found for the same
     * dates. An entry that names no live row stays. Nothing here calls it: see Api::recheckClashes().
     *
     * @param \WC_Order $order
     * @return int entries taken out
     */
    public static function clearFitted( \WC_Order $order ) {
        $record = $order->get_meta( Order::CLASH_META );
        $live   = self::liveRows( $order->get_id() );
        if ( ! is_array( $record ) || ! $record || ! $live ) {
            return 0;
        }
        $over = [];
        foreach ( self::overRows( $order, array_values( $live ) ) as $short ) {
            $over[ (int) $short['booking'] ] = true;
        }
        $kitOf = self::kitOf( $order );
        $keep  = [];
        foreach ( $record as $entry ) {
            $rows = is_array( $entry ) ? self::entryRows( $entry, $live, $order, $kitOf ) : [];
            if ( ! $rows || array_intersect_key( $rows, $over ) ) {
                $keep[] = $entry;
            }
        }
        $gone = count( $record ) - count( $keep );
        if ( $gone ) {
            if ( $keep ) {
                $order->update_meta_data( Order::CLASH_META, $keep );
            } else {
                $order->delete_meta_data( Order::CLASH_META );
            }
            $order->save_meta_data();
        }
        return $gone;
    }

    /**
     * What one pool of stock lacks for a window, worded for staff: who is in the way, as the
     * bookings are stored (their turnover included).
     *
     * @param int    $pool          the pool of stock (Model\StockPool)
     * @param string $start         the window, turnover included, as the row would hold it
     * @param string $end
     * @param int    $needed        units the line needs
     * @param int    $free          units free over the window (may be below 0 when it is overbooked already)
     * @param int[]  $excludeOrders orders the count left out (the order being edited)
     * @param string $name          what to call it (the line's name, or a kit's parts)
     * @param bool   $useTime       a rental with times of day
     * @param int    $excludeBooking a booking row the count left out (the one Rentals > Bookings edits)
     * @return array{pool:int,start:string,end:string,needed:int,free:int,capacity:int,name:string,busy:string[],text:string}
     */
    public static function shortfall( $pool, $start, $end, $needed, $free, array $excludeOrders, $name, $useTime, $excludeBooking = 0 ) {
        $busy = [];
        foreach ( ( new Bookings() )->getReservationsForProduct( (int) $pool, $start, $end, $excludeOrders, (int) $excludeBooking ) as $row ) {
            $text = (int) $row['q'] >= 1000000
                /* translators: %s: the days, e.g. "Fri 20 Nov → Sun 22 Nov" */
                ? sprintf( __( '%s (closed for stays)', 'sales-igniter-rentals-bookings-lite' ), self::period( $row['s'], $row['e'], $useTime ) )
                : self::period( $row['s'], $row['e'], $useTime ) . ( (int) $row['q'] > 1 ? ' × ' . (int) $row['q'] : '' );
            $busy[ $text ] = true;
        }
        $busy  = array_keys( $busy );
        $short = [
            'pool'     => (int) $pool,
            'start'    => (string) $start,
            'end'      => (string) $end,
            'needed'   => (int) $needed,
            'free'     => (int) $free,
            'capacity' => (int) ( new Inventory() )->getMaxQty( (int) $pool ),
            'name'     => (string) $name,
            'busy'     => $busy,
        ];
        $short['text'] = self::text( $short );
        return $short;
    }

    /**
     * "Kayak: 2 needed, 1 free. Booked (turnover included): Fri 20 Nov → Sun 22 Nov; Tue 24 Nov × 2."
     *
     * @param array $short shortfall()
     * @return string
     */
    public static function text( array $short ) {
        /* translators: 1: product name, 2: units the rental needs, 3: units free for its dates */
        $text = sprintf( __( '%1$s: %2$d needed, %3$d free.', 'sales-igniter-rentals-bookings-lite' ), $short['name'], (int) $short['needed'], max( 0, (int) $short['free'] ) );
        $busy = (array) $short['busy'];
        if ( $busy ) {
            $shown = array_slice( $busy, 0, self::BUSY_SHOWN );
            $list  = implode( '; ', $shown );
            if ( count( $busy ) > count( $shown ) ) {
                /* translators: 1: the bookings listed, 2: how many more there are */
                $list = sprintf( __( '%1$s and %2$d more', 'sales-igniter-rentals-bookings-lite' ), $list, count( $busy ) - count( $shown ) );
            }
            /* translators: %s: the bookings in the way, e.g. "Fri 20 Nov → Sun 22 Nov; Tue 24 Nov × 2" */
            $text .= ' ' . sprintf( __( 'Booked (turnover included): %s.', 'sales-igniter-rentals-bookings-lite' ), $list );
        }
        return $text;
    }

    /** "Fri 20 Nov → Sun 22 Nov", "Wed 11 Mar 12:00 pm → 7:00 pm", the year when it is not this one. */
    public static function period( $start, $end, $useTime ) {
        $s = strtotime( (string) $start );
        $e = strtotime( (string) $end );
        if ( ! $s || ! $e ) {
            return trim( $start . ' ' . sibooking_onward_arrow() . ' ' . $end );
        }
        $year = Clock::now()->format( 'Y' );
        $day  = function ( $ts ) use ( $year ) {
            return 'D j M' . ( gmdate( 'Y', $ts ) !== $year ? ' Y' : '' );
        };
        $sameDay = gmdate( 'Y-m-d', $s ) === gmdate( 'Y-m-d', $e );
        if ( ! $useTime ) {
            return $sameDay ? date_i18n( $day( $s ), $s ) : date_i18n( $day( $s ), $s ) . ' ' . sibooking_onward_arrow() . ' ' . date_i18n( $day( $e ), $e );
        }
        $time = wc_time_format();
        return date_i18n( $day( $s ) . ' ' . $time, $s ) . ' ' . sibooking_onward_arrow() . ' ' . date_i18n( $sameDay ? $time : $day( $e ) . ' ' . $time, $e );
    }

    /**
     * A CLASH_META entry for a shortfall that was booked anyway: the shape a race writes
     * (product, start, end, booked, capacity) and who, which line and why.
     *
     * @param array  $short  shortfall()
     * @param string $source OVERRIDE | ADMIN_SAVE | REOPENED
     * @param int    $userId
     * @param int    $itemId the order line (a composite's or bundle's own line for a kit)
     * @return array
     */
    public static function entry( array $short, $source, $userId, $itemId ) {
        return [
            'product'  => (int) $short['pool'],
            'start'    => (string) $short['start'],
            'end'      => (string) $short['end'],
            'booked'   => (int) $short['capacity'] - (int) $short['free'] + (int) $short['needed'],
            'capacity' => (int) $short['capacity'],
            'source'   => (string) $source,
            'user'     => (int) $userId,
            'item'     => (int) $itemId,
            'quantity' => (int) $short['needed'],
            'at'       => Clock::nowString( Clock::MYSQL, Clock::RECORD ),
        ];
    }

    /**
     * Report bookings saved over the stock on an order: the entries added to Order::CLASH_META
     * (kept with what is there), a private order note, an admin alert and a log line.
     *
     * @param \WC_Order $order
     * @param string    $source  OVERRIDE | ADMIN_SAVE | REOPENED | HEALED
     * @param array[]   $shorts  shortfall()s, one per pool that went over
     * @param int       $userId  who (0: no one signed in, e.g. a payment)
     * @param int       $itemId  the order line, 0 to take each entry's own (overRows())
     */
    public static function record( \WC_Order $order, $source, array $shorts, $userId, $itemId = 0 ) {
        if ( ! $shorts ) {
            return;
        }
        $entries = [];
        $lines   = [];
        foreach ( $shorts as $short ) {
            $entries[] = self::entry( $short, $source, $userId, $itemId ? $itemId : (int) ( $short['item'] ?? 0 ) );
            $lines[]   = $short['text'];
        }
        self::flag( $order, $entries );

        $user = $userId ? get_userdata( (int) $userId ) : false;
        $who  = $user && $user->exists() ? $user->display_name : __( 'the system', 'sales-igniter-rentals-bookings-lite' );
        $what = implode( ' ', $lines );
        if ( self::OVERRIDE === $source ) {
            /* translators: 1: user, 2: what was overbooked, e.g. "Kayak: 2 needed, 1 free. Booked (turnover included): Fri 20 Nov → Sun 22 Nov." */
            $note  = sprintf( __( 'Overbooked on purpose by %1$s. %2$s These dates were saved although the stock cannot cover them: move a booking or find another unit.', 'sales-igniter-rentals-bookings-lite' ), $who, $what );
            /* translators: 1: order number, 2: user */
            $alert = sprintf( __( 'Order #%1$s was overbooked on purpose by %2$s. It is listed under "Orders flagged as double bookings" in WooCommerce > Status; see the order note.', 'sales-igniter-rentals-bookings-lite' ), $order->get_order_number(), $who );
            $log   = 'Staff saved a booking over the stock on purpose';
        } elseif ( self::REOPENED === $source ) {
            /* translators: %s: what is over the stock, e.g. "Kayak: 2 needed, 1 free. Booked (turnover included): Fri 20 Nov → Sun 22 Nov." */
            $note  = sprintf( __( 'This order is live again, but other orders booked its units while it was not: %s Its bookings were restored over the stock. Change its dates or find another unit.', 'sales-igniter-rentals-bookings-lite' ), $what );
            /* translators: %s: order number */
            $alert = sprintf( __( 'Order #%s is live again but its rentals are over the stock: other orders booked the units meanwhile. See the order note.', 'sales-igniter-rentals-bookings-lite' ), $order->get_order_number() );
            $log   = 'A reopened order brought its bookings back over the stock';
        } elseif ( self::HEALED === $source ) {
            /* translators: %s: what is over the stock, e.g. "Kayak: 2 needed, 1 free. Booked (turnover included): Fri 20 Nov → Sun 22 Nov." */
            $note  = sprintf( __( 'The booking added for a line that had none is over the stock: other orders booked its units meanwhile. %s Change its dates or find another unit.', 'sales-igniter-rentals-bookings-lite' ), $what );
            /* translators: %s: order number */
            $alert = sprintf( __( 'Order #%s had rentals without a booking; the bookings added for them are over the stock. See the order note.', 'sales-igniter-rentals-bookings-lite' ), $order->get_order_number() );
            $log   = 'A booking added for a line without one is over the stock';
        } else {
            /* translators: 1: user, 2: what is over the stock */
            $note  = sprintf( __( 'Saved over the stock by %1$s, without confirming an overbooking. %2$s Lower the quantity, change the dates or find another unit.', 'sales-igniter-rentals-bookings-lite' ), $who, $what );
            /* translators: %s: order number */
            $alert = sprintf( __( 'Order #%s was saved with more rentals booked than the stock has (no overbooking was confirmed). See the order note.', 'sales-igniter-rentals-bookings-lite' ), $order->get_order_number() );
            $log   = 'An order save booked over the stock without confirmation';
        }
        $order->add_order_note( $note, 0, $user && $user->exists() && (int) $userId === get_current_user_id() );
        AdminAlerts::raise( 'booking-' . $source, $alert );
        Log::warning( $log, [ 'order' => (int) $order->get_id(), 'user' => (int) $userId, 'what' => $what ] );
    }

    /**
     * A private order note when staff saved dates the rental rules refuse (a closed day, the rental
     * length, the party) after the editor warned them (MVP-03: the order screen informs, it never
     * blocks). Not an overbooking, so not in the double-booking record.
     *
     * @param \WC_Order $order
     * @param string    $name   the line's name
     * @param string[]  $rules  what the rules say
     * @param int       $userId
     */
    public static function recordRules( \WC_Order $order, $name, array $rules, $userId ) {
        if ( ! $rules ) {
            return;
        }
        $user = $userId ? get_userdata( (int) $userId ) : false;
        $who  = $user && $user->exists() ? $user->display_name : __( 'the system', 'sales-igniter-rentals-bookings-lite' );
        /* translators: 1: user, 2: the line's name, 3: what the rules say, e.g. "The start or end date falls on a closed day" */
        $note = sprintf( __( 'Saved by %1$s although the rental rules refuse it. %2$s: %3$s.', 'sales-igniter-rentals-bookings-lite' ), $who, $name, rtrim( implode( '. ', $rules ), '.' ) );
        $order->add_order_note( $note, 0, $user && $user->exists() && (int) $userId === get_current_user_id() );
        Log::info( 'Staff saved rental dates the rules refuse', [ 'order' => (int) $order->get_id(), 'user' => (int) $userId, 'rules' => implode( ' ', $rules ) ] );
    }

    /**
     * Add entries to the order's double-booking record (Order::CLASH_META), keeping what is there.
     *
     * @param \WC_Order $order
     * @param array[]   $entries
     */
    public static function flag( \WC_Order $order, array $entries ) {
        $old = $order->get_meta( Order::CLASH_META );
        $order->update_meta_data( Order::CLASH_META, array_merge( is_array( $old ) ? array_values( $old ) : [], array_values( $entries ) ) );
        $order->save_meta_data();
    }

    /**
     * Does an order's double-booking record put it on hold when it is paid? Yes for a race (no
     * source), an unconfirmed save and a reopened order; not when every entry is a staff override.
     *
     * @param mixed $record the Order::CLASH_META value
     * @return bool
     */
    public static function holds( $record ) {
        if ( empty( $record ) ) {
            return false;
        }
        if ( ! is_array( $record ) ) {
            return true;
        }
        foreach ( $record as $entry ) {
            if ( ! is_array( $entry ) || empty( $entry['source'] ) || self::OVERRIDE !== $entry['source'] ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Which of an order's booking rows now hold more units than their pool has, counting every
     * live booking, each worded as shortfall() words one (needed: the row's quantity; free: what
     * the others leave). Each row is read at its line's own share of the stock: the line is
     * announced with `sibooking_order_line_begin` / `_end`, as the rental editor does.
     *
     * @param \WC_Order $order
     * @param object[]  $rows  booking rows (booking_id, item_id, product_id, quantity,
     *                         start_with_buffer_datetime, end_with_buffer_datetime)
     * @return array[] shortfall()s, each with the row's `item` and `booking`
     */
    public static function overRows( \WC_Order $order, array $rows ) {
        $inventory = new Inventory();
        $out       = [];
        foreach ( $rows as $row ) {
            $item = ! empty( $row->item_id ) ? $order->get_item( (int) $row->item_id ) : null;
            $item = $item instanceof \WC_Order_Item_Product ? $item : null;
            $pool = $item ? StockPool::forItem( $item ) : (int) $row->product_id;
            $s    = (string) $row->start_with_buffer_datetime;
            $e    = (string) $row->end_with_buffer_datetime;
            if ( $item ) {
                // documented in Includes/AdminOrderDates.php (for_line())
                do_action( 'sibooking_order_line_begin', $item, $order );
            }
            try {
                $capacity = (int) $inventory->getMaxQty( $pool );
                $booked   = (int) $inventory->getBookedQty( $pool, $s, $e, [] );
                if ( $booked <= $capacity ) {
                    continue;
                }
                $needed  = max( 1, (int) $row->quantity );
                $useTime = RentalTypes::usesTime( RentalTypes::of( (int) $row->product_id ) );
                $name    = $item ? $item->get_name() : get_the_title( (int) $row->product_id );
                $short   = self::shortfall( $pool, $s, $e, $needed, $capacity - $booked + $needed, [ (int) $order->get_id() ], $name, $useTime );
                $short['item']    = (int) $row->item_id;
                $short['booking'] = (int) $row->booking_id;
                $out[]            = $short;
            } finally {
                if ( $item ) {
                    // documented in Includes/AdminOrderDates.php (for_line())
                    do_action( 'sibooking_order_line_end', $item, $order );
                }
            }
        }
        return $out;
    }

    /**
     * What overRows() would find if the order's released bookings were booked again now: the count
     * Order::rebook() makes once an order is live again (MVP-04), asked before it is (MVP-12: the pay link
     * of a failed or released order). Only rows that would come back are checked (released, not deleted,
     * not ended); rows the order still holds are its own units. Each is counted with every live booking of
     * its pool plus the order's other rows that would come back with it, at its line's share of the stock
     * (`sibooking_order_line_begin` / `_end`, as overRows() reads it).
     *
     * @param \WC_Order $order
     * @return array[] shortfall()s, each with the row's `item` and `booking`
     */
    public static function restoreShortfalls( \WC_Order $order ) {
        $now  = Clock::nowString();
        $back = [];
        foreach ( (array) ( new Bookings() )->getBookingByOrderId( (int) $order->get_id() ) as $row ) {
            if ( (int) $row->is_booked === 0 && (int) $row->delete_status === 0 && (string) $row->end_with_buffer_datetime > $now ) {
                $back[] = $row;
            }
        }
        if ( ! $back ) {
            return [];
        }
        $pools = [];
        $items = [];
        foreach ( $back as $i => $row ) {
            $item        = ! empty( $row->item_id ) ? $order->get_item( (int) $row->item_id ) : null;
            $items[ $i ] = $item instanceof \WC_Order_Item_Product ? $item : null;
            $pools[ $i ] = $items[ $i ] ? (int) StockPool::forItem( $items[ $i ] ) : (int) $row->product_id;
        }
        $inventory = new Inventory();
        $builder   = new InventoryArray();
        $bookings  = new Bookings();
        $out       = [];
        foreach ( $back as $i => $row ) {
            $item = $items[ $i ];
            $pool = $pools[ $i ];
            $s    = (string) $row->start_with_buffer_datetime;
            $e    = (string) $row->end_with_buffer_datetime;
            if ( $item ) {
                // documented in Includes/AdminOrderDates.php (for_line())
                do_action( 'sibooking_order_line_begin', $item, $order );
            }
            try {
                $capacity = (int) $inventory->getMaxQty( $pool );
                $own      = [];
                foreach ( $back as $j => $other ) {
                    if ( $pools[ $j ] === $pool ) {
                        $own[] = [ 's' => (string) $other->start_with_buffer_datetime, 'e' => (string) $other->end_with_buffer_datetime, 'q' => max( 1, (int) $other->quantity ), 't' => 'o' ];
                    }
                }
                $array  = $builder->buildInventoryArrayFromReservations( array_merge( $bookings->getReservationsForProduct( $pool, $s, $e ), $own ) );
                $booked = (int) $inventory->getBookedQty( $pool, $s, $e, [], $array );
                if ( $booked <= $capacity ) {
                    continue;
                }
                $needed  = max( 1, (int) $row->quantity );
                $useTime = RentalTypes::usesTime( RentalTypes::of( (int) $row->product_id ) );
                $name    = $item ? $item->get_name() : get_the_title( (int) $row->product_id );
                $short   = self::shortfall( $pool, $s, $e, $needed, $capacity - $booked + $needed, [ (int) $order->get_id() ], $name, $useTime );
                $short['item']    = (int) $row->item_id;
                $short['booking'] = (int) $row->booking_id;
                $out[]            = $short;
            } finally {
                if ( $item ) {
                    // documented in Includes/AdminOrderDates.php (for_line())
                    do_action( 'sibooking_order_line_end', $item, $order );
                }
            }
        }
        return $out;
    }

    /**
     * Was this order line saved over the stock, for the dates it has now? An entry in the order's
     * double-booking record for the line (or, for a checkout race, for its product) whose window
     * is one of the order's live booking rows: the order screen's red "Overbooked" badge (MVP-10).
     * Moving the line to other dates drops the badge; the record and the note stay.
     *
     * @param \WC_Order_Item_Product $item
     * @return bool
     */
    public static function lineFlagged( \WC_Order_Item_Product $item ) {
        $order = $item->get_order();
        if ( ! $order instanceof \WC_Order ) {
            return false;
        }
        $record = $order->get_meta( Order::CLASH_META );
        if ( ! is_array( $record ) || ! $record ) {
            return false;
        }
        $windows = [];
        $own     = [];
        $pool    = (int) StockPool::forItem( $item );
        foreach ( self::liveRows( $order->get_id() ) as $row ) {
            $key             = (string) $row->start_with_buffer_datetime . '|' . (string) $row->end_with_buffer_datetime;
            $windows[ $key ] = true;
            // which stock each window holds: a line swapped to another item (MVP-08) no longer holds the one it overbooked
            $windows[ $key . '|' . (int) StockPool::id( (int) ( $row->variation_id ?? 0 ) ? (int) $row->variation_id : (int) $row->product_id ) ] = true;
            if ( (int) $row->item_id === (int) $item->get_id() ) {
                // a race's entry names the pool of stock: the product, or a variation with its own stock
                $own[ $key . '|' . (int) $row->product_id ] = true;
                $own[ $key . '|' . $pool ]                  = true;
            }
        }
        foreach ( $record as $entry ) {
            if ( ! is_array( $entry ) ) {
                continue;
            }
            $key = (string) ( $entry['start'] ?? '' ) . '|' . (string) ( $entry['end'] ?? '' );
            if ( ! empty( $entry['item'] ) ) {
                // a kit's entry names its own line and a part's window, and the part's stock
                if ( (int) $entry['item'] === (int) $item->get_id() && isset( $windows[ $key ] ) && ( empty( $entry['product'] ) || isset( $windows[ $key . '|' . (int) $entry['product'] ] ) ) ) {
                    return true;
                }
            } elseif ( isset( $own[ $key . '|' . (int) ( $entry['product'] ?? 0 ) ] ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The order's double bookings that still stand: the overbook gap closed in Lite 1.0.22. An entry of
     * the order's record that puts a paid order on hold (holds(): a checkout race, a save over the stock
     * nobody confirmed, a reopened order; never a staff override) stands while the line it names still
     * has that window (as the red badge reads it, lineFlagged()), still holds that stock, and the
     * booking is still over the stock now (overRows()). Fixed means: Edit dates to a free time, Swap
     * item to a free unit, the other booking let go of the unit, or staff overbooked the line on purpose
     * for those dates (an override entry for that line and window). The record itself stays (the note,
     * WooCommerce > Status).
     *
     * While one stands the pay link refuses payment (Includes\PayAvailability), a paid order goes on
     * hold (Includes\Order::hold_clashed_order()), the order screen says why (Includes\AdminOrder) and
     * add-ons read it through Api::overbookedLines() (an add-on that sends the order to sign and pay
     * holds that back).
     *
     * @param \WC_Order $order
     * @return array[] overRows() shortfalls, each with the row's `item` and `booking`
     */
    public static function standing( \WC_Order $order ) {
        $record = $order->get_meta( Order::CLASH_META );
        if ( ! is_array( $record ) || ! $record || ! self::holds( $record ) ) {
            return [];
        }
        $live = self::liveRows( $order->get_id() );
        if ( ! $live ) {
            return [];
        }
        $kitOf  = self::kitOf( $order );
        $window = static function ( $entry ) {
            return (string) ( $entry['start'] ?? '' ) . '|' . (string) ( $entry['end'] ?? '' );
        };
        // overbooked on purpose by staff, line and window: confirmed
        $confirmed = [];
        foreach ( $record as $entry ) {
            if ( is_array( $entry ) && self::OVERRIDE === ( $entry['source'] ?? '' ) && ! empty( $entry['item'] ) ) {
                $confirmed[ (int) $entry['item'] . '|' . $window( $entry ) ] = true;
            }
        }
        $rows = [];
        foreach ( $record as $entry ) {
            if ( ! is_array( $entry ) || self::OVERRIDE === ( $entry['source'] ?? '' ) ) {
                continue;
            }
            $key = $window( $entry );
            foreach ( self::entryRows( $entry, $live, $order, $kitOf ) as $id => $row ) {
                $rowItem = (int) $row->item_id;
                $owner   = $kitOf[ $rowItem ] ?? $rowItem;
                if ( isset( $confirmed[ $rowItem . '|' . $key ] ) || isset( $confirmed[ $owner . '|' . $key ] ) ) {
                    continue;
                }
                $rows[ $id ] = $row;
            }
        }
        return $rows ? self::overRows( $order, array_values( $rows ) ) : [];
    }

    /**
     * The lines of the order's composites and bundles: an entry that names the kit's own line covers
     * its parts' rows.
     *
     * @return array<int,int> line id => the kit's own line id
     */
    private static function kitOf( \WC_Order $order ) {
        $kitOf = [];
        foreach ( $order->get_items( 'line_item' ) as $itemId => $item ) {
            $kit = $item instanceof \WC_Order_Item_Product ? KitLines::of( $order, $item ) : null;
            if ( $kit && $kit->isParent( $item ) ) {
                foreach ( $kit->lines() as $line ) {
                    $kitOf[ (int) $line->get_id() ] = (int) $itemId;
                }
            }
        }
        return $kitOf;
    }

    /**
     * The order's live rows a double-booking entry names: the same window, on its line (or its kit's
     * line) and the stock it went over.
     *
     * @param array          $entry a Order::CLASH_META entry
     * @param object[]       $live  liveRows()
     * @param \WC_Order      $order
     * @param array<int,int> $kitOf kitOf()
     * @return array<int,object> by booking id
     */
    private static function entryRows( array $entry, array $live, \WC_Order $order, array $kitOf ) {
        $start = (string) ( $entry['start'] ?? '' );
        $end   = (string) ( $entry['end'] ?? '' );
        if ( '' === $start || '' === $end ) {
            return [];
        }
        $key  = $start . '|' . $end;
        $item = (int) ( $entry['item'] ?? 0 );
        $pool = (int) ( $entry['product'] ?? 0 );
        $rows = [];
        foreach ( $live as $id => $row ) {
            if ( (string) $row->start_with_buffer_datetime . '|' . (string) $row->end_with_buffer_datetime !== $key ) {
                continue;
            }
            $rowItem = (int) $row->item_id;
            $rowPool = (int) StockPool::id( (int) ( $row->variation_id ?? 0 ) ? (int) $row->variation_id : (int) $row->product_id );
            $line    = $rowItem ? $order->get_item( $rowItem ) : null;
            $owner   = $kitOf[ $rowItem ] ?? $rowItem;
            if ( $item ) {
                // an unconfirmed save or a reopened order names its line (or the kit's), and the stock it went over
                if ( $item !== $rowItem && $item !== $owner ) {
                    continue;
                }
                if ( $pool && $pool !== $rowPool && ! ( $line instanceof \WC_Order_Item_Product && (int) StockPool::forItem( $line ) === $pool ) ) {
                    continue; // swapped to another item since (MVP-08)
                }
            } elseif ( $pool !== (int) $row->product_id && $pool !== $rowPool && ! ( $line instanceof \WC_Order_Item_Product && (int) StockPool::forItem( $line ) === $pool ) ) {
                continue; // a checkout race names the pool of stock only
            }
            $rows[ $id ] = $row;
        }
        return $rows;
    }

    /**
     * Does a paid order go on hold now (Includes\Order::hold_clashed_order())? While its double booking
     * stands (standing()). A record that cannot be matched to the order's lines (an entry with no
     * window, an old record that is not a list) holds as before, since nothing can tell it was fixed.
     *
     * @param \WC_Order $order
     * @return bool
     */
    public static function holdsNow( \WC_Order $order ) {
        $record = $order->get_meta( Order::CLASH_META );
        if ( ! self::holds( $record ) ) {
            return false;
        }
        if ( ! is_array( $record ) ) {
            return true;
        }
        foreach ( $record as $entry ) {
            if ( ! is_array( $entry ) ) {
                return true;
            }
            if ( self::OVERRIDE !== ( $entry['source'] ?? '' ) && ( '' === (string) ( $entry['start'] ?? '' ) || '' === (string) ( $entry['end'] ?? '' ) ) ) {
                return true;
            }
        }
        return (bool) self::standing( $order );
    }

    /**
     * An order's booking rows that count (live, not deleted), by booking id.
     *
     * @param int $orderId
     * @return array<int,object>
     */
    public static function liveRows( $orderId ) {
        $out = [];
        foreach ( (array) ( new Bookings() )->getBookingByOrderId( (int) $orderId ) as $row ) {
            if ( (int) $row->is_booked === 1 && (int) $row->delete_status === 0 ) {
                $out[ (int) $row->booking_id ] = $row;
            }
        }
        return $out;
    }
}
