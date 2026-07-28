<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Watch for COD building up past the point where it's worth asking NCM to
 * release it.
 *
 * `auto_ticket` defaults OFF. Raising a release ticket writes to NCM and is
 * about money, so it is opted into deliberately rather than switched on by a
 * deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ncm_configs', function (Blueprint $table) {
            // 5 lakh — the figure the business actually works to.
            $table->decimal('cod_release_threshold', 15, 2)->default(500000)->after('portal_password');
            $table->boolean('cod_release_auto_ticket')->default(false)->after('cod_release_threshold');
            $table->timestamp('cod_release_alerted_at')->nullable()->after('cod_release_auto_ticket');
        });
    }

    public function down(): void
    {
        Schema::table('ncm_configs', function (Blueprint $table) {
            $table->dropColumn([
                'cod_release_threshold', 'cod_release_auto_ticket', 'cod_release_alerted_at',
            ]);
        });
    }
};
