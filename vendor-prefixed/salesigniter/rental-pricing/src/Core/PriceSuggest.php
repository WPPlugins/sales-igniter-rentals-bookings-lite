<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core;

/**
 * Price suggestions ("Generate my price", SPEC §4.14, PS1–PS16): from an item's purchase price and a pricing method,
 * the day rate and the rate ladder (hour to month) to charge, with payback figures, a verdict and the working.
 *
 * Self-contained on purpose: this file uses no other class of the engine, so a platform that bundles an older engine
 * copy can copy this one file alone (with its namespace prefix). Pure, no clock, never throws on merchant input: bad
 * input answers `ok: false` with error codes. The arithmetic is exact (fractions of whole numbers held as decimal
 * digit strings), so the JavaScript twin `ui/price-suggest/si-price-suggest.js` gives the same answer for the same
 * input; the golden cases in `tests/golden/price-suggest/` hold both to it.
 */
final class PriceSuggest
{
    public const METHODS = ['roi', 'payback', 'margin', 'percent', 'market'];
    public const ROUNDINGS = ['whole', '99', '5', 'none'];
    /** PS8: the market position factors. */
    public const POSITIONS = ['match' => '1', 'under' => '0.9', 'over' => '1.1'];
    /** PS10: rate = exact day rate × factor (decimal strings, exact). */
    public const LADDERS = [
        '1-3-9' => ['hour' => '0.25', 'halfDay' => '0.7', 'day' => '1', 'weekend' => '1.5', 'week' => '3', 'month' => '9'],
        '1-4-12' => ['hour' => '0.25', 'halfDay' => '0.7', 'day' => '1', 'weekend' => '1.5', 'week' => '4', 'month' => '12'],
    ];
    /** PS1: what a blank (missing, null or empty) input means. */
    public const DEFAULTS = [
        'method' => 'roi',
        'price' => null,
        'lifeYears' => 2,
        'utilisation' => 20,
        'rentalDays' => 1,
        'costPerRental' => 0,
        'yearlyCosts' => 0,
        'resale' => 0,
        'returnPercent' => 250,
        'paybackRentals' => 10,
        'marginPercent' => 60,
        'pricePercent' => 3,
        'competitorRates' => [],
        'marketPosition' => 'match',
        'ladder' => '1-3-9',
        'rounding' => 'whole',
        'decimals' => 2,
    ];
    /** PS12: the days in an average month (payback months). */
    public const MONTH_DAYS = '30.4';

    private const BLANK = 'blank';
    private const NAN = 'nan';
    private const HUGE = 'huge';
    private const SCALE = 10000;
    /** 10^9 major units (as fine units): the upper bound of money inputs and of the exact day rate. */
    private const BILLION_FINE = 10000000000000;
    private const MAX_RENTALS = '1000000000';
    private const MAX_MINOR = '1000000000000000';

