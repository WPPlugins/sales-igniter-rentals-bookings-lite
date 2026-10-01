<?php

namespace Sibooking\Model\Emails;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One-time repair of the backslashes the Emails section stored before it unslashed
 * ACF's form values (fixed with the WordPress.org review, September 2026).
 *
 * THE BUG. Admin\EmailSettings bridges the reminder-email fields of Rentals >
 * Settings onto WooCommerce's own woocommerce_{id}_settings option through
 * acf/pre_update_metadata. ACF hands that filter the value as it came in $_POST --
 * still slashed by wp_magic_quotes() -- and the bridge stored it as given, so every
 * Save added one layer: a " became \", then \\\" ; a \ became \\, then \\\\. That is
 * exactly wp_slash() applied once per Save, and it is what this undoes.
 *
 * SCOPE: only what the bridge wrote. The three reminder emails' options, and inside
 * each only the free-text keys the bridge fills (KEYS) -- including the rows of the
 * per-language 'bodies' repeater. Nothing else on the site is read.
 *
 * THE REPAIR: in each string, a backslash that escapes a quote or another backslash
 * (\' \" \\) is removed, pass after pass until the string stops changing (at most
 * MAX_PASSES). Any other backslash -- a Windows path's C:\temp, a CSS escape such as
 * \: -- is left alone, and a string with none of those pairs is not touched at all.
 * Every option is copied into BACKUP_OPTION (not autoloaded) before it is changed,
 * with its name and the time; the count goes to WooCommerce > Status > Logs. Running
 * it again changes nothing.
 */
class SlashRepair {

	/** Set once the repair has run on this site. */
	const DONE_OPTION = 'sibooking_email_slash_repair';

	/** Originals of every option the repair changed: [ [ 'key', 'old', 'time' ], ... ]. */
	const BACKUP_OPTION = 'sibooking_slash_repair_backup';

	/** Five Saves make 32 backslashes out of one, and each pass halves them. */
	const MAX_PASSES = 12;

	/** The keys of woocommerce_{id}_settings the bridge wrote free text into. */
	const KEYS = [ 'subject', 'heading', 'body', 'bodies', 'additional_content', 'adminbcc' ];

	/**
	 * Run the repair if it has not run on this site yet.
	 *
	 * @return int|null values repaired, or null when it had already run
	 */
	public static function run_once() {
		if ( get_option( self::DONE_OPTION ) ) {
			return null;
		}
		$count = self::run();
		update_option(
			self::DONE_OPTION,
			[
				'time'     => time(),
				'version'  => defined( 'SIBOOKING_VERSION' ) ? SIBOOKING_VERSION : '',
				'repaired' => $count,
			],
			false
		);
		return $count;
	}

	/**
	 * @return int how many string values were changed
	 */
	public static function run() {
		$backup = get_option( self::BACKUP_OPTION, [] );
		$backup = is_array( $backup ) ? $backup : [];
		$total  = 0;

		foreach ( self::option_names() as $name ) {
			$stored = get_option( $name, null );
			if ( ! is_array( $stored ) ) {
				continue;
			}
			$fixed   = $stored;
			$changed = 0;
			foreach ( self::KEYS as $key ) {
				if ( array_key_exists( $key, $stored ) ) {
					$fixed[ $key ] = self::unescape_deep( $stored[ $key ], $changed );
				}
			}
			if ( 0 === $changed ) {
				continue;
			}
			// the original goes into the backup before anything is written over it
			$backup[] = [
				'key'  => $name,
				'old'  => $stored,
				'time' => time(),
			];
			update_option( self::BACKUP_OPTION, $backup, false );
			update_option( $name, $fixed );
			$total += $changed;
		}

		if ( $total > 0 && function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->info(
				sprintf( 'Rental reminder emails: removed extra backslashes from %d saved text value(s); the originals are kept in the %s option.', $total, self::BACKUP_OPTION ),
				[ 'source' => 'sibooking' ]
			);
		}
		return $total;
	}

	/** @return string[] the options the bridge wrote: one per reminder email */
	public static function option_names() {
		return array_map(
			static function ( $emailId ) {
				return 'woocommerce_' . $emailId . '_settings';
			},
			// sibooking_overdue: the overdue reminder email's settings, which this plugin wrote
			// itself up to 1.0.8 and which may carry the same slashes; the repair runs before any
			// other plugin could name it
			array_values( array_unique( array_merge( array_values( Defaults::emailIds() ), [ 'sibooking_overdue' ] ) ) )
		);
	}

	/**
	 * Undo repeated wp_slash(): drop the backslash of every \' \" \\ pair, until
	 * nothing changes. Other backslashes stay.
	 *
	 * @param string $value
	 * @return string
	 */
	public static function unescape( $value ) {
		for ( $pass = 0; $pass < self::MAX_PASSES; $pass++ ) {
			$next = preg_replace( '/\\\\([\'"\\\\])/', '$1', $value );
			if ( null === $next || $next === $value ) {
				break;
			}
			$value = $next;
		}
		return $value;
	}

	/**
	 * @param mixed $value   a string, or an array of them (the 'bodies' rows)
	 * @param int   $changed incremented for every string that changes
	 * @return mixed
	 */
	private static function unescape_deep( $value, &$changed ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::unescape_deep( $v, $changed );
			}
			return $value;
		}
		if ( ! is_string( $value ) ) {
			return $value;
		}
		$fixed = self::unescape( $value );
		if ( $fixed !== $value ) {
			$changed++;
		}
		return $fixed;
	}
}
