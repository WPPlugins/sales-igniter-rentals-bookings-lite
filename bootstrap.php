<?php
/**
 * Everything this plugin does. Kept out of the main file
 * (sales-igniter-rentals-bookings-lite.php) so that the guard there can stop it
 * being loaded at all.
 *
 * PHP binds top-level function declarations when a file is *compiled*, before a
 * line of it runs, so a `return` at the top of the main file cannot stop its
 * functions being declared -- a second copy of the plugin would fatal with
 * "Cannot redeclare sibookinglite_activate()". Moving the declarations behind a
 * conditional require is what actually prevents that.
 *
 * @package Sibookinglite
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/*
 * The constants keep their historical SIBOOKING_ names on purpose: this plugin
 * is the base other Sales Igniter plugins build on, and they read these.
 */
define( 'SIBOOKING_URL', plugin_dir_url( __FILE__ ) );
define( 'SIBOOKING_VERSION', '1.0.35' );
/**
 * The add-on contract's version (Sibooking\Api, review ARCH-01). Raised only when a method
 * of Sibooking\Api changes incompatibly or goes away, never for an addition; add-ons refuse
 * to boot outside the range they declare. Keep it equal to Sibooking\Api::VERSION.
 */
define( 'SIBOOKING_API_VERSION', 1 );
define( 'SIBOOKING_TEXTDOMAIN', 'sales-igniter-rentals-bookings-lite' );
define( 'SIBOOKING_PLUGIN_ROOT', plugin_dir_path( __FILE__ ) );
define( 'SIBOOKING_PLUGINNAME', 'sibookinglite' );
// SIBOOKING_PLUGIN_FILE is defined by the main file before this one is required.
define( 'SIBOOKING_LITE', true );

$sibookinglite_libraries = require_once SIBOOKING_PLUGIN_ROOT . 'vendor/autoload.php';
// this plugin's Composer loaders (vendor/, vendor-prefixed/) answer only for its own classes: Composer
// puts them in front of every other loader, so each WooCommerce or WordPress class was looked up here first
require_once SIBOOKING_PLUGIN_ROOT . 'Functions/autoload-guard.php';
\Sibooking\Functions\guard_autoloaders( SIBOOKING_PLUGIN_ROOT );
// the bundled rental-pricing engine (Core only: decision K15), for unified pricing (docs/unified-pricing.md)
require_once SIBOOKING_PLUGIN_ROOT . 'vendor-prefixed/salesigniter/rental-pricing/autoload.php';
// the bundled text library (Rentals > Settings > Text; tools/sync-text-overrides.sh): registers this copy; the newest copy on the site boots
require_once SIBOOKING_PLUGIN_ROOT . 'vendor-prefixed/salesigniter/text-overrides/load.php';
// the bundled rental-mcp package, for the AI connections (Model\Mcp, Includes\AiConnections)
require_once SIBOOKING_PLUGIN_ROOT . 'vendor-prefixed/salesigniter/rental-mcp/autoload.php';

function sibookinglite_activate() {
	require_once plugin_dir_path( __FILE__ ) . 'ActivateDeactivate.php';
	Sibooking\ActivateDeactivate::activate();
}

function sibookinglite_deactivate() {
	require_once plugin_dir_path( __FILE__ ) . 'ActivateDeactivate.php';
	Sibooking\ActivateDeactivate::deactivate();
}

register_activation_hook( SIBOOKING_PLUGIN_FILE, 'sibookinglite_activate' );
register_deactivation_hook( SIBOOKING_PLUGIN_FILE, 'sibookinglite_deactivate' );

/**
 * This plugin ships no custom-fields framework of its own. It needs the free
 * Secure Custom Fields plugin (Advanced Custom Fields or ACF Pro also provide
 * the same API and are accepted when a site already runs one of them).
 *
 * @return string '' | 'Secure Custom Fields' | 'Advanced Custom Fields' | 'Advanced Custom Fields Pro'
 */
