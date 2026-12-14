<?php

namespace Sibooking\Model;

/**
 * The date picker and its look: the "Calendar Styler" settings (Settings ->
 * Calendar Styler tab, Admin\CalendarStyler; stored as ACF options).
 *
 * The picker is a guided panel -- start date, start time, end date, end time,
 * one step at a time -- opened from a "Select your dates" field (a floating
 * card on wide screens, a bottom sheet on phones), run by
 * sibookingCalendarUi.js on stock flatpickr 4.6.13. A rental may run *through*
 * an admin closed day, it just cannot start or end on one: the end calendar is
 * a single-date picker with its own range highlight, so a disabled day inside
 * the range is simply not clickable.
 *
 * The product page shows the price as a pricing card (layout "Pricing card"; key `pricing`).
 *
 * Both lists are open: another plugin may register a picker of its own
 * (`sibooking_date_pickers`) or a product page layout (`sibooking_product_layouts`),
 * and renders it; the styler then offers the choice. A stored picker or layout
 * that is not registered on this site falls back to the default.
 */
class CalendarStyle {

    const PICKER_POPUP = 'popup';
    const LAYOUT_PRICING = 'pricing';

    const DEFAULT_STYLE    = 'airy';
    const DEFAULT_COLOR    = '#0274be';
    const DEFAULT_RADIUS   = 10;
    const DEFAULT_INTERVAL = 30;

    const SAME_DAY_AUTO          = 'auto';
    const SAME_DAY_ASK           = 'ask_return_date';
    const DEFAULT_SAME_DAY_FLOW  = self::SAME_DAY_AUTO;
    const DEFAULT_DURATION_CHIPS = true;

    /**
     * The stock badge under a day number ("3 left"), 1.0.3. Everything else in the
     * palette still derives from the main colour; these two pairs do not, because
     * "plenty left" and "nearly gone" have to read as green and amber whatever the
     * brand colour is -- which is exactly why a shop whose site is orange asked to
     * change them. The defaults are the values sibooking-calendar-ui.css has always
     * hard-coded, so an existing site looks identical until it sets one.
     */
    const DEFAULT_OK       = '#166534';
    const DEFAULT_OK_BG    = '#e7f6ec';
    const DEFAULT_LOW      = '#b8560d';
    const DEFAULT_LOW_BG   = '#fef3e7';
    /** Units left at or below which the badge switches to the low-stock pair. */
    const DEFAULT_LOW_STOCK = 2;

    /**
     * The selector the stock palette is declared on in sibooking-calendar-ui.css.
     * It has to be repeated verbatim in the inline block: those tokens are NOT on
     * :root (popup calendars are appended to <body> and the pricing card sits
     * outside .sib-cal, so both need their own copy), and a :root override would
     * lose to the class selector on specificity. Same selector, later in the
     * cascade -- so a theme's own rule on the same selector still wins, and the
     * documented "just set the custom properties yourself" route keeps working.
     */
    const TOKEN_SELECTOR = '.sib-cal,.sib-fp,.sib-pricing';

    /**
     * The date pickers this site can render: key => [ label, help (for the styler),
     * classes (on the picker's wrapper), thumb (image URL for the styler card) ].
     *
     * @return array<string, array{label: string, help: string, classes: string, thumb: string}>
     */
    public static function pickers() {
        $pickers = [
            self::PICKER_POPUP => [
                'label'   => __( 'Popup range picker', 'sales-igniter-rentals-bookings-lite' ),
                'help'    => __( 'The same guided flow, opened from a "Select your dates" field. A floating card on desktop, a bottom sheet on phones.', 'sales-igniter-rentals-bookings-lite' ),
                // the panel shares the guided picker's layout rules (.sib-cal--inline)
                'classes' => 'sib-cal--inline sib-cal--popup',
                'thumb'   => SIBOOKING_URL . 'Assets/admin/img/picker-popup.png',
            ],
        ];
        /**
         * The date pickers the Calendar Styler offers. A plugin that adds one renders it
         * (its template and script) and gives its wrapper classes.
         *
         * @since 1.0.9
         *
         * @param array $pickers key => [ 'label', 'help', 'classes', 'thumb' ]
         */
        return self::registry( apply_filters( 'sibooking_date_pickers', $pickers ), $pickers, [ 'label' => '', 'help' => '', 'classes' => '', 'thumb' => '' ] );
    }

