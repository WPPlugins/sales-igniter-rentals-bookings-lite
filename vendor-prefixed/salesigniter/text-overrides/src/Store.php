<?php

namespace Sibooking\Vendor\SalesIgniter\TextOverrides;

/**
 * The saved wording.
 *
 * - `salesigniter_text_index` (autoloaded, always present once anything was saved):
 *   { format, rev, on: { locale: [domain, ...] } }.
 * - `salesigniter_text_l_<locale>`: { domain: { key: { t: "new" } | { f: ["one", "other"] }, js?: 1 } }.
 *   key = source text, `context\x04text` with a context, and a trailing "\0" for a plural string.
 *   Autoloaded only for the site's own language.
 */
class Store {

	const INDEX  = 'salesigniter_text_index';
	const PREFIX = 'salesigniter_text_l_';

	/** Longest wording accepted for one string. */
	const MAX_LENGTH = 1000;

	/** @var array<string, array> per-request cache of locale maps. */
	private $maps = [];

	/** @return array{format: int, rev: int, on: array<string, string[]>} */
	public function index() {
		$i = get_option( self::INDEX, [] );
		$i = is_array( $i ) ? $i : [];
		return [
			'format' => isset( $i['format'] ) ? (int) $i['format'] : Library::FORMAT,
			'rev'    => isset( $i['rev'] ) ? (int) $i['rev'] : 0,
			'on'     => isset( $i['on'] ) && is_array( $i['on'] ) ? $i['on'] : [],
		];
	}

	/** Whether a language has any changes (no option read beyond the autoloaded index). */
	public function has( $locale ) {
		$i = $this->index();
		return ! empty( $i['on'][ $locale ] );
	}

	/** @return string[] the languages that have changes. */
	public function locales() {
		return array_keys( array_filter( $this->index()['on'] ) );
	}

	/** @return array<string, array<string, array>> domain => key => entry */
	public function map( $locale ) {
		if ( ! isset( $this->maps[ $locale ] ) ) {
			$m                      = $this->has( $locale ) ? get_option( self::option( $locale ), [] ) : [];
			$this->maps[ $locale ] = is_array( $m ) ? $m : [];
		}
		return $this->maps[ $locale ];
	}

	/** Option name of one language. */
	public static function option( $locale ) {
		return self::PREFIX . strtolower( preg_replace( '/[^A-Za-z0-9_]/', '', (string) $locale ) );
	}

	/** The lookup key of a string. */
	public static function key( $text, $context = '', $plural = false ) {
		return ( '' !== (string) $context ? $context . "\x04" : '' ) . $text . ( $plural ? "\0" : '' );
	}

	/**
	 * Sets (or with an empty value removes) one string's wording in some domains.
	 *
	 * @param string          $locale
	 * @param string[]        $domains
	 * @param string          $key     Store::key()
	 * @param string|string[] $value   a string, or the plural forms
	 * @param bool            $js      whether a script uses the string
	 */
	public function set( $locale, array $domains, $key, $value, $js = false ) {
		$map   = $this->map( $locale );
		$empty = is_array( $value ) ? '' === implode( '', array_map( 'strval', $value ) ) : '' === (string) $value;
		foreach ( $domains as $domain ) {
			if ( $empty ) {
				unset( $map[ $domain ][ $key ] );
				if ( empty( $map[ $domain ] ) ) {
					unset( $map[ $domain ] );
				}
				continue;
			}
			$entry = is_array( $value ) ? [ 'f' => array_values( array_map( 'strval', $value ) ) ] : [ 't' => (string) $value ];
			if ( $js ) {
				$entry['js'] = 1;
			}
			$map[ $domain ][ $key ] = $entry;
		}
		$this->maps[ $locale ] = $map;
	}

	/** Replaces a whole language (import "Replace"). */
	public function replace( $locale, array $map ) {
		$this->maps[ $locale ] = $map;
	}

	/** Writes the languages touched in this request and bumps `rev`. */
	public function commit( array $locales ) {
		$index = $this->index();
		$site  = get_option( 'WPLANG' );
		$site  = $site ? $site : 'en_US';
		foreach ( array_unique( $locales ) as $locale ) {
			$map = $this->maps[ $locale ] ?? [];
			if ( ! $map ) {
				delete_option( self::option( $locale ) );
				unset( $index['on'][ $locale ] );
				continue;
			}
			update_option( self::option( $locale ), $map, $locale === $site );
			$index['on'][ $locale ] = array_keys( $map );
		}
		$index['format'] = Library::FORMAT;
		++$index['rev'];
		update_option( self::INDEX, $index, true );
		/**
		 * Fires after the wording was saved.
		 *
		 * @param string[] $locales the languages that changed.
		 */
		do_action( 'salesigniter_text_saved', $locales );
	}

	/** Forgets the per-request cache (tests, locale switches in one request). */
	public function flush() {
		$this->maps = [];
	}

	/** Removes everything (uninstall of the last plugin, with its data-removal opt-in). */
	public function purgeAll() {
		foreach ( array_keys( $this->index()['on'] ) as $locale ) {
			delete_option( self::option( $locale ) );
		}
		delete_option( self::INDEX );
		$this->maps = [];
	}
}
