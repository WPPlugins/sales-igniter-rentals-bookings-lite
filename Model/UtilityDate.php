<?php

namespace Sibooking\Model;


class UtilityDate {

    /**
     * A rental's date as the customer sees it in the cart and at checkout: the store's own
     * date format (Rentals > Settings, Date Formatting, the one the date pickers use;
     * CalendarConfig::getDateInputFormat()) and, for a time of day other than midnight or the
     * end of a day, its time format. Until 1.0.16 the cart used WordPress's date format, so
     * the product page and the cart could word the same day two ways (W-47).
     *
     * @param string|null $datetime "Y-m-d H:i:s" (or a date)
     * @return string|null
     */
    public static function customerDate($datetime) {
        if ($datetime == null) {
            return null;
        }
        $ts = strtotime((string) $datetime);
        if (!$ts) {
            return (string) $datetime;
        }
        $format = (new CalendarConfig())->getDateInputFormat();
        $hm     = gmdate('H:i', $ts);
        if ('00:00' !== $hm && '23:59' !== $hm && '11:59' !== $hm) {
            $time    = (string) Config::option('sibooking_customer_side_time_field_input');
            $format .= ' ' . ('' !== $time ? $time : 'g:i a');
        }
        return date_i18n($format, $ts);
    }

    public static function localizeDate($datetime,$usetime=false) {

        if($datetime == null){
            return null;
        }

        // if hour is not empty and the time is not 11:59
        if(!empty(date_parse($datetime)['hour']) &&
            gmdate('H:i',strtotime($datetime)) != '11:59' &&
            gmdate('H:i',strtotime($datetime)) != '23:59'
        ){
            return date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($datetime) );
        }
        return date_i18n(get_option('date_format'), strtotime($datetime) );

    }

    public static function getDateFromOrder(int $orderid) {
        $bookingsModel = new Bookings();
        $bookings = $bookingsModel->getBookingsMultiFilter(null,null,null,null,null,null,null,true,$orderid);
        $dates = [];
        $allsame = true;

        if(count($bookings) == 0){
            return null;
        }

        // add first booking to dates array
        $dates = self::addBookingToDates($dates,$bookings[0]);

        foreach($bookings as $booking){
            foreach($dates as $date){
                if($date['start_datetime'] == $booking->start_datetime && $date['end_datetime'] == $booking->end_datetime){
                    continue;
                }
                $allsame = false;
                // add booking dates to dates array since it did not match one already there
                $dates = self::addBookingToDates($dates,$booking);
            }
        }
        if(count($dates)== 0){
            return null;
        }
        return ['allsamedates'=>$allsame, 'dates'=>$dates];
    }

    public static function addBookingToDates($dates,$booking){
        $dates[] = [
            'start_datetime'=>$booking->start_datetime,
            'end_datetime'=>$booking->end_datetime,
            'start_with_buffer_datetime'=>$booking->start_with_buffer_datetime,
            'end_with_buffer_datetime'=>$booking->end_with_buffer_datetime
        ];
        return $dates;
    }

}
