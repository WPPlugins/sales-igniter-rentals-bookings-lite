<?php

namespace Sibooking\Includes;

use Sibooking\Api;

/**
 * Switching a product between Days and Nights with bookings already sold (hotel mode,
 * proposal §2.5). A sold row keeps the rule it was sold under (bookings.nightly), so a
 * switch changes nothing by itself; this offers the one-way moves, never silently:
 *
 * - Days -> Nights: "Free the check-out day on N future bookings" rewrites those rows as
 *   stays (check-out 00:00, cleaning in whole days, nightly = 1, the line meta too). It
 *   can only FREE time -- the start is never moved earlier, the end never later -- so it
 *   cannot create a double booking.
 * - Nights -> Days: turning sold stays back into day rentals books their check-out days
 *   again, which can double-book a turnover day. The tool lists those days first and
 *   refuses while there are any, unless the admin ticks "I will move these myself".
 *
 * Only bookings that start today or later are touched; a stay in progress, and anything in
 * the past, keeps what it was.
 */
class StaysSwitch {

    const NONCE = 'sibooking_stay_switch';

    public function init() {
        add_action( 'admin_notices', [ $this, 'notice' ] );
        add_action( 'admin_post_sibooking_stay_free_checkout', [ $this, 'handle_free_checkout' ] );
        add_action( 'admin_post_sibooking_stay_back_to_days', [ $this, 'handle_back_to_days' ] );
    }

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . 'sibooking_bookings';
    }

    /**
     * Live bookings of a product that start today or later, sold under a rule.
     *
     * @return object[]
     */
    public static function futureRows( $productId, $nightly ) {
        global $wpdb;
        if ( ! Api::columnExists( self::table(), 'nightly' ) ) {
            return [];
        }
        // Own table ({prefix}sibooking_bookings), which no WordPress API reads; prepared, and not cached because availability changes with every order.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- an admin tool, never cached
        return (array) \Sibooking\Model\DbRead::checked( 'StaysSwitch::futureRows', $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM %i WHERE product_id = %d AND is_booked = 1 AND delete_status = 0 AND nightly = %d AND start_datetime >= %s ORDER BY start_datetime',
            self::table(),
            (int) $productId,
            $nightly ? 1 : 0,
            Api::todayString() . ' 00:00:00'
        ) ) );
    }

    /**
     * Days -> Nights: free the check-out day of every future booking sold as days.
     *
     * @return int rows rewritten
     */
    public static function freeCheckoutDays( $productId ) {
        $done = 0;
        foreach ( self::futureRows( $productId, false ) as $row ) {
            list( $start, $end ) = Api::bufferedWindow( (int) $productId, (string) $row->start_datetime, (string) $row->end_datetime, [ 'nightly' => true ] );
            // only ever free time
            $start = max( (string) $row->start_with_buffer_datetime, $start );
            $end   = min( (string) $row->end_with_buffer_datetime, $end );
            if ( Api::updateBooking( (int) $row->booking_id, [ 'start_with_buffer_datetime' => $start, 'end_with_buffer_datetime' => $end, 'nightly' => 1 ] ) ) {
                if ( ! empty( $row->item_id ) && function_exists( 'wc_update_order_item_meta' ) ) {
                    wc_update_order_item_meta( (int) $row->item_id, '_sibooking_nightly', 1 );
                }
                $done++;
            }
        }
        return $done;
    }

    /**
     * Nights -> Days, dry run: the days that would hold more units than the product has
     * once the future stays book their check-out days (and day-rule buffers) again.
     *
     * @return array[] [ [ 'date' => Y-m-d, 'booked' => int, 'capacity' => int ], ... ]
     */
    public static function backToDaysConflicts( $productId ) {
        $capacity = Api::capacity( (int) $productId );
        $stays    = self::futureRows( $productId, true );
        if ( ! $stays || $capacity >= \Sibooking\Model\Inventory::UNLIMITED ) {
            return [];
        }
        $extended = []; // day => units the extended stays add on top of what is booked today
        $windows  = [];
        foreach ( $stays as $row ) {
            list( , $end ) = Api::bufferedWindow( (int) $productId, (string) $row->start_datetime, (string) $row->end_datetime, [ 'nightly' => false ] );
            $windows[] = [ (string) $row->end_with_buffer_datetime, $end, (int) $row->quantity ];
        }
        $out = [];
        foreach ( $windows as $w ) {
            list( $from, $to, $qty ) = $w;
            if ( $to <= $from ) {
                continue;
            }
            for ( $d = substr( $from, 0, 10 ); $d <= substr( $to, 0, 10 ) && count( $extended ) < 800; $d = gmdate( 'Y-m-d', strtotime( $d . ' +1 day' ) ) ) {
                $extended[ $d ] = ( $extended[ $d ] ?? 0 ) + $qty;
            }
        }
        ksort( $extended );
        foreach ( $extended as $day => $added ) {
            // what is already held that day, the stays themselves included (they are not moved yet)
            $free   = Api::available( (int) $productId, $day . ' 00:00:00', $day . ' 23:59:00' );
            $booked = $capacity - $free;
            if ( $booked + $added > $capacity ) {
                $out[] = [ 'date' => $day, 'booked' => $booked + $added, 'capacity' => $capacity ];
            }
        }
        return $out;
    }

    /**
     * Nights -> Days: turn the future stays back into day rentals.
     *
     * @param bool $force run even though backToDaysConflicts() lists days (the admin moves them)
     * @return int|array rows rewritten, or the conflicts when refused
     */
    public static function backToDays( $productId, $force = false ) {
        $conflicts = self::backToDaysConflicts( $productId );
        if ( $conflicts && ! $force ) {
            return $conflicts;
        }
        $done = 0;
        foreach ( self::futureRows( $productId, true ) as $row ) {
            list( $start, $end ) = Api::bufferedWindow( (int) $productId, (string) $row->start_datetime, (string) $row->end_datetime, [ 'nightly' => false ] );
            if ( Api::updateBooking( (int) $row->booking_id, [ 'start_with_buffer_datetime' => $start, 'end_with_buffer_datetime' => $end, 'nightly' => 0 ] ) ) {
                if ( ! empty( $row->item_id ) && function_exists( 'wc_update_order_item_meta' ) ) {
                    wc_update_order_item_meta( (int) $row->item_id, '_sibooking_nightly', 0 );
                }
                $done++;
            }
        }
        return $done;
    }

    /* ------------------------------------------------------------------ screen */

    /** Where a handler leaves its result for the product screen (per user and product, read once). */
    private static function resultKey( $productId ) {
        return 'sibooking_stay_switch_' . get_current_user_id() . '_' . (int) $productId;
    }

    /** On the product edit screen: what a switch left behind, with the button that moves it. */
    public function notice() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        $post   = get_post();
        if ( ! $screen || 'product' !== $screen->id || ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
            return;
        }
        $pid    = (int) $post->ID;
        $result = get_transient( self::resultKey( $pid ) );
        if ( is_array( $result ) ) {
            delete_transient( self::resultKey( $pid ) );
        }
        if ( isset( $result['done'] ) ) {
            $n = (int) $result['done'];
            /* translators: %d: number of bookings */
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( _n( '%d booking now follows the new "Booked by".', '%d bookings now follow the new "Booked by".', $n, 'sales-igniter-rentals-bookings-lite' ), $n ) ) . '</p></div>';
        }
        $conflictDays = isset( $result['conflicts'] ) ? implode( ', ', array_map( 'sanitize_text_field', (array) $result['conflicts'] ) ) : '';
        $nightly      = Api::nightly( $pid );
        $rows         = self::futureRows( $pid, ! $nightly );
        if ( ! $rows ) {
            return;
        }
        $url = admin_url( 'admin-post.php' );
        echo '<div class="notice notice-warning"><p>';
        if ( $nightly ) {
            /* translators: %d: number of bookings */
            echo esc_html( sprintf( _n( 'This product is now sold by the night, but %d future booking was sold by the day: its last day stays booked.', 'This product is now sold by the night, but %d future bookings were sold by the day: their last days stay booked.', count( $rows ), 'sales-igniter-rentals-bookings-lite' ), count( $rows ) ) );
            echo '</p><form method="post" action="' . esc_url( $url ) . '"><input type="hidden" name="action" value="sibooking_stay_free_checkout"><input type="hidden" name="product_id" value="' . esc_attr( (string) $pid ) . '">';
            wp_nonce_field( self::NONCE );
            echo '<p><button class="button button-primary">' . esc_html__( 'Free the check-out day on these bookings', 'sales-igniter-rentals-bookings-lite' ) . '</button> <span class="description">' . esc_html__( 'Only frees days; it cannot double-book anything.', 'sales-igniter-rentals-bookings-lite' ) . '</span></p></form>';
        } else {
            /* translators: %d: number of bookings */
            echo esc_html( sprintf( _n( 'This product is now sold by the day, but %d future booking was sold as a stay of nights: its check-out day is still free for the next rental.', 'This product is now sold by the day, but %d future bookings were sold as stays of nights: their check-out days are still free for the next rental.', count( $rows ), 'sales-igniter-rentals-bookings-lite' ), count( $rows ) ) );
            if ( '' !== $conflictDays ) {
                echo '</p><p><strong>' . esc_html__( 'Not changed: these days would hold more units than you have.', 'sales-igniter-rentals-bookings-lite' ) . '</strong> ' . esc_html( $conflictDays );
            }
            echo '</p><form method="post" action="' . esc_url( $url ) . '"><input type="hidden" name="action" value="sibooking_stay_back_to_days"><input type="hidden" name="product_id" value="' . esc_attr( (string) $pid ) . '">';
            wp_nonce_field( self::NONCE );
            echo '<p><button class="button">' . esc_html__( 'Book their check-out days again', 'sales-igniter-rentals-bookings-lite' ) . '</button> ';
            echo '<label><input type="checkbox" name="force" value="1"> ' . esc_html__( 'I will move the clashing bookings myself', 'sales-igniter-rentals-bookings-lite' ) . '</label></p></form>';
        }
        echo '</div>';
    }

    /** Back to the product screen, with the result for notice() to show once. */
    private static function back( $productId, array $result ) {
        set_transient( self::resultKey( $productId ), $result, 10 * MINUTE_IN_SECONDS );
        wp_safe_redirect( get_edit_post_link( $productId, 'raw' ) );
        exit;
    }

    public function handle_free_checkout() {
        check_admin_referer( self::NONCE );
        $pid = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
        if ( ! $pid || ! current_user_can( 'edit_post', $pid ) ) {
            wp_die( esc_html__( 'Sorry, you are not allowed to change this product.', 'sales-igniter-rentals-bookings-lite' ), '', [ 'response' => 403 ] );
        }
        self::back( $pid, [ 'done' => self::freeCheckoutDays( $pid ) ] );
    }

    public function handle_back_to_days() {
        check_admin_referer( self::NONCE );
        $pid = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
        if ( ! $pid || ! current_user_can( 'edit_post', $pid ) ) {
            wp_die( esc_html__( 'Sorry, you are not allowed to change this product.', 'sales-igniter-rentals-bookings-lite' ), '', [ 'response' => 403 ] );
        }
        $force  = isset( $_POST['force'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['force'] ) );
        $result = self::backToDays( $pid, $force );
        self::back( $pid, is_array( $result ) ? [ 'conflicts' => array_column( $result, 'date' ) ] : [ 'done' => (int) $result ] );
    }
}
