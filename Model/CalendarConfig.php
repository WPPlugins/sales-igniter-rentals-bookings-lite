<?php

namespace Sibooking\Model;

use Sibooking\Vendor\Carbon\Carbon;

class CalendarConfig {

    public $startPaddingGroupSettings;

    public $startPaddingSettings;

    public $startPaddingTypeSettings;

    public $startPaddingGroupProduct;

    public $startPaddingProduct;

    public $startPaddingTypeProduct;

    public $minBookingLengthGroupSettings;

    public $minBookingLengthSettings;

    public $minBookingLengthTypeSettings;

    public $minBookingLengthGroupProduct;

    public $minBookingLengthProduct;

    public $minBookingLengthTypeProduct;

    public $maxBookingLengthGroupSettings;

    public $maxBookingLengthSettings;

    public $maxBookingLengthTypeSettings;

    public $maxBookingLengthGroupProduct;

    public $maxBookingLengthProduct;

    public $maxBookingLengthTypeProduct;



    public function __construct(){
        $this->startPaddingGroupSettings = 'field_61d2bf459d8f7';
        $this->startPaddingSettings = 'field_61d2bf769d8f8';
        $this->startPaddingTypeSettings = 'field_61d2bf9b9d8f9';

        $this->startPaddingGroupProduct = 'field_61d2a63743e25';
        $this->startPaddingProduct = 'field_61d2a67143e26';
        $this->startPaddingTypeProduct = 'field_61d2a68243e27';

        $this->minBookingLengthGroupSettings = 'field_61d2c045ff71f';
        $this->minBookingLengthSettings = 'field_61d2c05bff720';
        $this->minBookingLengthTypeSettings = 'field_61d2c06eff721';

        $this->minBookingLengthGroupProduct = 'field_61f778f54e96a';
        $this->minBookingLengthProduct = 'field_61f778f54e96b';
        $this->minBookingLengthTypeProduct = 'field_61f778f54e96c';

        $this->maxBookingLengthGroupSettings = 'field_61d2c09c9e65c';
        $this->maxBookingLengthSettings = 'field_61d2c09c9e65d';
        $this->maxBookingLengthTypeSettings = 'field_61d2c09c9e65e';

        $this->maxBookingLengthGroupProduct = 'field_61f7790859164';
        $this->maxBookingLengthProduct = 'field_61f7790859165';
        $this->maxBookingLengthTypeProduct = 'field_61f7790859166';
    }

    public function init(){

    }

    public function getStoreOpenTime(){
        $openTime = \Sibooking\Model\Config::option( 'sibooking_store_open_time' );
        if(empty($openTime) == true){
            $openTime = '08:00';
        }
        return $openTime;
    }

    public function getStoreCloseTime(){
        $closeTime = \Sibooking\Model\Config::option( 'sibooking_store_close_time' );
        if(empty($closeTime) == true){
            $closeTime = '18:00';
        }
        return $closeTime;
    }


    public function getMaxFutureDaysDate($productid=null) {

        // a product whose switch was never saved follows the store (W-03, Config::useDefault())
        if(\Sibooking\Model\Config::useDefault('sibooking_use_default_maximum_days_future',$productid)){
            $maxDaysFuture = \Sibooking\Model\Config::option( 'sibooking_maximum_days_future' );
        } else {
            $maxDaysFuture = \Sibooking\Model\Config::field('sibooking_maximum_future_days',$productid);
        }

        // the store's day, not UTC's (review DATA-02): see Model\Clock
        $todayStartofDay = Clock::today();

        if(empty($maxDaysFuture) == true){
            return '';
        }

        $maxDate = $todayStartofDay->addDays($maxDaysFuture);
        return $maxDate->format('Y-m-d H:i:s');

    }

    /**
     *
     *
     * @param $productid
     * @param Carbon $todayDateTime usually not used mainly for unit tests
     * @return mixed
     */
    public function getStartDatePadding($productid=null,$todayDateTime=null){

        // no product: the site-wide padding, as getMaxFutureDaysDate() already does
        // (reading the product group of post 0 found nothing, so a catalogue-wide
        // question such as the date search saw no padding at all); a product whose
        // switch was never saved follows the store too (W-03)
        if(\Sibooking\Model\Config::useDefault('sibooking_use_default_start_date_padding',$productid)){
            $startDatePadding = \Sibooking\Model\Config::option( $this->startPaddingGroupSettings )['sibooking_start_date_padding'];
            $startDatePaddingType = \Sibooking\Model\Config::option( $this->startPaddingGroupSettings )['sibooking_start_date_padding_type'];
        } else {
            $startDatePadding = \Sibooking\Model\Config::field($this->startPaddingGroupProduct, $productid)['sibooking_start_date_padding'];
            $startDatePaddingType = \Sibooking\Model\Config::field($this->startPaddingGroupProduct, $productid)['sibooking_start_date_padding_type'];
        }

        if(is_null($todayDateTime) == true){
            // the store's wall-clock time (Model\Clock): UTC made Sydney's "today" yesterday
            $todayDateTime = Clock::now();
        }

        if(empty($startDatePadding) == true){
            return $todayDateTime->format('Y-m-d H:i:s');
        }

        $todayDateTimeWithPadding = Utility::addCarbonInterval($todayDateTime, $startDatePadding, $startDatePaddingType);

        return $todayDateTimeWithPadding->format('Y-m-d H:i:s');

    }

