<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Port;

/**
 * Where staff calls and every write are recorded (PLAN-MCP §6.7): who, which AI client, tool, input summary,
 * outcome, time. No message bodies, no names: ids only.
 */
interface AuditLog
{
    public function record(AuditEntry $entry): void;
}
