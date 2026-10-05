<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Rates;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Decimal;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Time\Period;

/**
 * One price point (SPEC R5): a period and its amount, an optional add-on period that may
 * follow it (R8) and an optional quantity band (R12, Pro). Amounts are fine units
 * (1 major unit = 10,000).
 */
final class Point
{
    public function __construct(
        public readonly Period $period,
        public readonly int $amount,
        public readonly ?Period $addonPeriod = null,
        public readonly ?int $addonAmount = null,
        public readonly ?int $qtyFrom = null,
        public readonly ?int $qtyTo = null,
    ) {
    }

    public function minutes(): int
    {
        return $this->period->minutes();
    }

    public function hasAddon(): bool
    {
        return $this->addonPeriod !== null && $this->addonAmount !== null;
    }

    public function hasBand(): bool
    {
        return $this->qtyFrom !== null || $this->qtyTo !== null;
    }

    public function inBand(int $qty): bool
    {
        return ($this->qtyFrom === null || $qty >= $this->qtyFrom) && ($this->qtyTo === null || $qty <= $this->qtyTo);
    }

    public function withoutAddon(): self
    {
        return new self($this->period, $this->amount, null, null, $this->qtyFrom, $this->qtyTo);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $a = ['period' => $this->period->toString(), 'amount' => Decimal::format($this->amount)];
        if ($this->hasAddon()) {
            $a['addon'] = ['period' => $this->addonPeriod->toString(), 'amount' => Decimal::format((int) $this->addonAmount)];
        }
        if ($this->qtyFrom !== null) {
            $a['qtyFrom'] = $this->qtyFrom;
        }
        if ($this->qtyTo !== null) {
            $a['qtyTo'] = $this->qtyTo;
        }
        return $a;
    }
}
