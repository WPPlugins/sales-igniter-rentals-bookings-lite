<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

/**
 * A party (SPEC R18): guests, or a breakdown into adults / children / seniors / students / up to the store's own
 * guest types (`custom`, {id: count}), plus infants and pets. When any part of the breakdown is given, guests = the
 * breakdown's sum (infants and pets are never "guests"). `private` (R56, R57): the party books privately and the
 * product's group price applies.
 */
final class Party
{
    /** At most this many custom type ids are kept apart; the counts of any more are added to the "_" bucket. */
    public const MAX_CUSTOM = 20;
    /** The bucket of custom guests whose type id cannot be read: they count as guests and pay the seat price. */
    public const UNTYPED = '_';

    /**
     * @param array<string,int> $custom the store's own guest types, id => count (sorted by id, no zero counts)
     */
    public function __construct(
        public readonly int $guests = 0,
        public readonly int $adults = 0,
        public readonly int $children = 0,
        public readonly int $infants = 0,
        public readonly int $pets = 0,
        public readonly int $seniors = 0,
        public readonly int $students = 0,
        public readonly array $custom = [],
        public readonly bool $private = false,
    ) {
    }

    /**
     * {guests?, adults?, children?, seniors?, students?, custom?: {id: count} | [{id, count}], infants?, pets?,
     *  private?}
     */
    public static function fromArray(array $a): self
    {
        $n = static fn (mixed $v): int => max(0, (int) (is_numeric($v) ? $v : 0));
        $adults = $n($a['adults'] ?? null);
        $children = $n($a['children'] ?? null);
        $seniors = $n($a['seniors'] ?? null);
        $students = $n($a['students'] ?? null);
        $custom = self::customOf($a['custom'] ?? null, $n);
        $typed = $adults + $children + $seniors + $students + array_sum($custom);
        $guests = $typed > 0 ? $typed : $n($a['guests'] ?? null);
        $p = $a['private'] ?? false;
        $private = $p === true || $p === 1 || (is_string($p) && in_array(strtolower(trim($p)), ['1', 'true', 'yes'], true));
        return new self($guests, $adults, $children, $n($a['infants'] ?? null), $n($a['pets'] ?? null), $seniors, $students, $custom, $private);
    }

    /** A custom guest type id: lower-case letters, digits, `_` and `-`, starting with a letter, 1-40 long. */
    public static function typeId(mixed $v): ?string
    {
        if (!is_string($v) && !is_int($v)) {
            return null;
        }
        $id = strtolower(trim((string) $v));
        return preg_match('/^[a-z][a-z0-9_-]{0,39}$/', $id) === 1 ? $id : null;
    }

    /**
     * @param callable(mixed):int $n
     * @return array<string,int>
     */
    private static function customOf(mixed $raw, callable $n): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $k => $v) {
            if (is_array($v)) {
                $id = $v['id'] ?? $v['code'] ?? null;
                $count = $n($v['count'] ?? null);
            } else {
                $id = is_int($k) ? null : $k;
                $count = $n($v);
            }
            if ($count === 0) {
                continue;
            }
            $id = self::typeId($id) ?? self::UNTYPED;
            if ($id !== self::UNTYPED && !isset($out[$id]) && count($out) - (isset($out[self::UNTYPED]) ? 1 : 0) >= self::MAX_CUSTOM) {
                $id = self::UNTYPED;
            }
            $out[$id] = ($out[$id] ?? 0) + $count;
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    public function isEmpty(): bool
    {
        return $this->guests === 0 && $this->infants === 0 && $this->pets === 0;
    }

    /**
     * The five classic keys always; seniors, students, custom and private only when set, so a party without them
     * gives the same inputs (and inputs hash) as before package 1.5.0.
     *
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        $a = ['guests' => $this->guests, 'adults' => $this->adults, 'children' => $this->children, 'infants' => $this->infants, 'pets' => $this->pets];
        if ($this->seniors > 0) {
            $a['seniors'] = $this->seniors;
        }
        if ($this->students > 0) {
            $a['students'] = $this->students;
        }
        if ($this->custom !== []) {
            $a['custom'] = $this->custom;
        }
        if ($this->private) {
            $a['private'] = true;
        }
        return $a;
    }
}
