<?php

namespace App\Services;

use App\Models\ExpenseVoucher;
use App\Models\Staff;
use App\Support\ExpenseParticularType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What a rider usually claims, and whether a voucher is above it.
 *
 * The usual amount is the median of what that rider claimed per day, for one
 * kind of expense, over the 90 days before the voucher's date. Above it, an
 * admin has to approve; see ExpenseVoucherController::approve().
 *
 * ## Per day, not per voucher
 *
 * Some riders fill up twice and raise two vouchers of 300 every day, and
 * others raise one of 600. Compared voucher by voucher, a rider could stay
 * under any limit by splitting a claim. So a voucher is measured by what the
 * day has come to once it is added: the claims raised earlier for the same
 * date, plus this one. The voucher that takes the day over is the one flagged,
 * and the ones before it are left alone.
 *
 * ## What counts towards the usual amount
 *
 * Pending claims count, because approval can run weeks behind and a rider
 * would otherwise have no usual amount at all. Rejected claims, claims that
 * failed their check and deleted ones do not: the office said no to those.
 *
 * ## Too little to go on
 *
 * Under five earlier days of a kind there is no usual amount, and the voucher
 * goes through the ordinary check and approval. A median of one or two claims
 * would flag a new rider for nothing more than a longer route.
 *
 * Read when it is needed and never stored, so rejecting or correcting an
 * earlier claim is reflected at once.
 */
class RiderUsualExpense
{
    public const WINDOW_DAYS = 90;

    public const MIN_DAYS = 5;

    /** Half a paisa: a sum of rounded floats is not above itself. */
    private const TOLERANCE = 0.005;

    /**
     * Each voucher measured against its rider's usual amounts.
     *
     * Null where there is nothing to measure: no staff member, not a rider,
     * or already rejected.
     *
     * @param  iterable<ExpenseVoucher>  $vouchers  all of one company
     * @return array<string, array{above_usual: bool, lines: list<array<string, mixed>>}|null> by voucher id
     */
    public function check(string $companyId, iterable $vouchers): array
    {
        $vouchers = collect($vouchers);
        $result = $vouchers->mapWithKeys(fn ($v) => [(string) $v->id => null])->all();

        $riders = $this->riders($companyId, $vouchers->pluck('staff_id')->filter()->unique()->values()->all());
        $wanted = $vouchers->filter(fn ($v) => $v->date
            && $v->status !== 'rejected'
            && $riders->has((string) $v->staff_id));

        if ($wanted->isEmpty()) {
            return $result;
        }

        $from = CarbonImmutable::parse($wanted->min(fn ($v) => $v->date->toDateString()))
            ->subDays(self::WINDOW_DAYS)->toDateString();
        $to = $wanted->max(fn ($v) => $v->date->toDateString());
        $claims = $this->claims($companyId, $riders->keys()->all(), $from, $to);

        foreach ($wanted as $voucher) {
            $result[(string) $voucher->id] = $this->measure(
                $this->claimOf($voucher),
                $claims->get((string) $voucher->staff_id, collect()),
            );
        }

        return $result;
    }

    /** @return array{above_usual: bool, lines: list<array<string, mixed>>}|null */
    public function checkOne(ExpenseVoucher $voucher): ?array
    {
        return $this->check((string) $voucher->company_id, [$voucher])[(string) $voucher->id];
    }

