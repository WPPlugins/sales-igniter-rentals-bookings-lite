<?php

namespace Sibooking\Model;

use Sibooking\Vendor\Carbon\Carbon;
use Sibooking\Vendor\Carbon\CarbonPeriod;

class DisabledDates {

    protected static $instance;

    public function init( ) {

    }

    public static function get_instance() {
        return ! is_null( self::$instance ) ? self::$instance : self::$instance = new self();
    }

    /**
     * @param $productid
     * @param $removeTimesFullDay
     * @param $type both | start | end refers to the calendar start date end date or both start and end date
     * @return array
     */
    public function get_disabled_dates_by_product($productid = null,$removeTimesFullDay=true,$type='both') {

        $useDefaultDisabledDates = \Sibooking\Model\Config::field('use_default_store_closed_days__holidays',$productid);
        if($useDefaultDisabledDates == '1'){
            $disabledDates = \Sibooking\Model\Config::option( 'sibooking_store_closed_days_holidays' );
        } else {
            $disabledDates = \Sibooking\Model\Config::field('sibooking_store_closed_days_holidays',$productid);
        }

        $disabledDatesReturnArray = [];
        if(is_array($disabledDates)){
            foreach($disabledDates as $disabledDate){
                    // a row saved before "applies to" existed means both ends -- never "stays",
                    // which only a row that says so is (the night itself cannot be rented)
                    if((!isset($disabledDate['applies_to']) && $type !== 'stays') || (isset($disabledDate['applies_to']) && $disabledDate['applies_to'] == $type)){
                        $disabledDatesReturnArray = array_merge($disabledDatesReturnArray, $this->calculateRepeatDates($disabledDate,$removeTimesFullDay));
                    }
            }
        }
        return $disabledDatesReturnArray;

    }

