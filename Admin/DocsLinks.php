<?php

namespace Sibooking\Admin;

use Sibooking\Admin\Nav\Nav;
use Sibooking\Includes\LoadAssets;

/**
 * "Docs" links: a settings tab, a setting or a screen with a page in the documentation links to
 * it, opening in a new tab; the navigation gets a Help entry, the documentation's front page on
 * every screen. Nothing is fetched from the admin: these are plain links.
 *
 * Each plugin keeps one map, Model/docs-map.json: `screens` (a navigation tab or entry id),
 * `tabs` (a settings tab: an accordion's field key, or a panel's slug) and `fields` (a setting's
 * field key), each naming a page of the documentation. A plugin adds its map's path through
 * `sibooking_docs_maps`; a later map can replace an earlier entry. What has no page has no entry,
 * so it gets no link. tests/unit/Admin/DocsMapUrlsTest.php fails when a mapped page is gone.
 *
 * Assets/admin/js/sibooking-docs.js places the links, from what config() hands it. Only the
 * settings shell has tabs, so the classic admin look gets the setting and screen links only.
 */
class DocsLinks {

    /** What a map's entries are relative to: the folder the pages live in. Not a page to send anyone to: nothing is listed there. */
    const HOME = 'https://rentalbookingsoftware.com/docs/';

    /** The documentation's front page: the WooCommerce knowledge base, every section and page of it. */
    const FRONT = 'https://rentalbookingsoftware.com/doc/woocommerce-wordpress-bookings-tours/';

    /** The parts of a map. */
    const SECTIONS = [ 'screens', 'tabs', 'fields' ];

    /** The script and stylesheet handle. */
    const HANDLE = 'sibooking-docs';

    /** @var array<string, array<string, string>>|null the merged maps of this request */
    private static $map = null;

