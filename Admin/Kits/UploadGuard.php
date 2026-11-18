<?php

namespace Sibooking\Admin\Kits;

use Sibooking\Model\Kits\Package;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A rental theme uploaded in the wrong place. Our rental themes are zips with a kit.json, imported
 * at Rentals → Settings → Advanced → Theme Import / Export; uploaded at Appearance → Themes → Add Theme →
 * Upload Theme instead, WordPress only says "The package could not be installed. No valid themes
 * found." (at Plugins → Add Plugin → Upload Plugin: "No valid plugins were found."). This stops
 * that install with a message that says what the file is and where to import it, with a link to
 * the Import Theme tab.
 *
 * It answers `upgrader_source_selection` at 9, before the theme and plugin upgraders' own package
 * checks (10), and only for a package WordPress would refuse anyway: a kit.json of the kit format
 * at the root or one folder down (read as the importer reads a zip), and no WordPress theme or
 * plugin where WordPress looks for one. A WP_Error there takes the path of WordPress's own
 * "No valid themes found": the upload screen prints it, and the uploaded zip is left to
 * WordPress's scheduled clean-up (`upgrader_scheduled_cleanup`, two hours after the upload;
 * update.php deletes it at once only after an install that returned a result, which a refused one
 * never does). The unpacked copy in wp-content/upgrade is deleted here at once (WordPress empties
 * that folder only at the next install, and deletes a copy it unpacked only when unzipping failed).
 *
 * The upload screens print an upgrader error's messages as HTML (WP_Upgrader_Skin::error() ->
 * show_message()), so there the message has a link and two paragraphs; any other skin (WP-CLI,
 * AJAX, automatic updates) gets one plain-text message with the address written out.
 */
class UploadGuard {

	/** The error code of the refused install. */
	const CODE = 'sibooking_rental_theme_zip';

	/** The upgrader skins that print an error's messages as HTML on an admin screen (subclasses count). */
	const HTML_SKINS = [ 'Theme_Installer_Skin', 'Plugin_Installer_Skin', 'Theme_Upgrader_Skin', 'Plugin_Upgrader_Skin', 'Bulk_Upgrader_Skin' ];

	public function init() {
		add_filter( 'upgrader_source_selection', [ $this, 'source_selection' ], 9, 4 );
	}

	/**
	 * `upgrader_source_selection`: a theme or plugin install of one of our rental themes stops here
	 * with the way to import it; everything else goes on unchanged.
	 *
	 * @param string|\WP_Error  $source        the unpacked package (a filesystem path)
	 * @param string            $remote_source the upgrader's working folder
	 * @param \WP_Upgrader|null $upgrader
	 * @param array             $hook_extra
	 * @return string|\WP_Error
	 */
	public function source_selection( $source, $remote_source = '', $upgrader = null, $hook_extra = [] ) {
		if ( ! is_string( $source ) || '' === $source ) {
			return $source; // an earlier filter's error, or nothing to look at
		}
		$kind = self::kind_of( $upgrader, is_array( $hook_extra ) ? $hook_extra : [] );
		if ( '' === $kind ) {
			return $source;
		}
		$dir = self::local_path( $source );
		if ( ! is_dir( $dir ) || '' === Package::kit_file_in_dir( $dir ) ) {
			return $source;
		}
		// a package WordPress can install (a theme or plugin that carries a kit.json too) is its business
		if ( Package::PLUGIN === $kind ? Package::dir_is_plugin( $dir ) : Package::dir_is_theme( $dir ) ) {
			return $source;
		}
		self::delete_unpacked( $remote_source );
		return self::error( $kind, self::html_skin( $upgrader ) );
	}

	/**
	 * The refusal: what the file is and how to import it, with a link to the Import Theme tab.
	 *
	 * @param string $kind Package::THEME or Package::PLUGIN: what the user tried to install it as
	 * @param bool   $html two HTML messages (an admin screen) or one in plain text
	 * @return \WP_Error
	 */
	public static function error( $kind, $html = true ) {
		$url  = KitsPage::url();
		$what = Package::PLUGIN === $kind
			? __( 'This zip is a rental theme for Rentals & Bookings, not a WordPress plugin, so it cannot be installed here.', 'sales-igniter-rentals-bookings-lite' )
			: __( 'This zip is a rental theme for Rentals & Bookings, not a WordPress theme, so it cannot be installed here.', 'sales-igniter-rentals-bookings-lite' );
		/* translators: 1: opening link tag, 2: closing link tag (the link opens Theme Import / Export) */
		$how  = __( 'To use it, go to %1$sRentals → Settings → Advanced → Theme Import / Export%2$s and upload the same zip on the Import Theme tab.', 'sales-igniter-rentals-bookings-lite' );
		$data = [
			'kind' => $kind,
			'url'  => $url,
		];
		if ( ! $html ) {
			return new \WP_Error( self::CODE, $what . ' ' . sprintf( $how, '', ' (' . $url . ')' ), $data );
		}
		$error = new \WP_Error( self::CODE, '<strong>' . esc_html( $what ) . '</strong>', $data );
		$error->add( self::CODE, sprintf( esc_html( $how ), '<a href="' . esc_url( $url ) . '">', '</a>' ) );
		return $error;
	}

	/** Package::THEME or Package::PLUGIN for a theme or plugin upgrader, '' for any other. */
	private static function kind_of( $upgrader, array $hook_extra ) {
		if ( $upgrader instanceof \Theme_Upgrader ) {
			return Package::THEME;
		}
		if ( $upgrader instanceof \Plugin_Upgrader ) {
			return Package::PLUGIN;
		}
		$type = $hook_extra['type'] ?? '';
		return in_array( $type, [ Package::THEME, Package::PLUGIN ], true ) ? $type : '';
	}

	/** Whether the upgrader's skin prints errors as HTML. */
	private static function html_skin( $upgrader ) {
		$skin = is_object( $upgrader ) && isset( $upgrader->skin ) && is_object( $upgrader->skin ) ? $upgrader->skin : null;
		if ( ! $skin ) {
			return false;
		}
		foreach ( self::HTML_SKINS as $class ) {
			if ( is_a( $skin, $class ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The local path of a folder the upgrader names by its filesystem path (they differ over FTP), as
	 * Theme_Upgrader::check_package() maps it.
	 */
	private static function local_path( $path ) {
		global $wp_filesystem;
		if ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'wp_content_dir' ) ) {
			$content = (string) $wp_filesystem->wp_content_dir();
			if ( '' !== $content ) {
				return str_replace( $content, trailingslashit( WP_CONTENT_DIR ), $path );
			}
		}
		return $path;
	}

	/** Delete the upgrader's working folder of the refused package: only a folder inside wp-content/upgrade. */
	private static function delete_unpacked( $remote_source ) {
		global $wp_filesystem;
		if ( ! is_string( $remote_source ) || '' === $remote_source || ! is_object( $wp_filesystem ) || ! method_exists( $wp_filesystem, 'wp_content_dir' ) ) {
			return;
		}
		$upgrade = trailingslashit( (string) $wp_filesystem->wp_content_dir() ) . 'upgrade/';
		$folder  = trailingslashit( $remote_source );
		$inside  = substr( $folder, strlen( $upgrade ) );
		if ( 0 !== strpos( $folder, $upgrade ) || '' === trim( $inside, '/' ) || false !== strpos( $inside, '..' ) ) {
			return;
		}
		$wp_filesystem->delete( untrailingslashit( $folder ), true );
	}
}
