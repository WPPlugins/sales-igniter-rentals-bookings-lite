<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

final class Calendar implements \JsonSerializable
{
    /**
     * @param list<CalendarDay> $days
     */
    public function __construct(
        public readonly string $productId,
        public readonly string $from,
        public readonly string $to,
        public readonly int $quantity,
        public readonly array $days,
        public readonly ?string $location = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return ['product_id' => $this->productId, 'from' => $this->from, 'to' => $this->to, 'quantity' => $this->quantity,
            'days' => $this->days, 'location' => $this->location];
    }
}
