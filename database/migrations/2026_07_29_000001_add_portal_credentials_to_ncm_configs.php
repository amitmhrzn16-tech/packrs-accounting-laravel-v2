<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NCM's API has no bulk order-list endpoint, so historical orders can't be
 * pulled through it — only the vendor portal lists them. Backfilling therefore
 * needs portal credentials, which are separate from the API token: the portal
 * is a Django app authenticated with an email and password.
 *
 * Password encrypted at rest, like the API token and the DMS credential.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ncm_configs', function (Blueprint $table) {
            $table->string('portal_base_url')->nullable()->after('webhook_last_received_at');
            $table->string('portal_login_path')->nullable()->after('portal_base_url');
            $table->string('portal_orders_path')->nullable()->after('portal_login_path');
            $table->string('portal_email')->nullable()->after('portal_orders_path');
            $table->text('portal_password')->nullable()->after('portal_email');
        });
    }

    public function down(): void
    {
        Schema::table('ncm_configs', function (Blueprint $table) {
            $table->dropColumn([
                'portal_base_url', 'portal_login_path', 'portal_orders_path',
                'portal_email', 'portal_password',
            ]);
        });
    }
};
