<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

/**
 * A party (SPEC R18): guests, or a breakdown into adults / children / infants, plus pets.
 * When adults or children are given, guests = adults + children (infants and pets are
 * never "guests").
 */
final class Party
{
    public function __construct(
        public readonly int $guests = 0,
        public readonly int $adults = 0,
        public readonly int $children = 0,
        public readonly int $infants = 0,
        public readonly int $pets = 0,
    ) {
    }

    public static function fromArray(array $a): self
    {
        $n = static fn (string $k): int => max(0, (int) (is_numeric($a[$k] ?? null) ? $a[$k] : 0));
        $adults = $n('adults');
        $children = $n('children');
        $guests = ($adults + $children) > 0 ? $adults + $children : $n('guests');
        return new self($guests, $adults, $children, $n('infants'), $n('pets'));
    }

    public function isEmpty(): bool
    {
        return $this->guests === 0 && $this->infants === 0 && $this->pets === 0;
    }

    /** @return array{guests:int, adults:int, children:int, infants:int, pets:int} */
    public function toArray(): array
    {
        return ['guests' => $this->guests, 'adults' => $this->adults, 'children' => $this->children, 'infants' => $this->infants, 'pets' => $this->pets];
    }
}
