<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('totp_secret')->nullable()->after('slack_user_id');
            $table->timestamp('totp_enabled_at')->nullable()->after('totp_secret');
            $table->timestamp('password_changed_at')->nullable()->after('totp_enabled_at');
            $table->unsignedSmallInteger('failed_login_count')->default(0)->after('password_changed_at');
            $table->timestamp('locked_until')->nullable()->after('failed_login_count');
            $table->boolean('must_change_password')->default(false)->after('locked_until');
            $table->uuid('current_company_id')->nullable()->after('must_change_password');
            $table->timestamp('last_login_at')->nullable()->after('current_company_id');
            $table->string('last_login_ip', 45)->nullable()->after('last_login_at');
            $table->softDeletes();

            $table->foreign('current_company_id')->references('id')->on('companies')->nullOnDelete();
            $table->index('locked_until');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['current_company_id']);
            $table->dropIndex(['locked_until']);
            $table->dropSoftDeletes();
            $table->dropColumn([
                'totp_secret',
                'totp_enabled_at',
                'password_changed_at',
                'failed_login_count',
                'locked_until',
                'must_change_password',
                'current_company_id',
                'last_login_at',
                'last_login_ip',
            ]);
        });
    }
};
