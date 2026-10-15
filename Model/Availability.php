<?php

namespace Sibooking\Model;

use Sibooking\Includes\Validation;
use Sibooking\Vendor\Carbon\Carbon;

/**
 * May this rental be booked? One answer on the server (review findings AVAIL-02 and AVAIL-03).
 *
 * The date rules used to be written out five times (add to cart, the whole-cart check, the
 * admin order editor, Regular's extensions and its REST API) and had drifted apart: an
 * extension checked only its new end day, REST checked stock only, and the minimum and
 * maximum length of a day or time rental was enforced only by the date picker. Every entry
 * point now asks check(), which returns the reasons a rental cannot be booked (an empty array
 * when it can), each with the message the shopper or the staff member sees.
 *
 * No init(): InitLoader skips it.
 */
final class Availability {

	/** The start is before the earliest start the product allows (its padding). */
	const TOO_EARLY = 'too_early';
	/** The start or the end falls on a closed day (or a start-only / end-only closure). */
	const CLOSED = 'closed';
	/** A stay of nights with no night in it. */
	const NO_NIGHT = 'no_night';
	/** Shorter than the minimum rental length (or stay). */
	const TOO_SHORT = 'too_short';
	/** Longer than the maximum rental length (or stay). */
	const TOO_LONG = 'too_long';
	/** Not enough units free for the buffered window. */
	const STOCK = 'stock';

	/**
	 * @param int    $productId the product whose rules apply (a variation's parent)
	 * @param string $start     Y-m-d, or Y-m-d H:i[:s] for a timed rental
	 * @param string $end       the same; a date-only end means the end of that day
	 * @param int    $qty       units
	 * @param array  $context {
	 *     @type string     $source         'cart' | 'cart_check' | 'admin' | 'extension' | 'rest' | 'search' (for filters)
	 *     @type string[]   $skip           reasons not to check here (the admin editor skips too_early;
	 *                                      the whole-cart check counts stock across lines itself)
	 *     @type bool|null  $nightly        the rule the line runs under (Model\Stay); default the product's
	 *     @type bool|null  $returnDayFree  whether the line runs under "Days: can go out again on the return
	 *                                      day" (Includes\Order::lineReturnDayFree()); default the product's
	 *     @type int        $stock_id       the pool: a variation with its own stock (default the product)
	 *     @type int[]      $exclude_orders orders whose rows do not count (the order being edited...)
	 *     @type int        $exclude_booking a booking row that does not count (the one being extended)
	 *     @type mixed      $line           cart item or order line, for `sibooking_end_datetime_for_buffer`
	 *     @type array|null $cart_item_data at add to cart: the Store API's cart item data (an add-on's
	 *                                      choice for the line, as its add-item request set it); null
	 *                                      from the product form, whose fields are in the request (1.0.17)
	 *     @type callable   $stock_message  fn( int $available ): string, the shortage message
	 * }
	 * @return string[] reason => message; empty when the rental can be booked
	 */
	public static function check( $productId, $start, $end, $qty = 1, array $context = [] ) {
		$stockId   = (int) $productId;
		// the rules are the product's settings: a variation's parent (AVAIL-01); the stock is the pool's
		$productId = PricingSubject::of( (int) $productId );
		if ( empty( $context['stock_id'] ) && $stockId !== $productId ) {
			$context['stock_id'] = $stockId;
		}
		$skip      = array_flip( (array) ( $context['skip'] ?? [] ) );
		$reasons   = [];

		if ( ! isset( $skip[ self::TOO_EARLY ] ) && self::tooEarly( $productId, $start ) ) {
			$reasons[ self::TOO_EARLY ] = __( 'The start date is too early', 'sales-igniter-rentals-bookings-lite' );
		}
		if ( ! isset( $skip[ self::CLOSED ] ) && self::closed( $productId, $start, $end ) ) {
			$reasons[ self::CLOSED ] = __( 'The start or end date is disabled', 'sales-igniter-rentals-bookings-lite' );
		}
		$reasons += self::length( $productId, $start, $end, $context, $skip );

		if ( ! isset( $skip[ self::STOCK ] ) && ! isset( $reasons[ self::NO_NIGHT ] ) ) {
			$available = self::available( $productId, $start, $end, $context );
			if ( $available < (int) $qty ) {
				$reasons[ self::STOCK ] = isset( $context['stock_message'] ) && is_callable( $context['stock_message'] )
					? (string) call_user_func( $context['stock_message'], $available )
					: __( 'Not enough inventory for the dates selected', 'sales-igniter-rentals-bookings-lite' );
			}
		}

		/**
		 * The reasons a rental cannot be booked, as every entry point sees them (add to cart, the
		 * whole-cart check, the admin order editor, extensions, the REST API). Add a reason to
		 * refuse a rental everywhere at once; remove one to allow it.
		 *
		 * @since 1.0.13
		 * @param string[] $reasons   reason => message; empty = bookable
		 * @param int      $productId
		 * @param string   $start
		 * @param string   $end
		 * @param int      $qty
		 * @param array    $context   see Model\Availability::check()
		 */
		return (array) apply_filters( 'sibooking_availability_reasons', $reasons, $productId, $start, $end, (int) $qty, $context );
	}

