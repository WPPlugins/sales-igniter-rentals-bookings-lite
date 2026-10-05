<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Rates;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Num;

/**
 * The cheapest cover (SPEC R6, R8): the cheapest multiset of main periods whose total length
 * is at least L, plus at most ONE run of add-on periods following one main period.
 * Over-cover is allowed, so a longer rental never costs less.
 *
 * Dynamic programme in units of g = gcd of every period used (from Shopify's
 * RulesEngine::calculateAdvancedPrice, generalised to "one add-on run, any other mains"):
 *
 *   A[u]   = cheapest cover of >= u units by mains only
 *          = min_i A[max(0, u - P_i)] + C_i,                         A[0] = 0
 *   B_i[u] = cheapest cover of >= u units containing the block "main i + k >= 0 add-ons"
 *          = min(A[max(0, u - P_i)] + C_i,  B_i[u - a_i] + D_i)      (second term when u > a_i)
 *   cost   = min(A[n], min_i B_i[n], any single point at least L long)
 *
 * Points at least L long can only ever be used alone (amounts are >= 0), so they are
 * compared at the end and kept out of the loop. The composition is recovered by walking
 * back through the arrays, longest periods first, so equal-cost covers are reported the
 * same way every time.
 */
final class Cover
{
    /** More DP units than this answer `window_too_long` (a 1–3 minute point on a very long rental). */
    public const MAX_UNITS = 400000;

    /**
     * @param list<CoverItem> $items
     * @return array{cost:int, mains:array<int,int>, addonItem:?int, addonCount:int}|null
     *         mains = item index => count; null when the grid is too fine for the length
     */
    public static function cheapest(array $items, int $minutes, int $maxUnits = self::MAX_UNITS): ?array
    {
        if ($minutes <= 0 || $items === []) {
            return ['cost' => 0, 'mains' => [], 'addonItem' => null, 'addonCount' => 0];
        }
        $single = null;
        $small = [];
        foreach ($items as $k => $it) {
            if ($it->minutes >= $minutes) {
                if ($single === null || $it->amount < $items[$single]->amount
                    || ($it->amount === $items[$single]->amount && $it->minutes < $items[$single]->minutes)) {
                    $single = $k;
                }
            } else {
                $small[] = $k;
            }
        }
        if ($small === []) {
            return ['cost' => $items[$single]->amount, 'mains' => [$single => 1], 'addonItem' => null, 'addonCount' => 0];
        }
        usort($small, static fn (int $x, int $y): int => [$items[$y]->minutes, $x] <=> [$items[$x]->minutes, $y]);

        $g = 0;
        foreach ($small as $k) {
            $g = Num::gcd($g, $items[$k]->minutes);
            if ($items[$k]->addonMinutes > 0) {
                $g = Num::gcd($g, $items[$k]->addonMinutes);
            }
        }
        $n = Num::ceilDiv($minutes, $g);
        if ($n > $maxUnits) {
            return null;
        }

        $P = [];
        $C = [];
        foreach ($small as $k) {
            $P[] = intdiv($items[$k]->minutes, $g);
            $C[] = $items[$k]->amount;
        }
        $m = count($P);
        $A = self::mains($P, $C, $m, $n);

        $bestCost = $A[$n];
        $bestJ = -1;
        $bestB = null;
        foreach ($small as $j => $k) {
            $it = $items[$k];
            if ($it->addonMinutes <= 0) {
                continue;
            }
            $p = $P[$j];
            $a = intdiv($it->addonMinutes, $g);
            $c = $C[$j];
            $d = $it->addonAmount;
            $B = [];
            for ($u = 0; $u <= $n; $u++) {
                $v = ($u > $p ? $A[$u - $p] : 0) + $c;
                if ($u > $a) {
                    $w = $B[$u - $a] + $d;
                    if ($w < $v) {
                        $v = $w;
                    }
                }
                $B[$u] = $v;
            }
            if ($B[$n] < $bestCost) {
                $bestCost = $B[$n];
                $bestJ = $j;
                $bestB = $B;
            }
        }

        if ($single !== null && $items[$single]->amount <= $bestCost) {
            return ['cost' => $items[$single]->amount, 'mains' => [$single => 1], 'addonItem' => null, 'addonCount' => 0];
        }

        $mains = [];
        $addonCount = 0;
        $u = $n;
        if ($bestJ >= 0 && $bestB !== null) {
            $p = $P[$bestJ];
            $a = intdiv($items[$small[$bestJ]]->addonMinutes, $g);
            while (true) {
                $vMain = ($u > $p ? $A[$u - $p] : 0) + $C[$bestJ];
                if ($bestB[$u] === $vMain) {
                    $mains[$small[$bestJ]] = ($mains[$small[$bestJ]] ?? 0) + 1;
                    $u = max(0, $u - $p);
                    break;
                }
                $addonCount++;
                $u -= $a;
            }
        }
        while ($u > 0) {
            for ($j = 0; $j < $m; $j++) {
                $v = ($u > $P[$j] ? $A[$u - $P[$j]] : 0) + $C[$j];
                if ($v === $A[$u]) {
                    $mains[$small[$j]] = ($mains[$small[$j]] ?? 0) + 1;
                    $u = max(0, $u - $P[$j]);
                    break;
                }
            }
        }
        return [
            'cost' => $bestCost,
            'mains' => $mains,
            'addonItem' => $bestJ >= 0 ? $small[$bestJ] : null,
            'addonCount' => $addonCount,
        ];
    }

    /**
     * A[0..n] for the mains. Unrolled for one to three periods, the common grids.
     *
     * @param list<int> $P
     * @param list<int> $C
     * @return list<int>
     */
    private static function mains(array $P, array $C, int $m, int $n): array
    {
        $A = [0];
        if ($m === 1) {
            [$p0] = $P;
            [$c0] = $C;
            for ($u = 1; $u <= $n; $u++) {
                $A[$u] = ($u > $p0 ? $A[$u - $p0] : 0) + $c0;
            }
            return $A;
        }
        if ($m === 2) {
            [$p0, $p1] = $P;
            [$c0, $c1] = $C;
            for ($u = 1; $u <= $n; $u++) {
                $v0 = ($u > $p0 ? $A[$u - $p0] : 0) + $c0;
                $v1 = ($u > $p1 ? $A[$u - $p1] : 0) + $c1;
                $A[$u] = $v0 < $v1 ? $v0 : $v1;
            }
            return $A;
        }
        if ($m === 3) {
            [$p0, $p1, $p2] = $P;
            [$c0, $c1, $c2] = $C;
            for ($u = 1; $u <= $n; $u++) {
                $v0 = ($u > $p0 ? $A[$u - $p0] : 0) + $c0;
                $v1 = ($u > $p1 ? $A[$u - $p1] : 0) + $c1;
                $v2 = ($u > $p2 ? $A[$u - $p2] : 0) + $c2;
                if ($v1 < $v0) {
                    $v0 = $v1;
                }
                $A[$u] = $v2 < $v0 ? $v2 : $v0;
            }
            return $A;
        }
        for ($u = 1; $u <= $n; $u++) {
            $best = PHP_INT_MAX;
            for ($j = 0; $j < $m; $j++) {
                $p = $P[$j];
                $v = ($u > $p ? $A[$u - $p] : 0) + $C[$j];
                if ($v < $best) {
                    $best = $v;
                }
            }
            $A[$u] = $best;
        }
        return $A;
    }
}
