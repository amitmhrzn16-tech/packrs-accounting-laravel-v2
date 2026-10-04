<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A document as it was issued.
 *
 * body_html is the rendered copy, kept rather than re-derived. An issued
 * agreement is a record of what was signed; re-rendering it from a template
 * somebody has since improved would quietly rewrite history.
 */
class GeneratedDocument extends Model
{
    use HasUuids;

    protected $fillable = [
        'company_id', 'template_id', 'template_key', 'template_name', 'title',
        'document_no', 'staff_id', 'subject_name', 'values', 'body_html', 'created_by',
    ];

    protected $casts = [
        'values' => 'array',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplate::class, 'template_id');
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
