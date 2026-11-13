<?php

namespace Sibooking\Includes;

use Sibooking\Model\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A product link that carries dates: https://shop.example/product/kayak/?sib_from=2027-05-01&sib_to=2027-05-03
 * opens the product page with those dates (and `sib_qty` units) already picked. The AI connections'
 * booking link (start_booking) is such a link, and a shop can write them by hand in an email or a post.
 *
 * The dates go where an add to cart already leaves them, the visitor's WooCommerce session
 * (`fromdate` / `todate`, the window DatesCart stores), so the date picker pre-fills from them the way
 * it does after any add to cart, also on a cached page (sibooking-fresh.js asks for them). Nothing
 * is booked or held: the shopper still checks the dates, adds to the cart and pays.
 *
 * Read without a nonce on purpose: the link is meant to be shared, it is a public GET, and all it
 * changes is which dates this visitor's picker shows first. Dates that are not real, in the past or
 * in the wrong order are ignored.
 *
 * The dates are the shopper's choice for that product (Model\RememberDates, scope: the product's
 * id): with "Remember dates between products" off, this product's page still opens on them for the
 * rest of the visit, and the other products open with nothing picked.
 */
class LinkDates {

	/** Query args, the same names the shop's date search links use. */
	const ARG_FROM      = 'sib_from';
	const ARG_TO        = 'sib_to';
	const ARG_FROM_TIME = 'sib_from_time';
	const ARG_TO_TIME   = 'sib_to_time';
	const ARG_QTY       = 'sib_qty';

	public function init() {
		add_action( 'template_redirect', [ $this, 'remember' ], 5 );
		add_filter( 'woocommerce_quantity_input_args', [ $this, 'quantity' ], 10, 2 );
	}

	/** On a rental's product page, keep the link's dates for its picker. */
	public function remember() {
		if ( ! function_exists( 'is_product' ) || ! is_product() || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$range = self::fromRequest();
		if ( ! $range ) {
			return;
		}
		$product = wc_get_product( (int) get_queried_object_id() );
		if ( ! $product || ! self::rememberFor( $product, $range ) ) {
			return;
		}
		// the page shows this visitor's dates: never cache it for the next one
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant page-cache plugins read, not this plugin's own
		}
		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	/**
	 * Keep a range as this visitor's dates for a rental's picker: the window DatesCart stores, in
	 * the session keys an add to cart writes. False when the product is not a rental or there is
	 * no session.
	 *
	 * @param array{from: string, to: string, from_time: string, to_time: string} $range see range()
	 */
	public static function rememberFor( \WC_Product $product, array $range ) {
		if ( ! sibooking_is_booking( $product ) || ! function_exists( 'WC' ) || ! WC()->session ) {
			return false;
		}
		[ $start, $end ] = DatesCart::rentalWindow( $range['from'], $range['to'], $range['from_time'], $range['to_time'] );
		if ( ! WC()->session->has_session() && ! headers_sent() ) {
			// a guest with an empty cart has no session cookie yet; without one the dates are lost
			WC()->session->set_customer_session_cookie( true );
		}
		WC()->session->set( 'fromdate', $start );
		WC()->session->set( 'todate', $end );
		\Sibooking\Model\RememberDates::choose( WC()->session, (int) $product->get_id() );
		return true;
	}

	/** The link's quantity in the product page's quantity box (within its own limits). */
	public function quantity( $args, $product ) {
		if ( ! is_array( $args ) || ! function_exists( 'is_product' ) || ! is_product() || ! $product instanceof \WC_Product
			|| (int) $product->get_id() !== (int) get_queried_object_id() || ! sibooking_is_booking( $product ) ) {
			return $args;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a shared, read-only product link (see the class note)
		$qty = isset( $_GET[ self::ARG_QTY ] ) ? absint( wp_unslash( $_GET[ self::ARG_QTY ] ) ) : 0;
		if ( $qty < 1 || ! self::fromRequest() ) {
			return $args;
		}
		$max = isset( $args['max_value'] ) ? (int) $args['max_value'] : -1;
		$min = isset( $args['min_value'] ) ? (int) $args['min_value'] : 1;
		$args['input_value'] = max( $min, $max > 0 ? min( $max, $qty ) : $qty );
		return $args;
	}

	/**
	 * The link's range, or null when it carries none that can be booked from: real days (and
	 * times, both or neither), the start not before today, the end not before the start.
	 *
	 * @return array{from: string, to: string, from_time: string, to_time: string}|null
	 */
	public static function fromRequest() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a shared, read-only product link (see the class note)
		$from     = isset( $_GET[ self::ARG_FROM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::ARG_FROM ] ) ) : '';
		$to       = isset( $_GET[ self::ARG_TO ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::ARG_TO ] ) ) : '';
		$fromTime = isset( $_GET[ self::ARG_FROM_TIME ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::ARG_FROM_TIME ] ) ) : '';
		$toTime   = isset( $_GET[ self::ARG_TO_TIME ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::ARG_TO_TIME ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return self::range( $from, $to, $fromTime, $toTime );
	}

	/**
	 * A range from the link's four values, or null (see fromRequest()).
	 *
	 * @return array{from: string, to: string, from_time: string, to_time: string}|null
	 */
	public static function range( $from, $to, $fromTime = '', $toTime = '' ) {
		if ( ! self::day( $from ) || ! self::day( $to ) || $to < $from || $from < Clock::todayString() ) {
			return null;
		}
		$fromTime = (string) $fromTime;
		$toTime   = (string) $toTime;
		if ( ( '' === $fromTime ) !== ( '' === $toTime ) || ( '' !== $fromTime && ( ! self::time( $fromTime ) || ! self::time( $toTime ) ) ) ) {
			return null;
		}
		if ( '' !== $fromTime && $from . ' ' . $fromTime >= $to . ' ' . $toTime ) {
			return null;
		}
		return [ 'from' => $from, 'to' => $to, 'from_time' => $fromTime, 'to_time' => $toTime ];
	}

	private static function day( $value ) {
		return is_string( $value ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	private static function time( $value ) {
		return is_string( $value ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value );
	}
}
