<?php

namespace Sibooking\Model;

/**
 * "Every rental in an order uses the same dates" (Rentals > Settings > Calendar). On for a new store, off
 * for a store that ran an earlier version (seed()).
 *
 * Party and event shops rent everything for one event. With the setting on, the first rental's
 * dates are the cart's: the date picker of the next rental opens locked on them, add to cart and
 * checkout refuse other dates (Includes\SameDatesCart), and "Change dates for all" moves every
 * line together. This class answers the questions; it hooks nothing.
 *
 * Dates compare by day. Two lines with the same days and different times of day are the same
 * dates: the times belong to each rental's own pick-up and return.
 *
 * Lines the rule does not cover: a purchase of a bookable product (no dates), and a rental whose
 * end is worked out rather than chosen (a fixed length, a departure, a subscription): its end
 * could never match. `sibooking_same_dates_line` leaves out others.
 *
 * No init(): InitLoader skips it.
 */
final class SameDates {

	const OPTION = 'sibooking_same_dates_per_order';

	/** OPTION's field key (Model/ACF/group_61d2ba5188b94.json): ACF keeps it beside a saved value. */
	const FIELD_KEY = 'field_68f6a00000042';

	/**
	 * The setting's first value, written once: on for a new store, off for a store
	 * that ran an earlier version, so it keeps working as it did. A saved value is never touched, so
	 * this cannot flip a store later. Runs at activation and on the first load of a new version
	 * (ActivateDeactivate), before either writes the stamps freshInstall() reads.
	 *
	 * @return bool true when it wrote the value
	 */
	public static function seed() {
		if ( false !== get_option( 'options_' . self::OPTION, false ) ) {
			return false;
		}
		add_option( '_options_' . self::OPTION, self::FIELD_KEY );
		return add_option( 'options_' . self::OPTION, self::freshInstall() ? '1' : '0' );
	}

