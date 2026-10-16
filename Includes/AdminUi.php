<?php

namespace Sibooking\Includes;

/**
 * "Modern UI / Classic UI" switch for the plugin's admin screens.
 *
 * A per-user preference (user meta sibooking_admin_ui = modern | classic, default
 * modern). Modern loads the design system (Includes\LoadAssets) and the panel shells;
 * Classic loads none of it, so the screens fall back to WordPress's own styling —
 * Admin\Ui\ListShell renders a plain list table and the other screens get a small
 * classic stylesheet that keeps their layout readable.
 *
 * The switch is a Ctrl+K command ("Rentals: use the classic look" / "... modern look"), a GET
 * to admin-post.php that returns to the page it was used on. The admin bar no longer carries it
 * (1.0.18); a stored choice keeps working.
 */
class AdminUi {

    const META    = 'sibooking_admin_ui';
    const ACTION  = 'sibooking_set_admin_ui';
    const MODERN  = 'modern';
    const CLASSIC = 'classic';

    public function init() {
        add_action( 'admin_post_' . self::ACTION, [ $this, 'save' ] );
        add_filter( 'sibooking_nav_commands', [ $this, 'commands' ] );
    }

    /** The current user's choice; modern unless they switched. Filterable site-wide. */
    public static function mode() {
        $mode = get_user_meta( get_current_user_id(), self::META, true );
        $mode = $mode === self::CLASSIC ? self::CLASSIC : self::MODERN;
        /**
         * The admin screens' look for the current user (their own choice, modern by default).
         *
         * @since 1.0.2
         *
         * @param string $mode modern | classic
         */
        return apply_filters( 'sibooking_admin_ui_mode', $mode );
    }

    public static function is_modern() {
        return self::mode() === self::MODERN;
    }

    /** URL that switches the current user to $mode and returns to $redirect. */
    public static function switch_url( $mode, $redirect = '' ) {
        if ( $redirect === '' ) {
            $redirect = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : admin_url();
        }
        return wp_nonce_url(
            add_query_arg( [ 'action' => self::ACTION, 'ui' => $mode, 'redirect_to' => rawurlencode( $redirect ) ], admin_url( 'admin-post.php' ) ),
            self::ACTION
        );
    }

    public function save() {
        check_admin_referer( self::ACTION );
        if ( ! is_user_logged_in() ) {
            wp_die( esc_html__( 'Please log in first', 'sales-igniter-rentals-bookings-lite' ) );
        }
        $mode = isset( $_GET['ui'] ) && $_GET['ui'] === self::CLASSIC ? self::CLASSIC : self::MODERN;
        update_user_meta( get_current_user_id(), self::META, $mode );
        $redirect = isset( $_GET['redirect_to'] ) ? rawurldecode( sanitize_text_field( wp_unslash( $_GET['redirect_to'] ) ) ) : admin_url();
        wp_safe_redirect( wp_validate_redirect( $redirect, admin_url() ) );
        exit;
    }

    /**
     * `sibooking_nav_commands`: a Ctrl+K command that switches the current user to the other look
     * (the admin bar no longer carries the switch).
     */
    public function commands( $commands ) {
        $commands = (array) $commands;
        if ( ! is_user_logged_in() ) {
            return $commands;
        }
        $classic    = self::mode() === self::CLASSIC;
        $commands[] = [
            'name'   => 'sibooking-ui/' . ( $classic ? self::MODERN : self::CLASSIC ),
            'label'  => $classic ? __( 'Rentals: use the modern look', 'sales-igniter-rentals-bookings-lite' ) : __( 'Rentals: use the classic look', 'sales-igniter-rentals-bookings-lite' ),
            'url'    => wp_specialchars_decode( self::switch_url( $classic ? self::MODERN : self::CLASSIC ) ), // (wp_nonce_url() escapes the &)
            'search' => __( 'Classic Modern admin screens look', 'sales-igniter-rentals-bookings-lite' ),
        ];
        return $commands;
    }
}
