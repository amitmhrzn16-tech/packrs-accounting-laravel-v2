<?php

namespace App\Services\VendorMessages;

use App\Models\DmsVendorAccount;
use App\Models\VendorChat;
use App\Models\VendorMessage;
use App\Models\VendorMessageSettings;
use App\Services\Pickups\PickupDay;
use App\Support\PhoneNormalizer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * What vendors write, and what the team answers them by hand.
 *
 * Anybody can write to the WhatsApp number. Only a number that is on a vendor's
 * DMS record is kept or answered here; everybody else is left to the team in
 * WhatChimp, and nothing about them is stored.
 *
 * WhatChimp says that it posts every message here, but not what the post looks
 * like, so read() looks for a phone and a text under the names such posts use.
 * One it can't read is noted by its field names, on the settings card.
 */
class Inbox
{
    /** The team gets this long to answer first. */
    public const TEAM_MINUTES = 2;

    /** After a hand-over the bot leaves the chat to the team this long. */
    private const LEAVE_TO_TEAM_HOURS = 12;

    /** A chat that needs more than this in a day needs a person. */
    private const MOST_REPLIES_A_DAY = 10;

    /** What it still answers while a person has the chat. */
    private const ALWAYS = ['stop', 'bot', 'track', 'day'];

    private const PHONE = ['phone_number', 'subscriber_phone', 'chat_id', 'wa_id', 'from', 'to', 'sender', 'phone', 'subscriber_id'];

    private const TEXT = ['message_content', 'user_message', 'message', 'text', 'body', 'content'];

    private const ID = ['wa_message_id', 'message_id', 'wamid'];

    public function __construct(private readonly Outbox $outbox, private readonly ReplyBook $book, private readonly PickupDay $pickups) {}

    /** @param array<string, mixed> $post */
    public function received(VendorMessageSettings $s, array $post, bool $fromTeam): void
    {
        if ($this->isEvent($post)) {
            // One address gets both ways there, so the event says which it is.
            $fromTeam = $post['type'] === 'message.outgoing';
            if (! $this->isMessage($post)) {
                return;
            }
            $read = $this->readEvent($post);
        } else {
            $read = $this->read($s, $post);
        }
        $s->update(['webhook_last_at' => now()] + ($read === null
            ? ['webhook_unread' => mb_substr(implode(', ', $this->names($post)), 0, 1000)]
            : []));
        if ($read === null) {
            return;
        }
        ['phone' => $phone, 'text' => $text, 'id' => $id] = $read;

        $vendors = $this->vendorsWith($s, $phone);
        if ($vendors->isEmpty()) {
            return;
        }
        $chat = VendorChat::firstOrCreate(
            ['company_id' => $s->company_id, 'phone' => $phone],
            ['vendor_name' => $vendors->first()->vendor_name],
        );

        if ($fromTeam) {
            $this->teamWrote($s, $chat, $text, $id);

            return;
        }

        // The same post twice, with or without an id.
        if ($id === null && ! Cache::add('vendor-messages.'.sha1("{$s->id}|{$phone}|{$text}"), 1, 60)) {
            return;
        }
        try {
            $message = VendorMessage::create([
                'company_id' => $s->company_id, 'phone' => $phone, 'vendor_name' => $chat->vendor_name, 'direction' => 'in',
                'channel' => VendorMessage::WHATSAPP, 'kind' => 'vendor',
                'status' => VendorMessage::WAITING, 'body' => mb_substr($text, 0, 4000), 'provider_id' => $id,
            ]);
        } catch (UniqueConstraintViolationException) {
            return;
        }
        $chat->update(['last_in_at' => now()] + (ReplyBook::isStart($text) ? ['stopped_at' => null] : []));

        // "Yes, morning" to this morning's question needs no other answer.
        $say = $this->pickups->heard($s->company, $vendors, $text);
        if ($say !== null) {
            $message->update(['status' => VendorMessage::ANSWERED]);
        }
        if (filled($say)) {
            try {
                $this->outbox->reply($s, $vendors->first(), $say.ReplyBook::SIGN);
            } catch (MessageRefused) {
                // The answer is written down. Only the thank-you is lost.
            }
        }
    }

