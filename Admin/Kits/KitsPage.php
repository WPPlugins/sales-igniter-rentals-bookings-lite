<?php

namespace Sibooking\Admin\Kits;

use Sibooking\Model\Kits\AstraStyle;
use Sibooking\Model\Kits\BlockStyle;
use Sibooking\Model\Kits\Exporter;
use Sibooking\Model\Kits\Files;
use Sibooking\Model\Kits\Importer;
use Sibooking\Model\Kits\Kit;
use Sibooking\Model\Kits\Library;
use Sibooking\Model\Kits\Remover;
use Sibooking\Model\Kits\Report;
use Sibooking\Model\Kits\Schema;
use Sibooking\Model\Kits\ThemeStyle;
use Sibooking\Model\Kits\Tracker;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Theme Import / Export (slug `sibooking-setup`), opened from Rentals > Settings (Advanced),
 * not listed in the menu since 1.0.16 (a hidden page: its address is unchanged). Its first tab is
 * **Import Theme**: upload a rental theme (a kit zip), choose what to import
 * (one click), see what happened, remove a theme's unedited content; and
 * **Export Theme**, which writes this site's presets, theme styling and chosen
 * products as a theme zip. The UI says "theme"; the code, format and file
 * names keep "kit" (kit.json, sibooking-kit) so existing zips keep working.
 *
 * Every form posts to admin-post.php and comes back with a report stored for
 * the user for one screen.
 *
 * **One Theme Import / Export screen per site.** The screen, its slug and its form actions are
 * the kit format's, so another plugin may offer the same screen. Ours is added
 * after the menu entries of that plugin (priority 31) and only when no Rentals >
 * Theme Import / Export entry (slug `sibooking-setup`) is there yet, and our form handlers run after its (priority 20):
 * whichever screen is shown, its own handlers answer its forms.
 */
class KitsPage {

	/** @var bool whether this plugin added the Theme Import / Export screen on this request */
	private static $owns = false;

	/** @var string the screen's hook suffix, from add_submenu_page() */
	private static $hook = '';

	const SLUG = 'sibooking-setup';

	/** @deprecated 1.0.13 The screen needs Capabilities::cap( Capabilities::ADMIN ) (manage_options unless filtered). */
	const CAP = 'manage_options';

	/** Transient holding the last report per user. */
	const REPORT = 'sibooking_kit_report_';

	public function init() {
		add_action( 'sibooking_admin_menu', [ $this, 'menu' ], 31 );
		// a page of its own, reached from Rentals > Settings (Advanced): the Settings entry lights up
		add_filter( 'sibooking_hidden_submenus', [ $this, 'hidden' ] );
		add_filter( 'sibooking_submenu_highlight', [ $this, 'highlight' ], 10, 2 );
		add_filter( 'sibooking_settings_links', [ $this, 'settings_link' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		foreach ( [ 'upload', 'import', 'remove', 'delete', 'export' ] as $a ) {
			add_action( 'admin_post_sibooking_kit_' . $a, [ $this, 'handle_' . $a ], 20 );
		}
	}

	public function menu( $parent ) {
		if ( self::screen_taken( $parent ) || self::screen_taken( '' ) ) {
			self::$owns = false;
			return;
		}
		// an empty parent: the page answers by its address and is listed in Rentals > Settings instead
		self::$hook = (string) add_submenu_page( '', __( 'Theme Import / Export', 'sales-igniter-rentals-bookings-lite' ), __( 'Theme Import / Export', 'sales-igniter-rentals-bookings-lite' ), \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::ADMIN ), self::SLUG, [ $this, 'render' ] );
		self::$owns = true;
	}

	/** Whether a Theme Import / Export screen (another plugin's) is already registered under $parent. */
	public static function screen_taken( $parent ) {
		global $submenu;
		foreach ( (array) ( $submenu[ $parent ] ?? [] ) as $item ) {
			if ( isset( $item[2] ) && self::SLUG === $item[2] ) {
				return true;
			}
		}
		return false;
	}

	/** `sibooking_hidden_submenus`: the screen is a hidden page when it is ours. */
	public function hidden( $pages ) {
		$pages = (array) $pages;
		if ( self::$owns ) {
			$pages[] = self::SLUG;
		}
		return $pages;
	}

	/** `sibooking_submenu_highlight`: on the screen, Rentals > Settings lights up. */
	public function highlight( $submenu_file, $plugin_page ) {
		return self::$owns && self::SLUG === $plugin_page ? 'sibooking-settings' : $submenu_file;
	}

	/** `sibooking_settings_links`: Theme Import / Export under Advanced in the settings column. */
	public function settings_link( $links ) {
		$links = (array) $links;
		if ( self::$owns ) {
			$links[] = [
				'slug'  => 'theme-import-export',
				'label' => __( 'Theme Import / Export', 'sales-igniter-rentals-bookings-lite' ),
				'url'   => self::url(),
				'group' => 'advanced',
				'cap'   => \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::ADMIN ),
			];
		}
		return $links;
	}

	/** Whether this plugin shows the Theme Import / Export screen on this request. */
	public static function owns_screen() {
		return self::$owns;
	}

	public static function url( array $args = [] ) {
		return add_query_arg( array_merge( [ 'page' => self::SLUG ], $args ), admin_url( 'admin.php' ) );
	}

