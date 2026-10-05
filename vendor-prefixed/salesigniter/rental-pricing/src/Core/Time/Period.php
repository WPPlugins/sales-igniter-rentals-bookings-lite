<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Time;

/**
 * A nominal period {count, unit} (SPEC R1): minute, hour, day, week (7 days),
 * month (30 days, K0) or year (365 days, K1). Lengths are minutes; calendar months are
 * never counted.
 */
final class Period
{
    public const MINUTE = 'minute';
    public const HOUR = 'hour';
    public const DAY = 'day';
    public const WEEK = 'week';
    public const MONTH = 'month';
    public const YEAR = 'year';

    public const MINUTES = [
        self::MINUTE => 1,
        self::HOUR => 60,
        self::DAY => 1440,
        self::WEEK => 10080,
        self::MONTH => 43200,
        self::YEAR => 525600,
    ];

    /** Compact neutral suffixes, used by toString(). */
    public const SUFFIX = [
        self::MINUTE => 'min',
        self::HOUR => 'h',
        self::DAY => 'd',
        self::WEEK => 'w',
        self::MONTH => 'mo',
        self::YEAR => 'y',
    ];

    private const NEUTRAL = [
        'min' => self::MINUTE, 'mins' => self::MINUTE, 'minute' => self::MINUTE, 'minutes' => self::MINUTE, 'i' => self::MINUTE,
        'h' => self::HOUR, 'hr' => self::HOUR, 'hrs' => self::HOUR, 'hour' => self::HOUR, 'hours' => self::HOUR,
        'd' => self::DAY, 'day' => self::DAY, 'days' => self::DAY, 'night' => self::DAY, 'nights' => self::DAY,
        'w' => self::WEEK, 'wk' => self::WEEK, 'week' => self::WEEK, 'weeks' => self::WEEK,
        'mo' => self::MONTH, 'mon' => self::MONTH, 'month' => self::MONTH, 'months' => self::MONTH,
        'y' => self::YEAR, 'yr' => self::YEAR, 'year' => self::YEAR, 'years' => self::YEAR,
    ];

    public const MAX_COUNT = 100000;

    public function __construct(
        public readonly int $count,
        public readonly string $unit,
    ) {
    }

    public function minutes(): int
    {
        return $this->count * self::MINUTES[$this->unit];
    }

    /** "1d", "15min", "1mo", "2y". */
    public function toString(): string
    {
        return $this->count . self::SUFFIX[$this->unit];
    }

    /**
     * The neutral form: "15min", "2h", "1d", "1w", "1mo", "1y", "3 days", or
     * {count, unit}. A bare "m" is ambiguous (WooCommerce month, Magento minute) and is
     * refused: platform strings go through fromWooCommerce() / fromMagento().
     * Zero, negative or unknown periods give null.
     */
    public static function parse(mixed $v): ?self
    {
        if ($v instanceof self) {
            return $v;
        }
        if (is_array($v)) {
            $count = $v['count'] ?? null;
            $unit = is_string($v['unit'] ?? null) ? strtolower(trim($v['unit'])) : null;
            if ((is_int($count) || (is_string($count) && ctype_digit(trim($count)))) && $unit !== null && isset(self::NEUTRAL[$unit])) {
                return self::make((int) $count, self::NEUTRAL[$unit]);
            }
            return null;
        }
        if (!is_string($v) || !preg_match('/^\s*(\d+)\s*([a-zA-Z]+)\s*$/', $v, $m)) {
            return null;
        }
        $unit = strtolower($m[2]);
        return isset(self::NEUTRAL[$unit]) ? self::make((int) $m[1], self::NEUTRAL[$unit]) : null;
    }

    /** WooCommerce / Shopify price-point periods: h, d, w, m (month), y. */
    public static function fromWooCommerce(mixed $v): ?self
    {
        if (!is_string($v) || !preg_match('/^\s*(\d+)\s*([hdwmy])\s*$/i', $v, $m)) {
            return null;
        }
        $unit = ['h' => self::HOUR, 'd' => self::DAY, 'w' => self::WEEK, 'm' => self::MONTH, 'y' => self::YEAR][strtolower($m[2])];
        return self::make((int) $m[1], $unit);
    }

    /**
     * Magento grid periods: "15m" = minutes, "1M" = month, h / d / w / y in either case,
     * "s" = seconds (rounded up to minutes).
     */
    public static function fromMagento(mixed $v): ?self
    {
        if (!is_string($v) || !preg_match('/^\s*(\d+)\s*([mMhHdDwWyYsS])\s*$/', $v, $m)) {
            return null;
        }
        $n = (int) $m[1];
        return match ($m[2]) {
            'm' => self::make($n, self::MINUTE),
            'M' => self::make($n, self::MONTH),
            'h', 'H' => self::make($n, self::HOUR),
            'd', 'D' => self::make($n, self::DAY),
            'w', 'W' => self::make($n, self::WEEK),
            'y', 'Y' => self::make($n, self::YEAR),
            default => $n > 0 ? self::make(intdiv($n + 59, 60), self::MINUTE) : null,
        };
    }

    public static function ofMinutes(int $minutes): ?self
    {
        if ($minutes <= 0) {
            return null;
        }
        foreach ([self::YEAR, self::MONTH, self::WEEK, self::DAY, self::HOUR] as $u) {
            if ($minutes % self::MINUTES[$u] === 0) {
                return self::make(intdiv($minutes, self::MINUTES[$u]), $u);
            }
        }
        return self::make($minutes, self::MINUTE);
    }

    private static function make(int $count, string $unit): ?self
    {
        if ($count < 1 || $count > self::MAX_COUNT) {
            return null;
        }
        return new self($count, $unit);
    }
}
