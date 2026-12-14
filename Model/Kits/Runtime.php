<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What imported kits add to a request: their block patterns (for the
 * editors), their style variations (Site Editor → Styles), their
 * self-hosted fonts, a no-title page template for block themes, and keeping
 * kit fonts out of Astra's Google Fonts request.
 *
 * Everything reads options the importer wrote; nothing here writes.
 *
 * **Shared with any other plugin that reads the same options.** The options,
 * pattern names, template, style handle and variation titles are the kit
 * format's own, so another plugin reading imported kits may register the same
 * things on the same request. Each piece is added only when it is not there
 * yet, and runs after that plugin's default priority, so a request never gets
 * a pattern, a template, a font rule or a style variation twice.
 */
class Runtime {

	/** A plugin block template for the kit homepage on block themes (header, content, footer; no title). */
	const TEMPLATE = 'sibooking-kit-page';

	const PATTERN_CATEGORY = 'sibooking-kits';

	public function init() {
		// the editors fetch patterns over REST (preloaded requests fire rest_api_init too)
		add_action( 'rest_api_init', [ $this, 'register_patterns' ] );
		add_action( 'admin_init', [ $this, 'register_patterns' ] );
		add_filter( 'rest_request_after_callbacks', [ BlockStyle::class, 'rest_variations' ], 11, 3 );
		add_action( 'init', [ $this, 'register_template' ], 21 );
		add_action( 'wp_enqueue_scripts', [ $this, 'font_faces' ], 6 );
		add_action( 'wp_enqueue_scripts', [ $this, 'theme_style' ], 20 );
		add_action( 'wp_enqueue_scripts', [ $this, 'dequeue_kit_google_fonts' ], 999 );
		add_action( 'enqueue_block_assets', [ $this, 'editor_font_faces' ], 11 );
		add_filter( 'body_class', [ $this, 'body_class' ] );
		add_filter( 'ocean_display_page_header', [ $this, 'hide_kit_page_title' ] );
		add_filter( 'generate_show_title', [ $this, 'hide_kit_page_title' ] );
		add_filter( 'astra_google_fonts_selected', [ $this, 'astra_google_fonts' ], 99 );
		add_filter( 'kadence_google_fonts_array', [ $this, 'astra_google_fonts' ], 99 );
		add_filter( 'ocean_google_fonts_array', [ $this, 'astra_google_fonts' ], 99 );
		add_filter( 'neve_google_fonts_array', [ $this, 'astra_google_fonts' ], 99 );
	}

	/** The template slug a kit homepage uses on a block theme: the theme's own no-title one when it has it. */
	public static function page_template_slug() {
		foreach ( [ 'page-no-title', 'page-blank', 'blank', 'no-title' ] as $slug ) {
			if ( is_file( get_stylesheet_directory() . '/templates/' . $slug . '.html' ) || is_file( get_template_directory() . '/templates/' . $slug . '.html' ) ) {
				return $slug;
			}
		}
		return self::TEMPLATE;
	}

	/** Patterns and their category, from every imported kit. */
	public function register_patterns() {
		// no once-per-process guard: rest_api_init and admin_init may both run, and a kit
		// imported after the first run (a long-lived process, a test run) must still register;
		// what is already registered is skipped below
		if ( ! function_exists( 'register_block_pattern' ) ) {
			return;
		}
		$all = get_option( Importer::PATTERNS_OPTION, [] );
		if ( ! is_array( $all ) || ! $all ) {
			return;
		}
		if ( ! \WP_Block_Pattern_Categories_Registry::get_instance()->is_registered( self::PATTERN_CATEGORY ) ) {
			register_block_pattern_category( self::PATTERN_CATEGORY, [
				'label'       => __( 'Rental theme sections', 'sales-igniter-rentals-bookings-lite' ),
				'description' => __( 'Sections from the rental themes you imported.', 'sales-igniter-rentals-bookings-lite' ),
			] );
		}
		foreach ( $all as $kit_id => $kit ) {
			foreach ( (array) ( $kit['patterns'] ?? [] ) as $key => $p ) {
				$name = 'sibooking-kit/' . sanitize_key( $kit_id ) . '-' . sanitize_key( $key );
				if ( \WP_Block_Patterns_Registry::get_instance()->is_registered( $name ) ) {
					continue;
				}
				// a pattern stored where another plugin's shortcode was available shows without it here
				$removed = [];
				$content = Markup::without_missing_shortcodes( (string) ( $p['content'] ?? '' ), $removed );
				$args    = [
					'title'       => Markup::describe_without( (string) ( $p['title'] ?? $key ), $removed ),
					'description' => Markup::describe_without( (string) ( $p['description'] ?? '' ), $removed ),
					'content'     => $content,
					'categories'  => [ self::PATTERN_CATEGORY ],
					'keywords'    => [ 'rental', (string) ( $kit['name'] ?? $kit_id ) ],
					'viewportWidth' => 1280,
				];
				if ( 'homepage' === ( $p['type'] ?? '' ) ) {
					$args['blockTypes'] = [ 'core/post-content' ];
					$args['postTypes']  = [ 'page' ];
				}
				register_block_pattern( $name, $args );
			}
		}
	}

