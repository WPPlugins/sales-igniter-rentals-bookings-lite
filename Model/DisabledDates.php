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

        $disabledDates = $this->closedDayRules($productid);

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

    /**
     * The closed-day rows a product follows, as stored and before their repeats are expanded:
     * the product's own table when it has one, else the store's, after `sibooking_closed_day_rows`.
     * Each row: from, to, repeats, applies_to (both | start | end | stays; a row without one is
     * both), optional reason, and any column an add-on adds to the tables.
     *
     * @param int|null $productid
     * @return array|null
     */
    public function closedDayRules($productid = null) {

        // a product whose switch was never saved follows the store (W-03, Config::useDefault())
        if(\Sibooking\Model\Config::useDefault('use_default_store_closed_days__holidays',$productid)){
            $disabledDates = \Sibooking\Model\Config::option( 'sibooking_store_closed_days_holidays' );
        } else {
            $disabledDates = \Sibooking\Model\Config::field('sibooking_store_closed_days_holidays',$productid);
        }

        /**
         * The closed-day rows a product follows (the store's, or its own when it has its own),
         * before they are expanded into dates: a plugin whose product rents several products on
         * one set of dates adds their rows, so a start or end on any of their closed days is
         * refused on the calendar and at checkout alike.
         *
         * @since 1.0.17
         *
         * @param array|null $rows      rows of the closed days table: repeats, from, to,
         *                              applies_to (both | start | end | stays), optional reason
         * @param int|null   $productid
         */
        return apply_filters( 'sibooking_closed_day_rows', $disabledDates, $productid );
    }

    /**
     * Every occurrence of one closed-days / date rule row, from a year back to two years
     * ahead of the store's today: [ [ 'from' => ..., 'to' => ... ], ... ] (Y-m-d H:i:s, or Y-m-d
     * for a full day when $removeTimesFullDay), each with the row's 'reason' when it has one.
     * 'repeats' is none, weekly, monthly or yearly; anything else (daily included) yields nothing.
     *
     * @param array $toRepeatDate      the row: repeats, from, to, optional week_month, reason
     * @param bool  $removeTimesFullDay
     * @return array
     */
    public function calculateRepeatDates($toRepeatDate,$removeTimesFullDay)
    {
        $repeats = $toRepeatDate['repeats'];
        $occurrences = [];
        if ($repeats == 'none') {
            $occurrences[] = ['from' => $toRepeatDate['from'], 'to' => $toRepeatDate['to']];
        }
        if ($repeats == 'weekly') {
            $weekly = $this->weeklyOccurrences($toRepeatDate);
            if ($weekly === null) {
                return $this->finishRepeatDates([], $toRepeatDate, $removeTimesFullDay); // a rule entered backwards
            }
            $occurrences = array_merge($occurrences, $weekly);
        }
        if ($repeats == 'monthly') {
            $occurrences = array_merge($occurrences, $this->monthlyOccurrences($toRepeatDate));
        }
        if ($repeats == 'yearly') {
            $occurrences = array_merge($occurrences, $this->yearlyOccurrences($toRepeatDate));
        }

        return $this->finishRepeatDates($occurrences, $toRepeatDate, $removeTimesFullDay);
    }

    /**
     * A weekly rule: its weekday and times every week, or only in the weeks of the month listed
     * in 'week_month' (1-5, weeks start on Monday; the closed-days repeater has no such sub-field
     * today, a filter or an older row may still carry one). Null for a rule entered backwards.
     *
     * @param array $rule
     * @return array|null
     */
    private function weeklyOccurrences($rule)
    {
        $weeksOfMonth = (isset($rule['week_month']) && is_array($rule['week_month'])) ? array_map('absint', $rule['week_month']) : null;
        $windowStart = Clock::now()->subtract(1, 'year');
        $windowEnd = Clock::now()->add(2, 'year');

        $start = $this->nextWeekdayInYear($rule['from'], $windowStart->year);
        $end = $this->nextWeekdayInYear($rule['to'], $windowStart->year);
        // a weekly rule that runs over a year end (Wed 30 Dec to Fri 1 Jan) moved its end into the
        // same year as its start, a year before it: every occurrence then ended before it began and
        // the pricing engine threw on it (PRC-02). The occurrence lasts what the rule lasts.
        if ($end->lessThan($start)) {
            $ruleSeconds = (new Carbon(new \DateTime($rule['from']), 'UTC'))->diffInSeconds(new Carbon(new \DateTime($rule['to']), 'UTC'), false);
            if ($ruleSeconds < 0) {
                return null;
            }
            $end = $start->copy()->addSeconds($ruleSeconds);
        }

        $occurrences = [];
        foreach (CarbonPeriod::create($windowStart, '1 weeks', $windowEnd) as $week) {
            if (!$weeksOfMonth || in_array((int) $start->weekOfMonth, $weeksOfMonth, true)) {
                $occurrences[] = ['from' => $start->format('Y-m-d H:i:s'), 'to' => $end->format('Y-m-d H:i:s')];
            }
            $start->addDays(7);
            $end->addDays(7);
        }
        return $occurrences;
    }

    /** A rule's moment moved into $year, then on to the next of its weekday, at its time of day. */
    private function nextWeekdayInYear($moment, $year)
    {
        $date = new Carbon(new \DateTime($moment), 'UTC');
        $weekday = $date->dayOfWeek;
        $time = $date->format('H:i:s');
        return $date->setYear($year)->next($weekday)->next($time);
    }

    /**
     * A monthly rule: its days of the month, every month. "The 25th to the 3rd" (the end's day
     * comes before the start's) runs from its start day into the next month (the owner's decision,
     * PRC-02 / the unified spec's R13); each occurrence used to end on the 3rd of its OWN month,
     * before it began. A start on a day the month lacks (the 31st) overflows into the next
     * month, as setMonth() always has.
     *
     * @param array $rule
     * @return array
     */
    private function monthlyOccurrences($rule)
    {
        $windowStart = Clock::now()->subtract(1, 'year');
        $windowEnd = Clock::now()->add(2, 'year');
        $first = (new Carbon(new \DateTime($rule['from']), 'UTC'))->setYear($windowStart->year);
        $last = (new Carbon(new \DateTime($rule['to']), 'UTC'))->setYear($windowEnd->year);
        $ruleFrom = new Carbon(new \DateTime($rule['from']), 'UTC');
        $ruleTo = new Carbon(new \DateTime($rule['to']), 'UTC');
        $crossesMonthEnd = (int) $ruleTo->day < (int) $ruleFrom->day;

        $occurrences = [];
        foreach (CarbonPeriod::create($first, '1 months', $last) as $month) {
            $from = (new Carbon(new \DateTime($rule['from']), 'UTC'))->setYear($month->year)->setMonth($month->month);
            if ($crossesMonthEnd) {
                $next = $month->copy()->startOfMonth()->addMonthNoOverflow();
                $to = $ruleTo->copy()->setDate($next->year, $next->month, min((int) $ruleTo->day, (int) $next->daysInMonth));
            } else {
                $to = (new Carbon(new \DateTime($rule['to']), 'UTC'))->setYear($month->year)->setMonth($month->month);
            }
            $occurrences[] = ['from' => $from->format('Y-m-d H:i:s'), 'to' => $to->format('Y-m-d H:i:s')];
        }
        return $occurrences;
    }

    /**
     * A yearly rule: its dates every year, the end keeping its distance in years from the start
     * (31 Dec to 2 Jan ends in the following year). 29 February overflows to 1 March in a year
     * that lacks it, as setYear() always has.
     *
     * @param array $rule
     * @return array
     */
    private function yearlyOccurrences($rule)
    {
        $windowStart = Clock::now()->subtract(1, 'year');
        $windowEnd = Clock::now()->add(2, 'year');
        $ruleFrom = new Carbon(new \DateTime($rule['from']), 'UTC');
        $ruleTo = new Carbon(new \DateTime($rule['to']), 'UTC');
        $yearsToEnd = $ruleTo->year - $ruleFrom->year;
        $first = $ruleFrom->copy()->setYear($windowStart->year);
        $last = $ruleTo->copy()->setYear($windowEnd->year);

        $occurrences = [];
        foreach (CarbonPeriod::create($first, '1 years', $last) as $year) {
            $from = (new Carbon(new \DateTime($rule['from']), 'UTC'))->setYear($year->year);
            $to = (new Carbon(new \DateTime($rule['to']), 'UTC'))->setYear($year->year + $yearsToEnd);
            $occurrences[] = ['from' => $from->format('Y-m-d H:i:s'), 'to' => $to->format('Y-m-d H:i:s')];
        }
        return $occurrences;
    }

    /**
     * The occurrences as callers receive them: never one that ends before it starts (a rule
     * entered backwards, or a time of day that puts the end first), each with the rule's
     * reason, full days without their times when asked.
     *
     * @param array $fixedStartEndDatesArray from / to occurrences
     * @param array $toRepeatDate            the rule
     * @param bool  $removeTimesFullDay
     * @return array
     */
    private function finishRepeatDates(array $fixedStartEndDatesArray, $toRepeatDate, $removeTimesFullDay) {
        // an end before its start is a League Period exception in the pricing engine (PRC-02)
        // and an inverted range everywhere else: such an occurrence means nothing, so it is left out
        $fixedStartEndDatesArray = array_values(array_filter($fixedStartEndDatesArray, static function ($range) {
            $from = strtotime((string) ($range['from'] ?? ''));
            $to   = strtotime((string) ($range['to'] ?? ''));
            return false === $from || false === $to || $to >= $from; // an unreadable date is left as it was
        }));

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

