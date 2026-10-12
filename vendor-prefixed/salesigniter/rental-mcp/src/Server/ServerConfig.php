<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Server;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Spec\ToolSpec;

/**
 * How one door behaves. `audiences` decides which contract tools it offers (the storefront door: storefront only).
 */
final class ServerConfig
{
    /**
     * @param list<string> $audiences
     * @param list<string>|null $allowedOrigins Exact origins ("https://shop.example") a browser may call from; a
     *        request with another Origin header gets 403. Null accepts any Origin (only for in-process use).
     * @param list<RateLimitRule> $rateLimits
     */
    public function __construct(
        public readonly string $name,
        public readonly string $version,
        public readonly ?string $title = null,
        public readonly ?string $instructions = null,
        public readonly array $audiences = [ToolSpec::AUDIENCE_STOREFRONT],
        public readonly ?array $allowedOrigins = null,
        public readonly array $rateLimits = [],
        public readonly bool $validateOutput = true,
        public readonly int $listTtlMs = 300000,
        public readonly string $cacheScope = 'public',
    ) {
    }
}