    /**
     * The product page layouts this site can render: key => [ label, help, card ]
     * where `card` means the price is shown as the pricing card.
     *
     * @return array<string, array{label: string, help: string, card: bool}>
     */
    public static function layouts() {
        $layouts = [
            self::LAYOUT_PRICING => [
                'label' => __( 'Pricing card', 'sales-igniter-rentals-bookings-lite' ),
                'help'  => __( 'Only the price display changes: a "From" pricing card with a rate table under the title. The add-to-cart button, quantity and the rest of the page stay as they are.', 'sales-igniter-rentals-bookings-lite' ),
                'card'  => true,
            ],
        ];
        /**
         * The product page layouts the Calendar Styler offers.
         *
         * @since 1.0.9
         *
         * @param array $layouts key => [ 'label', 'help', 'card' => bool ]
         */
        $out = self::registry( apply_filters( 'sibooking_product_layouts', $layouts ), $layouts, [ 'label' => '', 'help' => '', 'card' => true ] );
        foreach ( $out as $key => $def ) {
            $out[ $key ]['card'] = (bool) $def['card'];
        }
        return $out;
    }

    /**
     * The picker and layout a site uses until the styler is saved.
     *
     * @return array{picker: string, layout: string}
     */
    public static function defaults() {
        /**
         * The picker and layout a site uses before its Calendar Styler is saved (each a
         * registered key).
         *
         * @since 1.0.9
         *
         * @param array $defaults [ 'picker' => string, 'layout' => string ]
         */
        $d       = (array) apply_filters( 'sibooking_calendar_style_defaults', [ 'picker' => self::PICKER_POPUP, 'layout' => self::LAYOUT_PRICING ] );
        $pickers = self::pickers();
        $layouts = self::layouts();
        return [
            'picker' => isset( $d['picker'], $pickers[ $d['picker'] ] ) ? (string) $d['picker'] : self::PICKER_POPUP,
            'layout' => isset( $d['layout'], $layouts[ $d['layout'] ] ) ? (string) $d['layout'] : self::LAYOUT_PRICING,
        ];
    }

    /**
     * A registry as a filter returned it: string keys, every property present, and the
     * entries this plugin renders always there.
     */
    private static function registry( $filtered, array $own, array $shape ) {
        $out = [];
        foreach ( is_array( $filtered ) ? $filtered : [] as $key => $def ) {
            if ( is_string( $key ) && '' !== $key && is_array( $def ) ) {
                $out[ $key ] = array_intersect_key( $def + $shape, $shape );
            }
        }
        return $out + $own;
    }

    /** @return array<string, string> picker => label, in menu order */
    public static function pickerLabels() {
        return wp_list_pluck( self::pickers(), 'label' );
    }

    /** @return array<string, string> layout => label, in menu order */
    public static function layoutLabels() {
        return wp_list_pluck( self::layouts(), 'label' );
    }

    /**
     * In-memory overrides used by the Calendar Styler's live preview
     * (Admin\CalendarStyler::preview_page()): the preview page sets these from
     * its query string so the real template renders the not-yet-saved choice.
     * Keys: picker, style, color, radius, slotInterval, showUnitsLeft, lowStock,
     * okColor, okBg, lowColor, lowBg, showSteps, showPrices, layout, label_*.
     */
    public static $preview = [];

    /**
     * The four stock-badge colours: option name => [CSS custom property, default,
     * CalendarStyle::$preview key]. Ordered as they appear in the styler.
     */
    public static function stockColorFields() {
        return [
            'sibooking_calendar_color_ok'     => [ '--sib-ok',      self::DEFAULT_OK,     'okColor' ],
            'sibooking_calendar_color_ok_bg'  => [ '--sib-ok-bg',   self::DEFAULT_OK_BG,  'okBg' ],
            'sibooking_calendar_color_low'    => [ '--sib-warn',    self::DEFAULT_LOW,    'lowColor' ],
            'sibooking_calendar_color_low_bg' => [ '--sib-warn-bg', self::DEFAULT_LOW_BG, 'lowBg' ],
        ];
    }

