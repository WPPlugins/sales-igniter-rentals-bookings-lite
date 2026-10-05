<?php

namespace Sibooking\Includes;

/**
 * Loads this plugin's translations, and keeps a customer's earlier translation
 * files working.
 *
 * Until the plugin was split into this free base and its add-ons every string in this code base lived in the
 * `sibooking` text domain; the split moved the base strings (calendar, prices,
 * Add to cart, Reserve, the emails, My Account) to `sibookinglite`, and 1.0.2
 * moved them again to `sales-igniter-rentals-bookings-lite`, the WordPress.org
 * slug (the directory requires the text domain to equal the slug). A
 * `sibooking-<locale>.mo` or `sibookinglite-<locale>.mo` a customer made would
 * stop applying the day they upgraded, so this class merges both of those
 * domains into the current one, from the places they can live:
 *
 *   wp-content/languages/plugins/<domain>-<locale>.mo        the standard location
 *   wp-content/languages/loco/plugins/<domain>-<locale>.mo   Loco Translate's "custom" location
 *   another plugin's Languages/sibooking-<locale>.mo         one that says so (sibooking_legacy_translation_dirs)
 *   this plugin's own Languages/sibookinglite-<locale>.mo    a Loco file saved into the plugin
 *
 * The customer's strings win over the ones shipped here, and the newer legacy
 * domain wins over the older one. WordPress 6.5+ keeps every file loaded for a
 * domain and answers a lookup from the FIRST file that has the string
 * (WP_Translation_Controller::locate_translation() walks them in load order), so
 * the legacy files come first: the `override_load_textdomain` filter runs before
 * any file for this domain is loaded -- whether by just-in-time loading on the
 * first __() call, or by switch_to_locale() -- and slips them in ahead of it. The
 * controller refuses to load the same file twice, so this is safe to repeat.
 * TranslationsTest proves the order empirically.
 *
 * ## Why the legacy files are merged instead of simply loaded first (1.0.3)
 *
 * "The first file that has the string" means the first file whose entry table has
 * the KEY, and an entry whose msgstr is empty still has the key:
 * WP_Translation_File::translate() is `$this->entries[ $text ] ?? false`, and
 * `??` only rejects null. So a customer whose old Loco file listed "Month" or
 * "Add to cart" with an empty translation shadowed our complete pack -- PHP got
 * back an empty string, and the JavaScript side got English, because Tannin's
 * `entry && entry[index]` treats "" as missing. A customer reported exactly that
 * and only got their French back by deleting their own file.
 *
 * Nothing in WP_Translation_Controller can load a filtered entry set: load_file()
 * takes a path, builds the WP_Translation_File itself and keeps it in a protected
 * property. So the fix is done where the data still is -- at load time, on disk.
 * The legacy files and our own pack are merged into ONE .mo in
 * uploads/sibooking-translations/, taking for every msgid AND every plural form
 * the first non-empty translation in precedence order (legacy newest -> legacy
 * oldest -> our pack), and that one file is loaded in place of the legacy ones.
 * The name carries a hash of every source's content, so editing the Loco file
 * rebuilds it and nothing has to be invalidated by hand; a site with no legacy
 * file never touches any of this. If the merged file cannot be written (read-only
 * uploads), the legacy files are loaded exactly as before.
 *
 * The plugin's own Languages/ folder is registered through the WordPress 6.6+
 * `lang_dir_for_domain` filter rather than load_plugin_textdomain(), which
 * Plugin Check discourages. A WordPress.org language pack still wins:
 * WP_Textdomain_Registry::get_path_from_lang_dir() looks in
 * wp-content/languages/plugins/ before anything else and the filter only fills in
 * a path when the registry found none.
 *
 * JavaScript strings are not covered by an old .mo: they need the
 * `sales-igniter-rentals-bookings-lite-<locale>-<md5>.json` files next to the .mo
 * (shipped here for the bundled languages, or produced by `wp i18n make-json` /
 * re-saving in Loco).
 */
class Translations {

	const DOMAIN = 'sales-igniter-rentals-bookings-lite';

	/**
	 * The domains this plugin's strings used to live in, newest first: a file for
	 * an earlier domain is merged into DOMAIN, and an earlier one loses to a later
	 * one when both translate the same string.
	 */
	const LEGACY_DOMAINS = [ 'sibookinglite', 'sibooking' ];

	/** Kept for the add-ons and filters that still name the pre-split domain. */
	const LEGACY_DOMAIN = 'sibooking';

