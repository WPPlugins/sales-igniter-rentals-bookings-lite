<?php
/**
 * Sales Igniter Rentals & Bookings Lite
 *
 * @link              https://rentalbookingsoftware.com
 * @package           Sibooking
 *
 * @wordpress-plugin
 * Plugin Name:       Sales Igniter Rentals & Bookings Lite
 * Plugin URI:        https://rentalbookingsoftware.com/free-woocommerce-rental-booking-plugin/
 * Description:       Rent out products by date or by date and time from your WooCommerce store: availability calendar, quantity-based inventory, daily and hourly pricing, store rules and a bookings admin.
 * Version:           1.0.35
 * Author:            Sales Igniter
 * Author URI:        https://rentalbookingsoftware.com
 * License:           GPL-2.0+
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sales-igniter-rentals-bookings-lite
 * Domain Path:       /Languages
 * Requires at least: 6.6
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce, secure-custom-fields
 * WC requires at least: 8.0
 * WC tested up to:   11.1
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/*
 * Another plugin may ship a copy of this plugin and load it before WordPress
 * gets as far as a standalone copy installed from WordPress.org. Both copies
 * define the same SIBOOKING_* constants and register the same hooks, so
 * whichever loads second has to do nothing at all: bail here rather than
 * redefine the constants (SIBOOKING_PLUGIN_ROOT would then point at the wrong
 * tree, and every asset URL, template and ACF JSON path follows it) and rather
 * than register a second set of hooks.
 */
if ( defined( 'SIBOOKING_LITE' ) ) {
	return;
}

/*
 * A copy installed as a plugin of its own loads nothing while an active plugin bundles its own copy of this
 * plugin with another pricing engine (Functions/standalone-steps-aside.php says why): that plugin then loads its
 * own copy on this request, instead of starting on this one and failing on every page.
 */
$sibooking_lite_steps_aside = require __DIR__ . '/Functions/standalone-steps-aside.php';
if ( $sibooking_lite_steps_aside(
	__DIR__ . '/vendor-prefixed/salesigniter/rental-pricing/REF',
	array_merge(
		(array) get_option( 'active_plugins', [] ),
		is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) : []
	),
	WP_PLUGIN_DIR
) ) {
	unset( $sibooking_lite_steps_aside );
	return;
}
unset( $sibooking_lite_steps_aside );

define( 'SIBOOKING_PLUGIN_FILE', __FILE__ );
/* Updates come from WordPress.org. */
if ( ! defined( 'SIBOOKING_LITE_CHANNEL' ) ) {
	define( 'SIBOOKING_LITE_CHANNEL', 'wporg' );
}

/*
 * The body lives in bootstrap.php so the guard above can stop it loading. PHP
 * declares a file's top-level functions when it compiles the file, before the
 * guard would ever run, so keeping them here would make a second copy of this
 * plugin fatal on "Cannot redeclare sibookinglite_activate()". (The function
 * names keep their historical spelling; only the file and the text domain took
 * the WordPress.org slug.)
 */
require_once __DIR__ . '/bootstrap.php';