	/** Units free for the window a booking of these dates holds (buffers included). */
	public static function available( $productId, $start, $end, array $context = [] ) {
		$stay = array_key_exists( 'nightly', $context ) && null !== $context['nightly'] ? [ 'nightly' => (bool) $context['nightly'] ] : [];
		if ( array_key_exists( 'returnDayFree', $context ) && null !== $context['returnDayFree'] ) {
			$stay['returnDayFree'] = (bool) $context['returnDayFree'];
		}
		if ( isset( $context['source'] ) ) {
			// for `sibooking_handover_window`: who is asking (the window itself does not depend on it)
			$stay['source'] = (string) $context['source'];
		}
		[ $from, $to ] = Validation::bufferedWindow( $productId, $start, $end, $context['line'] ?? null, $stay );
		$stockId = (int) ( $context['stock_id'] ?? 0 ) > 0 ? (int) $context['stock_id'] : (int) $productId;
		$exclude = array_map( 'intval', (array) ( $context['exclude_orders'] ?? [] ) );
		if ( ! empty( $context['exclude_booking'] ) ) {
			return (int) ( new Inventory() )->getAvailableQuantity( $stockId, $from, $to, $exclude, (int) $context['exclude_booking'] );
		}
		return (int) ( new Inventory() )->getAvailableQuantity( $stockId, $from, $to, $exclude );
	}

	/**
	 * Before the earliest start (CalendarConfig::getEarliestStart(): the padding and, since
	 * 1.0.13, the new rental's own Turnover Before, both counted from now; a date-only start
	 * compares days).
	 */
	public static function tooEarly( $productId, $start ) {
		try {
			$startAt = new Carbon( $start );
			$minDate = new Carbon( ( new CalendarConfig() )->getEarliestStart( $productId ) );
		} catch ( \Throwable $e ) {
			return false;
		}
		if ( strpos( (string) $start, ' ' ) === false ) {
			$minDate = $minDate->startOfDay();
		}
		return $startAt->lessThan( $minDate );
	}

	/** A start or end on a closed day, or on a start-only / end-only closure. A rental may run through one. */
	public static function closed( $productId, $start, $end ) {
		$disabled  = new DisabledDates();
		$validator = new Validation();
		return $validator->validate_disabled_dates( [ $start, $end ], $productId, (array) $disabled->get_disabled_dates_by_product( $productId, true, 'both' ) )
			|| $validator->validate_disabled_dates( [ $start, $start ], $productId, (array) $disabled->get_disabled_dates_by_product( $productId, true, 'start' ) )
			|| $validator->validate_disabled_dates( [ $end, $end ], $productId, (array) $disabled->get_disabled_dates_by_product( $productId, true, 'end' ) );
	}

