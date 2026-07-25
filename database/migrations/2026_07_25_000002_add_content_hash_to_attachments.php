<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * A SHA-256 of the stored file's bytes, so the attachments library can collapse
 * the *same* image attached to several entries into one thumbnail with many
 * links. Populated on upload going forward; existing private-disk files are
 * hashed here so the dedup works retroactively.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->string('content_hash', 64)->nullable()->after('file_type');
            $table->index(['company_id', 'content_hash']);
        });

        DB::table('attachments')
            ->whereNotNull('disk')
            ->whereNotNull('path')
            ->whereNull('content_hash')
            ->orderBy('id')
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    try {
                        $disk = Storage::disk($row->disk);
                        if (! $disk->exists($row->path)) {
                            continue;
                        }
                        $absolute = $disk->path($row->path);
                        if (! is_file($absolute) || ! is_readable($absolute)) {
                            continue;
                        }
                        $hash = @hash_file('sha256', $absolute);
                        if ($hash) {
                            DB::table('attachments')->where('id', $row->id)->update(['content_hash' => $hash]);
                        }
                    } catch (\Throwable $e) {
                        // Skip unreadable rows — the library just won't dedup them.
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'content_hash']);
            $table->dropColumn('content_hash');
        });
    }
};