	/**
	 * Sub-directory of wp-content/uploads holding the merged translation file
	 * built from a customer's legacy files and our own pack.
	 */
	const CACHE_DIR = 'sibooking-translations';

	/** Recursion guard: the legacy loads below go through the same filter. */
	private $loading = false;

	/** Merged file resolved this request, per "locale|source paths". */
	private static $merged = [];

	public function init() {
		add_filter( 'lang_dir_for_domain', [ $this, 'lang_dir' ], 10, 2 );
		add_action( 'init', [ $this, 'load' ], 1 );
		add_action( 'change_locale', [ $this, 'load' ] );
		add_filter( 'override_load_textdomain', [ $this, 'before_load' ], 10, 4 );
		add_filter( 'load_script_textdomain_relative_path', [ $this, 'script_relative_path' ], 10, 2 );
		add_filter( 'load_script_translation_file', [ $this, 'script_translation_file' ], 10, 3 );
	}

	/**
	 * `lang_dir_for_domain` (WordPress 6.6+): where the text-domain registry should
	 * look for this plugin's own .mo files, so just-in-time loading finds them
	 * without load_plugin_textdomain(). A path the registry worked out for itself is
	 * returned untouched -- it checks wp-content/languages/plugins/ first, so a
	 * WordPress.org language pack still takes precedence.
	 *
	 * @param string|false $path   Languages directory the registry found, or false.
	 * @param string       $domain Text domain being resolved.
	 * @return string|false
	 */
	public function lang_dir( $path, $domain ) {
		if ( self::DOMAIN !== $domain || $path ) {
			return $path;
		}
		return SIBOOKING_PLUGIN_ROOT . 'Languages/';
	}

	/**
	 * Loads the translations for the given locale, legacy files first.
	 *
	 * @param string|null $locale Defaults to determine_locale().
	 */
	public function load( $locale = null ) {
		if ( ! is_string( $locale ) || '' === $locale ) {
			$locale = determine_locale();
		}
		// Runs first so a legacy file is in place even when no file for the current
		// domain exists for the locale (nothing would trigger the filter below then).
		$this->load_legacy( $locale );
		$mofile = self::DOMAIN . '-' . $locale . '.mo';
		if ( ! load_textdomain( self::DOMAIN, WP_LANG_DIR . '/plugins/' . $mofile, $locale ) ) {
			load_textdomain( self::DOMAIN, SIBOOKING_PLUGIN_ROOT . 'Languages/' . $mofile, $locale );
		}
	}

	/**
	 * `override_load_textdomain`: not an override -- it returns $override untouched --
	 * but the one hook that runs before every load of the domain, including the
	 * just-in-time load WordPress does on the first translated string.
	 */
	public function before_load( $override, $domain, $mofile, $locale = null ) {
		if ( self::DOMAIN === $domain && ! $this->loading ) {
			$this->load_legacy( is_string( $locale ) && '' !== $locale ? $locale : determine_locale() );
		}
		return $override;
	}

	private function load_legacy( $locale ) {
		if ( $this->loading ) {
			return;
		}
		$this->loading = true;
		$legacy = self::legacy_mo_files( $locale );
		if ( $legacy ) {
			$merged = self::merged_file( $legacy, $locale );
			foreach ( ( null === $merged ? $legacy : [ $merged ] ) as $file ) {
				load_textdomain( self::DOMAIN, $file, $locale );
			}
		}
		$this->loading = false;
	}

	/**
	 * The earlier-domain translation files present for a locale, in load order.
	 *
	 * @param string $locale
	 * @return string[] absolute paths of files that exist
	 */
	public static function legacy_mo_files( $locale ) {
		$files = [];
		foreach ( self::LEGACY_DOMAINS as $domain ) {
			$name = $domain . '-' . $locale . '.mo';
			foreach ( self::legacy_dirs( $domain ) as $dir ) {
				if ( is_readable( $dir . '/' . $name ) ) {
					$files[] = $dir . '/' . $name;
				}
			}
		}
		$files = array_values( array_unique( $files ) );
		/**
		 * The earlier-domain .mo files merged into this plugin's domain for a locale.
		 *
		 * @since 1.0.2
		 *
		 * @param string[] $files  absolute paths, loaded in this order (earlier wins)
		 * @param string   $locale
		 */
		return apply_filters( 'sibookinglite_legacy_mo_files', $files, $locale );
	}

