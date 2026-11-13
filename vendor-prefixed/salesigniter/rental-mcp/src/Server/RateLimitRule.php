<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Server;

/**
 * One rate limit: `limit` units per `windowSeconds`, counted per caller IP, per principal (one credential), per
 * person (CallContext::$person, all of their credentials together; the principal when the door names no person), or
 * for everyone (the shop).
 *
 * - A call rule (`changes` null) counts every tool call; a tool's `rate_cost` (spec) is how many units one uses.
 * - A change rule (`changes`: write tool names, or `*` for all) counts the changes confirm_change applies, one unit
 *   each, so a runaway AI that confirms its own previews meets a limit of its own.
 */
final class RateLimitRule
{
    public const PER_IP = 'ip';
    public const PER_PRINCIPAL = 'principal';
    public const PER_PERSON = 'person';
    public const ALL = 'all';

    /** Every write tool, in a change rule. */
    public const ANY_CHANGE = '*';

    /**
     * @param ?list<string> $changes null for a call rule; write tool names (or ANY_CHANGE) for a change rule
     */
    public function __construct(
        public readonly string $scope,
        public readonly int $limit,
        public readonly int $windowSeconds,
        public readonly ?array $changes = null,
    ) {
        if (!in_array($scope, [self::PER_IP, self::PER_PRINCIPAL, self::PER_PERSON, self::ALL], true) || $limit < 1 || $windowSeconds < 1
            || ($changes !== null && ($changes === [] || array_filter($changes, static fn ($t): bool => !is_string($t) || $t === '') !== []))) {
            throw new \InvalidArgumentException('Bad rate limit rule.');
        }
    }

    /**
     * A limit on applied changes.
     *
     * @param list<string> $tools write tool names, or [ANY_CHANGE]
     */
    public static function changes(string $scope, int $limit, int $windowSeconds, array $tools = [self::ANY_CHANGE]): self
    {
        return new self($scope, $limit, $windowSeconds, $tools);
    }

    /** Whether this change rule counts an applied change of `$tool`. */
    public function countsChange(string $tool): bool
    {
        return $this->changes !== null && (in_array(self::ANY_CHANGE, $this->changes, true) || in_array($tool, $this->changes, true));
    }

    /**
     * The defaults of PLAN-MCP §6.5 for the public storefront door: 60 a minute per IP, 600 an hour for the shop.
     *
     * @return list<self>
     */
    public static function storefrontDefaults(): array
    {
        return [new self(self::PER_IP, 60, 60), new self(self::ALL, 600, 3600)];
    }

    /**
     * The staff door's defaults: 120 call units a minute per person (all their keys together) and 600 for the whole
     * shop; 60 applied changes an hour per person, of which at most 20 cancels and late-fee waivers.
     *
     * @return list<self>
     */
    public static function staffDefaults(): array
    {
        return [
            new self(self::PER_PERSON, 120, 60),
            new self(self::ALL, 600, 60),
            self::changes(self::PER_PERSON, 60, 3600),
            self::changes(self::PER_PERSON, 20, 3600, ['cancel_booking', 'waive_late_fee']),
        ];
    }
}
