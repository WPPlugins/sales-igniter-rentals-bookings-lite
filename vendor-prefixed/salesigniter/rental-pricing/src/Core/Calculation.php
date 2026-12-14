<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Core;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Guests\GuestsConfig;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Rates\RateTable;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Issue;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Line;
use Sibooking\Vendor\SalesIgniter\RentalPricing\PriceError;
use Sibooking\Vendor\SalesIgniter\RentalPricing\PriceRequest;
use Sibooking\Vendor\SalesIgniter\RentalPricing\PriceResult;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\FreeClosedDays;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\GuestFees;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\LengthRules;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\Location;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Pro\Seasons;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Spec;

/**
 * The fixed pipeline (SPEC R15). Every step is a line; stages 1–6 are per unit, 7–8 per
 * line:
 *
 *   1 base cover (rate seasons and length-rule rates included)   4 location % / amount
 *   2 season, then weekday adjustments (R13, R29)                5 minimum charge
 *   3 length rule % / amount                                     6 per-rental fee
 *   7 guests   8 route fee   9 rounding line
 *
 * R58: free closed days come off the billable length before stage 1 (after R16's unbilled days) and are
 * listed by one `closed_days` line of kind `info` (amount 0) right after the base lines.
 *
 * R56: a group price replaces stage 1-3 for the whole party (quantity 1); stages 4-6, 8 and 9
 * apply as usual and the per-guest lines of stage 7 are skipped.
 *
 * Percentages multiply the rounded running total; amounts add; no step takes the running
 * total below 0 (clamped, with the warning `clamped_at_zero`).
 */
