<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Time\Period;

/**
 * What is being rented, in time (SPEC R3). Built without validation; the engine validates
 * it and answers `invalid_window` instead of throwing.
 *
 *  - time($start, $end):  start and end instants, "Y-m-d H:i(:s)"; minutes = end − start.
 *  - days($from, $to):    the picked start date and the picked END date, which is the
 *                         RETURN day (K5): 1 → 3 Nov = 2 days, 1 → 1 Nov = 1 day. With the
 *                         config's chargeReturnDay the return day is charged too (1 → 3 = 3).
 *  - nights($in, $out):   check-in and check-out dates; nights = out − in (at least 1).
 *  - period($start, $p):  a billing period of nominal length (R23): "1mo" = 30 days.
 */
final class Window
{
    public const TIME = 'time';
    public const DAY = 'day';
    public const NIGHT = 'night';
    public const PERIOD = 'period';

    private function __construct(
        public readonly string $type,
        public readonly string $start,
        public readonly string $end,
        public readonly ?Period $period = null,
    ) {
    }

    public static function time(string $start, string $end): self
    {
        return new self(self::TIME, $start, $end);
    }

    public static function days(string $from, string $to): self
    {
        return new self(self::DAY, $from, $to);
    }

    public static function nights(string $checkIn, string $checkOut): self
    {
        return new self(self::NIGHT, $checkIn, $checkOut);
    }

    public static function period(string $startDate, Period|string $period): self
    {
        $p = $period instanceof Period ? $period : Period::parse($period);
        return new self(self::PERIOD, $startDate, '', $p);
    }

    /** {type: time|day|night|period, start|from|in, end|to|out, period?} */
    public static function fromArray(array $a): self
    {
        $str = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $type = $str($a['type'] ?? self::TIME);
        $start = $str($a['start'] ?? $a['from'] ?? $a['in'] ?? '');
        $end = $str($a['end'] ?? $a['to'] ?? $a['out'] ?? '');
        return match ($type) {
            self::DAY => self::days($start, $end),
            self::NIGHT => self::nights($start, $end),
            self::PERIOD => self::period($start, $str($a['period'] ?? '')),
            default => self::time($start, $end),
        };
    }

    /** @return array<string,string> */
    public function toArray(): array
    {
        return match ($this->type) {
            self::DAY => ['type' => self::DAY, 'from' => $this->start, 'to' => $this->end],
            self::NIGHT => ['type' => self::NIGHT, 'in' => $this->start, 'out' => $this->end],
            self::PERIOD => ['type' => self::PERIOD, 'start' => $this->start, 'period' => $this->period?->toString() ?? ''],
            default => ['type' => self::TIME, 'start' => $this->start, 'end' => $this->end],
        };
    }
}
