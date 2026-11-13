<?php

namespace Sibooking\Model;

/**
 * "Remember dates between products" (Rentals > Settings > Bookings, on by default).
 *
 * On (the default, and how every store worked before 1.0.26): the dates and the party of the
 * last add to cart, or of a range finished on a product page, become the shop's. The next
 * product page opens on them and a shop page's Reserve button adds with them, until the
 * shopper picks others.
 *
 * Off:
 * - nothing is remembered from a product page or an add to cart (DatesCart::set_global_dates()
 *   and the party write after an add to cart do nothing);
 * - product pages open with no dates and no party picked, and a Reserve button opens the
 *   product: the session's dates and party are read only when the shopper chose them (below);
 * - when the cart is emptied, or loses its last rental line, the dates, the party and this
 *   mark are cleared (forget(), from Includes\RememberDatesCart), and an add-on clears what it
 *   remembers with them on `sibooking_remembered_dates_cleared`.
 *
 * An explicit choice still works while the setting is off, for that visit:
 * - SHOP: the shop-wide date widget ([sibooking_calendar_widget], and the order screen's
 *   "Dates for items you add"), a date search, or a plugin's Api::rememberDates(). Every
 *   product page and Reserve button uses those dates.
 * - A product id: a link to a product that carries dates (?sib_from=&sib_to=, LinkDates).
 *   That product's page opens on them; other products open with nothing picked.
 * A party is a choice when a search remembered it (Guests::SOURCE_KEY is not SOURCE_CART).
 *
 * "That visit", in code: the choice is the session's `fromdate` / `todate` plus CHOSEN (its
 * scope). It holds until the cart is emptied or loses its last rental line, until another
 * choice replaces it, or until the shopper's WooCommerce session ends (WooCommerce's own
 * expiry, about two days without a visit, or logging out): the life of the shopper's cart.
 * Dates whose start has passed are never offered (the picker and the date search drop them).
 *
 * Every session write says what it is: a choice sets CHOSEN, a remembered range (an add to
 * cart, a finished range, Change dates for all) clears it. So a store that switches the setting
 * off mid-visit does not carry dates its shoppers' sessions remembered before the switch.
 *
 * Off does not undo "Every rental in an order uses the same dates": the cart's dates hold the
 * picker while the cart has rental lines (Model\SameDates reads the lines, not the session);
 * once the cart is empty, the clearing above applies.
 *
 * No init(): InitLoader skips it.
 */
final class RememberDates {

	const OPTION = 'sibooking_remember_dates';

	/** Session key: the session's dates are a choice of this visit, with its scope (SHOP or a product id). */
	const CHOSEN = 'sib_dates_chosen';

	/** The scope of a shop-wide choice (the widget, a search, Api::rememberDates()). */
	const SHOP = 'shop';

	/**
	 * Whether the store remembers dates between products. A store that has not saved its
	 * settings since the setting arrived reads null: on, as before.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$value = Config::option( self::OPTION );
		return null === $value || '' === $value || (bool) $value;
	}

	/**
	 * Mark the session's dates as the shopper's own choice (see the class note).
	 *
	 * @param \WC_Session|null $session
	 * @param string|int       $scope SHOP, or the product a dated link opened
	 */
	public static function choose( $session, $scope = self::SHOP ) {
		if ( $session ) {
			$session->set( self::CHOSEN, self::SHOP === $scope ? self::SHOP : (int) $scope );
		}
	}

	/**
	 * The session's dates were remembered rather than chosen (an add to cart, a finished range).
	 *
	 * @param \WC_Session|null $session
	 */
	public static function remembered( $session ) {
		if ( $session && null !== $session->get( self::CHOSEN ) ) {
			$session->set( self::CHOSEN, null );
		}
	}

	/**
	 * The scope of the choice the session's dates are: SHOP, a product id, or null when they were
	 * remembered (or there are none).
	 *
	 * @return string|int|null
	 */
	public static function chosen() {
		$session = self::session();
		$scope   = $session ? $session->get( self::CHOSEN ) : null;
		if ( self::SHOP === $scope ) {
			return self::SHOP;
		}
		return is_numeric( $scope ) && (int) $scope > 0 ? (int) $scope : null;
	}

	/**
	 * Whether the session's dates may pre-fill this product's picker, or be used by an add to cart
	 * that posts none. On: always. Off: only a choice of this visit, and a dated link's only on
	 * its own product.
	 *
	 * @param int $productId the product (or variation) asking; 0 for the shop-wide widget, a shop page
	 * @return bool
	 */
	public static function usable( $productId = 0 ) {
		if ( self::enabled() ) {
			return true;
		}
		$scope = self::chosen();
		if ( self::SHOP === $scope ) {
			return true;
		}
		$productId = (int) $productId;
		return null !== $scope && $productId > 0 && ( $scope === $productId || $scope === (int) PricingSubject::of( $productId ) );
	}

	/**
	 * Whether a remembered party may pre-fill the guest steppers. Off: only a searched one, never
	 * the party of the last add to cart.
	 *
	 * @param mixed $remembered the session's Guests::SESSION_KEY value
	 * @return bool
	 */
	public static function partyUsable( $remembered ) {
		if ( ! is_array( $remembered ) || ! $remembered ) {
			return false;
		}
		return self::enabled() || Guests::SOURCE_CART !== ( $remembered[ Guests::SOURCE_KEY ] ?? '' );
	}

	/**
	 * Forget the visitor's remembered dates, party and choice (the setting is off and the cart was
	 * emptied, or lost its last rental line). Nothing to do without a shopper session.
	 */
	public static function forget() {
		$session = self::session();
		if ( ! $session ) {
			return;
		}
		foreach ( [ 'fromdate', 'todate', Guests::SESSION_KEY, self::CHOSEN ] as $key ) {
			if ( null !== $session->get( $key ) ) {
				$session->set( $key, null );
			}
		}
		/**
		 * The visitor's remembered dates and party were just cleared: "Remember dates between
		 * products" is off, and the cart was emptied or lost its last rental line. An add-on clears
		 * what it remembers with them (a postcode, a searched length, ...).
		 *
		 * @since 1.0.26
		 */
		do_action( 'sibooking_remembered_dates_cleared' );
	}

	/** @return \WC_Session|null WooCommerce's shopper session; none in wp-admin, the REST API, cron and WP-CLI */
	private static function session() {
		return function_exists( 'WC' ) && WC()->session ? WC()->session : null;
	}
}
