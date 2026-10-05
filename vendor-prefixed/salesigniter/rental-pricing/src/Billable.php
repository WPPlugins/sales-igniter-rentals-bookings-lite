<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

/**
 * The billable units of a rental (SPEC R3, R16), after unbilled days. Add-ons at the edge
 * (deposits, waivers, per-day fees) read these instead of counting days again.
 *
 *  - time window:  minutes = billable minutes; hours = ceil(minutes / 60);
 *                  days = ceil(minutes / 1,440); nights = 0
 *  - day window:   days = charged days; minutes = days × 1,440; hours = days × 24; nights = 0
 *  - night window: nights = days = charged nights; minutes = nights × 1,440; hours = × 24
 */
final class Billable
{
    public function __construct(
        public readonly int $minutes = 0,
        public readonly int $hours = 0,
        public readonly int $days = 0,
        public readonly int $nights = 0,
    ) {
    }

    /** @return array{minutes:int, hours:int, days:int, nights:int} */
    public function toArray(): array
    {
        return ['minutes' => $this->minutes, 'hours' => $this->hours, 'days' => $this->days, 'nights' => $this->nights];
    }

    public static function fromArray(array $a): self
    {
        return new self((int) ($a['minutes'] ?? 0), (int) ($a['hours'] ?? 0), (int) ($a['days'] ?? 0), (int) ($a['nights'] ?? 0));
    }
}
