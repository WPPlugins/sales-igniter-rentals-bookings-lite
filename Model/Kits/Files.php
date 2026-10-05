<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The file work of the kits (unpacking a kit zip, copying a kit's images and fonts, writing an
 * export), through WordPress's own direct filesystem class.
 *
 * WP_Filesystem_Direct rather than WP_Filesystem(): the files are this plugin's own, under
 * uploads/sibooking-kits/ and uploads/fonts/sibooking-kits/, written by PHP itself during a
 * request an administrator started (or WP-CLI), and WP_Filesystem() may ask for FTP
 * credentials it has no screen to ask on. Nothing here is silenced.
 *
 * No init(): InitLoader skips it.
 */
class Files {

	/** @var \WP_Filesystem_Direct|null */
	private static $fs = null;

	/** @return \WP_Filesystem_Direct */
	public static function fs() {
		if ( null === self::$fs ) {
			if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			}
			self::$fs = new \WP_Filesystem_Direct( null );
		}
		return self::$fs;
	}

	/** File mode: WordPress's own when it is defined, else what the folder allows. */
	private static function mode() {
		return defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
	}

	/** Write a file (its folder is created). */
	public static function put( $path, $contents ) {
		wp_mkdir_p( dirname( $path ) );
		return self::fs()->put_contents( $path, (string) $contents, self::mode() );
	}

	/** Read a file, '' when it cannot be read. */
	public static function get( $path ) {
		$c = self::fs()->get_contents( $path );
		return false === $c ? '' : (string) $c;
	}

	/** Copy a file (the target's folder is created). */
	public static function copy( $from, $to ) {
		wp_mkdir_p( dirname( $to ) );
		return self::fs()->copy( $from, $to, true, self::mode() );
	}

	/** Move a file or folder, replacing what is there. */
	public static function move( $from, $to ) {
		return self::fs()->move( $from, $to, true );
	}

	/** Delete a file. */
	public static function delete( $path ) {
		return is_file( $path ) ? self::fs()->delete( $path, false, 'f' ) : true;
	}

	/** Delete a folder and everything in it. */
	public static function delete_dir( $dir ) {
		return is_dir( $dir ) ? self::fs()->delete( $dir, true, 'd' ) : true;
	}
}
