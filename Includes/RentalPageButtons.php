<?php

namespace Sibooking\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Buttons that other plugins and themes add to every product page and that do not fit a
 * rental's.
 *
 * Express pay (W-25). The payment plugins put Apple Pay, Google Pay, Link, PayPal and Venmo
 * buttons on the product page. They buy the product straight from that page and skip the
 * cart and checkout, where the rental's contract, damage waiver, ID check and order notes
 * are. On a rental product's page, a grouped page with rental children included, they are
 * left out (the cart and the checkout: see below). A product that is rented and sold counts
 * as a rental page: the buttons cannot tell its Rent view from its Buy view.
 * `sibooking_express_pay_on_rentals` brings them back. Covered: WooCommerce Stripe
 * (`wc_stripe_hide_payment_request_on_product_page`), WooPayments
 * (`wcpay_payment_request_is_product_supported` for Apple Pay, Google Pay and Amazon Pay,
 * `wcpay_woopay_button_is_product_supported` for its WooPay button), WooCommerce PayPal
 * Payments (`woocommerce_paypal_payments_product_buttons_disabled`) and Braintree for
 * WooCommerce (its PayPal and Venmo "buy now" buttons, Apple Pay and Google Pay).
 *
 * The WooPay button (live demo, 2026-10-12) posts the rental's form with its dates to
 * WooPayments, which puts the rental in the cart and hands it to WooPay's own checkout: the
 * order is then placed there, through the Store API, without this store's checkout page.
 *
 * Any product page while the cart holds a rental (2026-10-12). Every plugin's product page
 * button empties the cart before it adds that page's product, so a shopper who taps one loses
 * the rental from the cart. They stay off every product page while a cart line is a rental,
 * through the same switches and `sibooking_express_pay_in_rental_cart` (see below).
 *
 * Express pay in a cart that holds a rental (the owner, 2026-10-12). The same buttons in the
 * cart, the mini-cart, the Cart and Checkout blocks' express area and at the top of the
 * classic checkout pay for the whole cart without the checkout's hooks, so a rental bought
 * there skips its contract signature, deposit split, consents, opt-in, custom
 * fields, ID check and damage waiver (QA 2026-10-06, MVP-14; PayPal's "Pay Now" made the
 * order straight from the cart). When a cart line is a rental (a mixed cart counts; a line
 * bought outright from a rented-and-sold product does not), each plugin is told through its
 * own switch:
 *
 *   WooCommerce Stripe 11      `wc_stripe_show_payment_request_on_cart` / `_on_checkout`
 *                              (Apple Pay, Google Pay, Link, Amazon Pay; classic and blocks)
 *   WooPayments 11.2           `wcpay_payment_request_is_cart_supported` (its express
 *                              buttons), `wcpay_platform_checkout_button_are_cart_items_supported`
 *                              (the WooPay button), `wcpay_payment_fields_js_config` (WooPay's
 *                              checkout hand-off) and its direct-checkout script is dropped
 *   PayPal Payments 4.1        `woocommerce_paypal_payments_selected_button_locations` (cart,
 *                              mini-cart and block express; with them its Apple Pay / Google
 *                              Pay and "Pay Now"), `woocommerce_paypal_payments_buttons_disabled`;
 *                              its block-only wallets are taken out of the blocks' registry
 *   Braintree 3.12             `wc_braintree_{paypal,venmo}_cart_checkout_enabled`, the Apple
 *                              Pay and Google Pay display locations
 *
 * The checkout's own payment methods stay, PayPal's button at the end of the checkout form
 * included: it submits the form, so every checkout hook runs. The pay-for-order page is left
 * alone (the order exists already). `sibooking_express_pay_in_rental_cart` brings them back.
 *
 * Storefront's sticky add-to-cart bar (W-38). With the theme's "Sticky Add-To-Cart" on, a
 * product page scrolled past its form gets a bar with the product's name, price and a
 * button that only scrolls back up. A rental has its own booking bar, so a rental's page
 * leaves Storefront's out (`theme_mod_storefront_sticky_add_to_cart`); other products keep it.
 */
class RentalPageButtons {

