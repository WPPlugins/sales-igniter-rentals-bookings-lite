<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The kits installed on this site and what the importer remembers about each.
 *
 * Packages live in uploads/sibooking-kits/<id>/ (one folder per kit, replaced
 * by a newer upload of the same id). What was imported, and the settings it
 * replaced, is in the option `sibooking_kits` keyed by kit id:
 *
 *   [ 'version' => '1.0.0', 'imported' => time, 'steps' => [...],
 *     'backup' => [ 'presets' => [...], 'astra' => [...], 'global_styles' => [...] ],
 *     'applied' => [ 'presets' => [...], 'astra' => [...], 'global_styles' => [...] ],
 *     'front_page' => [ 'before' => [...], 'page' => id ] ]
 *
 * No init(): InitLoader skips it.
 */
class Library {

	const DIR = 'sibooking-kits';

	const STATE_OPTION = 'sibooking_kits';

	/** Files a kit package may contain; anything else in a zip is skipped. */
	const ALLOWED_EXT = [ 'json', 'html', 'md', 'txt', 'jpg', 'jpeg', 'png', 'webp', 'gif', 'woff2', 'woff' ];

	/** Largest zip the uploader accepts (bytes). */
	const MAX_ZIP = 52428800;

	/**
	 * Extensions a web server would serve as a page (review finding SEC-09). A kit's patterns
	 * are .html, and the packages live in the public uploads folder: an uploaded kit could put
	 * a page of anyone's making on the shop's own domain. They are stored with this suffix
	 * added, which every server sends as plain text, and read back through Kit::file().
	 */
	const PAGE_EXT = [ 'html', 'htm', 'xhtml', 'shtml', 'svg', 'xml' ];

	const STORED_SUFFIX = '.txt';

	/** install_zip()'s error codes for a zip that is a WordPress theme or plugin, not a rental theme. */
	const WP_THEME  = 'sibooking_kit_wp_theme';
	const WP_PLUGIN = 'sibooking_kit_wp_plugin';

	/** The name a kit file is stored under in the uploads folder: patterns/home.html -> patterns/home.html.txt. */
	public static function stored_name( $rel ) {
		$ext = strtolower( pathinfo( (string) $rel, PATHINFO_EXTENSION ) );
		return in_array( $ext, self::PAGE_EXT, true ) ? $rel . self::STORED_SUFFIX : $rel;
	}

	/** The name a stored file has in a kit: patterns/home.html.txt -> patterns/home.html. */
	public static function original_name( $rel ) {
		$rel = (string) $rel;
		if ( substr( $rel, -strlen( self::STORED_SUFFIX ) ) === self::STORED_SUFFIX ) {
			$plain = substr( $rel, 0, -strlen( self::STORED_SUFFIX ) );
			if ( self::stored_name( $plain ) === $rel ) {
				return $plain;
			}
		}
		return $rel;
	}

	/** Whether a folder is inside the public kits folder (uploads/sibooking-kits). */
	public static function is_public( $dir ) {
		$base = realpath( self::base_dir() );
		$real = realpath( $dir );
		return $base && $real && ( $real === $base || strpos( $real, $base . DIRECTORY_SEPARATOR ) === 0 );
	}

