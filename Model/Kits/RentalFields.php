<?php

namespace Sibooking\Model\Kits;

use Sibooking\Model\Money;
use Sibooking\Model\PriceTypes;
use Sibooking\Model\RentalTypes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A product's rental settings as portable data: the product field groups'
 * top-level fields by *name*, with repeater rows and group values keyed by
 * sub-field *name* too. ACF keys stay out of the kit; they are looked up on the
 * site that imports it, so a kit exported from one site imports on any site
 * running the same (or a newer) plugin.
 *
 *   "rental": { "sibooking_rental_type": "datetime",
 *               "sibooking_daily_price": "40",
 *               "sibooking_buffer_after_booking_group": { "sibooking_buffer_after_booking": "1", … } }
 *
 * A setting this site has no field for is left out. Two kinds are translated
 * instead: a rental type the Rental Type field does not offer here becomes the
 * nearest one it does (rental_type_here()), so the product edit screen shows it
 * and saving the product keeps it; and price points (a rental period with its
 * price, stored by a pricing type another plugin registers) become this site's
 * own daily or hourly rate when that pricing type is not registered here, so an
 * imported product is never priced at nothing.
 *
 * No init(): InitLoader skips it.
 */
class RentalFields {

	/** The product field group that holds this plugin's rental settings. */
	const GROUPS = [ 'group_61d28753aedd5' ];

	/** Never exported or imported. */
	const NEVER = [ 'sibooking_inventory_array' ];

	/** Field types that carry no value. */
	const LAYOUT_TYPES = [ 'tab', 'accordion', 'message' ];

	/** The Rental Type select (its choices: the rental types this site books by). */
	const RENTAL_TYPE = 'sibooking_rental_type';

	/**
	 * The rental fields this site knows, name => ACF field array.
	 *
	 * @return array<string,array>
	 */
	public static function fields() {
		if ( ! function_exists( 'acf_get_fields' ) ) {
			return [];
		}
		/**
		 * The product field groups whose fields a kit carries as rental settings. A plugin
		 * that adds a product field group of its own adds its key here.
		 *
		 * @since 1.0.11
		 *
		 * @param string[] $groups ACF field group keys
		 */
		$groups = (array) apply_filters( 'sibooking_kit_rental_field_groups', self::GROUPS );
		$out    = [];
		foreach ( $groups as $g ) {
			$fields = acf_get_fields( $g );
			foreach ( (array) $fields as $f ) {
				if ( empty( $f['name'] ) || in_array( $f['type'], self::LAYOUT_TYPES, true ) ) {
					continue;
				}
				$out[ $f['name'] ] = $f;
			}
		}
		return $out;
	}

	/** Whether a field name may travel in a kit. */
	public static function allowed( $name, array $opts = [] ) {
		/**
		 * Whether a rental setting may be exported into, or imported from, a kit.
		 *
		 * @since 1.0.11
		 *
		 * @param bool   $allowed
		 * @param string $name the field name
		 * @param array  $opts  the export / import options
		 */
		return (bool) apply_filters( 'sibooking_kit_rental_field_allowed', ! in_array( $name, self::NEVER, true ), (string) $name, $opts );
	}

