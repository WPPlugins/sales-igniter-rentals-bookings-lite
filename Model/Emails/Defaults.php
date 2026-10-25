<?php

namespace Sibooking\Model\Emails;

use Sibooking\Model\Reminders\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The wording the reminder emails ship with (the pickup and return reminders; a
 * reminder kind another plugin adds carries its own, see Rules::kinds()).
 *
 * TWO THINGS ABOUT THIS FILE ARE LOAD-BEARING.
 *
 * 1. THE DEFAULTS ARE GETTEXT CALLS, NOT STORED STRINGS. A reminder renders in the
 *    *customer's* locale (Includes\Emails\CustomerLocale switches the locale around
 *    the whole send), so `__()` evaluated at send time gives a French customer French
 *    and a German customer German out of one shipped pack. The moment a literal
 *    string is stored in an option that stops being true and every customer gets
 *    whichever language the shop owner happened to be looking at. 1.0.65 was released
 *    to fix exactly that class of bug; see Model\Emails\Settings::body() for the
 *    fallback chain that keeps it working, and Admin\EmailSettings::normalise() for
 *    the rule that stops an untouched default from ever being stored.
 *
 * 2. THE DEFAULTS ARE SHOWN, NOT HINTED. The settings screen pre-fills the body,
 *    subject and heading boxes with the real wording rather than leaving an empty box
 *    with grey placeholder text, because a shop owner who cannot see what we send
 *    cannot decide whether to change it. Saving the screen without touching the text
 *    stores nothing (normalise() blanks a value that is still one of ours), so the
 *    translated fallback survives a Save.
 *
 * The bodies are written as merge-tag templates -- see Model\Emails\MergeTags for the
 * vocabulary, which is deliberately the same one the Text messages tab uses. Since
 * 1.0.6 THE WHOLE EMAIL IS IN THE BODY: the per-item list is {items}, the shop's
 * address is {store_address}, and the map is an ordinary anchor around {map_link}.
 * Before that the list and the address were printed by templates/emails/*.php after
 * the body, in wording nobody could change -- a shop owner could see the store
 * address in a rendered email and not find it anywhere in the settings box.
 *
 * 3. EACH BODY IS ONE __() CALL, NEVER ASSEMBLED FROM PARTS. isShipped() below
 *    compares a submitted body against the shipped text to decide whether to store
 *    it, and that comparison is the only thing stopping an untouched Save from
 *    freezing the admin's own language onto every customer. A body concatenated
 *    from pieces could never match one, so every Save would store it.
 *
 * {items} is the per-item truth -- every product with ITS OWN pickup and return
 * moment, printed even when they all match -- while {pickup} and {return} are the
 * bounds across the reminder. The wordings here are phrased as bounds for exactly
 * that reason: "starts on", "booked from X to Y", never "your slot is".
 *
 * No init(): a table of strings, so InitLoader skips it.
 */
class Defaults {

	/**
	 * en_US plus every locale the product ships a language pack for.
	 *
	 * This list is what the settings screen offers in the "Other languages" rows and
	 * what EmailWordingTest walks when it checks that no translation of a reminder
	 * body has dropped a merge tag, so it must stay in step with Languages/*.po --
	 * the test fails if a pack is shipped that is not listed here, or listed here
	 * without a pack.
	 */
	const LOCALES = [
		'en_US',
		'fr_FR', 'de_DE', 'es_ES', 'it_IT', 'nl_NL', 'pt_BR', 'pt_PT',
		'zh_CN', 'hi_IN', 'ar', 'ru_RU', 'tr_TR', 'ro_RO',
		'pl_PL', 'ja', 'ko_KR',
		'sv_SE', 'da_DK', 'fi', 'el', 'cs_CZ',
		'de_CH', 'fr_CH', 'it_CH',
	];

	/** This plugin's reminder kinds => the WooCommerce email id each is configured under. */
	const EMAIL_IDS = [
		'pickup'  => 'sibooking_pickup',
		'return'  => 'sibooking_reminder',
	];

