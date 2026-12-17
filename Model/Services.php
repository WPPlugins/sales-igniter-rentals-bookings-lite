<?php

namespace Sibooking\Model;

/**
 * The base plugin's services: every class whose init() registers hooks, and where it is
 * needed (review finding ARCH-03).
 *
 * InitLoader used to wire up whatever the Composer classmap listed, minus a list of name
 * fragments -- so a class missing from an optimised classmap was a feature silently gone,
 * and any class whose name happened to contain "Utility" was skipped. It reads this list
 * instead. ServiceManifestTest fails when a class with a non-empty init() is missing here,
 * or when this lists one that does not exist, so a new feature cannot be left unwired.
 *
 * Context:
 * - ALL:   every request (storefront, REST, WP-Cron, CLI and wp-admin);
 * - ADMIN: wp-admin, admin-ajax and admin-post only (is_admin()). Only classes whose
 *          hooks are all admin screens, admin AJAX or admin-post handlers. When in doubt,
 *          ALL: a screen that is wired on the storefront costs a constructor, a hook that
 *          is not wired where it is needed is a missing feature.
 *
 * No init(): InitLoader skips it.
 */
final class Services {

    const ALL   = 'all';
    const ADMIN = 'admin';

    /** @return array<string, string> class => context */
    public static function manifest() {
        return [
            // wp-admin screens and handlers only
            'Sibooking\\Admin\\AddOrderColumns'          => self::ADMIN,
            'Sibooking\\Admin\\AdminMenu'                => self::ADMIN,
            'Sibooking\\Admin\\AiConnectionsSettings'    => self::ADMIN, // Rentals > Settings > AI connections: the public tools' switch
            'Sibooking\\Admin\\DataRemovalSettings'      => self::ADMIN,
            'Sibooking\\Admin\\DocsLinks'                => self::ADMIN, // the Docs links on screens, settings tabs and settings
            'Sibooking\\Admin\\Kits\\KitsPage'           => self::ADMIN, // Theme Import / Export, from Rentals > Settings > Advanced (rental themes, kit format)
            'Sibooking\\Admin\\Nav\\Nav'                => self::ADMIN, // the Rentals navigation: top bar, side column, tabs, shorter WordPress submenu, Ctrl+K commands
            'Sibooking\\Admin\\QuickTour'            => self::ADMIN, // the Quick Tour: highlight boxes with the calendar mascot on the main Rentals screens, ended per user
            'Sibooking\\Admin\\ProductBox'               => self::ADMIN, // the product screen's Rentals & Bookings box: summary chips, first in the column (W-35)
            'Sibooking\\Admin\\PriceGenerator'           => self::ADMIN, // "Generate my price" on the product screen: the switch, its assets, the remembered panel settings
            'Sibooking\\Admin\\ProductList'              => self::ADMIN, // the Products list: Make rentable in bulk, the Rental column, Quick Edit
            'Sibooking\\Admin\\RemindersSummary'         => self::ADMIN,
            'Sibooking\\Admin\\SettingsGroups'           => self::ADMIN, // Rentals > Settings: the grouped column of tabs (Option B)
            'Sibooking\\Admin\\SettingsSearch'           => self::ADMIN, // the search box of Rentals > Settings (and pages sharing its shell)
            'Sibooking\\Admin\\Upgrade'                  => self::ADMIN,
            'Sibooking\\Ajax\\CalendarReport'            => self::ADMIN,
            'Sibooking\\Ajax\\InventoryReport'           => self::ADMIN,
            'Sibooking\\Ajax\\OrderDates'                => self::ADMIN,
            'Sibooking\\Includes\\AdminOrderSwap'        => self::ADMIN, // "Swap item" on the order screen (MVP-08)
            'Sibooking\\Includes\\BookedBy'              => self::ADMIN, // "Booked by" / "Also charge the return day" on the screens, the night-wording notice
            'Sibooking\\Includes\\BookingEditAssets'     => self::ADMIN,
            'Sibooking\\Includes\\Diagnostics'           => self::ADMIN,
            'Sibooking\\Includes\\LegacyPricing'         => self::ADMIN, // the notice while legacy pricing is on
            'Sibooking\\Includes\\StaysSwitch'           => self::ADMIN, // the Days / Nights switch-over on the product screen
            'Sibooking\\Includes\\Tools'                 => self::ADMIN,

            // everywhere
            'Sibooking\\Admin\\CalendarStyler'           => self::ALL, // its live preview is a storefront URL
            'Sibooking\\Admin\\TextTab'                  => self::ALL, // Rentals > Settings > Text: hosts the text library; its REST capability and the cache key are needed everywhere
            'Sibooking\\Admin\\EmailSettings'            => self::ALL, // the emails' ACF bridge, read from cron
            'Sibooking\\Admin\\StorePhone'               => self::ALL, // WooCommerce > Settings > General: the Store phone field ({shop_phone}); WooCommerce's REST settings read the same list
            'Sibooking\\Ajax\\Calendar'                  => self::ALL,
            'Sibooking\\Ajax\\CalendarGlobal'            => self::ALL,
            'Sibooking\\Ajax\\Price'                     => self::ALL,
            'Sibooking\\Includes\\AcfTooltips'           => self::ALL,
            'Sibooking\\Includes\\AcfTranslations'       => self::ALL,
            'Sibooking\\Includes\\AdminOrder'            => self::ALL, // order saves arrive through REST too
            'Sibooking\\Includes\\AdminOrderDates'       => self::ALL,
            'Sibooking\\Includes\\AdminUi'               => self::ALL, // the admin bar is on the storefront
            'Sibooking\\Includes\\AiConnections'         => self::ALL, // the rental tools for AI assistants: the public MCP door (REST) and the abilities
            'Sibooking\\Includes\\BidiText'              => self::ALL,
            'Sibooking\\Includes\\Calendar'              => self::ALL,
            'Sibooking\\Includes\\CalendarShortcode'     => self::ALL,
            'Sibooking\\Includes\\CartAvailability'      => self::ALL,
            'Sibooking\\Includes\\SameDatesCart'         => self::ALL, // one set of dates per order: add to cart, checkout, Change dates for all
            'Sibooking\\Includes\\RememberDatesCart'     => self::ALL, // "Remember dates between products" off: an emptied cart forgets the dates and party
            'Sibooking\\Includes\\Category'              => self::ALL,
            'Sibooking\\Includes\\CsvIcsExport'          => self::ALL,
            'Sibooking\\Includes\\DatesCart'             => self::ALL,
            'Sibooking\\Includes\\EmailEvents'           => self::ALL,
            'Sibooking\\Includes\\FieldGroups'           => self::ALL,
            'Sibooking\\Includes\\GroupedRentals'        => self::ALL, // one date picker for a grouped product's rental children
            'Sibooking\\Includes\\GuestsCart'            => self::ALL,
            'Sibooking\\Includes\\LoadAssets'            => self::ALL,
            'Sibooking\\Includes\\Order'                 => self::ALL,
            'Sibooking\\Includes\\OverbookAccess'        => self::ALL, // who may overbook: the sibooking_overbook capability (MVP-13)
            'Sibooking\\Includes\\PayAvailability'       => self::ALL, // the pay link checks its rentals before any gateway (MVP-12)
            'Sibooking\\Includes\\PendingHold'           => self::ALL,
            'Sibooking\\Includes\\DraftHold'             => self::ALL, // an unsaved admin order's hold: its job runs from cron (B10)
            'Sibooking\\Includes\\PreventStockDeduction' => self::ALL,
            'Sibooking\\Includes\\Price'                 => self::ALL,
            'Sibooking\\Includes\\Reminders'             => self::ALL,
            'Sibooking\\Includes\\Scheduler'             => self::ALL,
            'Sibooking\\Includes\\Stays'                 => self::ALL, // stays of nights: calendar, cart, Store API, emails
            'Sibooking\\Includes\\LinkDates'             => self::ALL, // a product link with ?sib_from=&sib_to= pre-fills the picker
            'Sibooking\\Includes\\LineStates'            => self::ALL, // each order line's rental state in My Account (W-31)
            'Sibooking\\Includes\\Emails\\Preview'        => self::ALL, // sample rental data for WooCommerce's email preview (W-09); REST renders it
            'Sibooking\\Includes\\RentBuy'               => self::ALL, // the Rent / Buy switch on a product that is rented and sold
            'Sibooking\\Includes\\RentalPageButtons'     => self::ALL, // no express pay buttons (W-25) or Storefront sticky bar (W-38) on a rental's page
            'Sibooking\\Includes\\StockText'             => self::ALL, // no "N in stock" line on a rental product
            'Sibooking\\Includes\\Translations'          => self::ALL,
            'Sibooking\\Includes\\Upgrades'              => self::ALL,
            'Sibooking\\Includes\\Validation'            => self::ALL,
            'Sibooking\\Includes\\WCProductQuery'        => self::ALL,
            'Sibooking\\Integrations\\Dokan'             => self::ALL,
            'Sibooking\\Integrations\\MakeOffer'         => self::ALL,
            'Sibooking\\Model\\AdminAlerts'              => self::ALL,
            'Sibooking\\Model\\CalendarStyle'            => self::ALL,
            'Sibooking\\Model\\Pricing\\DiffCommand'     => self::ALL, // wp sibooking-pricing diff
            'Sibooking\\Admin\\Kits\\UploadGuard'        => self::ALL, // a rental theme zip uploaded at Appearance > Themes or Plugins (or `wp theme|plugin install`): refused with the way to import it
            'Sibooking\\Model\\Kits\\Cli'                => self::ALL, // wp sibooking-kit
            'Sibooking\\Model\\Kits\\Runtime'            => self::ALL, // imported kits' patterns, fonts, style variation, page template
            'Sibooking\\Model\\Migrations'               => self::ALL,
            'Sibooking\\Model\\RentalTypes'              => self::ALL, // the Rental Type choices another plugin adds
            'Sibooking\\Model\\ResponseCache'            => self::ALL,
        ];
    }