	/**
	 * Where a file for an earlier domain can live, in precedence order.
	 *
	 * @param string $domain
	 * @return string[]
	 */
	private static function legacy_dirs( $domain ) {
		$dirs = [
			WP_LANG_DIR . '/plugins',
			WP_LANG_DIR . '/loco/plugins',
		];
		if ( self::LEGACY_DOMAIN !== $domain ) {
			// A Loco file saved into this plugin's own folder under the old domain.
			$dirs[] = untrailingslashit( SIBOOKING_PLUGIN_ROOT ) . '/Languages';
		}
		/**
		 * More folders a file for an earlier domain can live in: a plugin that still ships
		 * files under the pre-split `sibooking` domain names its own Languages folder here
		 * (nothing is guessed). Appended after WordPress's own locations.
		 *
		 * @since 1.0.9
		 *
		 * @param string[] $dirs
		 * @param string   $domain the earlier domain ('sibooking' or 'sibookinglite')
		 */
		$more = apply_filters( 'sibooking_legacy_translation_dirs', [], $domain );
		foreach ( is_array( $more ) ? $more : [] as $dir ) {
			if ( is_string( $dir ) && '' !== $dir ) {
				$dirs[] = untrailingslashit( $dir );
			}
		}
		return array_unique( $dirs );
	}

	/* ------------------------------------------------- merging legacy files */

	/**
	 * Our own pack for a locale, in precedence order: a WordPress.org language pack
	 * first, then the files shipped in Languages/. The PHP form WordPress 6.5+
	 * generates is preferred over the .mo, as load_textdomain() does.
	 *
	 * @param string $locale
	 * @return string[] absolute paths of files that exist
	 */
	public static function own_mo_files( $locale ) {
		$files = [];
		foreach ( [ WP_LANG_DIR . '/plugins/', SIBOOKING_PLUGIN_ROOT . 'Languages/' ] as $dir ) {
			foreach ( [ '.l10n.php', '.mo' ] as $ext ) {
				$file = $dir . self::DOMAIN . '-' . $locale . $ext;
				if ( is_readable( $file ) ) {
					$files[] = $file;
					break;
				}
			}
		}
		return $files;
	}

