<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The `wp sibooking-kit …` command (registered by Cli): install, validate, import, remove and export industry
 * kits from the command line (build scripts, the tests, support).
 *
 *   wp sibooking-kit list
 *   wp sibooking-kit validate <zip|folder>
 *   wp sibooking-kit install <zip|folder>
 *   wp sibooking-kit import <id|zip|folder> [--steps=presets,content,patterns,homepage,astra,styles,styles_apply,theme_style] [--front-page] [--shop-name=<name>]
 *   wp sibooking-kit remove <id>
 *   wp sibooking-kit export --id=<id> [--name=<name>] [--version=<x.y.z>] [--categories=<slugs>] [--products=<ids>]
 *                          [--presets] [--theme] [--images --licence=<note>] [--homepage-page=<id>] [--out=<folder>] [--zip]
 */
class CliCommand {

	/**
	 * List installed kits.
	 *
	 * @subcommand list
	 */
	public function list_( $args, $assoc ) {
		$rows = [];
		foreach ( Library::all() as $kit ) {
			$state  = Library::state( $kit->id() );
			$rows[] = [
				'id'       => $kit->id(),
				'name'     => $kit->name(),
				'version'  => $kit->version(),
				'imported' => (string) ( $state['version'] ?? '' ),
				'products' => count( $kit->products() ),
				'patterns' => count( $kit->patterns() ),
			];
		}
		\WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, [ 'id', 'name', 'version', 'imported', 'products', 'patterns' ] );
	}

	/**
	 * Check a kit without installing it.
	 *
	 * ## OPTIONS
	 *
	 * <path>
	 * : A kit zip or folder.
	 */
	public function validate( $args ) {
		$kit = self::load( $args[0], false );
		$missing = [];
		foreach ( array_merge( array_column( $kit->products(), 'image' ), ...array_map( static function ( $p ) {
			return (array) ( $p['gallery'] ?? [] );
		}, $kit->products() ) ) as $img ) {
			if ( $img && ! $kit->licence( $img ) ) {
				$missing[] = $img;
			}
		}
		foreach ( $missing as $m ) {
			\WP_CLI::warning( "$m has no licence entry and would be refused." );
		}
		foreach ( $kit->requirement_errors() as $e ) {
			\WP_CLI::warning( $e );
		}
		\WP_CLI::success( sprintf( '%s %s is a valid kit (%d products, %d patterns).', $kit->name(), $kit->version(), count( $kit->products() ), count( $kit->patterns() ) ) );
	}

	/**
	 * Install a kit package.
	 *
	 * ## OPTIONS
	 *
	 * <path>
	 * : A kit zip or folder.
	 */
	public function install( $args ) {
		$kit = self::load( $args[0], true );
		\WP_CLI::success( sprintf( 'Installed %s %s.', $kit->name(), $kit->version() ) );
	}

	/**
	 * Import a kit.
	 *
	 * ## OPTIONS
	 *
	 * <kit>
	 * : An installed kit id, or a zip / folder to install first.
	 *
	 * [--steps=<steps>]
	 * : Comma-separated steps. Default: every step available on this site except styles_apply.
	 *
	 * [--front-page]
	 * : Make the kit homepage the front page.
	 *
	 * [--shop-name=<name>]
	 * : Shop name for the page sections.
	 */
	public function import( $args, $assoc ) {
		$kit   = Library::get( $args[0] );
		$kit   = $kit ? $kit : self::load( $args[0], true );
		$steps = isset( $assoc['steps'] ) ? array_map( 'trim', explode( ',', $assoc['steps'] ) ) : array_keys( array_filter( Importer::available_steps( $kit ), static function ( $s ) {
			return $s['available'] && $s['default'];
		} ) );
		$report = ( new Importer( $kit, [
			'front_page' => ! empty( $assoc['front-page'] ),
			'shop_name'  => $assoc['shop-name'] ?? '',
		] ) )->run( $steps );
		self::print_report( $report );
		if ( $report->has_errors() ) {
			\WP_CLI::error( 'The import finished with errors.' );
		}
		\WP_CLI::success( sprintf( 'Imported %s %s (%s).', $kit->name(), $kit->version(), implode( ', ', $steps ) ) );
	}

	/**
	 * Remove a kit's unedited content and put its settings back.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Kit id.
	 */
	public function remove( $args ) {
		$report = ( new Remover( sanitize_key( $args[0] ) ) )->run();
		self::print_report( $report );
		\WP_CLI::success( 'Kit content removed where it was unedited.' );
	}

	/**
	 * Export this site's presets, theme styling and products as a kit.
	 *
	 * ## OPTIONS
	 *
	 * --id=<id>
	 * : Kit id.
	 *
	 * [--name=<name>]
	 * [--version=<version>]
	 * [--shop-name=<name>]
	 * [--categories=<slugs>]
	 * [--products=<ids>]
	 * [--presets]
	 * [--theme]
	 * [--images]
	 * [--licence=<note>]
	 * [--homepage-page=<id>]
	 * : A page whose content becomes the homepage pattern.
	 *
	 * [--out=<folder>]
	 * [--zip]
	 */
	public function export( $args, $assoc ) {
		$dir = Exporter::build( [
			'id'            => $assoc['id'],
			'name'          => $assoc['name'] ?? '',
			'version'       => $assoc['version'] ?? '1.0.0',
			'shop_name'     => $assoc['shop-name'] ?? '',
			'categories'    => isset( $assoc['categories'] ) ? array_filter( explode( ',', $assoc['categories'] ) ) : [],
			'products'      => isset( $assoc['products'] ) ? array_map( 'intval', explode( ',', $assoc['products'] ) ) : [],
			'presets'       => ! empty( $assoc['presets'] ),
			'theme'         => ! empty( $assoc['theme'] ),
			'images'        => ! empty( $assoc['images'] ),
			'licence_note'  => $assoc['licence'] ?? '',
			'homepage_page' => isset( $assoc['homepage-page'] ) ? absint( $assoc['homepage-page'] ) : 0,
			'dest'          => $assoc['out'] ?? '',
		] );
		if ( is_wp_error( $dir ) ) {
			\WP_CLI::error( $dir->get_error_message() );
		}
		if ( ! empty( $assoc['zip'] ) ) {
			$zip = Exporter::zip( $dir );
			if ( is_wp_error( $zip ) ) {
				\WP_CLI::error( $zip->get_error_message() );
			}
			\WP_CLI::success( "Kit zip: $zip" );
			return;
		}
		\WP_CLI::success( "Kit folder: $dir" );
	}

	private static function load( $path, $install ) {
		$kit = null;
		if ( is_dir( $path ) ) {
			$kit = $install ? Library::install_dir( $path ) : Kit::load( $path );
		} elseif ( is_file( $path ) ) {
			if ( $install ) {
				$kit = Library::install_zip( $path );
			} else {
				$kit = Library::install_zip( $path ); // validate by unpacking, then leave nothing behind
				if ( ! is_wp_error( $kit ) ) {
					$state = Library::state( $kit->id() );
					if ( ! $state ) {
						Library::delete_package( $kit->id() );
					}
				}
			}
		} else {
			\WP_CLI::error( "No kit at $path" );
		}
		if ( is_wp_error( $kit ) ) {
			\WP_CLI::error( $kit->get_error_message() );
		}
		return $kit;
	}

	private static function print_report( Report $r ) {
		$rows = [];
		foreach ( $r->lines as $l ) {
			$rows[] = [ 'result' => $l['status'], 'type' => $l['type'], 'item' => $l['label'], 'detail' => $l['detail'] ];
		}
		if ( $rows ) {
			\WP_CLI\Utils\format_items( 'table', $rows, [ 'result', 'type', 'item', 'detail' ] );
		}
	}
}
