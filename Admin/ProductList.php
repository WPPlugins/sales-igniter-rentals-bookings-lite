<?php

namespace Sibooking\Admin;

use Sibooking\Includes\Price;
use Sibooking\Model\PriceTypes;
use Sibooking\Model\ProductRental;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Products list: make products rentable in bulk (with a small panel), stop renting them, a
 * Rental column with the switch and the headline rate, and both in Quick Edit. Everything is
 * written through Model\ProductRental, so a product set up here reads like one saved by hand.
 */
class ProductList {

	/** The bulk actions. */
	const MAKE = 'sibooking_make_rentable';
	const STOP = 'sibooking_stop_renting';

	/** The column. */
	const COLUMN = 'sibooking_rental';

	/** The query arguments that carry a bulk action's result to its notice. */
	const ARGS = [ 'sibooking_rentable', 'sibooking_not_rentable', 'sibooking_stopped' ];

	public function init() {
		add_filter( 'bulk_actions-edit-product', [ $this, 'bulkActions' ] );
		add_filter( 'handle_bulk_actions-edit-product', [ $this, 'handleBulk' ], 10, 3 );
		add_action( 'admin_notices', [ $this, 'bulkNotice' ] );
		add_filter( 'removable_query_args', [ $this, 'removableArgs' ] );
		add_action( 'restrict_manage_posts', [ $this, 'panel' ], 10, 2 );
		add_filter( 'manage_edit-product_columns', [ $this, 'columns' ], 20 );
		add_action( 'manage_product_posts_custom_column', [ $this, 'column' ], 10, 2 );
		add_action( 'woocommerce_product_quick_edit_end', [ $this, 'quickEdit' ] );
		add_action( 'woocommerce_product_quick_edit_save', [ $this, 'quickEditSave' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
	}

	/* ------------------------------------------------------------- bulk actions */

	public function bulkActions( $actions ) {
		$actions[ self::MAKE ] = __( 'Make rentable', 'sales-igniter-rentals-bookings-lite' );
		$actions[ self::STOP ] = __( 'Stop renting', 'sales-igniter-rentals-bookings-lite' );
		return $actions;
	}

	/**
	 * `handle_bulk_actions-edit-product`. A product the user may not edit is left alone; one of a
	 * type that cannot be rented is counted, and the notice says so.
	 *
	 * @param string $redirect
	 * @param string $action
	 * @param int[]  $ids
	 * @return string
	 */
	public function handleBulk( $redirect, $action, $ids ) {
		if ( self::MAKE !== $action && self::STOP !== $action ) {
			return $redirect;
		}
		check_admin_referer( 'bulk-posts' );
		if ( ! current_user_can( 'edit_products' ) ) {
			return $redirect;
		}

		$by     = isset( $_REQUEST['sib_rental_by'] ) ? sanitize_key( wp_unslash( $_REQUEST['sib_rental_by'] ) ) : '';
		$by     = in_array( $by, [ ProductRental::BY_DATETIME, ProductRental::BY_NIGHT ], true ) ? $by : ProductRental::BY_DATE;
		$copy   = isset( $_REQUEST['sib_rate_source'] ) && 'regular' === sanitize_key( wp_unslash( $_REQUEST['sib_rate_source'] ) );
		$hourly = isset( $_REQUEST['sib_rate_unit'] ) && 'hourly' === sanitize_key( wp_unslash( $_REQUEST['sib_rate_unit'] ) );

		$done    = 0;
		$skipped = 0;
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			$product = current_user_can( 'edit_post', $id ) ? wc_get_product( $id ) : false;
			if ( ! $product ) {
				continue;
			}
			if ( ! ProductRental::canRent( $product ) ) {
				$skipped++;
				continue;
			}
			if ( self::STOP === $action ) {
				ProductRental::stop( $product );
			} else {
				$price = ProductRental::regularPrice( $product );
				ProductRental::start( $product, $by, $copy && '' !== $price ? [ $hourly ? 'hourly' : 'daily' => $price ] : [] );
			}
			$done++;
		}
		$counts = self::MAKE === $action
			? [ 'sibooking_rentable' => $done, 'sibooking_not_rentable' => $skipped ]
			: [ 'sibooking_stopped' => $done, 'sibooking_not_rentable' => $skipped ];
		return add_query_arg( $counts, remove_query_arg( self::ARGS, $redirect ) );
	}

	/** What the last bulk action did. */
	public function bulkNotice() {
		if ( ! self::onList() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only counts for the notice after our own redirect
		$counts = [];
		foreach ( self::ARGS as $arg ) {
			$counts[ $arg ] = isset( $_GET[ $arg ] ) ? absint( wp_unslash( $_GET[ $arg ] ) ) : 0;
		}
		$made = isset( $_GET['sibooking_rentable'] );
		$stop = isset( $_GET['sibooking_stopped'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( $made ) {
			$text = sprintf(
				/* translators: %d: number of products */
				_n( '%d product is now rentable.', '%d products are now rentable.', $counts['sibooking_rentable'], 'sales-igniter-rentals-bookings-lite' ),
				$counts['sibooking_rentable']
			);
			self::notice( $text );
		}
		if ( $stop ) {
			$text = sprintf(
				/* translators: %d: number of products */
				_n( '%d product is no longer rented.', '%d products are no longer rented.', $counts['sibooking_stopped'], 'sales-igniter-rentals-bookings-lite' ),
				$counts['sibooking_stopped']
			);
			self::notice( $text );
		}
		if ( $counts['sibooking_not_rentable'] ) {
			$text = sprintf(
				/* translators: %d: number of products */
				_n( '%d product was left alone: only simple and variable products can be rented.', '%d products were left alone: only simple and variable products can be rented.', $counts['sibooking_not_rentable'], 'sales-igniter-rentals-bookings-lite' ),
				$counts['sibooking_not_rentable']
			);
			self::notice( $text, 'warning' );
		}
	}

	private static function notice( $text, $kind = 'success' ) {
		echo '<div class="notice notice-' . esc_attr( $kind ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	public function removableArgs( $args ) {
		return array_merge( (array) $args, self::ARGS );
	}

	/**
	 * The panel "Make rentable" opens, inside the list's form so its choices post with the bulk
	 * action. The form is a GET form that also filters the list: the fieldset stays disabled, out
	 * of those URLs, until the panel opens (Assets/admin/js/product-list.js).
	 *
	 * @param string $postType
	 * @param string $which    'top' or 'bottom'
	 */
	public function panel( $postType, $which = 'top' ) {
		if ( 'product' !== $postType || 'top' !== $which ) {
			return;
		}
		?>
		<dialog id="sib-rentable-panel" class="sib-rentable-panel" aria-labelledby="sib-rentable-title">
			<fieldset disabled>
				<h2 id="sib-rentable-title"><?php esc_html_e( 'Make products rentable', 'sales-igniter-rentals-bookings-lite' ); ?></h2>
				<p class="sib-rentable-count" aria-live="polite"></p>
				<p>
					<label for="sib-rental-by"><?php esc_html_e( 'Rent by', 'sales-igniter-rentals-bookings-lite' ); ?></label>
					<select id="sib-rental-by" name="sib_rental_by">
						<option value="<?php echo esc_attr( ProductRental::BY_DATE ); ?>"><?php esc_html_e( 'Dates', 'sales-igniter-rentals-bookings-lite' ); ?></option>
						<option value="<?php echo esc_attr( ProductRental::BY_DATETIME ); ?>"><?php esc_html_e( 'Dates and times', 'sales-igniter-rentals-bookings-lite' ); ?></option>
						<option value="<?php echo esc_attr( ProductRental::BY_NIGHT ); ?>"><?php esc_html_e( 'Nights', 'sales-igniter-rentals-bookings-lite' ); ?></option>
					</select>
				</p>
				<p>
					<label for="sib-rate-source"><?php esc_html_e( 'Rental rate', 'sales-igniter-rentals-bookings-lite' ); ?></label>
					<select id="sib-rate-source" name="sib_rate_source">
						<option value="blank"><?php esc_html_e( 'Leave as it is, I will add it later', 'sales-igniter-rentals-bookings-lite' ); ?></option>
						<option value="regular"><?php esc_html_e( "Copy each product's regular price", 'sales-igniter-rentals-bookings-lite' ); ?></option>
					</select>
				</p>
				<p class="sib-rate-unit" hidden>
					<label for="sib-rate-unit"><?php esc_html_e( 'Charge the rate', 'sales-igniter-rentals-bookings-lite' ); ?></label>
					<select id="sib-rate-unit" name="sib_rate_unit">
						<option value="daily"><?php esc_html_e( 'Per day', 'sales-igniter-rentals-bookings-lite' ); ?></option>
						<option value="hourly"><?php esc_html_e( 'Per hour', 'sales-igniter-rentals-bookings-lite' ); ?></option>
					</select>
				</p>
				<p class="description"><?php esc_html_e( "Stock comes from each product's WooCommerce stock.", 'sales-igniter-rentals-bookings-lite' ); ?></p>
				<p class="sib-rentable-actions">
					<button type="button" class="button button-primary sib-rentable-go"><?php esc_html_e( 'Make rentable', 'sales-igniter-rentals-bookings-lite' ); ?></button>
					<button type="button" class="button sib-rentable-cancel"><?php esc_html_e( 'Cancel', 'sales-igniter-rentals-bookings-lite' ); ?></button>
				</p>
			</fieldset>
		</dialog>
		<?php
	}

	/* ----------------------------------------------------------------- the column */

	/** After the Price column, or last when another plugin took it away. */
	public function columns( $columns ) {
		$out = [];
		foreach ( (array) $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'price' === $key ) {
				$out[ self::COLUMN ] = __( 'Rental', 'sales-igniter-rentals-bookings-lite' );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( 'Rental', 'sales-igniter-rentals-bookings-lite' );
		}
		return $out;
	}

	/**
	 * `manage_product_posts_custom_column`: On or Off, the headline rate, and what Quick Edit opens with.
	 *
	 * @param string $column
	 * @param int    $id
	 */
	public function column( $column, $id ) {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$product = wc_get_product( $id );
		if ( ! $product ) {
			return;
		}
		$on = sibooking_is_booking( $product );
		echo '<span class="sib-rental-state ' . ( $on ? 'is-on' : 'is-off' ) . '">' . esc_html( $on ? __( 'On', 'sales-igniter-rentals-bookings-lite' ) : __( 'Off', 'sales-igniter-rentals-bookings-lite' ) ) . '</span>';
		if ( $on && ProductRental::canRent( $product ) ) {
			$rate = (string) ( new Price() )->adminPriceHtml( $product );
			echo '<span class="sib-rental-rate">' . ( '' !== wp_strip_all_tags( $rate ) ? wp_kses_post( $rate ) : esc_html__( 'No rate yet', 'sales-igniter-rentals-bookings-lite' ) ) . '</span>';
		}
		printf(
			'<span class="sib-rental-data" hidden data-can="%d" data-on="%d" data-rates="%d" data-daily="%s" data-hourly="%s"></span>',
			ProductRental::canRent( $product ) ? 1 : 0,
			$on ? 1 : 0,
			PriceTypes::SIMPLE === PriceTypes::of( $id ) ? 1 : 0,
			esc_attr( wc_format_localized_price( (string) get_post_meta( $id, 'sibooking_daily_price', true ) ) ),
			esc_attr( wc_format_localized_price( (string) get_post_meta( $id, 'sibooking_hourly_price', true ) ) )
		);
	}

	/* ----------------------------------------------------------------- Quick Edit */

	/** `woocommerce_product_quick_edit_end`. One form serves every row: the script fills it in. */
	public function quickEdit() {
		?>
		<br class="clear" />
		<div class="inline-edit-group sib-quick-rental">
			<input type="hidden" name="sib_quick_rental" value="0" />
			<label class="alignleft sib-quick-switch">
				<input type="checkbox" name="sib_rental_on" value="1" />
				<span class="checkbox-title"><?php esc_html_e( 'Rentals on', 'sales-igniter-rentals-bookings-lite' ); ?></span>
			</label>
			<div class="sib-quick-rates">
				<label>
					<span class="title"><?php esc_html_e( 'Daily rate', 'sales-igniter-rentals-bookings-lite' ); ?></span>
					<span class="input-text-wrap"><input type="text" name="sib_daily_price" class="text wc_input_price" value="" /></span>
				</label>
				<label>
					<span class="title"><?php esc_html_e( 'Hourly rate', 'sales-igniter-rentals-bookings-lite' ); ?></span>
					<span class="input-text-wrap"><input type="text" name="sib_hourly_price" class="text wc_input_price" value="" /></span>
				</label>
			</div>
			<p class="sib-quick-rates-note" hidden><?php esc_html_e( "This product's rates are on its Pricing tab.", 'sales-igniter-rentals-bookings-lite' ); ?></p>
		</div>
		<?php
	}

	/**
	 * `woocommerce_product_quick_edit_save`. WooCommerce checked its nonce and the user's right to
	 * this product before it fired; both are checked here again because this is what reads the form.
	 *
	 * @param \WC_Product $product
	 */
	public function quickEditSave( $product ) {
		if ( ! isset( $_REQUEST['woocommerce_quick_edit_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_REQUEST['woocommerce_quick_edit_nonce'] ) ), 'woocommerce_quick_edit_nonce' ) ) {
			return;
		}
		if ( ! $product instanceof \WC_Product || ! current_user_can( 'edit_post', $product->get_id() ) || ! ProductRental::canRent( $product ) ) {
			return;
		}
		if ( empty( $_REQUEST['sib_quick_rental'] ) ) {
			return; // the row's values never reached the form: nothing here was meant
		}
		$rates = [];
		if ( PriceTypes::SIMPLE === PriceTypes::of( $product->get_id() ) ) {
			foreach ( [ 'daily', 'hourly' ] as $rate ) {
				if ( isset( $_REQUEST[ 'sib_' . $rate . '_price' ] ) ) {
					$rates[ $rate ] = sanitize_text_field( wp_unslash( $_REQUEST[ 'sib_' . $rate . '_price' ] ) );
				}
			}
		}
		if ( empty( $_REQUEST['sib_rental_on'] ) ) {
			ProductRental::rates( $product, $rates );
			ProductRental::stop( $product );
			return;
		}
		ProductRental::start( $product, null, $rates );
	}

	/* -------------------------------------------------------------------- assets */

	public function enqueue() {
		if ( ! self::onList() ) {
			return;
		}
		$version = defined( 'SIBOOKING_VERSION' ) ? SIBOOKING_VERSION : '1.0';
		wp_enqueue_style( 'sibooking-product-list', SIBOOKING_URL . 'Assets/admin/css/product-list.css', [], $version );
		wp_enqueue_script( 'sibooking-product-list', SIBOOKING_URL . 'Assets/admin/js/product-list.js', [ 'wp-i18n' ], $version, true );
		wp_set_script_translations( 'sibooking-product-list', 'sales-igniter-rentals-bookings-lite', SIBOOKING_PLUGIN_ROOT . 'Languages' );
		wp_localize_script( 'sibooking-product-list', 'sibookingProductList', [ 'action' => self::MAKE ] );
	}

	private static function onList() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && 'edit-product' === $screen->id;
	}
}
