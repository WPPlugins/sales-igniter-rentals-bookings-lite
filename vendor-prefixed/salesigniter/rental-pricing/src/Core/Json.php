<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core;

/** Canonical JSON (keys sorted recursively in objects) for hashes. */
final class Json
{
    /** A scalar input as a string; null, arrays and objects give $default (never a warning). */
    public static function str(mixed $v, string $default = ''): string
    {
        return is_scalar($v) ? (string) $v : $default;
    }

    public static function canonical(mixed $v): string
    {
        return (string) json_encode(self::sort($v), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function sort(mixed $v): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        if (array_is_list($v)) {
            return array_map(static fn (mixed $x): mixed => self::sort($x), $v);
        }
        ksort($v, SORT_STRING);
        foreach ($v as $k => $x) {
            $v[$k] = self::sort($x);
        }
        return $v;
    }
}
