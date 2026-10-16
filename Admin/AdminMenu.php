<?php

namespace Sibooking\Admin;

/**
 * The "Rentals" admin menu. This plugin registers Calendar, Bookings, Reports and Settings
 * (the ACF options page, see Functions/general.php), and Upgrade without a paid edition.
 * A plugin built on it adds its own pages through `sibooking_admin_menu`; otherwise the
 * menu lists only what this plugin provides. Clicking Rentals opens the first entry
 * (Calendar here; WordPress moves the menu's link to its first entry).
 *
 * The entries are put in order once every plugin has added its own (`sort_menu()`), by
 * their place in `positions()`: Calendar 20, Bookings 30, Reports 90, Settings 95,
 * Upgrade 100; another plugin names the place of its pages through
 * `sibooking_menu_positions`, and a page with no place sits before Reports.
 *
 * Reports is one page with a tab per report (`report_tabs()`): Inventory here, more from
 * `sibooking_report_tabs`. Its slug is the menu's own (`sibooking-inventory-report`), so
 * every link to the Inventory Report keeps working.
 */
class AdminMenu {

    const PARENT = 'sibooking-inventory-report';

    /** Where a page with no place of its own sits: before Reports. */
    const UNPLACED = 85;

    public function init() {
        add_action('admin_menu', [$this, 'build_menu'] );
        // after every plugin added its pages (the field framework's options pages come at 99)
        add_action( 'admin_menu', [ $this, 'sort_menu' ], 1000 );
        add_filter( 'submenu_file', [$this,'hide_sub_menu'], 10, 2 );
        // the hidden pages are registered with an empty parent, so the Rentals menu has to be
        // highlighted for them by hand
        add_filter( 'parent_file', [$this,'hidden_page_parent'] );
        add_action( 'current_screen', [ $this, 'set_hidden_page_title' ] );
        // Rentals sits right under WooCommerce's Products menu, and a plugin's own top-level
        // menu right under Rentals when it asks (`sibooking_menus_after_products`);
        // WooCommerce reorders at priority 10
        add_filter( 'custom_menu_order', '__return_true' );
        add_filter( 'menu_order', [ $this, 'menu_order' ], 20 );
    }

    /**
     * The top-level menu slugs placed directly after WooCommerce's Products menu, in order:
     * this plugin's Rentals menu, then whatever a plugin with a top-level menu of its own
     * appends through `sibooking_menus_after_products`. This plugin names no other menu.
     *
     * @return string[]
     */
    public static function menus_after_products() {
        $slugs = array( self::PARENT );
        /**
         * The top-level menus placed right after WooCommerce's Products menu, in order. A plugin
         * with a top-level menu of its own appends its slug to sit under Rentals.
         *
         * @since 1.0.2
         *
         * @param string[] $slugs menu slugs, this plugin's Rentals menu first
         */
        return array_values( array_unique( array_filter( (array) apply_filters( 'sibooking_menus_after_products', $slugs ), 'is_string' ) ) );
    }

    /** `menu_order` filter: move our menus to sit under Products. */
    public function menu_order( $order ) {
        global $_wp_real_parent_file;
        $order  = array_values( (array) $order );
        $anchor = 'edit.php?post_type=product';
        if ( ! in_array( $anchor, $order, true ) ) {
            return $order;
        }
        // WordPress gives a menu whose first entry is another page that page's slug
        // (Rentals opens its first entry): look each menu up by the slug it has now
        $now = [];
        foreach ( self::menus_after_products() as $slug ) {
            $now[] = isset( $_wp_real_parent_file[ $slug ] ) && is_string( $_wp_real_parent_file[ $slug ] ) ? $_wp_real_parent_file[ $slug ] : $slug;
        }
        $move = array_values( array_intersect( array_values( array_unique( $now ) ), $order ) );
        if ( ! $move ) {
            return $order;
        }
        $order = array_values( array_diff( $order, $move ) );
        // WooCommerce leaves Products listed twice (its original spot and the copy it puts
        // under WooCommerce); WordPress flips the list, so the last occurrence is the real one
        $at = max( array_keys( $order, $anchor, true ) );
        array_splice( $order, $at + 1, 0, $move );
        return $order;
    }

