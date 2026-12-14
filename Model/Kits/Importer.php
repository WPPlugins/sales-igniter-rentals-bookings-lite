<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Imports an installed kit, step by step, as the shop chose.
 *
 * Steps:
 *   presets      Calendar Styler presets (Presets)
 *   content      product categories and tags, products with their rental settings, their images
 *   patterns     the kit's block patterns (inserter → "Rental kits"), any theme
 *   homepage     a page built from the homepage pattern (option front_page: make it the front page)
 *   astra        astra.json, only while Astra is the active theme
 *   styles       the block-theme style variation offered in Site Editor → Styles, only on a block theme
 *   styles_apply the variation applied as the site's global styles right away, only on a block theme
 *
 * **Re-importing never duplicates.** Every item carries _si_kit + its key
 * (Tracker). An item the shop has not edited since the last import (its
 * fingerprint still matches) is updated to the kit's version; an edited one
 * is left alone and reported. **An image without a licence entry is refused.**
 *
 * A pattern may hold one product's booking form, `[product_page id="{{kit:product_id:<key>}}"]`
 * in a shortcode block, and links to it (`{{kit:product_url:<key>}}`). The tokens resolve to
 * the kit's own product, created or updated by this import or an earlier one (never the
 * shop's own product with the same slug, and only while it is published). A product token
 * that does not resolve takes its shortcode out of the page with what held only it
 * (Markup::without_shortcodes_holding()), so no `[product_page id=""]` is left, a link to it
 * goes to the shop page, and the report says so.
 *
 * Page sections and the homepage go through Markup::without_missing_shortcodes():
 * a shortcode block whose shortcode this site does not have (one another plugin
 * brings) is taken out with what held only it, so no shortcode is printed as text
 * and no empty column is left. Where that plugin is active nothing is taken out.
 *
 * No init(): InitLoader skips it.
 */
class Importer {

	const STEPS = [ 'presets', 'content', 'patterns', 'homepage', 'astra', 'styles', 'styles_apply', 'theme_style' ];

	/** kit id => [ pattern key => [ title, type, description, content ] ] */
	const PATTERNS_OPTION = 'sibooking_kit_patterns';

	/** What an unresolved product token renders as until publishable() takes it out (no brackets, quotes or braces). */
	const UNRESOLVED = 'sibooking-kit-unresolved-product';

	/** @var Kit */
	private $kit;

	/** @var Report */
	private $report;

	/** @var array */
	private $opts;

	/** @var array<string,int> kit image path => attachment id, for this run */
	private $images = [];

	/** @var array<string,int> kit category slug => term id */
	private $terms = [];

	/** @var array<string,int> kit tag slug => term id */
	private $tags = [];

	/** @var array<string,int> kit product key => the post id its tokens resolve to (0: none) */
	private $product_ids = [];

	/** @var array<string,bool> "key|kind" of the unresolved product tokens already reported */
	private $unresolved = [];

	/** @var array<string,string>|null kit font path => URL */
	private $font_urls = null;

	public function __construct( Kit $kit, array $opts = [] ) {
		$this->kit    = $kit;
		$this->opts   = $opts;
		$this->report = new Report();
	}

	/**
	 * The steps that make sense on this site, with their default on / off.
	 *
	 * @return array<string,array{available:bool,default:bool,why:string}>
	 */
	public static function available_steps( Kit $kit ) {
		$astra   = AstraStyle::is_active();
		$block   = BlockStyle::is_block_theme();
		$classic = ThemeStyle::is_applicable();
		return [
			'presets'      => [ 'available' => ! empty( $kit->presets()['calendar'] ), 'default' => true, 'why' => '' ],
			'content'      => [ 'available' => (bool) ( $kit->products() || $kit->categories() ), 'default' => true, 'why' => '' ],
			'patterns'     => [ 'available' => (bool) $kit->patterns(), 'default' => true, 'why' => '' ],
			'homepage'     => [ 'available' => '' !== $kit->homepage_key(), 'default' => true, 'why' => '' ],
			'astra'        => [
				'available' => $astra && '' !== $kit->astra_file(),
				'default'   => true,
				'why'       => $astra ? ( $kit->astra_file() ? '' : __( 'This rental theme has no Astra settings.', 'sales-igniter-rentals-bookings-lite' ) ) : __( 'Only when Astra is the active theme.', 'sales-igniter-rentals-bookings-lite' ),
			],
			'styles'       => [
				'available' => $block && '' !== $kit->block_style_file(),
				'default'   => true,
				'why'       => $block ? ( $kit->block_style_file() ? '' : __( 'This rental theme has no block theme style.', 'sales-igniter-rentals-bookings-lite' ) ) : __( 'Only with a block theme such as Twenty Twenty-Five.', 'sales-igniter-rentals-bookings-lite' ),
			],
			'styles_apply' => [
				'available' => $block && '' !== $kit->block_style_file(),
				'default'   => false,
				'why'       => $block ? '' : __( 'Only with a block theme such as Twenty Twenty-Five.', 'sales-igniter-rentals-bookings-lite' ),
			],
			'theme_style'  => [
				'available' => $classic && ThemeStyle::has_kit_styling( $kit ),
				'default'   => true,
				'why'       => $classic
					? ( ThemeStyle::has_kit_styling( $kit ) ? '' : __( 'This rental theme has no colors or fonts.', 'sales-igniter-rentals-bookings-lite' ) )
					: ( $astra ? __( 'Astra uses its own color and font step above.', 'sales-igniter-rentals-bookings-lite' ) : __( 'Block themes use the Site Editor style steps above.', 'sales-igniter-rentals-bookings-lite' ) ),
			],
		];
	}

