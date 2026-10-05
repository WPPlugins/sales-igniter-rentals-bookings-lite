<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What an import or a removal did, line by line, for the screen and WP-CLI.
 *
 * No init(): InitLoader skips it.
 */
class Report {

	const CREATED   = 'created';
	const UPDATED   = 'updated';
	const UNCHANGED = 'unchanged';
	const KEPT      = 'kept';      // edited since the import, left alone
	const SKIPPED   = 'skipped';
	const REFUSED   = 'refused';   // e.g. an image without a licence entry
	const REMOVED   = 'removed';
	const RESTORED  = 'restored';
	const APPLIED   = 'applied';
	const ERROR     = 'error';

	/** @var array[] each [ status, type, label, detail ] */
	public $lines = [];

	public function add( $status, $type, $label, $detail = '' ) {
		$this->lines[] = [
			'status' => (string) $status,
			'type'   => (string) $type,
			// plain text: a category name comes from WordPress encoded ("Cars &amp; vans"), and the screen escapes it
			'label'  => wp_specialchars_decode( (string) $label, ENT_QUOTES ),
			'detail' => wp_specialchars_decode( (string) $detail, ENT_QUOTES ),
		];
		return $this;
	}

	/** @return array<string,int> status => count */
	public function counts() {
		$c = [];
		foreach ( $this->lines as $l ) {
			$c[ $l['status'] ] = ( $c[ $l['status'] ] ?? 0 ) + 1;
		}
		return $c;
	}

	public function count( $status, $type = null ) {
		$n = 0;
		foreach ( $this->lines as $l ) {
			if ( $l['status'] === $status && ( null === $type || $l['type'] === $type ) ) {
				++$n;
			}
		}
		return $n;
	}

	/** @return array[] lines of one status (and type) */
	public function lines( $status = null, $type = null ) {
		return array_values( array_filter( $this->lines, static function ( $l ) use ( $status, $type ) {
			return ( null === $status || $l['status'] === $status ) && ( null === $type || $l['type'] === $type );
		} ) );
	}

	public function has_errors() {
		return $this->count( self::ERROR ) > 0;
	}

	public static function status_label( $status ) {
		$labels = [
			self::CREATED   => __( 'Added', 'sales-igniter-rentals-bookings-lite' ),
			self::UPDATED   => __( 'Updated', 'sales-igniter-rentals-bookings-lite' ),
			self::UNCHANGED => __( 'Unchanged', 'sales-igniter-rentals-bookings-lite' ),
			self::KEPT      => __( 'Kept your edits', 'sales-igniter-rentals-bookings-lite' ),
			self::SKIPPED   => __( 'Skipped', 'sales-igniter-rentals-bookings-lite' ),
			self::REFUSED   => __( 'Refused', 'sales-igniter-rentals-bookings-lite' ),
			self::REMOVED   => __( 'Removed', 'sales-igniter-rentals-bookings-lite' ),
			self::RESTORED  => __( 'Restored', 'sales-igniter-rentals-bookings-lite' ),
			self::APPLIED   => __( 'Applied', 'sales-igniter-rentals-bookings-lite' ),
			self::ERROR     => __( 'Error', 'sales-igniter-rentals-bookings-lite' ),
		];
		return $labels[ $status ] ?? $status;
	}

	/** For storing between the form post and the screen. */
	public function to_array() {
		return $this->lines;
	}

	public static function from_array( $lines ) {
		$r        = new self();
		$r->lines = is_array( $lines ) ? array_values( array_filter( $lines, 'is_array' ) ) : [];
		return $r;
	}
}
