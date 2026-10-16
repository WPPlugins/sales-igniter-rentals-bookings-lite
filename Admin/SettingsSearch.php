<?php

namespace Sibooking\Admin;

use Sibooking\Includes\AdminUi;
use Sibooking\Includes\LoadAssets;
use Sibooking\Model\Capabilities;

/**
 * The search box of Rentals > Settings and of every options page that shares its settings
 * shell (`sibooking_admin_settings_pages`): typing filters the page's settings in place,
 * across all of its tabs (Assets/admin/js/settings-search.js).
 *
 * Every tab of a settings page is in the page as it loads (the field framework's accordions,
 * and the panels other plugins print as `.sib-extra-tab`), so the script searches the page
 * itself. The other settings pages are separate page loads: for them this class builds a
 * small index from their field groups (labels, instructions, option names; never their HTML),
 * and the script lists them under "Also in" with the search carried over (`?sib_search=`).
 *
 * Free, like the rest of this plugin: nothing here depends on another plugin being active.
 */
class SettingsSearch {

    const HANDLE = 'sibooking-settings-search';

    /** Query argument that opens a settings page with this search already typed. */
    const QUERY = 'sib_search';

    /** Searches shorter than this filter nothing. */
    const MIN_LENGTH = 2;

    /** Longest stretch of a field's help text or note that goes into the index. */
    const TEXT_LIMIT = 400;

