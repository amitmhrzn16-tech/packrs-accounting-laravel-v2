<?php

namespace App\Services\Ncm;

use App\Models\Category;
use App\Models\Company;
use App\Models\DailyCashPayment;
use App\Models\NcmCodTransfer;
use App\Models\NcmConfig;
use App\Models\Staff;
use App\Models\Transaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Puts NCM's COD transfers into the books, once each.
 *
 * ─── WHAT ONE TRANSFER BECOMES ──────────────────────────────────────────────
 * The same two entries the office has always typed by hand, plus a third for
 * the rare transfer that carries a credit:
 *
 *   NCM COD collection   daily cash, "COD collection"   the COD NCM collected
 *   NCM COD charges      expense, "NCM Delivery Charge" what NCM kept
 *   NCM rebate           income, "NCM rebate"           what NCM gave back
 *
 * and collection − charges + rebate is, to the paisa, what NCM sent to the
 * bank. The COD is not income: it belongs to the vendors until a cashout pays
 * it to them, which is why it goes in as a collection and not as earnings.
 *
 * ─── WHAT IT WILL NOT DO ────────────────────────────────────────────────────
 *  - approve anything: every entry starts pending;
 *  - enter a transfer twice: the entry ids stay on the transfer for good, so a
 *    deleted entry is reported rather than written again;
 *  - touch an entry somebody typed. A hand-typed entry that fits a transfer is
 *    counted as that transfer's, and one that nearly fits stops the automatic
 *    entry and asks a person.
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Hand-typed matches are worked out fresh on every read and never stored, so
 * correcting or deleting one shows straight away.
 */
class NcmTransferBooks
{
    /** `transactions.source` for the charges and the rebate. */
    public const SOURCE = 'ncm_cod_transfer';

    public const COLLECTION_CATEGORY = 'COD collection';

    public const CHARGE_CATEGORY = 'NCM Delivery Charge';

    public const CREDIT_CATEGORY = 'NCM rebate';

    /** The statement has not been read, so there is nothing to enter yet. */
    public const WAITING = 'waiting';

    /** Nothing in the books and nothing that looks like it: safe to enter. */
    public const READY = 'ready';

    /** Every part of it is in the books. */
    public const IN_BOOKS = 'in_books';

    /** A person has to look. The note says at what. */
    public const CHECK = 'check';

    /** Typed amounts are whole rupees and now and then a few rupees out. */
    private const TOLERANCE = 2000; // paisa

    /** How many days a typed date may be from NCM's transfer date. */
    private const DAYS = 3;

    /**
     * How far a mistyped date may be. A charge of 20 April was typed as 20 May.
     * Too far to be taken for the transfer's own, near enough to ask first.
     */
    private const FAR_DAYS = 45;

    private const LABELS = [
        'collection' => 'COD collection',
        'charge' => 'NCM charges',
        'credit' => 'rebate',
    ];

    /**
     * Where every transfer in a range stands against the books.
     *
     * @return array<string, array<string, mixed>> keyed by transfer id
     */
    public function state(string $companyId, ?string $from = null, ?string $to = null): array
    {
        return $this->work($companyId, $from, $to)['transfers'];
    }

    /**
     * Enter what is ready. With `$force`, also the ones a person has looked at
     * and wants entered anyway.
     *
     * @param  array<int, string>|null  $only  transfer ids, or null for the range
     * @return array{transfers:int, entries:int, in_books:int, check:int, waiting:int}
     */
    public function enter(
        NcmConfig $config,
        ?string $from,
        ?string $to,
        string $userId,
        ?array $only = null,
        bool $force = false,
    ): array {
        $companyId = $config->company_id;
        $done = ['transfers' => 0, 'entries' => 0, 'in_books' => 0, 'check' => 0, 'waiting' => 0];
        $setup = null;

        foreach ($this->state($companyId, $from, $to) as $id => $state) {
            if ($only !== null && ! in_array($id, $only, true)) {
                continue;
            }

            $go = $state['status'] === self::READY || ($force && $state['can_force']);

            if (! $go) {
                $done[$state['status']]++;

                continue;
            }

            $setup ??= $this->setup($companyId);
            if ($setup['missing'] !== null) {
                throw new \RuntimeException($setup['missing']);
            }

            $written = DB::transaction(fn () => $this->write($id, $state, $setup, $userId));

            $done['transfers'] += $written > 0 ? 1 : 0;
            $done['entries'] += $written;
        }

        return $done;
    }

