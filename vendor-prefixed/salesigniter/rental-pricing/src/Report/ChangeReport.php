<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing\Report;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Time\Period;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Time\WallClock;
use Sibooking\Vendor\SalesIgniter\RentalPricing\PriceRequest;
use Sibooking\Vendor\SalesIgniter\RentalPricing\PriceResult;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Window;

/**
 * The price-change report (PLAN §8): today's ("v1", the classic platform engine) price
 * against the v2 engine's for the same line, with the reason tags that can explain a
 * difference. A tag says a rule that changed under spec 2.0 is in play for this line; a
 * changed price with no tag is `unexplained` and must be looked at by hand.
 *
 * Read-only: adapters feed it rows (from fixtures, carts or past orders) and print it.
 */
final class ChangeReport
{
    /** Tag => what changed (PRICE-CHANGES.md has the long form). */
    public const TAGS = [
        'month_30' => 'Only elapsed time counts: a month point is 30 days and a calendar month inside a rental is its real days (v1: calendar months, counted as 28-31 days or one month point).',
        'year_365' => 'A year is 365 days (v1: a calendar year).',
        'hours_days_cover' => 'Hours and days are covered by the cheapest mix (v1: days first, then hours).',
        'part_period' => 'A part period rounds up to a whole one, or to the billing increment (v1: pro-rated or dropped).',
        'fee_cents' => 'The fixed fee keeps its cents (v1: whole units).',
        'rate_and_percent' => 'A rule with its own rates and a percentage applies both (v1: one of them).',
        'length_not_from_today' => 'Rental length is elapsed time (v1: counted as dates from today).',
        'length_most_specific' => 'Overlapping length rules: the most specific wins (v1: greater / lesser by list order).',
        'season_one_at_a_time' => 'One season per moment, first in the list wins (v1: overlapping rules add up).',
        'season_weighted' => 'A season percentage weighs by its share of the base part (v1: share of the whole rental).',
        'prorata_clockfree' => 'Pro-rata does not depend on the quote date (v1: the current month length).',
        'rules_once' => 'A repeating rule applies to each moment once (v1: per occurrence, overlaps counted twice).',
        'qty_band_real_qty' => 'Quantity bands use the line quantity (v1: quantity 1 on some paths).',
        'location_every_path' => 'The location rule applies on every path (v1: some paths only).',
        'add_time_retired' => 'The "add time" setting is retired (v1: it lengthened the window).',
        'month_31_rows' => 'Month rows are 30 days (v1: 31-day rows on some grids).',
        'was_unpriceable' => 'v1 had no price (error or exception); v2 prices it.',
        'return_day' => 'The picked end date is the return day and is not charged (K5; v1 Magento charged both ends).',
        'same_day_full_day' => 'A one-day date rental is one whole day (v1: 00:00 to 23:59, a minute short).',
        'days_only' => 'A date-only rental or a stay is priced by day-or-longer points (v1: hourly points could price part of it).',
        'fee_after_percent' => 'Percentages apply before the fixed fee and flat amounts (v1: they were adjusted too).',
        'season_end_inclusive' => 'A date-only season end includes that day (v1: ends at its midnight).',
        'season_flat_per_rental' => 'A season\'s flat amount is charged once per rental (v1: once per occurrence).',
        'season_rates_cover' => 'A season\'s part and the rest are each priced by the cheapest cover and rounded up on their own (v1: whole days at the rule\'s daily price taken from the rental, then only the leftover hours).',
        'repeat_from_first' => 'A repeating rule starts on its first date (v1: repeated around today, also before it).',
        'addon_longer_ignored' => 'An add-on period longer than its main period is ignored (v1: used).',
        'length_beyond_portion' => 'A "matched range" length rule prices the part of the rental beyond its start length (v1: from the start, up to the rule\'s range).',
        'unbilled_dates' => 'Dates excluded from price come off by R16: all day, the whole days; with times, exactly those minutes off a timed rental and only whole covered days off a day rental (v1 Magento: each closure\'s length once, and a closure with times often lengthened the rental; package 1.0.0: every day the times touched).',
    ];

    /** @var list<array<string,mixed>> */
    private array $rows = [];

