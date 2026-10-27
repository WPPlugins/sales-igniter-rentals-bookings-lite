<?php

namespace Sibooking\Admin;

use Sibooking\Model\Capabilities;

/**
 * Rentals › Settings › Text: the shop's own wording for every customer-facing string, per language.
 *
 * The screen, the store and the runtime are the bundled text library (vendor-prefixed/salesigniter/text-overrides,
 * synced by tools/sync-text-overrides.sh). This class only hosts it: it tells the library where the screen is and
 * who may use it, prints the tab, lists this plugin's strings, and keys the cached public answers by the wording.
 */
class TextTab {

	const SETTINGS_PAGE = 'sibooking-settings';
	const TAB           = 'text';

	public function init() {
		add_filter( 'salesigniter_text_host', [ $this, 'host' ] );
		add_filter( 'salesigniter_text_catalogues', [ $this, 'catalogue' ] );
		add_filter( 'sibooking_cache_vary', [ $this, 'vary' ] );
		add_action( 'admin_footer', [ $this, 'settings_tab' ] );
	}

	public static function url() {
		return admin_url( 'admin.php?page=' . self::SETTINGS_PAGE . '&sib_tab=' . self::TAB );
	}

	/** @param array|null $host */
	public function host( $host ) {
		return [
			'url' => self::url(),
			'cap' => Capabilities::cap( Capabilities::CONFIGURE ),
		];
	}

	/** The wording revision joins the cache key of the calendar, quote and map answers (they carry words). */
	public function vary( $vary ) {
		$index = get_option( 'salesigniter_text_index' );
		if ( is_array( $index ) && ! empty( $index['rev'] ) ) {
			$vary['text'] = (int) $index['rev'];
		}
		return $vary;
	}

	private function on_settings_page() {
		// Read-only screen detection: WordPress sets $plugin_page from the page query argument.
		global $plugin_page;
		return isset( $plugin_page ) && self::SETTINGS_PAGE === $plugin_page;
	}

