<?php

namespace Sibooking\Model;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the orders and products a list screen is about to show in one go, instead of
 * one order and one product per row (DBQ-02).
 */
final class Prime {

	/**
	 * Orders by id, read together (WooCommerce's read_multiple; the order posts are
	 * primed too on a store without HPOS).
	 *
	 * @param int[] $ids order ids; empty and repeated ids are fine
	 * @return \WC_Abstract_Order[] id => order; an id that is not an order is left out
	 */
	public static function orders( array $ids ) {
		$ids = self::ids( $ids );
		if ( ! $ids || ! class_exists( '\WC_Order_Factory' ) ) {
			return [];
		}
		try {
			$found = \WC_Order_Factory::get_orders( $ids, true );
		} catch ( \Throwable $e ) {
			// a row whose order cannot be loaded: the caller loads them one by one
			Log::debug( 'Orders could not be loaded together; loading them one by one', [ 'error' => $e->getMessage() ] );
			return [];
		}
		$out = [];
		foreach ( (array) $found as $order ) {
			if ( $order instanceof \WC_Abstract_Order ) {
				$out[ (int) $order->get_id() ] = $order;
			}
		}
		return $out;
	}

	/**
	 * Warms the post, meta and term caches of products before many wc_get_product() calls.
	 *
	 * @param int[] $ids product or variation ids
	 */
	public static function products( array $ids ) {
		$ids = self::ids( $ids );
		if ( $ids ) {
			_prime_post_caches( $ids, true, true );
		}
	}

	/** @return int[] */
	private static function ids( array $ids ) {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}
}
