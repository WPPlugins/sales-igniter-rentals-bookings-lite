<?php

namespace Sibooking\Admin;

/**
 * One "Upgrade" entry in the Rentals menu and one tab at the end of Rentals >
 * Settings (hidden when `sibooking_show_upgrade_page` says so). Both render the
 * same page: a table of what the Lite, Regular and Pro editions include, links to
 * the pricing and demo pages, and a form to join the Sales Igniter mailing list
 * for rental-store tips, how-to guides and offers.
 *
 * This page is the one place the plugin mentions the paid editions, which are
 * separate plugins. The mailing-list form is a plain HTML form; it sends nothing
 * until the user submits it, and then only the address they typed, to
 * rentalbookingsoftware.com.
 */
class Upgrade {

    const SLUG         = 'sibooking-upgrade';
    const PRICING_URL  = 'https://rentalbookingsoftware.com/woocommerce-bookings/';
    const COMPARE_URL  = 'https://rentalbookingsoftware.com/free-woocommerce-rental-booking-plugin/#lite-compare';
    const DEMO_URL     = 'https://rentalbookingsoftware.com/free-live-demo-rental-software-system/';
    const SIGNUP_URL   = 'https://rentalbookingsoftware.com/wp-json/si-lite/v1/subscribe';
    const PRIVACY_URL  = 'https://rentalbookingsoftware.com/privacy-policy/';

    public function init() {
        add_action( 'admin_menu', [ $this, 'menu' ], 30 );
        add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
        add_action( 'admin_footer', [ $this, 'settings_tab' ] );
    }

    /** Shown unless a plugin says the site already runs a paid edition. */
    public static function shown() {
        /**
         * Whether the Upgrade page and settings tab are shown. The paid editions answer
         * false, so their customers are not offered what they already have.
         *
         * @since 1.0.9
         *
         * @param bool $shown
         */
        return (bool) apply_filters( 'sibooking_show_upgrade_page', true );
    }

