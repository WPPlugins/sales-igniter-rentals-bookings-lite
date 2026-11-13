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
        if (Pricing\Unified::enabled($productid)) {
            return $this->finish($this->unifiedUnit($productid, $startdate, $enddate, $context), $productid, $startdate, $enddate, $context);
        }
        return $this->finish($this->price($productid, $startdate, $enddate, $context), $productid, $startdate, $enddate, $context);
    }

    /**
     * The price, before `sibooking_calculated_price`: the legacy pricing code.
     *
     * @deprecated use the unified engine; kept for debugging client price complaints. Runs only while "Use legacy pricing (deprecated)" is on (Model\Pricing\Unified::legacy()).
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

        $price = self::fixedFee($productPriceArray['fixed'] ?? null);
        if($remainingDateInterval->totalHours > 0){
            $price = $price + $this->calculateRegularPriceRule($remainingDateInterval,$productPriceArray);
        }

        return $price;
    }

    /**
     * The fixed fee as an amount, cents and all: a fee of 25.50 is 25.50. Until 1.0.26 the
     * legacy path read it with intval() and a 25.50 fee charged 25. Nothing else changes: a
     * blank fee (null, '', never saved) is 0, and a value that is not a plain number reads as
     * the number it starts with, as intval() read it, now with its decimals.
     *
     * @param mixed $value the `fixed` rate
     * @return float|int
     * @deprecated legacy pricing: use the unified engine; kept for debugging client price complaints. Runs only while "Use legacy pricing (deprecated)" is on (Model\Pricing\Unified::legacy()).
     */
    private static function fixedFee($value) {
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        $value = is_scalar($value) ? trim((string) $value) : '';
        if (is_numeric($value)) {
            return (float) $value;
        }
        return preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)/', $value, $m) ? (float) $m[0] : 0;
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
     * @return array{unit: float, quantity: int, line_quantity: int, base: float, total: float, lines: array, guests: array}
     *         unit          = one unit at the rates (what the booking bar's rate lines sum to)
     *         quantity      = the units the price is for: $qty, or 1 when one price is for the
     *                         whole party (a group price, engine R56)
     *         line_quantity = $qty: the units the line holds, which WooCommerce multiplies its unit
     *                         price by (averageUnit())
     *         base          = unit x quantity
     *         lines         = the extras (free infants, another plugin's fees), each {label, amount, kind}
     *         total         = base + the extras: what the line costs
     */
    public function linePrice($productId, $start, $end, $qty = 1, array $guests = [], array $context = []) {
        $qty    = max(1, (int) $qty);
        $engine = Pricing\Unified::enabled($productId);
        if ($engine) {
            [$result, $engine] = $this->unifiedLine($productId, $start, $end, $qty, $guests ? Guests::normalize($guests) : [], $context);
            // the units the line holds, whatever the price was for (a group price is for one unit, the party)
            $result['line_quantity'] = $qty;
            $filtered = apply_filters('sibooking_line_price', $result, $productId, $start, $end, $qty, $result['guests'], $context);
            if (is_array($filtered) && isset($filtered['total'])) {
                $filtered['total'] = (float) $filtered['total'];
                $filtered['lines'] = isset($filtered['lines']) && is_array($filtered['lines']) ? array_values($filtered['lines']) : [];
                $result = array_merge($result, $filtered);
            }
            // the engine priced the party (free infants included); an override price did not
            return $engine ? $result : Guests::freeInfants($result, $productId, $result['guests']);
        }
        $unit   = (float) $this->calculatePrice($productId, $start, $end, $context + ['quantity' => $qty]);
        $guests = $guests ? Guests::normalize($guests) : [];
        $result = [
            'unit'          => $unit,
            'quantity'      => $qty,
            'line_quantity' => $qty,
            'base'          => $unit * $qty,
            'total'         => $unit * $qty,
            'lines'         => [],
            'guests'        => $guests,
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
     * The rate hooks every price runs before the engine (unified pricing): the plain rates after
     * `sibooking_price_rates` (null = unchanged) and an override from `sibooking_calculate_price`
     * (null = none; a fixed departure's own price answers here).
     *
     * @return array{0: ?array, 1: mixed}
     */
    private function unifiedHooks($productid, $startdate, $enddate, array $context) {
        $rates = PriceTypes::rates($productid);
        $productPriceArray = ['fixed' => $rates['fixed'], 'hourly_price' => $rates['hourly'], 'daily_price' => $rates['daily']];
        /** This filter is documented in price() above. */
        $filtered = apply_filters('sibooking_price_rates', $productPriceArray, $productid, $startdate, $enddate, $context);
        $changed  = is_array($filtered) && array_key_exists('fixed', $filtered) && array_key_exists('hourly_price', $filtered) && array_key_exists('daily_price', $filtered) && $filtered != $productPriceArray ? $filtered : null;
        /** This filter is documented in price() above. */
        $override = apply_filters('sibooking_calculate_price', null, $productid, $startdate, $enddate, $changed ?? $productPriceArray, $this, $context);
        return [$changed, $override];
    }

    /**
     * One unit's price from the bundled engine (unified pricing), before `sibooking_calculated_price`.
     *
     * @return float|int|string
     * @throws \RuntimeException when the engine has no price (Model\PricingGuard turns it into a notice)
     */
    private function unifiedUnit($productid, $startdate, $enddate, array $context) {
        [$rates, $override] = $this->unifiedHooks($productid, $startdate, $enddate, $context);
        if (null !== $override) {
            return $override;
        }
        $request = Pricing\Unified::request($productid, $startdate, $enddate, 1, [], $context, $rates);
        $result  = Pricing\Unified::price($request, $context);
        if (! $result->ok) {
            // escaped like the plugin's other exceptions (Plugin Check: ExceptionNotEscaped)
            throw new \RuntimeException(esc_html(Pricing\Unified::failureMessage($result)));
        }
        return Pricing\Unified::major($result->total, $result->decimals);
    }

    /**
     * linePrice() from the bundled engine (unified pricing): unit = one unit's lines after
     * `sibooking_calculated_price`, lines = what the line adds (guest fees, free infants, a
     * one-way fee, rounding), total = the engine's total plus the filter's change per unit.
     * Also `engine`: the engine's answer, for the line's price snapshot.
     *
     * A line with a party is charged exactly what its guests cost: the engine's rounding line
     * (SPEC R21: total = a unit rounded to the cent x the quantity) is left out, because
     * WooCommerce carries the unrounded average unit (averageUnit()) and multiplies it back to
     * the exact total. 2 adults at $45 and a child at $25 are $115.00, not 3 x $38.33 = $114.99
     * (the owner 2026-10-15, tours; it reverses unified-pricing decision 8 for parties). The engine's
     * answer (the snapshot) keeps its own rounding.
     *
     * @return array{0: array, 1: bool} the line, and whether the engine priced it (false: an override price)
     */
    private function unifiedLine($productId, $start, $end, $qty, array $guests, array $context) {
        $context += ['quantity' => $qty];
        [$rates, $override] = $this->unifiedHooks($productId, $start, $end, $context);
        if (null !== $override) {
            $unit = (float) $this->finish($override, $productId, $start, $end, $context);
            return [['unit' => $unit, 'quantity' => $qty, 'base' => $unit * $qty, 'total' => $unit * $qty, 'lines' => [], 'guests' => $guests], false];
        }
        $request = Pricing\Unified::request($productId, $start, $end, $qty, $guests, $context, $rates);
        $result  = Pricing\Unified::price($request, $context);
        if (! $result->ok) {
            // escaped like the plugin's other exceptions (Plugin Check: ExceptionNotEscaped)
            throw new \RuntimeException(esc_html(Pricing\Unified::failureMessage($result)));
        }
        $dec = $result->decimals;
        [$unitLines, $lineLines] = Pricing\Unified::split($result);
        $engineUnit = Pricing\Unified::major(array_sum(array_map(static function ($l) { return (int) $l->unitAmount; }, $unitLines)), $dec);
        $unit  = (float) $this->finish($engineUnit, $productId, $start, $end, $context);
        $units = max(1, $result->quantity);
        $lines = [];
        $unrounded = 0;
        foreach ($lineLines as $l) {
            if ('rounding' === $l->code && $guests) {
                $unrounded += (int) $l->amount;
                continue;
            }
            $amount  = round(Pricing\Unified::major($l->amount, $dec), $dec);
            // sibooking_price_line_label: documented in Model\Pricing\Unified::breakdownLines()
            $label   = (string) apply_filters('sibooking_price_line_label', Pricing\Unified::label($l), $l->toArray(), (int) $productId);
            $lines[] = ['label' => $label, 'amount' => $amount, 'kind' => $amount < 0 ? 'discount' : 'fee', 'code' => $l->code];
        }
        return [[
            'unit'     => $unit,
            'quantity' => $units,
            'base'     => $unit * $units,
            'total'    => Pricing\Unified::major($result->total - $unrounded, $dec) + ($unit - $engineUnit) * $units,
            'lines'    => $lines,
            'guests'   => $guests,
            'engine'   => $result,
        ], true];
    }

    /**
     * One unit of a line, as WooCommerce prices a cart line (unit x quantity): the
     * line's total over the units the line holds (`line_quantity`, else `quantity`).
     * Unrounded on purpose -- a mixed-age party of 2 adults at $65 and a child at $35
     * is a $55 unit; rounding it would move the total by cents.
     *
     * A price for the whole party (a group price: the engine prices the party as one
     * unit, quantity 1) is spread over the line's seats: 6 guests booked privately for
     * $320 are a $53.33... unit, x 6 = $320.00. Divided by the price's own quantity it
     * was a $320 unit, and WooCommerce charged 6 x $320 = $1,920 (Regular 1.0.80).
     */
    public static function averageUnit(array $line) {
        $units = isset($line['line_quantity']) ? (int) $line['line_quantity'] : (int) $line['quantity'];
        return (float) $line['total'] / max(1, $units);
    }

    /**
     * Daily rate for the whole days of the interval, then the hourly rate for
     * what is left, a part hour pro rata. A partial day is rounded up to a day when
     * the product has no hourly rate; what is left under an hour is not charged. The
     * interval is consumed as it is priced.
     *
     * @param CarbonInterval $remainingDateInterval
     * @param array $productPriceArray daily_price / hourly_price
     * @return float|int
     * @deprecated legacy pricing: use the unified engine; kept for debugging client price complaints. Runs only while "Use legacy pricing (deprecated)" is on (Model\Pricing\Unified::legacy()).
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
            // the hourly rate for exactly what is left, a part hour pro rata (1.5 hours at 20 is 30),
            // as the booking bar's "1.5 hours x 20" line (Ajax\Price) has always shown it
            $hours = $remainingDateInterval->totalHours; // get hours intersect hours - remaining date interval
            $price = $price + ($hours * $productPriceArray['hourly_price']);
            self::consumeHours($remainingDateInterval, $hours);
        }
        return $price;

    }

    /**
     * Take $hours off an interval being priced. CarbonInterval::subHours() throws on a
     * fraction ("This type of data cannot be added/subtracted"), so until 1.0.12 every rental
     * priced on an hourly rate with a part hour left over -- 1.5 hours, or a day and 2.5
     * hours -- failed to price and add-to-cart answered 500. Taken off to the second.
     *
     * @param CarbonInterval $interval changed in place
     * @param float|int      $hours
     * @deprecated legacy pricing: use the unified engine; kept for debugging client price complaints. Runs only while "Use legacy pricing (deprecated)" is on (Model\Pricing\Unified::legacy()).
     */
    public static function consumeHours(CarbonInterval $interval, $hours) {
        $interval->subSeconds((int) round((float) $hours * 3600));
    }
}