	public function assets( $hook_suffix = '' ) {
		if ( ! self::$owns || '' === self::$hook || self::$hook !== $hook_suffix ) {
			return;
		}
		$ver = static function ( $rel ) {
			$f = SIBOOKING_PLUGIN_ROOT . $rel;
			return file_exists( $f ) ? (string) filemtime( $f ) : SIBOOKING_VERSION;
		};
		wp_enqueue_style( 'sibooking-kits', SIBOOKING_URL . 'Assets/admin/css/sibooking-kits.css', [], $ver( 'Assets/admin/css/sibooking-kits.css' ) );
		wp_enqueue_script( 'sibooking-kits', SIBOOKING_URL . 'Assets/admin/js/sibooking-kits.js', [], $ver( 'Assets/admin/js/sibooking-kits.js' ), true );
		wp_localize_script( 'sibooking-kits', 'sibookingKits', [
			'confirmDelete' => __( 'Delete this theme package? Content you already imported stays.', 'sales-igniter-rentals-bookings-lite' ),
			'needNote'      => __( 'Say where the images come from and that you may share them, or leave images out.', 'sales-igniter-rentals-bookings-lite' ),
		] );
	}

	/* ================================================================ screen */

	public function render() {
		if ( ! current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::ADMIN ) ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- navigation only
		$tab    = isset( $_GET['tab'] ) && 'export' === $_GET['tab'] ? 'export' : 'kits';
		$kit_id = isset( $_GET['kit'] ) ? sanitize_key( wp_unslash( $_GET['kit'] ) ) : '';
		$action = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		// phpcs:enable
		echo '<div class="wrap sib-kits-wrap"><h1 class="screen-reader-text">' . esc_html__( 'Theme Import / Export', 'sales-igniter-rentals-bookings-lite' ) . '</h1>';
		echo '<div class="sib-panel sib-kits">';
		echo '<div class="sib-titlerow"><h2>' . esc_html__( 'Theme Import / Export', 'sales-igniter-rentals-bookings-lite' ) . '</h2></div>';
		echo '<nav class="sib-tabs" aria-label="' . esc_attr__( 'Theme import and export', 'sales-igniter-rentals-bookings-lite' ) . '">';
		printf( '<a href="%s"%s>%s</a>', esc_url( self::url() ), 'kits' === $tab ? ' aria-current="page"' : '', esc_html__( 'Import Theme', 'sales-igniter-rentals-bookings-lite' ) );
		printf( '<a href="%s"%s>%s</a>', esc_url( self::url( [ 'tab' => 'export' ] ) ), 'export' === $tab ? ' aria-current="page"' : '', esc_html__( 'Export Theme', 'sales-igniter-rentals-bookings-lite' ) );
		echo '</nav><div class="sib-kits-body">';
		$this->notices();
		if ( 'export' === $tab ) {
			$this->render_export();
		} elseif ( $kit_id && 'remove' === $action ) {
			$this->render_remove( $kit_id );
		} elseif ( $kit_id ) {
			$this->render_import( $kit_id );
		} else {
			$this->render_list();
		}
		echo '</div></div></div>';
	}

	/** The message and report left by the last form post. */
	private function notices() {
		$key  = self::REPORT . get_current_user_id();
		$data = get_transient( $key );
		if ( ! is_array( $data ) ) {
			return;
		}
		delete_transient( $key );
		if ( ! empty( $data['message'] ) ) {
			printf(
				'<div class="sib-kits-msg sib-kits-msg--%s" role="status"><p>%s',
				esc_attr( ! empty( $data['error'] ) ? 'error' : 'ok' ),
				esc_html( (string) $data['message'] )
			);
			// where a WordPress theme or plugin zip goes instead (upload_error_link())
			if ( ! empty( $data['link']['url'] ) && ! empty( $data['link']['text'] ) ) {
				printf( ' <a href="%s">%s</a>', esc_url( (string) $data['link']['url'] ), esc_html( (string) $data['link']['text'] ) );
			}
			echo '</p></div>';
		}
		if ( ! empty( $data['report'] ) ) {
			$this->render_report( Report::from_array( $data['report'] ), (string) ( $data['title'] ?? '' ) );
		}
	}

	private function render_report( Report $r, $title ) {
		$counts = $r->counts();
		echo '<section class="sib-card sib-kits-report" aria-labelledby="sib-kits-report-h">';
		echo '<header><h3 id="sib-kits-report-h">' . esc_html( $title ? $title : __( 'What happened', 'sales-igniter-rentals-bookings-lite' ) ) . '</h3></header>';
		echo '<ul class="sib-kits-counts">';
		foreach ( $counts as $status => $n ) {
			printf( '<li><span class="sib-pill %s">%s</span> <strong>%d</strong></li>', esc_attr( self::pill_class( $status ) ), esc_html( Report::status_label( $status ) ), (int) $n );
		}
		echo '</ul>';
		echo '<div class="sib-kits-table-wrap"><table class="sib-kits-table"><thead><tr><th scope="col">' . esc_html__( 'Result', 'sales-igniter-rentals-bookings-lite' ) . '</th><th scope="col">' . esc_html__( 'Item', 'sales-igniter-rentals-bookings-lite' ) . '</th><th scope="col">' . esc_html__( 'Details', 'sales-igniter-rentals-bookings-lite' ) . '</th></tr></thead><tbody>';
		foreach ( $r->lines as $l ) {
			printf(
				'<tr><td><span class="sib-pill %s">%s</span></td><td><span class="sib-kits-type">%s</span> %s</td><td>%s</td></tr>',
				esc_attr( self::pill_class( $l['status'] ) ),
				esc_html( Report::status_label( $l['status'] ) ),
				esc_html( self::type_label( $l['type'] ) ),
				esc_html( $l['label'] ),
				esc_html( $l['detail'] )
			);
		}
		echo '</tbody></table></div></section>';
	}

