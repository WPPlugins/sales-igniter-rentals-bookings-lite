<?php

namespace Sibooking\Admin;

use Sibooking\Includes\AdminUi;

/**
 * Rentals > Settings as a grouped left column: every tab of the page listed once, under the
 * group it belongs to (Bookings, Pricing & payments, Messages & documents, Storefront, Checkout
 * fields, Advanced), the open tab's settings on the right, a "Section:" drop-down instead of
 * the column on narrow screens (Assets/admin/js/sibooking-admin.js builds it from what this
 * class hands it).
 *
 * A tab is one of the field framework's accordions (found by its field key, or by the slug of
 * its label, the one `?sib_tab=` takes) or a panel a screen prints as `.sib-extra-tab` (found by
 * its `data-slug`; the panel can also name its group itself with `data-group`). A tab this
 * class is not told about sits under "More", so a plugin that says nothing still shows up.
 * Links to other screens can join a group too (`sibooking_settings_links`); the "Elsewhere"
 * group holds the settings pages that are not tabs here.
 *
 * Nothing stored changes: option names, field keys, the remembered tab and every `?sib_tab=`
 * link stay. The classic admin look has no settings shell and keeps its accordions. Free, like
 * the rest of this plugin.
 */
class SettingsGroups {

    /** The options page that gets the grouped column. */
    const PAGE = 'sibooking-settings';

    /** Where a tab that no group was named for goes. */
    const MORE = 'more';

    /** The group of links to settings that live on other pages. */
    const ELSEWHERE = 'elsewhere';

    /** This plugin's own tabs: accordion field keys and panel slugs, and their groups. */
    const OWN = [
        'field_68f6a00000031' => 'pricing-payments',   // Pricing
        'field_61d2bea09d8f6' => 'bookings',           // Calendar
        'field_62134c6499cb8' => 'bookings',           // Date formatting
        'field_68d3d2b0c0101' => 'bookings',           // Guests
        'field_63d752d79c698' => 'advanced',           // Advanced
        'field_64ab54b3e8a86' => 'messages-documents', // Emails
        'calendar-styler'     => 'storefront',         // Admin\CalendarStyler's panel
        'upgrade'             => 'advanced',           // Admin\Upgrade's panel (only without the paid edition)
    ];

