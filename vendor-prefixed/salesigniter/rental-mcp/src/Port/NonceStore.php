<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Port;

/**
 * Makes confirm tokens single use. The platform keeps used nonces until they expire.
 */
interface NonceStore
{
    /**
     * True the first time a nonce is consumed before `$expiresAt` (unix seconds); false when it was used before.
     */
    public function consume(string $nonce, int $expiresAt): bool;
}
