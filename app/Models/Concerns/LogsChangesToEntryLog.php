<?php

namespace App\Models\Concerns;

use App\Models\EntryLog;
use App\Models\Staff;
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
            $actor = self::entryLogActor();

            EntryLog::create([
                'company_id' => $this->company_id ?? null,
                'module' => $this->entryLogModule
                    ?? Str::snake(class_basename(static::class)).'s',
                'entry_id' => (string) $this->getKey(),
                'action' => $action,
                'field_changes' => empty($changes) ? null : $changes,
                'performed_by' => $actor['user_id'],
                'performed_by_staff_id' => $actor['staff_id'],
                'performed_by_type' => $actor['type'],
                'performed_by_name' => $actor['name'],
                'notes' => $reason,
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // Never break the request over logging.
        }
    }

    /**
     * Who is doing this, across the two guards.
     *
     * `performed_by` is a foreign key to `users`, so a rider's id must never go
     * in it — that constraint violation is what silently threw away every log
     * row the rider portal ever tried to write. The staff guard is asked first
     * because on a rider route it is the one that is resolved; on an admin
     * route it holds nobody and the default guard answers.
     *
     * @return array{user_id: ?string, staff_id: ?string, type: ?string, name: ?string}
     */
    private static function entryLogActor(): array
    {
        $actor = auth()->user() ?? auth('staff')->user();

        if (! $actor) {
            return ['user_id' => null, 'staff_id' => null, 'type' => null, 'name' => null];
        }

        // Decided by what the actor *is*, not by which guard answered. Sanctum
        // tokens are polymorphic, so the default guard can hand back a Staff on
        // a rider route — and putting that id in `performed_by`, which is a
        // foreign key to `users`, is the violation that silently threw away
        // every rider's log row.
        $isStaff = $actor instanceof Staff;

        return [
            'user_id' => $isStaff ? null : $actor->getKey(),
            'staff_id' => $isStaff ? (string) $actor->getKey() : null,
            'type' => $isStaff ? 'staff' : 'user',
            'name' => $actor->name ?? null,
        ];
    }
}