	public function init() {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the payment plugins' own hooks
		add_filter( 'wc_stripe_hide_payment_request_on_product_page', [ $this, 'stripe_hide' ], 20, 2 );
		add_filter( 'wcpay_payment_request_is_product_supported', [ $this, 'product_supported' ], 20, 2 );
		add_filter( 'wcpay_woopay_button_is_product_supported', [ $this, 'product_supported' ], 20, 2 );
		add_filter( 'woocommerce_paypal_payments_product_buttons_disabled', [ $this, 'paypal_disabled' ], 20, 2 );
		add_filter( 'wc_braintree_paypal_product_buy_now_enabled', [ $this, 'buy_now_enabled' ], 20 );
		add_filter( 'wc_braintree_venmo_product_buy_now_enabled', [ $this, 'buy_now_enabled' ], 20 );
		add_filter( 'sv_wc_apple_pay_is_available', [ $this, 'buy_now_enabled' ], 20 );
		add_action( 'wp', [ $this, 'braintree_buy_now_buttons' ], 99 );
		add_filter( 'option_sv_wc_google_pay_display_locations', [ $this, 'display_locations' ], 20 );
		add_filter( 'theme_mod_storefront_sticky_add_to_cart', [ $this, 'storefront_sticky_bar' ], 20 );

		// a cart that holds a rental: the cart, the mini-cart, the blocks and the checkout's top
		add_filter( 'wc_stripe_show_payment_request_on_cart', [ $this, 'cart_allows' ], 20 );
		add_filter( 'wc_stripe_show_payment_request_on_checkout', [ $this, 'cart_allows' ], 20 );
		add_filter( 'wcpay_payment_request_is_cart_supported', [ $this, 'cart_allows' ], 20 );
		add_filter( 'wcpay_platform_checkout_button_are_cart_items_supported', [ $this, 'cart_allows' ], 20 );
		add_filter( 'wcpay_payment_fields_js_config', [ $this, 'woopay_config' ], 20 );
		add_action( 'wp_footer', [ $this, 'woopay_direct_checkout' ], 15 );
		add_filter( 'woocommerce_paypal_payments_selected_button_locations', [ $this, 'paypal_locations' ], 20 );
		add_filter( 'woocommerce_paypal_payments_buttons_disabled', [ $this, 'paypal_cart_disabled' ], 20, 2 );
		add_filter( 'wc_braintree_paypal_cart_checkout_enabled', [ $this, 'cart_allows' ], 20 );
		add_filter( 'wc_braintree_venmo_cart_checkout_enabled', [ $this, 'cart_allows' ], 20 );
		add_filter( 'option_sv_wc_apple_pay_display_locations', [ $this, 'wallet_locations' ], 20 );
		add_filter( 'option_sv_wc_google_pay_display_locations', [ $this, 'wallet_locations' ], 20 );
		add_action( 'woocommerce_blocks_payment_method_type_registration', [ $this, 'keep_block_registry' ], PHP_INT_MAX );
		add_action( 'wp', [ $this, 'block_express_methods' ], 20 );
		// phpcs:enable
	}

	/* ------------------------------------------------------------ express pay */

	/**
	 * WooCommerce Stripe: true hides its express buttons (Apple Pay, Google Pay, Link) on
	 * this product page.
	 *
	 * @param bool          $hide
	 * @param \WP_Post|null $post the page's post
	 * @return bool
	 */
	public function stripe_hide( $hide, $post = null ) {
		if ( $hide ) {
			return $hide;
		}
		$id = $post instanceof \WP_Post && 'product' === $post->post_type ? (int) $post->ID : self::pageProductId();
		return $id && $this->hidesExpressPayOnProductPage( $id ) ? true : $hide;
	}

	/**
	 * WooPayments: whether its express buttons (Apple Pay, Google Pay, Amazon Pay) and its
	 * WooPay button may buy this product from its page.
	 *
	 * @param bool                   $supported
	 * @param \WC_Product|false|null $product
	 * @return bool
	 */
	public function product_supported( $supported, $product = null ) {
		if ( ! $supported || ! $product instanceof \WC_Product ) {
			return $supported;
		}
		return $this->hidesExpressPayOnProductPage( $product ) ? false : $supported;
	}

	/**
	 * WooCommerce PayPal Payments: true takes its buttons off this product's page.
	 *
	 * @param bool  $disabled
	 * @param array $context [ 'product' => \WC_Product, 'order_total' => float ]
	 * @return bool
	 */
	public function paypal_disabled( $disabled, $context = [] ) {
		if ( $disabled ) {
			return $disabled;
		}
		$product = is_array( $context ) && ( $context['product'] ?? null ) instanceof \WC_Product ? $context['product'] : self::pageProductId();
		return $product && $this->hidesExpressPayOnProductPage( $product ) ? true : $disabled;
	}

