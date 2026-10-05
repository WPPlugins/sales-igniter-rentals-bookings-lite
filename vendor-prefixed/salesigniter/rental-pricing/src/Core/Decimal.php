<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core;

/**
 * Decimal amounts and percentages as integers in "fine" units: 1 major unit = 10,000 fine
 * units (4 decimals, SPEC R5/R21). Parsing never throws: an unusable value is null.
 */
final class Decimal
{
    public const SCALE = 10000;
    /** The largest accepted magnitude: just under 10^9 major units (keeps every DP sum in 64 bits). */
    public const MAX_MAJOR = 999999999;

    /**
     * A number (int, float or numeric string such as "12.50", "-3", " 7 ") as fine units.
     * More than 4 decimals round half away from zero. Empty, non-numeric, non-finite or
     * out-of-range values give null.
     */
    public static function toFine(mixed $v): ?int
    {
        if (is_int($v)) {
            return abs($v) <= self::MAX_MAJOR ? $v * self::SCALE : null;
        }
        if (is_float($v)) {
            if (!is_finite($v) || abs($v) >= 1e9) {
                return null;
            }
            $v = sprintf('%.8F', $v);
        }
        if (!is_string($v)) {
            return null;
        }
        $s = trim($v);
        if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/', $s, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            return null;
        }
        $int = ltrim($m[2], '0');
        $frac = $m[3] ?? '';
        if (strlen($int) > 9) {
            return null;
        }
        $frac4 = substr(str_pad($frac, 4, '0'), 0, 4);
        $fine = ((int) ($int === '' ? '0' : $int)) * self::SCALE + (int) $frac4;
        // round half away from zero on the fifth decimal and beyond
        $rest = substr($frac, 4);
        if ($rest !== '' && $rest[0] >= '5') {
            $fine++;
        }
        return $m[1] === '-' ? -$fine : $fine;
    }

    /** Fine units to minor units at $decimals (0–4), half away from zero. */
    public static function fineToMinor(int $fine, int $decimals): int
    {
        $decimals = max(0, min(4, $decimals));
        return Num::divRound($fine, 10 ** (4 - $decimals));
    }

    /** Minor units at $decimals to fine units (exact). */
    public static function minorToFine(int $minor, int $decimals): int
    {
        $decimals = max(0, min(4, $decimals));
        return $minor * 10 ** (4 - $decimals);
    }

    /** "12.50", "12.3456", "-3.00": at least 2 decimals, trailing zeros beyond that dropped. */
    public static function format(int $fine): string
    {
        $neg = $fine < 0;
        $a = abs($fine);
        $int = intdiv($a, self::SCALE);
        $frac = str_pad((string) ($a % self::SCALE), 4, '0', STR_PAD_LEFT);
        $frac = rtrim($frac, '0');
        if (strlen($frac) < 2) {
            $frac = str_pad($frac, 2, '0');
        }
        return ($neg ? '-' : '') . $int . '.' . $frac;
    }

    /** Minor units as a decimal string ("1234" at 2 decimals = "12.34"). */
    public static function formatMinor(int $minor, int $decimals): string
    {
        if ($decimals <= 0) {
            return (string) $minor;
        }
        $neg = $minor < 0;
        $a = abs($minor);
        $p = 10 ** $decimals;
        return ($neg ? '-' : '') . intdiv($a, $p) . '.' . str_pad((string) ($a % $p), $decimals, '0', STR_PAD_LEFT);
    }
}
