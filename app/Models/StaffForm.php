<?php

namespace App\Models;

use App\Models\Concerns\LogsChangesToEntryLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

/**
 * A joining form somebody filled in, waiting for a person here to decide.
 *
 * `details` and the photos hold ID, bank and family details. They are
 * encrypted, never in a list, and opened only with the reader's own PIN.
 */
class StaffForm extends Model
{
    use HasUuids, LogsChangesToEntryLog;

    /** Its photos are arriving; the form itself has not. */
    public const RECEIVING = 'receiving';

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public string $entryLogModule = 'staff_forms';

    protected $fillable = [
        'company_id', 'external_id', 'name', 'position', 'designation', 'join_date', 'status', 'details', 'submitted_at',
    ];

    protected $hidden = ['details', 'files'];

    protected $casts = [
        'details' => 'encrypted:array',
        'files' => 'array',
        'join_date' => 'date',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'decision_sent_at' => 'datetime',
    ];

    /** Not logged by itself, so that nothing from the form lands in the log. */
    public static function bootLogsChangesToEntryLog(): void {}

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function putFile(string $kind, string $content): bool
    {
        return Storage::disk('local')->put($this->path($kind), Crypt::encryptString($content));
    }

    public function readFile(string $kind): ?string
    {
        $stored = isset($this->files[$kind]) ? Storage::disk('local')->get($this->path($kind)) : null;

        return $stored === null ? null : Crypt::decryptString($stored);
    }

    public function deleteFiles(): void
    {
        Storage::disk('local')->deleteDirectory($this->folder());
    }

    private function folder(): string
    {
        return "staff-forms/{$this->company_id}/{$this->id}";
    }

    private function path(string $kind): string
    {
        return $this->folder().'/'.$kind;
    }
}
