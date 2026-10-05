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
 * The switch lives in the admin bar on our screens (and is a GET to admin-post.php,
 * so it works from any page without JavaScript).
 */
class AdminUi {

    const META    = 'sibooking_admin_ui';
    const ACTION  = 'sibooking_set_admin_ui';
    const MODERN  = 'modern';
    const CLASSIC = 'classic';

    public function init() {
        add_action( 'admin_post_' . self::ACTION, [ $this, 'save' ] );
        add_action( 'admin_bar_menu', [ $this, 'admin_bar' ], 90 );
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

    /** "UI: Modern ▾" in the admin bar, only on the plugin's screens. */
    public function admin_bar( $bar ) {
        if ( ! is_admin() || ! ( new LoadAssets() )->is_sibooking_screen() ) {
            return;
        }
        $mode = self::mode();
        $bar->add_node( [
            'id'    => 'sibooking-ui',
            'title' => '<span class="ab-icon dashicons dashicons-layout" style="margin-top:2px"></span>' . esc_html( sprintf( /* translators: %s: Modern or Classic */ __( 'UI: %s', 'sales-igniter-rentals-bookings-lite' ), $mode === self::MODERN ? __( 'Modern', 'sales-igniter-rentals-bookings-lite' ) : __( 'Classic', 'sales-igniter-rentals-bookings-lite' ) ) ),
            'href'  => '#',
            'meta'  => [ 'title' => __( 'Switch between the modern and classic admin screens', 'sales-igniter-rentals-bookings-lite' ) ],
        ] );
        $bar->add_node( [
            'parent' => 'sibooking-ui',
            'id'     => 'sibooking-ui-modern',
            'title'  => ( $mode === self::MODERN ? '✓ ' : '' ) . __( 'Modern UI', 'sales-igniter-rentals-bookings-lite' ),
            'href'   => self::switch_url( self::MODERN ),
        ] );
        $bar->add_node( [
            'parent' => 'sibooking-ui',
            'id'     => 'sibooking-ui-classic',
            'title'  => ( $mode === self::CLASSIC ? '✓ ' : '' ) . __( 'Classic UI', 'sales-igniter-rentals-bookings-lite' ),
            'href'   => self::switch_url( self::CLASSIC ),
        ] );
    }
}