    /**
     * The suggested rates for an item (CONTRACT.md "Input" / "Output").
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function suggest(array $input): array
    {
        [$method, $g, $errors] = self::validate($input, false, null);
        if ($errors !== []) {
            return self::fail($method, $errors);
        }
        [$day, $steps] = self::dayRate($method, $g);
        $exact6 = self::roundToRat($day, 6);
        if (self::cmp($exact6, self::fine(self::BILLION_FINE)) >= 0) {
            return self::fail($method, [['code' => 'rate_too_large', 'field' => null]]);
        }
        $steps[] = ['day_exact', $day];
        $rates = self::ladder($exact6, $g, null);
        $steps[] = ['day_rounded', self::rat((string) $rates['day'], self::pow10($g['decimals']))];
        return self::result($method, $g, $exact6, $rates, $rates['day'], $steps);
    }

    /**
     * PS15: the payback of a day rate the merchant already charges (the page's "payback check").
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public static function check(array $input, mixed $dayRate): array
    {
        [, $g, $errors] = self::validate($input, true, $dayRate);
        if ($errors !== []) {
            return self::fail('check', $errors);
        }
        $exact6 = self::roundToRat($g['dayRate'], 6);
        $minor = (int) self::roundTo(self::mul($g['dayRate'], self::rat(self::pow10($g['decimals']))), 0);
        $rates = self::ladder($exact6, $g, $minor);
        $steps = [['day_rate', self::rat((string) $minor, self::pow10($g['decimals']))]];
        return self::result('check', $g, $exact6, $rates, $minor, $steps);
    }

    // ---- PS2 validation -------------------------------------------------------------------------------------------

    /**
     * @param array<string,mixed> $in
     * @return array{0: ?string, 1: array<string,mixed>, 2: list<array{code:string, field:?string}>}
     */
    private static function validate(array $in, bool $check, mixed $dayRate): array
    {
        $errors = [];
        $err = static function (string $code, ?string $field) use (&$errors): void {
            $errors[] = ['code' => $code, 'field' => $field];
        };
        $g = [];
        $method = 'check';
        if (!$check) {
            $m = self::enum($in['method'] ?? null);
            $method = $m === '' ? 'roi' : $m;
            if (!in_array($method, self::METHODS, true)) {
                $err('method_unknown', 'method');
                $method = null;
            }
        }

        $v = self::read($in['price'] ?? null);
        $price = null;
        if ($v === self::NAN) {
            $err('not_a_number', 'price');
        } elseif ($v === self::HUGE || (is_int($v) && ($v < 0 || $v >= self::BILLION_FINE))) {
            $err('price_range', 'price');
        } elseif ($v === self::BLANK || $v === 0) {
            if (in_array($method, ['roi', 'payback', 'margin', 'percent', 'check'], true)) {
                $err('price_required', 'price');
            }
        } else {
            $price = self::fine($v);
        }
        $g['price'] = $price;

        $num = static function (string $field, ?string $required, callable $lowOk, int $high, bool $highIncl, string $range) use ($in, $err): ?array {
            $v = self::read($in[$field] ?? null);
            if ($v === self::BLANK) {
                return self::fine(self::DEFAULTS[$field] * self::SCALE);
            }
            if ($v === self::NAN) {
                $err('not_a_number', $field);
                return null;
            }
            if ($v === self::HUGE) {
                $err($range, $field);
                return null;
            }
            if ($required !== null && $v === 0) {
                $err($required, $field);
                return null;
            }
            if (!$lowOk($v) || ($highIncl ? $v > $high : $v >= $high)) {
                $err($range, $field);
                return null;
            }
            return self::fine($v);
        };
        $pos = static fn (int $x): bool => $x > 0;
        $nonNeg = static fn (int $x): bool => $x >= 0;
        $g['lifeYears'] = $num('lifeYears', 'life_required', $pos, 100 * self::SCALE, true, 'life_range');
        $g['utilisation'] = $num('utilisation', null, $pos, 100 * self::SCALE, true, 'utilisation_range');
        $g['rentalDays'] = $num('rentalDays', null, $pos, 365 * self::SCALE, true, 'rental_days_range');
        $g['costPerRental'] = $num('costPerRental', null, $nonNeg, self::BILLION_FINE, false, 'cost_range');
        $g['yearlyCosts'] = $num('yearlyCosts', null, $nonNeg, self::BILLION_FINE, false, 'yearly_range');
        $resale = $num('resale', null, $nonNeg, self::BILLION_FINE, false, 'resale_range');
        if ($resale !== null && $price !== null && self::cmp($resale, $price) >= 0) {
            $err('resale_range', 'resale');
            $resale = null;
        }
        $g['resale'] = $resale;

        if ($check) {
            $v = self::read($dayRate);
            $d = null;
            if ($v === self::NAN) {
                $err('not_a_number', 'dayRate');
            } elseif ($v === self::HUGE || (is_int($v) && ($v < 0 || $v >= self::BILLION_FINE))) {
                $err('day_rate_range', 'dayRate');
            } elseif ($v === self::BLANK || $v === 0) {
                $err('day_rate_required', 'dayRate');
            } else {
                $d = self::fine($v);
            }
            $g['dayRate'] = $d;
        } elseif ($method === 'roi') {
            $r = $num('returnPercent', null, $pos, 100000 * self::SCALE, true, 'return_range');
            if ($r !== null && $price !== null && $resale !== null
                && self::cmp(self::mul($price, self::div($r, self::rat('100'))), $resale) <= 0) {
                $err('return_below_resale', 'returnPercent');
            }
            $g['returnPercent'] = $r;
        } elseif ($method === 'payback') {
            $g['paybackRentals'] = $num('paybackRentals', null, static fn (int $x): bool => $x >= self::SCALE, 100000 * self::SCALE, true, 'payback_range');
        } elseif ($method === 'margin') {
            $g['marginPercent'] = $num('marginPercent', null, $nonNeg, 100 * self::SCALE, false, 'margin_range');
        } elseif ($method === 'percent') {
            $g['pricePercent'] = $num('pricePercent', null, $pos, 100 * self::SCALE, true, 'percent_range');
        } elseif ($method === 'market') {
            $raw = $in['competitorRates'] ?? null;
            $items = $raw === null ? [] : (is_array($raw) ? array_values($raw) : [$raw]);
            $vals = array_map(static fn (mixed $x): int|string => self::read($x), $items);
            if (in_array(self::NAN, $vals, true)) {
                $err('not_a_number', 'competitorRates');
            } elseif (array_filter($vals, static fn ($x): bool => $x === self::HUGE || (is_int($x) && ($x < 0 || $x >= self::BILLION_FINE))) !== []) {
                $err('competitor_range', 'competitorRates');
            } else {
                $used = [];
                foreach ($vals as $x) {
                    if (is_int($x) && $x > 0 && count($used) < 3) {
                        $used[] = self::fine($x);
                    }
                }
                if ($used === []) {
                    $err('no_competitor_rates', 'competitorRates');
                }
                $g['competitorRates'] = $used;
            }
            $p = self::enum($in['marketPosition'] ?? null);
            $p = $p === '' ? 'match' : $p;
            if (!is_string($p) || !isset(self::POSITIONS[$p])) {
                $err('market_position_unknown', 'marketPosition');
            }
            $g['marketPosition'] = $p;
        }

        $l = self::enum($in['ladder'] ?? null);
        $ladder = $l === '' ? '1-3-9' : $l;
        if (!is_string($ladder) || !isset(self::LADDERS[$ladder])) {
            $err('ladder_unknown', 'ladder');
        }
        $r = self::enum($in['rounding'] ?? null);
        $rounding = $r === '' ? 'whole' : $r;
        if (!in_array($rounding, self::ROUNDINGS, true)) {
            $err('rounding_unknown', 'rounding');
        }
        $d = self::read($in['decimals'] ?? null);
        $decimals = 2;
        if ($d === self::NAN) {
            $err('not_a_number', 'decimals');
        } elseif ($d === self::HUGE || (is_int($d) && ($d % self::SCALE !== 0 || $d < 0 || $d > 4 * self::SCALE))) {
            $err('decimals_range', 'decimals');
        } elseif (is_int($d)) {
            $decimals = intdiv($d, self::SCALE);
        }
        $g['ladder'] = $ladder;
        $g['rounding'] = $rounding;
        $g['decimals'] = $decimals;
        return [$method, $g, $errors];
    }

