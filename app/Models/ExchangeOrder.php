<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An exchange logged by a rider at pickup and verified by the office.
 */
class ExchangeOrder extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    public string $entryLogModule = 'exchange_orders';

    public const STATUS_PENDING = 'pending';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_REJECTED = 'rejected';

    /**
     * Crockford-style: no 0/O, no 1/I/L, no U. The code gets read over the
     * phone and written on parcels, where those pairs are routinely confused.
     */
    private const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const CODE_LENGTH = 8;

    protected $fillable = [
        'company_id', 'staff_id', 'rider_name', 'code',
        'customer_name', 'customer_phone', 'customer_address', 'vendor_name', 'vendor_id',
        'notes', 'status', 'review_comment', 'verified_by', 'verified_at',
        'photos_deleted_at',
    ];

    protected $casts = [
        'verified_at' => 'datetime',
        'photos_deleted_at' => 'datetime',
    ];

    /**
     * A code nobody has used for this company yet.
     *
     * Random rather than sequential: a running number tells a customer how many
     * exchanges the business has handled, and two riders submitting at once
     * would race for the same next value. The unique index is still the
     * authority — this only avoids the retry in the common case.
     */
    public static function generateCode(string $companyId): string
    {
        $max = strlen(self::CODE_ALPHABET) - 1;

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = 'EXO-';
            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, $max)];
            }

            $taken = static::where('company_id', $companyId)->where('code', $code)->exists();
            if (! $taken) {
                return $code;
            }
        }

        throw new \RuntimeException('Could not allocate an exchange order code.');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
