<?php

namespace Sibooking\Model;

use Sibooking\Model\Kits\RentalFields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A product's rental switch and rates, set from outside its edit form (the Products list's bulk
 * action and Quick Edit).
 *
 * What it writes is what the form saves: every setting of the Rentals & Bookings box with its own
 * default, each with ACF's field reference. A setting that was never saved has neither, so
 * Config::field() has no field to read it by, and the product falls out of step with one
 * saved by hand (W-03).
 *
 * No init(): InitLoader skips it.
 */
class ProductRental {

	/** How a product is rented, as the bulk panel offers it. */
	const BY_DATE     = 'date';
	const BY_DATETIME = 'datetime';
	const BY_NIGHT    = 'nights';

	/** The product types that take the rental settings. */
	const TYPES = [ 'simple', 'variable' ];

	/** Whether this product type can be a rental, and the fields to say so exist. */
	public static function canRent( \WC_Product $product ) {
		return function_exists( 'update_field' ) && $product->is_type( self::TYPES );
	}

	/**
	 * Switch a product's rentals on.
	 *
	 * @param \WC_Product $product
	 * @param string|null $by    a BY_ constant; null keeps how it is rented now
	 * @param array       $rates 'daily' and / or 'hourly' (see rates())
	 */
	public static function start( \WC_Product $product, $by = null, array $rates = [] ) {
		$id = (int) $product->get_id();
		self::fillDefaults( $id );
		self::write( $id, 'sibooking_enable_booking', 1 );
		if ( null !== $by ) {
			self::write( $id, 'sibooking_rental_type', self::BY_DATETIME === $by ? 'datetime' : 'date' );
			self::write( $id, 'sibooking_stay_type', self::BY_NIGHT === $by ? 'nights' : 'default' );
		}
		self::rates( $product, $rates );
		self::changed( $id );
	}

	/** Switch a product's rentals off. Its other settings stay, as when the box is unticked. */
	public static function stop( \WC_Product $product ) {
		self::write( (int) $product->get_id(), 'sibooking_enable_booking', 0 );
		self::changed( (int) $product->get_id() );
	}

	/**
	 * Write a product's rates: only the ones given, '' clearing one.
	 *
	 * @param \WC_Product $product
	 * @param array       $rates 'daily' => amount, 'hourly' => amount
	 */
	public static function rates( \WC_Product $product, array $rates ) {
		$fields = [ 'daily' => 'sibooking_daily_price', 'hourly' => 'sibooking_hourly_price' ];
		foreach ( array_intersect_key( $fields, $rates ) as $rate => $name ) {
			$amount = trim( (string) $rates[ $rate ] );
			self::write( (int) $product->get_id(), $name, '' === $amount ? '' : wc_format_decimal( $amount ) );
		}
		self::changed( (int) $product->get_id() );
	}

	/** The product's regular price as a rate: a variable product's lowest, '' when it has none. */
	public static function regularPrice( \WC_Product $product ) {
		return (string) ( $product instanceof \WC_Product_Variable ? $product->get_variation_regular_price( 'min' ) : $product->get_regular_price( 'edit' ) );
	}

	/** Each setting of the box that was never saved, at its default. */
	private static function fillDefaults( $id ) {
		foreach ( RentalFields::fields() as $name => $field ) {
			if ( ! in_array( $name, RentalFields::NEVER, true ) && 'repeater' !== $field['type'] && ! metadata_exists( 'post', $id, $name ) ) {
				update_field( $field['key'], self::defaultOf( $field ), $id );
			}
		}
	}

	/** A field's default as the form would post it (a group: its sub fields by name). */
	private static function defaultOf( array $field ) {
		if ( 'group' !== $field['type'] ) {
			return $field['default_value'] ?? '';
		}
		$out = [];
		foreach ( (array) ( $field['sub_fields'] ?? [] ) as $sub ) {
			$out[ $sub['name'] ] = self::defaultOf( $sub );
		}
		return $out;
	}

	/** What a saved product clears: these writes reach neither save_post nor WooCommerce's own save. */
	private static function changed( $id ) {
		ResponseCache::bumpAll();
		wc_delete_product_transients( $id );
	}

	/** By the field's key, so ACF stores its reference with the value. */
	private static function write( $id, $name, $value ) {
		$fields = RentalFields::fields();
		update_field( isset( $fields[ $name ] ) ? $fields[ $name ]['key'] : $name, $value, $id );
	}
}
