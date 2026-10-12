<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

final class SearchResults implements \JsonSerializable
{
    /**
     * @param list<SearchHit> $results
     */
    public function __construct(
        public readonly array $results,
        public readonly ?string $nextCursor,
        public readonly bool $datesChecked,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return ['results' => $this->results, 'next_cursor' => $this->nextCursor, 'dates_checked' => $this->datesChecked];
    }
}
