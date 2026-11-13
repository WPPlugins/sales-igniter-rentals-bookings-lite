<?php

namespace Sibooking\Includes;

use Sibooking\Vendor\Carbon\Carbon;
use Sibooking\Ajax\Calendar;
use Sibooking\Model\Bookings;
use Sibooking\Model\Buffer;
use Sibooking\Model\CalendarConfig;
use Sibooking\Model\CalendarStyle;
use Sibooking\Model\DisabledDates;
use Sibooking\Model\Inventory;
use Sibooking\Model\InventoryArray;
use Sibooking\Model\KitLines;
use Sibooking\Model\KitTypes;
use Sibooking\Model\Log;
use Sibooking\Model\Money;
use Sibooking\Model\OrderLinePrice;
use Sibooking\Model\Overbooking;
use Sibooking\Model\PriceCalculation;
use Sibooking\Model\Guests;
use Sibooking\Model\StockPool;
use Sibooking\Model\Utility;

/**
 * Rental date editor on the WooCommerce admin order screen (HPOS and legacy).
 *
 * Each rental line item shows a "Rental: Mon 14 Sep → Wed 16 Sep · 2 days" summary
 * instead of the raw sibooking-from / sibooking-to meta rows, with an "Edit dates"
 * control that opens a real calendar (Assets/admin/js/order-dates.js). Availability
 * shown there excludes the order's own reservations. Changes are written through
 * apply(): item meta, the booking row in place (buffers recalculated, booking id and
 * send / return progress kept), optional line re-pricing and an order note — either
 * straight away over AJAX (Ajax\OrderDates) or with the order's Update button
 * (sibooking_od[item_id] hidden fields, read in save_posted_dates()).
 *
 * A composite or bundle (Model\KitLines) is edited as ONE rental, the way the storefront
 * books it: the editor sits on the composite's or bundle's own line and its parts follow it
 * (read-only, "follows the composite"). Every part is checked against its own stock for its
 * quantity (the composite's quantity is in it) with its own turnover, all must be free; the
 * container's line and every part's line and booking row then move together or not at all;
 * and the price is the cart's for the new dates: the container priced as a rental, its parts
 * $0 unless priced individually (their own price for the dates, less the part's discount).
 * One order note covers the whole kit.
 */
class AdminOrderDates {

    const NONCE = 'sibooking_order_dates';
    const FIELD = 'sibooking_od';

    /** @var Order */
    public $order;
    /** @var Bookings */
    public $bookings;
    /** @var Buffer */
    public $buffer;
    /** @var Inventory */
    public $inventory;
    /** @var Calendar */
    public $calendar;
    /** @var Validation */
    public $validation;

    public function __construct() {
        $this->order      = new Order();
        $this->bookings   = new Bookings();
        $this->buffer     = new Buffer();
        $this->inventory  = new Inventory();
        $this->calendar   = new Calendar();
        $this->validation = new Validation();
    }