	/**
	 * Braintree for WooCommerce: its PayPal and Venmo "buy now" buttons and Apple Pay on this
	 * product page (each asks once per page, without the product; PayPal and Venmo also ask
	 * before the page is known: see braintree_buy_now_buttons()).
	 *
	 * @param bool $enabled
	 * @return bool
	 */
	public function buy_now_enabled( $enabled ) {
		if ( ! $enabled ) {
			return $enabled;
		}
		$id = self::pageProductId();
		return $id && $this->hidesExpressPayOnProductPage( $id ) ? false : $enabled;
	}

	/** Braintree for WooCommerce's PayPal and Venmo "buy now" buttons (their render() goes on the product form). */
	const BRAINTREE_BUY_NOW = [ 'WC_Braintree\\PayPal\\Buttons\\Product', 'WC_Braintree\\Venmo\\Buttons\\Product' ];

	/**
	 * Braintree for WooCommerce decides its PayPal and Venmo "buy now" buttons when its gateways
	 * load, before WordPress knows which page this is, so buy_now_enabled() cannot tell a
	 * rental's page from any other there; it then puts them on the product form on `wp`. Once
	 * the page is known (here, after that), a page that leaves express pay out takes them off
	 * the form again (left alone, they printed an empty box and a script error).
	 */
	public function braintree_buy_now_buttons() {
		global $wp_filter;
		$hook = 'woocommerce_after_add_to_cart_button';
		$id   = self::pageProductId();
		if ( ! $id || empty( $wp_filter[ $hook ] ) || ! $this->hidesExpressPayOnProductPage( $id ) ) {
			return;
		}
		foreach ( (array) $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( (array) $callbacks as $callback ) {
				$fn = $callback['function'] ?? null;
				if ( is_array( $fn ) && isset( $fn[0], $fn[1] ) && is_object( $fn[0] ) && 'render' === $fn[1] && in_array( get_class( $fn[0] ), self::BRAINTREE_BUY_NOW, true ) ) {
					remove_action( $hook, $fn, $priority );
				}
			}
		}
	}

	/**
	 * Braintree for WooCommerce's Google Pay: where it shows (`product`, `cart`, `checkout`).
	 *
	 * @param mixed $locations
	 * @return mixed
	 */
	public function display_locations( $locations ) {
		if ( ! is_array( $locations ) || ! in_array( 'product', $locations, true ) ) {
			return $locations;
		}
		$id = self::pageProductId();
		return $id && $this->hidesExpressPayOnProductPage( $id ) ? array_values( array_diff( $locations, [ 'product' ] ) ) : $locations;
	}

	/**
	 * Whether the express buttons stay off this product's page: the product is a rental (see
	 * hidesExpressPay()), or the cart holds a rental (see hidesExpressPayInCart(): a product
	 * page's button empties the cart before it adds its product).
	 *
	 * @param \WC_Product|int $product
	 * @return bool
	 */
	public function hidesExpressPayOnProductPage( $product ) {
		return $this->hidesExpressPay( $product ) || $this->hidesExpressPayInCart();
	}

	/**
	 * Whether the express buttons stay off this product's page: a rental product (or a
	 * variation of one) or a grouped product with rental children, unless
	 * `sibooking_express_pay_on_rentals` says otherwise.
	 *
	 * @param \WC_Product|int $product
	 * @return bool
	 */
	public function hidesExpressPay( $product ) {
		$product = $product instanceof \WC_Product ? $product : wc_get_product( (int) $product );
		if ( ! $product instanceof \WC_Product ) {
			return false;
		}
		if ( ! sibooking_is_booking( $product ) && ! GroupedRentals::isRentalGroup( $product ) ) {
			return false;
		}
		/**
		 * Whether the payment plugins' express buttons (Apple Pay, Google Pay, Link, PayPal,
		 * Venmo, WooPay) show on a rental product's page. Off by default: they buy the product
		 * from its page and skip the cart and checkout, where the rental's contract, waiver, ID
		 * check and notes are. A cart that holds a rental has its own switch,
		 * `sibooking_express_pay_in_rental_cart`, which also covers every product page.
		 *
		 * @since 1.0.16
		 *
		 * @param bool        $show
		 * @param \WC_Product $product a rental, or a grouped product with rental children
		 */
		return ! apply_filters( 'sibooking_express_pay_on_rentals', false, $product );
	}

	/* ------------------------------------------------------------ express pay in a rental cart */

	/** PayPal Payments' express-only block methods, and its SDK v6 method (express only in the Cart block). */
	const PAYPAL_BLOCK_WALLETS = [ 'ppcp-applepay', 'ppcp-googlepay' ];
	const PAYPAL_BLOCK_V6      = 'ppcp-sdk-v6';