    /** Labels for the four stock-badge colours. */
    public static function stockColorLabels() {
        return [
            'sibooking_calendar_color_ok'     => __( 'Units left: text', 'sales-igniter-rentals-bookings-lite' ),
            'sibooking_calendar_color_ok_bg'  => __( 'Units left: background', 'sales-igniter-rentals-bookings-lite' ),
            'sibooking_calendar_color_low'    => __( 'Low stock: text', 'sales-igniter-rentals-bookings-lite' ),
            'sibooking_calendar_color_low_bg' => __( 'Low stock: background', 'sales-igniter-rentals-bookings-lite' ),
        ];
    }

    /** Labels for the four skins. */
    public static function styleLabels() {
        return [
            'airy'    => __( 'Airy', 'sales-igniter-rentals-bookings-lite' ),
            'card'    => __( 'Card', 'sales-igniter-rentals-bookings-lite' ),
            'bold'    => __( 'Bold', 'sales-igniter-rentals-bookings-lite' ),
            'classic' => __( 'Classic', 'sales-igniter-rentals-bookings-lite' ),
        ];
    }

    /** Labels for the Date & Time return-date flow setting. */
    public static function sameDayFlowLabels() {
        return [
            self::SAME_DAY_AUTO => __( 'Same day first (automatic)', 'sales-igniter-rentals-bookings-lite' ),
            self::SAME_DAY_ASK  => __( 'Always ask for return date', 'sales-igniter-rentals-bookings-lite' ),
        ];
    }

    public function init() {
        // register the editable labels with WPML / Polylang string translation
        add_action( 'init', [ $this, 'register_label_strings' ], 20 );
    }

    /** option suffix => [default label, description for translators] */
    public static function labelDefaults() {
        return [
            'start'     => __( 'Start Date', 'sales-igniter-rentals-bookings-lite' ),
            'starttime' => __( 'Start Time', 'sales-igniter-rentals-bookings-lite' ),
            'end'       => __( 'End Date', 'sales-igniter-rentals-bookings-lite' ),
            'endtime'   => __( 'End Time', 'sales-igniter-rentals-bookings-lite' ),
        ];
    }