    public function init() {
        // after LoadAssets registered sibooking-admin (priority 10), which builds the shells
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ], 20 );
        add_filter( 'sibooking_docs_placed', [ $this, 'placed' ] );
    }

    /**
     * `sibooking_docs_placed`: a plugin that prints its own Docs links asks this before printing a
     * screen's: true on the screens of the navigation, where this class places that link.
     *
     * @param bool $placed
     * @return bool
     */
    public function placed( $placed ) {
        return (bool) $placed || (bool) Nav::place();
    }

    /**
     * The map files: this plugin's, then what other plugins add.
     *
     * @return string[] absolute paths
     */
    public static function files() {
        /**
         * The docs maps behind the Docs links. A plugin with screens, settings tabs or settings of
         * its own adds the path of its JSON map: `screens`, `tabs` and `fields`, each a key => a
         * page of the documentation (relative to the documentation's home, or a full https://
         * address). Entries of a later map replace earlier ones. See Admin\DocsLinks.
         *
         * @since 1.0.23
         *
         * @param string[] $files absolute paths, this plugin's map first
         */
        $files = (array) apply_filters( 'sibooking_docs_maps', [ SIBOOKING_PLUGIN_ROOT . 'Model/docs-map.json' ] );
        return array_values( array_filter( array_map( 'strval', $files ), 'strlen' ) );
    }

    /**
     * A map entry's address: relative to the documentation's home, or a full https:// one.
     *
     * @param mixed $entry
     * @return string '' for anything else, so a bad entry is no link
     */
    public static function address( $entry ) {
        $entry = is_string( $entry ) ? trim( $entry ) : '';
        if ( '' === $entry ) {
            return '';
        }
        if ( 0 === strpos( $entry, 'https://' ) ) {
            return $entry;
        }
        return preg_match( '#^[a-z][a-z0-9+.-]*:|^/#i', $entry ) ? '' : self::HOME . $entry;
    }

    /**
     * Every map merged: section => key => address.
     *
     * @return array<string, array<string, string>>
     */
    public static function map() {
        if ( null !== self::$map ) {
            return self::$map;
        }
        $map = array_fill_keys( self::SECTIONS, [] );
        foreach ( self::files() as $file ) {
            // A plugin's own file on this server, read once a request.
            $json = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            foreach ( self::SECTIONS as $section ) {
                foreach ( is_array( $json ) && isset( $json[ $section ] ) ? (array) $json[ $section ] : [] as $key => $entry ) {
                    $address = self::address( $entry );
                    if ( '' !== $address ) {
                        $map[ $section ][ (string) $key ] = $address;
                    } else {
                        unset( $map[ $section ][ (string) $key ] );
                    }
                }
            }
        }
        self::$map = $map;
        return $map;
    }

    /** Forget the merged maps (a test changed a filter). */
    public static function reset() {
        self::$map = null;
    }

    /**
     * The address of a key's page.
     *
     * @param string $section one of SECTIONS
     * @param string $key
     * @return string '' when it has no page
     */
    public static function url( $section, $key ) {
        $map = self::map();
        return $map[ $section ][ (string) $key ] ?? '';
    }

    /**
     * The map keys of the open screen, most exact first: `page:tab` for a page with tabs of its own
     * (`?tab=` or `?view=`), the page, then its navigation tab, or its entry when it has none. An
     * entry's page is never the fallback for one of its tabs: another plugin's tab there is about
     * something else.
     *
     * @param array{menu: string, entry: string, tab: string} $place
     * @return string[]
     */
    public static function screen_keys( array $place ) {
        // Read-only screen detection (which admin page this is, sanitised); nothing is saved.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- screen detection
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        $tab  = '';
        foreach ( [ 'tab', 'view' ] as $arg ) {
            if ( '' === $tab && isset( $_GET[ $arg ] ) && is_string( $_GET[ $arg ] ) ) {
                $tab = sanitize_key( wp_unslash( $_GET[ $arg ] ) );
            }
        }
        // phpcs:enable
        $keys = '' !== $page && '' !== $tab ? [ $page . ':' . $tab ] : [];
        if ( '' !== $page ) {
            $keys[] = $page;
        }
        $keys[] = '' !== (string) $place['tab'] ? (string) $place['tab'] : (string) $place['entry'];
        return $keys;
    }

    /**
     * The open screen's page, and whether it is one tab's own page (`page:tab`).
     *
     * @return array{url: string, tab: bool}|null null when the screen has no page or no place in the navigation
     */
    private static function screen_match() {
        $place = Nav::place();
        if ( ! $place ) {
            return null;
        }
        foreach ( self::screen_keys( $place ) as $key ) {
            $url = self::url( 'screens', $key );
            if ( '' !== $url ) {
                return [ 'url' => $url, 'tab' => false !== strpos( $key, ':' ) ];
            }
        }
        return null;
    }

    /**
     * The open screen's page.
     *
     * @return string '' when the screen has no page or no place in the navigation
     */
    public static function screen_url() {
        $match = self::screen_match();
        return $match ? $match['url'] : '';
    }

    /** Where the navigation's Help entry goes: the documentation's front page, on every screen. The screen's own page is its Docs link. */
    public static function help_url() {
        return self::FRONT;
    }

    /**
     * What the script needs. `screen` is empty when the open screen has no page.
     *
     * @return array<string, mixed>
     */
    public static function config() {
        $map = self::map();
        return [
            'tabs'   => (object) $map['tabs'],
            'fields' => (object) $map['fields'],
            'screen' => self::screen_url(),
            // the page is one tab's own (a screen whose tabs open different pages): its link names the tab too
            'screenTab' => (bool) ( self::screen_match()['tab'] ?? false ),
            'i18n'   => [
                'docs'  => __( 'Docs', 'sales-igniter-rentals-bookings-lite' ),
                /* translators: %s: a settings tab, a setting or a screen, e.g. Calendar */
                'named' => __( 'Docs for %s (opens in a new tab)', 'sales-igniter-rentals-bookings-lite' ),
            ],
        ];
    }

    public function enqueue() {
        // Read-only screen detection (which admin page this is, sanitised); nothing is saved.
        $page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection
        if ( ! Nav::place() && ! in_array( $page, LoadAssets::settings_pages(), true ) ) {
            return;
        }
        $assets = new LoadAssets();
        $css    = 'Assets/admin/css/sibooking-docs.css';
        $js     = 'Assets/admin/js/sibooking-docs.js';
        // after the script that builds the shells, whose rows the links go in
        $deps = wp_script_is( 'sibooking-admin', 'enqueued' ) ? [ 'jquery', 'sibooking-admin' ] : [ 'jquery' ];
        wp_enqueue_style( 'dashicons' );
        wp_enqueue_style( self::HANDLE, LoadAssets::url( $css ), [], $assets->fileVersion( '/' . $css ) );
        wp_enqueue_script( self::HANDLE, LoadAssets::url( $js ), $deps, $assets->fileVersion( '/' . $js ), true );
        wp_localize_script( self::HANDLE, 'sibookingDocs', self::config() );
    }
}