    /**
     * @param list<array{code:string, field:?string}> $errors
     * @return array<string,mixed>
     */
    private static function fail(?string $method, array $errors): array
    {
        return ['ok' => false, 'errors' => $errors, 'warnings' => [], 'method' => $method, 'day' => null, 'rates' => null,
            'payback' => null, 'verdict' => null, 'formula' => null];
    }

    // ---- PS3–PS8 the day rate -------------------------------------------------------------------------------------

    /**
     * @param array<string,mixed> $g
     * @return array{0: array{0:string,1:string}, 1: list<array{0:string, 1:?array}>}
     */
    private static function dayRate(string $method, array $g): array
    {
        $hundred = self::rat('100');
        $life = $g['lifeYears'];
        $u = self::div($g['utilisation'], $hundred);
        $len = $g['rentalDays'];
        $cpr = $g['costPerRental'];
        $yearly = $g['yearlyCosts'];
        $resale = $g['resale'];
        $price = $g['price'];
        $rented = self::mul(self::mul($life, self::rat('365')), $u);
        $steps = [];
        switch ($method) {
            case 'roi':
                $target = self::div(self::mul($price, $g['returnPercent']), $hundred);
                $overLife = self::mul($yearly, $life);
                $need = self::add(self::sub($target, $resale), $overLife);
                $per = self::div($need, $rented);
                $cpd = self::div($cpr, $len);
                $day = self::add($per, $cpd);
                array_push($steps, ['rented_days', $rented], ['return_target', $target], ['resale', $resale],
                    ['yearly_costs_over_life', $overLife], ['income_needed', $need], ['income_per_rented_day', $per],
                    ['cost_per_rented_day', $cpd]);
                break;
            case 'payback':
                $recover = self::sub($price, $resale);
                $share = self::div($recover, $g['paybackRentals']);
                $per = self::add($share, $cpr);
                $day = self::div($per, $len);
                array_push($steps, ['to_recover', $recover], ['recover_per_rental', $share], ['cost_per_rental', $cpr],
                    ['price_per_rental', $per]);
                break;
            case 'margin':
                $overLife = self::mul($yearly, $life);
                $costOverLife = self::add(self::sub($price, $resale), $overLife);
                $item = self::div($costOverLife, $rented);
                $cpd = self::div($cpr, $len);
                $total = self::add($item, $cpd);
                $divisor = self::sub(self::rat('1'), self::div($g['marginPercent'], $hundred));
                $day = self::div($total, $divisor);
                array_push($steps, ['rented_days', $rented], ['yearly_costs_over_life', $overLife],
                    ['cost_over_life', $costOverLife], ['item_cost_per_rented_day', $item], ['cost_per_rented_day', $cpd],
                    ['total_cost_per_rented_day', $total], ['margin_divisor', $divisor]);
                break;
            case 'percent':
                $day = self::div(self::mul($price, $g['pricePercent']), $hundred);
                break;
            default:
                $sum = self::rat('0');
                foreach ($g['competitorRates'] as $c) {
                    $sum = self::add($sum, $c);
                }
                $avg = self::div($sum, self::rat((string) count($g['competitorRates'])));
                $factor = self::dec(self::POSITIONS[$g['marketPosition']]);
                $day = self::mul($avg, $factor);
                array_push($steps, ['competitor_average', $avg], ['position_factor', $factor]);
        }
        return [$day, $steps];
    }

