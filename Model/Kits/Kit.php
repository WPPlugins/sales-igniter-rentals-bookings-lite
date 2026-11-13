<?php

namespace Sibooking\Model\Kits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One industry kit on disk: its folder and its decoded kit.json.
 *
 * Every file the kit names is resolved through file(), which refuses anything
 * outside the kit folder, so a kit cannot make the importer read other files.
 *
 * No init(): InitLoader skips it.
 */
class Kit {

	/** @var string absolute folder, no trailing slash */
	public $dir;

	/** @var array decoded kit.json */
	public $data;

	private function __construct( $dir, array $data ) {
		$this->dir  = untrailingslashit( $dir );
		$this->data = $data;
	}

	/**
	 * Load and validate a kit folder.
	 *
	 * @param string $dir folder holding kit.json
	 * @return Kit|\WP_Error
	 */
	public static function load( $dir ) {
		$file = trailingslashit( $dir ) . 'kit.json';
		if ( ! is_file( $file ) ) {
			return new \WP_Error( 'sibooking_kit_missing', __( 'No kit.json was found in the theme.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file
		if ( ! is_array( $data ) ) {
			return new \WP_Error( 'sibooking_kit_json', __( 'kit.json is not valid JSON.', 'sales-igniter-rentals-bookings-lite' ) );
		}
		$errors = Schema::errors( $data, untrailingslashit( $dir ) );
		if ( $errors ) {
			return new \WP_Error( 'sibooking_kit_invalid', implode( ' ', $errors ), [ 'errors' => $errors ] );
		}
		return new self( $dir, $data );
	}

	public function id() {
		return (string) $this->data['id'];
	}

	public function version() {
		return (string) $this->data['version'];
	}

	public function name() {
		return (string) $this->data['name'];
	}

	/** The neutral shop name the kit's patterns use ("Your Boat Rentals"). */
	public function shop_name() {
		$n = trim( (string) ( $this->data['shop_name'] ?? '' ) );
		return '' !== $n ? $n : $this->name();
	}

	public function description() {
		return (string) ( $this->data['description'] ?? '' );
	}

	public function industry() {
		return (string) ( $this->data['industry'] ?? '' );
	}

	/** @return array<string,string> role => #rrggbb */
	public function palette() {
		return array_filter( (array) ( $this->data['palette'] ?? [] ), 'is_string' );
	}

	/** @return array{heading?:array,body?:array} */
	public function fonts() {
		return (array) ( $this->data['fonts'] ?? [] );
	}

	/** @return array<string,int> control, card, button */
	public function radius() {
		return array_map( 'intval', (array) ( $this->data['radius'] ?? [] ) );
	}

	/** @return array<string,array> preset sets by name (calendar, …) */
	public function presets() {
		return (array) ( $this->data['presets'] ?? [] );
	}

	/** @return array[] */
	public function categories() {
		return array_values( array_filter( (array) ( $this->data['categories'] ?? [] ), 'is_array' ) );
	}

	/** @return array[] the product tags the kit defines: { slug, name, description? } */
	public function tags() {
		return array_values( array_filter( (array) ( $this->data['tags'] ?? [] ), static function ( $t ) {
			return is_array( $t ) && Schema::is_tag_slug( $t['slug'] ?? null ) && is_string( $t['name'] ?? null );
		} ) );
	}

	/** @return array[] */
	public function products() {
		return array_values( array_filter( (array) ( $this->data['products'] ?? [] ), 'is_array' ) );
	}

	/** @return array[] */
	public function patterns() {
		return array_values( array_filter( (array) ( $this->data['patterns'] ?? [] ), 'is_array' ) );
	}

	/** The key of the homepage pattern, '' when the kit has none. */
	public function homepage_key() {
		$key = (string) ( $this->data['homepage'] ?? '' );
		if ( '' !== $key ) {
			return $key;
		}
		foreach ( $this->patterns() as $p ) {
			if ( 'homepage' === ( $p['type'] ?? '' ) ) {
				return (string) $p['key'];
			}
		}
		return '';
	}

	/** @return array|null the pattern entry for a key */
	public function pattern( $key ) {
		foreach ( $this->patterns() as $p ) {
			if ( ( $p['key'] ?? '' ) === $key ) {
				return $p;
			}
		}
		return null;
	}

	public function astra_file() {
		return (string) ( $this->data['theme']['astra'] ?? '' );
	}

	public function block_style_file() {
		return (string) ( $this->data['theme']['block_style'] ?? '' );
	}

	/**
	 * The absolute path of a file in the kit, or null when the path is unsafe or missing.
	 *
	 * @param string $rel e.g. images/boat.jpg
	 */
	public function file( $rel ) {
		if ( ! Schema::is_safe_path( $rel ) ) {
			return null;
		}
		$path = $this->dir . '/' . $rel;
		// a page-like file is stored with a plain-text suffix (Library::stored_name(), SEC-09)
		$stored = $this->dir . '/' . Library::stored_name( $rel );
		if ( $stored !== $path && ! is_file( $path ) ) {
			$path = $stored;
		}
		$real = realpath( $path );
		$base = realpath( $this->dir );
		if ( ! $real || ! $base || strpos( $real, $base . DIRECTORY_SEPARATOR ) !== 0 || ! is_file( $real ) ) {
			return null;
		}
		return $real;
	}

	/** A text file of the kit, or null. */
	public function read( $rel ) {
		$f = $this->file( $rel );
		return $f ? (string) file_get_contents( $f ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file
	}

	/** A JSON file of the kit, decoded, or null. */
	public function json( $rel ) {
		$raw = $this->read( $rel );
		if ( null === $raw ) {
			return null;
		}
		$d = json_decode( $raw, true );
		return is_array( $d ) ? $d : null;
	}

	/** The licence entry for a file of the kit, or null (see Schema::licence()). */
	public function licence( $rel ) {
		return Schema::licence( $this->data, $rel );
	}

	/** Requirements this site does not meet. */
	public function requirement_errors() {
		return Schema::requirement_errors( $this->data );
	}
}
