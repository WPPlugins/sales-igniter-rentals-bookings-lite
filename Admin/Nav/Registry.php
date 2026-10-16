<?php

namespace Sibooking\Admin\Nav;

use Sibooking\Admin\AdminMenu;
use Sibooking\Model\Capabilities;

/**
 * One list of every page in the Rentals navigation, read by the top bar, the side column,
 * the tab strip, the shorter WordPress submenu and the Ctrl+K commands, so a plugin
 * registers its pages once.
 *
 * Four levels, each with a label, a one-line description and an icon (`Icons`):
 * - menus: one per WordPress top-level menu this navigation draws (this plugin's Rentals);
 * - groups: the headings of a menu (Day to day, Stock & money, Setup); an entry with no
 *   group sits above them;
 * - entries: what the WordPress submenu lists (Bookings, Calendar, Reports, Settings);
 * - tabs: the pages of an entry, shown as tabs on each of them.
 *
 * Built on the menu's own hooks: the Reports tabs are `AdminMenu::report_tabs()`
 * (`sibooking_report_tabs`), an entry's place defaults to its page's place in
 * `AdminMenu::positions()`, and a hidden page finds its entry through the entry it
 * highlights (`sibooking_submenu_highlight`). A page shows only when it is registered for
 * the current user (`snapshot()` reads WordPress's menu after every plugin added its own).
 *
 * No init(): read by `Nav`.
 */
final class Registry {

    /** This plugin's menu. */
    const MENU = 'rentals';

    /** @var array<string, array{parent: string, cap: string, title: string}>|null page slug => where WordPress registered it */
    private static $pages = null;

    /** @var array|null the normalised lists, built once per request */
    private static $lists = null;

    /** Forget the lists and the page snapshot (tests; a change of user). */
    public static function reset() {
        self::$pages = null;
        self::$lists = null;
    }

    /**
     * Remember which admin pages exist for the current user: every `$submenu` entry (the
     * hidden ones are under '' or a shadow key) and every top-level menu. WordPress only
     * keeps a page the user may open, so a slug found here is one they can reach.
     *
     * @param array|null $submenu defaults to the global
     * @param array|null $menu    defaults to the global
     */
    public static function snapshot( $submenu = null, $menu = null ) {
        if ( null === $submenu ) {
            $submenu = isset( $GLOBALS['submenu'] ) && is_array( $GLOBALS['submenu'] ) ? $GLOBALS['submenu'] : [];
        }
        if ( null === $menu ) {
            $menu = isset( $GLOBALS['menu'] ) && is_array( $GLOBALS['menu'] ) ? $GLOBALS['menu'] : [];
        }
        $pages = [];
        foreach ( (array) $menu as $item ) {
            if ( is_array( $item ) && ! empty( $item[2] ) && is_string( $item[2] ) ) {
                $pages[ $item[2] ] = [ 'parent' => '', 'cap' => (string) ( $item[1] ?? '' ), 'title' => wp_strip_all_tags( (string) ( $item[0] ?? '' ) ) ];
            }
        }
        foreach ( (array) $submenu as $parent => $items ) {
            foreach ( (array) $items as $item ) {
                if ( is_array( $item ) && ! empty( $item[2] ) && is_string( $item[2] ) && ! isset( $pages[ $item[2] ] ) ) {
                    $pages[ $item[2] ] = [ 'parent' => (string) $parent, 'cap' => (string) ( $item[1] ?? '' ), 'title' => wp_strip_all_tags( (string) ( $item[3] ?? $item[0] ?? '' ) ) ];
                }
            }
        }
        self::$pages = $pages;
        self::$lists = null;
    }

    /** @return array<string, array> page slug => [ parent, cap, title ] (empty before the menu is built) */
    public static function pages() {
        return self::$pages ?? [];
    }

    /** Whether the snapshot was taken (on admin screens: after `admin_menu`). */
    public static function has_snapshot() {
        return null !== self::$pages;
    }

