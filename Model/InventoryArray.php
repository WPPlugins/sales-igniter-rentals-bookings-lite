<?php

namespace Sibooking\Model;

use Sibooking\Vendor\Carbon\Carbon;
use Hybridauth\HttpClient\Util;
use Sibooking\Vendor\League\Period\Period;
use Sibooking\Model\Buffer;
use Sibooking\Model\Bookings;

class InventoryArray {

    public \Sibooking\Model\Bookings $bookings;

    public function init() {

    }

    public function __construct() {
        $this->bookings = new Bookings();
    }

    /**
     * The inventory array for a product, built from the bookings table.
     *
     * The bookings table is the source of truth (2026-09-08). The per-product cached
     * array in postmeta is no longer read: it was maintained by a read-modify-write
     * pipeline with no locking, and two of its writers (cancelReservationQty(), the
     * admin booking edit) corrupted it. Building it from the table with the sweep-line
     * builder costs ~1 ms for 100 bookings and cannot drift.
     *
     * @param int         $product_id
     * @param string|null $startDate         only bookings overlapping [$startDate, $endDate] are loaded when both are given
     * @param string|null $endDate
     * @param array       $exclude_order_id  order ids whose bookings are left out (used when editing an order)
     * @param bool        $fromDatabase      kept for backwards compatibility; the array always comes from the database now
     * @return array
     */
    public function getInventoryArrayForProductId(int $product_id, $startDate=null, $endDate=null, array $exclude_order_id = [], $fromDatabase=false){
        $reservations = $this->bookings->getReservationsForProduct($product_id, $startDate, $endDate, $exclude_order_id);

        return $this->buildInventoryArrayFromReservations($reservations);
    }

    /**
     * How far back the storefront calendars look: bookings that ended (buffer included)
     * more than this many days ago cannot block a date anyone can still pick, and a busy
     * product has years of them. The margin covers a turnover buffer before a new start.
     */
    const CALENDAR_HISTORY_DAYS = 31;

    /**
     * The inventory array a date picker needs: only bookings that end after today minus
     * CALENDAR_HISTORY_DAYS (filter sibooking_calendar_history_days), open-ended into the
     * future. Without the window the product page loaded every booking ever made.
     */
    public function getUpcomingInventoryArrayForProductId(int $product_id, array $exclude_order_id = []){
        $days  = max(1, (int) apply_filters('sibooking_calendar_history_days', self::CALENDAR_HISTORY_DAYS, $product_id));
        $start = wp_date('Y-m-d 00:00:00', time() - $days * DAY_IN_SECONDS);

        return $this->getInventoryArrayForProductId($product_id, $start, '9999-12-31 23:59:59', $exclude_order_id);
    }

