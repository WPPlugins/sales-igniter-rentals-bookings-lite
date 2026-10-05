<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Rates;

/** One period the cover may use: a price point, or the billing-increment pseudo-point (R7). */
final class CoverItem
{
    public function __construct(
        public readonly int $minutes,
        public readonly int $amount,
        public readonly int $addonMinutes = 0,
        public readonly int $addonAmount = 0,
        public readonly string $label = '',
        public readonly string $addonLabel = '',
        public readonly bool $increment = false,
    ) {
    }
}
