<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * NCM has no bulk order-list endpoint, so status and COD updates arrive by
 * webhook instead of being pulled. NCM sends no signature or auth header — its
 * own reference handler accepts anything (`permission_callback => __return_true`)
 * — so the only thing that can authenticate a delivery is a secret we put in
 * the callback URL ourselves.
 *
 * One secret per company: it identifies which company the callback belongs to
 * and authorises the write in the same step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ncm_configs', function (Blueprint $table) {
            $table->string('webhook_secret', 64)->nullable()->unique()->after('api_token');
            $table->timestamp('webhook_registered_at')->nullable()->after('webhook_secret');
            $table->timestamp('webhook_last_received_at')->nullable()->after('webhook_registered_at');
        });

        // Existing configs get one immediately so the URL is ready to hand over.
        foreach (DB::table('ncm_configs')->whereNull('webhook_secret')->pluck('id') as $id) {
            DB::table('ncm_configs')->where('id', $id)->update([
                'webhook_secret' => Str::random(48),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('ncm_configs', function (Blueprint $table) {
            $table->dropColumn(['webhook_secret', 'webhook_registered_at', 'webhook_last_received_at']);
        });
    }
};
