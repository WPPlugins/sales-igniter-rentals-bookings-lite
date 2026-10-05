<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core;

/**
 * Exact integer arithmetic. No floats touch money: every product is formed exactly
 * (up to 124 bits) and rounded once, half away from zero (SPEC R21).
 */
final class Num
{
    private const M31 = 0x7FFFFFFF;

    public static function gcd(int $a, int $b): int
    {
        $a = abs($a);
        $b = abs($b);
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }
        return $a;
    }

    /**
     * round_half_away_from_zero($a * $b / $c), exact for |a|, |b| < 2^62 and 0 < c < 2^62.
     * A zero or negative divisor returns 0 (callers never pass one).
     */
    public static function mulDiv(int $a, int $b, int $c): int
    {
        if ($c <= 0 || $a === 0 || $b === 0) {
            return 0;
        }
        $neg = ($a < 0) !== ($b < 0);
        [$q, $r] = self::divMod(abs($a), abs($b), $c);
        if ($r >= $c - $r) {
            $q++;
        }
        return $neg ? -$q : $q;
    }

    /**
     * [floor(a * b / c), (a * b) mod c] for 0 <= a, b < 2^62 and 0 < c < 2^62, exact.
     * The quotient must fit in 63 bits (callers bound their amounts so it does).
     *
     * @return array{0:int,1:int}
     */
    public static function divMod(int $a, int $b, int $c): array
    {
        if ($a < 3037000499 && $b < 3037000499) {
            $p = $a * $b;
            $q = intdiv($p, $c);
            return [$q, $p - $q * $c];
        }
        // 124-bit product in four 31-bit limbs, then binary long division.
        $a0 = $a & self::M31;
        $a1 = $a >> 31;
        $b0 = $b & self::M31;
        $b1 = $b >> 31;
        $p00 = $a0 * $b0;
        $mid = $a0 * $b1 + $a1 * $b0;
        $p11 = $a1 * $b1;
        $l0 = $p00 & self::M31;
        $t = ($p00 >> 31) + ($mid & self::M31);
        $l1 = $t & self::M31;
        $u = $p11 + ($t >> 31) + ($mid >> 31);
        $limbs = [$l0, $l1, $u & self::M31, $u >> 31];
        $q = 0;
        $r = 0;
        for ($bit = 123; $bit >= 0; $bit--) {
            $r = ($r << 1) | (($limbs[intdiv($bit, 31)] >> ($bit % 31)) & 1);
            $q <<= 1;
            if ($r >= $c) {
                $r -= $c;
                $q |= 1;
            }
        }
        return [$q, $r];
    }

    /** $a × $b, or Overflow when the product leaves the 64-bit range. */
    public static function mul(int $a, int $b): int
    {
        $p = $a * $b;
        if (!is_int($p)) {
            throw new Overflow('product out of range');
        }
        return $p;
    }

    /** $a + $b, or Overflow when the sum leaves the 64-bit range. */
    public static function add(int $a, int $b): int
    {
        $p = $a + $b;
        if (!is_int($p)) {
            throw new Overflow('sum out of range');
        }
        return $p;
    }

    /** round_half_away_from_zero($a / $c) for $c > 0. */
    public static function divRound(int $a, int $c): int
    {
        return self::mulDiv($a, 1, $c);
    }

    /** ceil($a / $b) for $a >= 0, $b > 0. */
    public static function ceilDiv(int $a, int $b): int
    {
        return intdiv($a + $b - 1, $b);
    }
}
