<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp;

/**
 * Package identity. VERSION follows the git tag (no "v" prefix); CONTRACT is the tool contract revision every
 * platform serves (the spec files under spec/, `x-rental-mcp.contract`).
 */
final class Package
{
    public const VERSION = '0.5.0';
    public const CONTRACT = 1;

    /** Protocol versions answered, newest first. The first is the modern (2026-07-28) revision. */
    public const MODERN_VERSIONS = ['2026-07-28'];

    /** Initialize-handshake revisions still answered (legacy era). */
    public const LEGACY_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    /** @return list<string> */
    public static function supportedVersions(): array
    {
        return array_merge(self::MODERN_VERSIONS, self::LEGACY_VERSIONS);
    }
}