    // ---- PS10–PS11 the ladder and rounding ------------------------------------------------------------------------

    /**
     * @param array{0:string,1:string} $exact6
     * @param array<string,mixed> $g
     * @return array<string,int>
     */
    private static function ladder(array $exact6, array $g, ?int $keepDay): array
    {
        $out = [];
        foreach (self::LADDERS[$g['ladder']] as $key => $factor) {
            $out[$key] = $key === 'day' && $keepDay !== null
                ? $keepDay
                : self::roundRate(self::mul($exact6, self::dec($factor)), $g['rounding'], $g['decimals']);
        }
        return $out;
    }

    /** @param array{0:string,1:string} $x major units */
    private static function roundRate(array $x, string $mode, int $dec): int
    {
        $q = self::mul($x, self::rat(self::pow10($dec)));
        if ($mode === 'none') {
            return (int) self::roundTo($q, 0);
        }
        if ($mode === 'whole' || $mode === '5') {
            $step = ($mode === '5' ? 5 : 1) * (10 ** $dec);
            return (int) self::roundTo(self::div($q, self::rat((string) $step)), 0) * $step;
        }
        $step = 10 ** max($dec, 2);
        $tick = 10 ** max($dec - 2, 0);
        $w = (int) self::roundTo(self::div($q, self::rat((string) $step)), 0) * $step;
        return $w > 0 ? $w - $tick : 0;
    }

    // ---- PS12–PS14 payback, verdict, warnings, the result ---------------------------------------------------------

