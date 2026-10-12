<?php

namespace Sibooking\Model;


use Sibooking\Vendor\Carbon\Carbon;

class Buffer {

    /**
     * The old store yes/no "Allow rentals to start on the same day as they are returned"
     * (K5, 1.0.13 to 1.0.14). Since 1.0.15 it is the middle "Booked by" choice, "Days: can go
     * out again on the return day" (Model\Stay::DAYS_FREE): a store that had it on was switched
     * over once (Model\Stay::switchOver()); the option is kept and no longer read. Also the
     * name of the filter startOnReturnDay() runs.
     */
    const START_ON_RETURN_DAY = 'sibooking_start_on_return_day';

    public $bufferBeforeGroupSettings;

    public $bufferBeforeGroupProduct;

    public $bufferBefore;

    public $bufferBeforeType;

    public $bufferAfterGroupSettings;

    public $bufferAfterGroupProduct;

    public $bufferAfter;

    public $bufferAfterType;


    public function __construct(){
        // ACF field keys

        $this->bufferBeforeGroupSettings = 'field_61d2c0ff81919';
        $this->bufferBeforeGroupProduct = 'field_61d2a8c130167';
        $this->bufferBefore = 'field_61d2a8c230168';
        $this->bufferBeforeType = 'field_61d2a8c230169';

        $this->bufferAfterGroupSettings = 'field_61d2c0fe81916';
        $this->bufferAfterGroupProduct = 'field_61f3dc13d2c9e';
        $this->bufferAfter = 'field_61f3dc13d2c9f';
        $this->bufferAfterType = 'field_61f3dc13d2ca0';
    }

    public function init( ) {

    }

    /**
     * May a rental of this product start on the day another one is returned?
     *
     * The return day of a date-only rental is held by that rental (it runs to 23:59 of
     * its last day) unless the product is "Booked by" "Days: can go out again on the return
     * day" (Model\Stay::DAYS_FREE, its own choice or the store's). A stay of nights frees the
     * check-out day anyway (Model\Stay), and a rental with a time of day is held to the
     * minute, so the answer only changes date-only rentals sold by the day.
     *
     * @param int|null $productId the product whose rental is asked about (a variation's parent);
     *                            null: the store's "Date-only rentals are booked by"
     * @return bool
     */
    public static function startOnReturnDay( $productId = null ) {
        $rule = $productId ? Stay::rule( (int) $productId ) : Stay::storeRule();
        /**
         * Whether a date-only rental's return day is free for another rental to start on: the
         * "Booked by" choice "Days: can go out again on the return day". The value passed in
         * is true when the product's "Booked by" (its own, else the store's "Date-only rentals
         * are booked by") is that choice. Return true to give a product that rule, false to
         * hold its return day. Until 1.0.15 the value was the store yes/no "Allow rentals to
         * start on the same day as they are returned", which is now that choice. Stays of nights
         * and rentals with a time of day do not ask.
         *
         * @since 1.0.13
         *
         * @param bool     $free
         * @param int|null $productId
         */
        return (bool) apply_filters( 'sibooking_start_on_return_day', Stay::DAYS_FREE === $rule, $productId ? (int) $productId : null );
    }

    public function getBufferBefore($productid){
        // a product whose switch was never saved follows the store (W-03, Config::useDefault())
        if(\Sibooking\Model\Config::useDefault('sibooking_use_default_buffer_before_booking',$productid)){
            $startDateBuffer = \Sibooking\Model\Config::option( $this->bufferBeforeGroupSettings )['sibooking_buffer_before_booking'];
            $startDateBufferType = \Sibooking\Model\Config::option( $this->bufferBeforeGroupSettings )['sibooking_buffer_before_booking_type'];
        } else {
            $startDateBuffer = \Sibooking\Model\Config::field($this->bufferBeforeGroupProduct, $productid)['sibooking_buffer_before_booking'];
            $startDateBufferType = \Sibooking\Model\Config::field($this->bufferBeforeGroupProduct, $productid)['sibooking_buffer_before_booking_type'];
        }
        /**
         * The buffer before a rental of this product starts (setup time). An add-on
         * that runs several locations answers with a location's own turnover time;
         * without one the product's (or the store's) buffer is returned unchanged.
         *
         * @since 1.0.9
         *
         * @param array    $buffer    [ 'quantity' => int|string, 'type' => string ]
         * @param int|null $productid
         */
        return apply_filters( 'sibooking_buffer_before', ['quantity'=>$startDateBuffer,'type'=>$startDateBufferType], $productid );
    }

    /**
     * @param array $context passed to Model\Stay::nightly() ('parent': a kit's parent product, whose rule its children follow)
     */
    public function calculateBufferBeforeStartDate($productid,$startDateTime, array $context = []) {

        $bufferBefore = $this->getBufferBefore($productid);
        $startDateBuffer = $bufferBefore['quantity'];
        $startDateBufferType = $bufferBefore['type'];

        $startDateTime = new Carbon($startDateTime);

        // a stay of nights starts at 00:00 and its blocked time before is whole days
        // (hours round up): a date calendar cannot sell part of a day (Model\Stay)
        if (Stay::nightly($productid, $context)) {
            $startDateTime->setTime(0, 0);
            $days = Stay::wholeDays($startDateBuffer, $startDateBufferType);
            return ($days ? $startDateTime->subDays($days) : $startDateTime)->format('Y-m-d H:i:s');
        }

        if(empty($startDateBuffer) == true){
            return $startDateTime->format('Y-m-d H:i:s');
        }

        // exact minutes (Model\Turnover): 1.5 hours is 90 minutes, not the 1 hour
        // Carbon's subHours() kept until 1.0.10
        $startDateTimeWithBuffer = Turnover::walk($startDateTime, Turnover::minutes($startDateBuffer, $startDateBufferType), -1);

        return $startDateTimeWithBuffer->format('Y-m-d H:i:s');

    }

