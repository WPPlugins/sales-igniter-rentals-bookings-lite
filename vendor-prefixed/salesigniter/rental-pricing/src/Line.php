<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Json;
/**
 * One explained amount (SPEC R27). Displays print lines and never recompute.
 *
 *  - code:       what produced it (rate, addon, increment, prorata, departure, group,
 *                season_percent, season_amount, weekday_percent, weekday_amount,
 *                length_percent, length_amount,
 *                location_percent, location_amount, minimum, fee, extra_guests, pets,
 *                children, seniors, students, guest_type, infants, route_fee, already_paid,
 *                previous_price, rounding, closed_days)
 *  - kind:       rate | season | weekday | length | location | minimum | fee | guest | route |
 *                adjustment | rounding | info (amount 0, display only: closed_days, R58)
 *  - labelKey:   a translation key, never English; params fill it
 *  - amount:     minor units for the whole line (all units)
 *  - unitAmount: minor units for one unit, for per-unit lines (null for line-level ones)
 *  - basis:      {count, unit, rate} when the amount is count × rate (rate is a decimal string)
 *  - range:      {from, to} wall-clock range the line covers, when it covers part of it
 */
final class Line
{
    public const KINDS = ['rate', 'season', 'weekday', 'length', 'location', 'minimum', 'fee', 'guest', 'route', 'adjustment', 'rounding', 'info'];

    /**
     * @param array<string,mixed> $params
     * @param array{count:int|float, unit:string, rate:string}|null $basis
     * @param array{from:string, to:string}|null $range
     */
    public function __construct(
        public readonly string $code,
        public readonly string $kind,
        public readonly string $labelKey,
        public readonly array $params,
        public readonly int $amount,
        public readonly ?int $unitAmount = null,
        public readonly ?array $basis = null,
        public readonly ?array $range = null,
    ) {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $a = [
            'code' => $this->code,
            'kind' => $this->kind,
            'labelKey' => $this->labelKey,
            'params' => $this->params,
            'amount' => $this->amount,
        ];
        if ($this->unitAmount !== null) {
            $a['unitAmount'] = $this->unitAmount;
        }
        if ($this->basis !== null) {
            $a['basis'] = $this->basis;
        }
        if ($this->range !== null) {
            $a['range'] = $this->range;
        }
        return $a;
    }

    public static function fromArray(array $a): self
    {
        return new self(
            Json::str($a['code'] ?? null),
            Json::str($a['kind'] ?? null, 'adjustment'),
            Json::str($a['labelKey'] ?? null),
            is_array($a['params'] ?? null) ? $a['params'] : [],
            (int) ($a['amount'] ?? 0),
            isset($a['unitAmount']) ? (int) $a['unitAmount'] : null,
            is_array($a['basis'] ?? null) ? $a['basis'] : null,
            is_array($a['range'] ?? null) ? $a['range'] : null,
        );
    }
}
