<?php

namespace App\Services\VendorMessages;

use App\Models\Company;
use App\Models\DmsVendorAccount;
use App\Models\VendorChat;
use App\Models\VendorMessage;
use App\Models\VendorMessageSettings;
use App\Models\VendorNotice;
use App\Services\Dms\VendorName;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Follow-ups to vendors that stopped or send less. The marketing site decides who
 * is asked and when; the words, the vendor's number, "stop", the day's limit and
 * Practice/Test/Live are decided here, by the one Outbox every message leaves by.
 *
 * These are marketing messages to WhatsApp, so marketing has to say when and how
 * the vendor agreed to them. Without that nothing goes.
 */
class FollowUps
{
    /** What a vendor can be written, under the names WhatsApp approved. {{1}} is the shop. */
    public const WORDS = [
        'packrs_vendor_less' => 'Namaste {{1}}, this is Packrs Courier. You sent fewer parcels with us this month than the month before. If something is not right with pickup, delivery or COD, reply here and our team will look at it with you. Reply STOP to get no more of these.',
        'packrs_vendor_back' => 'Namaste {{1}}, this is Packrs Courier. We have not had a parcel from you for a while. If something went wrong, reply here and our team will call you. To send again, reply PICKUP. Reply STOP to get no more of these.',
        'packrs_vendor_last' => 'Namaste {{1}}, this is Packrs Courier. This is our last message about this. Whenever you need a delivery again, reply PICKUP and we will come. Reply STOP to get no more of these.',
    ];

    /** How a vendor may have agreed. */
    public const AGREED = ['phone', 'whatsapp', 'in person', 'form'];

    /** On the company's clock. */
    private const FROM_HOUR = 10;

    private const UNTIL_HOUR = 18;

    /** What became of a message is asked of WhatChimp this many at a time. */
    private const CHECK = 20;

    public function __construct(private readonly Outbox $outbox) {}

    /**
     * Could one go out now, and who said stop? Reads only.
     *
     * @return array{mode: string, problems: list<string>, words: array<string, string>, templates: array<string, string>, stopped: list<string>}
     */
    public function setup(Company $company): array
    {
        $s = VendorMessageSettings::where('company_id', $company->id)->first();
        if ($s === null) {
            return ['mode' => VendorMessageSettings::PRACTICE, 'problems' => ['Messages to vendors are not set up in accounting yet.'], 'words' => self::WORDS, 'templates' => [], 'stopped' => []];
        }
        [$templates, $problem] = $this->templates($s);

        return [
            'mode' => $s->mode,
            'problems' => array_values(array_filter([
                $problem,
                $problem === null && array_diff_key(self::WORDS, array_filter($templates, fn (string $state) => $state === 'approved')) !== []
                    ? 'WhatsApp has not approved all the follow-up messages yet.' : null,
                DmsVendorAccount::where('company_id', $company->id)->whereNotNull('phone')->exists() ? null : 'The vendors\' numbers have not been read from the DMS yet.',
            ])),
            'words' => self::WORDS,
            'templates' => $templates,
            'stopped' => $this->stopped($company->id),
        ];
    }

