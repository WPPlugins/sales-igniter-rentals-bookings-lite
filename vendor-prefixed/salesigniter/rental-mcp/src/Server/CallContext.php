<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Server;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Spec\ToolSpec;

/**
 * Who is calling, through what, for one request. Doors fill `principal` from their own auth (null for the public
 * storefront door) and `person` with the human behind it when one person can hold several credentials (a WordPress
 * user with several Application Passwords): per-person rate limits count all of them together. The model never sets
 * any of it. On the staff door a `clientName` the door set (the credential's name) stays; what the AI app says it
 * is goes into the `reported_client` attribute. `attributes` carries trusted extras from an in-process caller
 * (e.g. the chat's page product id or the visitor's time zone), never from tool arguments.
 */
final class CallContext
{
    /**
     * @param list<string> $scopes
     * @param array<string, scalar|null> $attributes
     */
    public function __construct(
        public readonly string $audience = ToolSpec::AUDIENCE_STOREFRONT,
        public readonly ?string $principal = null,
        public readonly array $scopes = ['rentals:read'],
        public readonly ?string $clientName = null,
        public readonly ?string $clientVersion = null,
        public readonly ?string $protocolVersion = null,
        public readonly ?string $ip = null,
        public readonly array $attributes = [],
        public readonly ?string $person = null,
    ) {
    }

    public static function storefront(?string $ip = null): self
    {
        return new self(ToolSpec::AUDIENCE_STOREFRONT, null, ['rentals:read'], null, null, null, $ip);
    }

    /**
     * @param list<string> $scopes
     */
    public static function staff(string $principal, array $scopes = ['rentals:read'], ?string $person = null): self
    {
        return new self(ToolSpec::AUDIENCE_STAFF, $principal, $scopes, null, null, null, null, [], $person);
    }

    /**
     * @param array<string, scalar|null> $attributes
     */
    public function withClient(?string $name, ?string $version, ?string $protocolVersion, array $attributes = []): self
    {
        return new self($this->audience, $this->principal, $this->scopes, $name, $version, $protocolVersion, $this->ip,
            $attributes === [] ? $this->attributes : array_merge($this->attributes, $attributes), $this->person);
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function attribute(string $name): string|int|float|bool|null
    {
        return $this->attributes[$name] ?? null;
    }
}
