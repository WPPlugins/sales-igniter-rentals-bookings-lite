<?php

namespace Sibooking\Includes;

use Sibooking\Model\RentalTypes;
use Sibooking\Model\SameDates;

/**
 * Keeps a cart on one set of dates when the store asks for it (Model\SameDates).
 *
 * The date picker's lock is a courtesy: the rule is enforced here, on the server. Add to cart
 * refuses other dates (`woocommerce_add_to_cart_validation`, which the Store API's add-item runs
 * too), checkout refuses a cart that holds mixed dates (`woocommerce_check_cart_items`, the hook
 * the cart page, the classic checkout and the Store API all run: a cart can reach it mixed when
 * the setting is switched on, or through "Order again"), and "Change dates for all" moves every
 * line or none.
 */
class SameDatesCart {

	/** The admin-ajax action behind "Change dates for all". */
	const MOVE_ACTION = 'sibooking_same_dates_move';

	public function init() {
		add_filter( 'woocommerce_add_to_cart_validation', [ $this, 'refuse_other_dates' ], 20, 2 );
		add_action( 'woocommerce_check_cart_items', [ $this, 'refuse_mixed_cart' ], 20 );
		add_action( 'wp_ajax_' . self::MOVE_ACTION, [ $this, 'move_request' ] );
		add_action( 'wp_ajax_nopriv_' . self::MOVE_ACTION, [ $this, 'move_request' ] );
	}

	/**
	 * `woocommerce_add_to_cart_validation` (20, after the dates themselves were checked): a rental
	 * on other dates than the cart's stays out.
	 *
	 * @param bool $passed
	 * @param int  $productId
	 * @return bool
	 */
	public function refuse_other_dates( $passed, $productId ) {
		if ( ! $passed || ! SameDates::enabled() || ! WC()->cart ) {
			return $passed;
		}
		$product = wc_get_product( $productId );
		if ( ! sibooking_is_booking( $product ) || ! SameDates::choosesEnd( (int) $productId ) ) {
			return $passed;
		}
		$dates = new DatesCart();
		if ( $dates->isBookingPurchase() ) {
			return $passed;
		}
		$chosen = $dates->getDatesPostorGlobal( (int) $productId );
		$cart   = SameDates::ofCart( WC()->cart );
		if ( ! $chosen || ! $cart || SameDates::same( $chosen, $cart ) ) {
			return $passed;
		}
		wc_add_notice(
			sprintf(
				/* translators: %s: the dates of the order, e.g. "November 10, 2026 to November 12, 2026" */
				__( 'Every rental in an order uses the same dates, and this order is set for %s. Choose those dates, or use Change dates for all to move the whole order.', 'sales-igniter-rentals-bookings-lite' ),
				SameDates::label( $cart )
			) . SameDates::adminHint(),
			'error'
		);
		return false;
	}

	/** `woocommerce_check_cart_items`: a cart with mixed dates does not reach an order. */
	public function refuse_mixed_cart() {
		if ( ! SameDates::enabled() || ! WC()->cart ) {
			return;
		}
		$lines = SameDates::mixed( WC()->cart );
		if ( ! $lines ) {
			return;
		}
		$each = [];
		foreach ( $lines as $item ) {
			$name   = isset( $item['data'] ) && $item['data'] instanceof \WC_Product ? $item['data']->get_name() : '';
			$each[] = sprintf(
				/* translators: 1: product name, 2: its dates */
				__( '%1$s: %2$s', 'sales-igniter-rentals-bookings-lite' ),
				$name,
				SameDates::label( [ (string) $item['sibooking-from'], (string) $item['sibooking-to'] ] )
			);
		}
		wc_add_notice(
			sprintf(
				/* translators: %s: each rental with its dates, separated by semicolons */
				__( 'Every rental in an order uses the same dates, and yours differ. %s. Open one of these rentals and use Change dates for all, or remove one.', 'sales-igniter-rentals-bookings-lite' ),
				implode( '; ', $each )
			) . SameDates::adminHint(),
			'error'
		);
	}

