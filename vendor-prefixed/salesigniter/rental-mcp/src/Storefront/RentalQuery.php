<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Storefront;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Time\LocalMoment;

/**
 * Product + period + quantity: what check_availability, quote_rental_price and start_booking ask. The toolset
 * has already checked that both ends are real moments of the same kind (both days, or both with times) and that
 * the end is not before the start; product rules (rental type, lengths) are the adapter's to check.
 */
final class RentalQuery
{
    public function __construct(
        public readonly string $productId,
        public readonly LocalMoment $start,
        public readonly LocalMoment $end,
        public readonly int $quantity = 1,
        public readonly ?string $location = null,
        public readonly ?int $guests = null,
    ) {
    }

    /** Calendar days from start to end (the return day is not counted: 1 → 3 is 2; same day is 0). */
    public function days(): int
    {
        return $this->start->daysUntil($this->end);
    }
}
