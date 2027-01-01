<?php

namespace App\Models;

use App\Casts\EncryptedLegacyString;
use App\Services\VendorMessages\NewWhatChimp;
use App\Support\PhoneNormalizer;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One company's WhatsApp and SMS connection to its vendors. */
class VendorMessageSettings extends Model
{
    use HasUuids;

    /** Nothing leaves the server; what would have gone is listed. */
    public const PRACTICE = 'practice';

    /** Only the test phone gets anything. */
    public const TEST = 'test';

    public const LIVE = 'live';

    /** WhatsApp, and an SMS to whoever it misses. */
    public const BOTH = 'both';

    public const SMS_ONLY = 'sms';

    /** What the replies may say about the company. An empty one goes to a person. */
    public const FACTS = [
        'phone' => '9801367205',
        // The number that is on WhatChimp. The SMS links to it, so blank means no link.
        'whatsapp' => '',
        'cod_payout' => '',
        // Numbers of the office. Some vendors carry one in the DMS for want of their own.
        'office_phones' => '9801367205, 9801367015, 9801367090, 9801315767',
    ];

    protected $table = 'vendor_message_settings';

    protected $fillable = [
        'company_id', 'mode', 'replies_on', 'day_on', 'paid_on', 'paid_since', 'day_hour', 'send_by',
        'whatchimp_token', 'whatchimp_phone_number_id', 'aakash_token', 'test_phone',
        'webhook_secret', 'webhook_last_at', 'webhook_unread', 'facts',
        'whatsapp_daily_limit', 'sms_daily_limit', 'last_problem',
        'count_first_on', 'count_before_on', 'counted_on', 'counted_at', 'count_problem',
    ];

    protected $casts = [
        'replies_on' => 'boolean',
        'day_on' => 'boolean',
        'paid_on' => 'boolean',
        'paid_since' => 'datetime',
        'day_hour' => 'integer',
        'webhook_last_at' => 'datetime',
        'facts' => 'array',
        'whatsapp_daily_limit' => 'integer',
        'sms_daily_limit' => 'integer',
        'count_first_on' => 'date:Y-m-d',
        'count_before_on' => 'date:Y-m-d',
        'counted_on' => 'date:Y-m-d',
        'counted_at' => 'datetime',
        'whatchimp_token' => EncryptedLegacyString::class,
        'aakash_token' => EncryptedLegacyString::class,
        'webhook_secret' => EncryptedLegacyString::class,
    ];

    /** Never serialise these, whatever route returns this. */
    protected $hidden = ['whatchimp_token', 'aakash_token', 'webhook_secret'];

    protected static function booted(): void
    {
        // webhook_secret is encrypted at rest; the inbound WhatChimp route finds
        // a company by a SHA-256 of it, kept in step on every save.
        static::saving(function (self $settings) {
            $settings->webhook_secret_hash = $settings->webhook_secret
                ? hash('sha256', (string) $settings->webhook_secret)
                : null;
        });
    }

    public function fact(string $name): string
    {
        return trim((string) ($this->facts[$name] ?? self::FACTS[$name] ?? ''));
    }

    /** Is this one of our own numbers? */
    public function isOurs(string $phone): bool
    {
        return str_contains($this->fact('phone').' '.$this->fact('whatsapp').' '.$this->fact('office_phones'), $phone);
    }

    public function hasWhatChimp(): bool
    {
        // A newer key knows its own number.
        return filled($this->whatchimp_token) && (NewWhatChimp::takes($this->whatchimp_token) || filled($this->whatchimp_phone_number_id));
    }

    /** May a message leave the server for this phone? */
    public function mayReach(string $phone): bool
    {
        return match ($this->mode) {
            self::LIVE => true,
            self::TEST => $this->test_phone !== null && PhoneNormalizer::canonical($this->test_phone) === $phone,
            default => false,
        };
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