	/**
	 * Run the chosen steps.
	 *
	 * @param string[] $steps
	 * @return Report
	 */
	public function run( array $steps ) {
		$kit   = $this->kit;
		$avail = self::available_steps( $kit );
		foreach ( $kit->requirement_errors() as $err ) {
			$this->report->add( Report::ERROR, 'kit', $kit->name(), $err );
		}
		if ( $this->report->has_errors() ) {
			return $this->report;
		}
		$steps = array_values( array_intersect( self::STEPS, $steps ) );
		$state = Library::state( $kit->id() );
		$state['backup']  = (array) ( $state['backup'] ?? [] );
		$state['applied'] = (array) ( $state['applied'] ?? [] );

		wp_defer_term_counting( true );
		foreach ( $steps as $step ) {
			if ( empty( $avail[ $step ]['available'] ) ) {
				$this->report->add( Report::SKIPPED, 'step', self::step_label( $step ), $avail[ $step ]['why'] ?? '' );
				continue;
			}
			switch ( $step ) {
				case 'presets':
					$this->presets( $state );
					break;
				case 'content':
					$this->categories();
					$this->tags();
					$this->products();
					break;
				case 'patterns':
					$this->patterns();
					break;
				case 'homepage':
					$this->homepage( $state );
					break;
				case 'astra':
					$this->astra( $state );
					break;
				case 'styles':
					$this->styles_register();
					break;
				case 'styles_apply':
					$this->styles_apply( $state );
					break;
				case 'theme_style':
					$this->theme_style( $state );
					break;
			}
		}
		wp_defer_term_counting( false );

		$state['version']  = $kit->version();
		$state['name']     = $kit->name();
		$state['imported'] = time();
		$state['steps']    = array_values( array_unique( array_merge( (array) ( $state['steps'] ?? [] ), $steps ) ) );
		$state['by']       = 'sales-igniter-rentals-bookings-lite ' . SIBOOKING_VERSION;
		/**
		 * What an import did, as it is remembered (option `sibooking_kits`), before it is
		 * saved. A plugin that applies a part of the kit this plugin does not (another set
		 * of presets, say) does it here, adds its lines to the report and keeps what it
		 * replaced in the state, so `sibooking_kit_remove` can put it back.
		 *
		 * @since 1.0.11
		 *
		 * @param array    $state  the kit's import state
		 * @param Kit      $kit
		 * @param Report   $report what the import did, line by line
		 * @param string[] $steps  the steps that ran
		 * @param array    $opts   the import options (shop_name, front_page)
		 */
		$filtered = apply_filters( 'sibooking_kit_import_state', $state, $kit, $this->report, $steps, $this->opts );
		Library::save_state( $kit->id(), is_array( $filtered ) ? $filtered : $state );
		return $this->report;
	}

	public function report() {
		return $this->report;
	}

	public static function step_label( $step ) {
		$l = [
			'presets'      => __( 'Calendar presets', 'sales-igniter-rentals-bookings-lite' ),
			'content'      => __( 'Categories and sample products', 'sales-igniter-rentals-bookings-lite' ),
			'patterns'     => __( 'Block patterns', 'sales-igniter-rentals-bookings-lite' ),
			'homepage'     => __( 'Homepage', 'sales-igniter-rentals-bookings-lite' ),
			'astra'        => __( 'Astra colors and fonts', 'sales-igniter-rentals-bookings-lite' ),
			'styles'       => __( 'Style in Site Editor → Styles', 'sales-igniter-rentals-bookings-lite' ),
			'styles_apply' => __( 'Apply the style now', 'sales-igniter-rentals-bookings-lite' ),
			'theme_style'  => __( 'Theme colors and fonts', 'sales-igniter-rentals-bookings-lite' ),
		];
		return $l[ $step ] ?? $step;
	}

	/* ------------------------------------------------------------ presets */

	private function presets( array &$state ) {
		$res = Presets::apply( [ 'calendar' => (array) ( $this->kit->presets()['calendar'] ?? [] ) ] );
		// the first import's "before" is the shop's own; a re-import must not overwrite it with the kit's
		$state['backup']['presets']  = (array) ( $state['backup']['presets'] ?? [] ) + $res['before'];
		$state['applied']['presets'] = array_merge( (array) ( $state['applied']['presets'] ?? [] ), $res['applied'] );
		if ( $res['applied'] ) {
			/* translators: %d: number of settings */
			$this->report->add( Report::APPLIED, 'presets', __( 'Calendar Styler', 'sales-igniter-rentals-bookings-lite' ), sprintf( _n( '%d setting changed', '%d settings changed', count( $res['applied'] ), 'sales-igniter-rentals-bookings-lite' ), count( $res['applied'] ) ) );
		} else {
			$this->report->add( Report::UNCHANGED, 'presets', __( 'Calendar Styler', 'sales-igniter-rentals-bookings-lite' ), __( 'Already set this way', 'sales-igniter-rentals-bookings-lite' ) );
		}
	}

