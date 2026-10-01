<?php

namespace Sibooking\Model;

use Sibooking\Vendor\Carbon\Carbon;
use Sibooking\Vendor\Carbon\CarbonInterval;

/**
 * The rental price for a product over a period: a fixed amount plus the
 * product's daily and hourly rates. An add-on may replace the whole
 * calculation through the `sibooking_calculate_price` filter (pricing rules or
 * price points, say); this class prices on the plain rates only.
 */
class PriceCalculation {

    public function init() {

    }

    /**
     * @param int|string $productid
     * @param string     $startdate Y-m-d or Y-m-d H:i:s
     * @param string     $enddate   Y-m-d or Y-m-d H:i:s
     * @param array      $context   where the price is for, passed through to the filters
     *                              below so an add-on can tell one rental from another:
     *                              `cart_item` (the cart line), `order_item` (an order
     *                              line), `product` (a product carrying dates), `source`
     *                              ('quote', 'day_prices') and `quantity`. Empty for a
     *                              caller that says nothing; nothing in this plugin reads it.
     * @return float|int|string
     */
    public function calculatePrice($productid, $startdate, $enddate, array $context = []) {
        return $this->finish($this->price($productid, $startdate, $enddate, $context), $productid, $startdate, $enddate, $context);
    }

    /**
     * The price, before `sibooking_calculated_price`.
     *
     * @return float|int|string
     */
    private function price($productid, $startdate, $enddate, array $context) {

        $rates = PriceTypes::rates($productid);
        $productPriceArray = [
            'fixed'=>$rates['fixed'],
            'hourly_price'=>$rates['hourly'],
            'daily_price'=>$rates['daily']
        ];

        /**
         * The fixed / hourly / daily rates a rental is priced on, before anything prices
         * it. An add-on may replace them for one rental (a location's own daily rate,
         * say); an add-on pricing engine answering `sibooking_calculate_price` receives
         * the replaced rates. Nothing in this plugin listens.
         *
         * @param array      $rates     fixed / hourly_price / daily_price
         * @param int|string $productid
         * @param string     $startdate
         * @param string     $enddate
         * @param array      $context   see calculatePrice()
         */
        $filtered = apply_filters('sibooking_price_rates', $productPriceArray, $productid, $startdate, $enddate, $context);
        if (is_array($filtered) && array_key_exists('fixed', $filtered) && array_key_exists('hourly_price', $filtered) && array_key_exists('daily_price', $filtered)) {
            $productPriceArray = $filtered;
        }

        /**
         * Lets an add-on price the rental instead of the plain rates.
         *
         * @param float|int|string|null $price     null: no add-on priced it, use the rates below
         * @param int|string            $productid product or variation id
         * @param string                $startdate
         * @param string                $enddate
         * @param array                 $rates     fixed / hourly_price / daily_price as stored on the product
         * @param PriceCalculation      $calc      for the rate arithmetic (calculateRegularPriceRule)
         * @param array                 $context   see calculatePrice()
         */
        $price = apply_filters('sibooking_calculate_price', null, $productid, $startdate, $enddate, $productPriceArray, $this, $context);
        if ($price !== null) {
            return $price;
        }

        $remainingDateInterval = (new Carbon($startdate))->diffAsCarbonInterval(new Carbon($enddate));

        $price = intval($productPriceArray['fixed']);
        if($remainingDateInterval->totalHours > 0){
            $price = $price + $this->calculateRegularPriceRule($remainingDateInterval,$productPriceArray);
        }

        return $price;
    }

    /**
     * `sibooking_calculated_price`: the last word on a rental's price, whichever way it
     * was priced (by another plugin through `sibooking_calculate_price`, or on the plain rates).
     */
    private function finish($price, $productid, $startdate, $enddate, array $context) {
        /**
         * The finished price of one rental (one unit, before quantity). An add-on may
         * adjust it -- a location's uplift or discount, say. Nothing in this plugin
         * listens, so without an add-on the price is returned unchanged.
         *
         * @param float|int|string $price
         * @param int|string       $productid
         * @param string           $startdate
         * @param string           $enddate
         * @param array            $context   see calculatePrice()
         */
        return apply_filters('sibooking_calculated_price', $price, $productid, $startdate, $enddate, $context);
    }

