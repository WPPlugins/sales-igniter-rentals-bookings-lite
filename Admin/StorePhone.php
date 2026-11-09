<?php

namespace Sibooking\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce > Settings > General > Store Address: the "Store phone" field.
 *
 * The emails' {shop_phone} tag reads the `woocommerce_store_phone` option
 * (Model\Emails\MergeTags), but WooCommerce has no such setting (11.1 checked), so on
 * most shops nothing filled it and the tag printed nothing. This lists one text field
 * after the postcode, saving to that same option, so every reader of it keeps working
 * as it is.
 *
 * It goes in through WooCommerce's own settings list, so WooCommerce draws it, saves it
 * with the General tab's Save button and sanitises it (wc_clean() for a text field,
 * then sanitize() below). WooCommerce's REST settings API reads the same list on
 * rest_api_init, which is why this service is wired on every request, not only in
 * wp-admin.
 *
 * One field, one owner: when the list already holds a setting with this id (a later
 * WooCommerce, or another plugin), nothing is added. Without a Store Address section
 * nothing is added either, rather than putting the field somewhere unrelated.
 *
 * Empty by default; an empty phone leaves {shop_phone} empty, as before.
 */
class StorePhone {

	const OPTION = 'woocommerce_store_phone';

	public function init() {
		// WooCommerce's hooks: the General tab's settings list and its per-option sanitiser.
		add_filter( 'woocommerce_general_settings', [ __CLASS__, 'add_field' ] );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . self::OPTION, [ __CLASS__, 'sanitize' ] );
	}

	/** The field, in WooCommerce's settings format (the same shape as the address fields above it). */
	public static function field() {
		return [
			'title'    => __( 'Store phone', 'sales-igniter-rentals-bookings-lite' ),
			/* translators: {shop_phone} is a merge tag: keep it exactly as it is. */
			'desc'     => __( 'Shown to customers in rental emails that use {shop_phone}.', 'sales-igniter-rentals-bookings-lite' ),
			'id'       => self::OPTION,
			'default'  => '',
			'type'     => 'text',
			'desc_tip' => true,
		];
	}

	/**
	 * woocommerce_general_settings: the field after the postcode, else at the end of
	 * the Store Address section.
	 *
	 * @param mixed $settings
	 * @return mixed
	 */
	public static function add_field( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}
		$after  = null;
		$before = null;
		foreach ( $settings as $key => $setting ) {
			$id = is_array( $setting ) && isset( $setting['id'] ) ? (string) $setting['id'] : '';
			if ( self::OPTION === $id ) {
				return $settings;
			}
			if ( 'woocommerce_store_postcode' === $id && null === $after ) {
				$after = $key;
			}
			if ( 'store_address' === $id && 'sectionend' === ( $setting['type'] ?? '' ) && null === $before ) {
				$before = $key;
			}
		}
		if ( null === $after && null === $before ) {
			return $settings;
		}
		$out = [];
		foreach ( $settings as $key => $setting ) {
			if ( null === $after && $key === $before ) {
				$out[] = self::field();
			}
			$out[] = $setting;
			if ( $key === $after ) {
				$out[] = self::field();
			}
		}
		return $out;
	}

	/**
	 * woocommerce_admin_settings_sanitize_option_woocommerce_store_phone: one line of
	 * plain text. A value WooCommerce did not receive (null) stays null, so a save that
	 * does not post this field leaves the stored phone alone.
	 *
	 * @param mixed $value
	 * @return string|null
	 */
	public static function sanitize( $value ) {
		if ( null === $value ) {
			return null;
		}
		return trim( sanitize_text_field( is_scalar( $value ) ? (string) $value : '' ) );
	}
}