	/* ------------------------------------------------------------ categories */

	private function categories() {
		$kit     = $this->kit;
		$parents = [];
		foreach ( $kit->categories() as $c ) {
			$slug = sanitize_title( $c['slug'] );
			$name = sanitize_text_field( (string) $c['name'] );
			$desc = wp_kses_post( (string) ( $c['description'] ?? '' ) );
			$own  = Tracker::find_term( $kit->id(), $slug );
			if ( $own ) {
				$this->terms[ $slug ] = (int) $own->term_id;
				if ( ! Tracker::term_unedited( $own->term_id ) ) {
					$this->report->add( Report::KEPT, 'category', $own->name, __( 'Edited since the import', 'sales-igniter-rentals-bookings-lite' ) );
				} elseif ( $own->name !== $name || $own->description !== $desc ) {
					wp_update_term( $own->term_id, 'product_cat', [ 'name' => $name, 'description' => $desc ] );
					Tracker::tag_term( $own->term_id, $kit, $slug );
					$this->report->add( Report::UPDATED, 'category', $name );
				} else {
					Tracker::tag_term( $own->term_id, $kit, $slug );
					$this->report->add( Report::UNCHANGED, 'category', $name );
				}
			} else {
				$existing = get_term_by( 'slug', $slug, 'product_cat' );
				if ( $existing ) {
					// the shop's own category: used, never changed or removed by the kit
					$this->terms[ $slug ] = (int) $existing->term_id;
					$this->report->add( Report::SKIPPED, 'category', $existing->name, __( 'Your existing category is used', 'sales-igniter-rentals-bookings-lite' ) );
				} else {
					$r = wp_insert_term( $name, 'product_cat', [ 'slug' => $slug, 'description' => $desc ] );
					if ( is_wp_error( $r ) ) {
						$this->report->add( Report::ERROR, 'category', $name, $r->get_error_message() );
						continue;
					}
					$this->terms[ $slug ] = (int) $r['term_id'];
					Tracker::tag_term( (int) $r['term_id'], $kit, $slug );
					$this->report->add( Report::CREATED, 'category', $name );
				}
			}
			if ( ! empty( $c['parent'] ) ) {
				$parents[ $slug ] = sanitize_title( $c['parent'] );
			}
		}
		foreach ( $parents as $slug => $parent ) {
			$tid = $this->terms[ $slug ] ?? 0;
			$pid = $this->terms[ $parent ] ?? 0;
			if ( ! $pid ) {
				$pt  = get_term_by( 'slug', $parent, 'product_cat' );
				$pid = $pt ? (int) $pt->term_id : 0;
			}
			$term = $tid ? get_term( $tid, 'product_cat' ) : null;
			if ( $term && $pid && (int) $term->parent !== $pid && Tracker::term_unedited( $tid ) && get_term_meta( $tid, Tracker::KIT, true ) === $this->kit->id() ) {
				wp_update_term( $tid, 'product_cat', [ 'parent' => $pid ] );
				Tracker::tag_term( $tid, $this->kit, $slug );
			}
		}
	}

	/** Term id for a kit category slug (the kit's, or the shop's own with that slug). */
	private function term_id( $slug ) {
		$slug = sanitize_title( $slug );
		if ( isset( $this->terms[ $slug ] ) ) {
			return $this->terms[ $slug ];
		}
		$t = get_term_by( 'slug', $slug, 'product_cat' );
		return $this->terms[ $slug ] = $t ? (int) $t->term_id : 0;
	}

	/* ------------------------------------------------------------ tags */

	/**
	 * The kit's product tags, each created once and tracked like a category: re-imports
	 * update the ones the shop has not edited, and the shop's own tag with a kit slug is
	 * used, never changed or removed.
	 */
	private function tags() {
		$kit = $this->kit;
		foreach ( $kit->tags() as $t ) {
			$slug = (string) $t['slug'];
			$this->tag( $slug, sanitize_text_field( (string) $t['name'] ), wp_kses_post( (string) ( $t['description'] ?? '' ) ) );
		}
	}

