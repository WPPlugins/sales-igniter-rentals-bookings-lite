<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Json;

/**
 * What a line was charged, stored on the order line (SPEC R24, PLAN §5):
 *
 *   {v: 1, spec, package, currency, decimals, quantity, unit, total, lines, billable,
 *    window, inputs: {config, window, quantity, party, context}, hash}
 *
 * `inputs.config` is the full normalised pricing config that priced the line (seasons and
 * length rules included), so an extension prices its new end with the same rules.
 * `hash` is the sha256 of the canonical JSON of `inputs`.
 */
final class Snapshot
{
    /**
     * @param list<array<string,mixed>> $lines
     * @param array<string,mixed> $billable
     * @param array<string,mixed> $window
     * @param array<string,mixed> $inputs
     */
    public function __construct(
        public readonly int $v,
        public readonly string $spec,
        public readonly string $package,
        public readonly string $currency,
        public readonly int $decimals,
        public readonly int $quantity,
        public readonly int $unit,
        public readonly int $total,
        public readonly array $lines,
        public readonly array $billable,
        public readonly array $window,
        public readonly array $inputs,
        public readonly string $hash,
    ) {
    }

    public static function fromResult(PriceResult $r): self
    {
        return new self(
            Spec::SNAPSHOT,
            $r->spec,
            $r->package,
            $r->currency,
            $r->decimals,
            $r->quantity,
            $r->unit,
            $r->total,
            array_map(static fn (Line $l): array => $l->toArray(), $r->lines),
            $r->billable->toArray(),
            is_array($r->inputs['window'] ?? null) ? $r->inputs['window'] : [],
            $r->inputs,
            $r->inputsHash,
        );
    }

    /** Never throws: an unusable array gives null. */
    public static function fromArray(mixed $a): ?self
    {
        if (!is_array($a) || !isset($a['v'], $a['spec'], $a['total'])) {
            return null;
        }
        $str = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $int = static fn (mixed $v, int $d): int => is_int($v) || (is_string($v) && is_numeric($v)) ? (int) $v : $d;
        return new self(
            $int($a['v'], 0),
            $str($a['spec']),
            $str($a['package'] ?? ''),
            $str($a['currency'] ?? ''),
            $int($a['decimals'] ?? 2, 2),
            $int($a['quantity'] ?? 1, 1),
            $int($a['unit'] ?? 0, 0),
            $int($a['total'], 0),
            is_array($a['lines'] ?? null) ? array_values($a['lines']) : [],
            is_array($a['billable'] ?? null) ? $a['billable'] : [],
            is_array($a['window'] ?? null) ? $a['window'] : [],
            is_array($a['inputs'] ?? null) ? $a['inputs'] : [],
            $str($a['hash'] ?? ''),
        );
    }

    public static function fromJson(string $json): ?self
    {
        $a = json_decode($json, true);
        return self::fromArray($a);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'v' => $this->v,
            'spec' => $this->spec,
            'package' => $this->package,
            'currency' => $this->currency,
            'decimals' => $this->decimals,
            'quantity' => $this->quantity,
            'unit' => $this->unit,
            'total' => $this->total,
            'lines' => $this->lines,
            'billable' => $this->billable,
            'window' => $this->window,
            'inputs' => $this->inputs,
            'hash' => $this->hash,
        ];
    }

    public function toJson(): string
    {
        return (string) json_encode($this->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * The inputs are intact (hash matches) and were priced under a spec version with the same
     * prices as `$spec` (`Spec::samePrices`: 2.0 and 2.1 price alike, 2.1 only added late fees),
     * by rules that still price them the same way. Package 1.1.0 changed unbilled dates with
     * times (R16): a line priced before it with such a date is not reused for an extension,
     * so the change itself is never billed (R24 then prices both windows today).
     */
    public function usableUnder(string $spec): bool
    {
        return $this->inputs !== [] && hash('sha256', Json::canonical($this->inputs)) === $this->hash && Spec::samePrices($this->spec, $spec)
            && !$this->pricedWithOldTimedUnbilledDates();
    }

    private function pricedWithOldTimedUnbilledDates(): bool
    {
        if ($this->package !== '' && version_compare($this->package, '1.1.0', '>=')) {
            return false;
        }
        $dates = $this->inputs['config']['unbilledDays']['dates'] ?? null;
        foreach (is_array($dates) ? $dates : [] as $row) {
            foreach (['from', 'to'] as $k) {
                if (is_array($row) && is_string($row[$k] ?? null) && preg_match('/\d:\d\d/', $row[$k])) {
                    return true;
                }
            }
        }
        return false;
    }

    /** The config the line was priced with, or null. */
    public function config(): ?PricingConfig
    {
        $c = $this->inputs['config'] ?? null;
        return is_array($c) ? PricingConfig::fromArray($c) : null;
    }
}