    /**
     * A voucher's day beside the rider's earlier days, for the same expense.
     *
     * Only the kinds that are above usual, or every kind on the voucher when
     * none is: one over its amount per parcel can still be a usual one.
     *
     * @return array{label: string, claimed: float, usual: ?float, earlier: array<string, float>}|null  earlier by date, oldest first
     */
    public function daysBeside(ExpenseVoucher $voucher): ?array
    {
        $check = $this->checkOne($voucher);
        if ($check === null || $check['lines'] === []) {
            return null;
        }

        $lines = collect($check['lines']);
        $lines = $lines->contains('above', true) ? $lines->where('above', true) : $lines;
        $types = array_flip($lines->pluck('type')->all());

        $date = CarbonImmutable::parse($voucher->date->toDateString());
        $earlier = $this->claims(
            (string) $voucher->company_id,
            [(string) $voucher->staff_id],
            $date->subDays(self::WINDOW_DAYS)->toDateString(),
            $date->subDay()->toDateString(),
        )->get((string) $voucher->staff_id, collect())
            ->filter(fn ($claim) => array_intersect_key($claim['types'], $types) !== [])
            ->groupBy('date')
            ->map(fn ($day) => round($day->sum(fn ($claim) => array_sum(array_intersect_key($claim['types'], $types))), 2))
            ->sortKeys()
            ->all();

        return [
            'label' => $lines->pluck('label')->implode(' and '),
            'claimed' => round($lines->sum('day_total'), 2),
            'usual' => $lines->whereNull('usual')->isNotEmpty() ? null : round($lines->sum('usual'), 2),
            'earlier' => $earlier,
        ];
    }

    /** "Petrol Rs 700 against the usual Rs 350", for a message or the log. */
    public static function describe(?array $check): ?string
    {
        if (! ($check['above_usual'] ?? false)) {
            return null;
        }

        return collect($check['lines'])
            ->where('above', true)
            ->map(fn ($line) => sprintf(
                '%s Rs %s against the usual Rs %s',
                $line['label'],
                self::money($line['day_total']),
                self::money($line['usual']),
            ))
            ->implode(', ');
    }

