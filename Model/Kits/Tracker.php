<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tags on everything a kit creates, and the fingerprints that tell an item the
 * shop has edited from one it has not.
 *
 * Posts (products, pages, images), product categories and product tags carry:
 *   _si_kit          the kit id
 *   _si_kit_version  the kit version that last wrote the item
 *   _si_kit_key      the item's key inside the kit (product key, pattern key, image path, category or tag slug)
 *   _si_kit_hash     the item's fingerprint right after the importer wrote it
 *
 * "Unedited" means the fingerprint the item has now equals the stored one. The
 * fingerprint covers what a shop would edit (title, text, prices, rental
 * settings, image, categories, stock), never dates or counters.
 *
 * No init(): InitLoader skips it.
 */
class Tracker {

	const KIT     = '_si_kit';
	const VERSION = '_si_kit_version';
	const KEY     = '_si_kit_key';
	const HASH    = '_si_kit_hash';

	/* ------------------------------------------------------------ find */

	/**
	 * The post a kit created for a key, in any status but auto-draft.
	 *
	 * @return \WP_Post|null
	 */
	public static function find_post( $kit_id, $key, $post_type ) {
		$ids = get_posts( [
			'post_type'        => $post_type,
			'post_status'      => 'any' === $post_type ? 'any' : [ 'publish', 'draft', 'pending', 'private', 'future', 'trash', 'inherit' ],
			'numberposts'      => 1,
			'fields'           => 'ids',
			'meta_query'       => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the kit tags, read on the Theme Import / Export page and in WP-CLI only
				[ 'key' => self::KIT, 'value' => $kit_id ],
				[ 'key' => self::KEY, 'value' => $key ],
			],
		] );
		return $ids ? get_post( (int) $ids[0] ) : null;
	}

	/**
	 * Every post a kit created.
	 *
	 * @return int[]
	 */
	public static function posts( $kit_id, $post_type = 'any' ) {
		return array_map( 'intval', get_posts( [
			'post_type'        => $post_type,
			'post_status'      => [ 'publish', 'draft', 'pending', 'private', 'future', 'trash', 'inherit' ],
			'numberposts'      => -1,
			'fields'           => 'ids',
			'meta_query'       => [ [ 'key' => self::KIT, 'value' => $kit_id ] ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the kit tags, read on the Theme Import / Export page and in WP-CLI only
		] ) );
	}

	/** @return \WP_Term|null the product category (or, with $taxonomy, tag) a kit created for a slug */
	public static function find_term( $kit_id, $slug, $taxonomy = 'product_cat' ) {
		$terms = get_terms( [
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'number'     => 1,
			'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the kit tags, read on the Theme Import / Export page and in WP-CLI only
				[ 'key' => self::KIT, 'value' => $kit_id ],
				[ 'key' => self::KEY, 'value' => $slug ],
			],
		] );
		return is_array( $terms ) && $terms ? $terms[0] : null;
	}

	/** @return int[] term ids a kit created in a taxonomy (product categories unless told otherwise) */
	public static function terms( $kit_id, $taxonomy = 'product_cat' ) {
		$terms = get_terms( [
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'fields'     => 'ids',
			'meta_query' => [ [ 'key' => self::KIT, 'value' => $kit_id ] ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the kit tags, read on the Theme Import / Export page and in WP-CLI only
		] );
		return is_array( $terms ) ? array_map( 'intval', $terms ) : [];
	}

	/* ------------------------------------------------------------ tag */

	public static function tag_post( $post_id, Kit $kit, $key ) {
		update_post_meta( $post_id, self::KIT, $kit->id() );
		update_post_meta( $post_id, self::VERSION, $kit->version() );
		update_post_meta( $post_id, self::KEY, (string) $key );
		self::seal_post( $post_id );
	}

	/** Store the post's current fingerprint as its "unedited" state. */
	public static function seal_post( $post_id ) {
		clean_post_cache( $post_id );
		if ( function_exists( 'wc_delete_product_transients' ) && 'product' === get_post_type( $post_id ) ) {
			wc_delete_product_transients( $post_id );
		}
		update_post_meta( $post_id, self::HASH, self::fingerprint_post( $post_id ) );
	}

	public static function tag_term( $term_id, Kit $kit, $slug ) {
		update_term_meta( $term_id, self::KIT, $kit->id() );
		update_term_meta( $term_id, self::VERSION, $kit->version() );
		update_term_meta( $term_id, self::KEY, (string) $slug );
		clean_term_cache( $term_id );
		update_term_meta( $term_id, self::HASH, self::fingerprint_term( $term_id ) );
	}

	/* ------------------------------------------------------------ edited? */

	public static function post_unedited( $post_id ) {
		$stored = (string) get_post_meta( $post_id, self::HASH, true );
		return '' !== $stored && hash_equals( $stored, self::fingerprint_post( $post_id ) );
	}

	public static function term_unedited( $term_id ) {
		$stored = (string) get_term_meta( $term_id, self::HASH, true );
		return '' !== $stored && hash_equals( $stored, self::fingerprint_term( $term_id ) );
	}

	/* ------------------------------------------------------------ fingerprints */

	public static function fingerprint_post( $post_id ) {
		clean_post_cache( $post_id );
		$p = get_post( $post_id );
		if ( ! $p ) {
			return '';
		}
		if ( 'attachment' === $p->post_type ) {
			// an image is edited by its words or its file; its slug and parent move when the product
			// it belongs to is created, which is not an edit
			$file = get_attached_file( $post_id );
			return md5( (string) wp_json_encode( [
				'title'   => $p->post_title,
				'caption' => $p->post_excerpt,
				'text'    => $p->post_content,
				'alt'     => (string) get_post_meta( $post_id, '_wp_attachment_image_alt', true ),
				'file'    => $file && is_file( $file ) ? md5_file( $file ) : '',
			] ) );
		}
		$data = [
			'title'   => $p->post_title,
			'content' => $p->post_content,
			'excerpt' => $p->post_excerpt,
			'status'  => 'trash' === $p->post_status ? (string) get_post_meta( $post_id, '_wp_trash_meta_status', true ) : $p->post_status,
			'slug'    => preg_replace( '/__trashed$/', '', $p->post_name ),
			'order'   => (int) $p->menu_order,
		];
		if ( 'product' === $p->post_type && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post_id );
			if ( $product ) {
				$data['price']   = (string) $product->get_regular_price( 'edit' );
				$data['sale']    = (string) $product->get_sale_price( 'edit' );
				$data['sku']     = (string) $product->get_sku( 'edit' );
				$data['stock']   = $product->get_manage_stock( 'edit' ) ? (int) $product->get_stock_quantity( 'edit' ) : null;
				$data['image']   = self::attachment_ref( (int) $product->get_image_id( 'edit' ) );
				$data['gallery'] = array_map( [ __CLASS__, 'attachment_ref' ], array_map( 'intval', $product->get_gallery_image_ids( 'edit' ) ) );
				$data['cats']    = self::slugs( $post_id, 'product_cat' );
				$data['tags']    = self::slugs( $post_id, 'product_tag' );
				$data['rental']  = RentalFields::export( $post_id );
			}
		}
		return md5( (string) wp_json_encode( $data ) );
	}

	public static function fingerprint_term( $term_id ) {
		$t = get_term( $term_id );
		if ( ! $t || is_wp_error( $t ) ) {
			return '';
		}
		return md5( (string) wp_json_encode( [ $t->name, $t->slug, $t->description, (int) $t->parent ] ) );
	}

	/** An image by what it is (its kit key or file), not by id, so re-attaching the same image is no edit. */
	private static function attachment_ref( $id ) {
		if ( ! $id ) {
			return '';
		}
		$key = (string) get_post_meta( $id, self::KEY, true );
		return '' !== $key ? $key : (string) $id;
	}

	private static function slugs( $post_id, $tax ) {
		$s = wp_get_object_terms( $post_id, $tax, [ 'fields' => 'slugs' ] );
		$s = is_array( $s ) ? $s : [];
		sort( $s );
		return $s;
	}
}