    /**
     * Builds a complete inventory array from a list of reservations in one pass,
     * without createOrUpdateInventoryArray / normalizeInventory / compactInventory.
     *
     * Sweep-line: every reservation start or end is a cut on the timeline; between two
     * consecutive cuts the quantity out is constant and equals the sum of the
     * reservations covering that segment (a negative quantity is a cancellation).
     * Adjacent segments with the same quantity and distribution are merged, segments
     * with quantity <= 0 are dropped.
     *
     * The sum is kept as a running total over the sorted starts (+q) and ends (-q), so the
     * whole build is O(n log n). Until 2026-09-24 every segment re-summed every
     * reservation, O(n x cuts): ~1 s for 5,100 bookings of one product, against ~10 ms now.
     *
     * Output is the same shape as the rest of the class: [ 'q', 'd', 's', 'e' ] per
     * non-overlapping interval, sorted by start. InventoryArrayBuildStrategyTest proves
     * it matches the createOrUpdate -> normalize -> compact pipeline exactly.
     *
     * @param array $reservations list of [ 's' => 'Y-m-d H:i', 'e' => 'Y-m-d H:i', 'q' => int, 't' => 'o'|'r'|'m'|'n' ]
     *                            or, for rows taken from an existing inventory array, 'd' => [ type => qty ] instead of 't'
     * @return array
     */
    public function buildInventoryArrayFromReservations(array $reservations): array
    {
        $rows = [];
        foreach ($reservations as $r) {
            $s = strtotime($r['s']);
            $e = strtotime($r['e']);
            if ($s === false || $e === false || $e <= $s) {
                continue;
            }
            $q = (int) $r['q'];
            if (isset($r['d']) && is_array($r['d']) && count($r['d']) > 0) {
                $dist = array_map('intval', $r['d']);
            } else {
                $dist = [(isset($r['t']) ? $r['t'] : 'o') => $q];
            }
            $rows[] = ['s' => $s, 'e' => $e, 'q' => $q, 'd' => $dist];
        }
        if (count($rows) === 0) {
            return [];
        }

        // every start adds its quantity and distribution at s, every end takes them off at
        // e: after applying all changes at a cut, the running totals are exactly the
        // reservations covering the half-open segment [cut, next cut)
        $delta = [];
        foreach ($rows as $row) {
            foreach ([[$row['s'], 1], [$row['e'], -1]] as list($at, $sign)) {
                if (!isset($delta[$at])) {
                    $delta[$at] = ['q' => 0, 'd' => []];
                }
                $delta[$at]['q'] += $sign * $row['q'];
                foreach ($row['d'] as $type => $typeQty) {
                    $delta[$at]['d'][$type] = (isset($delta[$at]['d'][$type]) ? $delta[$at]['d'][$type] : 0) + $sign * $typeQty;
                }
            }
        }
        ksort($delta);
        $cuts = array_keys($delta);

        $out = [];
        $q   = 0;
        $run = [];
        for ($i = 0, $n = count($cuts) - 1; $i < $n; $i++) {
            $from = $cuts[$i];
            $to   = $cuts[$i + 1];
            $q   += $delta[$from]['q'];
            foreach ($delta[$from]['d'] as $type => $change) {
                $run[$type] = (isset($run[$type]) ? $run[$type] : 0) + $change;
            }
            if ($q <= 0) {
                continue;
            }
            $d = array_filter($run, function ($v) { return $v != 0; });
            ksort($d);
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last]['_e'] === $from && $out[$last]['q'] === $q && $out[$last]['d'] === $d) {
                $out[$last]['_e'] = $to;
                continue;
            }
            $out[] = ['q' => $q, 'd' => $d, '_s' => $from, '_e' => $to];
        }

        foreach ($out as $k => $iv) {
            $out[$k] = [
                'q' => $iv['q'],
                'd' => $iv['d'],
                's' => gmdate('Y-m-d H:i', $iv['_s']),
                'e' => gmdate('Y-m-d H:i', $iv['_e']),
            ];
        }

        return $out;
    }

    /**
     * One-call replacement for
     *     createOrUpdateInventoryArray() -> normalizeInventory() -> compactInventory()
     *
     * The existing intervals are already non-overlapping reservations of known quantity
     * and distribution, so they can be fed straight back through the sweep-line builder
     * together with the new reservation. A negative $quantity cancels.
     *
     * @return array the updated, normalized, compacted inventory array
     */
    public function addToInventoryArray($startDateWithTurnover, $endDateWithTurnover, $quantity, array $currentInventory = null, $type = 'o'): array
    {
        $rows = [];
        foreach ((array) $currentInventory as $interval) {
            $rows[] = [
                's' => $interval['s'],
                'e' => $interval['e'],
                'q' => $interval['q'],
                'd' => isset($interval['d']) ? $interval['d'] : ['o' => $interval['q']],
            ];
        }
        $rows[] = ['s' => $startDateWithTurnover, 'e' => $endDateWithTurnover, 'q' => (int) $quantity, 't' => $type];

        return $this->buildInventoryArrayFromReservations($rows);
    }

    /**
     * Widen every interval by the product's turnover buffers.
     *
     * DO NOT call this on the output of getInventoryArrayForProductId(). Those intervals are
     * built from start_with_buffer_datetime / end_with_buffer_datetime, which Model\Buffer
     * already widened when the booking was written, so a second pass double-counts both
     * buffers -- a 2 hour after-buffer freed the unit 4 hours after the rental ended
     * (reported 2026-09-22, fixed in Ajax\Calendar and the add-on's iCal feed).
     *
     * It is only correct for an array built from RAW booking dates. Nothing in the plugin
     * does that today; the method is kept because customisations may.
     */
    public function addBufferToInventoryArray(int $product_id, array $inventoryArray){
        $bufferObj = new Buffer();
        $bufferBefore = $bufferObj->getBufferBefore($product_id);
        $bufferAfter = $bufferObj->getBufferAfter($product_id);

        foreach($inventoryArray as $key=>$inventoryItem){
            $start = new Carbon($inventoryItem['s']);
            $end = new Carbon($inventoryItem['e']);
            if(!empty($bufferBefore['quantity']) && !empty($bufferBefore['type'])){
                // the before-buffer's own unit, not the after-buffer's
                Utility::subCarbonInterval($start,$bufferBefore['quantity'],$bufferBefore['type']);
            }
            $inventoryArray[$key]['s'] = $start->format('Y-m-d H:i');
            if(!empty($bufferAfter['quantity']) && !empty($bufferAfter['type'])){
                Utility::addCarbonInterval($end,$bufferAfter['quantity'],$bufferAfter['type']);
            }
            $inventoryArray[$key]['e'] = $end->format('Y-m-d H:i');
        }

        $inventoryArray = $this->normalizeInventory($inventoryArray);

        return $inventoryArray;

    }

    /**
     * Creates or Updates an Inventory Array field
     *
     * @param $startDateWithTurnover *if exists should be start date use grid
     * @param $endDateWithTurnover *if exists should be end date use grid
     * @param $quantity *can be negative to indicate quantity to cancel
     * @param array $currentInventory *can be empty
     * @param $type *Refers to if is order "o" or rfq "r" or maintenance 'm' or manual 'n'
     * @return array
     */

    public function createOrUpdateInventoryArray($startDateWithTurnover, $endDateWithTurnover, $quantity, array $currentInventory=null, $type="o")
    {
        $quantity = (int) $quantity;
        /** @var array $updatedInventory */
        $updatedInventory = [];
        /** @var Period $newReservationBeingAddedPeriod */
        // Should use start date use grid and end date use grid if exists
        $newReservationBeingAddedPeriod = new Period( $startDateWithTurnover, $endDateWithTurnover );
        /** @var array $currentInventory */

        /**
         * Case if no current inventory just add new reservation to Updated Inventory array
         * (Other cases will not match since no current inventory array exists)
         */
        if ( $currentInventory == null ||
            (is_array($currentInventory) && count( $currentInventory ) === 0 )) {
            /**
             * Inventory is formed from an array like
             * 'q' -> quantity
             * 'd' -> distribution array representing different types of reservations like order "o" or rfq "r"
             * 's' -> start date
             * 'e' -> end date
             * 's'-> 'e' represents the interval where quantity is 'q'
             * we have an array of intervals and we intersect them. The intersection will increase the qty reserved.
             * And the difference will keep the same qty.
             */

            $updatedInventory[] = [
                'q' => $quantity,
                'd' => [$type => $quantity],
                's' => $newReservationBeingAddedPeriod->getStartDate()->format( 'Y-m-d H:i' ),
                'e' => $newReservationBeingAddedPeriod->getEndDate()->format( 'Y-m-d H:i' ),
            ];
        }
        $overlaps = false;

        if(is_array($currentInventory) && count( $currentInventory ) > 0) {
            /** @var array $oldReservationObject */
            foreach ($currentInventory as $oldReservationObject) {

                /** @var Period $oldReservationPeriod */
                $oldReservationPeriod = new Period(
                    $oldReservationObject['s'] . ':00',
                    $oldReservationObject['e'] . ':00'
                );

                if ($oldReservationPeriod->overlaps($newReservationBeingAddedPeriod)) {
                    /**
                     * We first intersect the periods if they overlaps
                     * This means that on the intersected periods the qty will increase
                     */
                    /** @var Period $intersectionPeriod */
                    $intersectionPeriod = $oldReservationPeriod->intersect($newReservationBeingAddedPeriod);

                    /**
                     * example of "d" distribution:
                     * ['o' => 5], ['r' => '3']
                     */

                    // handle case where there is no distribution
                    if(!isset($oldReservationObject['d'])){
                        $oldReservationObject['d'] = ['o' => $oldReservationObject['q']];
                    }

                    $toAddToUpdatedInventoryItem = [
                        'q' => intval($oldReservationObject['q'] + $quantity),
                        'd' => $this->addQtyToDistribution($type, $quantity, $oldReservationObject['d']),
                        's' => $intersectionPeriod->getStartDate()->format('Y-m-d H:i'),
                        'e' => $intersectionPeriod->getEndDate()->format('Y-m-d H:i'),
                    ];

                    /**
                     * If there was already a matching $updatedInventory period, remove it
                     * because it would only contain the new quantity, but we want old + new quantity added together
                     */
                    foreach($updatedInventory as $updatedInventoryKey => $updatedInventoryItem){
                        if($updatedInventoryItem['s'] == $toAddToUpdatedInventoryItem['s'] && $updatedInventoryItem['e'] == $toAddToUpdatedInventoryItem['e']){
                            unset($updatedInventory[$updatedInventoryKey]);
                        }
                    }

                    array_push($updatedInventory, $toAddToUpdatedInventoryItem);

                    /**
                     * Diff period for old reservation where no overlap
                     */
                    if($oldReservationPeriod->overlaps($intersectionPeriod)){
                        $oldReservationDiffPeriods = $oldReservationPeriod->diff($intersectionPeriod);
                        if (count($oldReservationDiffPeriods) > 0) {
                            foreach ($oldReservationDiffPeriods as $oldReservationDiffPeriod) {
                                if(is_null($oldReservationDiffPeriod)){
                                    continue;
                                }
                                // handle case where there is no distribution
                                if(!isset($oldReservationObject['d'])){
                                    $oldReservationObject['d'] = ['o' => $oldReservationObject['q']];
                                }
                                $updatedInventory[] = [
                                    'q' => intval($oldReservationObject['q']),
                                    'd' => $oldReservationObject['d'],
                                    's' => $oldReservationDiffPeriod->getStartDate()->format('Y-m-d H:i'),
                                    'e' => $oldReservationDiffPeriod->getEndDate()->format('Y-m-d H:i'),
                                ];
                            }
                        }
                    }


                    /**
                     * Diff period for new reservation where no overlap
                     */
                    if($newReservationBeingAddedPeriod->overlaps($intersectionPeriod)) {
                        $newReservationDiffPeriods = $newReservationBeingAddedPeriod->diff($intersectionPeriod);
                        if (count($newReservationDiffPeriods) > 0) {
                            foreach ($newReservationDiffPeriods as $newReservationDiffPeriod) {
                                if(is_null($newReservationDiffPeriod)){
                                    continue;
                                }
                                $updatedInventory[] = [
                                    'q' => $quantity,
                                    'd' => [$type => $quantity],
                                    's' => $newReservationDiffPeriod->getStartDate()->format('Y-m-d H:i'),
                                    'e' => $newReservationDiffPeriod->getEndDate()->format('Y-m-d H:i'),
                                ];
                            }
                        }
                        $overlaps = true;
                    }

                    /**
                     * No overlap, add old reservation back to new Updated Inventory Array
                     */
                } else {
                    // handle case where there is no distribution
                    if(!isset($oldReservationObject['d'])){
                        $oldReservationObject['d'] = ['o' => $oldReservationObject['q']];
                    }
                    $updatedInventory[] = [
                        'q' => intval($oldReservationObject['q']),
                        'd' => $oldReservationObject['d'],
                        's' => $oldReservationPeriod->getStartDate()->format('Y-m-d H:i'),
                        'e' => $oldReservationPeriod->getEndDate()->format('Y-m-d H:i'),
                    ];
                }
            }
        }

        /**
         * Case where there is current inventory, but none overlap with new reservation
         * so new reservation was not yet added in
         */
        if ( !$overlaps && is_array($currentInventory) && count( $currentInventory ) > 0) {
            $updatedInventory[] = [
                'q' => $quantity,
                'd' => [$type => $quantity],
                's' => $newReservationBeingAddedPeriod->getStartDate()->format( 'Y-m-d H:i' ),
                'e' => $newReservationBeingAddedPeriod->getEndDate()->format( 'Y-m-d H:i' ),
            ];
        }
        return $updatedInventory;
    }

    /**
     * Adds more quantity to the specified distribution type
     * like 'o', 2, array currentDistributions ['r'=>1,'o'=>2]
     * would increase the 'o' to 4
     *
     * @param $type *like 'o' for order or 'r' for rfq
     * @param $qty *qty to be added
     * @param $currentDistribution
     * @return mixed
     */
    public function addQtyToDistribution($type, $qty, $currentDistributions)
    {
        $updatedDistributions = $currentDistributions;
        $match = false;
        foreach($updatedDistributions as $distributionType => $distributionValue){
            if($type == $distributionType){
                $match = true;
                $updatedDistributions[$distributionType] = intval($distributionValue + $qty);
            }
        }
        if($match == false){
            $updatedDistributions[$type] = intval($qty);
        }
        return $updatedDistributions;
    }

    /**
     * Cancels reservation quantity, but this is actually used for editing a reservation
     *
     * @param $productid
     * @param $qtyToCancel
     * @param $startDateWithTurnover
     * @param $endDateWithTurnover
     * @param $updateBookingsTable
     * @return void
     */
    /**
     * @deprecated 2026-09-08 The bookings table is the source of truth; deleting or
     * updating the booking row is all a cancellation needs. Kept so add-ons calling it
     * keep working: it refreshes the legacy cached copy from the table.
     */
    public function cancelReservationQty($productid, $qtyToCancel, $startDateWithTurnover, $endDateWithTurnover, $updateBookingsTable = false){
        $this->refreshCachedInventoryArray((int) $productid);
    }

    /** @deprecated 2026-09-08 see cancelReservationQty() */
    public function cancelReservationQtyByBookingId($bookingId){
        $booking = $this->bookings->getBookingById($bookingId);
        if(empty($booking)){
            return;
        }
        $this->refreshCachedInventoryArray((int) $booking->product_id);
    }

    /**
     * Legacy accessor. Returns the array built from the bookings table so that callers
     * which read-modify-write the cache (another plugin's rental queue or renewal job)
     * start from the truth rather than from a stale copy.
     */
    public function getCachedInventoryArray($productId){
        return $this->getInventoryArrayForProductId((int) $productId);
    }

    /**
     * Legacy writer. Nothing reads the cached copy any more; it is still written, as
     * plain post meta under the name the old hidden field used, so the value stays
     * inspectable (get_post_meta() and get_field() by name both return it). There is
     * no field behind it now, so the ACF reference row pointing at the old one goes.
     */
    public function updateCachedInventoryArray($productId,$inventoryArray){
        update_post_meta((int) $productId, 'sibooking_inventory_array', $inventoryArray);
        delete_post_meta((int) $productId, '_sibooking_inventory_array');
    }

    /** Rebuild the legacy cached copy from the bookings table. */
    public function refreshCachedInventoryArray(int $productId){
        $this->updateCachedInventoryArray($productId, $this->getInventoryArrayForProductId($productId));
    }

    /**
     * Is needed because we want unique intervals.
     *
     * Also this method deleted 0 quantity or less intervals (in case of qty cancellations)
     *
     * If there are 2 overlapping dates, the quantity for the overlapping period
     * should be the higher of the 2 quantities, the duplicate overlapping period should be removed
     *
     * $updatedInventory =
     * [
     *  's' => '2022-01-01 00:00',
     *  'e' => '2022-01-03 00:00',
     *  'q' => 1
     * ]
     * [
     *  's' => '2022-01-02 00:00',
     *  'e' => '2022-01-04 00:00',
     *  'q' => 2
     * ]
     *
     * example:
     *
     * Jan 1 - 3 quantity 1
     * Jan 2 - 4 quantity 2
     *
     * should return:
     *
     * Jan 1 - 2 quantity 1
     * Jan 2 - 4 quantity 3
     *
     * @param array $updatedInventory
     *
     * @return array
     */
    public function normalizeInventory($updatedInventory)
    {
        /**
         * first we sort the dates by start and end
         */
        usort($updatedInventory, function ($aVal, $bVal) {
            $diff = strtotime($aVal['s'] . ':00') - strtotime($bVal['s'] . ':00');
            if ($diff !== 0) {
                return $diff;
            } else {
                return strtotime($aVal['e'] . ':00') - strtotime($bVal['e'] . ':00');
            }
        });
        $overlaps = false;
        /**
         * we search for 2 intersecting dates we create the intervals and we exclude them.
         * The idea is to have unique intervals
         * For example we have start-> 9 end-> 13 and start->9 and end->11.
         * the intersection will give start->9 end->11 and start->11 end->13 2 unique intervals
         */
        $keyDel = -1;
        // one pass resolves at most one overlapping pair, so the ceiling has to grow
        // with the number of intervals or large inventories stop half normalized
        $iterationLimit = max(20, count($updatedInventory) * 20); // Limit to prevent infinite recursion
        $iterations = 0;

        do {
            // both are answers about this pass only; leaving the previous pass's
            // values in place re-deletes intervals that are still in use
            $overlaps = false;
            $keyDel   = -1;

            for ($date1key = 0, $jValMax = count($updatedInventory); $date1key < $jValMax - 1; $date1key++) {
                for ($date2key = $date1key + 1, $iValMax = count($updatedInventory); $date2key < $iValMax; $date2key++) {
                    if ($updatedInventory[$date1key]['q'] <= 0) {
                        $keyDel = $date1key;
                        break;
                    }
                    if ($updatedInventory[$date2key]['q'] <= 0) {
                        $keyDel = $date2key;
                        break;
                    }
                    /** @var Period $reservationPeriod */
                    $date1Period = new Period(
                        $updatedInventory[$date1key]['s'] . ':00',
                        $updatedInventory[$date1key]['e'] . ':00'
                    );
                    /** @var Period $reservationPeriod */
                    $date2Period = new Period(
                        $updatedInventory[$date2key]['s'] . ':00',
                        $updatedInventory[$date2key]['e'] . ':00'
                    );

                    $qtyDate1 = $updatedInventory[$date1key]['q'];
                    $qtyDate2 = $updatedInventory[$date2key]['q'];
                    if ($date1Period->overlaps($date2Period)) {

                        /** @var Period $intersectionPeriod */
                        $intersectionPeriod = $date1Period->intersect($date2Period);


                        $updatedInventory[] = [
                            'q' => max($qtyDate1, $qtyDate2),
                            'd' => $updatedInventory[$date1key]['d'],
                            's' => $intersectionPeriod->getStartDate()->format('Y-m-d H:i'),
                            'e' => $intersectionPeriod->getEndDate()->format('Y-m-d H:i'),
                        ];

                        /**
                         * We make the difference of the periods for the non overlapping ones
                         * The reserved qtys will be the same
                         */
                        $diffPeriodArray = $date1Period->diff($date2Period);
                        /** @var Period|null $diffPeriod */
                        foreach ($diffPeriodArray as $diffPeriod) {
                            /**
                             * Period::diff() pads its result with nulls: [null, null] when the two
                             * periods are identical and [Period, null] when they share a boundary.
                             * Those slots have no leftover range to record, the intersection
                             * segment appended above already covers the whole span.
                             */
                            if (!$diffPeriod instanceof Period) {
                                continue;
                            }
                            $qtyDate1 = $updatedInventory[$date2key]['q'];
                            if ($date1Period->overlaps($diffPeriod)) {
                                $qtyDate1 = $updatedInventory[$date1key]['q'];
                            }
                            $updatedInventory[] = [
                                'q' => $qtyDate1,
                                'd' => $updatedInventory[$date1key]['d'],
                                's' => $diffPeriod->getStartDate()->format('Y-m-d H:i'),
                                'e' => $diffPeriod->getEndDate()->format('Y-m-d H:i'),
                            ];
                        }
                        $overlaps = true;
                        break;
                    }
                }
                if ($overlaps || $keyDel !== -1) {
                    break;
                }
            }

            // If there is overlap we remove the original periods since we already added new intersecting and diff periods
            if ($overlaps) {
                unset($updatedInventory[$date1key]);
                unset($updatedInventory[$date2key]);
            }
            if ($keyDel !== -1) {
                unset($updatedInventory[$keyDel]);
            }

            /**
             * The loops above walk the array by position, so the holes the unsets
             * leave behind have to be closed before the next pass reads it.
             */
            $updatedInventory = array_values($updatedInventory);

            // a lone cancelled interval is never reached by the pairwise loops above
            if (count($updatedInventory) === 1 && $updatedInventory[0]['q'] <= 0) {
                unset($updatedInventory[0]);
            }

            $iterations++;
            if ($iterations >= $iterationLimit) {
                // a safety valve that should never fire; worth a line in WooCommerce > Status > Logs when it does
                if ( function_exists( 'wc_get_logger' ) ) {
                    wc_get_logger()->warning( 'Infinite loop detected in normalizeInventory', [ 'source' => 'sibooking' ] );
                }
                break;
            }
        }  while ($overlaps || $keyDel !== -1);

        return $updatedInventory;
    }

    /**
     * Is a merger function but only if qtys are the same
     * compact like 3-7 7-9 became 3-9 but only if the qty is the same
     *
     * @param array $updatedInventory
     *
     * @return array
     */
    public function compactInventory($updatedInventory)
    {
        /**
         * first we sort the dates by start and end
         */
        usort($updatedInventory, function ($aVal, $bVal) {
            $diff = strtotime($aVal['s'] . ':00') - strtotime($bVal['s'] . ':00');
            if ($diff !== 0) {
                return $diff;
            } else {
                return strtotime($aVal['e'] . ':00') - strtotime($bVal['e'] . ':00');
            }
        });
        $overlaps = false;

        for ($date1key = 0, $jValMax = count($updatedInventory); $date1key < $jValMax - 1; $date1key++) {
            for ($date2key = $date1key + 1, $iValMax = count($updatedInventory); $date2key < $iValMax; $date2key++) {

                /** @var Period $reservationPeriod */
                $reservationPeriodStart = new Period(
                    $updatedInventory[$date1key]['s'] . ':00',
                    $updatedInventory[$date1key]['e'] . ':00'
                );
                /** @var Period $reservationPeriod */
                $reservationPeriodEnd = new Period(
                    $updatedInventory[$date2key]['s'] . ':00',
                    $updatedInventory[$date2key]['e'] . ':00'
                );

                if ($updatedInventory[$date2key]['q'] === $updatedInventory[$date1key]['q'] && $reservationPeriodStart->abuts($reservationPeriodEnd)) {
                    $reservationPeriodEnd = $reservationPeriodStart->merge($reservationPeriodEnd);
                    $updatedInventory[] = [
                        'q' => $updatedInventory[$date2key]['q'],
                        'd' => $updatedInventory[$date2key]['d'],
                        's' => $reservationPeriodEnd->getStartDate()->format('Y-m-d H:i'),
                        'e' => $reservationPeriodEnd->getEndDate()->format('Y-m-d H:i'),
                    ];
                    $overlaps = true;
                    break;
                }
            }
            if ($overlaps) {
                break;
            }
        }

        if ($overlaps) {
            unset($updatedInventory[$date1key]);
            unset($updatedInventory[$date2key]);
            $updatedInventory = $this->compactInventory($updatedInventory);
        }
        return $updatedInventory;
    }

}
