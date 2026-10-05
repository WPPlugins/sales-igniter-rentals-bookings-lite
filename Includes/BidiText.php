<?php

namespace Sibooking\Includes;

/**
 * Turns the onward arrow round in translated strings on a right-to-left site.
 *
 * Roughly twenty of our translatable strings carry a literal U+2192 RIGHTWARDS
 * ARROW: the dashboard cards ("Send rentals →"), the provider menu paths
 * ("Twilio → Account → General settings"), the iCal instructions, the order-note
 * wording ("Line total %1$s → %2$s."). In all of them the arrow means *onward*,
 * not *rightwards*, so it has to point the other way in Arabic.
 *
 * Nothing does that for us. U+2192 has Bidi_Mirrored=No, so the bidi algorithm
 * places it correctly in the line and still draws it pointing right. (U+003E
 * GREATER-THAN SIGN, which the "Rentals > Settings > Text messages" paths use, IS
 * mirrored and flips by itself -- which is exactly why those need no help and
 * these do.)
 *
 * Why a gettext filter rather than wrapping each call site:
 *
 * - The arrow is inside the msgid, and every shipped translation copies it
 *   through unchanged -- the Arabic pack really does say "تسليم التأجيرات →".
 *   Fixing it at render fixes the translations we already have without
 *   invalidating a single msgid, so no translator has to be asked for anything.
 * - There are ~20 sites across two plugins and they are easy to miss. A new
 *   string with an arrow in it is correct the day it is written.
 *
 * Cost on a left-to-right site: **nothing at all**. `init()` does not register
 * the filters unless `is_rtl()`, so an English shop never enters this code.
 */
class BidiText {

	/** U+2192 RIGHTWARDS ARROW / U+2190 LEFTWARDS ARROW, as UTF-8 bytes. */
	const ONWARD_LTR = "\xE2\x86\x92";
	const ONWARD_RTL = "\xE2\x86\x90";

	/**
	 * Text domains whose strings get the treatment. Add-ons that keep their own
	 * domain extend this through `sibooking_bidi_text_domains` rather than
	 * registering a second set of filters.
	 *
	 * @return string[]
	 */
	public static function domains() {
		/**
		 * The text domains whose strings get right-to-left isolation of numbers and ranges; an add-on with its
		 * own domain adds it here.
		 *
		 * @since 1.0.5
		 *
		 * @param string[] $domains
		 */
		return (array) apply_filters( 'sibooking_bidi_text_domains', [
			'sales-igniter-rentals-bookings-lite',
		] );
	}

	/** @var bool whether our four filters are currently on. */
	private $hooked = false;

	/**
	 * The direction can change *within* a request, and this plugin is one of the
	 * reasons it does: reminder and order emails render in the **customer's**
	 * locale, not the site's (Includes\Emails\CustomerLocale), through
	 * switch_to_locale(). So an English shop with an Arabic customer sends a
	 * right-to-left email, and a gate evaluated once at plugins_loaded would
	 * miss it entirely -- that email would get right-pointing arrows.
	 *
	 * Hence: follow `change_locale` and add or drop the filters to match. An
	 * English shop with no Arabic customers still never runs the callback, which
	 * is the point of gating at all; one that sends an Arabic email gets it right
	 * for the duration of the switch and no longer.
	 */
	/**
	 * **`is_rtl()` is not usable at `plugins_loaded`, which is when this runs.**
	 * `wp-settings.php` fires `plugins_loaded` at line 630 and only creates
	 * `$GLOBALS['wp_locale']` at line 728, and `is_rtl()` returns false outright
	 * when that global is not a `WP_Locale` yet. So a gate evaluated here reads
	 * false on an Arabic site and the filters are never registered -- silently,
	 * because nothing errors and the arrows simply keep pointing the wrong way.
	 *
	 * Hence `after_setup_theme` (line 757, safely past the locale) as the real
	 * decision point, and `change_locale` on top of it for the mid-request
	 * switches that reminder emails make. `sync()` is idempotent, so calling it
	 * from here as well costs nothing and keeps the class correct if the boot
	 * order ever changes again.
	 */
	public function init() {
		add_action( 'after_setup_theme', [ $this, 'sync' ], 0 );
		add_action( 'change_locale', [ $this, 'sync' ] );
		$this->sync();
	}

	/** Bring the hooks into line with the direction in force right now. */
	public function sync() {
		$want = is_rtl();
		if ( $want === $this->hooked ) {
			return;
		}
		$this->hooked = $want;
		$filters = [
			'gettext'                => [ 'flip', 3 ],
			'gettext_with_context'   => [ 'flip_with_context', 4 ],
			'ngettext'               => [ 'flip_plural', 5 ],
			'ngettext_with_context'  => [ 'flip_plural_with_context', 6 ],
		];
		foreach ( $filters as $hook => list( $method, $args ) ) {
			if ( $want ) {
				add_filter( $hook, [ $this, $method ], 10, $args );
			} else {
				remove_filter( $hook, [ $this, $method ], 10 );
			}
		}
	}

	/**
	 * The actual swap. Kept deliberately narrow: only the one character, only our
	 * own text domains, and a `strpos` guard first so the overwhelming majority of
	 * strings cost one byte scan and nothing else.
	 *
	 * @param string $text   the translated string
	 * @param string $domain the text domain it came from
	 * @return string
	 */
	private function swap( $text, $domain ) {
		// Cheapest test first: one byte scan rejects every string without an
		// arrow, which is essentially all of them.
		if ( false === strpos( $text, self::ONWARD_LTR ) ) {
			return $text;
		}
		// Re-checked per string rather than trusted from sync(): belt and braces
		// against a locale switch we did not see, and it makes a direct call to
		// flip() behave correctly too.
		if ( ! is_rtl() ) {
			return $text;
		}
		if ( ! in_array( $domain, self::domains(), true ) ) {
			return $text;
		}
		return str_replace( self::ONWARD_LTR, self::ONWARD_RTL, $text );
	}

	public function flip( $translation, $text, $domain ) {
		return $this->swap( $translation, $domain );
	}

	public function flip_with_context( $translation, $text, $context, $domain ) {
		return $this->swap( $translation, $domain );
	}

	public function flip_plural( $translation, $single, $plural, $number, $domain ) {
		return $this->swap( $translation, $domain );
	}

	public function flip_plural_with_context( $translation, $single, $plural, $number, $context, $domain ) {
		return $this->swap( $translation, $domain );
	}
}
