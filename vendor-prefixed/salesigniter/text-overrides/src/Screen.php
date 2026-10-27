<?php

namespace Sibooking\Vendor\SalesIgniter\TextOverrides;

/**
 * The Text screen. A host plugin (Lite: Rentals › Settings › Text) answers `salesigniter_text_host` and prints
 * the screen with `do_action( 'salesigniter_text_screen' )` inside its own tab. Without a host the library adds
 * one fallback page: WooCommerce › Text, or Settings › Text without WooCommerce.
 */
class Screen {

	const PAGE = 'salesigniter-text';

	public function init() {
		add_action( 'salesigniter_text_screen', [ $this, 'render' ] );
		add_action( 'admin_menu', [ $this, 'fallbackPage' ], 99 );
	}

	/**
	 * The host: [ 'url' => the screen's address, 'cap' => capability ] or null.
	 *
	 * @return array{url: string, cap: string}|null
	 */
	public static function host() {
		/**
		 * The plugin that shows the Text screen inside its own settings, as [ 'url' => …, 'cap' => … ].
		 *
		 * @param array|null $host
		 */
		$host = apply_filters( 'salesigniter_text_host', null );
		return is_array( $host ) && ! empty( $host['url'] ) ? $host + [ 'cap' => 'manage_options' ] : null;
	}

	/** Who may change the wording. */
	public static function capability() {
		$host = self::host();
		if ( $host ) {
			return (string) $host['cap'];
		}
		return class_exists( 'WooCommerce' ) ? 'manage_woocommerce' : 'manage_options';
	}

	/**
	 * Where the screen is, optionally filtered to one plugin: plugins with their own settings page link here.
	 *
	 * @param string $domain a registered text domain, or ''
	 * @param string $search words to pre-fill the search box with, or ''
	 */
	public static function url( $domain = '', $search = '' ) {
		$host = self::host();
		$url  = $host ? $host['url'] : ( class_exists( 'WooCommerce' ) ? admin_url( 'admin.php?page=' . self::PAGE ) : admin_url( 'options-general.php?page=' . self::PAGE ) );
		if ( $domain ) {
			$url = add_query_arg( 'sit_plugin', rawurlencode( $domain ), $url );
		}
		return '' !== (string) $search ? add_query_arg( 'sit_q', rawurlencode( $search ), $url ) : $url;
	}

	/**
	 * A plain-text query argument of the screen's own URL (a filter pre-selection or search words), or ''.
	 *
	 * @param string $name the argument.
	 */
	private static function queryArg( $name ) {
		$v = filter_input( INPUT_GET, $name, FILTER_UNSAFE_RAW );
		return is_string( $v ) ? sanitize_text_field( $v ) : '';
	}

	public function fallbackPage() {
		if ( self::host() || ! Catalogue::registrations() ) {
			return;
		}
		$title = __( 'Text', 'sales-igniter-rentals-bookings-lite' );
		if ( class_exists( 'WooCommerce' ) ) {
			add_submenu_page( 'woocommerce', $title, $title, 'manage_woocommerce', self::PAGE, [ $this, 'page' ] );
		} else {
			add_options_page( $title, $title, 'manage_options', self::PAGE, [ $this, 'page' ] );
		}
	}

	public function page() {
		echo '<div class="wrap"><h1>' . esc_html__( 'Text', 'sales-igniter-rentals-bookings-lite' ) . '</h1>';
		$this->render();
		echo '</div>';
	}

	/** Prints the shell; the list loads over REST when the screen opens. */
	public function render() {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		$ver = Library::VERSION;
		wp_enqueue_style( 'salesigniter-text', Library::url( 'assets/screen.css' ), [], $ver );
		wp_enqueue_script( 'salesigniter-text', Library::url( 'assets/screen.js' ), [ 'wp-api-fetch' ], $ver, true );
		// Read-only: which plugin's link opened the screen (pre-selects the filter) and words to pre-fill the search
		// box with. Nothing is saved, so no nonce; read from the request itself, not the superglobal.
		$plugin = self::queryArg( 'sit_plugin' );
		$q      = self::queryArg( 'sit_q' );
		$config = [
			'ns'     => Rest::NS,
			'plugin' => $plugin,
			'q'      => $q,
			'i18n'   => self::labels(),
		];
		wp_add_inline_script( 'salesigniter-text', 'window.salesigniterText = ' . wp_json_encode( $config ) . ';', 'before' );
		echo '<div class="sit-screen" id="sit-screen">';
		echo '<p class="sit-help">' . esc_html__( 'Change the words customers see on product pages, the cart and checkout, emails and My Account. Leave a box empty to keep the default. Each language keeps its own wording.', 'sales-igniter-rentals-bookings-lite' ) . '</p>';
		echo '<div class="sit-app"><p class="sit-loading">' . esc_html__( 'Loading the text list…', 'sales-igniter-rentals-bookings-lite' ) . '</p></div>';
		echo '</div>';
	}