    /**
     * Whether an admin page exists for the current user. Before the menu is built (a REST or
     * cron request), nothing is known and every page counts as there.
     */
    public static function page_exists( $slug ) {
        if ( '' === (string) $slug ) {
            return false;
        }
        if ( null === self::$pages ) {
            return true;
        }
        return isset( self::$pages[ (string) $slug ] );
    }

    /* ------------------------------------------------------------------ the lists */

    /** This plugin's own menu, groups, entries and tabs. */
    private static function own() {
        $operate = Capabilities::cap( Capabilities::OPERATE );
        $admin   = Capabilities::cap( Capabilities::ADMIN );

        $menus = [
            self::MENU => [
                'label'     => __( 'Rentals', 'sales-igniter-rentals-bookings-lite' ),
                'desc'      => __( 'Bookings, the calendar and your rental settings', 'sales-igniter-rentals-bookings-lite' ),
                'icon'      => 'rentals',
                'wp_parent' => AdminMenu::PARENT,
                'order'     => 10,
                'action'    => [
                    'label' => __( 'New booking', 'sales-igniter-rentals-bookings-lite' ),
                    'url'   => admin_url( 'admin.php?page=sibooking-bookings-edit&action=new' ),
                    'cap'   => $operate,
                    'icon'  => 'plus',
                ],
                'search'    => [
                    'page'        => 'sibooking-bookings',
                    'label'       => __( 'Find a booking', 'sales-igniter-rentals-bookings-lite' ),
                    'placeholder' => __( 'Find a booking: order #, customer or item', 'sales-igniter-rentals-bookings-lite' ),
                ],
            ],
        ];
        $groups = [
            'day'   => [ 'menu' => self::MENU, 'label' => __( 'Day to day', 'sales-igniter-rentals-bookings-lite' ), 'desc' => __( 'Bookings and the calendar', 'sales-igniter-rentals-bookings-lite' ), 'icon' => 'sun', 'order' => 20 ],
            // Reports lists every report itself (`expand`): the tabs of its one entry
            'reports' => [ 'menu' => self::MENU, 'label' => __( 'Reports', 'sales-igniter-rentals-bookings-lite' ), 'desc' => __( 'Every report: what you own, how it is used and what it earns', 'sales-igniter-rentals-bookings-lite' ), 'icon' => 'chart', 'order' => 25, 'expand' => true ],
            'stock' => [ 'menu' => self::MENU, 'label' => __( 'Stock & money', 'sales-igniter-rentals-bookings-lite' ), 'desc' => __( 'What you own and what it earns', 'sales-igniter-rentals-bookings-lite' ), 'icon' => 'coins', 'order' => 30 ],
            'setup' => [ 'menu' => self::MENU, 'label' => __( 'Setup', 'sales-igniter-rentals-bookings-lite' ), 'desc' => __( 'Settings and tools', 'sales-igniter-rentals-bookings-lite' ), 'icon' => 'sliders', 'order' => 40 ],
        ];
        $entries = [
            'bookings' => [ 'menu' => self::MENU, 'group' => 'day', 'label' => __( 'Bookings', 'sales-igniter-rentals-bookings-lite' ), 'desc' => __( 'Every booking, newest first', 'sales-igniter-rentals-bookings-lite' ), 'icon' => 'bookings', 'page' => 'sibooking-bookings', 'order' => 10 ],
            'calendar' => [ 'menu' => self::MENU, 'group' => 'day', 'label' => __( 'Calendar', 'sales-igniter-rentals-bookings-lite' ), 'desc' => __( 'What is booked and what is free, day by day', 'sales-igniter-rentals-bookings-lite' ), 'icon' => 'calendar', 'page' => 'sibooking-calendar-report', 'order' => 20 ],
            'reports'  => [ 'menu' => self::MENU, 'group' => 'reports', 'label' => __( 'Reports', 'sales-igniter-rentals-bookings-lite' ), 'desc' => __( 'What you own and how it is used', 'sales-igniter-rentals-bookings-lite' ), 'icon' => 'chart', 'page' => AdminMenu::PARENT, 'order' => 60 ],
            'settings' => [ 'menu' => self::MENU, 'group' => 'setup', 'label' => __( 'Settings', 'sales-igniter-rentals-bookings-lite' ), 'desc' => __( 'Rules for bookings, prices and emails', 'sales-igniter-rentals-bookings-lite' ), 'icon' => 'gear', 'page' => 'sibooking-settings', 'order' => 80 ],
            // Tools is only in this navigation: WordPress lights Settings on its pages
            'tools'    => [ 'menu' => self::MENU, 'group' => 'setup', 'label' => __( 'Tools', 'sales-igniter-rentals-bookings-lite' ), 'desc' => __( 'Theme Import / Export and other tools', 'sales-igniter-rentals-bookings-lite' ), 'icon' => 'toolbox', 'order' => 90, 'wp_menu' => false, 'highlight' => 'settings' ],
        ];
        $tabs = [
            'bookings'  => [ 'entry' => 'bookings', 'label' => __( 'Bookings', 'sales-igniter-rentals-bookings-lite' ), 'desc' => __( 'Every booking, newest first', 'sales-igniter-rentals-bookings-lite' ), 'icon' => 'bookings', 'page' => 'sibooking-bookings', 'also' => [ 'sibooking-bookings-edit' ], 'order' => 10 ],
            'calendar'  => [ 'entry' => 'calendar', 'label' => __( 'Calendar', 'sales-igniter-rentals-bookings-lite' ), 'desc' => __( 'What is booked and what is free, day by day', 'sales-igniter-rentals-bookings-lite' ), 'icon' => 'calendar', 'page' => 'sibooking-calendar-report', 'order' => 10 ],
            'themes'    => [ 'entry' => 'tools', 'label' => __( 'Theme Import / Export', 'sales-igniter-rentals-bookings-lite' ), 'desc' => __( 'Apply or save a complete store look', 'sales-igniter-rentals-bookings-lite' ), 'icon' => 'download', 'page' => 'sibooking-setup', 'cap' => $admin, 'order' => 10 ],
            'developer' => [ 'entry' => 'tools', 'label' => __( 'Developer', 'sales-igniter-rentals-bookings-lite' ), 'desc' => __( 'Developer tools, shown in developer mode', 'sales-igniter-rentals-bookings-lite' ), 'icon' => 'code', 'page' => 'sibooking-tools', 'also' => [ 'sibooking-testing' ], 'cap' => $admin, 'order' => 80 ],
            'upgrade'   => [ 'entry' => 'tools', 'label' => __( 'Upgrade', 'sales-igniter-rentals-bookings-lite' ), 'desc' => __( 'What the paid editions add', 'sales-igniter-rentals-bookings-lite' ), 'icon' => 'sparkles', 'page' => 'sibooking-upgrade', 'cap' => $admin, 'order' => 90 ],
        ];
        // the Reports tabs are the reports registered for Rentals > Reports
        $order = 10;
        $first = true;
        foreach ( AdminMenu::report_tabs() as $key => $report ) {
            $tabs[ 'reports-' . $key ] = [
                'entry' => 'reports',
                'label' => $report['label'],
                'desc'  => (string) ( $report['desc'] ?? ( 'inventory' === $key ? __( 'What you own and what is out, day by day', 'sales-igniter-rentals-bookings-lite' ) : '' ) ),
                'icon'  => (string) ( $report['icon'] ?? ( 'inventory' === $key ? 'stock' : 'chart' ) ),
                'page'  => AdminMenu::PARENT,
                'args'  => $first ? [] : [ 'tab' => $key ],
                'cap'   => $report['cap'],
                'order' => $order,
            ];
            $order += 10;
            $first  = false;
        }
        return [ $menus, $groups, $entries, $tabs ];
    }

