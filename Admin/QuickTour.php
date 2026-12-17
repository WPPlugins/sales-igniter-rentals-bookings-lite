<?php

namespace Sibooking\Admin;

use Sibooking\Model\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Quick Tour: short, dismissible highlight boxes, with the calendar mascot, on the main Rentals screens.
 *
 * - Starts once, for a user who can configure the store, after the plugin is first installed (the activation sets
 *   FIRST_RUN; an update never does). Each screen shows 1 to 4 highlights; Next on the last one opens the next screen.
 * - It only dims the page: nothing is blocked, every control stays clickable. "End tour" is always on the box, Esc ends
 *   it too, and an ended tour never comes back by itself ("Take the tour again" in the Rentals navigation starts it).
 * - Admin screens only, never the storefront. It sends nothing anywhere: what a user has seen is a single user meta row
 *   (or, where a site asks for it with the config filter, the browser's localStorage).
 * - The screens and their highlights are a list (screens()); the add-ons add theirs through the same filter, and a
 *   site can replace the whole list.
 *
 * The highlight boxes themselves are Assets/admin/js/sibooking-quick-tour.js and its stylesheet.
 */
class QuickTour {

	/** Option set once by the first activation: a new install gets the tour, an update never does. */
	const FIRST_RUN = 'sibooking_quick_tour_first_run';
	/** User meta: [ 'active' => bool, 'ended' => bool, 'seen' => string[] ]. */
	const META = 'sibooking_quick_tour';
	/** admin-ajax action and nonce. */
	const ACTION = 'sibooking_quick_tour';
	/** Most highlights on one screen. */
	const MAX_STEPS = 4;

	/** @var array<string, array>|null the screens of this request, worked out once */
	private static $screens = null;

	public function init() {
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'ajax' ] );
	}

	/** Called by the activation: the first time only, a new install is marked for the tour. */
	public static function mark_first_run() {
		add_option( self::FIRST_RUN, '1', '', false );
	}

	/* ---------------------------------------------------------------- who and where */

	/**
	 * Whether the tour is offered to the current user on this request: an admin screen (never an AJAX call or a frame),
	 * a user who can configure the store.
	 */
	public static function available() {
		if ( ! is_admin() || wp_doing_ajax() || ( defined( 'IFRAME_REQUEST' ) && IFRAME_REQUEST ) ) {
			return false;
		}
		if ( ! current_user_can( Capabilities::cap( Capabilities::CONFIGURE ) ) ) {
			return false;
		}
		/**
		 * Whether the Quick Tour is offered on this request.
		 *
		 * @since 1.0.35
		 *
		 * @param bool $enabled true by default for a user who can configure the store
		 */
		return (bool) apply_filters( 'sibooking_quick_tour_enabled', true );
	}

	/**
	 * Where state is kept: 'user' (user meta, through admin-ajax) or 'browser' (localStorage, for a site where every
	 * visitor shares one account).
	 *
	 * @return array{storage:string, auto:bool, hold:string, key:string}
	 */
	public static function config() {
		$cfg = [
			'storage' => 'user',
			'auto'    => true,
			'hold'    => '',
			'key'     => 'sibQuickTour',
		];
		/**
		 * The Quick Tour's settings.
		 *
		 * - storage: 'user' keeps what a user has seen in user meta; 'browser' keeps it in the browser's localStorage.
		 * - auto: with 'browser' storage, whether the tour starts by itself for a visitor who has not ended it (with 'user'
		 *   storage the first install decides).
		 * - hold: a CSS selector; while that element is on the page and visible, the tour waits for it to close.
		 * - key: the localStorage key (browser storage).
		 *
		 * @since 1.0.35
		 *
		 * @param array $cfg storage, auto, hold, key
		 */
		$cfg = apply_filters( 'sibooking_quick_tour_config', $cfg );
		$cfg = is_array( $cfg ) ? $cfg : [];
		return [
			'storage' => isset( $cfg['storage'] ) && 'browser' === $cfg['storage'] ? 'browser' : 'user',
			'auto'    => ! isset( $cfg['auto'] ) || (bool) $cfg['auto'],
			'hold'    => isset( $cfg['hold'] ) ? (string) $cfg['hold'] : '',
			'key'     => isset( $cfg['key'] ) && '' !== (string) $cfg['key'] ? preg_replace( '/[^A-Za-z0-9_:.-]/', '', (string) $cfg['key'] ) : 'sibQuickTour',
		];
	}

	/* ---------------------------------------------------------------- the screens */

	/**
	 * The tour's screens, in order. Each: id; label; url (admin URL, how Next gets there); match (page: the ?page= value,
	 * or pagenow + post_type for an edit screen); steps (up to four: target = a CSS selector, title, body, optional
	 * open = a selector to click first, so a hidden panel is on show).
	 *
	 * @return array<string, array>
	 */
	public static function screens() {
		if ( null !== self::$screens ) {
			return self::$screens;
		}
		$screens = [
			'rentals' => [
				'label' => __( 'Rentals', 'sales-igniter-rentals-bookings-lite' ),
				'url'   => admin_url( 'admin.php?page=sibooking-inventory-report' ),
				'match' => [ 'page' => 'sibooking-inventory-report' ],
				'steps' => [
					[
						'target' => '.sib-panel .sib-seg',
						'title'  => __( 'See stock day by day', 'sales-igniter-rentals-bookings-lite' ),
						'body'   => __( 'Pick 7, 14 or 30 days to see how much of each rental is booked.', 'sales-igniter-rentals-bookings-lite' ),
					],
					[
						'target' => '.sib-panel .sib-summary',
						'title'  => __( 'Today in numbers', 'sales-igniter-rentals-bookings-lite' ),
						'body'   => __( 'Units out today and products fully booked, at a glance. It fills in as bookings come.', 'sales-igniter-rentals-bookings-lite' ),
					],
					[
						'target' => '.sib-panel table thead',
						'title'  => __( 'One row per rental product', 'sales-igniter-rentals-bookings-lite' ),
						'body'   => __( 'Each column is a day. A busy day shows how many units are booked.', 'sales-igniter-rentals-bookings-lite' ),
					],
				],
			],
			'product' => [
				'label' => __( 'Add a rental product', 'sales-igniter-rentals-bookings-lite' ),
				'url'   => admin_url( 'post-new.php?post_type=product' ),
				'match' => [ 'pagenow' => [ 'post.php', 'post-new.php' ], 'post_type' => 'product' ],
				'steps' => [
					[
						'target' => '#acf-group_61d28753aedd5 .postbox-header',
						'title'  => __( 'Make a product rentable', 'sales-igniter-rentals-bookings-lite' ),
						'body'   => __( 'Add a product as usual, then use the Rentals & Bookings box to set how it is booked.', 'sales-igniter-rentals-bookings-lite' ),
					],
					[
						'target' => '#acf-group_61d28753aedd5 .acf-tab-button[data-key="field_61d2888df0c1e"]',
						'open'   => '#acf-group_61d28753aedd5 .acf-tab-button[data-key="field_61d2888df0c1e"]',
						'title'  => __( 'The Pricing tab', 'sales-igniter-rentals-bookings-lite' ),
						'body'   => __( 'Set the price per hour, day or week here.', 'sales-igniter-rentals-bookings-lite' ),
					],
					[
						'target' => '#acf-group_61d28753aedd5 .acf-tab-button[data-key="field_61d2a25688b99"]',
						'open'   => '#acf-group_61d28753aedd5 .acf-tab-button[data-key="field_61d2a25688b99"]',
						'title'  => __( 'Calendar rules', 'sales-igniter-rentals-bookings-lite' ),
						'body'   => __( 'Set the shortest and longest rental, closed days and the time between bookings.', 'sales-igniter-rentals-bookings-lite' ),
					],
				],
			],
			'calendar' => [
				'label' => __( 'Calendar', 'sales-igniter-rentals-bookings-lite' ),
				'url'   => admin_url( 'admin.php?page=sibooking-calendar-report' ),
				'match' => [ 'page' => 'sibooking-calendar-report' ],
				'steps' => [
					[
						'target' => '.sib-stepper',
						'title'  => __( 'Pick the month', 'sales-igniter-rentals-bookings-lite' ),
						'body'   => __( 'Step back and forward, or jump to today.', 'sales-igniter-rentals-bookings-lite' ),
					],
					[
						'target' => '#sib-cal-view',
						'title'  => __( 'Two ways to look', 'sales-igniter-rentals-bookings-lite' ),
						'body'   => __( 'Out / In counts what goes out and comes back each day. By order shows every booking as a bar.', 'sales-igniter-rentals-bookings-lite' ),
					],
					[
						'target' => '.fc-day-today',
						'title'  => __( 'Click a day', 'sales-igniter-rentals-bookings-lite' ),
						'body'   => __( 'Click a day, Out or In to list its orders.', 'sales-igniter-rentals-bookings-lite' ),
					],
				],
			],
			'bookings' => [
				'label' => __( 'Bookings', 'sales-igniter-rentals-bookings-lite' ),
				'url'   => admin_url( 'admin.php?page=sibooking-bookings' ),
				'match' => [ 'page' => 'sibooking-bookings' ],
				'steps' => [
					[
						'target' => '.sib-panel .sib-seg',
						'title'  => __( 'Filter by state', 'sales-igniter-rentals-bookings-lite' ),
						'body'   => __( 'Upcoming, Out, Overdue or Returned: one click.', 'sales-igniter-rentals-bookings-lite' ),
					],
					[
						'target' => '.sib-panel table.wp-list-table tbody tr:first-child',
						'title'  => __( 'One booking', 'sales-igniter-rentals-bookings-lite' ),
						'body'   => __( 'Dates, product, order and state. Open it to edit.', 'sales-igniter-rentals-bookings-lite' ),
					],
					[
						'target' => '.sib-panel .sib-btn.sib-primary',
						'title'  => __( 'Add a booking', 'sales-igniter-rentals-bookings-lite' ),
						'body'   => __( 'Book a customer by hand, for a phone or walk-in order.', 'sales-igniter-rentals-bookings-lite' ),
					],
				],
			],
			'settings' => [
				'label' => __( 'Settings', 'sales-igniter-rentals-bookings-lite' ),
				'url'   => admin_url( 'admin.php?page=sibooking-settings' ),
				'match' => [ 'page' => 'sibooking-settings' ],
				'steps' => [
					[
						'target' => '.sib-scol',
						'title'  => __( 'Settings by section', 'sales-igniter-rentals-bookings-lite' ),
						'body'   => __( 'Calendar, inventory rules, emails and more. The defaults work, so change only what you need.', 'sales-igniter-rentals-bookings-lite' ),
					],
					[
						'target' => '.sib-ss',
						'title'  => __( 'Search settings', 'sales-igniter-rentals-bookings-lite' ),
						'body'   => __( 'Type a word to find a setting on any section.', 'sales-igniter-rentals-bookings-lite' ),
					],
				],
			],
		];

		/**
		 * The Quick Tour's screens, in tour order: id => [ label, url, match, steps ]. An add-on adds its own; a site can
		 * replace the list. A step whose target is not on the page is skipped, and a screen keeps its first four steps.
		 *
		 * @since 1.0.35
		 *
		 * @param array<string, array> $screens
		 */
		$screens = apply_filters( 'sibooking_quick_tour_screens', $screens );
		$clean   = [];
		foreach ( is_array( $screens ) ? $screens : [] as $id => $s ) {
			$id = sanitize_key( (string) $id );
			if ( '' === $id || ! is_array( $s ) || empty( $s['steps'] ) || ! is_array( $s['steps'] ) ) {
				continue;
			}
			$steps = [];
			foreach ( $s['steps'] as $step ) {
				if ( ! is_array( $step ) || empty( $step['target'] ) ) {
					continue;
				}
				$steps[] = [
					'target' => (string) $step['target'],
					'open'   => isset( $step['open'] ) ? (string) $step['open'] : '',
					'title'  => isset( $step['title'] ) ? (string) $step['title'] : '',
					'body'   => isset( $step['body'] ) ? (string) $step['body'] : '',
				];
			}
			if ( ! $steps ) {
				continue;
			}
			$clean[ $id ] = [
				'label' => isset( $s['label'] ) ? (string) $s['label'] : $id,
				'url'   => isset( $s['url'] ) ? (string) $s['url'] : '',
				'match' => isset( $s['match'] ) && is_array( $s['match'] ) ? $s['match'] : [],
				'steps' => array_slice( $steps, 0, self::MAX_STEPS ),
			];
		}
		self::$screens = $clean;
		return $clean;
	}

	/** Forget the worked-out screens (the filter is read again on the next call). */
	public static function reset() {
		self::$screens = null;
	}

	/** The id of the screen this request is, or ''. */
	public static function current_screen_id() {
		global $pagenow, $plugin_page, $typenow, $post;
		// What WordPress resolved for this admin request (its own globals), not the raw address.
		$page = is_string( $plugin_page ) ? sanitize_key( $plugin_page ) : '';
		$type = is_string( $typenow ) ? sanitize_key( $typenow ) : '';
		if ( '' === $type && $post instanceof \WP_Post ) {
			$type = (string) $post->post_type;
		}
		foreach ( self::screens() as $id => $s ) {
			$m = $s['match'];
			if ( isset( $m['page'] ) ) {
				if ( $page === $m['page'] ) {
					return $id;
				}
				continue;
			}
			if ( isset( $m['pagenow'] ) && in_array( (string) $pagenow, (array) $m['pagenow'], true ) ) {
				if ( ! isset( $m['post_type'] ) || $type === $m['post_type'] || ( 'post-new.php' === $pagenow && '' === $type && 'post' === $m['post_type'] ) ) {
					return $id;
				}
			}
		}
		return '';
	}

	/* ---------------------------------------------------------------- one user's state */

	/**
	 * What the current user has done with the tour.
	 *
	 * @return array{active:bool, ended:bool, seen:string[]}
	 */
	public static function state( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		$meta    = get_user_meta( $user_id, self::META, true );
		if ( ! is_array( $meta ) ) {
			// nothing recorded yet: the tour is on for a new install, off for a site that was already running
			return [
				'active' => '' !== (string) get_option( self::FIRST_RUN, '' ),
				'ended'  => false,
				'seen'   => [],
			];
		}
		return [
			'active' => ! empty( $meta['active'] ),
			'ended'  => ! empty( $meta['ended'] ),
			'seen'   => isset( $meta['seen'] ) && is_array( $meta['seen'] ) ? array_values( array_map( 'sanitize_key', $meta['seen'] ) ) : [],
		];
	}

	private static function save_state( array $state ) {
		update_user_meta( get_current_user_id(), self::META, $state );
	}

	/** admin-ajax: op = seen (a screen's highlights were shown), end (the user ended the tour), restart. */
	public function ajax() {
		check_ajax_referer( self::ACTION, 'nonce' );
		if ( ! self::available_for_ajax() ) {
			wp_send_json_error( null, 403 );
		}
		$op     = isset( $_POST['op'] ) && is_string( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$screen = isset( $_POST['screen'] ) && is_string( $_POST['screen'] ) ? sanitize_key( wp_unslash( $_POST['screen'] ) ) : '';
		$state  = self::state();
		if ( 'seen' === $op && '' !== $screen && ! in_array( $screen, $state['seen'], true ) ) {
			$state['seen'][] = $screen;
		} elseif ( 'end' === $op ) {
			$state['active'] = false;
			$state['ended']  = true;
		} elseif ( 'restart' === $op ) {
			$state = [ 'active' => true, 'ended' => false, 'seen' => [] ];
		}
		self::save_state( $state );
		wp_send_json_success( $state );
	}

	private static function available_for_ajax() {
		return current_user_can( Capabilities::cap( Capabilities::CONFIGURE ) ) && (bool) apply_filters( 'sibooking_quick_tour_enabled', true );
	}

	/* ---------------------------------------------------------------- assets */

	public function assets() {
		if ( ! self::available() ) {
			return;
		}
		$screen = self::current_screen_id();
		$page   = isset( $GLOBALS['plugin_page'] ) && is_string( $GLOBALS['plugin_page'] ) ? sanitize_key( $GLOBALS['plugin_page'] ) : '';
		if ( '' === $screen && 0 !== strpos( $page, 'sibooking' ) ) {
			return; // neither a tour screen nor a Rentals page that carries "Take the tour again"
		}
		$cfg    = self::config();
		$state  = self::state();
		$all    = self::screens();
		$ids    = array_keys( $all );
		$next   = null;
		$first  = $ids ? $all[ $ids[0] ] : null;
		$pos    = '' === $screen ? false : array_search( $screen, $ids, true );
		if ( false !== $pos && isset( $ids[ $pos + 1 ] ) ) {
			$n    = $all[ $ids[ $pos + 1 ] ];
			$next = [ 'url' => $n['url'], 'label' => $n['label'] ];
		}
		$css = 'Assets/admin/css/sibooking-quick-tour.css';
		$js  = 'Assets/admin/js/sibooking-quick-tour.js';
		wp_enqueue_style( 'sibooking-quick-tour', SIBOOKING_URL . $css, [], self::version( $css ) );
		wp_enqueue_script( 'sibooking-quick-tour', SIBOOKING_URL . $js, [], self::version( $js ), [ 'in_footer' => true, 'strategy' => 'defer' ] );
		wp_localize_script( 'sibooking-quick-tour', 'sibQuickTour', [
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'action'  => self::ACTION,
			'nonce'   => wp_create_nonce( self::ACTION ),
			'storage' => $cfg['storage'],
			'auto'    => $cfg['auto'],
			'hold'    => $cfg['hold'],
			'key'     => $cfg['key'],
			'state'   => $state,
			'screen'  => $screen,
			'steps'   => '' === $screen ? [] : $all[ $screen ]['steps'],
			'next'    => $next,
			'first'   => $first ? [ 'id' => $ids[0], 'url' => $first['url'] ] : null,
			'screens' => array_map( static function ( $s ) {
				return [ 'label' => $s['label'], 'url' => $s['url'] ];
			}, $all ),
			'img'     => SIBOOKING_URL . 'Assets/admin/img/quick-tour/',
			'i18n'    => [
				'label' => __( 'Quick tour: :n of :total', 'sales-igniter-rentals-bookings-lite' ),
				'next'  => __( 'Next', 'sales-igniter-rentals-bookings-lite' ),
				'back'  => __( 'Back', 'sales-igniter-rentals-bookings-lite' ),
				/* translators: :screen is the name of the next screen of the tour. */
				'go'    => __( 'Next: :screen', 'sales-igniter-rentals-bookings-lite' ),
				'done'  => __( 'Done', 'sales-igniter-rentals-bookings-lite' ),
				'end'   => __( 'End tour', 'sales-igniter-rentals-bookings-lite' ),
				'step'  => __( 'Step :n', 'sales-igniter-rentals-bookings-lite' ),
				'tips'  => __( 'Quick tour tips', 'sales-igniter-rentals-bookings-lite' ),
			],
		] );
	}

	private static function version( $file ) {
		$path = SIBOOKING_PLUGIN_ROOT . ltrim( $file, '/' );
		return file_exists( $path ) ? (string) filemtime( $path ) : SIBOOKING_VERSION;
	}
}
