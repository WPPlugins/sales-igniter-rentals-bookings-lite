<?php

namespace Sibooking\Includes;

use Sibooking\Vendor\Carbon\Carbon;
use \Sibooking\Ajax\Calendar;
use Sibooking\Model\Inventory;

class Validation
{

    public $datesCart;

    public $ajaxCalendarData;

    public $inventory;


    public function init()
    {
        // 6 arguments: the Store API's add-item passes its cart item data last (an add-on's own
        // choice for the line, which the product form posts instead)
        add_filter('woocommerce_add_to_cart_validation', [$this, 'date_validation'], 10, 6);
    }

    public function __construct(){
        $this->datesCart = new DatesCart();
        $this->ajaxCalendarData = new Calendar();
        $this->inventory = new Inventory();
    }

    /**
     * @param bool       $passed
     * @param int        $productid
     * @param int        $quantity
     * @param int        $variationId
     * @param array      $variation    the variation's attributes (unused)
     * @param array|null $cartItemData the Store API's cart item data; null from the product form
     */
    public function date_validation($passed, $productid, $quantity, $variationId = 0, $variation = [], $cartItemData = null)
    {
        $product = wc_get_product($productid);
        $isbooking = sibooking_is_booking($product);
        if ($isbooking == true) {
            if ($this->datesCart->isBookingPurchase()) {
                // a plain purchase of a bookable product carries no dates to validate, but it needs
                // Allow Purchase and a price above 0 (the variation's own, when one is chosen):
                // WooCommerce would put it in the cart at 0
                if (!RentBuy::sellable($variationId ? wc_get_product($variationId) : $product)) {
                    wc_add_notice(__('This product isn\'t for sale yet.', 'sales-igniter-rentals-bookings-lite'), 'error');
                    return false;
                }
                return $passed;
            }
            $dates = $this->datesCart->getDatesPostorGlobal((int) $productid);

            if (count($dates) == 0 && DatesCart::refused()) {
                // dates were sent, but by a page whose nonce has expired (or not by our form)
                wc_add_notice(__('This page has been open too long to book from. Reload it and choose your dates again.', 'sales-igniter-rentals-bookings-lite'), 'error');
                $passed = false;
            } elseif (count($dates) == 0) {
                // no dates entered
                wc_add_notice(__('Please enter the booking dates', 'sales-igniter-rentals-bookings-lite'), 'error');
                $passed = false;
            } else {
                /**
                 * Refuse this rental at add to cart for a reason of an add-on's own (how the
                 * rental is handed over: a day the store cannot deliver or post it for, a time
                 * slot that has gone). Return the messages to show; any message refuses it, and
                 * the dates and stock are then not checked.
                 *
                 * @since 1.0.17
                 *
                 * @param string[] $messages    empty: nothing to refuse
                 * @param int      $productid
                 * @param string[] $dates       [ start, end ] as posted
                 * @param int      $quantity
                 * @param int      $variationId 0 for a simple product
                 */
                $refusals = array_filter(array_map('strval', (array) apply_filters('sibooking_validate_handover', [], (int) $productid, $dates, (int) $quantity, (int) $variationId)));
                if ($refusals) {
                    foreach ($refusals as $message) {
                        wc_add_notice($message, 'error');
                    }
                    return false;
                }
                $passed = $this->validate_guests_and_dates($dates, $productid, $quantity, (int) $variationId, is_array($cartItemData) ? $cartItemData : null);
            }

        }
        return $passed;
    }

