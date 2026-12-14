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
        // the fully booked days only a turnover buffer fills (bufferDays())
        'buffer_days',
        // the dates this visitor's cart locks the picker on (Model\SameDates)
        'sameDates',
    ];

    /**
     * The keys of VOLATILE_KEYS that belong to the visitor and the minute rather than to a
     * product's stock: all a composite's or bundle's refresh returns (selectionParent()).
     */
    const VISITOR_KEYS = [
        'minDate',
        'maxFutureDaysDate',
        'sessionFromDate',
        'sessionToDate',
        'sessionGuests',
        'sameDates',
        'nonce',
    ];

    /** Set while building a refresh payload: skip everything VOLATILE_KEYS does not need. */
    private $slim = false;

    /** Set by forPage(): the day prices cover the months the picker opens on (dayPricesWindow()). */
    private $page = false;

    /** The most days one sibooking_day_prices request prices (three months). */
    const DAY_PRICES_MAX_SPAN = 93;

    /**
     * sibooking_day_prices requests a minute per client, in a bucket of their own ('day_prices'):
     * a visitor makes one per month change, so shoppers sharing an address (an office, a proxy
     * that does not pass the visitor's) can browse the year without using up the calendar
     * refresh's own limit. Over it the picker shows no price on those days, never an error.
     */
    const DAY_PRICES_RATE = 120;

    public function init( ) {
        add_action( 'wp_ajax_sibooking_calendar', [$this, 'sibooking_calendar'] );
        add_action( 'wp_ajax_nopriv_sibooking_calendar', [$this,'sibooking_calendar'] );
        add_action( 'wp_ajax_sibooking_calendar_fresh', [$this, 'sibooking_calendar_fresh'] );
        add_action( 'wp_ajax_nopriv_sibooking_calendar_fresh', [$this, 'sibooking_calendar_fresh'] );
        // the product page's own two calls on WooCommerce's front-end endpoint too (shopperUrl())
        foreach ( self::SHOPPER_CALLS as $call ) {
            add_action( 'wc_ajax_' . $call, [ __CLASS__, 'shopperCall' ] );
        }
        add_action( 'wp_ajax_sibooking_day_prices', [$this, 'sibooking_day_prices'] );
        add_action( 'wp_ajax_nopriv_sibooking_day_prices', [$this, 'sibooking_day_prices'] );
    }

    /** The calls a product page makes on its own, answered on ?wc-ajax= too (shopperUrl()). */
    const SHOPPER_CALLS = [ 'sibooking_calendar_fresh', 'sibooking_rental_price' ];

    /**
     * `wc_ajax_sibooking_calendar_fresh` / `wc_ajax_sibooking_rental_price`: runs the action's
     * `wp_ajax_` (signed in) or `wp_ajax_nopriv_` hook, as admin-ajax.php does, so everything
     * hung there answers on this endpoint too -- this plugin's handler, and another plugin's
     * callback before it (one that answers first for a product whose price it hides, say: skip
     * it and the price would show). Ends as admin-ajax.php does when nothing answered.
     */
    public static function shopperCall() {
        $call = substr( (string) current_action(), strlen( 'wc_ajax_' ) );
        if ( ! in_array( $call, self::SHOPPER_CALLS, true ) ) {
            wp_die( '0', 400 );
        }
        do_action( ( is_user_logged_in() ? 'wp_ajax_' : 'wp_ajax_nopriv_' ) . $call );
        wp_die( '0' );
    }

    /**
     * WooCommerce's front-end AJAX address, `?wc-ajax=%%endpoint%%`, for the two calls a
     * visitor's product page makes on its own: the cached-page refresh
     * (sibooking_calendar_fresh) and the price quote (Ajax\Price, sibooking_rental_price).
     * Both answer there too (shopperCall()). admin-ajax.php boots wp-admin and every admin-only
     * service of every plugin for each call; the storefront endpoint skips that (about
     * 0.05 s a call on the demo). The scripts take this address first and fall back to
     * `ajaxurl` when a call fails (sibAjax.url(), sibooking-fresh.js).
     *
     * Empty on a wp-admin screen (the order screen's dates box keeps admin-ajax.php) and
     * without WooCommerce's AJAX class.
     *
     * @since 1.0.26
     * @return string
     */
    public static function shopperUrl() {
        if ( ( is_admin() && ! wp_doing_ajax() ) || ! class_exists( '\WC_AJAX' ) ) {
            return '';
        }
        return (string) \WC_AJAX::get_endpoint( '%%endpoint%%' );
    }

    /**
     * The product page's own build (templates/single-product/add-to-cart/calendar.php): its
     * day prices cover the months the picker opens on, not the whole year (dayPricesWindow());
     * the picker loads the others as the visitor goes towards them (sibooking_day_prices(),
     * sibookingCalendarUi.js loadDayPrices()). A year of one-day prices was the most expensive
     * part of a product page and of the page an add to cart sends back (speed audit 2026-11-12).
     *
     * @since 1.0.26
     * @return $this
     */
    public function forPage() {
        $this->page = true;
        return $this;
    }

    /**
     * The day prices of some more days of a product page's calendar, for the picker to show as
     * the visitor goes to them (forPage()). Public and read-only like the cached-page refresh: the
     * price per day the page itself would have printed, for a visitor who may open the product;
     * rate limited per client in its own bucket (DAY_PRICES_RATE). Each answer is the same as the
     * whole year's build for its days and goes through the same getDayPrices() and
     * sibooking_calendar_day_prices, so a plugin that hides a product's day prices hides them here
     * too, and a product whose price a plugin keeps off the storefront (Price::visible()) gets none,
     * as its page prints none; nothing is stored.
     *
     * GET productid (int), from and to (Y-m-d, inside the year the page prices; at most
     * DAY_PRICES_MAX_SPAN days). Answers { dayPrices: { 'Y-m-d': '$50', ... }, from, to }.
     */
    public function sibooking_day_prices() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- public, read-only (see the docblock)
        $productid = isset( $_GET['productid'] ) ? absint( wp_unslash( $_GET['productid'] ) ) : 0;
        $from      = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
        $to        = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ( ! self::isPublicProduct( $productid ) ) {
            wp_send_json_error( [ 'message' => 'unknown product' ], 404 );
        }
        if ( ! self::isDay( $from ) || ! self::isDay( $to ) || $to < $from ) {
            wp_send_json_error( [ 'message' => 'bad dates' ], 400 );
        }
        if ( ! \Sibooking\Model\RateLimit::hit( 'day_prices', self::DAY_PRICES_RATE ) ) {
            \Sibooking\Model\RateLimit::refuse();
        }
        nocache_headers();
        [ $first, $last ] = self::dayPricesYear();
        // a product whose price a plugin keeps from this visitor: no day prices, as its page prints none (getCalendarData())
        if ( ! \Sibooking\Includes\Price::visible( $productid, \Sibooking\Includes\Price::SHOWN_CALENDAR ) ) {
            wp_send_json_success( [ 'dayPrices' => (object) [], 'from' => max( $from, $first ), 'to' => min( $to, $last ) ] );
        }
        $from = max( $from, $first );
        $to   = min( $to, $last, self::addDays( $from, self::DAY_PRICES_MAX_SPAN - 1 ) );
        $settingsId = \Sibooking\Model\PricingSubject::of( $productid );
        $prices = $from > $to ? [] : $this->getDayPrices( $settingsId, $this->pickerType( $settingsId, null ), false, null, ( new CalendarStyle() )->getUiData(), $from, $to );
        wp_send_json_success( [ 'dayPrices' => (object) $prices, 'from' => $from, 'to' => $to ] );
    }

    /** @return string[] [ first, last ]: the days a calendar's day prices cover, today and the 365 after it (the store's pricing clock) */
    private static function dayPricesYear() {
        $first = \Sibooking\Model\Clock::todayString( \Sibooking\Model\Clock::PRICING );
        return [ $first, self::addDays( $first, 365 ) ];
    }

    /** A real day as 'Y-m-d' (not 2026-02-30, which DateTime would roll into March). */
    private static function isDay( $value ) {
        if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
            return false;
        }
        $day = \DateTime::createFromFormat( '!Y-m-d', $value );
        return $day && $day->format( 'Y-m-d' ) === $value;
    }

    private static function addDays( $day, $days ) {
        return ( new \DateTime( $day ) )->modify( ( $days < 0 ? '' : '+' ) . (int) $days . ' days' )->format( 'Y-m-d' );
    }

    /**
     * The days a product page prints the day prices of (forPage()): from the first of the month
     * the picker opens on -- the earliest start's (minDate), as flatpickr opens there -- to the
     * end of the month after it; through the month after the visitor's remembered start too when
     * that is later (the picker opens on it, setInitialDates()). Inside the year the prices cover.
     * The picker loads the rest month by month, always two months ahead of the one on show.
     *
     * @param string $minDate         the payload's minDate
     * @param string $sessionFromDate the payload's sessionFromDate
     * @return array{first:string,last:string,from:string,to:string}
     */
    public static function dayPricesWindow( $minDate, $sessionFromDate ) {
        [ $first, $last ] = self::dayPricesYear();
        $opening = substr( (string) $minDate, 0, 10 );
        $opening = self::isDay( $opening ) && $opening > $first ? min( $opening, $last ) : $first;
        $month   = new \DateTime( substr( $opening, 0, 8 ) . '01' );
        $from    = max( $first, $month->format( 'Y-m-d' ) );
        $to      = ( clone $month )->modify( 'last day of next month' )->format( 'Y-m-d' );
        $session = substr( (string) $sessionFromDate, 0, 10 );
        if ( self::isDay( $session ) && $session > $to && $session <= $last ) {
            $to = ( new \DateTime( substr( $session, 0, 8 ) . '01' ) )->modify( 'last day of next month' )->format( 'Y-m-d' );
        }
        return [ 'first' => $first, 'last' => $last, 'from' => $from, 'to' => min( $to, $last ) ];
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
         * @since 1.0.9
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
        // The owner's answer to review Q10: the shopper calls stay open to visitors, but carry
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
                    // a variable component or bundled item: the chosen variation's stock (1.0.13)
                    $variation = isset( $composite['variation_id'] ) ? absint( $composite['variation_id'] ) : 0;
                    if ( $variation ) {
                        $ids[] = $variation;
                    }
                    $request['composite'][] = [ 'product_id' => absint( $composite['product_id'] ), 'variation_id' => $variation, 'quantity' => isset( $composite['quantity'] ) ? absint( $composite['quantity'] ) : 0 ];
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
            // day prices a plugin keeps from this visitor are left out of the answer, so the
            // shared cache keeps the two answers apart
            $hidden = array_values( array_filter( $ids, static function ( $id ) {
                return ! \Sibooking\Includes\Price::visible( $id, \Sibooking\Includes\Price::SHOWN_CALENDAR );
            } ) );
            if ( $hidden ) {
                $params['pricesHidden'] = $hidden;
            }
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

    /**
     * A kit's container product (a composite, a bundle, or a kind a plugin registers:
     * Model\KitTypes): its calendar's stock is the selection's, loaded by composite.js /
     * bundle.js (or the kind's own script) through sibooking_calendar() with the chosen parts.
     *
     * @param int $productId
     * @return bool
     */
    public static function selectionParent( $productId ) {
        $product = $productId ? wc_get_product( $productId ) : null;
        return \Sibooking\Model\KitTypes::isContainer( $product );
    }

    /** A product's after-buffer (Model\Buffer) in exact minutes (Model\Turnover). */
    public static function bufferAfterMinutes( $productId ) {
        return \Sibooking\Model\Turnover::afterMinutes( $productId );
    }

    /**
     * The turnover a NEW rental of this product needs, in exact minutes, for the calendar
     * rules (sibookingCalendarRules.js): add-to-cart widens the rental by it on both sides
     * (Includes\Validation::bufferedWindow(), through Model\Buffer), so the slot grid of a
     * time-of-day calendar and the start days / last end day of a date calendar do too -- a
     * pick-up waits Before minutes after a reservation ends, a return comes After minutes
     * before one starts. Read from the product the cart checks (a variation's parent). 0
     * when $applies is false: a stay of nights, whose turnover is whole days (stayData()),
     * the shop-wide widget, a composite.
     *
     * @return array{turnoverBeforeMinutes: int, turnoverAfterMinutes: int}
     */
    public static function turnoverMinutes( $productId, $applies ) {
        $settingsId = \Sibooking\Model\Guests::fieldsId( (int) $productId );
        return [
            'turnoverBeforeMinutes' => $applies && $settingsId ? \Sibooking\Model\Turnover::beforeMinutes( $settingsId ) : 0,
            'turnoverAfterMinutes'  => $applies && $settingsId ? \Sibooking\Model\Turnover::afterMinutes( $settingsId ) : 0,
        ];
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
        $display   = isset( $_GET['display'] ) ? sanitize_key( wp_unslash( $_GET['display'] ) ) : '';
        $display   = in_array( $display, [ 'global', \Sibooking\Includes\GroupedRentals::DISPLAY ], true ) ? $display : null;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ( 'global' !== $display && ! self::isPublicProduct( $productid ) ) {
            wp_send_json_error( [ 'message' => 'unknown product' ], 404 );
        }
        nocache_headers();
        $fresh = \Sibooking\Model\ResponseCache::remember( 'calendar', [ 'fresh' => $productid, 'display' => $display, 'day' => \Sibooking\Model\Clock::todayString() ], function () use ( $productid, $display ) {
            // Counted only when the answer is worked out (1.0.27): an answer the response
            // cache already holds costs no more than refusing it would, and counting it was
            // a database write on every product view (a transient, without an object cache),
            // the largest single cost of this request. With the cache off (the
            // sibooking_cache_public_responses filter) every request is worked out, so every
            // request is counted, as before.
            if ( ! \Sibooking\Model\RateLimit::hit( 'calendar' ) ) {
                \Sibooking\Model\RateLimit::refuse();
            }
            return $this->getFreshData( $productid, $display );
        }, [ 'inventory', 'pricing' ] );
        if ( null === $display && self::selectionParent( $productid ) ) {
            // A composite's or bundle's stock is its chosen parts' (composite.js / bundle.js
            // load it with every choice); the product's own would overwrite that selection
            // when this answer arrives after it, offering every day (1.0.13).
            $fresh = array_intersect_key( $fresh, array_flip( self::VISITOR_KEYS ) );
        }
        $answer = array_intersect_key( $this->withVisitor( $fresh, $productid, $display ), $fresh );
        /**
         * The cached-page refresh's answer for THIS visitor (sibooking_calendar_fresh, the one
         * uncached request a product page makes). A plugin that prints something of its own
         * for one visitor on the product page -- the location they chose, today's opening
         * hours -- adds it here, so a page a full-page cache filled for someone else (or
         * yesterday) is put right without a request of its own. Never stored by the response
         * cache: built per request.
         *
         * @since 1.0.13
         *
         * @param array       $answer    the refresh's keys
         * @param int         $productid the product (or variation) the page is for; 0 for the shop widget
         * @param string|null $display   'global', 'grouped' or null (a product page)
         */
        $answer = (array) apply_filters( 'sibooking_calendar_fresh_answer', $answer, (int) $productid, $display );
        wp_send_json_success( $answer );
    }

    /**
     * The parts of the calendar data that belong to THIS visitor and this minute, laid
     * over an answer that may have come from the cache (Model\ResponseCache): the nonce,
     * their session's dates and party, and the date limits measured from now.
     *
     * @param array $data
     * @return array
     */
    private function withVisitor( array $data, $productid = null, $display = null ) {
        $display   = $display ? $display : ( $data['displayType'] ?? null );
        $productid = $productid ? (int) $productid : ( ! empty( $data['productid'] ) ? (int) $data['productid'] : null );
        // the date limits are the product's settings: a variation's parent (AVAIL-01)
        $productid = $productid ? \Sibooking\Model\PricingSubject::of( $productid ) : $productid;
        $config    = new CalendarConfig();
        // a grouped page's picker: the limits its rental children share (GroupedRentals::settings())
        $group     = \Sibooking\Includes\GroupedRentals::DISPLAY === $display && $productid ? \Sibooking\Includes\GroupedRentals::settings( $productid ) : null;
        if ( array_key_exists( 'nonce', $data ) ) {
            $data['nonce'] = wp_create_nonce( 'sibooking-calendar' );
        }
        if ( array_key_exists( 'minDate', $data ) ) {
            $data['minDate'] = $group ? $group['minDate'] : $config->getEarliestStart( $productid );
        }
        if ( array_key_exists( 'maxFutureDaysDate', $data ) ) {
            $data['maxFutureDaysDate'] = $group ? $group['maxFutureDaysDate'] : $config->getMaxFutureDaysDate( $productid );
        }
        if ( array_key_exists( 'sameDates', $data ) ) {
            $data['sameDates'] = \Sibooking\Model\SameDates::forPicker( (int) $productid, $display );
        }
        if ( isset( WC()->session ) ) {
            if ( array_key_exists( 'sessionFromDate', $data ) ) {
                // "Remember dates between products" off: only dates the shopper chose for this visit
                $usable                  = \Sibooking\Model\RememberDates::usable( 'global' === $display ? 0 : (int) $productid );
                $data['sessionFromDate'] = $usable ? WC()->session->get( 'fromdate' ) : null;
                $data['sessionToDate']   = $usable ? WC()->session->get( 'todate' ) : null;
            }
            if ( array_key_exists( 'sessionGuests', $data ) ) {
                $remembered            = WC()->session->get( \Sibooking\Model\Guests::SESSION_KEY );
                $data['sessionGuests'] = null;
                if ( \Sibooking\Model\RememberDates::partyUsable( $remembered ) ) {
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
            /**
             * This filter is documented at the end of this method.
             *
             * @since 1.0.9
             */
            return apply_filters('sibooking_calendar_data', $this->getPreviewCalendarData(), 0, 'preview', false);
        }

        if ($calendarDisplayType === \Sibooking\Includes\GroupedRentals::DISPLAY) {
            /**
             * This filter is documented at the end of this method.
             *
             * @since 1.0.9
             */
            return apply_filters('sibooking_calendar_data', $this->groupedCalendarData((int) $productid), (int) $productid, $calendarDisplayType, $this->slim);
        }

        $calendarConfig = new CalendarConfig();
        [$productid, $isComposite, $stock] = $this->calendarStock($calendarDisplayType, $productid, $excludeOrderIds, $stockId, $request);

        // the product whose rental settings apply: a variation's parent. The variation's own
        // fields are empty (the field groups are on products only), so a variable product's
        // calendar used to read no rental type, no padding, no lengths, no closed days and no
        // buffers, and priced every day at the variation's empty rates ("$0" on each cell) while
        // the cart and the quote used the parent (AVAIL-01, PRC-26). Stock still goes by the
        // variation's pool ($productid / $stockId below).
        $settingsId = $productid ? \Sibooking\Model\PricingSubject::of($productid) : $productid;

        $calendarType = $this->pickerType($settingsId, $calendarDisplayType);
        $nightly = $productid && $calendarDisplayType !== 'global' ? \Sibooking\Model\Stay::nightly((int) $settingsId) : false;
        // one product's own calendar (not the shop-wide widget, not a stay of nights, not a
        // composite or bundle, whose reservations are its parts'): with a slot grid, or dates only
        $ownCalendar = $productid && $calendarDisplayType !== 'global' && !$nightly && !$isComposite;
        $timed = $ownCalendar && \Sibooking\Model\RentalTypes::usesTime($calendarType);
        $dated = $ownCalendar && !$timed;
        [$sessionFromDate, $sessionToDate, $sessionGuests] = $this->sessionSelection($calendarDisplayType === 'global' ? 0 : (int) $settingsId);
        [$disabledDates, $disabledDatesStart, $disabledDatesEnd] = $this->closedDays($settingsId);
        $data = [
            'qtyinstock' => $isComposite ? $stock['inventoryQuantity'] : ($calendarDisplayType != 'global' ? $this->inventory->getMaxQty((int) $stockId > 0 ? (int) $stockId : $productid) : 0),
            'disabled_dates' => $disabledDates,
            'disabled_dates_start' => $disabledDatesStart,
            'disabled_dates_end' => $disabledDatesEnd,
            'fullybooked_dates' => $stock['fullyBookedDates'],
            'inventoryArray' => $stock['inventoryArray'],
            'inventoryQuantity' => $stock['inventoryQuantity'],
            'calendarType' => $calendarType,
            'productid' => (int) $productid,
            'displayType' => $calendarDisplayType === 'global' ? 'global' : '',
            'ajaxurl' => admin_url( 'admin-ajax.php' ),
            'shopperurl' => self::shopperUrl(),
            'nonce' => wp_create_nonce( 'sibooking-calendar' ),
            'storeopen' => $calendarConfig->getStoreOpenTime(),
            'storeclose' => $calendarConfig->getStoreCloseTime(),
            'maxFutureDaysDate' => $calendarConfig->getMaxFutureDaysDate($settingsId),
            // padding and the new rental's own Turnover Before, counted from now (1.0.13)
            'minDate' => $calendarConfig->getEarliestStart($settingsId),
            'minLength' => $calendarConfig->getMinBookingLength($settingsId),
            'maxLength' => $calendarConfig->getMaxBookingLength($settingsId),
            'inputDateFormat'  => $calendarConfig->getDateInputFormat(),
            'inputDateFormatMoment' => $calendarConfig->getDateInputFormatMoment(),
            'inputTimeFormat' => $calendarConfig->getTimeInputFormat(),
            'sessionFromDate' => $sessionFromDate,
            'sessionToDate' => $sessionToDate,
            'sessionGuests' => $sessionGuests,
            // "Remember dates between products": off, a range finished here is not posted to be
            // remembered (sibookingCalendarUi.js rememberDates(); the widget's always is)
            'rememberDates' => \Sibooking\Model\RememberDates::enabled(),
            'sameDates' => \Sibooking\Model\SameDates::forPicker((int) $productid, $calendarDisplayType),
            // "3 nights" or "3 days" in the booking bar (Includes\Price::lengthUnit())
            'lengthUnit' => $productid ? \Sibooking\Includes\Price::lengthUnit($settingsId) : \Sibooking\Includes\Price::defaultPeriod(),
            'isComposite' => $isComposite,
            // a composite or bundle selection counted in whole combinations (compositeStock()):
            // the calendar then applies the quantity rule to it like to one product's stock
            'compositeUnits' => $isComposite,
            // the chosen parts with too little stock for one combination (the page says the
            // combination cannot be booked)
            'unavailableParts' => $isComposite ? array_values(array_map('intval', $stock['unavailableParts'] ?? [])) : [],
            // a stay of nights (Model\Stay): the check-out day is free and the length is in
            // nights; the picker's rules and the add-on's presentation read this
            'nightly' => $nightly,
            'turnover_dates' => [],
            // the product's own after-buffer (turnaround) in minutes: the latest end the picker
            // offers leaves it before the next booking (sibookingCalendarRules.js maxDate())
            'bufferAfterMinutes' => $productid && $calendarDisplayType !== 'global' ? self::bufferAfterMinutes((int) $settingsId) : 0,
            // a time-of-day calendar with a slot grid (not a stay of nights, not the shop-wide
            // widget): the grid, the pick-up days it greys and the latest return are worked out
            // from the reservations and the new rental's own turnover (turnoverMinutes())
            'timed' => $timed,
            // a date calendar for one product: the start days it greys and the last end day are
            // worked out the same way, on whole days (a date rental holds 00:00 to 23:59)
            'dated' => $dated,
            // a date calendar whose store lets a rental start on the day another is returned
            // (Model\Buffer::startOnReturnDay()): a rental of two or more days holds up to its
            // last day's 00:00, so that day is free to start on and a booked day can be an end
            'returnDayFree' => $dated && \Sibooking\Model\Buffer::startOnReturnDay((int) $settingsId),
            // "Also charge the return day" (Model\Pricing\ConfigFactory::countsReturnDay()): a
            // date-only rental's length counts its return day too ("1st to 3rd: 3 days")
            'chargeReturnDay' => $productid && !$nightly && !\Sibooking\Model\RentalTypes::usesTime(\Sibooking\Model\RentalTypes::of((int) $settingsId)) && \Sibooking\Model\Pricing\ConfigFactory::countsReturnDay((int) $settingsId),
            // date picker selection + styler settings (Model\CalendarStyle); read by
            // sibookingCalendarUi.js, ignored by the previous picker
            'ui' => (new CalendarStyle())->getUiData($calendarDisplayType === 'global' ? 0 : (int) $settingsId),
            // sub-day rate period lengths in minutes (no prices): drives same-day-first auto
            // detection and Quick Duration Chips on Date & Time products
            'durationTiers' => $this->durationTiers($settingsId, $calendarType, $calendarDisplayType, $nightly),
        ];
        // W-26: the days only a turnover buffer fills, titled "Preparation day" rather than
        // "Fully booked" by the picker
        $data['buffer_days'] = $dated ? $this->bufferDays((int) $stockId > 0 ? (int) $stockId : (int) $productid, $excludeOrderIds, $stock['fullyBookedDates'], self::turnoverMinutes((int) $productid, true)) : [];
        $data = array_merge($data, self::turnoverMinutes((int) $productid, $timed || $dated));
        if ($data['nightly']) {
            $data = array_merge($data, $this->stayData((int) $productid, (int) $stockId > 0 ? (int) $stockId : (int) $productid, $excludeOrderIds));
        }
        // 366 one-day prices through PriceCalculation, the most expensive part of the
        // payload and pure configuration: never rebuilt for a refresh
        // ... and none for a product whose price a plugin keeps off the storefront (Price::visible()): no window
        // either, so the picker asks sibooking_day_prices for nothing (which would answer none anyway)
        $pricesHidden = $productid && !\Sibooking\Includes\Price::visible((int) $productid, \Sibooking\Includes\Price::SHOWN_CALENDAR);
        // on the product page (forPage()), the months the picker opens on; the picker loads the rest
        $window = !$this->slim && !$pricesHidden && $this->page && $this->showsDayPrices($productid ? $settingsId : 0, $calendarType, $isComposite, $calendarDisplayType, $data['ui'])
            ? self::dayPricesWindow($data['minDate'], $data['sessionFromDate'])
            : null;
        $data['dayPrices'] = $this->slim || $pricesHidden ? [] : $this->getDayPrices($settingsId, $calendarType, $isComposite, $calendarDisplayType, $data['ui'], $window['from'] ?? null, $window['to'] ?? null);
        $data['dayPricesWindow'] = $window;
        /**
         * The date picker's data for one product (or the global widget), after it is
         * built and before it is printed on the page or returned by the refresh request.
         * An add-on may adjust it: the stock and closed days that apply to a location,
         * say, or the opening hours the time slots are cut to. Nothing in this plugin
         * listens.
         *
         * @since 1.0.9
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
     * The picker on a grouped page whose children are rentals (Includes\GroupedRentals): the
     * same keys as a product's calendar, with no stock of its own (each child has its own,
     * checked by GroupedRentals::check() once the dates are picked) and the limits the
     * children share. `grouped.children` lists the rental children it books.
     *
     * @param int $groupId
     * @return array
     */
    private function groupedCalendarData($groupId) {
        $calendarConfig = new CalendarConfig();
        $settings = \Sibooking\Includes\GroupedRentals::settings($groupId);
        [$sessionFromDate, $sessionToDate, $sessionGuests] = $this->sessionSelection((int) $groupId);
        return [
            'qtyinstock' => 0,
            'disabled_dates' => $this->slim ? [] : $settings['closed']['both'],
            'disabled_dates_start' => $this->slim ? [] : $settings['closed']['start'],
            'disabled_dates_end' => $this->slim ? [] : $settings['closed']['end'],
            'fullybooked_dates' => [],
            'inventoryArray' => [],
            'inventoryQuantity' => 0,
            'calendarType' => $settings['calendarType'],
            'productid' => (int) $groupId,
            'displayType' => \Sibooking\Includes\GroupedRentals::DISPLAY,
            'ajaxurl' => admin_url('admin-ajax.php'),
            'shopperurl' => self::shopperUrl(),
            'nonce' => wp_create_nonce('sibooking-calendar'),
            'storeopen' => $calendarConfig->getStoreOpenTime(),
            'storeclose' => $calendarConfig->getStoreCloseTime(),
            'maxFutureDaysDate' => $settings['maxFutureDaysDate'],
            'minDate' => $settings['minDate'],
            'minLength' => $settings['minLength'],
            'maxLength' => $settings['maxLength'],
            'inputDateFormat' => $calendarConfig->getDateInputFormat(),
            'inputDateFormatMoment' => $calendarConfig->getDateInputFormatMoment(),
            'inputTimeFormat' => $calendarConfig->getTimeInputFormat(),
            'sessionFromDate' => $sessionFromDate,
            'sessionToDate' => $sessionToDate,
            'sessionGuests' => $sessionGuests,
            'rememberDates' => \Sibooking\Model\RememberDates::enabled(),
            'sameDates' => \Sibooking\Model\SameDates::forPicker((int) $groupId, \Sibooking\Includes\GroupedRentals::DISPLAY),
            'lengthUnit' => $settings['lengthUnit'],
            'isComposite' => false,
            'compositeUnits' => false,
            'unavailableParts' => [],
            'nightly' => false,
            'turnover_dates' => [],
            'buffer_days' => [],
            'bufferAfterMinutes' => 0,
            'timed' => false,
            'dated' => false,
            'returnDayFree' => false,
            'chargeReturnDay' => false,
            'turnoverBeforeMinutes' => 0,
            'turnoverAfterMinutes' => 0,
            'ui' => (new CalendarStyle())->getUiData(),
            'durationTiers' => [],
            'dayPrices' => [],
            'grouped' => ['children' => $settings['children']],
        ];
    }

    /**
     * Whose stock the calendar shows and what it is: a composite or bundle selection (its parts),
     * one product or variation (its pool of stock), or nothing for the shop-wide widget.
     *
     * @return array [ the product id the rest of the payload is for (null for the widget),
     *                 is it a composite, [ inventoryArray, fullyBookedDates, inventoryQuantity ] ]
     */
    private function calendarStock($calendarDisplayType, $productid, array $excludeOrderIds, $stockId, array $request) {
        $isComposite = !empty($request['composite']) && is_array($request['composite']);
        if ($isComposite) {
            [$productid, $stock] = $this->compositeStock($request, $excludeOrderIds);
        } elseif ($calendarDisplayType != 'global') {
            if (!empty($request['variationid'])) {
                $productid = absint($request['variationid']);
            } else {
                // an order line's product may have been deleted since (Rentals > Orders, Edit dates):
                // its id then has no stock to read, and the calendar shows no free days
                $product   = wc_get_product($productid);
                $productid = $product ? $product->get_id() : absint($productid);
            }
            $stock = $this->productStock($productid, $stockId, $excludeOrderIds);
        } else {
            $stock = ['inventoryArray' => [], 'fullyBookedDates' => [], 'inventoryQuantity' => 0];
        }
        if ($calendarDisplayType == 'global') {
            $productid = null;
        }
        return [$productid, $isComposite, $stock];
    }

    /**
     * One product's or variation's stock, read from its pool (Model\StockPool, DATA-03): a
     * variation's own, its parent's, or the product's; $stockId names the pool instead when set.
     * Only bookings a date picker can still meet (getUpcomingInventoryArrayForProductId()).
     */
    private function productStock($productid, $stockId, array $excludeOrderIds) {
        $poolId = (int) $stockId > 0 ? (int) $stockId : (int) $productid;
        // No addBufferToInventoryArray() here: getInventoryArrayForProductId() builds the
        // intervals from start_with_buffer_datetime / end_with_buffer_datetime, which the write
        // path already widened by both turnover buffers (Model\Buffer, via Includes\Order).
        // Applying them again double-counted every buffer on the storefront calendar.
        $inventoryArray = $this->inventoryArray->getUpcomingInventoryArrayForProductId($poolId, $excludeOrderIds);
        return [
            'inventoryArray' => $inventoryArray,
            'fullyBookedDates' => $this->inventory->getFullyBookedDays($poolId, $inventoryArray),
            // the same capacity every other path uses (review ARCH-02): stock 0 compared loosely equal
            // to null and became 100000, and the sibooking_max_qty filter was never asked
            'inventoryQuantity' => (int) $this->inventory->getMaxQty($poolId),
        ];
    }

    /**
     * A composite or bundle selection: every part the customer chose (a quantity of at least 1),
     * read as one product whose units are whole combinations (Model\CompositeStock, 1.0.13):
     * `inventoryQuantity` is the most combinations the parts' stock makes, the intervals and
     * days count combinations out, and `unavailableParts` names the parts with too little
     * stock for one. Until 1.0.13 the parts' intervals were merged, each part was compared
     * with its own stock for a quantity of 1 and the capacity sent was the last part's: the
     * quantity box had no limit and a part with no stock left every day free.
     * The product the rest of the payload is for is the composite or bundle itself: its min / max
     * length, closed days, rental type and day prices (until 1.0.9 this read absint() of the
     * composite[] list, which is 1 for any array, so they came from post 1).
     *
     * @return array [ int the composite's id (0 when not given), stock as calendarStock() ]
     */
    private function compositeStock(array $request, array $excludeOrderIds) {
        $compositeId = isset($request['compositeid']) ? absint($request['compositeid']) : 0;
        $parts = [];
        foreach ($request['composite'] as $composite) {
            // the chosen variation of a variable component or bundled item has its own stock
            $partId = !empty($composite['variation_id']) ? (int) $composite['variation_id'] : (int) $composite['product_id'];
            if (empty($partId)) continue;
            $quantity = $composite['quantity']; // units of this part in one combination
            if (!is_numeric($quantity) || $quantity < 1) {
                continue; // a part not chosen (an optional component left empty)
            }
            $parts[] = [
                'id' => $partId,
                'per' => (int) $quantity,
                'stock' => (int) $this->inventory->getMaxQty($partId),
                'intervals' => $this->inventoryArray->getUpcomingInventoryArrayForProductId($partId, $excludeOrderIds),
            ];
        }
        if (!$parts) {
            // nothing chosen: no combination to check (the page says to choose first)
            return [$compositeId, ['inventoryArray' => [], 'fullyBookedDates' => [], 'inventoryQuantity' => Inventory::UNLIMITED, 'unavailableParts' => []]];
        }
        // the selection as one product (Model\CompositeStock): its capacity is the most
        // combinations the parts' stock makes, and a day is booked for a quantity of N when
        // fewer than N combinations are left on it -- the same rule as one product's calendar
        $combined = \Sibooking\Model\CompositeStock::combine($parts);
        return [$compositeId, [
            'inventoryArray' => $combined['intervals'],
            'fullyBookedDates' => $combined['intervals'] ? $this->inventory->getFullyBookedDays($compositeId, $combined['intervals']) : [],
            'inventoryQuantity' => $combined['capacity'],
            'unavailableParts' => $combined['short'],
        ]];
    }

    /**
     * The rental type the picker runs: the product's. The shortcode / category widget picks
     * dates for the whole catalogue: with a null product id get_field() falls back to the
     * current post, which on a category page is whatever product the loop left there. The
     * widget is always an open start / end picker, with or without the time of day.
     */
    private function pickerType($settingsId, $calendarDisplayType) {
        $calendarType = \Sibooking\Model\RentalTypes::of($settingsId);
        if ($calendarDisplayType == 'global') {
            return \Sibooking\Model\RentalTypes::usesTime($calendarType) ? \Sibooking\Model\RentalTypes::DATETIME : \Sibooking\Model\RentalTypes::DATE;
        }
        return $calendarType;
    }

    /**
     * What the visitor's session remembers: [ from date, to date, the party or null ]. The party
     * says whether a search remembered it (the add-on) or the last add to cart did (DatesCart).
     * With "Remember dates between products" off, only what the shopper chose for this visit
     * (Model\RememberDates): no dates [ null, null ], no party null.
     *
     * @param int $productId the picker's product; 0 for the shop-wide widget
     */
    private function sessionSelection($productId = 0) {
        if (!isset(WC()->session)) {
            return ['', '', null];
        }
        $usable = \Sibooking\Model\RememberDates::usable((int) $productId);
        $from = $usable ? WC()->session->get('fromdate') : null;
        $to = $usable ? WC()->session->get('todate') : null;
        $guests = null;
        $remembered = WC()->session->get(\Sibooking\Model\Guests::SESSION_KEY);
        if (\Sibooking\Model\RememberDates::partyUsable($remembered)) {
            $guests = \Sibooking\Model\Guests::normalize($remembered);
            $guests['searched'] = \Sibooking\Model\Guests::SOURCE_CART !== ($remembered[\Sibooking\Model\Guests::SOURCE_KEY] ?? '');
        }
        return [$from, $to, $guests];
    }

    /**
     * The closed-day lists: [ both ends, start only, end only ]. They are configuration, not
     * availability: a weekly repeat expands to ~150 ranges, and a refresh has no use for them.
     */
    private function closedDays($settingsId) {
        if ($this->slim) {
            return [[], [], []];
        }
        $disabledDates = new DisabledDates();
        return [
            $disabledDates->get_disabled_dates_by_product($settingsId, true, 'both'),
            $disabledDates->get_disabled_dates_by_product($settingsId, true, 'start'),
            $disabledDates->get_disabled_dates_by_product($settingsId, true, 'end'),
        ];
    }

    /**
     * The fully booked days that only a turnover buffer fills (W-26): the unit is being got
     * ready before a rental or turned round after one, and the rentals themselves leave units
     * free that day. Each with the units the rentals alone have out, so the picker can tell
     * for the quantity asked (sibookingCalendarRules.js bufferDay()) and title it "Preparation
     * day" rather than "Fully booked". The buffers still block the day: only the words change.
     *
     * "The rentals alone" are the stored rows with the product's turnover taken off again
     * (start + before, end - after). Not the rentals' own start_datetime / end_datetime: a
     * date-only rental stores its return day at 00:00 there, while it holds that day to 23:59
     * (Model\Buffer), so every return day of a sold-out unit read as a preparation day, with
     * no turnover at all (filming triage W25). No turnover, no preparation days. Rows written
     * under a turnover since changed are read with today's (the words only).
     *
     * @param int     $poolId
     * @param int[]   $excludeOrderIds
     * @param array[] $fullyBooked [ { date, quantity } ] with the buffers (Inventory::getFullyBookedDays())
     * @param array   $turnover    turnoverMinutes(): turnoverBeforeMinutes, turnoverAfterMinutes
     * @return array[] [ { date, quantity } ] those of the days with fewer units out without the buffers
     */
    private function bufferDays($poolId, array $excludeOrderIds, array $fullyBooked, array $turnover = []) {
        $before = (int) ($turnover['turnoverBeforeMinutes'] ?? 0);
        $after  = (int) ($turnover['turnoverAfterMinutes'] ?? 0);
        if (!$fullyBooked || $poolId <= 0 || ($before <= 0 && $after <= 0)) {
            return [];
        }
        $first = min(array_column($fullyBooked, 'date'));
        $rows  = (new \Sibooking\Model\Bookings())->getReservationsForProduct($poolId, $first . ' 00:00:00', '9999-12-31 23:59:59', $excludeOrderIds);
        foreach ($rows as $i => $row) {
            // a rental's row ('o'); a closure or an add-on's row is left as it is
            if ('o' !== ($row['t'] ?? 'o') || empty($row['s']) || empty($row['e'])) {
                continue;
            }
            try {
                $s = \Sibooking\Model\Turnover::walk(new \Sibooking\Vendor\Carbon\Carbon((string) $row['s']), $before, 1);
                $e = \Sibooking\Model\Turnover::walk(new \Sibooking\Vendor\Carbon\Carbon((string) $row['e']), $after, -1);
            } catch (\Throwable $ex) {
                continue;
            }
            if ($e <= $s) {
                unset($rows[$i]);
                continue;
            }
            $rows[$i]['s'] = $s->format('Y-m-d H:i:s');
            $rows[$i]['e'] = $e->format('Y-m-d H:i:s');
        }
        $raw = [];
        foreach ($this->inventory->getFullyBookedDays($poolId, $this->inventoryArray->buildInventoryArrayFromReservations(array_values($rows))) as $day) {
            $raw[$day['date']] = (int) $day['quantity'];
        }
        $out = [];
        foreach ($fullyBooked as $day) {
            $q = $raw[$day['date']] ?? 0;
            if ($q < (int) $day['quantity']) {
                $out[] = ['date' => $day['date'], 'quantity' => $q];
            }
        }
        return $out;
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
    public function getDayPrices($productid, $calendarType, $isComposite, $calendarDisplayType, array $ui, $from = null, $to = null) {
        if (!$this->showsDayPrices($productid, $calendarType, $isComposite, $calendarDisplayType, $ui)) {
            return [];
        }
        // a year of prices in a row: each product's pricing setup is read once (speed audit 2026-11-12)
        return \Sibooking\Model\Pricing\Unified::batch(function () use ($productid, $calendarType, $ui, $from, $to) {
            return $this->dayPricesFor($productid, $calendarType, $ui, $from, $to);
        });
    }

    /** Whether a calendar shows day prices at all (getDayPrices()). */
    private function showsDayPrices($productid, $calendarType, $isComposite, $calendarDisplayType, array $ui) {
        return !empty($ui['showPrices']) && !$isComposite && $calendarDisplayType !== 'global' && $productid
            && !\Sibooking\Model\RentalTypes::usesTime($calendarType);
    }

    /**
     * getDayPrices() for a product that shows them, inside a pricing batch (Model\Pricing\Unified::batch()).
     * With $from and $to (Y-m-d), only those days of the year: each the same as in the whole year's
     * build, so a page's window and the days loaded later add up to it (forPage()).
     */
    private function dayPricesFor($productid, $calendarType, array $ui, $from = null, $to = null) {
        $window = null !== $from && null !== $to;
        // a variation is priced by its product's rates, as the cart prices it (PRC-26)
        $productid = \Sibooking\Model\PricingSubject::of($productid);
        [$first, $last] = self::dayPricesYear();
        if ($window) {
            $to = min((string) $to, $last);
        }
        /**
         * The day prices of a product that is not priced by the day, answered by the plugin that
         * knows how it is priced: an amount per day ('Y-m-d' => number, before formatting), or null
         * to let the calendar price each day as a one-day rental at the product's rates. Days left out
         * show no price. The Regular add-on answers for its departures: what one place on a departure
         * that day costs, never the whole day at the departure's rate. An empty array shows no day
         * prices at all (a plugin that hides this product's prices from the visitor, at a later
         * priority): the product page and the months the picker loads later (sibooking_day_prices)
         * both go through here.
         *
         * @since 1.0.22
         *
         * @param array|null $prices       null unless another plugin answered
         * @param int        $productId    the product whose rates price it (the parent of a variation)
         * @param string     $calendarType the rental type (date, fixeddate, ...)
         * @param array      $ui           the calendar's display options (showPrices, ...)
         * @param string     $from         since 1.0.26: the first day asked (Y-m-d, today for the whole year); days before it are dropped
         * @param string     $to           since 1.0.26: the last day asked (Y-m-d, today + 365 for the whole year); days after it are dropped
         */
        $own = apply_filters('sibooking_calendar_day_prices', null, (int) $productid, (string) $calendarType, $ui, $window ? (string) $from : $first, $window ? (string) $to : $last);
        if (is_array($own)) {
            $out = [];
            foreach ($own as $d => $price) {
                if ($window && ((string) $d < $from || (string) $d > $to)) {
                    continue;
                }
                if (is_numeric($price) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d)) {
                    $out[(string) $d] = html_entity_decode(wp_strip_all_tags(wc_price((float) $price, ['decimals' => 0])), ENT_QUOTES, 'UTF-8');
                }
            }
            return $out;
        }
        $calc = new \Sibooking\Model\PriceCalculation();
        $out = [];
        // the store's today (Model\Clock), so the first price is for a day a customer can still pick
        $day = new \DateTime($window ? max((string) $from, $first) : $first);
        for ($i = 0; $i < 366; $i++) {
            $d = $day->format('Y-m-d');
            if ($window && $d > $to) {
                break;
            }
            // a price that cannot be worked out used to fail the whole calendar request (PRC-02): the
            // failure is logged once and the calendar shows no day prices instead
            $failed = false;
            $price = \Sibooking\Model\PricingGuard::run(static function () use ($calc, $productid, $d) {
                return $calc->calculatePrice($productid, $d . ' 00:00:00', $d . ' 23:59:00', ['source' => 'day_prices']);
            }, ['product_id' => (int) $productid, 'start' => $d . ' 00:00:00', 'end' => $d . ' 23:59:00', 'path' => 'day_prices'], static function () use (&$failed) {
                $failed = true;
                return null;
            });
            if ($failed) {
                return [];
            }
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
            'compositeUnits' => false,
            'unavailableParts' => [],
            'ui' => (new CalendarStyle())->getUiData(),
            'durationTiers' => [60, 120, 240],
            'dayPrices' => $this->previewDayPrices($m),
        ];
    }

    /**
     * Sub-day rate period lengths in minutes (lengths only, never static prices) for a
     * Date & Time product. Empty for date-only, stay, global widget or day-only products
     * (so `auto` same-day flow leaves day-rate rentals on the classic 4-step flow).
     *
     * @param int|null    $settingsId
     * @param string      $calendarType
     * @param string|null $calendarDisplayType
     * @param bool        $nightly
     * @return int[]
     */
    private function durationTiers($settingsId, $calendarType, $calendarDisplayType, $nightly) {
        if ($this->slim || !$settingsId || $calendarDisplayType === 'global' || $nightly || !\Sibooking\Model\RentalTypes::usesTime($calendarType)) {
            return [];
        }
        $config = \Sibooking\Model\Pricing\ConfigFactory::forProduct((int) $settingsId);
        $tiers = [];
        foreach ((array) ($config['rates'] ?? []) as $rate) {
            if (!is_array($rate) || empty($rate['period'])) {
                continue;
            }
            $period = \Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Time\Period::parse($rate['period']);
            if ($period) {
                $mins = $period->minutes();
                if ($mins > 0 && $mins < 1440) {
                    $tiers[] = $mins;
                }
            }
        }
        $tiers = array_values(array_unique($tiers));
        sort($tiers);
        return $tiers;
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