    /**
     * The capability a Rentals screen asks for: the screen's key in Model\Capabilities
     * (view, operate, configure, admin) unless filtered here. An add-on may hand one
     * screen to users who do not manage the whole shop (location staff, say).
     *
     * @param string $cap  the screen's own capability
     * @param string $slug the page slug
     */
    public static function capability($cap, $slug)
    {
        /**
         * The capability a Rentals admin screen needs (by default the screen's own); an empty answer keeps it.
         *
         * @since 1.0.9
         *
         * @param string $cap  the screen's own capability
         * @param string $slug the page slug
         */
        $filtered = apply_filters('sibooking_menu_capability', $cap, $slug);
        return is_string($filtered) && '' !== $filtered ? $filtered : $cap;
    }

    public function build_menu()
    {
        add_menu_page('', __('Rentals', 'sales-igniter-rentals-bookings-lite'), self::capability(\Sibooking\Model\Capabilities::cap(\Sibooking\Model\Capabilities::VIEW), self::PARENT . '-menu'), self::PARENT, false, 'dashicons-calendar-alt', null);

        // adjust permissions so can be seen on frontend for Dokan
        $cap = is_plugin_active('dokan-pro/dokan-pro.php') ? 'dokan_view_order' : \Sibooking\Model\Capabilities::cap(\Sibooking\Model\Capabilities::VIEW);

        // Reports carries the menu's own slug, so the Inventory Report's links keep working;
        // sort_menu() puts it near the end and Rentals opens the first entry instead
        add_submenu_page(self::PARENT, __('Reports', 'sales-igniter-rentals-bookings-lite'), __('Reports', 'sales-igniter-rentals-bookings-lite'), self::capability($cap, self::PARENT), self::PARENT, array($this, 'reports'), 90);

        // the browser tab keeps the page's full name; the menu says Calendar
        add_submenu_page(self::PARENT, __('Bookings Calendar', 'sales-igniter-rentals-bookings-lite'), __('Calendar', 'sales-igniter-rentals-bookings-lite'), self::capability($cap, 'sibooking-calendar-report'), 'sibooking-calendar-report', array($this, 'calendar_report'), 20);

        add_submenu_page(self::PARENT, __('Bookings', 'sales-igniter-rentals-bookings-lite'), __('Bookings', 'sales-igniter-rentals-bookings-lite'), self::capability(\Sibooking\Model\Capabilities::cap(\Sibooking\Model\Capabilities::OPERATE), 'sibooking-bookings'), 'sibooking-bookings', array($this, 'bookings'), 30);

        // Settings added on Functions/general.php (ACF options page)

        // Testing and Tools are developer pages: still reachable by URL
        // (admin.php?page=sibooking-testing / sibooking-tools) but no longer in the menu
        if (get_field('sibooking_mode', 'option') == "Developer") {
            // the Testing page is a developer's scratchpad: only on a build that defines
            // SIBOOKING_DEV, and its file is not shipped (review ARCH-07, Q12)
            if (\Sibooking\Includes\Tools::devToolsEnabled()) {
                add_submenu_page('', __('Rentals testing', 'sales-igniter-rentals-bookings-lite'), '', \Sibooking\Model\Capabilities::cap(\Sibooking\Model\Capabilities::ADMIN), 'sibooking-testing', array($this, 'testing'));
            }
            add_submenu_page('', __('Rentals tools', 'sales-igniter-rentals-bookings-lite'), '', \Sibooking\Model\Capabilities::cap(\Sibooking\Model\Capabilities::ADMIN), 'sibooking-tools', array($this, 'tools'));
        }

        add_submenu_page('', __('Edit Booking', 'sales-igniter-rentals-bookings-lite'), '', \Sibooking\Model\Capabilities::cap(\Sibooking\Model\Capabilities::OPERATE), 'sibooking-bookings-edit', [$this, 'booking_edit']);

        /**
         * The Rentals menu exists: add-ons register their pages here.
         *
         * @since 1.0.2
         *
         * @param string $parent the parent slug to pass to add_submenu_page()
         */
        do_action( 'sibooking_admin_menu', self::PARENT );
    }

