<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Safety\Untrusted;

final class QuoteLine implements \JsonSerializable
{
    public const KINDS = ['rate', 'fee', 'discount', 'tax', 'deposit', 'other'];

    public function __construct(
        public readonly string $kind,
        public readonly string $label,
        public readonly Money $amount,
    ) {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Unknown quote line kind ' . $kind);
        }
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return ['kind' => $this->kind, 'label' => Untrusted::line($this->label, 120), 'amount' => $this->amount];
    }
}