    /** Answer whoever the team has not, once a minute. */
    public function run(VendorMessageSettings $s): void
    {
        $waiting = VendorMessage::where('company_id', $s->company_id)
            ->where('direction', 'in')->where('status', VendorMessage::WAITING)
            ->orderBy('created_at')->limit(300)->get()->groupBy('phone');

        foreach ($waiting as $phone => $messages) {
            $last = $messages->max('created_at');
            // People write one thought in three messages. Wait for the last.
            if ($last->gt(now()->subMinutes(self::TEAM_MINUTES))) {
                continue;
            }
            // Marked first, so a reply that fails half way isn't sent again.
            $answer = $s->replies_on && $last->gte(now()->subHours(Outbox::WINDOW_HOURS));
            VendorMessage::whereKey($messages->modelKeys())->update(['status' => $answer ? VendorMessage::ANSWERED : VendorMessage::LEFT]);
            if (! $answer) {
                continue;
            }

            $chat = VendorChat::where('company_id', $s->company_id)->where('phone', (string) $phone)->first();
            try {
                $chat && $this->answer($s, $chat, $messages->pluck('body')->filter()->implode("\n"));
            } catch (MessageRefused $e) {
                $chat->handOver('The automatic reply could not be sent. '.$e->getMessage());
            }
        }
    }

    private function answer(VendorMessageSettings $s, VendorChat $chat, string $text): void
    {
        $vendors = $this->vendorsWith($s, $chat->phone);
        if ($vendors->isEmpty()) {
            return;
        }
        $vendor = $vendors->first();

        if (ReplyBook::isStart($text)) {
            $this->outbox->reply($s, $vendor, 'Huncha, daily hisab ra payment ko message feri aaucha.'.ReplyBook::SIGN);

            return;
        }

        // One owner with two shops: say which shop each figure is for.
        $answer = $this->book->answer($s, $text, $vendor);
        if ($answer['intent'] === 'day') {
            foreach ($vendors->skip(1) as $other) {
                $answer['text'] = str_replace(ReplyBook::SIGN, '', $answer['text'])."\n\n".$this->book->answer($s, $text, $other)['text'];
            }
        } elseif ($vendors->count() > 1 && in_array($answer['intent'], ['track', 'cod'], true)) {
            $answer['text'] = null;
            $answer['person'] = 'This number is on '.$vendors->count().' vendors, so the automatic reply does not know which one is meant.';
        }

        if ($answer['intent'] === 'stop') {
            $chat->update(['stopped_at' => now()]);
        }
        $withTeam = $chat->needs_person_at?->gt(now()->subHours(self::LEAVE_TO_TEAM_HOURS)) ?? false;
        if ($answer['person'] !== null) {
            $chat->handOver($answer['person']);
        }
        if ($answer['text'] === null || ($withTeam && ! in_array($answer['intent'], self::ALWAYS, true))) {
            return;
        }

        $today = VendorMessage::where('company_id', $s->company_id)->where('phone', $chat->phone)
            ->where('direction', 'out')->where('kind', 'reply')->where('created_at', '>=', now()->subDay())->count();
        if ($today >= self::MOST_REPLIES_A_DAY) {
            $chat->handOver("Has had {$today} automatic replies in a day.");

            return;
        }

        $sent = $this->outbox->reply($s, $vendor, $answer['text']);
        if ($sent->status === VendorMessage::FAILED) {
            $chat->handOver('The automatic reply could not be sent. '.$sent->note);
        }
    }

    /** WhatChimp reports our own messages too. Only the team's change who has the chat. */
    private function teamWrote(VendorMessageSettings $s, VendorChat $chat, string $text, ?string $id): void
    {
        $ours = VendorMessage::where('company_id', $s->company_id)->where('phone', $chat->phone)
            ->where('direction', 'out')->where('created_at', '>=', now()->subMinutes(10))
            ->get()
            ->contains(fn (VendorMessage $m) => ($id !== null && $m->provider_id === $id)
                || trim((string) $m->body) === trim($text)
                // A template is reported by its name or its blanks, not as the vendor sees it.
                || ($m->kind === 'notice' && $m->created_at->gte(now()->subMinutes(2))));
        if ($ours) {
            return;
        }

        $chat->update(['staff_at' => now(), 'needs_person_at' => null, 'needs_person_why' => null]);
        VendorMessage::where('company_id', $s->company_id)->where('phone', $chat->phone)
            ->where('direction', 'in')->where('status', VendorMessage::WAITING)
            ->update(['status' => VendorMessage::LEFT, 'note' => 'The team answered.']);
    }

