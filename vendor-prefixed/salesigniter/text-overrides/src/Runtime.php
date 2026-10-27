<?php

namespace Sibooking\Vendor\SalesIgniter\TextOverrides;

/**
 * Puts the saved wording in place: PHP strings through the per-domain gettext filters (WordPress 5.5+),
 * script strings by merging into the translation data WordPress prints before each script that has
 * wp_set_script_translations(). With no changes in the language in force nothing is hooked.
 */
class Runtime {

	/** @var Store */
	private $store;

	/** @var string|null the language the hooks were set up for. */
	private $locale;

	/** @var array<string, array> domain => key => entry, for $locale */
	private $map = [];

	/** @var string[] domains whose gettext filters are on */
	private $hooked = [];

	/** @var bool whether the script filters are on */
	private $js = false;

	/** @var int pause() depth */
	private $paused = 0;

	/** @var array<string, array{0: int, 1: string}> domain => [nplurals, expression] */
	private $plural = [];

	public function __construct( Store $store ) {
		$this->store = $store;
	}

	public function init() {
		$sync = [ $this, 'sync' ];
		add_action( 'after_setup_theme', $sync, 0 );
		add_action( 'init', $sync, 0 );
		add_action( 'change_locale', [ $this, 'resync' ] );
		add_action( 'switch_blog', [ $this, 'resync' ] );
		add_action( 'wpml_language_has_switched', [ $this, 'resync' ] );
		add_action( 'pll_language_defined', [ $this, 'resync' ] );
		add_action( 'salesigniter_text_saved', [ $this, 'resync' ] );
		$this->sync();
	}

	/** Forgets the current set-up and builds it again. */
	public function resync() {
		$this->store->flush();
		$this->locale = null;
		$this->sync();
	}

	/** Hooks exactly the domains that have changes in the language in force. */
	public function sync() {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		if ( $locale === $this->locale ) {
			return;
		}
		$this->locale = $locale;
		$this->unhook();
		$this->map    = [];
		$this->plural = [];
		if ( $this->paused || ! $this->store->has( $locale ) ) {
			return;
		}
		$this->map = $this->store->map( $locale );
		foreach ( $this->map as $domain => $entries ) {
			if ( ! $entries ) {
				continue;
			}
			add_filter( 'gettext_' . $domain, [ $this, 'gettext' ], 10, 3 );
			add_filter( 'gettext_with_context_' . $domain, [ $this, 'gettextContext' ], 10, 4 );
			add_filter( 'ngettext_' . $domain, [ $this, 'ngettext' ], 10, 5 );
			add_filter( 'ngettext_with_context_' . $domain, [ $this, 'ngettextContext' ], 10, 6 );
			$this->hooked[] = $domain;
			if ( ! $this->js && $this->hasJs( $entries ) ) {
				$this->js = true;
			}
		}
		if ( $this->js ) {
			add_filter( 'load_script_translations', [ $this, 'scriptFile' ], 20, 4 );
			add_filter( 'pre_load_script_translations', [ $this, 'scriptNoFile' ], 20, 4 );
		}
	}

	/** Takes every filter off (the screen reads the shipped wording this way). */
	public function pause() {
		++$this->paused;
		$this->unhook();
		$this->locale = null;
	}

	public function resume() {
		$this->paused = max( 0, $this->paused - 1 );
		if ( ! $this->paused ) {
			$this->sync();
		}
	}

	/** @return string[] the domains hooked now (tests, diagnostics). */
	public function hooked() {
		return $this->hooked;
	}

	private function unhook() {
		foreach ( $this->hooked as $domain ) {
			remove_filter( 'gettext_' . $domain, [ $this, 'gettext' ], 10 );
			remove_filter( 'gettext_with_context_' . $domain, [ $this, 'gettextContext' ], 10 );
			remove_filter( 'ngettext_' . $domain, [ $this, 'ngettext' ], 10 );
			remove_filter( 'ngettext_with_context_' . $domain, [ $this, 'ngettextContext' ], 10 );
		}
		$this->hooked = [];
		if ( $this->js ) {
			remove_filter( 'load_script_translations', [ $this, 'scriptFile' ], 20 );
			remove_filter( 'pre_load_script_translations', [ $this, 'scriptNoFile' ], 20 );
			$this->js = false;
		}
	}

	private function hasJs( array $entries ) {
		foreach ( $entries as $e ) {
			if ( ! empty( $e['js'] ) ) {
				return true;
			}
		}
		return false;
	}

	public function gettext( $translation, $text, $domain ) {
		$e = $this->map[ $domain ][ $text ] ?? null;
		return isset( $e['t'] ) ? $e['t'] : $translation;
	}

	public function gettextContext( $translation, $text, $context, $domain ) {
		$e = $this->map[ $domain ][ $context . "\x04" . $text ] ?? null;
		return isset( $e['t'] ) ? $e['t'] : $translation;
	}