    /**
     * One follow-up to one vendor, once for each ref.
     *
     * @param  array{ref: string, vendor: string, template: string, agreed_on: string, agreed_how: string}  $ask
     * @return array{status: string, note: ?string}
     */
    public function send(Company $company, array $ask): array
    {
        $s = VendorMessageSettings::where('company_id', $company->id)->first();
        $hour = $company->now()->hour;
        if ($s === null || $hour < self::FROM_HOUR || $hour >= self::UNTIL_HOUR) {
            // Nothing is written down, so the same ref may come again at a better time.
            return ['status' => 'later', 'note' => $s === null ? 'Messages to vendors are not set up in accounting yet.' : 'Follow-ups go out between 10 AM and 6 PM.'];
        }
        $vendor = $this->vendor($company->id, $ask['vendor']);
        try {
            $notice = VendorNotice::create([
                'company_id' => $company->id, 'kind' => VendorNotice::FOLLOW_UP, 'about' => $ask['ref'], 'vendor_ref' => (string) $vendor?->id,
                'vendor_name' => mb_substr($ask['vendor'], 0, 255), 'status' => VendorNotice::FAILED, 'note' => 'Stopped while sending. Not tried again.',
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->became(VendorNotice::where('company_id', $company->id)->where('kind', VendorNotice::FOLLOW_UP)->where('about', $ask['ref'])->with('message')->firstOrFail());
        }
        if ($vendor === null) {
            $notice->update(['status' => VendorNotice::SKIPPED, 'note' => 'The name is not exactly one vendor in the DMS.']);

            return $this->became($notice);
        }

        $shop = mb_substr(trim((string) preg_replace('/\s+/', ' ', $vendor->vendor_name)), 0, 60) ?: '-';
        try {
            $message = $this->outbox->notice($s, $vendor, $ask['template'], [$shop], str_replace('{{1}}', $shop, self::WORDS[$ask['template']]));
            $notice->update([
                'status' => $message->went() ? VendorNotice::SENT : VendorNotice::FAILED, 'message_id' => $message->id,
                'note' => $message->note ?? "Agreed by {$ask['agreed_how']}, {$ask['agreed_on']}.",
            ]);
        } catch (MessageRefused $e) {
            $notice->update(['note' => mb_substr($e->getMessage(), 0, 250)]);
        }

        return $this->became($notice->refresh());
    }

    /**
     * What became of them: marketing asks with its own refs.
     *
     * @param  list<string>  $refs
     * @return array<string, array{status: string, note: ?string}>
     */
    public function results(Company $company, array $refs): array
    {
        $notices = VendorNotice::where('company_id', $company->id)->where('kind', VendorNotice::FOLLOW_UP)->whereIn('about', $refs)->with('message')->get();
        $s = VendorMessageSettings::where('company_id', $company->id)->first();
        if ($s?->hasWhatChimp()) {
            $open = $notices->pluck('message')->filter(fn (?VendorMessage $m) => $m?->status === VendorMessage::SENT && $m->provider_id !== null
                && ($m->checked_at === null || $m->checked_at->lte(now()->subMinutes(30))))->take(self::CHECK);
            foreach ($open as $message) {
                try {
                    $became = $this->outbox->whatChimp($s)->status($message->phone, $message->provider_id);
                } catch (MessageRefused) {
                    break;
                }
                if (in_array($became['status'] ?? '', [VendorMessage::DELIVERED, VendorMessage::READ, VendorMessage::FAILED], true)) {
                    $message->fill(['status' => $became['status'], 'note' => mb_substr($became['why'], 0, 250) ?: null]);
                }
                $message->fill(['checked_at' => now()])->save();
            }
        }

        return $notices->mapWithKeys(fn (VendorNotice $n) => [$n->about => $this->became($n)])->all();
    }

    /** @return array{status: string, note: ?string} sent, delivered, read, held, skipped or failed */
    private function became(VendorNotice $notice): array
    {
        $message = $notice->message;

        return ['status' => $message?->status === VendorMessage::SENDING || $message === null ? $notice->status : $message->status, 'note' => $message?->note ?? $notice->note];
    }

    /** Two DMS accounts of one shop with one number are one vendor. Two numbers are not, and nobody guesses. */
    private function vendor(string $companyId, string $name): ?DmsVendorAccount
    {
        $same = DmsVendorAccount::where('company_id', $companyId)->where('is_active', true)->get()->filter(fn (DmsVendorAccount $v) => VendorName::same($v->vendor_name, $name));
        $phones = $same->pluck('phone')->filter()->unique();

        return $same->count() === 1 || $phones->count() === 1 ? ($same->firstWhere('phone', $phones->first()) ?? $same->first()) : null;
    }

    /** @return list<string> the shops whose number said stop */
    private function stopped(string $companyId): array
    {
        $phones = VendorChat::where('company_id', $companyId)->whereNotNull('stopped_at')->pluck('phone');

        return DmsVendorAccount::where('company_id', $companyId)->whereIn('phone', $phones)->pluck('vendor_name')->map(fn (string $n) => VendorName::withoutBranch($n))->unique()->values()->all();
    }

    /** @return array{array<string, string>, ?string} each message's state at WhatsApp, and why it isn't known */
    private function templates(VendorMessageSettings $s): array
    {
        if (! $s->hasWhatChimp()) {
            return [[], 'WhatChimp\'s key is not saved in accounting yet.'];
        }

        return Cache::remember("follow-ups.templates.{$s->id}.".Str::substr(sha1((string) $s->updated_at), 0, 8), now()->addMinutes(30), function () use ($s) {
            try {
                $all = $this->outbox->whatChimp($s)->templates();
            } catch (MessageRefused $e) {
                return [[], $e->getMessage()];
            }

            return [collect(self::WORDS)->map(fn ($_, string $name) => $all[$name] ?? 'not made yet')->all(), null];
        });
    }
}
