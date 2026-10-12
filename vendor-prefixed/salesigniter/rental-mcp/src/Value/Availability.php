<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

/**
 * The answer to "is it free?". Public answers never carry exact stock: `fewLeft` instead (PLAN-MCP §11 Q5).
 */
final class Availability implements \JsonSerializable
{
    /**
     * @param array{start: string, end: string}|null $nextAvailable
     */
    public function __construct(
        public readonly string $productId,
        public readonly string $start,
        public readonly string $end,
        public readonly int $quantity,
        public readonly bool $available,
        public readonly bool $fewLeft = false,
        public readonly ?Reason $reason = null,
        public readonly ?array $nextAvailable = null,
        public readonly ?string $location = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'product_id' => $this->productId,
            'start' => $this->start,
            'end' => $this->end,
            'quantity' => $this->quantity,
            'available' => $this->available,
            'few_left' => $this->available && $this->fewLeft,
            'reason' => $this->available ? null : ($this->reason ?? new Reason(Reason::OTHER, 'Not available for these dates.')),
            'next_available' => $this->available ? null : $this->nextAvailable,
            'location' => $this->location,
        ];
    }
}