	public function ngettext( $translation, $single, $plural, $number, $domain ) {
		return $this->form( $this->map[ $domain ][ $single . "\0" ] ?? null, $translation, $number, $domain );
	}

	public function ngettextContext( $translation, $single, $plural, $number, $context, $domain ) {
		return $this->form( $this->map[ $domain ][ $context . "\x04" . $single . "\0" ] ?? null, $translation, $number, $domain );
	}

	private function form( $e, $translation, $number, $domain ) {
		if ( ! isset( $e['f'] ) ) {
			return $translation;
		}
		$i = $this->pluralIndex( $domain, (int) $number );
		return isset( $e['f'][ $i ] ) && '' !== $e['f'][ $i ] ? $e['f'][ $i ] : $translation;
	}

	/** The plural form a number takes in a domain's loaded language (English rule without a pack). */
	public function pluralIndex( $domain, $number ) {
		list( , $expr ) = $this->pluralRule( $domain );
		if ( null === $expr ) {
			return 1 === $number ? 0 : 1;
		}
		return $expr->get( $number );
	}

	/** @return int how many forms a domain's loaded language has. */
	public function pluralCount( $domain ) {
		return $this->pluralRule( $domain )[0];
	}

	/** @return array{0: int, 1: \Plural_Forms|null} */
	private function pluralRule( $domain ) {
		if ( isset( $this->plural[ $domain ] ) ) {
			return $this->plural[ $domain ];
		}
		$rule   = [ 2, null ];
		$header = self::pluralHeader( $domain );
		if ( $header && preg_match( '/nplurals\s*=\s*(\d+)\s*;\s*plural\s*=\s*(.+?);?\s*$/', $header, $m ) ) {
			if ( ! class_exists( 'Plural_Forms', false ) && defined( 'ABSPATH' ) && defined( 'WPINC' ) ) {
				require_once ABSPATH . WPINC . '/pomo/plural-forms.php';
			}
			try {
				$rule = [ max( 1, (int) $m[1] ), new \Plural_Forms( rtrim( $m[2], ';' ) ) ];
			} catch ( \Exception $e ) {
				$rule = [ 2, null ];
			}
		}
		$this->plural[ $domain ] = $rule;
		return $rule;
	}

	/** The Plural-Forms header of a domain's loaded translations, if any. */
	public static function pluralHeader( $domain ) {
		if ( ! function_exists( 'get_translations_for_domain' ) ) {
			return '';
		}
		$t       = get_translations_for_domain( $domain );
		$headers = is_object( $t ) ? $t->headers : [];
		return is_array( $headers ) && isset( $headers['Plural-Forms'] ) ? (string) $headers['Plural-Forms'] : '';
	}

	/**
	 * A translation file was found for a script: add our changes for its domain.
	 *
	 * @param string|false $json
	 */
	public function scriptFile( $json, $file, $handle, $domain ) {
		if ( ! is_string( $json ) || empty( $this->map[ $domain ] ) ) {
			return $json;
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) ) {
			return $json;
		}
		$slot = isset( $data['locale_data'][ $domain ] ) ? $domain : 'messages';
		$data['locale_data'][ $slot ] = $this->mergeScript( $data['locale_data'][ $slot ] ?? [], $domain );
		return wp_json_encode( $data );
	}

	/**
	 * WordPress's last call, made when no file exists anywhere (`$file === false`): answer with our changes
	 * only. Earlier calls are left alone so a real file is never hidden.
	 */
	public function scriptNoFile( $pre, $file, $handle, $domain ) {
		if ( null !== $pre || false !== $file || empty( $this->map[ $domain ] ) || ! $this->hasJs( $this->map[ $domain ] ) ) {
			return $pre;
		}
		$data = [
			'domain'      => 'messages',
			'locale_data' => [ 'messages' => $this->mergeScript( [], $domain ) ],
		];
		return wp_json_encode( $data );
	}

	/** Adds the script-used changes of a domain to one Jed locale_data block. */
	public function mergeScript( array $block, $domain ) {
		if ( ! isset( $block[''] ) ) {
			$header      = self::pluralHeader( $domain );
			$block['']   = [
				'domain'       => 'messages',
				'lang'         => (string) $this->locale,
				'plural-forms' => $header ? $header : 'nplurals=2; plural=(n != 1);',
			];
		}
		foreach ( $this->map[ $domain ] ?? [] as $key => $e ) {
			if ( empty( $e['js'] ) ) {
				continue;
			}
			$jed = rtrim( $key, "\0" );
			if ( isset( $e['t'] ) ) {
				$block[ $jed ] = [ $e['t'] ];
			} elseif ( isset( $e['f'] ) ) {
				$block[ $jed ] = $e['f'];
			}
		}
		return $block;
	}
}
