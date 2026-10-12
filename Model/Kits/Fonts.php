<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A kit's self-hosted fonts: copied into WordPress's font folder
 * (wp-content/uploads/fonts/sibooking-kits/<kit>/, the Font Library's home) and
 * served from there. Never from Google (GDPR, LG München I 3 O 17493/20).
 *
 * Installed faces are listed in the option `sibooking_kit_fonts` by kit id, and
 * Runtime prints their @font-face rules. A browser only downloads a face a page
 * actually uses, so printing the rules costs nothing when a kit's fonts are
 * not in use.
 *
 * No init(): InitLoader skips it.
 */
class Fonts {

	const OPTION = 'sibooking_kit_fonts';

	/** [ path, url ] of the kit fonts folder. */
	public static function dir( $kit_id ) {
		if ( function_exists( 'wp_get_font_dir' ) ) {
			$d = wp_get_font_dir();
		} else {
			$up = wp_upload_dir( null, false );
			$d  = [ 'path' => $up['basedir'] . '/fonts', 'url' => $up['baseurl'] . '/fonts' ];
		}
		return [ untrailingslashit( $d['path'] ) . '/sibooking-kits/' . $kit_id, untrailingslashit( $d['url'] ) . '/sibooking-kits/' . $kit_id ];
	}

	/**
	 * Copy a kit's font files (those with a licence entry) and remember their faces.
	 *
	 * @return array<string,string> kit path (fonts/x.woff2) => URL
	 */
	public static function install( Kit $kit, Report $report ) {
		[ $path, $url ] = self::dir( $kit->id() );
		$map   = [];
		$faces = [];
		$seen  = [];
		foreach ( $kit->fonts() as $role => $font ) {
			$family = trim( (string) ( $font['family'] ?? '' ) );
			if ( '' === $family ) {
				continue;
			}
			foreach ( (array) ( $font['faces'] ?? [] ) as $face ) {
				$rel = (string) ( $face['file'] ?? '' );
				if ( isset( $seen[ $rel ] ) ) {
					continue; // heading and body often share a file
				}
				$seen[ $rel ] = true;
				$src = $kit->file( $rel );
				if ( ! $src ) {
					/* translators: %s: a font file */
					$report->add( Report::ERROR, 'font', $family, sprintf( __( '%s is missing from the theme.', 'sales-igniter-rentals-bookings-lite' ), $rel ) );
					continue;
				}
				if ( ! $kit->licence( $rel ) ) {
					$report->add( Report::REFUSED, 'font', $family, __( 'No license entry for this font file.', 'sales-igniter-rentals-bookings-lite' ) );
					continue;
				}
				$name = basename( $rel );
				Files::copy( $src, $path . '/' . $name );
				$map[ $rel ] = $url . '/' . rawurlencode( $name );
				$faces[]     = [
					'family' => $family,
					'weight' => preg_replace( '/[^0-9 ]/', '', (string) ( $face['weight'] ?? '400' ) ),
					'style'  => 'italic' === ( $face['style'] ?? '' ) ? 'italic' : 'normal',
					'file'   => $name,
					'format' => 'woff' === strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ? 'woff' : 'woff2',
				];
			}
		}
		$all = self::all();
		if ( $faces ) {
			$all[ $kit->id() ] = $faces;
			/* translators: %d: number of font files */
			$report->add( Report::CREATED, 'font', implode( ', ', array_unique( wp_list_pluck( $faces, 'family' ) ) ), sprintf( _n( '%d file, served from this site', '%d files, served from this site', count( $faces ), 'sales-igniter-rentals-bookings-lite' ), count( $faces ) ) );
		} else {
			unset( $all[ $kit->id() ] );
		}
		update_option( self::OPTION, $all, true );
		return $map;
	}

	/** Remove a kit's font files and faces. */
	public static function uninstall( $kit_id ) {
		[ $path ] = self::dir( $kit_id );
		Files::delete_dir( $path );
		$all = self::all();
		unset( $all[ $kit_id ] );
		update_option( self::OPTION, $all, true );
	}

	/** @return array<string,array[]> kit id => faces */
	public static function all() {
		$a = get_option( self::OPTION, [] );
		return is_array( $a ) ? $a : [];
	}

	/** Every installed kit family name. */
	public static function installed_families() {
		$out = [];
		foreach ( self::all() as $faces ) {
			foreach ( (array) $faces as $f ) {
				$out[] = (string) $f['family'];
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** The @font-face rules for every installed kit font. */
	public static function css() {
		$css = '';
		foreach ( self::all() as $kit_id => $faces ) {
			[ , $url ] = self::dir( (string) $kit_id );
			foreach ( (array) $faces as $f ) {
				$css .= sprintf(
					"@font-face{font-family:'%s';font-style:%s;font-weight:%s;font-display:swap;src:url('%s') format('%s');}\n",
					str_replace( [ "'", '\\', '<' ], '', (string) $f['family'] ),
					'italic' === $f['style'] ? 'italic' : 'normal',
					preg_replace( '/[^0-9 ]/', '', (string) $f['weight'] ),
					esc_url_raw( $url . '/' . rawurlencode( (string) $f['file'] ) ),
					'woff' === $f['format'] ? 'woff' : 'woff2'
				);
			}
		}
		return $css;
	}
}
