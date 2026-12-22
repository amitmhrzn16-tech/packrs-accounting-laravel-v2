<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a Claude connector may add and approve entries.
 *
 * Its own column on the connector, and off: every connector issued before this
 * was issued to read, and goes on only reading until an admin of the company
 * says otherwise for that one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_connections', function (Blueprint $table) {
            $table->boolean('can_write')->default(false)->after('is_active');
            $table->uuid('write_changed_by')->nullable()->after('can_write');
            $table->timestamp('write_changed_at')->nullable()->after('write_changed_by');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_connections', function (Blueprint $table) {
            $table->dropColumn(['can_write', 'write_changed_by', 'write_changed_at']);
        });
    }
};
