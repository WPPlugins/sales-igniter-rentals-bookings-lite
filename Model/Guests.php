<?php

namespace Sibooking\Model;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Guests: a party size that is NOT the quantity.
 *
 * QUANTITY STAYS UNITS. Every availability, booking and send / return path counts
 * units of stock, and so does everything here: a product's guest mode only says how
 * a party turns into units.
 *
 *   off     no guests at all: no markup, no meta, no validation, the price unchanged
 *           (the default, and what a never-saved product reads as)
 *   unit    each unit holds up to `max` guests: a cottage that sleeps 4 (stock 1), a
 *           room type for 2 with 5 in stock (5 guests need 3 rooms), a private boat
 *   person  each guest takes one unit: seats on a cruise or a tour; the quantity is
 *           the number of seats and is set from the party, never typed
 *
 * One shape everywhere (cart item data, order item meta, the Store API, the quote):
 * `guests` (the number capacity is checked against), and with guest types
 * `adults`, `children`, `infants`, `pets`, where guests = adults + children.
 * The single stepper writes `guests` only.
 *
 * GUEST TYPES. A store asks for a single guest count, or for adults with children,
 * infants and / or pets (Rentals > Settings > Guests: `sibooking_guest_types_default`,
 * the age notes `sibooking_guest_note_*`, `sibooking_infants_take_seat`); a product
 * uses the store's types or its own (`sibooking_use_default_guest_types`,
 * `sibooking_guest_types`) and may limit infants and pets (`sibooking_infants_max`,
 * `sibooking_pets_max`: empty = no limit, 0 = not taken). A MISSING PRODUCT VALUE
 * MEANS "USE THE DEFAULT": get_field() answers null on a never-saved product, so
 * "use the store's types" is on unless it was saved off, and every limit is "none"
 * unless a number was saved. Infants who take a seat travel free (freeInfants()).
 *
 * Another plugin adds to a party's rows, reasons and price through the
 * `sibooking_guest_config`, `sibooking_guest_errors` and `sibooking_line_price`
 * filters (guest fees, child prices); nothing here checks for one.
 *
 * No init(): InitLoader skips it.
 */
class Guests {

	const MODE_OFF    = 'off';
	const MODE_UNIT   = 'unit';
	const MODE_PERSON = 'person';

	/** The value keys, in display order. */
	const KEYS = [ 'guests', 'adults', 'children', 'seniors', 'students', 'type1', 'type2', 'type3', 'infants', 'pets' ];

	/** The guest types a store or a product may ask for besides the adults. */
	const TYPES = [ 'children', 'infants', 'pets', 'seniors', 'students', 'type1', 'type2', 'type3' ];

	/** The types that are guests (they add up to `guests`): adults and these. */
	const COUNTED = [ 'adults', 'children', 'seniors', 'students', 'type1', 'type2', 'type3' ];

	/** The keys every party carries (the newer types only when non-zero). */
	const CLASSIC = [ 'guests', 'adults', 'children', 'infants', 'pets' ];

	/** The store's own named types (Rentals > Settings > Guests: a name and a note each). */
	const OWN = [ 'type1', 'type2', 'type3' ];

	/** Form / order-meta names: sibooking-guests, sibooking-adults, ... */
	const PREFIX = 'sibooking-';

	/** The session key a search or an add-to-cart remembers the party under (pre-fill only). */
	const SESSION_KEY = 'sib_guests';

	/**
	 * Where the remembered party came from, stored beside it: SOURCE_CART when the last
	 * add to cart wrote it. Absent means a search did (the add-on's GlobalDates), so the
	 * product page may say "You searched for ..." only then.
	 */
	const SOURCE_KEY  = '_source';
	const SOURCE_CART = 'cart';

	/**
	 * The product whose fields describe a line: a variation reads its parent's.
	 *
	 * @param int|string $productId
	 * @return int
	 */
	public static function fieldsId( $productId ) {
		return PricingSubject::of( $productId );
	}

