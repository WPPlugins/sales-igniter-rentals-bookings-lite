<?php
/**
 * Whether this copy, installed as a plugin of its own, loads nothing on this request because an active plugin
 * bundles its own copy of this plugin with another pricing engine.
 *
 * A plugin that bundles this one (in its lib/sibookinglite/ folder) may load modules of the pricing engine on top
 * of the engine its bundled copy carries, which only fit the same engine commit
 * (vendor-prefixed/salesigniter/rental-pricing/REF). A copy installed from WordPress.org loads before such a
 * plugin (its folder sorts first), so the plugin then runs on this copy instead of on its own. With another
 * engine commit that stopped every request on `init`, the login page included, before the plugin could switch
 * this copy off on an admin page. So when an active plugin carries its own copy with another engine commit,
 * this copy steps aside: the plugin loads its own copy on the same request. With the same engine commit, or
 * without such a plugin, nothing changes.
 *
 * The file declares no named function (the main file requires it before bootstrap.php, and a second copy of a
 * declaration would be fatal): it returns the check as a closure. No WordPress function either, so the pure
 * suite tests it as it is.
 *
 * @package Sibookinglite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @param string   $own_ref    this copy's engine REF file
 * @param string[] $active     the active plugins as WordPress lists them ('folder/file.php'), network-wide ones too
 * @param string   $plugin_dir the plugins folder (WP_PLUGIN_DIR)
 * @return bool true when this copy must load nothing on this request
 */
return static function ( $own_ref, array $active, $plugin_dir ) {
	$read = static function ( $file ) {
		return is_file( $file ) && is_readable( $file ) ? trim( (string) file_get_contents( $file ) ) : '';
	};
	$mine = $read( (string) $own_ref );
	if ( '' === $mine ) {
		return false;
	}
	$plugin_dir = rtrim( str_replace( '\\', '/', (string) $plugin_dir ), '/' );
	foreach ( $active as $basename ) {
		$basename = str_replace( '\\', '/', (string) $basename );
		if ( false === strpos( $basename, '/' ) ) {
			continue; // a single-file plugin bundles nothing
		}
		$bundle = $plugin_dir . '/' . dirname( $basename ) . '/lib/sibookinglite/';
		// a plugin loads its copy only when the copy's main file is there: without it, this copy is the only one
		if ( ! is_file( $bundle . 'sales-igniter-rentals-bookings-lite.php' ) ) {
			continue;
		}
		$theirs = $read( $bundle . 'vendor-prefixed/salesigniter/rental-pricing/REF' );
		if ( '' !== $theirs && $theirs !== $mine ) {
			return true;
		}
	}
	return false;
};
