<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A kit's style.json on a block theme (Twenty Twenty-Five, Spectra One,
 * Ollie …): offered in Site Editor → Styles, and optionally applied at once.
 *
 * WordPress reads style variations only from the active theme's styles/
 * folder (WP_Theme_JSON_Resolver::get_style_variations() has no filter, and a
 * plugin must not write into a theme it does not own). The Site Editor lists
 * them from GET /wp/v2/global-styles/themes/<theme>/variations, so the kit's
 * variation is added to that response (rest_request_after_callbacks, which
 * runs for preloaded requests too). Picking it in Styles and saving is then
 * plain core behaviour: the variation becomes the site's global styles.
 * "Apply now" does the same thing directly: it writes the variation into the
 * theme's wp_global_styles post (core keeps a revision, and the previous
 * content is kept here so removing the kit can put it back).
 *
 * The kit file is portable: its own `si-*` palette and font slugs, and styles
 * that reference them. A variation *replaces* the theme's preset lists, so on
 * the site it is adapted to the active theme first (for_theme()): each of the
 * theme's own palette slugs gets the kit colour for its role (base → surface,
 * contrast → ink, accent-1 → accent … per theme, by name otherwise, by
 * lightness last), and the theme's body and heading font slugs point at the
 * kit's fonts, so the theme's templates, which use its own slugs, recolour and
 * re-font with it instead of losing their colours.
 *
 * No init(): InitLoader skips it.
 */
class BlockStyle {

	/** kit id => [ 'title' => …, 'style' => portable style with font URLs resolved, 'version' => … ] */
	const OPTION = 'sibooking_kit_styles';

	/** Palette slug → kit role, for the themes the kits are verified on. */
	const THEME_ROLES = [
		'twentytwentyfive' => [
			'base'     => 'surface',
			'contrast' => 'ink',
			'accent-1' => 'accent',
			'accent-2' => 'ground',
			'accent-3' => 'primary',
			'accent-4' => 'muted',
			'accent-5' => 'ground',
		],
		'twentytwentyfour' => [
			'base'       => 'surface',
			'base-2'     => 'ground',
			'contrast'   => 'ink',
			'contrast-2' => 'muted',
			'contrast-3' => 'line',
			'accent'     => 'accent',
			'accent-2'   => 'primary',
			'accent-3'   => 'primary_dark',
			'accent-4'   => 'ground',
			'accent-5'   => 'line',
		],
		'spectra-one'      => [
			'primary'    => 'primary',
			'secondary'  => 'primary_dark',
			'heading'    => 'ink',
			'body'       => 'ink',
			'background' => 'surface',
			'tertiary'   => 'ground',
			'quaternary' => 'ground',
			'surface'    => 'ground',
			'foreground' => 'primary',
			'outline'    => 'line',
			'neutral'    => 'muted',
		],
		'ollie'            => [
			'primary'            => 'primary',
			'primary-accent'     => 'ground',
			'primary-alt'        => 'accent',
			'primary-alt-accent' => 'primary_dark',
			'main'               => 'ink',
			'main-accent'        => 'line',
			'base'               => 'surface',
			'secondary'          => 'muted',
			'tertiary'           => 'ground',
			'border-light'       => 'line',
			'border-dark'        => 'dark',
		],
		'frost'            => [
			'base'      => 'surface',
			'contrast'  => 'ink',
			'primary'   => 'primary',
			'secondary' => 'primary_dark',
			'neutral'   => 'ground',
		],
		'twentytwentythree' => [
			'base'       => 'surface',
			'contrast'   => 'ink',
			'primary'    => 'primary',
			'secondary'  => 'primary_dark',
			'tertiary'   => 'ground',
		],
	];