	/**
	 * Whether no version of the plugin has run on this site: no tables stamp, no reminder queue
	 * stamp, no upgrade step recorded.
	 *
	 * @return bool
	 */
	public static function freshInstall() {
		foreach ( [ 'sibooking_db_version', \Sibooking\Model\Reminders\Store::OPTION_DB_VERSION, Migrations::STATE_PREFIX . 'lite' ] as $name ) {
			if ( false !== get_option( $name, false ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * One more sentence after a refusal of this rule on the storefront, for a logged-in user who
	 * can change the store's settings: where the setting is. Shoppers get ''.
	 * A link in a page's notice; plain words in a REST request (the Store API strips tags, and the
	 * block cart and checkout print its messages as text).
	 *
	 * @param bool|null $html null: a link unless this is a REST request
	 * @return string '' or a sentence that starts with a space
	 */
	public static function adminHint( $html = null ) {
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() || ! Capabilities::can( Capabilities::CONFIGURE ) ) {
			return '';
		}
		if ( null === $html ) {
			$html = ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
		}
		$where = __( 'Rentals > Settings > Calendar', 'sales-igniter-rentals-bookings-lite' );
		$place = $html ? '<a href="' . esc_url( self::settingsUrl() ) . '">' . esc_html( $where ) . '</a>' : $where;
		return ' ' . sprintf(
			/* translators: %s: where the setting is, "Rentals > Settings > Calendar" (a link on a page) */
			__( 'Store admin: this comes from "Every rental in an order uses the same dates" in %s.', 'sales-igniter-rentals-bookings-lite' ),
			$place
		);
	}

	/** The settings page on the Calendar tab, with the setting marked. */
	public static function settingsUrl() {
		return admin_url( 'admin.php?page=sibooking-settings&sib_tab=calendar&sib_field=' . self::FIELD_KEY );
	}

	/** Whether the store asked for one set of dates per order. */
	public static function enabled() {
		return (bool) Config::option( self::OPTION );
	}

	/**
	 * Whether the shopper chooses both ends of this product's rentals, so the rule can apply.
	 *
	 * @param int $productId a product or a variation
	 * @return bool
	 */
	public static function choosesEnd( $productId ) {
		$settingsId = PricingSubject::of( (int) $productId );
		return in_array( (string) get_post_meta( $settingsId, 'sibooking_rental_type', true ), [ '', 'date', 'datetime' ], true );
	}

	/**
	 * The cart lines the rule covers.
	 *
	 * @param \WC_Cart $cart
	 * @return array<string,array> the cart items, by their key
	 */
	public static function lines( $cart ) {
		$lines = [];
		foreach ( (array) $cart->get_cart() as $key => $item ) {
			if ( empty( $item['sibooking-from'] ) || empty( $item['sibooking-to'] ) || ! empty( $item['_sibooking-isbookingpurchase'] ) ) {
				continue;
			}
			$covered = self::choosesEnd( (int) ( $item['product_id'] ?? 0 ) );
			/**
			 * Whether "Every rental in an order uses the same dates" covers this cart line. An
			 * add-on whose line keeps dates of its own answers false.
			 *
			 * @since 1.0.23
			 *
			 * @param bool  $covered
			 * @param array $item the cart item
			 */
			if ( apply_filters( 'sibooking_same_dates_line', $covered, $item ) ) {
				$lines[ $key ] = $item;
			}
		}
		return $lines;
	}

	/**
	 * The cart's dates: the first covered line's.
	 *
	 * @param \WC_Cart $cart
	 * @return string[]|null [ start, end ], or null when no line sets them
	 */
	public static function ofCart( $cart ) {
		$lines = self::lines( $cart );
		$first = reset( $lines );
		return $first ? [ (string) $first['sibooking-from'], (string) $first['sibooking-to'] ] : null;
	}

	/**
	 * Whether two rentals run on the same days.
	 *
	 * @param string[] $one [ start, end ]
	 * @param string[] $two [ start, end ]
	 * @return bool
	 */
	public static function same( array $one, array $two ) {
		return self::day( $one[0] ?? '' ) === self::day( $two[0] ?? '' ) && self::day( $one[1] ?? '' ) === self::day( $two[1] ?? '' );
	}

	/**
	 * The covered lines, when they do not all run on the same days.
	 *
	 * @param \WC_Cart $cart
	 * @return array<string,array> the cart items by key; empty when the dates agree
	 */
	public static function mixed( $cart ) {
		$lines = self::lines( $cart );
		$first = self::ofCart( $cart );
		foreach ( $lines as $item ) {
			if ( ! self::same( $first, [ (string) $item['sibooking-from'], (string) $item['sibooking-to'] ] ) ) {
				return $lines;
			}
		}
		return [];
	}

	/**
	 * What the date picker needs to lock this product on the cart's dates.
	 *
	 * @param int         $productId the picker's product; 0 for the shop-wide widget
	 * @param string|null $display   'global', 'grouped' or null (a product page)
	 * @return array{from: string, to: string, fromDay: string, toDay: string, label: string}|null
	 *               null when the picker is free: the setting is off, the cart has no dates yet,
	 *               or the shopper does not choose this product's end
	 */
	public static function forPicker( $productId = 0, $display = null ) {
		if ( ! self::enabled() || ! function_exists( 'WC' ) || ! WC() || ! WC()->cart ) {
			return null;
		}
		if ( $productId && 'global' !== $display && ! self::choosesEnd( (int) $productId ) ) {
			return null;
		}
		$dates = self::ofCart( WC()->cart );
		if ( ! $dates ) {
			return null;
		}
		return [
			'from'    => $dates[0],
			'to'      => $dates[1],
			'fromDay' => self::day( $dates[0] ),
			'toDay'   => self::day( $dates[1] ),
			'label'   => self::label( $dates ),
		];
	}

	/**
	 * The days of a rental in words: "November 10, 2026 to November 12, 2026", or one day.
	 *
	 * @param string[] $dates [ start, end ]
	 * @return string
	 */
	public static function label( array $dates ) {
		$start = self::dayInWords( $dates[0] ?? '' );
		$end   = self::dayInWords( $dates[1] ?? '' );
		if ( $start === $end ) {
			return $start;
		}
		/* translators: 1: the first day of a rental, 2: the last day */
		return sprintf( __( '%1$s to %2$s', 'sales-igniter-rentals-bookings-lite' ), $start, $end );
	}

	/** The Y-m-d of a stored date or date and time. */
	private static function day( $value ) {
		return substr( (string) $value, 0, 10 );
	}

	private static function dayInWords( $value ) {
		return (string) UtilityDate::localizeDate( self::day( $value ) );
	}
}