	/** off | unit | person. A missing value (a never-saved product) is off. */
	public static function mode( $productId ) {
		$id = self::fieldsId( $productId );
		if ( ! $id || ! function_exists( 'get_field' ) ) {
			return self::MODE_OFF;
		}
		$mode = (string) \Sibooking\Model\Config::field( 'sibooking_guests_mode', $id );
		return in_array( $mode, [ self::MODE_UNIT, self::MODE_PERSON ], true ) ? $mode : self::MODE_OFF;
	}

	/** True when the product counts guests at all. */
	public static function enabled( $productId ) {
		return self::MODE_OFF !== self::mode( $productId );
	}

	/**
	 * Everything the product page, the validation and another plugin need to know.
	 *
	 * @param int|string $productId
	 * @return array{product_id:int,mode:string,max:int|null,min:int,label:string,custom_label:bool,stock:int|null,capacity:int|null,infants_seat:bool,rows:array}
	 */
	public static function config( $productId ) {
		$id   = self::fieldsId( $productId );
		$mode = self::mode( $productId );

		$max = $id ? \Sibooking\Model\Config::field( 'sibooking_guests_max', $id ) : null;
		$max = ( null === $max || '' === $max || (int) $max < 1 ) ? null : (int) $max;
		$min = $id ? \Sibooking\Model\Config::field( 'sibooking_guests_min', $id ) : null;
		$min = ( null === $min || '' === $min ) ? 1 : max( 1, (int) $min );

		$label  = $id ? trim( (string) \Sibooking\Model\Config::field( 'sibooking_guests_label', $id ) ) : '';
		$custom = '' !== $label;
		if ( ! $custom ) {
			$label = __( 'Guests', 'sales-igniter-rentals-bookings-lite' );
		}

		$stock = self::stock( $productId );

		// the most guests one booking can bring: unit = max per unit x units; person = the
		// per-booking max, else the stock (null = no limit we know of)
		$capacity = null;
		if ( self::MODE_UNIT === $mode ) {
			$capacity = null === $max ? null : ( null === $stock ? null : $max * max( 1, $stock ) );
		} elseif ( self::MODE_PERSON === $mode ) {
			$capacity = null === $max ? $stock : ( null === $stock ? $max : min( $max, $stock ) );
		}
		if ( null !== $capacity && $capacity < $min ) {
			$capacity = $min;
		}

		$config = [
			'product_id'   => $id,
			'mode'         => $mode,
			'max'          => $max,
			'min'          => $min,
			'label'        => $label,
			'custom_label' => $custom,
			'stock'        => $stock,
			'capacity'     => $capacity,
			// whether infants take a seat (a seats product, and the store says so)
			'infants_seat' => self::MODE_PERSON === $mode && self::infantsTakeSeat(),
			'rows'         => [
				'guests' => [
					'key'     => 'guests',
					'label'   => $label,
					'note'    => '',
					'min'     => $min,
					'max'     => $capacity,
					'default' => $min,
					// counts toward the maximum / takes a seat
					'counts'  => true,
				],
			],
		];

		if ( self::MODE_OFF !== $mode ) {
			$config['rows'] = self::typeRows( $config, self::types( $productId ), $productId );
		}

		/**
		 * The guest rows and limits of a product: the single "Guests" row, or adults /
		 * children / infants / pets and their limits. A plugin may change them.
		 *
		 * Each row: key (guests|adults|children|infants|pets), label, note (an age note),
		 * min, max (null = no limit), default, counts (toward the maximum and a seat).
		 *
		 * @since 1.0.9
		 *
		 * @param array $config
		 * @param int   $id     the product (a variation's parent)
		 */
		return apply_filters( 'sibooking_guest_config', $config, $id );
	}