	/**
	 * One tag of the kit: the kit's own (updated while unedited), the shop's own with the
	 * slug, or a new one. Returns its term id (0 when it could not be created).
	 */
	private function tag( $slug, $name, $desc ) {
		$kit = $this->kit;
		$own = Tracker::find_term( $kit->id(), $slug, 'product_tag' );
		if ( $own ) {
			if ( ! Tracker::term_unedited( $own->term_id ) ) {
				$this->report->add( Report::KEPT, 'tag', $own->name, __( 'Edited since the import', 'sales-igniter-rentals-bookings-lite' ) );
			} elseif ( $own->name !== $name || $own->description !== $desc ) {
				wp_update_term( $own->term_id, 'product_tag', [ 'name' => $name, 'description' => $desc ] );
				Tracker::tag_term( $own->term_id, $kit, $slug );
				$this->report->add( Report::UPDATED, 'tag', $name );
			} else {
				Tracker::tag_term( $own->term_id, $kit, $slug );
				$this->report->add( Report::UNCHANGED, 'tag', $name );
			}
			return $this->tags[ $slug ] = (int) $own->term_id;
		}
		$existing = get_term_by( 'slug', $slug, 'product_tag' );
		if ( $existing ) {
			$this->report->add( Report::SKIPPED, 'tag', $existing->name, __( 'Your existing tag is used', 'sales-igniter-rentals-bookings-lite' ) );
			return $this->tags[ $slug ] = (int) $existing->term_id;
		}
		$r = wp_insert_term( $name, 'product_tag', [ 'slug' => $slug, 'description' => $desc ] );
		if ( is_wp_error( $r ) ) {
			$this->report->add( Report::ERROR, 'tag', $name, $r->get_error_message() );
			return $this->tags[ $slug ] = 0;
		}
		Tracker::tag_term( (int) $r['term_id'], $kit, $slug );
		$this->report->add( Report::CREATED, 'tag', $name );
		return $this->tags[ $slug ] = (int) $r['term_id'];
	}

	/**
	 * Term id for a tag a product names: the kit's (tags()), else one made from the slug
	 * ("family-homes" becomes "Family homes"), the way a kit exported without a tag list
	 * carries its tags.
	 */
	private function tag_id( $slug ) {
		$slug = (string) $slug;
		if ( ! Schema::is_tag_slug( $slug ) ) {
			return 0;
		}
		if ( isset( $this->tags[ $slug ] ) ) {
			return $this->tags[ $slug ];
		}
		return $this->tag( $slug, self::name_from_slug( $slug ), '' );
	}

	/** "family-homes" => "Family homes" (a slug of another script is decoded first). */
	public static function name_from_slug( $slug ) {
		$name = trim( str_replace( [ '-', '_' ], ' ', urldecode( (string) $slug ) ) );
		return '' === $name ? (string) $slug : ucfirst( $name );
	}

	/* ------------------------------------------------------------ products */

	private function products() {
		if ( ! function_exists( 'wc_get_product' ) ) {
			$this->report->add( Report::ERROR, 'product', __( 'Products', 'sales-igniter-rentals-bookings-lite' ), __( 'WooCommerce is not active.', 'sales-igniter-rentals-bookings-lite' ) );
			return;
		}
		foreach ( $this->kit->products() as $p ) {
			$this->product( $p );
		}
		$this->product_ids = []; // the tokens resolve to what this step left
	}

	private function product( array $p ) {
		$kit  = $this->kit;
		$key  = (string) $p['key'];
		$name = sanitize_text_field( (string) $p['name'] );
		$own  = Tracker::find_post( $kit->id(), $key, 'product' );

		if ( $own ) {
			if ( 'trash' === $own->post_status ) {
				$this->report->add( Report::SKIPPED, 'product', $own->post_title, __( 'In the trash; restore it or empty the trash to import it again', 'sales-igniter-rentals-bookings-lite' ) );
				return;
			}
			if ( ! Tracker::post_unedited( $own->ID ) ) {
				$this->report->add( Report::KEPT, 'product', $own->post_title, __( 'Edited since the import', 'sales-igniter-rentals-bookings-lite' ) );
				return;
			}
			$was = (string) get_post_meta( $own->ID, Tracker::HASH, true );
			$this->write_product( wc_get_product( $own->ID ), $p );
			Tracker::tag_post( $own->ID, $kit, $key );
			$now = (string) get_post_meta( $own->ID, Tracker::HASH, true );
			$this->report->add( $was === $now ? Report::UNCHANGED : Report::UPDATED, 'product', $name );
			return;
		}

		$slug = sanitize_title( (string) ( $p['slug'] ?? $key ) );
		// a product of the shop's own with this slug (get_page_by_path() would also match an image)
		$clash = get_posts( [
			'name'             => $slug,
			'post_type'        => 'product',
			'post_status'      => [ 'publish', 'draft', 'pending', 'private', 'future' ],
			'numberposts'      => 1,
			'fields'           => 'ids',
		] );
		if ( $clash ) {
			$this->report->add( Report::SKIPPED, 'product', $name, __( 'A product with the same slug is already in your shop; it was left alone', 'sales-igniter-rentals-bookings-lite' ) );
			return;
		}
		$product = new \WC_Product_Simple();
		$product->set_slug( $slug );
		$id = $this->write_product( $product, $p );
		if ( ! $id ) {
			$this->report->add( Report::ERROR, 'product', $name, __( 'The product could not be saved.', 'sales-igniter-rentals-bookings-lite' ) );
			return;
		}
		Tracker::tag_post( $id, $kit, $key );
		$this->report->add( Report::CREATED, 'product', $name );
	}