    /**
     * Every menu, group, entry and tab, normalised and ordered (not yet filtered by what the
     * user may open).
     *
     * @return array{menus: array, groups: array, entries: array, tabs: array}
     */
    public static function lists() {
        if ( null !== self::$lists ) {
            return self::$lists;
        }
        list( $menus, $groups, $entries, $tabs ) = self::own();

        /**
         * The menus the Rentals navigation draws: one per WordPress top-level menu. A plugin with
         * a top-level menu of its own adds it: 'id' => [ 'label', 'desc', 'icon' (an `Admin\Nav\Icons`
         * name), 'wp_parent' (its top-level slug), 'order', optional 'action' => [ 'label', 'url',
         * 'cap', 'icon' ] (the button at the end of the top bar), optional 'search' => [ 'page',
         * 'label', 'placeholder' ] (where its search box sends `s`) ].
         *
         * @since 1.0.18
         *
         * @param array $menus id => menu, this plugin's Rentals first
         */
        $menus = (array) apply_filters( 'sibooking_nav_menus', $menus );
        /**
         * The headings of a navigation menu: 'id' => [ 'menu', 'label', 'desc', 'icon', 'order', optional
         * 'expand' (true: its dropdown lists the tabs of each of its entries that has several, one item per
         * tab, instead of the entry: Rentals > Reports lists every report) ].
         *
         * @since 1.0.18
         *
         * @param array $groups id => group
         */
        $groups = (array) apply_filters( 'sibooking_nav_groups', $groups );
        /**
         * The entries of a navigation menu, what its WordPress submenu lists: 'id' => [ 'menu',
         * 'group' ('' sits above the headings), 'label', 'desc', 'icon', 'page' (the admin page slug it
         * opens; without one it opens its first tab), optional 'args' (query args), 'url' (a link
         * elsewhere instead of a page), 'cap', 'order', 'wp_menu' (false: only in this navigation),
         * 'highlight' (the entry whose WordPress item lights up on its pages), 'badge' (int or
         * callable returning one), 'badge_label', 'tab' (a link to a tab of another entry: the entry then
         * opens that tab, shows only when the user may open it, is lit on it and has no WordPress item of its
         * own; Day to day's Departures opens Calendar's Departures tab) ].
         *
         * @since 1.0.18
         *
         * @param array $entries id => entry
         */
        $entries = (array) apply_filters( 'sibooking_nav_entries', $entries );
        /**
         * The tabs of a navigation entry, shown on each of its pages: 'id' => [ 'entry', 'label',
         * 'desc', 'icon', 'page' (admin page slug), optional 'args' (query args that pick this tab of
         * the page), 'url' (a link elsewhere), 'external' (true: it leaves our pages), 'also' (more
         * page slugs that light this tab: an editor, a history), 'keep' (query args its link carries over
         * from the open page, e.g. a report's period), 'cap', 'order', 'badge' ]. A tab whose page is not
         * registered for the user is left out.
         *
         * @since 1.0.18
         *
         * @param array $tabs id => tab
         */
        $tabs = (array) apply_filters( 'sibooking_nav_tabs', $tabs );

        $positions = AdminMenu::positions();
        $out       = [ 'menus' => [], 'groups' => [], 'entries' => [], 'tabs' => [] ];
        foreach ( $menus as $id => $m ) {
            if ( ! is_string( $id ) || '' === $id || ! is_array( $m ) || empty( $m['label'] ) ) {
                continue;
            }
            $out['menus'][ $id ] = [
                'id'        => $id,
                'label'     => (string) $m['label'],
                'desc'      => (string) ( $m['desc'] ?? '' ),
                'icon'      => (string) ( $m['icon'] ?? 'list' ),
                'wp_parent' => (string) ( $m['wp_parent'] ?? '' ),
                'order'     => (float) ( $m['order'] ?? 50 ),
                'action'    => isset( $m['action'] ) && is_array( $m['action'] ) && ! empty( $m['action']['label'] ) && ! empty( $m['action']['url'] ) ? $m['action'] : null,
                'search'    => isset( $m['search'] ) && is_array( $m['search'] ) && ! empty( $m['search']['page'] ) ? $m['search'] : null,
            ];
        }
        foreach ( $groups as $id => $g ) {
            if ( ! is_string( $id ) || '' === $id || ! is_array( $g ) || empty( $g['label'] ) || empty( $g['menu'] ) || ! isset( $out['menus'][ $g['menu'] ] ) ) {
                continue;
            }
            $out['groups'][ $id ] = [
                'id'    => $id,
                'menu'  => (string) $g['menu'],
                'label' => (string) $g['label'],
                'desc'  => (string) ( $g['desc'] ?? '' ),
                'icon'  => (string) ( $g['icon'] ?? 'list' ),
                'order'  => (float) ( $g['order'] ?? 50 ),
                'expand' => ! empty( $g['expand'] ),
            ];
        }
        foreach ( $entries as $id => $e ) {
            if ( ! is_string( $id ) || '' === $id || ! is_array( $e ) || empty( $e['label'] ) || empty( $e['menu'] ) || ! isset( $out['menus'][ $e['menu'] ] ) ) {
                continue;
            }
            $group = (string) ( $e['group'] ?? '' );
            if ( '' !== $group && ( ! isset( $out['groups'][ $group ] ) || $out['groups'][ $group ]['menu'] !== $e['menu'] ) ) {
                $group = '';
            }
            $page = (string) ( $e['page'] ?? '' );
            $link = (string) ( $e['tab'] ?? '' );
            $out['entries'][ $id ] = [
                'id'          => $id,
                'menu'        => (string) $e['menu'],
                'group'       => $group,
                'label'       => (string) $e['label'],
                'desc'        => (string) ( $e['desc'] ?? '' ),
                'icon'        => (string) ( $e['icon'] ?? 'list' ),
                'page'        => $page,
                'args'        => isset( $e['args'] ) && is_array( $e['args'] ) ? $e['args'] : [],
                'url'         => (string) ( $e['url'] ?? '' ),
                'cap'         => (string) ( $e['cap'] ?? '' ),
                'order'       => (float) ( $e['order'] ?? ( '' !== $page && isset( $positions[ $page ] ) ? $positions[ $page ] : AdminMenu::UNPLACED ) ),
                'wp_menu'     => '' === $link && ( ! isset( $e['wp_menu'] ) || (bool) $e['wp_menu'] ),
                'tab'         => $link,
                'highlight'   => (string) ( $e['highlight'] ?? '' ),
                'badge'       => $e['badge'] ?? null,
                'badge_label' => (string) ( $e['badge_label'] ?? '' ),
            ];
        }
        foreach ( $tabs as $id => $t ) {
            if ( ! is_string( $id ) || '' === $id || ! is_array( $t ) || empty( $t['label'] ) || empty( $t['entry'] ) || ! isset( $out['entries'][ $t['entry'] ] ) ) {
                continue;
            }
            if ( empty( $t['page'] ) && empty( $t['url'] ) ) {
                continue;
            }
            $out['tabs'][ $id ] = [
                'id'       => $id,
                'entry'    => (string) $t['entry'],
                'label'    => (string) $t['label'],
                'desc'     => (string) ( $t['desc'] ?? '' ),
                'icon'     => (string) ( $t['icon'] ?? 'list' ),
                'page'     => (string) ( $t['page'] ?? '' ),
                'args'     => isset( $t['args'] ) && is_array( $t['args'] ) ? array_map( 'strval', $t['args'] ) : [],
                'url'      => (string) ( $t['url'] ?? '' ),
                'external' => ! empty( $t['external'] ),
                'also'     => array_values( array_filter( array_map( 'strval', (array) ( $t['also'] ?? [] ) ), 'strlen' ) ),
                'keep'     => array_values( array_filter( array_map( 'strval', (array) ( $t['keep'] ?? [] ) ), 'strlen' ) ),
                'cap'      => (string) ( $t['cap'] ?? '' ),
                'order'    => (float) ( $t['order'] ?? 50 ),
                'badge'    => $t['badge'] ?? null,
            ];
        }
        foreach ( [ 'menus', 'groups', 'entries', 'tabs' ] as $key ) {
            $i = 0;
            foreach ( $out[ $key ] as &$row ) {
                $row['seq'] = $i++;
            }
            unset( $row );
            uasort( $out[ $key ], static function ( $a, $b ) {
                return $a['order'] <=> $b['order'] ?: $a['seq'] <=> $b['seq'];
            } );
        }
        self::$lists = $out;
        return $out;
    }

