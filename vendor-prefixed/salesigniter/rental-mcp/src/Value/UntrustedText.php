<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Safety\Untrusted;

/**
 * Shop or customer text, cleaned and labelled as data: serialises to {"untrusted_text": "..."}.
 */
final class UntrustedText implements \JsonSerializable
{
    public readonly string $text;

    public function __construct(?string $raw, int $max = 2000)
    {
        $this->text = Untrusted::clean($raw, $max);
    }

    public static function orNull(?string $raw, int $max = 2000): ?self
    {
        $text = new self($raw, $max);
        return $text->text === '' ? null : $text;
    }

    /** @return array{untrusted_text: string} */
    public function jsonSerialize(): array
    {
        return ['untrusted_text' => $this->text];
    }
}
