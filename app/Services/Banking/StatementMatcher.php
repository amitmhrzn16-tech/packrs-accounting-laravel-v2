<?php

namespace App\Services\Banking;

/**
 * Works out which entry each line of a bank statement belongs to.
 *
 * It only suggests. It is given plain rows and hands plain rows back: nothing
 * here reads or writes the database, so nothing here can change an entry.
 *
 * ## What it goes by, best evidence first
 *
 * Kumari Express types the settlement number into the remark when it pays a
 * vendor's COD, and the bank prints that remark: `CIPS/<vendor>(<number>)/…`.
 * The same number is the cash-out's reference. So:
 *
 *  1. settlement number and amount agree: `certain`;
 *  2. the number is missing or mistyped, but vendor, amount and date agree:
 *     `likely`, or `check` when more than one settlement fits;
 *  3. the number agrees and the amount does not: `differs`;
 *  4. the number was already paid: `repeat`, a possible double payment.
 *
 * NCM pays a day's settlements in one or more credits, so those are compared a
 * day at a time. Cash deposits, wallet settlements, salaries and ordinary
 * income or expenses go by amount and date, with the cheque number or a name
 * raising a guess to a certainty.
 *
 * The bank adds its transfer fee to what it takes and keeps it back from what
 * NCM sends, which is why amounts agree "up to a fee" and never the other way.
 */
class StatementMatcher
{
    /** The most a transfer costs, with room for the odd rounding. */
    public const FEE = 12.01;

    private const CERTAIN = 'certain';

    private const LIKELY = 'likely';

    private const CHECK = 'check';

    private const DIFFERS = 'differs';

    private const REPEAT = 'repeat';

    private const RETURNED = 'returned';

    /** @var array<string, array<string, mixed>> */
    private array $lines = [];

    /** @var array<string, array<string, mixed>> */
    private array $cashouts = [];

    /** @var array<string, list<string>> cash-out id → the lines that paid it */
    private array $paidBy = [];

    /** @var array<string, true> entries other than cash-outs already spoken for */
    private array $used = [];

    /** @var array<string, true> lines that have an answer */
    private array $done = [];

    /** @var array<int, list<string>> cash-out ids by whole rupees */
    private array $byAmount = [];

    /** @var array<string, list<string>> cash-out ids by settlement number */
    private array $byReference = [];

    /** @var list<array<string, mixed>> */
    private array $groups = [];

    /** @var array<string, float> */
    private array $alike = [];

    /**
     * @param  list<array{id: string, date: string, description: ?string, debit: float, credit: float}>  $lines  not matched yet
     * @param  array{
     *     cashouts?: list<array{id: string, date: string, vendor: string, reference: ?string, amount: float}>,
     *     salaries?: list<array{id: string, date: string, reference: ?string, amount: float}>,
     *     deposits?: list<array{id: string, date: string, reference: ?string, amount: float, cash: bool}>,
     *     withdrawals?: list<array{id: string, date: string, reference: ?string, amount: float}>,
     *     ncm?: list<array{id: string, date: string, reference: string, amount: float}>,
     *     expenses?: list<array{id: string, date: string, text: ?string, amount: float}>,
     *     incomes?: list<array{id: string, date: string, text: ?string, amount: float}>,
     * }  $entries
     * @param  array<string, list<string>>  $paid  cash-out id → lines already confirmed as its payment
     * @return array{groups: list<array{kind: string, state: string, reason: string, lines: list<string>, entries: list<array{type: string, id: string}>, difference: float, earlier: list<string>}>, unmatched: list<string>, unpaid: list<string>}
     */
    public function match(array $lines, array $entries, array $paid = []): array
    {
        $this->reset($lines, $entries['cashouts'] ?? [], $paid);

        $this->pairReturned();
        $this->byNumberAndAmount();
        $this->paidAgain();
        $this->paidInParts();
        $this->byVendorAndAmount();
        $this->severalAtOnce();
        $this->nearlyTheAmount();
        $this->differentAmount();
        $this->ncm($entries['ncm'] ?? []);
        $this->salaries($entries['salaries'] ?? []);
        $this->deposits($entries['deposits'] ?? []);
        $this->plain('contra', $entries['withdrawals'] ?? [], 'debit', 'Same amount and date as a transfer between accounts');
        $this->plain('expense', $entries['expenses'] ?? [], 'debit', 'Same amount and date as an expense');
        $this->plain('income', $entries['incomes'] ?? [], 'credit', 'Same amount and date as an income entry');

        return [
            'groups' => $this->groups,
            'unmatched' => array_values(array_filter(array_keys($this->lines), fn ($id) => ! isset($this->done[$id]))),
            'unpaid' => array_values(array_filter(array_keys($this->cashouts),
                fn ($id) => empty($this->paidBy[$id]) && $this->cashouts[$id]['amount'] > 0)),
        ];
    }

