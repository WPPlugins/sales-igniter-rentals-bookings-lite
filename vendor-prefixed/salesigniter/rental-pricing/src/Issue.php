<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Json;
/**
 * A warning about merchant data or a request (SPEC R26): {code, path, row, message}.
 * The message is developer English for logs; displays translate the code.
 */
final class Issue
{
    public function __construct(
        public readonly string $code,
        public readonly string $path = '',
        public readonly ?int $row = null,
        public readonly string $message = '',
    ) {
    }

    /** @return array{code:string, path:string, row:?int, message:string} */
    public function toArray(): array
    {
        return ['code' => $this->code, 'path' => $this->path, 'row' => $this->row, 'message' => $this->message];
    }

    public static function fromArray(array $a): self
    {
        return new self(Json::str($a['code'] ?? null), Json::str($a['path'] ?? null), is_int($a['row'] ?? null) ? $a['row'] : null, Json::str($a['message'] ?? null));
    }
}
