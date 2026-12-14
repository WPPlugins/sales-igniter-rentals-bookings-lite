<?php

namespace Sibooking\Admin;

use Sibooking\Model\CalendarStyle;

/**
 * Rentals -> Settings -> Calendar Styler tab: choose the front-end date picker
 * and skin it, with a live preview of the real calendar (added in 1.0.61).
 *
 * The six values are ACF options (registered here as a local field group so
 * get_field()/update_field( ..., 'option' ) know their keys and defaults) but
 * the page is rendered by this class, not by ACF, so the controls can sit
 * beside a preview iframe. Read them through Model\CalendarStyle.
 *
 * The preview is a real front-end render: /?sibooking_calendar_preview=1
 * outputs a bare page (wp_head + the calendar template + wp_footer) using the
 * sample bookings in Ajax\Calendar::getPreviewCalendarData(), with the
 * not-yet-saved choices passed in the query string and applied through
 * CalendarStyle::$preview. Admins only.
 */
class CalendarStyler {

    const PAGE  = 'sibooking-calendar-styler'; // storage location key only
    const NONCE = 'sibooking_calendar_styler';
    /** Nonce action carried by the live preview's URL (the iframe on the styler tab). */
    const PREVIEW_NONCE = 'sibooking_calendar_preview';
    const GROUP = 'group_68bfca0200000';

    /** option name => [ACF key, ACF type, default] */
    public static function fields() {
        return [
            'sibooking_date_picker_style'        => [ 'field_68bfca0100001', 'select', CalendarStyle::defaults()['picker'] ],
            'sibooking_calendar_style'           => [ 'field_68bfca0100002', 'select', CalendarStyle::DEFAULT_STYLE ],
            'sibooking_calendar_color'           => [ 'field_68bfca0100003', 'color_picker', CalendarStyle::DEFAULT_COLOR ],
            'sibooking_calendar_radius'          => [ 'field_68bfca0100004', 'number', CalendarStyle::DEFAULT_RADIUS ],
            'sibooking_time_slot_interval'       => [ 'field_68bfca0100005', 'number', CalendarStyle::DEFAULT_INTERVAL ],
            'sibooking_calendar_show_units_left' => [ 'field_68bfca0100006', 'true_false', 0 ],
            'sibooking_calendar_show_steps'      => [ 'field_68bfca0100009', 'true_false', 1 ],
            'sibooking_calendar_show_prices'     => [ 'field_68bfca0100011', 'true_false', 0 ],
            'sibooking_calendar_label_start'     => [ 'field_68bfca0100012', 'text', '' ],
            'sibooking_calendar_label_starttime' => [ 'field_68bfca0100013', 'text', '' ],
            'sibooking_calendar_label_end'       => [ 'field_68bfca0100014', 'text', '' ],
            'sibooking_calendar_label_endtime'   => [ 'field_68bfca0100015', 'text', '' ],
            // product page layout (1.0.62)
            'sibooking_product_layout'           => [ 'field_68bfca0100016', 'select', CalendarStyle::defaults()['layout'] ],
            // the stock badge under a day number (1.0.3)
            'sibooking_calendar_color_ok'        => [ 'field_68bfca0100017', 'color_picker', CalendarStyle::DEFAULT_OK ],
            'sibooking_calendar_color_ok_bg'     => [ 'field_68bfca0100018', 'color_picker', CalendarStyle::DEFAULT_OK_BG ],
            'sibooking_calendar_color_low'       => [ 'field_68bfca0100019', 'color_picker', CalendarStyle::DEFAULT_LOW ],
            'sibooking_calendar_color_low_bg'    => [ 'field_68bfca0100020', 'color_picker', CalendarStyle::DEFAULT_LOW_BG ],
            'sibooking_calendar_low_stock'       => [ 'field_68bfca0100021', 'number', CalendarStyle::DEFAULT_LOW_STOCK ],
            'sibooking_calendar_same_day_flow'   => [ 'field_68bfca0100022', 'select', CalendarStyle::DEFAULT_SAME_DAY_FLOW ],
            'sibooking_calendar_duration_chips'  => [ 'field_68bfca0100023', 'true_false', 1 ],
        ] + array_map( static function ( $def ) {
            return [ $def[0], 'flag' === $def[1] ? 'true_false' : ( 'int' === $def[1] ? 'number' : 'text' ), $def[2] ];
        }, self::extras() );
    }

    /**
     * Options another plugin puts on this screen: option name => [ ACF key, flag | int |
     * text, default, label, help ]. Stored, sanitised and previewed like the screen's own;
     * read by the plugin that added them.
     *
     * @return array<string, array>
     */
    public static function extras() {
        /**
         * Extra settings an add-on adds to the Calendar Styler.
         *
         * @since 1.0.9
         *
         * @param array<string, array> $extras option name => [ key, flag | int | text, default, label, help ]
         */
        $extras = apply_filters( 'sibooking_calendar_styler_fields', [] );
        $out    = [];
        foreach ( is_array( $extras ) ? $extras : [] as $name => $def ) {
            if ( is_string( $name ) && 0 === strpos( $name, 'sibooking_' ) && is_array( $def ) && isset( $def[0], $def[1] ) && in_array( $def[1], [ 'flag', 'int', 'text' ], true ) ) {
                $out[ $name ] = array_values( $def ) + [ 2 => '', 3 => $name, 4 => '' ];
            }
        }
        return $out;
    }

    /** The tab lives on the Settings page (Rentals -> Settings -> Calendar Styler). */
    const SETTINGS_PAGE = 'sibooking-settings';
    const TAB           = 'calendar-styler';

    public function init() {
        add_action( 'acf/init', [ $this, 'register_fields' ] );
        add_action( 'admin_footer', [ $this, 'settings_tab' ] );
        add_action( 'admin_post_' . self::NONCE, [ $this, 'save' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
        add_action( 'template_redirect', [ $this, 'preview_page' ] );
    }

    private function on_settings_page() {
        // Read-only screen detection (which admin page this is, sanitised); nothing is saved.
        return isset( $_GET['page'] ) && sanitize_text_field( wp_unslash( $_GET['page'] ) ) === self::SETTINGS_PAGE; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection
    }

    /**
     * Printed at the foot of the Settings page; sibooking-admin.js mounts every
     * `.sib-extra-tab` as a tab (this one right after "Calendar"). In the classic admin UI the panel simply renders
     * below the ACF form.
     */
    public function settings_tab() {
        if ( ! $this->on_settings_page() || ! current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::CONFIGURE ) ) ) {
            return;
        }
        echo '<div id="sib-calendar-styler-tab" class="sib-extra-tab" data-slug="' . esc_attr( self::TAB ) . '" data-label="' . esc_attr__( 'Calendar Styler', 'sales-igniter-rentals-bookings-lite' ) . '" data-after="' . esc_attr__( 'Calendar', 'sales-igniter-rentals-bookings-lite' ) . '">';
        $this->render();
        echo '</div>';
    }

