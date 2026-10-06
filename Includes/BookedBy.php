<?php

namespace Sibooking\Includes;

use Sibooking\Model\Capabilities;
use Sibooking\Model\Config;
use Sibooking\Model\Stay;

/**
 * "Booked by" and "Also charge the return day" on the screens (the owner, 2026-10-05; plan
 * ~/research/hotel-mode-wording/PLAN.md). The rules themselves are Model\Stay (which days a
 * date-only rental holds) and Model\Pricing\ConfigFactory (what the return day costs).
 *
 * - Rentals > Settings > Calendar, "Date-only rentals are booked by" (next to the buffers): a
 *   short help line under each choice and the note; "Check-in from" / "Check-out by" only for
 *   Nights. It replaced "Stay type for date-only products" and the yes/no "Allow rentals to
 *   start on the same day as they are returned" (kept, never shown again; Model\Stay::switchOver()
 *   carried a store that had it on over to the middle choice).
 * - The product's Calendar Rules tab, "Booked by" first: "Store setting (...)" names the store's
 *   choice; the product's check-in / check-out only when it is booked by Nights.
 * - Rentals > Settings > Pricing and the product's Pricing tab: "Also charge the return day",
 *   the product's "Store setting (No)" naming the store's answer.
 * - "Daily rates are priced per" (Settings > Date Formatting) is gone from the page: the word
 *   follows "Booked by". A store that saved Night keeps it (Includes\Price::defaultPeriod()) and
 *   sees one dismissible notice suggesting Nights.
 * - The product's "Price shown per" no longer offers Day and Night; a product saved with one
 *   keeps it, shown as "Day (old setting)".
 *
 * Admin screens only (Model\Services).
 */
class BookedBy {

    /** The store's "Daily rates are priced per" (hidden since 1.0.15, still honoured). */
    const KEY_PERIOD_DEFAULT = 'field_68d3c1a0b0020';

    /** The store's retired yes/no "Allow rentals to start on the same day as they are returned". */
    const KEY_OLD_RETURN_DAY = 'field_68f6a00000014';

    /** The product's "Price shown per". */
    const KEY_PRICE_PERIOD = 'field_68d3c1a0b0011';

    /** "Also charge the return day": the store's Yes / No and the product's override. */
    const KEY_CHARGE_DEFAULT = 'field_68f6a00000032';
    const KEY_CHARGE         = 'field_68f6a00000033';

    /** Set once the night-wording notice was dismissed (or acted on). */
    const NOTICE_OPTION = 'sibooking_night_wording_notice';

    const NONCE = 'sibooking_night_wording';

    const DOMAIN = 'sales-igniter-rentals-bookings-lite';

    public function init() {
        add_filter( 'acf/prepare_field/key=' . Stays::KEY_TYPE, [ $this, 'product_rule_field' ], 20 );
        add_action( 'acf/render_field/key=' . Stays::KEY_TYPE_DEFAULT, [ $this, 'store_rule_help' ] );
        add_action( 'acf/render_field/key=' . Stays::KEY_TYPE, [ $this, 'product_rule_help' ] );
        add_filter( 'acf/load_field/key=' . Stays::KEY_CHECK_IN, [ $this, 'product_times_conditions' ] );
        add_filter( 'acf/load_field/key=' . Stays::KEY_CHECK_OUT, [ $this, 'product_times_conditions' ] );
        add_filter( 'acf/load_field/key=' . self::KEY_CHARGE, [ $this, 'date_only' ] );
        add_filter( 'acf/prepare_field/key=' . self::KEY_CHARGE, [ $this, 'product_charge_field' ] );
        add_filter( 'acf/prepare_field/key=' . self::KEY_PRICE_PERIOD, [ $this, 'old_price_period' ] );
        // gone from the page, kept in the field group so the stored values are still found
        add_filter( 'acf/prepare_field/key=' . self::KEY_OLD_RETURN_DAY, '__return_false' );
        add_filter( 'acf/prepare_field/key=' . self::KEY_PERIOD_DEFAULT, '__return_false' );
        add_action( 'admin_notices', [ $this, 'night_wording_notice' ] );
        add_action( 'admin_post_' . self::NONCE, [ $this, 'handle_notice' ] );
    }

    /* ------------------------------------------------------------- wording */

    /** @return array<string,string> rule => the choice, as the settings offer it */
    public static function choices() {
        return [
            Stay::DAYS      => __( 'Days: returned on the last day, entire return day is booked', 'sales-igniter-rentals-bookings-lite' ),
            Stay::DAYS_FREE => __( 'Days: can go out again on the return day', 'sales-igniter-rentals-bookings-lite' ),
            Stay::NIGHTS    => __( 'Nights: same-day check-out and check-in', 'sales-igniter-rentals-bookings-lite' ),
        ];
    }

