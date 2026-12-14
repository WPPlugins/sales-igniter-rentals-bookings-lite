<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Kit styling for classic and hybrid WordPress themes (anything other than Astra
 * and block/FSE themes, which keep AstraStyle and BlockStyle respectively).
 *
 * Combines two layers:
 * 1. Native theme adapters for popular free themes (Kadence, Blocksy, GeneratePress,
 *    OceanWP, Storefront, Neve) that map the kit's palette, self-hosted fonts, button
 *    radii and full-width/no-title homepage layout meta into each theme's own options
 *    and theme_mods, with a snapshot + fingerprint so Remover restores them cleanly.
 * 2. A lightweight, strictly scoped universal runtime stylesheet (stored in
 *    `sibooking_kit_theme_styles` and printed by Runtime) that provides `--wp--preset--color--si-*`,
 *    `--wp--preset--font-family--si-*`, self-hosted typography, `.alignfull` / inner
 *    container width safety on kit-imported pages, and WooCommerce / calendar harmony
 *    on every classic, hybrid, or custom theme.
 *
 * No init(): InitLoader skips it.
 */
class ThemeStyle {

	/** kit id => [ 'theme' => stylesheet, 'template' => template, 'tokens' => array ] */
	const OPTION = 'sibooking_kit_theme_styles';

	/** Supported native classic theme adapters (template slug => display name). */
	const ADAPTERS = [
		'kadence'       => 'Kadence',
		'blocksy'       => 'Blocksy',
		'generatepress' => 'GeneratePress',
		'oceanwp'       => 'OceanWP',
		'storefront'    => 'Storefront',
		'neve'          => 'Neve',
	];

	/** Active parent theme slug, lowercased. */
	public static function active_template() {
		return strtolower( (string) get_template() );
	}

	/** Adapter key for a template slug: one of ADAPTERS keys, or 'generic'. */
	public static function adapter_key( $template = null ) {
		$tpl = null === $template ? self::active_template() : strtolower( (string) $template );
		return isset( self::ADAPTERS[ $tpl ] ) ? $tpl : 'generic';
	}

	/** Human-readable name for an adapter key (or active theme name for generic). */
	public static function adapter_label( $adapter = null ) {
		$key = null === $adapter ? self::adapter_key() : (string) $adapter;
		if ( isset( self::ADAPTERS[ $key ] ) ) {
			return self::ADAPTERS[ $key ];
		}
		$theme = wp_get_theme();
		$name  = (string) $theme->get( 'Name' );
		return '' !== $name ? $name : __( 'Active theme', 'sales-igniter-rentals-bookings-lite' );
	}

	/** True when the active theme is neither Astra nor a block theme. */
	public static function is_applicable() {
		return ! AstraStyle::is_active() && ! BlockStyle::is_block_theme();
	}

	/** Whether a kit carries palette, font, or block-style tokens we can apply. */
	public static function has_kit_styling( Kit $kit ) {
		return (bool) ( $kit->palette() || $kit->fonts() || '' !== $kit->block_style_file() );
	}

	/* ------------------------------------------------------------ tokens */

	/**
	 * Normalized design tokens from a kit: palette, fonts (heading/body) and radii.
	 *
	 * @return array{palette:array<string,string>,fonts:array<string,array>,radius:array<string,int>}
	 */
	public static function tokens( Kit $kit ) {
		$palette = [];
		foreach ( $kit->palette() as $role => $hex ) {
			if ( preg_match( '/^#[0-9a-fA-F]{6}$/', (string) $hex ) ) {
				$palette[ (string) $role ] = strtoupper( (string) $hex );
			}
		}
		// Fill any missing roles from style.json si-* palette entries.
		$style_file = $kit->block_style_file();
		$style      = $style_file ? $kit->json( $style_file ) : null;
		if ( is_array( $style ) ) {
			foreach ( (array) ( $style['settings']['color']['palette'] ?? [] ) as $c ) {
				$slug  = (string) ( $c['slug'] ?? '' );
				$color = (string) ( $c['color'] ?? '' );
				if ( 0 === strpos( $slug, 'si-' ) && preg_match( '/^#[0-9a-fA-F]{6}$/', $color ) ) {
					$role = str_replace( '-', '_', substr( $slug, 3 ) );
					if ( ! isset( $palette[ $role ] ) ) {
						$palette[ $role ] = strtoupper( $color );
					}
				}
			}
		}
		// Safe fallbacks so every adapter has every role.
		$primary = $palette['primary'] ?? '#0E7C86';
		$ink     = $palette['ink'] ?? '#1A202C';
		$surface = $palette['surface'] ?? '#FFFFFF';
		$palette = array_merge(
			[
				'primary'      => $primary,
				'primary_ink'  => '#FFFFFF',
				'primary_dark' => $primary,
				'accent'       => $primary,
				'ink'          => $ink,
				'muted'        => '#4A5568',
				'ground'       => '#F7FAFC',
				'surface'      => $surface,
				'line'         => '#E2E8F0',
				'dark'         => $ink,
				'link'         => $primary,
			],
			$palette
		);

		$fonts = [];
		foreach ( [ 'heading', 'body' ] as $role ) {
			$raw = $kit->fonts()[ $role ] ?? null;
			if ( is_array( $raw ) && ! empty( $raw['family'] ) ) {
				$family   = self::clean_font_name( (string) $raw['family'] );
				$fallback = self::clean_font_stack( (string) ( $raw['fallback'] ?? 'system-ui, -apple-system, sans-serif' ) );
				$weights  = array_values(
					array_filter(
						array_map(
							static function ( $f ) {
								return preg_replace( '/[^0-9]/', '', (string) ( $f['weight'] ?? '' ) );
							},
							(array) ( $raw['faces'] ?? [] )
						)
					)
				);
				$weight   = 'heading' === $role ? ( in_array( '700', $weights, true ) ? '700' : ( $weights ? end( $weights ) : '700' ) ) : ( in_array( '400', $weights, true ) ? '400' : ( $weights[0] ?? '400' ) );
				$fonts[ $role ] = [
					'family'   => $family,
					'fallback' => $fallback,
					'stack'    => "'" . $family . "'" . ( '' !== $fallback ? ', ' . $fallback : '' ),
					'weight'   => $weight,
				];
			}
		}
		if ( ! $fonts && is_array( $style ) ) {
			foreach ( (array) ( $style['settings']['typography']['fontFamilies'] ?? [] ) as $f ) {
				$slug = (string) ( $f['slug'] ?? '' );
				if ( 'si-heading' === $slug || 'si-body' === $slug ) {
					$role   = substr( $slug, 3 );
					$stack  = self::clean_font_stack( (string) ( $f['fontFamily'] ?? '' ) );
					$family = self::clean_font_name( (string) ( $f['name'] ?? explode( ',', $stack )[0] ) );
					if ( '' !== $family ) {
						$fonts[ $role ] = [
							'family'   => $family,
							'fallback' => 'system-ui, -apple-system, sans-serif',
							'stack'    => '' !== $stack ? $stack : "'" . $family . "', system-ui, sans-serif",
							'weight'   => 'heading' === $role ? '700' : '400',
						];
					}
				}
			}
		}

		$raw_radius = $kit->radius();
		$radius     = [
			'control' => max( 0, min( 999, (int) ( $raw_radius['control'] ?? 8 ) ) ),
			'card'    => max( 0, min( 999, (int) ( $raw_radius['card'] ?? 12 ) ) ),
			'button'  => max( 0, min( 999, (int) ( $raw_radius['button'] ?? 8 ) ) ),
		];

		return [
			'palette' => $palette,
			'fonts'   => $fonts,
			'radius'  => $radius,
		];
	}

