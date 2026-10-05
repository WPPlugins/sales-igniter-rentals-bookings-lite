<?php

namespace Sibooking\Includes;

use Sibooking\Model\Pricing\Unified;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The notice while the store runs the legacy pricing code ("Use legacy pricing (deprecated)",
 * Settings > Advanced, `Model\Pricing\Unified::LEGACY_OPTION`). Unified pricing is the default; the
 * legacy code is kept so a price a customer questions can be checked against what it used to be.
 *
 * Shown to the people who manage the shop on the plugin's own screens, the dashboard and the
 * plugins list; one line, not dismissible (it goes when the setting is turned off).
 */
class LegacyPricing {

    const SETTINGS_URL = 'admin.php?page=sibooking-settings&sib_tab=advanced';

    public function init() {
        add_action( 'admin_notices', [ $this, 'notice' ] );
    }

    public function notice() {
        if ( ! Unified::legacy() || ! current_user_can( 'manage_woocommerce' ) || ! self::screen() ) {
            return;
        }
        echo '<div class="notice notice-warning sib-legacy-pricing"><p>' . wp_kses(
            sprintf(
                /* translators: %s: link to the setting */
                __( 'Rentals are priced with the legacy pricing code (deprecated). Turn off %s to use unified pricing.', 'sales-igniter-rentals-bookings-lite' ),
                '<a href="' . esc_url( admin_url( self::SETTINGS_URL ) ) . '">' . esc_html__( 'Use legacy pricing', 'sales-igniter-rentals-bookings-lite' ) . '</a>'
            ),
            [ 'a' => [ 'href' => [] ] ]
        ) . '</p></div>';
    }

    /** The plugin's screens, the dashboard and the plugins list. */
    private static function screen() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen ) {
            return false;
        }
        if ( in_array( $screen->id, [ 'dashboard', 'plugins' ], true ) ) {
            return true;
        }
        return ( new LoadAssets() )->is_sibooking_screen();
    }
}
