<?php

namespace Sibooking\Model\Mcp;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Storefront\LocationsProvider;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\Location;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\LocationList;

/**
 * list_rental_locations, for a shop where another plugin runs pick-up locations: it answers the
 * `sibooking_mcp_locations` filter, and only then is the tool offered (Model\Mcp\Tools).
 *
 * No init(): InitLoader skips it.
 */
final class LocationsAdapter implements LocationsProvider {

	const DAYS = [ 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun' ];

	public function listRentalLocations( int $limit ): LocationList {
		/**
		 * The places rentals are picked up and returned, for AI assistants (list_rental_locations).
		 * Only public facts: each [ 'id' => string, 'name' => string, 'address' => ?string,
		 * 'timezone' => ?string, 'pickup' => bool, 'return' => bool, 'hours' => [ [ 'day' => 'mon',
		 * 'open' => '09:00', 'close' => '17:00' ], ... ], 'lat' => ?float, 'lng' => ?float ]. The tool
		 * is offered only while something answers this filter.
		 *
		 * @since 1.0.16
		 *
		 * @param array[] $locations
		 * @param int     $limit     the most the caller asked for (1-100)
		 */
		$rows = (array) apply_filters( 'sibooking_mcp_locations', [], $limit );
		$out  = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['id'], $row['name'] ) || '' === (string) $row['name'] ) {
				continue;
			}
			$hours = [];
			foreach ( (array) ( $row['hours'] ?? [] ) as $h ) {
				if ( is_array( $h ) && in_array( $h['day'] ?? '', self::DAYS, true )
					&& preg_match( '/^\d{2}:\d{2}$/', (string) ( $h['open'] ?? '' ) ) && preg_match( '/^\d{2}:\d{2}$/', (string) ( $h['close'] ?? '' ) ) ) {
					$hours[] = [ 'day' => (string) $h['day'], 'open' => (string) $h['open'], 'close' => (string) $h['close'] ];
				}
			}
			$out[] = new Location(
				(string) $row['id'],
				wp_strip_all_tags( (string) $row['name'] ),
				isset( $row['address'] ) && '' !== (string) $row['address'] ? wp_strip_all_tags( (string) $row['address'] ) : null,
				isset( $row['timezone'] ) && '' !== (string) $row['timezone'] ? (string) $row['timezone'] : null,
				! array_key_exists( 'pickup', $row ) || ! empty( $row['pickup'] ),
				! array_key_exists( 'return', $row ) || ! empty( $row['return'] ),
				$hours,
				isset( $row['lat'] ) && is_numeric( $row['lat'] ) ? (float) $row['lat'] : null,
				isset( $row['lng'] ) && is_numeric( $row['lng'] ) ? (float) $row['lng'] : null
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return new LocationList( $out );
	}
}
