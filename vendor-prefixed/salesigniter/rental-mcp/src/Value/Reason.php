<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Safety\Untrusted;

/**
 * Why a period is not available.
 */
final class Reason implements \JsonSerializable
{
    public const CLOSED_DAY = 'closed_day';
    public const OUTSIDE_HOURS = 'outside_hours';
    public const MIN_LENGTH = 'min_length';
    public const MAX_LENGTH = 'max_length';
    public const TOO_FAR_AHEAD = 'too_far_ahead';
    public const TOO_SOON = 'too_soon';
    public const NOT_ENOUGH_STOCK = 'not_enough_stock';
    public const NOT_BOOKABLE = 'not_bookable';
    public const OTHER = 'other';
    public const CODES = [self::CLOSED_DAY, self::OUTSIDE_HOURS, self::MIN_LENGTH, self::MAX_LENGTH, self::TOO_FAR_AHEAD,
        self::TOO_SOON, self::NOT_ENOUGH_STOCK, self::NOT_BOOKABLE, self::OTHER];

    public function __construct(
        public readonly string $code,
        public readonly string $message,
    ) {
        if (!in_array($code, self::CODES, true)) {
            throw new \InvalidArgumentException('Unknown reason ' . $code);
        }
    }

    /** @return array{code: string, message: string} */
    public function jsonSerialize(): array
    {
        return ['code' => $this->code, 'message' => Untrusted::line($this->message, 300)];
    }
}
