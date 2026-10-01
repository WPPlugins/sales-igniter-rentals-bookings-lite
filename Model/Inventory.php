<?php

namespace Sibooking\Model;

use Sibooking\Vendor\Carbon\Carbon;
use Sibooking\Vendor\Carbon\CarbonPeriod;
use Sibooking\Vendor\League\Period\Period;
use Sibooking\Model\CalendarConfig;

class Inventory
{

    public CalendarConfig $calendarConfig;

    public function init()
    {

    }

    public function __construct(){
        $this->calendarConfig = new CalendarConfig();
    }

    /**
     * IF the inventory is booked for a certain day (full day within store hours)
     * over the quantity being checked,
     * that day is added to a fully booked days array
     *
     * @param int $quantity
     * @return array
     */
    public function getFullyBookedDays(int $product_id, array $inventoryArray = null): array
    {

        $invClass = new \Sibooking\Model\InventoryArray();

        $fullyBookedDaysArray = [];

        $inventoryArray = $inventoryArray === null ? $invClass->getInventoryArrayForProductId($product_id): $inventoryArray;

        $storeOpenTime = $this->calendarConfig->getStoreOpenTime();
        $storeOpenHour = explode(':', $storeOpenTime)[0];
        $storeOpenMinute = explode(':', $storeOpenTime)[1];
        $storeCloseTime = $this->calendarConfig->getStoreCloseTime();
        $storeCloseHour = explode(':', $storeCloseTime)[0];
        $storeCloseMinute = explode(':', $storeCloseTime)[1];

//        $inventoryArray = $invClass->addBufferToInventoryArray($product_id,$inventoryArray);

        // iterate over inventory array from start 1 day at a time, array should be sorted in date ASC

        // find the least quantity of inventory booked within a day continuously, even if it is in separate array items

        //            [q] => 1
        //            [s] => 2022-01-25 00:00
        //            [e] => 2022-01-26 00:00
        //
        //            [q] => 2
        //            [s] => 2022-01-26 12:01
        //            [e] => 2022-01-29 01:00
        //
        // array should have 22-01-25 q:1, 2022-01-26 q:1, 2022-01-27 q:2


        for ($i = 0; $i < count($inventoryArray); $i++) {

            // $period = new Period($inventoryArray[$i]['s'], $inventoryArray[$i]['e']);
            $bookedQuantity = $inventoryArray[$i]['q'];

            // get to first full day (starting at 00:00 or store open time) within a period
            $startDateTime = new Carbon($inventoryArray[$i]['s'], 'UTC'); // 2022-01-25 00:00
            $dateCompareNoTimeOrStoreOpen = (new Carbon($inventoryArray[$i]['s'], 'UTC'))->setTime($storeOpenHour,$storeOpenMinute); // 2022-01-25 00:00
            $endDateTime = new Carbon($inventoryArray[$i]['e'], 'UTC'); // 2022-01-26
            if ($startDateTime->greaterThan($dateCompareNoTimeOrStoreOpen)) {
                $nextDay = $startDateTime->copy()->addDay()->setTime(0, 0); // 2022-01-26 00:00
                // An interval that starts part-way through a day contributes from the
                // next full day on. The two branches used to be the wrong way round:
                // an interval that DID reach into later days was skipped entirely, so a
                // second booking overlapping a date-only rental (which splits the array
                // at 23:59) left the following days showing as free on the calendar.
                if ($nextDay < $endDateTime) {
                    $startDateTime = $nextDay;
                } else {
                    continue;
                }
            }

            // iterate daily until there is a gap
            $gap = false;

            while ($gap === false) {
                if ($startDateTime >= $endDateTime) {
                    $gap = true;
                    continue;
                }
                $abuts = false;
                $endFullDay = $startDateTime->copy()->setTime($storeCloseHour,$storeCloseMinute);
                if ($endDateTime >= $endFullDay) {

                    // only use min $bookedQuantity if previous period and new period were within the same day
                    // TODO add check if is 11:59pm - 00:00 should be ignored
                    if (isset($inventoryArray[$i - 1]['e'])) {
                        $previousEndDate = new Carbon($inventoryArray[$i - 1]['e']);
                        if ($previousEndDate->format('Y-m-d') == $startDateTime->format('Y-m-d')) {
                            $bookedQuantity = min($bookedQuantity, $inventoryArray[$i]['q']);
                        } else {
                            $bookedQuantity = $inventoryArray[$i]['q'];
                        }
                    }

                    $fullyBookedDaysArray[] = ['date' => $startDateTime->format('Y-m-d'), 'quantity' => $bookedQuantity];
                    $startDateTime->addDay();
                    continue;
                } else {
                    // if not check if next period abuts, if it does iterate but store lowest quantity booked
                    if ($i < (count($inventoryArray) - 1)) {
                        $diff = strtotime($inventoryArray[$i]['e']) - strtotime($inventoryArray[$i + 1]['s']);
                        $abuts = ($diff <= 60);
                        if ($abuts === true) {

                            // only use min $bookedQuantity if previous period and new period were within the same day
                            if (isset($inventoryArray[$i - 1]['e'])) {
                                $previousEndDate = new Carbon($inventoryArray[$i - 1]['e']);
                                if ($previousEndDate->format('Y-m-d') == $startDateTime->format('Y-m-d')) {
                                    $bookedQuantity = min($bookedQuantity, $inventoryArray[$i]['q']);
                                } else {
                                    $bookedQuantity = $inventoryArray[$i]['q'];
                                }
                            }

                            $i++;
                            $startDateTime = new carbon($inventoryArray[$i]['s']);
                            $endDateTime = new carbon($inventoryArray[$i]['e']);
                            continue;
                        } else {
                            $gap = true;
                        }
                    } else {
                        $gap = true;
                    }
                }
            }
        }
        return $fullyBookedDaysArray;
    }

