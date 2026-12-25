<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What packrscourier.com.np may say about a parcel when a customer types their
 * mobile number.
 *
 * One row for each phone on a parcel, and only what the website shows: no
 * name, address or amount, so a mistake there has nothing to give away.
 *
 * Nothing is read from the DMS until somebody makes a link, so deploying this
 * changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parcel_tracking_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->char('secret_hash', 64)->unique();
            $table->boolean('enabled')->default(true);
            $table->dateTime('read_at')->nullable();
            // The oldest day read so far; the days before the link fill in over the first hours.
            $table->date('read_back_to')->nullable();
            $table->string('problem', 500)->nullable();
            $table->dateTime('issued_at');
            $table->timestamps();
        });

        Schema::create('tracked_parcels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('package_number', 64);
            $table->char('phone', 10);
            $table->string('shop');
            $table->string('status', 100);
            // The day the DMS last changed it, and the day it got where it is.
            // They differ once the office does its paperwork after a delivery.
            $table->date('changed_on');
            $table->date('since')->nullable();
            $table->date('booked_on')->nullable();
            // The steps so far with their times, and a reason in our words for
            // each delay. The staff's own notes are never kept.
            $table->json('journey')->nullable();
            // The parcel's page in the DMS, whose log is read once per change.
            $table->string('dms_id', 20)->nullable();
            $table->boolean('log_due')->default(false);
            $table->date('log_read_on')->nullable();

            $table->unique(['company_id', 'package_number', 'phone']);
            $table->index(['company_id', 'phone']);
            $table->index(['company_id', 'changed_on']);
            $table->index(['company_id', 'log_due']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tracked_parcels');
        Schema::dropIfExists('parcel_tracking_links');
    }
};
