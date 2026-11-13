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
 * else on a rental product). A rent-only product gets no switch, and neither does one with
 * Allow Purchase but no price above 0 (sellable()): its page is rent-only, a purchase of it
 * is refused (Includes\Validation) and the edit screen says where the price goes.
 */
class RentBuy {

	/** @var array<int, bool> products whose Rent view this request opened */
	private static $open = [];

	/** The Allow Purchase field (ACF), where the edit screen says a product has no price to sell at. */
	const FIELD = 'field_61f3b4d913992';

	public function init() {
		add_action( 'woocommerce_before_add_to_cart_button', [ $this, 'open' ], 1 );
		add_action( 'woocommerce_after_add_to_cart_button', [ $this, 'close' ], 1 );
		add_action( 'woocommerce_check_cart_items', [ $this, 'checkCart' ], 20 );
		add_filter( 'acf/prepare_field/key=' . self::FIELD, [ $this, 'prepareField' ] );
		add_action( 'acf/render_field/key=' . self::FIELD, [ $this, 'renderPriceNotice' ] );
	}

	/** "To sell this product, enter its price in Product data > General > Regular price." */
	public static function noPriceText() {
		return __( 'To sell this product, enter its price in Product data › General › Regular price.', 'sales-igniter-rentals-bookings-lite' );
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
		return self::sellable( $product );
	}

	/**
	 * Can $product be bought outright: a rental with Allow Purchase and a price above 0 to sell
	 * it at? A variable product needs one priced variation; a variation needs its own price.
	 * Without one there is no Buy option on the page and a purchase is refused
	 * (Includes\Validation): WooCommerce would charge 0.
	 *
	 * @param \WC_Product|null $product
	 * @return bool
	 */
	public static function sellable( $product ) {
		if ( ! $product instanceof \WC_Product ) {
			return false;
		}
		$id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		if ( ! sibooking_is_booking( $id ) || ! Config::field( 'sibooking_allow_purchase', $id ) ) {
			return false;
		}
		return $product->is_type( 'variable' ) ? [] !== self::buyPrices( $product ) : null !== self::buyPrice( $product );
	}

	/**
	 * The price a simple product or a variation sells at: WooCommerce's, sale included. A sale
	 * price with no regular price (WooCommerce stores no price for that) sells at the sale
	 * price while the sale runs.
	 *
	 * @param \WC_Product|null $product
	 * @return float|null null when there is no price above 0 to sell it at
	 */
	public static function buyPrice( $product ) {
		if ( ! $product instanceof \WC_Product || $product->is_type( 'variable' ) ) {
			return null;
		}
		$price = (string) $product->get_price();
		if ( '' !== $price ) {
			return (float) $price > 0 ? (float) $price : null;
		}
		$sale = (string) $product->get_sale_price();
		if ( '' !== $sale && (float) $sale > 0 && self::saleRuns( $product ) ) {
			return (float) $sale;
		}
		$regular = (string) $product->get_regular_price();
		return '' !== $regular && (float) $regular > 0 ? (float) $regular : null;
	}

	/** Is today inside the product's sale dates (none set: always)? */
	private static function saleRuns( $product ) {
		$from = $product->get_date_on_sale_from();
		$to   = $product->get_date_on_sale_to();
		return ( ! $from || $from->getTimestamp() <= time() ) && ( ! $to || $to->getTimestamp() >= time() );
	}

	/**
	 * A variable product's variations that can be bought, with their prices.
	 *
	 * @param \WC_Product $product
	 * @return array<int, float> variation id => price
	 */
	public static function buyPrices( $product ) {
		$prices = [];
		foreach ( $product->get_visible_children() as $vid ) {
			$price = self::buyPrice( wc_get_product( $vid ) );
			if ( null !== $price ) {
				$prices[ (int) $vid ] = $price;
			}
		}
		return $prices;
	}

	/**
	 * A purchase line's price (woocommerce_add_cart_item, woocommerce_get_cart_item_from_session
	 * via Includes\Price): a product with only a sale price has no price in WooCommerce, which
	 * would charge 0 for it.
	 *
	 * @param array $item cart item
	 * @return array
	 */
	public static function priceLine( $item ) {
		if ( empty( $item['_sibooking-isbookingpurchase'] ) || empty( $item['data'] ) || ! $item['data'] instanceof \WC_Product ) {
			return $item;
		}
		$price = self::buyPrice( $item['data'] );
		if ( null !== $price && '' === (string) $item['data']->get_price() ) {
			$item['data']->set_price( $price );
		}
		return $item;
	}