    /**
     * remove from inventory array (fully booked array) items that have enough inventory for the customer's quantity desired
     */
    public function removeQuantityBelow($inventoryArray,$inventoryQuantity,$desiredQuantity){
        // the filtered result has to be returned -- array_filter does not modify in place,
        // so discarding it left every day marked fully booked on composite calendars
        $filtered = array_filter($inventoryArray, function($item) use ($inventoryQuantity,$desiredQuantity){
            $bookedQuantity = $item['quantity'];
            return  ($inventoryQuantity - $bookedQuantity) < $desiredQuantity;
        });
        return array_values($filtered);
    }

    public function getBookedQty($productid, $startDate = '', $endDate = '', $excludingBookingIds = [], $inventoryArray = null, $inventoryArrayStartIndex = null, $returnInventoryArrayStartIndex = null){
        $product = wc_get_product($productid);

        $maxQty = $product->get_stock_quantity();

        if ($startDate === '' || $endDate === '') {
            return intval($maxQty);
        }

        try {
            $toCheckPeriod = new Period($startDate, $endDate);
        } catch (\LogicException $e) {
            return $maxQty;
        }


        /** @var array $currentInventory */
        if($inventoryArray === null){
            $currentInventory = (new InventoryArray())->getInventoryArrayForProductId($productid, $startDate, $endDate, $excludingBookingIds);
        } else {
            // callers that already loaded the array pass it in to avoid re-reading the
            // product meta per date (a caller checking many candidate dates in a row does
            // this); without this branch $currentInventory was undefined
            // and every such check silently reported nothing booked
            $currentInventory = $inventoryArray;
        }

        $bookedQty = 0;
        /** @var array $reservationObject */

        if($inventoryArrayStartIndex){
            $currentInventory = array_slice($currentInventory, $inventoryArrayStartIndex);
        }

        // must live outside the loop -- re-initialising it per iteration meant every
        // matching interval overwrote the index instead of only the first one, so the
        // "resume from here next time" hint handed back to callers was the last match
        $firstMatchIndex = false;

        foreach ($currentInventory as $key=>$reservationObject) {

            /** @var Period $reservationPeriod */
            $reservationPeriod = new Period(
                $reservationObject['s'] . ':00',
                $reservationObject['e'] . ':00'
            );

            if ($reservationPeriod->overlaps($toCheckPeriod) || $reservationPeriod->equals($toCheckPeriod)) {
                if($firstMatchIndex == false){
                    $inventoryArrayStartIndex = $key;
                    $firstMatchIndex = true;
                }

                $reservationObjectQuantity = (int)$reservationObject['q'];
                // find the biggest booked quantity within the dates
                if ($bookedQty < $reservationObjectQuantity) {
                    $bookedQty = $reservationObjectQuantity;
                    if (isset($reservationObject['d'])) {
                        $distribution = $reservationObject['d'];
                    } else {
                        $distribution = null;
                    }
                }
            }
        }

        if($returnInventoryArrayStartIndex){
            return [$bookedQty,$inventoryArrayStartIndex];
        }
        return intval($bookedQty);
    }

    public function getAvailableQuantity($productid, $startDate = '', $endDate = '', $excludingBookingIds = [], $inventoryArray = null, $inventoryArrayStartIndex = null, $returnInventoryArrayStartIndex = null)
    {

        $product = wc_get_product($productid);
        // nothing to rent for an id that doesn't load as a product (deleted, or a
        // revision/other post id) -- getBookedQty() below assumes it exists
        if(!$product){
            return $returnInventoryArrayStartIndex ? [0, $inventoryArrayStartIndex] : 0;
        }

        $maxQty = $this->getMaxQty($productid);

        if ($startDate === '' || $endDate === '') {
            return intval($maxQty);
        }

        $bookedQty = $this->getBookedQty($productid, $startDate, $endDate, $excludingBookingIds, $inventoryArray, $inventoryArrayStartIndex, $returnInventoryArrayStartIndex);

        $availableQuantity = ($maxQty - $bookedQty);

        if($returnInventoryArrayStartIndex){
            return [$availableQuantity,$inventoryArrayStartIndex];
        }
        return intval($availableQuantity);
    }

    public function getMaxQty($productid){
        $product = wc_get_product($productid);
        // deleted, trashed or non-product ids (e.g. a revision id) have nothing to rent
        if(!$product){
            return 0;
        }
        // the pool's stock: a variation managed by its parent answers with the parent's
        // (it used to compare 'parent' with 'yes' and read as unlimited, review DATA-03)
        $capacity = StockPool::capacity($product);
        $qty = null === $capacity ? 99999 : $capacity;
        /**
         * How many units of a product can be out at once: its stock (for a variation whose
         * stock the parent manages, the parent's), or 99999 when stock is not managed. An add-on that splits the stock (per location, say) answers
         * with the share that applies to the request; nothing in this plugin listens.
         *
         * @param int|null    $qty
         * @param int         $productid
         * @param \WC_Product $product
         */
        return apply_filters('sibooking_max_qty', $qty, (int) $productid, $product);
    }
}
