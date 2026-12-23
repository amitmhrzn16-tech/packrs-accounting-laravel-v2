<?php

namespace App\Services\VendorMessages;

use App\Models\CodCashout;
use App\Models\DmsRiderAssignment;
use App\Models\DmsVendorAccount;
use App\Models\VendorMessage;
use App\Models\VendorMessageSettings;
use App\Models\VendorNotice;
use App\Services\Dms\VendorName;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * The two messages a vendor gets without asking:
 *
 *   day   one summary in the evening: parcels taken in, delivered, the COD, and
 *         how many wait for the vendor's answer, and which haven't moved for
 *         two days. One message instead of one per
 *         pickup, delivery and problem, because each message costs money.
 *   paid  a COD cash-out that was completed.
 *
 * WhatsApp first and an SMS to whoever it misses, or SMS only.
 */
class Notices
{
    public const DAY_TEMPLATE = 'packrs_vendor_day';

    public const PAID_TEMPLATE = 'packrs_vendor_paid';

    /** On the company's clock. Nobody is messaged early or late. */
    private const FROM_HOUR = 9;

    private const UNTIL_HOUR = 21;

    /** A WhatsApp message that hasn't arrived by then is followed by an SMS. */
    private const GIVE_WHATSAPP_MINUTES = 45;

    /** The DMS is read hourly. Older than this and "today" is a guess. */
    private const FRESH_HOURS = 2;

    /** Time to correct an amount before the vendor reads it. */
    private const PAID_WAIT_MINUTES = 10;

    private const PER_RUN = 40;

    /** Late parcels named in the report. REPORT lists the rest. */
    private const LATE_NAMED = 5;

    /** WhatChimp has failed in this run, so the rest goes by SMS. */
    private bool $whatsAppDown = false;

    public function __construct(private readonly Outbox $outbox, private readonly VendorDay $day) {}

    public function run(VendorMessageSettings $s): void
    {
        $now = $s->company->now();
        if ($now->hour < self::FROM_HOUR || $now->hour >= self::UNTIL_HOUR) {
            return;
        }

        $this->whatsAppDown = false;
        try {
            if ($s->paid_on) {
                $this->paid($s);
            }
            if ($s->day_on && $now->hour >= $s->day_hour) {
                $this->day($s, $now);
            }
            $this->followUp($s);
        } catch (MessageRefused) {
            // The SMS account is the trouble, and the settings card says what it
            // is. Stop here: the next message would fail the same way.
        }
    }

    private function day(VendorMessageSettings $s, CarbonInterface $now): void
    {
        $fresh = DmsRiderAssignment::where('company_id', $s->company_id)
            ->where('last_seen_at', '>=', now()->subHours(self::FRESH_HOURS))->exists();
        if (! $fresh) {
            return;
        }

        $today = $now->toDateString();
        $told = VendorNotice::where('company_id', $s->company_id)->where('kind', VendorNotice::DAY)
            ->where('about', $today)->pluck('vendor_ref')->flip();

        foreach ($this->day->vendors($s->company_id, $today)->reject(fn ($v) => $told->has($v->id))->take(self::PER_RUN) as $vendor) {
            $d = $this->day->summary($vendor, $today);
            $notice = $this->claim($s, VendorNotice::DAY, $today, $vendor, $vendor->id);
            if ($notice === null) {
                continue;
            }
            if (! $d['news']) {
                $notice->update(['status' => VendorNotice::SKIPPED, 'note' => 'Nothing new today.']);

                continue;
            }
            $this->send($s, $vendor, $notice, self::DAY_TEMPLATE, $this->dayVariables($vendor, $d, $now), $this->daySms($s, $vendor, $d, $now));
        }
    }

    private function paid(VendorMessageSettings $s): void
    {
        if ($s->paid_since === null) {
            return;
        }
        // An approval writes approved_at and leaves updated_at alone.
        $paidOut = CodCashout::where('company_id', $s->company_id)->where('status', 'completed')
            ->where(fn ($q) => $q->whereBetween('approved_at', [$s->paid_since, now()->subMinutes(self::PAID_WAIT_MINUTES)])
                ->orWhere(fn ($q) => $q->whereNull('approved_at')
                    ->whereBetween('created_at', [$s->paid_since, now()->subMinutes(self::PAID_WAIT_MINUTES)])))
            ->whereDateFrom('date', $s->company->now()->subDays(3)->toDateString())
            ->whereNotIn('id', VendorNotice::where('company_id', $s->company_id)->where('kind', VendorNotice::PAID)->select('about'))
            ->orderBy('created_at')->limit(self::PER_RUN)->get();
        if ($paidOut->isEmpty()) {
            return;
        }

        $vendors = DmsVendorAccount::where('company_id', $s->company_id)->where('is_active', true)->get();
        foreach ($paidOut as $cashout) {
            // Their money goes to them alone, so the name has to be theirs and only theirs.
            $match = $vendors->filter(fn (DmsVendorAccount $v) => VendorName::same($v->settlementName(), $cashout->vendor_name)
                || VendorName::same($v->vendor_name, $cashout->vendor_name));
            $vendor = $match->count() === 1 ? $match->first() : null;

            $notice = $this->claim($s, VendorNotice::PAID, $cashout->id, $vendor ?? new DmsVendorAccount(['vendor_name' => $cashout->vendor_name]));
            if ($notice === null) {
                continue;
            }
            $skip = match (true) {
                $vendor === null => 'The name on the cash-out is not exactly one vendor in the DMS.',
                $cashout->net_payable <= 0 => 'Nothing was paid out.',
                default => null,
            };
            if ($skip !== null) {
                $notice->update(['status' => VendorNotice::SKIPPED, 'note' => $skip]);

                continue;
            }
            $this->send($s, $vendor, $notice, self::PAID_TEMPLATE, $this->paidVariables($vendor, $cashout), $this->paidSms($s, $vendor, $cashout));
        }
    }