    /**
     * The Labels card's rows (W-52): each step's name and what the customer sees while the box
     * is empty. A store booked by the night by default shows Check-in and Check-out there,
     * as its product pages and this screen's preview do.
     *
     * @return array<string, array{label: string, placeholder: string}>
     */
    public static function labelRows() {
        $nights = \Sibooking\Model\Stay::NIGHTS === \Sibooking\Model\Stay::storeRule();
        $rows   = [];
        foreach ( CalendarStyle::labelDefaults() as $k => $default ) {
            $shown = $default;
            if ( $nights && 'start' === $k ) {
                $shown = __( 'Check-in', 'sales-igniter-rentals-bookings-lite' );
            } elseif ( $nights && 'end' === $k ) {
                $shown = __( 'Check-out', 'sales-igniter-rentals-bookings-lite' );
            }
            $rows[ $k ] = [ 'label' => $shown, 'placeholder' => $shown ];
        }
        return $rows;
    }

    /** Under the Labels card when anything is booked by the night (W-52). */
    public static function nightsLabelNote() {
        return sprintf(
            /* translators: 1: "Check-in", 2: "Check-out" */
            __( 'Products booked by the night show "%1$s" and "%2$s" while the start and end date labels are empty.', 'sales-igniter-rentals-bookings-lite' ),
            __( 'Check-in', 'sales-igniter-rentals-bookings-lite' ),
            __( 'Check-out', 'sales-igniter-rentals-bookings-lite' )
        );
    }

    /** Registered so ACF stores/reads them as proper option fields; the location never renders in wp-admin. */
    public function register_fields() {
        if ( ! function_exists( 'acf_add_local_field_group' ) ) {
            return;
        }
        $f = [];
        foreach ( self::fields() as $name => $def ) {
            $field = [ 'key' => $def[0], 'name' => $name, 'label' => $name, 'type' => $def[1], 'default_value' => $def[2] ];
            if ( $def[1] === 'select' ) {
                if ( $name === 'sibooking_date_picker_style' ) {
                    $field['choices'] = CalendarStyle::pickerLabels();
                } elseif ( $name === 'sibooking_product_layout' ) {
                    $field['choices'] = CalendarStyle::layoutLabels();
                } elseif ( $name === 'sibooking_calendar_same_day_flow' ) {
                    $field['choices'] = CalendarStyle::sameDayFlowLabels();
                } else {
                    $field['choices'] = CalendarStyle::styleLabels();
                }
            }
            $f[] = $field;
        }
        acf_add_local_field_group( [
            'key'      => self::GROUP,
            'title'    => 'Calendar Styler',
            'fields'   => $f,
            'location' => [ [ [ 'param' => 'options_page', 'operator' => '==', 'value' => self::PAGE . '-storage' ] ] ],
            'active'   => true,
        ] );
    }

    public static function url() {
        return admin_url( 'admin.php?page=' . self::SETTINGS_PAGE . '&sib_tab=' . self::TAB );
    }

    public function assets( $hook ) {
        if ( ! $this->on_settings_page() ) {
            return;
        }
        wp_enqueue_style( 'sibooking-calendar-styler', SIBOOKING_URL . 'Assets/admin/css/calendar-styler.css', [], $this->version( 'Assets/admin/css/calendar-styler.css' ) );
        wp_enqueue_script( 'sibooking-calendar-styler', SIBOOKING_URL . 'Assets/admin/js/calendar-styler.js', [ 'jquery' ], $this->version( 'Assets/admin/js/calendar-styler.js' ), true );
        wp_localize_script( 'sibooking-calendar-styler', 'sibookingCalendarStyler', [
            'previewUrl' => self::preview_base_url(),
            'defaults'   => CalendarStyle::defaults(),
        ] );
    }

    private function version( $rel ) {
        $file = SIBOOKING_PLUGIN_ROOT . $rel;
        return file_exists( $file ) ? (string) filemtime( $file ) : SIBOOKING_VERSION;
    }

    /* ----------------------------------------------------------------- save */

