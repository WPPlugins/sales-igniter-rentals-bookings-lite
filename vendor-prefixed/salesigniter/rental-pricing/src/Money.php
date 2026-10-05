<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Decimal;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Num;

/** Money helpers for adapters (minor units, SPEC R21). */
final class Money
{
    /**
     * Split $total minor units in proportion to $weights (>= 0) by the largest remainder,
     * so the parts always add up to $total exactly. Ties go to the earlier weight.
     * All-zero weights split evenly. Used for kits and bundles (PLAN §4).
     *
     * @param list<int> $weights
     * @return list<int>
     */
    public static function allocate(int $total, array $weights): array
    {
        $n = count($weights);
        if ($n === 0) {
            return [];
        }
        $weights = array_map(static fn ($w): int => max(0, (int) $w), array_values($weights));
        $sum = array_sum($weights);
        if ($sum === 0) {
            $weights = array_fill(0, $n, 1);
            $sum = $n;
        }
        $neg = $total < 0;
        $t = abs($total);
        $parts = [];
        $rems = [];
        $given = 0;
        foreach ($weights as $i => $w) {
            [$q, $r] = Num::divMod($t, $w, $sum);
            $parts[$i] = $q;
            $rems[$i] = $r;
            $given += $q;
        }
        $left = $t - $given;
        $order = array_keys($rems);
        usort($order, static fn (int $a, int $b): int => [$rems[$b], $a] <=> [$rems[$a], $b]);
        for ($k = 0; $k < $left; $k++) {
            $parts[$order[$k % $n]]++;
        }
        return $neg ? array_map(static fn (int $p): int => -$p, $parts) : $parts;
    }

    /**
     * Fine-unit components (4 decimals) to minor units that add up to the rounded sum:
     * each part is truncated, and the cents the sum still needs go to the largest
     * truncated remainders. Components must be >= 0.
     *
     * @param list<int> $fine
     * @return list<int>
     */
    public static function roundParts(array $fine, int $decimals): array
    {
        $decimals = max(0, min(4, $decimals));
        $f = 10 ** (4 - $decimals);
        $target = Decimal::fineToMinor(array_sum($fine), $decimals);
        $parts = [];
        $rems = [];
        foreach (array_values($fine) as $i => $v) {
            $parts[$i] = intdiv($v, $f);
            $rems[$i] = $v - $parts[$i] * $f;
        }
        $left = $target - array_sum($parts);
        $order = array_keys($rems);
        usort($order, static fn (int $a, int $b): int => [$rems[$b], $a] <=> [$rems[$a], $b]);
        $n = count($parts);
        for ($k = 0; $k < $left && $n > 0; $k++) {
            $parts[$order[$k % $n]]++;
        }
        return $parts;
    }

    /** "12.50" → 1250 at 2 decimals (half away from zero beyond); null when not a number. */
    public static function toMinor(mixed $amount, int $decimals = 2): ?int
    {
        $fine = Decimal::toFine($amount);
        return $fine === null ? null : Decimal::fineToMinor($fine, $decimals);
    }

    /** 1250 at 2 decimals → "12.50". */
    public static function format(int $minor, int $decimals = 2): string
    {
        return Decimal::formatMinor($minor, $decimals);
    }
}
