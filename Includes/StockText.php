<?php

namespace Sibooking\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce's stock line on a rental product.
 *
 * "5 in stock", "Only 2 left in stock", "In stock" and "Available on backorder" count the
 * units the shop owns, not what is free on the dates a customer is about to pick, so on
 * a rental they mislead: the calendar shows the availability for the chosen dates. On a
 * booking-enabled product the line is left out; "Out of stock" stays (stock 0 means there
 * is nothing to rent). A product that can also be bought shows WooCommerce's line in its
 * Buy view only (Includes\RentBuy asks for it there).
 *
 * Done on `woocommerce_get_availability`, which both the classic template
 * (wc_get_stock_html(), single-product/stock.php) and the Product Stock block
 * (ProductAvailabilityUtils) read, and which a variation's availability passes through
 * too (its parent's fields decide). `sibooking_show_stock_text` brings the line back.
 */
class StockText {

	public function init() {
		add_filter( 'woocommerce_get_availability', [ $this, 'availability' ], 20, 2 );
	}

	/**
	 * @param array       $availability [ 'availability' => text, 'class' => in-stock | out-of-stock | available-on-backorder ]
	 * @param \WC_Product $product
	 * @return array
	 */
	public function availability( $availability, $product = null ) {
		if ( ! is_array( $availability ) || ! $product instanceof \WC_Product || empty( $availability['availability'] ) ) {
			return $availability;
		}
		if ( 'out-of-stock' === ( $availability['class'] ?? '' ) ) {
			return $availability;
		}
		$id = $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : (int) $product->get_id();
		if ( ! sibooking_is_booking( $id ) ) {
			return $availability;
		}
		/**
		 * Whether a rental product shows WooCommerce's stock line ("5 in stock"). Off by
		 * default: it counts the units owned, not what is free on the chosen dates. "Out of
		 * stock" always shows; a rent-or-buy product's Buy view asks for the line itself.
		 *
		 * @since 1.0.9
		 *
		 * @param bool        $show
		 * @param \WC_Product $product      the product or variation
		 * @param array       $availability WooCommerce's availability text and class
		 */
		if ( apply_filters( 'sibooking_show_stock_text', false, $product, $availability ) ) {
			return $availability;
		}
		$availability['availability'] = '';
		return $availability;
	}
}