    public function save() {
        if ( ! current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::CONFIGURE ) ) ) {
            wp_die( esc_html__( 'You do not have permission to do that.', 'sales-igniter-rentals-bookings-lite' ) );
        }
        check_admin_referer( self::NONCE );

        // every field on its own, sanitised for its type as it is read; sanitize()
        // then holds each one to its allowed values or range
        $in = [];
        foreach ( self::field_types() as $name => $type ) {
            if ( 'flag' === $type ) {
                $in[ $name ] = empty( $_POST[ $name ] ) ? 0 : 1;
            } elseif ( ! isset( $_POST[ $name ] ) ) {
                continue;
            } elseif ( 'key' === $type ) {
                $in[ $name ] = sanitize_key( wp_unslash( $_POST[ $name ] ) );
            } elseif ( 'color' === $type ) {
                $in[ $name ] = (string) sanitize_hex_color( sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) );
            } elseif ( 'int' === $type ) {
                $in[ $name ] = intval( wp_unslash( $_POST[ $name ] ) );
            } else {
                $in[ $name ] = sanitize_text_field( wp_unslash( $_POST[ $name ] ) );
            }
        }
        self::store( $in );
        wp_safe_redirect( add_query_arg( 'sib_saved', self::TAB, self::url() ) );
        exit;
    }

    /**
     * Write what the shop changed on the screen, nothing else (W36). A setting the form
     * showed and sent back as it was keeps what it has: no row where there was none, so a
     * value that comes from elsewhere goes on coming from there (the theme's accent colour
     * until the shop picks one, a theme's or a plugin's default for a setting, a stored date
     * picker or layout of an add-on that is switched off for now). Saving the screen used
     * to store every value it showed, so one save to change the layout froze all of them.
     *
     * @param array $in the form's values by option name, as save() reads them
     * @return array<string, mixed> option name => value written
     */
    public static function store( array $in ) {
        $values  = self::sanitize( $in );
        $shown   = self::sanitize( self::shown() );
        $fields  = self::fields();
        $written = [];
        foreach ( $values as $name => $value ) {
            if ( ! isset( $fields[ $name ] ) || ( array_key_exists( $name, $shown ) && (string) $shown[ $name ] === (string) $value ) ) {
                continue;
            }
            update_field( $fields[ $name ][0], $value, 'option' );
            $written[ $name ] = $value;
        }
        return $written;
    }

    /**
     * What the screen shows in each field now, by option name: the values render() fills
     * the form with, so store() can tell a change from a value sent back as it was.
     *
     * @return array<string, mixed>
     */
    public static function shown() {
        $s       = new CalendarStyle();
        $layouts = CalendarStyle::layouts();
        $saved   = (string) get_field( 'sibooking_product_layout', 'option' );
        $out     = [
            'sibooking_date_picker_style'        => $s->getPickerStyle(),
            // the saved option rather than getLayout(), which a plugin may adjust for the
            // picker in use: the card shows what is saved
            'sibooking_product_layout'           => isset( $layouts[ $saved ] ) ? $saved : CalendarStyle::defaults()['layout'],
            'sibooking_calendar_style'           => $s->getCalendarStyle(),
            'sibooking_calendar_color'           => $s->getColor(),
            'sibooking_calendar_radius'          => $s->getRadius(),
            'sibooking_time_slot_interval'       => $s->getSlotInterval(),
            'sibooking_calendar_show_units_left' => $s->showUnitsLeft() ? 1 : 0,
            'sibooking_calendar_low_stock'       => $s->getLowStock(),
            'sibooking_calendar_show_steps'      => $s->showSteps() ? 1 : 0,
            'sibooking_calendar_show_prices'     => $s->showPrices() ? 1 : 0,
            'sibooking_calendar_same_day_flow'   => $s->getSameDayFlow(),
            'sibooking_calendar_duration_chips'  => $s->showDurationChips() ? 1 : 0,
        ] + $s->getStockColors();
        foreach ( array_keys( CalendarStyle::labelDefaults() ) as $k ) {
            $raw = get_field( 'sibooking_calendar_label_' . $k, 'option' );
            $out[ 'sibooking_calendar_label_' . $k ] = is_string( $raw ) ? $raw : '';
        }
        foreach ( self::extras() as $name => $def ) {
            $value        = get_option( 'options_' . $name, null );
            $out[ $name ] = ( null === $value || '' === $value ) ? $def[2] : $value;
        }
        return $out;
    }

    /**
     * Each styler field and what it holds: a choice key, a #rrggbb colour, a whole
     * number, an on/off flag or a short text label.
     *
     * @return array<string, string> option name => key | color | int | flag | text
     */
    public static function field_types() {
        $types = [
            'sibooking_date_picker_style'        => 'key',
            'sibooking_product_layout'           => 'key',
            'sibooking_calendar_style'           => 'key',
            'sibooking_calendar_color'           => 'color',
            'sibooking_calendar_radius'          => 'int',
            'sibooking_time_slot_interval'       => 'int',
            'sibooking_calendar_low_stock'       => 'int',
            'sibooking_calendar_show_units_left' => 'flag',
            'sibooking_calendar_show_steps'      => 'flag',
            'sibooking_calendar_show_prices'     => 'flag',
            'sibooking_calendar_same_day_flow'   => 'key',
            'sibooking_calendar_duration_chips'  => 'flag',
        ];
        foreach ( array_keys( CalendarStyle::stockColorFields() ) as $name ) {
            $types[ $name ] = 'color';
        }
        foreach ( array_keys( CalendarStyle::labelDefaults() ) as $k ) {
            $types[ 'sibooking_calendar_label_' . $k ] = 'text';
        }
        foreach ( self::extras() as $name => $def ) {
            $types[ $name ] = $def[1];
        }
        return $types;
    }

    /** Whitelist every value; unknown or out-of-range input falls back to the current default. */
    public static function sanitize( array $in ) {
        $defaults = CalendarStyle::defaults();
        $picker   = isset( $in['sibooking_date_picker_style'] ) ? sanitize_key( $in['sibooking_date_picker_style'] ) : '';
        if ( ! array_key_exists( $picker, CalendarStyle::pickers() ) ) {
            $picker = $defaults['picker'];
        }
        $style = isset( $in['sibooking_calendar_style'] ) ? sanitize_key( $in['sibooking_calendar_style'] ) : '';
        if ( ! array_key_exists( $style, CalendarStyle::styleLabels() ) ) {
            $style = CalendarStyle::DEFAULT_STYLE;
        }
        $color = isset( $in['sibooking_calendar_color'] ) ? strtolower( trim( (string) $in['sibooking_calendar_color'] ) ) : '';
        if ( ! preg_match( '/^#[0-9a-f]{6}$/', $color ) ) {
            $color = CalendarStyle::DEFAULT_COLOR;
        }
        $layout = isset( $in['sibooking_product_layout'] ) ? sanitize_key( $in['sibooking_product_layout'] ) : '';
        if ( ! array_key_exists( $layout, CalendarStyle::layouts() ) ) {
            $layout = $defaults['layout'];
        }
        $sameDayFlow = isset( $in['sibooking_calendar_same_day_flow'] ) ? sanitize_key( $in['sibooking_calendar_same_day_flow'] ) : '';
        if ( ! array_key_exists( $sameDayFlow, CalendarStyle::sameDayFlowLabels() ) ) {
            $sameDayFlow = CalendarStyle::DEFAULT_SAME_DAY_FLOW;
        }
        $stock = [];
        foreach ( CalendarStyle::stockColorFields() as $name => $def ) {
            $hex = isset( $in[ $name ] ) ? strtolower( trim( (string) $in[ $name ] ) ) : '';
            $stock[ $name ] = preg_match( '/^#[0-9a-f]{6}$/', $hex ) ? $hex : $def[1];
        }
        $low = isset( $in['sibooking_calendar_low_stock'] ) ? (int) $in['sibooking_calendar_low_stock'] : CalendarStyle::DEFAULT_LOW_STOCK;
        if ( $low < 1 || $low > 99 ) {
            $low = CalendarStyle::DEFAULT_LOW_STOCK;
        }
        $radius   = isset( $in['sibooking_calendar_radius'] ) ? max( 0, min( 24, (int) $in['sibooking_calendar_radius'] ) ) : CalendarStyle::DEFAULT_RADIUS;
        $interval = isset( $in['sibooking_time_slot_interval'] ) ? (int) $in['sibooking_time_slot_interval'] : CalendarStyle::DEFAULT_INTERVAL;
        if ( $interval < 5 || $interval > 240 ) {
            $interval = CalendarStyle::DEFAULT_INTERVAL;
        }
        $labels = [];
        foreach ( array_keys( CalendarStyle::labelDefaults() ) as $k ) {
            $v = isset( $in[ 'sibooking_calendar_label_' . $k ] ) ? trim( wp_strip_all_tags( (string) $in[ 'sibooking_calendar_label_' . $k ] ) ) : '';
            $labels[ 'sibooking_calendar_label_' . $k ] = mb_substr( $v, 0, 60 );
        }
        $extra = [];
        foreach ( self::extras() as $name => $def ) {
            if ( 'flag' === $def[1] ) {
                $extra[ $name ] = array_key_exists( $name, $in ) ? ( empty( $in[ $name ] ) ? 0 : 1 ) : (int) (bool) $def[2];
            } elseif ( 'int' === $def[1] ) {
                $extra[ $name ] = array_key_exists( $name, $in ) ? (int) $in[ $name ] : (int) $def[2];
            } else {
                $extra[ $name ] = array_key_exists( $name, $in ) ? mb_substr( trim( wp_strip_all_tags( (string) $in[ $name ] ) ), 0, 120 ) : (string) $def[2];
            }
        }
        return $extra + $labels + $stock + [
            'sibooking_calendar_low_stock'       => $low,
            'sibooking_date_picker_style'        => $picker,
            'sibooking_product_layout'           => $layout,
            'sibooking_calendar_style'           => $style,
            'sibooking_calendar_color'           => $color,
            'sibooking_calendar_radius'          => $radius,
            'sibooking_time_slot_interval'       => $interval,
            'sibooking_calendar_show_units_left' => empty( $in['sibooking_calendar_show_units_left'] ) ? 0 : 1,
            'sibooking_calendar_show_steps'      => empty( $in['sibooking_calendar_show_steps'] ) ? 0 : 1,
            'sibooking_calendar_show_prices'     => empty( $in['sibooking_calendar_show_prices'] ) ? 0 : 1,
            'sibooking_calendar_same_day_flow'   => $sameDayFlow,
            'sibooking_calendar_duration_chips'  => empty( $in['sibooking_calendar_duration_chips'] ) ? 0 : 1,
        ];
    }

    /* ---------------------------------------------------------------- page */

    public function render() {
        if ( ! current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::CONFIGURE ) ) ) {
            return;
        }
        $s       = new CalendarStyle();
        $pickers = CalendarStyle::pickers();
        $layouts = CalendarStyle::layouts();
        $shown   = self::shown(); // what save() compares the form with (W36)
        $cur     = [
            'picker'   => $shown['sibooking_date_picker_style'],
            'layout'   => $shown['sibooking_product_layout'],
            'style'    => $shown['sibooking_calendar_style'],
            'color'    => $shown['sibooking_calendar_color'],
            'radius'   => $shown['sibooking_calendar_radius'],
            'interval' => $shown['sibooking_time_slot_interval'],
            'units'    => (bool) $shown['sibooking_calendar_show_units_left'],
            'low'      => $shown['sibooking_calendar_low_stock'],
            'steps'    => (bool) $shown['sibooking_calendar_show_steps'],
            'prices'   => (bool) $shown['sibooking_calendar_show_prices'],
            'sameday'  => $shown['sibooking_calendar_same_day_flow'],
            'chips'    => (bool) $shown['sibooking_calendar_duration_chips'],
        ] + $s->getStockColors();
        $styleHelp = [
            'airy'    => __( 'Rounded cells on a light card', 'sales-igniter-rentals-bookings-lite' ),
            'card'    => __( 'Taller cells, deeper card shadow', 'sales-igniter-rentals-bookings-lite' ),
            'bold'    => __( 'Dark header band, high contrast', 'sales-igniter-rentals-bookings-lite' ),
            'classic' => __( 'The plain flatpickr look', 'sales-igniter-rentals-bookings-lite' ),
        ];
        $swatches = [ '#0274be', '#d9660f', '#166534', '#10243d', '#7c3aed', '#b42318' ];
        $img      = SIBOOKING_URL . 'Assets/admin/img/';
        ?>
        <div class="sib-styler" id="sib-styler" data-preview="<?php echo esc_url( self::preview_base_url() ) ?>">
                <div class="sib-title-row">
                    <div>
                        <h2 class="sib-styler-heading"><?php esc_html_e( 'Calendar Styler', 'sales-igniter-rentals-bookings-lite' ) ?></h2>
                        <p class="description"><?php esc_html_e( 'Pick the front-end date picker and its look. The preview on the right is the real calendar with sample bookings: sold-out days, "1 left" days, a same-day booking that blocks 10:00–14:00, and two closed days (one with a reason).', 'sales-igniter-rentals-bookings-lite' ) ?></p>
                    </div>
                    <?php // Read-only: the flag save() redirects back with after its nonce check; it only picks a notice to show. ?>
                    <?php if ( isset( $_GET['sib_saved'] ) && self::TAB === sanitize_key( wp_unslash( $_GET['sib_saved'] ) ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the "saved" flag save() redirects back with; it only picks a notice to show ?>
                        <div class="notice notice-success is-dismissible sib-inline-notice"><p><?php esc_html_e( 'Calendar settings saved.', 'sales-igniter-rentals-bookings-lite' ) ?></p></div>
                    <?php endif ?>
                </div>

                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ) ?>" id="sib-styler-form">
                    <input type="hidden" name="action" value="<?php echo esc_attr( self::NONCE ) ?>" />
                    <?php wp_nonce_field( self::NONCE ) ?>

                    <div class="sib-styler-grid">
                        <div class="sib-styler-controls">

                            <?php // a choice is offered only where there is one; otherwise the value rides along hidden ?>
                            <?php if ( count( $pickers ) > 1 ) : ?>
                            <section class="sib-card" id="sib-picker-card">
                                <h2><?php esc_html_e( 'Date picker', 'sales-igniter-rentals-bookings-lite' ) ?></h2>
                                <div class="sib-choice-grid sib-choice-grid--pickers" role="radiogroup">
                                    <?php foreach ( $pickers as $key => $picker ) : ?>
                                        <label class="sib-choice<?php echo $cur['picker'] === $key ? ' is-on' : '' ?>">
                                            <input type="radio" name="sibooking_date_picker_style" value="<?php echo esc_attr( $key ) ?>" <?php checked( $cur['picker'], $key ) ?> />
                                            <span class="sib-choice-thumb"><img src="<?php echo esc_url( $picker['thumb'] ) ?>" alt="" loading="lazy" onerror="this.parentNode.classList.add('is-missing')" /></span>
                                            <span class="sib-choice-name"><span class="sib-radio"></span><?php echo esc_html( $picker['label'] ) ?></span>
                                            <span class="sib-choice-help"><?php echo esc_html( $picker['help'] ) ?></span>
                                        </label>
                                    <?php endforeach ?>
                                </div>
                            </section>
                            <?php else : ?>
                                <input type="hidden" name="sibooking_date_picker_style" value="<?php echo esc_attr( $cur['picker'] ) ?>" />
                            <?php endif ?>

                            <?php if ( count( $layouts ) > 1 ) : ?>
                            <section class="sib-card" id="sib-layout-card">
                                <h2><?php esc_html_e( 'Product page layout', 'sales-igniter-rentals-bookings-lite' ) ?></h2>
                                <div class="sib-choice-grid sib-choice-grid--layouts" role="radiogroup">
                                    <?php foreach ( $layouts as $key => $layout ) : ?>
                                        <label class="sib-choice sib-choice--layout<?php echo $cur['layout'] === $key ? ' is-on' : '' ?>">
                                            <input type="radio" name="sibooking_product_layout" value="<?php echo esc_attr( $key ) ?>" <?php checked( $cur['layout'], $key ) ?> />
                                            <span class="sib-choice-name"><span class="sib-radio"></span><?php echo esc_html( $layout['label'] ) ?></span>
                                            <span class="sib-choice-help"><?php echo esc_html( $layout['help'] ) ?></span>
                                        </label>
                                    <?php endforeach ?>
                                </div>
                            </section>
                            <?php else : ?>
                                <input type="hidden" name="sibooking_product_layout" value="<?php echo esc_attr( $cur['layout'] ) ?>" />
                            <?php endif ?>

                            <section class="sib-card" id="sib-style-card">
                                <h2><?php esc_html_e( 'Style', 'sales-igniter-rentals-bookings-lite' ) ?></h2>
                                <div class="sib-choice-grid sib-choice-grid--styles" role="radiogroup">
                                    <?php foreach ( CalendarStyle::styleLabels() as $key => $label ) : ?>
                                        <label class="sib-choice sib-choice--style<?php echo $cur['style'] === $key ? ' is-on' : '' ?>">
                                            <input type="radio" name="sibooking_calendar_style" value="<?php echo esc_attr( $key ) ?>" <?php checked( $cur['style'], $key ) ?> />
                                            <span class="sib-choice-thumb"><img src="<?php echo esc_url( $img . 'style-' . $key . '.png' ) ?>" alt="" loading="lazy" onerror="this.parentNode.classList.add('is-missing')" /></span>
                                            <span class="sib-choice-name"><span class="sib-radio"></span><?php echo esc_html( $label ) ?></span>
                                            <span class="sib-choice-help"><?php echo esc_html( $styleHelp[ $key ] ) ?></span>
                                        </label>
                                    <?php endforeach ?>
                                </div>
                            </section>

                            <section class="sib-card" id="sib-colour-card">
                                <h2><?php esc_html_e( 'Color', 'sales-igniter-rentals-bookings-lite' ) ?></h2>
                                <div class="sib-row">
                                    <label for="sib-color"><?php esc_html_e( 'Main color', 'sales-igniter-rentals-bookings-lite' ) ?></label>
                                    <div class="sib-color-controls">
                                        <input type="color" id="sib-color-picker" value="<?php echo esc_attr( $cur['color'] ) ?>" aria-label="<?php esc_attr_e( 'Pick a color', 'sales-igniter-rentals-bookings-lite' ) ?>" />
                                        <input type="text" id="sib-color" name="sibooking_calendar_color" value="<?php echo esc_attr( $cur['color'] ) ?>" class="sib-hex" pattern="#[0-9a-fA-F]{6}" maxlength="7" />
                                        <div class="sib-swatches" aria-label="<?php esc_attr_e( 'Suggested colors', 'sales-igniter-rentals-bookings-lite' ) ?>">
                                            <?php foreach ( $swatches as $sw ) : ?>
                                                <button type="button" class="sib-swatch" data-color="<?php echo esc_attr( $sw ) ?>" style="background:<?php echo esc_attr( $sw ) ?>" title="<?php echo esc_attr( $sw ) ?>"></button>
                                            <?php endforeach ?>
                                        </div>
                                    </div>
                                </div>
                                <p class="description"><?php esc_html_e( 'Selected days, buttons, the today marker and the progress bar all derive from this one color; the light tints are computed from it.', 'sales-igniter-rentals-bookings-lite' ) ?></p>

                                <h3 class="sib-subhead"><?php esc_html_e( 'Availability badge', 'sales-igniter-rentals-bookings-lite' ) ?></h3>
                                <?php foreach ( CalendarStyle::stockColorLabels() as $name => $label ) : $id = 'sib-' . str_replace( 'sibooking_calendar_color_', 'sc-', $name ); ?>
                                <div class="sib-row">
                                    <label for="<?php echo esc_attr( $id ) ?>"><?php echo esc_html( $label ) ?></label>
                                    <div class="sib-color-controls">
                                        <input type="color" id="<?php echo esc_attr( $id ) ?>-picker" value="<?php echo esc_attr( $cur[ $name ] ) ?>" aria-label="<?php echo esc_attr( $label ) ?>" />
                                        <input type="text" id="<?php echo esc_attr( $id ) ?>" name="<?php echo esc_attr( $name ) ?>" value="<?php echo esc_attr( $cur[ $name ] ) ?>" class="sib-hex sib-stock-hex" pattern="#[0-9a-fA-F]{6}" maxlength="7" />
                                    </div>
                                </div>
                                <?php endforeach ?>
                                <div class="sib-row">
                                    <label for="sib-low"><?php esc_html_e( 'Low stock below', 'sales-igniter-rentals-bookings-lite' ) ?></label>
                                    <div>
                                        <input type="number" id="sib-low" name="sibooking_calendar_low_stock" min="1" max="99" step="1" value="<?php echo esc_attr( $cur['low'] ) ?>" class="small-text" />
                                        <span class="description"><?php esc_html_e( 'Units left at or below which the badge switches to the low-stock colors. The default is 2, so "1 left" and "2 left" are the warning pair and "3 left" is not.', 'sales-igniter-rentals-bookings-lite' ) ?></span>
                                    </div>
                                </div>
                                <p class="description"><?php esc_html_e( 'The "3 left" badge under a day number, shown when "Show units left in each day" is on. Only colors you change are written to the page, so leaving them alone keeps the stock green and amber.', 'sales-igniter-rentals-bookings-lite' ) ?></p>
                            </section>

                            <section class="sib-card" id="sib-options-card">
                                <h2><?php esc_html_e( 'Options', 'sales-igniter-rentals-bookings-lite' ) ?></h2>
                                <div class="sib-row">
                                    <label for="sib-radius"><?php esc_html_e( 'Corner radius', 'sales-igniter-rentals-bookings-lite' ) ?></label>
                                    <div class="sib-range-wrap">
                                        <input type="range" id="sib-radius" name="sibooking_calendar_radius" min="0" max="24" step="1" value="<?php echo esc_attr( $cur['radius'] ) ?>" />
                                        <output for="sib-radius" id="sib-radius-out"><?php echo esc_html( $cur['radius'] ) ?>px</output>
                                    </div>
                                </div>
                                <div class="sib-row">
                                    <label for="sib-interval"><?php esc_html_e( 'Time slot interval', 'sales-igniter-rentals-bookings-lite' ) ?></label>
                                    <div>
                                        <select id="sib-interval" name="sibooking_time_slot_interval">
                                            <?php foreach ( [ 5, 10, 15, 20, 30, 45, 60, 90, 120 ] as $m ) : ?>
                                                <option value="<?php echo (int) $m ?>" <?php selected( $cur['interval'], $m ) ?>><?php echo esc_html( sprintf( /* translators: %d: minutes */ _n( '%d minute', '%d minutes', $m, 'sales-igniter-rentals-bookings-lite' ), $m ) ) ?></option>
                                            <?php endforeach ?>
                                        </select>
                                        <span class="description"><?php esc_html_e( 'Spacing of the pick-up / return time buttons on time-of-day products.', 'sales-igniter-rentals-bookings-lite' ) ?></span>
                                    </div>
                                </div>
                                <div class="sib-row" id="sib-steps-row">
                                    <label for="sib-steps"><?php esc_html_e( 'Show progress legend', 'sales-igniter-rentals-bookings-lite' ) ?></label>
                                    <div>
                                        <label class="sib-switch"><input type="checkbox" id="sib-steps" name="sibooking_calendar_show_steps" value="1" <?php checked( $cur['steps'] ) ?> /><span></span></label>
                                        <span class="description"><?php esc_html_e( 'The Start Date · Start Time · End Date · End Time row at the top of the picker. Each finished step shows its value and can be clicked to go back.', 'sales-igniter-rentals-bookings-lite' ) ?></span>
                                    </div>
                                </div>
                                <div class="sib-row">
                                    <label for="sib-prices"><?php esc_html_e( 'Show price per day', 'sales-igniter-rentals-bookings-lite' ) ?></label>
                                    <div>
                                        <label class="sib-switch"><input type="checkbox" id="sib-prices" name="sibooking_calendar_show_prices" value="1" <?php checked( $cur['prices'] ) ?> /><span></span></label>
                                        <span class="description"><?php esc_html_e( 'The price of a one-day rental under each day number, so customers see what a day costs before they pick it. Not shown on time-of-day or composite products.', 'sales-igniter-rentals-bookings-lite' ) ?></span>
                                    </div>
                                </div>
                                <div class="sib-row">
                                    <label for="sib-units"><?php esc_html_e( 'Show units left in each day', 'sales-igniter-rentals-bookings-lite' ) ?></label>
                                    <div>
                                        <label class="sib-switch"><input type="checkbox" id="sib-units" name="sibooking_calendar_show_units_left" value="1" <?php checked( $cur['units'] ) ?> /><span></span></label>
                                        <span class="description"><?php esc_html_e( 'Quantity-based inventory only: e.g. "2 left" under the day number.', 'sales-igniter-rentals-bookings-lite' ) ?></span>
                                    </div>
                                </div>
                                <div class="sib-row">
                                    <label for="sib-sameday"><?php esc_html_e( 'Return flow for hourly rentals', 'sales-igniter-rentals-bookings-lite' ) ?></label>
                                    <div>
                                        <select id="sib-sameday" name="sibooking_calendar_same_day_flow">
                                            <?php foreach ( CalendarStyle::sameDayFlowLabels() as $sibooking_flow_key => $sibooking_flow_label ) : ?>
                                                <option value="<?php echo esc_attr( $sibooking_flow_key ) ?>" <?php selected( $cur['sameday'], $sibooking_flow_key ) ?>><?php echo esc_html( $sibooking_flow_label ) ?></option>
                                            <?php endforeach ?>
                                        </select>
                                        <span class="description"><?php esc_html_e( 'Automatic jumps straight to return time on products with hourly or sub-day rates, with a one-click Different day button. Day-only products still ask for the return date.', 'sales-igniter-rentals-bookings-lite' ) ?></span>
                                    </div>
                                </div>
                                <div class="sib-row">
                                    <label for="sib-chips"><?php esc_html_e( 'Quick duration chips', 'sales-igniter-rentals-bookings-lite' ) ?></label>
                                    <div>
                                        <label class="sib-switch"><input type="checkbox" id="sib-chips" name="sibooking_calendar_duration_chips" value="1" <?php checked( $cur['chips'] ) ?> /><span></span></label>
                                        <span class="description"><?php esc_html_e( 'Show one-tap length buttons (such as 2 hrs, 4 hrs, Until close) above the same-day return times.', 'sales-igniter-rentals-bookings-lite' ) ?></span>
                                    </div>
                                </div>
                                <?php foreach ( self::extras() as $sibooking_name => $sibooking_def ) : // options an add-on puts here
                                    $sibooking_value = get_option( 'options_' . $sibooking_name, null );
                                    $sibooking_value = ( null === $sibooking_value || '' === $sibooking_value ) ? $sibooking_def[2] : $sibooking_value;
                                    $sibooking_id    = 'sib-x-' . sanitize_html_class( $sibooking_name ); ?>
                                <div class="sib-row">
                                    <label for="<?php echo esc_attr( $sibooking_id ) ?>"><?php echo esc_html( $sibooking_def[3] ) ?></label>
                                    <div>
                                        <?php if ( 'flag' === $sibooking_def[1] ) : ?>
                                        <label class="sib-switch"><input type="checkbox" class="sib-styler-extra" id="<?php echo esc_attr( $sibooking_id ) ?>" name="<?php echo esc_attr( $sibooking_name ) ?>" data-param="<?php echo esc_attr( $sibooking_name ) ?>" data-default="<?php echo esc_attr( empty( $sibooking_def[2] ) ? '0' : '1' ) ?>" value="1" <?php checked( ! empty( $sibooking_value ) ) ?> /><span></span></label>
                                        <?php else : ?>
                                        <input type="text" class="sib-styler-extra regular-text" id="<?php echo esc_attr( $sibooking_id ) ?>" name="<?php echo esc_attr( $sibooking_name ) ?>" data-param="<?php echo esc_attr( $sibooking_name ) ?>" data-default="<?php echo esc_attr( (string) $sibooking_def[2] ) ?>" value="<?php echo esc_attr( (string) $sibooking_value ) ?>" />
                                        <?php endif ?>
                                        <?php if ( '' !== (string) $sibooking_def[4] ) : ?><span class="description"><?php echo esc_html( $sibooking_def[4] ) ?></span><?php endif ?>
                                    </div>
                                </div>
                                <?php endforeach ?>
                            </section>

                            <section class="sib-card">
                                <h2><?php esc_html_e( 'Labels', 'sales-igniter-rentals-bookings-lite' ) ?></h2>
                                <?php foreach ( self::labelRows() as $k => $sibooking_row ) : $raw = get_field( 'sibooking_calendar_label_' . $k, 'option' ); ?>
                                <div class="sib-row">
                                    <label for="sib-label-<?php echo esc_attr( $k ) ?>"><?php echo esc_html( $sibooking_row['label'] ) ?></label>
                                    <div><input type="text" id="sib-label-<?php echo esc_attr( $k ) ?>" name="sibooking_calendar_label_<?php echo esc_attr( $k ) ?>" value="<?php echo esc_attr( is_string( $raw ) ? $raw : '' ) ?>" placeholder="<?php echo esc_attr( $sibooking_row['placeholder'] ) ?>" maxlength="60" class="regular-text" /></div>
                                </div>
                                <?php endforeach ?>
                                <p class="description"><?php esc_html_e( 'Shown on the progress legend, the field labels and the calendar headings. Leave a field empty to keep the default. With WPML String Translation or Polylang the texts are registered under the "sibooking" domain, so they can be translated per language.', 'sales-igniter-rentals-bookings-lite' ) ?></p>
                                <?php if ( did_action( 'salesigniter_text_booted' ) ) : ?>
                                <p class="description"><a href="<?php echo esc_url( add_query_arg( 'sit_q', rawurlencode( 'date' ), TextTab::url() ) ) ?>"><?php esc_html_e( 'More text on the product page…', 'sales-igniter-rentals-bookings-lite' ) ?></a></p>
                                <?php endif ?>
                                <?php if ( \Sibooking\Model\Stay::storeUsesNights() ) : ?>
                                <p class="description sib-labels-nights"><?php echo esc_html( self::nightsLabelNote() ) ?></p>
                                <?php endif ?>
                            </section>

                            <div class="sib-styler-actions">
                                <button type="submit" class="button button-primary button-large"><?php esc_html_e( 'Save changes', 'sales-igniter-rentals-bookings-lite' ) ?></button>
                                <button type="button" class="button button-large" id="sib-styler-reset"><?php esc_html_e( 'Reset to defaults', 'sales-igniter-rentals-bookings-lite' ) ?></button>
                            </div>
                        </div>

                        <div class="sib-styler-preview">
                            <div class="sib-card sib-preview-card">
                                <div class="sib-preview-head">
                                    <h2><?php esc_html_e( 'Live preview', 'sales-igniter-rentals-bookings-lite' ) ?></h2>
                                    <div class="sib-device-toggle" role="group" aria-label="<?php esc_attr_e( 'Preview width', 'sales-igniter-rentals-bookings-lite' ) ?>">
                                        <button type="button" class="is-on" data-width="480"><?php esc_html_e( 'Product column', 'sales-igniter-rentals-bookings-lite' ) ?></button>
                                        <button type="button" data-width="390"><?php esc_html_e( 'Phone', 'sales-igniter-rentals-bookings-lite' ) ?></button>
                                        <button type="button" data-width="760"><?php esc_html_e( 'Wide', 'sales-igniter-rentals-bookings-lite' ) ?></button>
                                    </div>
                                </div>
                                <div class="sib-preview-frame-wrap">
                                    <iframe id="sib-preview" title="<?php esc_attr_e( 'Calendar preview', 'sales-igniter-rentals-bookings-lite' ) ?>" style="width:480px" src="about:blank"></iframe>
                                </div>
                                <p class="description"><?php esc_html_e( 'Color and radius update instantly; changing the picker or style reloads the preview. Nothing is saved until you click Save changes.', 'sales-igniter-rentals-bookings-lite' ) ?></p>
                            </div>
                        </div>
                    </div>
                </form>
        </div>
        <?php
    }

    /* ------------------------------------------------------------- preview */

    /**
     * The preview frame's address, with the nonce preview_page() checks. The styler's
     * script appends the unsaved settings to it as query parameters.
     *
     * @return string
     */
    public static function preview_base_url() {
        return add_query_arg(
            [
                'sibooking_calendar_preview' => '1',
                '_wpnonce'                   => wp_create_nonce( self::PREVIEW_NONCE ),
            ],
            home_url( '/' )
        );
    }

    /**
     * The query parameters of the preview URL and the styler field each one previews.
     *
     * @return array<string, string> parameter => option name
     */
    public static function preview_params() {
        return [
            'picker'      => 'sibooking_date_picker_style',
            'layout'      => 'sibooking_product_layout',
            'style'       => 'sibooking_calendar_style',
            'color'       => 'sibooking_calendar_color',
            'radius'      => 'sibooking_calendar_radius',
            'interval'    => 'sibooking_time_slot_interval',
            'units'       => 'sibooking_calendar_show_units_left',
            'ok'          => 'sibooking_calendar_color_ok',
            'okbg'        => 'sibooking_calendar_color_ok_bg',
            'low'         => 'sibooking_calendar_color_low',
            'lowbg'       => 'sibooking_calendar_color_low_bg',
            'lowqty'      => 'sibooking_calendar_low_stock',
            'steps'       => 'sibooking_calendar_show_steps',
            'prices'      => 'sibooking_calendar_show_prices',
            'sameday'     => 'sibooking_calendar_same_day_flow',
            'chips'       => 'sibooking_calendar_duration_chips',
            'l_start'     => 'sibooking_calendar_label_start',
            'l_starttime' => 'sibooking_calendar_label_starttime',
            'l_end'       => 'sibooking_calendar_label_end',
            'l_endtime'   => 'sibooking_calendar_label_endtime',
        ];
    }

    /**
     * /?sibooking_calendar_preview=1&_wpnonce=...&picker=inline&style=airy&color=%230274be&radius=10...
     * Bare page with the real calendar template and the sample data, for the styler's
     * preview frame: administrators only, and only through the nonce'd URL the styler
     * builds. It changes nothing; the settings come from the query string.
     */
    public function preview_page() {
        if ( ! isset( $_GET['sibooking_calendar_preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only tells this request apart from every other front-end page; the nonce is verified next
            return;
        }
        $nonce = isset( $_GET['_wpnonce'] ) ? sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ) : '';
        if ( ! wp_verify_nonce( $nonce, self::PREVIEW_NONCE ) ) {
            wp_die( esc_html__( 'This preview link has expired. Reload the Calendar Styler and try again.', 'sales-igniter-rentals-bookings-lite' ), '', [ 'response' => 403 ] );
        }
        if ( ! current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::CONFIGURE ) ) ) {
            wp_die( esc_html__( 'You are not allowed to see the calendar preview.', 'sales-igniter-rentals-bookings-lite' ), '', [ 'response' => 403 ] );
        }

        // the same defaults the styler starts from, then each parameter that was sent,
        // sanitised for its type as it is read; sanitize() whitelists the result
        $in = [
            'sibooking_calendar_radius'          => CalendarStyle::DEFAULT_RADIUS,
            'sibooking_time_slot_interval'       => CalendarStyle::DEFAULT_INTERVAL,
            'sibooking_calendar_low_stock'       => CalendarStyle::DEFAULT_LOW_STOCK,
            'sibooking_calendar_show_units_left' => 0,
            'sibooking_calendar_show_steps'      => 1,
            'sibooking_calendar_show_prices'     => 0,
            'sibooking_calendar_same_day_flow'   => CalendarStyle::DEFAULT_SAME_DAY_FLOW,
            'sibooking_calendar_duration_chips'  => 1,
        ];
        $types = self::field_types();
        $sent  = [];
        foreach ( self::preview_params() as $param => $name ) {
            if ( ! isset( $_GET[ $param ] ) ) {
                continue;
            }
            $sent[ $name ] = true;
            $type          = $types[ $name ];
            if ( 'key' === $type ) {
                $in[ $name ] = sanitize_key( wp_unslash( $_GET[ $param ] ) );
            } elseif ( 'color' === $type ) {
                $in[ $name ] = (string) sanitize_hex_color( sanitize_text_field( wp_unslash( $_GET[ $param ] ) ) );
            } elseif ( 'int' === $type || 'flag' === $type ) {
                $in[ $name ] = intval( wp_unslash( $_GET[ $param ] ) );
            } else {
                $in[ $name ] = sanitize_text_field( wp_unslash( $_GET[ $param ] ) );
            }
        }
        foreach ( self::extras() as $name => $def ) {
            if ( isset( $_GET[ $name ] ) ) {
                $in[ $name ] = 'text' === $def[1] ? sanitize_text_field( wp_unslash( $_GET[ $name ] ) ) : intval( wp_unslash( $_GET[ $name ] ) );
                $sent[ $name ] = true;
            }
        }
        $v = self::sanitize( $in );
        foreach ( self::extras() as $name => $def ) {
            if ( isset( $sent[ $name ] ) ) {
                CalendarStyle::$preview['extra'][ $name ] = $v[ $name ];
            }
        }
        foreach ( array_keys( CalendarStyle::labelDefaults() ) as $k ) {
            if ( isset( $sent[ 'sibooking_calendar_label_' . $k ] ) ) {
                CalendarStyle::$preview[ 'label_' . $k ] = $v[ 'sibooking_calendar_label_' . $k ];
            }
        }
        foreach ( CalendarStyle::stockColorFields() as $name => $def ) {
            CalendarStyle::$preview[ $def[2] ] = $v[ $name ];
        }
        CalendarStyle::$preview += [
            'lowStock'      => $v['sibooking_calendar_low_stock'],
            'picker'        => $v['sibooking_date_picker_style'],
            'style'         => $v['sibooking_calendar_style'],
            'color'         => $v['sibooking_calendar_color'],
            'radius'        => $v['sibooking_calendar_radius'],
            'slotInterval'  => $v['sibooking_time_slot_interval'],
            'showUnitsLeft' => $v['sibooking_calendar_show_units_left'],
            'showSteps'     => $v['sibooking_calendar_show_steps'],
            'showPrices'    => $v['sibooking_calendar_show_prices'],
            'sameDayFlow'   => $v['sibooking_calendar_same_day_flow'],
            'durationChips' => $v['sibooking_calendar_duration_chips'],
            'layout'        => $v['sibooking_product_layout'],
        ];
        $style = new CalendarStyle();
        nocache_headers();
        show_admin_bar( false );
        status_header( 200 );
        // the frame's own style and script, through the enqueue API: wp_head() / wp_footer() print them
        add_action( 'wp_enqueue_scripts', static function () {
            wp_register_style( 'sibooking-calendar-preview', false, [], SIBOOKING_VERSION );
            wp_enqueue_style( 'sibooking-calendar-preview' );
            wp_add_inline_style( 'sibooking-calendar-preview', wp_strip_all_tags( self::preview_css() ) );
            wp_register_script( 'sibooking-calendar-preview', false, [], SIBOOKING_VERSION, true );
            wp_enqueue_script( 'sibooking-calendar-preview' );
            wp_add_inline_script( 'sibooking-calendar-preview', self::preview_js() );
        }, 100 );
        ?><!doctype html>
