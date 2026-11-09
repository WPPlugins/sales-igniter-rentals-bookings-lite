<?php

namespace Sibooking\Includes\Emails;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render a reminder in the *customer's* language.
 *
 * WC_Email::setup_locale() calls wc_switch_to_site_locale(), which switches to
 * get_locale() -- the **site's** language. WooCommerce core has no per-customer
 * locale for order emails at all; its only switch_to_locale( $customer_locale )
 * calls are in the stock-notification emails. So a French customer of an English
 * shop gets an English reminder unless we do this ourselves.
 *
 * Used by the Pickup and Reminder emails, and by reminder emails other plugins add. Falls straight back to WooCommerce's own
 * behaviour when no customer locale can be worked out, so a single-language shop
 * sees no change at all.
 */
trait CustomerLocale {

	/** @var bool set when this email switched the locale and therefore owes a restore */
	protected $sibooking_switched_locale = false;

	/**
	 * The locale this email should render in: the customer's, or '' for "whatever
	 * WooCommerce would have done".
	 */
	public function sibooking_customer_locale() {
		$locale = '';

		if ( isset( $this->object ) && $this->object instanceof \WC_Order ) {
			foreach ( [ 'wpml_language', '_order_language', '_locale', 'wpml_lang' ] as $key ) {
				$meta = $this->object->get_meta( $key );
				if ( is_string( $meta ) && '' !== $meta ) {
					$locale = self::sibooking_expand_locale( $meta );
					break;
				}
			}

			if ( '' === $locale ) {
				$locale = self::sibooking_expand_locale( $this->sibooking_booking_locale( $this->object->get_id() ) );
			}

			if ( '' === $locale && $this->object->get_customer_id() ) {
				$user = get_user_locale( $this->object->get_customer_id() );
				if ( is_string( $user ) && '' !== $user ) {
					$locale = $user;
				}
			}
		}

		/**
		 * The locale a reminder email renders in.
		 *
		 * @since 1.0.5
		 *
		 * @param string         $locale '' means "leave it to WooCommerce".
		 * @param \WC_Order|null $order
		 * @param \WC_Email      $email
		 */
		$locale = (string) apply_filters( 'sibooking_reminder_email_locale', $locale, $this->object ?? null, $this );

		return $locale && in_array( $locale, self::sibooking_known_locales(), true ) ? $locale : '';
	}

	public function setup_locale() {
		$locale = $this->sibooking_customer_locale();

		if ( '' !== $locale && $locale !== get_locale() && function_exists( 'switch_to_locale' ) ) {
			if ( switch_to_locale( $locale ) ) {
				$this->sibooking_switched_locale = true;
				if ( function_exists( 'WC' ) && WC() ) {
					WC()->load_plugin_textdomain();
				}
				$this->sibooking_reset_cached_defaults();
				return;
			}
		}

		parent::setup_locale();
		$this->sibooking_reset_cached_defaults();
	}

	/**
	 * Throw away any default subject / heading WooCommerce has cached on this object.
	 *
	 * WC_Settings_API::get_option( $key, $empty_value ) writes the fallback it returned
	 * back into $this->settings, and WC()->mailer() hands out **one** WC_Email instance
	 * for every send in a request. So the first recipient's language is frozen into
	 * $this->settings['subject'] and every later email in the same batch goes out in it
	 * -- which is exactly what a reminder sweep does: many customers, one request.
	 * Re-reading the settings costs one cached get_option() and makes each send
	 * independent. A subject the shop actually saved is unaffected: it is a real stored
	 * value, not a cached default.
	 */
	protected function sibooking_reset_cached_defaults() {
		if ( method_exists( $this, 'init_settings' ) ) {
			$this->init_settings();
		}
	}

	public function restore_locale() {
		if ( $this->sibooking_switched_locale ) {
			$this->sibooking_switched_locale = false;
			restore_previous_locale();
			if ( function_exists( 'WC' ) && WC() ) {
				WC()->load_plugin_textdomain();
			}
			return;
		}

		parent::restore_locale();
	}

	/** The lang this plugin recorded on the order's booking rows at checkout. */
	protected function sibooking_booking_locale( $orderId ) {
		global $wpdb;
		$table = $wpdb->prefix . 'sibooking_bookings';
		// Own table ({prefix}sibooking_bookings), which no WordPress API reads; prepared, and not cached because availability changes with every order.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$lang = \Sibooking\Model\DbRead::checked( 'Emails\CustomerLocale::sibooking_booking_locale', $wpdb->get_var( $wpdb->prepare( "SELECT lang FROM %i WHERE order_id = %d AND lang <> '' LIMIT 1", $table, (int) $orderId ) ) );
		return is_string( $lang ) ? $lang : '';
	}

	/**
	 * WPML and Polylang store two-letter codes ('fr'); WordPress wants 'fr_FR'.
	 * Resolve against what is actually installed rather than guessing a country.
	 */
	protected static function sibooking_expand_locale( $value ) {
		$value = str_replace( '-', '_', trim( (string) $value ) );
		if ( '' === $value ) {
			return '';
		}
		if ( false !== strpos( $value, '_' ) ) {
			return $value;
		}
		foreach ( self::sibooking_known_locales() as $locale ) {
			if ( 0 === strpos( $locale, $value . '_' ) ) {
				return $locale;
			}
		}
		return $value;
	}

	/** Installed locales plus en_US, which never appears in get_available_languages(). */
	protected static function sibooking_known_locales() {
		$available   = function_exists( 'get_available_languages' ) ? get_available_languages() : [];
		$available[] = 'en_US';
		return array_values( array_unique( $available ) );
	}
}
