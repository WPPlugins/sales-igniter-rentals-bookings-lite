<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Decimal;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Guests\GuestsConfig;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Issues;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Rates\RateTable;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Time\Period;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\Bands;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\Departures;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\FreeClosedDays;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\LengthRules;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\ProRata;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\Seasons;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\UnbilledDays;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\WeekdayPrices;

/**
 * A product's pricing inputs in the neutral vocabulary (SPEC §"Inputs"). Built by a
 * platform adapter with fromArray(), which never throws: invalid rows are dropped and
 * listed by issues() (R26). Unknown keys are ignored and reported.
 *
 * Pro inputs (seasons, weekdayPrices, lengthRules, departures, unbilledDays, freeClosedDays, guest fees and child prices,
 * quantity bands, pro-rata) are parsed by the Pro modules. When the Pro modules are not
 * installed (WooCommerce Lite, K15) such an input makes every price answer
 * `feature_unavailable`; it is never silently skipped.
 */
final class PricingConfig
{
    public const MODE_COVER = 'cover';
    public const MODE_PRORATA = 'prorata';
    public const STACK_MOST_SPECIFIC = 'most_specific';
    public const STACK_ALL = 'all';

    private const KEYS = ['rates', 'mode', 'billingIncrement', 'perRentalFee', 'minimumCharge', 'chargeReturnDay', 'seasons', 'weekdayPrices', 'lengthRules', 'lengthStacking', 'departures', 'unbilledDays', 'freeClosedDays', 'guests'];

    /**
     * @param list<string> $unavailable Pro features present in the input whose module is missing
     * @param array<string,mixed> $rawPro the raw input of those features, kept for toArray()
     * @param list<Issue> $issues
     */
    private function __construct(
        public readonly RateTable $rates,
        public readonly string $mode,
        public readonly ?Period $billingIncrement,
        public readonly ?int $perRentalFee,
        public readonly ?int $minimumCharge,
        public readonly bool $chargeReturnDay,
        public readonly string $lengthStacking,
        public readonly ?Seasons $seasons,
        public readonly ?LengthRules $lengthRules,
        public readonly ?Departures $departures,
        public readonly ?UnbilledDays $unbilledDays,
        public readonly GuestsConfig $guests,
        public readonly array $unavailable,
        public readonly ?WeekdayPrices $weekdayPrices,
        private readonly array $rawPro,
        private readonly array $issues,
        public readonly ?FreeClosedDays $freeClosedDays,
    ) {
    }

    public static function fromArray(array $a): self
    {
        $issues = new Issues();
        foreach (array_keys($a) as $k) {
            if (!in_array($k, self::KEYS, true)) {
                $issues->add('unknown_key', (string) $k, null, 'This key is not part of the pricing config and is ignored.');
            }
        }
        $unavailable = [];
        $rawPro = [];
        $pro = static function (string $feature, string $class, mixed $raw) use (&$unavailable, &$rawPro): bool {
            if ($raw === null || $raw === [] || $raw === '') {
                return false;
            }
            if (class_exists($class)) {
                return true;
            }
            $unavailable[] = $feature;
            $rawPro[$feature] = $raw;
            return false;
        };

        $rates = RateTable::parse($a['rates'] ?? [], 'rates', $issues);
        if ($rates->hasBands() && !class_exists(Bands::class)) {
            $unavailable[] = 'bands';
        }

        $mode = ($a['mode'] ?? self::MODE_COVER) === self::MODE_PRORATA ? self::MODE_PRORATA : self::MODE_COVER;
        if (isset($a['mode']) && !in_array($a['mode'], [self::MODE_COVER, self::MODE_PRORATA], true)) {
            $issues->add('invalid_mode', 'mode', null, 'Unknown pricing mode; cheapest cover is used.');
        }
        if ($mode === self::MODE_PRORATA && !class_exists(ProRata::class)) {
            $unavailable[] = 'prorata';
        }

        $increment = null;
        if (isset($a['billingIncrement']) && $a['billingIncrement'] !== '' && $a['billingIncrement'] !== null) {
            $increment = Period::parse($a['billingIncrement']);
            if ($increment === null) {
                $issues->add('invalid_period', 'billingIncrement', null, 'The billing increment is not understood; part periods round up.');
            }
        }

        $money = static function (string $key) use ($a, $issues): ?int {
            if (!isset($a[$key]) || $a[$key] === '' || $a[$key] === null) {
                return null;
            }
            $f = Decimal::toFine($a[$key]);
            if ($f === null || $f < 0) {
                $issues->add('invalid_amount', $key, null, 'The amount must be a number of 0 or more; it is ignored.');
                return null;
            }
            return $f === 0 ? null : $f;
        };

        $stacking = ($a['lengthStacking'] ?? self::STACK_MOST_SPECIFIC) === self::STACK_ALL ? self::STACK_ALL : self::STACK_MOST_SPECIFIC;

        $seasons = $pro('seasons', Seasons::class, $a['seasons'] ?? null) ? Seasons::parse($a['seasons'], $issues) : null;
        $weekdays = $pro('weekday_prices', WeekdayPrices::class, $a['weekdayPrices'] ?? null) ? WeekdayPrices::parse($a['weekdayPrices'], $issues) : null;
        $length = $pro('length_rules', LengthRules::class, $a['lengthRules'] ?? null) ? LengthRules::parse($a['lengthRules'], $issues) : null;
        $departures = $pro('departures', Departures::class, $a['departures'] ?? null) ? Departures::parse($a['departures'], $issues) : null;
        $unbilled = $pro('unbilled_days', UnbilledDays::class, $a['unbilledDays'] ?? null) ? UnbilledDays::parse($a['unbilledDays'], $issues) : null;
        $freeClosed = $pro('free_closed_days', FreeClosedDays::class, $a['freeClosedDays'] ?? null) ? FreeClosedDays::parse($a['freeClosedDays'], $issues) : null;

        $guests = GuestsConfig::parse($a['guests'] ?? null, $issues);
        if ($guests->needsPro() && !class_exists(\Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\GuestFees::class)) {
            $unavailable[] = 'guest_fees';
        }

        return new self(
            $rates,
            $mode,
            $increment,
            $money('perRentalFee'),
            $money('minimumCharge'),
            (bool) ($a['chargeReturnDay'] ?? false),
            $stacking,
            $seasons,
            $length,
            $departures,
            $unbilled,
            $guests,
            array_values(array_unique($unavailable)),
            $weekdays,
            $rawPro,
            $issues->all(),
            $freeClosed,
        );
    }