	/** The no-title page template for block themes that have none of their own (WordPress 6.7+). */
	public function register_template() {
		if ( ! function_exists( 'register_block_template' ) || ! BlockStyle::is_block_theme() ) {
			return;
		}
		if ( self::TEMPLATE !== self::page_template_slug() ) {
			return;
		}
		if ( class_exists( '\WP_Block_Templates_Registry' ) && \WP_Block_Templates_Registry::get_instance()->is_registered( 'sibooking//' . self::TEMPLATE ) ) {
			return; // already registered for this request
		}
		register_block_template( 'sibooking//' . self::TEMPLATE, [
			'title'       => __( 'Rental theme page (no title)', 'sales-igniter-rentals-bookings-lite' ),
			'description' => __( 'Header, the page content at full width, footer. Used by the homepage an imported rental theme creates.', 'sales-igniter-rentals-bookings-lite' ),
			'post_types'  => [ 'page' ],
			'content'     => '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
				. '<!-- wp:group {"tagName":"main","style":{"spacing":{"margin":{"top":"0"},"padding":{"top":"0","bottom":"0"}}},"layout":{"type":"default"}} -->'
				. '<main class="wp-block-group" style="margin-top:0;padding-top:0;padding-bottom:0"><!-- wp:post-content {"align":"full","layout":{"type":"constrained"}} /--></main>'
				. '<!-- /wp:group -->'
				. '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->',
		] );
	}

	public function font_faces() {
		if ( wp_style_is( 'sibooking-kit-fonts', 'registered' ) ) {
			return; // the rules are already on this page
		}
		$css = Fonts::css();
		if ( '' === $css ) {
			return;
		}
		wp_register_style( 'sibooking-kit-fonts', false, [], SIBOOKING_VERSION );
		wp_enqueue_style( 'sibooking-kit-fonts' );
		wp_add_inline_style( 'sibooking-kit-fonts', $css );
	}

	/** The same faces inside the block and site editors, so a kit style previews in its own fonts. */
	public function editor_font_faces() {
		if ( ! is_admin() ) {
			return;
		}
		$this->font_faces();
	}

	/** Scoped universal kit stylesheet on classic/hybrid themes (not Astra, not block themes). */
	public function theme_style() {
		if ( wp_style_is( 'sibooking-kit-theme', 'registered' ) ) {
			return;
		}
		$css = ThemeStyle::css();
		if ( '' === $css ) {
			return;
		}
		wp_register_style( 'sibooking-kit-theme', false, [], SIBOOKING_VERSION );
		wp_enqueue_style( 'sibooking-kit-theme' );
		wp_add_inline_style( 'sibooking-kit-theme', $css );
	}

	/** Mark singular kit-imported pages so full-width/no-title CSS stays strictly scoped. */
	public function body_class( $classes ) {
		if ( ! is_array( $classes ) ) {
			$classes = [];
		}
		if ( self::is_kit_page() && ! in_array( 'sib-kit-page', $classes, true ) ) {
			$classes[] = 'sib-kit-page';
		}
		return $classes;
	}

	/** Hide theme-rendered page title banners on kit homepages (OceanWP, GeneratePress). */
	public function hide_kit_page_title( $show ) {
		return self::is_kit_page() ? false : $show;
	}

	/** Whether the current singular page was imported from a rental theme kit. */
	public static function is_kit_page() {
		if ( ! is_singular( 'page' ) ) {
			return false;
		}
		$pid = (int) get_queried_object_id();
		return $pid > 0 && '' !== (string) get_post_meta( $pid, Tracker::KIT, true );
	}

	/** A family a kit serves from this site is never requested from Google as well. */
	public function astra_google_fonts( $fonts ) {
		if ( ! is_array( $fonts ) || ! $fonts ) {
			return $fonts;
		}
		$ours = array_map( 'strtolower', Fonts::installed_families() );
		if ( ! $ours ) {
			return $fonts;
		}
		foreach ( array_keys( $fonts ) as $family ) {
			// Astra keys each font by its whole stack ("'Figtree', system-ui, sans-serif")
			$first = explode( ',', (string) $family );
			$name  = strtolower( trim( $first[0], "'\" " ) );
			if ( in_array( $name, $ours, true ) ) {
				unset( $fonts[ $family ] );
			}
		}
		return $fonts;
	}

	/**
	 * Dequeue any theme Google Fonts stylesheet (e.g. Neve's per-family handles or
	 * Storefront's unused default Google font) when a kit serves its own fonts locally.
	 */
	public function dequeue_kit_google_fonts() {
		$ours = array_map( 'strtolower', Fonts::installed_families() );
		if ( ! $ours ) {
			return;
		}
		$wp_styles = wp_styles();
		if ( ! $wp_styles || empty( $wp_styles->registered ) ) {
			return;
		}
		$classic_active = '' !== ThemeStyle::css();
		foreach ( (array) $wp_styles->queue as $handle ) {
			if ( empty( $wp_styles->registered[ $handle ] ) ) {
				continue;
			}
			$src = (string) $wp_styles->registered[ $handle ]->src;
			if ( false === stripos( $src, 'fonts.googleapis.com' ) ) {
				continue;
			}
			$decoded = strtolower( rawurldecode( str_replace( '+', ' ', $src ) ) );
			foreach ( $ours as $fam ) {
				if ( '' !== $fam && false !== strpos( $decoded, $fam ) ) {
					wp_dequeue_style( $handle );
					continue 2;
				}
			}
			// Storefront enqueues Source Sans Pro from Google even when overridden by kit fonts.
			if ( $classic_active && 'storefront-fonts' === $handle ) {
				wp_dequeue_style( $handle );
			}
		}
	}
}