	/* ------------------------------------------------------------ apply & restore */

	/**
	 * Apply kit styling to the active classic/hybrid theme and register its scoped
	 * runtime stylesheet.
	 *
	 * @return array|\WP_Error [ 'adapter' => string, 'theme' => stylesheet, 'template' => template, 'before' => array, 'applied' => string ]
	 */
	public static function apply( Kit $kit ) {
		if ( ! self::is_applicable() ) {
			return new \WP_Error( 'sibooking_kit_theme_style', __( 'This step is for themes other than Astra and block themes.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		if ( ! self::has_kit_styling( $kit ) ) {
			return new \WP_Error( 'sibooking_kit_theme_style', __( 'This rental theme has no colors or fonts.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$tokens     = self::tokens( $kit );
		$template   = self::active_template();
		$stylesheet = (string) get_stylesheet();
		$adapter    = self::adapter_key( $template );
		$before     = self::apply_adapter( $adapter, $stylesheet, $tokens );

		self::register( $kit->id(), $stylesheet, $template, $tokens );
		self::flush( $adapter );

		return [
			'adapter'  => $adapter,
			'theme'    => $stylesheet,
			'template' => $template,
			'before'   => $before,
			'applied'  => self::fingerprint( $adapter, $stylesheet ),
		];
	}

	/**
	 * Restore a classic theme's settings if they still match what the kit applied.
	 *
	 * @param array $state [ 'adapter' => string, 'theme' => stylesheet, 'before' => array, 'applied' => string ]
	 * @return bool|null true restored, false kept (edited since), null nothing to restore
	 */
	public static function restore( array $state ) {
		$adapter    = (string) ( $state['adapter'] ?? 'generic' );
		$stylesheet = (string) ( $state['theme'] ?? '' );
		$before     = (array) ( $state['before'] ?? [] );
		$applied    = (string) ( $state['applied'] ?? '' );

		if ( 'generic' === $adapter || '' === $stylesheet || ! $before ) {
			return null;
		}
		if ( self::fingerprint( $adapter, $stylesheet ) !== $applied ) {
			return false;
		}
		self::restore_adapter( $adapter, $stylesheet, $before );
		self::flush( $adapter );
		return true;
	}

	/** Register a kit's runtime styling tokens (for classic themes). */
	public static function register( $kit_id, $stylesheet, $template, array $tokens ) {
		$all              = self::registered();
		$all[ $kit_id ]   = [
			'theme'    => (string) $stylesheet,
			'template' => (string) $template,
			'tokens'   => $tokens,
		];
		update_option( self::OPTION, $all, false );
	}

	/** Remove a kit's runtime styling entry. */
	public static function unregister( $kit_id ) {
		$all = self::registered();
		if ( isset( $all[ $kit_id ] ) ) {
			unset( $all[ $kit_id ] );
			update_option( self::OPTION, $all, false );
		}
	}

	/** @return array<string,array> */
	public static function registered() {
		$a = get_option( self::OPTION, [] );
		return is_array( $a ) ? $a : [];
	}

	/* ------------------------------------------------------------ theme adapters */

	/**
	 * Apply native settings for a supported theme adapter.
	 *
	 * @return array snapshot of previous values (theme_mods / options)
	 */
	private static function apply_adapter( $adapter, $stylesheet, array $tokens ) {
		switch ( $adapter ) {
			case 'kadence':
				return self::apply_kadence( $stylesheet, $tokens );
			case 'blocksy':
				return self::apply_blocksy( $stylesheet, $tokens );
			case 'generatepress':
				return self::apply_generatepress( $tokens );
			case 'oceanwp':
				return self::apply_oceanwp( $stylesheet, $tokens );
			case 'storefront':
				return self::apply_storefront( $stylesheet, $tokens );
			case 'neve':
				return self::apply_neve( $stylesheet, $tokens );
			default:
				return [];
		}
	}

	private static function restore_adapter( $adapter, $stylesheet, array $before ) {
		if ( isset( $before['options'] ) && is_array( $before['options'] ) ) {
			foreach ( $before['options'] as $opt => $val ) {
				if ( '__sib_absent__' === $val ) {
					delete_option( $opt );
				} else {
					update_option( $opt, $val );
				}
			}
		}
		if ( isset( $before['option_keys'] ) && is_array( $before['option_keys'] ) ) {
			foreach ( $before['option_keys'] as $opt => $keys ) {
				$had = '__sib_absent__' !== ( $before['option_exists'][ $opt ] ?? true );
				$cur = get_option( $opt, [] );
				$cur = is_array( $cur ) ? $cur : [];
				foreach ( (array) $keys as $k => $v ) {
					if ( '__sib_absent__' === $v ) {
						unset( $cur[ $k ] );
					} else {
						$cur[ $k ] = $v;
					}
				}
				if ( ! $had && ! $cur ) {
					delete_option( $opt );
				} else {
					update_option( $opt, $cur );
				}
			}
		}
		if ( isset( $before['mods'] ) && is_array( $before['mods'] ) ) {
			$had_mods = (bool) ( $before['mods_existed'] ?? true );
			self::restore_theme_mods( $stylesheet, $before['mods'], $had_mods );
		}
	}

	/** Fingerprint of the kit-controlled keys for a given adapter + stylesheet. */
	public static function fingerprint( $adapter, $stylesheet ) {
		$keys = self::adapter_keys( $adapter );
		if ( ! $keys['options'] && ! $keys['option_keys'] && ! $keys['mods'] ) {
			return '';
		}
		$snap = [];
		foreach ( $keys['options'] as $opt ) {
			$snap['options'][ $opt ] = get_option( $opt, '__sib_absent__' );
		}
		foreach ( $keys['option_keys'] as $opt => $subkeys ) {
			$cur = get_option( $opt, [] );
			$cur = is_array( $cur ) ? $cur : [];
			foreach ( $subkeys as $k ) {
				$snap['option_keys'][ $opt ][ $k ] = array_key_exists( $k, $cur ) ? $cur[ $k ] : '__sib_absent__';
			}
		}
		if ( $keys['mods'] ) {
			$mods = self::get_theme_mods( $stylesheet );
			foreach ( $keys['mods'] as $k ) {
				$snap['mods'][ $k ] = array_key_exists( $k, $mods ) ? $mods[ $k ] : '__sib_absent__';
			}
		}
		return md5( (string) wp_json_encode( $snap ) );
	}

	/** @return array{options:string[],option_keys:array<string,string[]>,mods:string[]} */
	private static function adapter_keys( $adapter ) {
		$map = [
			'kadence'       => [
				'options'     => [ 'kadence_global_palette' ],
				'option_keys' => [],
				'mods'        => [ 'base_font', 'heading_font', 'buttons_background', 'buttons_color', 'buttons_border_radius', 'link_color' ],
			],
			'blocksy'       => [
				'options'     => [],
				'option_keys' => [],
				'mods'        => [ 'colorPalette', 'rootTypography', 'h1Typography', 'h2Typography', 'h3Typography', 'buttonColor', 'buttonTextColor', 'buttonBorderRadius' ],
			],
			'generatepress' => [
				'options'     => [],
				'option_keys' => [
					'generate_settings' => [
						'global_colors',
						'background_color',
						'content_background_color',
						'header_background_color',
						'text_color',
						'link_color',
						'link_color_hover',
						'form_button_background_color',
						'form_button_background_color_hover',
						'form_button_text_color',
						'form_button_text_color_hover',
						'font_manager',
						'typography',
					],
				],
				'mods'        => [],
			],
			'oceanwp'       => [
				'options'     => [],
				'option_keys' => [],
				'mods'        => [
					'ocean_primary_color',
					'ocean_hover_primary_color',
					'ocean_links_color',
					'ocean_links_color_hover',
					'ocean_main_border_color',
					'ocean_theme_button_bg',
					'ocean_theme_button_hover_bg',
					'ocean_theme_button_color',
					'ocean_theme_button_hover_color',
					'ocean_theme_button_border_radius',
					'ocean_body_typography',
					'ocean_headings_typography',
				],
			],
			'storefront'    => [
				'options'     => [],
				'option_keys' => [],
				'mods'        => [
					'storefront_heading_color',
					'storefront_text_color',
					'storefront_accent_color',
					'storefront_header_background_color',
					'storefront_header_text_color',
					'storefront_header_link_color',
					'storefront_footer_background_color',
					'storefront_footer_heading_color',
					'storefront_footer_text_color',
					'storefront_footer_link_color',
					'storefront_button_background_color',
					'storefront_button_text_color',
					'storefront_button_alt_background_color',
					'storefront_button_alt_text_color',
					'background_color',
				],
			],
			'neve'          => [
				'options'     => [],
				'option_keys' => [],
				'mods'        => [
					'neve_global_colors',
					'neve_body_font_family',
					'neve_headings_font_family',
					'neve_button_appearance',
				],
			],
		];
		return $map[ $adapter ] ?? [ 'options' => [], 'option_keys' => [], 'mods' => [] ];
	}

	/** Kadence: global palette option (JSON) + typography/button theme mods. */
	private static function apply_kadence( $stylesheet, array $tokens ) {
		$p      = $tokens['palette'];
		$f      = $tokens['fonts'];
		$r      = $tokens['radius'];
		$before = [
			'options'      => [ 'kadence_global_palette' => get_option( 'kadence_global_palette', '__sib_absent__' ) ],
			'mods'         => self::snapshot_theme_mods( $stylesheet, self::adapter_keys( 'kadence' )['mods'] ),
			'mods_existed' => '__sib_absent__' !== get_option( 'theme_mods_' . $stylesheet, '__sib_absent__' ),
		];

		$raw     = get_option( 'kadence_global_palette', '' );
		$decoded = is_string( $raw ) ? json_decode( $raw, true ) : ( is_array( $raw ) ? $raw : null );
		if ( ! is_array( $decoded ) ) {
			$decoded = [ 'palette' => [], 'active' => 'palette' ];
		}
		$active = (string) ( $decoded['active'] ?? 'palette' );
		if ( '' === $active ) {
			$active            = 'palette';
			$decoded['active'] = $active;
		}
		$slots = [
			0 => $p['primary'],
			1 => $p['primary_dark'],
			2 => $p['ink'],
			3 => $p['ink'],
			4 => $p['muted'],
			5 => $p['muted'],
			6 => $p['line'],
			7 => $p['ground'],
			8 => $p['surface'],
		];
		$list = is_array( $decoded[ $active ] ?? null ) ? $decoded[ $active ] : [];
		foreach ( $slots as $i => $hex ) {
			$slug = 'palette' . ( $i + 1 );
			if ( isset( $list[ $i ] ) && is_array( $list[ $i ] ) ) {
				$list[ $i ]['color'] = $hex;
			} else {
				$list[ $i ] = [
					'color' => $hex,
					'slug'  => $slug,
					'name'  => 'Palette Color ' . ( $i + 1 ),
				];
			}
		}
		$decoded[ $active ] = array_values( $list );
		update_option( 'kadence_global_palette', wp_json_encode( $decoded ) );

		$updates = [
			'buttons_background'    => [ 'color' => 'palette1', 'hover' => 'palette2' ],
			'buttons_color'         => [ 'color' => $p['primary_ink'], 'hover' => $p['primary_ink'] ],
			'link_color'            => [ 'highlight' => 'palette1', 'hover' => 'palette2' ],
			'buttons_border_radius' => [
				'size' => [ 'mobile' => $r['button'], 'tablet' => $r['button'], 'desktop' => $r['button'] ],
				'unit' => [ 'mobile' => 'px', 'tablet' => 'px', 'desktop' => 'px' ],
			],
		];
		if ( ! empty( $f['body']['stack'] ) ) {
			$updates['base_font'] = [
				'size'       => [ 'desktop' => 17 ],
				'lineHeight' => [ 'desktop' => 1.6 ],
				'family'     => $f['body']['stack'],
				'google'     => false,
				'weight'     => $f['body']['weight'],
				'variant'    => 'regular',
				'color'      => 'palette4',
			];
		}
		if ( ! empty( $f['heading']['stack'] ) ) {
			$updates['heading_font'] = [
				'family' => $f['heading']['stack'],
				'google' => false,
			];
		}
		self::update_theme_mods( $stylesheet, $updates );
		return $before;
	}

	/** Blocksy: colorPalette + root/heading typography + button theme mods. */
	private static function apply_blocksy( $stylesheet, array $tokens ) {
		$p      = $tokens['palette'];
		$f      = $tokens['fonts'];
		$r      = $tokens['radius'];
		$before = [
			'mods'         => self::snapshot_theme_mods( $stylesheet, self::adapter_keys( 'blocksy' )['mods'] ),
			'mods_existed' => '__sib_absent__' !== get_option( 'theme_mods_' . $stylesheet, '__sib_absent__' ),
		];

		$mods    = self::get_theme_mods( $stylesheet );
		$palette = is_array( $mods['colorPalette'] ?? null ) ? $mods['colorPalette'] : [];
		$slots   = [
			'color1' => $p['primary'],
			'color2' => $p['primary_dark'],
			'color3' => $p['ink'],
			'color4' => $p['ink'],
			'color5' => $p['line'],
			'color6' => $p['ground'],
			'color7' => $p['ground'],
			'color8' => $p['surface'],
		];
		foreach ( $slots as $k => $hex ) {
			$palette[ $k ] = [ 'color' => $hex ];
		}

		$updates = [
			'colorPalette'       => $palette,
			'buttonColor'        => [
				'default' => [ 'color' => $p['primary'] ],
				'hover'   => [ 'color' => $p['primary_dark'] ],
			],
			'buttonTextColor'    => [
				'default' => [ 'color' => $p['primary_ink'] ],
				'hover'   => [ 'color' => $p['primary_ink'] ],
			],
			'buttonBorderRadius' => [
				'top'    => $r['button'] . 'px',
				'right'  => $r['button'] . 'px',
				'bottom' => $r['button'] . 'px',
				'left'   => $r['button'] . 'px',
				'linked' => true,
			],
		];
		if ( ! empty( $f['body']['family'] ) ) {
			$cur                       = is_array( $mods['rootTypography'] ?? null ) ? $mods['rootTypography'] : [];
			$updates['rootTypography'] = array_merge(
				$cur,
				[
					'family'    => $f['body']['family'],
					'variation' => 'n' . substr( $f['body']['weight'], 0, 1 ),
				]
			);
		}
		if ( ! empty( $f['heading']['family'] ) ) {
			foreach ( [ 'h1Typography', 'h2Typography', 'h3Typography' ] as $hk ) {
				$cur            = is_array( $mods[ $hk ] ?? null ) ? $mods[ $hk ] : [];
				$updates[ $hk ] = array_merge(
					$cur,
					[
						'family'    => $f['heading']['family'],
						'variation' => 'n' . substr( $f['heading']['weight'], 0, 1 ),
					]
				);
			}
		}
		self::update_theme_mods( $stylesheet, $updates );
		return $before;
	}

	/** GeneratePress: generate_settings global colors, buttons and non-Google typography. */
	private static function apply_generatepress( array $tokens ) {
		$p        = $tokens['palette'];
		$f        = $tokens['fonts'];
		$keys     = self::adapter_keys( 'generatepress' )['option_keys']['generate_settings'];
		$raw_opt  = get_option( 'generate_settings', '__sib_absent__' );
		$settings = is_array( $raw_opt ) ? $raw_opt : [];

		$snap = [];
		foreach ( $keys as $k ) {
			$snap[ $k ] = array_key_exists( $k, $settings ) ? $settings[ $k ] : '__sib_absent__';
		}

		$settings['global_colors']                      = [
			[ 'name' => 'Contrast', 'slug' => 'contrast', 'color' => $p['ink'] ],
			[ 'name' => 'Contrast 2', 'slug' => 'contrast-2', 'color' => $p['muted'] ],
			[ 'name' => 'Contrast 3', 'slug' => 'contrast-3', 'color' => $p['line'] ],
			[ 'name' => 'Base', 'slug' => 'base', 'color' => $p['line'] ],
			[ 'name' => 'Base 2', 'slug' => 'base-2', 'color' => $p['ground'] ],
			[ 'name' => 'Base 3', 'slug' => 'base-3', 'color' => $p['surface'] ],
			[ 'name' => 'Accent', 'slug' => 'accent', 'color' => $p['primary'] ],
		];
		$settings['background_color']                   = $p['surface'];
		$settings['content_background_color']           = $p['surface'];
		$settings['header_background_color']            = $p['surface'];
		$settings['text_color']                         = $p['ink'];
		$settings['link_color']                         = $p['link'];
		$settings['link_color_hover']                   = $p['primary_dark'];
		$settings['form_button_background_color']       = $p['primary'];
		$settings['form_button_background_color_hover'] = $p['primary_dark'];
		$settings['form_button_text_color']             = $p['primary_ink'];
		$settings['form_button_text_color_hover']       = $p['primary_ink'];

		$font_manager = [];
		$typography   = [];
		if ( ! empty( $f['body']['family'] ) ) {
			$font_manager[] = [
				'fontFamily' => $f['body']['family'],
				'googleFont' => false,
			];
			$typography[]   = [
				'selector'   => 'body',
				'fontFamily' => $f['body']['family'],
				'fontWeight' => $f['body']['weight'],
			];
		}
		if ( ! empty( $f['heading']['family'] ) ) {
			if ( empty( $f['body']['family'] ) || $f['heading']['family'] !== $f['body']['family'] ) {
				$font_manager[] = [
					'fontFamily' => $f['heading']['family'],
					'googleFont' => false,
				];
			}
			$typography[] = [
				'selector'   => 'all-headings',
				'fontFamily' => $f['heading']['family'],
				'fontWeight' => $f['heading']['weight'],
			];
		}
		if ( $font_manager ) {
			$settings['font_manager'] = $font_manager;
			$settings['typography']   = $typography;
		}

		update_option( 'generate_settings', $settings );
		return [
			'option_keys'   => [ 'generate_settings' => $snap ],
			'option_exists' => [ 'generate_settings' => '__sib_absent__' === $raw_opt ? '__sib_absent__' : true ],
		];
	}

	/** OceanWP: primary/link/button colors, button radius and typography theme mods. */
	private static function apply_oceanwp( $stylesheet, array $tokens ) {
		$p      = $tokens['palette'];
		$f      = $tokens['fonts'];
		$r      = $tokens['radius'];
		$before = [
			'mods'         => self::snapshot_theme_mods( $stylesheet, self::adapter_keys( 'oceanwp' )['mods'] ),
			'mods_existed' => '__sib_absent__' !== get_option( 'theme_mods_' . $stylesheet, '__sib_absent__' ),
		];

		$updates = [
			'ocean_primary_color'              => $p['primary'],
			'ocean_hover_primary_color'        => $p['primary_dark'],
			'ocean_links_color'                => $p['link'],
			'ocean_links_color_hover'          => $p['primary_dark'],
			'ocean_main_border_color'          => $p['line'],
			'ocean_theme_button_bg'            => $p['primary'],
			'ocean_theme_button_hover_bg'      => $p['primary_dark'],
			'ocean_theme_button_color'         => $p['primary_ink'],
			'ocean_theme_button_hover_color'   => $p['primary_ink'],
			'ocean_theme_button_border_radius' => $r['button'],
		];
		if ( ! empty( $f['body']['family'] ) ) {
			$updates['ocean_body_typography'] = [ 'font-family' => $f['body']['family'] ];
		}
		if ( ! empty( $f['heading']['family'] ) ) {
			$updates['ocean_headings_typography'] = [ 'font-family' => $f['heading']['family'] ];
		}
		self::update_theme_mods( $stylesheet, $updates );
		return $before;
	}

	/** Storefront: Storefront customizer color theme mods. */
	private static function apply_storefront( $stylesheet, array $tokens ) {
		$p      = $tokens['palette'];
		$before = [
			'mods'         => self::snapshot_theme_mods( $stylesheet, self::adapter_keys( 'storefront' )['mods'] ),
			'mods_existed' => '__sib_absent__' !== get_option( 'theme_mods_' . $stylesheet, '__sib_absent__' ),
		];

		$updates = [
			'storefront_heading_color'               => $p['ink'],
			'storefront_text_color'                  => $p['ink'],
			'storefront_accent_color'                => $p['primary'],
			'storefront_header_background_color'     => $p['surface'],
			'storefront_header_text_color'           => $p['ink'],
			'storefront_header_link_color'           => $p['ink'],
			'storefront_footer_background_color'     => $p['ground'],
			'storefront_footer_heading_color'        => $p['ink'],
			'storefront_footer_text_color'           => $p['muted'],
			'storefront_footer_link_color'           => $p['link'],
			'storefront_button_background_color'     => $p['ground'],
			'storefront_button_text_color'           => $p['ink'],
			'storefront_button_alt_background_color' => $p['primary'],
			'storefront_button_alt_text_color'       => $p['primary_ink'],
			'background_color'                       => ltrim( $p['surface'], '#' ),
		];
		self::update_theme_mods( $stylesheet, $updates );
		return $before;
	}

	/** Neve: neve_global_colors palette + typography + primary button appearance. */
	private static function apply_neve( $stylesheet, array $tokens ) {
		$p      = $tokens['palette'];
		$f      = $tokens['fonts'];
		$r      = $tokens['radius'];
		$before = [
			'mods'         => self::snapshot_theme_mods( $stylesheet, self::adapter_keys( 'neve' )['mods'] ),
			'mods_existed' => '__sib_absent__' !== get_option( 'theme_mods_' . $stylesheet, '__sib_absent__' ),
		];

		$mods   = self::get_theme_mods( $stylesheet );
		$global = is_array( $mods['neve_global_colors'] ?? null ) ? $mods['neve_global_colors'] : [];
		if ( empty( $global['activePalette'] ) ) {
			$global['activePalette'] = 'base';
		}
		$active = (string) $global['activePalette'];
		if ( ! isset( $global['palettes'][ $active ] ) || ! is_array( $global['palettes'][ $active ] ) ) {
			$global['palettes'][ $active ] = [
				'name'          => 'Base',
				'allowDeletion' => false,
				'colors'        => [],
			];
		}
		$global['palettes'][ $active ]['colors'] = array_merge(
			(array) ( $global['palettes'][ $active ]['colors'] ?? [] ),
			[
				'nv-primary-accent'   => $p['primary'],
				'nv-secondary-accent' => $p['primary_dark'],
				'nv-site-bg'          => $p['surface'],
				'nv-light-bg'         => $p['ground'],
				'nv-dark-bg'          => $p['dark'],
				'nv-text-color'       => $p['ink'],
				'nv-text-dark-bg'     => $p['primary_ink'],
				'nv-c-1'              => $p['accent'],
				'nv-c-2'              => $p['muted'],
			]
		);

		$updates = [
			'neve_global_colors'     => $global,
			'neve_button_appearance' => [
				'type'            => 'fill',
				'background'      => $p['primary'],
				'backgroundHover' => $p['primary_dark'],
				'text'            => $p['primary_ink'],
				'textHover'       => $p['primary_ink'],
				'borderRadius'    => [
					'top'    => $r['button'],
					'right'  => $r['button'],
					'bottom' => $r['button'],
					'left'   => $r['button'],
				],
			],
		];
		if ( ! empty( $f['body']['family'] ) ) {
			$updates['neve_body_font_family'] = $f['body']['family'];
		}
		if ( ! empty( $f['heading']['family'] ) ) {
			$updates['neve_headings_font_family'] = $f['heading']['family'];
		}
		self::update_theme_mods( $stylesheet, $updates );
		return $before;
	}

	/* ------------------------------------------------------------ homepage layout meta */

	/**
	 * Full-width, no-sidebar, no-title page meta for the active classic theme.
	 *
	 * @param string|null $template parent theme slug (defaults to active)
	 * @return array<string,mixed>
	 */
	public static function page_layout_meta( $template = null ) {
		switch ( self::adapter_key( $template ) ) {
			case 'kadence':
				return [
					'_kad_post_layout'           => 'fullwidth',
					'_kad_post_content_style'    => 'unboxed',
					'_kad_post_title'            => 'hide',
					'_kad_post_vertical_padding' => 'hide',
					'_kad_post_feature'          => 'hide',
				];
			case 'blocksy':
				return [
					'blocksy_post_meta_options' => [
						'page_structure_type'     => 'type-4',
						'content_style_source'    => 'custom',
						'content_style'           => [
							'desktop' => 'wide',
							'tablet'  => 'wide',
							'mobile'  => 'wide',
						],
						'vertical_spacing_source' => 'custom',
						'content_area_spacing'    => 'none',
						'has_hero_section'        => 'no',
					],
				];
			case 'generatepress':
				return [
					'_generate-full-width-content'  => 'true',
					'_generate-sidebar-layout-meta' => 'no-sidebar',
					'_generate-disable-headline'    => 'true',
				];
			case 'oceanwp':
				return [
					'ocean_post_layout'     => 'full-screen',
					'ocean_disable_title'   => 'off',
					'ocean_disable_margins' => 'enable',
				];
			case 'storefront':
				return [
					'_wp_page_template' => 'template-fullwidth.php',
				];
			case 'neve':
				return [
					'neve_meta_container'            => 'full-width',
					'neve_meta_sidebar'              => 'full-width',
					'neve_meta_disable_title'        => 'on',
					'neve_meta_enable_content_width' => 'on',
					'neve_meta_content_width'        => '100',
				];
			default:
				return [];
		}
	}

	/** Apply full-width / no-title page meta for the active classic theme. */
	public static function apply_page_layout( $page_id, $template = null ) {
		foreach ( self::page_layout_meta( $template ) as $key => $val ) {
			update_post_meta( (int) $page_id, $key, $val );
		}
	}

	/* ------------------------------------------------------------ universal scoped CSS */

	/**
	 * Strictly scoped universal CSS for the active classic/hybrid theme, built from the
	 * most recently applied kit's tokens. Empty on Astra, on block themes, or when no
	 * classic theme style is registered.
	 */
	public static function css( $template = null ) {
		if ( null === $template && ! self::is_applicable() ) {
			return '';
		}
		$all = self::registered();
		if ( ! $all ) {
			return '';
		}
		$stylesheet = (string) get_stylesheet();
		$tpl        = null === $template ? self::active_template() : strtolower( (string) $template );
		// Prefer a kit applied specifically for this stylesheet/template; otherwise use the last applied kit.
		$picked = null;
		foreach ( $all as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['tokens'] ) ) {
				continue;
			}
			if ( ( $entry['theme'] ?? '' ) === $stylesheet || ( $entry['template'] ?? '' ) === $tpl ) {
				$picked = $entry;
			}
		}
		if ( ! $picked ) {
			$last   = end( $all );
			$picked = is_array( $last ) && ! empty( $last['tokens'] ) ? $last : null;
		}
		if ( ! $picked ) {
			return '';
		}
		return self::build_css( (array) $picked['tokens'], self::adapter_key( $tpl ) );
	}

	/**
	 * Build the CSS string from normalized tokens and adapter key.
	 * Uses logical CSS properties only (direction-agnostic for LTR and RTL).
	 */
	public static function build_css( array $tokens, $adapter = 'generic' ) {
		$p = (array) ( $tokens['palette'] ?? [] );
		$f = (array) ( $tokens['fonts'] ?? [] );
		$r = (array) ( $tokens['radius'] ?? [] );
		if ( ! $p ) {
			return '';
		}
		$btn_r  = max( 0, min( 999, (int) ( $r['button'] ?? 8 ) ) );
		$card_r = max( 0, min( 999, (int) ( $r['card'] ?? 12 ) ) );
		$ctrl_r = max( 0, min( 999, (int) ( $r['control'] ?? 8 ) ) );

		$vars  = [];
		$utils = [];
		foreach ( $p as $role => $hex ) {
			if ( ! preg_match( '/^#[0-9a-fA-F]{6}$/', (string) $hex ) ) {
				continue;
			}
			$slug    = 'si-' . str_replace( '_', '-', sanitize_key( (string) $role ) );
			$vars[]  = sprintf( '--wp--preset--color--%s:%s;', $slug, $hex );
			$utils[] = sprintf( '.has-%1$s-color{color:var(--wp--preset--color--%1$s);}', $slug );
			$utils[] = sprintf( '.has-%1$s-background-color{background-color:var(--wp--preset--color--%1$s);}', $slug );
		}
		$heading_stack = ! empty( $f['heading']['stack'] ) ? self::clean_font_stack( (string) $f['heading']['stack'] ) : '';
		$body_stack    = ! empty( $f['body']['stack'] ) ? self::clean_font_stack( (string) $f['body']['stack'] ) : '';
		$heading_wt    = ! empty( $f['heading']['weight'] ) ? preg_replace( '/[^0-9]/', '', (string) $f['heading']['weight'] ) : '700';
		$body_wt       = ! empty( $f['body']['weight'] ) ? preg_replace( '/[^0-9]/', '', (string) $f['body']['weight'] ) : '400';

		if ( '' !== $heading_stack ) {
			$vars[]  = sprintf( '--wp--preset--font-family--si-heading:%s;', $heading_stack );
			$utils[] = '.has-si-heading-font-family{font-family:var(--wp--preset--font-family--si-heading);}';
		}
		if ( '' !== $body_stack ) {
			$vars[]  = sprintf( '--wp--preset--font-family--si-body:%s;', $body_stack );
			$utils[] = '.has-si-body-font-family{font-family:var(--wp--preset--font-family--si-body);}';
		}
		$vars[] = sprintf( '--si-kit-radius-button:%dpx;', $btn_r );
		$vars[] = sprintf( '--si-kit-radius-card:%dpx;', $card_r );
		$vars[] = sprintf( '--si-kit-radius-control:%dpx;', $ctrl_r );
		$vars[] = '--wp--style--global--content-size:1180px;';
		$vars[] = '--wp--style--global--wide-size:1280px;';

		$css   = [];
		$css[] = ':root{' . implode( '', $vars ) . '}';
		$css[] = implode( '', $utils );

		// Typography & palette tokens across the storefront.
		$body_rules = 'color:var(--wp--preset--color--si-ink);background-color:var(--wp--preset--color--si-surface);';
		if ( '' !== $body_stack ) {
			$body_rules .= 'font-family:var(--wp--preset--font-family--si-body);font-weight:' . ( '' !== $body_wt ? $body_wt : '400' ) . ';';
		}
		$css[] = 'body{' . $body_rules . '}';

		if ( '' !== $heading_stack ) {
			$css[] = 'h1,h2,h3,h4,h5,h6,.entry-title,.woocommerce-loop-product__title,.product_title{font-family:var(--wp--preset--font-family--si-heading);font-weight:' . ( '' !== $heading_wt ? $heading_wt : '700' ) . ';}';
		}
		$css[] = 'a{color:var(--wp--preset--color--si-link);}a:hover,a:focus{color:var(--wp--preset--color--si-primary-dark);}';

		// Buttons & WooCommerce primary actions.
		$css[] = '.wp-block-button__link,.wp-element-button,.woocommerce a.button.alt,.woocommerce button.button.alt,.woocommerce input.button.alt,.woocommerce #respond input#submit.alt,.woocommerce ul.products li.product .button,.woocommerce ul.products li.product .btn-wrap a.button,.woocommerce ul.products li.product .woo-entry-inner a.button,.woocommerce .single_add_to_cart_button{background-color:var(--wp--preset--color--si-primary);color:var(--wp--preset--color--si-primary-ink);border-radius:var(--si-kit-radius-button);border-color:var(--wp--preset--color--si-primary);}';
		$css[] = '.wp-block-button__link:hover,.wp-element-button:hover,.woocommerce a.button.alt:hover,.woocommerce button.button.alt:hover,.woocommerce input.button.alt:hover,.woocommerce ul.products li.product .button:hover,.woocommerce ul.products li.product .btn-wrap a.button:hover,.woocommerce ul.products li.product .woo-entry-inner a.button:hover,.woocommerce .single_add_to_cart_button:hover{background-color:var(--wp--preset--color--si-primary-dark);color:var(--wp--preset--color--si-primary-ink);border-color:var(--wp--preset--color--si-primary-dark);}';

		// WooCommerce catalog & rental product card + flex-cart booking picker polish.
		$css[] = '.woocommerce ul.products li.product{border-radius:var(--si-kit-radius-card);}.woocommerce ul.products li.product img{border-radius:var(--si-kit-radius-card);}';
		$css[] = '.single-product form.cart{flex-wrap:wrap;}.single-product form.cart #sib-cal{flex:1 0 100%;width:100%;margin-block-end:0.75rem;}';

		// Full-width & no-title safety scoped strictly to kit-imported pages.
		$css[] = 'body.sib-kit-page{overflow-x:clip;}';
		$css[] = 'body.sib-kit-page .entry-header,body.sib-kit-page .page-header,body.sib-kit-page .storefront-breadcrumb,body.sib-kit-page .nv-page-title-wrap,body.sib-kit-page .entry-hero{display:none;}';
		$css[] = 'body.sib-kit-page .entry-content,body.sib-kit-page .page-content{margin-block:0;padding-block:0;}';
		$css[] = 'body.sib-kit-page .wp-block-cover.alignfull,body.sib-kit-page .wp-block-group.alignfull{box-sizing:border-box;max-width:none;width:100vw;margin-inline:calc(50% - 50vw);}';
		$css[] = 'body.sib-kit-page .wp-block-cover.alignfull>.wp-block-cover__inner-container,body.sib-kit-page .wp-block-group.alignfull.is-layout-constrained>*:not(.alignfull):not(.alignwide){max-width:1180px;width:100%;margin-inline:auto;}';
		$css[] = 'body.sib-kit-page .wp-block-group.alignfull:not(.is-layout-constrained)>*{max-width:1180px;width:100%;margin-inline:auto;}';
		$css[] = 'body.sib-kit-page .wp-block-group.is-layout-grid{width:100%;}';
		$css[] = 'body.sib-kit-page .wp-block-group a{text-decoration:none;}';
		$css[] = 'body.sib-kit-page .wp-block-columns{gap:clamp(1.25rem,3vw,2.5rem);}';
		$css[] = '@media (min-width:782px){body.sib-kit-page .wp-block-columns{display:flex;flex-wrap:nowrap;width:100%;max-width:1180px;margin-inline:auto;}body.sib-kit-page .wp-block-column:not([style*="flex-basis"]){flex:1 1 0;min-width:0;}}';

		// Adapter-specific full-width container refinements for kit pages.
		if ( 'storefront' === $adapter ) {
			$css[] = 'body.sib-kit-page .site-content>.col-full{max-width:100%;padding-inline:0;margin-inline:0;}';
			$css[] = 'body.sib-kit-page .content-area,body.sib-kit-page .site-main,body.sib-kit-page article.page{margin-block:0;padding-block:0;width:100%;}';
			$css[] = 'body.sib-kit-page .site-header{margin-block-end:0;}';
		} elseif ( 'oceanwp' === $adapter ) {
			$css[] = 'body.sib-kit-page #main,body.sib-kit-page #content-wrap,body.sib-kit-page .content-area{padding-block:0;margin-block:0;}';
			$css[] = 'body.sib-kit-page #content-wrap{max-width:100%;width:100%;padding-inline:0;}';
		} elseif ( 'generatepress' === $adapter ) {
			$css[] = 'body.sib-kit-page .site-content,body.sib-kit-page .inside-article{padding:0;margin:0;}';
		} elseif ( 'kadence' === $adapter ) {
			$css[] = 'body.sib-kit-page .site-container,body.sib-kit-page .content-container{padding-block:0;}';
		} elseif ( 'blocksy' === $adapter ) {
			$css[] = 'body.sib-kit-page [data-vertical-spacing]{--content-vertical-spacing:0px;}';
		} elseif ( 'neve' === $adapter ) {
			$css[] = 'body.sib-kit-page .nv-single-page-wrap,body.sib-kit-page .single-page-container{padding-block:0;margin-block:0;}';
		}

		return implode( "\n", $css ) . "\n";
	}

	/* ------------------------------------------------------------ theme mod helpers */

	private static function get_theme_mods( $stylesheet ) {
		$mods = get_option( 'theme_mods_' . $stylesheet, [] );
		return is_array( $mods ) ? $mods : [];
	}

	private static function snapshot_theme_mods( $stylesheet, array $keys ) {
		$mods = self::get_theme_mods( $stylesheet );
		$out  = [];
		foreach ( $keys as $k ) {
			$out[ $k ] = array_key_exists( $k, $mods ) ? $mods[ $k ] : '__sib_absent__';
		}
		return $out;
	}

	private static function update_theme_mods( $stylesheet, array $updates ) {
		$mods = self::get_theme_mods( $stylesheet );
		foreach ( $updates as $k => $v ) {
			$mods[ $k ] = $v;
		}
		update_option( 'theme_mods_' . $stylesheet, $mods );
	}

	private static function restore_theme_mods( $stylesheet, array $before, $had_mods = true ) {
		$mods = self::get_theme_mods( $stylesheet );
		foreach ( $before as $k => $v ) {
			if ( '__sib_absent__' === $v ) {
				unset( $mods[ $k ] );
			} else {
				$mods[ $k ] = $v;
			}
		}
		if ( ! $had_mods && ! $mods ) {
			delete_option( 'theme_mods_' . $stylesheet );
		} else {
			update_option( 'theme_mods_' . $stylesheet, $mods );
		}
	}

	private static function flush( $adapter ) {
		if ( 'generatepress' === $adapter ) {
			delete_option( 'generate_dynamic_css_output' );
			delete_option( 'generate_dynamic_css_cached_version' );
		} elseif ( 'oceanwp' === $adapter ) {
			delete_transient( 'oceanwp_dynamic_css' );
		} elseif ( 'neve' === $adapter ) {
			delete_transient( 'neve_all_languages_dynamic_css' );
		}
		wp_cache_delete( 'alloptions', 'options' );
	}

	private static function clean_font_name( $name ) {
		return trim( preg_replace( '/[^A-Za-z0-9 ._-]/', '', trim( $name, "'\" " ) ) );
	}

	private static function clean_font_stack( $stack ) {
		return trim( preg_replace( '/[^A-Za-z0-9 ,\'"._-]/', '', $stack ) );
	}
}
