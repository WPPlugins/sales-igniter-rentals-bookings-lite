<?php

namespace Sibooking\Admin;

use Sibooking\Includes\Price;
use Sibooking\Includes\RentBuy;
use Sibooking\Model\Config;

/**
 * The product edit screen's "Rentals & Bookings" box as the place to start (W-35).
 *
 * A rental's settings sit in several places: this box's tabs, WooCommerce's Product data
 * tabs (its Regular price, and the tabs other plugins add) and other boxes. This class:
 *
 *  - puts a row of summary chips at the top of the box, one per setting that matters
 *    (rentals on or off, the rental price, whether it is also sold, and what an add-on adds
 *    through `sibooking_product_summary`); each chip opens the tab that holds its setting;
 *  - shows the box first in the main column: before the other boxes registered at the same
 *    priority, and, for someone who once arranged the boxes, before the boxes added since
 *    (WordPress would otherwise show those above everything the user arranged);
 *  - says under WooCommerce's Regular price what it means for a rental (the price to buy it
 *    outright; the rental prices are in this box).
 *
 * The chips follow the form as it is edited, before it is saved (W42): the screen sends the
 * form to `wp_ajax_sibooking_product_summary`, which works the chips out from the posted
 * values laid over the stored ones for that one request (previewHtml()) and writes nothing.
 */
class ProductBox {

	/** The "Rentals & Bookings" field group, and the id of its box. */
	const GROUP = 'group_61d28753aedd5';
	const BOX   = 'acf-' . self::GROUP;

	/** The box's General and Pricing tabs. */
	const TAB_GENERAL = 'field_61d287f90381a';
	const TAB_PRICING = 'field_61d2888df0c1e';

	/** The summary's own (unsaved) field. */
	const SUMMARY_KEY = 'field_sib_product_summary';

	/** The ajax action (and nonce action) that redraws the chips from the unsaved form (W42). */
	const AJAX = 'sibooking_product_summary';