    /**
     * The dates, and the party when the product counts guests (its Guests tab).
     *
     * A product whose guests each take a place books its SEATS, whatever quantity
     * was posted: WooCommerce's form handler validates with the posted quantity and
     * only then applies woocommerce_add_to_cart_quantity (GuestsCart forces the seats
     * there), so the seats are what is checked here -- a crafted request cannot
     * book five people for the price of one.
     */
    public function validate_guests_and_dates($dates, $productid, $quantity, $variationId = 0, $cartItemData = null) {
        $config = \Sibooking\Model\Guests::config($productid);
        if (\Sibooking\Model\Guests::MODE_OFF === $config['mode']) {
            return $this->validate_dates($dates, $productid, $quantity, null, $variationId, $cartItemData);
        }
        $guests = \Sibooking\Model\Guests::resolve($config, $this->datesCart->postedGuests(), $quantity);
        $units  = \Sibooking\Model\Guests::MODE_PERSON === $config['mode'] ? \Sibooking\Model\Guests::seats($config, $guests) : max(1, (int) $quantity);

        $passed = true;
        $errors = \Sibooking\Model\Guests::errors($config, $guests, $quantity);
        foreach ($errors as $message) {
            wc_add_notice($message, 'error');
            $passed = false;
        }
        if (!$passed) {
            return false;
        }
        // "Sold individually" is one unit an order, and here a unit is a seat: a party
        // of several cannot be booked on it (WooCommerce would book one seat and charge one)
        if (\Sibooking\Model\Guests::MODE_PERSON === $config['mode'] && $units > 1) {
            $product = wc_get_product($productid);
            if ($product && $product->is_sold_individually()) {
                wc_add_notice(__('Only one place can be booked at a time for this rental.', 'sales-igniter-rentals-bookings-lite'), 'error');
                return false;
            }
        }
        $shortMessage = null;
        if (\Sibooking\Model\Guests::MODE_PERSON === $config['mode']) {
            // "Only 6 places are left on these dates." rather than the stock message
            $shortMessage = static function ($available) use ($config, $guests, $quantity) {
                $e = \Sibooking\Model\Guests::errors($config, $guests, $quantity, $available);
                return $e ? end($e) : __('Not enough inventory for the dates selected', 'sales-igniter-rentals-bookings-lite');
            };
        }
        return $this->validate_dates($dates, $productid, $units, $shortMessage, $variationId, $cartItemData);
    }

    /**
     * @param callable|null $shortMessage the notice when too few units are free, given the number free
     * @param int           $variationId  the variation added, whose pool of stock is checked (DATA-03)
     * @param array|null    $cartItemData the Store API's cart item data (`cart_item_data` in the
     *                                    availability context); null from the product form
     */
    public function validate_dates($dates, $productid, $quantity, $shortMessage = null, $variationId = 0, $cartItemData = null){
        $passed = true;
        $product = wc_get_product($productid);
        $isbooking = sibooking_is_booking($product);
        if ($isbooking == true) {
            if($this->datesCart->isBookingPurchase()){
                return $passed;
            }

            // one answer for every entry point (Model\Availability, AVAIL-02): the earliest start,
            // closed days (both ends, start-only, end-only), the stay or rental length (AVAIL-03),
            // and the units free for the buffered window (DATA-01), the line's own pool (DATA-03)
            $reasons = \Sibooking\Model\Availability::check($productid, $dates[0], $dates[1], $quantity, [
                'source'         => 'cart',
                'stock_id'       => (int) $variationId > 0 ? (int) $variationId : $productid,
                'exclude_orders' => self::ownPendingOrderIds(),
                'stock_message'  => is_callable($shortMessage) ? $shortMessage : null,
                'cart_item_data' => is_array($cartItemData) ? $cartItemData : null,
            ]);
            foreach ($reasons as $message) {
                wc_add_notice($message, 'error');
                $passed = false;
            }
        }
        return $passed;
    }


    /**
     * The window a booking of these dates holds, exactly as Includes\Order writes it:
     * the start less the before-buffer, the end plus the after-buffer (a date-only
     * rental's end at 23:59 of its last day first, or its last day's 00:00 when the store
     * lets a rental start on the day another is returned, Model\Buffer::startOnReturnDay()).
     *
     * @param int         $productid
     * @param string      $start
     * @param string      $end
     * @param mixed|null  $lineForBuffer an order line or cart item for `sibooking_end_datetime_for_buffer`
     * @param array       $context       for Model\Stay::nightly(): 'nightly' (the rule a line was sold
     *                                   under, or the one to write it under), 'parent', 'line'
     * @return string[] [ start with buffer, end with buffer ], Y-m-d H:i:s
     */
    public static function bufferedWindow($productid, $start, $end, $lineForBuffer = null, array $context = []) {
        $buffer = new \Sibooking\Model\Buffer();
        $window = [
            $buffer->calculateBufferBeforeStartDate($productid, $start, $context),
            $buffer->calculateBufferAfterEndDate($productid, $end, $context + ['start' => $start]),
        ];
        /**
         * The window a booking of these dates holds, buffers included, as the stock check
         * counts it. An add-on whose rentals leave before their start or come back after
         * their end (days on the way to the customer and back) widens it here, so the
         * check covers the days the unit is away. Return [ start, end ], Y-m-d H:i:s; a
         * window narrower than the buffered one is not used.
         *
         * @since 1.0.17
         *
         * @param string[]   $window    [ start with buffer, end with buffer ], Y-m-d H:i:s
         * @param int        $productid
         * @param string     $start     the rental's start
         * @param string     $end       the rental's end
         * @param mixed|null $line      the cart item or order line when there is one (null on add to cart)
         * @param array      $context   the stay rule ('nightly', 'returnDayFree', 'parent'); 'source' from the availability check
         */
        $wider = apply_filters('sibooking_handover_window', $window, $productid, $start, $end, $lineForBuffer, $context);
        if (is_array($wider) && count($wider) >= 2) {
            $wider = array_values($wider);
            $from  = (string) $wider[0];
            $to    = (string) $wider[1];
            // a window can only grow: a listener cannot let a booking hold less than its own days and buffers
            if (strtotime($from) !== false && strtotime($to) !== false) {
                $window = [
                    strtotime($from) < strtotime($window[0]) ? $from : $window[0],
                    strtotime($to) > strtotime($window[1]) ? $to : $window[1],
                ];
            }
        }
        return $window;
    }

