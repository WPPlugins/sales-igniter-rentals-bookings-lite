<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Decimal;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Num;

/**
 * The pricing card (SPEC R28): the product's rate rows with per-day (or, under a day,
 * per-hour) equivalents computed with the same month (30 days) and year (365 days) as
 * the engine, plus the "from" row, the fee and the minimum. Amounts are minor units.
 * Seasons and length rules are not on the card: the quote shows them as lines.
 */
final class Card
{
    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed>|null $from
     */
    public function __construct(
        public readonly array $rows,
        public readonly ?array $from,
        public readonly ?int $perRentalFee,
        public readonly ?int $minimumCharge,
        public readonly string $currency,
        public readonly int $decimals,
    ) {
    }

    public static function build(PricingConfig $c, Context $ctx): self
    {
        $dec = $ctx->decimals;
        $rows = [];
        $from = null;
        $points = $c->rates->points;
        usort($points, static fn ($a, $b): int => [$a->minutes(), $a->amount] <=> [$b->minutes(), $b->amount]);
        foreach ($points as $p) {
            $m = $p->minutes();
            $row = ['period' => $p->period->toString(), 'amount' => Decimal::fineToMinor($p->amount, $dec)];
            if ($m >= 1440) {
                $row['perDay'] = Decimal::fineToMinor(Num::mulDiv($p->amount, 1440, $m), $dec);
            } else {
                $row['perHour'] = Decimal::fineToMinor(Num::mulDiv($p->amount, 60, $m), $dec);
            }
            if ($p->hasAddon()) {
                $row['addon'] = ['period' => $p->addonPeriod->toString(), 'amount' => Decimal::fineToMinor((int) $p->addonAmount, $dec)];
            }
            if ($p->qtyFrom !== null) {
                $row['qtyFrom'] = $p->qtyFrom;
            }
            if ($p->qtyTo !== null) {
                $row['qtyTo'] = $p->qtyTo;
            }
            $rows[] = $row;
            if ($p->hasBand()) {
                continue;
            }
            $key = isset($row['perDay']) ? 'perDay' : 'perHour';
            if ($from === null || ($key === 'perDay' && ($from['unit'] === 'hour' || $row['perDay'] < $from['amount']))
                || ($key === 'perHour' && $from['unit'] === 'hour' && $row['perHour'] < $from['amount'])) {
                $from = ['amount' => $row[$key], 'unit' => $key === 'perDay' ? 'day' : 'hour', 'period' => $row['period']];
            }
        }
        return new self(
            $rows,
            $from,
            $c->perRentalFee !== null ? Decimal::fineToMinor($c->perRentalFee, $dec) : null,
            $c->minimumCharge !== null ? Decimal::fineToMinor($c->minimumCharge, $dec) : null,
            $ctx->currency,
            $dec,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'rows' => $this->rows,
            'from' => $this->from,
            'perRentalFee' => $this->perRentalFee,
            'minimumCharge' => $this->minimumCharge,
            'currency' => $this->currency,
            'decimals' => $this->decimals,
        ];
    }
}
