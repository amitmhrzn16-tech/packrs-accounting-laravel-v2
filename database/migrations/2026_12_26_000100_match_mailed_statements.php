<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A mailed statement marks its own certain matches. These say which ones, and which lines a person wants left alone. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_matches', function (Blueprint $table) {
            // Marked when the statement came, by nobody. False for one a person confirmed.
            $table->boolean('automatic')->default(false);
        });
        Schema::table('bank_transactions', function (Blueprint $table) {
            // A person took its automatic match back, so it is not made again.
            $table->boolean('by_hand')->default(false);
        });
        Schema::table('statement_files', function (Blueprint $table) {
            $table->unsignedInteger('matched')->default(0);
        });
        // Those waiting for an account can add it themselves now, so the script is asked for them at its next look.
        DB::table('statement_files')->where('status', 'trying')->where('slack_file_id', 'like', 'mail:%')->update(['updated_at' => now()->subDays(2)]);
    }

    public function down(): void
    {
        Schema::table('statement_files', fn (Blueprint $table) => $table->dropColumn('matched'));
        Schema::table('bank_transactions', fn (Blueprint $table) => $table->dropColumn('by_hand'));
        Schema::table('bank_matches', fn (Blueprint $table) => $table->dropColumn('automatic'));
    }
};
