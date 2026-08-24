<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\LogsAuditActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class JournalEntry extends Model
{
    use BelongsToCompany, LogsAuditActivity, SoftDeletes;

    protected $fillable = [
        'company_id',
        'entry_no',
        'entry_date',
        'fiscal_period_id',
        'source_type',
        'source_id',
        'memo',
        'currency_id',
        'exchange_rate',
        'is_posted',
        'posted_at',
        'posted_by',
        'is_reversed',
        'reversed_by_id',
        'reverses_id',
        'created_by',
    ];

    protected $casts = [
        'entry_date' => 'date',
        'exchange_rate' => 'decimal:10',
        'is_posted' => 'boolean',
        'posted_at' => 'datetime',
        'is_reversed' => 'boolean',
    ];

    public function fiscalPeriod()
    {
        return $this->belongsTo(FiscalPeriod::class);
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class);
    }

    public function lines()
    {
        return $this->hasMany(JournalLine::class)->orderBy('line_no');
    }

    public function postedBy()
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reversedBy()
    {
        return $this->belongsTo(self::class, 'reversed_by_id');
    }

    public function reverses()
    {
        return $this->belongsTo(self::class, 'reverses_id');
    }

    public function source()
    {
        return $this->morphTo();
    }

    public function scopePosted($query)
    {
        return $query->where('is_posted', true)->where('is_reversed', false);
    }

    public function isBalanced(): bool
    {
        $debit = (string) $this->lines()->sum('debit_base');
        $credit = (string) $this->lines()->sum('credit_base');

        return bccomp($debit, $credit, 4) === 0;
    }
}
