<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Issue;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Line;

/**
 * A priced part of a rental: per-unit lines (each Line's amount is ONE unit's amount while
 * the calculation runs) and their sum in minor units.
 */
final class Priced
{
    /**
     * @param list<Line> $lines
     * @param list<Issue> $warnings
     */
    public function __construct(
        public readonly int $minor,
        public readonly array $lines,
        public readonly array $warnings = [],
    ) {
    }

    public static function zero(): self
    {
        return new self(0, []);
    }

    public function plus(self $o): self
    {
        return new self($this->minor + $o->minor, array_merge($this->lines, $o->lines), array_merge($this->warnings, $o->warnings));
    }
}
