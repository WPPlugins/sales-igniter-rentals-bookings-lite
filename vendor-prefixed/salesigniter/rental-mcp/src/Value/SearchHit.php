<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

final class SearchHit implements \JsonSerializable
{
    public function __construct(
        public readonly string $productId,
        public readonly string $name,
        public readonly string $url,
        public readonly RentalType $rentalType,
        public readonly ?Money $fromPrice,
        public readonly bool $priceHidden,
        public readonly ?bool $available,
        public readonly bool $fewLeft = false,
        public readonly ?string $imageUrl = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'product_id' => $this->productId,
            'name' => new UntrustedText($this->name, 200),
            'url' => $this->url,
            'rental_type' => $this->rentalType->value,
            'from_price' => $this->priceHidden ? null : $this->fromPrice,
            'price_hidden' => $this->priceHidden,
            'available' => $this->available,
            'few_left' => $this->available === true && $this->fewLeft,
            'image_url' => $this->imageUrl,
        ];
    }
}
