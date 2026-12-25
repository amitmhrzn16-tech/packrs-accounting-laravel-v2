<?php

namespace App\Models;

use App\Services\Dms\LabelEntry\ClientRule;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A WhatsApp group, the DMS client it belongs to, and how that client's parcels go. */
class LabelClient extends Model
{
    use HasUuids;

    /** Who chose the DMS client. A person's choice stays, an empty one too. */
    public const BY_APP = 'app';

    public const BY_PERSON = 'person';

    protected $fillable = [
        'company_id', 'chat_key', 'chat_name', 'dms_vendor_id', 'dms_vendor_name',
        'matched_by', 'match_why', 'offers',
        'inside_by_packrs', 'outside_by_ncm', 'outside_delivery', 'charge', 'by_hand', 'changed_by',
    ];

    protected $casts = [
        'inside_by_packrs' => 'boolean',
        'outside_by_ncm' => 'boolean',
        'charge' => 'integer',
        'by_hand' => 'boolean',
        'offers' => 'array',
    ];

    protected $attributes = ['inside_by_packrs' => true, 'outside_by_ncm' => true, 'by_hand' => false];

    public function parcels(): HasMany
    {
        return $this->hasMany(LabelParcel::class);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(LabelPhoto::class);
    }

    public function rule(): ClientRule
    {
        return new ClientRule(
            vendorId: $this->dms_vendor_id,
            insideByPackrs: $this->inside_by_packrs,
            outsideByNcm: $this->outside_by_ncm,
            outsideDelivery: $this->outside_delivery,
            charge: $this->charge,
            byHand: $this->by_hand,
        );
    }
}