	/** Font family slug → role, per theme; unknown themes: the first family is the body. */
	const THEME_FONTS = [
		'twentytwentyfive'  => [ 'manrope' => 'body' ],
		'twentytwentyfour'  => [ 'body' => 'body', 'heading' => 'heading' ],
		'twentytwentythree' => [ 'dm-sans' => 'body', 'ibm-plex-mono' => 'heading' ],
		'spectra-one'       => [ 'inter' => 'body' ],
		'ollie'             => [ 'primary' => 'body' ],
		'frost'             => [ 'primary' => 'body' ],
	];

	/** Font files the export copies: the formats WordPress's Font Library takes. */
	const EXPORT_FONT_EXT = [ 'woff2', 'woff', 'ttf', 'otf' ];

	public static function is_block_theme() {
		return function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
	}

	/* ------------------------------------------------------------ register (pickable in Styles) */

	/**
	 * Remember a kit's variation so Styles offers it on any block theme.
	 *
	 * @param array $font_urls kit path => URL, from Fonts::install()
	 */
	public static function register( Kit $kit, array $font_urls ) {
		$style = self::portable( $kit, $font_urls );
		if ( ! $style ) {
			return false;
		}
		$all                = self::registered();
		$all[ $kit->id() ] = [
			'title'   => $kit->name(),
			'version' => $kit->version(),
			'style'   => $style,
		];
		update_option( self::OPTION, $all, false );
		return true;
	}

	public static function unregister( $kit_id ) {
		$all = self::registered();
		unset( $all[ $kit_id ] );
		update_option( self::OPTION, $all, false );
	}

	/** @return array<string,array> */
	public static function registered() {
		$a = get_option( self::OPTION, [] );
		return is_array( $a ) ? $a : [];
	}

	/**
	 * The kit's style.json with its file:./ font sources turned into the
	 * installed URLs (a face whose file was not installed is dropped).
	 */
	public static function portable( Kit $kit, array $font_urls ) {
		$file  = $kit->block_style_file();
		$style = $file ? $kit->json( $file ) : null;
		if ( ! is_array( $style ) ) {
			return null;
		}
		$families = (array) ( $style['settings']['typography']['fontFamilies'] ?? [] );
		foreach ( $families as $i => $fam ) {
			if ( empty( $fam['fontFace'] ) ) {
				continue;
			}
			$faces = [];
			foreach ( (array) $fam['fontFace'] as $face ) {
				$src = [];
				foreach ( (array) ( $face['src'] ?? [] ) as $s ) {
					$rel = preg_replace( '#^file:\./#', '', (string) $s );
					if ( isset( $font_urls[ $rel ] ) ) {
						$src[] = $font_urls[ $rel ];
					}
				}
				if ( $src ) {
					$face['src'] = $src;
					$faces[]     = $face;
				}
			}
			if ( $faces ) {
				$families[ $i ]['fontFace'] = $faces;
			} else {
				unset( $families[ $i ]['fontFace'] );
			}
		}
		if ( $families ) {
			$style['settings']['typography']['fontFamilies'] = array_values( $families );
		}
		$style['title'] = $kit->name();
		unset( $style['$schema'] );
		// a kit brings colours, fonts and element styles, never custom CSS
		unset( $style['styles']['css'] );
		foreach ( array_keys( (array) ( $style['styles']['blocks'] ?? [] ) ) as $block ) {
			unset( $style['styles']['blocks'][ $block ]['css'] );
		}
		return $style;
	}

	/* ------------------------------------------------------------ adapt to the active theme */