	/** A report line's pill colour: the admin design system's sib-ok / sib-out / sib-bad (Ui\Format::pill()). */
	private static function pill_class( $status ) {
		switch ( $status ) {
			case Report::CREATED:
			case Report::APPLIED:
			case Report::UPDATED:
			case Report::RESTORED:
			case Report::REMOVED:
				return 'sib-ok';
			case Report::KEPT:
			case Report::SKIPPED:
				return 'sib-out';
			case Report::REFUSED:
			case Report::ERROR:
				return 'sib-bad';
		}
		return '';
	}

	private static function type_label( $type ) {
		$t = [
			'product'  => __( 'Product', 'sales-igniter-rentals-bookings-lite' ),
			'category' => __( 'Category', 'sales-igniter-rentals-bookings-lite' ),
			'image'    => __( 'Image', 'sales-igniter-rentals-bookings-lite' ),
			'page'     => __( 'Page', 'sales-igniter-rentals-bookings-lite' ),
			'pattern'  => __( 'Patterns', 'sales-igniter-rentals-bookings-lite' ),
			'presets'  => __( 'Settings', 'sales-igniter-rentals-bookings-lite' ),
			'setting'  => __( 'Settings', 'sales-igniter-rentals-bookings-lite' ),
			'theme'    => __( 'Theme styling', 'sales-igniter-rentals-bookings-lite' ),
			'font'     => __( 'Fonts', 'sales-igniter-rentals-bookings-lite' ),
			'step'     => __( 'Step', 'sales-igniter-rentals-bookings-lite' ),
			'kit'      => __( 'Theme package', 'sales-igniter-rentals-bookings-lite' ),
		];
		return $t[ $type ] ?? $type;
	}

	/** One line about the active WordPress theme and what an imported theme can do with it. */
	private function theme_line() {
		$theme = wp_get_theme();
		if ( AstraStyle::is_active() ) {
			/* translators: %s: theme name */
			$text = sprintf( __( 'Your WordPress theme is %s: an imported theme sets its colors and fonts (served from this site, never from Google). Works with Astra, Block themes, Kadence, Blocksy, GeneratePress, OceanWP, Storefront, Neve, and other WordPress themes.', 'sales-igniter-rentals-bookings-lite' ), $theme->get( 'Name' ) );
		} elseif ( BlockStyle::is_block_theme() ) {
			/* translators: %s: theme name */
			$text = sprintf( __( 'Your WordPress theme is %s, a block theme: an imported theme adds its style to Appearance → Editor → Styles, and can apply it for you. Works with Astra, Block themes, Kadence, Blocksy, GeneratePress, OceanWP, Storefront, Neve, and other WordPress themes.', 'sales-igniter-rentals-bookings-lite' ), $theme->get( 'Name' ) );
		} elseif ( 'generic' !== ThemeStyle::adapter_key() ) {
			/* translators: %s: theme name */
			$text = sprintf( __( 'Your WordPress theme is %s: an imported theme sets its colors, self-hosted fonts (never from Google), button shape and full-width homepage layout. Works with Astra, Block themes, Kadence, Blocksy, GeneratePress, OceanWP, Storefront, Neve, and other WordPress themes.', 'sales-igniter-rentals-bookings-lite' ), $theme->get( 'Name' ) );
		} else {
			/* translators: %s: theme name */
			$text = sprintf( __( 'Your WordPress theme is %s: an imported theme applies its colors, self-hosted fonts and full-width homepage styling automatically. Works with Astra, Block themes, Kadence, Blocksy, GeneratePress, OceanWP, Storefront, Neve, and other WordPress themes.', 'sales-igniter-rentals-bookings-lite' ), $theme->get( 'Name' ) );
		}
		echo '<p class="sib-kits-theme">' . esc_html( $text ) . '</p>';
	}

	/* ---------------------------------------------------------------- list */

	private function render_list() {
		echo '<div class="sib-kits-top"><div class="sib-kits-intro"><p>' . esc_html__( 'A rental theme starts your shop off for one kind of rental business: calendar settings in its words, sample categories and products with their rental settings, page sections, and colors and fonts for your WordPress theme. You choose what to import, re-importing never duplicates anything, and removing a theme only removes what you have not changed.', 'sales-igniter-rentals-bookings-lite' ) . '</p>';
		$this->theme_line();
		echo '</div>';

		// upload
		echo '<form class="sib-kits-upload" method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'sibooking_kit_upload' );
		echo '<input type="hidden" name="action" value="sibooking_kit_upload">';
		echo '<label for="sib-kit-zip">' . esc_html__( 'Add a theme (.zip)', 'sales-igniter-rentals-bookings-lite' ) . '</label> ';
		echo '<input type="file" id="sib-kit-zip" name="kit_zip" accept=".zip,application/zip" required> ';
		echo '<button type="submit" class="sib-btn sib-primary">' . esc_html__( 'Upload theme', 'sales-igniter-rentals-bookings-lite' ) . '</button>';
		echo '</form></div>';

		$kits = Library::all();
		if ( ! $kits ) {
			echo '<div class="sib-empty sib-kits-empty"><p><strong>' . esc_html__( 'No themes yet', 'sales-igniter-rentals-bookings-lite' ) . '</strong></p><p>' . esc_html__( 'Upload a theme zip above. Each theme is one kind of rental business: boats, stays, party rentals and so on.', 'sales-igniter-rentals-bookings-lite' ) . '</p></div>';
			return;
		}
		echo '<ul class="sib-kits-grid" role="list">';
		foreach ( $kits as $kit ) {
			$this->kit_card( $kit );
		}
		echo '</ul>';
	}

