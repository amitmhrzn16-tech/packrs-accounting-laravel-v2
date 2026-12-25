<?php

namespace App\Services\Pickups;

use App\Models\DmsStatusReport;
use App\Models\Pickup;
use App\Models\PickupAsk;
use App\Models\PickupSetting;
use App\Slack\SlackBot;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * The day's pickups for whoever schedules them, as one Slack post after the
 * second message and one at closing time.
 *
 * Vendor and rider names and numbers of parcels. No phone numbers.
 */
class PickupList
{
    public function postIfDue(PickupSetting $setting, string $day, string $time): void
    {
        if (! $setting->slack_enabled) {
            return;
        }
        $last = $time >= $setting->close_at;
        $mark = $last ? 'last_posted_on' : 'list_posted_on';
        if ($time < $setting->list_at || $setting->$mark?->toDateString() === $day) {
            return;
        }

        $token = DmsStatusReport::where('company_id', $setting->company_id)->first()?->slack_bot_token;
        if (blank($token) || blank($setting->slack_channel_id)) {
            throw new RuntimeException('The Slack list needs the bot token from Settings and a channel.');
        }
        // Marked first: twice in the channel is worse than once too few.
        $setting->fill([$mark => $day])->save();
        (new SlackBot($token, $setting->slack_channel_id))->post(self::build(
            (string) $setting->company_id, $day, $last,
            Pickup::with(['vendor:id,vendor_name', 'rider:id,name'])->where('company_id', $setting->company_id)
                ->whereDateOn('day', $day)->where('status', '!=', Pickup::CANCELLED)->get(),
            PickupAsk::with('vendor:id,vendor_name')->where('company_id', $setting->company_id)->whereDateOn('day', $day)->get(),
        ));
    }

    /**
     * @param  Collection<int, Pickup>  $pickups
     * @param  Collection<int, PickupAsk>  $asks
     * @return array{text: string, blocks: list<array<string, mixed>>}
     */
    public static function build(string $companyId, string $day, bool $last, Collection $pickups, Collection $asks): array
    {
        $title = ($last ? 'Pickups at closing time, ' : 'Pickups for ').date('D j M', strtotime($day));
        $count = fn (string $status) => $asks->where('status', $status)->count();
        $sum = "{$pickups->count()} pickups. {$count(PickupAsk::NO)} said no, {$count(PickupAsk::UNCLEAR)} to read by hand, "
            .($last ? $count(PickupAsk::SILENT) : $count(PickupAsk::WAITING)).' with no answer.';

        $lines = $pickups->whereNotNull('rider_id')->groupBy('rider_id')
            ->map(fn (Collection $own) => '• *'.self::esc((string) $own->first()->rider?->name).'*: '
                .self::esc($own->map(fn (Pickup $p) => $p->vendor?->vendor_name.($p->slot === 'afternoon' ? ' (afternoon)' : ''))->implode(', ')))
            ->sort()->values()->all();

        $blocks = [self::section("*{$title}*\n{$sum}")];
        foreach (array_chunk($lines, 15) as $some) {
            // Slack takes 3,000 characters a section.
            $blocks[] = self::section(mb_substr(implode("\n", $some), 0, 2900));
        }
        foreach ([
            '*No rider yet:* ' => $pickups->whereNull('rider_id')->map(fn (Pickup $p) => $p->vendor?->vendor_name),
            '*Read their answer:* ' => $asks->where('status', PickupAsk::UNCLEAR)->map(fn (PickupAsk $a) => $a->vendor?->vendor_name),
        ] as $label => $names) {
            if ($names->isNotEmpty()) {
                $blocks[] = self::section($label.mb_substr(self::esc($names->implode(', ')), 0, 2800));
            }
        }
        $blocks[] = self::section('<'.rtrim((string) config('app.url'), '/')."/dashboard/companies/{$companyId}/pickups|Open today's pickups>");

        return ['text' => "{$title}: {$sum}", 'blocks' => $blocks];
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