    /**
     * The place of each Rentals entry, page slug => number (lower first). This plugin's own:
     * Calendar 20, Bookings 30, Reports 90, Settings 95, Upgrade 100; a page with none sits
     * at 85, before Reports, in the order it was added.
     *
     * @return array<string, int>
     */
    public static function positions() {
        $own = [
            'sibooking-calendar-report' => 20,
            'sibooking-bookings'        => 30,
            self::PARENT                => 90,
            'sibooking-settings'        => 95,
            Upgrade::SLUG               => 100,
        ];
        /**
         * The place of each entry in the Rentals menu, page slug => number (lower first). A
         * plugin adds its pages' places: this plugin's are Calendar 20, Bookings 30, Reports
         * 90, Settings 95 and Upgrade 100, and a page with no place sits at 85.
         *
         * @since 1.0.16
         *
         * @param array<string, int> $positions page slug => place
         */
        $positions = (array) apply_filters( 'sibooking_menu_positions', $own );
        $out       = [];
        foreach ( $positions as $slug => $at ) {
            if ( is_string( $slug ) && '' !== $slug && is_numeric( $at ) ) {
                $out[ $slug ] = (float) $at;
            }
        }
        return $out;
    }

    /** Put the Rentals entries in their places (`positions()`), once every plugin added its own. */
    public function sort_menu() {
        global $submenu;
        if ( empty( $submenu[ self::PARENT ] ) || ! is_array( $submenu[ self::PARENT ] ) ) {
            return;
        }
        $submenu[ self::PARENT ] = self::sorted( $submenu[ self::PARENT ], self::positions() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the Rentals menu's own entries, reordered
    }

    /**
     * Menu entries ordered by their slug's place; equal places keep the order they came in.
     *
     * @param array               $items     $submenu entries ([ menu title, capability, slug, page title ])
     * @param array<string,float> $positions slug => place
     * @return array the entries, re-indexed
     */
    public static function sorted( array $items, array $positions ) {
        $rows = [];
        $i    = 0;
        foreach ( $items as $item ) {
            $slug   = is_array( $item ) && isset( $item[2] ) ? (string) $item[2] : '';
            $rows[] = [ $positions[ $slug ] ?? self::UNPLACED, $i++, $item ];
        }
        usort( $rows, static function ( $a, $b ) {
            return $a[0] <=> $b[0] ?: $a[1] <=> $b[1];
        } );
        return array_column( $rows, 2 );
    }

    /**
     * The tabs of Rentals > Reports, key => [ 'label', 'callback', 'cap' ], in order, those the
     * user may open only: Inventory here; a plugin adds its reports through `sibooking_report_tabs`.
     *
     * @return array<string, array{label: string, callback: callable, cap: string}>
     */
    public static function report_tabs() {
        $cap = self::capability( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::VIEW ), self::PARENT );
        $own = [
            'inventory' => [
                'label'    => __( 'Inventory', 'sales-igniter-rentals-bookings-lite' ),
                'callback' => [ __CLASS__, 'inventory_report' ],
                'cap'      => $cap,
            ],
        ];
        /**
         * The tabs of Rentals > Reports (admin.php?page=sibooking-inventory-report&tab=<key>), in
         * order. A plugin adds a report: 'key' => [ 'label' => ..., 'callback' => callable that
         * prints it, 'cap' => capability needed to see it, optional 'desc' => one line and 'icon' =>
         * a navigation icon name (since 1.0.18, for the Rentals navigation) ]. The first tab opens
         * without &tab=.
         *
         * @since 1.0.16
         *
         * @param array $tabs key => [ 'label', 'callback', 'cap' ], this plugin's Inventory first
         */
        $tabs = (array) apply_filters( 'sibooking_report_tabs', $own );
        $out  = [];
        foreach ( $tabs as $key => $tab ) {
            $key = is_string( $key ) ? sanitize_key( $key ) : '';
            if ( '' === $key || ! is_array( $tab ) || empty( $tab['label'] ) || empty( $tab['callback'] ) || ! is_callable( $tab['callback'] ) ) {
                continue;
            }
            $tabCap = isset( $tab['cap'] ) && is_string( $tab['cap'] ) && '' !== $tab['cap'] ? $tab['cap'] : $cap;
            if ( ! current_user_can( $tabCap ) ) {
                continue;
            }
            $out[ $key ] = [ 'label' => (string) $tab['label'], 'callback' => $tab['callback'], 'cap' => $tabCap ];
            foreach ( [ 'desc', 'icon' ] as $extra ) {
                if ( isset( $tab[ $extra ] ) && is_string( $tab[ $extra ] ) && '' !== $tab[ $extra ] ) {
                    $out[ $key ][ $extra ] = $tab[ $extra ];
                }
            }
        }
        return $out;
    }