    /**
     * @param array<string,mixed> $g
     * @param array{0:string,1:string} $exact6
     * @param array<string,int> $rates
     * @param list<array{0:string, 1:?array}> $steps
     * @return array<string,mixed>
     */
    private static function result(string $method, array $g, array $exact6, array $rates, int $dayMinor, array $steps): array
    {
        $hundred = self::rat('100');
        $life = $g['lifeYears'];
        $u = self::div($g['utilisation'], $hundred);
        $len = $g['rentalDays'];
        $cpr = $g['costPerRental'];
        $price = $g['price'];
        $perYear = self::div(self::mul(self::rat('365'), $u), $len);
        $payback = ['rentals' => null, 'months' => null, 'profitPerYear' => null,
            'rentalsPerYear' => (float) self::fixed($perYear, 1)];
        $verdict = null;
        $months = null;
        if ($price !== null) {
            $resale = $g['resale'];
            $d = self::rat((string) $dayMinor, self::pow10($g['decimals']));
            $income = self::mul($d, $len);
            $profit = self::sub($income, $cpr);
            $rentals = null;
            if (self::sign($profit) > 0) {
                $rentals = self::ceil(self::div(self::sub($price, $resale), $profit));
                if (self::ucmp($rentals, self::MAX_RENTALS) > 0) {
                    $rentals = null;
                }
            }
            $perMonth = self::div(self::mul(self::dec(self::MONTH_DAYS), $u), $len);
            $monthsExact = $rentals !== null ? self::div(self::rat($rentals), $perMonth) : null;
            $months = $monthsExact !== null ? self::roundToRat($monthsExact, 1) : null;
            $incomeYear = self::mul(self::mul($d, self::rat('365')), $u);
            $depreciation = self::div(self::sub($price, $resale), $life);
            $running = self::add($g['yearlyCosts'], self::mul($cpr, $perYear));
            $profitYear = self::sub(self::sub($incomeYear, $depreciation), $running);
            $ppy = self::roundTo(self::mul($profitYear, self::rat(self::pow10($g['decimals']))), 0);
            if (self::ucmp(ltrim($ppy, '-'), self::MAX_MINOR) >= 0) {
                return self::fail($method, [['code' => 'amount_too_large', 'field' => null]]);
            }
            array_push($steps, ['income_per_rental', $income], ['profit_per_rental', $profit],
                ['payback_rentals', $rentals !== null ? self::rat($rentals) : null], ['rentals_per_month', $perMonth],
                ['payback_months', $monthsExact], ['rentals_per_year', $perYear], ['income_per_year', $incomeYear],
                ['depreciation_per_year', $depreciation], ['running_costs_per_year', $running],
                ['profit_per_year', $profitYear]);
            $payback = ['rentals' => $rentals !== null ? (int) $rentals : null,
                'months' => $months !== null ? (float) self::fixed($months, 1) : null, 'profitPerYear' => (int) $ppy,
                'rentalsPerYear' => (float) self::fixed($perYear, 1)];
            $lifeMonths = self::mul($life, self::rat('12'));
            $halfLife = self::div($lifeMonths, self::rat('2'));
            if ($rentals === null || $payback['profitPerYear'] < 0 || self::cmp($months, $lifeMonths) > 0) {
                $verdict = 'loss';
            } elseif (self::cmp($months, self::rat('12')) <= 0 && self::cmp($months, $halfLife) <= 0) {
                $verdict = 'strong';
            } elseif (self::cmp($months, $halfLife) <= 0) {
                $verdict = 'ok';
            } else {
                $verdict = 'slow';
            }
        }

        $warnings = [];
        if (in_array(0, $rates, true)) {
            $warnings[] = ['code' => 'rounded_to_zero'];
        }
        if ($price === null) {
            $warnings[] = ['code' => 'payback_needs_price'];
        } else {
            if ($payback['rentals'] === null) {
                $warnings[] = ['code' => 'never_pays_back'];
            }
            if ($months !== null && self::cmp($months, self::mul($life, self::rat('12'))) > 0) {
                $warnings[] = ['code' => 'beyond_life'];
            }
            if ($payback['profitPerYear'] < 0) {
                $warnings[] = ['code' => 'loses_money'];
            }
        }

        $formulaSteps = [];
        foreach ($steps as [$code, $value]) {
            $formulaSteps[] = ['code' => $code, 'value' => $value !== null ? self::trimmed($value, 6) : null];
        }
        return [
            'ok' => true,
            'errors' => [],
            'warnings' => $warnings,
            'method' => $method,
            'day' => ['exact' => self::fixed($exact6, 6), 'minor' => $dayMinor],
            'rates' => $rates,
            'payback' => $payback,
            'verdict' => $verdict,
            'formula' => ['method' => $method, 'inputs' => self::inputs($method, $g), 'steps' => $formulaSteps],
        ];
    }

    /**
     * @param array<string,mixed> $g
     * @return array<string,mixed>
     */
    private static function inputs(string $method, array $g): array
    {
        $t = static fn (?array $x): ?string => $x !== null ? self::trimmed($x, 4) : null;
        $out = ['price' => $t($g['price']), 'lifeYears' => $t($g['lifeYears']), 'utilisation' => $t($g['utilisation']),
            'rentalDays' => $t($g['rentalDays']), 'costPerRental' => $t($g['costPerRental']),
            'yearlyCosts' => $t($g['yearlyCosts']), 'resale' => $t($g['resale'])];
        switch ($method) {
            case 'roi':
                $out['returnPercent'] = $t($g['returnPercent']);
                break;
            case 'payback':
                $out['paybackRentals'] = $t($g['paybackRentals']);
                break;
            case 'margin':
                $out['marginPercent'] = $t($g['marginPercent']);
                break;
            case 'percent':
                $out['pricePercent'] = $t($g['pricePercent']);
                break;
            case 'market':
                $out['competitorRates'] = array_map($t, $g['competitorRates']);
                $out['marketPosition'] = $g['marketPosition'];
                break;
            case 'check':
                $out['dayRate'] = $t($g['dayRate']);
                break;
        }
        $out['ladder'] = $g['ladder'];
        $out['rounding'] = $g['rounding'];
        $out['decimals'] = $g['decimals'];
        return $out;
    }

