<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Slack, both ways.
 *
 * Out has existed for a long time: a company webhook that posts when money
 * moves. In is new — a slash command and buttons that let a person ask the
 * books a question, raise an expense voucher, or verify/approve/reject one,
 * from Slack.
 *
 * Three tables and two switches:
 *
 *   slack_identities   which app user a Slack user IS, per workspace. Made by
 *                      a one-time code the person generates while logged in to
 *                      the app (so past 2FA) and types into Slack (so Slack
 *                      vouches for who they are there). Nothing else links an
 *                      account — a Slack display name is not an identity.
 *   slack_link_codes   those codes, hashed, ten minutes each, single use.
 *   slack_actions      every command and button press, allowed or refused,
 *                      with who, what and the outcome. The audit trail for a
 *                      channel that can now change the books.
 *
 *   companies.slack_commands_enabled   reads from Slack at all
 *   companies.slack_actions_enabled    writes from Slack (vouchers)
 *
 * Both off by default, so deploying this changes nothing until an admin
 * turns it on in Settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('slack_commands_enabled')->default(false)->after('slack_modules');
            $table->boolean('slack_actions_enabled')->default(false)->after('slack_commands_enabled');
        });

        Schema::create('slack_identities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('user_id');
            $table->string('slack_team_id', 32);
            $table->string('slack_user_id', 32);
            $table->string('slack_user_name')->nullable();
            $table->timestamp('linked_at')->nullable();
            $table->timestamps();

            // One Slack person is one app person in one company at a time.
            // Linking again with a code from another company moves them.
            $table->unique(['slack_team_id', 'slack_user_id']);
            $table->index(['company_id', 'user_id']);
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('slack_link_codes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->uuid('user_id');
            $table->string('code_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('slack_actions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('company_id')->nullable();
            $table->uuid('user_id')->nullable();
            $table->string('slack_team_id', 32)->nullable();
            $table->string('slack_user_id', 32)->nullable();
            $table->string('slack_user_name')->nullable();
            $table->string('kind', 20);          // command | button
            $table->string('name', 60);          // e.g. pl, voucher, voucher_approve
            $table->json('arguments')->nullable();
            $table->string('outcome', 20);       // ok | refused | error
            $table->text('message')->nullable();
            $table->string('target_type', 60)->nullable();
            $table->string('target_id', 64)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['company_id', 'created_at']);
            $table->index(['slack_team_id', 'slack_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('slack_actions');
        Schema::dropIfExists('slack_link_codes');
        Schema::dropIfExists('slack_identities');
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['slack_commands_enabled', 'slack_actions_enabled']);
        });
    }
};
