<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Harden attachments for tenant isolation and private storage.
 *
 *  - company_id: derived from the attached entity at upload time so list/
 *    delete can be scoped per company (fixes cross-tenant IDOR).
 *  - disk + path: new uploads land on the private `local` disk and are served
 *    through short-lived signed URLs instead of the world-readable /storage
 *    symlink. Legacy rows keep their public `url` until relocated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            if (! Schema::hasColumn('attachments', 'company_id')) {
                $table->uuid('company_id')->nullable()->after('entity_id')->index();
            }
            if (! Schema::hasColumn('attachments', 'disk')) {
                $table->string('disk')->nullable()->after('url');
            }
            if (! Schema::hasColumn('attachments', 'path')) {
                $table->string('path')->nullable()->after('disk');
            }
        });
    }

    public function down(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            foreach (['company_id', 'disk', 'path'] as $col) {
                if (Schema::hasColumn('attachments', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