	/**
	 * The rows for a product's guest types: adults, then children, infants and pets as
	 * the product asks for them; the single "Guests" row when it asks for no type.
	 *
	 * @param array      $config    config() so far
	 * @param string[]   $types     types()
	 * @param int|string $productId
	 * @return array
	 */
	private static function typeRows( array $config, array $types, $productId ) {
		if ( ! $types ) {
			return $config['rows'];
		}
		$units = null === $config['stock'] ? null : max( 1, (int) $config['stock'] );
		$rows  = [
			'adults' => [
				'key'     => 'adults',
				'label'   => __( 'Adults', 'sales-igniter-rentals-bookings-lite' ),
				'note'    => self::note( 'adults' ),
				'min'     => 1,
				'max'     => $config['capacity'],
				'default' => max( 1, (int) $config['min'] ),
				'counts'  => true,
			],
		];
		$counted = [
			'children' => __( 'Children', 'sales-igniter-rentals-bookings-lite' ),
			'seniors'  => __( 'Seniors', 'sales-igniter-rentals-bookings-lite' ),
			'students' => __( 'Students', 'sales-igniter-rentals-bookings-lite' ),
		];
		foreach ( self::OWN as $own ) {
			$counted[ $own ] = self::ownLabel( $own );
		}
		foreach ( $counted as $type => $label ) {
			if ( ! in_array( $type, $types, true ) || '' === $label ) {
				continue;
			}
			$rows[ $type ] = [
				'key'     => $type,
				'label'   => $label,
				'note'    => self::note( $type ),
				'min'     => 0,
				'max'     => $config['capacity'],
				'default' => 0,
				'counts'  => true,
			];
		}
		foreach ( [ 'infants' => __( 'Infants', 'sales-igniter-rentals-bookings-lite' ), 'pets' => __( 'Pets', 'sales-igniter-rentals-bookings-lite' ) ] as $type => $label ) {
			if ( ! in_array( $type, $types, true ) ) {
				continue;
			}
			$limit = self::limit( $productId, $type );
			$max   = null;
			if ( null !== $limit ) {
				// per unit: a room type's limit grows with the rooms the party can take
				$max = self::MODE_UNIT === $config['mode'] && null !== $units ? $limit * $units : $limit;
			}
			$rows[ $type ] = [
				'key'      => $type,
				'label'    => $label,
				'note'     => self::note( $type ),
				'min'      => 0,
				'max'      => $max,
				// the page caps the row at this x the units booked, as errors() does
				'per_unit' => self::MODE_UNIT === $config['mode'] && null !== $limit ? $limit : null,
				'default'  => 0,
				// infants take a place of their own only where the store says so (seats)
				'counts'   => 'infants' === $type && ! empty( $config['infants_seat'] ),
			];
		}
		return $rows;
	}

	/** The store's guest types (Rentals > Settings > Guests): [] means a single guest count. */
	public static function storeTypes() {
		$v = \Sibooking\Model\Config::option( 'sibooking_guest_types_default' );
		return array_values( array_intersect( self::TYPES, is_array( $v ) ? $v : [] ) );
	}

	/**
	 * The types a product's picker shows besides the adults: children | infants | pets.
	 * The store's unless the product was saved with its own; a type the product does
	 * not take at all (a limit of 0) is left out.
	 *
	 * @param int|string $productId
	 * @return string[]
	 */
	public static function types( $productId ) {
		$id  = self::fieldsId( $productId );
		if ( \Sibooking\Model\Config::useDefault( 'sibooking_use_default_guest_types', $id ) ) {
			$types = self::storeTypes();
		} else {
			$v     = \Sibooking\Model\Config::field( 'sibooking_guest_types', $id );
			$types = array_values( array_intersect( self::TYPES, is_array( $v ) ? $v : [] ) );
		}
		foreach ( [ 'infants', 'pets' ] as $type ) {
			if ( 0 === self::limit( $productId, $type ) ) {
				$types = array_values( array_diff( $types, [ $type ] ) );
			}
		}
		// an own type the store has not named is not asked
		foreach ( self::OWN as $own ) {
			if ( '' === self::ownLabel( $own ) ) {
				$types = array_values( array_diff( $types, [ $own ] ) );
			}
		}
		return $types;
	}

	/**
	 * Most infants / pets per unit booked (per booking on a seats product): null = no
	 * limit, 0 = not taken.
	 *
	 * @param int|string $productId
	 * @param string     $type infants | pets
	 * @return int|null
	 */
	public static function limit( $productId, $type ) {
		$id = self::fieldsId( $productId );
		if ( ! $id || ! in_array( $type, [ 'infants', 'pets' ], true ) ) {
			return null;
		}
		$v = \Sibooking\Model\Config::field( 'sibooking_' . $type . '_max', $id );
		return ( null === $v || '' === $v ) ? null : max( 0, (int) $v );
	}