    /**
     * Add one line. $v1 is today's total in minor units, or null when today's engine had
     * no price. $hints are tags the caller knows from the platform data (e.g.
     * `add_time_retired`, `month_31_rows`).
     *
     * @param list<string> $hints
     * @return array<string,mixed> the row
     */
    public function add(string $id, PriceRequest $r, PriceResult $v2, ?int $v1, array $hints = [], string $note = ''): array
    {
        $changed = $v1 === null || !$v2->ok || $v1 !== $v2->total;
        $tags = $changed ? self::tags($r, $v1, $v2, $hints) : [];
        $row = [
            'id' => $id,
            'v1' => $v1,
            'v2' => $v2->ok ? $v2->total : null,
            'v2Error' => $v2->error?->code,
            'delta' => $v1 !== null && $v2->ok ? $v2->total - $v1 : null,
            'changed' => $changed,
            'tags' => $tags,
            'unexplained' => $changed && $tags === [],
            'note' => $note,
        ];
        $this->rows[] = $row;
        return $row;
    }

    /**
     * The tags whose rule is in play for this request. Heuristic by design: a tag is a
     * candidate explanation, read with the line's numbers.
     *
     * @param list<string> $hints
     * @return list<string>
     */
    public static function tags(PriceRequest $r, ?int $v1, PriceResult $v2, array $hints = []): array
    {
        $t = [];
        foreach ($hints as $h) {
            if (isset(self::TAGS[$h])) {
                $t[$h] = true;
            }
        }
        if ($v1 === null) {
            $t['was_unpriceable'] = true;
        }
        $c = $r->config->toArray();
        $w = $r->window;
        [$ws, $we] = self::span($w);
        $len = $we - $ws;

        $tables = [$c['rates'] ?? []];
        foreach (['seasons', 'lengthRules'] as $k) {
            foreach (is_array($c[$k] ?? null) ? $c[$k] : [] as $row) {
                if (is_array($row['rates'] ?? null)) {
                    $tables[] = $row['rates'];
                }
            }
        }
        $sub = false;
        $dayPlus = false;
        $subDay = null;
        $fullDay = null;
        // v1 measured long rentals in calendar months (a month inside a rental counted as
        // 28-31 days or as one month point); v2 counts elapsed time only.
        if ($len >= 28 * 1440) {
            $t['month_30'] = true;
        }
        if ($len >= 365 * 1440) {
            $t['year_365'] = true;
        }
        $smallest = null;
        foreach ($tables as $ti => $table) {
            foreach ($table as $p) {
                $per = Period::parse($p['period'] ?? null);
                if ($per === null) {
                    continue;
                }
                $m = $per->minutes();
                $smallest = $smallest === null ? $m : min($smallest, $m);
                $m < 1440 ? $sub = true : $dayPlus = true;
                // the cheapest price of a day by sub-day points, and by day-or-longer points
                $perDay = intdiv((int) round((float) ($p['amount'] ?? 0) * 10000) * 1440, $m);
                if ($ti > 0) {
                    continue; // only the product's own table decides hours against days
                }
                if ($m < 1440) {
                    $subDay = min($subDay ?? PHP_INT_MAX, $perDay);
                } else {
                    $fullDay = min($fullDay ?? PHP_INT_MAX, $perDay);
                }
            }
        }
        if ($w->type === Window::PERIOD && $w->period !== null && in_array($w->period->unit, [Period::MONTH, Period::YEAR], true)) {
            $t[$w->period->unit === Period::MONTH ? 'month_30' : 'year_365'] = true;
        }
        if ($w->type === Window::TIME && $sub && $dayPlus && ($len % 1440 !== 0 || $subDay < $fullDay)) {
            $t['hours_days_cover'] = true;
        }
        if ($w->type === Window::TIME && $smallest !== null && $len > 0 && $len % min($smallest, 1440) !== 0) {
            $t['part_period'] = true;
        }
        if ($w->type === Window::DAY && substr($w->start, 0, 10) === substr($w->end, 0, 10)) {
            $t['same_day_full_day'] = true;
        }
        if (in_array($w->type, [Window::DAY, Window::NIGHT], true) && $sub && $dayPlus) {
            $t['days_only'] = true;
        }
        if (in_array('addon_longer_than_main', $v2->warningCodes(), true)) {
            $t['addon_longer_ignored'] = true;
        }

        $fee = $c['perRentalFee'] ?? null;
        if (is_string($fee) && (float) $fee != floor((float) $fee)) {
            $t['fee_cents'] = true;
        }
        $percentInPlay = false;
        $amountInPlay = $fee !== null;

        // seasons that touch the window
        $hit = [];
        $rateSeasonHit = false;
        foreach (is_array($c['seasons'] ?? null) ? $c['seasons'] : [] as $i => $s) {
            $first = WallClock::parse($s['from'] ?? null);
            if (($s['repeat'] ?? 'none') !== 'none' && $first !== null && $first > $ws) {
                // v1 expanded repeats around "today", also before the rule's first date
                $t['repeat_from_first'] = true;
            }
            $occ = self::occurrences($s, $ws, $we);
            if ($occ === []) {
                continue;
            }
            $hit[$i] = $occ;
            $rateSeasonHit = $rateSeasonHit || isset($s['rates']);
            if (isset($s['rates'])) {
                $t['season_rates_cover'] = true;
            }
            $amountInPlay = $amountInPlay || isset($s['amount']);
            if (isset($s['amount']) && count($occ) > 1) {
                $t['season_flat_per_rental'] = true;
            }
            for ($k = 1; $k < count($occ); $k++) {
                if ($occ[$k][0] < $occ[$k - 1][1]) {
                    $t['rules_once'] = true;
                }
            }
            if (isset($s['percent'])) {
                $percentInPlay = true;
                if (isset($s['rates'])) {
                    $t['rate_and_percent'] = true;
                }
                $inside = false;
                foreach ($occ as [$os, $oe]) {
                    $inside = $inside || ($os <= $ws && $oe >= $we);
                }
                if (!$inside || $fee !== null) {
                    $t['season_weighted'] = true;
                }
            }
            $to = WallClock::parts($s['to'] ?? null);
            if ($to !== null && !$to[5]) {
                foreach ($occ as [$os, $oe]) {
                    // the inclusive last day [oe − 1 day, oe) is inside the window
                    if ($oe - 1440 < $we && $oe > $ws) {
                        $t['season_end_inclusive'] = true;
                    }
                }
            }
        }
        foreach ($hit as $i => $occ) {
            if (isset($c['seasons'][$i]['percent']) && $rateSeasonHit) {
                $t['season_weighted'] = true;
            }
        }
        $keys = array_keys($hit);
        for ($a = 0; $a < count($keys); $a++) {
            for ($b = $a + 1; $b < count($keys); $b++) {
                foreach ($hit[$keys[$a]] as [$s1, $e1]) {
                    foreach ($hit[$keys[$b]] as [$s2, $e2]) {
                        if (max($s1, $s2, $ws) < min($e1, $e2, $we)) {
                            $t['season_one_at_a_time'] = true;
                        }
                    }
                }
            }
        }

        foreach (is_array($c['unbilledDays']['dates'] ?? null) ? $c['unbilledDays']['dates'] : [] as $u) {
            if (is_array($u) && self::occurrences($u + ['to' => $u['from'] ?? null], $ws, $we) !== []) {
                $t['unbilled_dates'] = true;
            }
        }

        $rules = is_array($c['lengthRules'] ?? null) ? $c['lengthRules'] : [];
        $matched = 0;
        foreach ($rules as $l) {
            $from = Period::parse($l['from'] ?? null)?->minutes() ?? PHP_INT_MAX;
            $to = isset($l['to']) ? Period::parse($l['to'])?->minutes() : null;
            if ($len < $from || ($to !== null && $len > $to && ($l['mode'] ?? 'whole') === 'whole')) {
                continue;
            }
            $matched++;
            if (($l['mode'] ?? 'whole') === 'beyond') {
                $t['length_beyond_portion'] = true;
            }
            $amountInPlay = $amountInPlay || isset($l['amount']);
            if (isset($l['percent'])) {
                $percentInPlay = true;
                if (isset($l['rates'])) {
                    $t['rate_and_percent'] = true;
                }
            }
        }
        if ($matched > 1 && ($c['lengthStacking'] ?? 'most_specific') === 'most_specific') {
            $t['length_most_specific'] = true;
        }
        if ($matched > 0 && $len >= 28 * 1440) {
            $t['length_not_from_today'] = true;
        }
        if ($amountInPlay && $percentInPlay) {
            $t['fee_after_percent'] = true;
        }
        if (($c['mode'] ?? 'cover') === 'prorata') {
            $t['prorata_clockfree'] = true;
        }
        if ($r->quantity > 1) {
            foreach ($c['rates'] ?? [] as $p) {
                if (isset($p['qtyFrom']) || isset($p['qtyTo'])) {
                    $t['qty_band_real_qty'] = true;
                }
            }
        }
        if ($r->context->location !== null && $r->context->location !== []) {
            $t['location_every_path'] = true;
        }
        $out = array_keys($t);
        sort($out);
        return $out;
    }

