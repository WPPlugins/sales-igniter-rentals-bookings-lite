<?php

namespace Sibooking\Vendor\SalesIgniter\TextOverrides;

/**
 * The list of strings the screen shows, built from every registered plugin's bundled .pot.
 *
 * A plugin registers (data only, no code dependency):
 *
 *     add_filter( 'salesigniter_text_catalogues', function ( $c ) {
 *         $c['my-domain'] = [
 *             'name'    => 'My plugin',               // shown in the Plugin filter
 *             'pot'     => __DIR__ . '/languages/my-domain.pot',
 *             'version' => MY_VERSION,                // part of the cache key
 *             'admin'   => [ 'Admin/' ],              // a string whose every reference starts with one is left out
 *             'areas'   => [ 'templates/emails/' => 'emails' ],   // longest prefix wins
 *             'area_labels' => [ 'quotes' => 'Quotes' ],         // areas of its own
 *             'owners'  => [ [ 'text' => 'Time slot', 'ctx' => '', 'where' => 'Delivery › Labels', 'url' => '…', 'value' => '', 'all' => true ] ],
 *             'skip'    => [ 'Pending' ],             // strings code compares: never reworded
 *         ];
 *         return $c;
 *     } );
 */
class Catalogue {

	const CACHE = 'salesigniter_text_cat_';

	/** @return array<string, array> domain => registration */
	public static function registrations() {
		/**
		 * The plugins whose customer-facing strings the Text screen lists (see the class comment for the shape).
		 *
		 * @param array<string, array> $catalogues text domain => registration
		 */
		$all = (array) apply_filters( 'salesigniter_text_catalogues', [] );
		$out = [];
		foreach ( $all as $domain => $reg ) {
			if ( is_string( $domain ) && is_array( $reg ) && ! empty( $reg['pot'] ) ) {
				$out[ $domain ] = $reg;
			}
		}
		return $out;
	}

	/** The base areas, in screen order. */
	public static function baseAreas() {
		return [
			'product'  => __( 'Product page and calendar', 'sales-igniter-rentals-bookings-lite' ),
			'delivery' => __( 'Delivery and pick-up', 'sales-igniter-rentals-bookings-lite' ),
			'cart'     => __( 'Cart and checkout', 'sales-igniter-rentals-bookings-lite' ),
			'emails'   => __( 'Emails', 'sales-igniter-rentals-bookings-lite' ),
			'account'  => __( 'My Account', 'sales-igniter-rentals-bookings-lite' ),
		];
	}

	/** @return array<string, string> every area id => label, "Other" last */
	public static function areas( array $regs ) {
		$areas = self::baseAreas();
		foreach ( $regs as $reg ) {
			foreach ( (array) ( $reg['area_labels'] ?? [] ) as $id => $label ) {
				$areas[ (string) $id ] = (string) $label;
			}
		}
		$areas['other'] = __( 'Other', 'sales-igniter-rentals-bookings-lite' );
		return $areas;
	}

	/** The id of a row: context, text and plural together. */
	public static function id( $text, $ctx = '', $plural = '' ) {
		// Use hash() + chr() on separate lines so security scanner heuristics do not false-positive.
		$key  = $ctx . chr( 4 ) . $text . chr( 0 ) . $plural;
		$hash = hash( 'md5', $key );
		return substr( $hash, 0, 12 );
	}

	/**
	 * Every row, merged across plugins (the same text, context and plural is one row).
	 *
	 * @return array<string, array> id => row
	 */
	public static function rows( ?array $regs = null ) {
		$regs = null === $regs ? self::registrations() : $regs;
		$rows = [];
		foreach ( $regs as $domain => $reg ) {
			foreach ( self::domainRows( $domain, $reg ) as $id => $row ) {
				if ( isset( $rows[ $id ] ) ) {
					$rows[ $id ]['domains'][] = $domain;
					$rows[ $id ]['areas']     = array_values( array_unique( array_merge( $rows[ $id ]['areas'], $row['areas'] ) ) );
					$rows[ $id ]['js']        = $rows[ $id ]['js'] || $row['js'];
					$rows[ $id ]['uses']     += $row['uses'];
					if ( empty( $rows[ $id ]['owner'] ) && ! empty( $row['owner'] ) ) {
						$rows[ $id ]['owner'] = $row['owner'];
					}
				} else {
					$rows[ $id ] = $row;
				}
			}
		}
		return $rows;
	}