	/** Where merged files are cached, or '' when there is no usable uploads folder. */
	public static function cache_dir() {
		if ( ! function_exists( 'wp_get_upload_dir' ) ) {
			return '';
		}
		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['basedir'] ) || ! empty( $uploads['error'] ) ) {
			return '';
		}
		return untrailingslashit( $uploads['basedir'] ) . '/' . self::CACHE_DIR;
	}

	/**
	 * The one file that replaces the legacy files: every msgid and every plural
	 * form taking the first non-empty translation across the legacy files and our
	 * own pack, so an empty msgstr in a customer's file falls through instead of
	 * shadowing ours. Built once and cached under a name that hashes the contents
	 * of every source, so there is nothing to invalidate.
	 *
	 * @param string[] $legacy Legacy files, in precedence order.
	 * @param string   $locale
	 * @return string|null Path of the merged file, or null to load $legacy as-is.
	 */
	public static function merged_file( array $legacy, $locale ) {
		if ( ! $legacy || ! class_exists( 'WP_Translation_File' ) ) {
			return null;
		}
		$memo = $locale . '|' . implode( '|', $legacy );
		if ( array_key_exists( $memo, self::$merged ) ) {
			return self::$merged[ $memo ];
		}
		self::$merged[ $memo ] = null;
		$dir = self::cache_dir();
		if ( '' === $dir ) {
			return null;
		}
		$own = self::own_mo_files( $locale );
		// The legacy files are the ones a customer edits, so they are fingerprinted by
		// content; ours only change with a release, which SIBOOKING_VERSION covers.
		$key = self::DOMAIN . '|' . $locale . '|' . SIBOOKING_VERSION;
		foreach ( $legacy as $file ) {
			$key .= '|' . $file . ':' . md5_file( $file );
		}
		foreach ( $own as $file ) {
			$key .= '|' . $file . ':' . filesize( $file ) . ':' . filemtime( $file );
		}
		$path = $dir . '/' . self::DOMAIN . '-' . $locale . '-' . substr( md5( $key ), 0, 16 ) . '.mo';
		if ( is_readable( $path ) ) {
			return self::$merged[ $memo ] = $path;
		}
		$merged = self::merge( array_merge( $legacy, $own ) );
		if ( null === $merged || ! self::write( $path, $locale, $merged ) ) {
			return null;
		}
		return self::$merged[ $memo ] = $path;
	}

	/**
	 * Reads translation files in precedence order and keeps, per msgid and per
	 * plural form, the first non-empty translation. An entry every source leaves
	 * empty is dropped entirely, so the lookup falls through to English.
	 *
	 * @param string[] $files
	 * @return array{headers: array<string,string>, entries: array<string,string>}|null
	 */
	private static function merge( array $files ) {
		$forms   = [];
		$headers = [];
		$read    = false;
		foreach ( $files as $file ) {
			$source = \WP_Translation_File::create( $file );
			if ( ! $source instanceof \WP_Translation_File ) {
				continue;
			}
			$entries = $source->entries();
			if ( null !== $source->error() ) {
				continue;
			}
			$read = true;
			// later files win the headers: our own pack carries the Plural-Forms
			// expression generated for this locale, a customer's file may not
			$headers = array_merge( $headers, $source->headers() );
			foreach ( $entries as $original => $translation ) {
				foreach ( explode( "\0", (string) $translation ) as $i => $form ) {
					if ( '' !== $form && ! isset( $forms[ $original ][ $i ] ) ) {
						$forms[ $original ][ $i ] = $form;
					}
				}
			}
		}
		if ( ! $read ) {
			return null;
		}
		$entries = [];
		foreach ( $forms as $original => $translations ) {
			ksort( $translations );
			$fill  = reset( $translations );
			$dense = [];
			for ( $i = 0, $max = (int) max( array_keys( $translations ) ); $i <= $max; $i++ ) {
				// a gap can only happen when no source translated that form at all
				$dense[] = isset( $translations[ $i ] ) ? $translations[ $i ] : $fill;
			}
			$entries[ (string) $original ] = implode( "\0", $dense );
		}
		return [ 'headers' => $headers, 'entries' => $entries ];
	}

	/**
	 * Writes the merged file, atomically (a request landing mid-write would
	 * otherwise parse a truncated .mo), and drops the copies an earlier
	 * fingerprint left behind for the same locale.
	 *
	 * @return bool
	 */
	private static function write( $path, $locale, array $merged ) {
		$dir = dirname( $path );
		if ( ! wp_mkdir_p( $dir ) || ! wp_is_writable( $dir ) ) {
			return false;
		}
		/*
		 * WP_Filesystem_Direct, not WP_Filesystem(): this runs on the front end at `init`
		 * priority 1 (and from a just-in-time load, which can be earlier still), where
		 * WP_Filesystem() may want credentials it cannot ask for. The directory is our own,
		 * inside uploads, just created with wp_mkdir_p(); every failure below falls back to
		 * loading the legacy files as 1.0.2 did. The temp file plus move() is what makes it
		 * safe: a concurrent request must never parse a half-written .mo.
		 */
		$fs = self::filesystem();
		// put_contents() would otherwise ask for FS_CHMOD_FILE, which only WP_Filesystem() defines
		$mode = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
		if ( ! $fs->exists( $dir . '/index.html' ) ) {
			$fs->put_contents( $dir . '/index.html', '', $mode );
		}
		$tmp = $path . '.' . wp_generate_password( 8, false ) . '.tmp';
		$ok  = $fs->put_contents( $tmp, self::export_mo( $merged['headers'], $merged['entries'] ), $mode );
		if ( ! $ok || ! $fs->move( $tmp, $path, true ) ) {
			wp_delete_file( $tmp );
			return false;
		}
		foreach ( (array) glob( $dir . '/' . self::DOMAIN . '-' . $locale . '-*.mo' ) as $old ) {
			// leave anything recent alone: a concurrent request may be reading it
			if ( $old !== $path && filemtime( $old ) < time() - 300 ) {
				wp_delete_file( $old );
			}
		}
		return true;
	}

	/** WordPress's direct file access (no credentials; the files are in our own uploads folder). */
	private static function filesystem() {
		if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		}
		return new \WP_Filesystem_Direct( null );
	}

	/**
	 * A .mo file as bytes. WP_Translation_File_MO can read one but only exports
	 * what it read, and its entry table is protected, so the 28-byte header plus
	 * the two string tables are written here. Little-endian, no hash table --
	 * WP_Translation_File_MO reads every entry and never uses one.
	 *
	 * @param array<string,string> $headers
	 * @param array<string,string> $entries msgid (\4 for context, \0 for plurals) => msgstr(s)
	 * @return string
	 */
	public static function export_mo( array $headers, array $entries ) {
		$meta = '';
		foreach ( $headers as $name => $value ) {
			$meta .= $name . ': ' . $value . "\n";
		}
		ksort( $entries );
		$entries = [ '' => $meta ] + $entries;
		$count   = count( $entries );
		$data    = '';
		$offset  = 28 + $count * 16;
		$originals = '';
		$strings   = '';
		foreach ( array_keys( $entries ) as $original ) {
			$originals .= pack( 'VV', strlen( $original ), $offset + strlen( $data ) );
			$data      .= $original . "\0";
		}
		foreach ( $entries as $translation ) {
			$strings .= pack( 'VV', strlen( $translation ), $offset + strlen( $data ) );
			$data    .= $translation . "\0";
		}
		return pack( 'VVVVVVV', 0x950412de, 0, $count, 28, 28 + $count * 8, 0, $offset ) . $originals . $strings . $data;
	}

	/**
	 * Forgets the merged files resolved this request, and by default deletes them
	 * too. Used by the tests and on upgrade.
	 *
	 * @param bool $delete Also remove the cached files.
	 */
	public static function clear_cache( $delete = true ) {
		self::$merged = [];
		$dir = self::cache_dir();
		if ( ! $delete || '' === $dir || ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) glob( $dir . '/' . self::DOMAIN . '-*.mo' ) as $file ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * `load_script_textdomain_relative_path`: WordPress names a script's JSON
	 * translation file after the md5 of its path relative to the plugin folder,
	 * which it works out by dropping the first two segments after wp-content
	 * ("plugins/<slug>"). Inside a plugin that bundles it this plugin lives at
	 * plugins/<plugin>/lib/sibookinglite/, so that guess is off by two segments
	 * and the md5 never matches the files `wp i18n make-json` produced. This
	 * makes the path relative to wherever this plugin actually is.
	 */
	public function script_relative_path( $relative, $src ) {
		$own = self::own_relative_path( $src );
		return null === $own ? $relative : $own;
	}

	/**
	 * `load_script_translation_file`: the fallback for JSON files a customer made
	 * with Loco Translate where this plugin is bundled. Loco hashes the path relative to the
	 * plugin folder it scanned, i.e. WITH the lib/sibookinglite/ prefix, so its file
	 * is the one WordPress would have asked for without the filter above. When the
	 * file WordPress asks for is missing, the same file under that other hash is
	 * tried in the same directory.
	 */
	public function script_translation_file( $file, $handle, $domain ) {
		if ( self::DOMAIN !== $domain || ! is_string( $file ) || is_readable( $file ) ) {
			return $file;
		}
		$scripts = wp_scripts();
		$src     = isset( $scripts->registered[ $handle ] ) ? $scripts->registered[ $handle ]->src : '';
		// WordPress names the file after the unminified path (x.min.js -> x.js): so do both here
		$own     = self::unminified( self::own_relative_path( $src ) );
		$core    = self::unminified( self::core_relative_path( $src ) );
		if ( null === $own || null === $core || $own === $core ) {
			return $file;
		}
		$alt = str_replace( md5( $own ), md5( $core ), $file );
		return $alt !== $file && is_readable( $alt ) ? $alt : $file;
	}

	/** The path of a minified script's source (LoadAssets::served()), as load_script_textdomain() hashes it. */
	private static function unminified( $relative ) {
		return is_string( $relative ) && str_ends_with( $relative, '.min.js' ) ? substr( $relative, 0, -7 ) . '.js' : $relative;
	}

	/** A script URL's path relative to this plugin's folder, or null for foreign scripts. */
	public static function own_relative_path( $src ) {
		$base = wp_parse_url( SIBOOKING_URL, PHP_URL_PATH );
		$path = is_string( $src ) ? wp_parse_url( $src, PHP_URL_PATH ) : null;
		if ( $base && $path && 0 === strpos( $path, $base ) ) {
			return substr( $path, strlen( $base ) );
		}
		return null;
	}

	/**
	 * What WordPress core makes of the same URL: everything after the second path
	 * segment below wp-content ("plugins/<slug>/"). Mirrors load_script_textdomain().
	 */
	public static function core_relative_path( $src ) {
		$content = wp_parse_url( content_url(), PHP_URL_PATH );
		$path    = is_string( $src ) ? wp_parse_url( $src, PHP_URL_PATH ) : null;
		if ( ! $path || ! $content || 0 !== strpos( $path, $content ) ) {
			return null;
		}
		$parts = explode( '/', trim( substr( $path, strlen( $content ) ), '/' ) );
		return implode( '/', array_slice( $parts, 2 ) );
	}
}
