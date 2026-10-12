<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

final class CalendarDay implements \JsonSerializable
{
    public const FREE = 'free';
    public const FEW_LEFT = 'few_left';
    public const BOOKED = 'booked';
    public const CLOSED = 'closed';

    public function __construct(
        public readonly string $date,
        public readonly string $status,
    ) {
        if (!in_array($status, [self::FREE, self::FEW_LEFT, self::BOOKED, self::CLOSED], true)) {
            throw new \InvalidArgumentException('Unknown day status ' . $status);
        }
    }

    /** @return array{date: string, status: string} */
    public function jsonSerialize(): array
    {
        return ['date' => $this->date, 'status' => $this->status];
    }
}
