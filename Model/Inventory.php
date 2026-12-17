<?php

namespace Sibooking\Model;

use Sibooking\Vendor\Carbon\Carbon;
use Sibooking\Vendor\Carbon\CarbonPeriod;
use Sibooking\Vendor\League\Period\Period;
use Sibooking\Model\CalendarConfig;

class Inventory
{
    /**
     * The capacity of a product that does not manage its stock (review finding AVAIL-05: it was
     * spelt 99999, 100000 and null in different places). Compare with Api::isUnlimited().
     */
    const UNLIMITED = 99999;


    public CalendarConfig $calendarConfig;

    public function init()
    {

    }

    public function __construct(){
        $this->calendarConfig = new CalendarConfig();
    }

    /**
     * The days an interval list books from the store's opening to its closing time, with the
     * quantity out on each: [ [ 'date' => 'Y-m-d', 'quantity' => q ], ... ]. The calendar then
     * keeps the days the stock cannot cover the customer's quantity on (removeQuantityBelow()).
     *
     * The list is walked in order (InventoryArray builds it sorted by start):
     *  - an interval that starts after the store opens counts from the next day at 00:00, and
     *    only if that is before its end (firstFullDay());
     *  - from there every day the interval reaches the store's close time on is booked; when it
     *    stops short of the close time and the next interval abuts it, the walk carries on into
     *    that one, so a day split across intervals still counts (walkBookedRun());
     *  - a day's quantity is the lower of the run's and the interval's own when the previous
     *    interval also ended on that day, otherwise the interval's own (runQuantity()).
     *
     * @param int        $product_id
     * @param array|null $inventoryArray the product's interval list; null reads it
     * @return array
     */
    public function getFullyBookedDays(int $product_id, ?array $inventoryArray = null): array
    {
        if ($inventoryArray === null) {
            $inventoryArray = (new InventoryArray())->getInventoryArrayForProductId($product_id);
        }
        $open  = $this->hourAndMinute($this->calendarConfig->getStoreOpenTime());
        $close = $this->hourAndMinute($this->calendarConfig->getStoreCloseTime());

        $days = [];
        for ($i = 0; $i < count($inventoryArray); $i++) {
            $start = $this->firstFullDay($inventoryArray[$i], $open);
            if ($start !== null) {
                $i = $this->walkBookedRun($inventoryArray, $i, $start, $close, $days);
            }
        }
        return $days;
    }

    /** "09:30" -> [ '09', '30' ]: setTime() has always been handed the strings. */
    private function hourAndMinute($time): array
    {
        return [explode(':', $time)[0], explode(':', $time)[1]];
    }

    /**
     * Where an interval's first full day starts: its own start when that is not after the
     * store's opening time, else the next day at 00:00 -- or null when that is not before
     * the interval's end (the interval books no full day).
     */
    private function firstFullDay($interval, array $open): ?Carbon
    {
        $start = new Carbon($interval['s'], 'UTC');
        $opening = (new Carbon($interval['s'], 'UTC'))->setTime($open[0], $open[1]);
        if (!$start->greaterThan($opening)) {
            return $start;
        }
        $nextDay = $start->copy()->addDay()->setTime(0, 0);
        return $nextDay < new Carbon($interval['e'], 'UTC') ? $nextDay : null;
    }

    /**
     * Records each day from $start on which interval $i reaches the store's close time, and
     * carries on into the next interval while it abuts. Returns the index of the last
     * interval the run used, so the caller resumes after it.
     */
    private function walkBookedRun(array $intervals, int $i, Carbon $start, array $close, array &$days): int
    {
        $end = new Carbon($intervals[$i]['e'], 'UTC');
        $quantity = $intervals[$i]['q'];
        while ($start < $end) {
            if ($end >= $start->copy()->setTime($close[0], $close[1])) {
                $quantity = $this->runQuantity($intervals, $i, $start, $quantity);
                $days[] = ['date' => $start->format('Y-m-d'), 'quantity' => $quantity];
                $start->addDay();
                continue;
            }
            if (!$this->nextIntervalAbuts($intervals, $i)) {
                break;
            }
            $quantity = $this->runQuantity($intervals, $i, $start, $quantity);
            $i++;
            $start = new Carbon($intervals[$i]['s']);
            $end = new Carbon($intervals[$i]['e']);
        }
        return $i;
    }

    /**
     * The quantity for the day being recorded: the lower of the run's and interval $i's when
     * the previous interval also ended on that day, else interval $i's own; the first interval
     * of the list keeps the run's.
     */
    private function runQuantity(array $intervals, int $i, Carbon $day, $quantity)
    {
        if (!isset($intervals[$i - 1]['e'])) {
            return $quantity;
        }
        $previousEnd = new Carbon($intervals[$i - 1]['e']);
        if ($previousEnd->format('Y-m-d') == $day->format('Y-m-d')) {
            return min($quantity, $intervals[$i]['q']);
        }
        return $intervals[$i]['q'];
    }

