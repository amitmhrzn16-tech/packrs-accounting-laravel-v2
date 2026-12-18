<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The entry log says who did a thing and when. It does not say through what.
 *
 * That has never mattered, because there has only ever been one way in: a
 * person at the screen. A Claude connector is a second, and it acts as the
 * person who issued it — correctly, because it carries their access and not
 * one permission more. The cost of that correctness is that an action taken
 * through it is, in the log, indistinguishable from one they took by hand.
 *
 * Which is fine until somebody asks "did I approve this, or did something
 * approve it as me?" — and that is exactly the question to be able to answer
 * before any connector is allowed to write. So the channel is recorded now,
 * while the connector is still read-only and nothing can yet depend on the
 * answer being wrong.
 *
 * Two columns rather than one phrase: `via` is the kind of channel, so the
 * log can be searched for everything done through one, and `via_name` is
 * which one, so a revoked connector can be traced to what it did. A row with
 * no `via` was somebody at the screen, which is every row written so far.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entry_logs', function (Blueprint $table) {
            $table->string('via', 40)->nullable()->after('performed_by_name');
            $table->string('via_name')->nullable()->after('via');
            $table->index(['company_id', 'via']);
        });
    }

    public function down(): void
    {
        Schema::table('entry_logs', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'via']);
            $table->dropColumn(['via', 'via_name']);
        });
    }
};
