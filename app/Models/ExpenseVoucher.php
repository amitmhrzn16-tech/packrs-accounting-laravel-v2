<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A request for money out of the company's pocket, raised by a rider from
 * their portal or by an admin on their behalf, and posted as an expense the
 * moment it is approved.
 *
 * Pending is a request and nothing more: it moves no money and appears in no
 * report. Approved is when it becomes an expense transaction, which is the
 * row every ledger, balance and report already knows how to read.
 */
class ExpenseVoucher extends Model
{
    use HasUuids, LogsChangesToEntryLog, SoftDeletes;

    protected $fillable = [
        'company_id',
        'voucher_no',
        'staff_id',
        'date',
        'particulars',
        'amount',
        'category_id',
        'payment_method',
        'status',
        'verification_status',
        'verified_by',
        'verified_at',
        'verification_note',
        'notes',
        'transaction_id',
        'created_by_id',
        'requested_by_staff_id',
        'approved_by',
        'approved_at',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'above_usual_reason',
    ];

    protected $casts = [
        'date' => 'date',
        'particulars' => 'array',
        'amount' => 'decimal:2',
        'approved_at' => 'datetime',
        'verified_at' => 'datetime',
        'rejected_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $appends = ['staff_name', 'category_name'];

    public const VERIFICATION_PENDING = 'pending';

    public const VERIFICATION_VERIFIED = 'verified';

    public const VERIFICATION_FAILED = 'failed';

    /**
     * The total a set of particulars lines comes to.
     *
     * The client sends lines, never a total: a slip whose figure disagrees
     * with the lines printed under it is one nobody can sign, so the server
     * adds them up itself and stores the result.
     */
    public static function totalOf(array $particulars): float
    {
        return round(array_reduce(
            $particulars,
            fn (float $carry, $line) => $carry + (float) ($line['amount'] ?? 0),
            0.0,
        ), 2);
    }

    /** A single string for the expense transaction's own particulars field. */
    public function particularsLine(): string
    {
        return collect($this->particulars ?? [])
            ->map(fn ($line) => trim((string) ($line['label'] ?? '')))
            ->filter()
            ->implode(', ');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isVerified(): bool
    {
        return $this->verification_status === self::VERIFICATION_VERIFIED;
    }

    public function verificationFailed(): bool
    {
        return $this->verification_status === self::VERIFICATION_FAILED;
    }

    /**
     * Put the check back to square one.
     *
     * Called whenever the claim itself changes. A verification is a statement
     * about particular lines and a particular figure, so it cannot survive them
     * being edited — otherwise a voucher checked at 500 could be approved at
     * 50,000 on the strength of a decision nobody made.
     */
    public function resetVerification(): void
    {
        $this->verification_status = self::VERIFICATION_PENDING;
        $this->verified_by = null;
        $this->verified_at = null;
        $this->verification_note = null;
    }

    public function getStaffNameAttribute(): ?string
    {
        return $this->relationLoaded('staff') ? optional($this->staff)->name : null;
    }

    public function getCategoryNameAttribute(): ?string
    {
        return $this->relationLoaded('category') ? optional($this->category)->name : null;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function rejecter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }
}
