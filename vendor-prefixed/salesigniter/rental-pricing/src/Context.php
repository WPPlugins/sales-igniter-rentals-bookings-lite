<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Json;
/**
 * Who is asking and in what money (SPEC R19, R21, R22):
 *
 *  - currency {code, decimals}: the pricing currency (the store's base currency on
 *    Magento and WooCommerce, the shop currency on Shopify); decimals 0–4, default 2.
 *  - location: the location rule the adapter resolved for the LINE's location (Pro):
 *    {mode: replace|percent|amount, rates?, percent?, amount?, id?}.
 *  - routeFee: the one-way route fee per unit (Pro), a decimal.
 *  - channel: quote|cart|order|admin|extension|subscription|rest|day|search|late (recorded).
 *  - quotedAt: recorded only; no rule reads it (R4).
 *  - maxWindowDays: longer windows answer window_too_long (default 1,100).
 */
final class Context
{
    public const DEFAULT_MAX_WINDOW_DAYS = 1100;

    /**
     * @param array<string,mixed>|null $location
     */
    public function __construct(
        public readonly string $currency = 'USD',
        public readonly int $decimals = 2,
        public readonly ?array $location = null,
        public readonly string|int|float|null $routeFee = null,
        public readonly string $channel = 'quote',
        public readonly ?string $quotedAt = null,
        public readonly int $maxWindowDays = self::DEFAULT_MAX_WINDOW_DAYS,
        public readonly bool $trace = false,
    ) {
    }

    public static function default(): self
    {
        return new self();
    }

    public static function fromArray(array $a): self
    {
        $cur = $a['currency'] ?? 'USD';
        $code = Json::str(is_array($cur) ? ($cur['code'] ?? null) : $cur, 'USD');
        $decimals = is_array($cur) && isset($cur['decimals']) ? (int) $cur['decimals'] : (int) ($a['decimals'] ?? 2);
        $route = $a['routeFee'] ?? null;
        return new self(
            $code,
            max(0, min(4, $decimals)),
            is_array($a['location'] ?? null) ? $a['location'] : null,
            is_string($route) || is_int($route) || is_float($route) ? $route : null,
            Json::str($a['channel'] ?? null, 'quote'),
            is_scalar($a['quotedAt'] ?? null) ? (string) $a['quotedAt'] : null,
            max(1, (int) ($a['maxWindowDays'] ?? self::DEFAULT_MAX_WINDOW_DAYS)),
            (bool) ($a['trace'] ?? false),
        );
    }

    public function with(array $changes): self
    {
        return self::fromArray(array_merge($this->toArray(), $changes));
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $a = ['currency' => ['code' => $this->currency, 'decimals' => $this->decimals], 'channel' => $this->channel];
        if ($this->location !== null) {
            $a['location'] = $this->location;
        }
        if ($this->routeFee !== null) {
            $a['routeFee'] = $this->routeFee;
        }
        if ($this->quotedAt !== null) {
            $a['quotedAt'] = $this->quotedAt;
        }
        if ($this->maxWindowDays !== self::DEFAULT_MAX_WINDOW_DAYS) {
            $a['maxWindowDays'] = $this->maxWindowDays;
        }
        return $a;
    }
}