    /** @return list<Issue> the rows dropped or ignored while building (R26) */
    public function issues(): array
    {
        return $this->issues;
    }

    /** Every rate table in the config (product, seasons, weekday prices, length rules). @return list<RateTable> */
    public function tables(): array
    {
        return array_merge([$this->rates], $this->seasons?->tables() ?? [], $this->weekdayPrices?->tables() ?? [], $this->lengthRules?->tables() ?? []);
    }

    /**
     * The normalised neutral form; fromArray(toArray()) gives the same config.
     *
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        $a = ['rates' => $this->rates->toArray()];
        if ($this->mode !== self::MODE_COVER) {
            $a['mode'] = $this->mode;
        }
        if ($this->billingIncrement !== null) {
            $a['billingIncrement'] = $this->billingIncrement->toString();
        }
        if ($this->perRentalFee !== null) {
            $a['perRentalFee'] = Decimal::format($this->perRentalFee);
        }
        if ($this->minimumCharge !== null) {
            $a['minimumCharge'] = Decimal::format($this->minimumCharge);
        }
        if ($this->chargeReturnDay) {
            $a['chargeReturnDay'] = true;
        }
        if ($this->seasons !== null) {
            $a['seasons'] = $this->seasons->toArray();
        } elseif (isset($this->rawPro['seasons'])) {
            $a['seasons'] = $this->rawPro['seasons'];
        }
        if ($this->weekdayPrices !== null) {
            $a['weekdayPrices'] = $this->weekdayPrices->toArray();
        } elseif (isset($this->rawPro['weekday_prices'])) {
            $a['weekdayPrices'] = $this->rawPro['weekday_prices'];
        }
        if ($this->lengthRules !== null) {
            $a['lengthRules'] = $this->lengthRules->toArray();
        } elseif (isset($this->rawPro['length_rules'])) {
            $a['lengthRules'] = $this->rawPro['length_rules'];
        }
        if ($this->lengthStacking !== self::STACK_MOST_SPECIFIC) {
            $a['lengthStacking'] = $this->lengthStacking;
        }
        if ($this->departures !== null) {
            $a['departures'] = $this->departures->toArray();
        } elseif (isset($this->rawPro['departures'])) {
            $a['departures'] = $this->rawPro['departures'];
        }
        if ($this->unbilledDays !== null) {
            $a['unbilledDays'] = $this->unbilledDays->toArray();
        } elseif (isset($this->rawPro['unbilled_days'])) {
            $a['unbilledDays'] = $this->rawPro['unbilled_days'];
        }
        if ($this->freeClosedDays !== null) {
            $a['freeClosedDays'] = $this->freeClosedDays->toArray();
        } elseif (isset($this->rawPro['free_closed_days'])) {
            $a['freeClosedDays'] = $this->rawPro['free_closed_days'];
        }
        $g = $this->guests->toArray();
        if ($g !== []) {
            $a['guests'] = $g;
        }
        return $a;
    }

    /** sha256 of the canonical JSON of toArray(). */
    public function hash(): string
    {
        return hash('sha256', Core\Json::canonical($this->toArray()));
    }
}