	/**
	 * The name the store gave one of its own guest types ("Youth"), '' when it gave none.
	 *
	 * @param string $type type1 | type2 | type3
	 * @return string
	 */
	public static function ownLabel( $type ) {
		if ( ! in_array( $type, self::OWN, true ) ) {
			return '';
		}
		$v = \Sibooking\Model\Config::option( 'sibooking_guest_' . $type . '_label' );
		return is_string( $v ) ? trim( $v ) : '';
	}

	/**
	 * The store's note for a type ("Ages 2–12"), or the shipped one; '' = none.
	 *
	 * @param string $type adults | children | seniors | students | type1-3 | infants | pets
	 * @return string
	 */
	public static function note( $type ) {
		$v = \Sibooking\Model\Config::option( in_array( $type, self::OWN, true ) ? 'sibooking_guest_' . $type . '_note' : 'sibooking_guest_note_' . $type );
		$v = is_string( $v ) ? trim( $v ) : '';
		if ( '' !== $v ) {
			return $v;
		}
		switch ( $type ) {
			case 'adults':
				return __( 'Ages 13 or above', 'sales-igniter-rentals-bookings-lite' );
			case 'children':
				return __( 'Ages 2–12', 'sales-igniter-rentals-bookings-lite' );
			case 'infants':
				return __( 'Under 2', 'sales-igniter-rentals-bookings-lite' );
			case 'seniors':
				return __( 'Ages 65 or above', 'sales-igniter-rentals-bookings-lite' );
		}
		return '';
	}

	/** Do infants take a seat of their own on a seats product? (the store's switch, off by default) */
	public static function infantsTakeSeat() {
		return (bool) \Sibooking\Model\Config::option( 'sibooking_infants_take_seat' );
	}

	/**
	 * Infants who take a seat travel free: on a seats product whose store says infants
	 * take a seat, the seats they take are priced at the rate and handed back as a
	 * discount line, so the lines still sum to the total.
	 *
	 * @param array      $line      PriceCalculation::linePrice() so far
	 * @param int|string $productId
	 * @param array      $guests    normalized, or []
	 * @return array the line
	 */
	public static function freeInfants( array $line, $productId, array $guests ) {
		if ( ! $guests || empty( $guests['infants'] ) || self::MODE_PERSON !== self::mode( $productId ) || ! self::infantsTakeSeat() ) {
			return $line;
		}
		$n      = (int) $guests['infants'];
		$amount = -1 * $n * (float) $line['unit'];
		$line['lines'][] = [
			/* translators: %d: number of infants */
			'label'  => sprintf( _n( '%d infant, free', '%d infants, free', $n, 'sales-igniter-rentals-bookings-lite' ), $n ),
			'amount' => round( Money::settle( $amount ), 2 ), // settled: a legacy seat price of 10.004999999999999 is 10.01 on PHP 8.4 as on 8.1 to 8.3
			'kind'   => 'discount',
			'code'   => 'infants',
		];
		// never below nothing, whatever a quantity and a party disagree on
		$line['total'] = round( max( 0, (float) $line['total'] + $amount ), 4 );
		return $line;
	}