    /**
     * Somebody typed a transfer that had already been entered automatically:
     * drop the automatic entry and let theirs stand. Only while the automatic
     * one is still pending; an approved entry is a decision already made.
     *
     * @return int how many automatic entries were removed
     */
    public function keepTyped(NcmCodTransfer $transfer, string $reason): int
    {
        $date = $transfer->transfer_date->toDateString();
        $state = $this->state($transfer->company_id, $date, $date)[$transfer->id] ?? null;
        $removed = 0;

        foreach ($state['parts'] ?? [] as $part) {
            if (($part['twice'] ?? null) === null || $part['entry_status'] !== 'pending') {
                continue;
            }

            $entry = $part['name'] === 'collection'
                ? DailyCashPayment::find($part['entry_id'])
                : Transaction::find($part['entry_id']);

            if ($entry) {
                $entry->deletionReason = $reason;
                $entry->delete();
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * NCM's figures beside the books, month by month, for the same range.
     *
     * `typed_only` is money in the books under NCM that no transfer accounts
     * for: a charge typed twice, or one with the wrong amount. `not_compared`
     * counts the typed entries nothing can be said about yet, because NCM's
     * side of those days has not been read.
     *
     * @return array{months: array<int, array<string, mixed>>, total: array<string, mixed>, setup: array<string, mixed>}
     */
    public function compare(string $companyId, string $from, string $to): array
    {
        $work = $this->work($companyId, $from, $to);

        $blank = [
            'transfers' => 0, 'orders' => 0,
            'ncm' => ['cod' => 0, 'charge' => 0, 'credit' => 0, 'net' => 0, 'paid' => 0],
            'books' => ['collection' => 0, 'charge' => 0, 'credit' => 0, 'net' => 0],
            'counts' => [self::WAITING => 0, self::READY => 0, self::IN_BOOKS => 0, self::CHECK => 0],
            'typed_only' => [],
            'not_compared' => 0,
        ];
        $months = [];

        foreach ($work['transfers'] as $state) {
            $m = substr($state['date'], 0, 7);
            $months[$m] ??= $blank;
            $months[$m]['transfers']++;
            $months[$m]['orders'] += $state['orders'];
            $months[$m]['counts'][$state['status']]++;
            $months[$m]['ncm']['paid'] += $state['paisa']['paid'];
            foreach (['cod', 'charge', 'credit', 'net'] as $k) {
                $months[$m]['ncm'][$k] += $state['paisa'][$k];
            }
        }

        // Everything filed under NCM in the range, matched or not. Adding up
        // only the matched ones would hide exactly the entries worth finding.
        foreach ($work['entries'] as $e) {
            if ($e['date'] < $from || $e['date'] > $to) {
                continue;
            }
            $m = substr($e['date'], 0, 7);
            $months[$m] ??= $blank;
            $months[$m]['books'][$e['part']] += $e['paisa'];

            if (! $e['auto'] && ! $e['used']) {
                if (! $e['read']) {
                    $months[$m]['not_compared']++;

                    continue;
                }

                $months[$m]['typed_only'][] = [
                    'date' => $e['date'],
                    'kind' => self::LABELS[$e['part']],
                    'amount' => $e['paisa'] / 100,
                    'status' => $e['status'],
                ];
            }
        }

        ksort($months);

        $total = $blank;
        foreach ($months as $m) {
            $total['transfers'] += $m['transfers'];
            $total['orders'] += $m['orders'];
            foreach (['ncm', 'books', 'counts'] as $group) {
                foreach ($m[$group] as $k => $v) {
                    $total[$group][$k] += $v;
                }
            }
            $total['not_compared'] += $m['not_compared'];
            $total['typed_only'] = array_merge($total['typed_only'], $m['typed_only']);
        }

        $setup = $this->setup($companyId);

        return [
            'months' => array_map(
                fn ($key) => ['month' => $key] + $this->rupees($months[$key]),
                array_keys($months),
            ),
            'total' => $this->rupees($total),
            'setup' => [
                'person' => $setup['staff']?->name,
                'payment_method' => $setup['method'],
                'charge_category' => $setup['charge_category_name'],
                'missing' => $setup['missing'],
            ],
        ];
    }

    /**
     * Whether a typed entry without a transfer means anything yet.
     *
     * Before NCM's side of a day is read, every entry typed for it is without a
     * transfer. Listing them all as unexplained buried the few that are.
     *
     * @param  array<string, array<string, mixed>>  $transfers
     */
    private function canBeJudged(array $entry, array $transfers): bool
    {
        $read = false;

        foreach ($transfers as $t) {
            if (abs($t['day'] - $entry['day']) > self::DAYS) {
                continue;
            }
            if (! $t['held']) {
                return false;
            }
            $read = true;
        }

        return $read;
    }

    private function rupees(array $m): array
    {
        $m['books']['net'] = $m['books']['collection'] - $m['books']['charge'] + $m['books']['credit'];
        $m['difference'] = [
            'collection' => $m['books']['collection'] - $m['ncm']['cod'],
            'charge' => $m['books']['charge'] - $m['ncm']['charge'],
            'credit' => $m['books']['credit'] - $m['ncm']['credit'],
            'net' => $m['books']['net'] - $m['ncm']['net'],
        ];
        foreach (['ncm', 'books', 'difference'] as $group) {
            $m[$group] = array_map(fn ($v) => round($v / 100, 2), $m[$group]);
        }

        return $m;
    }

    /**
     * Who NCM is in this company's books, and where its money lands.
     *
     * Read off what the office already does rather than asked for: the staff
     * record NCM is kept under, and the account its last typed collection went
     * into.
     *
     * @return array{staff: ?Staff, method: ?string, charge_category_name: string, missing: ?string}
     */
    public function setup(string $companyId): array
    {
        $staff = $this->ncmStaff($companyId);
        $method = null;

        if ($staff) {
            $method = DailyCashPayment::where('company_id', $companyId)
                ->where('staff_id', $staff->id)
                ->whereIn('category', DailyCashPayment::COD_IN_CATEGORIES)
                ->where('status', '!=', 'rejected')
                ->whereNotNull('payment_method')
                ->where('payment_method', '!=', 'mixed')
                ->orderByDesc('date')
                ->orderByDesc('created_at')
                ->value('payment_method');
        }

        return [
            'staff' => $staff,
            'method' => $method,
            'charge_category_name' => $this->chargeCategory($companyId)?->name ?? self::CHARGE_CATEGORY,
            'missing' => match (true) {
                ! $staff => 'Nobody called "Nepal Can Move" is in the staff list, so there is no one to put NCM\'s money under. Add NCM as a staff member first.',
                ! $method => 'No NCM collection has been typed yet, so the app does not know which account NCM pays into. Type one by hand first.',
                default => null,
            },
        ];
    }

    // ── Working out where things stand ──────────────────────────────────────

    /**
     * @return array{transfers: array<string, array<string, mixed>>, entries: array<string, array<string, mixed>>}
     */
    private function work(string $companyId, ?string $from, ?string $to): array
    {
        // Matching looks past both ends of the range. An entry typed two days
        // late belongs to a transfer outside it, and judged on the range alone
        // it would look like a spare.
        $wideFrom = $from ? Carbon::parse($from)->subDays(self::FAR_DAYS)->toDateString() : null;
        $wideTo = $to ? Carbon::parse($to)->addDays(self::FAR_DAYS)->toDateString() : null;

        // Transfers a little further still, so an entry at the very edge finds
        // the transfer it belongs to and is not left looking like a spare.
        $pad = self::DAYS * 3;
        $firstTransfer = $wideFrom ? Carbon::parse($wideFrom)->subDays($pad)->toDateString() : null;
        $lastTransfer = $wideTo ? Carbon::parse($wideTo)->addDays($pad)->toDateString() : null;

        $transfers = NcmCodTransfer::where('company_id', $companyId)
            ->when($firstTransfer, fn ($q, $d) => $q->whereDateFrom('transfer_date', $d))
            ->when($lastTransfer, fn ($q, $d) => $q->whereDateUpTo('transfer_date', $d))
            ->orderBy('transfer_date')
            ->orderBy('cod_id')
            ->get();

        $entries = $this->entries($companyId, $transfers, $wideFrom, $wideTo);

        $states = [];
        foreach ($transfers as $t) {
            $states[$t->id] = $this->blankState($t);
        }

        $this->claimAutomatic($states, $entries);
        $this->claimTyped($states, $entries);
        $this->claimTwice($states, $entries);

        foreach ($entries as &$entry) {
            $entry['read'] = $entry['used'] || $this->canBeJudged($entry, $states);
        }
        unset($entry);

        foreach ($states as $id => &$state) {
            $this->conclude($state, $entries);
        }
        unset($state);

        $states = array_filter(
            $states,
            fn ($s) => (! $from || $s['date'] >= $from) && (! $to || $s['date'] <= $to),
        );

        return ['transfers' => $states, 'entries' => $entries];
    }

    private function blankState(NcmCodTransfer $t): array
    {
        $p = fn ($v) => (int) round(((float) $v) * 100);
        $held = $t->statement_net !== null;

        $paisa = [
            'cod' => $p($t->statement_cod),
            'charge' => $p($t->statement_charge),
            'credit' => $p($t->statement_credit),
            'net' => $p($t->statement_net),
            'paid' => $p($t->amount),
        ];

        $parts = [];
        foreach (['collection' => 'cod', 'charge' => 'charge', 'credit' => 'credit'] as $name => $figure) {
            if ($held && $paisa[$figure] > 0) {
                $parts[$name] = [
                    'name' => $name,
                    'amount' => $paisa[$figure] / 100,
                    'paisa' => $paisa[$figure],
                    'made_id' => $t->{$name.'_entry_id'},
                    'entry_id' => null,
                    'entry_status' => null,
                    'by' => null,
                    'entry_amount' => null,
                    'twice' => null,
                ];
            }
        }

        return [
            'id' => $t->id,
            'cod_id' => $t->cod_id,
            'date' => $t->transfer_date->toDateString(),
            'day' => $this->day($t->transfer_date->toDateString()),
            'orders' => (int) $t->orders_count,
            'held' => $held,
            // The three figures against what NCM says it paid, and the number
            // of lines against the number it says there are.
            'adds_up' => $held
                && $paisa['cod'] - $paisa['charge'] + $paisa['credit'] === $paisa['net']
                && $paisa['net'] === $paisa['paid']
                && (int) $t->statement_orders === (int) $t->orders_count,
            'paisa' => $paisa,
            'parts' => $parts,
            'status' => self::WAITING,
            'note' => null,
            'can_force' => false,
            'can_keep_typed' => false,
        ];
    }

    /**
     * Everything in the books under NCM for the window, typed or automatic.
     *
     * @return array<string, array<string, mixed>>
     */
    private function entries(string $companyId, Collection $transfers, ?string $from, ?string $to): array
    {
        $staff = $this->ncmStaff($companyId);
        $charge = $this->chargeCategory($companyId);
        $credit = $this->category($companyId, 'income', [self::CREDIT_CATEGORY]);

        $madeCash = $transfers->pluck('collection_entry_id')->filter()->flip();
        $madeTxn = $transfers->pluck('charge_entry_id')
            ->merge($transfers->pluck('credit_entry_id'))->filter()->flip();

        $out = [];

        $cash = DailyCashPayment::where('company_id', $companyId)
            ->where('status', '!=', 'rejected')
            ->whereIn('category', DailyCashPayment::COD_IN_CATEGORIES)
            ->where(fn ($q) => $q
                ->where('staff_id', $staff?->id ?? '')
                ->orWhereIn('id', $madeCash->keys()))
            ->when($from, fn ($q, $d) => $q->whereDateFrom('date', $d))
            ->when($to, fn ($q, $d) => $q->whereDateUpTo('date', $d))
            ->get(['id', 'date', 'amount', 'status', 'reference_no']);

        foreach ($cash as $row) {
            $out['c:'.$row->id] = $this->entry($row, 'collection', isset($madeCash[$row->id]));
        }

        $txns = Transaction::where('company_id', $companyId)
            ->where('status', '!=', 'rejected')
            ->whereIn('type', ['expense', 'income'])
            ->where(function ($q) use ($staff, $charge, $credit, $madeTxn) {
                $q->whereIn('id', $madeTxn->keys());
                if ($charge) {
                    $q->orWhere('category_id', $charge->id);
                }
                if ($credit) {
                    $q->orWhere('category_id', $credit->id);
                }
                if ($staff) {
                    $q->orWhere('staff_id', $staff->id);
                }
            })
            ->when($from, fn ($q, $d) => $q->whereDateFrom('date', $d))
            ->when($to, fn ($q, $d) => $q->whereDateUpTo('date', $d))
            ->get(['id', 'date', 'amount', 'status', 'reference_no', 'type']);

        foreach ($txns as $row) {
            $out['t:'.$row->id] = $this->entry(
                $row,
                $row->type === 'expense' ? 'charge' : 'credit',
                isset($madeTxn[$row->id]),
            );
        }

        return $out;
    }

    private function entry(DailyCashPayment|Transaction $row, string $part, bool $auto): array
    {
        return [
            'id' => $row->id,
            'part' => $part,
            'date' => $row->date->toDateString(),
            'day' => $this->day($row->date->toDateString()),
            'paisa' => (int) round(((float) $row->amount) * 100),
            'status' => $row->status ?: 'pending',
            'reference' => strtoupper(trim((string) $row->reference_no)),
            'auto' => $auto,
            'used' => false,
            'read' => false,
        ];
    }

    /** The entries this class wrote, found again by the id kept on the transfer. */
    private function claimAutomatic(array &$states, array &$entries): void
    {
        foreach ($states as &$state) {
            foreach ($state['parts'] as $name => &$part) {
                $key = ($name === 'collection' ? 'c:' : 't:').$part['made_id'];

                if ($part['made_id'] && isset($entries[$key])) {
                    $this->claim($part, $entries[$key], 'automatic');
                }
            }
            unset($part);
        }
    }

    /**
     * Hand-typed entries, paired off nearest first.
     *
     * One entry answers for one transfer. NCM often pays five on a day with
     * charges a few hundred rupees apart, so pairing each transfer with
     * "something close" would let one entry cover two of them.
     */
    private function claimTyped(array &$states, array &$entries): void
    {
        foreach ($this->pairs($states, $entries, fn ($part) => $part['by'] === null) as [$id, $name, $key]) {
            if ($states[$id]['parts'][$name]['by'] !== null || $entries[$key]['used']) {
                continue;
            }
            $this->claim($states[$id]['parts'][$name], $entries[$key], 'typed');
        }

        // What is left may still be a transfer typed in one of the other ways
        // the office has typed one. Each covers every part it stands for.
        foreach ($states as &$state) {
            $this->claimTypedTogether($state, $entries);
        }
    }

    /**
     * The transfers that carry a rebate were typed three different ways:
     *
     *  - COD and rebate as one collection, the charges on their own;
     *  - only what reached the bank, as one collection and nothing else;
     *  - COD as it should be, and the rebate as a second collection.
     *
     * All of them are this transfer, so nothing may be entered beside them. A
     * person is told, because the rebate is then counted as vendors' COD.
     */
    private function claimTypedTogether(array &$state, array &$entries): void
    {
        $parts = &$state['parts'];
        // By reference: what one step claims, the next must see as taken.
        $open = function (string $name) use (&$parts) {
            return isset($parts[$name]) && $parts[$name]['by'] === null;
        };

        if ($open('collection')) {
            $cod = $parts['collection']['paisa'];

            if ($open('credit')
                && ($key = $this->spareCollection($entries, $cod + $parts['credit']['paisa'], $state['day']))) {
                $this->claim($parts['collection'], $entries[$key], 'typed');
                $this->claim($parts['credit'], $entries[$key], 'typed');
                $state['typed_as'] = 'with_rebate';
            } elseif ($open('charge')
                && ($key = $this->spareCollection($entries, $state['paisa']['net'], $state['day']))) {
                foreach (array_keys($parts) as $name) {
                    if ($open($name)) {
                        $this->claim($parts[$name], $entries[$key], 'typed');
                    }
                }
                $state['typed_as'] = 'net';
            }
        }

        if ($open('credit')
            && ($key = $this->spareCollection($entries, $parts['credit']['paisa'], $state['day']))) {
            $this->claim($parts['credit'], $entries[$key], 'typed');
            $state['typed_as'] = 'rebate_as_cod';
        }
    }

    /** A typed collection nobody has claimed, of this amount, around this day. */
    private function spareCollection(array $entries, int $paisa, int $day): ?string
    {
        foreach ($entries as $key => $e) {
            if ($e['part'] === 'collection' && ! $e['used'] && ! $e['auto']
                && abs($e['paisa'] - $paisa) <= self::TOLERANCE
                && abs($e['day'] - $day) <= self::DAYS) {
                return $key;
            }
        }

        return null;
    }

    /** A typed entry that fits a transfer already entered automatically. */
    private function claimTwice(array &$states, array &$entries): void
    {
        $automatic = fn ($part) => $part['by'] === 'automatic' && $part['twice'] === null;

        foreach ($this->pairs($states, $entries, $automatic) as [$id, $name, $key]) {
            if ($states[$id]['parts'][$name]['twice'] !== null || $entries[$key]['used']) {
                continue;
            }
            $entries[$key]['used'] = true;
            $states[$id]['parts'][$name]['twice'] = [
                'date' => $entries[$key]['date'],
                'amount' => $entries[$key]['paisa'] / 100,
                'status' => $entries[$key]['status'],
            ];
        }
    }

    /**
     * Every part and unused typed entry that could be the same money, best fit
     * first: the COD number written on the entry, then the nearest date, then
     * the nearest amount.
     *
     * @return array<int, array{0: string, 1: string, 2: string}>
     */
    private function pairs(array $states, array $entries, callable $wanted): array
    {
        $pairs = [];

        foreach ($states as $id => $state) {
            foreach ($state['parts'] as $name => $part) {
                if (! $wanted($part)) {
                    continue;
                }
                foreach ($entries as $key => $e) {
                    if ($e['part'] !== $name || $e['used'] || $e['auto']) {
                        continue;
                    }

                    $days = abs($e['day'] - $state['day']);
                    $off = abs($e['paisa'] - $part['paisa']);
                    $named = $e['reference'] !== '' && $e['reference'] === strtoupper($state['cod_id']);

                    if ($off <= self::TOLERANCE && ($named || $days <= self::DAYS)) {
                        $pairs[] = [$named ? 0 : 1, $days, $off, $state['cod_id'], [$id, $name, $key]];
                    }
                }
            }
        }

        usort($pairs, fn ($a, $b) => [$a[0], $a[1], $a[2], $a[3]] <=> [$b[0], $b[1], $b[2], $b[3]]);

        return array_column($pairs, 4);
    }

    private function claim(array &$part, array &$entry, string $by): void
    {
        $entry['used'] = true;
        $part['by'] = $by;
        $part['entry_id'] = $entry['id'];
        $part['entry_status'] = $entry['status'];
        $part['entry_amount'] = $entry['paisa'] / 100;
    }

    /** Turn what was found into one status and, where a person is needed, why. */
    private function conclude(array &$state, array $entries): void
    {
        if (! $state['held']) {
            $state['note'] = 'The statement has not been read from NCM yet.';

            return;
        }

        if (! $state['adds_up']) {
            $state['status'] = self::CHECK;
            $state['note'] = 'NCM\'s statement does not add up to what it paid, so nothing is entered from it.';

            return;
        }

        $missing = array_filter($state['parts'], fn ($p) => $p['by'] === null);
        $twice = array_filter($state['parts'], fn ($p) => $p['twice'] !== null);
        $credit = number_format($state['parts']['credit']['amount'] ?? 0, 2);
        $typedAs = match ($state['typed_as'] ?? null) {
            'with_rebate' => "NCM's rebate of Rs {$credit} was typed as part of the COD collection. It is not vendors' money, so it should be its own entry.",
            'rebate_as_cod' => "NCM's rebate of Rs {$credit} was typed as a COD collection of its own. It is not vendors' money, so it should be income.",
            'net' => sprintf(
                'Typed as what reached the bank (Rs %s), so the COD of Rs %s and the charges of Rs %s are not in the books on their own.',
                number_format($state['paisa']['net'] / 100, 2),
                number_format($state['paisa']['cod'] / 100, 2),
                number_format($state['paisa']['charge'] / 100, 2),
            ),
            default => null,
        };

        if ($twice !== []) {
            $p = reset($twice);
            $state['status'] = self::CHECK;
            $state['note'] = sprintf(
                'In the books twice: the %s was entered automatically and also typed by hand (Rs %s on %s).',
                self::LABELS[$p['name']], number_format($p['twice']['amount'], 2), $p['twice']['date'],
            );
            $state['can_keep_typed'] = array_filter($twice, fn ($p) => $p['entry_status'] === 'pending') !== [];

            return;
        }

        if ($missing === []) {
            $state['status'] = self::IN_BOOKS;

            if ($typedAs !== null) {
                $state['status'] = self::CHECK;
                $state['note'] = $typedAs;
            }

            return;
        }

        // Written before, and now rejected or deleted by somebody.
        $gone = array_filter($missing, fn ($p) => $p['made_id'] !== null);
        if ($gone !== []) {
            $state['status'] = self::CHECK;
            $state['can_force'] = true;
            $state['note'] = 'The automatic '.self::LABELS[reset($gone)['name']]
                .' entry was rejected or deleted, so it is not entered again unless you say so.';

            return;
        }

        foreach ($missing as $name => $part) {
            foreach ($entries as $e) {
                if ($e['part'] !== $name || $e['used'] || $e['auto']) {
                    continue;
                }

                $days = abs($e['day'] - $state['day']);
                $same = abs($e['paisa'] - $part['paisa']) <= self::TOLERANCE;

                if ($days > ($same ? self::FAR_DAYS : self::DAYS)) {
                    continue;
                }

                $state['status'] = self::CHECK;
                $state['can_force'] = true;
                $state['note'] = trim(sprintf(
                    $same
                        ? '%s: NCM says Rs %s. Rs %s was typed on %s, for no transfer of that day, and may be this one with the wrong date. %s'
                        : '%s: NCM says Rs %s. Rs %s typed on %s fits no transfer and may be this one. %s',
                    ucfirst(self::LABELS[$name]), number_format($part['amount'], 2),
                    number_format($e['paisa'] / 100, 2), $e['date'], $typedAs,
                ));

                // The hourly sync reads old statements a few at a time, and an
                // entry whose own transfer is still to be read looks spare.
                if (! $e['read']) {
                    $state['can_force'] = false;
                    $state['note'] .= ' NCM has not been read for that day yet, so this may clear by itself. Pull that date to settle it now.';
                }

                return;
            }
        }

        // Only the missing part is written, so a rebate typed inside the
        // collection does not stand in the way of the charge beside it.
        $state['status'] = self::READY;
        $state['note'] = $typedAs;
    }

    /** A date as a day number, so nearness is a subtraction. */
    private function day(string $date): int
    {
        return intdiv((int) strtotime($date.' 00:00:00 UTC'), 86400);
    }

    // ── Writing ─────────────────────────────────────────────────────────────

    /**
     * Write the parts a transfer is missing. Inside a transaction, with the
     * transfer row locked: the hourly run and somebody pressing the button at
     * the same moment must not both find it empty.
     */
    private function write(string $transferId, array $state, array $setup, string $userId): int
    {
        $transfer = NcmCodTransfer::whereKey($transferId)->lockForUpdate()->firstOrFail();
        $written = 0;

        foreach ($state['parts'] as $name => $part) {
            $column = $name.'_entry_id';

            // In the books already, or written since the state was read.
            if ($part['by'] !== null || $transfer->{$column} !== $part['made_id']) {
                continue;
            }

            $entry = $name === 'collection'
                ? $this->writeCollection($transfer, $part, $setup, $userId)
                : $this->writeTransaction($transfer, $name, $part, $setup, $userId);

            $transfer->{$column} = $entry->id;
            $written++;
        }

        if ($written > 0) {
            $transfer->entered_at = now();
            $transfer->save();
        }

        return $written;
    }

    private function writeCollection(NcmCodTransfer $t, array $part, array $setup, string $userId): DailyCashPayment
    {
        return DailyCashPayment::create([
            'company_id' => $t->company_id,
            'staff_id' => $setup['staff']->id,
            'date' => $t->transfer_date->toDateString(),
            'amount' => $part['amount'],
            'category' => self::COLLECTION_CATEGORY,
            'description' => 'ncm cod collection '.$t->cod_id,
            'lines' => [[
                'payment_method' => $setup['method'],
                'category' => self::COLLECTION_CATEGORY,
                'amount' => $part['amount'],
            ]],
            'payment_method' => $setup['method'],
            // The transfer number, on every entry made from it: the one thing
            // NCM, the books and the bank statement can all be matched on.
            'reference_no' => $t->cod_id,
            'status' => 'pending',
            'created_by' => $userId,
        ]);
    }

    private function writeTransaction(NcmCodTransfer $t, string $name, array $part, array $setup, string $userId): Transaction
    {
        $isCharge = $name === 'charge';

        $category = $isCharge
            ? ($this->chargeCategory($t->company_id)
                ?? $this->makeCategory($t->company_id, 'expense', self::CHARGE_CATEGORY))
            : ($this->category($t->company_id, 'income', [self::CREDIT_CATEGORY])
                ?? $this->makeCategory($t->company_id, 'income', self::CREDIT_CATEGORY));

        return Transaction::create([
            'company_id' => $t->company_id,
            'type' => $isCharge ? 'expense' : 'income',
            'amount' => $part['amount'],
            'category_id' => $category->id,
            'particulars' => ($isCharge ? 'ncm cod charges ' : 'ncm rebate ').$t->cod_id,
            'date' => $t->transfer_date->toDateString(),
            'payment_method' => $setup['method'],
            'reference_no' => $t->cod_id,
            'staff_id' => $setup['staff']->id,
            'source' => self::SOURCE,
            'source_id' => $t->id,
            'status' => 'pending',
            'created_by_id' => $userId,
        ]);
    }

    // ── Who and what NCM is in these books ──────────────────────────────────

    private function ncmStaff(string $companyId): ?Staff
    {
        return Staff::where('company_id', $companyId)
            ->where(fn ($q) => $q
                ->whereRaw('LOWER(name) LIKE ?', ['nepal can move%'])
                ->orWhereRaw('LOWER(TRIM(name)) = ?', ['ncm']))
            ->orderByDesc('is_active')
            ->orderBy('created_at')
            ->first();
    }

    private function chargeCategory(string $companyId): ?Category
    {
        return $this->category($companyId, 'expense', [
            self::CHARGE_CATEGORY, 'NCM Delivery Charges', 'NCM COD Charges', 'NCM Charges',
        ]);
    }

    /** @param  array<int, string>  $names  in order of preference */
    private function category(string $companyId, string $type, array $names): ?Category
    {
        $lower = array_map('strtolower', $names);

        return Category::where('company_id', $companyId)
            ->where('type', $type)
            ->get()
            ->filter(fn (Category $c) => in_array(strtolower(trim($c->name)), $lower, true))
            ->sortBy(fn (Category $c) => array_search(strtolower(trim($c->name)), $lower, true))
            ->first();
    }

    private function makeCategory(string $companyId, string $type, string $name): Category
    {
        return Category::create(['company_id' => $companyId, 'type' => $type, 'name' => $name]);
    }

    /** Who stands behind an entry the scheduler writes. */
    public function actingUser(NcmConfig $config): ?string
    {
        return $config->enter_set_by ?: Company::find($config->company_id)?->created_by_id;
    }
}