    /** The open Reports tab: ?tab= when the user may see it, else the first. */
    public static function report_tab() {
        $tabs = self::report_tabs();
        // Read-only navigation (which tab to show, sanitised); nothing is saved.
        $want = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only
        if ( '' !== $want && isset( $tabs[ $want ] ) ) {
            return $want;
        }
        return $tabs ? (string) array_key_first( $tabs ) : '';
    }

    /** The address of a Reports tab. */
    public static function report_url( $tab = '', array $args = [] ) {
        $base = [ 'page' => self::PARENT ];
        if ( '' !== $tab && array_key_first( self::report_tabs() ) !== $tab ) {
            $base['tab'] = $tab;
        }
        return add_query_arg( array_merge( $base, $args ), admin_url( 'admin.php' ) );
    }

    /**
     * The Reports tabs, printed by each report under its title (nothing when there is one, or
     * when the Rentals navigation printed them at the top of the page).
     *
     * @param string $current the report printing them
     */
    public static function report_nav( $current = '' ) {
        $tabs = self::report_tabs();
        // the Rentals navigation already printed them as the page's tabs
        if ( count( $tabs ) < 2 || \Sibooking\Admin\Nav\Nav::drew_tabs() ) {
            return;
        }
        $current = '' !== $current ? $current : self::report_tab();
        // the classic admin look uses WordPress's own tab strip
        $modern = \Sibooking\Includes\AdminUi::is_modern();
        echo '<nav class="' . ( $modern ? 'sib-tabs' : 'nav-tab-wrapper' ) . ' sib-report-tabs" aria-label="' . esc_attr__( 'Reports', 'sales-igniter-rentals-bookings-lite' ) . '">';
        foreach ( $tabs as $key => $tab ) {
            $classes = $modern ? '' : 'nav-tab' . ( $key === $current ? ' nav-tab-active' : '' );
            printf(
                '<a href="%1$s" data-sib-report="%2$s"%3$s%4$s>%5$s</a>',
                esc_url( self::report_url( $key ) ),
                esc_attr( $key ),
                '' !== $classes ? ' class="' . esc_attr( $classes ) . '"' : '',
                $key === $current ? ' aria-current="page"' : '',
                esc_html( $tab['label'] )
            );
        }
        echo '</nav>';
    }

    /** Rentals > Reports: the open tab's report. */
    public function reports() {
        $tabs = self::report_tabs();
        $tab  = self::report_tab();
        if ( '' === $tab ) {
            return;
        }
        call_user_func( $tabs[ $tab ]['callback'] );
    }

    /** Pages registered with an empty parent: reachable by URL, the Rentals menu highlighted, never listed. */
    public static function hidden_submenus() {
        $pages = array(
            'sibooking-bookings-edit',
            'sibooking-testing',
            'sibooking-tools',
        );
        /**
         * Add-ons list their own hidden pages.
         *
         * @since 1.0.2
         */
        return (array) apply_filters( 'sibooking_hidden_submenus', $pages );
    }

