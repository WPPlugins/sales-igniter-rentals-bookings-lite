<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

final class RentalProduct implements \JsonSerializable
{
    /**
     * @param list<RateCardEntry> $rateCard
     * @param array{min: int, max: int}|null $guests
     * @param list<LocationRef> $locations
     */
    public function __construct(
        public readonly string $productId,
        public readonly string $name,
        public readonly ?string $description,
        public readonly string $url,
        public readonly RentalType $rentalType,
        public readonly bool $priceHidden,
        public readonly string $currency,
        public readonly array $rateCard = [],
        public readonly ?Length $minLength = null,
        public readonly ?Length $maxLength = null,
        public readonly ?Money $deposit = null,
        public readonly ?array $guests = null,
        public readonly array $locations = [],
        public readonly ?string $imageUrl = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'product_id' => $this->productId,
            'name' => new UntrustedText($this->name, 200),
            'description' => UntrustedText::orNull($this->description, 1500),
            'url' => $this->url,
            'rental_type' => $this->rentalType->value,
            'price_hidden' => $this->priceHidden,
            'currency' => strtoupper($this->currency),
            'rate_card' => $this->priceHidden ? [] : $this->rateCard,
            'min_length' => $this->minLength,
            'max_length' => $this->maxLength,
            'deposit' => $this->priceHidden ? null : $this->deposit,
            'guests' => $this->guests,
            'locations' => $this->locations,
            'image_url' => $this->imageUrl,
        ];
    }
}
