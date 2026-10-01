<?php

namespace Sibooking\Ajax;

use Sibooking\Model\DisabledDates;
use Sibooking\Model\Inventory;
use Sibooking\Model\InventoryArray;
use Sibooking\Model\CalendarConfig;
use Sibooking\Model\CalendarStyle;

class Calendar {


    public Inventory $inventory;
    public InventoryArray $inventoryArray;

    /**
     * The keys of getCalendarData() that go out of date on a page that a full-page
     * cache has stored: live availability, the date limits (both relative to "today"),
     * the visitor's own session dates and the nonce (nonces live 12-24 hours).
     * Everything else in the payload is configuration and is safe to cache.
     */
    const VOLATILE_KEYS = [
        'qtyinstock',
        'inventoryQuantity',
        'inventoryArray',
        'fullybooked_dates',
        'minDate',
        'maxFutureDaysDate',
        'sessionFromDate',
        'sessionToDate',
        // the party the visitor last searched for or booked (pre-fill only): one visitor's
        // party must not be served to the next from a cached page
        'sessionGuests',
        'nonce',
        // stays of nights: the days a stay ends and another begins
        'turnover_dates',
    ];

    /** Set while building a refresh payload: skip everything VOLATILE_KEYS does not need. */
    private $slim = false;

    public function init( ) {
        add_action( 'wp_ajax_sibooking_calendar', [$this, 'sibooking_calendar'] );
        add_action( 'wp_ajax_nopriv_sibooking_calendar', [$this,'sibooking_calendar'] );
        add_action( 'wp_ajax_sibooking_calendar_fresh', [$this, 'sibooking_calendar_fresh'] );
        add_action( 'wp_ajax_nopriv_sibooking_calendar_fresh', [$this, 'sibooking_calendar_fresh'] );
    }

    public function __construct(){
        $this->inventory = new Inventory();
        $this->inventoryArray = new InventoryArray();
    }

    /**
     * VOLATILE_KEYS, plus the keys another plugin adds to the calendar data
     * (`sibooking_calendar_data`) that go out of date the same way.
     *
     * @return string[]
     */
    public static function volatileKeys() {
        /**
         * The keys of the calendar data that a cached product page must fetch fresh:
         * live availability, dates measured from today, the visitor's own session.
         * A plugin that adds such a key to `sibooking_calendar_data` lists it here.
         *
         * @param string[] $keys
         */
        $keys = apply_filters( 'sibooking_calendar_volatile_keys', self::VOLATILE_KEYS );
        return array_values( array_unique( array_merge( self::VOLATILE_KEYS, array_filter( (array) $keys, 'is_string' ) ) ) );
    }