<html <?php language_attributes() ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ) ?>" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<meta name="robots" content="noindex,nofollow" />
<title><?php esc_html_e( 'Calendar preview', 'sales-igniter-rentals-bookings-lite' ) ?></title>
<?php wp_head() ?>
</head>
<body <?php body_class( 'sib-preview' ) ?>>
<div id="sib-preview-root">
    <p class="sib-preview-label"><?php esc_html_e( 'Preview · a sample product with sample prices, 3 in stock', 'sales-igniter-rentals-bookings-lite' ) ?></p>
    <?php if ( $style->hasModernPricing() ) : ?>
        <?php // the pricing card with sample tiers (product #3461's real ones plus a 3-day tier), so the styler shows the whole column ?>
        <?php echo wp_kses( \Sibooking\Includes\Price::renderCard( \Sibooking\Includes\Price::sampleCard( $style ) ), \Sibooking\Includes\Price::cardAllowedHtml() ); ?>
    <?php endif ?>
    <form class="cart" onsubmit="return false">
        <?php wc_get_template( '/single-product/add-to-cart/calendar.php', [ 'calendar_type' => 'preview' ], '', SIBOOKING_PLUGIN_ROOT . 'templates/' ); ?>
        <input name="quantity" type="hidden" value="1" />
        <button type="button" class="single_add_to_cart_button button alt sib-preview-reserve"><?php esc_html_e( 'Reserve', 'sales-igniter-rentals-bookings-lite' ) ?></button>
    </form>
