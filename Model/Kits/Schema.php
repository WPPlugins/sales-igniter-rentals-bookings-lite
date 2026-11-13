<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The industry kit format, version 1: what a `kit.json` must hold and the
 * checks the importer runs before it touches anything.
 *
 * A kit is a folder (or a zip with that folder at its top level):
 *
 *   kit.json          id, version, requires, presets, categories, tags, products, patterns, licenses
 *   LICENSES.md       the same licences for people
 *   patterns/*.html   core-block markup with {{kit:…}} tokens
 *   style.json        optional block-theme style variation (theme.json v3 shape)
 *   astra.json        optional Astra (free) palette, fonts and button radius
 *   images/*          product photos and the hero
 *   fonts/*.woff2     self-hosted fonts (never loaded from Google)
 *
 * **Every file under images/ and fonts/ that the kit uses needs an entry in
 * `licenses`.** An image without one is refused at import, whatever else the
 * kit says (a kit may only carry images we are allowed to give away).
 *
 * **Product tags** (since 1.0.26): `tags` lists the kit's tags as
 * `{ slug, name, description? }` and each product's `tags` names slugs. A product
 * may name a tag the list does not define: it is created from its slug (the slug
 * "family-homes" becomes the tag "Family homes"), the way kits exported before the
 * list existed carried their tags. A slug is what WordPress makes one: lowercase
 * letters, digits, - and _ (TAG_PATTERN).
 *
 * **One product in a page** (since 1.0.26): `{{kit:product_id:<key>}}` and
 * `{{kit:product_url:<key>}}` in a pattern name a product of the kit by its key,
 * for its booking form in a shortcode block
 * (`<!-- wp:shortcode -->[product_page id="{{kit:product_id:studio-a}}"]<!-- /wp:shortcode -->`)
 * or a link to it. A key the kit has no product for is an error. A kit that uses
 * either needs `requires.lite` 1.0.26: an older importer leaves the tag names as
 * slugs and the token empty, so it refuses such a kit by that requirement.
 *
 * No init(): InitLoader skips it.
 */
class Schema {

	const FORMAT = 'sibooking-kit';

	/** The kit.json schema this plugin reads. A kit with a higher one is refused. */
	const VERSION = 1;

	const ID_PATTERN = '/^[a-z0-9][a-z0-9-]{1,39}$/';

	const KEY_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

	/** A tag slug as WordPress writes one (sanitize_title(): percent-encoded letters of other scripts included). */
	const TAG_PATTERN = '/^[a-z0-9%_][a-z0-9%_-]{0,199}$/';

	/** A product token in pattern markup; group 1 is the product key ('' when it names none). */
	const PRODUCT_TOKEN = '/\{\{kit:product_(?:id|url)(?::([^}\s]*))?\}\}/';

	/** x.y.z (the patch may carry a -pre suffix). */
	const SEMVER_PATTERN = '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/';

	/** Image files the importer will sideload. */
	const IMAGE_EXT = [ 'jpg', 'jpeg', 'png', 'webp', 'gif' ];

	const FONT_EXT = [ 'woff2', 'woff' ];

	/** The palette roles a kit names; the style variation and the Astra step map them. */
	const PALETTE = [ 'primary', 'primary_ink', 'primary_dark', 'accent', 'ink', 'muted', 'ground', 'surface', 'line', 'dark', 'link' ];

	/**
	 * Every problem with a decoded kit.json, as translated sentences. Empty
	 * means the kit can be imported (requirements are separate: see requirements()).
	 * The checks run section by section, in this order: the kit's own fields, categories,
	 * tags, products, patterns, theme styling, fonts, presets and licences.
	 *
	 * @param array  $data decoded kit.json
	 * @param string $dir  the kit folder, to check that referenced files exist; '' skips that
	 * @return string[]
	 */
	public static function errors( $data, $dir = '' ) {
		if ( ! is_array( $data ) ) {
			return [ __( 'kit.json is not a JSON object.', 'sales-igniter-rentals-bookings-lite' ) ];
		}
		return array_merge(
			self::identity_errors( $data ),
			self::category_errors( $data ),
			self::tag_errors( $data ),
			self::product_errors( $data, $dir ),
			self::pattern_errors( $data, $dir ),
			self::theme_errors( $data, $dir ),
			self::font_errors( $data ),
			self::preset_and_licence_errors( $data )
		);
	}