	/**
	 * A portable kit style adapted to the active theme: the theme's own palette
	 * and font slugs follow the kit, the kit's si-* slugs are added.
	 *
	 * @param array $style portable (plain preset lists)
	 * @return array theme.json-shaped variation with plain preset lists
	 */
	public static function for_theme( array $style ) {
		$kit_palette = [];
		foreach ( (array) ( $style['settings']['color']['palette'] ?? [] ) as $c ) {
			if ( ! empty( $c['slug'] ) && isset( $c['color'] ) ) {
				$kit_palette[ $c['slug'] ] = $c;
			}
		}
		$role_color = static function ( $role ) use ( $kit_palette ) {
			$slug = 'si-' . str_replace( '_', '-', $role );
			return isset( $kit_palette[ $slug ] ) ? $kit_palette[ $slug ]['color'] : null;
		};

		$theme_settings = self::theme_settings();
		$map            = self::roles_for( get_stylesheet(), get_template() );

		$palette = [];
		foreach ( (array) ( $theme_settings['color']['palette']['theme'] ?? [] ) as $c ) {
			if ( empty( $c['slug'] ) ) {
				continue;
			}
			$role  = $map[ $c['slug'] ] ?? self::guess_role( $c['slug'], (string) ( $c['color'] ?? '' ) );
			$color = $role ? $role_color( $role ) : null;
			$palette[] = [
				'slug'  => $c['slug'],
				'name'  => $c['name'] ?? $c['slug'],
				'color' => $color ? $color : $c['color'],
			];
		}
		foreach ( $kit_palette as $c ) {
			$palette[] = $c;
		}
		$style['settings']['color']['palette'] = $palette;

		// fonts: the theme's body / heading slugs take the kit's families
		$kit_fonts = [];
		foreach ( (array) ( $style['settings']['typography']['fontFamilies'] ?? [] ) as $f ) {
			if ( ! empty( $f['slug'] ) ) {
				$kit_fonts[ $f['slug'] ] = $f;
			}
		}
		if ( $kit_fonts ) {
			$font_map = self::THEME_FONTS[ get_stylesheet() ] ?? ( self::THEME_FONTS[ get_template() ] ?? [] );
			$families = [];
			$first    = true;
			foreach ( (array) ( $theme_settings['typography']['fontFamilies']['theme'] ?? [] ) as $f ) {
				if ( empty( $f['slug'] ) ) {
					continue;
				}
				$role = $font_map[ $f['slug'] ] ?? null;
				if ( ! $role && ! $font_map ) {
					$role = preg_match( '/head|display|title/', $f['slug'] ) ? 'heading' : ( $first && ! preg_match( '/mono|code/', $f['slug'] ) ? 'body' : null );
				}
				$first = false;
				$src   = $role ? ( $kit_fonts[ 'si-' . $role ] ?? null ) : null;
				if ( $src ) {
					$families[] = array_merge( $src, [ 'slug' => $f['slug'] ] );
				} else {
					unset( $f['fontFace'] ); // the theme prints its own faces
					$families[] = $f;
				}
			}
			foreach ( $kit_fonts as $f ) {
				$families[] = $f;
			}
			$style['settings']['typography']['fontFamilies'] = $families;
		}
		return $style;
	}

	/** Palette slug → role for a theme (child first, then parent). */
	public static function roles_for( $stylesheet, $template ) {
		/**
		 * Palette slug → kit role (primary, primary_dark, accent, ink, muted, ground, surface, line, dark, link)
		 * for a block theme, so its templates take the kit's colours.
		 *
		 * @since 1.0.11
		 *
		 * @param array  $map
		 * @param string $stylesheet
		 */
		return (array) apply_filters( 'sibooking_kit_theme_palette_roles', self::THEME_ROLES[ $stylesheet ] ?? ( self::THEME_ROLES[ $template ] ?? [] ), $stylesheet );
	}

	/** A role for an unknown theme's palette slug: by name, then by lightness. */
	public static function guess_role( $slug, $color ) {
		$names = [
			'/^(base|background|white|bg)$|background/' => 'surface',
			'/contrast|foreground|^main$|text|heading|body|black/' => 'ink',
			'/^primary$|brand/'                          => 'primary',
			'/secondary/'                                => 'primary_dark',
			'/accent/'                                   => 'accent',
			'/border|outline|line|divider/'              => 'line',
			'/tertiary|light|surface|subtle|pale/'       => 'ground',
			'/muted|neutral|gr[ae]y/'                    => 'muted',
			'/dark/'                                     => 'dark',
		];
		foreach ( $names as $re => $role ) {
			if ( preg_match( $re, $slug ) ) {
				return $role;
			}
		}
		if ( ! preg_match( '/^#([0-9a-f]{6}|[0-9a-f]{3})$/i', $color ) ) {
			return null; // color-mix(), currentColor, transparent: keep the theme's
		}
		$l = self::lightness( $color );
		if ( $l > 0.92 ) {
			return 'surface';
		}
		if ( $l > 0.8 ) {
			return 'ground';
		}
		if ( $l < 0.18 ) {
			return 'ink';
		}
		return 'primary';
	}