    // ---- PS1 reading numbers and choices --------------------------------------------------------------------------

    /**
     * A number as fine units (1/10,000), BLANK, NAN or HUGE (|x| ≥ 10^12). More than 4 decimals round half away from
     * zero; floats read as their shortest round-trip decimal (as JavaScript's String(x)).
     */
    private static function read(mixed $v): int|string
    {
        if ($v === null) {
            return self::BLANK;
        }
        if (is_bool($v)) {
            return self::NAN;
        }
        if (is_int($v)) {
            $s = (string) $v;
        } elseif (is_float($v)) {
            if (!is_finite($v)) {
                return self::NAN;
            }
            $s = self::shortest($v);
        } elseif (is_string($v)) {
            $s = trim($v, " \t\r\n");
            if ($s === '') {
                return self::BLANK;
            }
        } else {
            return self::NAN;
        }
        if (preg_match('/^([+-]?)(\d+\.?\d*|\.\d+)(?:[eE]([+-]?\d+))?$/D', $s, $m) !== 1) {
            return self::NAN;
        }
        $parts = explode('.', $m[2], 2);
        $ip = $parts[0];
        $fp = $parts[1] ?? '';
        if (ltrim($ip . $fp, '0') === '') {
            return 0;
        }
        $e = 0;
        $exp = $m[3] ?? '';
        if ($exp !== '') {
            $neg = $exp[0] === '-';
            $es = ltrim(ltrim($exp, '+-'), '0');
            if (strlen($es) > 6) {
                return $neg ? 0 : self::HUGE;
            }
            $e = $es === '' ? 0 : ($neg ? -(int) $es : (int) $es);
        }
        $lead = strlen(ltrim($ip, '0'));
        $msd = $lead > 0 ? $lead + $e : $e - (strlen($fp) - strlen(ltrim($fp, '0')));
        if ($msd > 12) {
            return self::HUGE;
        }
        if ($msd < -4) {
            return 0;
        }
        $digits = $ip . $fp;
        $shift = $e - strlen($fp) + 4;   // value × 10^4 = digits × 10^shift
        if ($shift >= 0) {
            $fine = (int) (ltrim($digits, '0') . str_repeat('0', $shift));
        } else {
            $cut = strlen($digits) + $shift;
            $kept = $cut > 0 ? substr($digits, 0, $cut) : '';
            $next = $cut >= 0 && $cut < strlen($digits) ? (int) $digits[$cut] : 0;
            $fine = (int) (ltrim($kept, '0') ?: '0') + ($next >= 5 ? 1 : 0);
        }
        return $m[1] === '-' && $fine !== 0 ? -$fine : $fine;
    }

    /** The shortest decimal that reads back as the same float (what JavaScript's String(x) prints). */
    private static function shortest(float $f): string
    {
        for ($p = 1; $p <= 17; $p++) {
            $s = sprintf('%.' . $p . 'g', $f);
            if ((float) $s === $f) {
                return $s;
            }
        }
        return sprintf('%.17g', $f);
    }

    /** A choice (method, position, ladder, rounding): '' when blank, its trimmed lower-case text, null when unusable. */
    private static function enum(mixed $v): ?string
    {
        if ($v === null) {
            return '';
        }
        if (is_int($v) || is_float($v)) {
            $r = self::read($v);
            return is_int($r) ? self::trimmed(self::fine($r), 4) : null;
        }
        if (!is_string($v)) {
            return null;
        }
        return strtolower(trim($v, " \t\r\n"));
    }

    // ---- exact fractions [numerator, denominator] of decimal digit strings ----------------------------------------

    /** @return array{0:string,1:string} */
    private static function fine(int $v): array
    {
        return self::rat((string) $v, (string) self::SCALE);
    }

    /** A decimal string ("0.25", "30.4") as a fraction. @return array{0:string,1:string} */
    private static function dec(string $s): array
    {
        $p = explode('.', $s, 2);
        $fp = $p[1] ?? '';
        return self::rat($p[0] . $fp, self::pow10(strlen($fp)));
    }

    /** @return array{0:string,1:string} */
    private static function rat(string $num, string $den = '1'): array
    {
        $num = self::norm($num);
        if ($num === '0') {
            return ['0', '1'];
        }
        $neg = $num[0] === '-';
        $n = $neg ? substr($num, 1) : $num;
        $tz = min(strlen($n) - strlen(rtrim($n, '0')), strlen($den) - strlen(rtrim($den, '0')));
        if ($tz > 0) {
            $n = substr($n, 0, -$tz);
            $den = substr($den, 0, -$tz);
        }
        return [$neg ? '-' . $n : $n, $den];
    }

