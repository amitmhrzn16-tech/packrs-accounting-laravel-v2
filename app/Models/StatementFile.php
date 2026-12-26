<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A bank statement found in Slack or in a mail, and what became of it. */
class StatementFile extends Model
{
    use HasUuids;

    /** Before the id of one that came by mail. Slack's own begin with F. */
    public const MAILED = 'mail:';

    public const READ = 'read';

    public const REFUSED = 'refused';

    public const TRYING = 'trying';

    protected $fillable = [
        'company_id', 'slack_file_id', 'name', 'uploaded_by', 'posted_at', 'status', 'attempts', 'note', 'import_batch_id',
        'added', 'already_there', 'matched', 'from_day', 'to_day',
    ];

    protected $casts = ['posted_at' => 'datetime', 'from_day' => 'date:Y-m-d', 'to_day' => 'date:Y-m-d'];
}
