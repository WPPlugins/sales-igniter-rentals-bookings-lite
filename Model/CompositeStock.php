<?php

namespace Sibooking\Model;

/**
 * A composite or bundle selection read as ONE rental product: how many whole combinations
 * can be out at once, and how many are out at each moment.
 *
 * A combination needs `per` units of every chosen part. With `stock` units of a part and
 * `booked` of them out at a moment, the part allows floor( ( stock - booked ) / per )
 * combinations then; the selection allows the lowest of those over its parts. So:
 *
 *  - capacity  = min over the parts of floor( stock / per ): the most the selection can rent
 *                on a day nothing is booked (the quantity box's limit before dates are
 *                picked), 0 when one part cannot make a single combination (out of stock);
 *  - intervals = an inventory array (InventoryArray's [ q, d, s, e ] shape, sorted, no
 *                overlaps) of combinations out: capacity minus what the parts still allow,
 *                for every stretch of time where that is above 0.
 *
 * With that the calendar treats the selection exactly like a product with `capacity` units:
 * Inventory::getFullyBookedDays() turns the intervals into days, and a quantity of N is
 * refused on a day with fewer than N combinations left (sibookingCalendarRules.js). Until
 * 1.0.13 the calendar merged the parts' own intervals, compared each part against its own
 * stock for a quantity of 1, and sent the last part's stock as the capacity, so the quantity
 * box was never limited and a part with no stock left every day free.
 *
 * Pure: no database, no clock. No init(): InitLoader skips it.
 */
class CompositeStock {

	/**
	 * @param array $parts list of [ 'id' => int, 'per' => int units per combination (>= 1),
	 *                     'stock' => int units of the part (Inventory::getMaxQty()),
	 *                     'intervals' => the part's inventory array ]
	 * @return array{capacity: int, intervals: array, short: int[]} `short`: the parts that
	 *               cannot make one combination from their stock
	 */
	public static function combine( array $parts ) {
		$capacity = null;
		$short    = [];
		$cuts     = [];
		$clean    = [];
		foreach ( $parts as $part ) {
			$per   = max( 1, (int) ( $part['per'] ?? 1 ) );
			$stock = max( 0, (int) ( $part['stock'] ?? 0 ) );
			$most  = intdiv( $stock, $per );
			if ( 0 === $most ) {
				$short[] = (int) ( $part['id'] ?? 0 );
			}
			$capacity = null === $capacity ? $most : min( $capacity, $most );
			$rows     = [];
			foreach ( (array) ( $part['intervals'] ?? [] ) as $iv ) {
				$s = isset( $iv['s'] ) ? strtotime( $iv['s'] . ' UTC' ) : false;
				$e = isset( $iv['e'] ) ? strtotime( $iv['e'] . ' UTC' ) : false;
				$q = (int) ( $iv['q'] ?? 0 );
				if ( false === $s || false === $e || $e <= $s || $q <= 0 ) {
					continue;
				}
				$rows[]     = [ $s, $e, $q ];
				$cuts[ $s ] = true;
				$cuts[ $e ] = true;
			}
			$clean[] = [ 'per' => $per, 'stock' => $stock, 'rows' => $rows ];
		}
		$capacity = (int) $capacity;
		if ( $capacity <= 0 || ! $cuts ) {
			return [ 'capacity' => max( 0, $capacity ), 'intervals' => [], 'short' => $short ];
		}
		$cuts = array_keys( $cuts );
		sort( $cuts );

		$out = [];
		for ( $i = 0, $n = count( $cuts ) - 1; $i < $n; $i++ ) {
			$from = $cuts[ $i ];
			$to   = $cuts[ $i + 1 ];
			$left = $capacity;
			foreach ( $clean as $part ) {
				$booked = 0;
				foreach ( $part['rows'] as $row ) {
					if ( $row[0] <= $from && $row[1] >= $to ) {
						$booked += $row[2];
					}
				}
				if ( $booked > 0 ) {
					$left = min( $left, intdiv( max( 0, $part['stock'] - $booked ), $part['per'] ) );
				}
			}
			$q = $capacity - $left;
			if ( $q <= 0 ) {
				continue;
			}
			$last = count( $out ) - 1;
			if ( $last >= 0 && $out[ $last ]['_e'] === $from && $out[ $last ]['q'] === $q ) {
				$out[ $last ]['_e'] = $to;
				continue;
			}
			$out[] = [ 'q' => $q, '_s' => $from, '_e' => $to ];
		}
		$intervals = [];
		foreach ( $out as $iv ) {
			$intervals[] = [
				'q' => $iv['q'],
				'd' => [ 'o' => $iv['q'] ],
				's' => gmdate( 'Y-m-d H:i', $iv['_s'] ),
				'e' => gmdate( 'Y-m-d H:i', $iv['_e'] ),
			];
		}
		return [ 'capacity' => $capacity, 'intervals' => $intervals, 'short' => $short ];
	}
}
