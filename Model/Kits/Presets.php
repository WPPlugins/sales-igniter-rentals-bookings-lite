<?php

namespace Sibooking\Model\Kits;

use Sibooking\Admin\CalendarStyler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A kit's Calendar Styler presets, applied through the same option keys,
 * sanitiser and ACF fields the Calendar Styler screen saves with.
 *
 *   "presets": { "calendar": { "sibooking_calendar_color": "#0e7c86", … } }   option names
 *
 * A preset is laid over the values stored now and the whole set goes through
 * the screen's own sanitize(), so a kit can never store a value the screen
 * itself would refuse (a date picker or page layout this site does not have
 * falls back to the site's own), and a setting the kit does not name keeps its
 * value. What a setting held before is returned so removing the kit can put it
 * back. Other sets a kit may carry are for the plugins that read them: this
 * plugin applies the calendar set only (see `sibooking_kit_import_state`).
 *
 * No init(): InitLoader skips it.
 */
class Presets {

	/** @return array<string,array> option name => [ ACF key, type, default ] */
	public static function calendar_fields() {
		return class_exists( CalendarStyler::class ) ? CalendarStyler::fields() : [];
	}

	/** Stored Calendar Styler values by option name (defaults where nothing is stored). */
	public static function current_calendar() {
		$out = [];
		foreach ( self::calendar_fields() as $name => $def ) {
			$v            = get_option( 'options_' . $name, null );
			$out[ $name ] = null === $v ? $def[2] : $v;
		}
		return $out;
	}

	/**
	 * Apply presets. Only settings whose sanitised value changes are written.
	 *
	 * @param array $presets [ 'calendar' => [...], … ]
	 * @return array{applied:array,before:array} option name => value written / held before (null = no row)
	 */
	public static function apply( array $presets ) {
		$applied = [];
		$before  = [];

		$cal = array_intersect_key( (array) ( $presets['calendar'] ?? [] ), self::calendar_fields() );
		if ( $cal && class_exists( CalendarStyler::class ) ) {
			$fields = self::calendar_fields();
			$now    = self::current_calendar();
			$clean  = CalendarStyler::sanitize( self::as_input( array_merge( $now, $cal ) ) );
			foreach ( $clean as $name => $value ) {
				if ( ! isset( $fields[ $name ] ) || (string) $value === (string) $now[ $name ] ) {
					continue;
				}
				$before[ $name ]  = get_option( 'options_' . $name, null );
				$applied[ $name ] = $value;
				update_field( $fields[ $name ][0], $value, 'option' );
			}
		}
		return [ 'applied' => $applied, 'before' => $before ];
	}

	/**
	 * Put settings back, but only those still holding what the kit wrote (a
	 * setting the shop changed since is theirs).
	 *
	 * @return array{restored:string[],kept:string[]}
	 */
	public static function restore( array $applied, array $before ) {
		$out    = [ 'restored' => [], 'kept' => [] ];
		$fields = self::calendar_fields();
		foreach ( $applied as $name => $value ) {
			if ( ! isset( $fields[ $name ] ) ) {
				continue;
			}
			$now = get_option( 'options_' . $name, null );
			if ( (string) $now !== (string) $value ) {
				$out['kept'][] = $name;
				continue;
			}
			$was = array_key_exists( $name, $before ) ? $before[ $name ] : null;
			if ( null === $was ) {
				delete_option( 'options_' . $name );
				delete_option( '_options_' . $name );
			} else {
				update_field( $fields[ $name ][0], $was, 'option' );
			}
			$out['restored'][] = $name;
		}
		return $out;
	}

	/**
	 * Values in the shape the screen's sanitize() reads from a form post: a
	 * true_false that is off is simply absent (sanitize() tests empty()).
	 */
	private static function as_input( array $values ) {
		$in = [];
		foreach ( $values as $k => $v ) {
			if ( is_bool( $v ) ) {
				$v = $v ? 1 : 0;
			}
			if ( is_array( $v ) ) {
				$v = implode( ',', $v );
			}
			$in[ $k ] = $v;
		}
		return $in;
	}
}
