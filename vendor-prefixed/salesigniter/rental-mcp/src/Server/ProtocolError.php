<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Server;

/**
 * A JSON-RPC level failure (unknown tool, malformed request, server fault). Tool handlers throw ToolError instead.
 */
final class ProtocolError extends \RuntimeException
{
    public const PARSE_ERROR = -32700;
    public const INVALID_REQUEST = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const INVALID_PARAMS = -32602;
    public const INTERNAL_ERROR = -32603;
    public const HEADER_MISMATCH = -32020;
    public const UNSUPPORTED_VERSION = -32022;

    /**
     * @param array<string, mixed>|null $data
     */
    public function __construct(int $code, string $message, public readonly ?array $data = null)
    {
        parent::__construct($message, $code);
    }
}