    /**
     * Give the hidden pages a title of their own.
     *
     * They are registered with an empty parent, and get_admin_page_title() only
     * searches the top-level $menu when the parent is empty -- it never finds
     * them, so $title stays null and admin-header.php calls strip_tags( null ),
     * which PHP 8.1+ deprecates and prints above the page. Take the title from
     * the page's own submenu entry before the header renders.
     */
    public function set_hidden_page_title() {
        global $plugin_page, $submenu, $title;

        if ( ! empty( $title ) || ! $plugin_page ) {
            return;
        }
        if ( ! in_array( $plugin_page, self::hidden_submenus(), true ) ) {
            return;
        }
        foreach ( (array) ( $submenu[''] ?? array() ) as $item ) {
            if ( isset( $item[2] ) && $item[2] === $plugin_page ) {
                // add_submenu_page() stores [ menu_title, capability, slug, page_title ]
                $found = ( isset( $item[3] ) && $item[3] !== '' ) ? $item[3] : ( $item[0] ?? '' );
                if ( $found !== '' ) {
                    // WordPress's own page title (admin-header.php prints $title) for a hidden page, set only when WordPress left it empty.
                    $title = $found;
                }
                return;
            }
        }
    }

    public function hidden_page_parent( $parent_file ) {
        global $plugin_page, $_wp_real_parent_file;

        if ( ! $plugin_page || ! in_array( $plugin_page, self::hidden_submenus(), true ) ) {
            return $parent_file;
        }
        /**
         * The menu a hidden page belongs to (the one shown open on it): Rentals unless a plugin
         * whose hidden pages belong to a top-level menu of its own names that menu's slug.
         *
         * @since 1.0.16
         *
         * @param string $parent      the top-level menu slug, Rentals' by default
         * @param string $plugin_page the hidden page
         */
        $parent = apply_filters( 'sibooking_hidden_submenu_parent', self::PARENT, (string) $plugin_page );
        $parent = is_string( $parent ) && '' !== $parent ? $parent : self::PARENT;
        // WordPress gives a menu whose first entry is another page that page's slug
        if ( isset( $_wp_real_parent_file[ $parent ] ) && is_string( $_wp_real_parent_file[ $parent ] ) ) {
            $parent = $_wp_real_parent_file[ $parent ];
        }

        /*
         * Returning the parent here is not enough on its own. menu-header.php applies
         * this filter, and then on the next line calls get_admin_page_parent(), which
         * walks $submenu, finds the page under the empty-string key these pages are
         * registered with, and sets $parent_file back to '' -- so by the time the menu
         * is drawn the Rentals item is "not current" and its submenu is collapsed.
         *
         * $_wp_real_parent_file is the remap table get_admin_page_parent() consults
         * for exactly this: with '' mapped to the Rentals slug it resolves the parent
         * the same way we do, and the menu stays open with the right entry highlighted.
         */
        $_wp_real_parent_file[''] = $parent; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- see above

        return $parent;
    }

    public function hide_sub_menu( $submenu_file, $parent_file ) {
        global $plugin_page;

        // Select another submenu item to highlight (optional).
        if ( $plugin_page == 'sibooking-bookings-edit' ) {
            $submenu_file = 'sibooking-bookings';
        }
        /**
         * Which listed entry a hidden page highlights: add-ons map their hidden pages here.
         *
         * @since 1.0.2
         *
         * @param string $submenu_file
         * @param string $plugin_page
         */
        return apply_filters( 'sibooking_submenu_highlight', $submenu_file, (string) $plugin_page );
    }

    public function bookings() {
        (new \Sibooking\Admin\Bookings\Bookings())->show_table();
    }

    public function booking_edit(){
        (new \Sibooking\Admin\Bookings\BookingsEdit())->process_actions();
    }

    public static function inventory_report(){
        include dirname(__FILE__) . '/InventoryReport/InventoryReport.php';
    }

    public function calendar_report(){
        include dirname(__FILE__) . '/CalendarReport/CalendarReport.php';
    }

    public function testing(){
        $file = dirname(__FILE__) . '/Testing/Testing.php';
        if (\Sibooking\Includes\Tools::devToolsEnabled() && file_exists($file)) {
            include $file;
        }
    }

    public function tools() {
        include dirname(__FILE__) . '/Tools/Tools.php';
    }

}
