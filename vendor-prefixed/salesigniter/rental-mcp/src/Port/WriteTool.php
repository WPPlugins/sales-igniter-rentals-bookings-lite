<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Port;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Server\CallContext;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\Preview;

/**
 * A write tool never applies on the first call (PLAN-MCP §6.4): preview() says what would change and returns a
 * fingerprint of the data it read; confirm_change later calls apply() with the same input and that fingerprint,
 * and apply() throws ToolError(conflict) when the data no longer matches it.
 */
interface WriteTool
{
    /**
     * @param array<string, mixed> $arguments
     */
    public function preview(array $arguments, CallContext $context): Preview;

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>|\JsonSerializable
     */
    public function apply(array $arguments, CallContext $context, string $fingerprint): array|\JsonSerializable;
}