	/**
	 * A product's rental settings, portable.
	 *
	 * @param int   $post_id
	 * @param array $opts passed to the `sibooking_kit_rental_field_allowed` filter
	 * @return array<string,mixed>
	 */
	public static function export( $post_id, array $opts = [] ) {
		$out = [];
		foreach ( self::fields() as $name => $field ) {
			if ( ! self::allowed( $name, $opts ) ) {
				continue;
			}
			$raw = get_field( $field['key'], $post_id, false );
			if ( null === $raw ) {
				continue; // never saved: the importing site's default applies too
			}
			$out[ $name ] = self::to_names( $raw, $field );
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Write rental settings onto a product. Unknown names (a field this site
	 * does not have) are skipped and returned; a rental type the Rental Type field
	 * does not offer becomes the nearest one it does (rental_type_here()); price
	 * points of a pricing type this site does not register become its daily /
	 * hourly rate (points_to_rates(), from the rental type as written).
	 *
	 * @param int   $post_id
	 * @param array $values name => value, as export() produces
	 * @param array $opts   passed to the `sibooking_kit_rental_field_allowed` filter
	 * @return string[] the names that were skipped
	 */
	public static function import( $post_id, array $values, array $opts = [] ) {
		$fields  = self::fields();
		$skipped = [];
		$here    = $values;
		if ( isset( $here[ self::RENTAL_TYPE ] ) ) {
			$here[ self::RENTAL_TYPE ] = self::rental_type_here( $here[ self::RENTAL_TYPE ], $fields );
		}
		foreach ( $here as $name => $value ) {
			if ( ! isset( $fields[ $name ] ) || ! self::allowed( $name, $opts ) ) {
				if ( self::meaningful( $value ) ) {
					$skipped[] = (string) $name;
				}
				continue;
			}
			update_field( $fields[ $name ]['key'], self::normalise( $value, $fields[ $name ] ), $post_id );
		}

		$rates = self::points_to_rates( $here, $fields );
		if ( $rates ) {
			foreach ( [ 'fixed' => 'sibooking_fixed_price', 'hourly' => 'sibooking_hourly_price', 'daily' => 'sibooking_daily_price' ] as $k => $name ) {
				if ( isset( $fields[ $name ] ) ) {
					update_field( $fields[ $name ]['key'], null === $rates[ $k ] ? '' : (string) $rates[ $k ], $post_id );
				}
			}
			$skipped = array_values( array_diff( $skipped, [ 'sibooking_price_type', PriceTypes::POINTS_META ] ) );
		}

		/**
		 * A kit product's rental settings have been written. A plugin with rental
		 * settings of its own reads them from $values here.
		 *
		 * @since 1.0.11
		 *
		 * @param int      $post_id
		 * @param array    $values  the kit's rental settings, name => value
		 * @param string[] $skipped the names this site had no field for
		 */
		do_action( 'sibooking_kit_rental_imported', (int) $post_id, $values, $skipped );
		return $skipped;
	}

	/**
	 * The rental type to write for a kit's value: the value itself when this site's
	 * Rental Type field offers it (its choices), else the nearest type the field
	 * offers, the way RentalTypes::of() books a type that is not registered: by date
	 * and time when the name says it uses the time of day ("datetimefixed" becomes
	 * "datetime"), else by date ("datefixed" and "fixeddate" become "date"). A site
	 * whose field offers the value (a plugin registered that type) keeps it as it is;
	 * so does a value when the field, or the nearest type, is not here.
	 *
	 * @param mixed $type   the kit's `sibooking_rental_type`
	 * @param array $fields this site's rental fields (fields())
	 * @return mixed
	 */
	public static function rental_type_here( $type, array $fields ) {
		$choices = $fields[ self::RENTAL_TYPE ]['choices'] ?? null;
		if ( ! is_string( $type ) || '' === $type || ! is_array( $choices ) || ! $choices || isset( $choices[ $type ] ) ) {
			return $type;
		}
		$nearest = self::names_a_time( $type ) ? RentalTypes::DATETIME : RentalTypes::DATE;
		return isset( $choices[ $nearest ] ) ? $nearest : $type;
	}

	/** A rental type whose name says the customer picks a time of day ("datetime", "datetimefixed"). */
	private static function names_a_time( $type ) {
		return false !== strpos( (string) $type, 'time' );
	}

	/**
	 * The daily and hourly rates for a kit product priced by price points
	 * (`sibooking_price_type` names a pricing type this site does not register, and
	 * `sibooking_advanced_price` lists periods with their price). Null when the
	 * product is priced on rates anyway, or this site stores the points itself.
	 *
	 * Per unit, never cheaper than a point charged for its own period: the hourly
	 * rate from the shortest point under a day, the daily rate from the shortest
	 * point of a day or more (for a date-only product, a point under a day sets the
	 * daily rate when there is nothing longer). A product is timed when its rental
	 * type names a time of day ("datetime", or "datetimefixed" before import()
	 * writes this site's nearest type). "2 hours $24, 1 day $55" becomes
	 * $12 an hour and $55 a day; "1 week $349" becomes $49.86 a day.
	 *
	 * @param array $values the kit's rental settings
	 * @param array $fields this site's rental fields (fields())
	 * @return array{fixed:null,hourly:float|null,daily:float|null}|null
	 */
	public static function points_to_rates( array $values, array $fields ) {
		$type = (string) ( $values['sibooking_price_type'] ?? '' );
		if ( '' === $type || isset( $fields['sibooking_price_type'] ) || isset( $fields[ PriceTypes::POINTS_META ] ) || isset( PriceTypes::all()[ $type ] ) ) {
			return null;
		}
		$minutes_per = [ 'h' => 60, 'd' => 1440, 'w' => 10080, 'm' => 43200, 'y' => 525600 ];
		$hour        = null;
		$day         = null;
		foreach ( (array) ( $values[ PriceTypes::POINTS_META ] ?? [] ) as $row ) {
			$period = is_array( $row ) ? (string) ( $row['rental_period'] ?? '' ) : '';
			$price  = is_array( $row ) ? (float) preg_replace( '/[^0-9.]/', '', (string) ( $row['price'] ?? '' ) ) : 0.0;
			if ( ! preg_match( '/^(\d+)([hdwmy])$/', $period, $m ) || $price <= 0 || (int) $m[1] < 1 ) {
				continue;
			}
			$minutes = (int) $m[1] * $minutes_per[ $m[2] ];
			$point   = [ 'minutes' => $minutes, 'price' => $price ];
			if ( $minutes < 1440 ) {
				if ( null === $hour || $minutes < $hour['minutes'] ) {
					$hour = $point;
				}
			} elseif ( null === $day || $minutes < $day['minutes'] ) {
				$day = $point;
			}
		}
		if ( ! $hour && ! $day ) {
			return null;
		}
		$timed  = self::names_a_time( $values[ self::RENTAL_TYPE ] ?? '' );
		$hourly = $hour ? round( Money::settle( $hour['price'] / ( $hour['minutes'] / 60 ) ), 2 ) : null;
		$daily  = $day ? round( Money::settle( $day['price'] / ( $day['minutes'] / 1440 ) ), 2 ) : null;
		if ( ! $timed ) {
			// a date-only rental is priced by the day: a shorter point only helps when there is no day price
			if ( null === $daily && $hour ) {
				$daily = round( $hour['price'], 2 );
			}
			$hourly = null;
		}
		return [ 'fixed' => null, 'hourly' => $hourly, 'daily' => $daily ];
	}

	/**
	 * An unformatted ACF value with sub-field keys turned into names
	 * (recursively through groups and repeaters).
	 */
	public static function to_names( $value, array $field ) {
		$subs = (array) ( $field['sub_fields'] ?? [] );
		if ( ! $subs || ! is_array( $value ) ) {
			return self::scalar( $value, $field );
		}
		$by_key = [];
		foreach ( $subs as $s ) {
			$by_key[ $s['key'] ] = $s;
		}
		$row = static function ( $r ) use ( $by_key ) {
			$o = [];
			foreach ( (array) $r as $k => $v ) {
				if ( isset( $by_key[ $k ] ) ) {
					$o[ $by_key[ $k ]['name'] ] = self::to_names( $v, $by_key[ $k ] );
				} elseif ( is_string( $k ) && strpos( $k, 'field_' ) !== 0 ) {
					$o[ $k ] = $v;
				}
			}
			return $o;
		};
		if ( 'repeater' === $field['type'] || 'flexible_content' === $field['type'] ) {
			return array_values( array_map( $row, $value ) );
		}
		return $row( $value ); // group
	}

	/** A value that is more than "off" or empty. */
	public static function meaningful( $v ) {
		if ( is_array( $v ) ) {
			foreach ( $v as $x ) {
				if ( self::meaningful( $x ) ) {
					return true;
				}
			}
			return false;
		}
		return ! ( null === $v || false === $v || '' === $v || 0 === $v || '0' === $v );
	}

	/** Booleans as 0/1, numbers as strings (ACF's own storage), arrays as-is. */
	private static function scalar( $v, array $field ) {
		if ( 'true_false' === $field['type'] ) {
			return $v ? 1 : 0;
		}
		return $v;
	}

	/** A kit value ready for update_field(): true_false as 0/1, lists kept. */
	private static function normalise( $value, array $field ) {
		if ( 'true_false' === $field['type'] ) {
			return ( true === $value || 1 === $value || '1' === $value || 'true' === $value ) ? 1 : 0;
		}
		return $value;
	}
}
