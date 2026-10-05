<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Json;

/**
 * The answer (SPEC R21, R26, R27). Amounts are integer minor units at `decimals`.
 * total = unit × quantity = the sum of the lines (a rounding line makes them agree).
 * When ok is false, error says why and the amounts are 0.
 */
final class PriceResult
{
    /**
     * @param list<Line> $lines
     * @param list<Issue> $warnings
     * @param array<string,mixed> $inputs the request inputs that priced it (for the snapshot)
     */
    public function __construct(
        public readonly bool $ok,
        public readonly ?PriceError $error,
        public readonly int $total,
        public readonly int $unit,
        public readonly int $quantity,
        public readonly string $currency,
        public readonly int $decimals,
        public readonly array $lines,
        public readonly Billable $billable,
        public readonly array $warnings,
        public readonly string $spec,
        public readonly string $package,
        public readonly string $inputsHash,
        public readonly array $inputs = [],
    ) {
    }

    /** @param list<Issue> $warnings */
    public static function failure(PriceError $error, PriceRequest $r, array $warnings = []): self
    {
        $inputs = self::inputsOf($r);
        return new self(false, $error, 0, 0, max(0, $r->quantity), $r->context->currency, $r->context->decimals, [], new Billable(), $warnings, Spec::VERSION, Spec::PACKAGE, hash('sha256', Json::canonical($inputs)), $inputs);
    }

    /** @return array<string,mixed> */
    public static function inputsOf(PriceRequest $r): array
    {
        $ctx = [];
        if ($r->context->location !== null) {
            $ctx['location'] = $r->context->location;
        }
        if ($r->context->routeFee !== null) {
            $ctx['routeFee'] = $r->context->routeFee;
        }
        $ctx['currency'] = ['code' => $r->context->currency, 'decimals' => $r->context->decimals];
        return [
            'config' => $r->config->toArray(),
            'window' => $r->window->toArray(),
            'quantity' => $r->quantity,
            'party' => $r->party?->toArray(),
            'context' => $ctx,
        ];
    }

    /** The first line with this code, or null. */
    public function line(string $code): ?Line
    {
        foreach ($this->lines as $l) {
            if ($l->code === $code) {
                return $l;
            }
        }
        return null;
    }

    /** @return list<string> */
    public function warningCodes(): array
    {
        return array_values(array_unique(array_map(static fn (Issue $i): string => $i->code, $this->warnings)));
    }

    public function snapshot(): Snapshot
    {
        return Snapshot::fromResult($this);
    }

    /**
     * Stable keys; new keys are only ever added.
     *
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return [
            'ok' => $this->ok,
            'error' => $this->error?->toArray(),
            'total' => $this->total,
            'unit' => $this->unit,
            'quantity' => $this->quantity,
            'currency' => $this->currency,
            'decimals' => $this->decimals,
            'lines' => array_map(static fn (Line $l): array => $l->toArray(), $this->lines),
            'billable' => $this->billable->toArray(),
            'warnings' => array_map(static fn (Issue $i): array => $i->toArray(), $this->warnings),
            'spec' => $this->spec,
            'package' => $this->package,
            'inputsHash' => $this->inputsHash,
        ];
    }
}
