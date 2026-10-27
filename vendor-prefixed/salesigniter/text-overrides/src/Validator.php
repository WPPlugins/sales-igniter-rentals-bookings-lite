<?php

namespace Sibooking\Vendor\SalesIgniter\TextOverrides;

/**
 * Checks new wording against its source: placeholders (blocking), merge tags (warning), HTML (cleaned to the
 * source's own tags). Pure except for wp_kses(), which is only called when the new text contains a tag.
 */
class Validator {

	/** printf placeholders: %s, %d, %1$s, %05.2f, %'*10s ... and the literal %%. */
	const PLACEHOLDER = '/%(?:%|(?:(\d+)\$)?[-+ 0#]*(?:\'.)?\d*(?:\.\d+)?([bcdeEfFgGosuxX]))/';

	/**
	 * The placeholders of a text, by position.
	 *
	 * @return array{0: array<int, string>, 1: bool, 2: bool} [ position => conversion ], uses numbered, lone % present
	 */
	public static function placeholders( $text ) {
		$out      = [];
		$numbered = false;
		$plain    = false;
		$next     = 1;
		preg_match_all( self::PLACEHOLDER, (string) $text, $m, PREG_SET_ORDER );
		foreach ( $m as $p ) {
			if ( '%%' === $p[0] ) {
				continue;
			}
			if ( '' !== $p[1] ) {
				$numbered          = true;
				$out[ (int) $p[1] ] = $p[2];
			} else {
				$plain          = true;
				$out[ $next++ ] = $p[2];
			}
		}
		$rest = preg_replace( self::PLACEHOLDER, '', (string) $text );
		$lone = false !== strpos( (string) $rest, '%' );
		ksort( $out );
		return [ $out, $numbered && $plain, $lone ];
	}

	/**
	 * Checks one wording. Blocking problems go in `errors`, the rest in `warnings`.
	 *
	 * @param string $source  the English source (singular or plural form it replaces)
	 * @param string $new
	 * @param bool   $subset  true for the "one" form of a plural string: placeholders may be left out
	 * @return array{errors: string[], warnings: string[], value: string}
	 */
	public static function check( $source, $new, $subset = false ) {
		$errors   = [];
		$warnings = [];
		$new      = (string) $new;
		if ( strlen( $new ) > Store::MAX_LENGTH ) {
			/* translators: %d: the longest allowed length. */
			$errors[] = sprintf( __( 'Keep it under %d characters.', 'sales-igniter-rentals-bookings-lite' ), Store::MAX_LENGTH );
		}
		list( $want, , ) = self::placeholders( $source );
		list( $have, $mixed, $lone ) = self::placeholders( $new );
		if ( $mixed ) {
			$errors[] = __( 'Use either numbered placeholders or plain ones, not both.', 'sales-igniter-rentals-bookings-lite' );
		}
		foreach ( $want as $pos => $conv ) {
			if ( ! isset( $have[ $pos ] ) ) {
				if ( ! $subset ) {
					/* translators: %s: a placeholder such as %s or %1$s. */
					$errors[] = sprintf( __( 'Keep %s: it is replaced by a value such as a name, date or number.', 'sales-igniter-rentals-bookings-lite' ), self::show( $pos, $conv, count( $want ) ) );
				}
			} elseif ( $have[ $pos ] !== $conv ) {
				/* translators: %s: a placeholder such as %s or %1$s. */
				$errors[] = sprintf( __( 'Keep %s as it is.', 'sales-igniter-rentals-bookings-lite' ), self::show( $pos, $conv, count( $want ) ) );
			}
		}
		foreach ( $have as $pos => $conv ) {
			if ( ! isset( $want[ $pos ] ) ) {
				/* translators: %s: a placeholder such as %s or %1$s. */
				$errors[] = sprintf( __( 'Remove %s: the original has no such value.', 'sales-igniter-rentals-bookings-lite' ), self::show( $pos, $conv, count( $have ) ) );
			}
		}
		if ( $lone && $want ) {
			/* translators: shown as typed: %% is how a percent sign is written, not replaced. */
			$errors[] = __( 'Write a percent sign as %%.', 'sales-igniter-rentals-bookings-lite' );
		}
		$tags_want = self::mergeTags( $source );
		$tags_have = self::mergeTags( $new );
		$missing   = array_diff( $tags_want, $tags_have );
		$added     = array_diff( $tags_have, $tags_want );
		if ( $missing ) {
			/* translators: %s: merge tags such as {order_number}. */
			$warnings[] = sprintf( __( 'Left out: %s.', 'sales-igniter-rentals-bookings-lite' ), implode( ', ', $missing ) );
		}
		if ( $added ) {
			/* translators: %s: merge tags such as {order_number}. */
			$warnings[] = sprintf( __( 'Not in the original, may show as typed: %s.', 'sales-igniter-rentals-bookings-lite' ), implode( ', ', $added ) );
		}
		return [
			'errors'   => $errors,
			'warnings' => $warnings,
			'value'    => self::cleanHtml( $source, $new ),
		];
	}

	/** How to write a placeholder back to the user. */
	private static function show( $pos, $conv, $count ) {
		return $count > 1 ? '%' . $pos . '$' . $conv : '%' . $conv;
	}

	/** @return string[] `{tag}` merge tags and `[shortcode` openers in a text */
	public static function mergeTags( $text ) {
		preg_match_all( '/\{[a-z0-9_]+\}|\[[a-z0-9_-]+/i', (string) $text, $m );
		return array_values( array_unique( $m[0] ) );
	}

	/**
	 * The tags (and their attribute names) of the source.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function sourceTags( $source ) {
		$allowed = [];
		preg_match_all( '/<([a-z][a-z0-9]*)\b([^>]*)>/i', (string) $source, $m, PREG_SET_ORDER );
		foreach ( $m as $t ) {
			$tag = strtolower( $t[1] );
			if ( ! isset( $allowed[ $tag ] ) ) {
				$allowed[ $tag ] = [];
			}
			preg_match_all( '/([a-z_:][-a-z0-9_:.]*)\s*=/i', $t[2], $a );
			foreach ( $a[1] as $name ) {
				$allowed[ $tag ][ strtolower( $name ) ] = true;
			}
		}
		return $allowed;
	}

	/** Plain text, or only the source's own tags and attributes. Line breaks only where the source has them. */
	public static function cleanHtml( $source, $new ) {
		if ( false === strpos( (string) $source, "\n" ) ) {
			$new = str_replace( [ "\r\n", "\r", "\n" ], ' ', $new );
		} else {
			$new = str_replace( "\r\n", "\n", $new );
		}
		if ( false === strpos( $new, '<' ) ) {
			return $new;
		}
		if ( function_exists( 'wp_kses' ) ) {
			return wp_kses( $new, self::sourceTags( $source ) );
		}
		return strip_tags( $new );
	}
}