    /**
     * Calendar data for a variation, composite or bundle selection on the product page
     * (variation.js, composite.js, bundle.js). Public and read-only, like the product
     * page it serves: it returns the availability any visitor sees there and changes
     * nothing. It checks the calendar's nonce (`sibooking-calendar`, which the scripts
     * renew on a cached page through sibooking_calendar_fresh()) and a per-client rate
     * limit, then reads and sanitises each value here and hands them to getCalendarData(),
     * which reads nothing posted itself.
     */
    public function sibooking_calendar(){
        // Kevin's answer to review Q10: the shopper calls stay open to visitors, but carry
        // the calendar's nonce (sibooking.data.nonce; the scripts renew it on a cached page
        // through sibooking_calendar_fresh) and are rate limited per client
        if ( false === check_ajax_referer( 'sibooking-calendar', 'nonce', false ) ) {
            wp_send_json_error( [ 'message' => 'expired', 'code' => 'bad_nonce' ], 403 );
        }
        if ( ! \Sibooking\Model\RateLimit::hit( 'calendar' ) ) {
            \Sibooking\Model\RateLimit::refuse();
        }
        // Review finding SEC-03: this endpoint is public, so it only answers for products a
        // visitor could open, an unknown id is a 404 rather than a fatal (which also sent
        // recovery-mode emails), and one request cannot fan out into hundreds of
        // availability computations through an uncapped composite[] list.
        // Every value below is read after the nonce check above and sanitised for its type.
        $ids     = [];
        $plain   = null;
        $request = [];
        if ( isset( $_POST['composite'] ) && is_array( $_POST['composite'] ) ) {
            $composites = map_deep( wp_unslash( $_POST['composite'] ), 'sanitize_text_field' );
            if ( count( $composites ) > self::MAX_COMPOSITE_COMPONENTS ) {
                wp_send_json_error( [ 'message' => 'too many components' ], 400 );
            }
            $request['composite'] = [];
            foreach ( $composites as $composite ) {
                if ( is_array( $composite ) && ! empty( $composite['product_id'] ) ) {
                    $ids[] = absint( $composite['product_id'] );
                    $request['composite'][] = [ 'product_id' => absint( $composite['product_id'] ), 'quantity' => isset( $composite['quantity'] ) ? absint( $composite['quantity'] ) : 0 ];
                }
            }
            // the composite or bundle product itself: its rental settings are the calendar's
            $request['compositeid'] = isset( $_POST['compositeid'] ) ? absint( wp_unslash( $_POST['compositeid'] ) ) : 0;
            if ( $request['compositeid'] ) {
                $ids[] = $request['compositeid'];
            }
        } elseif ( isset( $_POST['variationid'] ) ) {
            $request['variationid'] = absint( wp_unslash( $_POST['variationid'] ) );
            $ids[] = $request['variationid'];
        } else {
            // a plain product id (the old handler fataled without a variation or composite)
            $plain = isset( $_POST['productid'] ) ? absint( wp_unslash( $_POST['productid'] ) ) : 0;
            $ids[] = $plain;
        }
        foreach ( $ids as $id ) {
            if ( ! self::isPublicProduct( $id ) ) {
                wp_send_json_error( [ 'message' => 'unknown product' ], 404 );
            }
        }
        try {
            $params = [ 'ids' => $ids, 'request' => $request, 'day' => \Sibooking\Model\Clock::todayString() ];
            $result = $this->withVisitor( \Sibooking\Model\ResponseCache::remember( 'calendar', $params, function () use ( $plain, $request ) {
                return $this->getCalendarData( null, $plain, [], 0, $request );
            }, [ 'inventory', 'pricing' ] ) );
        } catch ( \Throwable $e ) {
            \Sibooking\Model\Log::error( 'The calendar data request failed', [ 'products' => implode( ',', $ids ), 'error' => $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine() ] );
            wp_send_json_error( [ 'message' => 'calendar unavailable' ], 500 );
        }
        wp_send_json_success($result);
    }

    /** The most components one composite calendar request may ask about. */
    const MAX_COMPOSITE_COMPONENTS = 20;

    /**
     * A product the public calendar may describe: it exists and is published (a
     * variation: it and its parent). Draft, pending and private products used to be
     * answered too. "Hidden" catalogue visibility is allowed: a composite's or
     * bundle's components are usually hidden, and WooCommerce itself sells a hidden
     * product to anyone with its link. Shop staff may ask about any product, which is
     * what the admin screens and previews do.
     *
     * @param int $id a product or variation id
     * @return bool
     */
    public static function isPublicProduct( $id ) {
        $product = $id ? wc_get_product( $id ) : false;
        if ( ! $product ) {
            return false;
        }
        if ( current_user_can( 'edit_products' ) ) {
            return true;
        }
        if ( 'publish' !== $product->get_status() ) {
            return false;
        }
        $parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : null;
        return ! $product->get_parent_id() || ( $parent && 'publish' === $parent->get_status() );
    }

    /** A product's after-buffer (Model\Buffer) in minutes: hours and days as they are set. */
    public static function bufferAfterMinutes( $productId ) {
        $after = ( new \Sibooking\Model\Buffer() )->getBufferAfter( $productId );
        $qty   = is_array( $after ) && is_numeric( $after['quantity'] ?? null ) ? (float) $after['quantity'] : 0.0;
        if ( $qty <= 0 ) {
            return 0;
        }
        $type = strtolower( (string) ( $after['type'] ?? 'days' ) );
        $per  = 0 === strpos( $type, 'min' ) ? 1 : ( 0 === strpos( $type, 'hour' ) ? 60 : 1440 );
        return (int) round( $qty * $per );
    }

