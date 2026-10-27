<?php

namespace Sibooking\Vendor\SalesIgniter\TextOverrides;

/**
 * REST routes of the screen (namespace salesigniter-text/v1): strings, save, export, import.
 * Every route checks the host's capability; the wp_rest nonce comes with apiFetch.
 */
class Rest {

	const NS = 'salesigniter-text/v1';

	/** @var Store */
	private $store;

	/** @var Runtime */
	private $runtime;

	public function __construct( Store $store, Runtime $runtime ) {
		$this->store   = $store;
		$this->runtime = $runtime;
	}

	public function init() {
		add_action( 'rest_api_init', [ $this, 'routes' ] );
	}

	public function routes() {
		$can = [ $this, 'can' ];
		register_rest_route( self::NS, '/strings', [ 'methods' => 'GET', 'callback' => [ $this, 'strings' ], 'permission_callback' => $can ] );
		register_rest_route( self::NS, '/save', [ 'methods' => 'POST', 'callback' => [ $this, 'save' ], 'permission_callback' => $can ] );
		register_rest_route( self::NS, '/export', [ 'methods' => 'GET', 'callback' => [ $this, 'export' ], 'permission_callback' => $can ] );
		register_rest_route( self::NS, '/import', [ 'methods' => 'POST', 'callback' => [ $this, 'import' ], 'permission_callback' => $can ] );
	}

	public function can() {
		return current_user_can( Screen::capability() );
	}

	/** A locale from the request, defaulting to the site language. */
	private static function locale( $request ) {
		$l = preg_replace( '/[^A-Za-z0-9_@-]/', '', (string) $request->get_param( 'locale' ) );
		if ( '' === $l ) {
			$l = get_locale();
		}
		return $l;
	}

