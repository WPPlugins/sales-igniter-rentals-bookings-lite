<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Safety\Untrusted;

final class LocationRef implements \JsonSerializable
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {
    }

    /** @return array{id: string, name: string} */
    public function jsonSerialize(): array
    {
        return ['id' => $this->id, 'name' => Untrusted::line($this->name, 200)];
    }
}
