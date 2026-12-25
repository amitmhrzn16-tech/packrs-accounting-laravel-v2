<?php

namespace App\Models;

use App\Services\Dms\LabelEntry\Reading;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One label from a photo, what was decided about it, and its DMS number once it is in. */
class LabelParcel extends Model
{
    use HasUuids;

    /** Read, not decided yet. */
    public const FRESH = 'new';

    /** Certain, and waiting for its turn. */
    public const READY = 'ready';

    /** Being sent to the DMS. Left like this, nobody knows whether it was saved. */
    public const SENDING = 'sending';

    /** Entered by this app, and read back. */
    public const ENTERED = 'entered';

    /** The office had it in already. */
    public const ALREADY = 'already';

    /** For a person, with the reason. */
    public const STAFF = 'staff';

    /** The same label again. */
    public const REPEAT = 'repeat';

    /** Practice: this is what would have been entered. */
    public const WOULD = 'would';

    /** A person took care of it. */
    public const DONE = 'done';

    protected $fillable = [
        'company_id', 'label_client_id', 'label_photo_id', 'bag', 'posted_at', 'label',
        'customer_name', 'phone', 'second_phone', 'address', 'state', 'reason',
        'side', 'town_id', 'town', 'delivery_type', 'amount', 'package_number', 'entered_at', 'compared', 'looked_at', 'handled_by', 'chat',
    ];

    protected $casts = [
        'bag' => 'integer',
        'posted_at' => 'datetime',
        'label' => 'array',
        'amount' => 'integer',
        'entered_at' => 'datetime',
        'compared' => 'array',
        'looked_at' => 'datetime',
        'chat' => 'array',
    ];

    public function reading(): Reading
    {
        return Reading::from($this->label ?? []);
    }

    /** @return list<string> */
    public function phones(): array
    {
        return array_values(array_filter([$this->phone, $this->second_phone]));
    }

    /** What the customer owes by the label, or null when it doesn't say. */
    public function owed(): ?int
    {
        $label = $this->reading();

        return $this->amount ?? ($label->plusCharge ? null : ($label->paid ? 0 : $label->amount));
    }

    /** What the DMS should say: the client's last word on it, or else the label. */
    public function expected(): ?int
    {
        return $this->chat['cod'] ?? $this->owed();
    }

    /** Whether it is in the DMS: in, differs, missing, or unknown while nobody looked. */
    public function inDms(): ?string
    {
        return match (true) {
            $this->state === self::REPEAT => null,
            in_array($this->state, [self::ENTERED, self::ALREADY], true) => 'in',
            (bool) ($this->compared['found'] ?? false) => $this->compared['differs'] === [] ? 'in' : 'differs',
            $this->compared !== null || $this->looked_at !== null => 'missing',
            default => 'unknown',
        };
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(LabelClient::class, 'label_client_id');
    }

    public function photo(): BelongsTo
    {
        return $this->belongsTo(LabelPhoto::class, 'label_photo_id');
    }
}
