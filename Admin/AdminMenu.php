<?php

namespace Sibooking\Admin;

/**
 * The "Rentals" admin menu. This plugin registers Inventory Report, Bookings
 * Calendar, Bookings and Settings (the ACF options page, see Functions/general.php).
 * A plugin built on it adds its own pages through `sibooking_admin_menu`; otherwise
 * the menu lists only what this plugin provides.
 *
 * Menu positions, so add-ons slot in between: Dashboard 0, Inventory Report 10,
 * Bookings Calendar 20, Usage Report 25, Bookings 30, Send 40, Return 50,
 * Serials 60, Settings (ACF) last.
 */
class AdminMenu {

    const PARENT = 'sibooking-inventory-report';

    public function init() {
        add_action('admin_menu', [$this, 'build_menu'] );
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
        $order  = array_values( (array) $order );
        $anchor = 'edit.php?post_type=product';
        if ( ! in_array( $anchor, $order, true ) ) {
            return $order;
        }
        $move = array_values( array_intersect( self::menus_after_products(), $order ) );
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

        add_submenu_page(self::PARENT, __('Inventory Report', 'sales-igniter-rentals-bookings-lite'), __('Inventory Report', 'sales-igniter-rentals-bookings-lite'), self::capability($cap, self::PARENT), self::PARENT, array($this, 'inventory_report'), 10);

        add_submenu_page(self::PARENT, __('Rentals & Tours', 'sales-igniter-rentals-bookings-lite'), __('Bookings Calendar', 'sales-igniter-rentals-bookings-lite'), self::capability($cap, 'sibooking-calendar-report'), 'sibooking-calendar-report', array($this, 'calendar_report'), 20);

        add_submenu_page(self::PARENT, __('Bookings', 'sales-igniter-rentals-bookings-lite'), __('Bookings', 'sales-igniter-rentals-bookings-lite'), self::capability(\Sibooking\Model\Capabilities::cap(\Sibooking\Model\Capabilities::OPERATE), 'sibooking-bookings'), 'sibooking-bookings', array($this, 'bookings'), 30);

        // Settings added on Functions/general.php (ACF options page)

        // Testing and Tools are developer pages: still reachable by URL
        // (admin.php?page=sibooking-testing / sibooking-tools) but no longer in the menu
        if (get_field('sibooking_mode', 'option') == "Developer") {
            // the Testing page is a developer's scratchpad: only on a build that defines
            // SIBOOKING_DEV, and its file is not shipped (review ARCH-07, Q12)
            if (\Sibooking\Includes\Tools::devToolsEnabled()) {
                add_submenu_page('', __('Rentals & Tours', 'sales-igniter-rentals-bookings-lite'), '', \Sibooking\Model\Capabilities::cap(\Sibooking\Model\Capabilities::ADMIN), 'sibooking-testing', array($this, 'testing'));
            }
            add_submenu_page('', __('Rentals & Tours', 'sales-igniter-rentals-bookings-lite'), '', \Sibooking\Model\Capabilities::cap(\Sibooking\Model\Capabilities::ADMIN), 'sibooking-tools', array($this, 'tools'));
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
        $_wp_real_parent_file[''] = self::PARENT;

        return self::PARENT;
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

    public function inventory_report(){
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
