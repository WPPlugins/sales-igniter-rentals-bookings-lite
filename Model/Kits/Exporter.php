<?php

namespace Sibooking\Model\Kits;

use Sibooking\Model\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes an industry kit from this site: the Calendar Styler settings, the
 * theme styling (Astra's palette and fonts, or a block
 * theme's global styles as a style variation), product categories and tags,
 * products with their rental settings and, when the shop confirms it may share
 * them, their images.
 *
 * A page exported as the homepage keeps its content, except that a product of the
 * export in it is named by its kit key: `[product_page id="12"]` becomes
 * `[product_page id="{{kit:product_id:<key>}}"]` and a link to the product's page
 * `{{kit:product_url:<key>}}`, so the importing shop gets its own product there.
 *
 * Images are the one thing that cannot be exported blindly: a kit may only
 * carry images the shop is allowed to give away, so product images go into a
 * kit only with a licence note (which becomes each image's `licenses` entry),
 * and otherwise the products travel without them.
 *
 * No init(): InitLoader skips it.
 */
class Exporter {

	/** Most products one export takes. */
	const MAX_PRODUCTS = 60;

	/* ------------------------------------------------------------ pieces */

	/**
	 * One product as a kit entry (image and gallery left empty: the caller
	 * decides which images may travel).
	 *
	 * @param int   $product_id
	 * @param array $opts 'location' => true keeps the product's location
	 * @return array
	 */
	public static function product_data( $product_id, array $opts = [] ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		$post    = get_post( $product_id );
		if ( ! $product || ! $post ) {
			return [];
		}
		$slugs = static function ( $tax ) use ( $product_id ) {
			$s = wp_get_object_terms( $product_id, $tax, [ 'fields' => 'slugs' ] );
			return is_array( $s ) ? array_values( $s ) : [];
		};
		$key = sanitize_key( $post->post_name ) ? sanitize_key( $post->post_name ) : 'product-' . $product_id;
		return [
			'key'           => substr( preg_replace( '/[^a-z0-9_-]/', '', $key ), 0, 64 ),
			'name'          => $product->get_name( 'edit' ),
			'slug'          => $post->post_name,
			'status'        => 'publish',
			'short'         => $product->get_short_description( 'edit' ),
			'content'       => $product->get_description( 'edit' ),
			'categories'    => $slugs( 'product_cat' ),
			'tags'          => $slugs( 'product_tag' ),
			'regular_price' => (string) $product->get_regular_price( 'edit' ),
			'sku'           => '',
			'stock'         => $product->get_manage_stock( 'edit' ) ? (int) $product->get_stock_quantity( 'edit' ) : null,
			'menu_order'    => (int) $post->menu_order,
			'image'         => '',
			'image_alt'     => '',
			'gallery'       => [],
			'rental'        => RentalFields::export( $product_id, $opts ),
		];
	}

	/** A product category as a kit entry. */
	public static function category_data( \WP_Term $term ) {
		$parent = $term->parent ? get_term( $term->parent, 'product_cat' ) : null;
		return [
			'slug'        => $term->slug,
			'name'        => $term->name,
			'description' => $term->description,
			'parent'      => $parent && ! is_wp_error( $parent ) ? $parent->slug : '',
		];
	}

	/** A product tag as a kit entry. */
	public static function tag_data( \WP_Term $term ) {
		$entry = [
			'slug' => $term->slug,
			'name' => $term->name,
		];
		if ( '' !== (string) $term->description ) {
			$entry['description'] = $term->description;
		}
		return $entry;
	}

	/** The Calendar Styler values stored now. */
	public static function presets() {
		return [
			'calendar' => Presets::current_calendar(),
		];
	}

	/* ------------------------------------------------------------ whole kit */

	/**
	 * Write a kit folder.
	 *
	 * @param array $o id, name, version, shop_name, description, industry,
	 *                 categories (slugs: every product in them goes in),
	 *                 products (extra product ids), presets (bool), theme (bool),
	 *                 images (bool), licence_note (string, required for images),
	 *                 homepage_page (page id whose content becomes the homepage pattern),
	 *                 dest (folder to write; a temp folder when empty)
	 * @return string|\WP_Error the kit folder
	 */
	public static function build( array $o ) {
		$id = sanitize_title( (string) ( $o['id'] ?? '' ) );
		if ( ! preg_match( Schema::ID_PATTERN, $id ) ) {
			return new \WP_Error( 'sibooking_kit_export', __( 'Give the theme an id of 2–40 lowercase letters, digits or hyphens.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$version = (string) ( $o['version'] ?? '1.0.0' );
		$version = preg_match( Schema::SEMVER_PATTERN, $version ) ? $version : '1.0.0';
		$name    = self::plain( $o['name'] ?? '' );
		$name    = '' !== $name ? $name : ucwords( str_replace( '-', ' ', $id ) );
		$dest    = self::empty_folder( $id, $o['dest'] ?? '' );

		$kit      = self::header( $id, $version, $name, $o );
		$licenses = [];
		if ( ! empty( $o['presets'] ) ) {
			$kit['presets'] = self::presets();
		}
		if ( ! empty( $o['theme'] ) ) {
			$kit = array_merge( $kit, self::theme_styling( $name, $dest, $licenses ) );
		}

		$note     = self::plain( $o['licence_note'] ?? '' );
		$keys     = [];
		$products = self::product_entries( self::product_ids( $o ), ! empty( $o['images'] ) ? $note : '', $dest, $licenses, $keys );
		$cats     = self::category_entries( $products );
		if ( $cats ) {
			$kit['categories'] = $cats;
		}
		$tags = self::tag_entries( $products );
		if ( $tags ) {
			$kit['tags'] = $tags;
		}
		if ( $products ) {
			$kit['products'] = $products;
		}
		$kit = array_merge( $kit, self::homepage_pattern( $o['homepage_page'] ?? 0, $name, $dest, $keys ) );

		if ( $licenses ) {
			ksort( $licenses );
			$kit['licenses'] = $licenses;
		}
		/**
		 * kit.json as it is about to be written. A plugin with settings of its own adds
		 * them here (another set of presets, say); files it adds go under $dest.
		 *
		 * @since 1.0.11
		 *
		 * @param array  $kit  decoded kit.json
		 * @param array  $o    the export options (see build())
		 * @param string $dest the kit folder being written
		 */
		$filtered = apply_filters( 'sibooking_kit_export_data', $kit, $o, $dest );
		$kit      = is_array( $filtered ) ? $filtered : $kit;
		self::write_json( $dest . '/kit.json', $kit );
		Files::put( $dest . '/LICENSES.md', self::licenses_md( $kit ) );

		$check = Kit::load( $dest );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return $dest;
	}

	/**
	 * The folder an export writes: $dest, or a new one in the kits folder. A folder inside
	 * the kits folder is emptied first; one elsewhere is written over as it is.
	 */
	private static function empty_folder( $id, $dest ) {
		$dest = ! empty( $dest ) ? untrailingslashit( $dest ) : Library::base_dir() . '/.export-' . $id . '-' . wp_generate_password( 6, false );
		if ( is_dir( $dest ) ) {
			Library::rrmdir( $dest );
		}
		wp_mkdir_p( $dest );
		return $dest;
	}

	/** An option as plain text: tags stripped, trimmed. */
	private static function plain( $value ) {
		return trim( wp_strip_all_tags( (string) $value ) );
	}

	/** kit.json's own fields, before anything the export carries. */
	private static function header( $id, $version, $name, array $o ) {
		return [
			'format'      => Schema::FORMAT,
			'schema'      => Schema::VERSION,
			'id'          => $id,
			'version'     => $version,
			'name'        => $name,
			'shop_name'   => self::plain( $o['shop_name'] ?? '' ),
			'industry'    => self::plain( $o['industry'] ?? '' ),
			'description' => self::plain( $o['description'] ?? '' ),
			'requires'    => [
				'lite'        => Schema::core_version( SIBOOKING_VERSION ),
				'wordpress'   => '6.6',
				'woocommerce' => '8.0',
			],
			'created'     => Clock::todayString( Clock::RECORD ),
			'exported_by' => 'sales-igniter-rentals-bookings-lite ' . SIBOOKING_VERSION,
		];
	}

	/**
	 * The theme styling of whichever theme the site runs: Astra's settings as astra.json
	 * (and the palette roles), a block theme's global styles as style.json (its font files
	 * get licence entries).
	 *
	 * @return array the kit.json keys to add: theme, palette
	 */
	private static function theme_styling( $name, $dest, array &$licenses ) {
		$add = [];
		if ( AstraStyle::is_active() ) {
			$astra = AstraStyle::current();
			if ( $astra ) {
				self::write_json( $dest . '/astra.json', $astra );
				$add['theme']['astra'] = 'astra.json';
				$add['palette']        = AstraStyle::palette_roles( $astra['palette'] );
			}
		}
		if ( BlockStyle::is_block_theme() ) {
			$fonts_written = [];
			$style         = BlockStyle::export_current( $dest, $fonts_written );
			if ( $style ) {
				$style['title'] = $name;
				self::write_json( $dest . '/style.json', $style );
				$add['theme']['block_style'] = 'style.json';
				foreach ( $fonts_written as $rel => $entry ) {
					$licenses[ $rel ] = $entry;
				}
			}
		}
		return $add;
	}

	/**
	 * Every product in the chosen categories (by menu order), then the ones named, each
	 * once, at most MAX_PRODUCTS.
	 *
	 * @return int[]
	 */
	private static function product_ids( array $o ) {
		$ids = [];
		foreach ( (array) ( $o['categories'] ?? [] ) as $slug ) {
			$ids = array_merge( $ids, wc_get_products( [
				'status'   => [ 'publish', 'private', 'draft' ],
				'category' => [ sanitize_title( $slug ) ],
				'limit'    => self::MAX_PRODUCTS,
				'return'   => 'ids',
				'orderby'  => 'menu_order',
				'order'    => 'ASC',
			] ) );
		}
		return array_slice( array_values( array_unique( array_map( 'intval', array_merge( $ids, (array) ( $o['products'] ?? [] ) ) ) ) ), 0, self::MAX_PRODUCTS );
	}

	/**
	 * The kit entries of these products, each with a key of its own; with a licence note,
	 * their images are copied into the kit.
	 *
	 * @param int[]  $ids
	 * @param string $note the licence note; '' leaves the images out
	 * @param array  $keys receives product id => kit key
	 * @return array[]
	 */
	private static function product_entries( array $ids, $note, $dest, array &$licenses, array &$keys = [] ) {
		$products  = [];
		$used_keys = [];
		foreach ( $ids as $pid ) {
			$entry = self::product_data( $pid );
			if ( ! $entry ) {
				continue;
			}
			while ( isset( $used_keys[ $entry['key'] ] ) ) {
				$entry['key'] .= '-2';
			}
			$used_keys[ $entry['key'] ] = true;
			$keys[ (int) $pid ]         = $entry['key'];
			if ( '' !== $note ) {
				$entry = self::with_images( $entry, wc_get_product( $pid ), $note, $dest, $licenses );
			}
			$products[] = $entry;
		}
		return $products;
	}

	/** A product entry with its main image (and alt text) and its gallery copied into images/. */
	private static function with_images( array $entry, \WC_Product $product, $note, $dest, array &$licenses ) {
		$img = self::copy_image( (int) $product->get_image_id( 'edit' ), $dest, $note, $licenses );
		if ( $img ) {
			$entry['image']     = $img;
			$entry['image_alt'] = (string) get_post_meta( (int) $product->get_image_id( 'edit' ), '_wp_attachment_image_alt', true );
		}
		foreach ( $product->get_gallery_image_ids( 'edit' ) as $gid ) {
			$g = self::copy_image( (int) $gid, $dest, $note, $licenses );
			if ( $g ) {
				$entry['gallery'][] = $g;
			}
		}
		return $entry;
	}

	/** Every category of these products, in the order first met, as kit entries. @return array[] */
	private static function category_entries( array $products ) {
		$cats = [];
		foreach ( array_unique( array_merge( [], ...array_column( $products, 'categories' ) ) ) as $slug ) {
			$t = get_term_by( 'slug', $slug, 'product_cat' );
			if ( $t ) {
				$cats[] = self::category_data( $t );
			}
		}
		return $cats;
	}

	/** Every tag of these products, in the order first met, as kit entries. @return array[] */
	private static function tag_entries( array $products ) {
		$tags = [];
		foreach ( array_unique( array_merge( [], ...array_column( $products, 'tags' ) ) ) as $slug ) {
			$t = get_term_by( 'slug', $slug, 'product_tag' );
			if ( $t && Schema::is_tag_slug( $t->slug ) ) {
				$tags[] = self::tag_data( $t );
			}
		}
		return $tags;
	}

	/**
	 * A page's content as the homepage pattern, verbatim but for the products of the export
	 * (with_product_tokens()). In the public kits folder a page is stored as plain text
	 * (SEC-09); the zip restores the name.
	 *
	 * @param int|string        $page_id
	 * @param array<int,string> $keys product id => kit key of the exported products
	 * @return array the kit.json keys to add: patterns, homepage
	 */
	private static function homepage_pattern( $page_id, $name, $dest, array $keys = [] ) {
		$page = ! empty( $page_id ) ? get_post( (int) $page_id ) : null;
		if ( ! $page || 'page' !== $page->post_type ) {
			return [];
		}
		wp_mkdir_p( $dest . '/patterns' );
		Files::put( $dest . '/' . ( Library::is_public( $dest ) ? Library::stored_name( 'patterns/home.html' ) : 'patterns/home.html' ), self::with_product_tokens( (string) $page->post_content, $keys ) );
		return [
			/* translators: %s: kit name */
			'patterns' => [ [ 'key' => 'home', 'type' => 'homepage', 'title' => sprintf( __( '%s: homepage', 'sales-igniter-rentals-bookings-lite' ), $name ), 'file' => 'patterns/home.html' ] ],
			'homepage' => 'home',
		];
	}

	/**
	 * Page content with the exported products named by their kit keys: the id of a
	 * `[product_page]` becomes `{{kit:product_id:<key>}}`, and a link to the product's page
	 * (an href holding exactly its permalink) `{{kit:product_url:<key>}}`. A product that is
	 * not in the export, and an escaped `[[product_page]]`, stay as they are.
	 *
	 * @param string            $content
	 * @param array<int,string> $keys product id => kit key
	 * @return string
	 */
	public static function with_product_tokens( $content, array $keys ) {
		$content = (string) $content;
		if ( ! $keys ) {
			return $content;
		}
		if ( false !== strpos( $content, '[product_page' ) ) {
			$content = (string) preg_replace_callback( '/' . get_shortcode_regex( [ 'product_page' ] ) . '/', static function ( $m ) use ( $keys ) {
				if ( '[' === $m[1] && ']' === $m[6] ) {
					return $m[0];
				}
				$atts = (string) preg_replace_callback( '/(\bid\s*=\s*)(["\']?)(\d+)\2/', static function ( $a ) use ( $keys ) {
					$id = (int) $a[3];
					return isset( $keys[ $id ] ) ? 'id="{{kit:product_id:' . $keys[ $id ] . '}}"' : $a[0];
				}, $m[3] );
				return '[' . $m[2] . $atts . substr( $m[0], 1 + strlen( $m[2] ) + strlen( $m[3] ) );
			}, $content );
		}
		foreach ( $keys as $id => $key ) {
			$url = (string) get_permalink( (int) $id );
			if ( '' === $url ) {
				continue;
			}
			foreach ( array_unique( [ $url, esc_url( $url ) ] ) as $u ) {
				$content = str_replace( 'href="' . $u . '"', 'href="{{kit:product_url:' . $key . '}}"', $content );
			}
		}
		return $content;
	}

	/**
	 * Zip a kit folder so its single top-level folder is the kit id.
	 *
	 * @return string|\WP_Error the zip path
	 */
	public static function zip( $dir, $zip = '' ) {
		$kit = Kit::load( $dir );
		if ( is_wp_error( $kit ) ) {
			return $kit;
		}
		if ( ! class_exists( '\ZipArchive' ) ) {
			return new \WP_Error( 'sibooking_kit_zip', __( 'This server cannot write zip files (the PHP zip extension is missing).', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$zip = $zip ? $zip : dirname( $dir ) . '/' . $kit->id() . '-' . $kit->version() . '.zip';
		Files::delete( $zip );
		$za = new \ZipArchive();
		if ( true !== $za->open( $zip, \ZipArchive::CREATE ) ) {
			return new \WP_Error( 'sibooking_kit_zip', __( 'The theme zip could not be written.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$base  = untrailingslashit( $dir );
		$files = [];
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( $f->isFile() ) {
				$files[] = substr( $f->getPathname(), strlen( $base ) + 1 );
			}
		}
		sort( $files ); // the same folder always makes the same zip listing
		foreach ( $files as $rel ) {
			// a page stored as plain text goes into the zip under its kit name (SEC-09)
			$za->addFile( $base . '/' . $rel, $kit->id() . '/' . Library::original_name( str_replace( DIRECTORY_SEPARATOR, '/', $rel ) ) );
		}
		$za->close();
		return $zip;
	}

	/* ------------------------------------------------------------ helpers */

	/** Copy an attachment's original file into images/ with a licence entry; returns its kit path. */
	private static function copy_image( $att_id, $dest, $note, array &$licenses ) {
		if ( ! $att_id ) {
			return '';
		}
		$file = get_attached_file( $att_id );
		if ( ! $file || ! is_file( $file ) ) {
			return '';
		}
		$ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, Schema::IMAGE_EXT, true ) ) {
			return '';
		}
		$name = sanitize_file_name( pathinfo( $file, PATHINFO_FILENAME ) );
		$name = preg_replace( '/[^A-Za-z0-9._-]/', '-', $name );
		$rel  = 'images/' . $name . '.' . $ext;
		if ( isset( $licenses[ $rel ] ) ) {
			return $rel;
		}
		Files::copy( $file, $dest . '/' . $rel );
		// an image that came from a kit keeps that kit's licence
		$from = get_post_meta( $att_id, '_si_kit_license', true );
		$licenses[ $rel ] = is_array( $from ) && ( ! empty( $from['license'] ) || ! empty( $from['source'] ) ) ? $from : [
			'type'    => 'shop',
			'source'  => get_bloginfo( 'name' ),
			'license' => $note,
		];
		return $rel;
	}

	public static function write_json( $file, array $data ) {
		Files::put( $file, wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
	}

	/** LICENSES.md for an exported kit, from its licence entries. */
	public static function licenses_md( array $kit ) {
		$out  = '# ' . $kit['name'] . ": licences\n\n";
		$lic  = (array) ( $kit['licenses'] ?? [] );
		if ( ! $lic ) {
			return $out . "This kit contains no images or font files.\n";
		}
		$out .= "| File | Source | Licence |\n|---|---|---|\n";
		foreach ( $lic as $file => $e ) {
			$out .= '| `' . $file . '` | ' . str_replace( '|', '/', (string) ( $e['source'] ?? '' ) ) . ' | ' . str_replace( '|', '/', (string) ( $e['license'] ?? '' ) ) . " |\n";
		}
		return $out;
	}
}
