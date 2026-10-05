<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

/**
 * Two version numbers (PLAN §2.4): the package's SemVer for the PHP API, and the spec
 * version for prices. Every result and snapshot records both.
 */
final class Spec
{
    /** The pricing rules (SPEC.md). "2" = after the classic engines. */
    public const VERSION = '2.0';
    /** The package release (semver, tagged without a "v"). */
    public const PACKAGE = '1.0.0';
    /** The snapshot format. */
    public const SNAPSHOT = 1;
}