    /**
     * Every rider's claims in a period, by kind of expense.
     *
     * @return list<array<string, mixed>> largest amount above usual first
     */
    public function analysis(string $companyId, string $from, string $to): array
    {
        $riders = $this->riders($companyId);
        $history = CarbonImmutable::parse($from)->subDays(self::WINDOW_DAYS)->toDateString();
        $rows = [];

        foreach ($this->claims($companyId, $riders->keys()->all(), $history, $to) as $staffId => $claims) {
            $inPeriod = $claims->filter(fn ($claim) => $claim['date'] >= $from);
            $above = [];
            foreach ($inPeriod as $claim) {
                foreach ($this->measure($claim, $claims)['lines'] as $line) {
                    if ($line['above']) {
                        $above[$line['type']][] = $line['day_total'] - $line['usual'];
                    }
                }
            }

            $types = $inPeriod->flatMap(fn ($claim) => array_keys($claim['types']))->unique();
            foreach ($types as $type) {
                $of = $inPeriod->filter(fn ($claim) => isset($claim['types'][$type]));
                $days = $this->dayTotals($of, $type);
                $sum = fn (Collection $set) => round($set->sum(fn ($claim) => $claim['types'][$type]), 2);

                $rows[] = [
                    'staff_id' => (string) $staffId,
                    'staff_name' => $riders[$staffId],
                    'type' => $type,
                    'label' => ExpenseParticularType::label($type),
                    'vouchers' => $of->count(),
                    'days' => count($days),
                    'total' => $sum($of),
                    'approved_total' => $sum($of->where('status', 'approved')),
                    'pending_total' => $sum($of->where('status', 'pending')),
                    'usual' => self::percentile($days, 0.5),
                    'usual_low' => self::percentile($days, 0.25),
                    'usual_high' => self::percentile($days, 0.75),
                    'highest' => max($days),
                    'enough_history' => count($days) >= self::MIN_DAYS,
                    'above_count' => count($above[$type] ?? []),
                    'above_amount' => round(array_sum($above[$type] ?? []), 2),
                ];
            }
        }

        usort($rows, fn ($a, $b) => [$b['above_amount'], $b['total'], $a['staff_name']]
            <=> [$a['above_amount'], $a['total'], $b['staff_name']]);

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $claim
     * @param  Collection<int, array<string, mixed>>  $others  the same rider's claims, this one included or not
     * @return array{above_usual: bool, lines: list<array<string, mixed>>}
     */
    private function measure(array $claim, Collection $others): array
    {
        $from = CarbonImmutable::parse($claim['date'])->subDays(self::WINDOW_DAYS)->toDateString();
        $before = $others->filter(fn ($c) => $c['date'] >= $from && $c['date'] < $claim['date']);
        $sameDay = $others->filter(fn ($c) => $c['date'] === $claim['date'] && $c['order'] < $claim['order']);

        $lines = [];
        foreach ($claim['types'] as $type => $amount) {
            $days = $this->dayTotals($before, $type);
            $usual = count($days) >= self::MIN_DAYS ? self::percentile($days, 0.5) : null;
            $dayTotal = round($amount + $sameDay->sum(fn ($c) => $c['types'][$type] ?? 0), 2);

            $lines[] = [
                'type' => $type,
                'label' => ExpenseParticularType::label($type),
                'claimed' => $amount,
                'day_total' => $dayTotal,
                'usual' => $usual,
                'days' => count($days),
                'above' => $usual !== null && $dayTotal > $usual + self::TOLERANCE,
            ];
        }

        return [
            'above_usual' => collect($lines)->contains('above', true),
            'lines' => $lines,
        ];
    }

    /** @return list<float> what each day came to, for one kind of expense */
    private function dayTotals(Collection $claims, string $type): array
    {
        return $claims
            ->filter(fn ($claim) => isset($claim['types'][$type]))
            ->groupBy('date')
            ->map(fn ($day) => (float) $day->sum(fn ($claim) => $claim['types'][$type]))
            ->values()
            ->all();
    }

    /** @return Collection<string, string> rider names by staff id */
    private function riders(string $companyId, ?array $ids = null): Collection
    {
        return Staff::where('company_id', $companyId)
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->get(['id', 'name', 'position'])
            ->filter(fn ($s) => mb_strtolower(trim((string) $s->position)) === 'rider')
            ->mapWithKeys(fn ($s) => [(string) $s->id => $s->name]);
    }

    /** @return Collection<string, Collection<int, array<string, mixed>>> the claims that count, by staff id */
    private function claims(string $companyId, array $staffIds, string $from, string $to): Collection
    {
        return ExpenseVoucher::where('company_id', $companyId)
            ->whereIn('staff_id', $staffIds)
            ->where('status', '!=', 'rejected')
            ->where('verification_status', '!=', ExpenseVoucher::VERIFICATION_FAILED)
            ->whereDateFrom('date', $from)
            ->whereDateUpTo('date', $to)
            ->get(['id', 'staff_id', 'date', 'particulars', 'status', 'created_at'])
            ->map(fn ($voucher) => $this->claimOf($voucher))
            ->groupBy('staff_id');
    }

    /** @return array<string, mixed> */
    private function claimOf(ExpenseVoucher $voucher): array
    {
        $types = [];
        foreach ($voucher->particulars ?? [] as $line) {
            $type = ExpenseParticularType::of($line['label'] ?? null);
            $types[$type] = round(($types[$type] ?? 0) + (float) ($line['amount'] ?? 0), 2);
        }

        return [
            'staff_id' => (string) $voucher->staff_id,
            'date' => $voucher->date->toDateString(),
            'status' => $voucher->status,
            // The order they were raised in. The id settles two in one second.
            'order' => [$voucher->created_at?->getTimestamp() ?? 0, (string) $voucher->id],
            'types' => $types,
        ];
    }

    /** @param  non-empty-list<float>  $values */
    public static function median(array $values): float
    {
        return self::percentile($values, 0.5);
    }

    /** @param  non-empty-list<float>  $values */
    private static function percentile(array $values, float $share): float
    {
        sort($values);
        $at = (count($values) - 1) * $share;
        $low = (int) floor($at);
        $high = (int) ceil($at);

        return round($values[$low] + ($values[$high] - $values[$low]) * ($at - $low), 2);
    }

    private static function money(float $amount): string
    {
        return number_format($amount, fmod($amount, 1.0) === 0.0 ? 0 : 2);
    }
}