	private function kit_card( Kit $kit ) {
		$state    = Library::state( $kit->id() );
		$imported = ! empty( $state['version'] );
		$newer    = $imported && Schema::compare( $kit->version(), (string) $state['version'] ) > 0;
		$palette  = $kit->palette();
		echo '<li class="sib-card sib-kit">';
		echo '<div class="sib-kit-swatches" aria-hidden="true">';
		foreach ( [ 'primary', 'accent', 'ink', 'ground' ] as $role ) {
			if ( ! empty( $palette[ $role ] ) ) {
				printf( '<span style="background:%s"></span>', esc_attr( $palette[ $role ] ) );
			}
		}
		echo '</div>';
		echo '<div class="sib-kit-body">';
		printf( '<h3>%s</h3>', esc_html( $kit->name() ) );
		echo '<p class="sib-kit-meta">';
		/* translators: %s: version number */
		printf( '<span>%s</span>', esc_html( sprintf( __( 'Version %s', 'sales-igniter-rentals-bookings-lite' ), $kit->version() ) ) );
		// the state pill in the admin's own colours, as Ui\Format::pill() draws them (W39 of the filming triage:
		// "Imported" was drawn in the same grey as "Not imported": its old class had no style)
		if ( $imported && $newer ) {
			echo ' <span class="sib-pill sib-out"><i></i>' . esc_html__( 'Update available', 'sales-igniter-rentals-bookings-lite' ) . '</span>';
		} elseif ( $imported ) {
			echo ' <span class="sib-pill sib-ok"><i></i>' . esc_html__( 'Imported', 'sales-igniter-rentals-bookings-lite' ) . '</span>';
		} else {
			echo ' <span class="sib-pill">' . esc_html__( 'Not imported', 'sales-igniter-rentals-bookings-lite' ) . '</span>';
		}
		echo '</p>';
		if ( $kit->description() ) {
			printf( '<p>%s</p>', esc_html( $kit->description() ) );
		}
		printf(
			'<p class="sib-kit-counts">%s · %s</p>',
			/* translators: %d: number of products */
			esc_html( sprintf( _n( '%d sample product', '%d sample products', count( $kit->products() ), 'sales-igniter-rentals-bookings-lite' ), count( $kit->products() ) ) ),
			/* translators: %d: number of block patterns */
			esc_html( sprintf( _n( '%d page section', '%d page sections', count( $kit->patterns() ), 'sales-igniter-rentals-bookings-lite' ), count( $kit->patterns() ) ) )
		);
		echo '</div><div class="sib-kit-actions">';
		printf( '<a class="sib-btn sib-primary" href="%s">%s</a>', esc_url( self::url( [ 'kit' => $kit->id() ] ) ), esc_html( $imported ? ( $newer ? __( 'Update…', 'sales-igniter-rentals-bookings-lite' ) : __( 'Import again…', 'sales-igniter-rentals-bookings-lite' ) ) : __( 'Import…', 'sales-igniter-rentals-bookings-lite' ) ) );
		// the buttons that fit the card's state: a theme with content on this site removes that content; one without
		// can have its package deleted. Deleting the package of an imported theme would take its card, and with it the
		// way to remove what it imported, off this screen.
		if ( $imported || Tracker::posts( $kit->id() ) ) {
			printf( '<a class="sib-btn sib-danger" href="%s">%s</a>', esc_url( self::url( [ 'kit' => $kit->id(), 'do' => 'remove' ] ) ), esc_html__( 'Remove theme content…', 'sales-igniter-rentals-bookings-lite' ) );
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sib-kit-delete">';
			wp_nonce_field( 'sibooking_kit_delete' );
			printf( '<input type="hidden" name="action" value="sibooking_kit_delete"><input type="hidden" name="kit" value="%s">', esc_attr( $kit->id() ) );
			printf( '<button type="submit" class="sib-btn sib-quiet" data-sib-confirm="delete">%s</button>', esc_html__( 'Delete package', 'sales-igniter-rentals-bookings-lite' ) );
			echo '</form>';
		}
		echo '</div></li>';
	}

	/* ---------------------------------------------------------------- import form */