    /** @return array<string,string> rule => the short help under its choice */
    public static function help() {
        return [
            Stay::DAYS      => __( 'The next rental can start the day after.', 'sales-igniter-rentals-bookings-lite' ),
            Stay::DAYS_FREE => __( 'A rental can start on the day the last one comes back.', 'sales-igniter-rentals-bookings-lite' ),
            Stay::NIGHTS    => __( 'Like a hotel: the check-out day can be the next guest\'s check-in day. Prices and lengths read "per night".', 'sales-igniter-rentals-bookings-lite' ),
        ];
    }

    /** @return string the short name of a rule, for "Store setting (...)" */
    public static function shortName( $rule ) {
        switch ( $rule ) {
            case Stay::NIGHTS:
                return __( 'Nights', 'sales-igniter-rentals-bookings-lite' );
            case Stay::DAYS_FREE:
                return __( 'Days, out again on the return day', 'sales-igniter-rentals-bookings-lite' );
            default:
                return __( 'Days, return day booked', 'sales-igniter-rentals-bookings-lite' );
        }
    }

    /** "Store setting (Days, return day booked)". */
    public static function storeChoice() {
        /* translators: %s: the store's "Booked by" choice, e.g. "Nights" */
        return sprintf( __( 'Store setting (%s)', 'sales-igniter-rentals-bookings-lite' ), self::shortName( Stay::storeRule() ) );
    }

    /** The note under the store setting. */
    public static function storeNote() {
        return __( 'Products can choose their own. What the return day costs is set under Pricing › "Also charge the return day". Bookings you already have keep their rule.', 'sales-igniter-rentals-bookings-lite' );
    }

    /* ----------------------------------------------------------- the fields */

    /** The product's Booked by: "Store setting (...)" names the store's choice. */
    public function product_rule_field( $field ) {
        if ( ! is_array( $field ) || ! isset( $field['choices'] ) || ! is_array( $field['choices'] ) ) {
            return $field;
        }
        $field['choices']['default'] = self::storeChoice();
        foreach ( self::choices() as $rule => $label ) {
            if ( isset( $field['choices'][ $rule ] ) ) {
                $field['choices'][ $rule ] = $label;
            }
        }
        return $field;
    }

    /** Under the store setting: each choice's short help, then the note. */
    public function store_rule_help( $field ) {
        self::print_help( array_keys( self::choices() ), self::storeNote() );
    }

    /** Under the product's Booked by: the short help of the choices it offers. */
    public function product_rule_help( $field ) {
        $offered = is_array( $field['choices'] ?? null ) ? array_keys( $field['choices'] ) : array_keys( self::choices() );
        self::print_help( array_values( array_intersect( array_keys( self::choices() ), $offered ) ), '' );
    }

    private static function print_help( array $rules, $note ) {
        $choices = self::choices();
        $help    = self::help();
        echo '<ul class="sib-choice-help" style="margin:8px 0 0;padding:0;list-style:none">';
        foreach ( $rules as $rule ) {
            echo '<li class="description" style="margin:0 0 4px"><strong>' . esc_html( $choices[ $rule ] ) . '.</strong> ' . esc_html( $help[ $rule ] ) . '</li>';
        }
        echo '</ul>';
        if ( '' !== $note ) {
            echo '<p class="description sib-choice-note" style="margin:6px 0 0">' . esc_html( $note ) . '</p>';
        }
    }

    /**
     * The product's check-in / check-out: shown for a date-only rental type booked by Nights,
     * its own choice or (when the store is booked by Nights) the store setting.
     */
    public function product_times_conditions( $field ) {
        if ( ! is_array( $field ) ) {
            return $field;
        }
        $values = [ Stay::NIGHTS ];
        if ( Stay::NIGHTS === Stay::storeRule() ) {
            $values[] = 'default';
        }
        $rows = [];
        foreach ( Stays::dateOnlyTypes() as $type ) {
            foreach ( $values as $value ) {
                $rows[] = [
                    [ 'field' => 'field_61d28a385f491', 'operator' => '==', 'value' => $type ],
                    [ 'field' => Stays::KEY_TYPE, 'operator' => '==', 'value' => $value ],
                ];
            }
        }
        if ( $rows ) {
            $field['conditional_logic'] = $rows;
        }
        return $field;
    }

    /** Shown for every date-only rental type (like Booked by). */
    public function date_only( $field ) {
        if ( ! is_array( $field ) ) {
            return $field;
        }
        $rows = [];
        foreach ( Stays::dateOnlyTypes() as $type ) {
            $rows[] = [ [ 'field' => 'field_61d28a385f491', 'operator' => '==', 'value' => $type ] ];
        }
        if ( $rows ) {
            $field['conditional_logic'] = $rows;
        }
        return $field;
    }

    /** "Store setting (No)" / "Store setting (Yes)". */
    public function product_charge_field( $field ) {
        if ( ! is_array( $field ) || ! isset( $field['choices'] ) || ! is_array( $field['choices'] ) ) {
            return $field;
        }
        $store = \Sibooking\Model\Pricing\ConfigFactory::storeChargesReturnDay()
            ? __( 'Yes', 'sales-igniter-rentals-bookings-lite' )
            : __( 'No', 'sales-igniter-rentals-bookings-lite' );
        /* translators: %s: the store's answer, Yes or No */
        $field['choices']['default'] = sprintf( __( 'Store setting (%s)', 'sales-igniter-rentals-bookings-lite' ), $store );
        return $field;
    }

