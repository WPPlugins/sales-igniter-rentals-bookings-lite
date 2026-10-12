<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

/**
 * An amount: integer minor units plus the currency (the pricing engine's own form), shown as a decimal string.
 */
final class Money implements \JsonSerializable
{
    public function __construct(
        public readonly int $minor,
        public readonly string $currency,
        public readonly int $decimals = 2,
    ) {
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \InvalidArgumentException('Currency must be an ISO 4217 code.');
        }
    }

    public static function of(int $minor, string $currency, int $decimals = 2): self
    {
        return new self($minor, strtoupper($currency), $decimals);
    }

    /**
     * From a decimal amount (string or float), rounded half away from zero to the currency's decimals.
     */
    public static function fromDecimal(string|float|int $amount, string $currency, int $decimals = 2): self
    {
        $minor = (int) round((float) $amount * (10 ** $decimals), 0, PHP_ROUND_HALF_UP);
        return new self($minor, strtoupper($currency), $decimals);
    }

    public function amount(): string
    {
        if ($this->decimals <= 0) {
            return (string) $this->minor;
        }
        $abs = (string) abs($this->minor);
        $abs = str_pad($abs, $this->decimals + 1, '0', STR_PAD_LEFT);
        return ($this->minor < 0 ? '-' : '') . substr($abs, 0, -$this->decimals) . '.' . substr($abs, -$this->decimals);
    }

    /** @return array{amount: string, currency: string, minor: int} */
    public function jsonSerialize(): array
    {
        return ['amount' => $this->amount(), 'currency' => $this->currency, 'minor' => $this->minor];
    }
}