	/** The languages the picker offers: site, WPML / Polylang, installed, and any with saved wording. */
	public static function languages() {
		$codes = [ get_locale() ];
		$wpml  = apply_filters( 'wpml_active_languages', null, [ 'skip_missing' => 0 ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filter
		if ( is_array( $wpml ) ) {
			foreach ( $wpml as $lang ) {
				if ( ! empty( $lang['default_locale'] ) ) {
					$codes[] = $lang['default_locale'];
				}
			}
		}
		if ( function_exists( 'pll_languages_list' ) ) {
			$codes = array_merge( $codes, (array) pll_languages_list( [ 'fields' => 'locale' ] ) );
		}
		$codes = array_merge( $codes, get_available_languages(), ( new Store() )->locales() );
		$codes = array_values( array_unique( array_filter( array_map( 'strval', $codes ) ) ) );
		$names = [];
		if ( is_admin() || defined( 'REST_REQUEST' ) ) {
			require_once ABSPATH . 'wp-admin/includes/translation-install.php';
			$names = wp_get_available_translations();
		}
		$out = [];
		foreach ( $codes as $code ) {
			$out[] = [
				'code'  => $code,
				'label' => 'en_US' === $code ? 'English (United States)' : ( isset( $names[ $code ]['native_name'] ) ? $names[ $code ]['native_name'] : $code ),
			];
		}
		return $out;
	}

	/** Every row with the chosen language's current wording and saved changes. */
	public function strings( $request ) {
		$locale = self::locale( $request );
		$regs   = Catalogue::registrations();
		$rows   = Catalogue::rows( $regs );
		$map    = $this->store->map( $locale );

		$switched = $locale !== determine_locale() && switch_to_locale( $locale );
		$this->runtime->pause();
		$first = $regs ? array_key_first( $regs ) : '';
		$count = $first ? $this->runtime->pluralCount( $first ) : 2;
		$out   = [];
		$saved = [];
		foreach ( $rows as $id => $row ) {
			$domain = $row['domains'][0];
			if ( '' !== $row['plural'] ) {
				$cur = [];
				foreach ( $this->examples( $first, $count ) as $nums ) {
					$cur[] = $this->translatePlural( $row, $domain, $nums[0] );
				}
			} else {
				// the loaded translations, read directly (never __() of a variable): the shipped wording in this language
				$cur = get_translations_for_domain( $domain )->translate( $row['text'], '' !== $row['ctx'] ? $row['ctx'] : null );
			}
			$row['cur'] = $cur;
			$key        = Store::key( $row['text'], $row['ctx'], '' !== $row['plural'] );
			if ( isset( $map[ $domain ][ $key ] ) ) {
				$e            = $map[ $domain ][ $key ];
				$saved[ $id ] = isset( $e['f'] ) ? $e['f'] : (string) ( $e['t'] ?? '' );
			}
			$out[] = $row;
		}
		$examples = $this->examples( $first, $count );
		$this->runtime->resume();
		if ( $switched ) {
			restore_previous_locale();
		}
		$plugins = [];
		foreach ( $regs as $domain => $reg ) {
			$plugins[ $domain ] = (string) ( $reg['name'] ?? $domain );
		}
		return rest_ensure_response(
			[
				'locale'  => $locale,
				'locales' => self::languages(),
				'plural'  => array_map(
					static function ( $nums ) {
						return implode( ', ', $nums );
					},
					$examples
				),
				'areas'   => Catalogue::areas( $regs ),
				'plugins' => $plugins,
				'rows'    => $out,
				'saved'   => (object) $saved,
			]
		);
	}

	private function translatePlural( array $row, $domain, $n ) {
		$t = get_translations_for_domain( $domain );
		return $t->translate_plural( $row['text'], $row['plural'], $n, '' !== $row['ctx'] ? $row['ctx'] : null );
	}

	/**
	 * Example numbers for each plural form of a domain's loaded language (up to three each).
	 *
	 * @return array<int, int[]>
	 */
	private function examplesFor( $domain, $count ) {
		$ex = array_fill( 0, $count, [] );
		for ( $n = 0; $n <= 200; $n++ ) {
			$i = $domain ? $this->runtime->pluralIndex( $domain, $n ) : ( 1 === $n ? 0 : 1 );
			if ( isset( $ex[ $i ] ) && count( $ex[ $i ] ) < 3 && ( 0 !== $n || 1 === $count ) ) {
				$ex[ $i ][] = $n;
			}
		}
		foreach ( $ex as $i => $nums ) {
			if ( ! $nums ) {
				$ex[ $i ] = [ 0 ];
			}
		}
		return $ex;
	}

	/** @var array cache for examples() */
	private $examples = [];

	private function examples( $domain, $count ) {
		$k = $domain . '|' . $count . '|' . determine_locale();
		if ( ! isset( $this->examples[ $k ] ) ) {
			$this->examples[ $k ] = $this->examplesFor( $domain, $count );
		}
		return $this->examples[ $k ];
	}

	/** Saves the changed rows; each row is checked on its own. */
	public function save( $request ) {
		$locale  = self::locale( $request );
		$changes = $request->get_param( 'changes' );
		if ( ! is_array( $changes ) ) {
			return new \WP_Error( 'salesigniter_text_bad', __( 'Nothing to save.', 'sales-igniter-rentals-bookings-lite' ), [ 'status' => 400 ] );
		}
		$rows     = Catalogue::rows();
		$errors   = [];
		$warnings = [];
		$saved    = 0;
		$this->runtime->pause();
		$switched = $locale !== determine_locale() && switch_to_locale( $locale );
		$one      = $rows ? $this->runtime->pluralIndex( reset( $rows )['domains'][0], 1 ) : 0;
		if ( $switched ) {
			restore_previous_locale();
		}
		$this->runtime->resume();
		foreach ( $changes as $id => $value ) {
			$id = (string) $id;
			if ( ! isset( $rows[ $id ] ) ) {
				$errors[ $id ] = [ __( 'This text is no longer in the plugin.', 'sales-igniter-rentals-bookings-lite' ) ];
				continue;
			}
			$row = $rows[ $id ];
			if ( ! empty( $row['owner']['all'] ) ) {
				/* translators: %s: where the setting is, such as "Calendar Styler › Labels". */
				$errors[ $id ] = [ sprintf( __( 'Change this in %s.', 'sales-igniter-rentals-bookings-lite' ), $row['owner']['where'] ) ];
				continue;
			}
			$result = self::checkRow( $row, $value, $one );
			if ( $result['errors'] ) {
				$errors[ $id ] = $result['errors'];
				continue;
			}
			if ( $result['warnings'] ) {
				$warnings[ $id ] = $result['warnings'];
			}
			$this->store->set( $locale, $row['domains'], Store::key( $row['text'], $row['ctx'], '' !== $row['plural'] ), $result['value'], $row['js'] );
			++$saved;
		}
		$purged = [];
		if ( $saved ) {
			$this->store->commit( [ $locale ] );
			$purged = Purge::all();
		}
		return rest_ensure_response(
			[
				'saved'    => $saved,
				'errors'   => (object) $errors,
				'warnings' => (object) $warnings,
				'purged'   => $purged,
			]
		);
	}

	/**
	 * Checks one row's new value (a string, or the plural forms).
	 *
	 * @param int $one the plural form index that the number 1 takes
	 * @return array{errors: string[], warnings: string[], value: string|string[]}
	 */
	public static function checkRow( array $row, $value, $one = 0 ) {
		if ( '' === $row['plural'] ) {
			$value = is_array( $value ) ? (string) reset( $value ) : (string) $value;
			return '' === trim( $value ) ? [ 'errors' => [], 'warnings' => [], 'value' => '' ] : Validator::check( $row['text'], $value );
		}
		$forms    = array_values( array_map( 'strval', is_array( $value ) ? $value : [ $value ] ) );
		$errors   = [];
		$warnings = [];
		if ( '' === trim( implode( '', $forms ) ) ) {
			return [ 'errors' => [], 'warnings' => [], 'value' => '' ];
		}
		foreach ( $forms as $i => $form ) {
			if ( '' === trim( $form ) ) {
				continue;
			}
			$r           = Validator::check( $i === $one ? $row['text'] : $row['plural'], $form, $i === $one );
			$errors      = array_merge( $errors, $r['errors'] );
			$warnings    = array_merge( $warnings, $r['warnings'] );
			$forms[ $i ] = $r['value'];
		}
		return [
			'errors'   => array_values( array_unique( $errors ) ),
			'warnings' => array_values( array_unique( $warnings ) ),
			'value'    => $forms,
		];
	}

	/** The saved wording as a file: one language or all. */
	public function export( $request ) {
		$which   = (string) $request->get_param( 'locale' );
		$locales = 'all' === $which || '' === $which ? $this->store->locales() : [ self::locale( $request ) ];
		$regs    = Catalogue::registrations();
		$plugins = [];
		foreach ( $regs as $domain => $reg ) {
			$plugins[ $domain ] = (string) ( $reg['version'] ?? '' );
		}
		$langs = [];
		foreach ( $locales as $locale ) {
			foreach ( $this->store->map( $locale ) as $domain => $entries ) {
				foreach ( $entries as $key => $e ) {
					$langs[ $locale ][ $domain ][] = self::exportEntry( $key, $e );
				}
			}
		}
		return rest_ensure_response(
			[
				'format'    => 'salesigniter-text',
				'version'   => 1,
				'plugins'   => (object) $plugins,
				'languages' => (object) $langs,
			]
		);
	}

	/** One stored entry in the export shape. */
	public static function exportEntry( $key, array $e ) {
		$plural = "\0" === substr( $key, -1 );
		$key    = rtrim( $key, "\0" );
		$ctx    = '';
		if ( false !== strpos( $key, "\x04" ) ) {
			list( $ctx, $key ) = explode( "\x04", $key, 2 );
		}
		$out = [
			'text'    => $key,
			'context' => $ctx,
			'plural'  => $plural,
		];
		if ( isset( $e['f'] ) ) {
			$out['forms'] = $e['f'];
		} else {
			$out['new'] = (string) ( $e['t'] ?? '' );
		}
		if ( ! empty( $e['js'] ) ) {
			$out['js'] = true;
		}
		return $out;
	}

	/** Preview (apply=false) or apply (mode merge|replace) an exported file. */
	public function import( $request ) {
		$data  = $request->get_param( 'data' );
		$data  = is_string( $data ) ? json_decode( $data, true ) : $data;
		$apply = rest_sanitize_boolean( $request->get_param( 'apply' ) );
		$mode  = 'replace' === $request->get_param( 'mode' ) ? 'replace' : 'merge';
		if ( ! is_array( $data ) || 'salesigniter-text' !== ( $data['format'] ?? '' ) || empty( $data['languages'] ) || ! is_array( $data['languages'] ) ) {
			return new \WP_Error( 'salesigniter_text_bad_file', __( 'This is not a text export file.', 'sales-igniter-rentals-bookings-lite' ), [ 'status' => 400 ] );
		}
		$known = [];
		foreach ( Catalogue::rows() as $row ) {
			foreach ( $row['domains'] as $d ) {
				$known[ $d ][ Store::key( $row['text'], $row['ctx'], '' !== $row['plural'] ) ] = $row;
			}
		}
		$counts  = [ 'new' => 0, 'changed' => 0, 'unchanged' => 0, 'unknown' => 0, 'refused' => 0 ];
		$touched = [];
		foreach ( $data['languages'] as $locale => $domains ) {
			$locale = preg_replace( '/[^A-Za-z0-9_@-]/', '', (string) $locale );
			if ( '' === $locale || ! is_array( $domains ) ) {
				continue;
			}
			$current = $this->store->map( $locale );
			$next    = 'replace' === $mode ? [] : $current;
			foreach ( $domains as $domain => $entries ) {
				foreach ( (array) $entries as $e ) {
					if ( ! is_array( $e ) || ! isset( $e['text'] ) ) {
						continue;
					}
					$plural = ! empty( $e['plural'] );
					$key    = Store::key( (string) $e['text'], (string) ( $e['context'] ?? '' ), $plural );
					$row    = $known[ $domain ][ $key ] ?? [
						'text'   => (string) $e['text'],
						'plural' => $plural ? (string) $e['text'] : '',
						'ctx'    => (string) ( $e['context'] ?? '' ),
					];
					$value  = $plural ? (array) ( $e['forms'] ?? [] ) : (string) ( $e['new'] ?? '' );
					$check  = self::checkRow( $row, $value, 0 );
					if ( $check['errors'] ) {
						++$counts['refused'];
						continue;
					}
					$entry = is_array( $check['value'] ) ? [ 'f' => $check['value'] ] : [ 't' => $check['value'] ];
					if ( ! empty( $e['js'] ) || ! empty( $known[ $domain ][ $key ]['js'] ) ) {
						$entry['js'] = 1;
					}
					if ( ! isset( $known[ $domain ][ $key ] ) ) {
						++$counts['unknown'];
					}
					if ( ! isset( $current[ $domain ][ $key ] ) ) {
						++$counts['new'];
					} elseif ( $current[ $domain ][ $key ] == $entry ) { // phpcs:ignore Universal.Operators.StrictComparisons -- array shape compare
						++$counts['unchanged'];
					} else {
						++$counts['changed'];
					}
					$next[ $domain ][ $key ] = $entry;
				}
			}
			if ( $apply ) {
				$this->store->replace( $locale, $next );
				$touched[] = $locale;
			}
		}
		$purged = [];
		if ( $apply && $touched ) {
			$this->store->commit( $touched );
			$purged = Purge::all();
		}
		return rest_ensure_response(
			[
				'applied' => $apply,
				'mode'    => $mode,
				'counts'  => $counts,
				'purged'  => $purged,
			]
		);
	}
}
