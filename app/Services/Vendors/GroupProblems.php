<?php

namespace App\Services\Vendors;

use App\Models\Company;
use App\Models\GroupProblem;
use App\Models\LabelClient;
use App\Models\LabelEntrySetting;
use App\Models\LabelReport;
use App\Models\VendorFigures;
use App\Services\Dms\LabelEntry\GroupMatch;
use App\Services\Dms\VendorName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The problems clients raise in their WhatsApp groups. WhatsApp shows groups to
 * no server, so the reader on the Mac looks, sorts by words there, and hands in
 * lines. The words themselves never leave the Mac.
 *
 * Asked for only while the marketing site asks for them.
 */
final class GroupProblems
{
    public const DAYS_BACK = 30;

    /** So many lines a call: the reader copies them one by one. */
    public const LINES = 40;

    private const EVERY_HOURS = 4;

    private const FORGET_AFTER_DAYS = 2;

    private const FIRST_TIME_DAYS = 3;

    /** The label check opens WhatsApp itself shortly before 12, 3 and 6: both are done in that one visit. */
    private const BESIDE_THE_CHECK_MINUTES = 90;

    /** @return ?array{from: int} where to read from, or null when it isn't time */
    public function due(LabelEntrySetting $setting, CarbonImmutable $now): ?array
    {
        $kept = VendorFigures::where('company_id', $setting->company_id)->first();
        if ($kept?->problems_asked_at === null || $kept->problems_asked_at->lt($now->subDays(self::FORGET_AFTER_DAYS))) {
            return null;
        }
        $last = $kept->problems_read_at?->toImmutable();
        if ($last !== null) {
            $beside = $setting->mode !== LabelEntrySetting::OFF
                && LabelReport::near($now->setTimezone($kept->company->timezoneName()), 45);
            if ($last->gt($beside ? $now->subMinutes(self::BESIDE_THE_CHECK_MINUTES) : $now->subHours(self::EVERY_HOURS))) {
                return null;
            }
        }

        $from = $now->subDays(self::FIRST_TIME_DAYS);

        return ['from' => ($kept->problems_read_to?->toImmutable()->max($from) ?? $from)->getTimestamp()];
    }

    /**
     * Lines as the reader's script wrote them:
     * group id | group name | kind | how often | time of the last, in seconds | parcel numbers
     *
     * @param  list<mixed>  $lines
     */
    public function take(Company $company, array $lines, int $check, ?int $readTo, CarbonImmutable $now): int
    {
        $lines = array_map(fn ($l) => trim((string) $l), $lines);
        if ($lines !== [] && crc32(implode("\n", $lines)) !== $check) {
            throw new InvalidArgumentException('The lines are not as the script gave them. Copy them and their "check" again, letter by letter.');
        }
        $rows = array_map(fn (string $l) => $this->row($l, $now), $lines);

        return DB::transaction(function () use ($company, $rows, $readTo, $now) {
            foreach ($rows as [$group, $name, $kind, $times, $at, $parcels]) {
                $client = LabelClient::firstOrCreate(['company_id' => $company->id, 'chat_key' => $group], ['chat_name' => $name]);
                GroupProblem::updateOrCreate(['label_client_id' => $client->id, 'kind' => $kind, 'said_at' => $at],
                    ['company_id' => $company->id, 'times' => $times, 'parcels' => $parcels ?: null]);
            }
            // Only the last call says how far the reading came.
            if ($readTo !== null) {
                if ($readTo > $now->getTimestamp() + 600 || $readTo < $now->subDays(self::DAYS_BACK)->getTimestamp()) {
                    throw new InvalidArgumentException('"read_to" is not a time of the last days, in seconds.');
                }
                VendorFigures::where('company_id', $company->id)->update(['problems_read_at' => $now, 'problems_read_to' => CarbonImmutable::createFromTimestamp($readTo)]);
            }
            GroupProblem::where('company_id', $company->id)->where('said_at', '<', $now->subDays(self::DAYS_BACK + 15))->delete();

            return count($rows);
        });
    }

    /** @return array{string, string, string, int, CarbonImmutable, list<string>} */
    private function row(string $line, CarbonImmutable $now): array
    {
        $p = explode('|', $line);
        $at = (int) ($p[4] ?? 0);
        if (count($p) !== 6 || ! preg_match('/^\d[\d-]{5,60}@g\.us$/', $p[0]) || ! in_array($p[2], GroupProblem::KINDS, true)
            || $at > $now->getTimestamp() + 600 || $at < $now->subDays(self::DAYS_BACK)->getTimestamp()) {
            throw new InvalidArgumentException('This is not a line of the script: '.mb_substr($line, 0, 120));
        }
        $parcels = array_values(array_filter(explode(' ', $p[5]), fn (string $n) => preg_match('/^[A-Z0-9]{8}$/', $n) === 1));

        return [$p[0], mb_substr(trim($p[1]), 0, 200), $p[2], min(999, max(1, (int) $p[3])), CarbonImmutable::createFromTimestamp($at), array_slice($parcels, 0, 5)];
    }

    /** @return array{read_at: ?string, list: list<array<string, mixed>>, groups_without_a_vendor: list<string>} */
    public function answer(VendorFigures $kept): array
    {
        $rows = GroupProblem::with('client')->where('company_id', $kept->company_id)
            ->where('said_at', '>=', now()->subDays(self::DAYS_BACK))->orderBy('said_at')->get();
        $names = array_column($kept->lines ?? [], 'name');
        $of = $rows->pluck('client')->unique('id')->mapWithKeys(fn (LabelClient $c) => [$c->id => $this->vendor($c, $names)]);

        return [
            'read_at' => $kept->problems_read_at?->toIso8601String(),
            'list' => $rows->filter(fn (GroupProblem $r) => $of[$r->label_client_id] !== null)->map(fn (GroupProblem $r) => [
                'id' => $r->id, 'vendor' => $of[$r->label_client_id], 'kind' => $r->kind, 'times' => $r->times,
                'said_at' => $r->said_at->toIso8601String(), 'parcels' => $r->parcels ?? [],
            ])->values()->all(),
            'groups_without_a_vendor' => $rows->pluck('client')->unique('id')->filter(fn (LabelClient $c) => $of[$c->id] === null)
                ->map(fn (LabelClient $c) => (string) ($c->chat_name ?: 'A group without a name'))->sort()->values()->all(),
        ];
    }

    /**
     * The client this group is on the WhatsApp Labels page. A client's payment
     * group has no labels, so there the name decides, when it fits one vendor only.
     *
     * @param  list<string>  $names
     */
    private function vendor(LabelClient $client, array $names): ?string
    {
        if ($client->dms_vendor_name) {
            return VendorName::withoutBranch($client->dms_vendor_name);
        }
        // Somebody looked at it and chose no client.
        if ($client->matched_by === LabelClient::BY_PERSON) {
            return null;
        }
        $alike = array_values(array_filter($names, fn (string $n) => GroupMatch::alike((string) $client->chat_name, $n)));

        return count($alike) === 1 ? $alike[0] : null;
    }
}
