<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Server;

/**
 * One rate limit: `limit` call units per `windowSeconds`, counted per caller IP, per principal, or for everyone
 * (the shop). A tool's `rate_cost` (spec) is how many units one call uses.
 */
final class RateLimitRule
{
    public const PER_IP = 'ip';
    public const PER_PRINCIPAL = 'principal';
    public const ALL = 'all';

    public function __construct(
        public readonly string $scope,
        public readonly int $limit,
        public readonly int $windowSeconds,
    ) {
        if (!in_array($scope, [self::PER_IP, self::PER_PRINCIPAL, self::ALL], true) || $limit < 1 || $windowSeconds < 1) {
            throw new \InvalidArgumentException('Bad rate limit rule.');
        }
    }

    /**
     * The defaults of PLAN-MCP §6.5 for the public storefront door: 60 a minute per IP, 600 an hour for the shop.
     *
     * @return list<self>
     */
    public static function storefrontDefaults(): array
    {
        return [new self(self::PER_IP, 60, 60), new self(self::ALL, 600, 3600)];
    }

    /** @return list<self> 120 a minute per credential. */
    public static function staffDefaults(): array
    {
        return [new self(self::PER_PRINCIPAL, 120, 60)];
    }
}
