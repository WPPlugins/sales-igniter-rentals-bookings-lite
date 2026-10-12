<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Port;

final class AuditEntry
{
    /**
     * @param array<string, string|int|float|bool|null> $inputSummary Argument names with ids and dates only.
     */
    public function __construct(
        public readonly \DateTimeImmutable $time,
        public readonly ?string $principal,
        public readonly ?string $client,
        public readonly string $tool,
        public readonly array $inputSummary,
        public readonly string $outcome,
        public readonly string $audience,
    ) {
    }
}
