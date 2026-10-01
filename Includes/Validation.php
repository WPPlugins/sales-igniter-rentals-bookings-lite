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
        add_filter('woocommerce_add_to_cart_validation', [$this, 'date_validation'], 10, 4);
    }

    public function __construct(){
        $this->datesCart = new DatesCart();
        $this->ajaxCalendarData = new Calendar();
        $this->inventory = new Inventory();
    }

    public function date_validation($passed, $productid, $quantity, $variationId = 0)
    {
        $product = wc_get_product($productid);
        $isbooking = sibooking_is_booking($product);
        if ($isbooking == true) {
            if ($this->datesCart->isBookingPurchase()) {
                // a plain purchase of a bookable product carries no dates to validate
                return $passed;
            }
            $dates = $this->datesCart->getDatesPostorGlobal();

            if (count($dates) == 0 && DatesCart::refused()) {
                // dates were sent, but by a page whose nonce has expired (or not by our form)
                wc_add_notice(__('This page has been open too long to book from. Reload it and choose your dates again.', 'sales-igniter-rentals-bookings-lite'), 'error');
                $passed = false;
            } elseif (count($dates) == 0) {
                // no dates entered
                wc_add_notice(__('Please enter the booking dates', 'sales-igniter-rentals-bookings-lite'), 'error');
                $passed = false;
            } else {
                $passed = $this->validate_guests_and_dates($dates, $productid, $quantity, (int) $variationId);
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
    public function validate_guests_and_dates($dates, $productid, $quantity, $variationId = 0) {
        $config = \Sibooking\Model\Guests::config($productid);
        if (\Sibooking\Model\Guests::MODE_OFF === $config['mode']) {
            return $this->validate_dates($dates, $productid, $quantity, null, $variationId);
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
        return $this->validate_dates($dates, $productid, $units, $shortMessage, $variationId);
    }

    /**
     * @param callable|null $shortMessage the notice when too few units are free, given the number free
     * @param int           $variationId  the variation added, whose pool of stock is checked (DATA-03)
     */
    public function validate_dates($dates, $productid, $quantity, $shortMessage = null, $variationId = 0){
        $passed = true;
        $product = wc_get_product($productid);
        $isbooking = sibooking_is_booking($product);
        if ($isbooking == true) {
            if($this->datesCart->isBookingPurchase()){
                return $passed;
            }

            $bookingData = $this->ajaxCalendarData->getCalendarData(null,$productid);

            // not too little buffer or padding
            $startDate = new Carbon($dates[0]);
            $minDate = new Carbon($bookingData['minDate']);
            
            // if start date does not use times, minDate should not either
            if (strpos($dates[0], ' ') === false) {
                $minDate = $minDate->startOfDay();
            }
            
            if($startDate->lessThan($minDate)){
                wc_add_notice(__('The start date is too early', 'sales-igniter-rentals-bookings-lite'), 'error');
                $passed = false;
            }

            // not disabled date: closures that apply to both ends, plus the start-only
            // and end-only closures the calendar greys out (they were only enforced in
            // the browser before, so a crafted request could pick up on a no-pick-up day)
            $disabledMatch = $this->validate_disabled_dates($dates, $productid, $bookingData['disabled_dates']);
            if(!$disabledMatch && !empty($bookingData['disabled_dates_start'])){
                $disabledMatch = $this->validate_disabled_dates([$dates[0], $dates[0]], $productid, $bookingData['disabled_dates_start']);
            }
            if(!$disabledMatch && !empty($bookingData['disabled_dates_end'])){
                $disabledMatch = $this->validate_disabled_dates([$dates[1], $dates[1]], $productid, $bookingData['disabled_dates_end']);
            }
            if($disabledMatch == true){
                wc_add_notice(__('The start or end date is disabled', 'sales-igniter-rentals-bookings-lite'), 'error');
                $passed = false;
            }

            // a stay of nights (Model\Stay): at least one night, and the minimum / maximum
            // length counted in nights (a same-day pick is never a stay)
            if (\Sibooking\Model\Stay::nightly($productid)) {
                $nights = \Sibooking\Model\Stay::nights($dates[0], $dates[1]);
                if ($nights < 1) {
                    wc_add_notice(__('Choose at least one night: the check-out day must be after the check-in day.', 'sales-igniter-rentals-bookings-lite'), 'error');
                    return false;
                }
                $min = is_array($bookingData['minLength'] ?? null) ? \Sibooking\Model\Stay::wholeDays($bookingData['minLength']['quantity'] ?? 0, $bookingData['minLength']['type'] ?? 'days') : 0;
                $max = is_array($bookingData['maxLength'] ?? null) ? \Sibooking\Model\Stay::wholeDays($bookingData['maxLength']['quantity'] ?? 0, $bookingData['maxLength']['type'] ?? 'days') : 0;
                if ($min > 1 && $nights < $min) {
                    /* translators: %d: nights */
                    wc_add_notice(sprintf(_n('The minimum stay is %d night.', 'The minimum stay is %d nights.', $min, 'sales-igniter-rentals-bookings-lite'), $min), 'error');
                    $passed = false;
                }
                if ($max > 0 && $nights > $max) {
                    /* translators: %d: nights */
                    wc_add_notice(sprintf(_n('The maximum stay is %d night.', 'The maximum stay is %d nights.', $max, 'sales-igniter-rentals-bookings-lite'), $max), 'error');
                    $passed = false;
                }
            }

            // enough inventory for the BUFFERED window (review finding DATA-01): the row this
            // booking will write holds the unit from start-minus-before-buffer to
            // end-plus-after-buffer (a date-only rental to 23:59 of its last day), and
            // the admin editor, REST and extensions already check that window. Checking
            // the raw dates let the storefront sell into a turnover the shop configured.
            [$startWithBuffer, $endWithBuffer] = self::bufferedWindow($productid, $dates[0], $dates[1]);
            // the pool the line draws on: a variation with its own stock, else the product's (DATA-03)
            $stockId = (int) $variationId > 0 ? (int) $variationId : $productid;
            $availableInventory = $this->inventory->getAvailableQuantity($stockId, $startWithBuffer, $endWithBuffer, self::ownPendingOrderIds());
            if($availableInventory < $quantity){
                wc_add_notice(is_callable($shortMessage) ? call_user_func($shortMessage, $availableInventory) : __('Not enough inventory for the dates selected', 'sales-igniter-rentals-bookings-lite'), 'error');
                $passed = false;
            }

        }
        return $passed;
    }


    /**
     * The window a booking of these dates holds, exactly as Includes\Order writes it:
     * the start less the before-buffer, the end plus the after-buffer (a date-only
     * rental's end at 23:59 of its last day first).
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
        return [
            $buffer->calculateBufferBeforeStartDate($productid, $start, $context),
            $buffer->calculateBufferAfterEndDate($productid, $end, $context),
        ];
    }

    /**
     * The customer's own order still waiting for payment: its booking rows are already
     * written, and they must not count against the same customer's retry (review §6,
     * and Kevin's answer to §7 Q2: pending orders hold their units indefinitely, so a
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
            return $order && $order->has_status(apply_filters('sibooking_own_pending_order_statuses', ['pending', 'failed', 'checkout-draft']));
        }));
    }

    /**
     * Check that start and end date are not on a disabled date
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

