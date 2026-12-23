<?php

namespace App\Services\Dms\Sorting;

use App\Models\Company;
use App\Models\SortedParcel;
use Illuminate\Support\Collection;

/**
 * The day's sorting, as one Slack post that asks the team to set the riders.
 *
 * Tracking numbers and rider names only. Receivers' names, phone numbers and
 * addresses stay in the app.
 */
final class SortingMessage
{
    private const LIST_MAX = 20;

    /**
     * @param  Collection<int, SortedParcel>  $parcels  open parcels for the day, with staff and area loaded
     * @param  list<string>  $away
     * @return array{text: string, blocks: list<array<string, mixed>>}
     */
    public static function build(Company $company, string $date, Collection $parcels, array $away): array
    {
        $day = date('D j M', strtotime($date));
        $given = $parcels->whereNotNull('staff_id');
        $person = $parcels->where('result', LoadPlanner::PERSON)->whereNull('staff_id');
        $waits = $parcels->where('result', LoadPlanner::WAIT);

        $lines = $given->groupBy('staff_id')
            ->map(function (Collection $own) {
                $covers = $own->where('result', LoadPlanner::COVER);
                $line = '• *'.self::esc((string) $own->first()->staff?->name).'*: '.self::parcels($own->count());
                if ($covers->isNotEmpty()) {
                    $line .= ', '.$covers->count().' of them cover for '
                        .self::esc($covers->map(fn ($p) => $p->area?->name)->filter()->unique()->implode(', '));
                }

                return ['n' => $own->count(), 'line' => $line];
            })
            ->sortByDesc('n')->pluck('line')->all();

        $blocks = [
            self::section("*Parcels sorted for {$day}*\nPlease set these riders in the DMS before 2 PM."),
        ];
        if ($away !== []) {
            $blocks[] = self::section('*Away:* '.self::esc(implode(', ', $away)));
        }
        // Slack takes 3,000 characters a section.
        foreach (array_chunk($lines ?: ['No parcels to give out.'], 25) as $some) {
            $blocks[] = self::section(implode("\n", $some));
        }
        if ($person->isNotEmpty()) {
            $blocks[] = self::section('*'.self::parcels($person->count()).' need a person to pick the rider:* '.self::tracking($person));
        }
        if ($waits->isNotEmpty()) {
            $blocks[] = self::section('*'.self::parcels($waits->count()).' wait until the next day, because the riders nearby are full:* '.self::tracking($waits));
        }
        $blocks[] = self::section('<'.rtrim((string) config('app.url'), '/')
            ."/dashboard/companies/{$company->id}/parcel-sorting|Open the full list with the reason for each parcel>");

        return [
            'text' => "Parcels sorted for {$day}: {$given->count()} given to riders, {$person->count()} to check, {$waits->count()} waiting.",
            'blocks' => $blocks,
        ];
    }

    private static function tracking(Collection $parcels): string
    {
        $more = $parcels->count() - self::LIST_MAX;

        return self::esc($parcels->take(self::LIST_MAX)->pluck('tracking')->implode(', '))
            .($more > 0 ? " and {$more} more" : '');
    }

    private static function parcels(int $n): string
    {
        return $n.($n === 1 ? ' parcel' : ' parcels');
    }

    private static function esc(string $text): string
    {
        return strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
    }

    /** @return array<string, mixed> */
    private static function section(string $text): array
    {
        return ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $text]];
    }
}
