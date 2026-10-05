<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Rates\Cover;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Rates\CoverItem;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Rates\Point;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Rates\RateTable;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Line;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Money;
use Sibooking\Vendor\SalesIgniter\RentalPricing\PriceError;
use Sibooking\Vendor\SalesIgniter\RentalPricing\PricingConfig;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\Bands;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\ProRata;

/**
 * Prices a length with one rate table (SPEC R6–R9, R12, R20), for one unit:
 *
 *  - quantity bands select the points (Pro);
 *  - day and night windows ignore points shorter than a day when the table has a point of
 *    a day or more (a night costs one day's rate, R20);
 *  - cheapest cover (with one add-on run and the optional billing increment), or pro-rata
 *    when the product's mode says so (Pro).
 *
 * The cover's components become lines whose minor amounts add up to the rounded total.
 */
final class TablePricer
{
    public function __construct(
        private readonly PricingConfig $config,
        private readonly Timeline $timeline,
        private readonly int $quantity,
        private readonly int $decimals,
    ) {
    }

    /** @return list<Point> */
    public function points(RateTable $t): array
    {
        if ($t->hasBands() && class_exists(Bands::class)) {
            $t = Bands::select($t, $this->quantity);
        }
        $pts = $t->points;
        if (!$this->timeline->isTime()) {
            $long = array_values(array_filter($pts, static fn (Point $p): bool => $p->minutes() >= 1440));
            if ($long !== []) {
                $pts = $long;
            }
        }
        return $pts;
    }

    public function usable(RateTable $t): bool
    {
        return $this->points($t) !== [];
    }

    /**
     * @param array<string,mixed> $params added to every line (the table's source)
     * @return Priced|string a PriceError code when it cannot be priced
     */
    public function price(RateTable $t, int $minutes, string $kind, string $prefix, array $params): Priced|string
    {
        if ($minutes <= 0) {
            return Priced::zero();
        }
        $pts = $this->points($t);
        if ($pts === []) {
            return PriceError::NO_RATES;
        }
        if ($this->config->mode === PricingConfig::MODE_PRORATA && class_exists(ProRata::class)) {
            return $this->prorata($pts, $minutes, $kind, $prefix, $params);
        }

        $items = [];
        foreach ($pts as $p) {
            $items[] = new CoverItem(
                $p->minutes(),
                $p->amount,
                $p->hasAddon() ? $p->addonPeriod->minutes() : 0,
                $p->hasAddon() ? (int) $p->addonAmount : 0,
                $p->period->toString(),
                $p->hasAddon() ? $p->addonPeriod->toString() : '',
            );
        }
        $inc = $this->config->billingIncrement;
        if ($inc !== null) {
            $im = $inc->minutes();
            $shortest = (new RateTable($pts))->shortest();
            if ($shortest !== null && $im < $shortest->minutes() && ($this->timeline->isTime() || $im % 1440 === 0)) {
                [$q, $rem] = Num::divMod($shortest->amount, $im, $shortest->minutes());
                // rounded UP to 4 decimals, so whole periods are always charged as the point itself
                $items[] = new CoverItem($im, $q + ($rem > 0 ? 1 : 0), 0, 0, $inc->toString(), '', true);
            }
        }
        $cover = Cover::cheapest($items, $minutes);
        if ($cover === null) {
            return PriceError::WINDOW_TOO_LONG;
        }

        $parts = [];
        foreach ($cover['mains'] as $k => $count) {
            $parts[] = ['item' => $items[$k], 'count' => $count, 'addon' => false];
        }
        if ($cover['addonItem'] !== null && $cover['addonCount'] > 0) {
            $parts[] = ['item' => $items[$cover['addonItem']], 'count' => $cover['addonCount'], 'addon' => true];
        }
        usort($parts, static fn (array $a, array $b): int => [$a['addon'], $b['item']->minutes, $a['item']->increment] <=> [$b['addon'], $a['item']->minutes, $b['item']->increment]);
        $fine = array_map(static fn (array $p): int => $p['count'] * ($p['addon'] ? $p['item']->addonAmount : $p['item']->amount), $parts);
        $minor = Money::roundParts($fine, $this->decimals);
        $lines = [];
        foreach ($parts as $i => $p) {
            $it = $p['item'];
            $amount = $p['addon'] ? $it->addonAmount : $it->amount;
            $period = $p['addon'] ? $it->addonLabel : $it->label;
            $code = $p['addon'] ? 'addon' : ($it->increment ? 'increment' : 'rate');
            $key = $prefix . '.' . ($p['addon'] ? 'addon' : ($it->increment ? 'increment' : 'point'));
            $lp = $params + ['period' => $period, 'count' => $p['count'], 'amount' => Decimal::format($amount)];
            if ($p['addon']) {
                $lp['after'] = $it->label;
            }
            $lines[] = new Line($code, $kind, $key, $lp, $minor[$i], $minor[$i], ['count' => $p['count'], 'unit' => $period, 'rate' => Decimal::format($amount)]);
        }
        return new Priced(array_sum($minor), $lines);
    }

    /** @param list<Point> $pts */
    private function prorata(array $pts, int $minutes, string $kind, string $prefix, array $params): Priced
    {
        $r = ProRata::price($pts, $minutes);
        if ($r === null) {
            return Priced::zero();
        }
        $ref = $r['ref'];
        $minor = Decimal::fineToMinor($r['fine'], $this->decimals);
        $count = round($minutes / $ref->minutes(), 4);
        $lp = $params + ['period' => $ref->period->toString(), 'amount' => Decimal::format($ref->amount), 'length' => $minutes, 'count' => $count];
        if ($r['capped'] && $r['cap'] !== null) {
            $lp['cappedAt'] = $r['cap']->period->toString();
        }
        return new Priced($minor, [new Line('prorata', $kind, $prefix . '.prorata', $lp, $minor, $minor, ['count' => $count, 'unit' => $ref->period->toString(), 'rate' => Decimal::format($ref->amount)])]);
    }
}