	/** format, schema, id, version, name, requires, palette. @return string[] */
	private static function identity_errors( array $data ) {
		$e = [];
		if ( ( $data['format'] ?? '' ) !== self::FORMAT ) {
			$e[] = __( 'This is not a rental theme (kit.json "format" must be "sibooking-kit").', 'sales-igniter-rentals-bookings-lite' );
		}
		$schema = $data['schema'] ?? null;
		if ( ! is_int( $schema ) || $schema < 1 ) {
			$e[] = __( 'kit.json has no valid "schema" number.', 'sales-igniter-rentals-bookings-lite' );
		} elseif ( $schema > self::VERSION ) {
			/* translators: 1: the kit's schema version, 2: the newest this plugin reads */
			$e[] = sprintf( __( 'This theme uses format version %1$d; this version of the plugin reads up to %2$d. Update the plugin first.', 'sales-igniter-rentals-bookings-lite' ), $schema, self::VERSION );
		}
		if ( ! is_string( $data['id'] ?? null ) || ! preg_match( self::ID_PATTERN, $data['id'] ) ) {
			$e[] = __( 'The theme "id" must be 2–40 lowercase letters, digits or hyphens.', 'sales-igniter-rentals-bookings-lite' );
		}
		if ( ! is_string( $data['version'] ?? null ) || ! preg_match( self::SEMVER_PATTERN, $data['version'] ) ) {
			$e[] = __( 'The theme "version" must look like 1.0.0.', 'sales-igniter-rentals-bookings-lite' );
		}
		if ( ! is_string( $data['name'] ?? null ) || '' === trim( $data['name'] ) ) {
			$e[] = __( 'The theme has no "name".', 'sales-igniter-rentals-bookings-lite' );
		}
		if ( isset( $data['requires'] ) && ! is_array( $data['requires'] ) ) {
			$e[] = __( '"requires" must be an object of versions.', 'sales-igniter-rentals-bookings-lite' );
		}
		foreach ( (array) ( $data['requires'] ?? [] ) as $what => $ver ) {
			if ( ! is_string( $ver ) || ! preg_match( '/^\d+(\.\d+){0,2}$/', $ver ) ) {
				/* translators: %s: a requirement such as "wordpress" */
				$e[] = sprintf( __( 'The required version for "%s" is not a version number.', 'sales-igniter-rentals-bookings-lite' ), $what );
			}
		}
		foreach ( (array) ( $data['palette'] ?? [] ) as $role => $hex ) {
			if ( ! is_string( $hex ) || ! preg_match( '/^#[0-9a-fA-F]{6}$/', $hex ) ) {
				/* translators: %s: a palette role such as "primary" */
				$e[] = sprintf( __( 'Palette color "%s" must be a #rrggbb value.', 'sales-igniter-rentals-bookings-lite' ), $role );
			}
		}
		return $e;
	}

	/** Every category needs a slug and a name. @return string[] */
	private static function category_errors( array $data ) {
		$e = [];
		$n = 0;
		foreach ( (array) ( $data['categories'] ?? [] ) as $i => $c ) {
			++$n;
			if ( ! is_array( $c ) || ! is_string( $c['slug'] ?? null ) || '' === sanitize_title( $c['slug'] ) || ! is_string( $c['name'] ?? null ) ) {
				/* translators: %d: position in the list */
				$e[] = sprintf( __( 'Category #%d needs a "slug" and a "name".', 'sales-igniter-rentals-bookings-lite' ), self::position( $i, $n ) );
			}
		}
		return $e;
	}

