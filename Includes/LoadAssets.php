<?php

namespace Sibooking\Includes;

use Sibooking\Model\DisabledDates;

class LoadAssets {

    public function init() {
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_styles' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_scripts' ] );

        add_action( 'wp_enqueue_scripts', [ $this,  'enqueue_frontend_styles'] );
        add_action( 'wp_enqueue_scripts', [ $this,  'enqueue_frontend_scripts'] );
        // Secure Custom Fields' acf_enqueue_scripts() also queues its block-editor
        // bindings script, which calls /wp/v2/users/me and 401s for every visitor;
        // the storefront never needs it
        add_action( 'wp_enqueue_scripts', static function () { wp_dequeue_script( 'scf-bindings' ); }, 100 );

        add_filter( 'woocommerce_composite_script_dependencies', [ $this, 'addComposite'] );
        add_filter( 'woocommerce_screen_ids', [$this, 'addScreen'] );
        add_filter( 'admin_body_class', [$this, 'admin_body_class'] );
    }

    /**
     * What marks a screen as one of this design system's: a screen id containing one of
     * these, or a `?page=` slug starting with one. This plugin's own is 'sibooking'; a plugin
     * whose screens share the design system adds its own.
     *
     * @return string[]
     */
    public static function screen_needles() {
        /**
         * Screen-id / page-slug prefixes that get the admin design system.
         *
         * @since 1.0.9
         *
         * @param string[] $needles this plugin's 'sibooking' first
         */
        $needles = (array) apply_filters( 'sibooking_admin_screen_needles', [ 'sibooking' ] );
        return array_values( array_filter( array_map( 'strval', $needles ), 'strlen' ) );
    }

    /**
     * The options pages that get the settings shell (tabs, sticky save bar): this plugin's
     * Rentals > Settings, and what another plugin adds.
     *
     * @return string[]
     */
    public static function settings_pages() {
        /**
         * Options page slugs that get the settings shell.
         *
         * @since 1.0.9
         *
         * @param string[] $pages this plugin's 'sibooking-settings' first
         */
        $pages = (array) apply_filters( 'sibooking_admin_settings_pages', [ 'sibooking-settings' ] );
        return array_values( array_filter( array_map( 'strval', $pages ), 'strlen' ) );
    }

    /**
     * True on the plugin's own admin screens (menu pages, the ACF options page, and
     * what `sibooking_admin_screen_needles` / `sibooking_is_admin_screen` add). Used to
     * scope the admin stylesheet and body classes.
     */
    public function is_sibooking_screen() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ( ! $screen ) {
            return false;
        }
        // another plugin's screens may share this design system (`sibooking_admin_screen_needles`)
        foreach ( self::screen_needles() as $needle ) {
            if ( strpos( $screen->id, $needle ) !== false ) {
                return true;
            }
            // Read-only screen detection (which admin page this is, sanitised); nothing is saved.
            if ( isset( $_GET['page'] ) && strpos( sanitize_text_field( wp_unslash( $_GET['page'] ) ), $needle ) === 0 ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection
                return true;
            }
        }
        /**
         * Lets a site opt other screens into the design system.
         *
         * @since 1.0.2
         */
        return (bool) apply_filters( 'sibooking_is_admin_screen', false, $screen );
    }

    public function admin_body_class( $classes ) {
        if ( $this->is_sibooking_screen() && AdminUi::is_modern() ) {
            // sib-pending keeps the content invisible until sibooking-admin.js has built the
            // shells (no flash of the unstyled page); the stylesheet reveals it on its own
            // after 1.2s should the script never run
            $classes .= ' sib-admin sib-pending';
            // the ACF options pages that get the settings shell (tabs, sticky save bar)
            // Read-only screen detection (which admin page this is, sanitised); nothing is saved.
            if ( isset( $_GET['page'] ) && in_array( sanitize_text_field( wp_unslash( $_GET['page'] ) ), self::settings_pages(), true ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection
                $classes .= ' sib-settings-page';
            }
        }
        return $classes;
    }

    public function addScreen($screenids){
        // screen ids are derived from the top-level menu title ("Rentals" → rentals_page_…);
        // the old "Bookings & Tours" ids stay so a customised menu title keeps working
        foreach ( [ 'rentals', 'bookings-tours' ] as $menu ) {
            $screenids[] = $menu . '_page_sibooking-bookings-edit';
        }
        // pages registered with an empty parent (booking edit, tools, testing and the add-ons'
        // hidden pages) get the "admin_page_" prefix instead, and the booking form's product
        // search needs WooCommerce's enhanced select on that id
        foreach ( \Sibooking\Admin\AdminMenu::hidden_submenus() as $slug ) {
            $screenids[] = 'admin_page_' . $slug;
        }
        /**
         * Add-ons register their own pages (send, return, serial edit) as WooCommerce screens here.
         *
         * @since 1.0.2
         */
        return apply_filters( 'sibooking_woocommerce_screen_ids', $screenids );
    }

    /**
     * FullCalendar's locale code for a WordPress locale, or '' when FullCalendar should
     * stay in English (en_US, or a language it has no file for). Lowercase with a hyphen
     * (pt_BR -> pt-br, en_GB -> en-gb), falling back to the language alone (fr_BE -> fr);
     * only codes with a file in Assets/admin/js/fullcalendar/locales/ are returned.
     *
     * @param string $locale e.g. determine_locale()
     * @return string
     */
    public static function fullcalendar_locale( $locale ) {
        $locale = strtolower( (string) $locale );
        if ( '' === $locale || 'en_us' === $locale || 'en' === $locale ) {
            return '';
        }
        $dir = SIBOOKING_PLUGIN_ROOT . 'Assets/admin/js/fullcalendar/locales/';
        foreach ( array_unique( [ str_replace( '_', '-', $locale ), strtok( $locale, '_-' ) ] ) as $code ) {
            if ( preg_match( '/^[a-z]{2,3}(-[a-z]{2,4})?$/', $code ) && is_file( $dir . $code . '.js' ) ) {
                return $code;
            }
        }
        return '';
    }

    /**
     * flatpickr's RTL corrections, enqueued only on a right-to-left site.
     *
     * flatpickr 4.6.13 does not support RTL: its stylesheet hard-codes
     * `direction: ltr` on `.flatpickr-calendar` and its JS has no `rtl` option,
     * so the calendar stays left-to-right inside an otherwise mirrored page.
     * Everything this plugin owns is written in logical properties and needs no
     * second stylesheet; this one exists purely to correct vendored CSS we do
     * not edit. On an LTR site nothing is enqueued, so it cannot regress one.
     *
     * Call it after whichever flatpickr stylesheet the screen loaded, passing
     * that handle so the override always wins the cascade.
     *
     * @param string $after handle of the flatpickr stylesheet already enqueued
     * @return void
     */
    public static function flatpickr_rtl( $after = 'flatpickr-css', $enqueue = true ) {
        if ( ! is_rtl() ) {
            return;
        }
        $rel  = self::served( 'Assets/public/css/sibooking-flatpickr-rtl.css' );
        $file = dirname( __FILE__, 2 ) . '/' . $rel;
        wp_register_style(
            'sibooking-flatpickr-rtl',
            SIBOOKING_URL . $rel,
            [ $after ],
            SIBOOKING_VERSION . ( file_exists( $file ) ? '.' . filemtime( $file ) : '' ),
            'all'
        );
        if ( $enqueue ) {
            wp_enqueue_style( 'sibooking-flatpickr-rtl' );
        } else {
            self::$frontHandles['style']['sibooking-flatpickr-rtl'] = 'sibooking-flatpickr-rtl'; // enqueued with the rest when a calendar renders
        }
    }

    /**
     * The file to serve for one of this plugin's storefront scripts or stylesheets (FE-01):
     * the minified copy the release build writes next to it (tools/minify-assets.sh:
     * `x.min.js`, `x.min.css`), or the readable source when SCRIPT_DEBUG is on or there is
     * no copy (a git checkout has none; only the sources are committed, and both ship).
     *
     * @param string      $rel   path from the plugin folder, e.g. 'Assets/public/js/variation.js'
     * @param bool|null   $debug SCRIPT_DEBUG when null
     * @param string|null $root  the plugin folder when null
     * @return string the path from the plugin folder to serve
     */
    public static function served( $rel, $debug = null, $root = null ) {
        $rel   = ltrim( (string) $rel, '/' );
        $debug = null === $debug ? ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) : (bool) $debug;
        $min   = preg_replace( '/(?<!\.min)\.(js|css)$/', '.min.$1', $rel );
        if ( $debug || $min === $rel ) {
            return $rel;
        }
        $root = null === $root ? dirname( __FILE__, 2 ) : rtrim( $root, '/' );
        return is_readable( $root . '/' . $min ) ? $min : $rel;
    }

    /** The URL of served( $rel ). */
    public static function url( $rel ) {
        return SIBOOKING_URL . self::served( $rel );
    }

    public function fileVersion($filepath){
        $mode = \Sibooking\Model\Config::option( 'sibooking_mode' );
        if($mode == 'Developer'){
            return filemtime(dirname(__FILE__, 2) . $filepath);
        } else if ($mode == 'Production'){
            // version + file time: static assets are commonly served with a year-long cache, and a
            // redeploy without a version bump left browsers on the old CSS/JS
            $file = dirname(__FILE__, 2) . $filepath;
            return SIBOOKING_VERSION . ( file_exists( $file ) ? '.' . filemtime( $file ) : '' );
        }
    }

    /**
     * Hands a script's wp.i18n strings to WordPress: it prints the matching
     * Languages/sales-igniter-rentals-bookings-lite-<locale>-<md5>.json inline before the script (see
     * Includes\Translations for how the md5 is kept right in the bundled layout).
     * Every handle whose JS calls __() / _n() must come through here.
     */
    private function translate( ...$handles ) {
        foreach ( $handles as $handle ) {
            wp_set_script_translations( $handle, 'sales-igniter-rentals-bookings-lite', SIBOOKING_PLUGIN_ROOT . 'Languages' );
        }
    }

    /** The admin page slug of the current request, for the screens this plugin registers by slug. */
    private function page() {
        // Read-only screen detection (which admin page this is, sanitised); nothing is saved.
        return isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection
    }

    /**
     * Is this request one of the plugin's own pages? By the `page` query argument
     * or, when a caller set the screen without a request (tests, admin-ajax), by
     * the screen id WordPress derives from it: `<menu>_page_<slug>`.
     */
    private function is_page( $slug ) {
        if ( $this->page() === $slug ) {
            return true;
        }
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        return $screen && is_string( $screen->id ) && substr( $screen->id, -strlen( '_page_' . $slug ) ) === '_page_' . $slug;
    }

    /** Rentals > Reports on its Inventory tab (another tab is another plugin's report, with its own scripts). */
    private function is_inventory_report() {
        return $this->is_page( \Sibooking\Admin\AdminMenu::PARENT ) && 'inventory' === \Sibooking\Admin\AdminMenu::report_tab();
    }

    /** The WooCommerce order edit screen, post type or HPOS. */
    private function is_order_screen() {
        return self::is_order_edit_screen();
    }

    /**
     * The WooCommerce order edit (or new order) screen, post type or HPOS -- not the orders
     * list: HPOS gives the list and the editor the same screen id, `action` tells them apart.
     */
    public static function is_order_edit_screen() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen ) {
            return false;
        }
        if ( 'shop_order' === $screen->id ) {
            return true;
        }
        $hpos = [ 'woocommerce_page_wc-orders' ];
        if ( function_exists( 'wc_get_page_screen_id' ) ) {
            $hpos[] = wc_get_page_screen_id( 'shop-order' );
        }
        if ( ! in_array( $screen->id, $hpos, true ) ) {
            return false;
        }
        // Read-only screen detection (which admin page this is, sanitised); nothing is saved.
        $action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection
        return in_array( $action, [ 'edit', 'new' ], true );
    }

    /**
     * Admin styles. Every handle is *registered* on every screen -- registering
     * prints nothing, and the add-ons name these handles as dependencies -- but a
     * stylesheet is *enqueued* only on the screens that use it, so nothing here
     * reaches the rest of the dashboard.
     */
    public function enqueue_admin_styles() {
        wp_register_style('sibooking-css-admin', SIBOOKING_URL . 'Assets/admin/css/sirent-admin.css', array(), $this->fileVersion('/Assets/admin/css/sirent-admin.css'), 'all');
        wp_register_style('fullcalendar', SIBOOKING_URL . 'Assets/admin/css/fullcalendar/main.css', array(), $this->fileVersion('/Assets/admin/css/fullcalendar/main.css'), 'all');
        wp_register_style('modal', SIBOOKING_URL . 'Assets/admin/css/modal.css', array(), $this->fileVersion('/Assets/admin/css/modal.css'), 'all');
        wp_register_style('datatable', SIBOOKING_URL . 'Assets/admin/css/datatables.css', array(), $this->fileVersion('/Assets/admin/css/datatables.css'), 'all');
        // the admin design system: enqueued on this plugin's screens below; registered
        // everywhere so a plugin with an editor on another screen can use it
        wp_register_style('sibooking-admin-ui', SIBOOKING_URL . 'Assets/admin/css/sibooking-admin.css', array(), $this->fileVersion('/Assets/admin/css/sibooking-admin.css'), 'all');

        if ( $this->is_sibooking_screen() ) {
            wp_enqueue_style('sibooking-css-admin');
            // the admin design system, only on our own screens (scoped by body.sib-admin too)
            // users who switched to the classic UI get a small stylesheet that keeps the
            // rebuilt screens' markup laid out in plain WordPress style instead
            if ( AdminUi::is_modern() ) {
                wp_enqueue_style('sibooking-admin-ui');
            } else {
                wp_enqueue_style('sibooking-admin-classic', SIBOOKING_URL . 'Assets/admin/css/sibooking-admin-classic.css', array('sibooking-css-admin'), $this->fileVersion('/Assets/admin/css/sibooking-admin-classic.css'), 'all');
            }
        }

        if ( $this->is_page( 'sibooking-calendar-report' ) ) {
            wp_enqueue_style('fullcalendar');
            wp_enqueue_style('modal');
        }
        if ( $this->is_inventory_report() ) {
            wp_enqueue_style('datatable');
            wp_enqueue_style('modal');
        }

        if ( $this->is_order_screen() ) {
            // the "Dates for items you add" box (Includes\AdminOrder): the date picker's skin
            wp_enqueue_style('flatpickr-css', SIBOOKING_URL . 'Assets/public/css/flatpickr-4.6.13.css', array(), '4.6.13', 'all');
            wp_enqueue_style('sibooking-calendar-ui', SIBOOKING_URL . 'Assets/public/css/sibooking-calendar-ui.css', array('flatpickr-css'), $this->fileVersion('/Assets/public/css/sibooking-calendar-ui.css'), 'all');
            wp_add_inline_style('sibooking-calendar-ui', wp_strip_all_tags((new \Sibooking\Model\CalendarStyle())->getCssVariables()));
            wp_add_inline_style('sibooking-calendar-ui', self::ORDER_DATES_BOX_CSS);
            self::flatpickr_rtl( 'sibooking-calendar-ui' );
        }
    }

    /**
     * The order screen's "Dates for items you add" box must not clip its date picker. On
     * WordPress 7+ WooCommerce rounds the order screen's boxes and clips them
     * (`.wc-wp-version-gte-70.woocommerce_page_wc-orders .postbox { overflow: hidden }`, the same
     * on the post-type screen). The box's picker opens as a popup below its trigger, taller and
     * wider than the box, so it was cut to the box's height, and moving the focus into the
     * calendar scrolled the box to the middle of the month: no month header, no first week, the
     * left edge cut, and the rest of the box an empty white area (the owner, 2026-10-12).
     */
    const ORDER_DATES_BOX_CSS = '#sibooking_booking_calendar.postbox{overflow:visible}';

    /** Admin scripts: registered everywhere, enqueued per screen (see enqueue_admin_styles()). */
    public function enqueue_admin_scripts() {
        wp_register_script('modal', SIBOOKING_URL . 'Assets/admin/js/modal.js', ['jquery'], $this->fileVersion('/Assets/admin/js/modal.js'), false);
        // shared behaviours for the redesigned admin screens (popover, selection bar,
        // settings shell); other sibooking scripts depend on this handle
        wp_register_script('sibooking-admin', SIBOOKING_URL . 'Assets/admin/js/sibooking-admin.js', ['jquery'], $this->fileVersion('/Assets/admin/js/sibooking-admin.js'), false);
        wp_localize_script('sibooking-admin', 'sibookingAdminL10n', [
            'sections'      => __( 'Sections', 'sales-igniter-rentals-bookings-lite' ),
            'storeDefaults' => __( 'store-wide defaults · products can override', 'sales-igniter-rentals-bookings-lite' ),
            'logoUrl'       => SIBOOKING_URL . 'Assets/admin/img/sales-igniter-logo.png',
            'noChanges'     => __( 'No unsaved changes', 'sales-igniter-rentals-bookings-lite' ),
            /* translators: %d: number of unsaved changes */
            'unsaved'       => __( '%d unsaved change(s)', 'sales-igniter-rentals-bookings-lite' ),
            'unsavedOther'  => __( 'This button saves only this part of the page. Your other unsaved changes on this page will be lost. Save anyway?', 'sales-igniter-rentals-bookings-lite' ),
        ]);
        wp_register_script('loadingoverlay', SIBOOKING_URL . 'Assets/admin/js/loadingoverlay.js', array('jquery'), $this->fileVersion('/Assets/admin/js/loadingoverlay.js'), false);
        wp_register_script('fullcalendar', SIBOOKING_URL . 'Assets/admin/js/fullcalendar/main.js', array('jquery'), $this->fileVersion('/Assets/admin/js/fullcalendar/main.js'), false);
        // month and weekday names of the Bookings Calendar follow the site language:
        // FullCalendar ships one file per locale, loaded after the library and before our script
        $fcLocale = self::fullcalendar_locale( determine_locale() );
        if ( '' !== $fcLocale ) {
            wp_register_script('fullcalendar-locale', SIBOOKING_URL . 'Assets/admin/js/fullcalendar/locales/' . $fcLocale . '.js', array('fullcalendar'), $this->fileVersion('/Assets/admin/js/fullcalendar/locales/' . $fcLocale . '.js'), false);
        }
        // clipboard.js ships with WordPress core: alias our historical handle to it
        wp_register_script('sibookingclipboard', false, ['clipboard'], SIBOOKING_VERSION, false);
        wp_register_script('sibooking-fullcalendar', SIBOOKING_URL . 'Assets/admin/js/sibooking-fullcalendar.js', array('jquery', 'fullcalendar', 'loadingoverlay', 'modal', 'moment', 'sibooking-admin', 'wp-i18n', 'sibookingclipboard'), $this->fileVersion('/Assets/admin/js/sibooking-fullcalendar.js'), false);
        $this->translate('sibooking-fullcalendar');
        wp_localize_script('sibooking-fullcalendar', 'sibookingFullCalendarL10n', [
            'locale'   => '' !== $fcLocale ? $fcLocale : 'en',
            'firstDay' => (int) get_option( 'start_of_week', 0 ),
        ]);
        wp_register_script('datatables', SIBOOKING_URL . 'Assets/admin/js/datatables.js', array('jquery'), $this->fileVersion('/Assets/admin/js/datatables.js'), false);
        wp_register_script('inventoryreport', SIBOOKING_URL . 'Assets/admin/js/InventoryReport.js', array('jquery', 'datatables', 'moment', 'sibooking-admin', 'wp-i18n'), $this->fileVersion('/Assets/admin/js/InventoryReport.js'), false);
        $this->translate('inventoryreport');

        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

        if ( $this->is_sibooking_screen() ) {
            // the report and list screens render ACF fields of their own (filters, the booking form)
            acf_enqueue_scripts();
            wp_enqueue_script('sibooking-admin');
            wp_enqueue_script('loadingoverlay');
            wp_enqueue_script('sibookingclipboard');
        }

        if ( $this->is_page( 'sibooking-calendar-report' ) ) {
            // the locale file is enqueued in its own right, ahead of our script, so it
            // prints between the library and the calendar code whatever the deps resolve to
            if ( '' !== $fcLocale ) {
                wp_enqueue_script('fullcalendar-locale');
            }
            wp_enqueue_script('sibooking-fullcalendar');
        }
        if ( $this->is_inventory_report() ) {
            wp_enqueue_script('inventoryreport');
            wp_enqueue_script('modal');
        }

        if ( $this->is_order_screen() ) {
            wp_enqueue_script('loadingoverlay');

            // the "Dates for items you add" box (Includes\AdminOrder): the date picker, as on the
            // storefront -- flatpickr 4.6.13, the rules engine, the picker and its skin
            wp_enqueue_script('sibookingFlatpickrbase', SIBOOKING_URL . 'Assets/public/js/flatpickr-4.6.13.js', [], '4.6.13', false);
            wp_enqueue_script('sibookingCalendarRules', SIBOOKING_URL . 'Assets/public/js/sibookingCalendarRules.js', array('moment'), $this->fileVersion('/Assets/public/js/sibookingCalendarRules.js'), false);
            wp_enqueue_script('sibookingFlatpickr', SIBOOKING_URL . 'Assets/public/js/sibookingCalendarUi.js', array('jquery', 'moment', 'loadingoverlay', 'wp-i18n', 'sibookingFlatpickrbase', 'sibookingCalendarRules'), $this->fileVersion('/Assets/public/js/sibookingCalendarUi.js'), false);
            $this->translate('sibookingFlatpickr');
            wp_add_inline_script('sibookingFlatpickr', self::pickerStartedScript(), 'after');

            // No variation.js here: it drives the storefront's variation form and depends on
            // WooCommerce's 'wc-add-to-cart-variation', which is registered on the front end
            // only. On the order screen the missing dependency meant the script never loaded,
            // and WordPress 6.9.1+ prints a "called incorrectly" notice for it.

            wp_enqueue_script('sibooking-ajaxq', SIBOOKING_URL . 'Assets/public/js/ajaxq.js', array('jquery', 'sibookingFlatpickr', 'moment', 'loadingoverlay', 'wp-i18n'), $this->fileVersion('/Assets/public/js/ajaxq.js'), false);
            $this->translate('sibooking-ajaxq');

            // A full-page cache stores sibooking.data with the page, so the availability, the
            // date limits, the session dates and the nonce in it are as old as the cache entry.
            // This refetches that half on load; see Assets/public/js/sibooking-fresh.js.
            wp_enqueue_script('sibooking-fresh', SIBOOKING_URL . 'Assets/public/js/sibooking-fresh.js', array('jquery', 'moment', 'sibookingFlatpickr'), $this->fileVersion('/Assets/public/js/sibooking-fresh.js'), true);
            wp_localize_script('sibooking-fresh', 'sibookingFresh', [
                /**
                 * Whether the calendar refetches its volatile data after the page loads.
                 * Turn it off on a store with no page cache to save one small request per
                 * product view: add_filter( 'sibooking_refresh_calendar_data', '__return_false' );
                 *
                 * @since 1.0.2
                 *
                 * @param bool $enabled
                 */
                'enabled' => (bool) apply_filters( 'sibooking_refresh_calendar_data', true ),
            ]);

            wp_enqueue_script('sibookingAdminorder', SIBOOKING_URL . 'Assets/admin/js/sibookingAdminorder.js', array('jquery', 'wp-i18n'), $this->fileVersion('/Assets/admin/js/sibookingAdminorder.js'), false);
            $this->translate('sibookingAdminorder');
        }
    }

    /**
     * Whether this storefront page renders a booking calendar and needs the picker's
     * scripts and styles (review finding PERF-01). They used to load on EVERY page of
     * every store -- flatpickr, the ~1,600-line picker, rules, guests, the fresh-data
     * refresh, loadingoverlay, ACF's input bundle and the render-blocking CSS.
     *
     * Yes on a rental product's page (a variable, composite or bundle rental included),
     * on a grouped product's page whose children are rentals (Includes\GroupedRentals),
     * on a post or page whose content carries the calendar shortcode, and on one that holds
     * a rental's booking form through WooCommerce's `[product_page]` (a rental theme's
     * homepage, say: rentalProductPageIn()). Not on a
     * composite, bundle or variable product that is not a rental: no calendar renders
     * there, so the scripts would only run without their sibooking.data (up to 1.0.12
     * they did, and bundle.js stopped the bundle's own script with "sibooking is not
     * defined"). Everywhere else the assets are only REGISTERED, so an add-on
     * that depends on a handle still gets it, and the calendar template enqueues them
     * itself when it renders somewhere this could not foresee (a widget, a page
     * builder, a theme template): see ensure_frontend_assets(). A page builder that
     * wants them in the head can say so with the `sibooking_enqueue_frontend_assets` filter.
     *
     * @return bool
     */
    public static function frontend_assets_needed() {
        $needed = false;
        if ( function_exists( 'is_product' ) && is_product() ) {
            $product = wc_get_product( get_queried_object_id() );
            $needed  = $product && ( sibooking_is_booking( $product ) || GroupedRentals::isRentalGroup( $product ) );
        }
        if ( ! $needed && is_singular() ) {
            $post   = get_post();
            $needed = $post && ( has_shortcode( (string) $post->post_content, CalendarShortcode::TAG ) || self::rentalProductPageIn( (string) $post->post_content ) );
        }
        /**
         * Whether the booking calendar's scripts and styles load on this storefront page.
         * The calendar template loads them anyway when it renders, in the footer.
         *
         * @since 1.0.9
         *
         * @param bool $needed a rental product page, or content with the calendar shortcode
         */
        return (bool) apply_filters( 'sibooking_enqueue_frontend_assets', $needed );
    }

    /**
     * Whether content holds a rental's booking form through WooCommerce's `[product_page]`
     * (by id or sku; a variation's sku counts for its product). Without this the calendar
     * still renders there, but its stylesheets would only arrive in the footer (a classic
     * theme prints the content after the head), so the form showed unstyled first.
     *
     * @param string $content post content
     * @return bool
     */
    public static function rentalProductPageIn( $content ) {
        $content = (string) $content;
        if ( false === strpos( $content, '[product_page' ) || ! function_exists( 'wc_get_product' ) || ! preg_match_all( '/' . get_shortcode_regex( [ 'product_page' ] ) . '/', $content, $found, PREG_SET_ORDER ) ) {
            return false;
        }
        foreach ( $found as $m ) {
            if ( '[' === $m[1] && ']' === $m[6] ) {
                continue; // [[product_page]] prints the shortcode, it does not run it
            }
            $atts = shortcode_parse_atts( $m[3] );
            $atts = is_array( $atts ) ? $atts : [];
            $id   = absint( $atts['id'] ?? 0 );
            if ( ! $id && ! empty( $atts['sku'] ) ) {
                $id = (int) wc_get_product_id_by_sku( sanitize_text_field( (string) $atts['sku'] ) );
            }
            $product = $id ? wc_get_product( $id ) : null;
            if ( $product && $product->get_parent_id() && $product->is_type( 'variation' ) ) {
                $product = wc_get_product( $product->get_parent_id() );
            }
            if ( $product && ( sibooking_is_booking( $product ) || GroupedRentals::isRentalGroup( $product ) ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The calendar is rendering: make sure its assets load, even on a page
     * frontend_assets_needed() said no to (they are then printed in the footer).
     *
     * @param \WC_Product|null $product the product whose calendar renders (null: every script, as
     *                                  before; a simple rental's leaves out KIND_SCRIPTS)
     */
    public static function ensure_frontend_assets( $product = null ) {
        foreach ( self::$frontHandles['style'] as $handle ) {
            wp_enqueue_style( $handle );
        }
        // the calendar of one product: the scripts of other kinds of product stay out (KIND_SCRIPTS)
        $kinds = null === $product || self::kindScriptsNeeded( $product );
        foreach ( self::$frontHandles['script'] as $handle ) {
            if ( $kinds || ! in_array( $handle, self::KIND_SCRIPTS, true ) ) {
                wp_enqueue_script( $handle );
            }
        }
        /**
         * The calendar is rendering on this page: a plugin that adds to the calendar
         * enqueues its own scripts and styles here (they are then printed in the footer
         * when the page did not ask for them up front).
         *
         * @since 1.0.9
         */
        do_action( 'sibooking_frontend_assets_ensure' );
    }

    /** @var bool whether this request enqueues what it registers (frontend_assets_needed()) */
    private $enqueueFront = true;

    /** @var bool a simple rental's own page: KIND_SCRIPTS are registered, not enqueued */
    private $leaveOutKinds = false;

    /**
     * Storefront scripts that only some kinds of product use: variation.js a variable product's
     * form (it brings WooCommerce's add-to-cart-variation), bundle.js a bundle's (it brings
     * Product Bundles' own scripts) and sibooking-selection the parts of a bundle or a composite.
     * A simple rental's page leaves them out: six files and some 90 KB of script on most rental
     * pages (speed audit 2026-11-12). They stay registered, so a script that depends on one
     * still gets it, and every other page loads them as before.
     */
    const KIND_SCRIPTS = [ 'sibookingVariation', 'sibookingBundle', 'sibooking-selection' ];

    /**
     * Whether the calendar of $product needs KIND_SCRIPTS: yes unless it is a simple product.
     *
     * @param \WC_Product|null $product
     * @return bool
     */
    public static function kindScriptsNeeded( $product ) {
        $needed = ! ( $product instanceof \WC_Product && $product->is_type( 'simple' ) );
        /**
         * Whether a product's calendar loads the scripts only variable, bundle and composite
         * products use (variation.js, bundle.js and the parts selection, LoadAssets::KIND_SCRIPTS).
         * A simple product's page leaves them out; return true to load them there too (a theme
         * that shows another product's booking form on it, say).
         *
         * @since 1.0.26
         *
         * @param bool             $needed  false for a simple product
         * @param \WC_Product|null $product the product whose calendar renders
         */
        return (bool) apply_filters( 'sibooking_kind_scripts_needed', $needed, $product );
    }

    /** @var array{style: string[], script: string[]} the storefront handles registered this request */
    private static $frontHandles = [ 'style' => [], 'script' => [] ];

    /**
     * Registers a storefront stylesheet (served(): the minified copy in a release build).
     *
     * @param string      $rel path from the plugin folder
     * @param string|null $ver fileVersion() of the served file when null
     */
    private function frontStyle( $handle, $rel, $deps = [], $ver = null, $media = 'all' ) {
        $served = self::served( $rel );
        wp_register_style( $handle, SIBOOKING_URL . $served, $deps, null === $ver ? $this->fileVersion( '/' . $served ) : $ver, $media );
        self::$frontHandles['style'][ $handle ] = $handle;
        if ( $this->enqueueFront ) {
            wp_enqueue_style( $handle );
        }
    }

    /**
     * Removes the calendar template's "Loading the booking calendar" line once a picker
     * has built itself (review JS-02). The picker builds itself on window load; this checks
     * one tick after every load handler has run, so it works printed before the picker
     * script (the storefront: an 'after' script would stop WordPress deferring it) or after
     * it, and needs no jQuery. When a theme error stops the picker first, the line stays,
     * and after a few seconds says to reload -- instead of empty date fields nobody can fill.
     *
     * @return string
     */
    public static function pickerStartedScript() {
        return "window.addEventListener('load',function(){setTimeout(function(){if(window.SibookingCalendar){document.querySelectorAll('.sib-js-loading').forEach(function(l){l.remove();});}},0);});";
    }

    /**
     * How the storefront scripts load (FE-01): in the footer, deferred, so they never hold
     * up the first render. WordPress loads one blocking again when a script that depends on
     * it is blocking or it carries an 'after' inline script, so an add-on's own script
     * still runs in order; the handles and globals stay as they were (the JS contract).
     */
    const FRONT_SCRIPT_ARGS = [ 'in_footer' => true, 'strategy' => 'defer' ];

    /**
     * Registers a storefront script (served(): the minified copy in a release build).
     *
     * @param string      $rel path from the plugin folder
     * @param string|null $ver fileVersion() of the served file when null
     */
    private function frontScript( $handle, $rel, $deps = [], $ver = null ) {
        $served = self::served( $rel );
        wp_register_script( $handle, SIBOOKING_URL . $served, $deps, null === $ver ? $this->fileVersion( '/' . $served ) : $ver, self::FRONT_SCRIPT_ARGS );
        self::$frontHandles['script'][ $handle ] = $handle;
        if ( $this->enqueueFront && ! ( $this->leaveOutKinds && in_array( $handle, self::KIND_SCRIPTS, true ) ) ) {
            wp_enqueue_script( $handle );
        }
    }

    public function enqueue_frontend_styles() {
        $this->enqueueFront = self::frontend_assets_needed();


            $this->frontStyle('sibooking-css-public', 'Assets/public/css/sirent-public.css');

            $calendarStyle = new \Sibooking\Model\CalendarStyle();
            // flatpickr 4.6.13's stock stylesheet + the styler skin on top of it
            $this->frontStyle('flatpickr-css', 'Assets/public/css/flatpickr-4.6.13.css', array(), '4.6.13');

            $this->frontStyle('sibooking-calendar-ui', 'Assets/public/css/sibooking-calendar-ui.css', array('flatpickr-css'));

            wp_add_inline_style('sibooking-calendar-ui', wp_strip_all_tags($calendarStyle->getCssVariables()));

            self::flatpickr_rtl( 'sibooking-calendar-ui', $this->enqueueFront );

            // the pricing card of a rental in a product grid (shop, categories, related
            // products, product blocks): its stylesheet, even where no calendar renders
            if ( ! $this->enqueueFront && self::pricing_card_assets_needed() ) {
                wp_enqueue_style( 'sibooking-calendar-ui' );
            }

    }

    /**
     * Whether this storefront page shows product grids, where a rental's price is its
     * loop pricing card (Includes\Price::pricingCardHtml()): the shop, a product category
     * or tag, a product page (its related products) and content with product blocks or
     * shortcodes. Price::pricingCardHtml() also asks for the assets when a card renders
     * anywhere else (they are then printed in the footer).
     *
     * @return bool
     */
    public static function pricing_card_assets_needed() {
        $needed = false;
        if ( function_exists( 'is_shop' ) && ( is_shop() || is_product_taxonomy() || is_product() ) ) {
            $needed = true;
        } elseif ( is_singular() ) {
            $post    = get_post();
            $content = $post ? (string) $post->post_content : '';
            $needed  = '' !== $content && ( false !== strpos( $content, '<!-- wp:woocommerce/' ) || has_shortcode( $content, 'products' ) || has_shortcode( $content, 'product_category' ) || has_shortcode( $content, 'recent_products' ) || has_shortcode( $content, 'sale_products' ) || has_shortcode( $content, 'featured_products' ) );
        }
        /**
         * Whether the pricing card's stylesheet and Rates toggle load on this page (a
         * page builder's product grid, say).
         *
         * @since 1.0.9
         *
         * @param bool $needed
         */
        return (bool) apply_filters( 'sibooking_enqueue_pricing_card_assets', $needed );
    }

    /** A loop pricing card is rendering: its stylesheet and toggle load (in the footer if late). */
    public static function ensure_pricing_card_assets() {
        if ( wp_style_is( 'sibooking-calendar-ui', 'registered' ) ) {
            wp_enqueue_style( 'sibooking-calendar-ui' );
        }
        if ( wp_script_is( 'sibooking-pricing-card', 'registered' ) ) {
            wp_enqueue_script( 'sibooking-pricing-card' );
        }
    }

    public function enqueue_frontend_scripts() {
        // No acf_enqueue_scripts() on the storefront (PERF-01): nothing here renders an
        // ACF form (the Dokan vendor dashboard's acf_form_head() queues ACF itself), and it
        // loaded ACF's whole input bundle, plus SCF's bindings script, on every page.
        $this->enqueueFront = self::frontend_assets_needed();
        // a simple rental's own page: nothing on it uses the other kinds' scripts (KIND_SCRIPTS)
        $this->leaveOutKinds = $this->enqueueFront && function_exists( 'is_product' ) && is_product()
            && ! self::kindScriptsNeeded( wc_get_product( get_queried_object_id() ) );
        $this->frontScript('loadingoverlay', 'Assets/admin/js/loadingoverlay.js', array('jquery'));

        // the date picker: flatpickr 4.6.13 + the rules engine + the UI, which provides
        // window.SibookingCalendar / window.SibookingTimepicker. variation.js, composite.js
        // and bundle.js depend on the 'sibookingFlatpickr' handle.
        $this->frontScript('sibookingFlatpickrbase', 'Assets/public/js/flatpickr-4.6.13.js', [], '4.6.13');

        $this->frontScript('sibookingCalendarRules', 'Assets/public/js/sibookingCalendarRules.js', array('moment'));

        // the pricing card's Rates toggle: with the calendar, and alone on product grids
        $this->frontScript('sibooking-pricing-card', 'Assets/public/js/sibooking-pricing-card.js', array('jquery'));
        if ( ! $this->enqueueFront && self::pricing_card_assets_needed() ) {
            wp_enqueue_script( 'sibooking-pricing-card' );
        }

        $this->frontScript('sibookingFlatpickr', 'Assets/public/js/sibookingCalendarUi.js', array('jquery', 'moment', 'loadingoverlay', 'wp-i18n', 'sibookingFlatpickrbase', 'sibookingCalendarRules', 'sibooking-pricing-card'));
        $this->translate('sibookingFlatpickr');
        wp_add_inline_script('sibookingFlatpickr', self::pickerStartedScript(), 'before');

        // the party-size steppers (a product's Guests tab); a few KB, and inert on a page
        // without a .sib-guests block
        $this->frontScript('sibooking-guests', 'Assets/public/js/sibooking-guests.js', array('jquery', 'wp-i18n'));
        $this->translate('sibooking-guests');

        // "How many" and the Rent / Buy switch on a rental product's form (Includes\RentBuy)
        $this->frontScript('sibooking-product-form', 'Assets/public/js/sibooking-product-form.js', array('jquery', 'wp-i18n'));
        $this->translate('sibooking-product-form');

        $this->frontScript('sibookingVariation', 'Assets/public/js/variation.js', array('jquery', 'wc-add-to-cart-variation','sibookingFlatpickr', 'moment', 'wp-i18n'));
        $this->translate('sibookingVariation');

        // one date picker for a grouped product's rental children (Includes\GroupedRentals):
        // registered only, the calendar template enqueues it on such a page
        $served = self::served( 'Assets/public/js/sibooking-grouped.js' );
        wp_register_script( 'sibooking-grouped', SIBOOKING_URL . $served, array( 'jquery', 'wp-i18n', 'moment', 'sibookingFlatpickr' ), $this->fileVersion( '/' . $served ), self::FRONT_SCRIPT_ARGS );
        $this->translate('sibooking-grouped');

        $this->frontScript('sibooking-ajaxq', 'Assets/public/js/ajaxq.js', array('jquery', 'sibookingFlatpickr', 'moment', 'loadingoverlay', 'wp-i18n'));
        $this->translate('sibooking-ajaxq');

        // A full-page cache stores sibooking.data with the page, so the availability, the
        // date limits, the session dates and the nonce in it are as old as the cache entry.
        // This refetches that half on load; see Assets/public/js/sibooking-fresh.js.
        $this->frontScript('sibooking-fresh', 'Assets/public/js/sibooking-fresh.js', array('jquery', 'moment', 'sibookingFlatpickr'));
        wp_localize_script('sibooking-fresh', 'sibookingFresh', [
            /**
             * Whether the calendar refetches its volatile data after the page loads.
             * Turn it off on a store with no page cache to save one small request per
             * product view: add_filter( 'sibooking_refresh_calendar_data', '__return_false' );
             *
             * @since 1.0.2
             *
             * @param bool $enabled
             */
            'enabled' => (bool) apply_filters( 'sibooking_refresh_calendar_data', true ),
        ]);

        // a composite or bundle rental's calendar: the chosen parts' availability, the options
        // box and the quantity limit (composite.js and bundle.js hand it their choices)
        $this->frontScript('sibooking-selection', 'Assets/public/js/sibooking-selection.js', array('jquery', 'wp-i18n', 'moment', 'sibookingFlatpickr', 'sibookingCalendarRules'));
        $this->translate('sibooking-selection');

        // bundle.js while bundles are sold (Model\BundleKitAdapter); composite.js joins the composite
        // script's own dependencies (addComposite()); a plugin that registers a kit kind of its own
        // (Model\KitTypes) registers its own script on sibooking_frontend_assets
        foreach ( \Sibooking\Model\KitTypes::adapters() as $kit ) {
            if ( $kit instanceof \Sibooking\Model\BundleKitAdapter ) {
                foreach ( (array) $kit->scripts() as $handle => $script ) {
                    $this->frontScript( $handle, $script[0], $script[1] );
                }
            }
        }

        /**
         * The calendar's scripts and styles are registered: a plugin that adds to the
         * calendar registers its own here, and enqueues them when $enqueue is true (a
         * page that renders a calendar; see frontend_assets_needed()).
         *
         * @since 1.0.9
         *
         * @param bool $enqueue
         */
        do_action( 'sibooking_frontend_assets', $this->enqueueFront );
    }



    /**
     * Front-end script.
     *
     * @param array $dependencies
     */
    public function addComposite( $dependencies ) {
        // WooCommerce Composite Products' own filter: it only runs while that plugin is active
        $dependencies = is_array( $dependencies ) ? $dependencies : [];
        // only where a calendar renders (a composite rental's page): composite.js reads its
        // sibooking.data, and loaded on every composite page it only had nothing to read
        if ( ! self::frontend_assets_needed() ) {
            return $dependencies;
        }
        $composite = self::served( 'Assets/public/js/composite.js' );
        wp_register_script('sibookingComposite', SIBOOKING_URL . $composite, array( 'jquery' ), $this->fileVersion('/' . $composite), false); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.NotInFooter -- must load with the composite script it extends
        $dependencies[] = 'sibookingComposite';
        return $dependencies;
    }
}