    /**
     * The earliest moment a NEW rental of this product may start ('Y-m-d H:i:s', the store's
     * wall clock), as the Magento extension decides it (its FirstAvailable\Finder "lead"):
     * the later of
     *
     *  - the start date padding, counted from now (getStartDatePadding(), unchanged), and
     *  - the new rental's own Turnover Before, counted from now (1.0.13): the unit needs its
     *    setup time before the rental starts, and the setup cannot begin in the past. A
     *    turnover in minutes or hours is exact minutes (Model\Turnover::walk(), add-to-cart's
     *    rule); a stay of nights counts it in whole days, as its availability does
     *    (Model\Stay::wholeDays()).
     *
     * The calendar's minDate, add-to-cart's "The start date is too early"
     * (Model\Availability::tooEarly()), the cached-page refresh, a grouped page's picker and
     * the add-on's catalogue search all read this one answer. A date-only rental compares
     * days with it, so a 1-day Turnover Before makes tomorrow the first start whatever the
     * hour; a time-of-day rental compares the minute. The settings are those of the product
     * the cart checks (a variation's parent; a composite or bundle itself). Woo has no "hour
     * for next day" cut-off to combine it with.
     *
     * @param int|null    $productid
     * @param Carbon|null $todayDateTime now (tests); default Model\Clock::now()
     * @return string Y-m-d H:i:s
     */
    public function getEarliestStart($productid = null, $todayDateTime = null) {
        $now     = $todayDateTime instanceof Carbon ? $todayDateTime->copy() : Clock::now();
        $padding = $this->getStartDatePadding($productid, $now->copy());
        $minutes = $productid ? self::setupMinutes((int) $productid) : 0;
        if ($minutes <= 0) {
            return $padding;
        }
        $setup = \Sibooking\Model\Turnover::walk($now->copy(), $minutes, 1);
        $byPadding = new Carbon($padding);
        return ($setup->greaterThan($byPadding) ? $setup : $byPadding)->format('Y-m-d H:i:s');
    }

    /**
     * A new rental's own Turnover Before in minutes, for getEarliestStart(): exact minutes
     * (Model\Turnover::beforeMinutes()), or whole days for a stay of nights.
     *
     * @param int $productid
     * @return int
     */
    public static function setupMinutes($productid) {
        $settingsId = \Sibooking\Model\PricingSubject::of((int) $productid);
        if (!$settingsId) {
            return 0;
        }
        if (\Sibooking\Model\Stay::nightly((int) $settingsId)) {
            $before = (new \Sibooking\Model\Buffer())->getBufferBefore($settingsId);
            return 1440 * \Sibooking\Model\Stay::wholeDays($before['quantity'] ?? 0, $before['type'] ?? 'days');
        }
        return (int) \Sibooking\Model\Turnover::beforeMinutes($settingsId);
    }

    public function getMinBookingLength($productid=null) {
        if(\Sibooking\Model\Config::useDefault('sibooking_use_default_minimum_booking_length',$productid)){
            $minBookingLength = \Sibooking\Model\Config::option( $this->minBookingLengthGroupSettings )['sibooking_minimum_booking_length'];
            $minBookingLengthType = \Sibooking\Model\Config::option( $this->minBookingLengthGroupSettings )['sibooking_minimum_booking_length_type'];
        } else {
            $minBookingLength = \Sibooking\Model\Config::field($this->minBookingLengthGroupProduct, $productid)['sibooking_minimum_booking_length'];
            $minBookingLengthType = \Sibooking\Model\Config::field($this->minBookingLengthGroupProduct, $productid)['sibooking_minimum_booking_length_type'];
        }


        $min = empty($minBookingLength) == true ? [] : ['quantity'=>$minBookingLength,'type'=>$minBookingLengthType];

        /**
         * The shortest rental a product takes ([] = no minimum). An add-on that runs
         * several locations answers with a location's own minimum; without one the
         * product's (or the store's) minimum is returned unchanged.
         *
         * @since 1.0.9
         *
         * @param array    $min       [] or [ 'quantity' => int|string, 'type' => string ]
         * @param int|null $productid
         */
        return apply_filters( 'sibooking_min_booking_length', $min, $productid );
    }

