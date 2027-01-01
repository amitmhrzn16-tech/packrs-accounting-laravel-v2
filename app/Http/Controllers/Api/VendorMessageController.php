<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DmsVendorAccount;
use App\Models\VendorChat;
use App\Models\VendorMessage;
use App\Models\VendorMessageSettings;
use App\Services\VendorMessages\EveningCount;
use App\Services\VendorMessages\Inbox;
use App\Services\VendorMessages\MessageRefused;
use App\Services\VendorMessages\Notices;
use App\Services\VendorMessages\Outbox;
use App\Services\VendorMessages\ReplyBook;
use App\Services\VendorMessages\VendorPhones;
use App\Support\PhoneNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The settings card for messages to vendors, and the address WhatChimp posts to.
 *
 * Company admins only, reads included: it lists what vendors wrote.
 */
class VendorMessageController extends Controller
{
    public function __construct(private readonly Outbox $outbox) {}

    public function show(Request $request, string $companyId): JsonResponse
    {
        $this->admin($request, $companyId);

        return response()->json($this->payload($this->settings($companyId)));
    }

    /** A key that is left out or blank stays as it is. */
    public function update(Request $request, string $companyId): JsonResponse
    {
        $this->admin($request, $companyId);

        $data = $request->validate([
            'mode' => ['sometimes', Rule::in([VendorMessageSettings::PRACTICE, VendorMessageSettings::TEST, VendorMessageSettings::LIVE])],
            'replies_on' => ['sometimes', 'boolean'],
            'day_on' => ['sometimes', 'boolean'],
            'paid_on' => ['sometimes', 'boolean'],
            'day_hour' => ['sometimes', 'integer', 'between:19,20'],
            'send_by' => ['sometimes', Rule::in([VendorMessageSettings::BOTH, VendorMessageSettings::SMS_ONLY])],
            'whatchimp_token' => ['sometimes', 'nullable', 'string', 'max:255'],
            'whatchimp_phone_number_id' => ['sometimes', 'nullable', 'regex:/^\d{6,30}$/'],
            'aakash_token' => ['sometimes', 'nullable', 'string', 'max:255'],
            'test_phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'whatsapp_daily_limit' => ['sometimes', 'integer', 'between:0,2000'],
            'sms_daily_limit' => ['sometimes', 'integer', 'between:0,2000'],
            'facts' => ['sometimes', 'array:'.implode(',', array_keys(VendorMessageSettings::FACTS))],
            'facts.*' => ['nullable', 'string', 'max:200'],
        ], [
            'whatchimp_phone_number_id.regex' => 'The phone number ID is a long number, not the phone number itself.',
        ]);

        foreach (['test_phone', 'facts.phone', 'facts.whatsapp'] as $field) {
            $typed = data_get($data, $field);
            if (blank($typed)) {
                continue;
            }
            $phone = PhoneNormalizer::canonical($typed);
            if ($phone === null) {
                return response()->json(['message' => "\"{$typed}\" is not a Nepali mobile number."], 422);
            }
            data_set($data, $field, $phone);
        }
        foreach (['whatchimp_token', 'aakash_token'] as $key) {
            if (blank($data[$key] ?? null)) {
                unset($data[$key]);
            }
        }

        $settings = $this->settings($companyId);
        if (isset($data['facts'])) {
            $data['facts'] = array_map(fn ($v) => (string) $v, $data['facts']) + ($settings->facts ?? []);
        }
        $settings->fill($data);

        // Payments made while this was off, or while nothing left the server, are history.
        if ($settings->isDirty(['paid_on', 'mode'])) {
            $settings->paid_since = now();
        }
        if ($settings->mode === VendorMessageSettings::LIVE && $settings->isDirty(['mode', 'replies_on', 'day_on', 'paid_on', 'send_by'])) {
            $missing = $this->missing($settings);
            if ($missing !== []) {
                return response()->json(['message' => implode(' ', $missing), 'problems' => $missing], 422);
            }
        }
        $settings->fill(['last_problem' => null])->save();

        return response()->json($this->payload($settings));
    }