    private static function pow10(int $k): string
    {
        return '1' . str_repeat('0', $k);
    }

    /** @param array{0:string,1:string} $a @param array{0:string,1:string} $b @return array{0:string,1:string} */
    private static function add(array $a, array $b): array
    {
        if ($a[1] === $b[1]) {
            return self::rat(self::sadd($a[0], $b[0]), $a[1]);
        }
        return self::rat(self::sadd(self::smul($a[0], $b[1]), self::smul($b[0], $a[1])), self::umul($a[1], $b[1]));
    }

    /** @param array{0:string,1:string} $a @param array{0:string,1:string} $b @return array{0:string,1:string} */
    private static function sub(array $a, array $b): array
    {
        return self::add($a, [self::neg($b[0]), $b[1]]);
    }

    /** @param array{0:string,1:string} $a @param array{0:string,1:string} $b @return array{0:string,1:string} */
    private static function mul(array $a, array $b): array
    {
        return self::rat(self::smul($a[0], $b[0]), self::umul($a[1], $b[1]));
    }

    /** a ÷ b, b ≠ 0. @param array{0:string,1:string} $a @param array{0:string,1:string} $b @return array{0:string,1:string} */
    private static function div(array $a, array $b): array
    {
        $num = self::smul($a[0], $b[1]);
        $den = self::smul($a[1], $b[0]);
        if ($den[0] === '-') {
            $den = substr($den, 1);
            $num = self::neg($num);
        }
        return self::rat($num, $den);
    }

    /** @param array{0:string,1:string} $a @param array{0:string,1:string} $b */
    private static function cmp(array $a, array $b): int
    {
        return self::scmp(self::smul($a[0], $b[1]), self::smul($b[0], $a[1]));
    }

    /** @param array{0:string,1:string} $a */
    private static function sign(array $a): int
    {
        return $a[0] === '0' ? 0 : ($a[0][0] === '-' ? -1 : 1);
    }

    /** a × 10^places rounded half away from zero, as an integer string. @param array{0:string,1:string} $a */
    private static function roundTo(array $a, int $places): string
    {
        $neg = $a[0][0] === '-';
        $n = ($neg ? substr($a[0], 1) : $a[0]) . str_repeat('0', $places);
        [$q, $r] = self::udivmod($n, $a[1]);
        if (self::ucmp(self::uadd($r, $r), $a[1]) >= 0) {
            $q = self::uadd($q, '1');
        }
        return $neg && $q !== '0' ? '-' . $q : $q;
    }

    /** @param array{0:string,1:string} $a @return array{0:string,1:string} */
    private static function roundToRat(array $a, int $places): array
    {
        return self::rat(self::roundTo($a, $places), self::pow10($places));
    }

    /** The smallest whole number ≥ a, for a > 0. @param array{0:string,1:string} $a */
    private static function ceil(array $a): string
    {
        [$q, $r] = self::udivmod($a[0], $a[1]);
        return $r === '0' ? $q : self::uadd($q, '1');
    }

    /** a with exactly `places` decimals ("8.561644"). @param array{0:string,1:string} $a */
    private static function fixed(array $a, int $places): string
    {
        $q = self::roundTo($a, $places);
        $neg = $q[0] === '-';
        $d = $neg ? substr($q, 1) : $q;
        if ($places > 0) {
            $d = str_pad($d, $places + 1, '0', STR_PAD_LEFT);
            $d = substr($d, 0, -$places) . '.' . substr($d, -$places);
        }
        return ($neg ? '-' : '') . $d;
    }

    /** a with up to `places` decimals, trailing zeros dropped ("146", "6.08"). @param array{0:string,1:string} $a */
    private static function trimmed(array $a, int $places): string
    {
        $s = self::fixed($a, $places);
        if (str_contains($s, '.')) {
            $s = rtrim(rtrim($s, '0'), '.');
        }
        return $s === '-0' ? '0' : $s;
    }

    // ---- whole numbers as decimal digit strings (signed: s*, unsigned: u*) ----------------------------------------

    private static function norm(string $s): string
    {
        $neg = $s !== '' && $s[0] === '-';
        $d = ltrim($neg ? substr($s, 1) : $s, '0');
        if ($d === '') {
            return '0';
        }
        return $neg ? '-' . $d : $d;
    }

    private static function neg(string $s): string
    {
        return $s === '0' ? '0' : ($s[0] === '-' ? substr($s, 1) : '-' . $s);
    }