	/** "tags": a list of { slug, name, description? }, each slug once. @return string[] */
	private static function tag_errors( array $data ) {
		if ( ! isset( $data['tags'] ) ) {
			return [];
		}
		if ( ! is_array( $data['tags'] ) ) {
			return [ __( '"tags" must be a list of tags.', 'sales-igniter-rentals-bookings-lite' ) ];
		}
		$e    = [];
		$seen = [];
		$n    = 0;
		foreach ( $data['tags'] as $i => $t ) {
			++$n;
			if ( ! is_array( $t ) || ! self::is_tag_slug( $t['slug'] ?? null ) || ! is_string( $t['name'] ?? null ) || '' === trim( $t['name'] ) || ( isset( $t['description'] ) && ! is_string( $t['description'] ) ) ) {
				/* translators: %d: position in the list */
				$e[] = sprintf( __( 'Tag #%d needs a "slug" (lowercase letters, digits, - or _) and a "name".', 'sales-igniter-rentals-bookings-lite' ), self::position( $i, $n ) );
				continue;
			}
			if ( isset( $seen[ $t['slug'] ] ) ) {
				/* translators: %s: tag slug */
				$e[] = sprintf( __( 'Two tags share the slug "%s".', 'sales-igniter-rentals-bookings-lite' ), $t['slug'] );
			}
			$seen[ $t['slug'] ] = true;
		}
		return $e;
	}

	/** A tag slug as WordPress writes one (TAG_PATTERN). */
	public static function is_tag_slug( $slug ) {
		return is_string( $slug ) && (bool) preg_match( self::TAG_PATTERN, $slug );
	}

	/** Every product: a unique key, then its fields and images (product_errors_for()). @return string[] */
	private static function product_errors( array $data, $dir ) {
		$e    = [];
		$keys = [];
		$n    = 0;
		foreach ( (array) ( $data['products'] ?? [] ) as $i => $p ) {
			++$n;
			$label = is_array( $p ) && is_string( $p['name'] ?? null ) ? $p['name'] : '#' . self::position( $i, $n );
			if ( ! is_array( $p ) || ! is_string( $p['key'] ?? null ) || ! preg_match( self::KEY_PATTERN, $p['key'] ) ) {
				/* translators: %s: product name or position */
				$e[] = sprintf( __( 'Product %s needs a "key" (lowercase letters, digits, - or _).', 'sales-igniter-rentals-bookings-lite' ), $label );
				continue;
			}
			if ( isset( $keys[ $p['key'] ] ) ) {
				/* translators: %s: product key */
				$e[] = sprintf( __( 'Two products share the key "%s".', 'sales-igniter-rentals-bookings-lite' ), $p['key'] );
			}
			$keys[ $p['key'] ] = true;
			$e = array_merge( $e, self::product_errors_for( $p, $dir ) );
		}
		return $e;
	}