	/** Write a kit product onto a WooCommerce product; returns the id. */
	private function write_product( $product, array $p ) {
		$status = (string) ( $p['status'] ?? 'publish' );
		$status = in_array( $status, [ 'publish', 'draft', 'private', 'pending' ], true ) ? $status : 'publish';
		$product->set_name( sanitize_text_field( (string) $p['name'] ) );
		$product->set_status( $status );
		$product->set_catalog_visibility( 'visible' );
		$product->set_description( wp_kses_post( (string) ( $p['content'] ?? '' ) ) );
		$product->set_short_description( wp_kses_post( (string) ( $p['short'] ?? '' ) ) );
		$product->set_menu_order( (int) ( $p['menu_order'] ?? 0 ) );
		$price = isset( $p['regular_price'] ) ? preg_replace( '/[^0-9.]/', '', (string) $p['regular_price'] ) : '';
		$product->set_regular_price( $price );
		if ( ! empty( $p['sku'] ) && ! wc_get_product_id_by_sku( (string) $p['sku'] ) ) {
			$product->set_sku( sanitize_text_field( (string) $p['sku'] ) );
		}
		if ( isset( $p['stock'] ) && '' !== $p['stock'] ) {
			$product->set_manage_stock( true );
			$product->set_stock_quantity( max( 0, (int) $p['stock'] ) );
			$product->set_stock_status( 'instock' );
		}
		$cats = array_values( array_filter( array_map( [ $this, 'term_id' ], (array) ( $p['categories'] ?? [] ) ) ) );
		if ( $cats ) {
			$product->set_category_ids( $cats );
		}
		$img = ! empty( $p['image'] ) ? $this->image( (string) $p['image'], (string) ( $p['image_alt'] ?? $p['name'] ) ) : 0;
		$product->set_image_id( $img ? $img : '' );
		$gallery = [];
		foreach ( (array) ( $p['gallery'] ?? [] ) as $g ) {
			$gid = $this->image( (string) $g, (string) $p['name'] );
			if ( $gid ) {
				$gallery[] = $gid;
			}
		}
		$product->set_gallery_image_ids( $gallery );
		$id = $product->save();
		if ( ! $id ) {
			return 0;
		}
		if ( ! empty( $p['tags'] ) ) {
			$tags = array_values( array_unique( array_filter( array_map( [ $this, 'tag_id' ], (array) $p['tags'] ) ) ) );
			wp_set_object_terms( $id, array_map( 'intval', $tags ), 'product_tag', false );
		}
		if ( ! empty( $p['rental'] ) && is_array( $p['rental'] ) ) {
			// a setting this site has no field for is left out (RentalFields::import()); a rental
			// type this site does not offer becomes its nearest one, and price points become this
			// site's own rates, so the product is booked and priced as the kit meant
			RentalFields::import( $id, $p['rental'] );
			$this->report_rental_type( $p );
		}
		foreach ( array_merge( [ $img ], $gallery ) as $att ) {
			if ( $att && ! wp_get_post_parent_id( $att ) ) {
				wp_update_post( [ 'ID' => $att, 'post_parent' => $id ] );
			}
		}
		return (int) $id;
	}

	/** One report line for a product whose rental type became the nearest one this site has. */
	private function report_rental_type( array $p ) {
		$asked  = $p['rental'][ RentalFields::RENTAL_TYPE ] ?? '';
		$fields = RentalFields::fields();
		$here   = RentalFields::rental_type_here( $asked, $fields );
		if ( $here === $asked ) {
			return;
		}
		$label = (string) ( $fields[ RentalFields::RENTAL_TYPE ]['choices'][ $here ] ?? $here );
		$this->report->add(
			Report::SKIPPED,
			'product',
			sanitize_text_field( (string) $p['name'] ),
			/* translators: %s: a rental type, such as "Date and Time" */
			sprintf( __( 'Its rental type was set to "%s", the nearest of this site\'s rental types', 'sales-igniter-rentals-bookings-lite' ), $label )
		);
	}

	/* ------------------------------------------------------------ images */