final class Calculation
{
    public static function run(PriceRequest $r): PriceResult
    {
        $c = $r->config;
        $ctx = $r->context;
        $dec = $ctx->decimals;
        $warn = new Issues();
        foreach ($c->issues() as $i) {
            $warn->push($i);
        }

        if ($r->quantity < 1) {
            return PriceResult::failure(new PriceError(PriceError::INVALID_QUANTITY, ['quantity_below_1']), $r, $warn->all());
        }

        $missing = $c->unavailable;
        $hasPro = class_exists(Location::class);
        if ($ctx->location !== null && $ctx->location !== [] && !$hasPro) {
            $missing[] = 'location';
        }
        if ($ctx->routeFee !== null && $ctx->routeFee !== '' && !$hasPro) {
            $missing[] = 'route_fee';
        }
        if ($missing !== []) {
            foreach (array_unique($missing) as $f) {
                $warn->add('feature_unavailable', $f, null, 'This input needs the Pro pricing modules, which are not installed.');
            }
            return PriceResult::failure(new PriceError(PriceError::FEATURE_UNAVAILABLE, array_values(array_unique($missing))), $r, $warn->all());
        }

        [$tl, $err] = Timeline::resolve($r->window, $c->chargeReturnDay, $ctx->maxWindowDays);
        if ($tl === null) {
            return PriceResult::failure($err ?? new PriceError(PriceError::INVALID_WINDOW), $r, $warn->all());
        }
        if ($c->unbilledDays !== null) {
            $tl = $c->unbilledDays->apply($tl);
        }
        // R58: closed days (pick-ups and returns) are not charged, after R16's own unbilled days
        $closedLine = null;
        if ($c->freeClosedDays !== null) {
            [$tl, $closedOff, $closedMinutes] = $c->freeClosedDays->apply($tl);
            if ($closedOff !== []) {
                $closedLine = new Line('closed_days', 'info', 'closed.not_charged', FreeClosedDays::params($tl->type, $closedOff, $closedMinutes), 0, 0);
            }
        }
        $billable = $tl->billable();
        if ($tl->minutes() === 0) {
            $warn->add('nothing_billable', 'window', null, 'Every day of the rental is unbilled.');
        }

        $loc = $hasPro ? Location::parse($ctx->location, $warn) : null;
        $route = $hasPro ? Location::routeFee($ctx->routeFee, $warn) : null;

        $qty = $r->quantity;
        $party = $r->party;
        $g = $c->guests;
        $group = null;
        $hasParty = $party !== null && !$party->isEmpty();
        if ($g->mode === GuestsConfig::PERSON && $g->group !== [] && class_exists(GuestFees::class)
            && ($g->groupUse === GuestsConfig::GROUP_ALWAYS || ($party !== null && $party->private))) {
            // R56: the whole party at one price; the seats pick the band (the quantity when no party is given)
            $seats = $hasParty ? max(1, $party->guests + ($g->infantsTakeSeat ? $party->infants : 0)) : $qty;
            $band = GuestFees::band($g->group, $seats);
            if ($band === null) {
                $max = (int) $g->group[count($g->group) - 1]['upTo'];
                return PriceResult::failure(new PriceError(PriceError::PARTY_TOO_LARGE, ['group_up_to_' . $max]), $r, $warn->all());
            }
            $group = ['seats' => $seats, 'band' => $band];
            if ($qty !== 1) {
                $warn->add('quantity_set_to_group', 'quantity', null, 'A group price is for the whole party; the quantity is 1.');
                $qty = 1;
            }
        } elseif ($hasParty && $g->mode === GuestsConfig::PERSON) {
            $seats = max(1, $party->guests + ($g->infantsTakeSeat ? $party->infants : 0));
            if ($seats !== $qty) {
                $warn->add('quantity_set_to_seats', 'quantity', null, 'A per-person product books one seat per guest; the quantity is the party\'s seats.');
                $qty = $seats;
            }
        }

        $pricer = new TablePricer($c, $tl, $qty, $dec);
        $wl = [];
        $running = 0;
        $dep = $group === null ? $c->departures?->match($tl) : null;
        if ($group !== null) {
            $amt = Decimal::fineToMinor($group['band']['price'], $dec);
            $params = ['seats' => $group['seats']] + ($group['band']['upTo'] !== null ? ['upTo' => $group['band']['upTo']] : []) + ['price' => Decimal::format($group['band']['price'])];
            $lines = [new Line('group', 'rate', 'rate.group', $params, $amt, $amt, null, $tl->rangeStrings())];
            $running = $amt;
        } elseif ($dep !== null) {
            $amt = Decimal::fineToMinor($dep['price'], $dec);
            $lines = [new Line('departure', 'rate', 'rate.departure', ['departure' => $dep['id'], 'length' => $dep['length']->toString()], $amt, $amt, null, $tl->rangeStrings())];
            $running = $amt;
        } else {
            $baseTable = $loc !== null && $loc->mode === Location::REPLACE ? $loc->rates : $c->rates;
            $baseSource = $loc !== null && $loc->mode === Location::REPLACE ? ['table' => 'location'] : ['table' => 'base'];
            $full = $tl->minutes();
            $sel = $c->lengthRules?->select($full, $c->lengthStacking);
            // R10: no rates but a per-rental fee is a flat price per rental, whatever the length
            $feeOnly = $c->perRentalFee !== null && $c->perRentalFee > 0 && !$pricer->usable($baseTable);
            $basePricer = static function (int $lb) use ($pricer, $baseTable, $baseSource, $sel, $feeOnly): array|string {
                $empty = ['remainderMinutes' => 0, 'remainderMinor' => 0, 'portions' => []];
                if ($lb <= 0) {
                    return [Priced::zero(), $empty];
                }
                $table = $baseTable;
                $kind = 'rate';
                $prefix = 'rate';
                $params = $baseSource;
                if ($sel !== null && $sel['table'] !== null && $pricer->usable($sel['table']['rates'])) {
                    $table = $sel['table']['rates'];
                    $kind = 'length';
                    $prefix = 'length';
                    $params = ['table' => 'length', 'rule' => $sel['table']['id']];
                }
                $portions = $sel !== null ? LengthRules::portions($sel['beyond'], $lb) : [];
                $rem = $lb;
                foreach ($portions as $p) {
                    if ($p['rule']['rates'] !== null && $pricer->usable($p['rule']['rates'])) {
                        $rem -= $p['minutes'];
                    }
                }
                $main = $pricer->price($table, $rem, $kind, $prefix, $params);
                if ($main === PriceError::NO_RATES && $feeOnly && $table === $baseTable) {
                    $main = Priced::zero();
                }
                if (is_string($main)) {
                    return $main;
                }
                $priced = $main;
                $info = ['remainderMinutes' => $rem, 'remainderMinor' => $main->minor, 'portions' => []];
                foreach ($portions as $p) {
                    $rule = $p['rule'];
                    if ($rule['rates'] !== null && $pricer->usable($rule['rates'])) {
                        $pp = $pricer->price($rule['rates'], $p['minutes'], 'length', 'length', ['table' => 'length', 'rule' => $rule['id'], 'beyond' => true]);
                        if (is_string($pp)) {
                            return $pp;
                        }
                        $priced = $priced->plus($pp);
                        $info['portions'][] = ['rule' => $rule, 'minutes' => $p['minutes'], 'minor' => $pp->minor];
                    } else {
                        $info['portions'][] = ['rule' => $rule, 'minutes' => $p['minutes'], 'minor' => null];
                    }
                }
                return [$priced, $info];
            };

            // R13 dated seasons, then R29 weekday prices
            $seasons = $c->weekdayPrices !== null ? Seasons::withWeekdays($c->seasons, $c->weekdayPrices) : $c->seasons;
            if ($seasons !== null) {
                $res = $seasons->apply(
                    $tl,
                    $basePricer,
                    static function (RateTable $t, int $m, array $p) use ($pricer): Priced|string {
                        $k = isset($p['weekday']) ? 'weekday' : 'season';
                        return $pricer->price($t, $m, $k, $k, ['table' => $k] + $p);
                    },
                    static fn (RateTable $t): bool => $pricer->usable($t),
                    $dec,
                );
                if (is_string($res)) {
                    return PriceResult::failure(new PriceError($res, [$res === PriceError::WINDOW_TOO_LONG ? 'grid_too_fine' : 'no_points_for_this_rental']), $r, $warn->all());
                }
                $priced = $res['priced'];
                $info = $res['info'];
            } else {
                $b = $basePricer($full);
                if (is_string($b)) {
                    return PriceResult::failure(new PriceError($b, [$b === PriceError::WINDOW_TOO_LONG ? 'grid_too_fine' : 'no_points_for_this_rental']), $r, $warn->all());
                }
                [$priced, $info] = $b;
            }
            $lines = $priced->lines;
            $running = $priced->minor;
            foreach ($priced->warnings as $w) {
                $warn->push($w);
            }

            // 3. length rule percentages and amounts
            if ($sel !== null) {
                foreach ($info['portions'] as $p) {
                    $rule = $p['rule'];
                    $params = ['rule' => $rule['id'], 'beyond' => true, 'minutes' => $p['minutes']];
                    if ($rule['percent'] !== null) {
                        $amt = $p['minor'] !== null
                            ? Num::mulDiv($p['minor'], $rule['percent'], 100 * Decimal::SCALE)
                            : ($info['remainderMinutes'] > 0 ? Num::mulDiv($info['remainderMinor'], $rule['percent'] * $p['minutes'], 100 * Decimal::SCALE * $info['remainderMinutes']) : 0);
                        [$amt, $running] = self::clamp($amt, $running, 'lengthRules', $wl);
                        $lines[] = new Line('length_percent', 'length', 'length.percent', $params + ['percent' => Decimal::format($rule['percent'])], $amt, $amt);
                    }
                    if ($rule['amount'] !== null) {
                        $amt = Decimal::fineToMinor($rule['amount'], $dec);
                        [$amt, $running] = self::clamp($amt, $running, 'lengthRules', $wl);
                        $lines[] = new Line('length_amount', 'length', 'length.amount', $params + ['amount' => Decimal::format($rule['amount'])], $amt, $amt);
                    }
                }
                foreach ($sel['whole'] as $rule) {
                    $params = ['rule' => $rule['id']];
                    if ($rule['percent'] !== null) {
                        $amt = Num::mulDiv($running, $rule['percent'], 100 * Decimal::SCALE);
                        [$amt, $running] = self::clamp($amt, $running, 'lengthRules', $wl);
                        $lines[] = new Line('length_percent', 'length', 'length.percent', $params + ['percent' => Decimal::format($rule['percent'])], $amt, $amt);
                    }
                    if ($rule['amount'] !== null) {
                        $amt = Decimal::fineToMinor($rule['amount'], $dec);
                        [$amt, $running] = self::clamp($amt, $running, 'lengthRules', $wl);
                        $lines[] = new Line('length_amount', 'length', 'length.amount', $params + ['amount' => Decimal::format($rule['amount'])], $amt, $amt);
                    }
                }
            }
        }

        // 4. location percentage or amount
        if ($loc !== null && $loc->mode === Location::PERCENT) {
            $amt = Num::mulDiv($running, $loc->percent, 100 * Decimal::SCALE);
            [$amt, $running] = self::clamp($amt, $running, 'context.location', $wl);
            $lines[] = new Line('location_percent', 'location', 'location.percent', ['location' => $loc->id, 'percent' => Decimal::format($loc->percent)], $amt, $amt);
        } elseif ($loc !== null && $loc->mode === Location::AMOUNT) {
            $amt = Decimal::fineToMinor($loc->amount, $dec);
            [$amt, $running] = self::clamp($amt, $running, 'context.location', $wl);
            $lines[] = new Line('location_amount', 'location', 'location.amount', ['location' => $loc->id, 'amount' => Decimal::format($loc->amount)], $amt, $amt);
        }

        // 5. minimum charge
        if ($c->minimumCharge !== null) {
            $min = Decimal::fineToMinor($c->minimumCharge, $dec);
            if ($running < $min) {
                $lines[] = new Line('minimum', 'minimum', 'minimum.charge', ['minimum' => Decimal::format($c->minimumCharge)], $min - $running, $min - $running);
                $running = $min;
            }
        }

        // 6. per-rental fee
        if ($c->perRentalFee !== null) {
            $fee = Decimal::fineToMinor($c->perRentalFee, $dec);
            $lines[] = new Line('fee', 'fee', 'fee.per_rental', ['amount' => Decimal::format($c->perRentalFee)], $fee, $fee);
            $running += $fee;
        }
        foreach ($wl as $w) {
            $warn->push($w);
        }

        // R58.6: the closed-day line (amount 0) right after the base lines; a group price or a departure has none
        if ($closedLine !== null && $group === null && $dep === null) {
            $at = 0;
            foreach ($lines as $i => $l) {
                if (in_array($l->code, ['rate', 'increment', 'addon', 'prorata'], true)) {
                    $at = $i + 1;
                }
            }
            array_splice($lines, $at, 0, [$closedLine]);
        }

        $seat = $running;
        $out = [];
        foreach ($lines as $l) {
            $out[] = new Line($l->code, $l->kind, $l->labelKey, $l->params, Num::mul($l->amount, $qty), $l->amount, $l->basis, $l->range);
        }

        // 7. guests (line level); a group price (R56) already prices the whole party
        if ($group === null && $hasParty && $g->mode !== GuestsConfig::OFF) {
            $nights = match ($tl->type) {
                Timeline::NIGHT => $billable->nights,
                Timeline::DAY => $billable->days,
                default => 1,
            };
            if (class_exists(GuestFees::class)) {
                foreach (GuestFees::lines($g, $party, $qty, $seat, max(1, $nights), $dec) as $l) {
                    $out[] = $l;
                }
            }
            if ($g->mode === GuestsConfig::PERSON && $g->infantsTakeSeat && $party->infants > 0 && $seat > 0) {
                $out[] = new Line('infants', 'guest', 'guest.infants', ['infants' => $party->infants], -$party->infants * $seat, null, ['count' => $party->infants, 'unit' => 'infant', 'rate' => Decimal::formatMinor(-$seat, $dec)]);
            }
        }

        // 8. route fee, per unit
        if ($route !== null) {
            $rm = Decimal::fineToMinor($route, $dec);
            $out[] = new Line('route_fee', 'route', 'route.fee', ['amount' => Decimal::format($route)], Num::mul($rm, $qty), $rm, ['count' => $qty, 'unit' => 'unit', 'rate' => Decimal::format($route)]);
        }

        // 9. totals and the rounding line
        $total = 0;
        foreach ($out as $l) {
            $total = Num::add($total, $l->amount);
        }
        if ($total < 0) {
            $warn->add('clamped_at_zero', 'total', null, 'The line total was below 0 and is charged as 0.');
            $out[] = new Line('clamp', 'adjustment', 'adjustment.clamp', [], -$total);
            $total = 0;
        }
        $unit = Num::divRound($total, $qty);
        $diff = $unit * $qty - $total;
        if ($diff !== 0) {
            $out[] = new Line('rounding', 'rounding', 'rounding.line', ['unit' => $unit, 'quantity' => $qty], $diff);
        }
        $inputs = PriceResult::inputsOf($r);
        return new PriceResult(
            true,
            null,
            $unit * $qty,
            $unit,
            $qty,
            $ctx->currency,
            $dec,
            $out,
            $billable,
            $warn->all(),
            Spec::VERSION,
            Spec::PACKAGE,
            hash('sha256', Json::canonical($inputs)),
            $inputs,
        );
    }

    /**
     * @param list<Issue> $warnings
     * @return array{0:int,1:int}
     */
    public static function clamp(int $amt, int $running, string $path, array &$warnings): array
    {
        if ($running + $amt < 0) {
            $warnings[] = new Issue('clamped_at_zero', $path, null, 'A discount larger than the price was reduced so the price stays at 0.');
            $amt = -$running;
        }
        return [$amt, $running + $amt];
    }
}
