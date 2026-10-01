<?php

namespace Sibooking\Model\Emails;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read and write the three reminder emails' settings.
 *
 * ONE SOURCE OF TRUTH: the WooCommerce option `woocommerce_{email_id}_settings`,
 * which is where WC_Settings_API has always kept them and where WooCommerce >
 * Settings > Emails still reads and writes. Our own Emails section does not keep a
 * second copy in ACF's options rows -- Admin\EmailSettings bridges the ACF fields
 * onto this option at the metadata layer -- so the two screens cannot drift apart
 * and a shop's existing saved subject shows up in ours the first time they open it.
 *
 * Keys in that option: the WooCommerce ones (enabled, subject, heading,
 * additional_content, email_type, and our own adminbcc), plus the two this release
 * adds:
 *
 *   body    string  the main wording, with {merge_tags}
 *   bodies  array   [ [ 'locale' => 'fr_FR', 'body' => '…' ], … ]
 *
 * No init(): a plain service, so InitLoader skips it.
 */
class Settings {

	/** WooCommerce keeps each email's settings here. */
	public static function optionName( $emailId ) {
		return 'woocommerce_' . $emailId . '_settings';
	}

	/** @return array the raw stored settings, or [] */
	public static function all( $emailId ) {
		$stored = get_option( self::optionName( $emailId ), [] );
		return is_array( $stored ) ? $stored : [];
	}

	/** One stored value, with no defaulting: '' means "the shop has not set this". */
	public static function get( $emailId, $key, $default = '' ) {
		$all = self::all( $emailId );
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Write one value back, leaving every other key -- including keys WooCommerce's
	 * own form does not know about -- exactly as it was.
	 */
	public static function set( $emailId, $key, $value ) {
		$all = self::all( $emailId );
		if ( null === $value ) {
			unset( $all[ $key ] );
		} else {
			$all[ $key ] = $value;
		}
		return update_option( self::optionName( $emailId ), $all );
	}

	/** The "Other languages" rows, normalised to [ [locale, body], … ]. */
	public static function bodies( $emailId ) {
		$rows = self::get( $emailId, 'bodies', [] );
		if ( ! is_array( $rows ) ) {
			return [];
		}
		$out = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$out[] = [
				'locale' => (string) ( $row['locale'] ?? '' ),
				'body'   => (string) ( $row['body'] ?? '' ),
			];
		}
		return $out;
	}

	/**
	 * THE BODY ONE CUSTOMER GETS, and the whole reason this class exists.
	 *
	 * In order:
	 *   1. the owner's row for this customer's language, if there is one;
	 *   2. the owner's main body, whatever language they wrote it in -- which is
	 *      why the screen says in place that an edited wording goes to every
	 *      customer unless a row exists for their language;
	 *   3. the wording we ship, resolved through __() and therefore already in the
	 *      customer's language, because CustomerLocale has switched the locale
	 *      around this call.
	 *
	 * Step 3 is the one that must never be lost. Storing a literal default in step 2
	 * would silently take every non-English customer's translation away from them.
	 *
	 * @param string $emailId e.g. 'sibooking_reminder'
	 * @param string $locale  '' means "whatever locale is current"
	 */
	public static function body( $emailId, $locale = '' ) {
		$locale = $locale ?: determine_locale();
		$kind   = Defaults::kindForEmailId( $emailId );

		foreach ( self::bodies( $emailId ) as $row ) {
			if ( '' !== $row['locale'] && '' !== trim( $row['body'] ) && Defaults::localeMatches( $row['locale'], $locale ) ) {
				return $row['body'];
			}
		}

		$main = trim( (string) self::get( $emailId, 'body', '' ) );
		if ( '' !== $main ) {
			return $main;
		}

		return Defaults::body( $kind );
	}

	/**
	 * The shop's own address from WooCommerce's store settings, or '' when it has not
	 * been filled in -- in which case the templates print nothing rather than an empty
	 * box. Lived on Includes\Emails\Pickup until the other reminder emails needed
	 * it too.
	 */
	public static function storeAddress() {
		if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
			return '';
		}
		$address = [
			'address_1' => get_option( 'woocommerce_store_address', '' ),
			'address_2' => get_option( 'woocommerce_store_address_2', '' ),
			'city'      => get_option( 'woocommerce_store_city', '' ),
			'postcode'  => get_option( 'woocommerce_store_postcode', '' ),
			'country'   => WC()->countries->get_base_country(),
			'state'     => WC()->countries->get_base_state(),
		];
		if ( '' === trim( (string) $address['address_1'] ) && '' === trim( (string) $address['city'] ) ) {
			return '';
		}
		return WC()->countries->get_formatted_address( $address );
	}
}
