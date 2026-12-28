<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A vendor an admin approved in marketing, and how far it got here and in the DMS. */
class NewVendorRequest extends Model
{
    use HasUuids;

    public const APPROVED = 'approved';

    public const TRYING = 'trying again';

    public const PERSON = 'needs a person';

    public const PRACTISED = 'practised';

    public const DONE = 'done';

    protected $fillable = [
        'company_id', 'marketing_ref', 'vendor', 'details', 'kyc', 'asked_by', 'approved_by', 'state', 'kyc_state', 'steps',
        'next_try_at', 'kyc_next_try_at', 'finished_at',
    ];

    protected $casts = ['vendor' => 'array', 'details' => 'encrypted:array', 'kyc' => 'encrypted:array', 'steps' => 'array',
        'next_try_at' => 'datetime', 'kyc_next_try_at' => 'datetime', 'finished_at' => 'datetime'];

    protected $hidden = ['details', 'kyc'];

    protected $attributes = ['state' => self::APPROVED];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return array<string, array{state: string, ref: ?string, tries: int, note: string}> */
    public static function freshSteps(array $places = ['accounting', 'dms']): array
    {
        return array_fill_keys($places, ['state' => 'not started', 'ref' => null, 'tries' => 0, 'note' => '']);
    }

    /** What marketing may know: how far it is. The reference in the books stays here. */
    public function forMarketing(): array
    {
        return [
            'ref' => $this->marketing_ref,
            'state' => $this->state,
            'kyc_state' => $this->kyc_state,
            'steps' => array_map(fn ($s) => ['state' => $s['state'], 'note' => $s['note']], $this->steps ?? self::freshSteps()),
        ];
    }
}
