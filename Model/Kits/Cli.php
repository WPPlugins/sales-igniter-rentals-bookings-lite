<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers `wp sibooking-kit` (CliCommand) on the command line, once every
 * plugin has loaded, unless another plugin has already registered a command of
 * that name.
 */
class Cli {

	public function init() {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			add_action( 'plugins_loaded', [ __CLASS__, 'register' ], 20 );
		}
	}

	/** Add `wp sibooking-kit` unless another plugin has added it. */
	public static function register() {
		$root = \WP_CLI::get_root_command();
		if ( is_object( $root ) && method_exists( $root, 'get_subcommands' ) && array_key_exists( 'sibooking-kit', (array) $root->get_subcommands() ) ) {
			return;
		}
		\WP_CLI::add_command( 'sibooking-kit', CliCommand::class );
	}
}
