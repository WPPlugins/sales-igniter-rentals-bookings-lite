<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Port;

/**
 * Receives unexpected failures (bugs, not tool errors) so the platform can log them. Never shown to the caller.
 */
interface Reporter
{
    public function report(\Throwable $error, string $tool): void;
}