    /** @return array{0:int,1:int} the window in minutes (0, 0 when it does not parse) */
    private static function span(Window $w): array
    {
        if ($w->type === Window::TIME) {
            return [WallClock::parse($w->start) ?? 0, WallClock::parse($w->end) ?? 0];
        }
        $s = WallClock::parseDate($w->start);
        if ($s === null) {
            return [0, 0];
        }
        $e = match ($w->type) {
            Window::PERIOD => $s * 1440 + ($w->period?->minutes() ?? 0),
            Window::DAY => ((WallClock::parseDate($w->end) ?? $s)) * 1440,
            default => (WallClock::parseDate($w->end) ?? $s) * 1440,
        };
        return [$s * 1440, max($s * 1440, $e)];
    }

    /**
     * Occurrences of a season row overlapping [ws, we), without the Pro module (the report
     * also runs in the Core-only build): none / daily / weekly / monthly / yearly.
     *
     * @return list<array{0:int,1:int}>
     */
    private static function occurrences(array $s, int $ws, int $we): array
    {
        $f = WallClock::parts($s['from'] ?? null);
        $t = WallClock::parts($s['to'] ?? null);
        if ($f === null || $t === null || $we <= $ws) {
            return [];
        }
        $at = static function (array $p, int $k, string $rep): int {
            [$y, $m, $d] = $p;
            $z = match ($rep) {
                'daily' => WallClock::daysFromCivil($y, $m, $d) + $k,
                'weekly' => WallClock::daysFromCivil($y, $m, $d) + 7 * $k,
                'monthly' => WallClock::addMonths($y, $m, $d, $k),
                'yearly' => WallClock::addMonths($y, $m, $d, 12 * $k),
                default => WallClock::daysFromCivil($y, $m, $d),
            };
            return $z * 1440 + $p[3] * 60 + $p[4];
        };
        $rep = (string) ($s['repeat'] ?? 'none');
        $out = [];
        for ($k = 0; $k < 2000; $k++) {
            $os = $at($f, $k, $rep);
            $oe = $at($t, $k, $rep) + ($t[5] ? 0 : 1440);
            if ($oe <= $os) {
                $oe = $at($t, $k + 1, $rep) + ($t[5] ? 0 : 1440);
            }
            if ($os >= $we) {
                break;
            }
            if ($oe > $ws) {
                $out[] = [$os, $oe];
            }
            if ($rep === 'none') {
                break;
            }
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public function rows(): array
    {
        return $this->rows;
    }

    /** @return array{lines:int, changed:int, unexplained:int, up:int, down:int, byTag:array<string,int>} */
    public function summary(): array
    {
        $s = ['lines' => count($this->rows), 'changed' => 0, 'unexplained' => 0, 'up' => 0, 'down' => 0, 'byTag' => []];
        foreach ($this->rows as $r) {
            if (!$r['changed']) {
                continue;
            }
            $s['changed']++;
            $s['unexplained'] += $r['unexplained'] ? 1 : 0;
            if ($r['delta'] !== null) {
                $s[$r['delta'] > 0 ? 'up' : 'down'] += $r['delta'] !== 0 ? 1 : 0;
            }
            foreach ($r['tags'] as $tag) {
                $s['byTag'][$tag] = ($s['byTag'][$tag] ?? 0) + 1;
            }
        }
        ksort($s['byTag']);
        return $s;
    }

    public function toMarkdown(int $decimals = 2): string
    {
        $m = static fn (?int $v): string => $v === null ? '—' : number_format($v / 10 ** $decimals, $decimals, '.', '');
        $s = $this->summary();
        $out = "# Price changes (v1 -> v2)\n\n";
        $out .= "{$s['lines']} lines, {$s['changed']} changed ({$s['up']} up, {$s['down']} down), {$s['unexplained']} unexplained.\n\n";
        $out .= "| Tag | Lines | Meaning |\n|---|---|---|\n";
        foreach ($s['byTag'] as $tag => $n) {
            $out .= "| `$tag` | $n | " . self::TAGS[$tag] . " |\n";
        }
        $out .= "\n| Line | v1 | v2 | Δ | Tags |\n|---|---|---|---|---|\n";
        foreach ($this->rows as $r) {
            if (!$r['changed']) {
                continue;
            }
            $tags = $r['unexplained'] ? '**unexplained**' : implode(', ', $r['tags']);
            $v2 = $r['v2'] === null ? (string) $r['v2Error'] : $m($r['v2']);
            $out .= "| {$r['id']} | {$m($r['v1'])} | $v2 | {$m($r['delta'])} | $tags |\n";
        }
        return $out;
    }
}