    private function reset(array $lines, array $cashouts, array $paid): void
    {
        $this->lines = $this->cashouts = $this->used = $this->done = $this->byAmount = $this->byReference = $this->groups = [];
        $this->paidBy = $paid;

        usort($lines, fn ($a, $b) => [$a['date']] <=> [$b['date']]);
        foreach ($lines as $place => $line) {
            $text = trim((string) $line['description']);
            $this->lines[$line['id']] = $line + $this->remark($text) + [
                'text' => $text,
                'place' => $place,
                'day' => $this->day($line['date']),
                'kind' => $this->kind($text, (float) $line['credit'] > 0),
            ];
        }

        foreach ($cashouts as $cashout) {
            $id = $cashout['id'];
            $cashout['day'] = $this->day($cashout['date']);
            $cashout['numbers'] = $this->settlementNumbers((string) ($cashout['reference'] ?? ''));
            $this->cashouts[$id] = $cashout;
            $this->byAmount[(int) floor($cashout['amount'])][] = $id;
            foreach ($cashout['numbers'] as $number) {
                $this->byReference[$number][] = $id;
            }
        }
    }

    // ── Reading a line ──────────────────────────────────────────────────────

    private function kind(string $text, bool $in): string
    {
        return match (true) {
            (bool) preg_match('/^Rev-\s*CIPS/i', $text) => 'reversal',
            $in && preg_match('/\bNCM\b|NEPAL CAN MOVE/i', $text) === 1 => 'ncm',
            $in && preg_match('/FPQR|:\s*IS-\s*\d/', $text) === 1 => 'wallet',
            $in && stripos($text, 'CASH DEPOSIT') !== false => 'cash',
            $in => 'in',
            (bool) preg_match('/\bsala+r/i', $text) => 'salary',
            (bool) preg_match('/CHQ|CHEQUE|CASH WITHDRAW|IW CLG/i', $text) => 'cheque',
            default => 'out',
        };
    }

    /**
     * The vendor and settlement numbers the person typed into a payment.
     *
     * Written a few ways: `(25480)`, `(25480/25481)` for two at once, and
     * `(1230)b` for the second settlement given the same number.
     *
     * @return array{vendor: string, numbers: list<string>}
     */
    private function remark(string $text): array
    {
        $body = preg_replace('~^(?:Rev-\s*)?CIPS/~i', '', $text);
        if (str_starts_with($body, '/')) {
            // Same-bank transfers: CIPS//ACCOUNTFT:<payer>/<remark>
            $body = implode('/', array_slice(explode('/', $body), 2));
        }

        $numbers = [];
        if (preg_match('~\((\d[\d/,\s&+b-]*)(\)\s*b\b)?~', $body, $m)) {
            preg_match_all('/\d+b?/', str_replace(' ', '', $m[1]), $found);
            $numbers = ! empty($m[2])
                ? array_map(fn ($n) => str_ends_with($n, 'b') ? $n : $n.'b', $found[0])
                : $found[0];
        } elseif (preg_match('/\b(\d{4,5}b?)\b/', explode('/', $body)[0], $m)
            && ! preg_match('/salary|fuel|recharge|NEPALPAY|transfer/i', $body)) {
            $numbers = [$m[1]];
        }

        $vendor = preg_split('~\(|/~', preg_replace('/^([^(]*)\((?=[A-Za-z])/', '$1 ', $body))[0] ?? '';
        $vendor = preg_replace('/[*.]/', ' ', $vendor);
        $vendor = preg_replace('/^\s*co+d\s*(?:of|0f|o f)?\s+(?=\S)/i', '', $vendor);
        $vendor = trim(preg_replace('/\d{4,}.*/', '', $vendor));

        return ['vendor' => $vendor, 'numbers' => array_values(array_unique($numbers))];
    }