    /** @return Collection<int, DmsVendorAccount> */
    private function vendorsWith(VendorMessageSettings $s, string $phone): Collection
    {
        return DmsVendorAccount::where('company_id', $s->company_id)->where('is_active', true)->where('phone', $phone)
            ->orderBy('vendor_name')->get()
            ->filter(fn (DmsVendorAccount $v) => $this->outbox->phone($s, $v) !== null)->values();
    }

    /** WhatChimp's newer webhooks name what happened, and are documented. */
    private function isEvent(array $post): bool
    {
        return is_string($post['type'] ?? null) && is_string($post['id'] ?? null) && str_starts_with($post['id'], 'evt_') && is_array($post['data'] ?? null);
    }

    /** A WhatsApp message a vendor wrote, or one a person of the team did. Not a test, a receipt, a bot's or our own. */
    private function isMessage(array $post): bool
    {
        if (($post['test'] ?? false) || ($post['data_test'] ?? false) || data_get($post, 'channel.type') !== 'whatsapp') {
            return false;
        }

        return $post['type'] === 'message.incoming'
            || ($post['type'] === 'message.outgoing' && in_array(data_get($post, 'actor.type'), ['person', 'business_app'], true));
    }

    /** @return array{phone: string, text: string, id: ?string}|null null when WhatsApp gave no number */
    private function readEvent(array $post): ?array
    {
        $phone = PhoneNormalizer::canonical((string) (data_get($post, 'contact.phone') ?? ''));
        $id = data_get($post, 'data.message.id');

        return $phone === null ? null : [
            'phone' => $phone, 'text' => trim((string) (data_get($post, 'data.message.text') ?? '')),
            'id' => is_string($id) && $id !== '' ? mb_substr($id, 0, 250) : null,
        ];
    }

    /** @return array{phone: string, text: string, id: ?string}|null */
    private function read(VendorMessageSettings $s, array $post): ?array
    {
        $phone = null;
        foreach ($this->find($post, self::PHONE) as $value) {
            // "9779841234567-104" and "+977 984…" are both a phone; a bare row number isn't.
            $found = PhoneNormalizer::canonical(explode('-', $value)[0]);
            // Our own number is on every post as well.
            if ($found !== null && $found !== $s->fact('whatsapp')) {
                $phone = $found;
                break;
            }
        }
        if ($phone === null) {
            return null;
        }
        $id = $this->find($post, self::ID)[0] ?? null;

        // No text is a photo or a voice note, which a person has to look at.
        return ['phone' => $phone, 'text' => $this->find($post, self::TEXT)[0] ?? '', 'id' => $id === null ? null : mb_substr($id, 0, 250)];
    }

    /** @return list<string> filled-in values under any of these names, in the order of the names, at any depth */
    private function find(array $post, array $names): array
    {
        $found = array_fill_keys($names, []);
        $walk = function (array $level) use (&$walk, &$found) {
            foreach ($level as $key => $value) {
                if (is_string($value) && str_starts_with(ltrim($value), '{')) {
                    $value = json_decode($value, true) ?? $value; // a JSON text inside the post
                }
                if (is_array($value)) {
                    $walk($value);
                } elseif (isset($found[$key]) && is_scalar($value) && trim((string) $value) !== '') {
                    $found[$key][] = trim((string) $value);
                }
            }
        };
        $walk($post);

        return array_merge(...array_values($found));
    }

    /** @return list<string> */
    private function names(array $post, string $under = ''): array
    {
        $names = [];
        foreach ($post as $key => $value) {
            array_push($names, ...(is_array($value) ? $this->names($value, "{$under}{$key}.") : ["{$under}{$key}"]));
        }

        return array_slice($names, 0, 60);
    }
}
