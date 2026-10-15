<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

/**
 * Why a request has no price (SPEC R26): no_rates, invalid_window, window_too_long,
 * feature_unavailable, invalid_quantity, amount_too_large, party_too_large (R56: larger than
 * every group price band; reason `group_up_to_N`). Never an exception.
 */
final class PriceError
{
    public const NO_RATES = 'no_rates';
    public const INVALID_WINDOW = 'invalid_window';
    public const WINDOW_TOO_LONG = 'window_too_long';
    public const FEATURE_UNAVAILABLE = 'feature_unavailable';
    public const INVALID_QUANTITY = 'invalid_quantity';
    public const AMOUNT_TOO_LARGE = 'amount_too_large';
    public const PARTY_TOO_LARGE = 'party_too_large';

    /** @param list<string> $reasons */
    public function __construct(
        public readonly string $code,
        public readonly array $reasons = [],
    ) {
    }

    /** @return array{code:string, reasons:list<string>} */
    public function toArray(): array
    {
        return ['code' => $this->code, 'reasons' => $this->reasons];
    }
}