	/**
	 * Store every page-like file under a kits folder with its plain-text suffix: what packages
	 * installed before 1.0.13 left as .html (the migration), and a folder about to be adopted.
	 *
	 * @return int files renamed
	 */
	public static function neutralise_pages( $dir = null ) {
		$dir = null === $dir ? self::base_dir() : untrailingslashit( $dir );
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		$renamed = 0;
		$it      = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $item ) {
			if ( $item->isLink() || ! $item->isFile() ) {
				continue;
			}
			$path = $item->getPathname();
			if ( self::stored_name( $path ) !== $path && Files::move( $path, self::stored_name( $path ) ) ) {
				$renamed++;
			}
		}
		return $renamed;
	}

	/** uploads/sibooking-kits, created on first use with an index.php. */
	public static function base_dir() {
		$up  = wp_upload_dir( null, false );
		$dir = trailingslashit( $up['basedir'] ) . self::DIR;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! is_file( $dir . '/index.php' ) ) {
			Files::put( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // no folder listing, like WordPress's own
		}
		return $dir;
	}

	/**
	 * Install a kit from a zip whose single top-level folder (or root) holds kit.json.
	 *
	 * @param string $zip absolute path of the uploaded zip
	 * @return Kit|\WP_Error the installed kit
	 */
	public static function install_zip( $zip ) {
		if ( ! is_file( $zip ) ) {
			return new \WP_Error( 'sibooking_kit_zip', __( 'The theme file could not be read.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		if ( filesize( $zip ) > self::MAX_ZIP ) {
			return new \WP_Error( 'sibooking_kit_zip', __( 'The theme file is larger than 50 MB.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		if ( ! class_exists( '\ZipArchive' ) ) {
			return new \WP_Error( 'sibooking_kit_zip', __( 'This server cannot open zip files (the PHP zip extension is missing).', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$za = new \ZipArchive();
		if ( true !== $za->open( $zip ) ) {
			return new \WP_Error( 'sibooking_kit_zip', __( 'The theme file is not a valid zip.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		// where kit.json is: the root or one folder down
		$root = null;
		for ( $i = 0; $i < $za->numFiles; $i++ ) {
			$name = (string) $za->getNameIndex( $i );
			if ( 'kit.json' === $name ) {
				$root = '';
				break;
			}
			if ( preg_match( '#^([A-Za-z0-9._-]+)/kit\.json$#', $name, $m ) ) {
				$root = $m[1] . '/';
			}
		}
		if ( null === $root ) {
			// a WordPress theme or plugin uploaded here by mistake: say so, and where it goes (Admin\Kits\KitsPage links it)
			$kind = Package::zip_kind( $za );
			$za->close();
			if ( Package::THEME === $kind ) {
				return new \WP_Error( self::WP_THEME, __( 'This zip is a WordPress theme, not a rental theme, so it cannot be imported here. Install it at Appearance → Themes → Add Theme → Upload Theme.', 'sales-igniter-rentals-bookings-lite' ) );
			}
			if ( Package::PLUGIN === $kind ) {
				return new \WP_Error( self::WP_PLUGIN, __( 'This zip is a WordPress plugin, not a rental theme, so it cannot be imported here. Install it at Plugins → Add Plugin → Upload Plugin.', 'sales-igniter-rentals-bookings-lite' ) );
			}
			return new \WP_Error( 'sibooking_kit_zip', __( 'No kit.json was found in the zip.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$tmp = self::base_dir() . '/.tmp-' . wp_generate_password( 10, false );
		wp_mkdir_p( $tmp );
		for ( $i = 0; $i < $za->numFiles; $i++ ) {
			$name = (string) $za->getNameIndex( $i );
			if ( '' !== $root && strpos( $name, $root ) !== 0 ) {
				continue;
			}
			$rel = substr( $name, strlen( $root ) );
			if ( '' === $rel || '/' === substr( $rel, -1 ) ) {
				continue; // a folder entry
			}
			// zip-slip and anything that is not kit material
			if ( ! Schema::is_safe_path( $rel ) || ! in_array( strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) ), self::ALLOWED_EXT, true ) ) {
				continue;
			}
			$data = $za->getFromIndex( $i );
			if ( false === $data ) {
				continue;
			}
			Files::put( $tmp . '/' . self::stored_name( $rel ), $data );
		}
		$za->close();
		$result = self::adopt( $tmp );
		if ( is_wp_error( $result ) ) {
			self::rrmdir( $tmp );
		}
		return $result;
	}

	/**
	 * Install a kit from a folder (WP-CLI, the build scripts and the tests): the
	 * folder is copied, never moved.
	 *
	 * @return Kit|\WP_Error
	 */
	public static function install_dir( $src ) {
		$src = untrailingslashit( $src );
		if ( ! is_file( $src . '/kit.json' ) ) {
			return new \WP_Error( 'sibooking_kit_missing', __( 'No kit.json was found in the theme.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$tmp = self::base_dir() . '/.tmp-' . wp_generate_password( 10, false );
		self::copy_dir( $src, $tmp );
		$result = self::adopt( $tmp );
		if ( is_wp_error( $result ) ) {
			self::rrmdir( $tmp );
		}
		return $result;
	}

	/** Validate an extracted folder and move it to <base>/<id>, replacing an older copy. */
	private static function adopt( $tmp ) {
		$kit = Kit::load( $tmp );
		if ( is_wp_error( $kit ) ) {
			return $kit;
		}
		$dest = self::base_dir() . '/' . $kit->id();
		if ( is_dir( $dest ) ) {
			self::rrmdir( $dest );
		}
		if ( ! Files::move( $tmp, $dest ) ) {
			self::copy_dir( $tmp, $dest );
			self::rrmdir( $tmp );
		}
		return Kit::load( $dest );
	}

	/** @return Kit[] keyed by id, sorted by name */
	public static function all() {
		$out = [];
		foreach ( (array) glob( self::base_dir() . '/*/kit.json' ) as $file ) {
			$kit = Kit::load( dirname( $file ) );
			if ( ! is_wp_error( $kit ) ) {
				$out[ $kit->id() ] = $kit;
			}
		}
		uasort( $out, static function ( $a, $b ) {
			return strcasecmp( $a->name(), $b->name() );
		} );
		return $out;
	}

	/** @return Kit|null */
	public static function get( $id ) {
		if ( ! is_string( $id ) || ! preg_match( Schema::ID_PATTERN, $id ) ) {
			return null;
		}
		$dir = self::base_dir() . '/' . $id;
		if ( ! is_file( $dir . '/kit.json' ) ) {
			return null;
		}
		$kit = Kit::load( $dir );
		return is_wp_error( $kit ) ? null : $kit;
	}

	/** Delete an installed package (not its imported content). */
	public static function delete_package( $id ) {
		if ( ! self::get( $id ) ) {
			return false;
		}
		self::rrmdir( self::base_dir() . '/' . $id );
		return true;
	}

	/* ------------------------------------------------------------ state */

	/** @return array state of one kit ([] if never imported), or all kits when $id is null */
	public static function state( $id = null ) {
		$all = get_option( self::STATE_OPTION, [] );
		$all = is_array( $all ) ? $all : [];
		if ( null === $id ) {
			return $all;
		}
		return isset( $all[ $id ] ) && is_array( $all[ $id ] ) ? $all[ $id ] : [];
	}

	public static function save_state( $id, array $state ) {
		$all        = self::state();
		$all[ $id ] = $state;
		update_option( self::STATE_OPTION, $all, false );
	}

	public static function forget( $id ) {
		$all = self::state();
		unset( $all[ $id ] );
		update_option( self::STATE_OPTION, $all, false );
	}

	/* ------------------------------------------------------------ files */

	public static function copy_dir( $src, $dest ) {
		wp_mkdir_p( $dest );
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $src, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $it as $item ) {
			$target = $dest . '/' . substr( $item->getPathname(), strlen( $src ) + 1 );
			if ( $item->isDir() ) {
				wp_mkdir_p( $target );
			} elseif ( ! $item->isLink() ) {
				// into the public uploads folder: a page-like file never keeps its own extension (SEC-09)
				Files::copy( $item->getPathname(), self::stored_name( $target ) );
			}
		}
	}

	/** Remove a folder under the kits base (refuses anything outside it). */
	public static function rrmdir( $dir ) {
		$base = realpath( self::base_dir() );
		$real = realpath( $dir );
		if ( ! $real || ! $base || strpos( $real, $base . DIRECTORY_SEPARATOR ) !== 0 ) {
			return;
		}
		Files::delete_dir( $real );
	}
}
