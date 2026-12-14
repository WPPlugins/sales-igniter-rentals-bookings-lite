<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Remove kit content": deletes what a kit created **only where the shop has
 * not edited it**, and puts back the settings it replaced when they still hold
 * the kit's values. Everything else stays and is reported.
 *
 * Also kept whatever its state: a product with orders or bookings, an image
 * something outside the kit uses, and a category or tag that still has products.
 *
 * No init(): InitLoader skips it.
 */
class Remover {

	/** @var string */
	private $kit_id;

	/** @var Report */
	private $report;

	public function __construct( $kit_id ) {
		$this->kit_id = (string) $kit_id;
		$this->report = new Report();
	}

	/** @return Report */
	public function run() {
		$id    = $this->kit_id;
		$state = Library::state( $id );

		$this->front_page( $state );
		$this->pages();
		$this->products();
		$this->images();
		$this->categories();
		$this->tags();

		// settings the kit replaced
		if ( ! empty( $state['applied']['presets'] ) ) {
			$r = Presets::restore( (array) $state['applied']['presets'], (array) ( $state['backup']['presets'] ?? [] ) );
			if ( $r['restored'] ) {
				/* translators: %d: number of settings */
				$this->report->add( Report::RESTORED, 'presets', __( 'Calendar Styler', 'sales-igniter-rentals-bookings-lite' ), sprintf( _n( '%d setting put back', '%d settings put back', count( $r['restored'] ), 'sales-igniter-rentals-bookings-lite' ), count( $r['restored'] ) ) );
			}
			if ( $r['kept'] ) {
				/* translators: %d: number of settings */
				$this->report->add( Report::KEPT, 'presets', __( 'Calendar Styler', 'sales-igniter-rentals-bookings-lite' ), sprintf( _n( '%d setting you changed since was kept', '%d settings you changed since were kept', count( $r['kept'] ), 'sales-igniter-rentals-bookings-lite' ), count( $r['kept'] ) ) );
			}
		}
		if ( ! empty( $state['backup']['astra'] ) ) {
			$r = AstraStyle::restore( (array) $state['backup']['astra'], (string) ( $state['applied']['astra'] ?? '' ) );
			if ( true === $r ) {
				$this->report->add( Report::RESTORED, 'theme', 'Astra', __( 'Colors and fonts put back', 'sales-igniter-rentals-bookings-lite' ) );
			} elseif ( false === $r ) {
				$this->report->add( Report::KEPT, 'theme', 'Astra', __( 'Changed since the import, so left as it is', 'sales-igniter-rentals-bookings-lite' ) );
			}
		}
		foreach ( (array) ( $state['backup']['global_styles'] ?? [] ) as $theme => $backup ) {
			$r = BlockStyle::restore( [
				'post'    => $backup['post'] ?? 0,
				'before'  => $backup['before'] ?? '',
				'applied' => $state['applied']['global_styles'][ $theme ] ?? '',
			] );
			if ( true === $r ) {
				$this->report->add( Report::RESTORED, 'theme', __( 'Block theme style', 'sales-igniter-rentals-bookings-lite' ), $theme );
			} elseif ( false === $r ) {
				/* translators: %s: theme slug */
				$this->report->add( Report::KEPT, 'theme', __( 'Block theme style', 'sales-igniter-rentals-bookings-lite' ), sprintf( __( '%s: changed since the import, so left as it is', 'sales-igniter-rentals-bookings-lite' ), $theme ) );
			}
		}
		foreach ( (array) ( $state['backup']['theme_style'] ?? [] ) as $theme => $backup ) {
			$adapter = (string) ( $backup['adapter'] ?? 'generic' );
			$r       = ThemeStyle::restore( [
				'adapter' => $adapter,
				'theme'   => (string) ( $backup['theme'] ?? $theme ),
				'before'  => (array) ( $backup['before'] ?? [] ),
				'applied' => (string) ( $state['applied']['theme_style'][ $theme ] ?? '' ),
			] );
			$label = ThemeStyle::adapter_label( $adapter );
			if ( true === $r ) {
				$this->report->add( Report::RESTORED, 'theme', $label, __( 'Colors and fonts put back', 'sales-igniter-rentals-bookings-lite' ) );
			} elseif ( false === $r ) {
				$this->report->add( Report::KEPT, 'theme', $label, __( 'Changed since the import, so left as it is', 'sales-igniter-rentals-bookings-lite' ) );
			}
		}

		/**
		 * A kit's content is being removed: a plugin that applied a part of the kit
		 * (see `sibooking_kit_import_state`) puts back what it kept in the state and
		 * adds its lines to the report.
		 *
		 * @since 1.0.11
		 *
		 * @param string $id     kit id
		 * @param array  $state  the kit's import state
		 * @param Report $report what the removal did, line by line
		 */
		do_action( 'sibooking_kit_remove', $id, $state, $this->report );

		// what the kit registered
		BlockStyle::unregister( $id );
		ThemeStyle::unregister( $id );
		Fonts::uninstall( $id );
		$patterns = get_option( Importer::PATTERNS_OPTION, [] );
		if ( is_array( $patterns ) && isset( $patterns[ $id ] ) ) {
			unset( $patterns[ $id ] );
			update_option( Importer::PATTERNS_OPTION, $patterns, false );
			$this->report->add( Report::REMOVED, 'pattern', __( 'Block patterns', 'sales-igniter-rentals-bookings-lite' ) );
		}

		// forget the import only when nothing of it is left
		if ( ! Tracker::posts( $id ) && ! Tracker::terms( $id ) && ! Tracker::terms( $id, 'product_tag' ) ) {
			Library::forget( $id );
		} else {
			$state['applied'] = [];
			$state['backup']  = [];
			$state['steps']   = [];
			Library::save_state( $id, $state );
		}
		return $this->report;
	}

