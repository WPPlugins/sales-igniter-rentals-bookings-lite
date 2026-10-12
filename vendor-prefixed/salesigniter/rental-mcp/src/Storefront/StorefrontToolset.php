<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalMcp\Storefront;

use Sibooking\Vendor\SalesIgniter\RentalMcp\Error\ErrorCode;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Error\ToolError;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Server\CallContext;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Server\ToolRegistry;
use Sibooking\Vendor\SalesIgniter\RentalMcp\Time\LocalMoment;

/**
 * Wires the storefront tools to a platform's Storefront port. Arguments arrive already schema-checked (types,
 * patterns, defaults); this class turns them into query objects and checks what a schema can't (real dates, end
 * not before start, both ends of the same kind, calendar windows).
 */
final class StorefrontToolset
{
    public const TOOLS = ['search_rentals', 'get_rental_product', 'check_availability', 'get_rental_calendar',
        'quote_rental_price', 'start_booking', 'get_rental_policies'];

    /**
     * @param list<string>|null $only Register only these tools (e.g. without start_booking).
     */
    public static function register(ToolRegistry $registry, Storefront $port, ?array $only = null): ToolRegistry
    {
        $tools = [
            'search_rentals' => static fn (array $a, CallContext $c) => $port->searchRentals(self::search($a)),
            'get_rental_product' => static fn (array $a, CallContext $c) => $port->getRentalProduct(new ProductQuery(self::str($a, 'product_id'), self::optStr($a, 'location'))),
            'check_availability' => static fn (array $a, CallContext $c) => $port->checkAvailability(self::rental($a)),
            'get_rental_calendar' => static fn (array $a, CallContext $c) => $port->getRentalCalendar(self::calendar($a)),
            'quote_rental_price' => static fn (array $a, CallContext $c) => $port->quoteRentalPrice(self::rental($a)),
            'start_booking' => static fn (array $a, CallContext $c) => $port->startBooking(self::rental($a)),
            'get_rental_policies' => static fn (array $a, CallContext $c) => $port->getRentalPolicies(self::optStr($a, 'product_id')),
        ];
        foreach ($tools as $name => $handler) {
            if ($only === null || in_array($name, $only, true)) {
                $registry->add($name, $handler);
            }
        }
        return $registry;
    }

    public static function registerLocations(ToolRegistry $registry, LocationsProvider $provider): ToolRegistry
    {
        return $registry->add('list_rental_locations', static function (array $a, CallContext $c) use ($provider) {
            $limit = isset($a['limit']) && is_int($a['limit']) ? $a['limit'] : 50;
            return $provider->listRentalLocations(max(1, min(100, $limit)));
        });
    }

    /**
     * @param array<string, mixed> $a
     */
    public static function rental(array $a): RentalQuery
    {
        $start = self::moment($a, 'start');
        $end = self::moment($a, 'end');
        if ($start === null || $end === null) {
            throw new ToolError(ErrorCode::InvalidInput, 'start and end are required.');
        }
        self::checkPeriod($start, $end);
        return new RentalQuery(
            self::str($a, 'product_id'),
            $start,
            $end,
            isset($a['quantity']) && is_int($a['quantity']) ? $a['quantity'] : 1,
            self::optStr($a, 'location'),
            isset($a['guests']) && is_int($a['guests']) ? $a['guests'] : null,
        );
    }

    /**
     * @param array<string, mixed> $a
     */
    public static function search(array $a): SearchQuery
    {
        $start = self::moment($a, 'start');
        $end = self::moment($a, 'end');
        if (($start === null) !== ($end === null)) {
            throw new ToolError(ErrorCode::InvalidInput, 'Give both start and end, or neither.');
        }
        if ($start !== null && $end !== null) {
            self::checkPeriod($start, $end);
        }
        $text = self::optStr($a, 'query');
        return new SearchQuery(
            $text === null ? null : trim($text),
            $start,
            $end,
            isset($a['quantity']) && is_int($a['quantity']) ? $a['quantity'] : 1,
            self::optStr($a, 'location'),
            isset($a['limit']) && is_int($a['limit']) ? max(1, min(20, $a['limit'])) : 10,
            self::optStr($a, 'cursor'),
        );
    }

    /**
     * @param array<string, mixed> $a
     */
    public static function calendar(array $a): CalendarQuery
    {
        $from = LocalMoment::parse(self::str($a, 'from'));
        $to = LocalMoment::parse(self::str($a, 'to'));
        if ($from === null || $to === null || $from->hasTime() || $to->hasTime()) {
            throw new ToolError(ErrorCode::InvalidInput, 'from and to must be real dates (YYYY-MM-DD).');
        }
        $span = $from->daysUntil($to);
        if ($span < 0) {
            throw new ToolError(ErrorCode::InvalidInput, '"to" is before "from".');
        }
        if ($span >= CalendarQuery::MAX_DAYS) {
            throw new ToolError(ErrorCode::InvalidInput, 'A calendar covers at most ' . CalendarQuery::MAX_DAYS . ' days per call.',
                ['max_days' => CalendarQuery::MAX_DAYS]);
        }
        return new CalendarQuery(self::str($a, 'product_id'), $from->date, $to->date,
            isset($a['quantity']) && is_int($a['quantity']) ? $a['quantity'] : 1, self::optStr($a, 'location'));
    }

    private static function checkPeriod(LocalMoment $start, LocalMoment $end): void
    {
        if ($start->hasTime() !== $end->hasTime()) {
            throw new ToolError(ErrorCode::InvalidInput, 'Give times on both start and end, or on neither.');
        }
        if ($end->sortKey() < $start->sortKey()) {
            throw new ToolError(ErrorCode::InvalidInput, 'The end is before the start.');
        }
        if ($start->hasTime() && $end->sortKey() === $start->sortKey()) {
            throw new ToolError(ErrorCode::InvalidInput, 'The end must be after the start.');
        }
    }

    /**
     * @param array<string, mixed> $a
     */
    private static function moment(array $a, string $key): ?LocalMoment
    {
        if (!isset($a[$key])) {
            return null;
        }
        $value = is_string($a[$key]) ? LocalMoment::parse($a[$key]) : null;
        if ($value === null) {
            throw new ToolError(ErrorCode::InvalidInput, $key . ' is not a real date or date and time.', ['field' => $key]);
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $a
     */
    private static function str(array $a, string $key): string
    {
        $value = $a[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new ToolError(ErrorCode::InvalidInput, $key . ' is required.', ['field' => $key]);
        }
        return trim($value);
    }

    /**
     * @param array<string, mixed> $a
     */
    private static function optStr(array $a, string $key): ?string
    {
        $value = $a[$key] ?? null;
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