	/** The screen's words (the script has no translations of its own). */
	public static function labels() {
		return [
			'loading'      => __( 'Loading the text list…', 'sales-igniter-rentals-bookings-lite' ),
			'language'     => __( 'Language', 'sales-igniter-rentals-bookings-lite' ),
			'search'       => __( 'Find text, for example time slot', 'sales-igniter-rentals-bookings-lite' ),
			'all'          => __( 'All', 'sales-igniter-rentals-bookings-lite' ),
			'allPlugins'   => __( 'All plugins', 'sales-igniter-rentals-bookings-lite' ),
			/* translators: %d: how many strings have new wording. */
			'changedOnly'  => __( 'Changed only (%d)', 'sales-igniter-rentals-bookings-lite' ),
			'export'       => __( 'Export', 'sales-igniter-rentals-bookings-lite' ),
			'import'       => __( 'Import', 'sales-igniter-rentals-bookings-lite' ),
			'default'      => __( 'Default wording', 'sales-igniter-rentals-bookings-lite' ),
			'yours'        => __( 'Your wording', 'sales-igniter-rentals-bookings-lite' ),
			'reset'        => __( 'Reset', 'sales-igniter-rentals-bookings-lite' ),
			/* translators: %s: where the setting is. */
			'ownerAll'     => __( 'Set in %s', 'sales-igniter-rentals-bookings-lite' ),
			/* translators: %s: where the setting is. */
			'ownerSome'    => __( 'Where %s sets this label, that setting wins.', 'sales-igniter-rentals-bookings-lite' ),
			/* translators: %s: the setting's current value. */
			'ownerValue'   => __( 'Now: %s', 'sales-igniter-rentals-bookings-lite' ),
			/* translators: %d: how many places use the string. */
			'uses'         => __( 'used in %d places', 'sales-igniter-rentals-bookings-lite' ),
			/* translators: %s: example numbers such as 2, 3, 4. */
			'form'         => __( 'For %s', 'sales-igniter-rentals-bookings-lite' ),
			'save'         => __( 'Save changes', 'sales-igniter-rentals-bookings-lite' ),
			/* translators: %d: how many rows were edited and not saved yet. */
			'unsaved'      => __( '%d unsaved', 'sales-igniter-rentals-bookings-lite' ),
			'savedOne'     => __( 'Saved 1 change.', 'sales-igniter-rentals-bookings-lite' ),
			/* translators: %d: how many changes were saved (2 or more). */
			'saved'        => __( 'Saved %d changes.', 'sales-igniter-rentals-bookings-lite' ),
			/* translators: %s: names of caching plugins. */
			'purged'       => __( 'Cleared the page cache (%s).', 'sales-igniter-rentals-bookings-lite' ),
			'purgeHint'    => __( 'Clear your page cache to see the change.', 'sales-igniter-rentals-bookings-lite' ),
			'notSaved'     => __( 'Some rows were not saved: see the notes under them.', 'sales-igniter-rentals-bookings-lite' ),
			'more'         => __( 'Show more', 'sales-igniter-rentals-bookings-lite' ),
			/* translators: 1: rows shown, 2: rows found. */
			'count'        => __( '%1$d of %2$d', 'sales-igniter-rentals-bookings-lite' ),
			'none'         => __( 'No text matches.', 'sales-igniter-rentals-bookings-lite' ),
			'error'        => __( 'The list could not be loaded. Reload the page to try again.', 'sales-igniter-rentals-bookings-lite' ),
			'importTitle'  => __( 'Import wording', 'sales-igniter-rentals-bookings-lite' ),
			/* translators: 1: new, 2: changed, 3: unchanged, 4: unknown to this site, 5: refused. */
			'preview'      => __( 'New: %1$d · Changed: %2$d · Unchanged: %3$d · Not used now: %4$d · Refused: %5$d', 'sales-igniter-rentals-bookings-lite' ),
			'merge'        => __( 'Merge', 'sales-igniter-rentals-bookings-lite' ),
			'replace'      => __( 'Replace', 'sales-igniter-rentals-bookings-lite' ),
			'cancel'       => __( 'Cancel', 'sales-igniter-rentals-bookings-lite' ),
			'thisLanguage' => __( 'This language', 'sales-igniter-rentals-bookings-lite' ),
			'allLanguages' => __( 'All languages', 'sales-igniter-rentals-bookings-lite' ),
			'leave'        => __( 'You have unsaved text changes.', 'sales-igniter-rentals-bookings-lite' ),
		];
	}
}