function sibooking_custom_fields_provider() {
	if ( ! class_exists( 'ACF' ) ) {
		return '';
	}
	$file = ( new ReflectionClass( 'ACF' ) )->getFileName();
	if ( defined( 'SCF_VERSION' ) || strpos( $file, '/secure-custom-fields/' ) !== false ) {
		return 'Secure Custom Fields';
	}
	if ( defined( 'ACF_PRO' ) && ACF_PRO ) {
		return 'Advanced Custom Fields Pro';
	}
	return 'Advanced Custom Fields';
}

/** Kept for add-ons that ask; this edition never bundles a copy. */
function sibooking_loads_bundled_acf() {
	return false;
}

/**
 * The install / activate link for Secure Custom Fields, for the notice below
 * and for the notice of a plugin built on this one.
 *
 * @return array{url:string,label:string}|null null when the current user may do neither
 */
function sibooking_scf_install_link() {
	$scf = 'secure-custom-fields/secure-custom-fields.php';
	if ( file_exists( WP_PLUGIN_DIR . '/' . $scf ) ) {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return null;
		}
		return [
			'url'   => wp_nonce_url( self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $scf ) ), 'activate-plugin_' . $scf ),
			'label' => __( 'Activate Secure Custom Fields', 'sales-igniter-rentals-bookings-lite' ),
		];
	}
	if ( ! current_user_can( 'install_plugins' ) ) {
		return null;
	}
	return [
		'url'   => wp_nonce_url( self_admin_url( 'update.php?action=install-plugin&plugin=secure-custom-fields' ), 'install-plugin_secure-custom-fields' ),
		'label' => __( 'Install Secure Custom Fields', 'sales-igniter-rentals-bookings-lite' ),
	];
}

/** Shown instead of booting when no custom-fields plugin is loaded. */
function sibooking_missing_custom_fields_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	$link = sibooking_scf_install_link();
	echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Sales Igniter Rentals & Bookings is not running yet.', 'sales-igniter-rentals-bookings-lite' ) . '</strong> '
		. esc_html__( 'It needs the free Secure Custom Fields plugin for its product fields and settings. Install and activate it first; the rentals plugin starts by itself once it is there.', 'sales-igniter-rentals-bookings-lite' ) . '</p>';
	if ( $link ) {
		echo '<p><a class="button button-primary" href="' . esc_url( $link['url'] ) . '">' . esc_html( $link['label'] ) . '</a> '
			. '<a class="button" href="https://wordpress.org/plugins/secure-custom-fields/" target="_blank" rel="noopener">' . esc_html__( 'About Secure Custom Fields', 'sales-igniter-rentals-bookings-lite' ) . '</a></p>';
	}
	echo '</div>';
}

/** Shown when WooCommerce is missing: nothing here works without it. */
function sibooking_missing_woocommerce_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Sales Igniter Rentals & Bookings needs WooCommerce.', 'sales-igniter-rentals-bookings-lite' ) . '</strong> '
		. esc_html__( 'Install and activate WooCommerce, then the rentals plugin starts by itself.', 'sales-igniter-rentals-bookings-lite' ) . '</p></div>';
}

/**
 * The options read on most requests that are not autoloaded, loaded in one query at boot
 * (wp_prime_option_caches(), which also notes the ones that do not exist, so none of them is a
 * query of its own later). Most of them are never saved on a shop that has not used the feature.
 * Names, not the classes' constants: reading a constant would load a class the request may not
 * need (StartupOptionsTest compares them).
 *
 * @return string[]
 */
function sibookinglite_startup_options() {
	return [
		'sibooking_db_version',
		\Sibooking\Model\Reminders\Store::OPTION_DB_VERSION,
		\Sibooking\Includes\FieldGroups::APPLY_DEFAULTS_FLAG,
		\Sibooking\Includes\FieldGroups::JSON_SYNC_FLAG,
		'salesigniter_text_index',   // Text screen's index (TextOverrides\Store::INDEX), every request
		'sibooking_kit_fonts',       // Model\Kits\Fonts::OPTION, storefront
		'sibooking_kit_patterns',    // Model\Kits\Importer::PATTERNS_OPTION, admin and REST
		'sibooking_ai_public_tools', // Model\Mcp\Tools::OPTION, REST
		'sibooking_admin_alerts',    // Model\AdminAlerts::OPTION, admin
	];
}

