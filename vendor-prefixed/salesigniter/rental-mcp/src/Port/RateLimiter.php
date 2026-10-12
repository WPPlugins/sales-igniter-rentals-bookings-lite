<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Port;

/**
 * Counts calls per key in a fixed window. The platform stores the counters (WordPress transients or Lite's
 * RateLimit, Magento cache, Laravel's limiter).
 */
interface RateLimiter
{
    /**
     * Records `$cost` calls under `$key`. Returns null when allowed, or the seconds to wait when the window's
     * `$limit` would be passed (and records nothing).
     */
    public function attempt(string $key, int $limit, int $windowSeconds, int $cost = 1): ?int;
}