	/** @var object|null WooCommerce Blocks' payment method registry */
	private $registry;

	/** @var bool cartHoldsRental() is running (a product read must not ask again) */
	private static $reading = false;

	/**
	 * A yes/no switch a payment plugin asks about its express buttons in the cart, the
	 * mini-cart or the checkout: no while the cart holds a rental (Stripe's cart and checkout,
	 * WooPayments' cart items and WooPay button, Braintree's PayPal and Venmo cart buttons).
	 *
	 * @param mixed $allowed
	 * @return mixed
	 */
	public function cart_allows( $allowed ) {
		return $allowed && $this->hidesExpressPayInCart() ? false : $allowed;
	}

	/**
	 * WooPayments' checkout settings: no WooPay hand-off (the e-mail check that sends a
	 * shopper on to WooPay's own checkout) while the cart holds a rental.
	 *
	 * @param mixed $config
	 * @return mixed
	 */
	public function woopay_config( $config ) {
		if ( is_array( $config ) && ! empty( $config['isWooPayEnabled'] ) && $this->hidesExpressPayInCart() ) {
			$config['isWooPayEnabled'] = false;
		}
		return $config;
	}

	/**
	 * WooPayments' direct checkout sends "Proceed to checkout" to WooPay's own checkout; with a
	 * rental in the cart the shopper goes to this store's checkout (its script is enqueued on
	 * wp_footer at 10 and printed at 20).
	 */
	public function woopay_direct_checkout() {
		if ( wp_script_is( 'WCPAY_WOOPAY_DIRECT_CHECKOUT', 'enqueued' ) && $this->hidesExpressPayInCart() ) {
			wp_dequeue_script( 'WCPAY_WOOPAY_DIRECT_CHECKOUT' );
		}
	}

	/**
	 * PayPal Payments' button locations: no cart, mini-cart or block express buttons while the
	 * cart holds a rental. Its Apple Pay and Google Pay render in the same places, and
	 * "Pay Now" (no review step) only makes an order from those buttons. The checkout's own
	 * button (`checkout`) and the product pages (W-25 above) are left as they are.
	 *
	 * @param mixed $locations
	 * @return mixed
	 */
	public function paypal_locations( $locations ) {
		if ( ! is_array( $locations ) || ! array_intersect( [ 'cart', 'mini-cart', 'checkout-block-express' ], $locations ) || ! $this->hidesExpressPayInCart() ) {
			return $locations;
		}
		return array_values( array_diff( $locations, [ 'cart', 'mini-cart', 'checkout-block-express' ] ) );
	}

	/**
	 * PayPal Payments: its buttons off in the cart, the mini-cart and the Cart block while the
	 * cart holds a rental (the flag its script reads, besides the locations above).
	 *
	 * @param bool   $disabled
	 * @param string $context cart, mini-cart, cart-block, checkout, ...
	 * @return bool
	 */
	public function paypal_cart_disabled( $disabled, $context = '' ) {
		if ( $disabled || ! in_array( $context, [ 'cart', 'mini-cart', 'cart-block' ], true ) ) {
			return $disabled;
		}
		return $this->hidesExpressPayInCart() ? true : $disabled;
	}

	/**
	 * Braintree for WooCommerce's Apple Pay and Google Pay: where they show (`product`,
	 * `cart`, `checkout`), read on every page and by the blocks; no cart or checkout while the
	 * cart holds a rental.
	 *
	 * @param mixed $locations
	 * @return mixed
	 */
	public function wallet_locations( $locations ) {
		if ( ! is_array( $locations ) || ! array_intersect( [ 'cart', 'checkout' ], $locations ) || ! $this->hidesExpressPayInCart() ) {
			return $locations;
		}
		return array_values( array_diff( $locations, [ 'cart', 'checkout' ] ) );
	}

	/**
	 * Keeps WooCommerce Blocks' payment method registry: block_express_methods() takes methods
	 * out of it once the cart is known (it is filled on init, before the cart loads).
	 *
	 * @param object $registry Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry
	 */
	public function keep_block_registry( $registry ) {
		if ( is_object( $registry ) && method_exists( $registry, 'unregister' ) ) {
			$this->registry = $registry;
		}
	}