    /**
     * The volatile half of the calendar data, for a product page that a full-page cache
     * may have served from storage. Read-only and public, like the product page itself:
     * it answers with what any visitor sees by opening that page, and changes nothing.
     *
     * NO NONCE, BY DESIGN: this is the request that hands a cached page a fresh nonce.
     * The page's own nonce is as old as the cache entry (12-24 hours is its lifetime),
     * so requiring it here would refuse exactly the pages this exists to repair. The
     * nonce it returns belongs to the session that asked for it.
     *
     * A GET (sibooking-fresh.js, since 1.0.9): it only reads. The answer is never stored
     * by a cache: admin-ajax.php and this method send no-cache headers, and the script
     * adds jQuery's cache-busting parameter.
     */
    public function sibooking_calendar_fresh(){
        // Read-only and public (see above): three ids of what the visitor is looking at,
        // each sanitised for its type; the product is then checked to be one a visitor may
        // open, and the request is rate limited. Nothing is saved.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- public, read-only (see the docblock)
        $variation = isset( $_GET['variationid'] ) ? absint( wp_unslash( $_GET['variationid'] ) ) : 0;
        $productid = $variation > 0 ? $variation : ( isset( $_GET['productid'] ) ? absint( wp_unslash( $_GET['productid'] ) ) : 0 );
        $display   = isset( $_GET['display'] ) && 'global' === sanitize_key( wp_unslash( $_GET['display'] ) ) ? 'global' : null;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ( $display === null && ! self::isPublicProduct( $productid ) ) {
            wp_send_json_error( [ 'message' => 'unknown product' ], 404 );
        }
        if ( ! \Sibooking\Model\RateLimit::hit( 'calendar' ) ) {
            \Sibooking\Model\RateLimit::refuse();
        }
        nocache_headers();
        $fresh = \Sibooking\Model\ResponseCache::remember( 'calendar', [ 'fresh' => $productid, 'display' => $display, 'day' => \Sibooking\Model\Clock::todayString() ], function () use ( $productid, $display ) {
            return $this->getFreshData( $productid, $display );
        }, [ 'inventory', 'pricing' ] );
        wp_send_json_success( array_intersect_key( $this->withVisitor( $fresh, $productid ), $fresh ) );
    }

    /**
     * The parts of the calendar data that belong to THIS visitor and this minute, laid
     * over an answer that may have come from the cache (Model\ResponseCache): the nonce,
     * their session's dates and party, and the date limits measured from now.
     *
     * @param array $data
     * @return array
     */
    private function withVisitor( array $data, $productid = null ) {
        $productid = $productid ? (int) $productid : ( ! empty( $data['productid'] ) ? (int) $data['productid'] : null );
        $config    = new CalendarConfig();
        if ( array_key_exists( 'nonce', $data ) ) {
            $data['nonce'] = wp_create_nonce( 'sibooking-calendar' );
        }
        if ( array_key_exists( 'minDate', $data ) ) {
            $data['minDate'] = $config->getStartDatePadding( $productid );
        }
        if ( array_key_exists( 'maxFutureDaysDate', $data ) ) {
            $data['maxFutureDaysDate'] = $config->getMaxFutureDaysDate( $productid );
        }
        if ( isset( WC()->session ) ) {
            if ( array_key_exists( 'sessionFromDate', $data ) ) {
                $data['sessionFromDate'] = WC()->session->get( 'fromdate' );
                $data['sessionToDate']   = WC()->session->get( 'todate' );
            }
            if ( array_key_exists( 'sessionGuests', $data ) ) {
                $remembered            = WC()->session->get( \Sibooking\Model\Guests::SESSION_KEY );
                $data['sessionGuests'] = null;
                if ( is_array( $remembered ) && $remembered ) {
                    $guests                = \Sibooking\Model\Guests::normalize( $remembered );
                    $guests['searched']    = \Sibooking\Model\Guests::SOURCE_CART !== ( $remembered[ \Sibooking\Model\Guests::SOURCE_KEY ] ?? '' );
                    $data['sessionGuests'] = $guests;
                }
            }
        }
        return $data;
    }

    /**
     * @param int         $productid
     * @param string|null $calendarDisplayType 'global' for the shortcode widget
     * @return array only self::VOLATILE_KEYS, built by the same code path as the page,
     *               so the numbers cannot drift from the ones rendered inline
     */
    public function getFreshData( $productid, $calendarDisplayType = null ) {
        $this->slim = true;
        try {
            $data = $this->getCalendarData( $calendarDisplayType, $productid ?: null );
        } finally {
            $this->slim = false;
        }
        return array_intersect_key( $data, array_flip( self::volatileKeys() ) );
    }

