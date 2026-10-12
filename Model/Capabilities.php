<?php

namespace Sibooking\Model;

defined( 'ABSPATH' ) || exit;

/**
 * Who may do what in the rentals admin: one map of five keys (ADMIN-01), each backed by
 * a WordPress capability, and the one guard every admin AJAX handler uses (DUP-04).
 *
 * | key       | covers                                                        | default            |
 * |-----------|---------------------------------------------------------------|--------------------|
 * | view      | Inventory Report, Bookings Calendar and their dialogs         | manage_woocommerce |
 * | operate   | the Bookings list, adding / editing / deleting a booking      | manage_woocommerce |
 * | configure | Settings, the calendar styler                                 | manage_woocommerce |
 * | admin     | data removal, developer tools, Setup (industry kits), Upgrade | manage_options     |
 * | overbook  | "Overbook: save anyway", saving a booking the stock lacks     | sibooking_overbook |
 *
 * `sibooking_overbook` is a meta capability: Includes\OverbookAccess maps it from Rentals >
 * Settings > Calendar > "Who can overbook" (MVP-13).
 *
 * A Dokan vendor (`dokan_view_order`) may also `view`: those screens show a vendor only
 * their own orders (VendorScope). The `sibooking_capability` filter changes a key's
 * capability; `sibooking_menu_capability` still changes one screen's.
 *
 * Lite's own handlers check `current_user_can( Capabilities::cap( KEY ) )` as its own
 * statement after the nonce (the WordPress.org reviewers' rule: nonce, then capability,
 * in the handler). guard() is for the add-ons (Api::guard()).
 */
final class Capabilities {

	const VIEW      = 'view';
	const OPERATE   = 'operate';
	const CONFIGURE = 'configure';
	const ADMIN     = 'admin';
	const OVERBOOK  = 'overbook';

	const DEFAULTS = [
		self::VIEW      => 'manage_woocommerce',
		self::OPERATE   => 'manage_woocommerce',
		self::CONFIGURE => 'manage_woocommerce',
		self::ADMIN     => 'manage_options',
		self::OVERBOOK  => 'sibooking_overbook',
	];

	/**
	 * The WordPress capability behind a key. Anything that is not a key is taken as a
	 * capability itself (so a caller can pass `edit_shop_orders` through the same guard).
	 *
	 * @param string $key view | operate | configure | admin | overbook
	 * @return string
	 */
	public static function cap( $key ) {
		$key = (string) $key;
		if ( ! isset( self::DEFAULTS[ $key ] ) ) {
			return $key;
		}
		/**
		 * The WordPress capability behind one of the rentals admin's capability keys.
		 *
		 * @since 1.0.13
		 *
		 * @param string $cap the capability (manage_woocommerce; manage_options for admin; sibooking_overbook, mapped from the "Who can overbook" setting, for overbook)
		 * @param string $key view | operate | configure | admin | overbook
		 */
		$filtered = apply_filters( 'sibooking_capability', self::DEFAULTS[ $key ], $key );
		return is_string( $filtered ) && '' !== $filtered ? $filtered : self::DEFAULTS[ $key ];
	}

	/**
	 * Whether the current user may do what a key covers.
	 *
	 * @param string $key
	 * @return bool
	 */
	public static function can( $key ) {
		if ( current_user_can( self::cap( $key ) ) ) {
			return true;
		}
		// the report and calendar screens scope a vendor to their own orders
		return self::VIEW === $key && current_user_can( 'dokan_view_order' );
	}

	/**
	 * The nonce and capability check of an admin AJAX handler. A bad or expired nonce
	 * ends the request as check_ajax_referer() does ("-1", 403: the scripts renew the
	 * nonce once on that); a user without the capability gets a JSON error, 403.
	 *
	 * @param string $nonceAction
	 * @param string $key        a key (view, operate, configure, admin) or a capability
	 * @param string $nonceField the request field that carries the nonce
	 * @return true
	 */
	public static function guard( $nonceAction, $key, $nonceField = 'nonce' ) {
		check_ajax_referer( $nonceAction, $nonceField );
		if ( ! self::can( $key ) ) {
			wp_send_json_error( [ 'message' => __( 'You are not allowed to do this.', 'sales-igniter-rentals-bookings-lite' ) ], 403 );
		}
		return true;
	}

	/** @return string[] key => the capability it needs now (for Diagnostics and the docs) */
	public static function map() {
		$out = [];
		foreach ( array_keys( self::DEFAULTS ) as $key ) {
			$out[ $key ] = self::cap( $key );
		}
		return $out;
	}
}
