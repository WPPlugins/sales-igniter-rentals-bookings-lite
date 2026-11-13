<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Port;

final class AuditEntry
{
    /**
     * @param array<string, string|int|float|bool|null> $inputSummary Argument names with ids and dates only.
     * @param ?string $client         On the staff door, the credential's name as the door set it; elsewhere what the
     *                                AI app said it is.
     * @param ?string $reportedClient On the staff door, what the AI app said it is (its own words, untrusted).
     */
    public function __construct(
        public readonly \DateTimeImmutable $time,
        public readonly ?string $principal,
        public readonly ?string $client,
        public readonly string $tool,
        public readonly array $inputSummary,
        public readonly string $outcome,
        public readonly string $audience,
        public readonly ?string $reportedClient = null,
    ) {
    }
}