    /**
     * @param string|null $calendarDisplayType null (product page) | 'global' | 'preview'
     * @param int|null    $productid
     * @param int[]       $excludeOrderIds reservations of these orders are left out of the
     *                                     inventory (an order editing or extending its own dates)
     * @param int         $stockId         the variation whose pool of stock the inventory is
     *                                     read from (an order line of a variation: the order-date
     *                                     editor, an extension); 0 = the product's own (DATA-03)
     * @param array       $request         the selection a product page's script asked about, read
     *                                     and sanitised by the handler that checked its nonce
     *                                     (sibooking_calendar()): `variationid` (int), or `composite`
     *                                     (list of [ product_id, quantity ] ints) with `compositeid`
     *                                     (the composite or bundle product, int). This method reads
     *                                     nothing posted itself.
     */
    public function getCalendarData($calendarDisplayType=null,$productid=null, array $excludeOrderIds = [], $stockId = 0, array $request = []){

        if ($calendarDisplayType === 'preview') {
            /** This filter is documented at the end of this method. */
            return apply_filters('sibooking_calendar_data', $this->getPreviewCalendarData(), 0, 'preview', false);
        }

        $calendarConfig = new CalendarConfig();
        $isComposite = false;
        $isVariable = false;
        $inventoryArray = [];
        $fullyBookedDates = [];
        $inventoryQuantity = 0;

        if(!empty($request['variationid'])){
            $isVariable = true;
            $variationid = absint($request['variationid']);
        }

        // composite product logic
        if(!empty($request['composite']) && is_array($request['composite'])){
            $composites = $request['composite'];
            $isComposite = true;

            foreach($composites as $composite){
                $productid = $composite['product_id'];
                if(empty($productid)) continue;
                $quantity = $composite['quantity']; // quantity selected on composite by customer
                if(!is_numeric($quantity) || $quantity < 1){
                    continue; // default to 1 if not numeric or less than 1
                }
                $product = wc_get_product($productid);
                $inventoryArrayComposite = $this->inventoryArray->getUpcomingInventoryArrayForProductId((int) $productid, $excludeOrderIds);
                // No addBufferToInventoryArray() here: getInventoryArrayForProductId() builds the
                // intervals from start_with_buffer_datetime / end_with_buffer_datetime, which the write
                // path already widened by both turnover buffers (Model\Buffer, via Includes\Order).
                // Applying them again double-counted every buffer on the storefront calendar.
                // the same capacity every other path uses (review ARCH-02): stock 0 compared loosely equal
                // to null and became 100000, and the sibooking_max_qty filter was never asked
                $inventoryQuantity = (int) $this->inventory->getMaxQty($productid);
                $fullyBookedDatesComposite = $this->inventory->getFullyBookedDays($productid, $inventoryArrayComposite);
                $fullyBookedDatesComposite = $this->inventory->removeQuantityBelow($fullyBookedDatesComposite,$inventoryQuantity,$quantity);
                $inventoryArray = array_merge($inventoryArray, $inventoryArrayComposite);
                $fullyBookedDates = array_merge($fullyBookedDates,$fullyBookedDatesComposite);
            }

            // the composite or bundle product itself: min / max length, closed days, the rental
            // type and the day prices are its settings (until 1.0.9 this read absint() of the
            // composite[] list, which is 1 for any array, so they came from post 1)
            $productid = isset($request['compositeid']) ? absint($request['compositeid']) : 0;
        }


        // regular product logic
        if(!$isComposite && $calendarDisplayType != 'global'){
            if(!$isVariable){
                $product = wc_get_product($productid);
                $productid = $product->get_id();
            } else {
                $productid = $variationid;
                $product = wc_get_product($productid);
            }
            // the pool of stock the rows are counted in (Model\StockPool, DATA-03): a variation's
            // own, its parent's, or the product's
            $poolId = (int) $stockId > 0 ? (int) $stockId : (int) $productid;
            // only bookings a date picker can still meet: see getUpcomingInventoryArrayForProductId()
            $inventoryArray = $this->inventoryArray->getUpcomingInventoryArrayForProductId($poolId, $excludeOrderIds);
            // No addBufferToInventoryArray() here: getInventoryArrayForProductId() builds the
            // intervals from start_with_buffer_datetime / end_with_buffer_datetime, which the write
            // path already widened by both turnover buffers (Model\Buffer, via Includes\Order).
            // Applying them again double-counted every buffer on the storefront calendar.
            // the same capacity every other path uses (review ARCH-02): stock 0 compared loosely equal
                // to null and became 100000, and the sibooking_max_qty filter was never asked
                $inventoryQuantity = (int) $this->inventory->getMaxQty($poolId);
            $fullyBookedDates = $this->inventory->getFullyBookedDays($poolId, $inventoryArray);
        }

        if($calendarDisplayType == 'global'){
            $productid = null;
        }

        $calendarType = \Sibooking\Model\RentalTypes::of($productid);
        if ($calendarDisplayType == 'global') {
            // the shortcode / category widget picks dates for the whole catalogue: with a
            // null product id get_field() falls back to the current post, which on a
            // category page is whatever product the loop left there. The widget is always
            // an open start / end picker, with or without the time of day.
            $calendarType = \Sibooking\Model\RentalTypes::usesTime($calendarType) ? \Sibooking\Model\RentalTypes::DATETIME : \Sibooking\Model\RentalTypes::DATE;
        }
        $storeopen = $calendarConfig->getStoreOpenTime();
        $storeclose = $calendarConfig->getStoreCloseTime();
        $minDate = $calendarConfig->getStartDatePadding($productid);
        $maxFutureDaysDate = $calendarConfig->getMaxFutureDaysDate($productid);
        $minLength = $calendarConfig->getMinBookingLength($productid);
        $maxLength = $calendarConfig->getMaxBookingLength($productid);
        $dateInputFormat = $calendarConfig->getDateInputFormat();
        $sessionFromDate = '';
        $sessionToDate = '';
        $sessionGuests = null;
        if(isset(WC()->session)){
            $sessionFromDate = WC()->session->get('fromdate');
            $sessionToDate = WC()->session->get('todate');
            $remembered = WC()->session->get(\Sibooking\Model\Guests::SESSION_KEY);
            if (is_array($remembered) && $remembered) {
                $sessionGuests = \Sibooking\Model\Guests::normalize($remembered);
                // a search remembered it (the add-on), or the last add to cart did (DatesCart)
                $sessionGuests['searched'] = \Sibooking\Model\Guests::SOURCE_CART !== ($remembered[\Sibooking\Model\Guests::SOURCE_KEY] ?? '');
            }
        }
        // the closed-day lists are configuration, not availability: a weekly repeat expands
        // to ~150 ranges, and a refresh has no use for them
        $disabledDates = $this->slim ? [] : (new DisabledDates())->get_disabled_dates_by_product($productid,true,'both');
        $disabledDatesStart = $this->slim ? [] : (new DisabledDates())->get_disabled_dates_by_product($productid,true,'start');
        $disabledDatesEnd = $this->slim ? [] : (new DisabledDates())->get_disabled_dates_by_product($productid,true,'end');
        $dateInputFormatMoment = $calendarConfig->getDateInputFormatMoment();
        $timeFormat = $calendarConfig->getTimeInputFormat();
        $qtyinstock = 0;
        if($calendarDisplayType != 'global') {
            $qtyinstock = $this->inventory->getMaxQty((int) $stockId > 0 ? (int) $stockId : $productid);
        }
        $data = [
            'qtyinstock' => $qtyinstock,
            'disabled_dates' => $disabledDates,
            'disabled_dates_start' => $disabledDatesStart,
            'disabled_dates_end' => $disabledDatesEnd,
            'fullybooked_dates' => $fullyBookedDates,
            'inventoryArray' => $inventoryArray,
            'inventoryQuantity' => $inventoryQuantity,
            'calendarType' => $calendarType,
            'productid' => (int) $productid,
            'displayType' => $calendarDisplayType === 'global' ? 'global' : '',
            'ajaxurl' => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( 'sibooking-calendar' ),
            'storeopen' => $storeopen,
            'storeclose' => $storeclose,
            'maxFutureDaysDate' => $maxFutureDaysDate,
            'minDate' => $minDate,
            'minLength' => $minLength,
            'maxLength' => $maxLength,
            'inputDateFormat'  => $dateInputFormat,
            'inputDateFormatMoment' => $dateInputFormatMoment,
            'inputTimeFormat' => $timeFormat,
            'sessionFromDate' => $sessionFromDate,
            'sessionToDate' => $sessionToDate,
            'sessionGuests' => $sessionGuests,
            // "3 nights" or "3 days" in the booking bar (Includes\Price::lengthUnit())
            'lengthUnit' => $productid ? \Sibooking\Includes\Price::lengthUnit($productid) : \Sibooking\Includes\Price::defaultPeriod(),
            'isComposite' => $isComposite,
            // a stay of nights (Model\Stay): the check-out day is free and the length is in
            // nights; the picker's rules and the add-on's presentation read this
            'nightly' => $productid && $calendarDisplayType !== 'global' ? \Sibooking\Model\Stay::nightly((int) $productid) : false,
            'turnover_dates' => [],
            // the product's own after-buffer (turnaround) in minutes: the latest end the picker
            // offers leaves it before the next booking (sibookingCalendarRules.js maxDate())
            'bufferAfterMinutes' => $productid && $calendarDisplayType !== 'global' ? self::bufferAfterMinutes((int) $productid) : 0,
            // date picker selection + styler settings (Model\CalendarStyle); read by
            // sibookingCalendarUi.js, ignored by the previous picker
            'ui' => (new CalendarStyle())->getUiData(),
        ];
        if ($data['nightly']) {
            $data = array_merge($data, $this->stayData((int) $productid, (int) $stockId > 0 ? (int) $stockId : (int) $productid, $excludeOrderIds));
        }
        // 366 one-day prices through PriceCalculation, the most expensive part of the
        // payload and pure configuration: never rebuilt for a refresh
        $data['dayPrices'] = $this->slim ? [] : $this->getDayPrices($productid, $calendarType, $isComposite, $calendarDisplayType, $data['ui']);
        /**
         * The date picker's data for one product (or the global widget), after it is
         * built and before it is printed on the page or returned by the refresh request.
         * An add-on may adjust it: the stock and closed days that apply to a location,
         * say, or the opening hours the time slots are cut to. Nothing in this plugin
         * listens.
         *
         * @param array       $data
         * @param int         $productid           0 for the global widget
         * @param string|null $calendarDisplayType null (product page) | 'global'
         * @param bool        $slim                true for the cached-page refresh, which only
         *                                         returns Calendar::VOLATILE_KEYS
         */
        return apply_filters('sibooking_calendar_data', $data, (int) $productid, $calendarDisplayType, $this->slim);
    }