	/**
	 * The attachment for a kit image, imported once. Refused without a licence entry.
	 *
	 * @return int attachment id, 0 when refused or failed
	 */
	public function image( $rel, $alt = '' ) {
		if ( isset( $this->images[ $rel ] ) ) {
			return $this->images[ $rel ];
		}
		$kit  = $this->kit;
		$file = $kit->file( $rel );
		if ( ! $file || ! Schema::is_safe_path( $rel, 'images/', Schema::IMAGE_EXT ) ) {
			$this->report->add( Report::ERROR, 'image', $rel, __( 'Missing from the theme', 'sales-igniter-rentals-bookings-lite' ) );
			return $this->images[ $rel ] = 0;
		}
		$licence = $kit->licence( $rel );
		if ( ! $licence ) {
			$this->report->add( Report::REFUSED, 'image', $rel, __( 'No license entry for this image in the theme, so it was not imported', 'sales-igniter-rentals-bookings-lite' ) );
			return $this->images[ $rel ] = 0;
		}
		$md5 = md5_file( $file );
		$own = Tracker::find_post( $kit->id(), $rel, 'attachment' );
		if ( $own ) {
			$same_file = get_post_meta( $own->ID, '_si_kit_source_md5', true ) === $md5;
			if ( ! $same_file && Tracker::post_unedited( $own->ID ) ) {
				$path = get_attached_file( $own->ID );
				if ( $path && Files::copy( $file, $path ) ) {
					require_once ABSPATH . 'wp-admin/includes/image.php';
					wp_update_attachment_metadata( $own->ID, wp_generate_attachment_metadata( $own->ID, $path ) );
					update_post_meta( $own->ID, '_si_kit_source_md5', $md5 );
					update_post_meta( $own->ID, '_si_kit_license', $licence );
					Tracker::tag_post( $own->ID, $kit, $rel );
					$this->report->add( Report::UPDATED, 'image', basename( $rel ) );
				}
			}
			return $this->images[ $rel ] = (int) $own->ID;
		}

		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$tmp = wp_tempnam( basename( $rel ) );
		Files::copy( $file, $tmp );
		$caption = trim( (string) ( $licence['source'] ?? '' ) );
		$id      = media_handle_sideload(
			[ 'name' => $kit->id() . '-' . basename( $rel ), 'tmp_name' => $tmp ],
			0,
			'' !== trim( $alt ) ? sanitize_text_field( $alt ) : sanitize_text_field( $kit->name() . ' ' . pathinfo( $rel, PATHINFO_FILENAME ) ),
			[ 'post_excerpt' => sanitize_text_field( $caption ) ]
		);
		if ( is_wp_error( $id ) ) {
			Files::delete( $tmp );
			$this->report->add( Report::ERROR, 'image', basename( $rel ), $id->get_error_message() );
			return $this->images[ $rel ] = 0;
		}
		update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $alt ) );
		update_post_meta( $id, '_si_kit_license', $licence );
		update_post_meta( $id, '_si_kit_source_md5', $md5 );
		Tracker::tag_post( $id, $kit, $rel );
		$this->report->add( Report::CREATED, 'image', basename( $rel ), (string) ( $licence['license'] ?? '' ) );
		return $this->images[ $rel ] = (int) $id;
	}

	/* ------------------------------------------------------------ patterns */

	/** Replace {{kit:…}} tokens in pattern markup. */
	public function render_tokens( $markup ) {
		$shop = $this->shop_name();
		return preg_replace_callback( '/\{\{kit:([a-z_]+)(?::([^}\s]+))?\}\}/', function ( $m ) use ( $shop ) {
			$arg = $m[2] ?? '';
			switch ( $m[1] ) {
				case 'shop_name':
					return esc_html( $shop );
				case 'image':
					$id = $this->image( $arg, '' );
					return $id ? esc_url( (string) wp_get_attachment_url( $id ) ) : '';
				case 'image_id':
					return (string) $this->image( $arg, '' );
				case 'category_url':
					$tid  = $this->term_id( $arg );
					$link = $tid ? get_term_link( $tid, 'product_cat' ) : '';
					return esc_url( $link && ! is_wp_error( $link ) ? $link : self::shop_url() );
				case 'shop_url':
					return esc_url( self::shop_url() );
				case 'product_id':
					$pid = $this->product_id( $arg );
					if ( ! $pid ) {
						$this->report_unresolved( $arg, 'form' );
						return self::UNRESOLVED;
					}
					return (string) $pid;
				case 'product_url':
					$pid = $this->product_id( $arg );
					if ( ! $pid ) {
						$this->report_unresolved( $arg, 'link' );
						return esc_url( self::shop_url() );
					}
					return esc_url( (string) get_permalink( $pid ) );
			}
			return '';
		}, (string) $markup );
	}

	/**
	 * The post id a kit product's tokens resolve to: the kit's own product (tracked, created
	 * or updated by this import or an earlier one), while it is published. 0 when the kit has
	 * no product for the key, or the product was skipped (the shop has one with its slug), is
	 * in the trash or not published.
	 */
	public function product_id( $key ) {
		$key = (string) $key;
		if ( isset( $this->product_ids[ $key ] ) ) {
			return $this->product_ids[ $key ];
		}
		$known = false;
		foreach ( $this->kit->products() as $p ) {
			$known = $known || (string) ( $p['key'] ?? '' ) === $key;
		}
		$own = $known ? Tracker::find_post( $this->kit->id(), $key, 'product' ) : null;
		return $this->product_ids[ $key ] = $own && 'publish' === $own->post_status ? (int) $own->ID : 0;
	}

	/** One report line per product and kind (its booking form, a link to it) that could not be resolved. */
	private function report_unresolved( $key, $kind ) {
		if ( isset( $this->unresolved[ $key . '|' . $kind ] ) ) {
			return;
		}
		$this->unresolved[ $key . '|' . $kind ] = true;
		$label = (string) $key;
		foreach ( $this->kit->products() as $p ) {
			if ( (string) ( $p['key'] ?? '' ) === (string) $key && ! empty( $p['name'] ) ) {
				$label = sanitize_text_field( (string) $p['name'] );
			}
		}
		$this->report->add(
			Report::SKIPPED,
			'page',
			$label,
			'form' === $kind
				? __( 'Its booking form was left off the theme\'s pages, because the theme\'s product is not published in your shop', 'sales-igniter-rentals-bookings-lite' )
				: __( 'Links to it on the theme\'s pages go to your shop page, because the theme\'s product is not published in your shop', 'sales-igniter-rentals-bookings-lite' )
		);
	}

	/**
	 * Pattern markup as the importing user may publish it: a user without
	 * unfiltered_html (a multisite admin, a WP-CLI run) gets it through
	 * wp_kses_post(), which keeps block comments and the markup core blocks
	 * use but drops scripts and event handlers.
	 */
	public static function markup( $html ) {
		return current_user_can( 'unfiltered_html' ) ? (string) $html : wp_kses_post( (string) $html );
	}

	public function shop_name() {
		$n = trim( sanitize_text_field( (string) ( $this->opts['shop_name'] ?? '' ) ) );
		return '' !== $n ? $n : $this->kit->shop_name();
	}

	public static function shop_url() {
		$u = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : '';
		return $u ? $u : home_url( '/' );
	}

	/**
	 * A kit's pattern markup as this site publishes it: tokens resolved, shortcodes
	 * this site does not have taken out (Markup), filtered for a user who may not
	 * post unfiltered HTML (markup()).
	 *
	 * @param string   $raw
	 * @param array|null $removed receives the tags of the shortcodes taken out
	 */
	public function publishable( $raw, &$removed = null ) {
		$html = Markup::without_shortcodes_holding( $this->render_tokens( $raw ), self::UNRESOLVED );
		$html = Markup::without_missing_shortcodes( $html, $removed );
		return self::markup( $html );
	}

	/** The kit's patterns with their tokens resolved. @return array<string,array> */
	private function rendered_patterns() {
		$out = [];
		foreach ( $this->kit->patterns() as $p ) {
			$raw = $this->kit->read( (string) $p['file'] );
			if ( null === $raw ) {
				continue;
			}
			$removed = [];
			$content = $this->publishable( $raw, $removed );
			$out[ $p['key'] ] = [
				'title'       => sanitize_text_field( Markup::describe_without( (string) ( $p['title'] ?? $p['key'] ), $removed ) ),
				'type'        => 'homepage' === ( $p['type'] ?? '' ) ? 'homepage' : 'section',
				'description' => sanitize_text_field( Markup::describe_without( (string) ( $p['description'] ?? '' ), $removed ) ),
				'content'     => $content,
			];
		}
		return $out;
	}

	private function patterns() {
		$all                     = get_option( self::PATTERNS_OPTION, [] );
		$all                     = is_array( $all ) ? $all : [];
		$rendered                = $this->rendered_patterns();
		$all[ $this->kit->id() ] = [ 'name' => $this->kit->name(), 'patterns' => $rendered ];
		update_option( self::PATTERNS_OPTION, $all, false );
		/* translators: %d: number of patterns */
		$this->report->add( Report::APPLIED, 'pattern', __( 'Block patterns', 'sales-igniter-rentals-bookings-lite' ), sprintf( _n( '%d pattern in the inserter under "Rental theme sections"', '%d patterns in the inserter under "Rental theme sections"', count( $rendered ), 'sales-igniter-rentals-bookings-lite' ), count( $rendered ) ) );
	}

	/* ------------------------------------------------------------ homepage */

	private function homepage( array &$state ) {
		$kit = $this->kit;
		$key = $kit->homepage_key();
		$pat = $kit->pattern( $key );
		$raw = $pat ? $kit->read( (string) $pat['file'] ) : null;
		if ( null === $raw ) {
			$this->report->add( Report::ERROR, 'page', __( 'Homepage', 'sales-igniter-rentals-bookings-lite' ), __( 'The homepage pattern is missing.', 'sales-igniter-rentals-bookings-lite' ) );
			return;
		}
		$content = $this->publishable( $raw );
		$title   = $this->shop_name();
		$page    = Tracker::find_post( $kit->id(), 'page:' . $key, 'page' );
		if ( $page && 'trash' !== $page->post_status ) {
			if ( ! Tracker::post_unedited( $page->ID ) ) {
				$this->report->add( Report::KEPT, 'page', $page->post_title, __( 'Edited since the import', 'sales-igniter-rentals-bookings-lite' ) );
				$page_id = (int) $page->ID;
			} else {
				$was = (string) get_post_meta( $page->ID, Tracker::HASH, true );
				wp_update_post( wp_slash( [ 'ID' => $page->ID, 'post_content' => $content ] ) );
				$this->page_layout( (int) $page->ID );
				Tracker::tag_post( $page->ID, $kit, 'page:' . $key );
				$this->report->add( $was === get_post_meta( $page->ID, Tracker::HASH, true ) ? Report::UNCHANGED : Report::UPDATED, 'page', $page->post_title );
				$page_id = (int) $page->ID;
			}
		} else {
			$page_id = wp_insert_post( wp_slash( [
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $content,
			] ), true );
			if ( is_wp_error( $page_id ) ) {
				$this->report->add( Report::ERROR, 'page', $title, $page_id->get_error_message() );
				return;
			}
			$this->page_layout( (int) $page_id );
			Tracker::tag_post( (int) $page_id, $kit, 'page:' . $key );
			$this->report->add( Report::CREATED, 'page', $title, '' );
		}

		if ( ! empty( $this->opts['front_page'] ) ) {
			if ( empty( $state['front_page'] ) ) {
				$state['front_page'] = [
					'show_on_front' => get_option( 'show_on_front' ),
					'page_on_front' => (int) get_option( 'page_on_front' ),
				];
			}
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', (int) $page_id );
			$state['front_page']['page'] = (int) $page_id;
			$this->report->add( Report::APPLIED, 'page', __( 'Front page', 'sales-igniter-rentals-bookings-lite' ), __( 'Your homepage now shows this page', 'sales-igniter-rentals-bookings-lite' ) );
		}
	}

	/**
	 * The homepage has no page title and runs full width: Astra's own page
	 * settings, or a block theme's no-title template (Runtime registers one
	 * for themes that have none).
	 */
	private function page_layout( $page_id ) {
		if ( AstraStyle::is_active() ) {
			update_post_meta( $page_id, 'site-post-title', 'disabled' );
			update_post_meta( $page_id, 'ast-site-content-layout', 'full-width-container' );
			update_post_meta( $page_id, 'site-content-style', 'unboxed' );
			update_post_meta( $page_id, 'site-sidebar-layout', 'no-sidebar' );
			update_post_meta( $page_id, 'ast-featured-img', 'disabled' );
			return;
		}
		if ( BlockStyle::is_block_theme() ) {
			update_post_meta( $page_id, '_wp_page_template', Runtime::page_template_slug() );
			return;
		}
		ThemeStyle::apply_page_layout( $page_id );
	}

	/* ------------------------------------------------------------ theme styling */

	/** Fonts are installed once per run, when a styling step needs them. */
	private function fonts() {
		if ( null === $this->font_urls ) {
			$this->font_urls = Fonts::install( $this->kit, $this->report );
		}
		return $this->font_urls;
	}

	private function astra( array &$state ) {
		$this->fonts();
		$res = AstraStyle::apply( $this->kit );
		if ( is_wp_error( $res ) ) {
			$this->report->add( Report::ERROR, 'theme', 'Astra', $res->get_error_message() );
			return;
		}
		if ( empty( $state['backup']['astra'] ) ) {
			$state['backup']['astra'] = $res['before'];
		}
		$state['applied']['astra'] = $res['applied'];
		$this->report->add( Report::APPLIED, 'theme', 'Astra', __( 'Colors, fonts (served from this site) and button radius', 'sales-igniter-rentals-bookings-lite' ) );
	}

	private function styles_register() {
		$ok = BlockStyle::register( $this->kit, $this->fonts() );
		if ( $ok ) {
			$this->report->add( Report::APPLIED, 'theme', __( 'Block theme style', 'sales-igniter-rentals-bookings-lite' ), __( 'Offered in Appearance → Editor → Styles', 'sales-igniter-rentals-bookings-lite' ) );
		} else {
			$this->report->add( Report::ERROR, 'theme', __( 'Block theme style', 'sales-igniter-rentals-bookings-lite' ), __( 'The theme\'s style.json could not be read.', 'sales-igniter-rentals-bookings-lite' ) );
		}
	}

	private function styles_apply( array &$state ) {
		$res = BlockStyle::apply( $this->kit, $this->fonts() );
		if ( is_wp_error( $res ) ) {
			$this->report->add( Report::ERROR, 'theme', __( 'Block theme style', 'sales-igniter-rentals-bookings-lite' ), $res->get_error_message() );
			return;
		}
		$theme = $res['theme'];
		if ( empty( $state['backup']['global_styles'][ $theme ] ) ) {
			$state['backup']['global_styles'][ $theme ] = [ 'post' => $res['post'], 'before' => $res['before'] ];
		}
		$state['applied']['global_styles'][ $theme ] = $res['applied'];
		$this->report->add( Report::APPLIED, 'theme', __( 'Block theme style', 'sales-igniter-rentals-bookings-lite' ), __( 'Now the site\'s global styles (Styles → Revisions can undo it)', 'sales-igniter-rentals-bookings-lite' ) );
	}

	private function theme_style( array &$state ) {
		$this->fonts();
		$res = ThemeStyle::apply( $this->kit );
		if ( is_wp_error( $res ) ) {
			$this->report->add( Report::ERROR, 'theme', ThemeStyle::adapter_label(), $res->get_error_message() );
			return;
		}
		$theme = (string) $res['theme'];
		if ( empty( $state['backup']['theme_style'][ $theme ] ) ) {
			$state['backup']['theme_style'][ $theme ] = [
				'adapter' => $res['adapter'],
				'theme'   => $theme,
				'before'  => $res['before'],
			];
		}
		$state['applied']['theme_style'][ $theme ] = $res['applied'];
		$label                                     = ThemeStyle::adapter_label( $res['adapter'] );
		$detail                                    = 'generic' === $res['adapter']
			? __( 'Scoped colors, self-hosted fonts and full-width homepage styling', 'sales-igniter-rentals-bookings-lite' )
			: __( 'Colors, self-hosted fonts and button styling', 'sales-igniter-rentals-bookings-lite' );
		$this->report->add( Report::APPLIED, 'theme', $label, $detail );
	}
}
