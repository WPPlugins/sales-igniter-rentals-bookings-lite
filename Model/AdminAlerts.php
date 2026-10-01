<?php

namespace Sibooking\Model;

/**
 * Problems the shop owner has to hear about, raised from anywhere (a checkout, a
 * cron run, the boot) and shown as a notice on every admin screen to the people who
 * manage the shop until one of them dismisses it.
 *
 * "Fail loudly to admins, gently to customers" (the review's pattern 3): a booking
 * row that did not save, or a feature whose init() threw, used to vanish without a
 * trace. The customer sees nothing of this; the admin sees one line per kind of
 * problem, with how often and when it last happened, and where the details are
 * (WooCommerce > Status > Logs, source "sibooking").
 *
 * Stored in one non-autoloaded option, keyed by the kind of problem, so a burst of
 * the same failure is one notice with a count rather than a hundred notices.
 */
class AdminAlerts {

    const OPTION = 'sibooking_admin_alerts';
    const ACTION = 'sibooking_dismiss_alert';
    const MAX    = 20;

    public function init() {
        add_action( 'admin_notices', [ $this, 'render' ] );
        add_action( 'admin_post_' . self::ACTION, [ $this, 'dismiss' ] );
    }

    /**
     * Raise (or count again) an alert.
     *
     * @param string $key     the kind of problem, e.g. 'booking-write'
     * @param string $message plain text, already translated
     */
    public static function raise( $key, $message ) {
        $alerts = self::all();
        $key    = sanitize_key( $key );
        $now    = time();
        if ( isset( $alerts[ $key ] ) ) {
            $alerts[ $key ]['count']++;
            $alerts[ $key ]['last']    = $now;
            $alerts[ $key ]['message'] = (string) $message;
        } else {
            $alerts[ $key ] = [ 'message' => (string) $message, 'count' => 1, 'first' => $now, 'last' => $now ];
        }
        if ( count( $alerts ) > self::MAX ) {
            uasort( $alerts, static function ( $a, $b ) {
                return $b['last'] <=> $a['last'];
            } );
            $alerts = array_slice( $alerts, 0, self::MAX, true );
        }
        update_option( self::OPTION, $alerts, false );
    }

    /** @return array<string, array{message: string, count: int, first: int, last: int}> */
    public static function all() {
        $alerts = get_option( self::OPTION, [] );
        return is_array( $alerts ) ? $alerts : [];
    }

    public static function clear( $key ) {
        $alerts = self::all();
        unset( $alerts[ sanitize_key( $key ) ] );
        update_option( self::OPTION, $alerts, false );
    }

    public function render() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }
        foreach ( self::all() as $key => $alert ) {
            $url = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION . '&alert=' . rawurlencode( $key ) ), self::ACTION );
            echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Rentals:', 'sales-igniter-rentals-bookings-lite' ) . '</strong> ' . esc_html( $alert['message'] ) . ' ';
            /* translators: 1: how many times it happened, 2: date and time of the last occurrence */
            echo esc_html( sprintf( _n( '(%1$d time, last %2$s.)', '(%1$d times, last %2$s.)', (int) $alert['count'], 'sales-igniter-rentals-bookings-lite' ), (int) $alert['count'], wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $alert['last'] ) ) );
            echo ' <a href="' . esc_url( admin_url( 'admin.php?page=wc-status&tab=logs&source=sibooking' ) ) . '">' . esc_html__( 'See the log', 'sales-igniter-rentals-bookings-lite' ) . '</a> &middot; ';
            echo '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Dismiss', 'sales-igniter-rentals-bookings-lite' ) . '</a></p></div>';
        }
    }

    public function dismiss() {
        check_admin_referer( self::ACTION );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'sales-igniter-rentals-bookings-lite' ), 403 );
        }
        $key = isset( $_GET['alert'] ) ? sanitize_key( wp_unslash( $_GET['alert'] ) ) : '';
        self::clear( $key );
        wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
        exit;
    }
}