    /** Written before anything is sent: a crash, or a second run, can't tell anybody twice. */
    private function claim(VendorMessageSettings $s, string $kind, string $about, DmsVendorAccount $vendor, string $ref = ''): ?VendorNotice
    {
        try {
            return VendorNotice::create([
                'company_id' => $s->company_id, 'kind' => $kind, 'about' => $about, 'vendor_ref' => $ref,
                'vendor_name' => $vendor->vendor_name, 'status' => VendorNotice::FAILED, 'note' => 'Stopped while sending. Not tried again.',
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /** @param list<string> $variables */
    private function send(VendorMessageSettings $s, DmsVendorAccount $vendor, VendorNotice $notice, string $template, array $variables, string $smsText): void
    {
        $phone = $this->outbox->phone($s, $vendor);
        if ($phone === null || $this->outbox->stopped($s, $phone)) {
            $notice->update(['status' => VendorNotice::SKIPPED, 'note' => $phone === null ? 'No usable mobile number in the DMS.' : 'They asked for no more messages.']);

            return;
        }

        if ($s->send_by === VendorMessageSettings::BOTH && $s->hasWhatChimp() && ! $this->whatsAppDown) {
            try {
                $message = $this->outbox->notice($s, $vendor, $template, $variables, self::text($template, $variables));
                if ($message->went()) {
                    $notice->update(['status' => VendorNotice::SENT, 'note' => $message->note, 'message_id' => $message->id, 'sms_text' => $smsText]);

                    return;
                }
            } catch (MessageRefused) {
                $this->whatsAppDown = true;
            }
        }
        $this->sms($s, $vendor, $notice, $smsText);
    }

    private function sms(VendorMessageSettings $s, DmsVendorAccount $vendor, VendorNotice $notice, string $text): void
    {
        try {
            $sms = $this->outbox->sms($s, $vendor, $text);
        } catch (MessageRefused $e) {
            $notice->update(['status' => VendorNotice::FAILED, 'note' => mb_substr($e->getMessage(), 0, 250)]);
            throw $e;
        }
        $notice->update(['status' => $sms->went() ? VendorNotice::SMS : VendorNotice::FAILED, 'note' => $sms->note, 'sms_id' => $sms->id]);
    }

    /** WhatsApp messages that have not arrived. Not everybody has it, or has it switched on. */
    private function followUp(VendorMessageSettings $s): void
    {
        if (! $s->hasWhatChimp() || $this->whatsAppDown) {
            return;
        }
        $long = now()->subMinutes(self::GIVE_WHATSAPP_MINUTES);
        $open = VendorNotice::where('company_id', $s->company_id)
            ->where('status', VendorNotice::SENT)->whereNull('sms_id')->where('created_at', '>=', now()->subHours(12))
            ->whereHas('message', fn ($q) => $q->where('status', VendorMessage::SENT)->whereNotNull('provider_id')
                ->where('created_at', '<=', $long)
                ->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<=', $long)))
            ->with('message')->limit(self::PER_RUN)->get();

        foreach ($open as $notice) {
            $message = $notice->message;
            try {
                $became = $this->outbox->whatChimp($s)->status($message->phone, $message->provider_id);
            } catch (MessageRefused) {
                return;
            }
            $message->checked_at = now();
            if (in_array($became['status'] ?? '', ['delivered', 'read', 'failed'], true)) {
                $message->fill(['status' => $became['status'], 'note' => mb_substr($became['why'], 0, 250) ?: null]);
            }
            $message->save();
            // Not listed is not the same as not delivered: a second message on a guess costs money.
            if ($became === null || in_array($message->status, [VendorMessage::DELIVERED, VendorMessage::READ], true)) {
                continue;
            }

            // The number is read from the DMS record again, and must still be the one that was told.
            $vendor = $this->vendorOf($s, $notice, $message->phone);
            if ($vendor !== null) {
                $notice->update(['status' => VendorNotice::FAILED, 'note' => 'Stopped while sending. Not tried again.']);
                $this->sms($s, $vendor, $notice, (string) $notice->sms_text);
            }
        }
    }

    private function vendorOf(VendorMessageSettings $s, VendorNotice $notice, string $phone): ?DmsVendorAccount
    {
        return DmsVendorAccount::where('company_id', $s->company_id)->where('phone', $phone)->where('vendor_name', $notice->vendor_name)->first();
    }

    /** The template as the vendor sees it. These words and docs/vendor-messages.md must match what WhatsApp approved. */
    public static function text(string $template, array $v): string
    {
        return $template === self::DAY_TEMPLATE
            ? "Namaste {$v[0]}, your Packrs Courier report for {$v[1]}: new parcels {$v[2]}, delivered {$v[3]}, COD collected {$v[4]}. "
                ."Parcels waiting for your answer: {$v[5]}. No change for 2 days: {$v[6]}. Reply REPORT to see them all, or send a parcel number and what we should do. "
                .'Reply STOP to get no more reports.'
            : "Namaste {$v[0]}, Packrs Courier has paid your COD: {$v[1]} on {$v[2]}, settlement {$v[3]}. "
                .'If anything looks wrong, reply here. Reply STOP to get no more reports.';
    }

    /** @return list<string> */
    public function dayVariables(DmsVendorAccount $vendor, array $d, CarbonInterface $now): array
    {
        return self::blanks([$vendor->vendor_name, $now->format('j M'), (string) $d['entered'], (string) $d['delivered'], 'Rs '.number_format($d['cod']), (string) $d['decide']->count(), self::lateNames($d['late'])], 400);
    }

    /** The first five by name. Silence would read as "none", so a day without the list says so. */
    private static function lateNames(?Collection $late): string
    {
        return match (true) {
            $late === null => 'not checked today',
            $late->isEmpty() => 'none',
            default => $late->take(self::LATE_NAMED)->map(fn ($p) => "{$p['number']} (".ReplyBook::status($p['status'])[1].')')->implode(', ')
                .($late->count() > self::LATE_NAMED ? ' and '.($late->count() - self::LATE_NAMED).' more' : ''),
        };
    }

    public function daySms(VendorMessageSettings $s, DmsVendorAccount $vendor, array $d, CarbonInterface $now): string
    {
        $wait = $d['decide']->count();
        $late = $d['late']?->count() ?? 0;

        return self::fit($vendor->vendor_name, fn (string $name) => "Packrs {$now->format('j M')}{$name}: {$d['entered']} new, {$d['delivered']} delivered, COD Rs ".number_format($d['cod']).'.'
            .($wait > 0 ? " {$wait} need your answer." : '').($late > 0 ? " {$late} not moved for 2 days." : '').' '.$this->link($s, 'Details', 'REPORT'));
    }

    /** @return list<string> */
    public function paidVariables(DmsVendorAccount $vendor, CodCashout $c): array
    {
        return self::blanks([$vendor->vendor_name, 'Rs '.number_format($c->net_payable), $c->date->format('j M'), (string) $c->invoice_no]);
    }

    public function paidSms(VendorMessageSettings $s, DmsVendorAccount $vendor, CodCashout $c): string
    {
        return self::fit($vendor->vendor_name, fn (string $name) => "Packrs{$name}: COD Rs ".number_format($c->net_payable)." paid, {$c->date->format('j M')}."
            .($c->invoice_no ? " Settlement {$c->invoice_no}." : '').' '.$this->link($s, 'Question', 'COD'));
    }

    private function link(VendorMessageSettings $s, string $why, string $word): string
    {
        return $s->fact('whatsapp') === ''
            ? "{$why}? Call {$s->fact('phone')}"
            : "{$why}: wa.me/977{$s->fact('whatsapp')}?text={$word}";
    }

    /** One SMS, so never over 160 plain letters: the vendor's name gives way first. */
    private static function fit(string $name, \Closure $build): string
    {
        $name = Outbox::plain($name);
        $room = AakashSms::LETTERS - strlen($build('')) - 1;

        return $build($room < 4 || $name === '' ? '' : ' '.trim(substr($name, 0, $room)));
    }

    /** A template refuses a blank, a line break or a run of spaces. @return list<string> */
    private static function blanks(array $values, int $longest = 60): array
    {
        return array_map(function (string $v) use ($longest) {
            $v = mb_substr(trim((string) preg_replace('/\s+/', ' ', $v)), 0, $longest);

            return $v === '' ? '-' : $v; // not ?:, which takes a count of "0" for a blank
        }, $values);
    }
}