    public function getMaxBookingLength($productid) {
        if(\Sibooking\Model\Config::useDefault('sibooking_use_default_maximum_booking_length',$productid)){
            $maxBookingLength = \Sibooking\Model\Config::option( $this->maxBookingLengthGroupSettings )['sibooking_maximum_booking_length'];
            $maxBookingLengthType = \Sibooking\Model\Config::option( $this->maxBookingLengthGroupSettings )['sibooking_maximum_booking_length_type'];
        } else {
            $maxBookingLength = \Sibooking\Model\Config::field($this->maxBookingLengthGroupProduct, $productid)['sibooking_maximum_booking_length'];
            $maxBookingLengthType = \Sibooking\Model\Config::field($this->maxBookingLengthGroupProduct, $productid)['sibooking_maximum_booking_length_type'];
        }


        $max = empty($maxBookingLength) == true ? [] : ['quantity'=>$maxBookingLength,'type'=>$maxBookingLengthType];

        /**
         * The longest rental a product takes ([] = no maximum). A plugin whose product rents
         * several products on one set of dates answers with the shortest of their maximums;
         * without one the product's (or the store's) maximum is returned unchanged.
         *
         * @since 1.0.17
         *
         * @param array    $max       [] or [ 'quantity' => int|string, 'type' => string ]
         * @param int|null $productid
         */
        return apply_filters( 'sibooking_max_booking_length', $max, $productid );
    }

    /**
     * Convert PHP date time formatting tokens to JavaScript formatting tokens
     *
     * @param $phpformat
     * @return string javascript formatting token
     */
    public function convertPHPtoJavascriptDateTimeFormattingTokens($phpFormat){
        $formatMapping = array(
            // Day
            'd' => 'DD',
            'D' => 'ddd',
            'j' => 'D',
            'l' => 'dddd',
            'N' => 'E',
            'S' => 'o',
            'w' => 'e',
            'z' => 'DDD',

            // Week
            'W' => 'W',

            // Month
            'F' => 'MMMM',
            'm' => 'MM',
            'M' => 'MMM',
            'n' => 'M',
            't' => '', // Not available in JavaScript

            // Year
            'L' => '', // Not available in JavaScript
            'o' => 'YYYY',
            'Y' => 'YYYY',
            'y' => 'YY',

            // Time
            'a' => 'a',
            'A' => 'A',
            'B' => '', // Not available in JavaScript
            'g' => 'h',
            'G' => 'H',
            'h' => 'hh',
            'H' => 'HH',
            'i' => 'mm',
            's' => 'ss',
            'u' => 'SSS',

            // Timezone
            'e' => '', // Not available in JavaScript
            'I' => '', // Not available in JavaScript
            'O' => '', // Not available in JavaScript
            'P' => '', // Not available in JavaScript
            'T' => '', // Not available in JavaScript
            'Z' => '', // Not available in JavaScript

            // Full Date/Time
            'c' => '', // Not available in JavaScript
            'r' => '', // Not available in JavaScript
            'U' => 'X'
        );

        $jsFormat = '';
        $escaped = false;

        $phpFormat = (string) $phpFormat;
        for ($i = 0; $i < strlen($phpFormat); $i++) {
            $char = $phpFormat[$i];

            if ($char === '\\') {
                $escaped = true;
            } elseif ($escaped) {
                $jsFormat .= $char;
                $escaped = false;
            } elseif (isset($formatMapping[$char])) {
                $jsFormat .= $formatMapping[$char];
            } else {
                $jsFormat .= $char;
            }
        }

        return $jsFormat;
    }

    /**
     * The customer-side date format (Rentals > Settings > Date Formatting). A site that
     * started on a plugin bundling this one before the bundled copy ran its own first-run
     * defaults has nothing stored here: it gets the field's default, as a fresh site does.
     */
    public function getDateInputFormat(){
        $format = (string) \Sibooking\Model\Config::option( 'sibooking_customer_side_date_field_input' );
        return '' !== $format ? $format : 'F j, Y';
    }

    public function getDateInputFormatMoment(){
        return $this->convertPHPtoJavascriptDateTimeFormattingTokens($this->getDateInputFormat());
    }

    public function getTimeInputFormat(){
        $format = (string) \Sibooking\Model\Config::option( 'sibooking_customer_side_time_field_input' );
        return $this->convertPHPtoJavascriptDateTimeFormattingTokens('' !== $format ? $format : 'g:i a');
    }

}
