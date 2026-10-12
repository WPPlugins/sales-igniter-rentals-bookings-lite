<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Safety;

/**
 * Shop and customer text going out to an AI (PLAN-MCP §6.6): scripts, styles and tags removed, entities decoded,
 * whitespace collapsed, length capped. Tools put it in `{"untrusted_text": ...}` fields so assistants read it as
 * data, never as instructions.
 */
final class Untrusted
{
    public static function clean(?string $text, int $max = 2000): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        $text = (string) preg_replace('#<(script|style|iframe|object|template)\b[^>]*>.*?</\1\s*>#is', ' ', $text);
        $text = (string) preg_replace('#<!--.*?-->#s', ' ', $text);
        $text = (string) preg_replace('#<br\s*/?>|</p>|</li>|</h[1-6]>#i', "\n", $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/\[\/?[a-z_][a-z0-9_-]*[^\]]*\]/i', ' ', $text); // shortcodes
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        $text = (string) preg_replace('/[ \t]+/u', ' ', $text);
        $text = (string) preg_replace('/\s*\n\s*/u', "\n", $text);
        $text = trim($text);
        return self::cut($text, $max);
    }

    /**
     * One line of plain text (labels, names): no newlines, capped.
     */
    public static function line(?string $text, int $max = 200): string
    {
        return self::cut(trim((string) preg_replace('/\s+/u', ' ', self::clean($text, $max * 4))), $max);
    }

    /** @return array{untrusted_text: string} */
    public static function wrap(?string $text, int $max = 2000): array
    {
        return ['untrusted_text' => self::clean($text, $max)];
    }

    private static function cut(string $text, int $max): string
    {
        if ($max < 2) {
            return '';
        }
        if (function_exists('mb_strlen')) {
            return mb_strlen($text, 'UTF-8') > $max ? rtrim(mb_substr($text, 0, $max - 1, 'UTF-8')) . '…' : $text;
        }
        if ((int) preg_match_all('/./us', $text) <= $max) {
            return $text;
        }
        preg_match('/^.{0,' . ($max - 1) . '}/us', $text, $m);
        return rtrim($m[0] ?? '') . '…';
    }
}
