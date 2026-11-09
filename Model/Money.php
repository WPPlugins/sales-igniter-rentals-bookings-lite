<?php

namespace Sibooking\Model;

/**
 * Amounts that round the same on every PHP version.
 *
 * Up to PHP 8.3, round() and number_format() first settled a float to 15 significant digits. PHP 8.4 stopped doing
 * that, so a worked-out amount that should end on a half cent and is held a hair under it (102.00 + 8.415 is
 * 110.41499999999999 in a float) came to 110.42 up to 8.3 and comes to 110.41 on 8.4. settle() does the same step
 * first, so the amount has one answer on every version, and changes nothing up to 8.3.
 *
 * Use it on a computed amount right before round(), number_format(), wc_format_decimal() with decimals, or wc_price().
 * A plain helper with no hooks: InitLoader skips it (no init()).
 */
final class Money {

	/**
	 * @param float|int|string $amount a computed amount
	 * @return float the same amount, settled to 15 significant digits
	 */
	public static function settle( $amount ) {
		$amount = (float) $amount;
		if ( ! is_finite( $amount ) || 0.0 === $amount ) {
			return $amount;
		}
		// PHP 8.3's own first step of round(), copied exactly (_php_math_round): scale to 15 significant digits
		// with a float multiply, then half up. sprintf( '%.15h' ) rounds the exact binary value instead, and where
		// a subtraction cancelled most digits (5.92 - 5.145 is 0.77499999999999947) it can land on the other side
		// of the half. Before PHP 8.4, round() takes this same step itself, so doing it first changes nothing there.
		$exp    = 14 - (int) floor( log10( abs( $amount ) ) );
		$scale  = abs( $exp ) <= 22 ? (float) ( '1e' . abs( $exp ) ) : pow( 10.0, abs( $exp ) );
		$digits = $exp >= 0 ? $amount * $scale : $amount / $scale;
		$digits = $digits >= 0.0 ? floor( $digits + 0.5 ) : ceil( $digits - 0.5 );
		return $exp >= 0 ? $digits / $scale : $digits * $scale;
	}
}