    public function calculateRepeatDates($toRepeatDate,$removeTimesFullDay)
    {

        // No repeat
        $fixedStartEndDatesArrayNoRepeat = [];
        if($toRepeatDate['repeats'] == 'none'){
            $fixedStartEndDatesArrayNoRepeat[] = ['from'=>$toRepeatDate['from'],'to'=>$toRepeatDate['to']];
        }


        $fixedStartEndDatesArrayWeekly = [];
        if($toRepeatDate['repeats'] == 'weekly'){

            // add 1 week each pass to start and end dates
            // weeks of the month (1-5) a weekly closure is limited to: a list of numbers, or none (every week);
            // the closed-days repeater has no such sub-field today, a filter or an older row may still carry one
            $weeksOfMonth = (isset($toRepeatDate['week_month']) && is_array($toRepeatDate['week_month'])) ? array_map('absint', $toRepeatDate['week_month']) : null;

            $startFrom1YearBefore = Clock::now()->subtract(1,'year'); // - 1 year;
            $endOn2YearsAfter = Clock::now()->add(2,'year'); // + 2 years;

            $startdate = new Carbon (new \DateTime($toRepeatDate['from']),'UTC');
            $dayofweek = $startdate->dayOfWeek;
            $timestart = $startdate->format('H:i:s');
            $startdate->setYear($startFrom1YearBefore->year)->next($dayofweek)->next($timestart);
            $enddate = new Carbon (new \DateTime($toRepeatDate['to']),'UTC');
            $endofweek = $enddate->dayOfWeek;
            $endtime = $enddate->format('H:i:s');
            $enddate->setYear($startFrom1YearBefore->year)->next($endofweek)->next($endtime);

            $period = CarbonPeriod::create($startFrom1YearBefore, '1 weeks', $endOn2YearsAfter);


            foreach($period as $date){

                // only add week if it is one of the weeks set by admin (week 1,2,3 etc) or always add if field is not set
                // weeks start on Monday
                if($weeksOfMonth){
                    if(in_array((int) $startdate->weekOfMonth,$weeksOfMonth,true)){
                        $fixedStartEndDatesArrayWeekly[] = ['from'=>$startdate->format('Y-m-d H:i:s'),'to'=>$enddate->format('Y-m-d H:i:s')];
                    }
                } else {
                    $fixedStartEndDatesArrayWeekly[] = ['from'=>$startdate->format('Y-m-d H:i:s'),'to'=>$enddate->format('Y-m-d H:i:s')];
                }

                $startdate->addDays(7);
                $enddate->addDays(7);
            }
        }


        // Monthly
        $fixedStartEndDatesArrayMonthly = [];
        if($toRepeatDate['repeats'] == 'monthly'){
            // Add 1 month each pass to start and end dates
            $startFrom = Clock::now()->subtract(1,'year'); // - 1 year;
            $endOn2YearsAfter = Clock::now()->add(2,'year'); // + 2 years;
            $startdate = new Carbon (new \DateTime($toRepeatDate['from']),'UTC');
            $startdate->setYear($startFrom->year);
            $enddate = new Carbon (new \DateTime($toRepeatDate['to']),'UTC');
            $enddate->setYear($endOn2YearsAfter->year);
            $period = CarbonPeriod::create($startdate, '1 months', $enddate);
            foreach($period as $date){
                $startdate = new Carbon (new \DateTime($toRepeatDate['from']),'UTC');
                $startdate->setYear($date->year)->setMonth($date->month);
                $enddate = new Carbon (new \DateTime($toRepeatDate['to']),'UTC');
                $enddate->setYear($date->year)->setMonth($date->month);
                $fixedStartEndDatesArrayMonthly[] = ['from'=>$startdate->format('Y-m-d H:i:s'),'to'=>$enddate->format('Y-m-d H:i:s')];
            }
        }


        // Yearly
        $fixedStartEndDatesArrayYearly = [];
        if($toRepeatDate['repeats'] == 'yearly'){
            // add 1 year each pass to start and end dates
            $startFrom = Clock::now()->subtract(1,'year'); // - 1 year;
            $endOn = Clock::now()->add(2,'year'); // + 2 years;
            $startdate = new Carbon (new \DateTime($toRepeatDate['from']),'UTC');
            $startDateYear = $startdate->year;
            $startdate->setYear($startFrom->year);
            $enddate = new Carbon (new \DateTime($toRepeatDate['to']),'UTC');
            $endDateYear = $enddate->year;
            $enddate->setYear($endOn->year);
            $period = CarbonPeriod::create($startdate, '1 years', $enddate);
            // to date years after from date, needed to set correct end date since we iterate years and they may be different
            $toDateYearsAfterStartDate = $startDateYear - $endDateYear;
            foreach($period as $date){
                $startdate = new Carbon (new \DateTime($toRepeatDate['from']),'UTC');
                $startdate->setYear($date->year);
                $enddate = new Carbon (new \DateTime($toRepeatDate['to']),'UTC');
                $enddate->setYear($date->year - $toDateYearsAfterStartDate);
                $fixedStartEndDatesArrayYearly[] = ['from'=>$startdate->format('Y-m-d H:i:s'),'to'=>$enddate->format('Y-m-d H:i:s')];
            }
        }


        $fixedStartEndDatesArray = array_merge($fixedStartEndDatesArrayNoRepeat, $fixedStartEndDatesArrayWeekly, $fixedStartEndDatesArrayMonthly, $fixedStartEndDatesArrayYearly);

        // optional "Reason" column: shown to the customer as a tooltip on the
        // blocked-out days by the new date pickers (sibookingCalendarUi.js)
        $reason = isset($toRepeatDate['reason']) ? trim((string) $toRepeatDate['reason']) : '';
        if ($reason !== '') {
            foreach ($fixedStartEndDatesArray as $k => $range) {
                $fixedStartEndDatesArray[$k]['reason'] = $reason;
            }
        }

        if($removeTimesFullDay){
            $fixedStartEndDatesArray = $this->removeTimeIfFullDay($fixedStartEndDatesArray);
        }

        return $fixedStartEndDatesArray;
    }

    public function removeDisabledDatesFromArray($datesArray,$disabledDates){
        foreach($datesArray as $key=>$date){
            foreach($disabledDates as $disabledDate){
                $disabledFrom = new Carbon($disabledDate['from']);
                $disabledTo = new Carbon($disabledDate['to']);
                $datesArrayFrom = new Carbon($date['datetime']);
                $datesArrayTo = new Carbon($date['enddatetime']);
                $disabledPeriod = new CarbonPeriod($disabledFrom,$disabledTo);
                $datesArrayPeriod = new CarbonPeriod($datesArrayFrom,$datesArrayTo);
                if($disabledPeriod->overlaps($datesArrayPeriod)){
                    unset($datesArray[$key]);
                }
            }
        }
        return $datesArray;
    }

    public function removeTimeIfFullDay($datesArray){
        foreach($datesArray as $key => $dateItem){
            $startdate = new Carbon(new \DateTime($dateItem['from']),'UTC');

            $startdateMinute = new Carbon(new \DateTime($dateItem['from']),'UTC');
            $startdateMinute->setTime(0,0,0);
            if($startdateMinute->equalTo($startdate)){
                $datesArray[$key]['from'] = $startdate->format('Y-m-d');
            }

            $enddate = new Carbon(new \DateTime($dateItem['to']),'UTC');
            $enddateMinute = new Carbon(new \DateTime($dateItem['to']),'UTC');
            $enddateMinute->setTime(23,59,0);
            if($enddateMinute->equalTo($enddate)){
                $datesArray[$key]['to'] = $enddate->format('Y-m-d');
            }
        }
        return $datesArray;
    }

}

