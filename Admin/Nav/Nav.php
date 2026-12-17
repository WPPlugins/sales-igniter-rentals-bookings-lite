<?php

namespace Sibooking\Admin\Nav;

use Sibooking\Admin\DocsLinks;
use Sibooking\Admin\QuickTour;

/**
 * The Rentals navigation on our admin pages, drawn from `Registry`:
 *
 * - the top bar ("M3"): the menu's headings as dropdowns, an icon and a one-line description
 *   per page (Reports lists every report);
 * - the tab strip of the open entry;
 * - a shorter WordPress submenu (one item per entry; the pages that became tabs leave the
 *   submenu but keep their address, title and screen id);
 * - Ctrl+K commands for every entry, tab and main button, everywhere in wp-admin;
 * - no Help tab and no Screen Options on the navigation's pages (a page that needs Screen Options
 *   for its list columns keeps them through `sibooking_nav_screen_options_pages`).
 *
 * The top bar is always there and WordPress's own menu always stays. Dormant, behind filters:
 * the side column ("M1", which folds into a rail of icons) with the layout switch in the bars
 * and in Screen Options (`sibooking_admin_nav_choice`), and the search box and main button
 * (New booking) at the end of the bar (`sibooking_admin_nav_bar_tools`).
 */
final class Nav {

    /** User meta: both | m3 | m1. */
    const META = 'sibooking_admin_nav';
    /** User meta: '1' when the user folded the side column into its icon rail. */
    const RAIL_META = 'sibooking_admin_nav_rail';
    /** admin-ajax / admin-post action and nonce. */
    const ACTION = 'sibooking_admin_nav';

    const BOTH = 'both';
    const TOP  = 'm3';
    const SIDE = 'm1';

    /** Where the pages that became tabs go: a `$submenu` key WordPress never draws. */
    const SHADOW = 'sibooking-nav-';

    /** @var array|null|false the open page's place (false: not worked out yet) */
    private static $place = false;

    /** @var array<string, string> entry id => the page slug of its WordPress submenu item */
    private static $wp_items = [];

    /** @var bool whether this request printed a tab strip (the pages then leave out their own) */
    private static $drew_tabs = false;