	/** Units of stock, or null when the product does not manage stock. */
	public static function stock( $productId ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $productId ) : null;
		if ( ! $product || ! $product->managing_stock() ) {
			return null;
		}
		return max( 0, (int) $product->get_stock_quantity() );
	}

	/**
	 * A party as integers, guests = adults + children when a breakdown is given.
	 *
	 * @param array $in keys from KEYS (or their form names), any scalar values
	 * @return array<string,int> every KEYS entry
	 */
	public static function normalize( array $in ) {
		$out = array_fill_keys( self::KEYS, 0 );
		foreach ( self::KEYS as $key ) {
			foreach ( [ $key, self::PREFIX . $key, str_replace( '-', '_', self::PREFIX . $key ) ] as $name ) {
				if ( isset( $in[ $name ] ) && '' !== $in[ $name ] && is_scalar( $in[ $name ] ) ) {
					$out[ $key ] = max( 0, min( 999, (int) $in[ $name ] ) );
					break;
				}
			}
		}
		$typed = 0;
		foreach ( self::COUNTED as $key ) {
			$typed += $out[ $key ];
		}
		if ( $typed > 0 ) {
			$out['guests'] = $typed;
		}
		// the classic five keys always; the newer types only when there are some (the party's
		// shape, and so every stored and compared party, is unchanged for a classic party)
		foreach ( array_diff( self::KEYS, self::CLASSIC ) as $key ) {
			if ( 0 === $out[ $key ] ) {
				unset( $out[ $key ] );
			}
		}
		return $out;
	}

	/** True when a normalized party carries anything at all. */
	public static function isEmpty( array $guests ) {
		foreach ( self::KEYS as $key ) {
			if ( ! empty( $guests[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The party a request asked for, or the product's default when it named none.
	 *
	 * A person-mode product with no guests in the request (an old cached page, a Store
	 * API client that only sends a quantity) books the quantity as seats; a unit-mode
	 * one books its minimum.
	 *
	 * @param array $config  self::config()
	 * @param array $raw     posted / request values (form names or keys)
	 * @param int   $quantity the quantity the request carried
	 * @return array<string,int>
	 */
	public static function resolve( array $config, array $raw, $quantity = 1 ) {
		$guests = self::normalize( $raw );
		if ( self::MODE_OFF === $config['mode'] ) {
			return array_fill_keys( self::CLASSIC, 0 );
		}
		if ( self::isEmpty( $guests ) ) {
			$guests['guests'] = self::MODE_PERSON === $config['mode'] ? max( 1, (int) $quantity ) : (int) $config['min'];
		}
		return $guests;
	}

	/** Seats a person-mode party takes: adults + children (+ infants when they take a seat). */
	public static function seats( array $config, array $guests ) {
		$seats = (int) $guests['guests'];
		if ( ! empty( $config['infants_seat'] ) ) {
			$seats += (int) $guests['infants'];
		}
		return max( 1, $seats );
	}

	/**
	 * Units a party needs.
	 *
	 *   off     the quantity
	 *   unit    max( quantity, ceil( guests / max ) ): 5 guests in rooms for 2 = 3 rooms
	 *   person  the seats
	 */
	public static function unitsNeeded( array $config, array $guests, $quantity = 1 ) {
		$quantity = max( 1, (int) $quantity );
		switch ( $config['mode'] ) {
			case self::MODE_PERSON:
				return self::seats( $config, $guests );
			case self::MODE_UNIT:
				$max = (int) $config['max'];
				return $max > 0 ? max( $quantity, (int) ceil( (int) $guests['guests'] / $max ) ) : $quantity;
		}
		return $quantity;
	}

	/**
	 * Why this party cannot be booked, or an empty list.
	 *
	 * @param array    $config   self::config()
	 * @param array    $guests   normalized
	 * @param int      $quantity units in the request (seats are computed, not trusted)
	 * @param int|null $free     units free on the dates, when known
	 * @return string[] customer-facing messages
	 */
	public static function errors( array $config, array $guests, $quantity, $free = null ) {
		$errors = [];
		if ( self::MODE_OFF === $config['mode'] ) {
			return $errors;
		}
		$total = (int) $guests['guests'];
		$min   = (int) $config['min'];

		if ( $total < $min ) {
			/* translators: %d: the fewest guests a booking may have */
			$errors[] = sprintf( _n( 'Please add at least %d guest.', 'Please add at least %d guests.', $min, 'sales-igniter-rentals-bookings-lite' ), $min );
		}

		if ( self::MODE_UNIT === $config['mode'] && (int) $config['max'] > 0 ) {
			$needed = (int) ceil( $total / (int) $config['max'] );
			if ( null !== $config['capacity'] && $total > (int) $config['capacity'] ) {
				/* translators: %d: the most guests the rental can take */
				$errors[] = sprintf( _n( 'This rental takes up to %d guest.', 'This rental takes up to %d guests.', (int) $config['capacity'], 'sales-igniter-rentals-bookings-lite' ), (int) $config['capacity'] );
			} elseif ( $needed > max( 1, (int) $quantity ) ) {
				$errors[] = sprintf(
					/* translators: 1: number of guests, 2: number of units they need */
					_n( '%1$d guest needs at least %2$d units.', '%1$d guests need at least %2$d units.', $total, 'sales-igniter-rentals-bookings-lite' ),
					$total,
					$needed
				);
			}
		}

		if ( self::MODE_PERSON === $config['mode'] ) {
			$seats = self::seats( $config, $guests );
			if ( null !== $config['max'] && $seats > (int) $config['max'] ) {
				/* translators: %d: the most guests one booking can bring */
				$errors[] = sprintf( _n( 'Up to %d guest can book at once.', 'Up to %d guests can book at once.', (int) $config['max'], 'sales-igniter-rentals-bookings-lite' ), (int) $config['max'] );
			} elseif ( null !== $free && $seats > (int) $free ) {
				$left     = max( 0, (int) $free );
				$errors[] = 0 === $left
					? __( 'There are no places left on these dates.', 'sales-igniter-rentals-bookings-lite' )
					/* translators: %d: places still free on the chosen dates */
					: sprintf( _n( 'Only %d place is left on these dates.', 'Only %d places are left on these dates.', $left, 'sales-igniter-rentals-bookings-lite' ), $left );
			}
		}

		// the guest types: an adult with the children and infants, and only the types
		// (and as many of each) as the product takes
		$productId = isset( $config['product_id'] ) ? (int) $config['product_id'] : 0;
		$types     = $productId ? self::types( $productId ) : [];
		$units     = self::MODE_UNIT === $config['mode'] ? max( 1, self::unitsNeeded( $config, $guests, $quantity ) ) : 1;
		// a child or an infant comes with a grown-up: an adult or a senior
		if ( ( $guests['children'] > 0 || $guests['infants'] > 0 ) && 0 === (int) $guests['adults'] + (int) ( $guests['seniors'] ?? 0 ) && isset( $config['rows']['adults'] ) ) {
			$errors[] = __( 'Please add at least one adult.', 'sales-igniter-rentals-bookings-lite' );
		}
		// the other types only where the product asks for them
		foreach ( [ 'seniors', 'students', 'type1', 'type2', 'type3' ] as $type ) {
			if ( $productId && ! empty( $guests[ $type ] ) && ! in_array( $type, $types, true ) ) {
				$errors[] = __( 'This rental does not take that guest type.', 'sales-igniter-rentals-bookings-lite' );
				break;
			}
		}
		// children only where the product asks for them: a hand-made post must not book a
		// separate count of children on a product that has none
		if ( $productId && $guests['children'] > 0 && ! in_array( 'children', $types, true ) ) {
			$errors[] = __( 'This rental does not take a separate count of children.', 'sales-igniter-rentals-bookings-lite' );
		}
		if ( $guests['pets'] > 0 ) {
			$limit = $productId ? self::limit( $productId, 'pets' ) : null;
			if ( ! in_array( 'pets', $types, true ) || 0 === $limit ) {
				$errors[] = __( 'Pets aren\'t allowed here.', 'sales-igniter-rentals-bookings-lite' );
			} elseif ( null !== $limit && $guests['pets'] > $limit * $units ) {
				/* translators: %d: the most pets allowed */
				$errors[] = sprintf( _n( 'Up to %d pet is allowed.', 'Up to %d pets are allowed.', $limit * $units, 'sales-igniter-rentals-bookings-lite' ), $limit * $units );
			}
		}
		if ( $guests['infants'] > 0 ) {
			$limit = $productId ? self::limit( $productId, 'infants' ) : null;
			if ( ! in_array( 'infants', $types, true ) || 0 === $limit ) {
				$errors[] = __( 'This rental does not take infants.', 'sales-igniter-rentals-bookings-lite' );
			} elseif ( null !== $limit && $guests['infants'] > $limit * $units ) {
				/* translators: %d: the most infants allowed */
				$errors[] = sprintf( _n( 'Up to %d infant is allowed.', 'Up to %d infants are allowed.', $limit * $units, 'sales-igniter-rentals-bookings-lite' ), $limit * $units );
			}
		}

		/**
		 * More reasons a party cannot be booked.
		 *
		 * @since 1.0.9
		 *
		 * @param string[] $errors
		 * @param array    $config
		 * @param array    $guests
		 * @param int      $quantity
		 */
		return array_values( array_filter( (array) apply_filters( 'sibooking_guest_errors', $errors, $config, $guests, (int) $quantity ) ) );
	}

	/**
	 * "2 adults, 1 child, 1 pet", or "3 guests" for a plain total.
	 *
	 * @param array      $guests normalized (missing keys read as 0)
	 * @param array|null $config for a shop's own label ("Riders: 3")
	 */
	public static function summary( array $guests, $config = null ) {
		$g     = array_merge( array_fill_keys( self::KEYS, 0 ), array_map( 'intval', $guests ) );
		$parts = [];
		$typed = 0;
		foreach ( self::COUNTED as $key ) {
			$typed += $g[ $key ];
		}
		if ( $typed > 0 ) {
			if ( $g['adults'] > 0 ) {
				/* translators: %d: number of adults */
				$parts[] = sprintf( _n( '%d adult', '%d adults', $g['adults'], 'sales-igniter-rentals-bookings-lite' ), $g['adults'] );
			}
			if ( $g['children'] > 0 ) {
				/* translators: %d: number of children */
				$parts[] = sprintf( _n( '%d child', '%d children', $g['children'], 'sales-igniter-rentals-bookings-lite' ), $g['children'] );
			}
			if ( $g['seniors'] > 0 ) {
				/* translators: %d: number of seniors */
				$parts[] = sprintf( _n( '%d senior', '%d seniors', $g['seniors'], 'sales-igniter-rentals-bookings-lite' ), $g['seniors'] );
			}
			if ( $g['students'] > 0 ) {
				/* translators: %d: number of students */
				$parts[] = sprintf( _n( '%d student', '%d students', $g['students'], 'sales-igniter-rentals-bookings-lite' ), $g['students'] );
			}
			foreach ( self::OWN as $own ) {
				if ( $g[ $own ] > 0 ) {
					$name = self::ownLabel( $own );
					/* translators: 1: how many, 2: the store's name for the guest type ("Youth") */
					$parts[] = sprintf( __( '%1$d %2$s', 'sales-igniter-rentals-bookings-lite' ), $g[ $own ], '' !== $name ? $name : __( 'other guests', 'sales-igniter-rentals-bookings-lite' ) );
				}
			}
		} elseif ( $g['guests'] > 0 ) {
			$parts[] = is_array( $config ) && ! empty( $config['custom_label'] )
				/* translators: 1: what the product calls its guests ("Riders"), 2: how many */
				? sprintf( __( '%1$s: %2$d', 'sales-igniter-rentals-bookings-lite' ), $config['label'], $g['guests'] )
				/* translators: %d: number of guests */
				: sprintf( _n( '%d guest', '%d guests', $g['guests'], 'sales-igniter-rentals-bookings-lite' ), $g['guests'] );
		}
		if ( $g['infants'] > 0 ) {
			/* translators: %d: number of infants */
			$parts[] = sprintf( _n( '%d infant', '%d infants', $g['infants'], 'sales-igniter-rentals-bookings-lite' ), $g['infants'] );
		}
		if ( $g['pets'] > 0 ) {
			/* translators: %d: number of pets */
			$parts[] = sprintf( _n( '%d pet', '%d pets', $g['pets'], 'sales-igniter-rentals-bookings-lite' ), $g['pets'] );
		}
		return implode( ', ', $parts );
	}

	/**
	 * The value a cart or order row prints under the row's label: the breakdown
	 * ("2 adults, 1 child"), or the bare number for a plain total -- the label
	 * already says what it counts.
	 */
	public static function displayValue( array $guests ) {
		$g = array_merge( array_fill_keys( self::KEYS, 0 ), array_map( 'intval', $guests ) );
		foreach ( self::KEYS as $key ) {
			if ( 'guests' !== $key && $g[ $key ] ) {
				return self::summary( $g );
			}
		}
		return (string) $g['guests'];
	}

	/**
	 * The party carried by cart item data (sibooking-guests, ...), or [] when none.
	 *
	 * @param array $item a cart item
	 * @return array<string,int>
	 */
	public static function fromCartItem( $item ) {
		if ( ! is_array( $item ) ) {
			return [];
		}
		$raw = [];
		foreach ( self::KEYS as $key ) {
			if ( isset( $item[ self::PREFIX . $key ] ) ) {
				$raw[ $key ] = $item[ self::PREFIX . $key ];
			}
		}
		return $raw ? self::normalize( $raw ) : [];
	}

	/**
	 * The party on an order line (item meta sibooking-guests, ...), or [] when none.
	 *
	 * @param \WC_Order_Item $item
	 * @return array<string,int>
	 */
	public static function fromOrderItem( $item ) {
		if ( ! $item || ! is_callable( [ $item, 'get_meta' ] ) ) {
			return [];
		}
		$raw = [];
		foreach ( self::KEYS as $key ) {
			$v = $item->get_meta( self::PREFIX . $key, true );
			if ( '' !== $v && null !== $v ) {
				$raw[ $key ] = $v;
			}
		}
		return $raw ? self::normalize( $raw ) : [];
	}

	/**
	 * The party of an order line by its item id (a booking row's item_id), or [].
	 * Bookings carry no guests column (plan Q8): the order line's meta is the record.
	 *
	 * @param int $itemId
	 * @return array<string,int>
	 */
	public static function forItemId( $itemId ) {
		$itemId = (int) $itemId;
		if ( $itemId <= 0 || ! function_exists( 'wc_get_order_item_meta' ) ) {
			return [];
		}
		$raw = [];
		foreach ( self::KEYS as $key ) {
			$v = wc_get_order_item_meta( $itemId, self::PREFIX . $key, true );
			if ( '' !== $v && null !== $v && false !== $v ) {
				$raw[ $key ] = $v;
			}
		}
		return $raw ? self::normalize( $raw ) : [];
	}

	/** @var bool|null */
	private static $siteUsesGuests = null;

	/**
	 * Does any product count guests? The admin lists add their Guests column only
	 * then, so a shop that never uses guests sees its screens exactly as before.
	 */
	public static function siteUsesGuests() {
		if ( null === self::$siteUsesGuests ) {
			global $wpdb;
			// A LIMIT 1 check whether any product uses the plugin's own guests meta key; prepared; kept for the request in self::$siteUsesGuests.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- once per request, kept in self::$siteUsesGuests
			self::$siteUsesGuests = (bool) \Sibooking\Model\DbRead::checked( 'Guests::siteUsesGuests', $wpdb->get_var(
				$wpdb->prepare( 'SELECT 1 FROM %i WHERE meta_key = %s AND meta_value IN (%s, %s) LIMIT 1', $wpdb->postmeta, 'sibooking_guests_mode', self::MODE_UNIT, self::MODE_PERSON )
			) );
		}
		/**
		 * Whether the admin lists show a Guests column.
		 *
		 * @since 1.0.9
		 *
		 * @param bool $uses
		 */
		return (bool) apply_filters( 'sibooking_site_uses_guests', self::$siteUsesGuests );
	}

	/** Forget the cached answer (tests). */
	public static function resetSiteUsesGuests() {
		self::$siteUsesGuests = null;
	}

	/**
	 * The keys worth storing: integers, non-zero only, `guests` always when there is a party.
	 *
	 * @return array<string,int> form name => value
	 */
	public static function toMeta( array $guests ) {
		$out = [];
		if ( self::isEmpty( $guests ) ) {
			return $out;
		}
		foreach ( self::KEYS as $key ) {
			$v = isset( $guests[ $key ] ) ? (int) $guests[ $key ] : 0;
			if ( $v > 0 || 'guests' === $key ) {
				$out[ self::PREFIX . $key ] = $v;
			}
		}
		return $out;
	}
}