	private function render_import( $kit_id ) {
		$kit = Library::get( $kit_id );
		if ( ! $kit ) {
			echo '<p>' . esc_html__( 'That theme is not installed.', 'sales-igniter-rentals-bookings-lite' ) . '</p>';
			return;
		}
		$steps = Importer::available_steps( $kit );
		$state = Library::state( $kit->id() );
		printf( '<p><a href="%s">&larr; %s</a></p>', esc_url( self::url() ), esc_html__( 'All themes', 'sales-igniter-rentals-bookings-lite' ) );
		/* translators: %s: kit name */
		printf( '<h3 class="sib-kits-h">%s</h3>', esc_html( sprintf( __( 'Import %s', 'sales-igniter-rentals-bookings-lite' ), $kit->name() ) ) );
		if ( ! empty( $state['version'] ) ) {
			/* translators: %s: version */
			echo '<p class="sib-kits-note">' . esc_html( sprintf( __( 'Version %s was imported before. Importing again updates only what you have not changed, and lists everything else.', 'sales-igniter-rentals-bookings-lite' ), $state['version'] ) ) . '</p>';
		}
		foreach ( $kit->requirement_errors() as $err ) {
			echo '<div class="sib-kits-msg sib-kits-msg--error"><p>' . esc_html( $err ) . '</p></div>';
		}
		$this->theme_line();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sib-kits-form">';
		wp_nonce_field( 'sibooking_kit_import' );
		printf( '<input type="hidden" name="action" value="sibooking_kit_import"><input type="hidden" name="kit" value="%s">', esc_attr( $kit->id() ) );
		echo '<fieldset><legend>' . esc_html__( 'What to import', 'sales-igniter-rentals-bookings-lite' ) . '</legend><ul class="sib-kits-steps">';
		$help = [
			'presets'      => __( 'Colors and labels of the date picker, in this industry\'s words.', 'sales-igniter-rentals-bookings-lite' ),
			'content'      => sprintf(
				/* translators: 1: "3 categories", 2: "7 sample products" */
				__( '%1$s and %2$s with prices and rental settings, and their photos.', 'sales-igniter-rentals-bookings-lite' ),
				/* translators: %d: number of product categories */
				sprintf( _n( '%d category', '%d categories', count( $kit->categories() ), 'sales-igniter-rentals-bookings-lite' ), count( $kit->categories() ) ),
				/* translators: %d: number of products */
				sprintf( _n( '%d sample product', '%d sample products', count( $kit->products() ), 'sales-igniter-rentals-bookings-lite' ), count( $kit->products() ) )
			),
			'patterns'     => __( 'Homepage and section patterns in the block inserter, under "Rental theme sections". Works with any WordPress theme.', 'sales-igniter-rentals-bookings-lite' ),
			'homepage'     => __( 'A page built from the homepage pattern, ready to edit.', 'sales-igniter-rentals-bookings-lite' ),
			'astra'        => __( 'Astra\'s nine colors, heading and body fonts and button shape. Free Astra settings only.', 'sales-igniter-rentals-bookings-lite' ),
			'styles'       => __( 'Adds the theme\'s colors and fonts as a style you can pick in Appearance → Editor → Styles.', 'sales-igniter-rentals-bookings-lite' ),
			'styles_apply' => __( 'Switches your site to that style now. You can undo it in Styles → Revisions, or by removing the theme\'s content.', 'sales-igniter-rentals-bookings-lite' ),
			'theme_style'  => __( 'Applies the rental theme\'s palette, self-hosted fonts and button shape to your WordPress theme (Kadence, Blocksy, GeneratePress, OceanWP, Storefront, Neve, or any classic theme).', 'sales-igniter-rentals-bookings-lite' ),
		];
		foreach ( $steps as $step => $s ) {
			$id = 'sib-kit-step-' . $step;
			printf(
				'<li class="%s"><input type="checkbox" id="%s" name="steps[]" value="%s"%s%s> <label for="%s"><strong>%s</strong> <span>%s</span>%s</label>',
				esc_attr( $s['available'] ? '' : 'is-off' ),
				esc_attr( $id ),
				esc_attr( $step ),
				checked( $s['available'] && $s['default'], true, false ),
				disabled( ! $s['available'], true, false ),
				esc_attr( $id ),
				esc_html( Importer::step_label( $step ) ),
				esc_html( $help[ $step ] ?? '' ),
				$s['available'] || '' === $s['why'] ? '' : ' <em>' . esc_html( $s['why'] ) . '</em>'
			);
			if ( 'homepage' === $step && $s['available'] ) {
				echo '<div class="sib-kits-sub"><input type="checkbox" id="sib-kit-front" name="front_page" value="1"> <label for="sib-kit-front">' . esc_html__( 'Also make it my homepage (Settings → Reading)', 'sales-igniter-rentals-bookings-lite' ) . '</label></div>';
			}
			echo '</li>';
		}
		echo '</ul></fieldset>';
		echo '<p class="sib-kits-field"><label for="sib-kit-shop">' . esc_html__( 'Shop name used in the page sections', 'sales-igniter-rentals-bookings-lite' ) . '</label> ';
		printf( '<input type="text" id="sib-kit-shop" name="shop_name" value="%s" class="regular-text"></p>', esc_attr( $kit->shop_name() ) );
		echo '<div class="sib-savebar"><button type="submit" class="sib-btn sib-primary">' . esc_html__( 'Import theme', 'sales-igniter-rentals-bookings-lite' ) . '</button>';
		printf( ' <a class="sib-btn sib-quiet" href="%s">%s</a></div>', esc_url( self::url() ), esc_html__( 'Cancel', 'sales-igniter-rentals-bookings-lite' ) );
		echo '</form>';
		$this->licences( $kit );
	}

