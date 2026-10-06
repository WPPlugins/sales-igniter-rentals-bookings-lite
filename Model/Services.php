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
            'Sibooking\\Admin\\DataRemovalSettings'      => self::ADMIN,
            'Sibooking\\Admin\\Kits\\KitsPage'           => self::ADMIN, // Rentals > Theme Import / Export (rental themes, kit format)
            'Sibooking\\Admin\\RemindersSummary'         => self::ADMIN,
            'Sibooking\\Admin\\Upgrade'                  => self::ADMIN,
            'Sibooking\\Ajax\\CalendarReport'            => self::ADMIN,
            'Sibooking\\Ajax\\InventoryReport'           => self::ADMIN,
            'Sibooking\\Ajax\\OrderDates'                => self::ADMIN,
            'Sibooking\\Includes\\BookedBy'              => self::ADMIN, // "Booked by" / "Also charge the return day" on the screens, the night-wording notice
            'Sibooking\\Includes\\BookingEditAssets'     => self::ADMIN,
            'Sibooking\\Includes\\Diagnostics'           => self::ADMIN,
            'Sibooking\\Includes\\LegacyPricing'         => self::ADMIN, // the notice while legacy pricing is on
            'Sibooking\\Includes\\StaysSwitch'           => self::ADMIN, // the Days / Nights switch-over on the product screen
            'Sibooking\\Includes\\Tools'                 => self::ADMIN,

            // everywhere
            'Sibooking\\Admin\\CalendarStyler'           => self::ALL, // its live preview is a storefront URL
            'Sibooking\\Admin\\EmailSettings'            => self::ALL, // the emails' ACF bridge, read from cron
            'Sibooking\\Ajax\\Calendar'                  => self::ALL,
            'Sibooking\\Ajax\\CalendarGlobal'            => self::ALL,
            'Sibooking\\Ajax\\Price'                     => self::ALL,
            'Sibooking\\Includes\\AcfTooltips'           => self::ALL,
            'Sibooking\\Includes\\AcfTranslations'       => self::ALL,
            'Sibooking\\Includes\\AdminOrder'            => self::ALL, // order saves arrive through REST too
            'Sibooking\\Includes\\AdminOrderDates'       => self::ALL,
            'Sibooking\\Includes\\AdminUi'               => self::ALL, // the admin bar is on the storefront
            'Sibooking\\Includes\\BidiText'              => self::ALL,
            'Sibooking\\Includes\\Calendar'              => self::ALL,
            'Sibooking\\Includes\\CalendarShortcode'     => self::ALL,
            'Sibooking\\Includes\\CartAvailability'      => self::ALL,
            'Sibooking\\Includes\\Category'              => self::ALL,
            'Sibooking\\Includes\\CsvIcsExport'          => self::ALL,
            'Sibooking\\Includes\\DatesCart'             => self::ALL,
            'Sibooking\\Includes\\EmailEvents'           => self::ALL,
            'Sibooking\\Includes\\FieldGroups'           => self::ALL,
            'Sibooking\\Includes\\GroupedRentals'        => self::ALL, // one date picker for a grouped product's rental children
            'Sibooking\\Includes\\GuestsCart'            => self::ALL,
            'Sibooking\\Includes\\LoadAssets'            => self::ALL,
            'Sibooking\\Includes\\Order'                 => self::ALL,
            'Sibooking\\Includes\\PendingHold'           => self::ALL,
            'Sibooking\\Includes\\PreventStockDeduction' => self::ALL,
            'Sibooking\\Includes\\Price'                 => self::ALL,
            'Sibooking\\Includes\\Reminders'             => self::ALL,
            'Sibooking\\Includes\\Scheduler'             => self::ALL,
            'Sibooking\\Includes\\Stays'                 => self::ALL, // stays of nights: calendar, cart, Store API, emails
            'Sibooking\\Includes\\RentBuy'               => self::ALL, // the Rent / Buy switch on a product that is rented and sold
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
}