    /* ------------------------------------------------------------------ what the user sees */

    /** Whether the user may open a tab: its page is registered for them, or (a link) they have its capability. */
    private static function tab_visible( array $tab ) {
        if ( '' !== $tab['cap'] && ! current_user_can( $tab['cap'] ) ) {
            return false;
        }
        if ( '' !== $tab['page'] ) {
            return self::page_exists( $tab['page'] );
        }
        return '' !== $tab['url'];
    }

    /**
     * The tabs of an entry the user may open, in order.
     *
     * @return array<string, array>
     */
    public static function entry_tabs( $entry_id ) {
        $out = [];
        foreach ( self::lists()['tabs'] as $id => $tab ) {
            if ( $tab['entry'] === $entry_id && self::tab_visible( $tab ) ) {
                $out[ $id ] = $tab;
            }
        }
        return $out;
    }

    /**
     * An entry as the user sees it, or null when it has nothing they may open: its tabs, the
     * page it opens (its own, else its first tab's) and the address.
     *
     * @return array|null
     */
    public static function entry( $entry_id ) {
        $lists = self::lists();
        if ( ! isset( $lists['entries'][ $entry_id ] ) ) {
            return null;
        }
        $e = $lists['entries'][ $entry_id ];
        if ( '' !== $e['cap'] && ! current_user_can( $e['cap'] ) ) {
            return null;
        }
        if ( '' !== $e['tab'] ) {
            // a link to another entry's tab: there only when that tab is
            $tab = $lists['tabs'][ $e['tab'] ] ?? null;
            if ( ! $tab || '' !== $lists['entries'][ $tab['entry'] ]['tab'] || ! self::tab_visible( $tab ) || ! self::entry( $tab['entry'] ) ) {
                return null; // a link to a link's tab goes nowhere
            }
            $e['tabs']   = [];
            $e['target'] = self::url( $tab );
            $e['opens']  = '';
            if ( null === $e['badge'] ) {
                $e['badge'] = $tab['badge'];
            }
            return $e;
        }
        $e['tabs'] = self::entry_tabs( $entry_id );
        $own       = '' !== $e['page'] && self::page_exists( $e['page'] );
        if ( $own ) {
            $e['target'] = self::url( $e );
            $e['opens']  = $e['page'];
        } elseif ( '' !== $e['url'] ) {
            $e['target'] = $e['url'];
            $e['opens']  = '';
        } elseif ( $e['tabs'] ) {
            $first       = reset( $e['tabs'] );
            $e['target'] = self::url( $first );
            $e['opens']  = $first['page'];
        } else {
            return null;
        }
        return $e;
    }