	/** The theme's image and font licences, before anything is imported. */
	private function licences( Kit $kit ) {
		$lic = (array) ( $kit->data['licenses'] ?? [] );
		if ( ! $lic ) {
			return;
		}
		echo '<details class="sib-kits-licences"><summary>' . esc_html__( 'Image and font licenses', 'sales-igniter-rentals-bookings-lite' ) . '</summary><ul>';
		foreach ( $lic as $file => $e ) {
			printf( '<li><code>%s</code> — %s <span class="sib-muted">%s</span></li>', esc_html( (string) $file ), esc_html( (string) ( $e['source'] ?? '' ) ), esc_html( (string) ( $e['license'] ?? '' ) ) );
		}
		echo '</ul></details>';
	}

	/* ---------------------------------------------------------------- remove confirm */

	private function render_remove( $kit_id ) {
		$state = Library::state( $kit_id );
		$name  = (string) ( $state['name'] ?? $kit_id );
		$kit   = Library::get( $kit_id );
		if ( $kit ) {
			$name = $kit->name();
		}
		printf( '<p><a href="%s">&larr; %s</a></p>', esc_url( self::url() ), esc_html__( 'All themes', 'sales-igniter-rentals-bookings-lite' ) );
		/* translators: %s: kit name */
		printf( '<h3 class="sib-kits-h">%s</h3>', esc_html( sprintf( __( 'Remove the content of %s?', 'sales-igniter-rentals-bookings-lite' ), $name ) ) );
		$counts = [
			'product'    => count( Tracker::posts( $kit_id, 'product' ) ),
			'page'       => count( Tracker::posts( $kit_id, 'page' ) ),
			'attachment' => count( Tracker::posts( $kit_id, 'attachment' ) ),
			'category'   => count( Tracker::terms( $kit_id ) ),
		];
		echo '<p>' . esc_html( sprintf(
			/* translators: 1: products, 2: pages, 3: images, 4: categories */
			__( 'The theme added %1$d products, %2$d pages, %3$d images and %4$d categories to this site.', 'sales-igniter-rentals-bookings-lite' ),
			$counts['product'],
			$counts['page'],
			$counts['attachment'],
			$counts['category']
		) ) . '</p>';
		echo '<ul class="sib-kits-list"><li>' . esc_html__( 'Only what you have not edited since the import is deleted; everything else stays and is listed.', 'sales-igniter-rentals-bookings-lite' ) . '</li>';
		echo '<li>' . esc_html__( 'Products with orders or bookings always stay.', 'sales-igniter-rentals-bookings-lite' ) . '</li>';
		echo '<li>' . esc_html__( 'Calendar and theme settings go back to what they were, unless you changed them since.', 'sales-igniter-rentals-bookings-lite' ) . '</li></ul>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'sibooking_kit_remove' );
		printf( '<input type="hidden" name="action" value="sibooking_kit_remove"><input type="hidden" name="kit" value="%s">', esc_attr( $kit_id ) );
		echo '<div class="sib-savebar"><button type="submit" class="sib-btn sib-danger">' . esc_html__( 'Remove theme content', 'sales-igniter-rentals-bookings-lite' ) . '</button>';
		printf( ' <a class="sib-btn sib-quiet" href="%s">%s</a></div>', esc_url( self::url() ), esc_html__( 'Cancel', 'sales-igniter-rentals-bookings-lite' ) );
		echo '</form>';
	}

	/* ---------------------------------------------------------------- export */

