<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Error;

/**
 * Thrown by tool handlers (and the core) for an answer the model can act on. The server turns it into a tool
 * result with `isError: true`; it never becomes a JSON-RPC error.
 */
final class ToolError extends \RuntimeException
{
    /**
     * @param array<string, mixed> $details Extra machine-readable facts (e.g. `rule`, `violations`). No personal data.
     */
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message = '',
        public readonly array $details = [],
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message !== '' ? $message : $errorCode->defaultMessage());
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function of(ErrorCode $code, string $message = '', array $details = []): self
    {
        return new self($code, $message, $details);
    }

    /** @return array{code: string, message: string, details?: array<string, mixed>, retry_after?: int} */
    public function toArray(): array
    {
        $out = ['code' => $this->errorCode->value, 'message' => $this->getMessage()];
        if ($this->details !== []) {
            $out['details'] = $this->details;
        }
        if ($this->retryAfter !== null) {
            $out['retry_after'] = $this->retryAfter;
        }
        return $out;
    }
}
