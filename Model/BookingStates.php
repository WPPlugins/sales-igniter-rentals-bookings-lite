<?php

namespace Sibooking\Model;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The states a booking can be in: the pill on the Bookings list (and on any other
 * plugin's screen that lists bookings, through Admin\Ui\Format::booking_state()), the
 * list's filters and its legend, and the marks on the Bookings Calendar.
 *
 * This plugin's states come from the dates, except the first:
 *
 *   released  no longer holds stock: its order was cancelled, refunded or failed, or its
 *             line was taken off the order or released from Rentals > Bookings
 *             (is_booked 0 or delete_status 1)   filter "Released" (1.0.26)
 *   upcoming  starts later                       filter "Upcoming"
 *   out       started and not ended ("In progress") filter "Out"
 *   past      ended                               no filter
 *
 * Until 1.0.26 a released booking showed "Upcoming" and was listed under Upcoming / Out.
 *
 * A plugin that knows more about a rental adds states of its own, or changes these,
 * through `sibooking_booking_states` (the same registry pattern as the rental types
 * and the report views). Nothing here reads anything but the dates.
 *
 * An entry, key => [
 *   label    string    the filter's and the legend's name
 *   pill     string    up | out | bad | done: the Admin\Ui\Format::pill() kind
 *   priority int       lower first: a booking's pill is the first state whose match()
 *                      answers
 *   match    callable  ( object $booking, int $now ): string|null, the pill's text for
 *                      this booking, or null when the state does not apply ($now is the
 *                      store's wall-clock time as a timestamp, Model\Clock::now())
 *   tab      bool      offered as a filter of the Bookings list
 *   dates    string    which bookings the filter lists by their dates: any | upcoming
 *                      (starts at or after now) | current (started, not ended) | past
 *                      (ended)
 *   booked   string    which bookings the filter lists by whether they hold stock: any
 *                      (default) | live (is_booked 1 and delete_status 0) | released
 *                      (the others); since 1.0.26
 *   ids      callable|null ( string $now ): array, narrowing the filter by booking id
 *                      ($now is 'Y-m-d H:i:s' site time): `in` (only these), `not_in`
 *                      (none of these), `or_in` (these as well, whatever their dates)
 *   calendar array|null a mark on the Bookings Calendar's day cells: [
 *                        counts   callable ( string $from, string $to, int[]|null $productIds,
 *                                 int[]|null $categoryIds, string $now ): array Y-m-d => units
 *                        row      callable ( object $booking, string $now ): bool, whether a
 *                                 booking in the day's list is tagged with this state
 *                        symbol   string, the mark's glyph
 *                        css      string, the mark's class
 *                        word     string, what the units are, for screen readers
 *                        due      bool, the day list shows the booking's end date
 *                      ]
 * ]
 *
 * No init(): InitLoader skips it.
 */
final class BookingStates {

	/** dates => the code filtered() switches on */
	const DATES = [ 'any' => 0, 'upcoming' => 1, 'current' => 2, 'past' => 3 ];

	/** booked => the code filtered() switches on */
	const BOOKED = [ 'any' => 0, 'live' => 1, 'released' => 2 ];

	/**
	 * Whether a booking no longer holds stock: its order is in a released status (is_booked 0),
	 * or its line was taken off the order or released by hand (delete_status 1). A row without
	 * those columns counts as live.
	 *
	 * @param object $booking a bookings-table row
	 * @return bool
	 */
	public static function isReleased( $booking ) {
		return ( isset( $booking->is_booked ) && 0 === (int) $booking->is_booked )
			|| ( isset( $booking->delete_status ) && 1 === (int) $booking->delete_status );
	}

	/**
	 * Every state, in the registry's order (the list's filters and legend read in it).
	 *
	 * @return array<string, array> key => entry, every key of an entry present
	 */
	public static function all() {
		$states = self::own();

		/**
		 * The booking states: the Bookings list's pills, filters and legend, and the
		 * Bookings Calendar's marks. See Model\BookingStates for an entry's keys; a plugin
		 * adds states or changes these.
		 *
		 * @since 1.0.9
		 *
		 * @param array $states key => entry
		 */
		$filtered = apply_filters( 'sibooking_booking_states', $states );
		$out      = [];
		foreach ( is_array( $filtered ) ? $filtered : [] as $key => $def ) {
			$def = self::entry( $key, $def );
			if ( $def ) {
				$out[ $key ] = $def;
			}
		}
		// this plugin's own states stay whatever a filter answered
		foreach ( $states as $key => $def ) {
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = self::entry( $key, $def );
			}
		}
		// Released is the last filter of the list (its pill comes first by priority): the
		// other plugins' filters keep their places after Upcoming and Out
		$released = $out['released'];
		unset( $out['released'] );
		$out['released'] = $released;
		return $out;
	}

	/**
	 * This plugin's own states, from the dates alone.
	 *
	 * @return array<string, array>
	 */
	public static function own() {
		return [
			// first in priority, whatever the dates: a released booking is never "Upcoming" (and
			// last of the list's filters, see all())
			'released' => [
				'label'    => __( 'Released', 'sales-igniter-rentals-bookings-lite' ),
				'pill'     => 'done',
				'priority' => -10,
				'match'    => static function ( $booking ) {
					return self::isReleased( $booking ) ? __( 'Released', 'sales-igniter-rentals-bookings-lite' ) : null;
				},
				'tab'      => true,
				'dates'    => 'any',
				'booked'   => 'released',
			],
			'upcoming' => [
				'label'    => __( 'Upcoming', 'sales-igniter-rentals-bookings-lite' ),
				'pill'     => 'up',
				'priority' => 30,
				'match'    => static function ( $booking, $now ) {
					return strtotime( (string) $booking->start_datetime ) >= $now ? __( 'Upcoming', 'sales-igniter-rentals-bookings-lite' ) : null;
				},
				'tab'      => true,
				'dates'    => 'upcoming',
				'booked'   => 'live',
			],
			'out'      => [
				'label'    => __( 'Out', 'sales-igniter-rentals-bookings-lite' ),
				'pill'     => 'out',
				'priority' => 20,
				'match'    => static function ( $booking, $now ) {
					return strtotime( (string) $booking->start_datetime ) < $now && strtotime( (string) $booking->end_datetime ) >= $now
						? __( 'In progress', 'sales-igniter-rentals-bookings-lite' )
						: null;
				},
				'tab'      => true,
				'dates'    => 'current',
				'booked'   => 'live',
			],
			'past'     => [
				'label'    => __( 'Past', 'sales-igniter-rentals-bookings-lite' ),
				'pill'     => 'done',
				'priority' => 25,
				'match'    => static function ( $booking, $now ) {
					return strtotime( (string) $booking->end_datetime ) < $now ? __( 'Past', 'sales-igniter-rentals-bookings-lite' ) : null;
				},
				'tab'      => false,
				'dates'    => 'past',
				'booked'   => 'live',
			],
		];
	}

	/**
	 * Every state, lowest priority first: the order a booking's pill is decided in.
	 *
	 * @return array<string, array>
	 */
	public static function byPriority() {
		$all = self::all();
		uasort( $all, static function ( $a, $b ) {
			return $a['priority'] <=> $b['priority'];
		} );
		return $all;
	}

	/**
	 * One entry with every key present, or null when it is not usable.
	 *
	 * @param mixed $key
	 * @param mixed $def
	 * @return array|null
	 */
	private static function entry( $key, $def ) {
		if ( ! is_string( $key ) || ! preg_match( '/^[a-z][a-z0-9_]*$/', $key ) || ! is_array( $def ) || empty( $def['label'] ) || ! isset( $def['match'] ) || ! is_callable( $def['match'] ) ) {
			return null;
		}
		$calendar = null;
		if ( isset( $def['calendar'] ) && is_array( $def['calendar'] ) && isset( $def['calendar']['counts'] ) && is_callable( $def['calendar']['counts'] ) ) {
			$calendar = [
				'counts' => $def['calendar']['counts'],
				'row'    => isset( $def['calendar']['row'] ) && is_callable( $def['calendar']['row'] ) ? $def['calendar']['row'] : null,
				'symbol' => isset( $def['calendar']['symbol'] ) ? (string) $def['calendar']['symbol'] : '',
				'css'    => isset( $def['calendar']['css'] ) ? sanitize_html_class( (string) $def['calendar']['css'] ) : '',
				'word'   => isset( $def['calendar']['word'] ) ? (string) $def['calendar']['word'] : (string) $def['label'],
				'due'    => ! empty( $def['calendar']['due'] ),
			];
		}
		return [
			'label'    => (string) $def['label'],
			'pill'     => isset( $def['pill'] ) && in_array( $def['pill'], [ 'ok', 'up', 'out', 'bad', 'done' ], true ) ? $def['pill'] : 'done',
			'priority' => isset( $def['priority'] ) ? (int) $def['priority'] : 50,
			'match'    => $def['match'],
			'tab'      => ! empty( $def['tab'] ),
			'dates'    => isset( $def['dates'] ) && isset( self::DATES[ $def['dates'] ] ) ? $def['dates'] : 'any',
			'booked'   => isset( $def['booked'] ) && is_string( $def['booked'] ) && isset( self::BOOKED[ $def['booked'] ] ) ? $def['booked'] : 'any',
			'ids'      => isset( $def['ids'] ) && is_callable( $def['ids'] ) ? $def['ids'] : null,
			'calendar' => $calendar,
		];
	}

	/**
	 * The states the Bookings list offers as filters.
	 *
	 * @return array<string, array{label: string, pill: string}>
	 */
	public static function tabs() {
		$out = [];
		foreach ( self::all() as $key => $def ) {
			if ( $def['tab'] ) {
				$out[ $key ] = [ 'label' => $def['label'], 'pill' => $def['pill'] ];
			}
		}
		return $out;
	}

	/**
	 * The states that mark the Bookings Calendar.
	 *
	 * @return array<string, array> key => entry (with its calendar)
	 */
	public static function calendar() {
		return array_filter( self::all(), static function ( $def ) {
			return null !== $def['calendar'];
		} );
	}

	/**
	 * A booking's state: [ pill kind, text ].
	 *
	 * @param object   $booking a bookings-table row
	 * @param int|null $now     site time as a timestamp (default now)
	 * @return array{0: string, 1: string}
	 */
	public static function of( $booking, $now = null ) {
		// the store's wall-clock time, compared with the site-time datetimes of the bookings table
		$now = null === $now ? Clock::now()->getTimestamp() : (int) $now;
		foreach ( self::byPriority() as $def ) {
			$text = call_user_func( $def['match'], $booking, $now );
			if ( is_string( $text ) && '' !== $text ) {
				return [ $def['pill'], $text ];
			}
		}
		return [ 'up', __( 'Upcoming', 'sales-igniter-rentals-bookings-lite' ) ];
	}

	/**
	 * What filtered() needs for a state filter, in its placeholder order: the state key
	 * ('' = no filter), the dates code, the booked code and the three id lists with their
	 * switches.
	 *
	 * @param string $state
	 * @param string $now   'Y-m-d H:i:s' site time
	 * @return array{state: string, dates: int, booked: int, in: array, not_in: array, or_in: array}
	 *         each list [ int $on, int[] $ids ], the ids at least [ 0 ] so IN () is valid SQL
	 */
	public static function filter( $state, $now ) {
		$off = [ 0, [ 0 ] ];
		$all = self::all();
		if ( ! is_string( $state ) || '' === $state || ! isset( $all[ $state ] ) || ! $all[ $state ]['tab'] ) {
			return [ 'state' => '', 'dates' => 0, 'booked' => 0, 'in' => $off, 'not_in' => $off, 'or_in' => $off ];
		}
		$def   = $all[ $state ];
		$lists = $def['ids'] ? call_user_func( $def['ids'], $now ) : null;
		$list  = static function ( $key ) use ( $lists, $off ) {
			if ( ! is_array( $lists ) || ! isset( $lists[ $key ] ) || ! is_array( $lists[ $key ] ) ) {
				return $off;
			}
			$ids = array_values( array_unique( array_filter( array_map( 'intval', $lists[ $key ] ) ) ) );
			return [ 1, $ids ?: [ 0 ] ];
		};
		$orIn = $list( 'or_in' );
		if ( [ 0 ] === $orIn[1] ) {
			// "these as well" with none adds nothing
			$orIn = $off;
		}
		return [ 'state' => $state, 'dates' => self::DATES[ $def['dates'] ], 'booked' => self::BOOKED[ $def['booked'] ], 'in' => $list( 'in' ), 'not_in' => $list( 'not_in' ), 'or_in' => $orIn ];
	}
}
