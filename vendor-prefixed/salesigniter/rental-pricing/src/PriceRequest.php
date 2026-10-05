<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

/**
 * One line to price: config, window, quantity, party and context (SPEC §API).
 *
 * No parameter defaults to an object (`new` in an initializer): Magento's setup:di:compile
 * var_exports every scanned constructor's defaults into its compiled metadata, and an object
 * there becomes `Class::__set_state()`, which takes a compiled store down
 * (tests/Unit/NoObjectDefaultsTest).
 */
final class PriceRequest
{
    public readonly Context $context;

    public function __construct(
        public readonly PricingConfig $config,
        public readonly Window $window,
        public readonly int $quantity = 1,
        public readonly ?Party $party = null,
        ?Context $context = null,
    ) {
        $this->context = $context ?? new Context();
    }

    /**
     * {config: {...} | PricingConfig, window: {...}, quantity?, party?, context?}
     */
    public static function fromArray(array $a): self
    {
        $config = $a['config'] ?? [];
        return new self(
            $config instanceof PricingConfig ? $config : PricingConfig::fromArray(is_array($config) ? $config : []),
            Window::fromArray(is_array($a['window'] ?? null) ? $a['window'] : []),
            (int) ($a['quantity'] ?? 1),
            is_array($a['party'] ?? null) && $a['party'] !== [] ? Party::fromArray($a['party']) : null,
            Context::fromArray(is_array($a['context'] ?? null) ? $a['context'] : []),
        );
    }

    public function withWindow(Window $w): self
    {
        return new self($this->config, $w, $this->quantity, $this->party, $this->context);
    }

    public function withConfig(PricingConfig $c): self
    {
        return new self($c, $this->window, $this->quantity, $this->party, $this->context);
    }

    public function withContext(Context $c): self
    {
        return new self($this->config, $this->window, $this->quantity, $this->party, $c);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $a = ['config' => $this->config->toArray(), 'window' => $this->window->toArray(), 'quantity' => $this->quantity];
        if ($this->party !== null) {
            $a['party'] = $this->party->toArray();
        }
        $a['context'] = $this->context->toArray();
        return $a;
    }
}