    /**
     * A menu as the user sees it: [ 'menu' => ..., 'top' => entries above the headings,
     * 'groups' => [ group + 'entries' ] ], or null when nothing in it is theirs.
     *
     * @return array|null
     */
    public static function tree( $menu_id ) {
        $lists = self::lists();
        if ( ! isset( $lists['menus'][ $menu_id ] ) ) {
            return null;
        }
        $top    = [];
        $groups = [];
        foreach ( $lists['entries'] as $id => $raw ) {
            if ( $raw['menu'] !== $menu_id ) {
                continue;
            }
            $e = self::entry( $id );
            if ( ! $e ) {
                continue;
            }
            if ( '' === $e['group'] ) {
                $top[ $id ] = $e;
            } else {
                $groups[ $e['group'] ][ $id ] = $e;
            }
        }
        $out = [];
        foreach ( $lists['groups'] as $gid => $g ) {
            if ( $g['menu'] === $menu_id && ! empty( $groups[ $gid ] ) ) {
                $g['entries'] = $groups[ $gid ];
                $out[ $gid ]  = $g;
            }
        }
        if ( ! $top && ! $out ) {
            return null;
        }
        return [ 'menu' => $lists['menus'][ $menu_id ], 'top' => $top, 'groups' => $out ];
    }

