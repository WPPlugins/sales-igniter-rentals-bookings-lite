<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Port;

/**
 * Keeps a previewed change on the server, so its confirm token stays short (about 70 characters, not the whole input):
 * the token carries only a random id and its signature, and confirm_change takes the change back from here. Optional:
 * without a store, PreviewTokens puts the input inside the token as before.
 */
interface PayloadStore
{
    /** Keeps `$payload` under `$id` until `$expiresAt` (unix seconds). False when it could not be kept. */
    public function keep(string $id, string $payload, int $expiresAt): bool;

    /**
     * Hands the payload kept under `$id` back and forgets it in the same step, so only one caller ever gets it. Null
     * when the id is unknown, was taken before, or has expired.
     */
    public function take(string $id): ?string;
}
