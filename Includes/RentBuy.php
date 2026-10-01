<?php

namespace Sibooking\Includes;

use Sibooking\Model\Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rent / Buy: a product that is rented and also sold (Enable Booking and Allow Purchase)
 * opens its add-to-cart area with a switch of two buttons, "Rent" (from the lowest rate)
 * and "Buy" (WooCommerce's price), and shows one of two views, each with one button:
 *
 *   Rent  the rental price card, the date picker, Guests, How many, the total, Reserve
 *         (everything the form already had for a rental: the view wraps it)
 *   Buy   WooCommerce's price and stock line, How many, "Add to cart" and "Yours to keep.
 *         No dates needed." -- the existing purchase path (isbookingpurchase), no dates
 *
 * Markup inside the product's own form.cart (so a variable product's variation fields and
 * WooCommerce's scripts keep working): the switch and the opening of the Rent view on
 * `woocommerce_before_add_to_cart_button` (priority 1, before the calendar), the Rent view
 * closed and the Buy view printed on `woocommerce_after_add_to_cart_button` (priority 1,
 * right after WooCommerce's own button, Reserve). Without JavaScript both views show,
 * stacked, Rent first, each with a heading and its own button; an inline script marks the
 * form at once so the inactive view never flashes (`sibooking-product-form.js` does the
 * rest). The Rent view is the default; `sibooking_rent_buy_default` may make it Buy.
 *
 * WooCommerce's stock line belongs to the Buy view (Includes\StockText hides it everywhere
 * else on a rental product). A rent-only product gets no switch.
 */
class RentBuy {

	/** @var array<int, bool> products whose Rent view this request opened */
	private static $open = [];

	public function init() {
		add_action( 'woocommerce_before_add_to_cart_button', [ $this, 'open' ], 1 );
		add_action( 'woocommerce_after_add_to_cart_button', [ $this, 'close' ], 1 );
	}

	/**
	 * Is $product rented and sold, with a price to sell it at?
	 *
	 * @param \WC_Product|null $product
	 * @return bool
	 */
	public static function applies( $product ) {
		if ( ! $product instanceof \WC_Product || ! $product->is_type( [ 'simple', 'variable' ] ) ) {
			return false;
		}
		$id = $product->get_id();
		if ( ! sibooking_is_booking( $id ) || ! Config::field( 'sibooking_allow_purchase', $id ) ) {
			return false;
		}
		return '' !== self::buyPriceHtml( $product );
	}

	/** The view a product opens on: rent, unless `sibooking_rent_buy_default` says buy. */
	public static function defaultView( $product ) {
		/**
		 * The view a rent-or-buy product page opens on.
		 *
		 * @param string      $view    rent | buy
		 * @param \WC_Product $product
		 */
		$view = apply_filters( 'sibooking_rent_buy_default', 'rent', $product );
		return 'buy' === $view ? 'buy' : 'rent';
	}

	/**
	 * WooCommerce's purchase price, sale price included (the product's own price HTML is the
	 * rental price card on a rental product).
	 *
	 * @param \WC_Product $product
	 * @return string '' when the product has no price to be sold at
	 */
	public static function buyPriceHtml( $product ) {
		if ( $product->is_type( 'variable' ) ) {
			$prices = $product->get_variation_prices( true );
			if ( empty( $prices['price'] ) ) {
				return '';
			}
			$min = (float) current( $prices['price'] );
			$max = (float) end( $prices['price'] );
			return ( $min === $max ? wc_price( $min ) : wc_format_price_range( $min, $max ) ) . $product->get_price_suffix();
		}
		if ( '' === (string) $product->get_regular_price() && '' === (string) $product->get_sale_price() ) {
			return '';
		}
		$price   = (float) wc_get_price_to_display( $product );
		$regular = (float) wc_get_price_to_display( $product, [ 'price' => $product->get_regular_price() ] );
		$html    = $product->is_on_sale() && $regular > $price ? wc_format_sale_price( $regular, $price ) : wc_price( $price );
		return $html . $product->get_price_suffix();
	}

	/** "From $5.00 / day": the product's lowest rate, as its pricing card words it. */
	public static function rentFromHtml( $product ) {
		$card = ( new Price() )->pricingCardData( $product );
		if ( ! $card || ! isset( $card['from']['amount'] ) ) {
			return '';
		}
		$pre = ! isset( $card['from']['prefix'] ) || $card['from']['prefix'] ? esc_html__( 'From', 'sales-igniter-rentals-bookings-lite' ) . ' ' : '';
		return $pre . wc_price( $card['from']['amount'] ) . ' / ' . esc_html( (string) ( $card['from']['label'] ?? '' ) );
	}

	/** WooCommerce's price markup as it prints it: <bdi> (keeps "$22.00" whole in a right-to-left page) and translate="no". */
	private static function priceAllowedHtml() {
		$tags        = wp_kses_allowed_html( 'post' );
		$tags['bdi'] = [];
		foreach ( [ 'span', 'del', 'ins' ] as $tag ) {
			$tags[ $tag ] = array_merge( $tags[ $tag ] ?? [], [ 'class' => true, 'aria-hidden' => true, 'translate' => true ] );
		}
		return $tags;
	}

	/** The classes WooCommerce gives its own add-to-cart button, so Add to cart matches Reserve. */
	private static function buttonClasses() {
		$element = function_exists( 'wc_wp_theme_get_element_class_name' ) ? wc_wp_theme_get_element_class_name( 'button' ) : '';
		return 'single_add_to_cart_button button alt sibooking-addtocart' . ( $element ? ' ' . $element : '' );
	}

	/** Does the Buy view need a How many (more than one can be bought at once)? */
	private static function buyQuantityMax( $product ) {
		if ( $product->is_sold_individually() ) {
			return 1;
		}
		$max = $product->get_max_purchase_quantity();
		return $max > 0 ? (int) $max : 0; // 0: no limit
	}

	/** woocommerce_before_add_to_cart_button, priority 1: the switch, and the Rent view opens. */
	public function open() {
		global $product;
		if ( ! self::applies( $product ) ) {
			return;
		}
		$id   = $product->get_id();
		$view = self::defaultView( $product );
		$uid  = 'sib-rb-' . $id;
		self::$open[ $id ] = true;
		?>
		<div class="sib-rb-switch" role="group" aria-label="<?php esc_attr_e( 'Rent or buy', 'sales-igniter-rentals-bookings-lite' ); ?>" data-sib-default="<?php echo esc_attr( $view ); ?>">
			<button type="button" class="sib-rb-option" data-sib-view="rent" aria-controls="<?php echo esc_attr( $uid ); ?>-rent" aria-pressed="<?php echo 'rent' === $view ? 'true' : 'false'; ?>">
				<span class="sib-rb-option-name"><?php esc_html_e( 'Rent', 'sales-igniter-rentals-bookings-lite' ); ?></span>
				<span class="sib-rb-option-price"><?php echo wp_kses( self::rentFromHtml( $product ), self::priceAllowedHtml() ); ?></span>
			</button>
			<button type="button" class="sib-rb-option" data-sib-view="buy" aria-controls="<?php echo esc_attr( $uid ); ?>-buy" aria-pressed="<?php echo 'buy' === $view ? 'true' : 'false'; ?>">
				<span class="sib-rb-option-name"><?php esc_html_e( 'Buy', 'sales-igniter-rentals-bookings-lite' ); ?></span>
				<span class="sib-rb-option-price"><?php echo wp_kses( self::buyPriceHtml( $product ), self::priceAllowedHtml() ); ?></span>
			</button>
		</div>
		<?php
		// the form knows at once that a script runs, so the inactive view never flashes;
		// without JavaScript both views show, stacked
		wp_print_inline_script_tag( "(function(s){var f=s&&s.closest&&s.closest('form');if(f){f.classList.add('sib-rb-js');}})(document.currentScript);" );
		?>
		<div class="sib-rb-view sib-rb-view--rent<?php echo 'rent' === $view ? ' is-active' : ''; ?>" id="<?php echo esc_attr( $uid ); ?>-rent" data-sib-view="rent">
			<p class="sib-rb-heading"><?php esc_html_e( 'Rent', 'sales-igniter-rentals-bookings-lite' ); ?></p>
		<?php
		// the rental price card belongs to the Rent view (Price::print_pricing_card() leaves it out above)
		$price = new Price();
		if ( $price->isModernLayout() ) {
			echo wp_kses( $price->pricingCardHtml( $product ), Price::cardAllowedHtml() );
		}
	}

	/** woocommerce_after_add_to_cart_button, priority 1: the Rent view closes, the Buy view follows. */
	public function close() {
		global $product;
		if ( ! $product instanceof \WC_Product || empty( self::$open[ $product->get_id() ] ) ) {
			return;
		}
		$id   = $product->get_id();
		$view = self::defaultView( $product );
		$uid  = 'sib-rb-' . $id;
		$max  = self::buyQuantityMax( $product );
		unset( self::$open[ $id ] );
		// WooCommerce's stock line, which Includes\StockText keeps off a rental everywhere else
		$stock = static function () {
			return true;
		};
		add_filter( 'sibooking_show_stock_text', $stock );
		$stockHtml = wc_get_stock_html( $product );
		remove_filter( 'sibooking_show_stock_text', $stock );
		?>
		</div>
		<div class="sib-rb-view sib-rb-view--buy<?php echo 'buy' === $view ? ' is-active' : ''; ?>" id="<?php echo esc_attr( $uid ); ?>-buy" data-sib-view="buy">
			<p class="sib-rb-heading"><?php esc_html_e( 'Buy', 'sales-igniter-rentals-bookings-lite' ); ?></p>
			<p class="price sib-rb-price"><?php echo wp_kses( self::buyPriceHtml( $product ), self::priceAllowedHtml() ); ?></p>
			<?php echo wp_kses_post( $stockHtml ); ?>
			<?php if ( 1 !== $max ) : ?>
				<div class="sib-rb-qty sib-qty">
					<label class="sib-qty-label" for="<?php echo esc_attr( $uid ); ?>-qty"><?php esc_html_e( 'How many', 'sales-igniter-rentals-bookings-lite' ); ?></label>
					<input type="number" class="sib-rb-qty-input" id="<?php echo esc_attr( $uid ); ?>-qty" value="1" min="1"<?php echo $max > 0 ? ' max="' . esc_attr( (string) $max ) . '"' : ''; ?> step="1" inputmode="numeric">
				</div>
			<?php endif; ?>
			<?php if ( $product->is_type( 'simple' ) ) : ?>
				<input type="hidden" name="add-to-cart" value="<?php echo esc_attr( (string) $id ); ?>">
			<?php endif; ?>
			<?php // formnovalidate: the Rent view's fields (a party's minimum on How many) never stop a purchase ?>
			<button type="submit" id="sibookingpurchase" name="isbookingpurchase" value="true" formnovalidate class="<?php echo esc_attr( self::buttonClasses() ); ?>"><?php esc_html_e( 'Add to cart', 'sales-igniter-rentals-bookings-lite' ); ?></button>
			<p class="sib-rb-note"><?php esc_html_e( 'Yours to keep. No dates needed.', 'sales-igniter-rentals-bookings-lite' ); ?></p>
		</div>
		<?php
	}
}