    /** Do the keys work? Reads only: sends nothing. */
    public function check(Request $request, string $companyId): JsonResponse
    {
        $this->admin($request, $companyId);
        $s = $this->settings($companyId);
        $found = ['templates' => null, 'sms_left' => null, 'problems' => []];

        try {
            $templates = $this->outbox->whatChimp($s)->templates();
            foreach ([Notices::DAY_TEMPLATE, Notices::PAID_TEMPLATE] as $name) {
                $found['templates'][$name] = $templates[$name] ?? 'not made yet';
            }
        } catch (MessageRefused $e) {
            $found['problems'][] = $e->getMessage();
        }
        try {
            $found['sms_left'] = $this->outbox->aakash($s)->credit();
        } catch (MessageRefused $e) {
            $found['problems'][] = $e->getMessage();
        }

        return response()->json($found);
    }

    /** Read the vendors' numbers from the DMS now. */
    public function phones(Request $request, string $companyId, VendorPhones $phones): JsonResponse
    {
        $this->admin($request, $companyId);
        set_time_limit(600);
        try {
            $done = $phones->sync($companyId);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($done + $this->payload($this->settings($companyId)));
    }

    /** What would the bot say to this vendor? Sends nothing and saves nothing. */
    public function try(Request $request, string $companyId, ReplyBook $book): JsonResponse
    {
        $this->admin($request, $companyId);
        $data = $request->validate(['message' => ['required', 'string', 'max:1000'], 'vendor_name' => ['required', 'string', 'max:255']]);
        $vendor = DmsVendorAccount::where('company_id', $companyId)->where('vendor_name', $data['vendor_name'])->first();
        if ($vendor === null) {
            return response()->json(['message' => 'Write the vendor name as it is in the DMS.'], 422);
        }

        return response()->json($book->answer($this->settings($companyId), $data['message'], $vendor));
    }

    /** One made-up message to the test phone. WhatsApp only arrives if that phone wrote to the number today. */
    public function test(Request $request, string $companyId): JsonResponse
    {
        $this->admin($request, $companyId);
        $data = $request->validate(['channel' => ['required', Rule::in([VendorMessage::SMS, VendorMessage::WHATSAPP])]]);
        $s = $this->settings($companyId);
        if ($s->mode !== VendorMessageSettings::TEST || blank($s->test_phone)) {
            return response()->json(['message' => 'Pick Test mode and save your own number as the test phone first.'], 422);
        }

        $link = $s->fact('whatsapp') === '' ? '' : " Details: wa.me/977{$s->fact('whatsapp')}?text=REPORT";
        try {
            $sent = $this->outbox->test($s, $data['channel'], "Packrs: this is a test. 12 new, 20 delivered, COD Rs 1,000.{$link}");
        } catch (MessageRefused $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $sent->status === VendorMessage::SENT
            ? response()->json($this->payload($s))
            : response()->json(['message' => $sent->note ?: 'It was not sent.'], 422);
    }

    /** The team has dealt with it. */
    public function done(Request $request, string $companyId, string $chatId): JsonResponse
    {
        $this->admin($request, $companyId);
        VendorChat::where('company_id', $companyId)->findOrFail($chatId)
            ->update(['needs_person_at' => null, 'needs_person_why' => null, 'staff_at' => now()]);

        return response()->json($this->payload($this->settings($companyId)));
    }

    /**
     * POST /api/vendor-messages/whatchimp/{secret}/{way}
     *
     * WhatChimp documents no signature, so the secret in the address is what
     * proves it is them, as with NCM. Always 200 once the secret fits: posting
     * the same thing again would not make it readable.
     */
    public function webhook(Request $request, string $secret, string $way, Inbox $inbox): JsonResponse
    {
        $s = strlen($secret) === 40 ? VendorMessageSettings::where('webhook_secret_hash', hash('sha256', $secret))->first() : null;
        if ($s === null || ! hash_equals((string) $s->webhook_secret, $secret)) {
            return response()->json(['message' => 'Unknown address.'], 401);
        }
        $inbox->received($s, $request->all(), fromTeam: $way === 'out');

        return response()->json(['ok' => true]);
    }

    private function admin(Request $request, string $companyId): void
    {
        $user = $request->user();
        abort_unless(
            $user->isSuperAdmin() || $user->companyRole($companyId) === 'company_admin',
            403, 'Only a company admin can see or change vendor messages.',
        );
    }

    private function settings(string $companyId): VendorMessageSettings
    {
        return VendorMessageSettings::firstOrCreate(['company_id' => $companyId], ['webhook_secret' => Str::random(40)])->refresh();
    }

    /** @return list<string> */
    private function missing(VendorMessageSettings $s): array
    {
        $notices = $s->day_on || $s->paid_on;

        return array_values(array_filter([
            ($s->replies_on || ($notices && $s->send_by === VendorMessageSettings::BOTH)) && ! $s->hasWhatChimp()
                ? 'Save the WhatChimp key first. An older key needs the phone number ID too.' : null,
            $s->replies_on && $s->webhook_last_at === null
                ? 'No message has come in from WhatChimp yet. Put the web address into WhatChimp, then write to the number once.' : null,
            // Two counts: the first only says what there was already.
            $s->day_on ? $this->uncounted($s) : null,
            $notices && blank($s->aakash_token) ? 'Save the Aakash key first.' : null,
            ($notices || $s->replies_on) && ! DmsVendorAccount::where('company_id', $s->company_id)->whereNotNull('phone')->exists()
                ? 'Read the vendor numbers from the DMS first.' : null,
        ]));
    }

    /** Why the evening report has no figures to send: NCM's deliveries and prepaid parcels are only in the evening count. */
    private function uncounted(VendorMessageSettings $s): ?string
    {
        $yesterday = EveningCount::daysBefore($s->company->now()->toDateString(), 1);

        return match (true) {
            $s->count_problem !== null => $s->count_problem,
            $s->count_before_on === null || $s->counted_on?->toDateString() < $yesterday => 'The evening report needs two evening counts first, with NCM\'s deliveries in them. Leave it switched on in Practice for two evenings.',
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function payload(VendorMessageSettings $s): array
    {
        $day = $s->company->now()->startOfDay()->utc();
        $out = VendorMessage::where('company_id', $s->company_id)->where('direction', 'out')->where('created_at', '>=', $day);
        $vendors = DmsVendorAccount::where('company_id', $s->company_id)->where('is_active', true);

        return $s->only([
            'mode', 'replies_on', 'day_on', 'paid_on', 'day_hour', 'send_by', 'whatchimp_phone_number_id', 'test_phone',
            'whatsapp_daily_limit', 'sms_daily_limit', 'webhook_last_at', 'webhook_unread', 'last_problem', 'counted_at',
        ]) + [
            'count_problem' => $s->day_on ? $this->uncounted($s) : null,
            'has_whatchimp_token' => filled($s->getRawOriginal('whatchimp_token')),
            'has_aakash_token' => filled($s->getRawOriginal('aakash_token')),
            'facts' => collect(VendorMessageSettings::FACTS)->map(fn ($_, $name) => $s->fact($name)),
            'webhook_in' => url("/api/vendor-messages/whatchimp/{$s->webhook_secret}/in"),
            'webhook_out' => url("/api/vendor-messages/whatchimp/{$s->webhook_secret}/out"),
            'timezone' => $s->company->timezoneName(),
            'vendors' => (clone $vendors)->count(),
            'vendors_with_phone' => (clone $vendors)->whereNotNull('phone')->count(),
            'today' => [
                'whatsapp' => (clone $out)->where('channel', VendorMessage::WHATSAPP)->whereIn('status', ['sent', 'delivered', 'read'])->count(),
                'sms' => (clone $out)->where('channel', VendorMessage::SMS)->where('status', 'sent')->count(),
                'held' => (clone $out)->where('status', VendorMessage::HELD)->count(),
                'failed' => (clone $out)->where('status', VendorMessage::FAILED)->count(),
            ],
            'needs_person' => VendorChat::where('company_id', $s->company_id)->whereNotNull('needs_person_at')
                ->orderBy('needs_person_at')->limit(50)->get(['id', 'phone', 'vendor_name', 'needs_person_at', 'needs_person_why']),
            'recent' => VendorMessage::where('company_id', $s->company_id)->latest()->limit(20)
                ->get(['id', 'vendor_name', 'direction', 'channel', 'kind', 'status', 'body', 'note', 'created_at']),
        ];
    }
}
