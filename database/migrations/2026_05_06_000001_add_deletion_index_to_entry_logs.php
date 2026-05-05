<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Speeds up the Deleted Entries page query
 *   `WHERE company_id = ? AND action IN ('deleted', 'cancelled', 'rejected')
 *    ORDER BY created_at DESC`
 * which previously did a full table scan on entry_logs.
 *
 * `notes` (already on the table) is reused to store the user-supplied reason
 * captured by the delete-with-reason dialog.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entry_logs', function (Blueprint $table) {
            $table->index(['company_id', 'action', 'created_at'], 'entry_logs_company_action_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('entry_logs', function (Blueprint $table) {
            $table->dropIndex('entry_logs_company_action_created_idx');
        });
    }
};