</div>
<?php wp_footer() ?>
</body>
</html><?php
        exit;
    }

    /** The preview frame's stylesheet: hide the theme around the calendar. */
    private static function preview_css() {
        return <<<'CSS'
html, body { background: #fff !important; margin: 0; }
body.sib-preview { padding: 18px; min-height: 0 !important; height: auto !important; }
/* hide the theme's header/footer etc.; a flatpickr calendar appended to <body> stays */
body.sib-preview > *:not(#sib-preview-root):not(.flatpickr-calendar) { display: none !important; }
#sib-preview-root { display: block !important; max-width: 100%; }
.sib-preview-reserve { display: inline-flex; align-items: center; justify-content: center; height: 46px; padding: 0 28px; border-radius: var(--sib-radius, 10px); background: var(--sib-accent, #0274be); color: #fff; font-weight: 700; border: 0; margin-top: 12px; }
.sib-summary .sib-preview-reserve { margin-top: 0; height: 40px; }
.sib-preview-label { font-size: 12px; color: #7d8fa3; margin: 0 0 10px; text-transform: uppercase; letter-spacing: .08em; font-weight: 700; }
/* the popup picker shows its panel open, in the flow under its field: every setting of the
   calendar is inside it, and a floating card or a phone's bottom sheet would not fit the frame */
body.sib-preview .sib-cal--popup.is-open .sib-panel { position: relative; inset: auto; width: min(480px, 100%); max-height: none; overflow: visible; margin-top: 8px; border-radius: calc(var(--sib-radius) + 6px); }
body.sib-preview .sib-cal--popup.is-open .sib-backdrop { display: none; }
body.sib-preview.sib-panel-open { overflow: visible; }
CSS;
    }

    /** The preview frame's script: live colour / radius updates from the styler, and its height back to it. */
    private static function preview_js() {
        return <<<'JS'
// the styler page pushes colour / radius changes here without a reload
window.addEventListener('message', function (e) {
    if (!e.data || e.data.type !== 'sib-styler-vars') return;
    var r = document.documentElement.style;
    if (e.data.color) { r.setProperty('--sib-accent', e.data.color); r.setProperty('--sib-accent-rgb', e.data.rgb); }
    if (e.data.radius !== undefined) r.setProperty('--sib-radius', e.data.radius + 'px');
    if (e.data.stock) {
        // the stock tokens live on .sib-cal/.sib-fp/.sib-pricing in the stylesheet, so an
        // inline :root property would lose on specificity: write a rule on the same selector,
        // one step stronger, since the stylesheet comes after this rule (in the footer)
        var st = document.getElementById('sib-preview-stock') || document.head.appendChild(Object.assign(document.createElement('style'), { id: 'sib-preview-stock' }));
        var body = '';
        for (var k in e.data.stock) { if (/^#[0-9a-f]{6}$/i.test(e.data.stock[k])) body += k + ':' + e.data.stock[k] + ';'; }
        st.textContent = 'html .sib-cal,html .sib-fp,html .sib-pricing{' + body + '}';
    }
    if (e.data.style) {
        // the calendar and the pricing card above it both carry the style
        document.querySelectorAll('.sib-cal, .sib-pricing').forEach(function (el) {
            el.className = el.className.replace(/\bsib-style-[a-z]+\b/, 'sib-style-' + e.data.style);
        });
    }
    if ((e.data.sameDayFlow !== undefined || e.data.durationChips !== undefined) && window.sibooking && window.sibooking.data) {
        window.sibooking.data.ui = window.sibooking.data.ui || {};
        if (e.data.sameDayFlow !== undefined) window.sibooking.data.ui.sameDayFlow = e.data.sameDayFlow;
        if (e.data.durationChips !== undefined) window.sibooking.data.ui.durationChips = !!e.data.durationChips;
        if (window.SibookingCalendar && typeof window.SibookingCalendar.onStylerFlowChanged === 'function') {
            window.SibookingCalendar.onStylerFlowChanged();
        }
    }
});
// the popup picker opens its panel: the calendar these settings style is inside it
window.addEventListener('load', function () {
    setTimeout(function () {
        var cal = document.querySelector('.sib-cal--popup:not(.is-open)');
        var trigger = cal && cal.querySelector('.sib-trigger');
        if (trigger) { trigger.click(); }
    }, 0);
});
// report the calendar's own height so the frame fits -- never the document's,
// which follows the frame height and would grow without end
var sibLast = 0;
function sibReport() {
    var root = document.getElementById('sib-preview-root');
    // its bottom edge, not its height: the admin bar's margin on <html> sits above it
    var h = root ? Math.ceil(root.getBoundingClientRect().bottom + window.scrollY) + 18 : 0;
    if (h && Math.abs(h - sibLast) > 4) { sibLast = h; parent.postMessage({ type: 'sib-preview-height', height: h }, '*'); }
}
window.addEventListener('load', function () { sibReport(); setInterval(sibReport, 500); });
JS;
    }
}
