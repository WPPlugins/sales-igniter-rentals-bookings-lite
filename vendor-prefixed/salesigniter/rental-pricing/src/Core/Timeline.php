<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Billable;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Time\Period;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Time\WallClock;
use Sibooking\Vendor\SalesIgniter\RentalPricing\PriceError;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Window;

/**
 * A window resolved to what is charged (SPEC R3):
 *
 *  - time:  billable minute ranges [from, to);
 *  - day:   charged dates (day indexes); 1 → 3 Nov charges 1 and 2 Nov (the 3rd is the
 *           return day, K5), 1 → 1 Nov charges 1 Nov, and with chargeReturnDay 1 → 3 Nov
 *           charges 1, 2 and 3 Nov;
 *  - night: nights, each named by its check-in date.
 *
 * `start` / `end` are the instants the rental covers before unbilled days are removed
 * (used by "contains" seasons and departures).
 */
final class Timeline
{
    public const TIME = 'time';
    public const DAY = 'day';
    public const NIGHT = 'night';

    /**
     * @param list<int> $days day indexes (day / night)
     * @param list<array{0:int,1:int}> $ranges minute ranges (time)
     */
    public function __construct(
        public readonly string $type,
        public readonly int $start,
        public readonly int $end,
        public readonly array $days,
        public readonly array $ranges,
    ) {
    }

    /**
     * @return array{0:?self,1:?PriceError}
     */
    public static function resolve(Window $w, bool $chargeReturnDay, int $maxDays): array
    {
        $bad = static fn (string $why): array => [null, new PriceError(PriceError::INVALID_WINDOW, [$why])];
        $long = [null, new PriceError(PriceError::WINDOW_TOO_LONG, ['longer than ' . $maxDays . ' days'])];
        switch ($w->type) {
            case Window::TIME:
                $s = WallClock::parse($w->start);
                $e = WallClock::parse($w->end);
                if ($s === null) {
                    return $bad('start_not_a_date');
                }
                if ($e === null) {
                    return $bad('end_not_a_date');
                }
                if ($e <= $s) {
                    return $bad('end_not_after_start');
                }
                if ($e - $s > $maxDays * 1440) {
                    return $long;
                }
                return [new self(self::TIME, $s, $e, [], [[$s, $e]]), null];

            case Window::DAY:
                $f = WallClock::parseDate($w->start);
                $t = WallClock::parseDate($w->end === '' ? $w->start : $w->end);
                if ($f === null) {
                    return $bad('start_not_a_date');
                }
                if ($t === null) {
                    return $bad('end_not_a_date');
                }
                if ($t < $f) {
                    return $bad('end_before_start');
                }
                $last = $chargeReturnDay ? $t : ($t === $f ? $f : $t - 1);
                if ($last - $f + 1 > $maxDays) {
                    return $long;
                }
                return [new self(self::DAY, $f * 1440, ($last + 1) * 1440, range($f, $last), []), null];

            case Window::NIGHT:
                $in = WallClock::parseDate($w->start);
                $out = WallClock::parseDate($w->end);
                if ($in === null) {
                    return $bad('start_not_a_date');
                }
                if ($out === null) {
                    return $bad('end_not_a_date');
                }
                if ($out <= $in) {
                    return $bad('zero_nights');
                }
                if ($out - $in > $maxDays) {
                    return $long;
                }
                return [new self(self::NIGHT, $in * 1440, $out * 1440, range($in, $out - 1), []), null];

            case Window::PERIOD:
                $p = $w->period;
                $s = WallClock::parse($w->start);
                if ($p === null) {
                    return $bad('invalid_period');
                }
                if ($s === null) {
                    return $bad('start_not_a_date');
                }
                $minutes = $p->minutes();
                if ($minutes > $maxDays * 1440) {
                    return $long;
                }
                if ($minutes % 1440 === 0) {
                    $f = WallClock::dayOf($s);
                    $n = intdiv($minutes, 1440);
                    return [new self(self::DAY, $f * 1440, ($f + $n) * 1440, range($f, $f + $n - 1), []), null];
                }
                return [new self(self::TIME, $s, $s + $minutes, [], [[$s, $s + $minutes]]), null];
        }
        return $bad('unknown_window_type');
    }

    public function isTime(): bool
    {
        return $this->type === self::TIME;
    }

    /** Billable length in minutes (days and nights count 1,440 each). */
    public function minutes(): int
    {
        if ($this->type !== self::TIME) {
            return count($this->days) * 1440;
        }
        $m = 0;
        foreach ($this->ranges as [$a, $b]) {
            $m += $b - $a;
        }
        return $m;
    }

    /**
     * The billable moments as minute ranges: whole days for day and night windows.
     *
     * @return list<array{0:int,1:int}>
     */
    public function slots(): array
    {
        if ($this->type === self::TIME) {
            return $this->ranges;
        }
        return array_map(static fn (int $d): array => [$d * 1440, ($d + 1) * 1440], $this->days);
    }

    /** @param list<int> $days @param list<array{0:int,1:int}> $ranges */
    public function withBillable(array $days, array $ranges): self
    {
        return new self($this->type, $this->start, $this->end, $days, $ranges);
    }

    public function billable(): Billable
    {
        if ($this->type === self::TIME) {
            $m = $this->minutes();
            return new Billable($m, Num::ceilDiv($m, 60), Num::ceilDiv($m, 1440), 0);
        }
        $n = count($this->days);
        return new Billable($n * 1440, $n * 24, $n, $this->type === self::NIGHT ? $n : 0);
    }

    /** Charged days for "per day" amounts on a part of $minutes. */
    public function daysIn(int $minutes): int
    {
        return Num::ceilDiv(max(0, $minutes), 1440);
    }

    /** The charged range as strings, for snapshots and lines. */
    public function rangeStrings(): array
    {
        return ['from' => WallClock::format($this->start), 'to' => WallClock::format($this->end)];
    }

    public static function unitLabel(string $type): string
    {
        return match ($type) {
            self::DAY => Period::DAY,
            self::NIGHT => 'night',
            default => Period::MINUTE,
        };
    }
}