    /**
     * The customer-facing label for a step, as set in the Calendar Styler and
     * translated by WPML (String Translation) or Polylang when present.
     * Filter: sibooking_calendar_label( $label, $key ).
     */
    public function label( $key ) {
        $defaults = self::labelDefaults();
        if ( ! isset( $defaults[ $key ] ) ) {
            return '';
        }
        $value = $this->option( 'sibooking_calendar_label_' . $key, 'label_' . $key );
        $value = is_string( $value ) ? trim( wp_strip_all_tags( $value ) ) : '';
        if ( $value === '' ) {
            $value = $defaults[ $key ];
        }
        // WPML's own string-translation hook, called the way WPML documents it; not a hook of this plugin.
        $value = apply_filters( 'wpml_translate_single_string', $value, 'sibooking', 'Calendar label: ' . $key ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook
        if ( function_exists( 'pll__' ) ) {
            $value = pll__( $value );
        }
        /**
         * A date picker label as shown, after WPML or Polylang translated it.
         *
         * @since 1.0.2
         *
         * @param string $value
         * @param string $key   the label's key
         */
        return apply_filters( 'sibooking_calendar_label', $value, $key );
    }

    /** @return array<string,string> key => label, for the front-end JS */
    public function labels() {
        $out = [];
        foreach ( array_keys( self::labelDefaults() ) as $k ) {
            $out[ $k ] = $this->label( $k );
        }
        return $out;
    }

    /**
     * init: hands the calendar's labels to WPML's or Polylang's string translation. Only when
     * one of them is there to take them (1.0.27): without, it read four settings on every
     * request, the calendar refresh included, for nothing.
     */
    public function register_label_strings() {
        if ( ! has_action( 'wpml_register_single_string' ) && ! function_exists( 'pll_register_string' ) ) {
            return;
        }
        foreach ( array_keys( self::labelDefaults() ) as $k ) {
            $raw = \Sibooking\Model\Config::option( 'sibooking_calendar_label_' . $k );
            $raw = is_string( $raw ) && trim( $raw ) !== '' ? trim( $raw ) : self::labelDefaults()[ $k ];
            // WPML's own string-translation hook, called the way WPML documents it; not a hook of this plugin.
            do_action( 'wpml_register_single_string', 'sibooking', 'Calendar label: ' . $k, $raw ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook
            if ( function_exists( 'pll_register_string' ) ) {
                pll_register_string( 'Calendar label: ' . $k, $raw, 'sibooking' );
            }
        }
    }

    private function option( $name, $previewKey ) {
        if ( array_key_exists( $previewKey, self::$preview ) ) {
            return self::$preview[ $previewKey ];
        }
        return \Sibooking\Model\Config::option( $name );
    }

    /** @return string a registered picker: the saved one, or the default */
    public function getPickerStyle() {
        $pickers = self::pickers();
        $raw     = $this->option( 'sibooking_date_picker_style', 'picker' );
        $value   = is_string( $raw ) && isset( $pickers[ $raw ] ) ? $raw : self::defaults()['picker'];
        /**
         * Lets a theme or plugin choose the picker (per product or per page, say). Only a
         * registered picker is taken.
         *
         * @since 1.0.2
         *
         * @param string $value the picker
         * @param mixed  $raw   the saved value, as stored
         */
        $filtered = apply_filters( 'sibooking_date_picker_style', $value, $raw );
        return is_string( $filtered ) && isset( $pickers[ $filtered ] ) ? $filtered : $value;
    }

    /** @return string a registered product page layout: the saved one, or the default */
    public function getLayout() {
        $layouts = self::layouts();
        $raw     = $this->option( 'sibooking_product_layout', 'layout' );
        $value   = is_string( $raw ) && isset( $layouts[ $raw ] ) ? $raw : self::defaults()['layout'];
        /**
         * Lets a theme or plugin choose the product page layout. Only a registered layout
         * is taken.
         *
         * @since 1.0.2
         *
         * @param string $value the layout
         * @param mixed  $raw   the saved value, as stored
         */
        $filtered = apply_filters( 'sibooking_product_layout', $value, $raw );
        return is_string( $filtered ) && isset( $layouts[ $filtered ] ) ? $filtered : $value;
    }

    /** True when the price is shown as the pricing card (the layout's `card`). */
    public function hasModernPricing() {
        $layouts = self::layouts();
        $layout  = $this->getLayout();
        return isset( $layouts[ $layout ] ) ? $layouts[ $layout ]['card'] : true;
    }

    /** @return string airy | card | bold | classic */
    public function getCalendarStyle() {
        $value = $this->option( 'sibooking_calendar_style', 'style' );
        if ( ! in_array( $value, [ 'airy', 'card', 'bold', 'classic' ], true ) ) {
            $value = self::DEFAULT_STYLE;
        }
        return $value;
    }

    /**
     * The accent: the colour the shop saved in the Calendar Styler; until it saves one, the
     * theme's own (see themeAccent()), then #0274be.
     *
     * @return string a #rrggbb colour
     */
    public function getColor() {
        $stored = get_option( 'options_sibooking_calendar_color', null );
        $saved  = array_key_exists( 'color', self::$preview ) || ( null !== $stored && '' !== $stored );
        $value = $saved ? $this->option( 'sibooking_calendar_color', 'color' ) : self::themeAccent();
        if ( ! is_string( $value ) || ! preg_match( '/^#[0-9a-fA-F]{6}$/', $value ) ) {
            $value = self::DEFAULT_COLOR;
        }
        return strtolower( $value );
    }

    /**
     * The active theme's accent colour, for a shop that never chose one: its palette's
     * `primary`, Astra's `ast-global-color-0`, else `contrast` (Twenty Twenty-Five's buttons).
     * Filterable through `sibooking_default_accent`.
     *
     * @return string|null #rrggbb, or null when the theme names none
     */
    public static function themeAccent() {
        $found = null;
        $hex   = static function ( $c ) {
            return is_string( $c ) && preg_match( '/^#[0-9a-fA-F]{6}$/', $c ) ? strtolower( $c ) : null;
        };
        // themes that keep their accent outside theme.json: Astra's global palette (its
        // theme.json entries are var(--ast-global-color-0)), Storefront's accent colour
        if ( function_exists( 'astra_get_option' ) ) {
            $astra = astra_get_option( 'global-color-palette' );
            $found = $hex( is_array( $astra ) && isset( $astra['palette'][0] ) ? $astra['palette'][0] : null );
        } elseif ( 'storefront' === get_template() ) {
            $found = $hex( get_theme_mod( 'storefront_accent_color', '#7f54b3' ) );
        }
        if ( ! $found && function_exists( 'wp_get_global_settings' ) ) {
            $palette = (array) wp_get_global_settings( [ 'color', 'palette', 'theme' ] );
            foreach ( [ 'primary', 'ast-global-color-0', 'contrast' ] as $slug ) {
                foreach ( $palette as $c ) {
                    if ( is_array( $c ) && ( $c['slug'] ?? '' ) === $slug && is_string( $c['color'] ?? null ) && preg_match( '/^#[0-9a-fA-F]{6}$/', $c['color'] ) ) {
                        $found = strtolower( $c['color'] );
                        break 2;
                    }
                }
            }
        }
        /**
         * The accent a shop that never saved a Calendar Styler colour gets (the theme's,
         * or null for #0274be).
         *
         * @since 1.0.9
         *
         * @param string|null $found #rrggbb from the theme's palette, or null
         */
        $filtered = apply_filters( 'sibooking_default_accent', $found );
        return is_string( $filtered ) && preg_match( '/^#[0-9a-fA-F]{6}$/', $filtered ) ? strtolower( $filtered ) : null;
    }

    /** @return int corner radius in px, 0-24 */
    public function getRadius() {
        $value = $this->option( 'sibooking_calendar_radius', 'radius' );
        if ( $value === null || $value === '' || ! is_numeric( $value ) ) {
            return self::DEFAULT_RADIUS;
        }
        return max( 0, min( 24, (int) $value ) );
    }

    /**
     * The four stock-badge colours, defaults filled in. A value that is not
     * #rrggbb (an empty option, a colour name, anything a filter injected) falls
     * back to its default rather than reaching the stylesheet.
     *
     * @return array<string,string> option name => #rrggbb
     */
    public function getStockColors() {
        $out = [];
        foreach ( self::stockColorFields() as $name => $def ) {
            $value = $this->option( $name, $def[2] );
            $out[ $name ] = is_string( $value ) && preg_match( '/^#[0-9a-fA-F]{6}$/', $value ) ? strtolower( $value ) : $def[1];
        }
        return $out;
    }

    /** @return int units left at or below which the badge turns low-stock, 1-99 */
    public function getLowStock() {
        $value = $this->option( 'sibooking_calendar_low_stock', 'lowStock' );
        if ( $value === null || $value === '' || ! is_numeric( $value ) ) {
            return self::DEFAULT_LOW_STOCK;
        }
        return max( 1, min( 99, (int) $value ) );
    }

    /** @return int minutes between time slot buttons, 5-240 */
    public function getSlotInterval() {
        $value = $this->option( 'sibooking_time_slot_interval', 'slotInterval' );
        if ( $value === null || $value === '' || ! is_numeric( $value ) || (int) $value < 5 ) {
            return self::DEFAULT_INTERVAL;
        }
        return min( 240, (int) $value );
    }

    public function showUnitsLeft() {
        return (bool) $this->option( 'sibooking_calendar_show_units_left', 'showUnitsLeft' );
    }

    /** Price of a one-day rental under each day number. Default off. */
    public function showPrices() {
        return (bool) $this->option( 'sibooking_calendar_show_prices', 'showPrices' );
    }

    /** The progress row (Pick-up date / Pick-up time / Return date / Return time) above the guided picker. Default on. */
    public function showSteps() {
        if ( array_key_exists( 'showSteps', self::$preview ) ) {
            return (bool) self::$preview['showSteps'];
        }
        // raw option: ACF formats an empty true_false to false, which would hide the
        // legend on every site that has never saved the styler
        $v = get_option( 'options_sibooking_calendar_show_steps', null );
        return $v === null || $v === '' ? true : (bool) $v;
    }

    /**
     * Return-date flow for Date & Time rentals: 'auto' (default: jump straight to return
     * time on products with sub-day rates or same-day-only max length, with a 1-click
     * "Different day" switcher) or 'ask_return_date' (classic 4-step flow with a
     * "Return same day" shortcut). A product override wins over the store setting.
     *
     * @param int $productId optional product id (a variation resolves to its parent)
     * @return string auto | ask_return_date
     */
    public function getSameDayFlow( $productId = 0 ) {
        if ( array_key_exists( 'sameDayFlow', self::$preview ) ) {
            $p = (string) self::$preview['sameDayFlow'];
            return in_array( $p, [ self::SAME_DAY_AUTO, self::SAME_DAY_ASK ], true ) ? $p : self::DEFAULT_SAME_DAY_FLOW;
        }
        if ( $productId > 0 ) {
            $subject = \Sibooking\Model\PricingSubject::of( (int) $productId );
            $own     = $subject ? (string) \Sibooking\Model\Config::field( 'sibooking_same_day_flow', $subject ) : '';
            if ( in_array( $own, [ self::SAME_DAY_AUTO, self::SAME_DAY_ASK ], true ) ) {
                return $own;
            }
        }
        $value = (string) \Sibooking\Model\Config::option( 'sibooking_calendar_same_day_flow' );
        return in_array( $value, [ self::SAME_DAY_AUTO, self::SAME_DAY_ASK ], true ) ? $value : self::DEFAULT_SAME_DAY_FLOW;
    }

    /** Quick duration chips above same-day return times. Default on. */
    public function showDurationChips() {
        if ( array_key_exists( 'durationChips', self::$preview ) ) {
            return (bool) self::$preview['durationChips'];
        }
        // raw option: ACF formats an empty true_false to false, which would hide chips
        // on every site that has never saved the styler
        $v = get_option( 'options_sibooking_calendar_duration_chips', null );
        return $v === null || $v === '' ? self::DEFAULT_DURATION_CHIPS : (bool) $v;
    }

    /**
     * What the front-end JS needs; merged into the calendar data as 'ui'.
     *
     * @param int $productId optional product id for per-product calendar flow overrides
     */
    public function getUiData( $productId = 0 ) {
        return [
            'firstDay'      => (int) get_option( 'start_of_week', 0 ),
            'locale'        => $this->getPickerLocale(),
            'lang'          => get_locale(),
            'picker'        => $this->getPickerStyle(),
            'style'         => $this->getCalendarStyle(),
            'color'         => $this->getColor(),
            'radius'        => $this->getRadius(),
            'slotInterval'  => $this->getSlotInterval(),
            'showUnitsLeft' => $this->showUnitsLeft(),
            'lowStock'      => $this->getLowStock(),
            'showSteps'     => $this->showSteps(),
            'showPrices'    => $this->showPrices(),
            'sameDayFlow'   => $this->getSameDayFlow( (int) $productId ),
            'durationChips' => $this->showDurationChips(),
            'layout'        => $this->getLayout(),
            'labels'        => $this->labels(),
        ];
    }

    /**
     * A flatpickr locale object built from WordPress's own translations, so the
     * calendar grid follows the site language (Settings > General) and the week
     * starts on the configured day, with no per-language files to ship. Month and
     * weekday names come from $wp_locale, which WordPress fills from the active
     * language pack; 12/24-hour follows the WooCommerce / WordPress time format.
     */
    public function getPickerLocale() {
        global $wp_locale;
        $weekdaysLong  = [];
        $weekdaysShort = [];
        for ( $i = 0; $i <= 6; $i++ ) {
            $long            = $wp_locale->get_weekday( $i );
            $weekdaysLong[]  = $long;
            $weekdaysShort[] = $wp_locale->get_weekday_abbrev( $long );
        }
        $monthsLong  = [];
        $monthsShort = [];
        for ( $m = 1; $m <= 12; $m++ ) {
            $long          = $wp_locale->get_month( $m );
            $monthsLong[]  = $long;
            $monthsShort[] = $wp_locale->get_month_abbrev( $long );
        }
        $timeFormat = (string) get_option( 'time_format', 'g:i a' );
        return [
            'firstDayOfWeek' => (int) get_option( 'start_of_week', 0 ),
            'weekdays'       => [ 'shorthand' => $weekdaysShort, 'longhand' => $weekdaysLong ],
            'months'         => [ 'shorthand' => $monthsShort, 'longhand' => $monthsLong ],
            'rangeSeparator' => ' ' . __( 'to', 'sales-igniter-rentals-bookings-lite' ) . ' ',
            'time_24hr'      => (bool) preg_match( '/[GH]/', $timeFormat ),
            'amPM'           => [ $wp_locale->get_meridiem( 'am' ), $wp_locale->get_meridiem( 'pm' ) ],
            'scrollTitle'    => __( 'Scroll to increment', 'sales-igniter-rentals-bookings-lite' ),
            'toggleTitle'    => __( 'Click to toggle', 'sales-igniter-rentals-bookings-lite' ),
        ];
    }

    /**
     * The CSS custom properties the skin is built on. Almost everything in
     * sibooking-calendar-ui.css that carries colour derives from --sib-accent, so
     * one colour picker restyles the whole picker; the stock badge is the
     * exception and gets its own four.
     *
     * A colour left at its default is not emitted -- the stylesheet already has
     * it, and the inline block stays two or three declarations long on the sites
     * that never opened the Colour card.
     */
    public function getCssVariables() {
        // Built where it is written, from values held to their type here and now: every
        // colour through sanitize_hex_color() (#rrggbb or the default), the RGB channels
        // and the radius as integers. No option text reaches the stylesheet as it is.
        $color = sanitize_hex_color( $this->getColor() );
        if ( ! $color ) {
            $color = self::DEFAULT_COLOR;
        }
        $rgb = array_map( 'absint', $this->hexToRgb( $color ) );
        $css = sprintf(
            ':root{--sib-accent:%1$s;--sib-accent-rgb:%2$d,%3$d,%4$d;--sib-radius:%5$dpx;}',
            $color,
            $rgb[0],
            $rgb[1],
            $rgb[2],
            absint( $this->getRadius() )
        );
        $stock = $this->getStockColors();
        $vars  = '';
        foreach ( self::stockColorFields() as $name => $def ) {
            $value = sanitize_hex_color( $stock[ $name ] );
            if ( $value && $value !== $def[1] ) {
                $vars .= $def[0] . ':' . $value . ';';
            }
        }
        return '' === $vars ? $css : $css . self::TOKEN_SELECTOR . '{' . $vars . '}';
    }

    /** @return int[] [r,g,b] */
    public function hexToRgb( $hex ) {
        $hex = ltrim( $hex, '#' );
        return [ hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) ];
    }

    /** CSS class list for the picker wrapper, e.g. "sib-cal sib-cal--inline sib-cal--popup sib-style-airy sib-layout-pricing". */
    public function getWrapperClasses() {
        $pickers = self::pickers();
        $picker  = $this->getPickerStyle();
        $own     = isset( $pickers[ $picker ] ) && '' !== trim( $pickers[ $picker ]['classes'] ) ? trim( $pickers[ $picker ]['classes'] ) : 'sib-cal--' . sanitize_html_class( $picker );
        return 'sib-cal ' . $own . ' sib-style-' . $this->getCalendarStyle() . ' sib-layout-' . sanitize_html_class( $this->getLayout() );
    }
}
