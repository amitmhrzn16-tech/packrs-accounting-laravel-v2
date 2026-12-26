<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** When the app itself found which payment method an account is, so that a person who undoes it is not overruled. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_accounts', fn (Blueprint $table) => $table->timestamp('heading_set_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('bank_accounts', fn (Blueprint $table) => $table->dropColumn('heading_set_at'));
    }
};
