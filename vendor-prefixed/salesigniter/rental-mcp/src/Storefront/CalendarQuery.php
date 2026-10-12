<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Storefront;

final class CalendarQuery
{
    public const MAX_DAYS = 92;

    public function __construct(
        public readonly string $productId,
        public readonly string $from,
        public readonly string $to,
        public readonly int $quantity = 1,
        public readonly ?string $location = null,
    ) {
    }

    /** @return list<string> Every date from `from` to `to`, inclusive. */
    public function dates(): array
    {
        $out = [];
        $day = new \DateTimeImmutable($this->from, new \DateTimeZone('UTC'));
        $last = new \DateTimeImmutable($this->to, new \DateTimeZone('UTC'));
        while ($day <= $last && count($out) < self::MAX_DAYS) {
            $out[] = $day->format('Y-m-d');
            $day = $day->modify('+1 day');
        }
        return $out;
    }
}
