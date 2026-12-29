<?php

namespace App\Services\VendorMessages;

use App\Models\DmsVendorAccount;
use App\Models\VendorChat;
use App\Models\VendorMessage;
use App\Models\VendorMessageSettings;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Str;

/**
 * The only way a message leaves, and it takes a vendor, not a phone number.
 *
 * The number is read from the vendor's own DMS record here, so no caller can
 * point a message, or a vendor's COD, at anybody else. Practice and test mode,
 * "stop", and the daily limits are checked here too, so no caller can forget one.
 */
class Outbox
{
    public const LANGUAGE = 'en';

    /** WhatsApp takes a free text only this long after the vendor's last message. */
    public const WINDOW_HOURS = 23;

    /** One number on more vendors than this is a filler, not a phone. */
    private const MOST_VENDORS_PER_PHONE = 3;

    /** The answer to a message this vendor just wrote. */
    public function reply(VendorMessageSettings $s, DmsVendorAccount $vendor, string $text): VendorMessage
    {
        return $this->whatsApp($s, $vendor, 'reply', $text, fn (string $phone) => $this->whatChimp($s)->text($phone, $text));
    }

    /**
     * Something the vendor didn't ask for: an approved template, or the same
     * words as a plain reply while WhatsApp still has their chat open. That
     * counts towards the 1,000 free ones a month; a template never does.
     *
     * @param  list<string>  $variables
     */
    public function notice(VendorMessageSettings $s, DmsVendorAccount $vendor, string $template, array $variables, string $text): VendorMessage
    {
        $open = VendorChat::where('company_id', $s->company_id)->where('phone', $this->phone($s, $vendor))
            ->where('last_in_at', '>=', now()->subHours(self::WINDOW_HOURS))->exists();

        return $this->whatsApp($s, $vendor, 'notice', $text, fn (string $phone) => $open
            ? $this->whatChimp($s)->text($phone, $text)
            : $this->whatChimp($s)->template($phone, $template, self::LANGUAGE, $variables));
    }

    public function sms(VendorMessageSettings $s, DmsVendorAccount $vendor, string $text): VendorMessage
    {
        $text = self::plain($text);

        return $this->deliver($s, $vendor->vendor_name, $this->phone($s, $vendor), VendorMessage::SMS, 'notice', $text,
            fn (string $phone) => $this->aakash($s)->send($phone, $text));
    }

    /** To the test phone only, whatever the mode, and never with a vendor's figures in it. */
    public function test(VendorMessageSettings $s, string $channel, string $text): VendorMessage
    {
        return $this->deliver($s, 'Test', (string) $s->test_phone, $channel, 'test', $text,
            fn (string $phone) => $channel === VendorMessage::SMS
                ? $this->aakash($s)->send($phone, self::plain($text))
                : $this->whatChimp($s)->text($phone, $text));
    }

    /** The vendor's number, or null when their DMS record holds none that can be theirs. */
    public function phone(VendorMessageSettings $s, DmsVendorAccount $vendor): ?string
    {
        $phone = PhoneNormalizer::canonical($vendor->phone);
        if ($phone === null || $s->isOurs($phone)) {
            return null;
        }

        return DmsVendorAccount::where('company_id', $s->company_id)->where('phone', $phone)->count() > self::MOST_VENDORS_PER_PHONE
            ? null : $phone;
    }

    public function whatChimp(VendorMessageSettings $s): WhatChimp
    {
        if (! $s->hasWhatChimp()) {
            throw new MessageRefused('The WhatChimp key or phone number ID is not saved.', everybody: true);
        }
        if (NewWhatChimp::takes($s->whatchimp_token)) {
            return new NewWhatChimp($s->whatchimp_token, $s->fact('whatsapp'));
        }

        return new WhatChimp($s->whatchimp_token, $s->whatchimp_phone_number_id);
    }

    public function aakash(VendorMessageSettings $s): AakashSms
    {
        if (blank($s->aakash_token)) {
            throw new MessageRefused('No Aakash key is saved.', everybody: true);
        }

        return new AakashSms($s->aakash_token);
    }

    /** One SMS worth of plain letters. A single Nepali letter would cut it to 70. */
    public static function plain(string $text): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/', ' ', Str::ascii($text))), 0, AakashSms::LETTERS);
    }

    public function roomToday(VendorMessageSettings $s, string $channel): int
    {
        $limit = $channel === VendorMessage::SMS ? $s->sms_daily_limit : $s->whatsapp_daily_limit;
        $used = VendorMessage::where('company_id', $s->company_id)
            ->where('direction', 'out')->where('channel', $channel)
            ->where('status', '!=', VendorMessage::FAILED)
            ->where('created_at', '>=', $s->company->now()->startOfDay()->utc())
            ->count();

        return max(0, $limit - $used);
    }

    private function whatsApp(VendorMessageSettings $s, DmsVendorAccount $vendor, string $kind, string $text, \Closure $send): VendorMessage
    {
        return $this->deliver($s, $vendor->vendor_name, $this->phone($s, $vendor), VendorMessage::WHATSAPP, $kind, $text, $send);
    }

    /** @param \Closure(string): ?string $send takes the phone, returns the provider's id for the message */
    private function deliver(VendorMessageSettings $s, string $name, ?string $phone, string $channel, string $kind, string $text, \Closure $send): VendorMessage
    {
        $row = new VendorMessage([
            'company_id' => $s->company_id, 'phone' => (string) $phone, 'vendor_name' => $name, 'direction' => 'out',
            'channel' => $channel, 'kind' => $kind, 'body' => $text,
        ]);
        $stop = fn (string $status, string $why) => tap($row->fill(['status' => $status, 'note' => $why]))->save();

        if (blank($phone)) {
            return $stop(VendorMessage::FAILED, 'No usable mobile number in the DMS.');
        }
        // A reply answers a message they just sent; a notice is ours, and they said no more of those.
        if ($kind === 'notice' && $this->stopped($s, $phone)) {
            return $stop(VendorMessage::FAILED, 'They asked for no more messages.');
        }
        if ($this->roomToday($s, $channel) === 0) {
            return $stop(VendorMessage::FAILED, "Today's limit is used up.");
        }
        if (! $s->mayReach($phone)) {
            return $stop(VendorMessage::HELD, $s->mode === VendorMessageSettings::TEST ? 'Test mode: not the test phone.' : 'Practice mode.');
        }

        $row->fill(['status' => VendorMessage::SENDING])->save();
        try {
            $row->update(['provider_id' => $send($phone), 'status' => VendorMessage::SENT]);
        } catch (MessageRefused $e) {
            $row->update(['status' => VendorMessage::FAILED, 'note' => mb_substr($e->getMessage(), 0, 250)]);
            if ($e->everybody) {
                $s->update(['last_problem' => $e->getMessage()]);
                throw $e;
            }
        }

        return $row;
    }

    public function stopped(VendorMessageSettings $s, string $phone): bool
    {
        return VendorChat::where('company_id', $s->company_id)->where('phone', $phone)->whereNotNull('stopped_at')->exists();
    }
}
