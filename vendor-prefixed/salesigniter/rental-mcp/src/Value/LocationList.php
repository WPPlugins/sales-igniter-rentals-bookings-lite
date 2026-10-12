<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

final class LocationList implements \JsonSerializable
{
    /**
     * @param list<Location> $locations
     */
    public function __construct(public readonly array $locations)
    {
    }

    /** @return array{locations: list<Location>} */
    public function jsonSerialize(): array
    {
        return ['locations' => $this->locations];
    }
}
