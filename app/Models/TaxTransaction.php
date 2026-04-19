<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class TaxTransaction extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id', 'journal_entry_id', 'journal_line_id',
        'tax_rate_id', 'direction', 'base_amount', 'tax_amount',
        'tax_date', 'source_type', 'source_id',
    ];

    protected $casts = [
        'base_amount' => 'decimal:4',
        'tax_amount' => 'decimal:4',
        'tax_date' => 'date',
    ];

    public function taxRate()
    {
        return $this->belongsTo(TaxRate::class);
    }

    public function entry()
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
