<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Guests;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Decimal;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Issues;

/**
 * How a party is priced (SPEC R18). Core prices seats and free infants; the fees and
 * child prices need the Pro module (K15).
 *
 *   {mode: off|unit|person, infantsTakeSeat: bool,
 *    included: int (unit mode: guests included per unit),
 *    extraGuestFee: "25", extraGuestFeePer: night|stay,
 *    petFee: "15", petFeePer: night|stay,
 *    childPrice: {type: same|percent|fixed, value: "50"}}
 */
final class GuestsConfig
{
    public const OFF = 'off';
    public const UNIT = 'unit';
    public const PERSON = 'person';
    public const PER_NIGHT = 'night';
    public const PER_STAY = 'stay';

    public function __construct(
        public readonly string $mode = self::OFF,
        public readonly bool $infantsTakeSeat = false,
        public readonly ?int $included = null,
        public readonly int $extraGuestFee = 0,
        public readonly string $extraGuestFeePer = self::PER_NIGHT,
        public readonly int $petFee = 0,
        public readonly string $petFeePer = self::PER_STAY,
        public readonly string $childPriceType = 'same',
        public readonly int $childPrice = 0,
    ) {
    }

    public static function parse(mixed $a, Issues $issues): self
    {
        if (!is_array($a) || $a === []) {
            return new self();
        }
        $mode = in_array($a['mode'] ?? self::OFF, [self::UNIT, self::PERSON], true) ? $a['mode'] : self::OFF;
        $fee = static function (string $key) use ($a, $issues): int {
            if (!isset($a[$key]) || $a[$key] === '' || $a[$key] === null) {
                return 0;
            }
            $f = Decimal::toFine($a[$key]);
            if ($f === null || $f < 0) {
                $issues->add('invalid_amount', 'guests.' . $key, null, 'A guest fee must be a number of 0 or more; it is ignored.');
                return 0;
            }
            return $f;
        };
        $per = static fn (string $key, string $default): string => in_array($a[$key] ?? null, [self::PER_NIGHT, self::PER_STAY], true) ? $a[$key] : $default;
        $included = isset($a['included']) && is_numeric($a['included']) && (int) $a['included'] >= 0 ? (int) $a['included'] : null;
        $child = is_array($a['childPrice'] ?? null) ? $a['childPrice'] : ['type' => $a['childPriceType'] ?? 'same', 'value' => $a['childPriceValue'] ?? 0];
        $type = in_array($child['type'] ?? 'same', ['percent', 'fixed'], true) ? $child['type'] : 'same';
        $value = Decimal::toFine($child['value'] ?? 0) ?? 0;
        if ($value < 0) {
            $issues->add('invalid_amount', 'guests.childPrice.value', null, 'A child price cannot be negative; children pay the full price.');
            $type = 'same';
            $value = 0;
        }
        if ($type === 'percent') {
            $value = min($value, 100 * Decimal::SCALE);
            if ($value === 0) {
                $type = 'same';
            }
        }
        return new self(
            $mode,
            (bool) ($a['infantsTakeSeat'] ?? false),
            $included,
            $fee('extraGuestFee'),
            $per('extraGuestFeePer', self::PER_NIGHT),
            $fee('petFee'),
            $per('petFeePer', self::PER_STAY),
            $type,
            $type === 'same' ? 0 : $value,
        );
    }

    /** Fees or child prices are set: the Pro guest-fee module is needed. */
    public function needsPro(): bool
    {
        if ($this->mode === self::UNIT) {
            return ($this->included !== null && $this->extraGuestFee > 0) || $this->petFee > 0;
        }
        if ($this->mode === self::PERSON) {
            return $this->childPriceType !== 'same';
        }
        return false;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        if ($this->mode === self::OFF) {
            return [];
        }
        $a = ['mode' => $this->mode, 'infantsTakeSeat' => $this->infantsTakeSeat];
        if ($this->included !== null) {
            $a['included'] = $this->included;
        }
        if ($this->extraGuestFee > 0) {
            $a['extraGuestFee'] = Decimal::format($this->extraGuestFee);
            $a['extraGuestFeePer'] = $this->extraGuestFeePer;
        }
        if ($this->petFee > 0) {
            $a['petFee'] = Decimal::format($this->petFee);
            $a['petFeePer'] = $this->petFeePer;
        }
        if ($this->childPriceType !== 'same') {
            $a['childPrice'] = ['type' => $this->childPriceType, 'value' => Decimal::format($this->childPrice)];
        }
        return $a;
    }
}