    /**
     * The customer's own order still waiting for payment: its booking rows are already
     * written, and they must not count against the same customer's retry (review §6,
     * and the owner's answer to §7 Q2: pending orders hold their units indefinitely, so a
     * retried payment days later would otherwise be refused by its own reservation).
     *
     * Classic checkout keeps it in the session as `order_awaiting_payment`, block
     * checkout as `store_api_draft_order`; the order-pay page names it in the URL, and
     * only for the order's own customer (or a shop manager).
     *
     * @return int[]
     */
    public static function ownPendingOrderIds() {
        $ids = [];
        if (function_exists('WC') && WC() && WC()->session) {
            $ids[] = (int) WC()->session->get('order_awaiting_payment');
            $ids[] = (int) WC()->session->get('store_api_draft_order');
        }
        if (function_exists('is_checkout_pay_page') && is_checkout_pay_page()) {
            $payId = absint(get_query_var('order-pay'));
            $order = $payId ? wc_get_order($payId) : null;
            if ($order && ((int) $order->get_customer_id() === get_current_user_id() || current_user_can('manage_woocommerce'))) {
                $ids[] = $payId;
            }
        }
        $ids = array_values(array_unique(array_filter($ids)));
        // only orders that are still waiting: a paid order's units are its own for good
        return array_values(array_filter($ids, static function ($id) {
            $order = wc_get_order($id);
            /**
             * The statuses of the shopper's own unpaid orders whose units are not counted against their cart (a
             * retry after a failed payment does not compete with itself).
             *
             * @since 1.0.9
             *
             * @param string[] $statuses default pending, failed, checkout-draft
             */
            return $order && $order->has_status(apply_filters('sibooking_own_pending_order_statuses', ['pending', 'failed', 'checkout-draft']));
        }));
    }

    /**
     * Check that start and end date are not on a disabled date
     *
     * A closed period given as dates only (DisabledDates::removeTimeIfFullDay() turns a whole
     * day's 00:00-23:59 into '2026-12-25') runs to the end of its last day. Until 1.0.26 its end
     * was read as 00:00 of that day, so a timed booking of 10:00-11:00 on a closed day was let
     * through (only a start or end at exactly midnight was caught).
     *
     * @param $dates
     * @param $productid
     * @param $disabledDates
     * @return bool
     */
    public function validate_disabled_dates($dates, $productid, $disabledDates){
        $overlapsDisabledDate = false;
        foreach($disabledDates as $disabledDate){
            $startDate = new Carbon($dates[0]);
            $endDate = new Carbon($dates[1]);
            $disabledDateStart = new Carbon($disabledDate['from']);
            $disabledDateEnd = new Carbon($disabledDate['to']);
            if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', trim( (string) $disabledDate['to'] ) ) ) {
                $disabledDateEnd->endOfDay();
            }
            if(
                $startDate->between($disabledDateStart,$disabledDateEnd) ||
                    $endDate->between($disabledDateStart, $disabledDateEnd)
            ){
                $overlapsDisabledDate = true;
            }
        }
        return $overlapsDisabledDate;
    }


}

