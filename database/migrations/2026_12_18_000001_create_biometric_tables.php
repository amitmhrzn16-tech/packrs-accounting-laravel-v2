<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fingerprint punches sent by the office punch collector.
 *
 * A device is one collector install; it signs in with a token whose sha256 is
 * stored here (the plain token is shown once, when the device is added).
 * Device users are the people enrolled on the fingerprint machine, linked to a
 * staff member by HR. Punch times are the machine's local wall-clock time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biometric_devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('name');
            $table->string('token_hash', 64)->unique();
            $table->timestamp('last_seen_at')->nullable();
            $table->integer('clock_drift_seconds')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('biometric_users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('device_id')->constrained('biometric_devices')->cascadeOnDelete();
            $table->string('device_user_id', 32);
            $table->string('name')->nullable();
            $table->foreignUuid('staff_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->timestamps();

            $table->unique(['device_id', 'device_user_id']);
        });

        Schema::create('biometric_punches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('device_id')->constrained('biometric_devices')->cascadeOnDelete();
            $table->string('device_user_id', 32);
            $table->dateTime('punched_at');
            $table->foreignUuid('staff_id')->nullable()->constrained('staff')->nullOnDelete();
            $table->string('photo_path')->nullable();
            $table->string('clip_path')->nullable();
            $table->string('media_missing_reason')->nullable();
            $table->timestamp('media_received_at')->nullable();
            $table->timestamps();

            $table->unique(['device_id', 'device_user_id', 'punched_at']);
            $table->index(['company_id', 'punched_at']);
            $table->index(['staff_id', 'punched_at']);
        });

        // Which attendance rows the fingerprint device wrote, so it only ever
        // updates its own rows and never overwrites what HR marked by hand.
        Schema::table('attendances', function (Blueprint $table) {
            $table->string('source', 20)->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->dropColumn('source');
        });
        Schema::dropIfExists('biometric_punches');
        Schema::dropIfExists('biometric_users');
        Schema::dropIfExists('biometric_devices');
    }
};