	/** One keyed product: its name, rental settings, category slugs and image files. @return string[] */
	private static function product_errors_for( array $p, $dir ) {
		$e = [];
		if ( ! is_string( $p['name'] ?? null ) || '' === trim( $p['name'] ) ) {
			/* translators: %s: product key */
			$e[] = sprintf( __( 'Product "%s" has no name.', 'sales-igniter-rentals-bookings-lite' ), $p['key'] );
		}
		if ( isset( $p['rental'] ) && ! is_array( $p['rental'] ) ) {
			/* translators: %s: product key */
			$e[] = sprintf( __( 'Product "%s": "rental" must be an object of rental settings.', 'sales-igniter-rentals-bookings-lite' ), $p['key'] );
		}
		foreach ( (array) ( $p['categories'] ?? [] ) as $slug ) {
			if ( ! is_string( $slug ) ) {
				/* translators: %s: product key */
				$e[] = sprintf( __( 'Product "%s" lists a category that is not a slug.', 'sales-igniter-rentals-bookings-lite' ), $p['key'] );
			}
		}
		if ( isset( $p['tags'] ) && ! is_array( $p['tags'] ) ) {
			/* translators: %s: product key */
			$e[] = sprintf( __( 'Product "%s": "tags" must be a list of tag slugs.', 'sales-igniter-rentals-bookings-lite' ), $p['key'] );
		}
		foreach ( (array) ( $p['tags'] ?? [] ) as $slug ) {
			if ( ! self::is_tag_slug( $slug ) ) {
				/* translators: %s: product key */
				$e[] = sprintf( __( 'Product "%s" lists a tag that is not a slug (lowercase letters, digits, - or _).', 'sales-igniter-rentals-bookings-lite' ), $p['key'] );
				break;
			}
		}
		foreach ( array_merge( [ $p['image'] ?? '' ], (array) ( $p['gallery'] ?? [] ) ) as $img ) {
			if ( '' === $img || null === $img ) {
				continue;
			}
			if ( ! self::is_safe_path( $img, 'images/', self::IMAGE_EXT ) ) {
				/* translators: 1: product key, 2: a file path */
				$e[] = sprintf( __( 'Product "%1$s": image "%2$s" must be a jpg, png, webp or gif under images/.', 'sales-igniter-rentals-bookings-lite' ), $p['key'], (string) $img );
			} elseif ( $dir && ! is_file( $dir . '/' . $img ) ) {
				/* translators: 1: product key, 2: a file path */
				$e[] = sprintf( __( 'Product "%1$s": image "%2$s" is missing from the theme.', 'sales-igniter-rentals-bookings-lite' ), $p['key'], $img );
			}
		}
		return $e;
	}

	/**
	 * Every pattern: a key and an .html file under patterns/; "homepage" names one of them.
	 * With the folder, every product token in a pattern names a product of the kit.
	 *
	 * @return string[]
	 */
	private static function pattern_errors( array $data, $dir ) {
		$e     = [];
		$pkeys = [];
		$n     = 0;
		$products = [];
		foreach ( (array) ( $data['products'] ?? [] ) as $p ) {
			if ( is_array( $p ) && is_string( $p['key'] ?? null ) ) {
				$products[ $p['key'] ] = true;
			}
		}
		foreach ( (array) ( $data['patterns'] ?? [] ) as $i => $pat ) {
			++$n;
			if ( ! is_array( $pat ) || ! is_string( $pat['key'] ?? null ) || ! preg_match( self::KEY_PATTERN, $pat['key'] ) || ! is_string( $pat['file'] ?? null ) ) {
				/* translators: %d: position in the list */
				$e[] = sprintf( __( 'Pattern #%d needs a "key" and a "file".', 'sales-igniter-rentals-bookings-lite' ), self::position( $i, $n ) );
				continue;
			}
			$pkeys[] = $pat['key'];
			if ( ! self::is_safe_path( $pat['file'], 'patterns/', [ 'html' ] ) ) {
				/* translators: %s: pattern key */
				$e[] = sprintf( __( 'Pattern "%s" must be an .html file under patterns/.', 'sales-igniter-rentals-bookings-lite' ), $pat['key'] );
			} elseif ( $dir && ! is_file( $dir . '/' . $pat['file'] ) && ! is_file( $dir . '/' . Library::stored_name( $pat['file'] ) ) ) {
				// an installed kit keeps its pages as .html.txt (Library::stored_name(), SEC-09)
				/* translators: %s: pattern key */
				$e[] = sprintf( __( 'Pattern "%s" is missing its file.', 'sales-igniter-rentals-bookings-lite' ), $pat['key'] );
			} elseif ( $dir ) {
				$e = array_merge( $e, self::product_token_errors( $pat['key'], self::read_pattern( $dir, $pat['file'] ), $products ) );
			}
		}
		if ( ! empty( $data['homepage'] ) && ! in_array( $data['homepage'], $pkeys, true ) ) {
			$e[] = __( '"homepage" names a pattern the theme does not have.', 'sales-igniter-rentals-bookings-lite' );
		}
		return $e;
	}