    /** @return array<string, array> every menu the user sees something in, id => tree */
    public static function trees() {
        $out = [];
        foreach ( array_keys( self::lists()['menus'] ) as $id ) {
            $tree = self::tree( $id );
            if ( $tree ) {
                $out[ $id ] = $tree;
            }
        }
        return $out;
    }

    /** The address of an entry or a tab. */
    public static function url( array $item ) {
        if ( '' !== ( $item['page'] ?? '' ) ) {
            $args = array_merge( [ 'page' => $item['page'] ], (array) ( $item['args'] ?? [] ) );
            return add_query_arg( array_map( 'rawurlencode', $args ), admin_url( 'admin.php' ) );
        }
        return (string) ( $item['url'] ?? '' );
    }

    /* ------------------------------------------------------------------ where we are */

    /**
     * The menu, entry and tab of an admin page, or null when the page is not in the navigation.
     * A tab whose query args all match wins over one with fewer; a page listed in a tab's
     * 'also' lights that tab; a hidden page lights the entry it highlights in WordPress's menu
     * (`sibooking_submenu_highlight`).
     *
     * @param string $page  the admin page slug (?page=)
     * @param array  $query the request's query args
     * @param int    $depth how many highlight hops were followed (a loop stops after 3)
     * @return array{menu: string, entry: string, tab: string}|null
     */
    public static function resolve( $page, array $query = [], $depth = 0 ) {
        $page = (string) $page;
        if ( '' === $page || $depth > 3 ) {
            return null;
        }
        $lists = self::lists();
        $best  = null;
        $score = 0;
        foreach ( $lists['tabs'] as $id => $tab ) {
            $s = 0;
            if ( $tab['page'] === $page ) {
                $s = 10;
                foreach ( $tab['args'] as $k => $v ) {
                    if ( ! isset( $query[ $k ] ) || (string) $query[ $k ] !== $v ) {
                        $s = 0;
                        break;
                    }
                    $s++;
                }
            } elseif ( in_array( $page, $tab['also'], true ) ) {
                $s = 5;
            }
            if ( $s > $score ) {
                $score = $s;
                $best  = [ 'entry' => $tab['entry'], 'tab' => $id ];
            }
        }
        if ( ! $best ) {
            foreach ( $lists['entries'] as $id => $e ) {
                if ( $e['page'] === $page ) {
                    $best = [ 'entry' => $id, 'tab' => '' ];
                    break;
                }
            }
        }
        if ( ! $best ) {
            // a hidden page: the listed page it lights up in WordPress's menu
            /** This filter is documented in Admin/AdminMenu.php */
            $lit = apply_filters( 'sibooking_submenu_highlight', '', $page );
            if ( is_string( $lit ) && '' !== $lit && $lit !== $page ) {
                $found = self::resolve( $lit, [], $depth + 1 );
                if ( $found ) {
                    return $found;
                }
            }
            return null;
        }
        $best['menu'] = $lists['entries'][ $best['entry'] ]['menu'];
        return $best;
    }

    /** The navigation place of the current admin request, or null. */
    public static function current() {
        // Read-only: which admin page is open (sanitised); nothing is saved.
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only
        if ( '' === $page ) {
            return null;
        }
        $query = [];
        foreach ( (array) $_GET as $k => $v ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only: compared with tab args, never stored or printed
            if ( is_string( $k ) && is_scalar( $v ) ) {
                $query[ sanitize_key( $k ) ] = sanitize_text_field( wp_unslash( (string) $v ) );
            }
        }
        return self::resolve( $page, $query );
    }

    /** An entry's badge number (0 when it has none). */
    public static function badge( array $item ) {
        $badge = $item['badge'] ?? null;
        if ( is_callable( $badge ) ) {
            $badge = call_user_func( $badge );
        }
        return is_numeric( $badge ) ? max( 0, (int) $badge ) : 0;
    }
}