    public function init() {
        // after every plugin added its pages (Rentals sorts its entries at 1000)
        add_action( 'admin_menu', [ $this, 'shorten_menus' ], 5000 );
        add_filter( 'submenu_file', [ $this, 'submenu_file' ], 20, 2 );
        add_action( 'in_admin_header', [ $this, 'drop_help' ], 1 );
        add_action( 'in_admin_header', [ $this, 'render' ], 5 );
        add_filter( 'screen_options_show_screen', [ $this, 'screen_options_shown' ], 20 );
        add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'commands' ], 20 );
        add_filter( 'admin_body_class', [ $this, 'body_class' ] );
        add_filter( 'screen_settings', [ $this, 'screen_settings' ], 10, 2 );
        add_action( 'wp_ajax_' . self::ACTION, [ $this, 'ajax_save' ] );
        add_action( 'admin_post_' . self::ACTION, [ $this, 'post_save' ] );
    }

    /* ------------------------------------------------------------------ the user's choice */

    /** @return string[] the three layouts */
    public static function modes() {
        return [ self::BOTH, self::TOP, self::SIDE ];
    }

    /**
     * Whether users pick the layout (top bar, side column or both) in the bars and in Screen
     * Options. Off by default: the top bar only, for everyone.
     */
    public static function choice() {
        /**
         * Whether each user may pick the layout of the Rentals navigation: the top bar, the side
         * column or both, with a switch in the bars and in Screen Options. Off (the default), every
         * user gets the top bar and the side column is never drawn.
         *
         * @since 1.0.18
         *
         * @param bool $choice false
         */
        return (bool) apply_filters( 'sibooking_admin_nav_choice', false );
    }

    /** Whether the top bar ends with the menu's search box and main button (New booking). Off by default. */
    public static function bar_tools() {
        /**
         * Whether the top bar of the Rentals navigation ends with the menu's search box (Find a
         * booking) and its main button (New booking). Off by default: both stay in Ctrl+K.
         *
         * @since 1.0.18
         *
         * @param bool $tools false
         */
        return (bool) apply_filters( 'sibooking_admin_nav_bar_tools', false );
    }

    /** The current user's layout: the top bar, unless users may choose (`choice()`): then theirs, else the site default (both). */
    public static function mode() {
        if ( ! self::choice() ) {
            return self::TOP;
        }
        $mode = (string) get_user_meta( get_current_user_id(), self::META, true );
        if ( ! in_array( $mode, self::modes(), true ) ) {
            /**
             * The layout of the Rentals navigation for a user who never picked one: 'both' (top bar
             * and side column), 'm3' (top bar only) or 'm1' (side column only).
             *
             * @since 1.0.18
             *
             * @param string $mode both
             */
            $mode = (string) apply_filters( 'sibooking_admin_nav_default', self::BOTH );
        }
        return in_array( $mode, self::modes(), true ) ? $mode : self::BOTH;
    }

    /** Whether the current user folded the side column into its icon rail (only while users choose the layout). */
    public static function rail() {
        return self::choice() && '1' === (string) get_user_meta( get_current_user_id(), self::RAIL_META, true );
    }

    /** Save the current user's layout and/or rail from a request's values; false when nothing valid came. */
    private static function store( $mode, $rail ) {
        $saved = false;
        if ( null !== $mode && in_array( $mode, self::modes(), true ) ) {
            update_user_meta( get_current_user_id(), self::META, $mode );
            $saved = true;
        }
        if ( null !== $rail && in_array( $rail, [ '0', '1' ], true ) ) {
            update_user_meta( get_current_user_id(), self::RAIL_META, $rail );
            $saved = true;
        }
        return $saved;
    }

    /** admin-ajax: the switch in the bars and in Screen Options. */
    public function ajax_save() {
        check_ajax_referer( self::ACTION, 'nonce' );
        if ( ! is_user_logged_in() ) {
            wp_send_json_error( null, 403 );
        }
        $mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : null;
        $rail = isset( $_POST['rail'] ) ? sanitize_key( wp_unslash( $_POST['rail'] ) ) : null;
        if ( ! self::store( $mode, $rail ) ) {
            wp_send_json_error( null, 400 );
        }
        wp_send_json_success( [ 'mode' => self::mode(), 'rail' => self::rail() ] );
    }

    /** admin-post: the same switch without JavaScript (a form), back to the page it came from. */
    public function post_save() {
        check_admin_referer( self::ACTION );
        if ( ! is_user_logged_in() ) {
            wp_die( esc_html__( 'Please log in first', 'sales-igniter-rentals-bookings-lite' ) );
        }
        $mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : null;
        $rail = isset( $_POST['rail'] ) ? sanitize_key( wp_unslash( $_POST['rail'] ) ) : null;
        self::store( $mode, $rail );
        $back = isset( $_POST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_POST['redirect_to'] ) ) : '';
        wp_safe_redirect( wp_validate_redirect( $back, admin_url() ) );
        exit;
    }

    /* ------------------------------------------------------------------ the WordPress menu */

    /**
     * One WordPress submenu item per navigation entry, in the navigation's order. A page that is
     * now a tab moves to a `$submenu` key WordPress never draws (`SHADOW` + menu id), mapped to
     * its menu through `$_wp_real_parent_file`: its address, title, hook name and screen id stay
     * the same, and WordPress still opens the right menu on it. Pages the navigation does not
     * know stay where they are.
     */
    public function shorten_menus() {
        global $submenu, $_wp_real_parent_file;
        Registry::snapshot();
        self::$wp_items = [];
        $lists          = Registry::lists();
        foreach ( $lists['menus'] as $mid => $menu ) {
            $parent = $menu['wp_parent'];
            if ( '' === $parent || empty( $submenu[ $parent ] ) || ! is_array( $submenu[ $parent ] ) ) {
                continue;
            }
            // every page this menu's navigation knows
            $known = [];
            foreach ( $lists['entries'] as $e ) {
                if ( $e['menu'] === $mid && '' !== $e['page'] ) {
                    $known[ $e['page'] ] = true;
                }
            }
            foreach ( $lists['tabs'] as $t ) {
                if ( $lists['entries'][ $t['entry'] ]['menu'] !== $mid ) {
                    continue;
                }
                if ( '' !== $t['page'] ) {
                    $known[ $t['page'] ] = true;
                }
                foreach ( $t['also'] as $slug ) {
                    $known[ $slug ] = true;
                }
            }
            $listed = [];
            foreach ( (array) $submenu[ $parent ] as $item ) {
                if ( is_array( $item ) && isset( $item[2] ) ) {
                    $listed[ (string) $item[2] ] = $item;
                }
            }
            $tree = Registry::tree( $mid );
            if ( ! $tree ) {
                continue;
            }
            // each entry's item: the page it opens, else the first of its tabs WordPress lists
            $order   = [];
            $last    = array_key_last( $tree['groups'] );
            $before  = [];
            $after   = [];
            $claimed = [];
            $sets    = [ 'top' => $tree['top'] ];
            foreach ( $tree['groups'] as $gid => $group ) {
                $sets[ $gid ] = $group['entries'];
            }
            foreach ( $sets as $gid => $entries ) {
                foreach ( $entries as $eid => $e ) {
                    if ( ! $e['wp_menu'] ) {
                        continue;
                    }
                    $slugs = array_merge( [ $e['opens'] ], array_column( $e['tabs'], 'page' ) );
                    foreach ( $slugs as $slug ) {
                        if ( '' !== $slug && isset( $listed[ $slug ] ) && ! isset( $claimed[ $slug ] ) ) {
                            $claimed[ $slug ] = true;
                            $item             = $listed[ $slug ];
                            $item[0]          = self::menu_title( $e );
                            if ( count( $tree['groups'] ) > 1 && $gid === $last ) {
                                $after[] = $item;
                            } else {
                                $before[] = $item;
                            }
                            self::$wp_items[ $eid ] = $slug;
                            break;
                        }
                    }
                }
            }
            $unknown = [];
            $shadow  = [];
            foreach ( $listed as $slug => $item ) {
                if ( isset( $claimed[ $slug ] ) ) {
                    continue;
                }
                if ( isset( $known[ $slug ] ) ) {
                    $shadow[] = $item;
                } else {
                    $unknown[] = $item;
                }
            }
            $submenu[ $parent ] = array_merge( $before, $unknown, $after ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- our own menu's entries, one per navigation entry
            if ( $shadow ) {
                $key             = self::SHADOW . $mid;
                $submenu[ $key ] = array_merge( isset( $submenu[ $key ] ) ? (array) $submenu[ $key ] : [], $shadow ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- see the docblock
                $_wp_real_parent_file[ $key ] = $parent; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- see the docblock
            }
        }
        self::$place = false;
    }

    /** An entry's WordPress menu title: its label and, when it has one, WordPress's count bubble. */
    private static function menu_title( array $e ) {
        $title = esc_html( $e['label'] );
        $count = Registry::badge( $e );
        if ( $count > 0 ) {
            $title .= sprintf( ' <span class="update-plugins count-%1$d"><span class="plugin-count">%1$d</span></span>', $count );
        }
        return $title;
    }

    /** @return array<string, string> entry id => its WordPress submenu page slug (after `shorten_menus()`) */
    public static function wp_items() {
        return self::$wp_items;
    }

    /**
     * `submenu_file`: on a tab, WordPress lights its entry's item (Tools lights Settings). A page
     * WordPress lists under another top-level menu (a plugin's page shown as a tab here) keeps its
     * own item lit.
     */
    public function submenu_file( $submenu_file, $parent_file = '' ) {
        $place = self::place();
        if ( ! $place ) {
            return $submenu_file;
        }
        $entry = Registry::lists()['entries'][ $place['entry'] ] ?? null;
        if ( ! $entry ) {
            return $submenu_file;
        }
        $menu = Registry::lists()['menus'][ $place['menu'] ] ?? null;
        if ( $menu && '' !== (string) $parent_file && $menu['wp_parent'] !== $parent_file && ! self::is_shadow_of( (string) $parent_file, $menu ) ) {
            return $submenu_file;
        }
        $id = '' !== $entry['highlight'] ? $entry['highlight'] : $place['entry'];
        return self::$wp_items[ $id ] ?? $submenu_file;
    }

    /** Whether $parent is the `SHADOW` key of $menu (WordPress reports a tab page's parent through it). */
    private static function is_shadow_of( $parent, array $menu ) {
        return self::SHADOW . $menu['id'] === $parent;
    }

    /* ------------------------------------------------------------------ the page */

    /** The open page's place in the navigation (menu, entry, tab), or null. */
    public static function place() {
        if ( false === self::$place ) {
            self::$place = is_admin() && Registry::has_snapshot() ? Registry::current() : null;
            if ( self::$place && ! Registry::tree( self::$place['menu'] ) ) {
                self::$place = null;
            }
        }
        return self::$place;
    }

    /** Forget the open page's place (tests). */
    public static function reset() {
        self::$place     = false;
        self::$wp_items  = [];
        self::$drew_tabs = false;
    }

    /** Whether the navigation printed the open entry's tabs (a page then leaves out a tab strip of its own). */
    public static function drew_tabs() {
        return self::$drew_tabs;
    }

    public function body_class( $classes ) {
        $place = self::place();
        if ( ! $place ) {
            return $classes;
        }
        $classes .= ' sibnav sibnav-' . self::mode() . ' sibnav-menu-' . sanitize_html_class( $place['menu'] );
        if ( self::rail() ) {
            $classes .= ' sibnav-rail';
        }
        return $classes;
    }

    public function assets() {
        if ( ! self::place() ) {
            return;
        }
        $file = '/Assets/admin/css/sibooking-nav.css';
        wp_enqueue_style( 'sibooking-nav', SIBOOKING_URL . 'Assets/admin/css/sibooking-nav.css', [], self::version( $file ) );
        $js = '/Assets/admin/js/sibooking-nav.js';
        wp_enqueue_script( 'sibooking-nav', SIBOOKING_URL . 'Assets/admin/js/sibooking-nav.js', [], self::version( $js ), [ 'in_footer' => true, 'strategy' => 'defer' ] );
        wp_localize_script( 'sibooking-nav', 'sibNav', [
            'ajax'  => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( self::ACTION ),
            'i18n'  => [
                'hide' => __( 'Hide this menu', 'sales-igniter-rentals-bookings-lite' ),
                'show' => __( 'Show this menu', 'sales-igniter-rentals-bookings-lite' ),
            ],
        ] );
    }

    /** A file's version: its modification time, else the plugin's. */
    private static function version( $file ) {
        $path = SIBOOKING_PLUGIN_ROOT . ltrim( $file, '/' );
        return file_exists( $path ) ? (string) filemtime( $path ) : SIBOOKING_VERSION;
    }

    /** Print the navigation at the top of the content area (before WordPress's notices and the page). */
    public function render() {
        $place = self::place();
        if ( ! $place ) {
            return;
        }
        $tree = Registry::tree( $place['menu'] );
        if ( ! $tree ) {
            return;
        }
        $entry = self::find_entry( $tree, $place['entry'] );
        echo '<div class="sibnav-wrap" id="sibnav">';
        if ( self::TOP !== self::mode() ) {
            $this->render_column( $tree, $place );
        }
        $this->render_bar( $tree, $place );
        if ( $entry ) {
            $this->render_head( $tree, $entry, $place );
        }
        echo '</div>';
    }

    /** An entry of the tree by id, or null. */
    private static function find_entry( array $tree, $id ) {
        if ( isset( $tree['top'][ $id ] ) ) {
            return $tree['top'][ $id ];
        }
        foreach ( $tree['groups'] as $group ) {
            if ( isset( $group['entries'][ $id ] ) ) {
                return $group['entries'][ $id ];
            }
        }
        return null;
    }

    /**
     * Whether an entry is the open one: a link entry (`tab`) on its tab; any other entry on its
     * pages, unless a link entry of the same menu claims the open tab (Departures, not Calendar).
     */
    private static function is_current( array $tree, $id, array $e, array $place ) {
        if ( '' !== $e['tab'] ) {
            return '' !== $place['tab'] && $place['tab'] === $e['tab'];
        }
        if ( $id !== $place['entry'] ) {
            return false;
        }
        if ( '' === $place['tab'] ) {
            return true;
        }
        foreach ( self::all_entries( $tree ) as $other ) {
            if ( $other['tab'] === $place['tab'] ) {
                return false;
            }
        }
        return true;
    }

    /** @return array<string, array> every entry of a menu tree, the ones above the headings first */
    private static function all_entries( array $tree ) {
        $all = $tree['top'];
        foreach ( $tree['groups'] as $group ) {
            $all += $group['entries'];
        }
        return $all;
    }

    /**
     * What a heading's dropdown lists: its entries, or, under a heading that expands (Reports),
     * the tabs of each entry that has several.
     *
     * @return array<int, array{id: string, label: string, desc: string, icon: string, target: string, current: bool, external: bool, badge: mixed, badge_label: string}>
     */
    private static function group_items( array $tree, array $group, array $place ) {
        $out = [];
        foreach ( $group['entries'] as $eid => $e ) {
            if ( ! empty( $group['expand'] ) && count( $e['tabs'] ) > 1 ) {
                foreach ( $e['tabs'] as $tid => $t ) {
                    $out[] = [
                        'id'          => $eid . '/' . $tid,
                        'label'       => $t['label'],
                        'desc'        => $t['desc'],
                        'icon'        => $t['icon'],
                        'target'      => Registry::url( $t ),
                        'current'     => $eid === $place['entry'] && $tid === $place['tab'],
                        'external'    => $t['external'],
                        'badge'       => $t['badge'],
                        'badge_label' => '',
                    ];
                }
                continue;
            }
            $out[] = [
                'id'          => $eid,
                'label'       => $e['label'],
                'desc'        => $e['desc'],
                'icon'        => $e['icon'],
                'target'      => $e['target'],
                'current'     => self::is_current( $tree, $eid, $e, $place ),
                'external'    => false,
                'badge'       => $e['badge'],
                'badge_label' => $e['badge_label'],
            ];
        }
        return $out;
    }

    /** The first entry of a menu tree (where its name links to). */
    private static function first_entry( array $tree ) {
        foreach ( $tree['top'] as $e ) {
            return $e;
        }
        foreach ( $tree['groups'] as $group ) {
            foreach ( $group['entries'] as $e ) {
                return $e;
            }
        }
        return null;
    }

    /** The count bubble after an entry's label, with its spoken text. */
    private static function badge_html( array $e ) {
        $count = Registry::badge( $e );
        if ( $count < 1 ) {
            return '';
        }
        $label = '' !== (string) ( $e['badge_label'] ?? '' ) ? $e['badge_label'] : sprintf( /* translators: %d: how many things need attention */ _n( '%d needs attention', '%d need attention', $count, 'sales-igniter-rentals-bookings-lite' ), $count );
        return sprintf( '<span class="sibnav-badge" aria-hidden="true">%1$d</span><span class="screen-reader-text">(%2$s)</span>', $count, esc_html( $label ) );
    }

    /**
     * What `wp_kses()` lets through of the fragments built before they are printed (an entry link, the
     * other menus' links, a count bubble): the icon's SVG plus the links and spans around it.
     *
     * @return array<string, array<string, true>>
     */
    private static function allowed_html() {
        return Icons::allowed_html() + [
            'li'   => [],
            'a'    => [ 'class' => true, 'href' => true, 'title' => true, 'aria-current' => true ],
            'span' => [ 'class' => true, 'aria-hidden' => true ],
        ];
    }

    /** The current page's address (for the switch's no-JavaScript form). */
    private static function here() {
        return isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : admin_url();
    }

    /** The layout switch: Both / Top bar / Side menu, a small form that also works without JavaScript. */
    private function render_switch( $where ) {
        $mode  = self::mode();
        $modes = [
            self::BOTH => [ __( 'Top bar and side menu', 'sales-igniter-rentals-bookings-lite' ), 'layoutBoth' ],
            self::TOP  => [ __( 'Top bar only', 'sales-igniter-rentals-bookings-lite' ), 'layoutTop' ],
            self::SIDE => [ __( 'Side menu only', 'sales-igniter-rentals-bookings-lite' ), 'layoutSide' ],
        ];
        printf(
            '<form class="sibnav-switch sibnav-switch-%1$s" method="post" action="%2$s"><input type="hidden" name="action" value="%3$s"><input type="hidden" name="redirect_to" value="%4$s"><input type="hidden" name="_wpnonce" value="%5$s"><span class="sibnav-switch-in" role="group" aria-label="%6$s">',
            esc_attr( $where ),
            esc_url( admin_url( 'admin-post.php' ) ),
            esc_attr( self::ACTION ),
            esc_attr( self::here() ),
            esc_attr( wp_create_nonce( self::ACTION ) ),
            esc_attr__( 'Menu layout', 'sales-igniter-rentals-bookings-lite' )
        );
        foreach ( $modes as $key => $m ) {
            printf(
                '<button type="submit" name="mode" value="%1$s" class="sibnav-sw" data-mode="%1$s" aria-pressed="%2$s" title="%3$s">%4$s<span class="screen-reader-text">%5$s</span></button>',
                esc_attr( $key ),
                $key === $mode ? 'true' : 'false',
                esc_attr( $m[0] ),
                wp_kses( Icons::svg( $m[1], 16 ), Icons::allowed_html() ),
                esc_html( $m[0] )
            );
        }
        echo '</span></form>';
    }

    /** The search box of a menu (a plain GET form to its list page), with the Ctrl+K button. */
    private function render_search( array $menu, $id ) {
        $search = $menu['search'];
        if ( ! $search || ! Registry::page_exists( $search['page'] ) ) {
            return;
        }
        printf(
            '<form class="sibnav-search" role="search" method="get" action="%1$s"><input type="hidden" name="page" value="%2$s"><label class="screen-reader-text" for="%3$s">%4$s</label>%5$s<input id="%3$s" type="search" name="s" placeholder="%6$s" autocomplete="off"><button type="button" class="sibnav-kbd" data-sibnav-palette hidden title="%7$s"><kbd>Ctrl</kbd><kbd>K</kbd><span class="screen-reader-text">%7$s</span></button></form>',
            esc_url( admin_url( 'admin.php' ) ),
            esc_attr( $search['page'] ),
            esc_attr( $id ),
            esc_html( (string) ( $search['label'] ?? '' ) ),
            wp_kses( Icons::svg( 'search', 16, 'sibnav-search-ic' ), Icons::allowed_html() ),
            esc_attr( (string) ( $search['placeholder'] ?? '' ) ),
            esc_attr__( 'Jump to any page or tab (Ctrl K)', 'sales-igniter-rentals-bookings-lite' )
        );
    }

    /** The menu's main button (New booking), when the user may use it. */
    private function render_action( array $menu, $class ) {
        $action = $menu['action'];
        if ( ! $action || ( ! empty( $action['cap'] ) && ! current_user_can( $action['cap'] ) ) ) {
            return;
        }
        printf(
            '<a class="%1$s" href="%2$s" title="%4$s" aria-label="%4$s">%3$s<span>%4$s</span></a>',
            esc_attr( $class ),
            esc_url( $action['url'] ),
            wp_kses( Icons::svg( $action['icon'] ?? 'plus', 16 ), Icons::allowed_html() ),
            esc_html( $action['label'] )
        );
    }

    /** One entry as a link: icon, label, description, count bubble. */
    private static function entry_link( array $e, $current, $class ) {
        $title = $e['label'] . ( '' !== $e['desc'] ? ': ' . $e['desc'] : '' );
        return sprintf(
            '<a class="%1$s" href="%2$s"%3$s title="%4$s">%5$s<span class="sibnav-lb"><span class="sibnav-lb-t">%6$s</span><span class="sibnav-lb-d">%7$s</span></span>%8$s</a>',
            esc_attr( $class ),
            esc_url( $e['target'] ),
            $current ? ' aria-current="page"' : '',
            esc_attr( $title ),
            Icons::svg( $e['icon'], 18 ),
            esc_html( $e['label'] ),
            esc_html( $e['desc'] ),
            self::badge_html( $e )
        );
    }

    /** M1: the side column. */
    private function render_column( array $tree, array $place ) {
        $menu = $tree['menu'];
        $rail = self::rail();
        printf( '<nav class="sibnav-col" id="sibnav-col" aria-label="%s">', esc_attr( sprintf( /* translators: %s: a menu, e.g. Rentals */ __( '%s pages', 'sales-igniter-rentals-bookings-lite' ), $menu['label'] ) ) );
        echo '<div class="sibnav-col-in">';
        printf(
            '<div class="sibnav-col-head"><span class="sibnav-tile">%1$s</span><span class="sibnav-col-name"><span class="sibnav-col-t">%2$s</span><span class="sibnav-col-d">%3$s</span></span><button type="button" class="sibnav-ib sibnav-fold" aria-controls="sibnav-col" aria-expanded="%4$s" title="%5$s">%6$s%7$s<span class="screen-reader-text">%5$s</span></button><button type="button" class="sibnav-ib sibnav-pages" aria-controls="sibnav-col-list" aria-expanded="false">%8$s<span>%9$s</span></button></div>',
            wp_kses( Icons::svg( $menu['icon'], 18 ), Icons::allowed_html() ),
            esc_html( $menu['label'] ),
            esc_html( $menu['desc'] ),
            $rail ? 'false' : 'true',
            esc_attr( $rail ? __( 'Show this menu', 'sales-igniter-rentals-bookings-lite' ) : __( 'Hide this menu', 'sales-igniter-rentals-bookings-lite' ) ),
            wp_kses( Icons::svg( 'panelClose', 18, 'sibnav-fold-close' ), Icons::allowed_html() ),
            wp_kses( Icons::svg( 'panelOpen', 18, 'sibnav-fold-open' ), Icons::allowed_html() ),
            wp_kses( Icons::svg( 'chevron', 16 ), Icons::allowed_html() ),
            esc_html__( 'Pages', 'sales-igniter-rentals-bookings-lite' )
        );
        echo '<div class="sibnav-col-tools">';
        $this->render_search( $menu, 'sibnav-col-q' );
        $this->render_action( $menu, 'sibnav-new sibnav-col-new' );
        echo '</div>';
        echo '<div class="sibnav-col-list" id="sibnav-col-list">';
        if ( $tree['top'] ) {
            echo '<ul class="sibnav-list">';
            foreach ( $tree['top'] as $eid => $e ) {
                echo '<li>' . wp_kses( self::entry_link( $e, self::is_current( $tree, $eid, $e, $place ), 'sibnav-item' ), self::allowed_html() ) . '</li>';
            }
            echo '</ul>';
        }
        foreach ( $tree['groups'] as $gid => $group ) {
            $hid = 'sibnav-gh-' . sanitize_html_class( $gid );
            printf(
                '<div class="sibnav-grp"><div class="sibnav-gh" id="%1$s" title="%2$s">%3$s<span>%4$s</span></div><ul class="sibnav-list" aria-labelledby="%1$s">',
                esc_attr( $hid ),
                esc_attr( $group['desc'] ),
                wp_kses( Icons::svg( $group['icon'], 14 ), Icons::allowed_html() ),
                esc_html( $group['label'] )
            );
            foreach ( $group['entries'] as $eid => $e ) {
                echo '<li>' . wp_kses( self::entry_link( $e, self::is_current( $tree, $eid, $e, $place ), 'sibnav-item' ), self::allowed_html() ) . '</li>';
            }
            echo '</ul></div>';
        }
        echo '</div>';
        echo '<div class="sibnav-col-foot">';
        // the top bar, which has the Help entry, is not drawn in this layout
        if ( self::SIDE === self::mode() ) {
            $this->render_help( 'sibnav-other sibnav-help' );
        }
        $this->render_others( $place['menu'] );
        printf( '<p class="sibnav-hint"><kbd>Ctrl</kbd><kbd>K</kbd> <span>%s</span></p>', esc_html__( 'jumps to any page or tab', 'sales-igniter-rentals-bookings-lite' ) );
        if ( self::choice() ) {
            $this->render_switch( 'col' );
        }
        echo '</div></div></nav>';
    }

    /** The other navigation menus, one link each, at the foot of the side column. */
    private function render_others( $current ) {
        $links = [];
        foreach ( Registry::trees() as $mid => $tree ) {
            if ( $mid === $current ) {
                continue;
            }
            $first   = self::first_entry( $tree );
            $links[] = sprintf(
                '<li><a class="sibnav-other" href="%1$s" title="%2$s">%3$s<span>%4$s</span></a></li>',
                esc_url( $first['target'] ),
                esc_attr( $tree['menu']['desc'] ),
                Icons::svg( $tree['menu']['icon'], 16 ),
                esc_html( $tree['menu']['label'] )
            );
        }
        if ( $links ) {
            printf( '<ul class="sibnav-others" aria-label="%s">%s</ul>', esc_attr__( 'Other menus', 'sales-igniter-rentals-bookings-lite' ), wp_kses( implode( '', $links ), self::allowed_html() ) );
        }
    }

    /** M3: the top bar with a dropdown per heading (Reports lists every report). */
    private function render_bar( array $tree, array $place ) {
        $menu = $tree['menu'];
        $home = self::first_entry( $tree );
        printf( '<div class="sibnav-bar" id="sibnav-bar"><a class="sibnav-brand" href="%1$s"><span class="sibnav-tile">%2$s</span><span>%3$s</span></a>', esc_url( $home['target'] ), wp_kses( Icons::svg( $menu['icon'], 18 ), Icons::allowed_html() ), esc_html( $menu['label'] ) );
        printf( '<nav class="sibnav-topnav" aria-label="%s"><ul class="sibnav-top">', esc_attr( $menu['label'] ) );
        foreach ( $tree['top'] as $eid => $e ) {
            printf(
                '<li><a class="sibnav-tn" href="%1$s"%2$s title="%3$s">%4$s<span>%5$s</span>%6$s</a></li>',
                esc_url( $e['target'] ),
                self::is_current( $tree, $eid, $e, $place ) ? ' aria-current="page"' : '',
                esc_attr( $e['desc'] ),
                wp_kses( Icons::svg( $e['icon'], 16 ), Icons::allowed_html() ),
                esc_html( $e['label'] ),
                wp_kses( self::badge_html( $e ), self::allowed_html() )
            );
        }
        foreach ( $tree['groups'] as $gid => $group ) {
            $pid   = 'sibnav-dd-' . sanitize_html_class( $gid );
            $items = self::group_items( $tree, $group, $place );
            $here  = isset( $group['entries'][ $place['entry'] ] ) || in_array( true, array_column( $items, 'current' ), true );
            $sum   = 0;
            foreach ( $items as $item ) {
                $sum += Registry::badge( $item );
            }
            printf(
                '<li class="sibnav-dd"><button type="button" class="sibnav-tn%1$s" aria-expanded="false" aria-controls="%2$s" title="%3$s">%4$s<span>%5$s</span>%6$s%7$s</button>',
                $here ? ' is-here' : '',
                esc_attr( $pid ),
                esc_attr( $group['desc'] ),
                wp_kses( Icons::svg( $group['icon'], 16 ), Icons::allowed_html() ),
                esc_html( $group['label'] ),
                $sum > 0 ? '<span class="sibnav-dot" aria-hidden="true"></span>' : '',
                wp_kses( Icons::svg( 'chevron', 14, 'sibnav-chev' ), Icons::allowed_html() )
            );
            printf( '<div class="sibnav-panel" id="%1$s" hidden><p class="sibnav-panel-cap">%2$s<span>%3$s</span></p><ul>', esc_attr( $pid ), wp_kses( Icons::svg( $group['icon'], 14 ), Icons::allowed_html() ), esc_html( '' !== $group['desc'] ? $group['label'] . ' · ' . $group['desc'] : $group['label'] ) );
            foreach ( $items as $item ) {
                printf(
                    '<li><a class="sibnav-ddi" href="%1$s"%2$s><span class="sibnav-tile">%3$s</span><span class="sibnav-lb"><span class="sibnav-lb-t">%4$s%7$s</span><span class="sibnav-lb-d">%5$s</span></span>%6$s</a></li>',
                    esc_url( $item['target'] ),
                    $item['current'] ? ' aria-current="page"' : '',
                    wp_kses( Icons::svg( $item['icon'], 18 ), Icons::allowed_html() ),
                    esc_html( $item['label'] ),
                    esc_html( $item['desc'] ),
                    wp_kses( self::badge_html( $item ), self::allowed_html() ),
                    $item['external'] ? wp_kses( Icons::svg( 'external', 12, 'sibnav-ext' ), Icons::allowed_html() ) . '<span class="screen-reader-text">' . esc_html__( '(another menu)', 'sales-igniter-rentals-bookings-lite' ) . '</span>' : ''
                );
            }
            echo '</ul></div></li>';
        }
        echo '</ul></nav>';
        $tools = self::bar_tools();
        echo '<div class="sibnav-bar-end">';
        if ( $tools ) {
            $this->render_search( $menu, 'sibnav-bar-q' );
        }
        if ( self::choice() ) {
            $this->render_switch( 'bar' );
        }
        if ( $tools ) {
            $this->render_action( $menu, 'sibnav-new' );
        }
        $this->render_help( 'sibnav-tn sibnav-help' );
        echo '</div>';
        echo '</div>';
    }

    /** The Help entry: the documentation's front page in a new tab. */
    private function render_help( $class ) {
        printf(
            '<a class="%1$s" href="%2$s" target="_blank" rel="noopener" title="%3$s" aria-label="%3$s"><span>%4$s</span>%5$s</a>',
            esc_attr( $class ),
            esc_url( DocsLinks::help_url() ),
            esc_attr__( 'Help (opens in a new tab)', 'sales-igniter-rentals-bookings-lite' ),
            esc_html__( 'Help', 'sales-igniter-rentals-bookings-lite' ),
            wp_kses( Icons::svg( 'external', 12, 'sibnav-ext' ), Icons::allowed_html() )
        );
        // "Take the tour again": the Quick Tour (Admin\QuickTour), for a user who can configure the store
        if ( QuickTour::available() ) {
            printf(
                '<a class="%1$s sibnav-tour" href="#" role="button" data-sib-quick-tour="restart">%2$s</a>',
                esc_attr( $class ),
                esc_html__( 'Take the tour again', 'sales-igniter-rentals-bookings-lite' )
            );
        }
    }

    /** The open entry's tabs, with the crumb and the open tab's description (nothing for a page without tabs). */
    private function render_head( array $tree, array $entry, array $place ) {
        $tabs = $entry['tabs'];
        if ( count( $tabs ) < 2 ) {
            return;
        }
        $open = '' !== $place['tab'] && isset( $tabs[ $place['tab'] ] ) ? $tabs[ $place['tab'] ] : null;
        $desc = $open && '' !== $open['desc'] ? $open['desc'] : $entry['desc'];
        self::$drew_tabs = true;
        printf(
            '<div class="sibnav-head"><div class="sibnav-head-t"><span class="sibnav-tile">%1$s</span><span class="sibnav-head-txt"><span class="sibnav-crumb">%2$s<span aria-hidden="true"> › </span><span class="screen-reader-text">, </span>%3$s</span><span class="sibnav-head-d">%4$s</span></span></div>',
            wp_kses( Icons::svg( $entry['icon'], 18 ), Icons::allowed_html() ),
            esc_html( $tree['menu']['label'] ),
            esc_html( $entry['label'] ),
            esc_html( $desc )
        );
        printf( '<nav class="sibnav-tabs" aria-label="%s"><ul>', esc_attr( sprintf( /* translators: %s: a page, e.g. Send & Return */ __( '%s tabs', 'sales-igniter-rentals-bookings-lite' ), $entry['label'] ) ) );
        foreach ( $tabs as $tid => $tab ) {
            $badge = Registry::badge( $tab );
            printf(
                '<li><a class="sibnav-tab" href="%1$s"%2$s title="%3$s">%4$s<span>%5$s</span>%6$s%7$s</a></li>',
                esc_url( self::tab_url( $tab ) ),
                $tid === $place['tab'] ? ' aria-current="page"' : '',
                esc_attr( $tab['desc'] ),
                wp_kses( Icons::svg( $tab['icon'], 16 ), Icons::allowed_html() ),
                esc_html( $tab['label'] ),
                $badge > 0 ? '<span class="sibnav-badge">' . (int) $badge . '</span>' : '',
                $tab['external'] ? wp_kses( Icons::svg( 'external', 12, 'sibnav-ext' ), Icons::allowed_html() ) . '<span class="screen-reader-text">' . esc_html__( '(another page)', 'sales-igniter-rentals-bookings-lite' ) . '</span>' : ''
            );
        }
        echo '</ul></nav></div>';
    }

    /** A tab's address in the strip: its own, plus the open page's values of the args it keeps (a report's period). */
    private static function tab_url( array $tab ) {
        $url = Registry::url( $tab );
        if ( empty( $tab['keep'] ) || '' === (string) $tab['page'] ) {
            return $url;
        }
        $keep = [];
        foreach ( $tab['keep'] as $key ) {
            // Read-only: carried into a link, escaped there; nothing is saved.
            if ( isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) && ! isset( $tab['args'][ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only
                $keep[ $key ] = rawurlencode( sanitize_text_field( wp_unslash( (string) $_GET[ $key ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only
            }
        }
        return $keep ? add_query_arg( $keep, $url ) : $url;
    }

    /* ------------------------------------------------------------------ Screen Options and Help */

    /** @return string[] the navigation's pages that keep Screen Options (none by default) */
    public static function screen_options_pages() {
        /**
         * The admin pages (`?page=` slugs) of the Rentals navigation that keep Screen Options. Every
         * page with a place in the navigation shows neither Screen Options nor the Help tab (WooCommerce
         * adds its Help to every page it counts as its own); a page that lets the user hide list columns
         * or pick how many rows a page shows there can keep Screen Options through this filter.
         *
         * @since 1.0.18
         *
         * @param string[] $pages none
         */
        return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'sibooking_nav_screen_options_pages', [] ) ), 'strlen' ) );
    }

    /** The open page's `?page=` slug. */
    private static function page_slug() {
        // Read-only screen detection; nothing is saved.
        return isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection
    }

    /** Whether the open admin page has a place in the navigation (it then shows no Help tab). */
    private static function is_plain() {
        return '' !== self::page_slug() && null !== self::place();
    }

    /** `screen_options_show_screen`: no Screen Options on the navigation's pages, except `screen_options_pages()`. */
    public function screen_options_shown( $show ) {
        if ( ! self::is_plain() || self::choice() ) {
            return $show; // (while users choose the layout, Screen Options holds that choice)
        }
        return in_array( self::page_slug(), self::screen_options_pages(), true ) ? $show : false;
    }

    /** No Help tab on the navigation's pages (WooCommerce adds its own to every page it counts as its own). */
    public function drop_help() {
        if ( ! self::is_plain() || ! function_exists( 'get_current_screen' ) ) {
            return;
        }
        $screen = get_current_screen();
        if ( $screen ) {
            $screen->remove_help_tabs();
            $screen->set_help_sidebar( '' );
        }
    }

    /** Screen Options on our pages, while users choose the layout (`choice()`): the menu layout and the side column's rail. */
    public function screen_settings( $settings, $screen = null ) {
        if ( ! self::choice() || ! self::place() ) {
            return $settings;
        }
        $mode  = self::mode();
        $out   = '<fieldset class="metabox-prefs sibnav-prefs"><legend>' . esc_html__( 'Rentals menu', 'sales-igniter-rentals-bookings-lite' ) . '</legend>';
        $names = [
            self::BOTH => __( 'Top bar and side menu', 'sales-igniter-rentals-bookings-lite' ),
            self::TOP  => __( 'Top bar only', 'sales-igniter-rentals-bookings-lite' ),
            self::SIDE => __( 'Side menu only', 'sales-igniter-rentals-bookings-lite' ),
        ];
        foreach ( $names as $key => $label ) {
            $out .= sprintf(
                '<label><input type="radio" name="sibnav_mode" value="%1$s"%2$s> %3$s</label> ',
                esc_attr( $key ),
                checked( $key, $mode, false ),
                esc_html( $label )
            );
        }
        $out .= sprintf(
            '<label><input type="checkbox" name="sibnav_rail" value="1"%1$s> %2$s</label>',
            checked( self::rail(), true, false ),
            esc_html__( 'Fold the side menu to icons', 'sales-igniter-rentals-bookings-lite' )
        );
        $out .= '</fieldset>';
        return $settings . $out;
    }

    /* ------------------------------------------------------------------ Ctrl+K */

    /**
     * The Ctrl+K commands: every entry and tab the user may open, each menu's main button and
     * whatever a plugin adds (`sibooking_nav_commands`).
     *
     * @return array<int, array{name: string, label: string, url: string, search: string}>
     */
    public static function command_list() {
        $out  = [];
        $seen = []; // addresses with a command: one per address (an entry's own, else the first tab's)
        foreach ( Registry::trees() as $tree ) {
            foreach ( self::all_entries( $tree ) as $e ) {
                if ( '' === $e['tab'] ) {
                    $seen[ $e['target'] ] = true;
                }
            }
        }
        foreach ( Registry::trees() as $mid => $tree ) {
            $m       = $tree['menu']['label'];
            $entries = $tree['top'];
            foreach ( $tree['groups'] as $group ) {
                $entries += $group['entries'];
            }
            foreach ( $entries as $eid => $e ) {
                if ( '' !== $e['tab'] ) {
                    continue; // a link to a tab: the tab's own command opens it
                }
                $out[] = [
                    'name'   => 'sibooking-nav/' . $mid . '/' . $eid,
                    /* translators: 1: a menu (Rentals), 2: one of its pages (Bookings) */
                    'label'  => sprintf( __( '%1$s: %2$s', 'sales-igniter-rentals-bookings-lite' ), $m, $e['label'] ),
                    'url'    => $e['target'],
                    'search' => $e['desc'],
                ];
                if ( count( $e['tabs'] ) < 2 ) {
                    continue;
                }
                foreach ( $e['tabs'] as $tid => $t ) {
                    if ( isset( $seen[ Registry::url( $t ) ] ) ) {
                        continue; // the entry's own command (or another tab's) opens it already
                    }
                    $seen[ Registry::url( $t ) ] = true;
                    $out[] = [
                        'name'   => 'sibooking-nav/' . $mid . '/' . $eid . '/' . $tid,
                        /* translators: 1: a menu (Rentals), 2: one of its pages (Send & Return), 3: a tab of that page (Pick list) */
                        'label'  => sprintf( __( '%1$s: %2$s › %3$s', 'sales-igniter-rentals-bookings-lite' ), $m, $e['label'], $t['label'] ),
                        'url'    => Registry::url( $t ),
                        'search' => $t['desc'],
                    ];
                }
            }
            $action = $tree['menu']['action'];
            if ( $action && ( empty( $action['cap'] ) || current_user_can( $action['cap'] ) ) ) {
                $out[] = [ 'name' => 'sibooking-nav/' . $mid . '/action', 'label' => (string) $action['label'], 'url' => (string) $action['url'], 'search' => $m ];
            }
        }
        /**
         * More Ctrl+K commands: [ 'name' (unique), 'label', 'url', 'cap' (optional), 'search' (more
         * words it is found by, optional) ].
         *
         * @since 1.0.18
         *
         * @param array $commands the entries, tabs and main buttons of every navigation menu
         */
        $extra = (array) apply_filters( 'sibooking_nav_commands', [] );
        foreach ( $extra as $c ) {
            if ( ! is_array( $c ) || empty( $c['name'] ) || empty( $c['label'] ) || empty( $c['url'] ) ) {
                continue;
            }
            if ( ! empty( $c['cap'] ) && ! current_user_can( $c['cap'] ) ) {
                continue;
            }
            $out[] = [ 'name' => (string) $c['name'], 'label' => (string) $c['label'], 'url' => (string) $c['url'], 'search' => (string) ( $c['search'] ?? '' ) ];
        }
        return $out;
    }

    /** The search commands ("Find a booking: “…”"), one per menu with a search box the user may open. */
    public static function search_list() {
        $out = [];
        foreach ( Registry::trees() as $mid => $tree ) {
            $s = $tree['menu']['search'];
            if ( $s && Registry::page_exists( $s['page'] ) ) {
                $out[] = [ 'name' => 'sibooking-nav/' . $mid . '/search', 'label' => (string) ( $s['label'] ?? '' ), 'url' => add_query_arg( 'page', rawurlencode( $s['page'] ), admin_url( 'admin.php' ) ) ];
            }
        }
        return $out;
    }

    /** Register the commands with WordPress's command palette (WordPress 6.9+; nothing happens without it). */
    public function commands() {
        if ( ! Registry::has_snapshot() || ! wp_script_is( 'wp-commands', 'registered' ) ) {
            return;
        }
        $list = self::command_list();
        if ( ! $list ) {
            return;
        }
        $data = [
            'commands' => $list,
            'searches' => self::search_list(),
            /* translators: 1: what is searched (Find a booking), 2: the words typed */
            'template' => __( '%1$s: “%2$s”', 'sales-igniter-rentals-bookings-lite' ),
        ];
        wp_register_script( 'sibooking-nav-commands', false, [ 'wp-commands', 'wp-data' ], SIBOOKING_VERSION, true );
        wp_enqueue_script( 'sibooking-nav-commands' );
        wp_add_inline_script( 'sibooking-nav-commands', 'window.sibNavCommands=' . wp_json_encode( $data ) . ';' . self::commands_js() );
    }

    /** The few lines that hand the list to the palette. */
    private static function commands_js() {
        return <<<'JS'
(function(wp,d){if(!wp||!wp.data||!wp.commands||!d)return;var st=wp.commands.store,dp=wp.data.dispatch(st);if(!dp||!dp.registerCommand)return;
function go(u){return function(o){if(o&&o.close)o.close();window.location.href=u;};}
d.commands.forEach(function(c){dp.registerCommand({name:c.name,label:c.label,searchLabel:c.label+' '+(c.search||''),callback:go(c.url)});});
if(dp.registerCommandLoader&&d.searches.length){var memo={};dp.registerCommandLoader({name:'sibooking-nav/search',hook:function(a){var q=((a&&a.search)||'').trim();if(!memo[q]){memo[q]=q.length<2?[]:d.searches.map(function(s){return{name:s.name+'/'+q,label:d.template.replace('%1$s',s.label).replace('%2$s',q),callback:go(s.url+'&s='+encodeURIComponent(q))};});}return{commands:memo[q],isLoading:false};}});}
})(window.wp,window.sibNavCommands);
JS;
    }
}
