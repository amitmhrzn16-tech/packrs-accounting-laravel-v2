<?php

namespace App\Models\Concerns;

use App\Models\EntryLog;
use App\Models\McpConnection;
use App\Models\SlackIdentity;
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
                'via' => $actor['via'],
                'via_name' => $actor['via_name'],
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
     * `via` is how they did it. A person at the screen leaves it null, which
     * is every row written before connectors existed. An action taken through
     * a Claude connector names the connector, so "did I approve this, or did
     * something approve it as me?" has an answer.
     *
     * @return array{user_id: ?string, staff_id: ?string, type: ?string, name: ?string, via: ?string, via_name: ?string}
     */
    private static function entryLogActor(): array
    {
        $actor = auth()->user() ?? auth('staff')->user();

        $channel = self::entryLogChannel();

        if (! $actor) {
            return ['user_id' => null, 'staff_id' => null, 'type' => null, 'name' => null] + $channel;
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
        ] + $channel;
    }

    /**
     * What this came through, when it was not a person at the screen.
     *
     * Read off the request rather than passed down through every caller: the
     * middleware that resolved the connector put it there, and threading a
     * channel argument through every model save to reach a log line would be a
     * change to everything for the sake of one field.
     *
     * Deliberately tolerant. Outside a request — a console command, a queued
     * job, a test — there is nothing to read and the answer is null, which is
     * the truth: nobody came through a connector.
     *
     * @return array{via: ?string, via_name: ?string}
     */
    private static function entryLogChannel(): array
    {
        try {
            $connection = request()?->attributes?->get('mcp_connection');
            $slack = request()?->attributes?->get('slack_identity');
        } catch (\Throwable) {
            return ['via' => null, 'via_name' => null];
        }

        // Slack: the Slack person who pressed the button, by their Slack name,
        // so the log says "approved by Amit, via Slack @amit".
        if ($slack instanceof SlackIdentity) {
            return [
                'via' => 'slack',
                'via_name' => 'Slack @'.($slack->slack_user_name ?: $slack->slack_user_id),
            ];
        }

        return $connection instanceof McpConnection
            ? ['via' => 'mcp', 'via_name' => $connection->name]
            : ['via' => null, 'via_name' => null];
    }
}