	/**
	 * woocommerce_check_cart_items: a purchase line whose product is no longer for sale (its price
	 * cleared, or Allow Purchase switched off, after it went into the cart) leaves the cart.
	 */
	public function checkCart() {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! $cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $key => $item ) {
			if ( empty( $item['_sibooking-isbookingpurchase'] ) ) {
				continue;
			}
			// the product as it is saved now, not the line's copy
			$product = wc_get_product( ! empty( $item['variation_id'] ) ? $item['variation_id'] : ( $item['product_id'] ?? 0 ) );
			if ( ! $product || self::sellable( $product ) ) {
				continue; // WooCommerce removes lines of deleted products itself
			}
			$cart->remove_cart_item( $key );
			/* translators: %s: product name */
			wc_add_notice( sprintf( __( '%s isn\'t for sale yet, so it was taken out of your cart.', 'sales-igniter-rentals-bookings-lite' ), $product->get_name() ), 'error' );
		}
	}

	/** The view a product opens on: rent, unless `sibooking_rent_buy_default` says buy. */
	public static function defaultView( $product ) {
		/**
		 * The view a rent-or-buy product page opens on.
		 *
		 * @since 1.0.9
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
	 * @return string '' when the product has no price above 0 to be sold at, or a plugin
	 *                keeps it off the storefront (Price::visible(), context purchase)
	 */
	public static function buyPriceHtml( $product ) {
		if ( ! Price::visible( $product->get_id(), Price::SHOWN_PURCHASE ) ) {
			return '';
		}
		if ( $product->is_type( 'variable' ) ) {
			$shown = [];
			foreach ( self::buyPrices( $product ) as $vid => $price ) {
				$shown[] = (float) wc_get_price_to_display( wc_get_product( $vid ), [ 'price' => $price ] );
			}
			if ( ! $shown ) {
				return '';
			}
			$min = min( $shown );
			$max = max( $shown );
			return ( $min === $max ? wc_price( $min ) : wc_format_price_range( $min, $max ) ) . $product->get_price_suffix();
		}
		$buy = self::buyPrice( $product );
		if ( null === $buy ) {
			return '';
		}
		$price = (float) wc_get_price_to_display( $product, [ 'price' => $buy ] );
		$html  = wc_price( $price );
		if ( $product->is_on_sale() ) {
			$regular = (float) wc_get_price_to_display( $product, [ 'price' => $product->get_regular_price() ] );
			$html    = $regular > $price ? wc_format_sale_price( $regular, $price ) : $html;
		}
		return $html . $product->get_price_suffix();
	}

	/** "From $5.00 / day": the product's lowest rate, as its pricing card words it. */
	public static function rentFromHtml( $product ) {
		if ( ! Price::visible( $product->get_id(), Price::SHOWN_HEADLINE ) ) {
			return '';
		}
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

	/** acf/prepare_field for Allow Purchase: its help says where the price goes. */
	public function prepareField( $field ) {
		if ( is_array( $field ) ) {
			$field['instructions'] = trim( ( $field['instructions'] ?? '' ) . ' ' . self::noPriceText() );
		}
		return $field;
	}

	/**
	 * acf/render_field for Allow Purchase: a warning under the box while it is ticked on a simple
	 * product whose Regular price is empty or 0 (WooCommerce drops a Sale price without one when
	 * it saves). An inline script shows and hides it as the box and the price change; its link
	 * opens the General tab at Regular price. (A variable product's prices are on its variations.)
	 */
	public function renderPriceNotice( $field ) {
		$post    = get_post();
		$product = $post ? wc_get_product( $post->ID ) : null;
		$show    = $product && ! empty( $field['value'] ) && $product->is_type( 'simple' ) && (float) $product->get_regular_price() <= 0;
		?>
		<p class="sib-no-price notice notice-warning inline"<?php echo $show ? '' : ' hidden'; ?>><a href="#general_product_data"><?php echo esc_html( self::noPriceText() ); ?></a></p>
		<?php
		wp_print_inline_script_tag(
			"(function(n){var w=n&&n.closest('.acf-field'),b=w&&w.querySelector('input[type=checkbox]');if(!b){return;}"
			. "function v(id){var e=document.getElementById(id);return e?parseFloat(String(e.value).replace(',','.'))||0:0;}"
			. "function u(){var t=document.getElementById('product-type');n.hidden=!(b.checked&&(!t||t.value==='simple')&&v('_regular_price')<=0);}"
			. "document.addEventListener('input',u);document.addEventListener('change',u);u();"
			. "n.querySelector('a').addEventListener('click',function(e){var tab=document.querySelector('.product_data_tabs .general_options a'),f=document.getElementById('_regular_price');if(!f){return;}e.preventDefault();if(tab){tab.click();}f.scrollIntoView({block:'center'});f.focus();});"
			. "})(document.currentScript.previousElementSibling);"
		);
	}
}
