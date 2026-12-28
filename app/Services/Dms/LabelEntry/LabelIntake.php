<?php

namespace App\Services\Dms\LabelEntry;

use App\Models\LabelClient;
use App\Models\LabelEntrySetting;
use App\Models\LabelParcel;
use App\Models\LabelPhoto;
use App\Models\LabelReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Takes what was read from WhatsApp photos, and says which are still to read.
 *
 * What a label says is data. It is stored, compared and shown, and never does
 * more than fill in a parcel.
 */
final class LabelIntake
{
    /** Photos can reach WhatsApp on the Mac late, so the last hour is looked at again. */
    private const LOOK_BACK_MINUTES = 60;

    /** The first time, and after a long stop: not last week's labels. */
    private const AT_MOST_HOURS = 14;

    /** Chats are read shortly before a check, for the labels that don't agree with the DMS. */
    private const CHATS_BEFORE_MINUTES = 45;

    private const CHATS = 40;

    /** Where to look from, and what in that time has been read already. */
    public function next(LabelEntrySetting $setting, CarbonImmutable $now): array
    {
        $from = $now->subHours(self::AT_MOST_HOURS);
        if ($setting->last_photo_at !== null) {
            $from = $from->max($setting->last_photo_at->toImmutable()->subMinutes(self::LOOK_BACK_MINUTES));
        }

        return [
            'on' => $setting->mode !== LabelEntrySetting::OFF,
            'from' => $from->getTimestamp(),
            'read_already' => LabelPhoto::where('company_id', $setting->company_id)
                ->where('posted_at', '>=', $from)->orderBy('posted_at')->pluck('photo_key')->all(),
            // Entered by hand anyway, so reading them would be for nothing.
            'skip_groups' => LabelClient::where('company_id', $setting->company_id)
                ->where('by_hand', true)->orderBy('chat_key')->pluck('chat_key')->all(),
            'ask_the_chats' => $this->chats($setting, $now),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $photos
     * @return array{photos: int, labels: int, known: int}
     */
    public function take(LabelEntrySetting $setting, array $photos, CarbonImmutable $now): array
    {
        $done = ['photos' => 0, 'labels' => 0, 'known' => 0];

        foreach ($photos as $given) {
            $key = trim((string) ($given['photo'] ?? ''));
            $chat = trim((string) ($given['group'] ?? ''));
            $posted = (int) ($given['posted_at'] ?? 0);
            if ($key === '' || $chat === '') {
                throw new InvalidArgumentException('Every photo needs its "photo" id and its "group" id.');
            }
            if ($posted > $now->getTimestamp() + 600 || $posted < $now->subDays(4)->getTimestamp()) {
                throw new InvalidArgumentException("\"posted_at\" of {$key} is not a time in the last days, in seconds.");
            }

            DB::transaction(function () use ($setting, $given, $key, $chat, $posted, &$done) {
                $company = $setting->company_id;
                if (LabelPhoto::where('company_id', $company)->where('photo_key', $key)->exists()) {
                    $done['known']++;

                    return;
                }
                $client = LabelClient::firstOrCreate(['company_id' => $company, 'chat_key' => $chat],
                    ['chat_name' => mb_substr(trim((string) ($given['group_name'] ?? '')), 0, 200)]);
                $hash = trim((string) ($given['file_hash'] ?? '')) ?: null;
                // The same picture sent twice. Its labels are kept, marked as a repeat.
                $again = $hash !== null && LabelPhoto::where('company_id', $company)
                    ->where('file_hash', $hash)->where('labels', '>', 0)->exists();

                $labels = array_values(array_filter((array) ($given['labels'] ?? []), 'is_array'));
                $at = CarbonImmutable::createFromTimestamp($posted);
                $photo = LabelPhoto::create([
                    'company_id' => $company, 'label_client_id' => $client->id, 'photo_key' => $key,
                    'file_hash' => $hash, 'posted_at' => $at, 'labels' => count($labels),
                    'sent' => $this->sent($given['sent'] ?? null),
                ]);

                foreach ($labels as $i => $label) {
                    $reading = Reading::from($label);
                    LabelParcel::create([
                        'company_id' => $company, 'label_client_id' => $client->id, 'label_photo_id' => $photo->id,
                        'bag' => $i + 1, 'posted_at' => $at, 'label' => $label,
                        'customer_name' => $reading->name ?: null,
                        'phone' => $reading->phones[0] ?? null, 'second_phone' => $reading->phones[1] ?? null,
                        'address' => $reading->address ?: null,
                        'state' => $again ? LabelParcel::REPEAT : LabelParcel::FRESH,
                        'reason' => $again ? 'The same photo was posted before.' : null,
                    ]);
                }

                if ($setting->last_photo_at === null || $at->gt($setting->last_photo_at)) {
                    $setting->last_photo_at = $at;
                    $setting->save();
                }
                $done['photos']++;
                $done['labels'] += count($labels);
            });
        }

        return $done;
    }

    /** @return list<array<string, mixed>> labels to find in the chats, once before each check */
    private function chats(LabelEntrySetting $setting, CarbonImmutable $now): array
    {
        if ($setting->mode === LabelEntrySetting::OFF
            || ! LabelReport::near($now->setTimezone($setting->company->timezoneName()), self::CHATS_BEFORE_MINUTES)) {
            return [];
        }

        return LabelParcel::with(['client', 'photo'])->where('company_id', $setting->company_id)
            ->where('posted_at', '>=', $now->subHours(36))->where('state', '!=', LabelParcel::REPEAT)
            ->orderByDesc('posted_at')->get()
            ->filter(fn (LabelParcel $r) => in_array($r->inDms(), ['missing', 'differs'], true)
                && ($r->chat === null || CarbonImmutable::parse($r->chat['at'])->lt($now->subMinutes(self::CHATS_BEFORE_MINUTES + 15))))
            ->take(self::CHATS)->map(fn (LabelParcel $r) => [
                'label' => $r->id, 'group' => $r->client->chat_key, 'photo' => $r->photo?->photo_key,
                'posted_at' => $r->posted_at->getTimestamp(), 'name' => $r->customer_name, 'phones' => $r->phones(),
            ])->values()->all();
    }

    /**
     * What the clients wrote about labels handed in before. Facts only: the
     * words themselves are not taken.
     *
     * @param  list<array<string, mixed>>  $notes
     */
    public function takeNotes(LabelEntrySetting $setting, array $notes, CarbonImmutable $now): int
    {
        $kept = 0;
        foreach ($notes as $note) {
            $row = LabelParcel::where('company_id', $setting->company_id)->whereKey((string) ($note['label'] ?? ''))->first();
            if ($row === null) {
                throw new InvalidArgumentException('Give the "label" as labels_to_read gave it.');
            }
            $cod = $note['cod'] ?? null;
            $phone = preg_replace('/\D+/', '', (string) ($note['phone'] ?? ''));
            $row->update(['chat' => [
                'cod' => is_numeric($cod) && $cod >= 0 && $cod <= 500_000 ? (int) round((float) $cod) : null,
                'phone' => preg_match('/^9[678]\d{8}$/', (string) $phone) ? $phone : null,
                'new' => ($note['new_parcel'] ?? false) === true,
                'at' => $now->toIso8601String(),
            ]]);
            $kept++;
        }

        return $kept;
    }

    /** @return array<string, bool>|null yes and no only, whatever was handed in */
    private function sent(mixed $given): ?array
    {
        if (! is_array($given)) {
            return null;
        }
        $sent = [];
        foreach (['by_staff', 'reply', 'seen_before', 'words_near'] as $what) {
            $sent[$what] = ($given[$what] ?? false) === true;
        }

        return $sent;
    }
}
