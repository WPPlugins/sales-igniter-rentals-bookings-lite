<?php

namespace Sibooking\Includes;

use Sibooking\Vendor\Carbon\Carbon;
use Sibooking\Vendor\Carbon\Exceptions\InvalidFormatException;
use Sibooking\Model\DataObjects\BookingDataObject;
use Sibooking\Model\UtilityDate;

class DatesCart {

    /**
     * The add-to-cart form's nonce field. The calendar template prints it with the
     * calendar's own nonce (sibooking.data.nonce); sibooking-fresh.js renews it on a
     * page served from a full-page cache.
     */
    const NONCE_FIELD  = 'sibooking_nonce';
    const NONCE_ACTION = 'sibooking-calendar';

    /**
     * Rental fields supplied by a WooCommerce Store API add-item request, keyed by the
     * form names the product page posts. filter_input( INPUT_POST ) reads the raw request
     * body, which a JSON REST request does not have, so the API path stores what it
     * received here and getDatesPostorGlobal() reads this before the POST data.
     *
     * @var array<string,string>|null
     */
    private static $apiInput = null;

    /** @var int|null the quantity of the current Store API add-item request */
    private static $apiQuantity = null;

    public function init( ) {
        add_filter('woocommerce_add_cart_item_data', [$this, 'add_dates'], 20, 4);
        add_filter('woocommerce_store_api_add_to_cart_data', [$this, 'store_api_add_to_cart_data'], 10, 2);
        add_filter('woocommerce_get_item_data', [$this, 'show_rent_cart'], 20, 2);
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'add_booking_meta_to_order_item'], 10, 4);
        add_filter( 'woocommerce_order_item_get_formatted_meta_data', [$this, 'localize_dates'], 20, 3 );
        add_filter( 'woocommerce_hidden_order_itemmeta', [$this, 'hide_booking_fields'], 20, 1 );
        add_action('woocommerce_ajax_add_order_item_meta', [$this, 'add_booking_to_admin_order'], 20, 3);
        add_action('wp_enqueue_scripts', [$this, 'cart_styles']);
    }

    /** The cart and checkout style of a cart with a rental line (cart_styles()). */
    const CART_CSS = 'dl.variation dd > p:first-child { margin-block-start: 0; }';

    /**
     * W-22: a line's details in the cart and checkout ("Start Date: November 11, 2026", the end,
     * the length, the pick-up place) are WooCommerce's floated label beside its value
     * (dl.variation); a theme that puts space above every paragraph (Twenty Twenty-Five: 1em)
     * pushed each value a line down, indented under the label. That space goes, on the cart and
     * checkout pages of a cart that holds a rental (no file: a few bytes inline).
     */
    public function cart_styles() {
        if (!function_exists('is_cart') || !(is_cart() || is_checkout()) || !self::cartHasRental()) {
            return;
        }
        wp_register_style('sibooking-cart-lines', false, [], SIBOOKING_VERSION);
        wp_enqueue_style('sibooking-cart-lines');
        wp_add_inline_style('sibooking-cart-lines', self::CART_CSS);
    }

    /** Whether the shopper's cart holds a line with rental dates. */
    public static function cartHasRental() {
        if (!function_exists('WC') || !WC()->cart) {
            return false;
        }
        foreach (WC()->cart->get_cart() as $item) {
            if (!empty($item['sibooking-from'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Order screen > Add item(s): a rental line takes the dates of the "Dates for items you add"
     * box (the WC session's shop-wide dates), and its booking row is written when the order's
     * items are saved (Includes\AdminOrder).
     *
     * When the stock cannot cover those dates (MVP-03), the line is added WITHOUT dates: they are
     * kept aside on the line (Model\Overbooking::PROPOSED_*, hidden meta) with what the stock
     * lacks, the line says so, and "Set dates" opens the rental editor on them with the warning,
     * where staff pick other dates or confirm the overbooking. Nothing is reserved until then, and
     * nothing is booked over the stock without that confirmation.
     *
     * @param int                         $itemid
     * @param \WC_Order_Item_Product|mixed $item
     * @param \WC_Order|null               $order
     */
    public function add_booking_to_admin_order($itemid, $item, $order = null){
        // another woocommerce_ajax_order_item filter may hand on something else
        if (!$item instanceof \WC_Order_Item_Product) {
            return;
        }
        $product = wc_get_product($item->get_product_id());
        $isbooking = sibooking_is_booking($product);
        if($isbooking == true){
            $dates        = $this->getDatesPostorGlobal();
            $fromDateTime = $dates[0] ?? '';
            $toDateTime   = $dates[1] ?? '';
            if(!empty($fromDateTime) && !empty($toDateTime)){
                $order = $order instanceof \WC_Order ? $order : $item->get_order();
                $short = $order instanceof \WC_Order ? (new AdminOrderDates())->add_shortfall($order, $item, $fromDateTime, $toDateTime) : null;
                if ($short) {
                    wc_add_order_item_meta($itemid, \Sibooking\Model\Overbooking::PROPOSED_FROM, $fromDateTime);
                    wc_add_order_item_meta($itemid, \Sibooking\Model\Overbooking::PROPOSED_TO, $toDateTime);
                    wc_add_order_item_meta($itemid, \Sibooking\Model\Overbooking::PROPOSED_WHY, $short['text']);
                    return;
                }
                wc_add_order_item_meta($itemid, 'sibooking-from', $fromDateTime);
                wc_add_order_item_meta($itemid, 'sibooking-to', $toDateTime);
            }

        }
    }

    /**
     * POST /wc/store/v1/cart/add-item with the rental fields alongside id and quantity:
     *
     *   { "id": 123, "quantity": 1,
     *     "sibooking_from": "2026-10-05", "sibooking_to": "2026-10-08",
     *     "sibooking_from_time": "10:00", "sibooking_to_time": "16:00" }   (times optional)
     *
     * The hyphenated form names (sibooking-from, ...) are accepted too, and
     * isbookingpurchase=1 adds a bookable product as a plain purchase. The values go
     * through exactly the same parsing and validation as the product-page form.
     *
     * @param array            $data    id, quantity, variation, cart_item_data
     * @param \WP_REST_Request $request
     * @return array
     */
    public function store_api_add_to_cart_data($data, $request) {
        $input = [];
        foreach (array_merge(['sibooking-from', 'sibooking-to', 'sibooking-from-time', 'sibooking-to-time', 'isbookingpurchase'], self::guestFields()) as $key) {
            $value = $request->get_param($key);
            if ($value === null || $value === '') {
                $value = $request->get_param(str_replace('-', '_', $key));
            }
            if ($value !== null && $value !== '') {
                $input[$key] = sanitize_text_field((string) $value);
            }
        }
        self::$apiInput = $input ?: null;
        self::$apiQuantity = isset($data['quantity']) ? max(1, (int) $data['quantity']) : null;
        // Guests who each take a place book their seats, whatever quantity was sent. The
        // form path does this on woocommerce_add_to_cart_quantity (GuestsCart); the Store
        // API never applies that filter, so the request's own quantity is set here --
        // before WooCommerce validates it against the stock.
        if (!empty($data['id']) && !$this->isBookingPurchase()) {
            $config = \Sibooking\Model\Guests::config((int) $data['id']);
            if (\Sibooking\Model\Guests::MODE_PERSON === $config['mode']) {
                $guests = \Sibooking\Model\Guests::resolve($config, $this->postedGuests(), self::$apiQuantity ?: 1);
                $data['quantity'] = \Sibooking\Model\Guests::seats($config, $guests);
            }
        }
        return $data;
    }

    /**
     * Forget the Store API request's input. It belongs to one request; a process that
     * serves several (a test run, a long-lived worker) must not let a later form
     * post read an earlier API call's dates or party.
     */
    public static function resetRequestInput() {
        self::$apiInput    = null;
        self::$apiQuantity = null;
    }

    /** The rental form names a caller may give withInput(), besides the party's. */
    const INPUT_FIELDS = ['sibooking-from', 'sibooking-to', 'sibooking-from-time', 'sibooking-to-time', 'isbookingpurchase'];

    /**
     * Run $add with these rental fields read as a Store API request's are (Api::withRentalInput()): code that
     * builds a cart outside the storefront (the Rental Counter) adds through any product type's own add-to-cart
     * API and this plugin dates, validates and prices the line exactly as for the product page. Whatever the
     * request had before is put back afterwards, even when $add throws.
     *
     * @param array    $input    form names (hyphens or underscores) => values
     * @param int      $quantity
     * @param callable $add
     * @return mixed
     */
    public static function withInput(array $input, $quantity, callable $add) {
        $clean = [];
        foreach (array_merge(self::INPUT_FIELDS, self::guestFields()) as $key) {
            $value = $input[$key] ?? $input[str_replace('-', '_', $key)] ?? null;
            if ($value !== null && $value !== '') {
                $clean[$key] = sanitize_text_field((string) $value);
            }
        }
        $before = [self::$apiInput, self::$apiQuantity, self::$refused];
        self::$apiInput    = $clean ?: null;
        self::$apiQuantity = max(1, (int) $quantity);
        try {
            return $add();
        } finally {
            [self::$apiInput, self::$apiQuantity, self::$refused] = $before;
        }
    }

    /**
     * The quantity a rental line adds: as asked, or the seats of a party whose guests each take a place (the
     * Store API path sets the same in store_api_add_to_cart_data()).
     *
     * @param int   $productId
     * @param array $input
     * @param int   $quantity
     * @return int
     */
    public static function quantityFor($productId, array $input, $quantity = 1) {
        $quantity = max(1, (int) $quantity);
        $purchase = strtolower((string) ($input['isbookingpurchase'] ?? ''));
        if (!$productId || '1' === $purchase || 'true' === $purchase) {
            return $quantity;
        }
        $config = \Sibooking\Model\Guests::config((int) $productId);
        if (\Sibooking\Model\Guests::MODE_PERSON !== $config['mode']) {
            return $quantity;
        }
        $posted = [];
        foreach (self::guestFields() as $name) {
            $v = $input[$name] ?? $input[str_replace('-', '_', $name)] ?? null;
            if ($v !== null && $v !== '') {
                $posted[$name] = (string) $v;
            }
        }
        $guests = \Sibooking\Model\Guests::resolve($config, $posted, $quantity);
        return max(1, (int) \Sibooking\Model\Guests::seats($config, $guests));
    }

    /** The form names of the party: sibooking-guests, sibooking-adults, ... */
    public static function guestFields() {
        return array_map(static function ($k) {
            return \Sibooking\Model\Guests::PREFIX . $k;
        }, \Sibooking\Model\Guests::KEYS);
    }

    /**
     * The party this request asked for (form post or Store API), as posted, before any
     * product rule is applied.
     *
     * @return array<string,string> form name => value, only the ones sent
     */
    public function postedGuests() {
        $out = [];
        foreach (self::guestFields() as $name) {
            $v = $this->input($name);
            if ($v !== null && $v !== '') {
                $out[$name] = $v;
            }
        }
        return $out;
    }

    /**
     * A posted rental field, or the same field from a Store API request.
     *
     * A posted value is only read once the request has proved where it came from:
     *
     *  1. the product page's add-to-cart form, which carries the calendar's nonce in
     *     sibooking_nonce (templates/single-product/add-to-cart/calendar.php); or
     *  2. an administrator adding a rental line on the order screen, a request made by
     *     WC_AJAX::add_order_item() with WooCommerce's own 'order-item' nonce, from a
     *     user who may edit orders.
     *
     * Anything else is treated as if no dates were sent, and Validation refuses the
     * add-to-cart with a "reload the page" notice (see refused()).
     *
     * @param string $key
     * @return string|null
     */
    private function input($key) {
        if (self::$apiInput !== null) {
            return self::$apiInput[$key] ?? null;
        }
        if ( ! isset( $_POST[ $key ] ) ) {
            return null;
        }

        $verified   = false;
        $form_nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
        if ( '' !== $form_nonce && false !== wp_verify_nonce( $form_nonce, self::NONCE_ACTION ) ) {
            $verified = true;
        }
        if ( ! $verified && wp_doing_ajax() && false !== check_ajax_referer( 'order-item', 'security', false ) ) {
            $verified = current_user_can( 'edit_shop_orders' );
        }
        if ( ! $verified ) {
            self::$refused = true;
            return null;
        }

        return sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
    }

    /**
     * Set when rental fields were posted without a valid nonce, so the add-to-cart
     * notice can say what to do rather than "enter the booking dates".
     *
     * @var bool
     */
    private static $refused = false;

    /** @return bool whether posted rental fields were ignored for want of a valid nonce */
    public static function refused() {
        return self::$refused;
    }

    /**
     * "Buy" rather than "rent" on a product that offers both (the calendar's
     * #sibookingpurchase button sets isbookingpurchase to "true"; the Store API sends 1).
     *
     * @return bool
     */
    public function isBookingPurchase() {
        $value = strtolower( (string) $this->input( 'isbookingpurchase' ) );
        return '1' === $value || 'true' === $value;
    }

    /**
     * The rental dates of this request: the posted ones (or a Store API request's), else the
     * shop-wide dates the visitor chose (the session's fromdate / todate).
     *
     * @param int $productId the product being added, when there is one: a date-only child of a
     *                       grouped product leaves out the times its timed siblings were picked
     *                       with (GroupedRentals::dropsTimes())
     * @return string[] [ start, end ], or [] for no dates
     */
    public function getDatesPostorGlobal($productId = 0){
        self::$refused = false;
        $from = $this->input( 'sibooking-from' );
        if ( self::$refused ) {
            // dates were posted without a valid nonce: never fall back to the session's
            // shop-wide dates in their place -- the customer chose other ones. Validation
            // turns this into a "reload the page" notice.
            return [];
        }
        $dropTimes = $productId && GroupedRentals::dropsTimes( (int) $productId, $this->groupedRequestId() );

        $usingGlobalDates = false;
        // the shop-wide dates live in the shopper's session, which wp-admin, the REST API
        // (the block editor renders a page's product grid through it) and cron do not have
        $session = self::session();
        // if added from category page uses global dates (with "Remember dates between products"
        // off, only dates the shopper chose for this visit: Model\RememberDates::usable())
        if(empty($from) && $session && !empty($session->get('fromdate')) && \Sibooking\Model\RememberDates::usable((int) $productId)){
            $from =  $session->get('fromdate');
            $usingGlobalDates = true;
        }
        if(empty($from)){
            return [];
        }
        $from = $this->splitRangeValue($from, 'start');

        try {
            $fromtime = $dropTimes ? '' : $this->input( 'sibooking-from-time' );
            if(!empty($fromtime)){
                $fromtime = Carbon::parse($fromtime)->format('H:i:s');
                $fromDateTime = $from . ' ' . $fromtime;
            } else {
                $fromDateTime = $from;
            }
            $to = $this->input( 'sibooking-to' );

            // added from category or non product page
            if(empty($to)){
                $to = $session ? $session->get('todate') : null;
            }
            $to = $this->splitRangeValue($to, 'end');

            $totime = $dropTimes ? '' : $this->input( 'sibooking-to-time' );
            if(!empty($totime)){
                $totime = Carbon::parse($totime)->format('H:i:s');
                $toDateTime = $to . ' ' . $totime;
            } else if ($usingGlobalDates == true) {
                $toDateTime = $to;
                $fromCarbon = Carbon::parse($from);
                $toCarbon = Carbon::parse($to);
                if($toCarbon->diffInDays($fromCarbon) < 1) {
                    $toDateTime = $toCarbon->endOfDay()->format('Y-m-d H:i:00');
                } else {
                    $toDateTime = $toCarbon->startOfDay()->toDateTimeString();
                }
            } else {
                // set to end of day if time of day is not enabled and $to date is at least 1 day or more after start date
                $toDateTime = self::rentalWindow($from, $to)[1];
            }
        } catch (InvalidFormatException $e) {
            // unparseable date input: treat as no dates so validation shows a notice instead of a
            // fatal; logged at info (ERR-02: a visitor's typing is not a site fault, so only with
            // debug logging on)
            \Sibooking\Model\Log::info('Rental dates could not be read; treated as no dates', ['from' => (string) $from, 'to' => isset($to) ? (string) $to : '', 'error' => $e->getMessage()]);
            return [];
        }
        return [$fromDateTime,$toDateTime];
    }

    /**
     * flatpickr in range mode can submit both dates in one value ("2026-08-05 to 2026-08-12");
     * keep only the requested side so Carbon can parse it
     *
     * @param string|null $date
     * @param string $side 'start' or 'end'
     * @return string|null
     */
    private function splitRangeValue($date, $side) {
        if (is_string($date) && strpos($date, ' to ') !== false) {
            $parts = explode(' to ', $date);
            $date = trim($side === 'end' ? end($parts) : $parts[0]);
        }
        return $date;
    }


    /**
     * The window a rental of these picked dates holds, as the product page's form puts it in
     * the cart: the start day (with its time, when one was picked) and the end -- with its
     * time, or for a date-only rental the end of that day when it is the start day and its
     * 00:00 otherwise (Ajax\Price::quote() prices the same window).
     *
     * @param string $from     Y-m-d
     * @param string $to       Y-m-d
     * @param string $fromtime HH:mm or ''
     * @param string $totime   HH:mm or ''
     * @return string[] [ start, end ]
     */
    public static function rentalWindow($from, $to, $fromtime = '', $totime = '') {
        $start = !empty($fromtime) ? $from . ' ' . Carbon::parse($fromtime)->format('H:i:s') : $from;
        if (!empty($totime)) {
            return [$start, $to . ' ' . Carbon::parse($totime)->format('H:i:s')];
        }
        return [$start, Carbon::parse($to)->diffInDays(Carbon::parse($from)) < 1 ? $to . ' 23:59:00' : $to . ' 00:00:00'];
    }

    /**
     * The grouped product this add to cart was posted from (WooCommerce's grouped form posts
     * the group's id as add-to-cart, and the calendar's nonce with the dates), or 0.
     *
     * @return int
     */
    public function groupedRequestId() {
        if ( self::$apiInput !== null || ! isset( $_POST['add-to-cart'], $_POST[ self::NONCE_FIELD ] ) ) {
            return 0;
        }
        if ( false === wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION ) ) {
            return 0;
        }
        $id      = absint( wp_unslash( $_POST['add-to-cart'] ) );
        $product = $id ? wc_get_product( $id ) : null;
        return $product && $product->is_type( 'grouped' ) ? $id : 0;
    }

    /**
     *  Add custom booking fields to the cart item meta
     *
     * @param $cart_item_meta
     * @param $product_id
     * @param $variation_id
     * @param int|null $quantity the quantity being added (WooCommerce passes it; order again,
     *                           grouped products and code calling add_to_cart() have no request)
     * @return mixed
     */
    public function add_dates($cart_item_meta, $product_id, $variation_id, $quantity = null) {

        $product = wc_get_product($product_id);
        $isbooking = sibooking_is_booking($product);

        if($isbooking == true){
            if($this->isBookingPurchase()){
                $cart_item_meta['_sibooking-isbookingpurchase'] = '1';
                // if is purchase no dates so stop here
                return $cart_item_meta;
            }

            $dates        = $this->getDatesPostorGlobal((int) $product_id);
            $fromDateTime = $dates[0] ?? '';
            $toDateTime   = $dates[1] ?? '';

            $cart_item_meta['sibooking-from'] = $fromDateTime;


            $cart_item_meta['sibooking-to'] = $toDateTime;

            // the party (guest mode on the product's Guests tab): integers, non-zero only
            $guests = [];
            $config = \Sibooking\Model\Guests::config($variation_id ? $variation_id : $product_id);
            if (\Sibooking\Model\Guests::MODE_OFF !== $config['mode']) {
                // the quantity WooCommerce passes (woocommerce_add_cart_item_data's 4th
                // argument), else the Store API request's; never read from the request here
                $qty = null !== $quantity ? (int) $quantity : (self::$apiQuantity ?? 1);
                $guests = \Sibooking\Model\Guests::resolve($config, $this->postedGuests(), $qty);
                foreach (\Sibooking\Model\Guests::toMeta($guests) as $name => $value) {
                    $cart_item_meta[$name] = $value;
                }
                // every booking with a party is a line of its own: WooCommerce merges lines
                // with the same data by adding their quantities, which would book 10 seats
                // under a party of 5, or two cottages under one party's fees
                $cart_item_meta['_sibooking-line'] = wp_generate_uuid4();
            }

            if($fromDateTime != '' && $this->should_remember_dates($product, $fromDateTime, $toDateTime)){
                $this->set_global_dates($fromDateTime,$toDateTime);
                // pre-fill only: the next product page opens with this party
                if ($guests && WC()->session) {
                    WC()->session->set(\Sibooking\Model\Guests::SESSION_KEY, \Sibooking\Model\Guests::toMeta($guests) + [\Sibooking\Model\Guests::SOURCE_KEY => \Sibooking\Model\Guests::SOURCE_CART]);
                }
            }

        }



        return $cart_item_meta;
    }

    /**
     * Whether an add-to-cart should become the dates the rest of the shop is
     * judged against (the WooCommerce session's fromdate / todate).
     *
     * Only a real add-to-cart of a range the shopper chose qualifies:
     *
     * - The store remembers dates between products (Rentals > Settings > Bookings, on by
     *   default; Model\RememberDates). Off: nothing is remembered after an add to cart, the
     *   party neither.
     * - Not a simulated cart. PayPal Payments adds the product to a throwaway
     *   cart on every product page, and again whenever the form changes, to
     *   price its buttons -- through this same filter. With a start date picked
     *   and no end yet, that wrote the new start against the old end (with the
     *   time doubled: "2026-10-12 00:00:00 00:00:00") and every other product
     *   opened with no usable dates. `sibooking_is_simulated_add_to_cart` lets
     *   another gateway's simulator say the same.
     * - Both dates came from the request. A category-page add-to-cart reads them
     *   FROM the session; writing them back would only reformat them.
     * - The end is not before the start.
     * - An open-ended rental type. A fixed-length, fixed-date or subscription
     *   line's end is derived (start + 2 hours, a departure, a two-year
     *   horizon), not chosen, and as the shop's dates it made every other
     *   product open with the return on the same day as the pick-up.
     *
     * @param \WC_Product $product
     * @param string      $from
     * @param string      $to
     * @return bool
     */
    private function should_remember_dates($product, $from, $to) {
        if ( ! \Sibooking\Model\RememberDates::enabled() ) {
            return false;
        }
        // WooCommerce PayPal Payments' own filter, answered by that plugin while it simulates a cart;
        // read here, never added to
        $simulated = (bool) apply_filters( 'woocommerce_paypal_payments_is_simulating_cart', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- PayPal Payments' hook
        /**
         * Whether this add-to-cart is a simulation (a payment button pricing a cart), so the chosen dates are
         * not remembered.
         *
         * @since 1.0.6
         *
         * @param bool $simulated WooCommerce PayPal Payments' own answer
         */
        if ( apply_filters( 'sibooking_is_simulated_add_to_cart', $simulated ) ) {
            return false;
        }
        if ( '' === (string) $this->input( 'sibooking-from' ) || '' === (string) $this->input( 'sibooking-to' ) ) {
            return false;
        }
        $start = strtotime( (string) $from );
        $end   = strtotime( (string) $to );
        if ( false === $start || false === $end || $end < $start ) {
            return false;
        }
        if ( ! \Sibooking\Model\SameDates::choosesEnd( $product->get_id() ) ) {
            return false;
        }
        /**
         * Whether the dates of this add to cart become the shop's remembered dates (the
         * other products open on them). Another plugin says no for a line whose end it
         * manages itself (a recurring subscription, say).
         *
         * @since 1.0.9
         *
         * @param bool        $remember true once the checks above passed
         * @param \WC_Product $product
         * @param string      $from
         * @param string      $to
         */
        return (bool) apply_filters( 'sibooking_remember_chosen_dates', true, $product, $from, $to );
    }

    /**
     * Remember a range as the shop's dates: one added to the cart, finished on a product page
     * (sibookingCalendarUi.js rememberDates()) or the cart was moved to (Change dates for all).
     * With "Remember dates between products" off (Model\RememberDates) nothing is remembered.
     * The shopper's own choice (the shop-wide widget, a dated link, Api::rememberDates()) goes
     * through choose() instead.
     *
     * @param string $fromdate
     * @param string $todate
     */
    public function set_global_dates($fromdate, $todate) {
        if (!\Sibooking\Model\RememberDates::enabled()) {
            return;
        }
        if (self::writeSession($fromdate, $todate)) {
            \Sibooking\Model\RememberDates::remembered(self::session());
        }
    }

    /**
     * Keep dates the shopper chose for this visit (Model\RememberDates): the shop-wide date
     * widget, a date search or Api::rememberDates() (scope SHOP), or a link to a product that
     * carries dates (that product's id). They are used whether or not the store remembers dates
     * between products.
     *
     * @param string     $fromdate as the cart stores it
     * @param string     $todate
     * @param string|int $scope    Model\RememberDates::SHOP or a product id
     * @return bool false without a shopper session
     */
    public static function choose($fromdate, $todate, $scope = \Sibooking\Model\RememberDates::SHOP) {
        if (!self::writeSession($fromdate, $todate)) {
            return false;
        }
        \Sibooking\Model\RememberDates::choose(self::session(), $scope);
        return true;
    }

    /**
     * Remember dates for the visitor as an add to cart does (Api::rememberDates()): the
     * session's fromdate / todate, which the date picker opens on and an add to cart without
     * posted dates uses. A plugin calls it for the shopper (a quote line being changed), so the
     * dates are a choice of this visit (choose(), scope SHOP): they are used also while the store
     * does not remember dates between products. Values as the cart stores them: a start `Y-m-d` or
     * `Y-m-d H:i[:s]`, an end the same (Lite's end rule is the caller's: `Y-m-d 00:00:00`
     * for a later day, `Y-m-d 23:59:00` for the start's day). Times get their seconds.
     *
     * @param string $from
     * @param string $to
     * @return bool false for values that are not dates, an end before the start, or no session
     */
    public static function remember($from, $to) {
        $from = self::sessionValue($from);
        $to   = self::sessionValue($to);
        if (null === $from || null === $to || strcmp($to, $from) < 0 || !self::session()) {
            return false;
        }
        return self::choose($from, $to);
    }

    /** A remembered date as the cart stores it, or null when it is not one. */
    private static function sessionValue($value) {
        if (!is_string($value) || !preg_match('/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/', trim($value), $m)) {
            return null;
        }
        list($y, $mo, $d) = array_map('intval', explode('-', $m[1]));
        if (!checkdate($mo, $d, $y)) {
            return null;
        }
        if (!isset($m[2]) || '' === $m[2]) {
            return $m[1];
        }
        if ((int) $m[2] > 23 || (int) $m[3] > 59 || (isset($m[4]) && '' !== $m[4] && (int) $m[4] > 59)) {
            return null;
        }
        return sprintf('%s %02d:%02d:%02d', $m[1], (int) $m[2], (int) $m[3], isset($m[4]) ? (int) $m[4] : 0);
    }

    /**
     * The session write (its cookie first, for a visitor who has none yet).
     *
     * @return bool false without a shopper session
     */
    private static function writeSession($fromdate, $todate) {
        $session = self::session();
        if (!$session) {
            return false; // no shopper session to remember them in (wp-admin, the REST API, cron)
        }
        if (!$session->has_session()) {
            $session->set_customer_session_cookie(true);
        }
        $session->set('fromdate',$fromdate);
        $session->set('todate',$todate);
        return true;
    }

    /**
     * WooCommerce's customer session, or null where there is none. WooCommerce sets one up
     * for a shopper's request only: in wp-admin, the REST API, cron and WP-CLI it is null,
     * and a product loop's Reserve button asks for the remembered dates there too (the
     * block editor renders a page's product grid through the REST API).
     *
     * @return \WC_Session|null
     */
    private static function session() {
        return function_exists('WC') && WC()->session ? WC()->session : null;
    }


    /**
     * Format bookings meta keys for display in the shopping cart
     *
     * @param $item_data
     * @param $cart_item
     * @return mixed
     */
    public function show_rent_cart($item_data, $cart_item) {
        if ( empty( $cart_item['sibooking-from'] ) ) {
            return $item_data;
        }

        // don't show dates on a part of a kit (a bundled item, a composite's component: Model\KitTypes):
        // they show once, on the kit's own line
        // key is just for display only, the real key is already added (value)
        if ( ! \Sibooking\Model\KitTypes::isChildCartItem( $cart_item ) ) {
            // the store's date format, as the product page's date pickers word it (W-47)
            $item_data[] = array(
                'key'     => __( 'Start Date', 'sales-igniter-rentals-bookings-lite' ),
                'value'   => wc_clean($cart_item['sibooking-from']),
                'display' => UtilityDate::customerDate($cart_item['sibooking-from']),
            );

            $item_data[] = array(
                'key'     => __( 'End Date', 'sales-igniter-rentals-bookings-lite' ),
                'value'   => wc_clean($cart_item['sibooking-to']),
                'display' => UtilityDate::customerDate( $cart_item['sibooking-to'] )
            );

            /**
             * The start and end date rows shown under a cart line (item data: key, value, display).
             *
             * @since 1.0.2
             *
             * @param array $rows      the two rows
             * @param array $cart_item
             */
            $startEndItemData = apply_filters('sibooking_adjust_startendmeta', array_slice($item_data, -2),$cart_item);

            $item_data = array_merge(array_slice($item_data, 0, -2), $startEndItemData);

            // "Length: 2 days" -- what the booking bar said on the product page (W-47)
            $length = $this->cartLengthText($cart_item);
            if ('' !== $length) {
                $item_data[] = [
                    'key'     => __( 'Length', 'sales-igniter-rentals-bookings-lite' ),
                    'value'   => $length,
                    'display' => esc_html($length),
                ];
            }

            // "Guests: 2 adults, 1 child" -- after the dates, so the filter above still
            // gets exactly the start / end pair it always did
            $guests = \Sibooking\Model\Guests::fromCartItem($cart_item);
            if ($guests && !\Sibooking\Model\Guests::isEmpty($guests)) {
                $config      = \Sibooking\Model\Guests::config(!empty($cart_item['variation_id']) ? $cart_item['variation_id'] : $cart_item['product_id']);
                $item_data[] = [
                    'key'     => $config['label'],
                    'value'   => (string) $guests['guests'],
                    'display' => esc_html(\Sibooking\Model\Guests::displayValue($guests)),
                ];
            }

            // "5 days: $200.00", "3 days extra × $10.00: $30.00" -- the lines the product
            // page lists above the total, when the store shows them in the cart (RBS-1022)
            foreach ($this->cartPriceRows($cart_item) as $row) {
                $item_data[] = $row;
            }
        }

        return $item_data;
    }

    /** Rentals > Settings > Pricing > "Show the price breakdown in the cart and checkout" (field_68f6a00000035). */
    const PRICE_LINES_OPTION = 'sibooking_cart_price_breakdown';

    /** Whether the store shows a rental's price lines under its cart and checkout line: off until it is switched on. */
    public static function priceLinesShown() {
        return (bool) \Sibooking\Model\Config::option(self::PRICE_LINES_OPTION);
    }

    /**
     * A rental's price lines as rows under its cart and checkout line (after its dates, length and
     * party), one per line: the line's label ("5 days", "Up to 5 days") and its amount as the cart shows
     * prices. WooCommerce prints them as the line's details in the classic cart and checkout, and the
     * Store API hands them to the cart and checkout blocks as the line's item_data.
     *
     * [] while the setting is off, in the classic mini cart (it stays short), for a part of a kit (its
     * kit's line carries the dates) and when the lines would not say what the cart charges.
     *
     * @param array $cart_item
     * @return array[] item data rows: key, value, display
     */
    public function cartPriceRows($cart_item) {
        if (!self::priceLinesShown() || !is_array($cart_item) || empty($cart_item['sibooking-from']) || !empty($cart_item['_sibooking-isbookingpurchase'])) {
            return [];
        }
        if (empty($cart_item['data']) || !$cart_item['data'] instanceof \WC_Product || \Sibooking\Model\KitTypes::isChildCartItem($cart_item)) {
            return [];
        }
        if (did_action('woocommerce_before_mini_cart') > did_action('woocommerce_after_mini_cart')) {
            return [];
        }
        /**
         * The price lines under a rental's cart and checkout line, while Rentals > Settings > Pricing >
         * "Show the price breakdown in the cart and checkout" is on. Each line is {label, amount}, the
         * amount as the cart shows prices (with or without tax). A rental this plugin prices on its own
         * comes with its quote's lines (cartRentalPriceLines(): the rate lines for one unit, as the
         * product page lists them, then a party's fees), already checked against what the cart charges
         * for the line. A kit's line comes with none: the plugin that prices the kit answers with lines
         * that add up to the line's subtotal as the cart shows it. [] shows no lines.
         *
         * @since 1.0.27
         *
         * @param array[] $lines     {label: string, amount: float}
         * @param array   $cart_item the cart line
         */
        $lines = apply_filters('sibooking_cart_price_lines', self::cartRentalPriceLines($cart_item), $cart_item);
        $rows  = [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            if (!is_array($line) || !isset($line['label'], $line['amount']) || !is_numeric($line['amount']) || '' === trim((string) $line['label'])) {
                return [];
            }
            $amount = (float) $line['amount'];
            // plain text: the cart and checkout blocks print item data as text
            $text   = ($amount < 0 ? '−' : '') . html_entity_decode(wp_strip_all_tags(wc_price(abs($amount))), ENT_QUOTES, 'UTF-8');
            $rows[] = [
                'key'     => (string) $line['label'],
                'value'   => $text,
                'display' => esc_html($text),
            ];
        }
        return $rows;
    }

    /**
     * The price lines of a rental this plugin prices: its quote's lines for the cart line's dates and
     * party (Ajax\Price::quote(), what the booking bar lists), each amount as the cart shows prices.
     * The rate lines are for one unit, so they add up to the cart's price for one; a party's fees
     * follow for the whole line. [] for a kit, for a line the quote cannot price, and when the lines
     * do not add up to what the cart charges for the line (another plugin's price, a deposit that
     * changed the line's price, a price that changed since the line was added).
     *
     * @param array $cart_item
     * @return array[] {label: string, amount: float}
     */
    public static function cartRentalPriceLines($cart_item) {
        $product = $cart_item['data'] ?? null;
        $id      = !empty($cart_item['variation_id']) ? (int) $cart_item['variation_id'] : (int) ($cart_item['product_id'] ?? 0);
        $from    = (string) ($cart_item['sibooking-from'] ?? '');
        $to      = (string) ($cart_item['sibooking-to'] ?? '');
        if (!$product instanceof \WC_Product || !$id || strlen($from) < 10 || strlen($to) < 10) {
            return [];
        }
        // the line's dates as the product page posts them: a date-only rental has no time on its start
        $fromTime = strlen($from) > 10 ? substr($from, 11) : '';
        $toTime   = '' !== $fromTime && strlen($to) > 10 ? substr($to, 11) : '';
        $qty      = max(1, (int) ($cart_item['quantity'] ?? 1));
        $guests   = \Sibooking\Model\Guests::fromCartItem($cart_item);
        try {
            $quote = \Sibooking\Ajax\Price::quote($id, substr($from, 0, 10), substr($to, 0, 10), $fromTime, $toTime, $qty, $guests ? $guests : []);
        } catch (\Throwable $e) {
            return [];
        }
        if (!is_array($quote) || empty($quote['lines']) || !is_array($quote['lines'])) {
            return [];
        }
        $incl  = function_exists('WC') && WC()->cart && WC()->cart->display_prices_including_tax();
        $shown = static function ($amount) use ($product, $incl) {
            $args  = ['qty' => 1, 'price' => abs((float) $amount)];
            $value = $incl ? wc_get_price_including_tax($product, $args) : wc_get_price_excluding_tax($product, $args);
            return ((float) $amount < 0 ? -1 : 1) * round(\Sibooking\Model\Money::settle($value), wc_get_price_decimals());
        };
        $units = max(1, (int) ($quote['quantity'] ?? $qty));
        $lines = [];
        $sum   = 0.0;
        foreach ([[$quote['lines'], $units], [isset($quote['extra_lines']) && is_array($quote['extra_lines']) ? $quote['extra_lines'] : [], 1]] as $set) {
            foreach ($set[0] as $l) {
                if (is_array($l) && 'info' === ($l['kind'] ?? '')) {
                    continue; // a line without an amount (an add-on shows it in its own row)
                }
                if (!is_array($l) || !isset($l['amount']) || !is_numeric($l['amount'])) {
                    return [];
                }
                $amount  = $shown($l['amount']);
                $sum    += $amount * $set[1];
                $lines[] = ['label' => (string) ($l['label'] ?? ''), 'amount' => $amount];
            }
        }
        // what the cart charges for the line, as it shows it (its Subtotal column)
        $charged = $incl ? wc_get_price_including_tax($product, ['qty' => $qty]) : wc_get_price_excluding_tax($product, ['qty' => $qty]);
        // a cent a line for the tax worked out line by line rather than on the whole
        if (abs(round((float) $charged, wc_get_price_decimals()) - $sum) > 0.005 + 0.01 * count($lines)) {
            return [];
        }
        return $lines;
    }

    /**
     * A cart line's rental length ("2 days", "3 nights", "5 hours"), '' when it has none to show.
     *
     * @param array $cart_item
     * @return string
     */
    public function cartLengthText($cart_item) {
        $from = (string) ($cart_item['sibooking-from'] ?? '');
        $to   = (string) ($cart_item['sibooking-to'] ?? '');
        if ('' === $from || '' === $to) {
            return '';
        }
        $productId = (int) ($cart_item['product_id'] ?? 0);
        $pid       = !empty($cart_item['variation_id']) ? (int) $cart_item['variation_id'] : $productId;
        $useTime   = $productId && (new AdminOrderDates())->uses_time($productId);
        // a stay of nights has its own "Nights" row (Includes\Stays::cart_dates())
        // the days the line's price charged (its snapshot, B07), so the row and the price agree
        $length    = $pid && \Sibooking\Model\Stay::nightly($pid) ? '' : AdminOrderDates::lengthText($from, $to, $useTime, $productId, $cart_item);
        /**
         * The "Length" row under a rental's cart and checkout line ("2 days", "3 nights").
         * '' leaves the row out (a recurring line, whose end date is not a return date).
         *
         * @since 1.0.16
         *
         * @param string $length
         * @param array  $cart_item
         */
        return (string) apply_filters('sibooking_cart_rental_length', $length, $cart_item);
    }

    /**
     * @param $meta_data
     * @param $item
     * @return mixed
     */
    public function localize_dates( $meta_data, $item) {

        // the party: one "Guests" row carrying the breakdown, the breakdown keys themselves hidden
        $guests = \Sibooking\Model\Guests::fromOrderItem($item);
        $hideGuestKeys = array_map(static function ($k) { return \Sibooking\Model\Guests::PREFIX . $k; }, array_diff(\Sibooking\Model\Guests::KEYS, ['guests']));

        foreach ( $meta_data as $id => $meta_array ) {

            if ( in_array( $meta_array->key, $hideGuestKeys, true ) ) {
                if ( $guests && isset( $guests['guests'] ) && $guests['guests'] > 0 ) {
                    unset( $meta_data[ $id ] );
                } else {
                    // no total stored (a hand-edited line): the first breakdown row carries the whole party
                    $meta_data[ $id ]->display_key   = __( 'Guests', 'sales-igniter-rentals-bookings-lite' );
                    $meta_data[ $id ]->display_value = esc_html( \Sibooking\Model\Guests::displayValue( $guests ) );
                    $guests = [];
                }
                continue;
            }

            if ( \Sibooking\Model\Guests::PREFIX . 'guests' === $meta_array->key ) {
                $config = \Sibooking\Model\Guests::config( is_callable( [ $item, 'get_product_id' ] ) ? ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() ) : 0 );
                $meta_data[ $id ]->display_key   = $config['label'];
                $meta_data[ $id ]->display_value = esc_html( \Sibooking\Model\Guests::displayValue( $guests ) );
                continue;
            }

            // does not always work some times key and value is used for output instead of display_key and display_value

            if ( 'sibooking-from' === $meta_array->key ) {
                $meta_data[$id]->display_key = __( 'Start Date', 'sales-igniter-rentals-bookings-lite' );
                $meta_data[$id]->display_value = UtilityDate::localizeDate($meta_array->value);
            }

            if ( 'sibooking-to' === $meta_array->key ) {
                $meta_data[$id]->display_key = __( 'End Date', 'sales-igniter-rentals-bookings-lite' );
                $meta_data[$id]->display_value = UtilityDate::localizeDate($meta_array->value);
                /**
                 * The end date as an order line shows it (order screen, emails, My Account), after it was
                 * localised.
                 *
                 * @since 1.0.2
                 *
                 * @param string                 $value     the displayed end date
                 * @param array                  $meta_data the line's formatted meta
                 * @param \WC_Order_Item_Product $item
                 */
                $meta_data[$id]->display_value = apply_filters('sibooking_adjust_endformatted', $meta_data[$id]->display_value,$meta_data,$item);
            }

        }

        return $meta_data;

    }


    /**
     *
     * Copies the cart items meta to the order item meta for booking fields
     *
     * @param $item \WC_Order_Item
     * @param $cart_item_key
     * @param $values
     * @param $order
     * @return void
     */
    public function add_booking_meta_to_order_item($item, $cart_item_key, $values, $order) {
        if(!empty($values['_sibooking-isbookingpurchase'])){
            $item->add_meta_data( '_sibooking-isbookingpurchase', $values['_sibooking-isbookingpurchase'] );
        }

        if ( empty( $values['sibooking-from'] ) ) {
            return;
        }
        $item->add_meta_data( 'sibooking-from', $values['sibooking-from'] );
        $item->add_meta_data('sibooking-to', $values['sibooking-to'] );

        // unified pricing: the engine's answer for the line, as the cart priced it (hidden on the order screen)
        $snapshot = $values[ \Sibooking\Model\Pricing\Unified::SNAPSHOT_META ] ?? null;
        if ( is_string( $snapshot ) && '' !== $snapshot ) {
            $item->add_meta_data( \Sibooking\Model\Pricing\Unified::SNAPSHOT_META, $snapshot, true );
        }

        // the party: scalars only (WooCommerce drops non-scalar formatted meta), non-zero only
        $guests = \Sibooking\Model\Guests::fromCartItem($values);
        foreach (\Sibooking\Model\Guests::toMeta($guests) as $name => $value) {
            $item->add_meta_data($name, $value);
        }
    }



    public function format_key($key, $meta, $item) {
        // By using $meta-key we are sure we have the correct one.
        if ( 'sibooking-from' === $meta->key ) {
            $key = __( 'Start Date', 'sales-igniter-rentals-bookings-lite' );
        }
        if ( 'sibooking-to' === $meta->key ) {
            $key = __( 'End Date', 'sales-igniter-rentals-bookings-lite' );
        }
    }

    public function hide_booking_fields($hidden_meta) {
        // Let's hide the meta 'something'.
        $hidden_meta[] = '_sibooking-isbookingpurchase';
        return $hidden_meta;
    }


}
