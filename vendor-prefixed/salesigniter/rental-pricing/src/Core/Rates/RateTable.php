<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Rates;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Decimal;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Issues;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Time\Period;

/**
 * A list of price points (SPEC R5). Built from neutral rows; invalid rows are dropped and
 * reported, never thrown (R26):
 *
 *   {period: "1d", amount: "50.00", addon?: {period: "1h", amount: "8"}, qtyFrom?: 3, qtyTo?: 5}
 *
 * `price` is accepted as an alias of `amount`, and `addonPeriod` / `addonAmount` as flat
 * add-on keys.
 */
final class RateTable
{
    /** @param list<Point> $points */
    public function __construct(public readonly array $points)
    {
    }

    public static function empty(): self
    {
        return new self([]);
    }

    public static function parse(mixed $rows, string $path, Issues $issues): self
    {
        if ($rows === null || $rows === '' || $rows === []) {
            return self::empty();
        }
        if (!is_array($rows)) {
            $issues->add('invalid_rates', $path, null, 'Rates must be a list of rows.');
            return self::empty();
        }
        $points = [];
        $i = -1;
        foreach (array_values($rows) as $i => $row) {
            if ($row instanceof Point) {
                $points[] = $row;
                continue;
            }
            if (!is_array($row)) {
                $issues->add('invalid_row', $path, $i, 'A rate row must be an object.');
                continue;
            }
            $period = Period::parse($row['period'] ?? null);
            if ($period === null) {
                $issues->add('invalid_period', $path . '[' . $i . '].period', $i, 'The period is missing, zero or not understood; the row is skipped.');
                continue;
            }
            $raw = array_key_exists('amount', $row) ? $row['amount'] : ($row['price'] ?? null);
            $amount = Decimal::toFine($raw);
            if ($amount === null) {
                $issues->add('invalid_amount', $path . '[' . $i . '].amount', $i, 'The amount is empty or not a number; the row is skipped.');
                continue;
            }
            if ($amount < 0) {
                $issues->add('negative_amount', $path . '[' . $i . '].amount', $i, 'A rate cannot be negative; the row is skipped.');
                continue;
            }
            [$addonPeriod, $addonAmount] = self::addon($row, $period, $path . '[' . $i . '].addon', $i, $issues);
            $qtyFrom = self::qty($row['qtyFrom'] ?? null);
            $qtyTo = self::qty($row['qtyTo'] ?? null);
            if (($row['qtyFrom'] ?? null) !== null && ($row['qtyFrom'] ?? '') !== '' && $qtyFrom === null
                || ($row['qtyTo'] ?? null) !== null && ($row['qtyTo'] ?? '') !== '' && $qtyTo === null
                || ($qtyFrom !== null && $qtyTo !== null && $qtyTo < $qtyFrom)) {
                $issues->add('invalid_band', $path . '[' . $i . ']', $i, 'The quantity band is not a valid range; the row is skipped.');
                continue;
            }
            $points[] = new Point($period, $amount, $addonPeriod, $addonAmount, $qtyFrom, $qtyTo);
        }
        return new self($points);
    }

    /** @return array{0:?Period,1:?int} */
    private static function addon(array $row, Period $main, string $path, int $i, Issues $issues): array
    {
        $a = $row['addon'] ?? null;
        if (!is_array($a)) {
            $a = ['period' => $row['addonPeriod'] ?? null, 'amount' => $row['addonAmount'] ?? null];
        }
        $p = $a['period'] ?? null;
        $amt = $a['amount'] ?? ($a['price'] ?? null);
        if (($p === null || $p === '') && ($amt === null || $amt === '')) {
            return [null, null];
        }
        $period = Period::parse($p);
        $amount = Decimal::toFine($amt);
        if ($period === null || $amount === null || $amount < 0) {
            $issues->add('invalid_addon', $path, $i, 'The add-on period or amount is not valid; the add-on is ignored.');
            return [null, null];
        }
        if ($amount === 0) {
            $issues->add('addon_zero', $path, $i, 'An add-on of 0 would make every length free; the add-on is ignored.');
            return [null, null];
        }
        if ($period->minutes() > $main->minutes()) {
            $issues->add('addon_longer_than_main', $path, $i, 'An add-on longer than its main period is ignored.');
            return [null, null];
        }
        return [$period, $amount];
    }

    private static function qty(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v >= 0 ? $v : null;
        }
        if (is_float($v) && floor($v) === $v && $v >= 0) {
            return (int) $v;
        }
        if (is_string($v) && ctype_digit(trim($v))) {
            return (int) trim($v);
        }
        return null;
    }

    public function isEmpty(): bool
    {
        return $this->points === [];
    }

    public function hasBands(): bool
    {
        foreach ($this->points as $p) {
            if ($p->hasBand()) {
                return true;
            }
        }
        return false;
    }

    /** The shortest point (then the cheapest), or null. */
    public function shortest(): ?Point
    {
        $best = null;
        foreach ($this->points as $p) {
            if ($best === null || $p->minutes() < $best->minutes() || ($p->minutes() === $best->minutes() && $p->amount < $best->amount)) {
                $best = $p;
            }
        }
        return $best;
    }

    /** @return list<array<string,mixed>> */
    public function toArray(): array
    {
        return array_map(static fn (Point $p): array => $p->toArray(), $this->points);
    }
}
