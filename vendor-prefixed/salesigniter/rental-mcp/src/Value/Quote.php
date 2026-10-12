<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

/**
 * The price the cart will charge, from the shop's pricing engine.
 */
final class Quote implements \JsonSerializable
{
    /**
     * @param list<QuoteLine> $lines
     */
    public function __construct(
        public readonly string $productId,
        public readonly string $start,
        public readonly string $end,
        public readonly int $quantity,
        public readonly Money $total,
        public readonly array $lines,
        public readonly ?Money $deposit = null,
        public readonly ?Length $billable = null,
        public readonly ?bool $taxIncluded = null,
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
            'total' => $this->total,
            'lines' => $this->lines,
            'deposit' => $this->deposit,
            'billable' => $this->billable,
            'tax_included' => $this->taxIncluded,
            'location' => $this->location,
        ];
    }
}