	private function render_export() {
		echo '<div class="sib-kits-intro"><p>' . esc_html__( 'Save this shop\'s set-up as a theme you can import on another site: the Calendar Styler settings, your WordPress theme\'s colors and fonts, and the products of the categories you choose with their rental settings.', 'sales-igniter-rentals-bookings-lite' ) . '</p>';
		$this->theme_line();
		echo '</div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sib-kits-form" id="sib-kits-export">';
		wp_nonce_field( 'sibooking_kit_export' );
		echo '<input type="hidden" name="action" value="sibooking_kit_export">';
		$field = static function ( $id, $label, $value, $help = '' ) {
			printf(
				'<p class="sib-kits-field"><label for="%1$s">%2$s</label> <input type="text" id="%1$s" name="%3$s" value="%4$s" class="regular-text">%5$s</p>',
				esc_attr( 'sib-exp-' . $id ),
				esc_html( $label ),
				esc_attr( $id ),
				esc_attr( $value ),
				$help ? ' <span class="description">' . esc_html( $help ) . '</span>' : ''
			);
		};
		$field( 'name', __( 'Theme name', 'sales-igniter-rentals-bookings-lite' ), get_bloginfo( 'name' ) );
		$field( 'id', __( 'Theme id', 'sales-igniter-rentals-bookings-lite' ), sanitize_title( get_bloginfo( 'name' ) ), __( 'Lowercase letters, digits and hyphens.', 'sales-igniter-rentals-bookings-lite' ) );
		$field( 'version', __( 'Version', 'sales-igniter-rentals-bookings-lite' ), '1.0.0' );
		$field( 'shop_name', __( 'Shop name for page sections', 'sales-igniter-rentals-bookings-lite' ), get_bloginfo( 'name' ) );

		echo '<fieldset><legend>' . esc_html__( 'Include', 'sales-igniter-rentals-bookings-lite' ) . '</legend><ul class="sib-kits-steps">';
		echo '<li><input type="checkbox" id="sib-exp-presets" name="presets" value="1" checked> <label for="sib-exp-presets"><strong>' . esc_html__( 'Calendar settings', 'sales-igniter-rentals-bookings-lite' ) . '</strong></label></li>';
		echo '<li><input type="checkbox" id="sib-exp-theme" name="theme" value="1" checked> <label for="sib-exp-theme"><strong>' . esc_html__( 'WordPress theme colors and fonts', 'sales-igniter-rentals-bookings-lite' ) . '</strong> <span>' . esc_html( AstraStyle::is_active() ? __( 'As astra.json.', 'sales-igniter-rentals-bookings-lite' ) : ( BlockStyle::is_block_theme() ? __( 'As a block theme style (style.json).', 'sales-igniter-rentals-bookings-lite' ) : __( 'Nothing to export for this WordPress theme.', 'sales-igniter-rentals-bookings-lite' ) ) ) . '</span></label></li>';
		echo '</ul></fieldset>';

		$cats = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => true ] );
		echo '<fieldset><legend>' . esc_html__( 'Products from these categories', 'sales-igniter-rentals-bookings-lite' ) . '</legend>';
		if ( is_array( $cats ) && $cats ) {
			echo '<ul class="sib-kits-cats">';
			foreach ( $cats as $c ) {
				printf( '<li><input type="checkbox" id="sib-exp-cat-%1$d" name="categories[]" value="%2$s"> <label for="sib-exp-cat-%1$d">%3$s <span class="sib-muted">(%4$d)</span></label></li>', (int) $c->term_id, esc_attr( $c->slug ), esc_html( $c->name ), (int) $c->count );
			}
			echo '</ul>';
		}
		/* translators: %d: maximum number of products */
		echo '<p class="description">' . esc_html( sprintf( __( 'At most %d products.', 'sales-igniter-rentals-bookings-lite' ), Exporter::MAX_PRODUCTS ) ) . '</p></fieldset>';

		echo '<fieldset><legend>' . esc_html__( 'Product photos', 'sales-igniter-rentals-bookings-lite' ) . '</legend>';
		echo '<p><input type="checkbox" id="sib-exp-images" name="images" value="1"> <label for="sib-exp-images">' . esc_html__( 'Include the product photos', 'sales-igniter-rentals-bookings-lite' ) . '</label></p>';
		echo '<p class="sib-kits-field"><label for="sib-exp-note">' . esc_html__( 'Where the photos come from, and that you may share them', 'sales-igniter-rentals-bookings-lite' ) . '</label><br><textarea id="sib-exp-note" name="licence_note" rows="2" class="large-text" placeholder="' . esc_attr__( 'e.g. Our own photos, free to reuse', 'sales-igniter-rentals-bookings-lite' ) . '"></textarea></p>';
		echo '<p class="description">' . esc_html__( 'A theme may only carry images you are allowed to give away. Without this note the products are exported without photos, and an importing site refuses any image that has no license entry.', 'sales-igniter-rentals-bookings-lite' ) . '</p></fieldset>';

		$pages = get_pages( [ 'post_status' => 'publish', 'number' => 200 ] );
		echo '<p class="sib-kits-field"><label for="sib-exp-home">' . esc_html__( 'Homepage pattern from a page (optional)', 'sales-igniter-rentals-bookings-lite' ) . '</label> <select id="sib-exp-home" name="homepage_page"><option value="">' . esc_html__( 'None', 'sales-igniter-rentals-bookings-lite' ) . '</option>';
		foreach ( (array) $pages as $p ) {
			printf( '<option value="%d">%s</option>', (int) $p->ID, esc_html( $p->post_title ) );
		}
		echo '</select></p>';
		echo '<div class="sib-savebar"><button type="submit" class="sib-btn sib-primary">' . esc_html__( 'Download theme (.zip)', 'sales-igniter-rentals-bookings-lite' ) . '</button></div>';
		echo '</form>';
	}

	/* ================================================================ handlers */

	/** Stop here unless the user may run the Theme Import / Export screen. The nonce is checked by each handler first. */
	private function allowed() {
		if ( ! current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::ADMIN ) ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'sales-igniter-rentals-bookings-lite' ), 403 );
		}
	}

	private function done( array $data, array $args = [] ) {
		set_transient( self::REPORT . get_current_user_id(), $data, 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	public function handle_upload() {
		check_admin_referer( 'sibooking_kit_upload' );
		$this->allowed();
		$tmp   = isset( $_FILES['kit_zip']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['kit_zip']['tmp_name'] ) ) : '';
		$name  = isset( $_FILES['kit_zip']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['kit_zip']['name'] ) ) : '';
		$error = isset( $_FILES['kit_zip']['error'] ) ? absint( $_FILES['kit_zip']['error'] ) : UPLOAD_ERR_NO_FILE;
		if ( UPLOAD_ERR_OK !== $error || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			$this->done( [ 'message' => __( 'The file did not arrive. Choose a theme zip and try again.', 'sales-igniter-rentals-bookings-lite' ), 'error' => true ] );
		}
		if ( 'zip' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
			$this->done( [ 'message' => __( 'A theme is a .zip file.', 'sales-igniter-rentals-bookings-lite' ), 'error' => true ] );
		}
		$kit = Library::install_zip( $tmp );
		if ( is_wp_error( $kit ) ) {
			$this->done( [ 'message' => $kit->get_error_message(), 'error' => true, 'link' => self::upload_error_link( $kit ) ] );
		}
		/* translators: 1: kit name, 2: version */
		$this->done( [ 'message' => sprintf( __( '%1$s %2$s is ready to import.', 'sales-igniter-rentals-bookings-lite' ), $kit->name(), $kit->version() ) ], [ 'kit' => $kit->id() ] );
	}

	/**
	 * The link under an upload's error: a WordPress theme or plugin zip goes to WordPress's own upload
	 * screen, for a user who may upload there. [] for every other error.
	 *
	 * @return array{url?: string, text?: string}
	 */
	public static function upload_error_link( \WP_Error $error ) {
		$code = $error->get_error_code();
		if ( Library::WP_THEME === $code && current_user_can( 'upload_themes' ) ) {
			return [
				'url'  => self_admin_url( 'theme-install.php' ),
				'text' => __( 'Go to Add Theme', 'sales-igniter-rentals-bookings-lite' ),
			];
		}
		if ( Library::WP_PLUGIN === $code && current_user_can( 'upload_plugins' ) ) {
			return [
				'url'  => self_admin_url( 'plugin-install.php?tab=upload' ),
				'text' => __( 'Go to Upload Plugin', 'sales-igniter-rentals-bookings-lite' ),
			];
		}
		return [];
	}

	public function handle_import() {
		check_admin_referer( 'sibooking_kit_import' );
		$this->allowed();
		$id  = isset( $_POST['kit'] ) ? sanitize_key( wp_unslash( $_POST['kit'] ) ) : '';
		$kit = Library::get( $id );
		if ( ! $kit ) {
			$this->done( [ 'message' => __( 'That theme is not installed.', 'sales-igniter-rentals-bookings-lite' ), 'error' => true ] );
		}
		$steps  = isset( $_POST['steps'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['steps'] ) ) : [];
		$opts   = [
			'shop_name'  => isset( $_POST['shop_name'] ) ? sanitize_text_field( wp_unslash( $_POST['shop_name'] ) ) : '',
			'front_page' => ! empty( $_POST['front_page'] ) && in_array( 'homepage', $steps, true ),
		];
		$report = ( new Importer( $kit, $opts ) )->run( $steps );
		$this->done( [
			'message' => $report->has_errors() ? __( 'The import finished with errors; see below.', 'sales-igniter-rentals-bookings-lite' ) : __( 'Theme imported.', 'sales-igniter-rentals-bookings-lite' ),
			'error'   => $report->has_errors(),
			'report'  => $report->to_array(),
			/* translators: %s: kit name */
			'title'   => sprintf( __( 'Importing %s', 'sales-igniter-rentals-bookings-lite' ), $kit->name() ),
		] );
	}

	public function handle_remove() {
		check_admin_referer( 'sibooking_kit_remove' );
		$this->allowed();
		$id     = isset( $_POST['kit'] ) ? sanitize_key( wp_unslash( $_POST['kit'] ) ) : '';
		$report = ( new Remover( $id ) )->run();
		$this->done( [
			'message' => __( 'Theme content removed where you had not changed it.', 'sales-igniter-rentals-bookings-lite' ),
			'report'  => $report->to_array(),
			'title'   => __( 'Removing theme content', 'sales-igniter-rentals-bookings-lite' ),
		] );
	}

	public function handle_delete() {
		check_admin_referer( 'sibooking_kit_delete' );
		$this->allowed();
		$id = isset( $_POST['kit'] ) ? sanitize_key( wp_unslash( $_POST['kit'] ) ) : '';
		Library::delete_package( $id );
		$this->done( [ 'message' => __( 'Theme package deleted. Anything you imported from it stays.', 'sales-igniter-rentals-bookings-lite' ) ] );
	}

	public function handle_export() {
		check_admin_referer( 'sibooking_kit_export' );
		$this->allowed();
		$o   = [
			'id'            => isset( $_POST['id'] ) ? sanitize_title( wp_unslash( $_POST['id'] ) ) : '',
			'name'          => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'version'       => isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '1.0.0',
			'shop_name'     => isset( $_POST['shop_name'] ) ? sanitize_text_field( wp_unslash( $_POST['shop_name'] ) ) : '',
			'presets'       => ! empty( $_POST['presets'] ),
			'theme'         => ! empty( $_POST['theme'] ),
			'categories'    => isset( $_POST['categories'] ) ? array_map( 'sanitize_title', (array) wp_unslash( $_POST['categories'] ) ) : [],
			'images'        => ! empty( $_POST['images'] ),
			'licence_note'  => isset( $_POST['licence_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['licence_note'] ) ) : '',
			'homepage_page' => isset( $_POST['homepage_page'] ) ? absint( $_POST['homepage_page'] ) : 0,
		];
		$dir = Exporter::build( $o );
		if ( is_wp_error( $dir ) ) {
			$this->done( [ 'message' => $dir->get_error_message(), 'error' => true ], [ 'tab' => 'export' ] );
		}
		$zip = Exporter::zip( $dir );
		Library::rrmdir( $dir );
		if ( is_wp_error( $zip ) ) {
			$this->done( [ 'message' => $zip->get_error_message(), 'error' => true ], [ 'tab' => 'export' ] );
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( basename( $zip ) ) . '"' );
		header( 'Content-Length: ' . (string) filesize( $zip ) );
		// the zip this request just wrote, streamed as the download and then removed
		( new \SplFileObject( $zip, 'rb' ) )->fpassthru();
		Files::delete( $zip );
		exit;
	}
}
