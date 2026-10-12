<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Storefront;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Time\LocalMoment;

final class SearchQuery
{
    public function __construct(
        public readonly ?string $text = null,
        public readonly ?LocalMoment $start = null,
        public readonly ?LocalMoment $end = null,
        public readonly int $quantity = 1,
        public readonly ?string $location = null,
        public readonly int $limit = 10,
        public readonly ?string $cursor = null,
    ) {
    }

    public function hasDates(): bool
    {
        return $this->start !== null && $this->end !== null;
    }

    /** The offset a cursor stands for (cursors are opaque "o:<offset>" strings made by offsetCursor()). */
    public function offset(): int
    {
        if ($this->cursor !== null && preg_match('/^o:(\d{1,6})$/', $this->cursor, $m) === 1) {
            return (int) $m[1];
        }
        return 0;
    }

    public static function offsetCursor(int $offset): string
    {
        return 'o:' . $offset;
    }
}