	/** Relative luminance 0–1 of a #rgb / #rrggbb. */
	public static function lightness( $hex ) {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$c = array_map( static function ( $h ) {
			$v = hexdec( $h ) / 255;
			return $v <= 0.03928 ? $v / 12.92 : pow( ( $v + 0.055 ) / 1.055, 2.4 );
		}, str_split( $hex, 2 ) );
		return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
	}

	/** The active theme's own theme.json settings (theme origin), presets keyed by origin. */
	private static function theme_settings() {
		if ( ! class_exists( '\WP_Theme_JSON_Resolver' ) ) {
			return [];
		}
		$raw = \WP_Theme_JSON_Resolver::get_theme_data( [], [ 'with_supports' => false ] )->get_raw_data();
		return (array) ( $raw['settings'] ?? [] );
	}

	/**
	 * The registered kit variations for the active theme, as the variations
	 * endpoint returns them.
	 *
	 * @return array[]
	 */
	public static function variations() {
		$out = [];
		foreach ( self::registered() as $id => $entry ) {
			if ( empty( $entry['style'] ) || ! is_array( $entry['style'] ) ) {
				continue;
			}
			$v          = new \WP_Theme_JSON( self::for_theme( $entry['style'] ) );
			$raw        = $v->get_raw_data();
			$raw['title'] = (string) $entry['title'];
			$out[]      = $raw;
		}
		return $out;
	}

	/**
	 * rest_request_after_callbacks: the kit variations join the active theme's
	 * own in GET /wp/v2/global-styles/themes/<theme>/variations.
	 */
	public static function rest_variations( $response, $handler, $request ) {
		if ( ! $request instanceof \WP_REST_Request || 'GET' !== $request->get_method() ) {
			return $response;
		}
		if ( ! preg_match( '#^/wp/v2/global-styles/themes/(.+)/variations$#', (string) $request->get_route(), $m ) ) {
			return $response;
		}
		if ( is_wp_error( $response ) || urldecode( $m[1] ) !== get_stylesheet() || ! self::registered() ) {
			return $response;
		}
		$response = rest_ensure_response( $response );
		$data     = (array) $response->get_data();
		// another plugin reading the same imported kits may have added them already
		$titles = array_map( 'strval', array_column( array_filter( $data, 'is_array' ), 'title' ) );
		foreach ( self::variations() as $v ) {
			if ( in_array( (string) ( $v['title'] ?? '' ), $titles, true ) ) {
				continue;
			}
			$data[] = $v;
		}
		$response->set_data( array_values( $data ) );
		return $response;
	}

	/* ------------------------------------------------------------ apply now */

