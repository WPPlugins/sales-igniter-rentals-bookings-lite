<?php

namespace Sibooking\Model;


use Sibooking\Vendor\Carbon\Carbon;

class Buffer {

    /**
     * The store setting "Allow rentals to start on the same day as they are returned"
     * (true/false, default off; K5): a date-only rental sold by the day then holds its
     * days up to its return day's 00:00, so another rental may start on the return day.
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
     * its last day) unless the store turns this on. A stay of nights frees the check-out
     * day anyway (Model\Stay), and a rental with a time of day is held to the minute, so
     * the answer only changes date-only rentals sold by the day.
     *
     * @param int|null $productId the product whose rental is asked about (a variation's parent)
     * @return bool
     */
    public static function startOnReturnDay( $productId = null ) {
        /**
         * Whether a date-only rental's return day is free for another rental to start on.
         * The value passed in is the store setting "Allow rentals to start on the same day
         * as they are returned" (default off). Stays of nights and rentals with a time of
         * day do not ask.
         *
         * @since 1.0.13
         *
         * @param bool     $free
         * @param int|null $productId
         */
        return (bool) apply_filters( 'sibooking_start_on_return_day', (bool) Config::option( self::START_ON_RETURN_DAY ), $productId ? (int) $productId : null );
    }

    public function getBufferBefore($productid){
        $useDefault = \Sibooking\Model\Config::field('sibooking_use_default_buffer_before_booking',$productid);
        if($useDefault == '1'){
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
        $useDefault = \Sibooking\Model\Config::field('sibooking_use_default_buffer_after_booking',$productid);
        if($useDefault == '1'){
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
     * Is a date-only rental's return day left free for the next rental? Only with the
     * store setting on (startOnReturnDay()) and the start known and on an earlier day.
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
        $settingsId = $productid ? PricingSubject::of((int) $productid) : null;
        return self::startOnReturnDay($settingsId);
    }


}
