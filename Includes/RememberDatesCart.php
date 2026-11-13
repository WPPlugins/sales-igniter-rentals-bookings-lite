<?php

namespace Sibooking\Includes;

use Sibooking\Model\RememberDates;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Remember dates between products" off (Model\RememberDates): an emptied cart forgets the
 * visitor's dates and party. Also when the cart loses its last rental line, or its last line
 * of any kind (removing lines one by one never fires woocommerce_cart_emptied). Removing a line
 * while a rental stays keeps them. With the setting on nothing here runs: the dates stay, as
 * before.
 *
 * The clearing covers the dates a shopper chose too (the widget, a dated link): the visit those
 * were for ends with the cart (see Model\RememberDates).
 */
class RememberDatesCart {

	public function init() {
		add_action( 'woocommerce_cart_emptied', [ $this, 'cart_emptied' ], 20, 0 );
		add_action( 'woocommerce_cart_item_removed', [ $this, 'item_removed' ], 20, 2 );
	}

	/** `woocommerce_cart_emptied`: the cart was emptied (by the shopper, an order placed, a log-out). */
	public function cart_emptied() {
		if ( ! RememberDates::enabled() ) {
			RememberDates::forget();
		}
	}

	/**
	 * `woocommerce_cart_item_removed`: a line went (the cart's remove link, a quantity of 0, the
	 * Store API, the mini cart, or a line this plugin took out).
	 *
	 * @param string        $key
	 * @param \WC_Cart|null $cart
	 */
	public function item_removed( $key, $cart = null ) {
		if ( RememberDates::enabled() ) {
			return;
		}
		$cart = $cart instanceof \WC_Cart ? $cart : ( function_exists( 'WC' ) ? WC()->cart : null );
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		$removed = $cart->get_removed_cart_contents();
		$rental  = ! empty( $removed[ $key ]['sibooking-from'] );
		if ( $cart->is_empty() || ( $rental && ! self::hasRentalLine( $cart ) ) ) {
			RememberDates::forget();
		}
	}

	/** Whether a line of the cart has rental dates. */
	private static function hasRentalLine( \WC_Cart $cart ) {
		foreach ( $cart->get_cart() as $item ) {
			if ( ! empty( $item['sibooking-from'] ) ) {
				return true;
			}
		}
		return false;
	}
}
