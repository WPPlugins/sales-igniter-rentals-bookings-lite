<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Http;

/**
 * A transport-neutral HTTP request: each platform's door (WordPress REST route, Magento controller, Laravel route)
 * builds one and hands it to Server::handle().
 */
final class Request
{
    /** @var array<string, string> Lower-cased header names. */
    public readonly array $headers;

    /**
     * @param array<string, string|list<string>> $headers Any case; list values are joined with ", ".
     */
    public function __construct(
        public readonly string $method,
        array $headers,
        public readonly string $body,
        public readonly ?string $ip = null,
    ) {
        $normal = [];
        foreach ($headers as $name => $value) {
            $normal[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : $value;
        }
        $this->headers = $normal;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
