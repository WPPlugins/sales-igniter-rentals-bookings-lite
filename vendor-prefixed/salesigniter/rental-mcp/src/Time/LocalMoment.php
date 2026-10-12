<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Time;

/**
 * A moment in the shop's own time zone, as tools take it: "YYYY-MM-DD" (a day) or "YYYY-MM-DDTHH:MM".
 * No time zone is attached; the adapter reads it in the shop's (or the location's) zone.
 */
final class LocalMoment
{
    private function __construct(
        public readonly string $date,
        public readonly ?string $time,
    ) {
    }

    public static function parse(string $value): ?self
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2}))?$/', $value, $m) !== 1) {
            return null;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $time = null;
        if (isset($m[4], $m[5]) && $m[4] !== '') {
            if ((int) $m[4] > 23 || (int) $m[5] > 59) {
                return null;
            }
            $time = $m[4] . ':' . $m[5];
        }
        return new self($m[1] . '-' . $m[2] . '-' . $m[3], $time);
    }

    public function hasTime(): bool
    {
        return $this->time !== null;
    }

    public function toString(): string
    {
        return $this->time === null ? $this->date : $this->date . 'T' . $this->time;
    }

    /** Sortable key: "YYYY-MM-DD HH:MM" (a day alone sorts as 00:00). */
    public function sortKey(): string
    {
        return $this->date . ' ' . ($this->time ?? '00:00');
    }

    public function toDateTime(\DateTimeZone $zone): \DateTimeImmutable
    {
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $this->sortKey(), $zone);
        if ($dt === false) {
            throw new \LogicException('Unparseable moment ' . $this->toString());
        }
        return $dt;
    }

    /** Whole days from this date to another (by calendar date, ignoring times). */
    public function daysUntil(self $other): int
    {
        $a = new \DateTimeImmutable($this->date, new \DateTimeZone('UTC'));
        $b = new \DateTimeImmutable($other->date, new \DateTimeZone('UTC'));
        return (int) round(($b->getTimestamp() - $a->getTimestamp()) / 86400);
    }
}
