<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Value;

/**
 * How a product is booked, in contract words (each platform maps its own types onto these).
 */
enum RentalType: string
{
    case Dates = 'dates';
    case DatesAndTimes = 'dates_and_times';
    case Nights = 'nights';
    case FixedLength = 'fixed_length';
    case FixedDates = 'fixed_dates';
}
