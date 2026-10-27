<?php
/**
 * Entry file of one copy of the Text library. A plugin requires it when its own main file loads
 * (before plugins_loaded). Every copy adds itself to `salesigniter_text_copies`; at plugins_loaded 1
 * the newest one boots and the rest stay idle (README.md, "Picking rule").
 */

namespace Sibooking\Vendor\SalesIgniter\TextOverrides;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( __NAMESPACE__ . '\\Library', false ) ) {
	return;
}

spl_autoload_register(
	static function ( $class ) {
		$prefix = __NAMESPACE__ . '\\';
		if ( strncmp( $class, $prefix, strlen( $prefix ) ) !== 0 ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

Library::register( __FILE__ );
