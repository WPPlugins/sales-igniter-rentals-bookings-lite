<?php

namespace Sibooking\Includes;

use Sibooking\Model\Guests;
use Sibooking\Model\Money;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The quantity rules a party brings to the cart (the product's Guests tab).
 *
 *   person  the quantity IS the seats. It is set from the party on the way in
 *           (woocommerce_add_to_cart_quantity) and cannot be edited in the cart --
 *           a cart line of 3 seats carrying a party of 5 would charge for 3.
 *   unit    the quantity can grow in the cart but never below the units the party
 *           needs (5 guests in rooms for 2 = 3 rooms).
 *
 * Lines of products with guests off are never touched.
 */
class GuestsCart {

	public function init() {
		add_filter( 'woocommerce_add_to_cart_quantity', [ $this, 'seats_as_quantity' ], 10, 3 );
		add_filter( 'woocommerce_update_cart_validation', [ $this, 'validate_cart_update' ], 10, 4 );
		add_filter( 'woocommerce_cart_item_quantity', [ $this, 'fixed_quantity_html' ], 10, 3 );
		add_filter( 'woocommerce_checkout_cart_item_quantity', [ $this, 'checkout_quantity_html' ], 10, 3 );
		add_filter( 'woocommerce_widget_cart_item_quantity', [ $this, 'widget_quantity_html' ], 10, 3 );
		add_filter( 'woocommerce_store_api_product_quantity_editable', [ $this, 'store_api_editable' ], 10, 3 );
		add_filter( 'woocommerce_store_api_product_quantity_minimum', [ $this, 'store_api_minimum' ], 10, 3 );
		add_filter( 'woocommerce_cart_item_price', [ $this, 'price_breakdown_html' ], 20, 3 );
	}

	/**
	 * The cart's Price column for a line whose party adds fees or its own prices
	 * (extra guests, pets, a child's price): the rate of one unit, then each of those
	 * lines, so the column explains the subtotal instead of an averaged unit
	 * ("$89.33" for two adults at $89 and a child at $35 is 3 x $89.33). WooCommerce
	 * still prices the line as that average times the quantity (guests plan, section 5).
	 *
	 * Only inside the cart table: the mini cart prints "3 x <price>" through the same
	 * filter, where a breakdown would read as three of each line.
	 *
	 * @param string $html
	 * @param array  $cartItem
	 * @param string $cartItemKey
	 * @return string
	 */
	public function price_breakdown_html( $html, $cartItem, $cartItemKey = '' ) {
		if ( ! did_action( 'woocommerce_before_cart_contents' ) || did_action( 'woocommerce_after_cart_contents' ) ) {
			return $html;
		}
		$breakdown = $this->price_breakdown( $cartItem );
		return null === $breakdown ? $html : $breakdown;
	}

	/**
	 * The breakdown price_breakdown_html() prints, or null for a line that has none
	 * (no party, or a party that costs nothing on top of its units).
	 *
	 * @param array $cartItem
	 * @return string|null
	 */
	public function price_breakdown( $cartItem ) {
		if ( ! is_array( $cartItem ) || empty( $cartItem['sibooking-from'] ) || ! empty( $cartItem['_sibooking-isbookingpurchase'] ) || empty( $cartItem['data'] ) || ! $cartItem['data'] instanceof \WC_Product ) {
			return null;
		}
		$guests = Guests::fromCartItem( $cartItem );
		if ( ! $guests ) {
			return null;
		}
		$dates = apply_filters( 'sibooking_adjustdates_beforecartprice', [ 'start' => $cartItem['sibooking-from'], 'end' => $cartItem['sibooking-to'] ?? '' ], $cartItem );
		// with the cart line as the price context, as the cart prices it: without it a price that
		// depends on the line (Multi Location's location) showed another location's rate (PRC-14)
		$line = \Sibooking\Model\PricingGuard::run(
			static function () use ( $cartItem, $dates, $guests ) {
				return ( new \Sibooking\Model\PriceCalculation() )->linePrice( (int) $cartItem['product_id'], $dates['start'], $dates['end'], max( 1, (int) ( $cartItem['quantity'] ?? 1 ) ), $guests, [ 'cart_item' => $cartItem ] );
			},
			[ 'product_id' => (int) $cartItem['product_id'], 'start' => $dates['start'], 'end' => $dates['end'], 'path' => 'cart_breakdown' ]
		);
		if ( ! is_array( $line ) || empty( $line['lines'] ) ) {
			return null;
		}
		$product = $cartItem['data'];
		// as the cart shows its other prices: with or without tax
		$money = static function ( $amount ) use ( $product ) {
			$args  = [ 'qty' => 1, 'price' => abs( (float) $amount ) ];
			$value = ( function_exists( 'WC' ) && WC()->cart && WC()->cart->display_prices_including_tax() ) ? wc_get_price_including_tax( $product, $args ) : wc_get_price_excluding_tax( $product, $args );
			return ( (float) $amount < 0 ? '&minus;' : '' ) . wc_price( Money::settle( $value ) );
		};
		$out = '<span class="sib-cart-rate">' . $money( $line['unit'] ) . '</span>';
		foreach ( $line['lines'] as $extra ) {
			if ( ! is_array( $extra ) || ! isset( $extra['amount'] ) ) {
				continue;
			}
			$out .= '<br><small class="sib-cart-extra">' . esc_html( (string) ( $extra['label'] ?? '' ) ) . ': ' . $money( $extra['amount'] ) . '</small>';
		}
		return $out;
	}

	/**
	 * A product whose guests each take a place books as many units as it has seated
	 * guests, whatever quantity came with the request.
	 */
	public function seats_as_quantity( $quantity, $productId, $variationId = 0 ) {
		$id     = $variationId ? $variationId : $productId;
		$config = Guests::config( $id );
		if ( Guests::MODE_PERSON !== $config['mode'] ) {
			return $quantity;
		}
		// a plain purchase of a bookable product has no party
		// (DatesCart reads the posted fields only with the add-to-cart form's nonce, and
		// takes the Buy button's "true" as well as the Store API's 1)
		$dates = new DatesCart();
		if ( $dates->isBookingPurchase() ) {
			return $quantity;
		}
		$guests = Guests::resolve( $config, $dates->postedGuests(), $quantity );
		return Guests::seats( $config, $guests );
	}

	/** The cart page's quantity box: never fewer units than the party needs, never other seats than the party. */
	public function validate_cart_update( $passed, $cartItemKey, $values, $quantity ) {
		if ( ! $passed || ! is_array( $values ) ) {
			return $passed;
		}
		$guests = Guests::fromCartItem( $values );
		// no party, or a zero: removing the line is always allowed
		if ( ! $guests || (int) $quantity <= 0 ) {
			return $passed;
		}
		$config = Guests::config( ! empty( $values['variation_id'] ) ? $values['variation_id'] : ( $values['product_id'] ?? 0 ) );
		if ( Guests::MODE_PERSON === $config['mode'] && (int) $quantity !== Guests::seats( $config, $guests ) ) {
			wc_add_notice( __( 'The number of places follows the guests booked. To change it, remove the line and book again with the new party.', 'sales-igniter-rentals-bookings-lite' ), 'error' );
			return false;
		}
		if ( Guests::MODE_UNIT === $config['mode'] ) {
			$needed = Guests::unitsNeeded( $config, $guests, 1 );
			if ( (int) $quantity < $needed ) {
				wc_add_notice( sprintf(
					/* translators: 1: number of guests, 2: number of units they need */
					_n( '%1$d guest needs at least %2$d units.', '%1$d guests need at least %2$d units.', (int) $guests['guests'], 'sales-igniter-rentals-bookings-lite' ),
					(int) $guests['guests'],
					$needed
				), 'error' );
				return false;
			}
		}
		return $passed;
	}

	/** Classic cart: a person-mode line shows its seats as text, not an input. */
	public function fixed_quantity_html( $html, $cartItemKey, $cartItem = null ) {
		if ( ! is_array( $cartItem ) ) {
			return $html;
		}
		$guests = Guests::fromCartItem( $cartItem );
		if ( ! $guests ) {
			return $html;
		}
		$config = Guests::config( ! empty( $cartItem['variation_id'] ) ? $cartItem['variation_id'] : ( $cartItem['product_id'] ?? 0 ) );
		if ( Guests::MODE_PERSON !== $config['mode'] ) {
			return $html;
		}
		$qty = (int) ( $cartItem['quantity'] ?? 1 );
		return '<span class="sib-seats">' . esc_html( $this->seat_label( $qty ) ) . '</span>'
			. '<input type="hidden" name="cart[' . esc_attr( $cartItemKey ) . '][qty]" value="' . esc_attr( (string) $qty ) . '" />';
	}

	/** The classic checkout and mini-cart label their quantity as seats, not extra bookings. */
	public function checkout_quantity_html( $html, $cartItem, $cartItemKey = '' ) {
		$qty = $this->person_quantity( $cartItem );
		return null === $qty ? $html : '<strong class="product-quantity">' . esc_html( $this->seat_label( $qty ) ) . '</strong>';
	}

	public function widget_quantity_html( $html, $cartItem, $cartItemKey = '' ) {
		$qty = $this->person_quantity( $cartItem );
		if ( null === $qty || empty( $cartItem['data'] ) || ! $cartItem['data'] instanceof \WC_Product || ! WC()->cart ) {
			return $html;
		}
		return '<span class="quantity">' . esc_html( $this->seat_label( $qty ) ) . ' &times; ' . wp_kses_post( WC()->cart->get_product_price( $cartItem['data'] ) ) . '</span>';
	}

	private function person_quantity( $cartItem ) {
		if ( ! is_array( $cartItem ) || ! Guests::fromCartItem( $cartItem ) ) {
			return null;
		}
		$id = ! empty( $cartItem['variation_id'] ) ? $cartItem['variation_id'] : ( $cartItem['product_id'] ?? 0 );
		return Guests::MODE_PERSON === Guests::mode( $id ) ? (int) ( $cartItem['quantity'] ?? 1 ) : null;
	}

	private function seat_label( $quantity ) {
		/* translators: %d: number of seated guests */
		return sprintf( _n( '%d seat', '%d seats', $quantity, 'sales-igniter-rentals-bookings-lite' ), $quantity );
	}

	/** Block cart: a person-mode line's quantity cannot be edited. */
	public function store_api_editable( $editable, $product, $cartItem = null ) {
		if ( is_array( $cartItem ) && Guests::fromCartItem( $cartItem ) && Guests::MODE_PERSON === Guests::mode( $product->get_id() ) ) {
			return false;
		}
		return $editable;
	}

	/** Block cart: a unit-mode line never drops below the units its party needs. */
	public function store_api_minimum( $minimum, $product, $cartItem = null ) {
		if ( ! is_array( $cartItem ) ) {
			return $minimum;
		}
		$guests = Guests::fromCartItem( $cartItem );
		if ( ! $guests ) {
			return $minimum;
		}
		$config = Guests::config( $product->get_id() );
		if ( Guests::MODE_UNIT !== $config['mode'] ) {
			return $minimum;
		}
		return max( (int) $minimum, Guests::unitsNeeded( $config, $guests, 1 ) );
	}
}