	/**
	 * A pattern's product tokens that name no product of the kit.
	 *
	 * @param string              $key      pattern key
	 * @param string              $markup   the pattern's markup
	 * @param array<string,bool>  $products the kit's product keys
	 * @return string[]
	 */
	public static function product_token_errors( $key, $markup, array $products ) {
		$e = [];
		if ( ! preg_match_all( self::PRODUCT_TOKEN, (string) $markup, $m ) ) {
			return $e;
		}
		foreach ( array_unique( $m[1] ) as $product ) {
			if ( ! isset( $products[ $product ] ) ) {
				/* translators: 1: pattern key, 2: product key */
				$e[] = sprintf( __( 'Pattern "%1$s" names the product "%2$s", which is not in the theme.', 'sales-igniter-rentals-bookings-lite' ), $key, $product );
			}
		}
		return $e;
	}

	/** A pattern file's markup ('' when unreadable); an installed kit stores it as .html.txt. */
	private static function read_pattern( $dir, $file ) {
		foreach ( [ $file, Library::stored_name( $file ) ] as $rel ) {
			$path = $dir . '/' . $rel;
			if ( is_file( $path ) ) {
				return (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of the kit being checked
			}
		}
		return '';
	}

	/** theme.astra / theme.block_style: a .json file in the kit. @return string[] */
	private static function theme_errors( array $data, $dir ) {
		$e = [];
		foreach ( [ 'astra' => 'astra.json', 'block_style' => 'style.json' ] as $k => $default ) {
			$f = $data['theme'][ $k ] ?? '';
			if ( '' === $f ) {
				continue;
			}
			if ( ! is_string( $f ) || ! self::is_safe_path( $f, '', [ 'json' ] ) ) {
				/* translators: %s: astra or block_style */
				$e[] = sprintf( __( 'theme.%s must name a .json file in the theme package.', 'sales-igniter-rentals-bookings-lite' ), $k );
			} elseif ( $dir && ! is_file( $dir . '/' . $f ) ) {
				/* translators: %s: a file name */
				$e[] = sprintf( __( '%s is missing from the theme.', 'sales-igniter-rentals-bookings-lite' ), $f );
			}
		}
		return $e;
	}

	/** Heading and body font faces: .woff2 / .woff files under fonts/. @return string[] */
	private static function font_errors( array $data ) {
		$e = [];
		foreach ( [ 'heading', 'body' ] as $role ) {
			foreach ( (array) ( $data['fonts'][ $role ]['faces'] ?? [] ) as $face ) {
				$f = is_array( $face ) ? (string) ( $face['file'] ?? '' ) : '';
				if ( ! self::is_safe_path( $f, 'fonts/', self::FONT_EXT ) ) {
					/* translators: %s: heading or body */
					$e[] = sprintf( __( 'A %s font file must be a .woff2 or .woff under fonts/.', 'sales-igniter-rentals-bookings-lite' ), $role );
				}
			}
		}
		return $e;
	}

	/**
	 * The "#n" an error names: the 1-based index in a JSON list. An entry of a JSON object
	 * (string keys) is named by its place in it; before 2026-10-01 `$i + 1` on such a key
	 * threw a TypeError and the upload died (messy-functions.md, "Bugs found").
	 *
	 * @param int|string $i the entry's key
	 * @param int        $n how many entries have been read, this one included
	 */
	private static function position( $i, $n ) {
		return is_int( $i ) ? $i + 1 : $n;
	}

	/** "presets" and every set in it are objects; "licenses" is an object. @return string[] */
	private static function preset_and_licence_errors( array $data ) {
		$e = [];
		if ( isset( $data['presets'] ) && ! is_array( $data['presets'] ) ) {
			$e[] = __( '"presets" must be an object.', 'sales-igniter-rentals-bookings-lite' );
		}
		foreach ( (array) ( $data['presets'] ?? [] ) as $k => $set ) {
			if ( ! is_array( $set ) ) {
				/* translators: %s: the name of a set of presets, such as calendar */
				$e[] = sprintf( __( 'presets.%s must be an object.', 'sales-igniter-rentals-bookings-lite' ), (string) $k );
			}
		}
		if ( isset( $data['licenses'] ) && ! is_array( $data['licenses'] ) ) {
			$e[] = __( '"licenses" must be an object keyed by file.', 'sales-igniter-rentals-bookings-lite' );
		}
		return $e;
	}

	/**
	 * Requirements the site does not meet (this plugin, WordPress, WooCommerce, PHP).
	 *
	 * `requires.lite` is this plugin's version. A requirement this plugin does not know
	 * is not its to check and is skipped.
	 *
	 * @param array $data decoded kit.json
	 * @return string[]
	 */
	public static function requirement_errors( array $data ) {
		$have = [
			'lite'        => defined( 'SIBOOKING_VERSION' ) ? SIBOOKING_VERSION : '0',
			'wordpress'   => get_bloginfo( 'version' ),
			'woocommerce' => defined( 'WC_VERSION' ) ? WC_VERSION : '0',
			'php'         => PHP_VERSION,
		];
		$labels = [
			'lite'        => __( 'Sales Igniter Rentals & Bookings Lite', 'sales-igniter-rentals-bookings-lite' ),
			'wordpress'   => 'WordPress',
			'woocommerce' => 'WooCommerce',
			'php'         => 'PHP',
		];
		$e = [];
		foreach ( (array) ( $data['requires'] ?? [] ) as $what => $min ) {
			if ( ! isset( $have[ $what ] ) || ! is_string( $min ) ) {
				continue;
			}
			if ( version_compare( self::core_version( $have[ $what ] ), $min, '<' ) ) {
				/* translators: 1: product name, 2: the version the kit needs, 3: the version installed */
				$e[] = sprintf( __( 'This theme needs %1$s %2$s or later (this site has %3$s).', 'sales-igniter-rentals-bookings-lite' ), $labels[ $what ], $min, $have[ $what ] );
			}
		}
		return $e;
	}

	/** "7.1.2-alpha-123" → "7.1.2", so a development build is not "older" than its release. */
	public static function core_version( $v ) {
		return preg_match( '/^\d+(\.\d+)*/', (string) $v, $m ) ? $m[0] : '0';
	}

	/**
	 * -1, 0, 1: how kit version $a compares to $b.
	 */
	public static function compare( $a, $b ) {
		return version_compare( (string) $a, (string) $b );
	}

	/**
	 * A relative path inside the kit: no "..", no absolute path, no scheme,
	 * under $prefix and with one of $ext.
	 */
	public static function is_safe_path( $path, $prefix = '', array $ext = [] ) {
		if ( ! is_string( $path ) || '' === $path || strlen( $path ) > 200 ) {
			return false;
		}
		if ( preg_match( '#(^/|\\\\|\.\./|/\.\.|^\.\.|:|\x00)#', $path ) ) {
			return false;
		}
		if ( ! preg_match( '#^[A-Za-z0-9._/-]+$#', $path ) ) {
			return false;
		}
		if ( $prefix && strpos( $path, $prefix ) !== 0 ) {
			return false;
		}
		if ( $ext && ! in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), $ext, true ) ) {
			return false;
		}
		return true;
	}

	/**
	 * The licence entry for a file, or null when the kit gives none. An entry
	 * needs at least a "license" or a "source" string.
	 *
	 * @param array  $data decoded kit.json
	 * @param string $file e.g. images/boat.jpg
	 * @return array|null
	 */
	public static function licence( array $data, $file ) {
		$entry = $data['licenses'][ $file ] ?? null;
		if ( ! is_array( $entry ) ) {
			return null;
		}
		$lic = trim( (string) ( $entry['license'] ?? '' ) );
		$src = trim( (string) ( $entry['source'] ?? '' ) );
		if ( '' === $lic && '' === $src ) {
			return null;
		}
		return $entry;
	}
}
