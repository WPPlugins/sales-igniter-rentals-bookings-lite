<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Storefront;

final class ProductQuery
{
    public function __construct(
        public readonly string $productId,
        public readonly ?string $location = null,
    ) {
    }
}