    /**
     * The services this request wires up, in manifest order.
     *
     * The command line (WP-CLI, PHPUnit) wires everything: a command may run any handler.
     *
     * @param bool|null $admin whether admin-only services are wired (worked out when null)
     * @return string[]
     */
    public static function forRequest( $admin = null ) {
        $admin = null === $admin ? ( is_admin() || 'cli' === PHP_SAPI ) : (bool) $admin;
        $out   = [];
        foreach ( self::manifest() as $class => $context ) {
            if ( self::ADMIN === $context && ! $admin ) {
                continue;
            }
            $out[] = $class;
        }
        return $out;
    }

    /**
     * Whether this request is a REST read that never needs the plugin, so it does not boot at all
     * (speed batch 2026-11-21): a GET or HEAD to a namespace on the list, `elementor/v1` by default.
     *
     * The Elementor editor reads about twenty of those while it loads (globals, classes, styles,
     * variables, components, recent pages): Elementor's own settings and lists, never a shortcode,
     * a product or a price. Widgets are rendered through admin-ajax (`elementor_ajax`), which still
     * boots. Writes always boot: a POST, PUT or DELETE in that namespace can save or copy a post of
     * any type (Elementor's site navigation copies a page, its AI tools publish one), and the hooks
     * that follow product and coupon changes must see it. `elementor-pro/v1` is not on the list:
     * Pro's posts widget renders its next page of products over REST, prices included.
     *
     * sibooking_loaded does not fire, so the plugins built on the base stay silent; one that runs
     * differently without it is told by sibooking_boot_skipped, and can empty the list (the filter
     * below) while it cannot stand down on such a request.
     *
     * Decided at plugins_loaded, before WordPress has parsed the request, so this reads the URL the
     * way WordPress will: the `rest_route` query value, or the path under the REST prefix with pretty
     * permalinks. A request it cannot place boots as before.
     *
     * @param string|null $sapi the server API (PHP_SAPI when null): the command line always boots
     * @return bool
     */
    public static function skipRequest( $sapi = null ) {
        $sapi = null === $sapi ? PHP_SAPI : (string) $sapi;
        // only the front controller serves REST (WordPress parses rest_route in wp()): never wp-admin,
        // admin-ajax, wp-login.php, wp-cron.php or xmlrpc.php, even with a rest_route in the address
        if ( 'cli' === $sapi || is_admin() || ! isset( $GLOBALS['pagenow'] ) || 'index.php' !== $GLOBALS['pagenow'] || ! self::isRead() ) {
            return false;
        }
        $route = self::restRoute();
        if ( '' === $route ) {
            return false;
        }
        /**
         * The REST namespaces whose reads (GET and HEAD) never need the rental plugin: on those
         * requests it does not boot, and neither do the plugins built on it. Only add a namespace
         * none of whose routes can show a rental product, a price, a booking or one of the plugin's
         * shortcodes. Hook it from a plugin or a must-use plugin: the choice is made at
         * plugins_loaded, before the theme loads.
         *
         * @since 1.0.29
         *
         * @param string[] $namespaces REST namespaces, such as `elementor/v1`.
         */
        $namespaces = (array) apply_filters( 'sibooking_skip_rest_namespaces', [ 'elementor/v1' ] );
        foreach ( $namespaces as $namespace ) {
            $namespace = strtolower( trim( (string) $namespace, '/' ) );
            if ( '' !== $namespace && ( $route === $namespace || 0 === strpos( $route, $namespace . '/' ) ) ) {
                return true;
            }
        }
        return false;
    }

