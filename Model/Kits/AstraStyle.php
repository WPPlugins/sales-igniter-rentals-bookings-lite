<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A kit's astra.json: Astra's nine global colours, heading and body fonts, link
 * colours and button radius. Free Astra settings only; nothing here needs or
 * touches Astra Pro.
 *
 * Runs only when Astra (or a child of it) is the active theme. The fonts are
 * the kit's self-hosted files (Model\Kits\Fonts), and Runtime drops those
 * families from Astra's Google Fonts request, so a kit never makes the site
 * load fonts from Google.
 *
 *   { "palette": [ 9 × "#rrggbb" ],
 *     "settings": { "headings-font-family": "'DM Serif Display', Georgia, serif", "headings-font-weight": "400",
 *                   "body-font-family": "…", "body-font-weight": "400", "link-color": "#…", "link-h-color": "#…",
 *                   "button-radius-fields": { "desktop": { "top": "999", … }, "desktop-unit": "px", … } } }
 *
 * No init(): InitLoader skips it.
 */
class AstraStyle {

	const SETTINGS_OPTION = 'astra-settings';

	const PALETTES_OPTION = 'astra-color-palettes';

	/** The astra-settings keys a kit may set. */
	const KEYS = [
		'headings-font-family',
		'headings-font-weight',
		'body-font-family',
		'body-font-weight',
		'link-color',
		'link-h-color',
		'text-color',
		'theme-color',
		'button-radius-fields',
		'secondary-button-radius-fields',
	];

	/** Astra (or a child theme of it) is active. */
	public static function is_active() {
		return 'astra' === get_template();
	}

	/**
	 * The Astra styling stored now, as an astra.json.
	 *
	 * @return array|null
	 */
	public static function current() {
		if ( ! self::is_active() ) {
			return null;
		}
		$settings = self::stored();
		$out      = [ 'palette' => self::current_palette(), 'settings' => [] ];
		foreach ( self::KEYS as $k ) {
			if ( isset( $settings[ $k ] ) && '' !== $settings[ $k ] ) {
				$out['settings'][ $k ] = $settings[ $k ];
			}
		}
		return $out;
	}

	/** The nine colours of the palette Astra is using now. */
	public static function current_palette() {
		$p   = self::stored( self::PALETTES_OPTION, [] );
		$cur = is_array( $p ) ? ( $p['currentPalette'] ?? 'palette_1' ) : 'palette_1';
		if ( is_array( $p ) && isset( $p['palettes'][ $cur ] ) && is_array( $p['palettes'][ $cur ] ) ) {
			return array_values( $p['palettes'][ $cur ] );
		}
		$s = self::stored();
		if ( is_array( $s ) && isset( $s['global-color-palette']['palette'] ) ) {
			return array_values( (array) $s['global-color-palette']['palette'] );
		}
		// nothing stored yet (a fresh Astra install): the colours Astra is showing are its defaults
		if ( is_callable( [ 'Astra_Global_Palette', 'get_default_color_palette' ] ) ) {
			$d   = call_user_func( [ 'Astra_Global_Palette', 'get_default_color_palette' ] );
			$cur = is_array( $d ) ? ( $d['currentPalette'] ?? 'palette_1' ) : 'palette_1';
			if ( isset( $d['palettes'][ $cur ] ) && is_array( $d['palettes'][ $cur ] ) ) {
				return array_values( $d['palettes'][ $cur ] );
			}
		}
		return [];
	}

	/**
	 * Kit palette roles from Astra's nine slots (Theme, Link hover, Heading,
	 * Text, Background, Extra 1–4), for an export.
	 */
	public static function palette_roles( array $p ) {
		$roles = [ 0 => 'primary', 1 => 'primary_dark', 2 => 'ink', 3 => 'muted', 4 => 'surface', 6 => 'dark', 7 => 'line', 8 => 'ground' ];
		$out   = [];
		foreach ( $roles as $i => $role ) {
			if ( isset( $p[ $i ] ) && preg_match( '/^#[0-9a-fA-F]{6}$/', (string) $p[ $i ] ) ) {
				$out[ $role ] = strtoupper( $p[ $i ] );
			}
		}
		if ( isset( $out['primary'] ) ) {
			$out['link']        = $out['primary'];
			$out['accent']      = $out['primary'];
			$out['primary_ink'] = '#FFFFFF';
		}
		return $out;
	}

