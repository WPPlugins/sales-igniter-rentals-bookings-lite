<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Confirm;

/**
 * A redeemed confirm token: which tool, with which input, against which previewed data.
 */
final class ConfirmPayload
{
    /**
     * @param array<string, mixed> $arguments
     */
    public function __construct(
        public readonly string $tool,
        public readonly array $arguments,
        public readonly string $fingerprint,
        public readonly int $expiresAt,
    ) {
    }
}
