<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Storefront;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\LocationList;

interface LocationsProvider
{
    public function listRentalLocations(int $limit): LocationList;
}