	/**
	 * Apply a kit's astra.json.
	 *
	 * @return array|\WP_Error [ 'before' => [ settings subset, palettes option ], 'applied' => fingerprint ]
	 */
	public static function apply( Kit $kit ) {
		if ( ! self::is_active() ) {
			return new \WP_Error( 'sibooking_kit_astra', __( 'Astra is not the active theme.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$file = $kit->astra_file();
		$data = $file ? $kit->json( $file ) : null;
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'sibooking_kit_astra', __( 'This rental theme has no Astra settings.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$settings = self::stored();
		$palettes = self::stored( self::PALETTES_OPTION, null );

		$before = [ 'settings' => [], 'palettes' => $palettes, 'global' => $settings['global-color-palette'] ?? null ];
		foreach ( self::KEYS as $k ) {
			$before['settings'][ $k ] = array_key_exists( $k, $settings ) ? $settings[ $k ] : null;
		}

		foreach ( (array) ( $data['settings'] ?? [] ) as $k => $v ) {
			if ( in_array( $k, self::KEYS, true ) ) {
				$settings[ $k ] = self::clean( $k, $v );
			}
		}
		$palette = array_values( array_filter( (array) ( $data['palette'] ?? [] ), static function ( $c ) {
			return is_string( $c ) && preg_match( '/^(#[0-9a-fA-F]{3,8}|rgba?\([0-9.,\s%]+\))$/', $c );
		} ) );
		if ( 9 === count( $palette ) ) {
			$settings['global-color-palette'] = array_merge(
				is_array( $settings['global-color-palette'] ?? null ) ? $settings['global-color-palette'] : [],
				[ 'palette' => $palette ]
			);
			$p   = is_array( $palettes ) ? $palettes : [ 'currentPalette' => 'palette_1', 'palettes' => [] ];
			$cur = $p['currentPalette'] ?? 'palette_1';
			$p['palettes'][ $cur ] = $palette;
			update_option( self::PALETTES_OPTION, $p );
		}
		update_option( self::SETTINGS_OPTION, $settings );
		self::flush();
		return [ 'before' => $before, 'applied' => self::fingerprint() ];
	}

	/**
	 * Put Astra's settings back, if they still hold what the kit set.
	 *
	 * @return bool|null true restored, false kept (changed since), null nothing to do
	 */
	public static function restore( array $before, $applied ) {
		if ( ! $before ) {
			return null;
		}
		if ( self::fingerprint() !== $applied ) {
			return false;
		}
		$settings = self::stored();
		foreach ( (array) ( $before['settings'] ?? [] ) as $k => $v ) {
			if ( null === $v ) {
				unset( $settings[ $k ] );
			} else {
				$settings[ $k ] = $v;
			}
		}
		if ( null === ( $before['global'] ?? null ) ) {
			unset( $settings['global-color-palette'] );
		} else {
			$settings['global-color-palette'] = $before['global'];
		}
		update_option( self::SETTINGS_OPTION, $settings );
		if ( null === ( $before['palettes'] ?? null ) ) {
			delete_option( self::PALETTES_OPTION );
		} else {
			update_option( self::PALETTES_OPTION, $before['palettes'] );
		}
		self::flush();
		return true;
	}

	/** What the kit-controlled part of Astra's settings looks like now. */
	public static function fingerprint() {
		$s   = self::stored();
		$sub = [];
		foreach ( self::KEYS as $k ) {
			$sub[ $k ] = $s[ $k ] ?? null;
		}
		$sub['palette'] = self::current_palette();
		return md5( (string) wp_json_encode( $sub ) );
	}

	/**
	 * An Astra option as stored, without the option_* filters a site may run on
	 * it (a child theme or a demo overlay that recolours per request): the kit
	 * changes what is stored, and must back up what is stored.
	 */
	public static function stored( $option = self::SETTINGS_OPTION, $default = [] ) {
		global $wp_filter;
		$hook  = 'option_' . $option;
		$saved = [];
		// the callbacks on option_<name> are taken off for this one read and put back in order
		if ( isset( $wp_filter[ $hook ] ) && $wp_filter[ $hook ] instanceof \WP_Hook ) {
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$saved[] = [ $cb['function'], (int) $priority, (int) $cb['accepted_args'] ];
				}
			}
			foreach ( $saved as $s ) {
				remove_filter( $hook, $s[0], $s[1] );
			}
		}
		$v = get_option( $option, $default );
		foreach ( $saved as $s ) {
			add_filter( $hook, $s[0], $s[1], $s[2] );
		}
		if ( self::SETTINGS_OPTION === $option ) {
			return is_array( $v ) ? $v : [];
		}
		return $v;
	}

	/** Family names the kit's astra.json asks for (to keep them off Google). */
	public static function families( array $data ) {
		$out = [];
		foreach ( [ 'headings-font-family', 'body-font-family' ] as $k ) {
			$v = (string) ( $data['settings'][ $k ] ?? '' );
			if ( preg_match( '/^\s*[\'"]?([^,\'"]+)/', $v, $m ) ) {
				$out[] = trim( $m[1] );
			}
		}
		return array_values( array_unique( array_filter( $out ) ) );
	}

	private static function clean( $k, $v ) {
		if ( is_array( $v ) ) {
			array_walk_recursive( $v, static function ( &$x ) {
				$x = is_scalar( $x ) ? sanitize_text_field( (string) $x ) : '';
			} );
			return $v;
		}
		if ( in_array( $k, [ 'link-color', 'link-h-color', 'text-color', 'theme-color' ], true ) ) {
			return preg_match( '/^#[0-9a-fA-F]{3,8}$/', (string) $v ) ? (string) $v : '';
		}
		// font stacks keep their quotes
		return trim( preg_replace( '/[^A-Za-z0-9 ,\'"._-]/', '', (string) $v ) );
	}

	/** Astra caches its options and writes a dynamic stylesheet per request. */
	private static function flush() {
		if ( is_callable( [ 'Astra_Theme_Options', 'refresh' ] ) ) {
			call_user_func( [ 'Astra_Theme_Options', 'refresh' ] );
		}
		wp_cache_delete( 'alloptions', 'options' );
	}
}
