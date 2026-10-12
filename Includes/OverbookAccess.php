<?php

namespace Sibooking\Includes;

use Sibooking\Model\Capabilities;
use Sibooking\Model\Config;

defined( 'ABSPATH' ) || exit;

/**
 * Who may overbook (MVP-13): Rentals > Settings > Calendar > "Who can overbook".
 *
 * Staff save a booking the stock cannot cover with one "Overbook: save anyway" confirm (MVP-03)
 * in the order's rental editor, the kit editor, the Update button, Add item's proposed dates,
 * Swap item (also "Mark <item> returned now and swap") and Rentals > Bookings. That confirm now
 * needs the capability `sibooking_overbook` (Capabilities::OVERBOOK), a meta capability this class
 * maps from the setting:
 *
 * | setting                                     | the capability it needs              |
 * |---------------------------------------------|--------------------------------------|
 * | Administrators only                         | the `admin` key (manage_options)     |
 * | Administrators and Shop Managers (default)  | edit_shop_orders (as before 1.0.16)  |
 * | Nobody                                      | nobody (do_not_allow)                |
 *
 * A role given `sibooking_overbook` itself (a role editor) keeps it under the first two. Code
 * changes the mapping with `sibooking_overbook_caps`, or the capability with
 * `sibooking_capability` (key `overbook`).
 *
 * Without it, staff keep everything else: booking, date changes and swaps the stock covers, the
 * red days and slots, and the rental rules' warning (a closed day, a length) with its own confirm.
 * A shortfall of stock shows the same banner with denied() and no confirm, and the server
 * refuses a posted override with refuse(): nothing is written.
 */
class OverbookAccess {

	/** The setting (an ACF option): admins | managers | nobody. */
	const OPTION = 'sibooking_who_can_overbook';

	const ADMINS   = 'admins';
	const MANAGERS = 'managers';
	const NOBODY   = 'nobody';

	/** The meta capability (Capabilities::DEFAULTS[ Capabilities::OVERBOOK ]). */
	const CAP = 'sibooking_overbook';

	public function init() {
		add_filter( 'map_meta_cap', [ $this, 'map' ], 10, 4 );
	}

	/** @return string admins | managers | nobody (the stored setting; managers when unset) */
	public static function who() {
		$who = (string) Config::option( self::OPTION );
		return in_array( $who, [ self::ADMINS, self::MANAGERS, self::NOBODY ], true ) ? $who : self::MANAGERS;
	}

	/**
	 * map_meta_cap: `sibooking_overbook` as the setting says.
	 *
	 * @param string[] $caps
	 * @param string   $cap
	 * @param int      $userId
	 * @param array    $args
	 * @return string[]
	 */
	public function map( $caps, $cap, $userId, $args = [] ) {
		if ( self::CAP !== $cap ) {
			return $caps;
		}
		$who = self::who();
		if ( self::NOBODY === $who ) {
			$caps = [ 'do_not_allow' ];
		} else {
			$user = $userId ? get_userdata( (int) $userId ) : false;
			if ( $user && ! empty( $user->allcaps[ self::CAP ] ) ) {
				// a role (or user) given the capability itself
				$caps = [ 'exist' ];
			} else {
				// Administrators only: the rentals admin's own `admin` key (manage_options unless filtered)
				$caps = [ self::ADMINS === $who ? Capabilities::cap( Capabilities::ADMIN ) : 'edit_shop_orders' ];
			}
		}
		/**
		 * The capabilities a user needs to overbook: to save a booking the stock cannot cover with
		 * "Overbook: save anyway" (the order's rental editor, kits, the Update button, Swap item,
		 * Rentals > Bookings). Set by Rentals > Settings > Calendar > "Who can overbook":
		 * manage_options (Administrators only), edit_shop_orders (Administrators and Shop
		 * Managers, the default) or do_not_allow (Nobody). Answer with other capabilities for a
		 * custom role, or [ 'exist' ] for a user who always may.
		 *
		 * @since 1.0.16
		 *
		 * @param string[] $caps   the primitive capabilities map_meta_cap answers with
		 * @param string   $who    the setting: admins | managers | nobody
		 * @param int      $userId the user asked about
		 */
		$filtered = apply_filters( 'sibooking_overbook_caps', $caps, $who, (int) $userId );
		return is_array( $filtered ) && $filtered ? array_values( array_map( 'strval', $filtered ) ) : $caps;
	}

	/**
	 * Whether a user may overbook.
	 *
	 * @param int|null $userId the current user when null
	 * @return bool
	 */
	public static function allowed( $userId = null ) {
		$cap = Capabilities::cap( Capabilities::OVERBOOK );
		return null === $userId ? current_user_can( $cap ) : user_can( (int) $userId, $cap );
	}

	/** @return string the line shown in place of the confirm to someone who may not overbook */
	public static function denied() {
		return self::NOBODY === self::who()
			? __( 'Overbooking is turned off in Rentals > Settings. Choose other dates or another item.', 'sales-igniter-rentals-bookings-lite' )
			: __( 'Only an administrator can overbook. Choose other dates or another item.', 'sales-igniter-rentals-bookings-lite' );
	}

	/**
	 * The refusal of a posted override from someone who may not overbook: nothing is written.
	 * Its data is the check that found the shortfall, with `errors` ending in denied().
	 *
	 * @param array $check the check that found the shortfall
	 * @return \WP_Error
	 */
	public static function refuse( array $check = [] ) {
		$denied   = self::denied();
		$errors   = array_values( array_filter( array_map( 'strval', (array) ( $check['errors'] ?? [] ) ) ) );
		$errors[] = $denied;
		return new \WP_Error( 'sibooking_overbook_denied', $denied, [ 'errors' => $errors, 'denied' => $denied, 'override' => false, 'status' => 403 ] + $check );
	}
}
