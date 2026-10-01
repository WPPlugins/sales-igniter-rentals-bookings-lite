<?php

namespace Sibooking\Model;


use Sibooking\Vendor\Carbon\Carbon;
use Sibooking\Model\Utility;

class Buffer {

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

        $startDateTimeWithBuffer = Utility::subCarbonInterval($startDateTime, $startDateBuffer, $startDateBufferType);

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
         * @param array    $buffer    [ 'quantity' => int|string, 'type' => string ]
         * @param int|null $productid
         */
        return apply_filters( 'sibooking_buffer_after', ['quantity'=>$endDateBuffer,'type'=>$endDateBufferType], $productid );
    }

    /**
     * @param array $context passed to Model\Stay::nightly()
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
        // so that the full day is booked
        if($useTime === false){
            $endDateTime->setTime(23,59);
        }

        if(empty($endDateBuffer) == true){
            return $endDateTime->format('Y-m-d H:i:s');
        }

        $endDateTimeWithBuffer = Utility::addCarbonInterval($endDateTime, $endDateBuffer, $endDateBufferType);

        return $endDateTimeWithBuffer->format('Y-m-d H:i:s');

    }


}