	public function init() {
		add_filter( 'acf/pre_render_fields', [ $this, 'prependSummary' ], 10, 2 );
		add_filter( 'get_user_option_meta-box-order_product', [ $this, 'savedOrder' ] );
		add_action( 'woocommerce_product_options_pricing', [ $this, 'regularPriceNote' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_action( 'wp_ajax_' . self::AJAX, [ $this, 'ajaxSummary' ] );
	}

	/**
	 * `wp_ajax_sibooking_product_summary`: the chips for the product form as it stands, sent by
	 * product-box.js after each change (W42: "Rentals Off" stayed until the product was saved,
	 * and so did every other chip). Nothing is saved.
	 */
	public function ajaxSummary() {
		check_ajax_referer( self::AJAX, 'nonce' );
		$id = isset( $_POST['post_ID'] ) ? absint( wp_unslash( $_POST['post_ID'] ) ) : 0;
		if ( ! $id || 'product' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( null, 403 );
		}
		// the custom fields, as the form posts them (acf[field_key] => value, nested for
		// repeaters and groups); ACF puts each through its own field type's update filters
		// while they are captured, and none of it is stored
		$acf = isset( $_POST['acf'] ) && is_array( $_POST['acf'] ) ? map_deep( wp_unslash( $_POST['acf'] ), 'sanitize_textarea_field' ) : [];
		// the other product fields that are stored as product meta under their own names
		// (WooCommerce's prices, the Product data tabs that add-ons add)
		$meta = [];
		foreach ( array_keys( $_POST ) as $name ) {
			if ( ! is_string( $name ) || ! preg_match( '/^_[A-Za-z0-9][A-Za-z0-9_\-]*$/', $name ) || 0 === strpos( $name, '_wp' ) || 0 === strpos( $name, '_ajax' ) ) {
				continue;
			}
			// isset() first, so a reviewer's PHPCS (ValidatedSanitizedInput) sees each value validated
			if ( ! isset( $_POST[ $name ] ) || ! is_scalar( $_POST[ $name ] ) ) {
				continue;
			}
			$meta[ $name ] = sanitize_text_field( wp_unslash( $_POST[ $name ] ) );
		}
		$type = isset( $_POST['product-type'] ) ? sanitize_title( wp_unslash( $_POST['product-type'] ) ) : '';
		wp_send_json_success( [ 'html' => self::previewHtml( $id, $acf, $meta, $type ) ] );
	}

	/**
	 * The chips of a product as its edit form now stands: the posted custom fields and product
	 * meta laid over the stored ones for this one call, through ACF's own capture of a form
	 * (it simulates the save and keeps what would be written) and a `get_post_metadata`
	 * filter; WooCommerce's prices and an add-on's product meta go on the product object in
	 * memory. Nothing is written, and the overlay is gone when this returns.
	 *
	 * @param int    $id   the product
	 * @param array  $acf  the posted acf[] fields (field key => value)
	 * @param array  $meta posted product meta by name (`_regular_price`, an add-on's own product fields ...)
	 * @param string $type the posted product type ('' to keep the product's)
	 * @return string the summary's HTML ('' when it has no chips)
	 */
	public static function previewHtml( $id, array $acf, array $meta = [], $type = '' ) {
		$id      = (int) $id;
		$product = wc_get_product( $id );
		if ( ! $product ) {
			return '';
		}
		if ( '' !== $type && $type !== $product->get_type() && class_exists( 'WC_Product_Factory' ) ) {
			$class = \WC_Product_Factory::get_classname_from_product_type( $type );
			if ( $class && class_exists( $class ) && is_subclass_of( $class, 'WC_Product' ) ) {
				$product = new $class( $id );
			}
		}
		$overlay = [];
		if ( $acf && function_exists( 'acf_get_instance' ) && class_exists( 'ACF_Local_Meta' ) ) {
			// what saving would write, by meta name (a repeater's row count, its rows' sub-field
			// values, each field's reference); the capture is dropped at once so reads go on to
			// reach the stored values for whatever was not posted
			$local   = acf_get_instance( 'ACF_Local_Meta' );
			$overlay = (array) $local->capture( $acf, $id );
			acf_reset_meta( $id );
		}
		foreach ( $meta as $key => $value ) {
			$overlay[ $key ] = $value;
		}
		// WooCommerce keeps its own fields as properties: set them, never as meta
		$internal = [];
		$store    = $product->get_data_store();
		if ( $store && is_callable( [ $store, 'get_internal_meta_keys' ] ) ) {
			$internal = (array) $store->get_internal_meta_keys();
		}
		if ( array_key_exists( '_regular_price', $meta ) ) {
			$product->set_regular_price( wc_format_decimal( $meta['_regular_price'] ) );
		}
		if ( array_key_exists( '_sale_price', $meta ) ) {
			$product->set_sale_price( wc_format_decimal( $meta['_sale_price'] ) );
		}
		if ( array_key_exists( '_regular_price', $meta ) || array_key_exists( '_sale_price', $meta ) ) {
			// the active price, as WooCommerce works it out when the product is saved
			$product->set_price( $product->is_on_sale( 'edit' ) ? $product->get_sale_price( 'edit' ) : $product->get_regular_price( 'edit' ) );
		}
		foreach ( $meta as $key => $value ) {
			if ( ! in_array( $key, $internal, true ) ) {
				$product->update_meta_data( $key, $value );
			}
		}
		$filter = static function ( $value, $objectId, $metaKey ) use ( $id, $overlay ) {
			if ( (int) $objectId !== $id || ! is_string( $metaKey ) || '' === $metaKey || ! array_key_exists( $metaKey, $overlay ) ) {
				return $value;
			}
			return [ $overlay[ $metaKey ] ];
		};
		add_filter( 'get_post_metadata', $filter, 1, 3 );
		self::forgetReadValues();
		try {
			return self::summaryHtml( $product );
		} finally {
			remove_filter( 'get_post_metadata', $filter, 1 );
			self::forgetReadValues();
		}
	}

	/** ACF and Config keep what they read for the request: forget it, around a preview. */
	private static function forgetReadValues() {
		if ( function_exists( 'acf_get_store' ) && acf_get_store( 'values' ) ) {
			acf_get_store( 'values' )->reset();
		}
		Config::reset();
	}

	/** The product edit screen (a new product included). */
	private static function onProductScreen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && 'product' === $screen->id && 'product' === $screen->post_type;
	}

	/**
	 * The chips for $product: id => [label, value (HTML), state on|off|warn, box, tab, panel].
	 *
	 * `box` is the id of the box holding the setting, `tab` the key of an ACF tab inside it,
	 * `panel` the id of a WooCommerce Product data panel.
	 *
	 * @param \WC_Product $product
	 * @return array<string, array>
	 */
	public static function chips( \WC_Product $product ) {
		$id      = (int) $product->get_id();
		$booking = sibooking_is_booking( $id );
		$chips   = [];

		$type = (string) Config::field( 'sibooking_rental_type', $id );
		$chips['rentals'] = [
			'label' => __( 'Rentals', 'sales-igniter-rentals-bookings-lite' ),
			'value' => ! $booking
				? __( 'Off', 'sales-igniter-rentals-bookings-lite' )
				: ( 'datetime' === $type
					? __( 'On, by date and time', 'sales-igniter-rentals-bookings-lite' )
					: __( 'On, by date', 'sales-igniter-rentals-bookings-lite' ) ),
			'state' => $booking ? 'on' : 'off',
			'box'   => self::BOX,
			'tab'   => self::TAB_GENERAL,
		];

		if ( $booking ) {
			// what the product list's Price column shows: "$40.00 / day", "From $35.00 / day (4 rates)"
			$price = $product->is_type( [ 'simple', 'variable' ] ) ? (string) ( new Price() )->adminPriceHtml( $product ) : '';
			$chips['price'] = [
				'label' => __( 'Rental price', 'sales-igniter-rentals-bookings-lite' ),
				'value' => '' !== wp_strip_all_tags( $price ) ? $price : __( 'Not set', 'sales-igniter-rentals-bookings-lite' ),
				'state' => '' !== wp_strip_all_tags( $price ) ? 'on' : 'warn',
				'box'   => self::BOX,
				'tab'   => self::TAB_PRICING,
			];

			$chips['sale'] = self::saleChip( $product );
		}

		/**
		 * The summary chips at the top of a product's "Rentals & Bookings" box, one per setting
		 * that matters, each opening the tab that holds it. Add one per setting your plugin keeps
		 * elsewhere on the product screen.
		 *
		 * Each chip: `label`, `value` (HTML: a price is fine), `state` (`on`, `off` or `warn`),
		 * and where its setting is: `box` (the id of a box on the screen) with an optional `tab`
		 * (the key of an ACF tab in that box), or `panel` (the id of a WooCommerce Product data
		 * panel, such as `general_product_data`).
		 *
		 * @since 1.0.16
		 *
		 * @param array<string, array> $chips   id => chip
		 * @param \WC_Product          $product the product being edited
		 */
		$chips = apply_filters( 'sibooking_product_summary', $chips, $product );
		return is_array( $chips ) ? array_filter( $chips, 'is_array' ) : [];
	}

	/** "Also for sale": no (rent only), yes at its price, or yes with no price to sell at. */
	private static function saleChip( \WC_Product $product ) {
		$chip = [
			'label' => __( 'Also for sale', 'sales-igniter-rentals-bookings-lite' ),
			'box'   => self::BOX,
			'tab'   => self::TAB_GENERAL,
		];
		if ( ! Config::field( 'sibooking_allow_purchase', $product->get_id() ) ) {
			return $chip + [ 'value' => __( 'No, rent only', 'sales-igniter-rentals-bookings-lite' ), 'state' => 'off' ];
		}
		$chip = [ 'panel' => 'general_product_data' ] + $chip;
		unset( $chip['box'], $chip['tab'] );
		if ( ! RentBuy::sellable( $product ) ) {
			return $chip + [ 'value' => __( 'Yes, but no price set', 'sales-igniter-rentals-bookings-lite' ), 'state' => 'warn' ];
		}
		$price = $product->is_type( 'variable' ) ? null : RentBuy::buyPrice( $product );
		return $chip + [
			'value' => null !== $price
				/* translators: %s: the price the product is sold at */
				? sprintf( __( 'Yes, %s', 'sales-igniter-rentals-bookings-lite' ), wc_price( $price ) )
				: __( 'Yes', 'sales-igniter-rentals-bookings-lite' ),
			'state' => 'on',
		];
	}

	/** The chips as links. */
	public static function summaryHtml( \WC_Product $product ) {
		$html = '';
		foreach ( self::chips( $product ) as $id => $chip ) {
			$state = in_array( $chip['state'] ?? 'on', [ 'on', 'off', 'warn' ], true ) ? $chip['state'] : 'on';
			$attrs = '';
			$href  = '#';
			if ( ! empty( $chip['panel'] ) ) {
				$attrs .= ' data-sib-panel="' . esc_attr( $chip['panel'] ) . '"';
				$href   = '#woocommerce-product-data';
			} elseif ( ! empty( $chip['box'] ) ) {
				$attrs .= ' data-sib-box="' . esc_attr( $chip['box'] ) . '"';
				$href   = '#' . $chip['box'];
				if ( ! empty( $chip['tab'] ) ) {
					$attrs .= ' data-sib-tab="' . esc_attr( $chip['tab'] ) . '"';
				}
			}
			$html .= '<a class="sib-sum-chip is-' . esc_attr( $state ) . '" href="' . esc_attr( $href ) . '" data-sib-chip="' . esc_attr( (string) $id ) . '"' . $attrs . '>'
				. '<span class="sib-sum-label">' . esc_html( (string) ( $chip['label'] ?? '' ) ) . '</span> '
				. '<span class="sib-sum-value">' . wp_kses_post( (string) ( $chip['value'] ?? '' ) ) . '</span>'
				. '</a>';
		}
		if ( '' === $html ) {
			return '';
		}
		return '<div class="sib-product-summary" role="navigation" aria-label="' . esc_attr__( 'This product at a glance', 'sales-igniter-rentals-bookings-lite' ) . '">' . $html . '</div>';
	}

	/**
	 * acf/pre_render_fields: the summary goes in front of the box's first tab, so it shows
	 * whichever tab is open.
	 *
	 * @param array $fields
	 * @param mixed $postId
	 * @return array
	 */
	public function prependSummary( $fields, $postId = 0 ) {
		if ( ! is_array( $fields ) || ! $fields || ! is_admin() || ! self::onProductScreen() ) {
			return $fields;
		}
		$first = reset( $fields );
		if ( ! is_array( $first ) || ( $first['parent'] ?? '' ) !== self::GROUP ) {
			return $fields;
		}
		$product = is_numeric( $postId ) ? wc_get_product( (int) $postId ) : null;
		$html    = $product ? self::summaryHtml( $product ) : '';
		if ( '' === $html ) {
			return $fields;
		}
		$summary = [
			'key'               => self::SUMMARY_KEY,
			'label'             => '',
			'name'              => '',
			'type'              => 'message',
			'message'           => $html,
			'esc_html'          => 0,
			'new_lines'         => '',
			'instructions'      => '',
			'required'          => 0,
			'conditional_logic' => 0,
			'parent'            => self::GROUP,
			'wrapper'           => [ 'width' => '', 'class' => 'sib-product-summary-field', 'id' => '' ],
		];
		if ( function_exists( 'acf_get_valid_field' ) ) {
			$summary = acf_get_valid_field( $summary );
		}
		array_unshift( $fields, $summary );
		return $fields;
	}

	/**
	 * The box order WordPress reads for the product screen (`get_user_option_meta-box-order_product`):
	 *
	 *  - nothing arranged in the main column: this box, then the other boxes of its priority as
	 *    they were registered (WordPress lays out a saved order before anything else, so this puts
	 *    the box first without touching the registered boxes);
	 *  - an order saved before newer boxes existed: those come right after this box, not above
	 *    everything (WordPress shows an unsaved box of high priority before the arranged ones);
	 *  - this box moved out of the main column by the user: left as it is.
	 *
	 * Only what WordPress reads changes; the saved order itself is never written.
	 *
	 * @param mixed $order context => comma-separated box ids
	 * @return mixed
	 */
	public function savedOrder( $order ) {
		global $wp_meta_boxes;
		$high = $wp_meta_boxes['product']['normal']['high'] ?? null;
		if ( ! is_array( $high ) || empty( $high[ self::BOX ] ) ) {
			return $order;
		}
		$saved  = is_array( $order ) ? $order : [];
		$normal = array_values( array_filter( explode( ',', (string) ( $saved['normal'] ?? '' ) ) ) );
		$placed = [];
		foreach ( $saved as $ids ) {
			$placed = array_merge( $placed, array_filter( explode( ',', (string) $ids ) ) );
		}
		if ( in_array( self::BOX, $placed, true ) && ! in_array( self::BOX, $normal, true ) ) {
			return $order; // the user put it in another column
		}
		if ( ! in_array( self::BOX, $normal, true ) ) {
			array_unshift( $normal, self::BOX );
			$placed[] = self::BOX;
		}
		$missing = [];
		foreach ( $high as $id => $box ) {
			if ( $box && ! in_array( (string) $id, $placed, true ) ) {
				$missing[] = (string) $id;
			}
		}
		array_splice( $normal, (int) array_search( self::BOX, $normal, true ) + 1, 0, $missing );
		$saved['normal'] = implode( ',', $normal );
		return $saved;
	}

	/** Under WooCommerce's Regular price: what it is for on a rental. */
	public function regularPriceNote() {
		global $post;
		$booking = $post instanceof \WP_Post && sibooking_is_booking( (int) $post->ID );
		?>
		<p class="form-field sib-regular-price-note"<?php echo $booking ? '' : ' hidden'; ?>>
			<span class="description"><?php esc_html_e( 'On a rental this is the price to buy it outright, used only while "Also for sale" is on (Rentals & Bookings › General). Rental prices are set in Rentals & Bookings › Pricing.', 'sales-igniter-rentals-bookings-lite' ); ?></span>
		</p>
		<?php
	}

	public function enqueue() {
		if ( ! self::onProductScreen() ) {
			return;
		}
		$version = defined( 'SIBOOKING_VERSION' ) ? SIBOOKING_VERSION : '1.0';
		wp_enqueue_style( 'sibooking-product-box', SIBOOKING_URL . 'Assets/admin/css/product-box.css', [], $version );
		wp_enqueue_script( 'sibooking-product-box', SIBOOKING_URL . 'Assets/admin/js/product-box.js', [], $version, true );
		wp_localize_script( 'sibooking-product-box', 'sibookingProductBox', [
			'ajax'   => admin_url( 'admin-ajax.php' ),
			'action' => self::AJAX,
			'nonce'  => wp_create_nonce( self::AJAX ),
		] );
	}
}
