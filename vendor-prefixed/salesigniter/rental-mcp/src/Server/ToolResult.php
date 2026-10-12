<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Server;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Error\ToolError;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Support\Json;

/**
 * The outcome of one tool call: structured data (matching the tool's outputSchema) or an error.
 */
final class ToolResult
{
    /**
     * @param array<string, mixed> $structured
     */
    private function __construct(
        public readonly array $structured,
        public readonly bool $isError,
        public readonly ?ToolError $error = null,
    ) {
    }

    /**
     * @param array<string, mixed> $structured
     */
    public static function ok(array $structured): self
    {
        return new self($structured, false);
    }

    public static function fromError(ToolError $error): self
    {
        return new self(['error' => $error->toArray()], true, $error);
    }

    /**
     * Text for clients that read only `content`: the JSON itself (MCP's backwards-compatible form), or the error.
     */
    public function text(): string
    {
        if ($this->isError && $this->error !== null) {
            return 'Error (' . $this->error->errorCode->value . '): ' . $this->error->getMessage();
        }
        return Json::encode($this->structured);
    }

    /**
     * The MCP CallToolResult.
     *
     * @return array<string, mixed>
     */
    public function toMcp(bool $modern): array
    {
        $out = $modern ? ['resultType' => 'complete'] : [];
        $out['content'] = [['type' => 'text', 'text' => $this->text()]];
        $out['structuredContent'] = $this->structured;
        $out['isError'] = $this->isError;
        return $out;
    }
}