    private static function sadd(string $a, string $b): string
    {
        $na = $a[0] === '-';
        $nb = $b[0] === '-';
        $ua = $na ? substr($a, 1) : $a;
        $ub = $nb ? substr($b, 1) : $b;
        if ($na === $nb) {
            return self::norm(($na ? '-' : '') . self::uadd($ua, $ub));
        }
        $c = self::ucmp($ua, $ub);
        if ($c === 0) {
            return '0';
        }
        return $c > 0 ? self::norm(($na ? '-' : '') . self::usub($ua, $ub)) : self::norm(($nb ? '-' : '') . self::usub($ub, $ua));
    }

    private static function smul(string $a, string $b): string
    {
        $na = $a[0] === '-';
        $nb = $b[0] === '-';
        $p = self::umul($na ? substr($a, 1) : $a, $nb ? substr($b, 1) : $b);
        return $na !== $nb && $p !== '0' ? '-' . $p : $p;
    }

    private static function scmp(string $a, string $b): int
    {
        $na = $a[0] === '-';
        $nb = $b[0] === '-';
        if ($na !== $nb) {
            return $na ? -1 : 1;
        }
        $c = self::ucmp($na ? substr($a, 1) : $a, $nb ? substr($b, 1) : $b);
        return $na ? -$c : $c;
    }

    private static function ucmp(string $a, string $b): int
    {
        $la = strlen($a);
        $lb = strlen($b);
        if ($la !== $lb) {
            return $la <=> $lb;
        }
        return strcmp($a, $b) <=> 0;
    }

    private static function uadd(string $a, string $b): string
    {
        $out = [];
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        $carry = 0;
        while ($i >= 0 || $j >= 0 || $carry > 0) {
            $s = $carry + ($i >= 0 ? ord($a[$i]) - 48 : 0) + ($j >= 0 ? ord($b[$j]) - 48 : 0);
            $carry = $s >= 10 ? 1 : 0;
            $out[] = $s - 10 * $carry;
            $i--;
            $j--;
        }
        return self::norm(implode('', array_reverse($out)));
    }

    /** a − b for a ≥ b ≥ 0. */
    private static function usub(string $a, string $b): string
    {
        $out = [];
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        $borrow = 0;
        while ($i >= 0) {
            $s = ord($a[$i]) - 48 - $borrow - ($j >= 0 ? ord($b[$j]) - 48 : 0);
            $borrow = $s < 0 ? 1 : 0;
            $out[] = $s + 10 * $borrow;
            $i--;
            $j--;
        }
        return self::norm(implode('', array_reverse($out)));
    }

    private static function umul(string $a, string $b): string
    {
        if ($a === '0' || $b === '0') {
            return '0';
        }
        if ($a === '1') {
            return $b;
        }
        if ($b === '1') {
            return $a;
        }
        $la = strlen($a);
        $lb = strlen($b);
        $r = array_fill(0, $la + $lb, 0);
        for ($i = $la - 1; $i >= 0; $i--) {
            $da = ord($a[$i]) - 48;
            if ($da === 0) {
                continue;
            }
            for ($j = $lb - 1; $j >= 0; $j--) {
                $r[$i + $j + 1] += $da * (ord($b[$j]) - 48);
            }
        }
        for ($k = $la + $lb - 1; $k > 0; $k--) {
            if ($r[$k] >= 10) {
                $r[$k - 1] += intdiv($r[$k], 10);
                $r[$k] %= 10;
            }
        }
        return self::norm(implode('', $r));
    }

    /** [a div b, a mod b] for a ≥ 0, b > 0. @return array{0:string,1:string} */
    private static function udivmod(string $a, string $b): array
    {
        if (self::ucmp($a, $b) < 0) {
            return ['0', $a];
        }
        $n = strlen($a);
        $q = '';
        if (strlen($b) <= 9) {
            $d = (int) $b;
            $r = 0;
            for ($i = 0; $i < $n; $i++) {
                $r = $r * 10 + (ord($a[$i]) - 48);
                $q .= intdiv($r, $d);
                $r %= $d;
            }
            return [self::norm($q), (string) $r];
        }
        $r = '0';
        for ($i = 0; $i < $n; $i++) {
            $r = $r === '0' ? $a[$i] : $r . $a[$i];
            $k = 0;
            while (self::ucmp($r, $b) >= 0) {
                $r = self::usub($r, $b);
                $k++;
            }
            $q .= $k;
        }
        return [self::norm($q), $r];
    }
}