	/**
	 * The minimum and maximum length. A stay of nights counts nights (and needs one); a day or
	 * time rental counts from its start to its end (a date-only end is the end of that day),
	 * with two minutes' grace for a picker's 23:59.
	 *
	 * @return string[]
	 */
	private static function length( $productId, $start, $end, array $context, array $skip ) {
		$nightly = array_key_exists( 'nightly', $context ) && null !== $context['nightly'] ? (bool) $context['nightly'] : Stay::nightly( $productId );
		$config  = new CalendarConfig();
		$min     = (array) $config->getMinBookingLength( $productId );
		$max     = (array) $config->getMaxBookingLength( $productId );
		$out     = [];

		if ( $nightly ) {
			$nights = Stay::nights( $start, $end );
			if ( $nights < 1 ) {
				return [ self::NO_NIGHT => __( 'Choose at least one night: the check-out day must be after the check-in day.', 'sales-igniter-rentals-bookings-lite' ) ];
			}
			$minN = ! empty( $min['quantity'] ) ? Stay::wholeDays( $min['quantity'], $min['type'] ?? 'days' ) : 0;
			$maxN = ! empty( $max['quantity'] ) ? Stay::wholeDays( $max['quantity'], $max['type'] ?? 'days' ) : 0;
			if ( ! isset( $skip[ self::TOO_SHORT ] ) && $minN > 1 && $nights < $minN ) {
				/* translators: %d: nights */
				$out[ self::TOO_SHORT ] = sprintf( _n( 'The minimum stay is %d night.', 'The minimum stay is %d nights.', $minN, 'sales-igniter-rentals-bookings-lite' ), $minN );
			}
			if ( ! isset( $skip[ self::TOO_LONG ] ) && $maxN > 0 && $nights > $maxN ) {
				/* translators: %d: nights */
				$out[ self::TOO_LONG ] = sprintf( _n( 'The maximum stay is %d night.', 'The maximum stay is %d nights.', $maxN, 'sales-igniter-rentals-bookings-lite' ), $maxN );
			}
			return $out;
		}

		/**
		 * Whether the server enforces the minimum and maximum length of a day or time rental
		 * (review finding AVAIL-03; before 1.0.13 only the date picker did). Return false for a
		 * line whose length is set elsewhere, e.g. a subscription's first period.
		 *
		 * @since 1.0.13
		 * @param bool  $enforce
		 * @param int   $productId
		 * @param array $context see Model\Availability::check()
		 */
		if ( ! apply_filters( 'sibooking_enforce_rental_length', true, $productId, $context ) ) {
			return [];
		}
		try {
			$from = new Carbon( $start );
			$to   = new Carbon( $end );
		} catch ( \Throwable $e ) {
			return [];
		}
		if ( ! RentalTypes::usesTime( RentalTypes::of( $productId ) ) ) {
			return self::dayLength( $from, $to, $min, $max, $skip );
		}
		if ( ! isset( $skip[ self::TOO_SHORT ] ) && ! empty( $min['quantity'] ) && ! empty( $min['type'] ) ) {
			$minEnd = Utility::addCarbonInterval( $from->copy(), $min['quantity'], $min['type'] );
			if ( $to->lessThan( $minEnd->subMinutes( 2 ) ) ) {
				/* translators: 1: number, 2: unit (hours or days) */
				$out[ self::TOO_SHORT ] = sprintf( __( 'The minimum rental length is %1$s %2$s', 'sales-igniter-rentals-bookings-lite' ), $min['quantity'], $min['type'] );
			}
		}
		if ( ! isset( $skip[ self::TOO_LONG ] ) && ! empty( $max['quantity'] ) && ! empty( $max['type'] ) ) {
			$maxEnd = Utility::addCarbonInterval( $from->copy(), $max['quantity'], $max['type'] );
			if ( $to->greaterThan( $maxEnd->addMinutes( 2 ) ) ) {
				/* translators: 1: number, 2: unit (hours or days) */
				$out[ self::TOO_LONG ] = sprintf( __( 'The maximum rental length is %1$s %2$s', 'sales-igniter-rentals-bookings-lite' ), $max['quantity'], $max['type'] );
			}
		}
		return $out;
	}

	/**
	 * The length of a date rental, in whole days, the way the cart stores it
	 * (DatesCart::getDatesPostorGlobal()) and the date picker offers it: from the start day to
	 * the end day, and a same-day rental is one day. So a two-day minimum from the 11th first
	 * allows the 13th (the end calendar greys the 11th and the 12th), a three-day maximum allows
	 * up to the 14th, and an hourly minimum keeps the same-day return.
	 */
	private static function dayLength( Carbon $from, Carbon $to, array $min, array $max, array $skip ) {
		$out      = [];
		$startDay = $from->copy()->startOfDay();
		$endDay   = $to->copy()->startOfDay();
		$held     = $endDay->equalTo( $startDay ) ? $startDay->copy()->addDay() : $endDay;
		if ( ! isset( $skip[ self::TOO_SHORT ] ) && ! empty( $min['quantity'] ) && ! empty( $min['type'] ) ) {
			$minDay = Utility::addCarbonInterval( $startDay->copy(), $min['quantity'], $min['type'] )->startOfDay();
			if ( $held->lessThan( $minDay ) ) {
				/* translators: 1: number, 2: unit (hours or days) */
				$out[ self::TOO_SHORT ] = sprintf( __( 'The minimum rental length is %1$s %2$s', 'sales-igniter-rentals-bookings-lite' ), $min['quantity'], $min['type'] );
			}
		}
		if ( ! isset( $skip[ self::TOO_LONG ] ) && ! empty( $max['quantity'] ) && ! empty( $max['type'] ) ) {
			$maxDay = Utility::addCarbonInterval( $startDay->copy(), $max['quantity'], $max['type'] )->startOfDay();
			if ( $endDay->greaterThan( $maxDay ) ) {
				/* translators: 1: number, 2: unit (hours or days) */
				$out[ self::TOO_LONG ] = sprintf( __( 'The maximum rental length is %1$s %2$s', 'sales-igniter-rentals-bookings-lite' ), $max['quantity'], $max['type'] );
			}
		}
		return $out;
	}
}
