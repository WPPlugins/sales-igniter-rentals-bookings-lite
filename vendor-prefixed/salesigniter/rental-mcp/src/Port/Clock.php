<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Port;

interface Clock
{
    public function now(): \DateTimeImmutable;
}
