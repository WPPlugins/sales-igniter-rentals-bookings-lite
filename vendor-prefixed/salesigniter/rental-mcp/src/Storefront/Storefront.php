<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Storefront;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\Availability;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\BookingLink;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\Calendar;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\Policies;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\Quote;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\RentalProduct;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Value\SearchResults;

/**
 * The storefront port: what a platform adapter implements for the public tools (PLAN-MCP §3.1). Throw
 * ToolError(not_found | not_rentable | price_hidden | rule_refused | invalid_input) for refusals; an unavailable
 * period is NOT an error (Availability with available=false and a reason).
 *
 * list_rental_locations is separate (LocationsProvider): on WooCommerce the Multi Location Inventory plugin
 * provides it with its own code.
 */
interface Storefront
{
    public function searchRentals(SearchQuery $query): SearchResults;

    public function getRentalProduct(ProductQuery $query): RentalProduct;

    public function checkAvailability(RentalQuery $query): Availability;

    public function getRentalCalendar(CalendarQuery $query): Calendar;

    public function quoteRentalPrice(RentalQuery $query): Quote;

    public function startBooking(RentalQuery $query): BookingLink;

    public function getRentalPolicies(?string $productId): Policies;
}