    public function init() {
        add_action( 'woocommerce_after_order_itemmeta', [ $this, 'render_item_editor' ], 10, 3 );
        add_filter( 'woocommerce_hidden_order_itemmeta', [ $this, 'hide_date_meta' ], 30 );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ], 20 );
        // Update button: dates picked in the editor but not yet applied travel as
        // sibooking_od[item_id][from|to|reprice]. Priority 20 so WooCommerce's own
        // item save (WC_Meta_Box_Order_Items::save at 10) has already run.
        add_action( 'woocommerce_process_shop_order_meta', [ $this, 'save_posted_dates' ], 20, 2 );
        add_action( 'admin_notices', [ $this, 'print_notices' ] );
    }

    /* ------------------------------------------------------------------ screen */

    /** True on the order edit screen, whichever storage WooCommerce uses. */
    public function is_order_screen() {
        if ( ! function_exists( 'get_current_screen' ) ) {
            return false;
        }
        $screen = get_current_screen();
        if ( ! $screen ) {
            return false;
        }
        // the editor, never the HPOS orders list (same screen id)
        return LoadAssets::is_order_edit_screen();
    }

    public function enqueue() {
        if ( ! $this->is_order_screen() || ! current_user_can( 'edit_shop_orders' ) ) {
            return;
        }
        $ver = function ( $path ) {
            $file = SIBOOKING_PLUGIN_ROOT . $path;
            return SIBOOKING_VERSION . ( file_exists( $file ) ? '.' . filemtime( $file ) : '' );
        };
        wp_enqueue_style( 'sib-flatpickr-413', SIBOOKING_URL . 'Assets/public/css/flatpickr-4.6.13.css', [], '4.6.13' );
        wp_enqueue_style( 'sibooking-order-dates', SIBOOKING_URL . 'Assets/admin/css/order-dates.css', [ 'sib-flatpickr-413' ], $ver( 'Assets/admin/css/order-dates.css' ) );
        LoadAssets::flatpickr_rtl( 'sibooking-order-dates' );
        // The "Dates for items you add" box loads flatpickr in the <head>. This editor's copy goes
        // in the footer, is captured as window.sibookingFlatpickr413 and the earlier global is
        // put back, so each keeps the instance it was set up with.
        wp_enqueue_script( 'sib-flatpickr-413', SIBOOKING_URL . 'Assets/public/js/flatpickr-4.6.13.js', [], '4.6.13', true );
        wp_add_inline_script( 'sib-flatpickr-413', 'window.sibookingFlatpickrPrev = window.flatpickr;', 'before' );
        wp_add_inline_script( 'sib-flatpickr-413', 'window.sibookingFlatpickr413 = window.flatpickr; if ( window.sibookingFlatpickrPrev ) { window.flatpickr = window.sibookingFlatpickrPrev; }', 'after' );
        wp_enqueue_script( 'sibooking-order-dates', SIBOOKING_URL . 'Assets/admin/js/order-dates.js', [ 'jquery', 'sib-flatpickr-413' ], $ver( 'Assets/admin/js/order-dates.js' ), true );
        // who may confirm an overbooking (MVP-13): everyone else sees the banner without the confirm
        $may = OverbookAccess::allowed();
        wp_localize_script( 'sibooking-order-dates', 'sibookingOrderDates', [
            'ajax_url'    => admin_url( 'admin-ajax.php' ),
            'nonce'       => wp_create_nonce( self::NONCE ),
            'field'       => self::FIELD,
            'mayOverbook' => $may,
            'i18n'        => [
                'loading'     => __( 'Loading calendar…', 'sales-igniter-rentals-bookings-lite' ),
                'checking'    => __( 'Checking availability…', 'sales-igniter-rentals-bookings-lite' ),
                'saving'      => __( 'Saving…', 'sales-igniter-rentals-bookings-lite' ),
                'saved'       => __( 'Dates saved', 'sales-igniter-rentals-bookings-lite' ),
                'failed'      => __( 'Could not save — try again', 'sales-igniter-rentals-bookings-lite' ),
                'start'       => __( 'Start', 'sales-igniter-rentals-bookings-lite' ),
                'end'         => __( 'End', 'sales-igniter-rentals-bookings-lite' ),
                /* Not a word, so not translated: sibooking_onward_arrow() is the single
                   source of truth for which way the arrow points. See its docblock. */
                'arrow'       => sibooking_onward_arrow(),
                'pickEnd'     => __( 'Now pick the end date', 'sales-igniter-rentals-bookings-lite' ),
                'pickStart'   => __( 'Pick the start date', 'sales-igniter-rentals-bookings-lite' ),
                'pickTimes'   => __( 'Set the start and end times', 'sales-igniter-rentals-bookings-lite' ),
                'apply'       => __( 'Apply dates', 'sales-igniter-rentals-bookings-lite' ),
                'cancel'      => __( 'Cancel', 'sales-igniter-rentals-bookings-lite' ),
                'priceFor'    => __( 'Price for these dates:', 'sales-igniter-rentals-bookings-lite' ),
                'current'     => __( 'currently', 'sales-igniter-rentals-bookings-lite' ),
                'reprice'     => __( 'Update the line total', 'sales-igniter-rentals-bookings-lite' ),
                'paidNote'    => __( 'The order is paid — totals are left unchanged unless you tick this.', 'sales-igniter-rentals-bookings-lite' ),
                // the legend under the calendars (MVP-10)
                'legendAvail' => __( 'Available', 'sales-igniter-rentals-bookings-lite' ),
                'legendPart'  => __( 'Partly booked', 'sales-igniter-rentals-bookings-lite' ),
                'legendFull'  => $may ? __( 'Fully booked: staff can still book', 'sales-igniter-rentals-bookings-lite' ) : __( 'Fully booked', 'sales-igniter-rentals-bookings-lite' ),
                'legendClosed'=> __( 'Closed', 'sales-igniter-rentals-bookings-lite' ),
                'legendOwn'   => __( 'Current dates', 'sales-igniter-rentals-bookings-lite' ),
                'closed'      => __( 'Closed', 'sales-igniter-rentals-bookings-lite' ),
                'pending'     => __( 'Will be saved with Update', 'sales-igniter-rentals-bookings-lite' ),
                'unavailable' => __( 'Not available', 'sales-igniter-rentals-bookings-lite' ),
                'unchanged'   => __( 'These are the current dates', 'sales-igniter-rentals-bookings-lite' ),
                'orderTotal'  => __( 'Order total', 'sales-igniter-rentals-bookings-lite' ),
                'sameDay'     => __( 'Same day', 'sales-igniter-rentals-bookings-lite' ),
                // a part of a composite or bundle priced individually: its own price for the dates
                'pricedOwn'   => __( 'priced on its own', 'sales-igniter-rentals-bookings-lite' ),
                // dates the stock cannot cover: shown like the storefront, but staff may overbook (MVP-03),
                // when they may (MVP-13)
                'fullPick'    => $may ? __( 'Fully booked. You can still book it: it will overbook.', 'sales-igniter-rentals-bookings-lite' ) : __( 'Fully booked.', 'sales-igniter-rentals-bookings-lite' ),
                'fullCount'   => $may
                    /* translators: 1: units free, 2: units in stock */
                    ? __( 'Fully booked (%1$s of %2$s free). You can still book it: it will overbook.', 'sales-igniter-rentals-bookings-lite' )
                    /* translators: 1: units free, 2: units in stock */
                    : __( 'Fully booked (%1$s of %2$s free).', 'sales-igniter-rentals-bookings-lite' ),
                /* translators: 1: units free, 2: units in stock */
                'partCount'   => __( 'Partly booked: %1$s of %2$s free', 'sales-igniter-rentals-bookings-lite' ),
                'overTitle'   => __( 'Not available: saving this will overbook.', 'sales-igniter-rentals-bookings-lite' ),
                'overExplain' => __( 'Saving them books more units than you have. The order is then listed with the double bookings, and an order note records who overbooked.', 'sales-igniter-rentals-bookings-lite' ),
                'overConfirm' => __( 'Overbook: save anyway', 'sales-igniter-rentals-bookings-lite' ),
                'overbooked'  => __( 'Overbooked', 'sales-igniter-rentals-bookings-lite' ),
                'overbookedTip' => __( 'Booked over the stock: see the order note.', 'sales-igniter-rentals-bookings-lite' ),
                'applyOver'   => __( 'Apply and overbook', 'sales-igniter-rentals-bookings-lite' ),
                // in place of the confirm, for someone who may not overbook (MVP-13)
                'denied'      => OverbookAccess::denied(),
                // a rule the dates break (a closed day, the rental length): warned, never blocked
                'ruleTitle'   => __( 'These dates break the rental rules:', 'sales-igniter-rentals-bookings-lite' ),
                'ruleConfirm' => __( 'Save these dates anyway', 'sales-igniter-rentals-bookings-lite' ),
                'applyAnyway' => __( 'Apply anyway', 'sales-igniter-rentals-bookings-lite' ),
                'times'       => __( 'Times', 'sales-igniter-rentals-bookings-lite' ),
                'slotBusy'    => $may ? __( 'Booked. You can still book it: it will overbook.', 'sales-igniter-rentals-bookings-lite' ) : __( 'Booked.', 'sales-igniter-rentals-bookings-lite' ),
                'slotBooked'  => $may ? __( 'booked, picking it overbooks', 'sales-igniter-rentals-bookings-lite' ) : __( 'booked', 'sales-igniter-rentals-bookings-lite' ),
                'slotOff'     => __( 'Not after the start', 'sales-igniter-rentals-bookings-lite' ),
            ],
        ] );
    }

    /* --------------------------------------------------------------- display */

    /**
     * Keep the raw date rows out of the admin item meta table -- the editor shows
     * them. The order-preview modal on the orders list keeps them (it has no editor).
     */
    public function hide_date_meta( $hidden ) {
        // the filter is only read by WooCommerce's admin item templates, so no is_admin() guard
        // Read-only: which WooCommerce admin request this is (the order preview); nothing is saved.
        if ( wp_doing_ajax() && isset( $_REQUEST['action'] ) && 'woocommerce_get_order_details' === sanitize_key( wp_unslash( $_REQUEST['action'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which WooCommerce screen is asking decides which meta keys to hide; WooCommerce checked its own nonce for that request
            return $hidden;
        }
        $hidden[] = 'sibooking-from';
        $hidden[] = 'sibooking-to';
        return $hidden;
    }

    /**
     * @param int                     $item_id
     * @param \WC_Order_Item          $item
     * @param \WC_Product|null|false  $product
     */
    public function render_item_editor( $item_id, $item, $product ) {
        if ( ! $item instanceof \WC_Order_Item_Product ) {
            return;
        }
        $from = (string) $item->get_meta( 'sibooking-from' );
        $to   = (string) $item->get_meta( 'sibooking-to' );
        $bookable = $product && sibooking_is_booking( $product ) && empty( $item->get_meta( '_sibooking-isbookingpurchase' ) );
        $order    = $item->get_order();
        $kit      = $order instanceof \WC_Order ? KitLines::of( $order, $item ) : null;
        if ( $kit && ! $kit->isParent( $item ) ) {
            // a part of a composite or bundle: its dates, read-only; it moves with its container
            if ( $from === '' && ! $bookable ) {
                return;
            }
            $words = self::kit_words( $kit->type );
            // each included item can be swapped for another (MVP-08), the package line cannot
            echo wp_kses( $this->editor_html( $item, $from, $to, $this->uses_time( $item->get_product_id() ), false, $words['follows'], '', '', $from !== '' && AdminOrderSwap::can() && LineStates::goesOut( $item ) ), self::editor_allowed_html() );
            return;
        }
        if ( $kit ) {
            // the composite or bundle line: one editor for it and every part (the container may
            // be sold without dates of its own when only its parts are rentals)
            if ( ! $bookable && $from === '' && ! $kit->rentedParts() ) {
                return;
            }
            list( $from, $to ) = $kit->dates();
            $editable = current_user_can( 'edit_shop_orders' );
            // an unsaved order: held until when, or no longer held (Includes\DraftHold); the parts count
            $hold = DraftHold::lineNote( $order, $kit->lines(), $from );
            echo wp_kses( $this->editor_html( $item, $from, $to, $this->uses_time( $item->get_product_id() ), $editable, '', $kit->type, '', false, $hold ), self::editor_allowed_html() );
            return;
        }
        if ( $from === '' && ! $bookable ) {
            return;
        }
        // a composite or bundle (any kit, Model\KitTypes) whose parts are not on the order (removed by hand): nothing to move
        $parent   = KitTypes::isContainer( $product );
        $editable = $bookable && ! $parent && current_user_can( 'edit_shop_orders' );
        $useTime  = $this->uses_time( $item->get_product_id() );
        // an unsaved order: held until when, or no longer held (Includes\DraftHold), in place of the proposal's warning
        $hold = DraftHold::lineNote( $order, [ $item ], $from );
        $why  = $from === '' && ! $hold ? $this->proposed_why( $item, $useTime ) : '';
        echo wp_kses( $this->editor_html( $item, $from, $to, $useTime, $editable, '', '', $why, $editable && $from !== '' && AdminOrderSwap::can() && LineStates::goesOut( $item ), $hold ), self::editor_allowed_html() );
    }

    /**
     * Why a line added on this screen has no dates yet: the dates it was added with (the "Dates
     * for items you add" box) were short of stock, so they were kept aside (Includes\DatesCart).
     * '' for any other line.
     *
     * @return string "Not available on Fri 20 Nov → Sun 22 Nov. Kayak: 1 needed, 0 free. ..."
     */
    public function proposed_why( \WC_Order_Item_Product $item, $useTime ) {
        $from = (string) $item->get_meta( Overbooking::PROPOSED_FROM );
        $to   = (string) $item->get_meta( Overbooking::PROPOSED_TO );
        if ( '' === $from || '' === $to ) {
            return '';
        }
        $text = OverbookAccess::allowed()
            /* translators: 1: the dates the line was added with, 2: what the stock lacks, e.g. "Kayak: 1 needed, 0 free." */
            ? __( 'Not available on %1$s. %2$s Set dates to pick other dates, or to overbook.', 'sales-igniter-rentals-bookings-lite' )
            /* translators: 1: the dates the line was added with, 2: what the stock lacks, e.g. "Kayak: 1 needed, 0 free." */
            : __( 'Not available on %1$s. %2$s Set dates to pick other dates.', 'sales-igniter-rentals-bookings-lite' );
        return sprintf( $text, $this->short_date( $from, $useTime ) . ' ' . sibooking_onward_arrow() . ' ' . $this->short_date( $to, $useTime ), (string) $item->get_meta( Overbooking::PROPOSED_WHY ) );
    }

    /**
     * The words for a composite's or a bundle's lines (Model\KitLines), each a whole sentence or
     * label of its own for the translators.
     *
     * @param string $type KitLines::COMPOSITE | KitLines::BUNDLE | another kit kind (Model\KitTypes), worded as a bundle
     * @return array<string,string> follows, refuse, moves, drift (%s: the parts on other dates)
     */
    public static function kit_words( $type ) {
        if ( KitLines::COMPOSITE !== $type ) {
            return [
                'follows' => __( 'follows the bundle', 'sales-igniter-rentals-bookings-lite' ),
                'refuse'  => __( 'This line is part of a bundle and follows its dates: change the dates on the bundle line.', 'sales-igniter-rentals-bookings-lite' ),
                'moves'   => __( 'The bundled items move with it:', 'sales-igniter-rentals-bookings-lite' ),
                /* translators: %s: the bundled items whose dates differ, e.g. "Kayak × 2, Paddle set × 2" */
                'drift'   => __( 'Some bundled items are on other dates than the bundle (%s). Saving puts every item on the dates chosen here.', 'sales-igniter-rentals-bookings-lite' ),
            ];
        }
        return [
            'follows' => __( 'follows the composite', 'sales-igniter-rentals-bookings-lite' ),
            'refuse'  => __( 'This line is part of a composite and follows its dates: change the dates on the composite line.', 'sales-igniter-rentals-bookings-lite' ),
            'moves'   => __( 'Its components move with it:', 'sales-igniter-rentals-bookings-lite' ),
            /* translators: %s: the components whose dates differ, e.g. "Kayak × 2, Paddle set × 2" */
            'drift'   => __( 'Some components are on other dates than the composite (%s). Saving puts every component on the dates chosen here.', 'sales-igniter-rentals-bookings-lite' ),
        ];
    }

    /**
     * Why a line's dates cannot be edited on their own: it is a part of a composite or bundle,
     * which moves as one from its container's line. '' for any other line.
     *
     * @return string
     */
    public function follows_message( \WC_Order $order, \WC_Order_Item_Product $item ) {
        $kit = KitLines::of( $order, $item );
        return $kit && ! $kit->isParent( $item ) ? self::kit_words( $kit->type )['refuse'] : '';
    }

    /** What editor_html() builds; the panel inside it is filled in by order-dates.js. */
    public static function editor_allowed_html() {
        return [
            'div'    => [ 'class' => true, 'hidden' => true, 'data-item' => true, 'data-order' => true, 'data-product' => true, 'data-editable' => true, 'data-kit' => true, 'data-proposed' => true ],
            'span'   => [ 'class' => true, 'title' => true ],
            'strong' => [],
            'button' => [ 'type' => true, 'class' => true ],
            'svg'    => [ 'width' => true, 'height' => true, 'viewbox' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'aria-hidden' => true ],
            'rect'   => [ 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true ],
            'path'   => [ 'd' => true ],
        ];
    }

    /**
     * @param string $follows a part of a composite or bundle: "follows the composite", shown after its dates
     * @param string $kit     the composite's or bundle's own line: its type (KitLines), for the script
     * @param string $why     a line added without dates because the stock was short (proposed_why())
     * @param array  $hold    an unsaved order's line: Includes\DraftHold::lineNote() (state held | released, text)
     * @return string
     */
    public function editor_html( \WC_Order_Item_Product $item, $from, $to, $useTime, $editable, $follows = '', $kit = '', $why = '', $swap = false, array $hold = [] ) {
        $icon = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 9h18M8 2v4M16 2v4"/></svg>';
        $html  = '<div class="sib-od' . ( $from === '' ? ' sib-od--empty' : '' ) . ( $follows !== '' ? ' sib-od--follows' : '' ) . '" data-item="' . (int) $item->get_id() . '" data-order="' . (int) $item->get_order_id() . '" data-product="' . (int) $item->get_product_id() . '" data-editable="' . ( $editable ? '1' : '0' ) . '"' . ( $kit !== '' ? ' data-kit="' . esc_attr( $kit ) . '"' : '' ) . ( $why !== '' && $editable ? ' data-proposed="1"' : '' ) . '>';
        $html .= '<div class="sib-od-summary">' . $icon . '<span class="sib-od-text">' . $this->summary_html( $from, $to, $useTime, $item->get_product_id(), $item ) . '</span>';
        // "· 3 guests": the party is part of what was booked (guest mode, Guests tab)
        $guests = \Sibooking\Model\Guests::fromOrderItem( $item );
        if ( $guests && ! \Sibooking\Model\Guests::isEmpty( $guests ) ) {
            $html .= ' <span class="sib-od-guests">· ' . esc_html( \Sibooking\Model\Guests::summary( $guests, \Sibooking\Model\Guests::config( $item->get_product_id() ) ) ) . '</span>';
        }
        if ( $follows !== '' ) {
            $html .= ' <span class="sib-od-follows">' . esc_html( $follows ) . '</span>';
        }
        if ( $why !== '' ) {
            $html .= ' <span class="sib-od-clash">' . esc_html( $why ) . '</span>';
        }
        if ( ! empty( $hold['text'] ) ) {
            $html .= ' <span class="sib-od-hold sib-od-hold--' . esc_attr( (string) ( $hold['state'] ?? 'held' ) ) . '">' . esc_html( (string) $hold['text'] ) . '</span>';
        }
        // what has happened to the rental since (W-31): Upcoming, In progress, or another
        // plugin's Out, Overdue, Returned (Model\BookingStates, as on Rentals > Bookings)
        if ( $from !== '' ) {
            foreach ( LineStates::of( $item ) as $state ) {
                $html .= ' <span class="sib-od-state sib-od-state--' . esc_attr( $state[0] ) . '">' . esc_html( $state[1] ) . '</span>';
            }
        }
        // saved over the stock for these dates (MVP-10): a red badge on the line
        if ( $from !== '' && $follows === '' && Overbooking::lineFlagged( $item ) ) {
            $html .= ' <span class="sib-od-over" title="' . esc_attr__( 'Booked over the stock: see the order note.', 'sales-igniter-rentals-bookings-lite' ) . '">' . esc_html__( 'Overbooked', 'sales-igniter-rentals-bookings-lite' ) . '</span>';
        }
        if ( $editable ) {
            $label = $from === '' ? __( 'Set dates', 'sales-igniter-rentals-bookings-lite' ) : __( 'Edit dates', 'sales-igniter-rentals-bookings-lite' );
            $html .= '<button type="button" class="button sib-od-edit">' . esc_html( $label ) . '</button>';
        }
        // another product for the same dates (MVP-08, Includes\AdminOrderSwap)
        if ( $swap ) {
            $html .= '<button type="button" class="button sib-sw-open">' . esc_html__( 'Swap item', 'sales-igniter-rentals-bookings-lite' ) . '</button>';
        }
        $html .= '</div><div class="sib-od-panel" hidden></div></div>';
        return $html;
    }

    /**
     * "Rental: Mon 14 Sep 10:00 → Wed 16 Sep 10:00 · 2 days" (dates as text, no tags inside);
     * "· 3 nights" for a product priced per night, as the storefront words it. $priced: the
     * order line, or the snapshot of the price for these dates (lengthText()).
     */
    public function summary_html( $from, $to, $useTime, $productId = 0, $priced = null ) {
        if ( $from === '' || $to === '' ) {
            return '<strong>' . esc_html__( 'Rental:', 'sales-igniter-rentals-bookings-lite' ) . '</strong> <span class="sib-od-none">' . esc_html__( 'no dates set yet', 'sales-igniter-rentals-bookings-lite' ) . '</span>';
        }
        return '<strong>' . esc_html__( 'Rental:', 'sales-igniter-rentals-bookings-lite' ) . '</strong> '
            . '<span class="sib-od-from">' . esc_html( $this->short_date( $from, $useTime ) ) . '</span>'
            . ' <span class="sib-od-arrow">' . esc_html( sibooking_onward_arrow() ) . '</span> '
            . '<span class="sib-od-to">' . esc_html( $this->short_date( $to, $useTime ) ) . '</span>'
            . ' <span class="sib-od-len">· ' . esc_html( $this->length_label( $from, $to, $useTime, $productId, $priced ) ) . '</span>';
    }

    /** Mon 14 Sep [2027] [10:00 am] */
    public function short_date( $datetime, $useTime ) {
        $ts = strtotime( $datetime );
        if ( ! $ts ) {
            return (string) $datetime;
        }
        $format = 'D j M' . ( gmdate( 'Y', $ts ) !== \Sibooking\Model\Clock::now()->format( 'Y' ) ? ' Y' : '' );
        if ( $useTime ) {
            $format .= ' ' . wc_time_format();
        }
        return date_i18n( $format, $ts );
    }

    /** "2 days", "1 day", "4 hours"; "3 nights" when the product is priced per night (Price::lengthUnit()). */
    public function length_label( $from, $to, $useTime, $productId = 0, $priced = null ) {
        return self::lengthText( $from, $to, $useTime, $productId, $priced );
    }

    /**
     * The rental's length in the storefront's words: the order screen's summary and the
     * cart's "Length" row (Includes\DatesCart).
     *
     * A rental booked by the day says the days its price charged (B07): with $priced, an
     * order line, a cart line or a snapshot of these very dates (Model\Pricing\Unified::chargedDays()),
     * a line sold while "Also charge the return day" was off keeps saying 2 days after the store
     * switched it on. Without one (a line with no snapshot, the classic price), the store's
     * rule for the return day.
     *
     * @param string $from     "Y-m-d H:i:s"
     * @param string $to       "Y-m-d H:i:s" (a date-only end: 00:00 of the return day, or 23:59 of a one-day rental)
     * @param bool   $useTime  a rental with times of day
     * @param int    $productId
     * @param mixed  $priced   what priced these dates: a \WC_Order_Item, a cart line, a snapshot, or null
     * @return string
     */
    public static function lengthText( $from, $to, $useTime, $productId = 0, $priced = null ) {
        $unit    = $productId ? Price::lengthUnit( $productId ) : 'day';
        $seconds = strtotime( $to ) - strtotime( $from );
        if ( $seconds <= 0 ) {
            return Price::lengthText( 1, $unit );
        }
        if ( $useTime && $seconds < DAY_IN_SECONDS ) {
            // the exact length, as the booking bar says it: a 9:00-11:30 departure is 2.5 hours, not
            // "3 hours" (it was rounded to whole hours); under an hour in minutes
            $minutes = (int) round( $seconds / MINUTE_IN_SECONDS );
            if ( $minutes < 60 ) {
                return sprintf( /* translators: %d: minutes */ _n( '%d minute', '%d minutes', max( 1, $minutes ), 'sales-igniter-rentals-bookings-lite' ), max( 1, $minutes ) );
            }
            $hours = round( $minutes / 60, 1 );
            if ( floor( $hours ) == $hours ) {
                return sprintf( /* translators: %d: hours */ _n( '%d hour', '%d hours', (int) $hours, 'sales-igniter-rentals-bookings-lite' ), (int) $hours );
            }
            return sprintf( /* translators: %s: hours */ _n( '%s hour', '%s hours', (int) ceil( $hours ), 'sales-igniter-rentals-bookings-lite' ), number_format_i18n( $hours, 1 ) );
        }
        $charged = ( ! $useTime && null !== $priced ) ? \Sibooking\Model\Pricing\Unified::chargedDays( $priced, $from, $to ) : null;
        if ( null !== $charged ) {
            return Price::lengthText( $charged, $unit );
        }
        $days = max( 1, (int) ceil( $seconds / DAY_IN_SECONDS ) );
        // "Also charge the return day": a date-only rental from the 1st to the 3rd is 3 days
        if ( ! $useTime && $productId && substr( (string) $to, 0, 10 ) > substr( (string) $from, 0, 10 ) && \Sibooking\Model\Pricing\ConfigFactory::countsReturnDay( $productId ) ) {
            $days = max( 1, \Sibooking\Model\Stay::nights( $from, $to ) ) + 1;
        }
        return Price::lengthText( $days, $unit );
    }

    /* ----------------------------------------------------------------- rules */

    public function rental_type( $product_id ) {
        return \Sibooking\Model\RentalTypes::of( $product_id );
    }

    public function uses_time( $product_id ) {
        /**
         * Whether the order screen's date editor, Api::moveRentalLine() and the cart's duration
         * keep the times of a product's lines. Default: whether its rental type asks the shopper for a time.
         * A type whose times come from somewhere else (set departures) answers true.
         *
         * @since 1.0.17
         *
         * @param bool $useTime
         * @param int  $productId
         */
        return (bool) apply_filters( 'sibooking_order_dates_use_time', \Sibooking\Model\RentalTypes::usesTime( $this->rental_type( $product_id ) ), (int) $product_id );
    }

    /**
     * Compose the stored 'Y-m-d H:i:s' pair from the editor's date / time fields,
     * following the cart's conventions (DatesCart::getDatesPostorGlobal): a date-only
     * rental runs 00:00 → 00:00 of the last day, or → 23:59 when it is a single day.
     *
     * @return array{0:string,1:string}|\WP_Error
     */
    public function normalize_range( $fromDate, $toDate, $fromTime, $toTime, $useTime ) {
        $fromDate = trim( (string) $fromDate );
        $toDate   = trim( (string) $toDate );
        // accept a full datetime in the date field too (the save path posts what apply() stored)
        if ( preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{1,2}:\d{2})/', $fromDate, $m ) ) {
            $fromDate = $m[1];
            $fromTime = $fromTime !== '' ? $fromTime : $m[2];
        }
        if ( preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{1,2}:\d{2})/', $toDate, $m ) ) {
            $toDate = $m[1];
            $toTime = $toTime !== '' ? $toTime : $m[2];
        }
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $fromDate ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $toDate ) ) {
            return new \WP_Error( 'sibooking_dates', __( 'Pick a start and an end date', 'sales-igniter-rentals-bookings-lite' ) );
        }
        try {
            if ( $useTime ) {
                if ( $fromTime === '' || $toTime === '' ) {
                    return new \WP_Error( 'sibooking_dates', __( 'Set the start and end times', 'sales-igniter-rentals-bookings-lite' ) );
                }
                $from = $fromDate . ' ' . Carbon::parse( $fromTime )->format( 'H:i:00' );
                $to   = $toDate . ' ' . Carbon::parse( $toTime )->format( 'H:i:00' );
            } else {
                $from = $fromDate . ' 00:00:00';
                $to   = Carbon::parse( $toDate )->diffInDays( Carbon::parse( $fromDate ) ) < 1 ? $toDate . ' 23:59:00' : $toDate . ' 00:00:00';
            }
            if ( Carbon::parse( $to )->lessThanOrEqualTo( Carbon::parse( $from ) ) ) {
                return new \WP_Error( 'sibooking_dates', __( 'The end must be after the start', 'sales-igniter-rentals-bookings-lite' ) );
            }
        } catch ( \Throwable $e ) {
            return new \WP_Error( 'sibooking_dates', __( 'Those dates could not be read', 'sales-igniter-rentals-bookings-lite' ) );
        }
        return [ $from, $to ];
    }

    /**
     * What the editor's calendar needs for one line: rental type, the line's current
     * dates and quantity, closed days, the days fully booked by OTHER orders for the
     * line's quantity, and the current line total.
     */
    public function calendar_data( \WC_Order $order, \WC_Order_Item_Product $item ) {
        $kit = KitLines::of( $order, $item );
        if ( $kit && $kit->isParent( $item ) ) {
            return $this->kit_calendar_data( $order, $kit );
        }
        return $this->for_line( $order, $item, function () use ( $order, $item ) {
            return $this->line_calendar_data( $order, $item );
        } );
    }

    /**
     * Run an availability read for one order line between `sibooking_order_line_begin`
     * and `sibooking_order_line_end` ( $item, $order ), so an add-on that splits stock
     * (by location, say) can answer for the line's own share. Nothing in this plugin
     * listens; the end action fires however the read ends.
     */
    private function for_line( \WC_Order $order, \WC_Order_Item_Product $item, callable $fn ) {
        /**
         * An availability read for one order line begins: the order screen's rental editor, a
         * line added there, the check after an order save, a reopened order. An add-on that
         * splits stock (by location, say) answers the reads that follow for the line's own
         * share, until `sibooking_order_line_end`. Nothing in this plugin listens.
         *
         * @since 1.0.9
         *
         * @param \WC_Order_Item_Product $item
         * @param \WC_Order              $order
         */
        do_action( 'sibooking_order_line_begin', $item, $order );
        try {
            return $fn();
        } finally {
            /**
             * The availability read for one order line is over (see `sibooking_order_line_begin`);
             * fires however the read ended.
             *
             * @since 1.0.9
             *
             * @param \WC_Order_Item_Product $item
             * @param \WC_Order              $order
             */
            do_action( 'sibooking_order_line_end', $item, $order );
        }
    }

    private function line_calendar_data( \WC_Order $order, \WC_Order_Item_Product $item ) {
        $pid  = $item->get_product_id();
        $qty  = max( 1, (int) $item->get_quantity() );
        // Ajax\Calendar excludes the order's own reservations from the inventory
        // (third argument), so the line's current days are not greyed out
        // a variation's line reads its own pool of stock (DATA-03)
        $data = $this->calendar->getCalendarData( null, $pid, [ $order->get_id() ], (int) $item->get_variation_id() );
        $full = $this->inventory->removeQuantityBelow( (array) $data['fullybooked_dates'], (int) $data['inventoryQuantity'], $qty );
        $fullDays = array_values( array_unique( array_map( function ( $d ) { return $d['date']; }, $full ) ) );
        sort( $fullDays );
        $config  = new CalendarConfig();
        $useTime = $this->uses_time( $pid );
        $from    = (string) $item->get_meta( 'sibooking-from' );
        $to      = (string) $item->get_meta( 'sibooking-to' );
        return [
            'item_id'         => $item->get_id(),
            'order_id'        => $order->get_id(),
            'product_id'      => $pid,
            'type'            => $data['calendarType'],
            'use_time'        => $useTime,
            'from'            => $from,
            'to'              => $to,
            'quantity'        => $qty,
            'stock'           => (int) $data['inventoryQuantity'],
            'full'            => $fullDays,
            // units other orders hold on each day they book whole (MVP-10: "2 of 3 free", the amber dot)
            'booked'          => self::booked_days( (array) $data['fullybooked_dates'] ),
            'closed'          => array_values( (array) $data['disabled_dates'] ),
            'closed_start'    => array_values( (array) $data['disabled_dates_start'] ),
            'closed_end'      => array_values( (array) $data['disabled_dates_end'] ),
            'store_open'      => $data['storeopen'],
            'store_close'     => $data['storeclose'],
            'slot'            => (int) ( new CalendarStyle() )->getSlotInterval(),
            'min_length'      => $config->getMinBookingLength( $pid ),
            'max_length'      => $config->getMaxBookingLength( $pid ),
            'max_future'      => $data['maxFutureDaysDate'],
            'time_format'     => wc_time_format(),
            // what the line costs as entered, before coupons: the figure a new price is compared with
            'line_total'      => OrderLinePrice::asEntered( $item ),
            'line_total_html' => wc_price( OrderLinePrice::asEntered( $item ), [ 'currency' => $order->get_currency() ] ),
            'paid'            => $order->is_paid(),
            'reprice_default' => ! $order->is_paid(),
            'summary'         => $this->summary_html( $from, $to, $useTime, $pid, $item ),
            'guests'          => $this->guest_editor_data( $item ),
            // a line added with dates the stock could not cover: the editor opens on them
            'proposed_from'   => $from === '' ? (string) $item->get_meta( Overbooking::PROPOSED_FROM ) : '',
            'proposed_to'     => $from === '' ? (string) $item->get_meta( Overbooking::PROPOSED_TO ) : '',
            // a rental with times: the reservations in the way, for the times the script marks
            // busy as the storefront's slot grid does (sibookingCalendarRules.js slotsFor())
            'rules'           => $useTime ? [ [ 'qty' => $qty, 'data' => self::slot_rules( $data, (array) $data['inventoryArray'], (int) $data['inventoryQuantity'], (int) ( $data['turnoverBeforeMinutes'] ?? 0 ), (int) ( $data['turnoverAfterMinutes'] ?? 0 ) ) ] ] : [],
        ];
    }

    /**
     * What sibookingCalendarRules.js slotsFor() reads to mark a time busy for one pool of stock:
     * its reservations (this order left out, each widened by its own turnover when it was
     * written), its stock, the store's hours and slot step, and the new rental's own turnover.
     * No earliest start: staff may book before it.
     *
     * @param array $data      the line's calendar data (Ajax\Calendar::getCalendarData())
     * @param array $intervals the pool's inventory array
     * @return array
     */
    private static function slot_rules( array $data, array $intervals, $stock, $before, $after ) {
        return [
            'inventoryArray'        => array_values( $intervals ),
            'inventoryQuantity'     => (int) $stock,
            'storeopen'             => $data['storeopen'] ?? ( $data['store_open'] ?? '' ),
            'storeclose'            => $data['storeclose'] ?? ( $data['store_close'] ?? '' ),
            'ui'                    => [ 'slotInterval' => (int) ( new CalendarStyle() )->getSlotInterval() ],
            'turnoverBeforeMinutes' => (int) $before,
            'turnoverAfterMinutes'  => (int) $after,
        ];
    }

    /**
     * The line's party for the editor, or null when the product counts no guests:
     * the rows to show (label, min, max) and the values now on the line.
     */
    private function guest_editor_data( \WC_Order_Item_Product $item ) {
        $config = Guests::config( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() );
        if ( Guests::MODE_OFF === $config['mode'] ) {
            return null;
        }
        $party = Guests::fromOrderItem( $item );
        if ( ! $party || Guests::isEmpty( $party ) ) {
            $party = Guests::resolve( $config, [], (int) $item->get_quantity() );
        }
        $rows = [];
        foreach ( $config['rows'] as $key => $row ) {
            $value = 'guests' === $key || 'adults' === $key
                ? ( 'adults' === $key && ( $party['adults'] || $party['children'] ) ? $party['adults'] : $party['guests'] )
                : $party[ $key ];
            $rows[] = [ 'key' => $key, 'label' => $row['label'], 'min' => (int) $row['min'], 'max' => null === $row['max'] ? null : (int) $row['max'], 'value' => (int) $value ];
        }
        return [
            'mode'    => $config['mode'],
            'rows'    => $rows,
            'label'   => __( 'Guests', 'sales-igniter-rentals-bookings-lite' ),
            'summary' => Guests::summary( $party ),
        ];
    }

    /**
     * A posted party for the editor (guests_guests, guests_adults, ...), or null when
     * none was posted (keep the line's own).
     *
     * @param array $fields
     * @return array<string,int>|null
     */
    public static function posted_guests( array $fields ) {
        $raw = [];
        foreach ( Guests::KEYS as $key ) {
            if ( isset( $fields[ 'guests_' . $key ] ) && '' !== $fields[ 'guests_' . $key ] && is_scalar( $fields[ 'guests_' . $key ] ) ) {
                $raw[ $key ] = (int) $fields[ 'guests_' . $key ];
            }
        }
        return $raw ? Guests::normalize( $raw ) : null;
    }

    /**
     * Validate a proposed range for a line and price it. Availability is checked
     * against every other order's reservations (this order's rows are excluded) for
     * the line's quantity, with the product's buffers applied to the new range the
     * way they will be stored.
     *
     * A composite's or bundle's line is checked as the whole kit (every part, its quantity and
     * its own turnover; `kit`, and the line by line prices in `lines`); one of its parts is
     * refused, as it follows the kit.
     *
     * The result always has `ok`, `errors` (string[]), `from`, `to`, `available` (int) and `price`
     * (array|null); a line's check adds `unchanged`, `guests`, `quantity`, `summary`, and when the
     * stock or the store's rules stand in the way `shortfall`, `rules` and `override` (MVP-03/10).
     *
     * @return array<string,mixed>
     */
    public function check( \WC_Order $order, \WC_Order_Item_Product $item, $from, $to, $guests = null ) {
        $kit = KitLines::of( $order, $item );
        if ( $kit ) {
            if ( ! $kit->isParent( $item ) ) {
                // a part follows its composite or bundle: never moved on its own
                $message = self::kit_words( $kit->type )['refuse'];
                return [ 'ok' => false, 'errors' => [ $message ], 'from' => $from, 'to' => $to, 'available' => 0, 'price' => null, 'unchanged' => false, 'guests' => null, 'quantity' => (int) $item->get_quantity() ];
            }
            return $this->kit_check( $order, $kit, $from, $to );
        }
        return $this->for_line( $order, $item, function () use ( $order, $item, $from, $to, $guests ) {
            return $this->line_check( $order, $item, $from, $to, $guests );
        } );
    }

    /**
     * What the stock lacks for a rental line added on this screen with the dates of the "Dates
     * for items you add" box (Includes\DatesCart): every live booking counts, this order's other
     * lines too, since the new line holds none yet. Null when the units are free, and for a
     * composite or bundle (its parts arrive as lines of their own, undated: "Set dates" checks
     * the whole kit).
     *
     * @param string $from as the line would store it
     * @param string $to
     * @return array|null Model\Overbooking::shortfall()
     */
    public function add_shortfall( \WC_Order $order, \WC_Order_Item_Product $item, $from, $to ) {
        $product = $item->get_product();
        if ( ! $product || KitTypes::isContainer( $product ) ) {
            return null;
        }
        return $this->for_line( $order, $item, function () use ( $item, $from, $to ) {
            $pid = $item->get_product_id();
            $qty = max( 1, (int) $item->get_quantity() );
            // sibooking_end_datetime_for_buffer is documented in Includes/Order.php
            $endForBuffer = apply_filters( 'sibooking_end_datetime_for_buffer', $to, $item );
            // the window the booking row will hold, buffered as Includes\Order writes it
            $stay = [ 'line' => $item, 'parent' => Order::kitParentId( $item ), 'nightly' => Order::lineNightly( $item ), 'returnDayFree' => Order::lineReturnDayFree( $item ) ];
            $sb   = $this->buffer->calculateBufferBeforeStartDate( $pid, $from, $stay );
            $eb   = $this->buffer->calculateBufferAfterEndDate( $pid, $endForBuffer, $stay + [ 'start' => $from ] );
            $pool = StockPool::forItem( $item );
            $free = (int) $this->inventory->getAvailableQuantity( $pool, $sb, $eb, [] );
            return $free < $qty ? Overbooking::shortfall( $pool, $sb, $eb, $qty, $free, [], $item->get_name(), $this->uses_time( $pid ) ) : null;
        } );
    }

    /**
     * What the stock lacks for a line about to be booked by an order save (Includes\AdminOrder, the
     * overbook gap closed in Lite 1.0.22): its dates as the line has them, buffered as Includes\Order
     * writes the row, counted with every live booking plus the lines this same save books before it
     * ($taken, per pool of stock: [ s, e, q, t ] rows). When the units are free the line's own window is
     * added to $taken and null is answered; otherwise its Model\Overbooking::shortfall(), with `own`
     * true when only the lines in $taken make it short.
     *
     * @param array $taken pool => reservations this save books (read and extended)
     * @return array|null
     */
    public function save_shortfall( \WC_Order $order, \WC_Order_Item_Product $item, array &$taken ) {
        return $this->for_line( $order, $item, function () use ( $item, &$taken ) {
            $pid  = $item->get_product_id();
            $from = (string) $item->get_meta( 'sibooking-from' );
            $qty  = max( 1, (int) $item->get_quantity() );
            // sibooking_end_datetime_for_buffer is documented in Includes/Order.php
            $endForBuffer = apply_filters( 'sibooking_end_datetime_for_buffer', $item->get_meta( 'sibooking-to' ), $item );
            $stay = [ 'line' => $item, 'parent' => Order::kitParentId( $item ), 'nightly' => Order::lineNightly( $item ), 'returnDayFree' => Order::lineReturnDayFree( $item ) ];
            $sb   = $this->buffer->calculateBufferBeforeStartDate( $pid, $from, $stay );
            $eb   = $this->buffer->calculateBufferAfterEndDate( $pid, $endForBuffer, $stay + [ 'start' => $from ] );
            $pool = (int) StockPool::forItem( $item );
            $mine = array_values( (array) ( $taken[ $pool ] ?? [] ) );
            $free = $mine
                ? (int) $this->inventory->getAvailableQuantity( $pool, $sb, $eb, [], ( new \Sibooking\Model\InventoryArray() )->buildInventoryArrayFromReservations( array_merge( $this->bookings->getReservationsForProduct( $pool, $sb, $eb ), $mine ) ) )
                : (int) $this->inventory->getAvailableQuantity( $pool, $sb, $eb, [] );
            if ( $free < $qty ) {
                $short = Overbooking::shortfall( $pool, $sb, $eb, $qty, $free, [], $item->get_name(), $this->uses_time( $pid ) );
                // short only because of this save's own lines (two new lines for the last unit)
                $short['own'] = $mine && (int) $this->inventory->getAvailableQuantity( $pool, $sb, $eb, [] ) >= $qty;
                return $short;
            }
            $taken[ $pool ][] = [ 's' => $sb, 'e' => $eb, 'q' => $qty, 't' => 'o' ];
            return null;
        } );
    }

    private function line_check( \WC_Order $order, \WC_Order_Item_Product $item, $from, $to, $guests = null ) {
        $pid   = $item->get_product_id();
        $qty   = max( 1, (int) $item->get_quantity() );
        // the party: the one posted by the editor, else the line's own. Seats are the
        // quantity, so a new party of a seats product books that many units
        $gConfig = Guests::config( $item->get_variation_id() ? $item->get_variation_id() : $pid );
        $party   = [];
        if ( Guests::MODE_OFF !== $gConfig['mode'] ) {
            $party = is_array( $guests ) ? Guests::resolve( $gConfig, $guests, $qty ) : Guests::fromOrderItem( $item );
            if ( ! $party || Guests::isEmpty( $party ) ) {
                $party = Guests::resolve( $gConfig, [], $qty );
            }
            if ( Guests::MODE_PERSON === $gConfig['mode'] ) {
                $qty = Guests::seats( $gConfig, $party );
            }
        }
        $range = $this->normalize_range( $from, $to, '', '', $this->uses_time( $pid ) );
        if ( is_wp_error( $range ) ) {
            return [ 'ok' => false, 'errors' => [ $range->get_error_message() ], 'from' => $from, 'to' => $to, 'available' => 0, 'price' => null ];
        }
        list( $from, $to ) = $range;
        $errors = [];
        // the rules every entry point shares (Model\Availability, AVAIL-02): closed days, the
        // stay or rental length (a stay is at least one night), under the line's own rule; staff
        // may book before the earliest start, and the stock is counted below with this order left out
        $nightly = \Sibooking\Includes\Order::lineNightly( $item );
        foreach ( \Sibooking\Model\Availability::check( $pid, $from, $to, $qty, [
            'source'        => 'admin',
            'skip'          => [ \Sibooking\Model\Availability::TOO_EARLY, \Sibooking\Model\Availability::STOCK ],
            'nightly'       => $nightly,
            'returnDayFree' => \Sibooking\Includes\Order::lineReturnDayFree( $item ),
            'line'          => $item,
        ] ) as $reason => $message ) {
            $errors[] = \Sibooking\Model\Availability::CLOSED === $reason ? __( 'The start or end date falls on a closed day', 'sales-igniter-rentals-bookings-lite' ) : $message;
        }
        if ( $party ) {
            foreach ( Guests::errors( $gConfig, $party, $qty ) as $message ) {
                $errors[] = $message;
            }
        }
        // what the rules say: staff are warned and may save anyway, as for a shortfall of stock
        // (the owner, MVP-03: the admin check informs, it never blocks; only unreadable dates refuse)
        $rules = $errors;

        // units free for the buffered range, this order's own rows left out
        $endForBuffer = apply_filters( 'sibooking_end_datetime_for_buffer', $to, $item );
        // the line's own rule (a stay of nights frees its check-out day, Model\Stay; "Days: can go
        // out again on the return day" frees its return day, Model\Buffer)
        $stay = [ 'nightly' => \Sibooking\Includes\Order::lineNightly( $item ), 'returnDayFree' => \Sibooking\Includes\Order::lineReturnDayFree( $item ) ];
        $sb = $this->buffer->calculateBufferBeforeStartDate( $pid, $from, $stay );
        $eb = $this->buffer->calculateBufferAfterEndDate( $pid, $endForBuffer, $stay + [ 'start' => $from ] );
        // the line's pool of stock: its variation's (own or the parent's), else the product's (DATA-03)
        $stockId   = (int) $item->get_variation_id() > 0 ? (int) $item->get_variation_id() : $pid;
        $available = (int) $this->inventory->getAvailableQuantity( $stockId, $sb, $eb, [ $order->get_id() ] );
        $shortfall = [];
        if ( $available < $qty ) {
            $errors[] = sprintf(
                /* translators: 1: units available, 2: units needed */
                _n( 'Only %1$d of the %2$d units needed is free for these dates', 'Only %1$d of the %2$d units needed are free for these dates', max( 0, $available ), 'sales-igniter-rentals-bookings-lite' ),
                max( 0, $available ), $qty
            );
            // who is in the way, for the warning and the override's note
            $shortfall[] = Overbooking::shortfall( $stockId, $sb, $eb, $qty, $available, [ $order->get_id() ], $item->get_name(), $this->uses_time( $pid ) );
        }

        $price = null;
        try {
            $product = $item->get_product();
            if ( $product ) {
                $dates = apply_filters( 'sibooking_adjustdates_beforeadminorder', [ 'start' => $from, 'end' => $to ], $item );
                // the whole line, party and guest fees included (PriceCalculation::linePrice)
                $line  = ( new PriceCalculation() )->linePrice( $pid, $dates['start'], $dates['end'], $qty, $party, [ 'order_item' => $item ] );
                $unit  = PriceCalculation::averageUnit( $line );
                $total = round( (float) $line['total'], wc_get_price_decimals() );
                // compared with what the line costs as entered and before coupons, as the new price
                // is: get_total() is excluding tax and after coupons, so a store that enters prices
                // with tax saw a "+tax" difference with the dates unchanged (PRC-09)
                $cur   = round( OrderLinePrice::asEntered( $item ), wc_get_price_decimals() );
                $price = [
                    'unit'            => $unit,
                    'quantity'        => $qty,
                    'total'           => $total,
                    'total_html'      => wc_price( $total, [ 'currency' => $order->get_currency() ] ),
                    'line_total'      => $cur,
                    'line_total_html' => wc_price( $cur, [ 'currency' => $order->get_currency() ] ),
                    'diff'            => round( $total - $cur, wc_get_price_decimals() ),
                    'diff_html'       => ( $total - $cur >= 0 ? '+' : '−' ) . wc_price( abs( $total - $cur ), [ 'currency' => $order->get_currency() ] ),
                    // unified pricing: what apply() stores on the line when it takes this price
                    'snapshot'        => \Sibooking\Model\Pricing\Unified::snapshotJson( $line ),
                ];
            }
        } catch ( \Throwable $e ) {
            \Sibooking\Model\PricingGuard::record( $e, [ 'product_id' => (int) $pid, 'start' => $from, 'end' => $to, 'path' => 'admin_order_dates' ] );
            $price = null;
        }

        return [
            'ok'        => empty( $errors ),
            'errors'    => $errors,
            'from'      => $from,
            'to'        => $to,
            'available' => $available,
            'price'     => $price,
            // the length the new price charges (none when the price could not be worked out)
            'summary'   => $this->summary_html( $from, $to, $this->uses_time( $pid ), $pid, $price['snapshot'] ?? null ),
            'unchanged' => $from === (string) $item->get_meta( 'sibooking-from' ) && $to === (string) $item->get_meta( 'sibooking-to' )
                && ( ! $party || Guests::toMeta( $party ) === Guests::toMeta( Guests::fromOrderItem( $item ) ) ),
            'guests'    => $party ? Guests::normalize( $party ) : null,
            'quantity'  => $qty,
            // staff may save the dates anyway (apply()'s $override): a shortfall of stock is an
            // overbooking, only for those who may overbook (MVP-13); a rule (closed day, length,
            // party) is noted
            'override'  => ! empty( $errors ) && ( ! $shortfall || OverbookAccess::allowed() ),
            'denied'    => $shortfall && ! OverbookAccess::allowed() ? OverbookAccess::denied() : '',
            'shortfall' => $shortfall,
            'rules'     => $rules,
            // what another plugin offers beside the overbook confirm
            'shortfall_actions' => Overbooking::actions( $shortfall, self::shortfall_context( 'order', $order, $item, $from, $to ) ),
        ];
    }

    /** What the shortfall hooks are told about a save (Model\Overbooking::actions()). */
    private static function shortfall_context( $source, \WC_Order $order, \WC_Order_Item_Product $item, $from, $to ) {
        return [ 'source' => $source, 'order' => $order, 'item' => $item, 'booking' => 0, 'from' => $from, 'to' => $to ];
    }

    /**
     * The check, once another plugin answered for the units the stock lacks: no shortfall left, so
     * no overbooking and no capability needed. `covered` keeps what it answered for. A rule the
     * dates break is still there, to confirm as ever.
     *
     * @param array $result  check() or kit_check()
     * @param array $context shortfall_context()
     * @return array
     */
    private static function answered_for( array $result, array $context ) {
        if ( ! empty( $result['ok'] ) || empty( $result['shortfall'] ) || ! Overbooking::confirmed( $result['shortfall'], $context ) ) {
            return $result;
        }
        $result['covered']   = $result['shortfall'];
        $result['shortfall'] = [];
        $result['errors']    = (array) ( $result['rules'] ?? [] );
        $result['ok']        = ! $result['errors'];
        $result['override']  = ! $result['ok'];
        $result['denied']    = '';
        return $result;
    }

    /**
     * Change a line's rental dates: item meta, booking row in place (buffers
     * recalculated; a line without a row yet gets one), optional re-pricing, order
     * note. Nothing is written when check() refuses, unless staff confirmed it ($override,
     * MVP-03: the order screen informs, it never blocks; only dates that cannot be read refuse).
     * Then the dates are written and recorded: a shortfall of stock as an overbooking
     * (Model\Overbooking::record(): a private order note naming who and what, the order's
     * double-booking record, an admin alert), a rule they break (a closed day, the rental
     * length, the party) in a private order note (Model\Overbooking::recordRules()).
     * A shortfall of stock is confirmed only by someone who may overbook (MVP-13,
     * Includes\OverbookAccess): anyone else's $override is refused (`sibooking_overbook_denied`)
     * and nothing is written; a broken rule alone stays theirs to confirm.
     *
     * @param  bool     $reprice  set the line total to the price for the new dates
     * @param  int|null $user_id  who is changing them (defaults to the current user)
     * @param  bool     $override save the dates although the stock cannot cover them
     * @return array|\WP_Error
     */
    public function apply( \WC_Order $order, \WC_Order_Item_Product $item, $from, $to, $reprice = true, $user_id = null, $guests = null, $override = false ) {
        $kit = KitLines::of( $order, $item );
        if ( $kit ) {
            if ( ! $kit->isParent( $item ) ) {
                $message = self::kit_words( $kit->type )['refuse'];
                return new \WP_Error( 'sibooking_dates', $message, [ 'errors' => [ $message ] ] );
            }
            return $this->kit_apply( $order, $kit, $from, $to, $reprice, $user_id, $override );
        }
        $result   = $this->check( $order, $item, $from, $to, $guests );
        $context  = self::shortfall_context( 'order', $order, $item, $result['from'], $result['to'] );
        $result   = self::answered_for( $result, $context );
        if ( ! $result['ok'] && $override && ! empty( $result['shortfall'] ) ) {
            // an overbooking needs the capability (MVP-13): refused, nothing written
            if ( ! OverbookAccess::allowed( $user_id ) ) {
                return OverbookAccess::refuse( $result );
            }
            $result['override'] = true;
        }
        $overridden = ! $result['ok'] && $override && ! empty( $result['override'] );
        if ( ! $result['ok'] && ! $overridden ) {
            return new \WP_Error( 'sibooking_dates', implode( ' ', $result['errors'] ), $result );
        }
        $covered = (array) ( $result['covered'] ?? [] );
        $from = $result['from'];
        $to   = $result['to'];
        $pid  = $item->get_product_id();
        $oldFrom = (string) $item->get_meta( 'sibooking-from' );
        $oldTo   = (string) $item->get_meta( 'sibooking-to' );
        $datesChanged = $oldFrom !== $from || $oldTo !== $to;
        $oldParty     = Guests::fromOrderItem( $item );
        $partyChanged = ! empty( $result['guests'] ) && Guests::toMeta( $result['guests'] ) !== Guests::toMeta( $oldParty );
        $priceChanged = $reprice && $result['price'] && abs( $result['price']['diff'] ) >= 0.005;
        if ( $partyChanged ) {
            // the party is part of what was booked: its meta, and a seats line's quantity
            foreach ( Guests::KEYS as $key ) {
                $item->delete_meta_data( Guests::PREFIX . $key );
            }
            foreach ( Guests::toMeta( $result['guests'] ) as $name => $value ) {
                $item->add_meta_data( $name, $value );
            }
            if ( (int) $result['quantity'] !== (int) $item->get_quantity() ) {
                $item->set_quantity( (int) $result['quantity'] );
            }
            $item->save();
        }
        if ( ! $datesChanged && ! $priceChanged && ! $partyChanged ) {
            $bookingId = (int) ( $this->booking_row( $order, $item )->booking_id ?? 0 );
            if ( $covered ) {
                Overbooking::covered( $item, [ (int) $item->get_id() => $bookingId ], $covered, $context );
            }
            return [ 'changed' => false, 'covered' => (bool) $covered, 'from' => $from, 'to' => $to, 'summary' => $result['summary'], 'booking_id' => $bookingId ];
        }

        // 1. item meta (dates kept aside when the line was added short of stock are now settled)
        foreach ( [ Overbooking::PROPOSED_FROM, Overbooking::PROPOSED_TO, Overbooking::PROPOSED_WHY ] as $key ) {
            $item->delete_meta_data( $key );
        }
        $this->order->update_order_item_dates( $item, $from, $to );

        // 2. booking row -- in place, so the booking id and its send / return progress survive
        $endForBuffer = apply_filters( 'sibooking_end_datetime_for_buffer', $to, $item );
        $stay = [ 'nightly' => \Sibooking\Includes\Order::lineNightly( $item ), 'returnDayFree' => \Sibooking\Includes\Order::lineReturnDayFree( $item ) ];
        $sb  = $this->buffer->calculateBufferBeforeStartDate( $pid, $from, $stay );
        $eb  = $this->buffer->calculateBufferAfterEndDate( $pid, $endForBuffer, $stay + [ 'start' => $from ] );
        $row = $this->booking_row( $order, $item );
        if ( $row ) {
            $this->bookings->update( $row->booking_id, [
                'quantity'                   => $item->get_quantity(),
                'start_datetime'             => $from,
                'start_with_buffer_datetime' => $sb,
                'end_datetime'               => $to,
                'end_with_buffer_datetime'   => $eb,
                'is_booked'                  => in_array( $order->get_status(), $this->order->released_statuses(), true ) ? 0 : 1,
            ] + ( DraftHold::revives( $order, $item ) ? [ 'delete_status' => 0 ] : [] ) );
            $bookingId = (int) $row->booking_id;
        } else {
            $this->order->saveOrUpdateBookings( $item, $sb, $eb, 'new' );
            $new       = $this->booking_row( $order, $item );
            $bookingId = $new ? (int) $new->booking_id : 0;
        }

        // 3. price: as entered, written excluding tax as WooCommerce stores a line, and keeping the
        // line's coupon discount (this wrote subtotal = total = the price as entered: tax charged
        // twice on a store that enters prices with tax, and the coupon dropped -- PRC-09)
        $oldTotal = OrderLinePrice::asEntered( $item );
        $newTotal = $oldTotal;
        if ( $priceChanged ) {
            $newTotal = (float) $result['price']['total'];
            OrderLinePrice::write( $item, $newTotal, true );
            // the line now costs the price for its new dates: so does its snapshot (none: the classic price)
            if ( ! empty( $result['price']['snapshot'] ) ) {
                $item->update_meta_data( \Sibooking\Model\Pricing\Unified::SNAPSHOT_META, $result['price']['snapshot'] );
            } else {
                $item->delete_meta_data( \Sibooking\Model\Pricing\Unified::SNAPSHOT_META );
            }
            $item->save();
            $order->calculate_totals();
        }

        // 4. note
        $user = $user_id ? get_userdata( $user_id ) : wp_get_current_user();
        $who  = $user && $user->exists() ? $user->display_name : __( 'the system', 'sales-igniter-rentals-bookings-lite' );
        $useTime = $this->uses_time( $pid );
        if ( $partyChanged ) {
            // "... party changed from 2 guests to 3 guests ..."; the dates part, if any, follows
            $partyNote = sprintf(
                /* translators: 1: line item name, 2: old party, 3: new party, 4: user */
                __( 'Guests for %1$s changed from %2$s to %3$s by %4$s.', 'sales-igniter-rentals-bookings-lite' ),
                $item->get_name(),
                $oldParty ? Guests::summary( $oldParty ) : __( '(none)', 'sales-igniter-rentals-bookings-lite' ),
                Guests::summary( $result['guests'] ),
                $who
            );
        }
        if ( $datesChanged ) {
            $note = sprintf(
                /* translators: 1 item name, 2 old dates, 3 new dates, 4 user */
                __( 'Rental dates for %1$s changed from %2$s to %3$s by %4$s.', 'sales-igniter-rentals-bookings-lite' ),
                $item->get_name(),
                $oldFrom !== '' ? $this->short_date( $oldFrom, $useTime ) . ' ' . sibooking_onward_arrow() . ' ' . $this->short_date( $oldTo, $useTime ) : __( '(no dates)', 'sales-igniter-rentals-bookings-lite' ),
                $this->short_date( $from, $useTime ) . ' ' . sibooking_onward_arrow() . ' ' . $this->short_date( $to, $useTime ),
                $who
            );
        } elseif ( $partyChanged ) {
            $note = $partyNote;
            $partyNote = '';
        } else {
            $note = sprintf( /* translators: 1: line item name, 2: user name */ __( 'Rental line %1$s re-priced by %2$s.', 'sales-igniter-rentals-bookings-lite' ), $item->get_name(), $who );
        }
        if ( ! empty( $partyNote ) ) {
            $note = $partyNote . ' ' . $note;
        }
        if ( $priceChanged ) {
            $note .= ' ' . sprintf( /* translators: 1: old total, 2: new total */ __( 'Line total %1$s → %2$s.', 'sales-igniter-rentals-bookings-lite' ), wc_price( $oldTotal ), wc_price( $newTotal ) );
        } elseif ( $result['price'] && abs( $result['price']['diff'] ) >= 0.005 ) {
            $note .= ' ' . sprintf( /* translators: 1: current total, 2: price for the new dates */ __( 'Line total left at %1$s (price for the new dates would be %2$s).', 'sales-igniter-rentals-bookings-lite' ), wc_price( $oldTotal ), wc_price( $result['price']['total'] ) );
        }
        $order->add_order_note( wp_strip_all_tags( html_entity_decode( $note, ENT_QUOTES, 'UTF-8' ) ), 0, (bool) ( $user && $user->exists() ) );
        if ( $overridden ) {
            $uid = $user && $user->exists() ? (int) $user->ID : 0;
            Overbooking::recordRules( $order, $item->get_name(), $result['rules'], $uid );
            Overbooking::record( $order, Overbooking::OVERRIDE, $result['shortfall'], $uid, (int) $item->get_id() );
        }
        if ( $covered ) {
            Overbooking::covered( $item, [ (int) $item->get_id() => $bookingId ], $covered, $context );
        }

        do_action( 'sibooking_admin_order_dates_changed', $order, $item, $from, $to, $oldFrom, $oldTo );

        return [
            'overridden'  => $overridden,
            'overbooked'  => $overridden && ! empty( $result['shortfall'] ),
            'covered'     => (bool) $covered,
            'changed'     => true,
            'from'        => $from,
            'to'          => $to,
            'booking_id'  => $bookingId,
            'repriced'    => $priceChanged,
            'line_total'  => $newTotal,
            'order_total' => (float) $order->get_total(),
            'summary'     => $this->summary_html( $from, $to, $useTime, $item->get_product_id(), $item ),
            'guests'      => $result['guests'],
        ];
    }

    /**
     * The most units other orders hold on each day they book whole: [ 'Y-m-d' => units ], from
     * the calendar's fully booked days (Model\Inventory::getFullyBookedDays(), one entry per day
     * and booking run).
     *
     * @param array $days [ [ 'date' => 'Y-m-d', 'quantity' => int ], ... ]
     * @return array<string,int>
     */
    public static function booked_days( array $days ) {
        $out = [];
        foreach ( $days as $d ) {
            $day = substr( (string) ( $d['date'] ?? '' ), 0, 10 );
            if ( $day === '' ) {
                continue;
            }
            $out[ $day ] = max( $out[ $day ] ?? 0, (int) ( $d['quantity'] ?? 0 ) );
        }
        ksort( $out );
        return $out;
    }

    /* ------------------------------------------------- composites and bundles */

    /**
     * The editor's data for a composite or bundle: the container's own (its rental type, closed
     * days, length rules and the editor's settings), with the days any rented part cannot cover
     * its quantity on (this order left out), each part's own closed days, and the kit's dates,
     * total and parts.
     */
    private function kit_calendar_data( \WC_Order $order, KitLines $kit ) {
        $parent = $kit->parent;
        $data   = $this->for_line( $order, $parent, function () use ( $order, $parent ) {
            return $this->line_calendar_data( $order, $parent );
        } );
        $full  = array_fill_keys( (array) $data['full'], true );
        $rules = [];
        foreach ( $this->kit_pools( $kit ) as $pool => $p ) {
            // the part's own pool of stock for every unit of it the kit holds, at the part's own location
            list( $days, $rule ) = $this->for_line( $order, $p['parts'][0], function () use ( $order, $pool, $p, $data ) {
                $intervals = ( new InventoryArray() )->getUpcomingInventoryArrayForProductId( (int) $pool, [ $order->get_id() ] );
                $booked    = $this->inventory->getFullyBookedDays( (int) $pool, $intervals );
                $stock     = (int) $this->inventory->getMaxQty( (int) $pool );
                // with times: the part's reservations and its own turnover, for the busy times
                $turnover  = Calendar::turnoverMinutes( (int) $p['parts'][0]->get_product_id(), true );
                $rule      = $data['use_time'] ? [ 'qty' => (int) $p['qty'], 'data' => self::slot_rules( $data, $intervals, $stock, $turnover['turnoverBeforeMinutes'], $turnover['turnoverAfterMinutes'] ) ] : null;
                return [ $this->inventory->removeQuantityBelow( $booked, $stock, (int) $p['qty'] ), $rule ];
            } );
            foreach ( $days as $day ) {
                $full[ $day['date'] ] = true;
            }
            if ( $rule ) {
                $rules[] = $rule;
            }
        }
        // a kit's times are busy where any part is short; the container itself holds no stock
        $data['rules'] = $rules;
        $full = array_keys( $full );
        sort( $full );
        $data['full'] = $full;
        // no free count for a kit: its days are short when any part is (the container holds no stock)
        $data['booked'] = [];
        // a part's own closed days: the checkout refuses a part that starts or ends on one
        $disabled = new DisabledDates();
        $seen     = [ (int) $parent->get_product_id() => true ];
        foreach ( $kit->rentedParts() as $part ) {
            $pid = (int) $part->get_product_id();
            if ( isset( $seen[ $pid ] ) ) {
                continue;
            }
            $seen[ $pid ] = true;
            // at the part's own location, as its check
            $closed = $this->for_line( $order, $part, function () use ( $disabled, $pid ) {
                $out = [];
                foreach ( [ 'closed' => 'both', 'closed_start' => 'start', 'closed_end' => 'end' ] as $key => $type ) {
                    $out[ $key ] = (array) $disabled->get_disabled_dates_by_product( $pid, true, $type );
                }
                return $out;
            } );
            foreach ( $closed as $key => $ranges ) {
                foreach ( $ranges as $range ) {
                    if ( ! in_array( $range, $data[ $key ], true ) ) {
                        $data[ $key ][] = $range;
                    }
                }
            }
        }

        list( $from, $to ) = $kit->dates();
        $words   = self::kit_words( $kit->type );
        $drifted = $kit->driftedParts();
        $current = $this->kit_current_total( $kit );
        $data['from']            = $from;
        $data['to']              = $to;
        $data['summary']         = $this->summary_html( $from, $to, $data['use_time'], $parent->get_product_id(), $parent );
        $data['line_total']      = $current;
        $data['line_total_html'] = wc_price( $current, [ 'currency' => $order->get_currency() ] );
        // the party stays the line's own: the kit editor moves dates
        $data['guests'] = null;
        $data['kit']    = [
            'type'  => $kit->type,
            'moves' => $kit->rentedParts() ? $words['moves'] . ' ' . $kit->partNames() : '',
            'drift' => $drifted ? sprintf( $words['drift'], $kit->partNames( $drifted ) ) : '',
            'parts' => array_map( static function ( $part ) {
                return [
                    'item_id'  => (int) $part->get_id(),
                    'name'     => $part->get_name(),
                    'quantity' => (int) $part->get_quantity(),
                    'from'     => (string) $part->get_meta( 'sibooking-from' ),
                    'to'       => (string) $part->get_meta( 'sibooking-to' ),
                ];
            }, $kit->rentedParts() ),
        ];
        return $data;
    }

    /**
     * Validate a range for a composite or bundle and price it, by the rules the storefront and
     * the checkout apply to one: the container's own rules (closed days, rental length), each
     * rented part's own rules, and each part's stock for its quantity -- which already holds the
     * kit's quantity -- with its own turnover buffers, this order's reservations left out. Parts
     * that draw on one pool of stock count together. A message about a part names it.
     *
     * @return array as check(), plus `kit` (type, parts, drift) and the server-only `lines`
     *               (item id => total, current, snapshot: what apply writes)
     */
    private function kit_check( \WC_Order $order, KitLines $kit, $from, $to ) {
        $parent  = $kit->parent;
        $pid     = $parent->get_product_id();
        $useTime = $this->uses_time( $pid );
        $qty     = max( 1, (int) $parent->get_quantity() );
        $kitInfo = [ 'type' => $kit->type, 'drift' => (bool) $kit->driftedParts() ];
        $range   = $this->normalize_range( $from, $to, '', '', $useTime );
        if ( is_wp_error( $range ) ) {
            return [ 'ok' => false, 'errors' => [ $range->get_error_message() ], 'from' => $from, 'to' => $to, 'available' => 0, 'price' => null, 'unchanged' => false, 'guests' => null, 'quantity' => $qty, 'kit' => $kitInfo, 'lines' => [] ];
        }
        list( $from, $to ) = $range;

        // 1. the composite's or bundle's own rules, then each part's (the checkout checks every
        // part line by its own product's rules); a rule they share is said once
        $errors = [];
        $said   = [];
        if ( KitLines::rented( $parent ) ) {
            foreach ( $this->for_line( $order, $parent, function () use ( $parent, $from, $to ) {
                return $this->rule_errors( $parent, $from, $to );
            } ) as $message ) {
                $errors[]         = $message;
                $said[ $message ] = true;
            }
        }
        foreach ( $kit->rentedParts() as $part ) {
            foreach ( $this->for_line( $order, $part, function () use ( $part, $from, $to ) {
                return $this->rule_errors( $part, $from, $to );
            } ) as $message ) {
                if ( isset( $said[ $message ] ) ) {
                    continue;
                }
                $said[ $message ] = true;
                /* translators: 1: the part's name (a component or bundled item), 2: what is wrong */
                $errors[] = sprintf( __( '%1$s: %2$s', 'sales-igniter-rentals-bookings-lite' ), $part->get_name(), $message );
            }
        }

        // what the rules say: staff are warned and may save anyway (MVP-03), as for the stock
        $rules = $errors;

        // 2. stock: every rented part, all at once
        $available = null;
        $shortfall = [];
        foreach ( $this->kit_pools( $kit ) as $pool => $p ) {
            $starts = [];
            $ends   = [];
            foreach ( $p['parts'] as $part ) {
                list( $sb, $eb ) = $this->kit_window( $part, $from, $to );
                $starts[] = $sb;
                $ends[]   = $eb;
            }
            $sb   = min( $starts );
            $eb   = max( $ends );
            $free = (int) $this->for_line( $order, $p['parts'][0], function () use ( $order, $pool, $sb, $eb ) {
                return $this->inventory->getAvailableQuantity( (int) $pool, $sb, $eb, [ $order->get_id() ] );
            } );
            $available = null === $available ? $free : min( $available, $free );
            if ( $free < $p['qty'] ) {
                $errors[] = sprintf(
                    /* translators: 1: the part's name (a component or bundled item), 2: what is wrong */
                    __( '%1$s: %2$s', 'sales-igniter-rentals-bookings-lite' ),
                    implode( ', ', array_map( static function ( $part ) {
                        return $part->get_name();
                    }, $p['parts'] ) ),
                    sprintf(
                        /* translators: 1: units available, 2: units needed */
                        _n( 'Only %1$d of the %2$d units needed is free for these dates', 'Only %1$d of the %2$d units needed are free for these dates', max( 0, $free ), 'sales-igniter-rentals-bookings-lite' ),
                        max( 0, $free ),
                        $p['qty']
                    )
                );
                // who is in the way, at the part's own location
                $shortfall[] = $this->for_line( $order, $p['parts'][0], function () use ( $order, $pool, $sb, $eb, $p, $free, $useTime ) {
                    $names = implode( ', ', array_map( static function ( $part ) {
                        return $part->get_name();
                    }, $p['parts'] ) );
                    return Overbooking::shortfall( (int) $pool, $sb, $eb, (int) $p['qty'], $free, [ $order->get_id() ], $names, $useTime );
                } );
            }
        }

        // 3. the price the cart would charge for these dates
        list( $price, $lines ) = $this->kit_price( $order, $kit, $from, $to );

        list( $kitFrom, $kitTo ) = $kit->dates();
        return [
            'ok'        => empty( $errors ),
            'errors'    => $errors,
            'from'      => $from,
            'to'        => $to,
            'available' => null === $available ? 0 : max( 0, $available ),
            'price'     => $price,
            'summary'   => $this->summary_html( $from, $to, $useTime, $pid ),
            // the kit's dates, and every part already on them (an older order's drifted parts are a change)
            'unchanged' => KitLines::sameTime( $from, $kitFrom ) && KitLines::sameTime( $to, $kitTo ) && ! $kitInfo['drift'],
            'guests'    => null,
            'quantity'  => $qty,
            'kit'       => $kitInfo + [
                'parts' => array_values( array_map( static function ( $part ) use ( $lines, $kit, $order ) {
                    $line = $lines[ (int) $part->get_id() ] ?? null;
                    return [
                        'item_id'    => (int) $part->get_id(),
                        'name'       => $part->get_name(),
                        'quantity'   => (int) $part->get_quantity(),
                        'priced'     => $kit->pricedIndividually( $part ),
                        'total'      => $line ? $line['total'] : null,
                        'total_html' => $line ? wc_price( $line['total'], [ 'currency' => $order->get_currency() ] ) : '',
                    ];
                }, $kit->rentedParts() ) ),
            ],
            'lines'     => $lines,
            // staff may save the dates anyway (kit_apply()'s $override); a shortfall only those who
            // may overbook (MVP-13)
            'override'  => ! empty( $errors ) && ( ! $shortfall || OverbookAccess::allowed() ),
            'denied'    => $shortfall && ! OverbookAccess::allowed() ? OverbookAccess::denied() : '',
            'shortfall' => $shortfall,
            'rules'     => $rules,
            // what another plugin offers beside the overbook confirm
            'shortfall_actions' => Overbooking::actions( $shortfall, self::shortfall_context( 'kit', $order, $parent, $from, $to ) ),
        ];
    }

    /**
     * Move a composite or bundle to new dates as one: the container's line, every rented part's
     * line and booking row (in place: booking ids and send / return progress kept, buffers
     * recalculated through Model\Buffer), optionally the price the cart would charge, and one
     * order note. Nothing is written when kit_check() refuses; a write that fails part-way puts
     * back everything already written.
     *
     * @return array|\WP_Error
     */
    private function kit_apply( \WC_Order $order, KitLines $kit, $from, $to, $reprice, $user_id, $override = false ) {
        $parent = $kit->parent;
        list( $oldFrom, $oldTo ) = $kit->dates();
        $drifted = $kit->driftedParts();
        // the parts' pools are locked while the kit is checked and written, as a checkout locks
        // them around its booking write (Includes\Order): a checkout in the same moment waits
        $locks = Order::lockProducts( array_keys( $this->kit_pools( $kit ) ) );
        try {
            $result   = $this->kit_check( $order, $kit, $from, $to );
            $context  = self::shortfall_context( 'kit', $order, $parent, $result['from'], $result['to'] );
            $result   = self::answered_for( $result, $context );
            if ( ! $result['ok'] && $override && ! empty( $result['shortfall'] ) ) {
                // an overbooking needs the capability (MVP-13): refused, nothing written
                if ( ! OverbookAccess::allowed( $user_id ) ) {
                    return OverbookAccess::refuse( $result );
                }
                $result['override'] = true;
            }
            $overridden = ! $result['ok'] && $override && ! empty( $result['override'] );
            if ( ! $result['ok'] && ! $overridden ) {
                return new \WP_Error( 'sibooking_dates', implode( ' ', $result['errors'] ), $result );
            }
            $from = $result['from'];
            $to   = $result['to'];
            $moved = [];
            foreach ( $kit->lines() as $line ) {
                if ( KitLines::rented( $line ) && ( ! KitLines::sameTime( $line->get_meta( 'sibooking-from' ), $from ) || ! KitLines::sameTime( $line->get_meta( 'sibooking-to' ), $to ) ) ) {
                    $moved[] = $line;
                }
            }
            $priceDiffers = false;
            foreach ( $result['lines'] as $line ) {
                $priceDiffers = $priceDiffers || abs( $line['total'] - $line['current'] ) >= 0.005;
            }
            $priceChanged = $reprice && $result['price'] && $priceDiffers;
            if ( ! $moved && ! $priceChanged ) {
                $bookingIds = $this->kit_booking_ids( $order, $kit );
                if ( ! empty( $result['covered'] ) ) {
                    Overbooking::covered( $parent, $bookingIds, $result['covered'], $context );
                }
                return [ 'changed' => false, 'covered' => ! empty( $result['covered'] ), 'from' => $from, 'to' => $to, 'summary' => $result['summary'], 'booking_ids' => $bookingIds, 'booking_id' => 0 ];
            }

            $journal = $this->kit_journal( $order, $kit );
            try {
                $bookingIds = $this->kit_write( $order, $kit, $from, $to, $result, $priceChanged );
            } catch ( \Throwable $e ) {
                $this->kit_rollback( $order, $kit, $journal, $priceChanged );
                Log::error( 'The new dates of a composite or bundle could not be saved; everything written was put back', [
                    'order' => (int) $order->get_id(),
                    'line'  => (int) $parent->get_id(),
                    'from'  => $from,
                    'to'    => $to,
                    'error' => $e->getMessage(),
                ] );
                $message = __( 'The new dates could not be saved, so nothing was changed. Try again.', 'sales-igniter-rentals-bookings-lite' );
                return new \WP_Error( 'sibooking_dates', $message, [ 'errors' => [ $message ] ] );
            }
        } finally {
            Order::unlockProducts( $locks );
        }

        // one order note for the whole kit
        $user     = $user_id ? get_userdata( $user_id ) : wp_get_current_user();
        $who      = $user && $user->exists() ? $user->display_name : __( 'the system', 'sales-igniter-rentals-bookings-lite' );
        $useTime  = $this->uses_time( $parent->get_product_id() );
        $period   = function ( $a, $b ) use ( $useTime ) {
            return $this->short_date( $a, $useTime ) . ' ' . sibooking_onward_arrow() . ' ' . $this->short_date( $b, $useTime );
        };
        $kitMoved = ! KitLines::sameTime( $oldFrom, $from ) || ! KitLines::sameTime( $oldTo, $to );
        if ( $kitMoved ) {
            $note = sprintf(
                /* translators: 1: the composite's or bundle's line name, 2: its parts, e.g. "Kayak × 2, Paddle set × 2", 3: old dates, 4: new dates, 5: user */
                __( 'Rental dates for %1$s and its parts (%2$s) changed from %3$s to %4$s by %5$s.', 'sales-igniter-rentals-bookings-lite' ),
                $parent->get_name(),
                $kit->partNames(),
                $oldFrom !== '' ? $period( $oldFrom, $oldTo ) : __( '(no dates)', 'sales-igniter-rentals-bookings-lite' ),
                $period( $from, $to ),
                $who
            );
            if ( $drifted ) {
                $note .= ' ' . __( 'Parts that were on other dates now follow it.', 'sales-igniter-rentals-bookings-lite' );
            }
        } elseif ( $moved ) {
            $note = sprintf(
                /* translators: 1: the parts that were on other dates, 2: the composite's or bundle's line name, 3: its dates, 4: user */
                __( 'Rental dates for %1$s put back on the dates of %2$s (%3$s) by %4$s.', 'sales-igniter-rentals-bookings-lite' ),
                $kit->partNames( $drifted ),
                $parent->get_name(),
                $period( $from, $to ),
                $who
            );
        } else {
            $note = sprintf( /* translators: 1: line item name, 2: user name */ __( 'Rental line %1$s re-priced by %2$s.', 'sales-igniter-rentals-bookings-lite' ), $parent->get_name(), $who );
        }
        $oldTotal = array_sum( array_column( $result['lines'], 'current' ) );
        $newTotal = array_sum( array_column( $result['lines'], 'total' ) );
        if ( $priceChanged ) {
            $note .= ' ' . sprintf( /* translators: 1: old total, 2: new total */ __( 'Line total %1$s → %2$s.', 'sales-igniter-rentals-bookings-lite' ), wc_price( $oldTotal ), wc_price( $newTotal ) );
        } elseif ( $result['price'] && $priceDiffers ) {
            $note .= ' ' . sprintf( /* translators: 1: current total, 2: price for the new dates */ __( 'Line total left at %1$s (price for the new dates would be %2$s).', 'sales-igniter-rentals-bookings-lite' ), wc_price( $oldTotal ), wc_price( $newTotal ) );
        }
        $order->add_order_note( wp_strip_all_tags( html_entity_decode( $note, ENT_QUOTES, 'UTF-8' ) ), 0, (bool) ( $user && $user->exists() ) );
        if ( $overridden ) {
            $uid = $user && $user->exists() ? (int) $user->ID : 0;
            Overbooking::recordRules( $order, $parent->get_name(), $result['rules'], $uid );
            Overbooking::record( $order, Overbooking::OVERRIDE, $result['shortfall'], $uid, (int) $parent->get_id() );
        }
        if ( ! empty( $result['covered'] ) ) {
            Overbooking::covered( $parent, $bookingIds, $result['covered'], $context );
        }

        // the kit moved as one rental: once, for its container's line
        do_action( 'sibooking_admin_order_dates_changed', $order, $parent, $from, $to, $oldFrom, $oldTo );

        $order = wc_get_order( $order->get_id() );
        return [
            'overridden'  => $overridden,
            'overbooked'  => $overridden && ! empty( $result['shortfall'] ),
            'covered'     => ! empty( $result['covered'] ),
            'changed'     => true,
            'from'        => $from,
            'to'          => $to,
            'booking_id'  => $bookingIds ? (int) reset( $bookingIds ) : 0,
            'booking_ids' => $bookingIds,
            'repriced'    => $priceChanged,
            'line_total'  => $priceChanged ? $newTotal : $oldTotal,
            'order_total' => $order ? (float) $order->get_total() : 0.0,
            'summary'     => $this->summary_html( $from, $to, $useTime, $parent->get_product_id(), $parent ),
            'guests'      => null,
        ];
    }

    /**
     * The writes of kit_apply(): each rented line's dates; each part's booking row; then, with
     * re-pricing, every line's price and the order's totals. Throws when a write fails.
     *
     * @return array<int,int> item id => booking id
     */
    private function kit_write( \WC_Order $order, KitLines $kit, $from, $to, array $result, $priceChanged ) {
        $bookingIds = [];
        foreach ( $kit->lines() as $line ) {
            if ( ! KitLines::rented( $line ) ) {
                continue;
            }
            // 1. item meta
            $this->order->update_order_item_dates( $line, $from, $to );
            // 2. the booking row (a composite's or bundle's own line holds none: its parts do)
            if ( $this->holds_booking( $line ) ) {
                $bookingIds[ (int) $line->get_id() ] = $this->kit_row( $order, $line, $from, $to );
            }
        }
        // 3. price: the container as a rental, each part as the cart prices it
        if ( $priceChanged ) {
            foreach ( $kit->lines() as $line ) {
                $new = $result['lines'][ (int) $line->get_id() ] ?? null;
                if ( ! $new ) {
                    continue;
                }
                if ( abs( $new['total'] - $new['current'] ) >= 0.005 ) {
                    OrderLinePrice::write( $line, $new['total'], true );
                }
                if ( KitLines::rented( $line ) ) {
                    if ( ! empty( $new['snapshot'] ) ) {
                        $line->update_meta_data( \Sibooking\Model\Pricing\Unified::SNAPSHOT_META, $new['snapshot'] );
                    } else {
                        $line->delete_meta_data( \Sibooking\Model\Pricing\Unified::SNAPSHOT_META );
                    }
                }
                $line->save();
            }
            $order->calculate_totals();
        }
        return $bookingIds;
    }

    /**
     * One part's booking row for new dates: updated in place (the booking id and its send /
     * return progress kept), or written when the part has none yet. Throws when the database
     * refuses it.
     *
     * @return int the booking id
     */
    private function kit_row( \WC_Order $order, \WC_Order_Item_Product $line, $from, $to ) {
        list( $sb, $eb ) = $this->kit_window( $line, $from, $to );
        $row = $this->booking_row( $order, $line );
        if ( $row ) {
            $ok = $this->bookings->update( $row->booking_id, [
                'quantity'                   => $line->get_quantity(),
                'start_datetime'             => $from,
                'start_with_buffer_datetime' => $sb,
                'end_datetime'               => $to,
                'end_with_buffer_datetime'   => $eb,
                'is_booked'                  => in_array( $order->get_status(), $this->order->released_statuses(), true ) ? 0 : 1,
            ] + ( DraftHold::revives( $order, $line ) ? [ 'delete_status' => 0 ] : [] ) );
            if ( ! $ok ) {
                throw new \RuntimeException( 'booking ' . (int) $row->booking_id . ' could not be updated' );
            }
            return (int) $row->booking_id;
        }
        $this->order->saveOrUpdateBookings( $line, $sb, $eb, 'new' );
        $new = $this->booking_row( $order, $line );
        if ( ! $new ) {
            throw new \RuntimeException( 'no booking could be written for line ' . (int) $line->get_id() );
        }
        return (int) $new->booking_id;
    }

    /**
     * What kit_write() may change, as it is before: each line's dates, price and price snapshot,
     * each part's booking row.
     */
    private function kit_journal( \WC_Order $order, KitLines $kit ) {
        $journal = [ 'lines' => [], 'rows' => [] ];
        foreach ( $kit->lines() as $line ) {
            $journal['lines'][ (int) $line->get_id() ] = [
                'from'     => $line->meta_exists( 'sibooking-from' ) ? (string) $line->get_meta( 'sibooking-from' ) : null,
                'to'       => $line->meta_exists( 'sibooking-to' ) ? (string) $line->get_meta( 'sibooking-to' ) : null,
                'subtotal' => $line->get_subtotal( 'edit' ),
                'total'    => $line->get_total( 'edit' ),
                'taxes'    => $line->get_taxes( 'edit' ),
                'snapshot' => $line->meta_exists( \Sibooking\Model\Pricing\Unified::SNAPSHOT_META ) ? $line->get_meta( \Sibooking\Model\Pricing\Unified::SNAPSHOT_META, true ) : null,
                // an unsaved order's line whose hold ran out (Includes\DraftHold): the write takes the mark off
                'released' => $line->meta_exists( DraftHold::LINE_META ) ? (string) $line->get_meta( DraftHold::LINE_META ) : null,
            ];
            $row = $this->holds_booking( $line ) ? $this->booking_row( $order, $line ) : null;
            $journal['rows'][ (int) $line->get_id() ] = $row ? (array) $row : null;
        }
        return $journal;
    }

    /** Put back what kit_journal() recorded: the lines, the booking rows, and the totals when they were recalculated. */
    private function kit_rollback( \WC_Order $order, KitLines $kit, array $journal, $recalculate ) {
        foreach ( $kit->lines() as $line ) {
            $was = $journal['lines'][ (int) $line->get_id() ] ?? null;
            if ( ! $was ) {
                continue;
            }
            try {
                foreach ( [ 'sibooking-from' => 'from', 'sibooking-to' => 'to', \Sibooking\Model\Pricing\Unified::SNAPSHOT_META => 'snapshot', DraftHold::LINE_META => 'released' ] as $key => $field ) {
                    if ( null === $was[ $field ] ) {
                        $line->delete_meta_data( $key );
                    } else {
                        $line->update_meta_data( $key, $was[ $field ] );
                    }
                }
                $line->set_subtotal( $was['subtotal'] );
                $line->set_total( $was['total'] );
                $line->set_taxes( $was['taxes'] );
                $line->save();
            } catch ( \Throwable $e ) {
                Log::error( 'An order line could not be put back after a failed date change', [ 'line' => (int) $line->get_id(), 'error' => $e->getMessage() ] );
            }
            if ( ! $this->holds_booking( $line ) ) {
                continue;
            }
            $row = $journal['rows'][ (int) $line->get_id() ] ?? null;
            $now = $this->booking_row( $order, $line );
            if ( $row ) {
                $this->bookings->update( $row['booking_id'], array_intersect_key( $row, array_flip( [ 'quantity', 'start_datetime', 'start_with_buffer_datetime', 'end_datetime', 'end_with_buffer_datetime', 'is_booked', 'delete_status', 'item_id' ] ) ) );
            } elseif ( $now ) {
                // a row this change wrote for a part that had none
                $this->bookings->delete( $now->booking_id );
            }
        }
        if ( $recalculate ) {
            $order->calculate_totals();
        }
    }

    /** @return array<int,int> item id => booking id, for the parts that have one */
    private function kit_booking_ids( \WC_Order $order, KitLines $kit ) {
        $ids = [];
        foreach ( $kit->rentedParts() as $part ) {
            $row = $this->holds_booking( $part ) ? $this->booking_row( $order, $part ) : null;
            if ( $row ) {
                $ids[ (int) $part->get_id() ] = (int) $row->booking_id;
            }
        }
        return $ids;
    }

    /**
     * The price the cart would charge for the kit on new dates, line by line: the container
     * priced as a rental (PriceCalculation::linePrice(), as Includes\Price prices it in the
     * cart); a part priced individually at its own rental price less the part's discount; any
     * other rented part $0. A part that is not a rental keeps its price, which the dates do not
     * change. Each rented line also gets its engine snapshot, as the cart gives it one.
     *
     * @return array{0:array|null,1:array} [ the price block check() returns, item id => total, current, snapshot ]
     */
    private function kit_price( \WC_Order $order, KitLines $kit, $from, $to ) {
        $decimals = wc_get_price_decimals();
        $lines    = [];
        try {
            foreach ( $kit->lines() as $line ) {
                $current = round( Money::settle( OrderLinePrice::asEntered( $line ) ), $decimals );
                $entry   = [ 'total' => $current, 'current' => $current, 'snapshot' => null ];
                if ( KitLines::rented( $line ) ) {
                    $priced            = $this->rental_line_price( $line, $from, $to );
                    $entry['snapshot'] = $priced['snapshot'];
                    if ( $kit->isParent( $line ) ) {
                        $entry['total'] = $priced['total'];
                    } elseif ( $kit->pricedIndividually( $line ) ) {
                        $entry['total'] = $priced['total'] * ( 100 - $kit->discount( $line ) ) / 100;
                    } else {
                        $entry['total'] = 0.0;
                    }
                }
                // settled first: a discounted part can land a hair under a half cent (Model\Money)
                $entry['total']                 = round( Money::settle( $entry['total'] ), $decimals );
                $lines[ (int) $line->get_id() ] = $entry;
            }
        } catch ( \Throwable $e ) {
            \Sibooking\Model\PricingGuard::record( $e, [ 'product_id' => (int) $kit->parent->get_product_id(), 'start' => $from, 'end' => $to, 'path' => 'admin_order_dates' ] );
            return [ null, [] ];
        }
        $total = round( Money::settle( array_sum( array_column( $lines, 'total' ) ) ), $decimals );
        $cur   = round( Money::settle( array_sum( array_column( $lines, 'current' ) ) ), $decimals );
        $qty   = max( 1, (int) $kit->parent->get_quantity() );
        $price = [
            'unit'            => $total / $qty,
            'quantity'        => $qty,
            'total'           => $total,
            'total_html'      => wc_price( $total, [ 'currency' => $order->get_currency() ] ),
            'line_total'      => $cur,
            'line_total_html' => wc_price( $cur, [ 'currency' => $order->get_currency() ] ),
            'diff'            => round( Money::settle( $total - $cur ), $decimals ),
            'diff_html'       => ( $total - $cur >= 0 ? '+' : '−' ) . wc_price( abs( $total - $cur ), [ 'currency' => $order->get_currency() ] ),
        ];
        return [ $price, $lines ];
    }

    /**
     * One rented line's price for new dates, as the cart prices a rental line: its own party,
     * its quantity, `sibooking_adjustdates_beforeadminorder` on the dates.
     *
     * @return array{total:float,snapshot:string|null}
     */
    private function rental_line_price( \WC_Order_Item_Product $line, $from, $to ) {
        $pid   = $line->get_product_id();
        $party = [];
        if ( Guests::MODE_OFF !== Guests::config( $line->get_variation_id() ? $line->get_variation_id() : $pid )['mode'] ) {
            $party = Guests::fromOrderItem( $line );
            $party = $party && ! Guests::isEmpty( $party ) ? $party : [];
        }
        $dates  = apply_filters( 'sibooking_adjustdates_beforeadminorder', [ 'start' => $from, 'end' => $to ], $line );
        $priced = ( new PriceCalculation() )->linePrice( $pid, $dates['start'], $dates['end'], max( 1, (int) $line->get_quantity() ), $party, [ 'order_item' => $line ] );
        return [
            'total'    => (float) $priced['total'],
            'snapshot' => \Sibooking\Model\Pricing\Unified::snapshotJson( $priced ),
        ];
    }

    /** What the kit costs now, as entered and before coupons: every line's. */
    private function kit_current_total( KitLines $kit ) {
        $sum = 0.0;
        foreach ( $kit->lines() as $line ) {
            $sum += OrderLinePrice::asEntered( $line );
        }
        return round( $sum, wc_get_price_decimals() );
    }

    /**
     * The kit's rented lines that hold a booking (its parts; a composite's or bundle's own line
     * holds none), by pool of stock (Model\StockPool): lines that draw on one pool count together.
     *
     * @return array<int,array{parts:\WC_Order_Item_Product[],qty:int}>
     */
    private function kit_pools( KitLines $kit ) {
        $pools = [];
        foreach ( $kit->lines() as $part ) {
            if ( ! KitLines::rented( $part ) || ! $this->holds_booking( $part ) ) {
                continue;
            }
            $pool = StockPool::forItem( $part );
            if ( ! isset( $pools[ $pool ] ) ) {
                $pools[ $pool ] = [ 'parts' => [], 'qty' => 0 ];
            }
            $pools[ $pool ]['parts'][] = $part;
            $pools[ $pool ]['qty']    += max( 1, (int) $part->get_quantity() );
        }
        return $pools;
    }

    /**
     * Whether a line holds a booking row of its own: every rental line but a kit's own line (a
     * composite's or bundle's, Model\KitTypes), whose parts are booked instead (Includes\Order).
     */
    private function holds_booking( \WC_Order_Item_Product $line ) {
        return ! KitTypes::isContainer( $line->get_product() );
    }

    /**
     * The window a part will hold for new dates, buffered the way Includes\Order writes its row:
     * its own turnover, under its kit's stay rule.
     *
     * @return string[] [ start with buffer, end with buffer ]
     */
    private function kit_window( \WC_Order_Item_Product $part, $from, $to ) {
        $pid          = $part->get_product_id();
        $endForBuffer = apply_filters( 'sibooking_end_datetime_for_buffer', $to, $part );
        $stay         = [ 'line' => $part, 'parent' => Order::kitParentId( $part ), 'nightly' => Order::lineNightly( $part ), 'returnDayFree' => Order::lineReturnDayFree( $part ) ];
        return [
            $this->buffer->calculateBufferBeforeStartDate( $pid, $from, $stay ),
            $this->buffer->calculateBufferAfterEndDate( $pid, $endForBuffer, $stay + [ 'start' => $from ] ),
        ];
    }

    /**
     * A line's own rules for a range (Model\Availability): closed days and the rental length; the
     * earliest start is not enforced for staff and the stock is counted separately.
     *
     * @return string[]
     */
    private function rule_errors( \WC_Order_Item_Product $line, $from, $to ) {
        $errors = [];
        foreach ( \Sibooking\Model\Availability::check( $line->get_product_id(), $from, $to, max( 1, (int) $line->get_quantity() ), [
            'source'        => 'admin',
            'skip'          => [ \Sibooking\Model\Availability::TOO_EARLY, \Sibooking\Model\Availability::STOCK ],
            'nightly'       => Order::lineNightly( $line ),
            'returnDayFree' => Order::lineReturnDayFree( $line ),
            'line'          => $line,
        ] ) as $reason => $message ) {
            $errors[] = \Sibooking\Model\Availability::CLOSED === $reason ? __( 'The start or end date falls on a closed day', 'sales-igniter-rentals-bookings-lite' ) : $message;
        }
        return $errors;
    }

    /** The line's booking row: by item id first, then an older row no line has claimed yet. */
    public function booking_row( \WC_Order $order, \WC_Order_Item_Product $item ) {
        $row = $this->bookings->getBookingByOrderItemId( $order->get_id(), $item->get_id() );
        if ( ! $row ) {
            // an old row without its line id; never the row of another line of the same product
            $row = $this->bookings->getUnclaimedBookingByOrderIdandProductId( $order->get_id(), $item->get_product_id() );
        }
        return $row ?: null;
    }

    /* ------------------------------------------------------------ save path */

    /**
     * Dates picked in the editor and left for the order's Update button:
     * sibooking_od[item_id] = [ from, to, from_time, to_time, reprice, override ].
     */
    public function save_posted_dates( $order_id, $order = null ) {
        if ( empty( $_POST[ self::FIELD ] ) || ! is_array( $_POST[ self::FIELD ] ) ) {
            return;
        }
        // WooCommerce checks this nonce before it fires the hook; checked again here so
        // this handler stands on its own, then the capability
        $nonce = isset( $_POST['woocommerce_meta_nonce'] ) ? sanitize_key( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ) : '';
        if ( ! wp_verify_nonce( $nonce, 'woocommerce_save_data' ) ) {
            return;
        }
        if ( ! current_user_can( 'edit_shop_orders' ) ) {
            return;
        }
        $order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }
        $posted = map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'sanitize_text_field' );
        $errors = [];
        $done   = 0;
        foreach ( $posted as $item_id => $fields ) {
            $item = $order->get_item( (int) $item_id );
            if ( ! $item instanceof \WC_Order_Item_Product || ! is_array( $fields ) ) {
                continue;
            }
            $fromDate = sanitize_text_field( $fields['from'] ?? '' );
            $toDate   = sanitize_text_field( $fields['to'] ?? '' );
            if ( $fromDate === '' || $toDate === '' ) {
                continue;
            }
            $range = $this->normalize_range( $fromDate, $toDate, sanitize_text_field( $fields['from_time'] ?? '' ), sanitize_text_field( $fields['to_time'] ?? '' ), $this->uses_time( $item->get_product_id() ) );
            if ( is_wp_error( $range ) ) {
                $errors[] = $item->get_name() . ': ' . $range->get_error_message();
                continue;
            }
            // "Overbook: save anyway" ticked in the editor (MVP-03)
            $result = $this->apply( $order, $item, $range[0], $range[1], ! empty( $fields['reprice'] ), null, self::posted_guests( array_map( 'sanitize_text_field', $fields ) ), ! empty( $fields['override'] ) );
            if ( is_wp_error( $result ) ) {
                $errors[] = $item->get_name() . ': ' . $result->get_error_message();
            } elseif ( ! empty( $result['changed'] ) ) {
                $done++;
            }
        }
        if ( $errors || $done ) {
            set_transient( $this->notice_key(), [ 'errors' => $errors, 'done' => $done ], 120 );
        }
    }

    private function notice_key() {
        return 'sibooking_od_notice_' . get_current_user_id();
    }

    public function print_notices() {
        if ( ! $this->is_order_screen() ) {
            return;
        }
        $notice = get_transient( $this->notice_key() );
        if ( ! $notice ) {
            return;
        }
        delete_transient( $this->notice_key() );
        if ( ! empty( $notice['done'] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( /* translators: %d: number of order lines */ _n( 'Rental dates updated on %d line.', 'Rental dates updated on %d lines.', $notice['done'], 'sales-igniter-rentals-bookings-lite' ), $notice['done'] ) ) . '</p></div>';
        }
        foreach ( (array) $notice['errors'] as $error ) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( __( 'Rental dates not changed —', 'sales-igniter-rentals-bookings-lite' ) . ' ' . $error ) . '</p></div>';
        }
    }
}