	/** Printed at the foot of the Settings page; sibooking-admin.js mounts it as a tab after Calendar Styler. */
	public function settings_tab() {
		if ( ! $this->on_settings_page() || ! current_user_can( Capabilities::cap( Capabilities::CONFIGURE ) ) || ! did_action( 'salesigniter_text_booted' ) ) {
			return;
		}
		echo '<div id="sib-text-tab" class="sib-extra-tab" data-slug="' . esc_attr( self::TAB ) . '" data-group="storefront" data-label="' . esc_attr__( 'Text', 'sales-igniter-rentals-bookings-lite' ) . '" data-after="' . esc_attr__( 'Calendar Styler', 'sales-igniter-rentals-bookings-lite' ) . '">';
		echo '<div class="sib-title-row"><div><h2>' . esc_html__( 'Text', 'sales-igniter-rentals-bookings-lite' ) . '</h2></div></div>';
		/**
		 * Prints the text library's screen inside this tab (the running copy of the library answers).
		 *
		 * @since 1.0.21
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the shared hook every bundled copy of the text library answers (the newest copy on the site prints the screen)
		do_action( 'salesigniter_text_screen' );
		echo '</div>';
	}

	/**
	 * This plugin's strings for the screen: its .pot, the admin-only paths left out, the areas, the strings that
	 * have a setting of their own, and the strings code compares (never reworded).
	 *
	 * @param array $catalogues
	 */
	public function catalogue( $catalogues ) {
		$catalogues = is_array( $catalogues ) ? $catalogues : [];
		$catalogues['sales-igniter-rentals-bookings-lite'] = [
			'name'    => __( 'Rentals & Bookings', 'sales-igniter-rentals-bookings-lite' ),
			'pot'     => SIBOOKING_PLUGIN_ROOT . 'Languages/sales-igniter-rentals-bookings-lite.pot',
			'version' => SIBOOKING_VERSION,
		] + self::strings();
		return $catalogues;
	}

	/** @return array{admin: string[], areas: array<string, string>, owners: array, skip: string[]} */
	public static function strings() {
		return [
			'admin' => [
				'vendor-prefixed/salesigniter/text-overrides/', // the Text screen's own wording (the bundled text library)
				'Admin/',
				'Assets/admin/',
				'Languages/',
				'Model/Kits/',
				'Includes/AdminOrderDates.php',
				'Includes/AdminOrderSwap.php',
				'Includes/AdminOrder.php',
				'Includes/AdminUi.php',
				'Includes/BookingEditAssets.php',
				'Includes/Diagnostics.php',
				'Includes/Tools.php',
				'Includes/CsvIcsExport.php',
				'Includes/AiConnections.php',
				'Includes/SelfUp', // the site channel's updater (a prefix: the wporg build carries no trace of its name)
				'Includes/AcfTooltips.php',
				'Includes/OverbookAccess.php',
				'Includes/LegacyPricing.php',
				'Includes/Emails/Preview.php',
				'Includes/Order.php',
				'Includes/PendingHold.php',
				'Includes/LineStates.php',
				'Ajax/InventoryReport.php',
				'Ajax/CalendarReport.php',
				'Ajax/OrderDates.php',
				'Model/ItemSwap.php',
				'Model/Mcp/',
				'Model/DataRemoval.php',
				'Model/AdminAlerts.php',
				'Model/Capabilities.php',
				'Model/Schema.php',
				'Model/Overbooking.php',
				'Model/InitLoader.php',
				'Model/DataStores/',
				'Model/PricingGuard.php',
				'Model/Emails/MergeTags.php',
				'Model/Reminders/',
				'Includes/Reminders.php',
				'Includes/BookedBy.php',
				'Model/BookingStates.php',
				'Model/RentalTypes.php',
				'Model/PriceTypes.php',
				'Integrations/',
				'bootstrap.php',
				'sales-igniter-rentals-bookings-lite.php',
			],
			'areas' => [
				'Assets/public/js/sibooking-guests.js' => 'product',
				'Assets/public/js/sibookingCalendarUi.js' => 'product',
				'Assets/public/js/' => 'product',
				'templates/single-product/' => 'product',
				'Includes/Emails/' => 'emails',
				'Model/Emails/' => 'emails',
				'Includes/CartAvailability.php' => 'cart',
				'Includes/DatesCart.php' => 'cart',
				'Includes/GuestsCart.php' => 'cart',
				'Includes/Validation.php' => 'cart',
				'Includes/PayAvailability.php' => 'cart',
				'Includes/GroupedRentals.php' => 'product',
				'Includes/Price.php' => 'product',
				'Includes/Calendar.php' => 'product',
				'Includes/Stays.php' => 'product',
				'Includes/StaysSwitch.php' => 'product',
				'Includes/RentBuy.php' => 'product',
				'Model/Guests.php' => 'product',
				'Model/Availability.php' => 'product',
				'Model/CalendarStyle.php' => 'product',
				'Model/Pricing/' => 'product',
				'Ajax/Price.php' => 'product',
				'Ajax/Calendar.php' => 'product',
				'Includes/LoadAssets.php' => 'product',
				'Includes/Category.php' => 'product',
			],
			'owners' => [
				[ 'text' => 'Start Date', 'where' => __( 'Calendar Styler › Labels', 'sales-igniter-rentals-bookings-lite' ), 'url' => admin_url( 'admin.php?page=sibooking-settings&sib_tab=calendar-styler' ), 'all' => false ],
				[ 'text' => 'Start Time', 'where' => __( 'Calendar Styler › Labels', 'sales-igniter-rentals-bookings-lite' ), 'url' => admin_url( 'admin.php?page=sibooking-settings&sib_tab=calendar-styler' ), 'all' => true ],
				[ 'text' => 'End Date', 'where' => __( 'Calendar Styler › Labels', 'sales-igniter-rentals-bookings-lite' ), 'url' => admin_url( 'admin.php?page=sibooking-settings&sib_tab=calendar-styler' ), 'all' => false ],
				[ 'text' => 'End Time', 'where' => __( 'Calendar Styler › Labels', 'sales-igniter-rentals-bookings-lite' ), 'url' => admin_url( 'admin.php?page=sibooking-settings&sib_tab=calendar-styler' ), 'all' => true ],
				[ 'text' => 'Check-in', 'where' => __( 'Calendar Styler › Labels (nightly stays)', 'sales-igniter-rentals-bookings-lite' ), 'url' => admin_url( 'admin.php?page=sibooking-settings&sib_tab=calendar-styler' ), 'all' => false ],
				[ 'text' => 'Check-out', 'where' => __( 'Calendar Styler › Labels (nightly stays)', 'sales-igniter-rentals-bookings-lite' ), 'url' => admin_url( 'admin.php?page=sibooking-settings&sib_tab=calendar-styler' ), 'all' => false ],
			],
			'skip' => [
				'M j', // ctx "the worked example's dates under \"Booked by\"" Includes/BookedBy.php (PHP date format; admin only, already dropped)
			],
		];
	}
}
