<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The link to the onboarding system, and the joining forms it hands over.
 *
 * No row in either until a company admin connects the two: deploying this
 * opens nothing. What a person wrote on their form is kept encrypted, and
 * their photos are encrypted files on the private disk.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_onboarding_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->string('site_url');
            $table->text('key');
            $table->dateTime('last_seen_at')->nullable();
            $table->string('last_error')->nullable();
            // Hiring totals as last read, so the analytics page never waits on another server.
            $table->json('summary')->nullable();
            $table->dateTime('summary_at')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('staff_forms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('external_id', 64);
            $table->string('name')->nullable();
            $table->string('position')->nullable();
            $table->string('designation')->nullable();
            $table->date('join_date')->nullable();
            $table->string('status', 20)->default('receiving');
            $table->longText('details')->nullable();
            $table->json('files')->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->foreignUuid('staff_id')->nullable()->constrained('staff')->nullOnDelete();
            // The onboarding system was told what was decided.
            $table->dateTime('decision_sent_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'external_id']);
            $table->index(['company_id', 'status']);
        });

        Schema::table('mcp_connections', function (Blueprint $table) {
            // Null is a connector as it always was. A name is one of the small
            // fixed sets of tools, and an unknown name is no tools at all.
            $table->string('scope', 30)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_connections', function (Blueprint $table) {
            $table->dropColumn('scope');
        });
        Schema::dropIfExists('staff_forms');
        Schema::dropIfExists('hr_onboarding_links');
    }
};