    /**
     * What the picker needs for a stay of nights beyond the sold-out nights: the turnover
     * buffers in whole days (a candidate stay's own cleaning days must not reach the next
     * arrival) and the days on which one stay ends and another begins.
     *
     * @return array{bufferBeforeDays: int, bufferAfterDays: int, turnover_dates: string[]}
     */
    private function stayData($productid, $poolId, array $excludeOrderIds) {
        $settingsId = \Sibooking\Model\Guests::fieldsId($productid);
        $buffer = new \Sibooking\Model\Buffer();
        $before = $buffer->getBufferBefore($settingsId);
        $after  = $buffer->getBufferAfter($settingsId);
        $ends = [];
        $starts = [];
        $from = \Sibooking\Model\Clock::todayString() . ' 00:00:00';
        foreach ((new \Sibooking\Model\Bookings())->getReservationsForProduct($poolId, $from, '9999-12-31 23:59:59', $excludeOrderIds) as $r) {
            if ('c' === ($r['t'] ?? '')) {
                continue; // a closed night is not a stay
            }
            if ('00:00:00' === substr((string) $r['e'], 11)) {
                $ends[substr((string) $r['e'], 0, 10)] = true;
            }
            $starts[substr((string) $r['s'], 0, 10)] = true;
        }
        $turnover = array_keys(array_intersect_key($ends, $starts));
        sort($turnover);
        return [
            'bufferBeforeDays' => \Sibooking\Model\Stay::wholeDays($before['quantity'] ?? 0, $before['type'] ?? 'days'),
            'bufferAfterDays'  => \Sibooking\Model\Stay::wholeDays($after['quantity'] ?? 0, $after['type'] ?? 'days'),
            'turnover_dates'   => $turnover,
        ];
    }

