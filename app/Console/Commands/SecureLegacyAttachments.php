<?php

namespace App\Console\Commands;

use App\Models\Attachment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Relocate legacy attachments off the world-readable public disk onto the
 * private `local` disk, and backfill their owning company_id.
 *
 * Idempotent and defensive: copies first, verifies, then removes the public
 * copy. Rows whose underlying file is missing are left untouched and reported.
 * Run with --dry-run first to preview.
 */
class SecureLegacyAttachments extends Command
{
    protected $signature = 'attachments:secure-legacy {--dry-run : Report what would change without modifying anything}';

    protected $description = 'Move public-disk attachments to private storage and backfill company_id';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $moved = 0;
        $backfilled = 0;
        $missing = 0;
        $skipped = 0;

        $rows = Attachment::query()
            ->where(function ($q) {
                $q->whereNull('disk')->orWhereNull('path');
            })
            ->orWhereNull('company_id')
            ->get();

        $this->info("Examining {$rows->count()} attachment(s)...");

        foreach ($rows as $a) {
            // Backfill company_id from the attached entity if we can.
            if ($a->company_id === null) {
                $companyId = $this->resolveEntityCompany($a->entity_type, $a->entity_id);
                if ($companyId) {
                    $backfilled++;
                    if (! $dry) {
                        $a->company_id = $companyId;
                        $a->save();
                    }
                }
            }

            // Already private — nothing to relocate.
            if ($a->disk === 'local' && $a->path) {
                continue;
            }

            if (! $a->url) {
                $skipped++;
                continue;
            }

            $relative = ltrim(str_replace('/storage/', '', $a->url), '/');

            if (! Storage::disk('public')->exists($relative)) {
                $missing++;
                $this->warn("  missing file for attachment {$a->id}: {$relative}");
                continue;
            }

            $target = 'attachments/' . basename($relative);

            if ($dry) {
                $this->line("  would move {$relative} -> local:{$target}");
                $moved++;
                continue;
            }

            $stream = Storage::disk('public')->readStream($relative);
            Storage::disk('local')->writeStream($target, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }

            if (! Storage::disk('local')->exists($target)) {
                $this->error("  copy failed for {$a->id}; leaving public copy in place");
                continue;
            }

            $a->disk = 'local';
            $a->path = $target;
            $a->save();

            Storage::disk('public')->delete($relative);
            $moved++;
        }

        $this->info(($dry ? '[dry-run] ' : '') . "Done. moved={$moved} backfilled_company={$backfilled} missing={$missing} skipped={$skipped}");

        return self::SUCCESS;
    }

    private function resolveEntityCompany(?string $entityType, ?string $entityId): ?string
    {
        if (! $entityType || ! $entityId || ! preg_match('/^[a-z][a-z0-9_]*$/', $entityType)) {
            return null;
        }

        try {
            if (! Schema::hasTable($entityType) || ! Schema::hasColumn($entityType, 'company_id')) {
                return null;
            }

            return DB::table($entityType)->where('id', $entityId)->value('company_id');
        } catch (\Throwable $e) {
            return null;
        }
    }
}
