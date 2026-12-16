<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per Claude connector, bound to a person and a company.
 *
 * The binding is the whole security design. A token is not a principal here:
 * it names a User, and every tool runs the same two gates the SPA runs — the
 * company's module switch, and that user's own CompanyUserModule grant. So a
 * connector can never show Claude anything its owner could not open in the
 * browser, and taking the grant away takes it away from Claude in the same
 * breath.
 *
 * The alternative — a token with its own permissions, like the dashboard and
 * marketing tokens — was rejected for this. Those serve one fixed endpoint
 * each. A connector serves whatever tools exist, and a second permission model
 * alongside CompanyUserModule would drift from it the first time a module was
 * added, in the direction of showing too much.
 *
 * Only the hash is stored. The token is shown once, when it is issued.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('user_id');

            // What it is for, in the operator's words: "Amit's laptop",
            // "Finance team Claude". Shown when revoking, so it has to mean
            // something to whoever is deciding.
            $table->string('name');

            // sha256 of the issued token. Unique so a lookup is one indexed
            // read and a duplicate is impossible rather than merely unlikely.
            $table->string('token_hash', 64)->unique();

            $table->boolean('is_active')->default(true);
            $table->timestamp('last_used_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->index(['company_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_connections');
    }
};