    /**
     * "Show price per day": the price of a one-day rental starting on each of the
     * next 366 days, formatted without decimals ('$50'), keyed by 'Y-m-d'. Only
     * for date-based single products with the styler option on -- time-of-day
     * prices depend on the hours picked and composites on the configuration.
     * ~60 ms for 180 days (PriceCalculation reads its ACF fields once per call,
     * cached by ACF within the request).
     *
     * @return array<string,string>
     */
    public function getDayPrices($productid, $calendarType, $isComposite, $calendarDisplayType, array $ui) {
        if (empty($ui['showPrices']) || $isComposite || $calendarDisplayType === 'global' || !$productid) {
            return [];
        }
        if (\Sibooking\Model\RentalTypes::usesTime($calendarType)) {
            return [];
        }
        $calc = new \Sibooking\Model\PriceCalculation();
        $out = [];
        // the store's today (Model\Clock), so the first price is for a day a customer can still pick
        $day = new \DateTime(\Sibooking\Model\Clock::todayString(\Sibooking\Model\Clock::PRICING));
        for ($i = 0; $i < 366; $i++) {
            $d = $day->format('Y-m-d');
            $price = $calc->calculatePrice($productid, $d . ' 00:00:00', $d . ' 23:59:00', ['source' => 'day_prices']);
            if (is_numeric($price)) {
                $out[$d] = html_entity_decode(wp_strip_all_tags(wc_price((float) $price, ['decimals' => 0])), ENT_QUOTES, 'UTF-8');
            }
            $day->modify('+1 day');
        }
        return $out;
    }