    /**
     * Whether interval $i + 1 follows interval $i within a minute. Kept as it was:
     * `end - nextStart <= 60` is also true for a gap of any length, so after an interval that
     * stops short of the close time the next one is always walked as a continuation and loses
     * its late-start rule (messy-functions.md, "Bugs found"; InventoryFullyBookedDaysTest).
     */
    private function nextIntervalAbuts(array $intervals, int $i): bool
    {
        if ($i >= count($intervals) - 1) {
            return false;
        }
        return strtotime($intervals[$i]['e']) - strtotime($intervals[$i + 1]['s']) <= 60;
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

    /**
     * The most units out at any moment inside [$startDate, $endDate): the peak, not a sum, because
     * a rental is refused if there is any instant during it when nothing is free.
     *
     * Without both dates it answers the product's stock, intval()-ed. The intervals read are
     * $inventoryArray when given (a caller checking many windows loads the list once), else the
     * bookings table's for the window. $inventoryArrayStartIndex skips the intervals before it (a
     * resume hint); with $returnInventoryArrayStartIndex the answer is [ peak, the index of the
     * first interval that overlaps ], counted in the list after that skip (array_slice() re-keys),
     * or the index given when none overlaps.
     *
     * A window that cannot be read (one that ends before it starts) counts as fully booked and is
     * logged (ERR-02); the catch used to name \LogicException, which League Period's exception is
     * not, so such a window threw instead (messy-functions.md, "Bugs found" #3).
     *
     * @return int|array|null
     */
    public function getBookedQty($productid, $startDate = '', $endDate = '', $excludingBookingIds = [], $inventoryArray = null, $inventoryArrayStartIndex = null, $returnInventoryArrayStartIndex = null){
        // The product's stock is only the answer without dates or for a window that cannot be
        // read, so the product is loaded only then: a calendar or a tour checks hundreds of
        // windows in a row, and loading the product for each was most of their time (~1,500
        // product loads on a daily tour's page, speed audit 2026-11-12).
        if ($startDate === '' || $endDate === '') {
            return intval(self::stockOf($productid));
        }
        try {
            $window = new Period($startDate, $endDate);
        } catch (\Throwable $e) {
            Log::warning('An availability window could not be read; it counts as fully booked', [
                'product_id' => (int) $productid,
                'start'      => (string) $startDate,
                'end'        => (string) $endDate,
                'error'      => $e->getMessage(),
            ]);
            return self::stockOf($productid);
        }

        $intervals = $inventoryArray ?? (new InventoryArray())->getInventoryArrayForProductId($productid, $startDate, $endDate, $excludingBookingIds);
        if ($inventoryArrayStartIndex) {
            $intervals = array_slice($intervals, $inventoryArrayStartIndex);
        }
        [$bookedQty, $firstMatch] = $this->peakBookedIn($intervals, $window);
        if ($firstMatch !== null) {
            $inventoryArrayStartIndex = $firstMatch;
        }

        if ($returnInventoryArrayStartIndex) {
            return [$bookedQty, $inventoryArrayStartIndex];
        }
        return intval($bookedQty);
    }

    /**
     * getBookedQty()'s answer when it has no window to measure: the product's stock. A booking
     * row can outlive its product (deleted since): nothing of it is left to rent, as getMaxQty()
     * says.
     *
     * @param int|string $productid
     * @return int|float|null
     */
    private static function stockOf($productid) {
        $product = wc_get_product($productid);
        return $product ? $product->get_stock_quantity() : 0;
    }

    /**
     * The highest quantity among the intervals that overlap (or equal) $window, and the key of the
     * first one that does (null when none does).
     *
     * @param array  $intervals 's' / 'e' as Y-m-d H:i, 'q'
     * @param Period $window
     * @return array [ int peak, int|string|null first key ]
     */
    private function peakBookedIn($intervals, Period $window): array
    {
        $peak = 0;
        $firstKey = null;
        foreach ($intervals as $key => $interval) {
            $period = new Period($interval['s'] . ':00', $interval['e'] . ':00');
            if (!$period->overlaps($window) && !$period->equals($window)) {
                continue;
            }
            if ($firstKey === null) {
                $firstKey = $key;
            }
            $peak = max($peak, (int) $interval['q']);
        }
        return [$peak, $firstKey];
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

        // a kit's container is free for as many kits as its parts are (Model\KitHolds), whatever
        // stock it has itself: a bundle with no stock of its own was "99999 free" while its rooms were out
        if ( null === $inventoryArray && KitTypes::isContainer( $product ) ) {
            $kits = KitHolds::freeKits( $product, $startDate, $endDate, (array) $excludingBookingIds );
            if ( null !== $kits ) {
                $availableQuantity = min( $availableQuantity, $kits );
            }
        }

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
        $qty = null === $capacity ? self::UNLIMITED : $capacity;
        /**
         * How many units of a product can be out at once: its stock (for a variation whose
         * stock the parent manages, the parent's), or Inventory::UNLIMITED (99999) when stock is not managed. An add-on that splits the stock (per location, say) answers
         * with the share that applies to the request; nothing in this plugin listens.
         *
         * @since 1.0.9
         *
         * @param int|null    $qty
         * @param int         $productid
         * @param \WC_Product $product
         */
        return apply_filters('sibooking_max_qty', $qty, (int) $productid, $product);
    }
}