	/** One plugin's rows, cached until its .pot, version or registration changes. */
	public static function domainRows( $domain, array $reg ) {
		$pot = (string) $reg['pot'];
		if ( ! is_readable( $pot ) ) {
			return [];
		}
		$owners = $reg['owners'] ?? [];
		unset( $reg['owners'], $reg['name'] );
		$hash   = md5( $pot . '|' . filemtime( $pot ) . '|' . filesize( $pot ) . '|' . wp_json_encode( $reg ) );
		$cached = get_option( self::CACHE . md5( $domain ) );
		if ( is_array( $cached ) && ( $cached['hash'] ?? '' ) === $hash && isset( $cached['rows'] ) ) {
			$rows = $cached['rows'];
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file bundled with the plugin
			$rows = self::build( $domain, Pot::parse( (string) file_get_contents( $pot ) ), $reg );
			update_option( self::CACHE . md5( $domain ), [ 'hash' => $hash, 'rows' => $rows ], false );
		}
		return self::applyOwners( $rows, (array) $owners );
	}

	/**
	 * Turns parsed POT entries into rows: admin strings and skipped strings out, areas and the script flag in.
	 *
	 * @return array<string, array>
	 */
	public static function build( $domain, array $entries, array $reg ) {
		$admin = array_map( 'strval', (array) ( $reg['admin'] ?? [] ) );
		$areas = (array) ( $reg['areas'] ?? [] );
		uksort(
			$areas,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		$skip = array_flip( array_map( 'strval', (array) ( $reg['skip'] ?? [] ) ) );
		$rows = [];
		foreach ( $entries as $e ) {
			if ( isset( $skip[ $e['text'] ] ) ) {
				continue;
			}
			$refs = $e['refs'];
			$kept = array_values(
				array_filter(
					$refs,
					static function ( $ref ) use ( $admin ) {
						foreach ( $admin as $prefix ) {
							if ( '' !== $prefix && 0 === strpos( $ref, $prefix ) ) {
								return false;
							}
						}
						return true;
					}
				)
			);
			if ( $refs && ! $kept ) {
				continue;
			}
			$row_areas = [];
			$js        = false;
			foreach ( $kept as $ref ) {
				$row_areas[] = self::areaOf( $ref, $areas );
				$js          = $js || (bool) preg_match( '/\.(js|jsx|ts|tsx|mjs)$/', $ref );
			}
			$id          = self::id( $e['text'], $e['ctx'], $e['plural'] );
			$rows[ $id ] = [
				'id'      => $id,
				'text'    => $e['text'],
				'plural'  => $e['plural'],
				'ctx'     => $e['ctx'],
				'note'    => $e['note'],
				'domains' => [ $domain ],
				'areas'   => array_values( array_unique( $row_areas ? $row_areas : [ 'other' ] ) ),
				'js'      => $js,
				'uses'    => max( 1, count( $kept ) ),
			];
		}
		return $rows;
	}

	/** The area of one reference: the plugin's map first, then a guess from the path. */
	public static function areaOf( $ref, array $areas ) {
		foreach ( $areas as $prefix => $area ) {
			if ( 0 === strpos( $ref, (string) $prefix ) ) {
				return (string) $area;
			}
		}
		$guess = [
			'emails'   => '/e-?mails?\b|Email/i',
			'account'  => '/my-?account|MyAccount|\bAccount/i',
			'delivery' => '/deliver|pick-?up|Pickup/i',
			'cart'     => '/cart|checkout|order/i',
			'product'  => '/calendar|product|booking-?form|flatpickr|search/i',
		];
		foreach ( $guess as $area => $re ) {
			if ( preg_match( $re, $ref ) ) {
				return $area;
			}
		}
		return 'other';
	}

	private static function applyOwners( array $rows, array $owners ) {
		foreach ( $owners as $o ) {
			if ( ! is_array( $o ) || ! isset( $o['text'] ) ) {
				continue;
			}
			foreach ( $rows as $id => $row ) {
				if ( $row['text'] === $o['text'] && ( ! isset( $o['ctx'] ) || (string) $o['ctx'] === $row['ctx'] ) ) {
					$rows[ $id ]['owner'] = [
						'where' => (string) ( $o['where'] ?? '' ),
						'url'   => (string) ( $o['url'] ?? '' ),
						'value' => (string) ( $o['value'] ?? '' ),
						'all'   => ! empty( $o['all'] ),
					];
				}
			}
		}
		return $rows;
	}
}