    public function init() {
        // after LoadAssets registered sibooking-admin (priority 10), which builds the shell
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ], 20 );
    }

    /**
     * The groups in the order the column shows them, slug => label. "More" holds the tabs no
     * group was named for, "Elsewhere" the links to settings on other pages; a group without
     * tabs or links is not shown.
     *
     * @return array<string, string>
     */
    public static function groups() {
        return [
            'bookings'           => __( 'Bookings', 'sales-igniter-rentals-bookings-lite' ),
            'pricing-payments'   => __( 'Pricing & payments', 'sales-igniter-rentals-bookings-lite' ),
            'messages-documents' => __( 'Messages & documents', 'sales-igniter-rentals-bookings-lite' ),
            'storefront'         => __( 'Storefront', 'sales-igniter-rentals-bookings-lite' ),
            'checkout-fields'    => __( 'Checkout fields', 'sales-igniter-rentals-bookings-lite' ),
            'advanced'           => __( 'Advanced', 'sales-igniter-rentals-bookings-lite' ),
            self::MORE           => __( 'More', 'sales-igniter-rentals-bookings-lite' ),
            self::ELSEWHERE      => __( 'Elsewhere', 'sales-igniter-rentals-bookings-lite' ),
        ];
    }

    /**
     * Which group each tab goes in: tab => group slug. A tab is named by its accordion's field
     * key (the same in every language), by the slug of its label (what `?sib_tab=` takes), or,
     * for a panel, by its `data-slug`. Entries naming a group that does not exist are dropped,
     * so their tab lands under "More".
     *
     * @return array<string, string>
     */
    public static function tab_groups() {
        /**
         * Name the group each settings tab sits under in the Rentals > Settings column. A plugin
         * that adds a tab adds one line: its accordion's field key (or the slug of the tab's
         * label, or a panel's data-slug) => one of 'bookings', 'pricing-payments',
         * 'messages-documents', 'storefront', 'checkout-fields', 'advanced'. A panel may say the
         * same with a data-group attribute instead. A tab named nowhere is listed under "More".
         *
         * @since 1.0.16
         *
         * @param array<string, string> $groups tab => group slug, this plugin's own tabs first
         */
        $map    = (array) apply_filters( 'sibooking_settings_tab_groups', self::OWN );
        $groups = self::groups();
        $out    = [];
        foreach ( $map as $tab => $group ) {
            $tab   = is_string( $tab ) ? trim( $tab ) : '';
            $group = is_string( $group ) ? trim( $group ) : '';
            if ( '' === $tab || ! isset( $groups[ $group ] ) || self::ELSEWHERE === $group ) {
                continue;
            }
            $out[ $tab ] = $group;
        }
        return $out;
    }

    /**
     * The group a tab is listed under.
     *
     * @param string $tab   accordion field key, label slug or panel slug
     * @param string $alias another name of the same tab (an accordion's label slug when $tab is its key)
     * @return string a group slug; "more" when none was named
     */
    public static function group_of( $tab, $alias = '' ) {
        $map = self::tab_groups();
        foreach ( [ (string) $tab, (string) $alias ] as $name ) {
            if ( '' !== $name && isset( $map[ $name ] ) ) {
                return $map[ $name ];
            }
        }
        return self::MORE;
    }

    /**
     * Links the column lists beside the tabs: settings on other pages ("Elsewhere"), or a screen
     * that belongs with a group. Each is [ 'slug', 'label', 'url', 'group' ]; a link the user may
     * not open (its 'cap') is left out, one without a label or URL is dropped, and one naming a
     * group that does not exist goes under "More".
     *
     * @return array<int, array{slug: string, label: string, url: string, group: string}>
     */
    public static function links() {
        /**
         * Links listed in the Rentals > Settings column. A plugin whose settings live on a page of
         * their own adds [ 'slug' => ..., 'label' => ..., 'url' => ..., 'group' => 'elsewhere',
         * 'cap' => capability needed to open it ]; a screen that belongs with one of the groups
         * names that group instead. Only shown in the modern admin look.
         *
         * @since 1.0.16
         *
         * @param array $links list of [ 'slug', 'label', 'url', 'group', 'cap' ]
         */
        $links  = (array) apply_filters( 'sibooking_settings_links', [] );
        $groups = self::groups();
        $out    = [];
        $seen   = [];
        foreach ( $links as $link ) {
            if ( ! is_array( $link ) ) {
                continue;
            }
            $label = trim( wp_strip_all_tags( (string) ( $link['label'] ?? '' ) ) );
            $url   = esc_url_raw( (string) ( $link['url'] ?? '' ) );
            $slug  = sanitize_title( (string) ( $link['slug'] ?? $label ) );
            if ( '' === $label || '' === $url || '' === $slug || isset( $seen[ $slug ] ) ) {
                continue;
            }
            // the first link of a slug is the one (a later one never stands in for it)
            $seen[ $slug ] = true;
            $cap           = (string) ( $link['cap'] ?? '' );
            if ( '' !== $cap && ! current_user_can( $cap ) ) {
                continue;
            }
            $group = (string) ( $link['group'] ?? '' );
            $out[] = [
                'slug'  => $slug,
                'label' => $label,
                'url'   => $url,
                'group' => isset( $groups[ $group ] ) ? $group : self::MORE,
            ];
        }
        return $out;
    }

    /** What the column is built from, as the script gets it. */
    public static function config() {
        $groups = [];
        foreach ( self::groups() as $slug => $label ) {
            $groups[] = [ 'slug' => $slug, 'label' => $label ];
        }
        return [
            'groups'  => $groups,
            'tabs'    => (object) self::tab_groups(),
            'links'   => self::links(),
            'more'    => self::MORE,
            'section' => __( 'Section:', 'sales-igniter-rentals-bookings-lite' ),
            /* translators: %s: the name of a settings page on another screen */
            'away'    => __( '%s (another page)', 'sales-igniter-rentals-bookings-lite' ),
        ];
    }

    public function enqueue() {
        // Read-only screen detection (which admin page this is, sanitised); nothing is saved.
        $page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection
        // the classic admin look has no settings shell (it keeps the accordions)
        if ( self::PAGE !== $page || ! AdminUi::is_modern() || ! wp_script_is( 'sibooking-admin', 'registered' ) ) {
            return;
        }
        wp_localize_script( 'sibooking-admin', 'sibookingSettingsGroups', self::config() );
    }
}
