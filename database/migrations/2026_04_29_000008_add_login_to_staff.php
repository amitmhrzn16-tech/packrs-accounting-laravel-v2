<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            if (!Schema::hasColumn('staff', 'password')) {
                $table->string('password')->nullable();
            }
            if (!Schema::hasColumn('staff', 'can_login')) {
                $table->boolean('can_login')->default(false);
            }
            if (!Schema::hasColumn('staff', 'remember_token')) {
                $table->string('remember_token', 100)->nullable();
            }
            if (!Schema::hasColumn('staff', 'last_login_at')) {
                $table->timestamp('last_login_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->dropColumn(['password', 'can_login', 'remember_token', 'last_login_at']);
        });
    }
};
