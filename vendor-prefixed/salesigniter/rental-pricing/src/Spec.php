<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

/**
 * Two version numbers (PLAN §2.4): the package's SemVer for the PHP API, and the spec
 * version for prices. Every result and snapshot records both.
 */
final class Spec
{
    /**
     * The pricing rules (SPEC.md). "2" = after the classic engines; 2.1 added late fees (R37–R43);
     * 2.2 added maintenance holds (K6, M1–M8) and service schedules (M9–M15), which price nothing.
     */
    public const VERSION = '2.2';
    /** The package release (semver, tagged without a "v"). */
    public const PACKAGE = '1.3.0';
    /** The snapshot format. */
    public const SNAPSHOT = 1;
    /**
     * The spec versions that price every rental exactly like this one. A minor version that only
     * adds rules (2.1: late fees; 2.2: maintenance) keeps the prices, so a snapshot priced under 2.0 is still the
     * booked rules for an extension or a late fee (R24, SPEC §5.4). A version that changes a
     * price starts a new list.
     */
    public const SAME_PRICES = ['2.0', '2.1', '2.2'];

    /** True when the two spec versions price every rental the same (the same version, or both in SAME_PRICES). */
    public static function samePrices(string $a, string $b): bool
    {
        return $a === $b || (in_array($a, self::SAME_PRICES, true) && in_array($b, self::SAME_PRICES, true));
    }
}
