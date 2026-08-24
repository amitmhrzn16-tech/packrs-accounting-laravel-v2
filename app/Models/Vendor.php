<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use App\Support\PhoneNormalizer;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Vendor extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    protected static function booted(): void
    {
        // Keep the canonical match key (used by the marketing sync) derived
        // from phone on every write, so it never drifts.
        static::saving(function (Vendor $vendor) {
            if ($vendor->isDirty('phone') || $vendor->phone_normalized === null) {
                $vendor->phone_normalized = PhoneNormalizer::canonical($vendor->phone);
            }
        });
    }

    protected $fillable = [
        'company_id',
        'name',
        'contact_person',
        'phone',
        'phone_normalized',
        'email',
        'address',
        'pan_vat',
        'vendor_type',
        // The vendor's own company, once a portal has been provisioned for it,
        // and the chart-of-accounts template it was provisioned from.
        'portal_company_id',
        'portal_profile',
        'portal_user_id',
        'business_type',
        'notes',
        'is_active',
        'created_by',
        'payment_days',
        'bank_name',
        'bank_account_name',
        'bank_account_number',
        'bank_branch',
        'khalti_name',
        'khalti_number',
        'citizenship_number',
        'citizenship_issued_place',
        'citizenship_issued_date',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'citizenship_issued_date' => 'date',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $appends = ['payment_days_list'];

    /**
     * Vendor's preferred payment weekdays as an array. Stored as a
     * comma-separated list in `payment_days`.
     *
     * @return string[]
     */
    public function getPaymentDaysListAttribute(): array
    {
        $raw = (string) ($this->attributes['payment_days'] ?? '');
        if ($raw === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    /**
     * The vendor's own company — its books, users and dashboard — once a portal
     * has been provisioned. Null for a vendor that is only a contact record,
     * which is every vendor until somebody asks for one.
     */
    public function portalCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'portal_company_id');
    }

    public function hasPortal(): bool
    {
        return $this->portal_company_id !== null;
    }

    /** The vendor's own login, as opposed to courier staff who also hold access. */
    public function portalUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'portal_user_id');
    }

    public function hasPortalLogin(): bool
    {
        return $this->portal_user_id !== null;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }

    /**
     * The most-recent active schedule for this vendor, used to show
     * next-run day/frequency on the vendor list and filter by it.
     */
    /**
     * How the DMS knows this vendor, including its own credential under
     * `vendor_key` auth. One per vendor per company.
     */
    public function dmsAccount(): HasOne
    {
        return $this->hasOne(DmsVendorAccount::class, 'vendor_id');
    }

    /**
     * Whether a DMS credential has been entered for this vendor.
     *
     * The values themselves never leave the server — this answers the only
     * question a list needs to ask, which is whether the sync can authenticate
     * as this vendor at all.
     */
    public function hasDmsCredential(): bool
    {
        $account = $this->relationLoaded('dmsAccount') ? $this->dmsAccount : $this->dmsAccount()->first();

        return $account !== null
            && (filled($account->getRawOriginal('api_key')) || filled($account->username));
    }

    public function activeSchedule(): HasOne
    {
        return $this->hasOne(ScheduledPayment::class, 'vendor_id')
            ->where('status', 'active')
            ->orderBy('next_run_date');
    }
}
