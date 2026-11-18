<?php

namespace Sibooking\Admin;

use Sibooking\Model\Config;

/**
 * "Generate my price" on the product edit screen: a button on the "Rentals & Bookings" box's
 * Pricing tab, beside Daily Price, that opens the shared price suggestion panel (the pricing
 * engine's `ui/price-suggest/` panel and its twin, copied by commit into
 * Assets/admin/js/price-suggest/, see si-price-suggest.REF). The merchant enters what the item
 * cost and how to price it; "Use selected prices" fills the ticked price fields. Nothing is saved
 * until the product is updated, which also stores the panel's settings in the post meta
 * `sibooking_price_generator` (JSON), so the panel reopens on them.
 *
 * The switch (one per store, Rentals > Settings > Pricing > "Generate my price"):
 * - the code default is DEFAULT_ON (one line to change it for every store that never saved the
 *   setting); the setting's shown default follows it (field());
 * - a saved setting wins over the code default;
 * - `define( 'SIBOOKING_PRICE_GENERATOR', false )` (or true) in wp-config.php wins over both.
 * Off: no button, no script or style is queued and `sibooking_price_generator_enqueue` does not
 * fire, so the product screen is exactly what it was without the tool.
 *
 * Another plugin plugs in without being named here:
 * - `sibooking_price_generator_enqueue` (action, product id): queue a script on the product
 *   screen while the tool is on;
 * - `window.sibookingPriceGeneratorExtensions` (that script): functions that receive a kit and may
 *   place the button elsewhere and hand the panel other price fields to fill (price-generator.js);
 * - `sibooking_price_generator_purchase_price` (filter): the purchase price the panel starts from
 *   when the product's saved settings have none (D3).
 */
class PriceGenerator {

	/** The code default: whether the tool is on for a store that never saved the setting. */
	const DEFAULT_ON = true;

	/** A wp-config.php constant that wins over the setting (true or false). */
	const CONSTANT = 'SIBOOKING_PRICE_GENERATOR';

	/** The setting (Rentals > Settings > Pricing), field_68f6a00000034 in group_61d2ba5188b94.json. */
	const OPTION    = 'sibooking_price_generator';
	const FIELD_KEY = 'field_68f6a00000034';

	/** The product's remembered panel settings (JSON). */
	const META = 'sibooking_price_generator';

	/** The posted settings (JSON) and their nonce field; the nonce action is NONCE . product id. */
	const INPUT       = 'sibooking_price_generator';
	const NONCE_FIELD = 'sibooking_price_generator_nonce';
	const NONCE       = 'sibooking_price_generator_';

	/** Script modules, the style handle and the id of the settings the module reads. */
	const MODULE       = '@sibooking/price-generator';
	const PANEL_MODULE = '@sibooking/price-suggest-panel';
	const STYLE        = 'sibooking-price-generator';
	const CONFIG_ID    = 'sibooking-price-generator-config';

	/** The Lite price fields the panel fills (field keys of group_61d28753aedd5) and the Rental Type. */
	const FIELDS = [
		'hour'       => 'field_61d2a068ab4ca',
		'day'        => 'field_61d288bdf0c1f',
		'rentalType' => 'field_61d28a385f491',
	];

	/** The panel's settings: free-typed numbers (kept as typed), choices (kept when known), competitor rates. */
	const NUMBER_KEYS = [ 'price', 'lifeYears', 'utilisation', 'rentalDays', 'costPerRental', 'yearlyCosts', 'resale', 'returnPercent', 'paybackRentals', 'marginPercent', 'pricePercent' ];
	const CHOICES     = [
		'method'         => [ 'roi', 'payback', 'margin', 'percent', 'market' ],
		'marketPosition' => [ 'match', 'under', 'over' ],
		'ladder'         => [ '1-3-9', '1-4-12' ],
		'rounding'       => [ 'whole', '99', '5', 'none' ],
	];

	/** @var bool whether this request queued the tool (the footer prints its settings then) */
	private $queued = false;

	/** @var int the product the tool was queued for */
	private $productId = 0;

