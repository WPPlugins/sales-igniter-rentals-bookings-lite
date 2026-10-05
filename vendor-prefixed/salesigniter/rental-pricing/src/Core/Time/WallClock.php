<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Time;

/**
 * Floating local wall-clock time (SPEC R2): "Y-m-d", "Y-m-d H:i" or "Y-m-d H:i:s" strings in
 * the store's time zone, counted as minutes since 1970-01-01 00:00 on a calendar with no
 * time zone and no DST. A DST night is 24 hours. Seconds are dropped (each instant is
 * floored to its minute). Pure integer arithmetic; nothing reads the clock.
 */
final class WallClock
{
    public const MINUTES_PER_DAY = 1440;
    public const WEEKDAYS = ['mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6, 'sun' => 7];

    /** Minutes since the epoch, or null when the string is not a valid wall-clock time. */
    public static function parse(mixed $s): ?int
    {
        $p = self::parts($s);
        if ($p === null) {
            return null;
        }
        return self::daysFromCivil($p[0], $p[1], $p[2]) * self::MINUTES_PER_DAY + $p[3] * 60 + $p[4];
    }

    /**
     * [y, m, d, H, i, hasTime] or null.
     *
     * @return array{0:int,1:int,2:int,3:int,4:int,5:bool}|null
     */
    public static function parts(mixed $s): ?array
    {
        if (!is_string($s)) {
            return null;
        }
        if (!preg_match('/^\s*(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{1,2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?)?\s*$/', $s, $m)) {
            return null;
        }
        $y = (int) $m[1];
        $mo = (int) $m[2];
        $d = (int) $m[3];
        $hasTime = isset($m[4]) && $m[4] !== '';
        $h = $hasTime ? (int) $m[4] : 0;
        $i = $hasTime ? (int) $m[5] : 0;
        $sec = isset($m[6]) && $m[6] !== '' ? (int) $m[6] : 0;
        if ($mo < 1 || $mo > 12 || $d < 1 || $d > self::daysInMonth($y, $mo) || $h > 23 || $i > 59 || $sec > 59) {
            return null;
        }
        return [$y, $mo, $d, $h, $i, $hasTime];
    }

    /** Day index (days since 1970-01-01) of a "Y-m-d…" string's date part, or null. */
    public static function parseDate(mixed $s): ?int
    {
        $p = self::parts($s);
        return $p === null ? null : self::daysFromCivil($p[0], $p[1], $p[2]);
    }

    public static function isLeap(int $y): bool
    {
        return ($y % 4 === 0 && $y % 100 !== 0) || $y % 400 === 0;
    }

    public static function daysInMonth(int $y, int $m): int
    {
        return match ($m) {
            1, 3, 5, 7, 8, 10, 12 => 31,
            4, 6, 9, 11 => 30,
            default => self::isLeap($y) ? 29 : 28,
        };
    }

    /** Days since 1970-01-01 of a proleptic Gregorian date (H. Hinnant's algorithm). */
    public static function daysFromCivil(int $y, int $m, int $d): int
    {
        $y -= $m <= 2 ? 1 : 0;
        $era = intdiv($y >= 0 ? $y : $y - 399, 400);
        $yoe = $y - $era * 400;
        $doy = intdiv(153 * ($m + ($m > 2 ? -3 : 9)) + 2, 5) + $d - 1;
        $doe = $yoe * 365 + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;
        return $era * 146097 + $doe - 719468;
    }

    /** @return array{0:int,1:int,2:int} [y, m, d] of a day index */
    public static function civilFromDays(int $z): array
    {
        $z += 719468;
        $era = intdiv($z >= 0 ? $z : $z - 146096, 146097);
        $doe = $z - $era * 146097;
        $yoe = intdiv($doe - intdiv($doe, 1460) + intdiv($doe, 36524) - intdiv($doe, 146096), 365);
        $y = $yoe + $era * 400;
        $doy = $doe - (365 * $yoe + intdiv($yoe, 4) - intdiv($yoe, 100));
        $mp = intdiv(5 * $doy + 2, 153);
        $d = $doy - intdiv(153 * $mp + 2, 5) + 1;
        $m = $mp + ($mp < 10 ? 3 : -9);
        return [$y + ($m <= 2 ? 1 : 0), $m, $d];
    }

    /** ISO weekday 1 (Monday) … 7 (Sunday) of a day index. */
    public static function weekday(int $z): int
    {
        return (($z + 3) % 7 + 7) % 7 + 1;
    }

    public static function dayOf(int $minute): int
    {
        return intdiv($minute - (($minute % self::MINUTES_PER_DAY + self::MINUTES_PER_DAY) % self::MINUTES_PER_DAY), self::MINUTES_PER_DAY);
    }

    public static function formatDate(int $z): string
    {
        [$y, $m, $d] = self::civilFromDays($z);
        return sprintf('%04d-%02d-%02d', $y, $m, $d);
    }

    public static function format(int $minute): string
    {
        $z = self::dayOf($minute);
        $rest = $minute - $z * self::MINUTES_PER_DAY;
        return self::formatDate($z) . sprintf(' %02d:%02d:00', intdiv($rest, 60), $rest % 60);
    }

    /**
     * Add months to a date, clamping the day to the target month's last day
     * (31 Jan + 1 month = 28/29 Feb).
     */
    public static function addMonths(int $y, int $m, int $d, int $months): int
    {
        $total = $y * 12 + ($m - 1) + $months;
        $ny = intdiv($total, 12);
        $nm = $total - $ny * 12 + 1;
        return self::daysFromCivil($ny, $nm, min($d, self::daysInMonth($ny, $nm)));
    }

    /** Weekday names ("mon", "Monday", "1"…"7") to ISO numbers; unknown names are skipped. */
    public static function weekdayNumbers(mixed $list): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $w) {
            if (is_int($w) && $w >= 1 && $w <= 7) {
                $out[$w] = $w;
                continue;
            }
            if (is_string($w)) {
                $k = strtolower(substr(trim($w), 0, 3));
                if (isset(self::WEEKDAYS[$k])) {
                    $out[self::WEEKDAYS[$k]] = self::WEEKDAYS[$k];
                } elseif (ctype_digit(trim($w)) && (int) $w >= 1 && (int) $w <= 7) {
                    $out[(int) $w] = (int) $w;
                }
            }
        }
        ksort($out);
        return array_values($out);
    }
}
