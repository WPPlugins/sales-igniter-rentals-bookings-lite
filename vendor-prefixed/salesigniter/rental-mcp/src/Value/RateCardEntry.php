<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Safety\Untrusted;

/**
 * One row of a product's price list: "1 day: 45.00".
 */
final class RateCardEntry implements \JsonSerializable
{
    public function __construct(
        public readonly string $label,
        public readonly Length $period,
        public readonly Money $price,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return ['label' => Untrusted::line($this->label, 120), 'period' => $this->period, 'price' => $this->price];
    }
}
