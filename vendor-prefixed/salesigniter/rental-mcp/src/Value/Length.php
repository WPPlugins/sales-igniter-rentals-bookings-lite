<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

/**
 * A length of time: a whole number of minutes, hours, days, nights, weeks or months.
 */
final class Length implements \JsonSerializable
{
    public const UNITS = ['minute', 'hour', 'day', 'night', 'week', 'month'];

    public function __construct(
        public readonly int $value,
        public readonly string $unit,
    ) {
        if ($value < 0 || !in_array($unit, self::UNITS, true)) {
            throw new \InvalidArgumentException('Bad length ' . $value . ' ' . $unit);
        }
    }

    /** @return array{value: int, unit: string} */
    public function jsonSerialize(): array
    {
        return ['value' => $this->value, 'unit' => $this->unit];
    }
}
