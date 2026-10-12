<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Safety;

/**
 * Personal data masks for staff tools (PLAN-MCP §6.7): contact details are masked unless the caller asks for them
 * with `include_contact` and is allowed to see them.
 */
final class Mask
{
    public static function email(?string $email): ?string
    {
        if ($email === null || $email === '') {
            return null;
        }
        $at = strrpos($email, '@');
        if ($at === false || $at === 0) {
            return '***';
        }
        $user = substr($email, 0, $at);
        $domain = substr($email, $at + 1);
        $dot = strrpos($domain, '.');
        $tld = $dot === false ? '' : substr($domain, $dot);
        return substr($user, 0, 1) . '***@' . substr($domain, 0, 1) . '***' . $tld;
    }

    public static function phone(?string $phone): ?string
    {
        if ($phone === null || $phone === '') {
            return null;
        }
        $digits = (string) preg_replace('/\D/', '', $phone);
        if (strlen($digits) <= 4) {
            return '***';
        }
        return '***' . substr($digits, -3);
    }
}