    /** @return list<string> */
    private function settlementNumbers(string $reference): array
    {
        // References made by a sync or an import are ids, not numbers a person
        // typed into the bank.
        if (preg_match('/^(?:DMS|TPQ|glam)/i', $reference)) {
            return [];
        }
        preg_match_all('/\d+b?/', strtolower($reference), $found);

        return array_values(array_unique($found[0]));
    }

    private function day(string $date): int
    {
        return intdiv((int) strtotime(substr($date, 0, 10).' UTC'), 86400);
    }

    private function plainName(string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', preg_replace('/&#0?39;/', '', strtolower($name)));
    }

    /** How alike two names are, 0 to 1. One inside the other counts as the same. */
    private function alike(string $a, string $b): float
    {
        return $this->alike[$a."\0".$b] ??= $this->compare($this->plainName($a), $this->plainName($b));
    }

    private function compare(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }
        if (min(strlen($a), strlen($b)) > 2 && (str_contains($a, $b) || str_contains($b, $a))) {
            return 1.0;
        }
        similar_text($a, $b, $percent);

        return $percent / 100;
    }

    // ── Asking about a cash-out ─────────────────────────────────────────────

    private function isFree(string $cashout): bool
    {
        return empty($this->paidBy[$cashout]);
    }

    private function isFee(float $difference): bool
    {
        return $difference >= -0.02 && $difference <= self::FEE;
    }

    /** @param  list<string>  $cashouts */
    private function over(string $line, array $cashouts): float
    {
        return round($this->lines[$line]['debit'] - array_sum(array_map(fn ($id) => $this->cashouts[$id]['amount'], $cashouts)), 2);
    }

    private function daysAfter(string $line, string $cashout): int
    {
        return $this->lines[$line]['day'] - $this->cashouts[$cashout]['day'];
    }

    /**
     * The unpaid cash-outs this payment could be for by amount, nearest first.
     *
     * @return list<string>
     */
    private function sameAmount(string $line, int $before, int $after, float $alike, float $under = .02, float $over = self::FEE): array
    {
        $paid = $this->lines[$line]['debit'];
        $found = [];
        for ($rupees = (int) floor($paid - $over); $rupees <= (int) floor($paid + $under); $rupees++) {
            foreach ($this->byAmount[$rupees] ?? [] as $id) {
                $days = $this->daysAfter($line, $id);
                $off = $this->over($line, [$id]);
                if ($this->cashouts[$id]['amount'] > 0 && $this->isFree($id) && $off >= -$under && $off <= $over && $days >= -$before && $days <= $after
                    && $this->alike($this->cashouts[$id]['vendor'], $this->lines[$line]['vendor']) >= $alike) {
                    $found[$id] = abs($days);
                }
            }
        }
        asort($found);

        return array_map('strval', array_keys($found));
    }

    /** @return list<string> outgoing payments with no answer yet */
    private function payments(bool $numbered = false): array
    {
        return array_values(array_filter(array_keys($this->lines), fn ($id) => ! isset($this->done[$id])
            && $this->lines[$id]['kind'] === 'out'
            && (! $numbered || $this->lines[$id]['numbers'] !== [])));
    }

    /**
     * For each number on the line, the cash-outs carrying it, best first.
     *
     * Numbers have been reused over the years, so one is only believed when the
     * vendor is roughly the same, or it is a long number and the date is near.
     *
     * @return list<list<string>>
     */
    private function named(string $line): array
    {
        return array_map(function (string $number) use ($line) {
            $found = [];
            foreach ($this->byReference[$number] ?? [] as $id) {
                $alike = $this->alike($this->cashouts[$id]['vendor'], $this->lines[$line]['vendor']);
                $days = abs($this->daysAfter($line, $id));
                if ($alike >= .45 || ($days <= 20 && strlen($number) >= 5)) {
                    $found[$id] = [-round($alike, 1), $days];
                }
            }
            asort($found);

            return array_map('strval', array_keys($found));
        }, $this->lines[$line]['numbers']);
    }

    /** @param list<string> $lines @param list<string> $cashouts @param list<string> $earlier */
    private function pay(array $lines, array $cashouts, string $state, string $reason, array $earlier = []): void
    {
        $this->answer('cod_cashout', $lines, array_map(fn ($id) => ['type' => 'cod_cashout', 'id' => $id], $cashouts), $state, $reason,
            array_sum(array_map(fn ($id) => $this->lines[$id]['debit'], $lines))
                - array_sum(array_map(fn ($id) => $this->cashouts[$id]['amount'], $cashouts)), $earlier);

        foreach ($cashouts as $id) {
            $this->paidBy[$id] = array_merge($this->paidBy[$id] ?? [], $lines);
        }
    }

    /** @param list<string> $lines @param list<array{type: string, id: string}> $entries @param list<string> $earlier */
    private function answer(string $kind, array $lines, array $entries, string $state, string $reason, float $difference = 0, array $earlier = []): void
    {
        $this->groups[] = [
            'kind' => $kind, 'state' => $state, 'reason' => $reason, 'lines' => $lines, 'entries' => $entries,
            'difference' => round($difference, 2), 'earlier' => $earlier,
        ];
        foreach ($lines as $id) {
            $this->done[$id] = true;
        }
    }

    // ── The passes ──────────────────────────────────────────────────────────

    /** A payment the bank sent back, and the line that sent it back. */
    private function pairReturned(): void
    {
        $body = fn (string $id) => $this->plainName(preg_split('~\)|/~', preg_replace('~^(?:Rev-\s*)?CIPS/~i', '', $this->lines[$id]['text']))[0] ?? '');

        foreach ($this->lines as $back => $line) {
            if ($line['kind'] !== 'reversal') {
                continue;
            }
            $sent = $best = null;
            foreach ($this->lines as $id => $other) {
                $days = $line['day'] - $other['day'];
                if (isset($this->done[$id]) || $other['debit'] <= 0 || $days < -1 || $days > 10
                    || abs($other['debit'] - $line['credit']) >= .01 || $body((string) $id) !== $body((string) $back)) {
                    continue;
                }
                // The last one sent before it came back. One listed after is
                // the payment being made again, unless there is no other.
                $rank = [$other['place'] > $line['place'], abs($days), -$other['place']];
                if ($best === null || $rank < $best) {
                    [$sent, $best] = [(string) $id, $rank];
                }
            }
            if ($sent !== null) {
                $this->answer('returned', [$sent, (string) $back], [], self::RETURNED, 'The bank sent this payment back');
            }
        }
    }

    private function byNumberAndAmount(): void
    {
        foreach ($this->payments(numbered: true) as $line) {
            $named = $this->named($line);
            if (in_array([], $named, true)) {
                continue;
            }
            $best = array_values(array_unique(array_column($named, 0)));
            $over = $this->over($line, $best);
            if ($this->isFee($over)) {
                if (array_filter($best, fn ($id) => ! $this->isFree($id)) === []) {
                    $this->pay([$line], $best, self::CERTAIN, 'Settlement number and amount');
                }

                continue;
            }
            foreach (count($named) === 1 ? array_slice($named[0], 1) : [] as $id) {
                if ($this->isFree($id) && $this->isFee($this->over($line, [$id]))) {
                    $this->pay([$line], [$id], self::CERTAIN, 'Settlement number and amount');
                    break;
                }
            }
        }
    }

    /** The same settlement number and amount, paid a second time. */
    private function paidAgain(): void
    {
        foreach ($this->payments(numbered: true) as $line) {
            $named = array_values(array_unique(array_column(array_filter($this->named($line)), 0)));
            if ($named === [] || ! $this->isFee($this->over($line, $named))) {
                continue;
            }
            $earlier = array_merge(...array_map(fn ($id) => $this->paidBy[$id] ?? [], $named));
            if ($earlier === []) {
                continue;
            }
            // Two settlements for the same sum, one number typed twice, is a
            // slip of the hand and not money lost.
            $other = $this->sameAmount($line, 10, 30, .8);
            if ($other !== []) {
                $this->pay([$line], [$other[0]], self::LIKELY, 'Vendor, amount and date. The number typed belongs to another settlement');

                continue;
            }
            $this->pay([$line], $named, self::REPEAT, 'This settlement was already paid', array_values(array_unique($earlier)));
        }
    }

    /** One settlement paid in several goes, all carrying its number. */
    private function paidInParts(): void
    {
        $parts = [];
        foreach ($this->payments(numbered: true) as $line) {
            $named = array_values(array_unique(array_column(array_filter($this->named($line)), 0)));
            if (count($named) === 1 && $this->isFree($named[0])) {
                $parts[$named[0]][] = $line;
            }
        }
        foreach ($parts as $cashout => $lines) {
            $over = array_sum(array_map(fn ($id) => $this->lines[$id]['debit'], $lines)) - $this->cashouts[$cashout]['amount'];
            if (count($lines) > 1 && $over >= -.02 && $over <= self::FEE * count($lines)) {
                $this->pay($lines, [(string) $cashout], self::CERTAIN, 'Settlement number, paid in '.count($lines).' parts');
            }
        }
    }

    private function byVendorAndAmount(): void
    {
        foreach ($this->payments() as $line) {
            // The digits agree and only the "b" was left off or added.
            foreach ($this->lines[$line]['numbers'] as $number) {
                $digits = rtrim($number, 'b');
                foreach (array_merge($this->byReference[$digits] ?? [], $this->byReference[$digits.'b'] ?? []) as $id) {
                    $days = $this->daysAfter($line, $id);
                    if ($this->isFree($id) && $this->cashouts[$id]['amount'] > 100 && $days >= -10 && $days <= 45
                        && $this->isFee($this->over($line, [$id]))) {
                        // Usually the shop's name on one side and its owner's on
                        // the other, but that is for a person to say.
                        $known = $this->alike($this->cashouts[$id]['vendor'], $this->lines[$line]['vendor']) >= .45;
                        $this->pay([$line], [$id], $known ? self::CERTAIN : self::LIKELY,
                            $known ? 'Settlement number and amount' : 'Settlement number and amount, under another name');

                        continue 3;
                    }
                }
            }
            // A number that points at a real settlement of another amount is
            // left for later, where the difference is what matters.
            if (array_filter($this->named($line)) !== [] || $this->lines[$line]['vendor'] === '') {
                continue;
            }
            $typed = $this->lines[$line]['numbers'] !== [] || preg_match('/\bcod\b/i', $this->lines[$line]['text']);
            $found = $this->sameAmount($line, 6, 35, $typed ? .6 : .8);
            if ($found !== []) {
                $this->pay([$line], [$found[0]], count($found) === 1 ? self::LIKELY : self::CHECK,
                    count($found) === 1 ? 'Vendor, amount and date' : 'Vendor and amount. '.count($found).' settlements fit, this is the nearest by date');
            }
        }
    }

    /** Two or three settlements of one vendor sent as one payment. */
    private function severalAtOnce(): void
    {
        foreach ($this->payments() as $line) {
            $vendor = $this->lines[$line]['vendor'];
            if ($vendor === '') {
                continue;
            }
            $must = array_values(array_unique(array_column(array_filter($this->named($line)), 0)));
            if (array_filter($must, fn ($id) => ! $this->isFree($id)) !== []) {
                continue;
            }
            $pool = [];
            foreach ($this->cashouts as $id => $cashout) {
                $days = $this->lines[$line]['day'] - $cashout['day'];
                if ($days >= -6 && $days <= 35 && $cashout['amount'] > 0 && $this->isFree((string) $id) && $this->alike($cashout['vendor'], $vendor) >= .75) {
                    $pool[] = (string) $id;
                }
            }
            $pool = array_slice($pool, 0, 14);
            foreach ($this->combinations($pool) as $set) {
                if (array_diff($must, $set) === [] && $this->isFee($this->over($line, $set))) {
                    $this->pay([$line], $set, self::LIKELY, 'Vendor, and the sum of '.count($set).' settlements');
                    break;
                }
            }
        }
    }

    /** @param list<string> $pool @return \Generator<int, list<string>> every pair, then every three */
    private function combinations(array $pool): \Generator
    {
        $n = count($pool);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                yield [$pool[$i], $pool[$j]];
            }
        }
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                for ($k = $j + 1; $k < $n; $k++) {
                    yield [$pool[$i], $pool[$j], $pool[$k]];
                }
            }
        }
    }

    /** No number that helps, and the amount is a few rupees out: a rounded or adjusted settlement. */
    private function nearlyTheAmount(): void
    {
        foreach ($this->payments() as $line) {
            if ($this->lines[$line]['vendor'] === '' || $this->lines[$line]['debit'] < 200 || array_filter($this->named($line)) !== []) {
                continue;
            }
            $found = $this->sameAmount($line, 6, 35, .6, 12.01, 20.01);
            if ($found !== []) {
                $this->pay([$line], [$found[0]], self::DIFFERS, 'Vendor and date agree, the amount is a few rupees out');
            }
        }
    }

    /** The number is right and the money is not, or was already sent. */
    private function differentAmount(): void
    {
        foreach ($this->payments(numbered: true) as $line) {
            $named = array_values(array_unique(array_column(array_filter($this->named($line)), 0)));
            if ($named === []) {
                continue;
            }
            $other = $this->sameAmount($line, 6, 35, .6);
            if ($other !== []) {
                $this->pay([$line], [$other[0]], self::LIKELY, 'Vendor, amount and date. The number typed belongs to another settlement');

                continue;
            }
            $free = array_values(array_filter($named, fn ($id) => $this->isFree($id)));
            if ($free !== []) {
                $this->pay([$line], $free, self::DIFFERS, 'Settlement number agrees, the amount does not');

                continue;
            }
            $earlier = array_merge(...array_map(fn ($id) => $this->paidBy[$id], $named));
            $this->pay([$line], $named, self::REPEAT, 'This settlement was already paid, for a different amount', array_values(array_unique($earlier)));
        }
    }

    /** NCM sends a day's settlements together, less the bank's fee on each credit. */
    private function ncm(array $transfers): void
    {
        $sent = $received = [];
        foreach ($transfers as $transfer) {
            $sent[$this->day($transfer['date'])][] = $transfer;
        }
        foreach ($this->lines as $id => $line) {
            if ($line['kind'] === 'ncm' && ! isset($this->done[$id])) {
                $received[$line['day']][] = (string) $id;
            }
        }
        foreach ($received as $day => $lines) {
            if (! isset($sent[$day])) {
                continue;
            }
            $short = round(array_sum(array_column($sent[$day], 'amount')) - array_sum(array_map(fn ($id) => $this->lines[$id]['credit'], $lines)), 2);
            $agrees = $short >= -.05 && $short <= 8 * count($lines) + .05;
            $this->answer('ncm_transfer', $lines, array_map(fn ($t) => ['type' => 'ncm_transfer', 'id' => $t['id']], $sent[$day]),
                $agrees ? self::CERTAIN : self::DIFFERS,
                $agrees ? 'The day\'s NCM transfers, less the bank fee' : 'NCM transfers of the same day, for a different total',
                -$short);
        }
    }

    private function salaries(array $salaries): void
    {
        $salaries = array_map(fn ($s) => $s + ['day' => $this->day($s['date'])], $salaries);

        foreach ($this->waiting(['cheque']) as $line) {
            if (! preg_match('/\b\d*(\d{4})\b/', $this->chequeNumber($this->lines[$line]['text']), $m)) {
                continue;
            }
            $found = $this->nearest('salary', $salaries, $line, 60, 120,
                fn ($s) => str_ends_with(trim((string) ($s['reference'] ?? '')), $m[1]));
            if ($found) {
                $off = $this->lines[$line]['debit'] - $found['amount'];
                $same = abs($off) <= 1;
                $this->use('salary', [$line], $found, $same ? self::CERTAIN : self::DIFFERS,
                    $same ? 'Cheque number and amount' : 'Cheque number agrees, the amount does not', $off);
            }
        }
        foreach ($this->waiting(['cheque', 'salary']) as $line) {
            $found = $this->nearest('salary', $salaries, $line, 20, 60,
                fn ($s) => $this->lines[$line]['debit'] - $s['amount'] >= -1 && $this->lines[$line]['debit'] - $s['amount'] <= self::FEE);
            if ($found) {
                $this->use('salary', [$line], $found, self::LIKELY, 'Same amount as a salary, near its date', $this->lines[$line]['debit'] - $found['amount']);
            }
        }
    }

    private function chequeNumber(string $text): string
    {
        return preg_match('/\b\d{8}\b/', $text, $m) ? $m[0] : '';
    }

    /** Cash taken to the bank and wallet money settling into it, against the transfers entered for them. */
    private function deposits(array $deposits): void
    {
        $deposits = array_map(fn ($d) => $d + ['day' => $this->day($d['date'])], $deposits);
        $cash = array_values(array_filter($deposits, fn ($d) => $d['cash']));
        // Thousands of these a season, so they are looked up by amount.
        $wallet = [];
        foreach (array_filter($deposits, fn ($d) => ! $d['cash']) as $deposit) {
            $wallet[number_format($deposit['amount'], 2, '.', '')][] = $deposit;
        }

        foreach ([0, 1, 2, 5] as $days) {
            foreach ($this->waiting(['cash']) as $line) {
                $found = $this->nearest('contra', $cash, $line, $days, $days, fn ($d) => abs($d['amount'] - $this->lines[$line]['credit']) < .5);
                if ($found) {
                    $this->use('contra', [$line], $found, self::CERTAIN, 'Cash deposit, same amount and date');
                }
            }
        }
        foreach ($this->waiting(['cash']) as $line) {
            $in = $this->lines[$line]['credit'];
            $found = $this->nearest('contra', $cash, $line, 2, 2,
                fn ($d) => abs($d['amount'] - $in) <= min(8000, .08 * max($d['amount'], $in)));
            if ($found) {
                $this->use('contra', [$line], $found, self::DIFFERS, 'Cash deposit of the same days, for a different amount', $in - $found['amount']);
            }
        }

        // A rider's name in both places settles which of several equal amounts it is.
        foreach ([true, false] as $named) {
            foreach ([0, 1, 3] as $days) {
                foreach ($this->waiting(['wallet']) as $line) {
                    $found = $this->nearest('contra', $wallet[number_format($this->lines[$line]['credit'], 2, '.', '')] ?? [], $line, $days, $days,
                        fn ($d) => ! $named || $this->samePerson($line, $d));
                    if ($found) {
                        $this->use('contra', [$line], $found, $named ? self::CERTAIN : ($days <= 1 ? self::LIKELY : self::CHECK),
                            $named ? 'Amount, date and rider name' : 'Same amount, near its date');
                    }
                }
            }
        }
    }

    private function samePerson(string $line, array $deposit): bool
    {
        $payer = $this->plainName(preg_split('/:\s*IS-/', $this->lines[$line]['text'])[0] ?? '');
        foreach (preg_split('/\s+/', (string) ($deposit['reference'] ?? '')) as $word) {
            $word = $this->plainName($word);
            if (strlen($word) >= 3 && str_contains($payer, substr($word, 0, 5))) {
                return true;
            }
        }

        return false;
    }

    /** Everything else: one entry of the same amount within a few days, and only one. */
    private function plain(string $kind, array $entries, string $side, string $reason): void
    {
        $entries = array_map(fn ($e) => $e + ['day' => $this->day($e['date'])], $entries);
        $fee = $side === 'debit' ? self::FEE : 0;

        foreach (array_keys($this->lines) as $line) {
            $line = (string) $line;
            $amount = $this->lines[$line][$side];
            // A numbered COD payment is for a settlement. An expense of the
            // same size is a coincidence.
            if (isset($this->done[$line]) || $amount <= 0 || ($side === 'debit' && $this->lines[$line]['numbers'] !== [])
                || $this->lines[$line]['kind'] === 'reversal') {
                continue;
            }
            $found = array_values(array_filter($entries, fn ($e) => ! isset($this->used[$kind.$e['id']])
                && $amount - $e['amount'] >= -.02 && $amount - $e['amount'] <= $fee + .02
                && abs($this->lines[$line]['day'] - $e['day']) <= 3));
            if (count($found) === 1) {
                $this->use($kind, [$line], $found[0], self::LIKELY, $reason, $amount - $found[0]['amount']);
            }
        }
    }

    /** @param list<string> $kinds @return list<string> */
    private function waiting(array $kinds): array
    {
        return array_values(array_map('strval', array_filter(array_keys($this->lines),
            fn ($id) => ! isset($this->done[$id]) && in_array($this->lines[$id]['kind'], $kinds, true))));
    }

    /** The nearest unused entry, up to $before days ahead of the line and $after days behind it. */
    private function nearest(string $kind, array $entries, string $line, int $before, int $after, \Closure $fits): ?array
    {
        $best = null;
        $distance = PHP_INT_MAX;
        foreach ($entries as $entry) {
            $days = $this->lines[$line]['day'] - $entry['day'];
            if ($days >= -$before && $days <= $after && abs($days) < $distance && ! isset($this->used[$kind.$entry['id']]) && $fits($entry)) {
                [$best, $distance] = [$entry, abs($days)];
            }
        }

        return $best;
    }

    /** @param list<string> $lines */
    private function use(string $kind, array $lines, array $entry, string $state, string $reason, float $difference = 0): void
    {
        $this->used[$kind.$entry['id']] = true;
        $this->answer($kind, $lines, [['type' => $kind, 'id' => $entry['id']]], $state, $reason, $difference);
    }
}