	private function front_page( array $state ) {
		$fp = (array) ( $state['front_page'] ?? [] );
		if ( empty( $fp['page'] ) ) {
			return;
		}
		if ( (int) get_option( 'page_on_front' ) === (int) $fp['page'] && 'page' === get_option( 'show_on_front' ) ) {
			update_option( 'show_on_front', (string) ( $fp['show_on_front'] ?? 'posts' ) );
			update_option( 'page_on_front', (int) ( $fp['page_on_front'] ?? 0 ) );
			$this->report->add( Report::RESTORED, 'page', __( 'Front page', 'sales-igniter-rentals-bookings-lite' ), __( 'Your previous homepage setting is back', 'sales-igniter-rentals-bookings-lite' ) );
		}
	}

	private function pages() {
		foreach ( Tracker::posts( $this->kit_id, 'page' ) as $pid ) {
			$title = get_the_title( $pid );
			if ( (int) get_option( 'page_on_front' ) === $pid && 'page' === get_option( 'show_on_front' ) ) {
				$this->report->add( Report::KEPT, 'page', $title, __( 'It is your front page', 'sales-igniter-rentals-bookings-lite' ) );
				continue;
			}
			if ( ! Tracker::post_unedited( $pid ) ) {
				$this->report->add( Report::KEPT, 'page', $title, __( 'Edited since the import', 'sales-igniter-rentals-bookings-lite' ) );
				continue;
			}
			wp_delete_post( $pid, true );
			$this->report->add( Report::REMOVED, 'page', $title );
		}
	}

	private function products() {
		foreach ( Tracker::posts( $this->kit_id, 'product' ) as $pid ) {
			$title = get_the_title( $pid );
			if ( self::has_bookings( $pid ) ) {
				$this->report->add( Report::KEPT, 'product', $title, __( 'It has orders or bookings', 'sales-igniter-rentals-bookings-lite' ) );
				continue;
			}
			if ( ! Tracker::post_unedited( $pid ) ) {
				$this->report->add( Report::KEPT, 'product', $title, __( 'Edited since the import', 'sales-igniter-rentals-bookings-lite' ) );
				continue;
			}
			$product = wc_get_product( $pid );
			if ( $product ) {
				$product->delete( true );
			} else {
				wp_delete_post( $pid, true );
			}
			$this->report->add( Report::REMOVED, 'product', $title );
		}
	}

