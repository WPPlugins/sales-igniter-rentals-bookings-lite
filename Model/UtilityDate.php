<?php

namespace Sibooking\Model;


class UtilityDate {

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