	/**
	 * The blocks' own switch, for express methods with no switch of their own: PayPal Payments'
	 * Apple Pay and Google Pay are express-only in the blocks and follow its styling, not its
	 * locations; its SDK v6 method (a gradual roll-out) is express-only in the Cart block. Taken
	 * out of the registry while the cart holds a rental, before any block reads it.
	 */
	public function block_express_methods() {
		if ( ! $this->registry || is_admin() || ! $this->hidesExpressPayInCart() ) {
			return;
		}
		$names = self::PAYPAL_BLOCK_WALLETS;
		if ( ( function_exists( 'is_cart' ) && is_cart() ) || has_block( 'woocommerce/cart' ) ) {
			$names[] = self::PAYPAL_BLOCK_V6;
		}
		foreach ( $names as $name ) {
			if ( ! method_exists( $this->registry, 'is_registered' ) || $this->registry->is_registered( $name ) ) {
				$this->registry->unregister( $name );
			}
		}
	}

	/**
	 * Whether the express buttons stay off the cart, the mini-cart and the checkout: the cart
	 * holds a rental, unless `sibooking_express_pay_in_rental_cart` says otherwise. Never on the
	 * pay-for-order page (it pays an order that exists) or in the admin.
	 *
	 * @return bool
	 */
	public function hidesExpressPayInCart() {
		if ( function_exists( 'is_checkout_pay_page' ) && did_action( 'wp' ) && is_checkout_pay_page() ) {
			return false;
		}
		if ( ! self::cartHoldsRental() ) {
			return false;
		}
		/**
		 * Whether the payment plugins' express buttons (Apple Pay, Google Pay, Link, PayPal,
		 * Venmo, WooPay) show in the cart, the mini-cart, the Cart and Checkout blocks, at the
		 * top of the checkout and on every product page while the cart holds a rental. Off by
		 * default: they pay without the checkout's hooks, where the rental's contract, deposit,
		 * consents, custom fields, ID check and waiver are, and a product page's button empties
		 * the cart first, rental included. The checkout's own payment methods always stay.
		 *
		 * @since 1.0.16
		 *
		 * @param bool          $show
		 * @param \WC_Cart|null $cart the cart, holding at least one rental line
		 */
		return ! apply_filters( 'sibooking_express_pay_in_rental_cart', false, function_exists( 'WC' ) ? WC()->cart : null );
	}

	/**
	 * Whether a line of the shopper's cart is a rental (a mixed cart counts). Read from the
	 * cart, or from the session while the cart is not loaded yet (a payment plugin may ask on
	 * init). A line bought outright from a rented-and-sold product is not a rental.
	 *
	 * @return bool
	 */
	public static function cartHoldsRental() {
		if ( self::$reading || ( is_admin() && ! wp_doing_ajax() ) || ! function_exists( 'WC' ) ) {
			return false;
		}
		self::$reading = true;
		try {
			$cart  = WC()->cart;
			$items = $cart ? $cart->get_cart_contents() : [];
			if ( ! $items && ! did_action( 'woocommerce_cart_loaded_from_session' ) && WC()->session ) {
				$items = WC()->session->get( 'cart', [] );
			}
			foreach ( (array) $items as $item ) {
				if ( is_array( $item ) && self::isRentalLine( $item ) ) {
					return true;
				}
			}
			return false;
		} finally {
			self::$reading = false;
		}
	}

	/**
	 * @param array $item a cart line (or its session copy)
	 * @return bool
	 */
	private static function isRentalLine( array $item ) {
		if ( ! empty( $item['_sibooking-isbookingpurchase'] ) ) {
			return false; // the Buy view of a rented-and-sold product: no dates, no rental steps
		}
		if ( array_key_exists( 'sibooking-from', $item ) ) {
			return true;
		}
		$id = ! empty( $item['variation_id'] ) ? (int) $item['variation_id'] : (int) ( $item['product_id'] ?? 0 );
		return $id > 0 && sibooking_is_booking( $id );
	}

	/* ------------------------------------------------------------ theme bars */

	/**
	 * Storefront's "Sticky Add-To-Cart" setting, read on this page: off on a rental's page,
	 * which has its own booking bar (Storefront shows its bar only for exactly true).
	 *
	 * @param mixed $enabled the theme setting
	 * @return mixed
	 */
	public function storefront_sticky_bar( $enabled ) {
		if ( true !== $enabled ) {
			return $enabled;
		}
		$id = self::pageProductId();
		if ( ! $id ) {
			return $enabled;
		}
		$product = wc_get_product( $id );
		return $product && ( sibooking_is_booking( $product ) || GroupedRentals::isRentalGroup( $product ) ) ? false : $enabled;
	}

	/** The product this page shows: 0 when it is not a single product page. */
	private static function pageProductId() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return 0;
		}
		return (int) get_queried_object_id();
	}
}
