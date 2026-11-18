<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What a zip or an unpacked folder is: one of our rental themes (a kit.json whose format is
 * `sibooking-kit`), a WordPress theme (style.css with a Theme Name header) or a WordPress plugin
 * (a PHP file with a Plugin Name header).
 *
 * Each one is found where its own installer looks: the kit.json at the root or one folder down,
 * as Library::install_zip() reads a zip; style.css at the root of the package, as
 * Theme_Upgrader::check_package() does; a .php file with the header at the root, as
 * Plugin_Upgrader::check_package() does. A zip may hold its package in one folder (WordPress
 * takes the contents of a single top folder), so a zip is read at its root and one folder down.
 *
 * Admin\Kits\UploadGuard stops a rental theme uploaded at Appearance → Themes or Plugins with it;
 * Library::install_zip() explains a WordPress theme or plugin uploaded at Theme Import / Export.
 *
 * No init(): InitLoader skips it.
 */
class Package {

	const KIT    = 'kit';
	const THEME  = 'theme';
	const PLUGIN = 'plugin';

	/** The bytes of a file read for its header, as get_file_data() reads them. */
	const HEADER_BYTES = 8192;

	/** A folder one level down that may hold the package (the importer's own pattern). */
	const FOLDER_PATTERN = '#^[A-Za-z0-9._-]+$#';

	/** Whether a kit.json's text is the kit format's. */
	public static function is_kit_json( $json ) {
		$data = json_decode( (string) $json, true );
		return is_array( $data ) && Schema::FORMAT === ( $data['format'] ?? '' );
	}

	/**
	 * The kit.json of a rental theme in an unpacked folder: at its root or one folder down.
	 *
	 * @param string $dir local folder
	 * @return string the file's path, '' when there is none
	 */
	public static function kit_file_in_dir( $dir ) {
		$dir = untrailingslashit( (string) $dir );
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return '';
		}
		$candidates = [ $dir . '/kit.json' ];
		foreach ( self::subfolders( $dir ) as $sub ) {
			$candidates[] = $sub . '/kit.json';
		}
		foreach ( $candidates as $file ) {
			if ( is_file( $file ) && ! is_link( $file ) && self::is_kit_json( Files::get( $file ) ) ) {
				return $file;
			}
		}
		return '';
	}

	/** Whether an unpacked folder is a WordPress theme where Theme_Upgrader looks: style.css at its root, with a Theme Name. */
	public static function dir_is_theme( $dir ) {
		$css = trailingslashit( (string) $dir ) . 'style.css';
		if ( ! is_file( $css ) ) {
			return false;
		}
		$h = get_file_data( $css, [ 'name' => 'Theme Name' ] );
		return '' !== trim( (string) ( $h['name'] ?? '' ) );
	}

	/** Whether an unpacked folder is a WordPress plugin where Plugin_Upgrader looks: a .php file at its root with a Plugin Name. */
	public static function dir_is_plugin( $dir ) {
		foreach ( (array) glob( trailingslashit( (string) $dir ) . '*.php' ) as $file ) {
			if ( ! is_file( $file ) ) {
				continue;
			}
			$h = get_file_data( $file, [ 'name' => 'Plugin Name' ] );
			if ( '' !== trim( (string) ( $h['name'] ?? '' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What an opened zip holds, read at its root and one folder down: self::KIT (a kit.json of the
	 * kit format), self::THEME (style.css with a Theme Name), self::PLUGIN (a .php file with a
	 * Plugin Name) or '' (none of them). A rental theme wins over the others.
	 */
	public static function zip_kind( \ZipArchive $za ) {
		$theme  = false;
		$plugin = false;
		for ( $i = 0; $i < $za->numFiles; $i++ ) {
			$name  = (string) $za->getNameIndex( $i );
			$parts = explode( '/', $name );
			if ( count( $parts ) > 2 || ( 2 === count( $parts ) && ! preg_match( self::FOLDER_PATTERN, $parts[0] ) ) ) {
				continue;
			}
			$base = end( $parts );
			if ( 'kit.json' === $base ) {
				if ( self::is_kit_json( $za->getFromIndex( $i ) ) ) {
					return self::KIT;
				}
			} elseif ( ! $theme && 'style.css' === $base ) {
				$theme = self::header_in( $za->getFromIndex( $i, self::HEADER_BYTES ), 'Theme Name' );
			} elseif ( ! $plugin && 'php' === strtolower( pathinfo( $base, PATHINFO_EXTENSION ) ) ) {
				$plugin = self::header_in( $za->getFromIndex( $i, self::HEADER_BYTES ), 'Plugin Name' );
			}
		}
		if ( $theme ) {
			return self::THEME;
		}
		return $plugin ? self::PLUGIN : '';
	}

	/** Whether a file's opening text has a WordPress file header with a value (get_file_data()'s own rule, for a file inside a zip). */
	public static function header_in( $text, $name ) {
		if ( ! is_string( $text ) || '' === $text ) {
			return false;
		}
		$text = str_replace( "\r", "\n", substr( $text, 0, self::HEADER_BYTES ) );
		if ( ! preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $name, '/' ) . ':(.*)$/mi', $text, $m ) ) {
			return false;
		}
		// get_file_data()'s own clean-up: what follows a closing comment or PHP tag is not the value
		return '' !== trim( (string) preg_replace( '/\s*(?:\*\/|\?>).*/', '', $m[1] ) );
	}

	/** @return string[] the folders right under $dir whose names the importer accepts */
	private static function subfolders( $dir ) {
		$out = [];
		foreach ( (array) scandir( $dir ) as $name ) {
			$name = (string) $name;
			if ( '.' === $name || '..' === $name || ! preg_match( self::FOLDER_PATTERN, $name ) ) {
				continue;
			}
			$path = $dir . '/' . $name;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$out[] = $path;
			}
		}
		return $out;
	}
}