    public function getBufferAfter($productid){
        if(\Sibooking\Model\Config::useDefault('sibooking_use_default_buffer_after_booking',$productid)){
            $endDateBuffer = \Sibooking\Model\Config::option( $this->bufferAfterGroupSettings )['sibooking_buffer_after_booking'];
            $endDateBufferType = \Sibooking\Model\Config::option( $this->bufferAfterGroupSettings )['sibooking_buffer_after_booking_type'];
        } else {
            $endDateBuffer = \Sibooking\Model\Config::field($this->bufferAfterGroupProduct, $productid)['sibooking_buffer_after_booking'];
            $endDateBufferType = \Sibooking\Model\Config::field($this->bufferAfterGroupProduct, $productid)['sibooking_buffer_after_booking_type'];
        }
        /**
         * The buffer after a rental of this product ends (cleaning, strike time).
         * Inert without a listener, like `sibooking_buffer_before`.
         *
         * @since 1.0.9
         *
         * @param array    $buffer    [ 'quantity' => int|string, 'type' => string ]
         * @param int|null $productid
         */
        return apply_filters( 'sibooking_buffer_after', ['quantity'=>$endDateBuffer,'type'=>$endDateBufferType], $productid );
    }

    /**
     * @param array $context passed to Model\Stay::nightly(); also 'start' (the rental's
     *                       start): with startOnReturnDay() on, a date-only rental that ends
     *                       on a later day than it starts is held to its end day's 00:00.
     *                       Without 'start' the end day is held (the safe answer).
     *                       'returnDayFree' (the rule an order line was sold under,
     *                       Includes\Order::lineReturnDayFree()) wins over the product's
     *                       current "Booked by"; 'parent' (a kit's parent) rules its children.
     */
    public function calculateBufferAfterEndDate($productid,$endDateTime, array $context = []) {

        $bufferAfter = $this->getBufferAfter($productid);
        $endDateBuffer = $bufferAfter['quantity'];
        $endDateBufferType = $bufferAfter['type'];

        $endDateTime = new Carbon($endDateTime);

        // a stay of nights: the check-out day is free for the next guest -- the buffered end
        // is check-out 00:00, not 23:59, plus the cleaning time in whole days (Model\Stay)
        if (Stay::nightly($productid, $context)) {
            $endDateTime->setTime(0, 0);
            $days = Stay::wholeDays($endDateBuffer, $endDateBufferType);
            return ($days ? $endDateTime->addDays($days) : $endDateTime)->format('Y-m-d H:i:s');
        }

        $useTime = RentalTypes::usesTime(RentalTypes::of($productid));

        // make end date with buffer time of day 23:59 if no time of day is used
        // so that the full day is booked -- unless the store lets a rental start on the
        // day another is returned: then a rental of two or more days holds up to its
        // return day's 00:00 (a same-day rental still holds its day)
        if($useTime === false){
            if (self::returnDayIsFree($productid, $endDateTime, $context)) {
                $endDateTime->setTime(0, 0);
            } else {
                $endDateTime->setTime(23,59);
            }
        }

        if(empty($endDateBuffer) == true){
            return $endDateTime->format('Y-m-d H:i:s');
        }

        // exact minutes (Model\Turnover), as the turnover before
        $endDateTimeWithBuffer = Turnover::walk($endDateTime, Turnover::minutes($endDateBuffer, $endDateBufferType), 1);

        return $endDateTimeWithBuffer->format('Y-m-d H:i:s');

    }

    /**
     * Is a date-only rental's return day left free for the next rental? Only when it is
     * "Booked by" "Days: can go out again on the return day" (startOnReturnDay(), or the rule
     * the line was sold under) and the start is known and on an earlier day.
     */
    private static function returnDayIsFree($productid, Carbon $end, array $context) {
        if (empty($context['start'])) {
            return false;
        }
        try {
            $startDay = (new Carbon((string) $context['start']))->format('Y-m-d');
        } catch (\Throwable $e) {
            return false;
        }
        if ($end->format('Y-m-d') <= $startDay) {
            return false;
        }
        if (isset($context['returnDayFree']) && null !== $context['returnDayFree']) {
            // the rule an order line was sold under (Includes\Order::lineReturnDayFree()) wins
            return (bool) $context['returnDayFree'];
        }
        // a kit's children follow the parent's rule, as for a stay of nights
        $ruleId = !empty($context['parent']) ? (int) $context['parent'] : (int) $productid;
        $settingsId = $ruleId ? PricingSubject::of($ruleId) : null;
        return self::startOnReturnDay($settingsId);
    }


}