	/**
	 * Make the kit's variation the site's global styles, as picking it in
	 * Styles and saving would (the shop's custom CSS and Font Library choices
	 * are kept).
	 *
	 * @return array|\WP_Error [ 'post' => id, 'before' => previous content, 'applied' => fingerprint ]
	 */
	public static function apply( Kit $kit, array $font_urls ) {
		if ( ! self::is_block_theme() ) {
			return new \WP_Error( 'sibooking_kit_style', __( 'The active theme is not a block theme.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$style = self::portable( $kit, $font_urls );
		if ( ! $style ) {
			return new \WP_Error( 'sibooking_kit_style', __( 'This rental theme has no block theme style.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$post_id = self::user_post_id();
		if ( ! $post_id ) {
			return new \WP_Error( 'sibooking_kit_style', __( 'The theme\'s global styles could not be opened.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$before = (string) get_post_field( 'post_content', $post_id, 'raw' );
		$user   = json_decode( $before, true );
		$user   = is_array( $user ) ? $user : [];

		$adapted = ( new \WP_Theme_JSON( self::for_theme( $style ) ) )->get_raw_data();
		$config  = [
			'version'                     => \WP_Theme_JSON::LATEST_SCHEMA,
			'isGlobalStylesUserThemeJSON' => true,
			'settings'                    => (array) ( $adapted['settings'] ?? [] ),
			'styles'                      => (array) ( $adapted['styles'] ?? [] ),
		];
		if ( ! empty( $user['styles']['css'] ) ) {
			$config['styles']['css'] = $user['styles']['css'];
		}
		if ( ! empty( $user['settings']['typography']['fontFamilies']['custom'] ) ) {
			$config['settings']['typography']['fontFamilies']['custom'] = $user['settings']['typography']['fontFamilies']['custom'];
		}
		self::save( $post_id, $config );
		return [ 'post' => $post_id, 'before' => $before, 'applied' => self::fingerprint( $post_id ), 'theme' => get_stylesheet() ];
	}

	/**
	 * Put the global styles back as they were, if they still hold the kit's.
	 *
	 * @return bool|null true restored, false kept (edited since or another theme), null nothing to do
	 */
	public static function restore( array $state ) {
		$post_id = (int) ( $state['post'] ?? 0 );
		if ( ! $post_id || ! get_post( $post_id ) ) {
			return null;
		}
		if ( self::fingerprint( $post_id ) !== ( $state['applied'] ?? '' ) ) {
			return false;
		}
		$before = json_decode( (string) ( $state['before'] ?? '' ), true );
		self::save( $post_id, is_array( $before ) ? $before : [ 'version' => \WP_Theme_JSON::LATEST_SCHEMA, 'isGlobalStylesUserThemeJSON' => true ] );
		return true;
	}

	public static function fingerprint( $post_id ) {
		clean_post_cache( $post_id );
		$c = json_decode( (string) get_post_field( 'post_content', $post_id, 'raw' ), true );
		return md5( (string) wp_json_encode( is_array( $c ) ? $c : [] ) );
	}

	private static function user_post_id() {
		if ( ! class_exists( '\WP_Theme_JSON_Resolver' ) ) {
			return 0;
		}
		$theme = wp_get_theme();
		$post  = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( $theme, true );
		$id    = is_array( $post ) && ! empty( $post['ID'] ) ? (int) $post['ID'] : 0;
		// core creates the post with tax_input, which is dropped for a user who may not assign terms
		// (WP-CLI without --user): without its wp_theme term the post is never found again
		if ( $id && ! has_term( $theme->get_stylesheet(), 'wp_theme', $id ) ) {
			wp_set_object_terms( $id, $theme->get_stylesheet(), 'wp_theme' );
			self::flush();
		}
		return $id;
	}

	private static function save( $post_id, array $config ) {
		wp_update_post( wp_slash( [
			'ID'           => $post_id,
			'post_content' => wp_json_encode( $config ),
		] ) );
		self::flush();
	}

	public static function flush() {
		if ( class_exists( '\WP_Theme_JSON_Resolver' ) ) {
			\WP_Theme_JSON_Resolver::clean_cached_data();
		}
		if ( function_exists( 'wp_clean_theme_json_cache' ) ) {
			wp_clean_theme_json_cache();
		}
	}

	/* ------------------------------------------------------------ export */

	/**
	 * The site's current look on a block theme as a portable style.json: the
	 * merged palette and fonts, and the shop's own global styles. Font files
	 * from the Font Library or the theme are copied into fonts/ with a licence
	 * entry naming where they came from.
	 *
	 * @param string $dest           kit folder being written
	 * @param array  $fonts_written  receives kit path => licence entry
	 * @return array|null
	 */
	public static function export_current( $dest, array &$fonts_written ) {
		if ( ! self::is_block_theme() || ! class_exists( '\WP_Theme_JSON_Resolver' ) ) {
			return null;
		}
		$merged   = \WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data();
		$user     = \WP_Theme_JSON_Resolver::get_user_data()->get_raw_data();
		$settings = [];
		$pick     = static function ( $by_origin ) {
			$by_origin = (array) $by_origin;
			foreach ( [ 'custom', 'theme', 'default' ] as $o ) {
				if ( ! empty( $by_origin[ $o ] ) ) {
					return array_values( $by_origin[ $o ] );
				}
			}
			return [];
		};
		$palette = $pick( $merged['settings']['color']['palette'] ?? [] );
		if ( $palette ) {
			$settings['color']['palette'] = $palette;
		}
		$families = [];
		foreach ( [ 'theme', 'custom' ] as $origin ) {
			foreach ( (array) ( $merged['settings']['typography']['fontFamilies'][ $origin ] ?? [] ) as $fam ) {
				$families[] = self::export_family( $fam, $dest, $fonts_written );
			}
		}
		if ( $families ) {
			$settings['typography']['fontFamilies'] = $families;
		}
		$styles = (array) ( $user['styles'] ?? [] );
		unset( $styles['css'] );
		return [
			'$schema'  => 'https://schemas.wp.org/trunk/theme.json',
			'version'  => \WP_Theme_JSON::LATEST_SCHEMA,
			'title'    => wp_get_theme()->get( 'Name' ),
			'settings' => $settings,
			'styles'   => $styles,
		];
	}

	private static function export_family( array $fam, $dest, array &$fonts_written ) {
		if ( empty( $fam['fontFace'] ) ) {
			return $fam;
		}
		$faces = [];
		foreach ( (array) $fam['fontFace'] as $face ) {
			$src = [];
			foreach ( (array) ( $face['src'] ?? [] ) as $s ) {
				$path = self::local_font_path( (string) $s );
				if ( ! $path ) {
					continue;
				}
				$rel = 'fonts/' . preg_replace( '/[^A-Za-z0-9._-]/', '-', basename( $path ) );
				Files::copy( $path, $dest . '/' . $rel );
				$src[]                  = 'file:./' . $rel;
				$fonts_written[ $rel ] = [
					'type'    => 'font',
					/* translators: %s: font family name */
					'source'  => sprintf( __( '%s, from this site\'s theme or Font Library', 'sales-igniter-rentals-bookings-lite' ), wp_strip_all_tags( (string) ( $fam['name'] ?? $fam['slug'] ?? '' ) ) ),
					'license' => __( 'See the font\'s own license (most web fonts are SIL OFL 1.1).', 'sales-igniter-rentals-bookings-lite' ),
				];
			}
			if ( $src ) {
				$face['src'] = $src;
				$faces[]     = $face;
			}
		}
		if ( $faces ) {
			$fam['fontFace'] = $faces;
		} else {
			unset( $fam['fontFace'] );
		}
		return $fam;
	}

	/**
	 * A font src (file:./ theme path, or a URL on this site under the theme, Font Library,
	 * wp-content/fonts or uploads folder) as a readable local font file, or '' (skipped quietly,
	 * like a src that is not on this site).
	 *
	 * A global-styles entry is whatever was saved, so the src is never trusted: no ".." segment
	 * and no NUL byte, a font extension (EXPORT_FONT_EXT), and the real path (symlinks resolved)
	 * inside one of font_dirs(). file:./../../../wp-config.php, a theme file that is not a font,
	 * an absolute path or a link that leads out of those folders copies nothing into the export.
	 */
	private static function local_font_path( $src ) {
		$src = (string) $src;
		if ( 0 === strpos( $src, 'file:./' ) ) {
			$rel = substr( $src, 7 );
			return self::is_clean_path( $rel ) ? self::confined_font_file( (string) get_theme_file_path( $rel ) ) : '';
		}
		$url = (string) preg_replace( '/[?#].*$/s', '', $src ); // the query and fragment name no file
		foreach ( self::font_url_roots() as $root ) {
			$base = untrailingslashit( $root[0] );
			if ( '' === $base || '' === $root[1] || 0 !== strpos( $url, $base . '/' ) ) {
				continue;
			}
			$rel = rawurldecode( substr( $url, strlen( $base ) ) );
			return self::is_clean_path( $rel ) ? self::confined_font_file( untrailingslashit( $root[1] ) . $rel ) : '';
		}
		return '';
	}

	/** No NUL byte and no ".." segment (either slash). */
	private static function is_clean_path( $rel ) {
		return false === strpos( $rel, "\0" ) && ! preg_match( '#(^|[/\\\\])\.\.([/\\\\]|$)#', $rel );
	}

	/**
	 * [ URL, folder ] pairs a font URL on this site is read from, the most specific first (the
	 * active theme's own folders, then the Font Library's, which is usually inside uploads).
	 *
	 * @return array[]
	 */
	private static function font_url_roots() {
		$roots = [
			[ (string) get_stylesheet_directory_uri(), (string) get_stylesheet_directory() ],
			[ (string) get_template_directory_uri(), (string) get_template_directory() ],
		];
		if ( function_exists( 'wp_get_font_dir' ) ) {
			$font    = wp_get_font_dir();
			$roots[] = [ (string) ( $font['url'] ?? '' ), (string) ( $font['path'] ?? '' ) ];
			$roots[] = [ (string) ( $font['baseurl'] ?? '' ), (string) ( $font['basedir'] ?? '' ) ];
		}
		$up      = wp_upload_dir( null, false );
		$roots[] = [ content_url( 'fonts' ), WP_CONTENT_DIR . '/fonts' ];
		$roots[] = [ (string) $up['baseurl'], (string) $up['basedir'] ];
		$roots[] = [ (string) get_theme_root_uri(), (string) get_theme_root() ];
		return $roots;
	}

	/** $path resolved (realpath) when it is a font file inside one of font_dirs(), else ''. */
	private static function confined_font_file( $path ) {
		if ( '' === $path || ! self::is_font_name( $path ) ) {
			return '';
		}
		$real = realpath( $path );
		if ( false === $real || ! is_file( $real ) || ! self::is_font_name( $real ) ) {
			return '';
		}
		foreach ( self::font_dirs() as $dir ) {
			if ( 0 === strpos( $real, $dir . DIRECTORY_SEPARATOR ) ) {
				return $real;
			}
		}
		return '';
	}

	private static function is_font_name( $path ) {
		return in_array( strtolower( pathinfo( (string) $path, PATHINFO_EXTENSION ) ), self::EXPORT_FONT_EXT, true );
	}

	/**
	 * The folders a font may be exported from, resolved: the active theme's own (child and
	 * parent), the Font Library's, wp-content/fonts and uploads (older Font Library uploads).
	 * A themes folder as a whole is not one: another theme's files stay out.
	 *
	 * @return string[] without a trailing separator
	 */
	private static function font_dirs() {
		$up   = wp_upload_dir( null, false );
		$dirs = [ get_stylesheet_directory(), get_template_directory(), WP_CONTENT_DIR . '/fonts', $up['basedir'] ];
		if ( function_exists( 'wp_get_font_dir' ) ) {
			$font   = wp_get_font_dir();
			$dirs[] = $font['path'] ?? '';
			$dirs[] = $font['basedir'] ?? '';
		}
		$out = [];
		foreach ( $dirs as $d ) {
			$real = '' !== (string) $d ? realpath( (string) $d ) : false;
			$real = false !== $real && is_dir( $real ) ? rtrim( $real, '/\\' ) : '';
			if ( '' !== $real ) { // never the filesystem root
				$out[] = $real;
			}
		}
		return array_values( array_unique( $out ) );
	}
}