    /**
     * THE price of an order line: $qty units of a product from $start to $end, for a
     * party of $guests. Every line price in the plugin comes from here -- the cart,
     * the session restore, the admin order screen's reprice, the product page's live
     * quote, the add-on's rental extension -- so a guest fee cannot be charged on one
     * path and forgotten on another. LinePriceSourceGuardTest fails on any other
     * calculatePrice() call outside the per-day price calendars.
     *
     * The total is the unit rate times the quantity, less the seats of infants who
     * travel free (Guests::freeInfants(), a discount line). Another plugin answers
     * `sibooking_line_price` with more lines (guest fees, child prices).
     *
     * @param int|string $productId product or variation
     * @param string     $start     Y-m-d H:i:s
     * @param string     $end       Y-m-d H:i:s
     * @param int        $qty       units (seats, for a product whose guests each take a place)
     * @param array      $guests    Model\Guests::normalize() shape, or [] for none
     * @param array      $context   where the line is (see calculatePrice()): the cart line,
     *                              the order line, or 'quote'. Passed to calculatePrice() and
     *                              to `sibooking_line_price`, so a price that depends on the
     *                              line (its location, say) is the same on every path.
     * @return array{unit: float, quantity: int, base: float, total: float, lines: array, guests: array}
     *         unit  = one unit at the rates (what the booking bar's rate lines sum to)
     *         base  = unit x quantity
     *         lines = the extras (free infants, another plugin's fees), each {label, amount, kind}
     *         total = base + the extras: what the line costs
     */
    public function linePrice($productId, $start, $end, $qty = 1, array $guests = [], array $context = []) {
        $qty    = max(1, (int) $qty);
        $unit   = (float) $this->calculatePrice($productId, $start, $end, $context + ['quantity' => $qty]);
        $guests = $guests ? Guests::normalize($guests) : [];
        $result = [
            'unit'     => $unit,
            'quantity' => $qty,
            'base'     => $unit * $qty,
            'total'    => $unit * $qty,
            'lines'    => [],
            'guests'   => $guests,
        ];

        /**
         * Guest fees and anything else a line costs on top of its units.
         *
         * Add to `lines` ({label, amount, kind: fee|discount}) and to `total` together:
         * the lines are what the booking bar and the cart print, the total is what is
         * charged, and they must agree.
         *
         * @param array      $result    see the return value
         * @param int|string $productId
         * @param string     $start
         * @param string     $end
         * @param int        $qty
         * @param array      $guests
         * @param array      $context   see calculatePrice()
         */
        $filtered = apply_filters('sibooking_line_price', $result, $productId, $start, $end, $qty, $guests, $context);
        if (is_array($filtered) && isset($filtered['total'])) {
            $filtered['total'] = (float) $filtered['total'];
            $filtered['lines'] = isset($filtered['lines']) && is_array($filtered['lines']) ? array_values($filtered['lines']) : [];
            $result = array_merge($result, $filtered);
        }
        // infants who take a seat travel free: the last line, after any other plugin's
        return Guests::freeInfants($result, $productId, $guests);
    }

    /**
     * One unit of a line, as WooCommerce prices a cart line (unit x quantity): the
     * line's total over its quantity. Unrounded on purpose -- a mixed-age party of
     * 2 adults at $65 and a child at $35 is a $55 unit; rounding it would move the
     * total by cents.
     */
    public static function averageUnit(array $line) {
        return (float) $line['total'] / max(1, (int) $line['quantity']);
    }

    /**
     * Daily rate for the whole days of the interval, then the hourly rate for
     * what is left. A partial day is rounded up to a day when the product has no
     * hourly rate. The interval is consumed as it is priced.
     *
     * @param CarbonInterval $remainingDateInterval
     * @param array $productPriceArray daily_price / hourly_price
     * @return float|int
     */
    public function calculateRegularPriceRule(&$remainingDateInterval,$productPriceArray) {
        $price = 0;

        // calculate daily price remove from remaining date interval
        if(!empty($productPriceArray['daily_price'])){
            $days = round($remainingDateInterval->totalDays); // get days intersect days - remaining date interval
            // if no hourly price but has partial days (hours) round days up
            if(empty($productPriceArray['hourly_price']) && (floor($remainingDateInterval->totalDays) != $remainingDateInterval->totalDays)){
                $days = ceil($remainingDateInterval->totalDays);
            }
            if($days > 0){
                $price = $price + ($days * $productPriceArray['daily_price']);
                $remainingDateInterval->subDays($days);
            }

        }

        // if remaining hours calculate hourly price remove from remaining date interval
        if(!empty($productPriceArray['hourly_price']) && $remainingDateInterval->totalHours >= 1) {
            $hours = $remainingDateInterval->totalHours; // get hours intersect hours - remaining date interval
            $price = $price + ($hours * $productPriceArray['hourly_price']);
            $remainingDateInterval->subHours($hours);
        }
        return $price;

    }
}
