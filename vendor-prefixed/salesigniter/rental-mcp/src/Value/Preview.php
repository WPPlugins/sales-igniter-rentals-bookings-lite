<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

/**
 * What a write tool would do (PLAN-MCP §6.4): a one-line summary, the changes (what, price before/after, stock
 * check, who is affected) and a fingerprint of the data read, so confirm_change can refuse a stale preview.
 */
final class Preview implements \JsonSerializable
{
    /**
     * @param array<string, mixed> $changes
     */
    public function __construct(
        public readonly string $summary,
        public readonly array $changes,
        public readonly string $fingerprint,
    ) {
    }

    /** @return array{summary: string, changes: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return ['summary' => $this->summary, 'changes' => $this->changes];
    }
}
