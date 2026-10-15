<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Guests;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Decimal;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Issues;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Party;

/**
 * How a party is priced (SPEC R18). Core prices seats and free infants; the fees and
 * child prices need the Pro module (K15).
 *
 *   {mode: off|unit|person, infantsTakeSeat: bool,
 *    included: int (unit mode: guests included per unit),
 *    extraGuestFee: "25", extraGuestFeePer: night|stay,
 *    petFee: "15", petFeePer: night|stay,
 *    childPrice: {type: same|percent|fixed, value: "50"},
 *    seniorPrice / studentPrice: {type, value} (like childPrice),
 *    customPrices: {id: {type, value}} or [{id, type, value}] (the store's own types, at most 3),
 *    group: {price?, upTo?, bands?: [{upTo, price}], use?: private|always}}   (R56, person mode only)
 */
final class GuestsConfig
{
    public const OFF = 'off';
    public const UNIT = 'unit';
    public const PERSON = 'person';
    public const PER_NIGHT = 'night';
    public const PER_STAY = 'stay';
    /** R56: the group price applies to private bookings only (default), or to every booking of the product. */
    public const GROUP_PRIVATE = 'private';
    public const GROUP_ALWAYS = 'always';
    /** The store's own guest types with a price (PLAN §8.1: up to three). */
    public const MAX_CUSTOM_PRICES = 3;
    /** The price of a guest type that pays the seat price. */
    public const SAME = ['type' => 'same', 'value' => 0];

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
        /** @var array{type:string, value:int} */
        public readonly array $seniorPrice = self::SAME,
        /** @var array{type:string, value:int} */
        public readonly array $studentPrice = self::SAME,
        /** @var array<string, array{type:string, value:int}> custom type id => price, sorted by id, `same` left out */
        public readonly array $customPrices = [],
        /** @var list<array{upTo:?int, price:int}> R56 bands, smallest upTo first, an open band (upTo null) last */
        public readonly array $group = [],
        public readonly string $groupUse = self::GROUP_PRIVATE,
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
        $senior = self::typePrice($a['seniorPrice'] ?? null, 'guests.seniorPrice', $issues);
        $student = self::typePrice($a['studentPrice'] ?? null, 'guests.studentPrice', $issues);
        $custom = self::customPrices($a['customPrices'] ?? null, $issues);
        [$group, $use] = self::group($a['group'] ?? null, $issues);
        if ($group !== [] && $mode !== self::PERSON) {
            $issues->add('group_needs_person_mode', 'guests.group', null, 'A group price needs per-person guests; it is ignored.');
            $group = [];
            $use = self::GROUP_PRIVATE;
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
            $senior,
            $student,
            $custom,
            $group,
            $use,
        );
    }

    /**
     * A guest type's price, like the child price (R18): `same` (the seat price), `percent` off the seat price (capped
     * at 100; 0 reads `same`) or a `fixed` amount (capped at the seat price when priced). A negative value reads
     * `same`, with a warning.
     *
     * @return array{type:string, value:int}
     */
    public static function typePrice(mixed $raw, string $path, Issues $issues): array
    {
        if (!is_array($raw)) {
            return self::SAME;
        }
        $type = in_array($raw['type'] ?? 'same', ['percent', 'fixed'], true) ? $raw['type'] : 'same';
        if ($type === 'same') {
            return self::SAME;
        }
        $value = Decimal::toFine($raw['value'] ?? 0);
        if ($value === null || $value < 0) {
            $issues->add('invalid_amount', $path . '.value', null, 'A guest type price must be a number of 0 or more; the type pays the full price.');
            return self::SAME;
        }
        if ($type === 'percent') {
            $value = min($value, 100 * Decimal::SCALE);
            if ($value === 0) {
                return self::SAME;
            }
        }
        return ['type' => $type, 'value' => $value];
    }

    /** @return array<string, array{type:string, value:int}> */
    private static function customPrices(mixed $raw, Issues $issues): array
    {
        if (!is_array($raw) || $raw === []) {
            return [];
        }
        $out = [];
        $seen = 0;
        foreach ($raw as $k => $row) {
            $path = 'guests.customPrices[' . (is_int($k) ? $k : json_encode((string) $k)) . ']';
            if (!is_array($row)) {
                $issues->add('invalid_row', $path, is_int($k) ? $k : null, 'A guest type price must be an object; it is ignored.');
                continue;
            }
            $id = Party::typeId(is_int($k) ? ($row['id'] ?? $row['code'] ?? null) : $k);
            if ($id === null) {
                $issues->add('invalid_guest_type', $path, is_int($k) ? $k : null, 'A guest type needs an id of letters, digits, "_" or "-", starting with a letter; it is ignored.');
                continue;
            }
            if (array_key_exists($id, $out)) {
                $issues->add('invalid_guest_type', $path, is_int($k) ? $k : null, 'The guest type "' . $id . '" is listed twice; the first price is used.');
                continue;
            }
            if (++$seen > self::MAX_CUSTOM_PRICES) {
                $issues->add('too_many_guest_types', $path, is_int($k) ? $k : null, 'At most ' . self::MAX_CUSTOM_PRICES . ' own guest types have a price; "' . $id . '" pays the full price.');
                continue;
            }
            $price = self::typePrice(is_array($row['price'] ?? null) ? $row['price'] : $row, $path, $issues);
            $out[$id] = $price;
        }
        $out = array_filter($out, static fn (array $p): bool => $p['type'] !== 'same');
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * R56: {price?, upTo?, bands?: [{upTo, price}], use?}. `price` with `upTo` is one more band; `upTo` missing or
     * null means no limit. Bands are sorted by upTo; a band with the same upTo as an earlier one is dropped.
     *
     * @return array{0: list<array{upTo:?int, price:int}>, 1: string}
     */
    private static function group(mixed $raw, Issues $issues): array
    {
        if (!is_array($raw) || $raw === []) {
            return [[], self::GROUP_PRIVATE];
        }
        $use = $raw['use'] ?? self::GROUP_PRIVATE;
        if (!in_array($use, [self::GROUP_PRIVATE, self::GROUP_ALWAYS], true)) {
            $issues->add('invalid_mode', 'guests.group.use', null, 'The group price applies to "private" bookings or "always"; private bookings are used.');
            $use = self::GROUP_PRIVATE;
        }
        $band = static function (mixed $row, string $path, ?int $index) use ($issues): ?array {
            if (!is_array($row)) {
                $issues->add('invalid_band', $path, $index, 'A group price band must be an object; it is ignored.');
                return null;
            }
            $price = isset($row['price']) && $row['price'] !== '' ? Decimal::toFine($row['price']) : null;
            if ($price === null || $price < 0) {
                $issues->add('invalid_amount', $path . '.price', $index, 'A group price must be an amount of 0 or more; the band is ignored.');
                return null;
            }
            $upTo = $row['upTo'] ?? $row['up_to'] ?? null;
            if ($upTo !== null && $upTo !== '') {
                if (!is_numeric($upTo) || (int) $upTo != $upTo || (int) $upTo < 1) {
                    $issues->add('invalid_band', $path . '.upTo', $index, 'A group size must be a whole number of 1 or more; the band is ignored.');
                    return null;
                }
                $upTo = (int) $upTo;
            } else {
                $upTo = null;
            }
            return ['upTo' => $upTo, 'price' => $price];
        };
        $bands = [];
        if (is_array($raw['bands'] ?? null)) {
            foreach (array_values($raw['bands']) as $i => $row) {
                $b = $band($row, 'guests.group.bands[' . $i . ']', $i);
                if ($b !== null) {
                    $bands[] = $b;
                }
            }
        } elseif (isset($raw['bands'])) {
            $issues->add('invalid_band', 'guests.group.bands', null, 'The group price bands must be a list; they are ignored.');
        }
        if (isset($raw['price']) && $raw['price'] !== '' && $raw['price'] !== null) {
            $b = $band(['price' => $raw['price'], 'upTo' => $raw['upTo'] ?? $raw['up_to'] ?? null], 'guests.group', null);
            if ($b !== null) {
                $bands[] = $b;
            }
        }
        usort($bands, static fn (array $x, array $y): int => [$x['upTo'] === null, $x['upTo']] <=> [$y['upTo'] === null, $y['upTo']]);
        $out = [];
        foreach ($bands as $b) {
            if ($out !== [] && $out[count($out) - 1]['upTo'] === $b['upTo']) {
                $issues->add('invalid_band', 'guests.group', null, 'Two group price bands have the same size; the first is used.');
                continue;
            }
            $out[] = $b;
        }
        return [$out, $out === [] ? self::GROUP_PRIVATE : $use];
    }

    /** Fees or child prices are set: the Pro guest-fee module is needed. */
    public function needsPro(): bool
    {
        if ($this->mode === self::UNIT) {
            return ($this->included !== null && $this->extraGuestFee > 0) || $this->petFee > 0;
        }
        if ($this->mode === self::PERSON) {
            return $this->childPriceType !== 'same' || $this->hasTypePrices() || $this->group !== [];
        }
        return false;
    }

    /** Seniors, students or the store's own types have a price of their own (Pro, R18). */
    public function hasTypePrices(): bool
    {
        return $this->seniorPrice['type'] !== 'same' || $this->studentPrice['type'] !== 'same' || $this->customPrices !== [];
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
        $price = static fn (array $p): array => ['type' => $p['type'], 'value' => Decimal::format($p['value'])];
        if ($this->seniorPrice['type'] !== 'same') {
            $a['seniorPrice'] = $price($this->seniorPrice);
        }
        if ($this->studentPrice['type'] !== 'same') {
            $a['studentPrice'] = $price($this->studentPrice);
        }
        if ($this->customPrices !== []) {
            $a['customPrices'] = array_map($price, $this->customPrices);
        }
        if ($this->group !== []) {
            $a['group'] = [
                'bands' => array_map(static fn (array $b): array => ['upTo' => $b['upTo'], 'price' => Decimal::format($b['price'])], $this->group),
                'use' => $this->groupUse,
            ];
        }
        return $a;
    }
}
