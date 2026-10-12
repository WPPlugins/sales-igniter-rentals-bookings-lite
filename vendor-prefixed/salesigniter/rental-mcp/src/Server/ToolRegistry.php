<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Server;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Port\WriteTool;

/**
 * Tool name → handler. A handler is `callable(array $arguments, CallContext $context): array|JsonSerializable`
 * for reads, or a WriteTool. Platforms and add-ons each register the tools they implement; a tool in the contract
 * without a handler is simply not offered.
 */
final class ToolRegistry
{
    /** @var array<string, \Closure|WriteTool> */
    private array $handlers = [];

    public function add(string $name, callable|WriteTool $handler): self
    {
        $this->handlers[$name] = $handler instanceof WriteTool ? $handler : \Closure::fromCallable($handler);
        return $this;
    }

    public function remove(string $name): self
    {
        unset($this->handlers[$name]);
        return $this;
    }

    public function has(string $name): bool
    {
        return isset($this->handlers[$name]);
    }

    public function get(string $name): \Closure|WriteTool|null
    {
        return $this->handlers[$name] ?? null;
    }

    /** @return list<string> */
    public function names(): array
    {
        $names = array_keys($this->handlers);
        sort($names, SORT_STRING);
        return $names;
    }
}