	/**
	 * "Change dates for all": the picker posts the new dates here (sibookingCalendarUi.js). It
	 * sends the calendar's nonce, like the other calls a shopper's picker makes, and counts
	 * against the same rate limit.
	 */
	public function move_request() {
		if ( false === check_ajax_referer( DatesCart::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'This page has been open too long to book from. Reload it and choose your dates again.', 'sales-igniter-rentals-bookings-lite' ) ], 403 );
		}
		if ( ! \Sibooking\Model\RateLimit::hit( 'calendar' ) ) {
			\Sibooking\Model\RateLimit::refuse();
		}
		// Read here, after the nonce above, in the same function (not in a closure the nonce check cannot be seen from).
		$in = [];
		foreach ( [ 'from', 'to', 'from_time', 'to_time' ] as $key ) {
			$in[ $key ] = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		}
		$from = $in['from'];
		$to   = $in['to'];
		if ( ! SameDates::enabled() || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) || $to < $from ) {
			wp_send_json_error( [ 'message' => __( 'Those dates could not be read', 'sales-igniter-rentals-bookings-lite' ) ] );
		}
		$times = array_map( static function ( $time ) {
			return preg_match( '/^\d{2}:\d{2}$/', $time ) ? $time : '';
		}, [ $in['from_time'], $in['to_time'] ] );

		$refused = self::move( WC()->cart, $from, $to, $times[0], $times[1] );
		if ( $refused ) {
			wp_send_json_error( [ 'message' => implode( ' ', $refused ) ] );
		}
		wp_send_json_success();
	}

	/**
	 * Move every line the rule covers to these dates, or none: the new dates go through the check
	 * checkout makes (the rules of each product, and the stock counted across the lines), and the
	 * cart goes back as it was when any line cannot have them.
	 *
	 * @param \WC_Cart $cart
	 * @param string   $from     Y-m-d
	 * @param string   $to       Y-m-d
	 * @param string   $fromTime HH:mm or '': a timed line keeps its own time without one
	 * @param string   $toTime   HH:mm or ''
	 * @return string[] why the dates cannot be used; empty once the cart has moved
	 */
	public static function move( $cart, $from, $to, $fromTime = '', $toTime = '' ) {
		$lines = SameDates::lines( $cart );
		if ( ! $lines ) {
			return [ __( 'There are no rentals in your cart to move.', 'sales-igniter-rentals-bookings-lite' ) ];
		}
		$before = $cart->cart_contents;
		foreach ( $lines as $key => $item ) {
			[ $start, $end ] = self::window( $item, $from, $to, $fromTime, $toTime );

			$cart->cart_contents[ $key ]['sibooking-from'] = $start;
			$cart->cart_contents[ $key ]['sibooking-to']   = $end;
		}
		$messages = array_values( array_unique( array_column( CartAvailability::problems( $cart ), 'message' ) ) );
		$priced   = $messages ? [] : self::priced( $cart, array_keys( $lines ) );
		if ( $messages || null === $priced ) {
			$cart->cart_contents = $before;
			array_unshift( $messages, __( 'Those dates do not work for every rental, so nothing changed.', 'sales-igniter-rentals-bookings-lite' ) );
			return $messages;
		}
		$cart->cart_contents = array_replace( $cart->cart_contents, $priced );
		$cart->calculate_totals();
		( new DatesCart() )->set_global_dates( ...self::window( reset( $lines ), $from, $to, $fromTime, $toTime ) );
		return [];
	}

	/**
	 * The lines as the next page's restore of the cart will make them: a line gets its price there
	 * and at add to cart, so a move on its own would total the old dates until the next page.
	 *
	 * @param \WC_Cart $cart
	 * @param string[] $keys
	 * @return array[]|null key => cart item; null when a line has no price on these dates
	 */
	private static function priced( $cart, array $keys ) {
		$out = [];
		foreach ( $keys as $key ) {
			$item    = $cart->cart_contents[ $key ];
			$product = wc_get_product( ! empty( $item['variation_id'] ) ? $item['variation_id'] : $item['product_id'] );
			if ( ! $product ) {
				return null;
			}
			unset( $item['data'] );
			$line = apply_filters( 'woocommerce_get_cart_item_from_session', array_merge( $item, [ 'data' => $product ] ), $item, $key ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own hook, applied as WooCommerce applies it to a cart line
			if ( ! empty( $line['_sibooking_unpriceable'] ) ) {
				return null;
			}
			$out[ $key ] = $line;
		}
		return $out;
	}

	/**
	 * A line's window on the new days, as the product page's form would put it in the cart.
	 *
	 * @param array  $item     the cart item
	 * @param string $from     Y-m-d
	 * @param string $to       Y-m-d
	 * @param string $fromTime HH:mm or ''
	 * @param string $toTime   HH:mm or ''
	 * @return string[] [ start, end ]
	 */
	private static function window( array $item, $from, $to, $fromTime, $toTime ) {
		$type = (string) get_post_meta( \Sibooking\Model\PricingSubject::of( (int) ( $item['product_id'] ?? 0 ) ), 'sibooking_rental_type', true );
		if ( ! RentalTypes::usesTime( $type ) ) {
			return DatesCart::rentalWindow( $from, $to );
		}
		return DatesCart::rentalWindow(
			$from,
			$to,
			'' !== $fromTime ? $fromTime : substr( (string) $item['sibooking-from'], 11, 5 ),
			'' !== $toTime ? $toTime : substr( (string) $item['sibooking-to'], 11, 5 )
		);
	}
}
