<?php

namespace Sibooking\Includes;

/**
 * Field-description tooltips for ACF / SCF fields, replacing the bundled "ACF Tooltip"
 * plugin (lib/acf-tooltip, qTip2) that used to be include_once'd from sibooking.php.
 *
 * Behaviour kept: every field with instructions gets a help icon after its label; the
 * instructions show on hover / focus and the inline paragraph is hidden. Two filters
 * narrow it down (they were the old ACF Tooltip plugin's acf/tooltip/class/only and
 * acf/tooltip/class/exclude until the WordPress.org review of September 2026):
 *
 *   sibooking_acf_tooltip_only_class     CSS class -- only fields with it get a tooltip
 *   sibooking_acf_tooltip_exclude_class  CSS class -- fields with it keep inline instructions
 *
 * Our own settings shell (body.sib-settings-page) keeps instructions inline under the
 * label by design, so the tooltip script leaves it alone.
 *
 * Only this plugin's field groups get tooltips (GROUPS, every group shown on this
 * plugin's Rentals > Settings page, and what `sibooking_acf_tooltip_groups` adds), and
 * the assets load only on the product edit screen and this plugin's own screens:
 * another plugin's fields elsewhere keep their inline instructions.
 */
class AcfTooltips {

    /** This plugin's field groups (Model/ACF/*.json). */
    const GROUPS = [ 'group_61d28753aedd5', 'group_61d2ba5188b94', 'group_61e510f9d85b9', 'group_61ea29940a9bf' ];

    public function init() {
        add_action( 'acf/input/admin_enqueue_scripts', [ $this, 'enqueue' ], 11 );
    }

    /** GROUPS, and every field group shown on Rentals > Settings (this plugin's own page). */
    private static function groups() {
        $groups = self::GROUPS;
        if ( function_exists( 'acf_get_field_groups' ) ) {
            foreach ( (array) acf_get_field_groups( [ 'options_page' => 'sibooking-settings' ] ) as $group ) {
                if ( ! empty( $group['key'] ) ) {
                    $groups[] = (string) $group['key'];
                }
            }
        }
        return array_values( array_unique( $groups ) );
    }

    /** The product edit screen, or one of this plugin's own screens. */
    private static function ours() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( $screen && 'product' === $screen->post_type ) {
            return true;
        }
        return ( new LoadAssets() )->is_sibooking_screen();
    }

    public function enqueue() {
        if ( ! self::ours() ) {
            return;
        }
        $version = defined( 'SIBOOKING_VERSION' ) ? SIBOOKING_VERSION : '1.0';
        wp_enqueue_style( 'sibooking-acf-tooltip', SIBOOKING_URL . 'Assets/admin/css/acf-tooltip.css', [ 'dashicons' ], $version );
        wp_enqueue_script( 'sibooking-acf-tooltip', SIBOOKING_URL . 'Assets/admin/js/acf-tooltip.js', [ 'jquery' ], $version, true );
        wp_localize_script( 'sibooking-acf-tooltip', 'sibookingAcfTooltip', [
            /**
             * A CSS class: when set, only the settings fields carrying it get a help tooltip.
             *
             * @since 1.0.8
             *
             * @param string $class default ''
             */
            'only'    => (string) apply_filters( 'sibooking_acf_tooltip_only_class', '' ),
            /**
             * A CSS class whose settings fields never get a help tooltip.
             *
             * @since 1.0.8
             *
             * @param string $class default ''
             */
            'skip'    => (string) apply_filters( 'sibooking_acf_tooltip_exclude_class', '' ),
            'label'   => __( 'Help', 'sales-igniter-rentals-bookings-lite' ),
            /**
             * The ACF field groups whose fields get tooltips: this plugin's, and a plugin
             * built on it adds its own.
             *
             * @since 1.0.9
             *
             * @param string[] $groups field group keys
             */
            'groups'  => array_values( array_filter( (array) apply_filters( 'sibooking_acf_tooltip_groups', self::groups() ), 'is_string' ) ),
        ] );
    }
}
