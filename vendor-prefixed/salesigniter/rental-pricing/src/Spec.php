<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

/**
 * Two version numbers (PLAN §2.4): the package's SemVer for the PHP API, and the spec
 * version for prices. Every result and snapshot records both.
 */
final class Spec
{
    /**
     * The pricing rules (SPEC.md). "2" = after the classic engines; 2.1 added late fees (R37–R43);
     * 2.2 added maintenance holds (K6, M1–M8) and service schedules (M9–M15), which price nothing;
     * 2.3 added staff and resource scheduling (R44–R55, Pro\Staffing), which prices nothing;
     * 2.4 added guest types (seniors, students, the store's own), the group price (R56) and private
     * departures (R57), which change a price only when one of their new keys is set; 2.5 added delivery by
     * distance (LD1–LD25, Pro\Logistics), a separate fee that prices no rental; 2.6 added the delivery and pickup
     * planner (L1–L18, Pro\Logistics), which prices no rental; 2.7 added posted transit by shipping service (L19),
     * which prices no rental either; 2.8 added routing a day of stops (RT1–RT17, Pro\Logistics\Routing), which
     * prices nothing; 2.9 added sub-rentals (SR1–SR12, Pro\SubRental), which price no rental; 2.10 added the lowest
     * delivery fee per shipping class (LD26) to delivery by distance, a separate fee that moves only tables that set
     * the new key; 2.11 added price suggestions (PS1–PS16, Core\PriceSuggest), which suggest rates and price no rental;
     * 2.12 added serial number suggestions (SS1–SS9, Pro\Serials\SerialSuggest), which price nothing; 2.13 added
     * weekday prices (R29, Pro\WeekdayPrices), which change a price only when the new key weekdayPrices is set;
     * 2.14 added fixed-length returns off closed days (R59, Pro\FixedReturn), which price nothing (an extension
     * prices with them only when the platform passes the moved-over days); 2.15 added free closed days (R58,
     * Pro\FreeClosedDays), which change a price only when the new key freeClosedDays is set.
     */
    public const VERSION = '2.15';
    /** The package release (semver, tagged without a "v"). */
    public const PACKAGE = '1.20.1';
    /** The snapshot format. */
    public const SNAPSHOT = 1;
    /**
     * The spec versions that price every rental exactly like this one. A minor version that only
     * adds rules (2.1: late fees; 2.2: maintenance; 2.3: staffing; 2.4: guest types and group prices, which price
     * only inputs that set their new keys; 2.5: delivery by distance, a separate fee; 2.6: delivery and pickup planning; 2.7: transit by shipping service; 2.8: routing; 2.9: sub-rentals; 2.10: a delivery fee's lowest fee per shipping class; 2.11: price suggestions; 2.12: serial number suggestions; 2.13: weekday prices, only for configs that set weekdayPrices; 2.14: fixed-length returns off closed days, which price nothing; 2.15: free closed days, only for configs that set freeClosedDays) keeps the prices, so a snapshot priced under 2.0 is still the
     * booked rules for an extension or a late fee (R24, SPEC §5.4). A version that changes a
     * price starts a new list.
     */
    public const SAME_PRICES = ['2.0', '2.1', '2.2', '2.3', '2.4', '2.5', '2.6', '2.7', '2.8', '2.9', '2.10', '2.11', '2.12', '2.13', '2.14', '2.15'];

    /** True when the two spec versions price every rental the same (the same version, or both in SAME_PRICES). */
    public static function samePrices(string $a, string $b): bool
    {
        return $a === $b || (in_array($a, self::SAME_PRICES, true) && in_array($b, self::SAME_PRICES, true));
    }
}