// as the plugin loads, not at plugins_loaded: the Text screen's index is read at plugins_loaded 1
if ( function_exists( 'wp_prime_option_caches' ) ) {
	wp_prime_option_caches( sibookinglite_startup_options() );
}

add_action( 'plugins_loaded', static function () use ( $sibookinglite_libraries ) {
	// for phpunit to not throw error
	if ( is_bool( $sibookinglite_libraries ) ) {
		return;
	}
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'sibooking_missing_woocommerce_notice' );
		return;
	}
	// every get_field() would fatal without a custom-fields implementation:
	// explain instead of booting
	if ( ! class_exists( 'ACF' ) ) {
		add_action( 'admin_notices', 'sibooking_missing_custom_fields_notice' );
		return;
	}
	// 1.0.29: a REST read that never needs us (the Elementor editor's, Model\Services::skipRequest())
	// does not boot; sibooking_loaded does not fire, so the plugins built on it stay silent too
	if ( \Sibooking\Model\Services::skipRequest() ) {
		/**
		 * Fires instead of sibooking_loaded when the base plugin does not boot on a request that never
		 * needs it: a REST read in a namespace of sibooking_skip_rest_namespaces. A plugin that runs
		 * differently without the base can stand down here, rather than take the request for a site
		 * that does not have it.
		 *
		 * @since 1.0.29
		 */
		do_action( 'sibooking_boot_skipped' );
		return;
	}
	// 1.0.27: the settings in one query (Model\Config::prime()); the start-up flags were loaded
	// as the plugin loaded (sibookinglite_startup_options())
	\Sibooking\Model\Config::prime();
	new \Sibooking\Model\InitLoader( $sibookinglite_libraries );
	// once per site (1.0.15): the old yes/no "Allow rentals to start on the same day as they are
	// returned" becomes the "Booked by" choice "Days: can go out again on the return day"
	\Sibooking\Model\Stay::switchOver();
	// table upgrades: here on an admin page / WP-Cron / WP-CLI, queued to the background
	// run otherwise (Model\Schema, review BOOT-03), which does them before its steps
	\Sibooking\ActivateDeactivate::maybe_upgrade_tables();
	add_action( \Sibooking\Model\Migrations::HOOK, [ \Sibooking\ActivateDeactivate::class, 'maybe_upgrade_tables' ], 5, 0 );
	/**
	 * Fires once the base plugin has booted. Plugins built on it start from here.
	 *
	 * @since 1.0.2
	 */
	do_action( 'sibooking_loaded' );
} );

/**
 * Is this copy the one bundled inside another plugin (in its lib/sibookinglite/
 * folder) rather than an installed plugin of its own?
 *
 * An installed plugin's basename is "folder/file.php"; a bundled copy's is deeper.
 * WordPress never runs a bundled copy's activation hook and WooCommerce cannot
 * resolve it to a plugin, so both of those are the host plugin's job.
 *
 * @param string|null $file a main file to judge instead of this copy's (tests)
 * @return bool
 */
function sibooking_lite_is_bundled( $file = null ) {
	return 1 !== substr_count( plugin_basename( null === $file ? SIBOOKING_PLUGIN_FILE : $file ), '/' );
}

/*
 * HPOS compatibility, declared for the PLUGIN FILE (review finding BOOT-02). It used to
 * pass __FILE__, i.e. this bootstrap.php, which WooCommerce resolves to no plugin: every
 * request logged "Invalid plugin file", and a WordPress.org install was listed as
 * incompatible with High-Performance Order Storage. Only a standalone copy declares; a
 * plugin that bundles this one declares for itself, and its copy is not a plugin WooCommerce knows.
 * Block checkout (cart_checkout_blocks) likewise: the whole cart is re-checked on the hook
 * the Store API runs (CHK-01) and a Store API checkout is booked like a classic one
 * (CHK-02, StoreApiCheckoutTest).
 */
add_action( 'before_woocommerce_init', static function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) && ! sibooking_lite_is_bundled() ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SIBOOKING_PLUGIN_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', SIBOOKING_PLUGIN_FILE, true );
	}
} );

require_once SIBOOKING_PLUGIN_ROOT . 'Functions/general.php';
