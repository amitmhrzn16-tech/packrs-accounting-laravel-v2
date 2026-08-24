<?php

namespace App\Models\Concerns;

use App\Models\EntryLog;
use Illuminate\Support\Str;

/**
 * Attach to any Eloquent model with a `company_id` column to automatically
 * emit EntryLog rows on create / update / delete. The model's short class
 * name (snake-cased) is used as the log's `module` value, unless the model
 * defines a public `$entryLogModule` property.
 */
trait LogsChangesToEntryLog
{
    public static function bootLogsChangesToEntryLog(): void
    {
        static::created(function ($model) {
            $model->writeEntryLog('created');
        });

        static::updated(function ($model) {
            $changes = $model->getChanges();
            unset($changes['updated_at']);
            if (empty($changes)) {
                return;
            }
            $model->writeEntryLog('updated', $changes);
        });

        static::deleted(function ($model) {
            // Snapshot the row's attributes BEFORE the delete hook runs so the
            // entry log preserves full details of what was removed (otherwise
            // the user can see "X was deleted" but never what X contained).
            // getOriginal() works here because Eloquent caches attributes when
            // the model is loaded; by the time `deleted` fires the DB row is
            // gone but the cache is still intact.
            $snapshot = $model->getOriginal();
            unset($snapshot['updated_at'], $snapshot['created_at']);
            // Controllers may set $model->deletionReason = '...' before delete()
            // to capture the human-supplied reason ("why are you deleting this?").
            $reason = $model->deletionReason ?? null;
            $model->writeEntryLog('deleted', $snapshot, $reason);
        });
    }

    public function writeEntryLog(string $action, array $changes = [], ?string $reason = null): void
    {
        try {
            $user = auth()->user();
            EntryLog::create([
                'company_id' => $this->company_id ?? null,
                'module' => $this->entryLogModule
                    ?? Str::snake(class_basename(static::class)).'s',
                'entry_id' => (string) $this->getKey(),
                'action' => $action,
                'field_changes' => empty($changes) ? null : $changes,
                'performed_by' => $user?->id,
                'performed_by_name' => $user?->name,
                'notes' => $reason,
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // Never break the request over logging.
        }
    }
}
