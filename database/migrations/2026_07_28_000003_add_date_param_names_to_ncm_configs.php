<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The orders fetch used to send six date parameters at once (from, to,
 * from_date, to_date, start_date, end_date) on the assumption that unknown
 * query params are ignored. NCM's API is Django REST Framework, which is strict
 * — that shotgun is a plausible cause of the HTTP 400 the live account returns.
 *
 * These columns let the date parameter names be corrected from the UI once
 * NCM's own error message says what it wants, without another deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ncm_configs', function (Blueprint $table) {
            $table->string('orders_from_param')->nullable()->after('orders_path');
            $table->string('orders_to_param')->nullable()->after('orders_from_param');
        });
    }

    public function down(): void
    {
        Schema::table('ncm_configs', function (Blueprint $table) {
            $table->dropColumn(['orders_from_param', 'orders_to_param']);
        });
    }
};
