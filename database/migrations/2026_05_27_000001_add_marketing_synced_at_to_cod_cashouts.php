<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tracks when each COD cashout was last pushed to the external marketing site.
 * The marketing sync command (marketing:sync-cod-cashouts) re-sends any row
 * where this is NULL or older than updated_at, so edits/approvals re-sync.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cod_cashouts', function (Blueprint $table) {
            $table->timestamp('marketing_synced_at')->nullable()->after('attachment_url');
            $table->index('marketing_synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('cod_cashouts', function (Blueprint $table) {
            $table->dropIndex(['marketing_synced_at']);
            $table->dropColumn('marketing_synced_at');
        });
    }
};