    /** Whether the request reads (GET or HEAD), counting the method overrides the REST server honours. */
    private static function isRead() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reads the method only, as WP_REST_Server::serve_request() does
        if ( isset( $_GET['_method'] ) ) {
            $method = sanitize_key( wp_unslash( $_GET['_method'] ) );
        } elseif ( isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) ) {
            $method = sanitize_key( wp_unslash( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) );
        } else {
            $method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
        }
        return in_array( $method, [ 'get', 'head' ], true );
    }

    /**
     * The REST route this request asks for, lowercased and without its outer slashes, or '' when
     * it is not a REST request. WordPress takes the `rest_route` query value over the pretty path.
     */
    private static function restRoute() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing only, as WP::parse_request() does
        if ( isset( $_GET['rest_route'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by cleanRoute()
            return self::cleanRoute( wp_unslash( $_GET['rest_route'] ) );
        }
        if ( '' === (string) get_option( 'permalink_structure' ) || empty( $_SERVER['REQUEST_URI'] ) ) {
            return '';
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared; the route part is validated by cleanRoute()
        $path = strtok( (string) wp_unslash( $_SERVER['REQUEST_URI'] ), '?#' );
        $home = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
        $base = '/' . ( '' === $home ? '' : $home . '/' );
        if ( ! is_string( $path ) || 0 !== strpos( $path, $base ) ) {
            return '';
        }
        $path = substr( $path, strlen( $base ) );
        if ( 0 === strpos( $path, 'index.php/' ) ) {
            $path = substr( $path, strlen( 'index.php/' ) );
        }
        $prefix = trim( rest_get_url_prefix(), '/' ) . '/';
        if ( 0 !== strpos( $path, $prefix ) ) {
            return '';
        }
        return self::cleanRoute( substr( $path, strlen( $prefix ) ) );
    }

    /** A route made only of the characters a REST route is written with, lowercased and trimmed; '' otherwise (the request boots). */
    private static function cleanRoute( $route ) {
        return is_string( $route ) && preg_match( '#^[A-Za-z0-9/_.\-]*$#', $route ) ? strtolower( trim( $route, '/' ) ) : '';
    }
}
