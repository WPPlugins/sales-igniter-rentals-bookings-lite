<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Safety\Untrusted;

/**
 * A pick-up / return place. No phone numbers or staff names on the public side.
 */
final class Location implements \JsonSerializable
{
    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /**
     * @param list<array{day: string, open: string, close: string}> $hours
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $address = null,
        public readonly ?string $timezone = null,
        public readonly bool $pickup = true,
        public readonly bool $return = true,
        public readonly array $hours = [],
        public readonly ?float $lat = null,
        public readonly ?float $lng = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'name' => Untrusted::line($this->name, 200),
            'address' => $this->address === null || $this->address === '' ? null : Untrusted::line($this->address, 400),
            'timezone' => $this->timezone,
            'pickup' => $this->pickup,
            'return' => $this->return,
            'hours' => $this->hours,
            'lat' => $this->lat,
            'lng' => $this->lng,
        ];
    }
}
