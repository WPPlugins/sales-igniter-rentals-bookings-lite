<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Issue;

/** Collects warnings while a config is built or a price is made. */
final class Issues
{
    /** @var list<Issue> */
    private array $list = [];

    public function add(string $code, string $path = '', ?int $row = null, string $message = ''): void
    {
        $this->list[] = new Issue($code, $path, $row, $message);
    }

    public function push(Issue $i): void
    {
        $this->list[] = $i;
    }

    /** @return list<Issue> */
    public function all(): array
    {
        return $this->list;
    }

    public function has(string $code): bool
    {
        foreach ($this->list as $i) {
            if ($i->code === $code) {
                return true;
            }
        }
        return false;
    }
}
