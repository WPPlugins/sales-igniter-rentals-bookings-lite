<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Safety\Untrusted;

/**
 * The shop's rental rules, from its settings. Each fact is null when the platform or shop has no such rule.
 */
final class Policies implements \JsonSerializable
{
    /**
     * @param array{required: bool, text: ?string}|null $deposit
     * @param array{enabled: bool, text: ?string}|null $lateFees
     * @param array{offered: bool, text: ?string}|null $damageWaiver
     * @param array{required: bool}|null $idCheck
     * @param list<array{label: string, url: string}> $links
     */
    public function __construct(
        public readonly string $timezone,
        public readonly string $currency,
        public readonly ?Length $minNotice = null,
        public readonly ?Length $maxAhead = null,
        public readonly ?array $deposit = null,
        public readonly ?array $lateFees = null,
        public readonly ?array $damageWaiver = null,
        public readonly ?array $idCheck = null,
        public readonly ?string $cancellation = null,
        public readonly ?string $pickupReturn = null,
        public readonly array $links = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'timezone' => $this->timezone,
            'currency' => strtoupper($this->currency),
            'booking_window' => ['min_notice' => $this->minNotice, 'max_ahead' => $this->maxAhead],
            'deposit' => $this->deposit === null ? null
                : ['required' => $this->deposit['required'], 'text' => UntrustedText::orNull($this->deposit['text'], 600)],
            'late_fees' => $this->lateFees === null ? null
                : ['enabled' => $this->lateFees['enabled'], 'text' => UntrustedText::orNull($this->lateFees['text'], 600)],
            'damage_waiver' => $this->damageWaiver === null ? null
                : ['offered' => $this->damageWaiver['offered'], 'text' => UntrustedText::orNull($this->damageWaiver['text'], 600)],
            'id_check' => $this->idCheck,
            'cancellation' => UntrustedText::orNull($this->cancellation, 1500),
            'pickup_return' => UntrustedText::orNull($this->pickupReturn, 1000),
            'links' => array_map(static fn (array $l): array => ['label' => Untrusted::line($l['label'], 120), 'url' => $l['url']], $this->links),
        ];
    }
}