	/** @return array<string, string> every reminder kind => its WooCommerce email id (Rules::kinds()) */
	public static function emailIds() {
		$ids = self::EMAIL_IDS;
		foreach ( Rules::kinds() as $kind => $def ) {
			if ( '' !== $def['email'] ) {
				$ids[ $kind ] = $def['email'];
			}
		}
		return $ids;
	}

	/** @return string[] the reminder kinds, in the order the screen shows them */
	public static function kinds() {
		return array_keys( self::emailIds() );
	}

	/** 'sibooking_reminder' => 'return', and '' for anything else. */
	public static function kindForEmailId( $emailId ) {
		$flipped = array_flip( self::emailIds() );
		return isset( $flipped[ $emailId ] ) ? $flipped[ $emailId ] : '';
	}

	public static function emailId( $kind ) {
		$ids = self::emailIds();
		return isset( $ids[ $kind ] ) ? $ids[ $kind ] : '';
	}

	/** A reminder kind added by another plugin: one text of its definition (Rules::kinds()). */
	private static function added( $kind, $key ) {
		$def = Rules::kind( $kind );
		return $def && is_string( $def[ $key ] ) ? $def[ $key ] : '';
	}

	/**
	 * The shipped body for a reminder, in whatever locale is current.
	 *
	 * Call it at send time, inside the customer's locale, and never store what it
	 * returns unless the shop owner has actually edited it.
	 *
	 * THE WORDING STATES THE BOOKED PERIOD, IT NEVER CLAIMS A PAST EVENT. Nothing in
	 * this plugin records that a customer collected a rental (the reminder's rows can
	 * only be narrowed by another plugin, through `sibooking_reminder_items`). So a
	 * rental that was booked and never picked up still gets this email. "You picked it up on ..." would tell that customer they
	 * collected something they never collected -- a support ticket, and a shop that
	 * looks careless. "booked from ... to ..." is true either way, and still carries
	 * the pickup date and time, the return date and time and (through the template's
	 * own per-item list) the products, which is what was asked for.
	 */
	public static function body( $kind ) {
		switch ( $kind ) {
			case 'pickup':
				return __(
					"Hi {customer_first_name},\n\nYour rental from {shop_name} starts on {pickup}. Here is what you are picking up:\n\n{items}\n\nWhere to collect it:\n{store_address}\n<a href=\"{map_link}\">Map to the Store</a>",
					'sales-igniter-rentals-bookings-lite'
				);
			case 'return':
				return __(
					"Hi {customer_first_name},\n\nYour rental from {shop_name} is booked from {pickup} to {return}. This is a reminder to have it back by then. Here is what is due back:\n\n{items}\n\nWhere to return it:\n{store_address}\n<a href=\"{map_link}\">Map to the Store</a>",
					'sales-igniter-rentals-bookings-lite'
				);
		}
		return self::added( $kind, 'body' );
	}


	/**
	 * The shipped subject line, in whatever locale is current.
	 *
	 * These live here rather than in the three WC_Email classes so that the settings
	 * screen can show them as real, editable starting text without instantiating a
	 * mailer, and so that there is exactly one copy of each msgid.
	 */
	public static function subject( $kind ) {
		switch ( $kind ) {
			case 'pickup':
				return __( '[{site_title}]: Your rental is ready for pickup — order #{order_number}', 'sales-igniter-rentals-bookings-lite' );
			case 'return':
				return __( '[{site_title}]: Your rental is due back soon — order #{order_number}', 'sales-igniter-rentals-bookings-lite' );
		}
		return self::added( $kind, 'subject' );
	}

	/** The shipped email heading, in whatever locale is current. */
	public static function heading( $kind ) {
		switch ( $kind ) {
			case 'pickup':
				return __( 'Your rental is ready for pickup', 'sales-igniter-rentals-bookings-lite' );
			case 'return':
				return __( 'Your rental is due back soon', 'sales-igniter-rentals-bookings-lite' );
		}
		return self::added( $kind, 'heading' );
	}

	/** What the settings screen calls each reminder. */
	public static function label( $kind ) {
		switch ( $kind ) {
			case 'pickup':
				return __( 'Pickup reminder', 'sales-igniter-rentals-bookings-lite' );
			case 'return':
				return __( 'Return reminder', 'sales-igniter-rentals-bookings-lite' );
		}
		return self::added( $kind, 'label' );
	}