    public function init() {
        // after LoadAssets registered sibooking-admin (priority 10), which builds the shell
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ], 20 );
    }

    /** The settings page this request shows ('' when it is not one of them). */
    public static function current_page() {
        // Read-only screen detection (which admin page this is, sanitised); nothing is saved.
        $page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection
        return in_array( $page, LoadAssets::settings_pages(), true ) ? $page : '';
    }

    public function enqueue() {
        $page = self::current_page();
        // the classic admin UI has no settings shell (no tabs) to filter
        if ( '' === $page || ! AdminUi::is_modern() || ! wp_script_is( 'sibooking-admin', 'registered' ) ) {
            return;
        }
        $rel = 'Assets/admin/js/settings-search.js';
        wp_enqueue_script( self::HANDLE, LoadAssets::url( $rel ), [ 'jquery', 'wp-i18n', 'sibooking-admin' ], ( new LoadAssets() )->fileVersion( '/' . $rel ), true );
        wp_set_script_translations( self::HANDLE, 'sales-igniter-rentals-bookings-lite', SIBOOKING_PLUGIN_ROOT . 'Languages' );
        wp_localize_script( self::HANDLE, 'sibookingSettingsSearch', [
            'query'     => self::QUERY,
            'minLength' => self::MIN_LENGTH,
            'pages'     => self::index( $page ),
            'place'     => self::in_column() ? 'column' : 'top',
        ] );
    }

    /**
     * Whether the search box sits at the top of the settings' tab column (Rentals > Settings)
     * instead of in the page's title row, at the top of the page (the default).
     */
    public static function in_column() {
        /**
         * Whether the settings search box sits at the top of the tab column on Rentals > Settings,
         * where it was until 1.0.18, instead of in the title row at the top of the page.
         *
         * @since 1.0.18
         *
         * @param bool $in_column false: the top of the page
         */
        return (bool) apply_filters( 'sibooking_settings_search_in_column', false );
    }

    /**
     * The other settings pages this user may open, each with the settings it holds.
     *
     * @param string $current the page being shown, left out (its own tabs are searched in place)
     * @return array<int, array{slug: string, title: string, url: string, entries: array<int, array{l: string, s: string, h: string}>}>
     *         per entry: l = the label, s = the section (tab) it is in, h = everything it is found by
     */
    public static function index( $current = '' ) {
        $pages = [];
        foreach ( LoadAssets::settings_pages() as $slug ) {
            if ( $slug === $current || ! self::can_open( $slug ) ) {
                continue;
            }
            $entries = self::entries( $slug );
            if ( ! $entries ) {
                continue;
            }
            $pages[] = [
                'slug'    => $slug,
                'title'   => self::title( $slug ),
                'url'     => add_query_arg( 'page', rawurlencode( $slug ), admin_url( 'admin.php' ) ),
                'entries' => $entries,
            ];
        }
        /**
         * The settings pages the settings search lists under "Also in": every page in
         * `sibooking_admin_settings_pages` but the one shown, with the settings found on it.
         * A plugin whose settings live on a page of its own (not a field-group options page)
         * adds that page here, so a search on Rentals > Settings points to it. Each entry of a
         * page is [ 'l' => label, 's' => section or tab, 'h' => the text it is found by: label,
         * help text, option name ]; a page or entry without them is dropped.
         *
         * @since 1.0.16
         *
         * @param array  $pages   list of [ 'slug', 'title', 'url', 'entries' ]
         * @param string $current the settings page being shown
         */
        $pages = (array) apply_filters( 'sibooking_settings_search_index', $pages, (string) $current );
        $out   = [];
        foreach ( $pages as $page ) {
            if ( ! is_array( $page ) || empty( $page['slug'] ) || empty( $page['url'] ) || empty( $page['entries'] ) || ! is_array( $page['entries'] ) ) {
                continue;
            }
            $entries = [];
            foreach ( $page['entries'] as $entry ) {
                if ( is_array( $entry ) && isset( $entry['h'] ) && '' !== trim( (string) $entry['h'] ) ) {
                    $entries[] = [ 'l' => (string) ( $entry['l'] ?? '' ), 's' => (string) ( $entry['s'] ?? '' ), 'h' => (string) $entry['h'] ];
                }
            }
            if ( $entries ) {
                $out[] = [ 'slug' => (string) $page['slug'], 'title' => (string) ( $page['title'] ?? $page['slug'] ), 'url' => esc_url_raw( (string) $page['url'] ), 'entries' => $entries ];
            }
        }
        return $out;
    }

    /**
     * The settings of one options page, from its field groups: one entry per top-level field,
     * in the tab (accordion) it sits in. Accordions and tabs are the sections, not entries; a
     * repeater's or group's own fields are found through it.
     *
     * @param string $slug options page slug
     * @return array<int, array{l: string, s: string, h: string}>
     */
    public static function entries( $slug ) {
        if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
            return [];
        }
        $out = [];
        foreach ( (array) acf_get_field_groups( [ 'options_page' => (string) $slug ] ) as $group ) {
            $section = '';
            foreach ( (array) acf_get_fields( $group ) as $field ) {
                if ( ! is_array( $field ) ) {
                    continue;
                }
                $type = (string) ( $field['type'] ?? '' );
                if ( 'accordion' === $type || 'tab' === $type ) {
                    $section = empty( $field['endpoint'] ) ? self::plain( $field['label'] ?? '' ) : '';
                    continue;
                }
                $label = self::plain( $field['label'] ?? '' );
                $text  = self::haystack( $field );
                if ( '' === $label && '' === trim( $text ) ) {
                    continue;
                }
                $out[] = [ 'l' => $label, 's' => $section, 'h' => $text ];
            }
        }
        return $out;
    }

    /**
     * What one field is found by: its label, help text (or a note's text), its name, the
     * option it is stored in (`options_<name>`) and its key; a repeater or group adds its
     * own fields'.
     *
     * @param array $field
     * @return string
     */
    private static function haystack( array $field ) {
        $parts = [ self::plain( $field['label'] ?? '' ), self::plain( $field['instructions'] ?? '', self::TEXT_LIMIT ) ];
        if ( 'message' === ( $field['type'] ?? '' ) ) {
            $parts[] = self::plain( $field['message'] ?? '', self::TEXT_LIMIT );
        }
        $name = (string) ( $field['name'] ?? '' );
        if ( '' !== $name ) {
            $parts[] = $name;
            $parts[] = 'options_' . $name;
        }
        $parts[] = (string) ( $field['key'] ?? '' );
        foreach ( [ 'sub_fields', 'layouts' ] as $children ) {
            foreach ( (array) ( $field[ $children ] ?? [] ) as $child ) {
                if ( is_array( $child ) ) {
                    // a flexible content layout carries its own sub_fields
                    $parts[] = self::haystack( $child );
                }
            }
        }
        return implode( ' | ', array_filter( $parts, 'strlen' ) );
    }

    /**
     * Text without markup or runs of white space, cut at $limit characters (0 = whole).
     *
     * @param mixed $text
     * @param int   $limit
     * @return string
     */
    private static function plain( $text, $limit = 0 ) {
        $text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $text ) ) );
        return $limit > 0 && function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : $text;
    }

    /** May the current user open this options page? Its own capability, or the settings one. */
    private static function can_open( $slug ) {
        $page = function_exists( 'acf_get_options_page' ) ? acf_get_options_page( $slug ) : null;
        $cap  = is_array( $page ) && ! empty( $page['capability'] ) ? (string) $page['capability'] : Capabilities::cap( Capabilities::CONFIGURE );
        return current_user_can( $cap );
    }

    /** The page's title as its menu shows it, or its slug. */
    private static function title( $slug ) {
        $page = function_exists( 'acf_get_options_page' ) ? acf_get_options_page( $slug ) : null;
        if ( is_array( $page ) && ! empty( $page['page_title'] ) ) {
            return self::plain( $page['page_title'] );
        }
        return (string) $slug;
    }
}
