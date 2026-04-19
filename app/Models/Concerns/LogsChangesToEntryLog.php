<?php

namespace App\Models\Concerns;

use App\Models\EntryLog;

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
            if (empty($changes)) return;
            $model->writeEntryLog('updated', $changes);
        });

        static::deleted(function ($model) {
            $model->writeEntryLog('deleted');
        });
    }

    public function writeEntryLog(string $action, array $changes = []): void
    {
        try {
            $user = auth()->user();
            EntryLog::create([
                'company_id' => $this->company_id ?? null,
                'module' => $this->entryLogModule
                    ?? \Illuminate\Support\Str::snake(class_basename(static::class)) . 's',
                'entry_id' => (string) $this->getKey(),
                'action' => $action,
                'field_changes' => empty($changes) ? null : json_encode($changes),
                'performed_by' => $user?->id,
                'performed_by_name' => $user?->name,
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // Never break the request over logging.
        }
    }
}