    /**
     * "Price shown per" without Day and Night (Automatic follows Booked by); a product saved
     * with one of them keeps it until it is changed, offered as "Day (old setting)" so saving
     * the product does not drop it.
     */
    public function old_price_period( $field ) {
        if ( ! is_array( $field ) || ! isset( $field['choices'] ) || ! is_array( $field['choices'] ) ) {
            return $field;
        }
        $post = get_post();
        if ( ! $post || 'product' !== $post->post_type ) {
            return $field;
        }
        $saved = (string) get_post_meta( $post->ID, 'sibooking_price_period', true );
        $old   = [
            /* translators: an old "Price shown per" choice kept on a product */
            'day'   => __( 'Day (old setting)', 'sales-igniter-rentals-bookings-lite' ),
            /* translators: an old "Price shown per" choice kept on a product */
            'night' => __( 'Night (old setting)', 'sales-igniter-rentals-bookings-lite' ),
        ];
        if ( isset( $old[ $saved ] ) && ! isset( $field['choices'][ $saved ] ) ) {
            $field['choices'][ $saved ] = $old[ $saved ];
            $field['instructions']      = trim( (string) ( $field['instructions'] ?? '' ) . ' ' . __( 'Day and Night are no longer choices: Automatic follows "Booked by". This product keeps its old setting until you change it.', 'sales-igniter-rentals-bookings-lite' ) );
        }
        return $field;
    }

    /* -------------------------------------------------------------- notice */

    /**
     * Does the store still word its daily rates "per night" from the setting that is gone,
     * while its date-only rentals are not booked by Nights?
     */
    public static function nightWordingLeft() {
        return 'night' === Price::defaultPeriod() && Stay::NIGHTS !== Stay::storeRule();
    }

    /** Once, until dismissed: on the Dashboard, the Plugins screen and this plugin's screens. */
    public function night_wording_notice() {
        if ( get_option( self::NOTICE_OPTION ) || ! current_user_can( Capabilities::cap( Capabilities::CONFIGURE ) ) ) {
            return;
        }
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        $here   = $screen && ( in_array( $screen->id, [ 'dashboard', 'plugins' ], true ) || ( new LoadAssets() )->is_sibooking_screen() );
        if ( ! $here || ! self::nightWordingLeft() ) {
            return;
        }
        $url = static function ( $do ) {
            return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::NONCE . '&do=' . $do ), self::NONCE );
        };
        echo '<div class="notice notice-info sib-night-wording"><p><strong>' . esc_html__( 'Your prices say "per night"', 'sales-igniter-rentals-bookings-lite' ) . '</strong></p>';
        echo '<p>' . esc_html__( 'The setting "Daily rates are priced per: Night" is gone: "night" or "day" now follows "Booked by", and your prices keep saying "per night" for now. If you rent by the night, set "Date-only rentals are booked by" to Nights: the check-out day can then be the next guest\'s check-in day.', 'sales-igniter-rentals-bookings-lite' ) . '</p>';
        echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=sibooking-settings&sib_tab=calendar' ) ) . '">' . esc_html__( 'Open "Booked by"', 'sales-igniter-rentals-bookings-lite' ) . '</a> ';
        echo '<a class="button" href="' . esc_url( $url( 'day' ) ) . '">' . esc_html__( 'Say "per day" instead', 'sales-igniter-rentals-bookings-lite' ) . '</a> ';
        echo '<a href="' . esc_url( $url( 'dismiss' ) ) . '">' . esc_html__( 'Dismiss', 'sales-igniter-rentals-bookings-lite' ) . '</a></p></div>';
    }

    /** The notice's two links: say "per day" from now on, or just dismiss. Either way it is gone. */
    public function handle_notice() {
        check_admin_referer( self::NONCE );
        if ( ! current_user_can( Capabilities::cap( Capabilities::CONFIGURE ) ) ) {
            wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'sales-igniter-rentals-bookings-lite' ), 403 );
        }
        $do = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
        self::answerNotice( $do );
        wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
        exit;
    }

    /**
     * The night-wording notice answered: `day` words daily rates "per day" (the old setting
     * saved as Day), anything else only dismisses it. Either way it is not shown again.
     *
     * @param string $do day | dismiss
     */
    public static function answerNotice( $do ) {
        if ( 'day' === $do ) {
            update_option( 'options_sibooking_price_period_default', 'day' );
            update_option( '_options_sibooking_price_period_default', self::KEY_PERIOD_DEFAULT );
        }
        update_option( self::NOTICE_OPTION, [ 'time' => time(), 'did' => 'day' === $do ? 'day' : 'dismiss' ], false );
    }
}
