<?php
/**
 * Fired when the plugin is deleted (and by `wp plugin uninstall`).
 *
 * Nothing is removed unless the shop switched on "Delete all rental data when the plugin
 * is deleted" under Rentals > Settings > Advanced AND confirmed it by typing the phrase
 * (Model\DataRemoval::isConfirmed()). The scheduled jobs always go. The bookings and
 * settings stay while another plugin carrying its own copy of this one is still installed.
 * Per site on a multisite network.
 *
 * @package Sibookinglite
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/Model/DataRemoval.php';

\Sibooking\Model\DataRemoval::uninstall( 'lite' );