	public function init() {
		add_filter( 'acf/load_field/key=' . self::FIELD_KEY, [ $this, 'field' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_action( 'admin_footer', [ $this, 'printConfig' ] );
		add_action( 'woocommerce_process_product_meta', [ $this, 'save' ], 20 );
	}

	/**
	 * The constant's answer: true or false when wp-config.php defines it, null when it does not.
	 *
	 * @return bool|null
	 */
	public static function forced() {
		return defined( self::CONSTANT ) ? (bool) constant( self::CONSTANT ) : null;
	}

	/**
	 * Whether the tool is on: the constant, else the saved setting, else the code default.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return self::resolve( self::forced(), Config::option( self::OPTION ) );
	}

	/**
	 * The switch's rule on its own: the constant wins, then a saved setting, then DEFAULT_ON.
	 *
	 * @param bool|null $forced the constant (null: not defined)
	 * @param mixed     $saved  the stored setting (null or '': never saved)
	 * @return bool
	 */
	public static function resolve( $forced, $saved ) {
		if ( null !== $forced ) {
			return (bool) $forced;
		}
		if ( null === $saved || '' === $saved ) {
			return self::DEFAULT_ON;
		}
		return (bool) $saved;
	}

	/**
	 * `acf/load_field` for the setting: its default follows DEFAULT_ON, and while wp-config.php
	 * sets the constant the help says so (the constant wins over whatever is saved here).
	 *
	 * @param array $field
	 * @return array
	 */
	public function field( $field ) {
		if ( ! is_array( $field ) ) {
			return $field;
		}
		$field['default_value'] = self::DEFAULT_ON ? 1 : 0;
		$forced                 = self::forced();
		if ( null !== $forced ) {
			$note = $forced
				/* translators: %s: the constant's name, SIBOOKING_PRICE_GENERATOR */
				? __( 'Switched on in wp-config.php (%s), which wins over this setting.', 'sales-igniter-rentals-bookings-lite' )
				/* translators: %s: the constant's name, SIBOOKING_PRICE_GENERATOR */
				: __( 'Switched off in wp-config.php (%s), which wins over this setting.', 'sales-igniter-rentals-bookings-lite' );
			$field['instructions'] = trim( ( isset( $field['instructions'] ) ? (string) $field['instructions'] : '' ) . ' ' . sprintf( $note, self::CONSTANT ) );
		}
		return $field;
	}

	/** True on the product add / edit screen. */
	private static function onProductScreen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && 'product' === $screen->id && 'product' === $screen->post_type;
	}

	/** The product being edited (an auto-draft on Add new), 0 when there is none. */
	private static function currentProductId() {
		$post = get_post();
		return $post && 'product' === $post->post_type ? (int) $post->ID : 0;
	}

	/**
	 * `admin_enqueue_scripts`: the module, the panel it imports when the button is clicked and the
	 * style, on the product screen while the tool is on. Off (or another screen): nothing.
	 */
	public function enqueue() {
		if ( ! self::onProductScreen() || ! self::enabled() ) {
			return;
		}
		$id = self::currentProductId();
		if ( ! $id || ! function_exists( 'wp_enqueue_script_module' ) ) {
			return;
		}
		$version = defined( 'SIBOOKING_VERSION' ) ? SIBOOKING_VERSION : '1.0';
		$js      = SIBOOKING_URL . 'Assets/admin/js/';
		wp_register_script_module( self::PANEL_MODULE, $js . 'price-suggest/si-price-suggest-panel.js', [], $version );
		wp_enqueue_script_module( self::MODULE, $js . 'price-generator.js', [ [ 'id' => self::PANEL_MODULE, 'import' => 'dynamic' ] ], $version );
		wp_enqueue_style( self::STYLE, SIBOOKING_URL . 'Assets/admin/css/price-generator.css', [], $version );
		$this->queued    = true;
		$this->productId = $id;

		/**
		 * Fires on the product edit screen after the "Generate my price" assets are queued, only
		 * while the tool is switched on. A plugin queues a script here that plugs into
		 * `window.sibookingPriceGeneratorExtensions` (Assets/admin/js/price-generator.js): it may
		 * place the button elsewhere and hand the panel other price fields to fill.
		 *
		 * @since 1.0.27
		 *
		 * @param int $product_id the product being edited (an auto-draft on Add new)
		 */
		do_action( 'sibooking_price_generator_enqueue', $id );
	}

	/** `admin_footer`: the module's settings, as JSON, when this request queued the tool. */
	public function printConfig() {
		if ( ! $this->queued || ! $this->productId ) {
			return;
		}
		wp_print_inline_script_tag(
			wp_json_encode( self::config( $this->productId ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ),
			[
				'type' => 'application/json',
				'id'   => self::CONFIG_ID,
			]
		);
	}

	/**
	 * What the module needs for one product.
	 *
	 * @param int $productId
	 * @return array
	 */
	public static function config( $productId ) {
		$productId = (int) $productId;
		return [
			'productId'     => $productId,
			'input'         => self::INPUT,
			'nonceName'     => self::NONCE_FIELD,
			'nonce'         => wp_create_nonce( self::NONCE . $productId ),
			'initial'       => self::settings( $productId ),
			'purchasePrice' => self::purchasePrice( $productId ),
			'currency'      => self::currency(),
			'fields'        => self::FIELDS,
			'strings'       => [
				'button' => __( 'Generate my price', 'sales-igniter-rentals-bookings-lite' ),
				'close'  => __( 'Close', 'sales-igniter-rentals-bookings-lite' ),
				'filled' => __( 'Prices filled in. Update the product to keep them.', 'sales-igniter-rentals-bookings-lite' ),
			],
		];
	}

	/**
	 * The purchase price the panel starts from when the saved settings have none: what a plugin
	 * answers (the average of what the product's units cost, say), else none.
	 *
	 * @param int $productId
	 * @return string|null a decimal string in the store currency, null for none
	 */
	public static function purchasePrice( $productId ) {
		/**
		 * The purchase price "Generate my price" starts from on a product whose saved generator
		 * settings have none (the merchant can change it in the panel). Lite has no record of what
		 * an item cost, so it answers null; a plugin that keeps one answers it, e.g. the average
		 * cost of the product's units.
		 *
		 * @since 1.0.27
		 *
		 * @param string|float|int|null $price      null for none, else the price in the store currency
		 * @param int                   $product_id the product being edited
		 */
		$price = apply_filters( 'sibooking_price_generator_purchase_price', null, (int) $productId );
		if ( null === $price || '' === $price || ! is_numeric( $price ) || (float) $price <= 0 ) {
			return null;
		}
		return (string) $price;
	}

	/**
	 * The store currency as the panel takes it: code, minor-unit digits, symbol, side, locale.
	 *
	 * @return array
	 */
	public static function currency() {
		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
		$position = (string) get_option( 'woocommerce_currency_pos', 'left' );
		return [
			'code'     => function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : 'USD',
			'decimals' => max( 0, min( 4, $decimals ) ),
			'symbol'   => function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( (string) get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) : '$',
			'position' => 0 === strpos( $position, 'right' ) ? 'after' : 'before',
			'locale'   => str_replace( '_', '-', (string) get_user_locale() ),
		];
	}

	/**
	 * The product's remembered panel settings, null when there are none.
	 *
	 * @param int $productId
	 * @return array|null
	 */
	public static function settings( $productId ) {
		$raw = get_post_meta( (int) $productId, self::META, true );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}
		return self::sanitise( json_decode( $raw, true ) );
	}

	/**
	 * The panel's settings with only what it hands back kept: known keys, numbers as typed
	 * (plain text, at most 32 characters), known choices, at most three competitor rates.
	 *
	 * @param mixed $settings decoded JSON
	 * @return array|null null when it is not a list of settings
	 */
	public static function sanitise( $settings ) {
		if ( ! is_array( $settings ) ) {
			return null;
		}
		$out = [];
		foreach ( self::CHOICES as $key => $allowed ) {
			if ( isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) && in_array( (string) $settings[ $key ], $allowed, true ) ) {
				$out[ $key ] = (string) $settings[ $key ];
			}
		}
		foreach ( self::NUMBER_KEYS as $key ) {
			if ( isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) ) {
				$out[ $key ] = self::text( $settings[ $key ] );
			}
		}
		if ( isset( $settings['competitorRates'] ) && is_array( $settings['competitorRates'] ) ) {
			$rates = [];
			foreach ( array_values( $settings['competitorRates'] ) as $rate ) {
				if ( is_scalar( $rate ) && '' !== self::text( $rate ) ) {
					$rates[] = self::text( $rate );
				}
				if ( count( $rates ) >= 3 ) {
					break;
				}
			}
			$out['competitorRates'] = $rates;
		}
		return $out;
	}

	/** One typed value as plain text, at most 32 characters. */
	private static function text( $value ) {
		return substr( trim( sanitize_text_field( (string) $value ) ), 0, 32 );
	}

	/**
	 * `woocommerce_process_product_meta`: the panel's settings the merchant last used on this
	 * screen, posted with the product (the module adds them to the form after "Use selected
	 * prices"). Nonce first, then the right to edit this product, then the value.
	 *
	 * @param int $post_id
	 */
	public function save( $post_id ) {
		$post_id = (int) $post_id;
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE . $post_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) || ! self::enabled() ) {
			return;
		}
		if ( ! isset( $_POST[ self::INPUT ] ) || ! is_string( $_POST[ self::INPUT ] ) ) {
			return;
		}
		// JSON: decoded, then every value is sanitised by its key (sanitise())
		$settings = self::sanitise( json_decode( sanitize_textarea_field( wp_unslash( $_POST[ self::INPUT ] ) ), true ) );
		if ( null === $settings ) {
			return;
		}
		update_post_meta( $post_id, self::META, wp_slash( (string) wp_json_encode( $settings ) ) );
	}
}
