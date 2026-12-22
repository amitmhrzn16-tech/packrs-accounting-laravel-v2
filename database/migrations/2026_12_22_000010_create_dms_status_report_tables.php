<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The DMS status report to Slack, run from here.
 *
 * It ran on a Mac mini in the office, and whenever that was off, asleep or
 * cut off from Slack the 10 AM and 6 PM reports simply did not come, with
 * nothing anywhere to say so.
 *
 *   dms_status_reports         one row per company: is it on, which bot, which channel
 *   dms_status_report_runs     every slot and what became of it, failures included
 *   dms_status_report_followups  what the last report left open, so the next can say
 *                              what has changed since
 *
 * Off until an admin switches it on, so deploying this posts nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dms_status_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->timestamp('enabled_at')->nullable();
            $table->text('slack_bot_token')->nullable();
            $table->string('slack_channel_id', 32)->nullable();
            // While the Mac mini may still post, give it a head start.
            $table->boolean('wait_for_mac')->default(true);
            // When the follow-ups below were last brought up to date.
            $table->timestamp('followups_at')->nullable();
            $table->timestamps();
        });

        Schema::create('dms_status_report_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('report_id')->constrained('dms_status_reports')->cascadeOnDelete();
            // dateTime, not timestamp: MySQL gives the first timestamp column
            // of a table a mind of its own.
            $table->dateTime('slot_at');
            $table->boolean('manual')->default(false);
            $table->string('status', 20);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            // What was built and how much of it Slack has, so a retry carries
            // on instead of posting the first half twice. Emptied when done.
            $table->longText('outbox')->nullable();
            $table->unsignedSmallInteger('sent')->default(0);
            $table->unsignedInteger('scanned')->nullable();
            $table->json('counts')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['report_id', 'slot_at'], 'dms_status_report_runs_slot_uniq');
        });

        Schema::create('dms_status_report_followups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('report_id')->constrained('dms_status_reports')->cascadeOnDelete();
            $table->string('tracking', 64);
            $table->string('status', 60);
            $table->string('set_by')->nullable();
            $table->string('url', 500)->nullable();
            $table->dateTime('since');
            $table->timestamps();

            $table->unique(['report_id', 'tracking'], 'dms_status_report_followups_uniq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dms_status_report_followups');
        Schema::dropIfExists('dms_status_report_runs');
        Schema::dropIfExists('dms_status_reports');
    }
};