    /**
     * Sample data for the Calendar Styler's live preview: a time-of-day product
     * with 3 in stock, two sold-out days, two "1 left" days, one same-day
     * booking (blocks 10:00-14:00) and two closed days, one with a reason.
     * All relative to next month so the preview never goes stale.
     */
    public function getPreviewCalendarData(){
        $calendarConfig = new CalendarConfig();
        $m = new \DateTime(\Sibooking\Model\Clock::todayString());
        $m->modify('first day of next month');
        $day = function ($d) use ($m) { return $m->format('Y-m-') . str_pad((string) $d, 2, '0', STR_PAD_LEFT); };
        $inventoryArray = [
            ['s' => $day(9) . ' 10:00:00', 'e' => $day(9) . ' 14:00:00', 'q' => 3, 'd' => ['o' => 3]],
            ['s' => $day(15) . ' 00:00:00', 'e' => $day(16) . ' 23:59:00', 'q' => 3, 'd' => ['o' => 3]],
            ['s' => $day(21) . ' 00:00:00', 'e' => $day(22) . ' 23:59:00', 'q' => 2, 'd' => ['o' => 2]],
        ];
        return [
            'qtyinstock' => 3,
            'disabled_dates' => [
                ['from' => $day(12), 'to' => $day(12), 'reason' => __('Closed for stocktake', 'sales-igniter-rentals-bookings-lite')],
                ['from' => $day(26), 'to' => $day(26)],
            ],
            'disabled_dates_start' => [],
            'disabled_dates_end' => [],
            'fullybooked_dates' => [
                ['date' => $day(15), 'quantity' => 3], ['date' => $day(16), 'quantity' => 3],
                ['date' => $day(21), 'quantity' => 2], ['date' => $day(22), 'quantity' => 2],
            ],
            'inventoryArray' => $inventoryArray,
            'inventoryQuantity' => 3,
            'calendarType' => 'datetime',
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('sibooking-calendar'),
            'storeopen' => $calendarConfig->getStoreOpenTime(),
            'storeclose' => $calendarConfig->getStoreCloseTime(),
            'maxFutureDaysDate' => null,
            'minDate' => \Sibooking\Model\Clock::todayString(),
            'minLength' => '',
            'maxLength' => '',
            'inputDateFormat' => $calendarConfig->getDateInputFormat(),
            'inputDateFormatMoment' => $calendarConfig->getDateInputFormatMoment(),
            'inputTimeFormat' => $calendarConfig->getTimeInputFormat(),
            'sessionFromDate' => '',
            'sessionToDate' => '',
            'sessionGuests' => null,
            'lengthUnit' => \Sibooking\Includes\Price::defaultPeriod(),
            'isComposite' => false,
            'ui' => (new CalendarStyle())->getUiData(),
            'dayPrices' => $this->previewDayPrices($m),
        ];
    }

    /** Sample per-day prices: $50 a day, $65 at the weekend, for 90 days from the first of next month. */
    private function previewDayPrices(\DateTime $firstOfNextMonth) {
        $out = [];
        $d = new \DateTime(\Sibooking\Model\Clock::todayString());
        for ($i = 0; $i < 120; $i++) {
            $weekend = in_array((int) $d->format('N'), [6, 7], true);
            $out[$d->format('Y-m-d')] = html_entity_decode(wp_strip_all_tags(wc_price($weekend ? 65 : 50, ['decimals' => 0])), ENT_QUOTES, 'UTF-8');
            $d->modify('+1 day');
        }
        return $out;
    }

}