    public function menu() {
        if ( ! self::shown() ) {
            return;
        }
        add_submenu_page( AdminMenu::PARENT, __( 'Upgrade', 'sales-igniter-rentals-bookings-lite' ), __( 'Upgrade', 'sales-igniter-rentals-bookings-lite' ), \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::ADMIN ), self::SLUG, [ $this, 'page' ], 90 );
    }

    private function page_slug() {
        // Read-only screen detection (which admin page this is, sanitised); nothing is saved.
        return isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection
    }

    public function assets() {
        if ( ! self::shown() || ! in_array( $this->page_slug(), [ self::SLUG, 'sibooking-settings' ], true ) ) {
            return;
        }
        wp_enqueue_style( 'sibooking-upgrade', SIBOOKING_URL . 'Assets/admin/css/sibooking-upgrade.css', [ 'sibooking-css-admin' ], SIBOOKING_VERSION );
    }

    public function page() {
        echo '<div class="wrap sib-wrap sib-upgrade-wrap"><div class="sib-panel">';
        $this->content();
        echo '</div></div>';
    }

    /** Rentals > Settings: the same content as the last tab (sibooking-admin.js turns .sib-extra-tab into a tab; no data-after = last). */
    public function settings_tab() {
        if ( ! self::shown() || $this->page_slug() !== 'sibooking-settings' || ! current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::ADMIN ) ) ) {
            return;
        }
        echo '<div id="sib-upgrade-tab" class="sib-extra-tab" data-slug="upgrade" data-label="' . esc_attr__( 'Upgrade', 'sales-igniter-rentals-bookings-lite' ) . '" data-after="">';
        $this->content();
        echo '</div>';
    }

    /* ------------------------------------------------------------ content */

    /**
     * The rows of the comparison: [ section, [ label, lite, regular, pro ], ... ].
     * A cell is true (included), false (not included) or a short string.
     */
    public static function rows() {
        $lite = __( 'Lite', 'sales-igniter-rentals-bookings-lite' );
        return [
            __( 'Booking calendar', 'sales-igniter-rentals-bookings-lite' ) => [
                [ __( 'Date and date-and-time rentals with turnover buffers, store hours and closed days', 'sales-igniter-rentals-bookings-lite' ), true, true, true ],
                [ __( 'Stays by the night: check-in and check-out days, prices and turnover in nights', 'sales-igniter-rentals-bookings-lite' ), true, true, true ],
                [ __( 'Extras for nightly stays: half-day cells for partly booked days, a "Booked by" bulk action, room-nights in the Usage Report', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'Guests and party size: a single count, or adults, children, infants and pets with age notes and limits', 'sales-igniter-rentals-bookings-lite' ), true, true, true ],
                [ __( 'Popup range picker with the Calendar Styler (four looks, your colors)', 'sales-igniter-rentals-bookings-lite' ), true, true, true ],
                [ __( 'Inline range picker and separate date pickers', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'Pricing card layout: a price card with a rate table under the product title', 'sales-igniter-rentals-bookings-lite' ), true, true, true ],
                [ __( 'Pricing card and booking bar layout (total, quantity and Reserve in one bar) and the Original layout', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'Fixed-length and fixed-date rentals (tours, courses, departures)', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'Customers extend a rental that is already out', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'Date search on any page with the Search Builder: party size, a Where field, results as a list or beside a map', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'Product locations and maps: a map on the product page and a [sibooking_map] shortcode with price pins; the exact address stays hidden until the booking is confirmed', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
            ],
            __( 'Pricing', 'sales-igniter-rentals-bookings-lite' ) => [
                [ __( 'Fixed, daily and hourly rates', 'sales-igniter-rentals-bookings-lite' ), true, true, true ],
                [ __( 'Seasonal (date-based) and booking-length pricing rules', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'Guest fees: extra guests, pets and child prices', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'Advanced pricing: rental periods with their own price and add-on periods (1 day, 3 days, 1 week...)', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
            ],
            __( 'Inventory and operations', 'sales-igniter-rentals-bookings-lite' ) => [
                [ __( 'Quantity-based inventory, worked out from the bookings on every request', 'sales-igniter-rentals-bookings-lite' ), true, true, true ],
                [ __( 'Inventory Report for the week ahead (7 days)', 'sales-igniter-rentals-bookings-lite' ), true, true, true ],
                [ __( 'Inventory Report over 14 or 30 days', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'Bookings list, Bookings Calendar, manual bookings and date changes on the order', 'sales-igniter-rentals-bookings-lite' ), true, true, true ],
                [ __( 'Overdue and Returned booking states and the calendar\'s overdue marks (they need the Send and Return records)', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'Serial numbers: every unit tracked by its own number, with a history page, custom fields (odometer, hour meter, fuel, condition) and photos at send and return', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'Send and Return desk with barcode scanning, pick lists, movement history and Sent / Returned emails', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'Early send and early return that free the calendar', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'Rentals Dashboard and Usage Report', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'iCal feeds and imports to share availability with other calendars', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
            ],
            __( 'Customer messages', 'sales-igniter-rentals-bookings-lite' ) => [
                [ __( 'Pickup and return reminder emails with editable wording', 'sales-igniter-rentals-bookings-lite' ), true, true, true ],
                [ __( 'Overdue reminders (they need the Send and Return records)', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'SMS and WhatsApp reminders through Twilio or Meta', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
            ],
            __( 'Integrations', 'sales-igniter-rentals-bookings-lite' ) => [
                [ __( 'Store API add-to-cart, HPOS, WPML and Polylang, Dokan, Composite Products and Product Bundles', 'sales-igniter-rentals-bookings-lite' ), true, true, true ],
                [ __( 'REST API and API tester: bookings, availability, pricing, guests, locations, serials with custom fields and photos, send / return', 'sales-igniter-rentals-bookings-lite' ), false, true, true ],
                [ __( 'Theme import and export: ready-made products, pages, colors and fonts for your kind of rental store', 'sales-igniter-rentals-bookings-lite' ), true, true, true ],
            ],
            __( 'Pro', 'sales-igniter-rentals-bookings-lite' ) => [
                [ __( 'Signed rental contracts at checkout', 'sales-igniter-rentals-bookings-lite' ), false, false, true ],
                [ __( 'Refundable security deposits', 'sales-igniter-rentals-bookings-lite' ), false, false, true ],
                [ __( 'Subscriptions and memberships with recurring billing', 'sales-igniter-rentals-bookings-lite' ), false, false, true ],
                [ __( 'Custom checkout fields, damage waiver and ID verification', 'sales-igniter-rentals-bookings-lite' ), false, false, true ],
            ],
            __( 'Support', 'sales-igniter-rentals-bookings-lite' ) => [
                [ __( 'Support', 'sales-igniter-rentals-bookings-lite' ), __( 'WordPress.org forum', 'sales-igniter-rentals-bookings-lite' ), __( 'A year of email support and updates', 'sales-igniter-rentals-bookings-lite' ), __( 'A year of email support and updates, plus installation', 'sales-igniter-rentals-bookings-lite' ) ],
            ],
        ];
    }

    private static function cell( $v ) {
        if ( $v === true ) {
            return '<td class="sib-cmp-yes"><span class="sib-cmp-mark" aria-hidden="true">' . self::check() . '</span><span class="screen-reader-text">' . esc_html__( 'Included', 'sales-igniter-rentals-bookings-lite' ) . '</span></td>';
        }
        if ( $v === false ) {
            return '<td class="sib-cmp-no"><span class="sib-cmp-dash" aria-hidden="true">&ndash;</span><span class="screen-reader-text">' . esc_html__( 'Not included', 'sales-igniter-rentals-bookings-lite' ) . '</span></td>';
        }
        return '<td class="sib-cmp-text">' . esc_html( $v ) . '</td>';
    }

    /** What cell() builds: a table cell, a screen-reader label and the check icon. */
    private static function cell_allowed_html() {
        return [
            'td'     => [ 'class' => true ],
            'span'   => [ 'class' => true, 'aria-hidden' => true ],
            'svg'    => [ 'viewbox' => true, 'width' => true, 'height' => true, 'aria-hidden' => true ],
            'circle' => [ 'cx' => true, 'cy' => true, 'r' => true, 'fill' => true ],
            'path'   => [ 'd' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true ],
        ];
    }

    private static function check() {
        return '<svg viewBox="0 0 20 20" width="16" height="16"><circle cx="10" cy="10" r="9" fill="var(--sib-ok-bg,#E5F2EA)"/><path d="M6 10.5l2.6 2.5L14 7.5" fill="none" stroke="var(--sib-ok,#1E6B4A)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    }

    public function content() {
        ?>
        <div class="sib-upgrade">
            <header class="sib-upgrade-head">
                <span class="sib-upgrade-eyebrow"><?php esc_html_e( 'Sales Igniter Rentals & Bookings', 'sales-igniter-rentals-bookings-lite' ) ?></span>
                <h1><?php esc_html_e( 'What the Regular and Pro editions add', 'sales-igniter-rentals-bookings-lite' ) ?></h1>
                <p><?php esc_html_e( 'Everything in Lite keeps working when you upgrade. Regular is an add-on that installs next to this plugin and shares its products, settings and bookings; Pro builds on Regular. Nothing is migrated and nothing is lost.', 'sales-igniter-rentals-bookings-lite' ) ?></p>
            </header>

            <section class="sib-signup" aria-labelledby="sib-signup-title">
                <div class="sib-signup-text">
                    <h2 id="sib-signup-title"><?php esc_html_e( 'Free rental theme templates, tips and offers', 'sales-igniter-rentals-bookings-lite' ) ?></h2>
                    <p><?php esc_html_e( 'Join the Sales Igniter list and the link to the free rental theme templates is in your first email: ready-made themes for car hire, boats, bikes, party rentals and more, to import into your store. You also get short how-to guides, ideas that rental stores use to book more, and the discounts and offers on the Regular and Pro editions that go to the list first.', 'sales-igniter-rentals-bookings-lite' ) ?></p>
                </div>
                <form class="sib-signup-form" method="post" action="<?php echo esc_url( self::SIGNUP_URL ) ?>" target="_blank" rel="noopener">
                    <label class="screen-reader-text" for="sib-signup-email"><?php esc_html_e( 'Email address', 'sales-igniter-rentals-bookings-lite' ) ?></label>
                    <?php // empty on purpose (W-62): the shop owner types the address to sign up; nothing is pre-filled from the site's settings ?>
                    <input type="email" id="sib-signup-email" name="email" value="" required autocomplete="email" placeholder="<?php esc_attr_e( 'you@example.com', 'sales-igniter-rentals-bookings-lite' ) ?>" />
                    <input type="hidden" name="source" value="lite-plugin" />
                    <button type="submit" class="button button-primary"><?php esc_html_e( 'Send me the templates', 'sales-igniter-rentals-bookings-lite' ) ?></button>
                    <p class="sib-signup-note"><?php
                        printf(
                            /* translators: %s: link to the privacy policy */
                            esc_html__( 'Only the address you enter is sent, to Sales Igniter (rentalbookingsoftware.com), which manages the list with Brevo. Every email has an unsubscribe link. %s', 'sales-igniter-rentals-bookings-lite' ),
                            '<a href="' . esc_url( self::PRIVACY_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Privacy policy', 'sales-igniter-rentals-bookings-lite' ) . '</a>'
                        );
                    ?></p>
                </form>
            </section>

            <h2 class="sib-upgrade-h2"><?php esc_html_e( 'Compare the editions', 'sales-igniter-rentals-bookings-lite' ) ?></h2>
            <div class="sib-cmp-scroll">
            <table class="sib-cmp">
                <thead>
                    <tr>
                        <th scope="col" class="sib-cmp-feature"><span class="screen-reader-text"><?php esc_html_e( 'Feature', 'sales-igniter-rentals-bookings-lite' ) ?></span></th>
                        <th scope="col" class="sib-cmp-ed sib-cmp-ed--lite"><span class="sib-cmp-edname"><?php esc_html_e( 'Lite', 'sales-igniter-rentals-bookings-lite' ) ?></span><span class="sib-cmp-edsub"><?php esc_html_e( 'this plugin, free', 'sales-igniter-rentals-bookings-lite' ) ?></span></th>
                        <th scope="col" class="sib-cmp-ed sib-cmp-ed--regular"><span class="sib-cmp-edname"><?php esc_html_e( 'Regular', 'sales-igniter-rentals-bookings-lite' ) ?></span><span class="sib-cmp-edsub"><?php esc_html_e( 'add-on to Lite', 'sales-igniter-rentals-bookings-lite' ) ?></span></th>
                        <th scope="col" class="sib-cmp-ed sib-cmp-ed--pro"><span class="sib-cmp-edname"><?php esc_html_e( 'Pro', 'sales-igniter-rentals-bookings-lite' ) ?></span><span class="sib-cmp-edsub"><?php esc_html_e( 'Regular plus the Pro add-ons', 'sales-igniter-rentals-bookings-lite' ) ?></span></th>
                    </tr>
                </thead>
                <?php foreach ( self::rows() as $section => $rows ) : ?>
                <tbody>
                    <tr class="sib-cmp-section"><th scope="rowgroup" colspan="4"><?php echo esc_html( $section ) ?></th></tr>
                    <?php foreach ( $rows as $row ) : ?>
                    <tr>
                        <th scope="row" class="sib-cmp-feature"><?php echo esc_html( $row[0] ) ?></th>
                        <?php echo wp_kses( self::cell( $row[1] ) . self::cell( $row[2] ) . self::cell( $row[3] ), self::cell_allowed_html() ); ?>
                    </tr>
                    <?php endforeach ?>
                </tbody>
                <?php endforeach ?>
            </table>
            </div>

            <p class="sib-upgrade-actions">
                <a class="button button-primary button-hero" href="<?php echo esc_url( self::PRICING_URL ) ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See Regular and Pro pricing', 'sales-igniter-rentals-bookings-lite' ) ?></a>
                <a class="button button-hero" href="<?php echo esc_url( self::COMPARE_URL ) ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Compare the editions in detail', 'sales-igniter-rentals-bookings-lite' ) ?></a>
                <a class="sib-upgrade-link" href="<?php echo esc_url( self::DEMO_URL ) ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Try the live demo store', 'sales-igniter-rentals-bookings-lite' ) ?></a>
            </p>

        </div>
        <?php
    }
}