	/** What the Emails section says about when each reminder is sent. */
	public static function blurb( $kind ) {
		switch ( $kind ) {
			case 'pickup':
				return __( 'Sent before the rental starts.', 'sales-igniter-rentals-bookings-lite' );
			case 'return':
				return __( 'Sent before the rental is due back.', 'sales-igniter-rentals-bookings-lite' );
		}
		return self::added( $kind, 'blurb' );
	}

	/**
	 * Does a submitted string still look like something we shipped?
	 *
	 * The settings screen pre-fills the boxes with the real wording, so a Save with
	 * nothing edited posts our own default back at us. Storing it would freeze that
	 * language onto every customer. So a value that matches the shipped text -- in
	 * the locale the admin is looking at, in the site's locale, or in the English
	 * source -- is stored as empty and falls back through __() at send time.
	 *
	 * COMPARE ON NORMALISED TEXT, NEVER ON THE RAW STRING. A browser submits the
	 * contents of a <textarea> with CRLF line breaks whatever it was rendered with
	 * (the HTML form-submission "normalize newlines" step), and our defaults are
	 * written with LF. An exact comparison therefore says "the owner edited it" for
	 * every shop that opens the Emails section and presses Save without touching
	 * anything -- which stores the English default and takes every French customer's
	 * translation away. That is the same bug 1.0.65 fixed, walked in through the
	 * form instead of through the code. A unit test calling update_field() with our
	 * own LF string never sees it; only a real form post does.
	 *
	 * @param string $kind a reminder kind (kinds())
	 * @param string $slot body|subject|heading
	 */
	public static function isShipped( $kind, $slot, $value ) {
		$value = self::normaliseText( $value );
		if ( '' === $value ) {
			return true;
		}

		$locales = array_unique( array_filter( [
			function_exists( 'determine_locale' ) ? determine_locale() : '',
			function_exists( 'get_locale' ) ? get_locale() : '',
			'en_US',
		] ) );

		foreach ( $locales as $locale ) {
			$switched = false;
			if ( $locale && function_exists( 'switch_to_locale' ) && $locale !== determine_locale() ) {
				$switched = switch_to_locale( $locale );
			}
			$shipped = self::slot( $kind, $slot );
			if ( $switched ) {
				restore_previous_locale();
			}
			if ( '' !== $shipped && self::normaliseText( $shipped ) === $value ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The form of a wording that two sources can be compared in, and the form a body
	 * is stored in: LF line breaks, no trailing whitespace on a line, nothing either
	 * end. Everything else about the text is left exactly as it was typed.
	 */
	public static function normaliseText( $value ) {
		$value = str_replace( [ "\r\n", "\r" ], "\n", (string) $value );
		$value = preg_replace( '/[ \t]+\n/', "\n", $value );
		return trim( (string) $value );
	}

	/** body|subject|heading for a kind, in the current locale. */
	public static function slot( $kind, $slot ) {
		switch ( $slot ) {
			case 'body':
				return self::body( $kind );
			case 'subject':
				return self::subject( $kind );
			case 'heading':
				return self::heading( $kind );
		}
		return '';
	}

	/**
	 * Does a stored row's locale answer for the locale this email renders in?
	 *
	 * 'fr' matches 'fr_FR' and 'fr_CA', because WPML and Polylang hand us two-letter
	 * codes and a shop owner who types "fr" means French.
	 */
	public static function localeMatches( $rowLocale, $locale ) {
		$rowLocale = str_replace( '-', '_', trim( (string) $rowLocale ) );
		$locale    = str_replace( '-', '_', trim( (string) $locale ) );
		if ( '' === $rowLocale || '' === $locale ) {
			return false;
		}
		if ( strcasecmp( $rowLocale, $locale ) === 0 ) {
			return true;
		}
		if ( false === strpos( $rowLocale, '_' ) ) {
			return 0 === stripos( $locale, $rowLocale . '_' );
		}
		return false;
	}
}