	private function images() {
		global $wpdb;
		foreach ( Tracker::posts( $this->kit_id, 'attachment' ) as $aid ) {
			$title = basename( (string) get_attached_file( $aid ) );
			if ( ! Tracker::post_unedited( $aid ) ) {
				$this->report->add( Report::KEPT, 'image', $title, __( 'Edited since the import', 'sales-igniter-rentals-bookings-lite' ) );
				continue;
			}
			// used as a featured image or in a gallery by something that stays
			$thumb = (int) \Sibooking\Model\DbRead::checked( 'Kits\Remover::images #1', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE meta_key = '_thumbnail_id' AND meta_value = %s", $wpdb->postmeta, (string) $aid ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off prepared count while removing kit content (admin, WP-CLI)
			$gal   = (int) \Sibooking\Model\DbRead::checked( 'Kits\Remover::images #2', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE meta_key = '_product_image_gallery' AND FIND_IN_SET( %s, meta_value )", $wpdb->postmeta, (string) $aid ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off prepared count while removing kit content (admin, WP-CLI)
			$url   = (string) wp_get_attachment_url( $aid );
			$used  = $url ? (int) \Sibooking\Model\DbRead::checked( 'Kits\Remover::images #3', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_status NOT IN ('trash','auto-draft','inherit') AND post_content LIKE %s", $wpdb->posts, '%' . $wpdb->esc_like( wp_basename( $url ) ) . '%' ) ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off prepared count while removing kit content (admin, WP-CLI)
			if ( $thumb || $gal || $used ) {
				$this->report->add( Report::KEPT, 'image', $title, __( 'Still used on your site', 'sales-igniter-rentals-bookings-lite' ) );
				continue;
			}
			wp_delete_attachment( $aid, true );
			$this->report->add( Report::REMOVED, 'image', $title );
		}
	}

	/**
	 * The kit's categories, deepest first. Whether each is unedited is decided before any is
	 * deleted: deleting a parent moves its children up a level, which would otherwise read as
	 * an edit of every subcategory. A category stays while a category under it stays.
	 */
	private function categories() {
		$terms = [];
		foreach ( Tracker::terms( $this->kit_id ) as $tid ) {
			$term = get_term( $tid, 'product_cat' );
			if ( ! $term || is_wp_error( $term ) ) {
				continue;
			}
			$terms[ $tid ] = [
				'term'     => $term,
				'unedited' => Tracker::term_unedited( $tid ),
				'depth'    => count( get_ancestors( $tid, 'product_cat', 'taxonomy' ) ),
			];
		}
		uasort( $terms, static function ( $a, $b ) {
			return $b['depth'] <=> $a['depth'];
		} );
		foreach ( $terms as $tid => $t ) {
			$term = $t['term'];
			if ( ! $t['unedited'] ) {
				$this->report->add( Report::KEPT, 'category', $term->name, __( 'Edited since the import', 'sales-igniter-rentals-bookings-lite' ) );
				continue;
			}
			$left = get_posts( [
				'post_type'   => 'product',
				'post_status' => 'any',
				'numberposts' => 1,
				'fields'      => 'ids',
				'tax_query'   => [ [ 'taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => $tid, 'include_children' => false ] ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one category, while removing kit content
			] );
			if ( $left ) {
				$this->report->add( Report::KEPT, 'category', $term->name, __( 'It still has products', 'sales-igniter-rentals-bookings-lite' ) );
				continue;
			}
			$children = get_term_children( $tid, 'product_cat' );
			if ( is_array( $children ) && $children ) {
				$this->report->add( Report::KEPT, 'category', $term->name, __( 'Categories you keep are filed under it', 'sales-igniter-rentals-bookings-lite' ) );
				continue;
			}
			wp_delete_term( $tid, 'product_cat' );
			$this->report->add( Report::REMOVED, 'category', $term->name );
		}
	}

	/** The kit's product tags: each goes when unedited and no product (in any status, trashed included) has it. */
	private function tags() {
		foreach ( Tracker::terms( $this->kit_id, 'product_tag' ) as $tid ) {
			$term = get_term( $tid, 'product_tag' );
			if ( ! $term || is_wp_error( $term ) ) {
				continue;
			}
			if ( ! Tracker::term_unedited( $tid ) ) {
				$this->report->add( Report::KEPT, 'tag', $term->name, __( 'Edited since the import', 'sales-igniter-rentals-bookings-lite' ) );
				continue;
			}
			// the term's own relationships: any product in any status, a trashed one too (the kit's own
			// products are deleted for good above, so theirs are gone)
			$left = get_objects_in_term( $tid, 'product_tag' );
			if ( is_wp_error( $left ) || $left ) {
				$this->report->add( Report::KEPT, 'tag', $term->name, __( 'It still has products', 'sales-igniter-rentals-bookings-lite' ) );
				continue;
			}
			wp_delete_term( $tid, 'product_tag' );
			$this->report->add( Report::REMOVED, 'tag', $term->name );
		}
	}

	/** Orders or rental bookings reference the product. */
	public static function has_bookings( $product_id ) {
		global $wpdb;
		// this plugin's bookings table always has product_id (ActivateDeactivate::schema_sql())
		$table = $wpdb->prefix . 'sibooking_bookings';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off prepared check while removing kit content (admin, WP-CLI)
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table
			&& (int) \Sibooking\Model\DbRead::checked( 'Kits\Remover::has_bookings #1', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE product_id = %d', $table, $product_id ) ) ) > 0 ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off prepared count while removing kit content (admin, WP-CLI)
			return true;
		}
		$lookup = $wpdb->prefix . 'wc_order_product_lookup';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $lookup ) ) === $lookup ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above
			return (int) \Sibooking\Model\DbRead::checked( 'Kits\Remover::has_bookings #2', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE product_id = %d', $lookup, $product_id ) ) ) > 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off prepared count while removing kit content (admin, WP-CLI)
		}
		return false;
	}
}
