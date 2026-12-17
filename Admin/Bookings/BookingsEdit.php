<?php

namespace Sibooking\Admin\Bookings;

use Sibooking\Includes\Order;
use Sibooking\Includes\OverbookAccess;
use Sibooking\Model\Bookings as BookingsModel;
use Sibooking\Model\InventoryArray;
use Sibooking\Model\Overbooking;

class BookingsEdit {

    /** Nonce action of the add / edit booking form. */
    const NONCE_ACTION = 'sibooking_booking_edit';

    /** The form's "Overbook: save anyway" box, and what it confirmed (confirm_key()). */
    const OVERBOOK_FIELD = 'sibooking_overbook';
    const OVERBOOK_FOR   = 'sibooking_overbook_for';

    public $bookings;
    public $order;
    public $inventoryArray;

    function __construct()
    {
        $this->inventoryArray = new InventoryArray();
        $this->bookings = new BookingsModel();
        $this->order = new Order();
    }

    /**
     * The add / edit booking screen: a posted form is saved (saveNewBooking() / saveEditedBooking())
     * and the list shown again; otherwise the form is printed, blank or with the booking's values.
     *
     * A booking the stock cannot cover is not refused (MVP-03, the owner: staff are informed, never
     * blocked): the form comes back with a warning naming the bookings in the way and an
     * "Overbook" box; saved with it ticked for those same values, the booking is written and
     * reported (overbooked()). Only for someone who may overbook (MVP-13, Includes\OverbookAccess):
     * anyone else gets the warning without the box, and a posted "Overbook" is refused with
     * nothing written.
     */
    function process_actions(){
        $action = $this->current_action();
        if ( 'edit' !== $action && 'new' !== $action ) {
            return;
        }
        $id   = 0;
        $item = self::blankItem();
        if ( 'new' === $action && ! isset( $_POST['product_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only tells a blank form from a save; the save checks its nonce below
            // a link that opened the form with values to start from (the Rental Counter's rental picker): read-only,
            // it fills a form nothing is saved from; prefill() checks each value
            $query = [
                'product_id'     => isset( $_GET['product_id'] ) ? sanitize_text_field( wp_unslash( $_GET['product_id'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                'quantity'       => isset( $_GET['quantity'] ) ? sanitize_text_field( wp_unslash( $_GET['quantity'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                'start_datetime' => isset( $_GET['start_datetime'] ) ? sanitize_text_field( wp_unslash( $_GET['start_datetime'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                'end_datetime'   => isset( $_GET['end_datetime'] ) ? sanitize_text_field( wp_unslash( $_GET['end_datetime'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            ];
            $item  = array_merge( $item, self::prefill( $query ) );
        }
        if ( 'edit' === $action ) {
            // which booking the form shows: the list's Edit link (?id=) or the posted form
            $id = isset( $_REQUEST['id'] ) ? absint( wp_unslash( $_REQUEST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- selects the booking to display; a save is verified below before anything is written
            $item = array_merge( $item, (array) $this->bookings->getBookingById( $id ) );
        }

        // A save: the form's nonce, then the capability, then each field sanitised as it is read
        // (in this function, where the reviewers look for them).
        $posted = null;
        if ( isset( $_POST['product_id'] ) ) {
            check_admin_referer( self::NONCE_ACTION, 'nonce' );
            if ( ! current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::OPERATE ) ) ) {
                wp_die( esc_html__( 'You are not allowed to edit bookings.', 'sales-igniter-rentals-bookings-lite' ), '', [ 'response' => 403 ] );
            }
            $posted = [
                'id'                         => isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0,
                'product_id'                 => absint( wp_unslash( $_POST['product_id'] ) ),
                'quantity'                   => isset( $_POST['quantity'] ) ? absint( wp_unslash( $_POST['quantity'] ) ) : 0,
                'start_datetime'             => isset( $_POST['start_datetime'] ) ? sanitize_text_field( wp_unslash( $_POST['start_datetime'] ) ) : '',
                'start_with_buffer_datetime' => isset( $_POST['start_with_buffer_datetime'] ) ? sanitize_text_field( wp_unslash( $_POST['start_with_buffer_datetime'] ) ) : '',
                'end_datetime'               => isset( $_POST['end_datetime'] ) ? sanitize_text_field( wp_unslash( $_POST['end_datetime'] ) ) : '',
                'end_with_buffer_datetime'   => isset( $_POST['end_with_buffer_datetime'] ) ? sanitize_text_field( wp_unslash( $_POST['end_with_buffer_datetime'] ) ) : '',
                'orderid'                    => isset( $_POST['orderid'] ) ? absint( wp_unslash( $_POST['orderid'] ) ) : 0,
                'notes'                      => isset( $_POST['notes'] ) ? sanitize_text_field( wp_unslash( $_POST['notes'] ) ) : '',
                'overbook'                   => ! empty( $_POST[ self::OVERBOOK_FIELD ] ),
                'overbook_for'               => isset( $_POST[ self::OVERBOOK_FOR ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::OVERBOOK_FOR ] ) ) : '',
            ];
        }
        if ( $posted && $posted['product_id'] ) {
            // the check and the write run under the product's lock, and a kit's parts' (the checkout's locks, in id order),
            // so a booking added by hand and a checkout cannot both take the last unit
            $locks = \Sibooking\Includes\Order::lockProducts( \Sibooking\Model\KitHolds::lockPools( (int) $posted['product_id'] ) );
            try {
            $short   = $this->shortfall( $posted );
            $may     = OverbookAccess::allowed();
            $context = $short ? $this->shortfall_context( $posted ) : [];
            // another plugin may answer for the units instead (`sibooking_shortfall_confirmed`)
            $covered = $short && Overbooking::confirmed( [ $short ], $context );
            if ( $short && ! $covered && ! ( $may && $posted['overbook'] && hash_equals( self::confirm_key( $posted ), $posted['overbook_for'] ) ) ) {
                // not saved yet: the same form, with what is in the way and one confirm; without
                // the capability no confirm, and a posted one is refused (MVP-13)
                $refused = $posted['overbook'] && ! $may ? OverbookAccess::refuse( [ 'errors' => [ $short['text'] ] ] ) : null;
                $this->render_form( $posted['id'], array_merge( $item, $posted, [ 'order_id' => $posted['orderid'] ] ), $short, $may ? self::confirm_key( $posted ) : '', $may ? '' : OverbookAccess::denied(), $refused );
                return;
            }
            if ( $posted['id'] ) {
                $this->saveEditedBooking( $posted );
                $message = __( 'Booking has been updated', 'sales-igniter-rentals-bookings-lite' );
            } else {
                $posted['id'] = (int) $this->saveNewBooking( $posted );
                $message = __( 'New booking has been saved', 'sales-igniter-rentals-bookings-lite' );
            }
            if ( $covered ) {
                $row = $this->bookings->getBookingById( (int) $posted['id'] );
                $context['booking'] = (int) $posted['id'];
                Overbooking::covered( $context['item'], [ (int) ( $row->item_id ?? 0 ) => (int) $posted['id'] ], [ $short ], $context );
            } elseif ( $short ) {
                $this->overbooked( $posted, $short );
                $message .= ' ' . __( '(overbooked on purpose: the stock cannot cover it).', 'sales-igniter-rentals-bookings-lite' );
            }
            } finally {
                \Sibooking\Includes\Order::unlockProducts( $locks );
            }
            echo '<div class="updated"><p>' . esc_html( $message ) . '</p></div>';
            $_REQUEST['action'] = null;
            $_REQUEST['filter_action'] = null;
            (new \Sibooking\Admin\Bookings\Bookings())->show_table();
            return;
        }
        $this->render_form( $id, $item );
    }

    /**
     * A new booking's form filled in from the link that opened it, so another screen can hand over what it had
     * chosen (the Rental Counter's rental picker: the item and the dates that could not go on a sale). Reads
     * product_id, quantity, start_datetime and end_datetime ("Y-m-d", or "Y-m-d H:i" for a rental with times);
     * dates become the window a cart line of those dates holds (Api::rentalWindow()), and the turnover window
     * follows the product's buffers. Only fills the form: nothing is saved until it is sent, with its own checks.
     *
     * @param array $query the query string (unslashed)
     * @return array the form fields to fill
     */
    public static function prefill( array $query ) {
        $out       = [];
        $productId = isset( $query['product_id'] ) && is_scalar( $query['product_id'] ) ? absint( $query['product_id'] ) : 0;
        if ( $productId && wc_get_product( $productId ) ) {
            $out['product_id'] = $productId;
        } else {
            $productId = 0;
        }
        $qty = isset( $query['quantity'] ) && is_scalar( $query['quantity'] ) ? (int) $query['quantity'] : 0; // absint() would turn -3 into 3
        if ( $qty > 0 ) {
            $out['quantity'] = $qty;
        }
        $from = self::prefillMoment( $query['start_datetime'] ?? '' );
        $to   = self::prefillMoment( $query['end_datetime'] ?? '' );
        if ( ! $from || ! $to || $to[0] < $from[0] ) {
            return $out;
        }
        list( $start, $end ) = \Sibooking\Api::rentalWindow( $from[0], $to[0], $from[1], $to[1] );
        if ( strtotime( $end ) <= strtotime( $start ) ) {
            return $out;
        }
        $out['start_datetime'] = strlen( $start ) === 10 ? $start . ' 00:00:00' : $start;
        $out['end_datetime']   = $end;
        $window                = $productId ? (array) \Sibooking\Api::bufferedWindow( $productId, $out['start_datetime'], $end ) : [];
        $out['start_with_buffer_datetime'] = (string) ( $window[0] ?? $out['start_datetime'] );
        $out['end_with_buffer_datetime']   = (string) ( $window[1] ?? $end );
        return $out;
    }

    /** @return array|null [ Y-m-d, HH:mm or '' ] from "Y-m-d" or "Y-m-d H:i[:s]" */
    private static function prefillMoment( $raw ) {
        if ( ! is_scalar( $raw ) ) {
            return null;
        }
        $raw = trim( sanitize_text_field( (string) $raw ) );
        if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2})(?::\d{2})?)?$/', $raw, $m ) ) {
            return null;
        }
        $d = \DateTime::createFromFormat( '!Y-m-d', $m[1] );
        if ( ! $d || $d->format( 'Y-m-d' ) !== $m[1] ) {
            return null;
        }
        return [ $m[1], isset( $m[2] ) ? $m[2] : '' ];
    }

    /**
     * The form's fields with nothing in them. Adding a booking reaches the form with nothing
     * posted, so neither the edit read nor a save assigns the item -- every $item['...'] in the
     * form then warned "array offset on value of type null", and the ones inside a textarea
     * printed the warning into the field.
     */
    private static function blankItem() {
        return [
            'product_id'                 => '',
            'quantity'                   => '',
            'start_datetime'             => '',
            'start_with_buffer_datetime' => '',
            'end_datetime'               => '',
            'end_with_buffer_datetime'   => '',
            'notes'                      => '',
            'order_id'                   => '',
        ];
    }

    /**
     * What the stock lacks for the posted booking, or null when it fits (or cannot be read: an
     * unknown product, dates that do not parse, stock that is not managed). The window is the
     * one the row will hold, turnover included; the booking being edited is left out.
     *
     * @param array $posted the sanitised form (process_actions())
     * @return array|null Overbooking::shortfall()
     */
    private function shortfall( array $posted ) {
        $product = wc_get_product( (int) $posted['product_id'] );
        $needed  = max( 1, (int) $posted['quantity'] );
        $start   = $posted['start_with_buffer_datetime'] !== '' ? $posted['start_with_buffer_datetime'] : $posted['start_datetime'];
        $end     = $posted['end_with_buffer_datetime'] !== '' ? $posted['end_with_buffer_datetime'] : $posted['end_datetime'];
        $s       = strtotime( $start );
        $e       = strtotime( $end );
        if ( ! $product || false === $s || false === $e || $e <= $s ) {
            return null;
        }
        $start     = gmdate( 'Y-m-d H:i:s', $s ); // strtotime() read it in PHP's zone, which WordPress keeps at UTC
        $end       = gmdate( 'Y-m-d H:i:s', $e );
        $pool      = \Sibooking\Model\StockPool::id( $product->get_id() );
        $inventory = new \Sibooking\Model\Inventory();
        // a bundle or composite books its parts: it is short when a part is (Model\KitHolds)
        if ( \Sibooking\Model\KitTypes::isContainer( $product ) ) {
            $kits = \Sibooking\Model\KitHolds::freeKits( $product, $start, $end, [], (int) $posted['id'] );
            if ( null !== $kits ) {
                if ( $kits >= $needed ) {
                    return null;
                }
                $useTime = ( new \Sibooking\Includes\AdminOrderDates() )->uses_time( $product->get_id() );
                return Overbooking::shortfall( $pool, $start, $end, $needed, $kits, [], $product->get_name(), $useTime, (int) $posted['id'] );
            }
        }
        $capacity  = (int) $inventory->getMaxQty( $pool );
        if ( $capacity >= \Sibooking\Model\Inventory::UNLIMITED ) {
            return null;
        }
        $rows   = $this->bookings->getReservationsForProduct( $pool, $start, $end, [], (int) $posted['id'] );
        $booked = $rows ? (int) $inventory->getBookedQty( $pool, $start, $end, [], $this->inventoryArray->buildInventoryArrayFromReservations( $rows ) ) : 0;
        $free   = $capacity - $booked;
        if ( $free >= $needed ) {
            return null;
        }
        $useTime = ( new \Sibooking\Includes\AdminOrderDates() )->uses_time( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() );
        return Overbooking::shortfall( $pool, $start, $end, $needed, $free, [], $product->get_name(), $useTime, (int) $posted['id'] );
    }

    /** What the shortfall hooks are told about the posted booking (Overbooking::actions()). */
    private function shortfall_context( array $posted ) {
        $row   = $posted['id'] ? $this->bookings->getBookingById( (int) $posted['id'] ) : null;
        $order = $posted['orderid'] ? wc_get_order( (int) $posted['orderid'] ) : false;
        $item  = $order && ! empty( $row->item_id ) ? $order->get_item( (int) $row->item_id ) : null;
        return [
            'source'  => 'booking',
            'order'   => $order instanceof \WC_Order ? $order : null,
            'item'    => $item instanceof \WC_Order_Item_Product ? $item : null,
            'booking' => (int) $posted['id'],
            'from'    => $posted['start_datetime'],
            'to'      => $posted['end_datetime'],
        ];
    }

    /** What the "Overbook" box confirms: this product, quantity and window, nothing else. */
    private static function confirm_key( array $posted ) {
        return wp_hash( implode( '|', [ (int) $posted['id'], (int) $posted['product_id'], (int) $posted['quantity'], $posted['start_datetime'], $posted['start_with_buffer_datetime'], $posted['end_datetime'], $posted['end_with_buffer_datetime'] ] ), 'nonce' );
    }

    /**
     * A booking saved over the stock on purpose is reported like one from the order screen: on its
     * order (Overbooking::record(): the double-booking record, a private note naming who, an
     * admin alert), or, with no order, an admin alert and a log line.
     *
     * @param array $posted with the saved booking's id
     * @param array $short  Overbooking::shortfall()
     */
    private function overbooked( array $posted, array $short ) {
        $order = $posted['orderid'] ? wc_get_order( (int) $posted['orderid'] ) : false;
        $row   = $posted['id'] ? $this->bookings->getBookingById( (int) $posted['id'] ) : null;
        if ( $order ) {
            Overbooking::record( $order, Overbooking::OVERRIDE, [ $short ], get_current_user_id(), (int) ( $row->item_id ?? 0 ) );
            return;
        }
        $user = wp_get_current_user();
        \Sibooking\Model\AdminAlerts::raise( 'booking-' . Overbooking::OVERRIDE, sprintf(
            /* translators: 1: booking id, 2: user, 3: what is over the stock, e.g. "Kayak: 2 needed, 1 free. Booked (turnover included): Fri 20 Nov → Sun 22 Nov." */
            __( 'Booking #%1$d was added over the stock on purpose by %2$s (Rentals > Bookings). %3$s', 'sales-igniter-rentals-bookings-lite' ),
            (int) $posted['id'],
            $user->exists() ? $user->display_name : __( 'the system', 'sales-igniter-rentals-bookings-lite' ),
            $short['text']
        ) );
        \Sibooking\Model\Log::warning( 'Staff saved a booking over the stock on purpose', [ 'booking' => (int) $posted['id'], 'user' => get_current_user_id(), 'what' => $short['text'] ] );
    }

    /** A booking added by hand: a row with no order. */
    private function saveNewBooking( array $posted ) {
        return $this->bookings->insert( [
            'quantity'                   => $posted['quantity'],
            'start_datetime'             => $posted['start_datetime'],
            'start_with_buffer_datetime' => $posted['start_with_buffer_datetime'],
            'end_datetime'               => $posted['end_datetime'],
            'end_with_buffer_datetime'   => $posted['end_with_buffer_datetime'],
            'product_id'                 => $posted['product_id'],
            'notes'                      => $posted['notes'],
        ] );
    }

    /**
     * An edited booking: updating the row is the whole edit (availability is built from the
     * bookings table), and the booking's own order line takes the new dates. Until 1.0.26 every
     * line of the product took them, other variations and other rentals of it in the same order
     * included (review item 11; messy-functions.md, "Bugs found").
     */
    private function saveEditedBooking( array $posted ) {
        $before = $this->bookings->getBookingById( $posted['id'] );
        $this->bookings->update( $posted['id'], [
            'quantity'                   => $posted['quantity'],
            'start_datetime'             => $posted['start_datetime'],
            'start_with_buffer_datetime' => $posted['start_with_buffer_datetime'],
            'end_datetime'               => $posted['end_datetime'],
            'end_with_buffer_datetime'   => $posted['end_with_buffer_datetime'],
            'product_id'                 => $posted['product_id'],
            'order_id'                   => $posted['orderid'],
            'notes'                      => $posted['notes'],
        ] );
        if ( ! $posted['orderid'] ) {
            return;
        }
        $order = wc_get_order( $posted['orderid'] );
        $line  = $order ? self::lineOfBooking( $order, $before, (int) $posted['product_id'] ) : null;
        if ( $line ) {
            $this->order->update_order_item_dates( $line, $posted['start_datetime'], $posted['end_datetime'] );
        }
    }

    /**
     * The order line a booking row stands for: the line it was written for (item_id), when that
     * line is still in the order and is the edited product; for a row written before rows
     * carried their line (item_id 0 / NULL), the order's one line of the product, or, with several,
     * the one whose dates are the row's dates. null when no line is clearly the booking's: then
     * no line changes (better than changing the wrong one).
     *
     * @param \WC_Order    $order
     * @param object|null  $row        the booking row as it was before the edit
     * @param int          $productId  the product the booking is (now) for
     * @return \WC_Order_Item_Product|null
     */
    public static function lineOfBooking( $order, $row, $productId ) {
        $matches = static function ( $item ) use ( $productId ) {
            return $item instanceof \WC_Order_Item_Product
                && ( (int) $item->get_product_id() === $productId || (int) $item->get_variation_id() === $productId );
        };
        $itemId = $row ? (int) ( $row->item_id ?? 0 ) : 0;
        if ( $itemId > 0 ) {
            $item = $order->get_item( $itemId );
            return $item && $matches( $item ) ? $item : null;
        }
        $lines = array_values( array_filter( $order->get_items(), $matches ) );
        if ( count( $lines ) === 1 ) {
            return $lines[0];
        }
        if ( ! $row ) {
            return null;
        }
        // the row stores the line's start as given (to the minute) and its end day (a date-only
        // rental runs to 23:59 of its last day), so compare those
        $at   = static function ( $value, $format ) {
            $t = strtotime( (string) $value );
            return false === $t ? '' : gmdate( $format, $t );
        };
        $same = array_values( array_filter( $lines, static function ( $item ) use ( $row, $at ) {
            return '' !== $at( $row->start_datetime ?? '', 'Y-m-d H:i' )
                && $at( $item->get_meta( 'sibooking-from' ), 'Y-m-d H:i' ) === $at( $row->start_datetime ?? '', 'Y-m-d H:i' )
                && $at( $item->get_meta( 'sibooking-to' ), 'Y-m-d' ) === $at( $row->end_datetime ?? '', 'Y-m-d' );
        } ) );
        return count( $same ) === 1 ? $same[0] : null;
    }

    /**
     * The add / edit form, its fields in the 'booking' meta box (booking_form_meta_box_handler()).
     *
     * @param array|null     $short   what the stock lacks for the posted values (shortfall()): a warning and the "Overbook" box
     * @param string         $confirm confirm_key() of those values
     * @param string         $denied  OverbookAccess::denied() for someone who may not overbook: shown in place of the box (MVP-13)
     * @param \WP_Error|null $refused an "Overbook" posted without the capability
     */
    private function render_form( $id, array $item, $short = null, $confirm = '', $denied = '', $refused = null ) {
        add_meta_box('booking_form_meta_box', 'Booking', [$this,'booking_form_meta_box_handler'], 'booking', 'normal', 'default');
        ?>
            <div class="wrap">
                <div class="icon32 icon32-posts-post" id="icon-edit"><br></div>
                <h2><?php esc_html_e('Booking', 'sales-igniter-rentals-bookings-lite')?></h2>

                <form id="form" method="POST">
                    <input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) )?>"/>
                    <input type="hidden" name="id" value="<?php echo (int) $id ?>"/>
                    <?php if ( $refused instanceof \WP_Error ) : ?>
                    <div class="notice notice-error inline sib-be-refused"><p><?php echo esc_html( __( 'Not saved:', 'sales-igniter-rentals-bookings-lite' ) . ' ' . $refused->get_error_message() ); ?></p></div>
                    <?php endif; ?>
                    <?php if ( $short ) : ?>
                    <div class="notice notice-warning inline sib-be-overbook" role="alert"<?php echo '' !== $denied ? ' data-denied="1"' : ''; ?>>
                        <p><strong class="sib-be-over-title"><?php esc_html_e( 'Not available: saving this will overbook.', 'sales-igniter-rentals-bookings-lite' ); ?></strong> <?php esc_html_e( 'Nothing was saved yet.', 'sales-igniter-rentals-bookings-lite' ); ?></p>
                        <ul class="sib-be-over-list"><li><?php echo esc_html( $short['text'] ); ?></li></ul>
                        <?php
                        // what another plugin offers instead of overbooking: for staff who may not overbook too
                        $sibActions = Overbooking::actions( [ $short ], $this->shortfall_context( $item ) );
                        if ( $sibActions ) :
                            ?>
                        <p class="sib-be-actions">
                            <?php foreach ( $sibActions as $sibAction ) : ?>
                            <button type="button" class="button sib-be-shortfall-action" data-action="<?php echo esc_attr( $sibAction['id'] ); ?>" data-shortfall="<?php echo esc_attr( (string) wp_json_encode( $sibAction['data'] ) ); ?>"><?php echo esc_html( $sibAction['label'] ); ?></button>
                            <?php endforeach; ?>
                        </p>
                        <?php endif; ?>
                        <?php if ( '' !== $denied ) : ?>
                        <p class="sib-be-denied"><strong><?php echo esc_html( $denied ); ?></strong></p>
                        <?php else : ?>
                        <p><?php esc_html_e( 'Change the dates or the quantity, or save the booking anyway: it is then overbooked on purpose, and reported with the double bookings.', 'sales-igniter-rentals-bookings-lite' ); ?></p>
                        <p><label><input type="checkbox" name="<?php echo esc_attr( self::OVERBOOK_FIELD ); ?>" value="1"> <?php esc_html_e( 'Overbook: save anyway', 'sales-igniter-rentals-bookings-lite' ); ?></label>
                        <input type="hidden" name="<?php echo esc_attr( self::OVERBOOK_FOR ); ?>" value="<?php echo esc_attr( $confirm ); ?>"></p>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <div class="metabox-holder" id="poststuff">
                        <div id="post-body">
                            <div id="post-body-content">
                                <?php do_meta_boxes('booking', 'normal', $item); ?>
                                <a class="button sib-btn sib-quiet" href="<?php echo esc_url( admin_url( 'admin.php?page=sibooking-bookings' ) ); ?>">‹ <?php esc_html_e( 'Back to list', 'sales-igniter-rentals-bookings-lite' ); ?></a>
                                <input type="submit" value="<?php esc_attr_e('Save', 'sales-igniter-rentals-bookings-lite')?>" id="submit" class="button-primary" name="submit">
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        <?php
    }

    function booking_form_meta_box_handler($item) {
        ?>

        <table cellspacing="2" cellpadding="5" style="width: 100%;" class="form-table">
            <tbody>

            <?php if('new' === $this->current_action()): ?>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="product_id"><?php esc_html_e('Product', 'sales-igniter-rentals-bookings-lite')?></label>
                </th>
                <td>
                    <select class="wc-product-search" style="width: 50%;" name="product_id" data-placeholder="<?php esc_attr_e( 'Search for a product&hellip;', 'sales-igniter-rentals-bookings-lite' ); ?>" data-action="woocommerce_json_search_products_and_variations" data-minimum_input_length="2" required>
                        <?php
                        if(!empty($item['product_id'])){
                            $product = wc_get_product($item['product_id']);
                            $product_label = $product ? wp_strip_all_tags( $product->get_formatted_name() ) : \Sibooking\Admin\Ui\Format::productName( $item['product_id'], (int) ( $item['order_id'] ?? 0 ), (int) ( $item['item_id'] ?? 0 ) );
                            echo '<option value="' . esc_attr( $item['product_id'] ) . '"' . selected( true, true, false ) . '>' . esc_html( $product_label ) . '</option>';
                        }
                        ?>
                    </select>
                </td>
            </tr>
        <?php endif; ?>
        <?php if('edit' === $this->current_action()): ?>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="product_id"><?php esc_html_e('Product', 'sales-igniter-rentals-bookings-lite')?></label>
                </th>
                <td>
                        <?php
                        if(!empty($item['product_id'])){
                            $product = wc_get_product($item['product_id']);
                            echo esc_html( \Sibooking\Admin\Ui\Format::productName( $item['product_id'], (int) ( $item['order_id'] ?? 0 ), (int) ( $item['item_id'] ?? 0 ) ) );
                        }
                        // another product for the same dates (MVP-08): the order screen's swap dialog, on this line
                        $sibSwapOrder = ! empty( $item['order_id'] ) && ! empty( $item['item_id'] ) && \Sibooking\Includes\AdminOrderSwap::can() ? wc_get_order( (int) $item['order_id'] ) : null;
                        $sibSwapLine  = $sibSwapOrder ? $sibSwapOrder->get_item( (int) $item['item_id'] ) : null;
                        if ( $sibSwapLine instanceof \WC_Order_Item_Product && true === \Sibooking\Model\ItemSwap::swappable( $sibSwapOrder, $sibSwapLine ) ) {
                            echo ' <a class="button button-small sib-be-swap" href="' . esc_url( \Sibooking\Includes\AdminOrderSwap::url( $sibSwapOrder, $sibSwapLine->get_id() ) ) . '">' . esc_html__( 'Swap item', 'sales-igniter-rentals-bookings-lite' ) . '</a>';
                            echo '<p class="description">' . esc_html__( 'Opens the order, to move this booking to another item for the same dates.', 'sales-igniter-rentals-bookings-lite' ) . '</p>';
                        }
                        ?>
                    <input type="hidden" value="<?php echo (int) $item['product_id'] ?>" name="product_id"/>
                </td>
            </tr>
        <?php endif; ?>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="quantity"><?php esc_html_e('Quantity', 'sales-igniter-rentals-bookings-lite')?></label>
                </th>
                <td>
                    <input id="quantity" name="quantity" value="<?php echo esc_attr($item['quantity'])?>">
                </td>
            </tr>
        <?php
        // the party booked on the order line (read-only here: guests are edited on the order)
        $sibParty = \Sibooking\Model\Guests::forItemId( $item['item_id'] ?? 0 );
        if ( $sibParty && ! \Sibooking\Model\Guests::isEmpty( $sibParty ) ) : ?>
            <tr class="form-field sib-be-guests">
                <th valign="top" scope="row"><?php esc_html_e( 'Guests', 'sales-igniter-rentals-bookings-lite' ); ?></th>
                <td>
                    <?php echo esc_html( \Sibooking\Model\Guests::summary( $sibParty ) ); ?>
                    <p class="description"><?php esc_html_e( 'From the order line. Change the party on the order, where the price follows it.', 'sales-igniter-rentals-bookings-lite' ); ?></p>
                </td>
            </tr>
        <?php endif; ?>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="start_datetime"><?php esc_html_e('Start Date', 'sales-igniter-rentals-bookings-lite')?></label> <?php echo wp_kses( wc_help_tip( __( 'Start Date as chosen by customer', 'sales-igniter-rentals-bookings-lite' ) ), self::help_tip_html() ); ?>
                </th>
                <td>
                    <input id="start_datetime" name="start_datetime" type="text" class="sib-be-date" autocomplete="off" value="<?php echo esc_attr($item['start_datetime'])?>"
                           size="50" required  />

                </td>
            </tr>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="start_with_buffer_datetime"><?php esc_html_e('Start Date With Turnover', 'sales-igniter-rentals-bookings-lite')?></label> <?php echo wp_kses( wc_help_tip( __( 'Start Date with turnover - start date actually reserved', 'sales-igniter-rentals-bookings-lite' ) ), self::help_tip_html() ); ?>
                </th>
                <td>
                    <input id="start_with_buffer_datetime" name="start_with_buffer_datetime" type="text" class="sib-be-date" autocomplete="off" value="<?php echo esc_attr($item['start_with_buffer_datetime'])?>"
                           size="50" required   />
                </td>
            </tr>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="end_datetime"><?php esc_html_e('End Date', 'sales-igniter-rentals-bookings-lite')?></label> <?php echo wp_kses( wc_help_tip( __( 'End Date as chosen by customer', 'sales-igniter-rentals-bookings-lite' ) ), self::help_tip_html() ); ?>
                </th>
                <td>
                    <input id="end_datetime" name="end_datetime" type="text" class="sib-be-date" autocomplete="off" value="<?php echo esc_attr($item['end_datetime'])?>"
                           size="50" required   />
                </td>
            </tr>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="end_with_buffer_datetime"><?php esc_html_e('End Date With Turnover', 'sales-igniter-rentals-bookings-lite')?></label> <?php echo wp_kses( wc_help_tip( __( 'End Date with turnover - end date actually reserved', 'sales-igniter-rentals-bookings-lite' ) ), self::help_tip_html() ); ?>
                </th>
                <td>
                    <input id="end_with_buffer_datetime" name="end_with_buffer_datetime" type="text" class="sib-be-date" autocomplete="off" value="<?php echo esc_attr($item['end_with_buffer_datetime'])?>"
                           size="50" required   />
                </td>
            </tr>

            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="notes"><?php esc_html_e('Notes', 'sales-igniter-rentals-bookings-lite')?></label>
                </th>
                <td>
                    <textarea id="notes" name="notes"><?php echo esc_attr($item['notes'])?></textarea>
                </td>
            </tr>
            <?php if('edit' === $this->current_action() && !empty($item['order_id'])): ?>
            <tr class="form-field">
                <th valign="top" scope="row">
                    <label for="orderid"><?php esc_html_e('Order ID', 'sales-igniter-rentals-bookings-lite')?></label>
                </th>
                <td>
                    <?php echo esc_attr($item['order_id'])?>
                    <input type="hidden" name="orderid" value="<?php echo esc_attr($item['order_id'])?>"/>
                </td>
            </tr>
            <?php endif; ?>
            </tbody>
        </table>
        <?php
    }

    /** wc_help_tip()'s markup: a focusable span whose tooltip text is in data-tip. */
    private static function help_tip_html() {
        return [ 'span' => [ 'class' => true, 'tabindex' => true, 'aria-label' => true, 'data-tip' => true ] ];
    }

    /**
     * Gets the current action selected from the bulk actions dropdown.
     *
     * @since 3.1.0
     *
     * @return string|false The action name. False if no action was selected.
     */
    public function current_action() {
        // Read-only: which list action the request names (sanitised); each action checks its own nonce.
        if ( isset( $_REQUEST['filter_action'] ) && ! empty( $_REQUEST['filter_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
            return false;
        }

        if ( isset( $_REQUEST['action'] ) && -1 != $_REQUEST['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
            return sanitize_key( wp_unslash( $_REQUEST['action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
        }

        return false;
    }
}
