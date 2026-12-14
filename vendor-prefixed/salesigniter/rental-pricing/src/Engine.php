<?php

declare(strict_types=1);

namespace Sibooking\Vendor\SalesIgniter\RentalPricing;

use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Calculation;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Num;
use Sibooking\Vendor\SalesIgniter\RentalPricing\Core\Time\WallClock;

/**
 * The pricing engine (SPEC §API). Pure: no clock, no database, no globals, no state
 * between calls. price() never throws on merchant data; an unpriceable request answers
 * ok = false with an error code (R26).
 */
final class Engine
{
    public static function standard(): self
    {
        return new self();
    }

    /** True when the Pro modules (seasons, length rules, …) are installed (K15). */
    public static function hasPro(): bool
    {
        return class_exists(Pro\Seasons::class);
    }

    public function price(PriceRequest $r): PriceResult
    {
        try {
            return Calculation::run($r);
        } catch (Core\Overflow $e) {
            return PriceResult::failure(new PriceError(PriceError::AMOUNT_TOO_LARGE, [$e->getMessage()]), $r);
        } catch (\Throwable $e) {
            // A safety net only: the test suite proves no input reaches it.
            return PriceResult::failure(new PriceError('internal_error', [get_class($e) . ': ' . $e->getMessage()]), $r);
        }
    }

    /**
     * @param list<PriceRequest> $rs
     * @return list<PriceResult>
     */
    public function priceMany(array $rs): array
    {
        return array_map(fn (PriceRequest $r): PriceResult => $this->price($r), array_values($rs));
    }

    /**
     * An extension (SPEC R24, K13): the new total minus what was paid, never below 0.
     *
     *  - With a snapshot priced under this spec version, the new window is priced with the
     *    snapshot's config (the rates and rules the customer booked under), and the charge
     *    is that total minus the snapshot's total.
     *  - Otherwise (no snapshot, or one from another spec version, e.g. a classic-era
     *    order), both windows are priced with the current config and the charge is
     *    P(start → new end) − P(start → old end), so the spec change itself is never billed.
     *
     * $newWindow and $oldWindow must start at the line's original start.
     *
     * $notCharged (R59.8, package 1.19.0): "Y-m-d" days that stay free, the movedOver days of a fixed-length line
     * whose return moved off a closed day. They are added to the config it prices with (snapshot or current) as
     * R16 unbilled whole days before pricing, so the new inputs and snapshot record them. Empty (the default): the
     * config is not touched. Unreadable entries are skipped; a day counts once.
     *
     * @param list<string> $notCharged
     */
    public function extension(PriceRequest $newWindow, ?Snapshot $paid, ?PriceRequest $oldWindow, array $notCharged = []): PriceResult
    {
        $free = self::notChargedDays($notCharged);
        if ($paid !== null && $paid->usableUnder(Spec::VERSION)) {
            $cfg = $paid->config();
            $req = $cfg !== null ? $newWindow->withConfig($cfg) : $newWindow;
            $p = $this->price($free === [] ? $req : $req->withConfig(self::withUnbilledDates($req->config, $free)));
            if (!$p->ok) {
                return $p;
            }
            $less = new Line('already_paid', 'adjustment', 'extension.paid', ['paid' => $paid->total], -$paid->total);
            return $this->difference($p, $less, $paid->total);
        }
        if ($oldWindow !== null) {
            if ($free !== []) {
                $newWindow = $newWindow->withConfig(self::withUnbilledDates($newWindow->config, $free));
                $oldWindow = $oldWindow->withConfig(self::withUnbilledDates($oldWindow->config, $free));
            }
            $p = $this->price($newWindow);
            if (!$p->ok) {
                return $p;
            }
            $q = $this->price($oldWindow);
            if (!$q->ok) {
                return $q;
            }
            $less = new Line('previous_price', 'adjustment', 'extension.previous', ['previous' => $q->total], -$q->total);
            return $this->difference($p, $less, $q->total);
        }
        return PriceResult::failure(new PriceError(PriceError::INVALID_WINDOW, ['extension_needs_snapshot_or_old_window']), $newWindow);
    }

    /**
     * The readable days of $notCharged, sorted, each once.
     *
     * @param array<mixed> $notCharged
     * @return list<string>
     */
    private static function notChargedDays(array $notCharged): array
    {
        $days = [];
        foreach ($notCharged as $d) {
            $z = is_string($d) ? WallClock::parseDate($d) : null;
            if ($z !== null) {
                $days[$z] = WallClock::formatDate($z);
            }
        }
        ksort($days);
        return array_values($days);
    }

    /**
     * $c with the days added to unbilledDays.dates as whole-day rows (R16), after any rows it has.
     *
     * @param list<string> $days
     */
    private static function withUnbilledDates(PricingConfig $c, array $days): PricingConfig
    {
        $a = $c->toArray();
        $u = is_array($a['unbilledDays'] ?? null) ? $a['unbilledDays'] : [];
        $rows = is_array($u['dates'] ?? null) ? array_values($u['dates']) : [];
        foreach ($days as $d) {
            $row = ['from' => $d, 'to' => $d, 'repeat' => 'none']; // the normal form of a whole-day row (Recurrence::toArray)
            if (!in_array($row, $rows, true)) {
                $rows[] = $row;
            }
        }
        $u['dates'] = $rows;
        $a['unbilledDays'] = $u;
        return PricingConfig::fromArray($a);
    }

    private function difference(PriceResult $p, Line $less, int $before): PriceResult
    {
        $lines = $p->lines;
        $lines[] = $less;
        $warnings = $p->warnings;
        $charge = $p->total - $before;
        if ($charge < 0) {
            $lines[] = new Line('clamp', 'adjustment', 'adjustment.clamp', [], -$charge);
            $warnings[] = new Issue('clamped_at_zero', 'extension', null, 'The new total is below what was paid; the extension costs 0.');
            $charge = 0;
        }
        $q = max(1, $p->quantity);
        $unit = Num::divRound($charge, $q);
        $diff = $unit * $q - $charge;
        if ($diff !== 0) {
            $lines[] = new Line('rounding', 'rounding', 'rounding.line', ['unit' => $unit, 'quantity' => $q], $diff);
        }
        return new PriceResult(true, null, $unit * $q, $unit, $q, $p->currency, $p->decimals, $lines, $p->billable, $warnings, $p->spec, $p->package, $p->inputsHash, $p->inputs);
    }

    /**
     * One-day (or one-night) prices for a calendar (SPEC R28): day d is the day window
     * d → d (one day) or the night d → d + 1.
     *
     * @return list<array{date:string, result:PriceResult}>
     */
    public function dayPrices(PricingConfig $c, string $fromDate, int $days, string $type, Context $ctx, int $quantity = 1, ?Party $party = null): array
    {
        $z = WallClock::parseDate($fromDate);
        if ($z === null || $days < 1) {
            return [];
        }
        $days = min($days, $ctx->maxWindowDays);
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $d = WallClock::formatDate($z + $i);
            $w = $type === Window::NIGHT ? Window::nights($d, WallClock::formatDate($z + $i + 1)) : Window::days($d, $d);
            $out[] = ['date' => $d, 'result' => $this->price(new PriceRequest($c, $w, $quantity, $party, $ctx))];
        }
        return $out;
    }

    public function card(PricingConfig $c, Context $ctx): Card
    {
        return Card::build($c, $ctx);
    }
}
