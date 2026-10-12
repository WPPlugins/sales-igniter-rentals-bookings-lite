<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Safety\Untrusted;

final class BookingLink implements \JsonSerializable
{
    public function __construct(
        public readonly string $productId,
        public readonly string $start,
        public readonly string $end,
        public readonly int $quantity,
        public readonly string $bookingUrl,
        public readonly bool $held = false,
        public readonly ?string $holdExpiresAt = null,
        public readonly string $instructions = 'Open the link to check the details and pay; the booking is made at checkout.',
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
            'booking_url' => $this->bookingUrl,
            'held' => $this->held,
            'hold_expires_at' => $this->held ? $this->holdExpiresAt : null,
            'instructions' => Untrusted::line($this->instructions, 300),
        ];
    }
}
