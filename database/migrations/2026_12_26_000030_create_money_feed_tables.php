<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the money check reads from outside the app.
 *
 *   money_feeds      one row per company and source. Each starts off
 *   payment_mails    what Fonepay's and CorporatePAY's mails said, each once
 *   statement_files  bank statements found in Slack, and what became of each
 *
 * No entry is written from any of them. Statement lines go where an upload on
 * Bank Reconciliation puts them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('money_feeds', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('kind', 20);
            // Mail: the key its script sends. Only the hash is kept.
            $table->char('key_hash', 64)->nullable()->unique();
            $table->timestamp('key_made_at')->nullable();
            // Slack: the switch, the bot and the channel.
            $table->boolean('enabled')->default(false);
            $table->foreignUuid('enabled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('slack_bot_token')->nullable();
            $table->string('slack_channel_id', 40)->nullable();
            $table->timestamp('heard_at')->nullable();
            // Everything up to then has been read.
            $table->timestamp('read_to')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'kind']);
        });

        Schema::create('payment_mails', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            // fonepay came in. started and failed were going out.
            $table->string('kind', 20);
            // Fonepay's payment number, a CorporatePAY batch, or the mail's own id.
            $table->string('reference', 100);
            $table->timestamp('at');
            $table->decimal('amount', 15, 2);
            // The payer's number as Fonepay masks it, or who started it.
            $table->string('party', 100)->nullable();
            $table->string('remark')->nullable();
            $table->string('channel', 100)->nullable();
            $table->unsignedSmallInteger('payments')->default(1);
            $table->timestamps();

            $table->unique(['company_id', 'kind', 'reference']);
            $table->index(['company_id', 'at']);
        });

        Schema::create('statement_files', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('slack_file_id', 40);
            $table->string('name');
            $table->string('uploaded_by', 40)->nullable();
            $table->timestamp('posted_at');
            // read, refused, or trying while Slack or the file could not be had.
            $table->string('status', 20);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('note', 500)->nullable();
            $table->foreignUuid('import_batch_id')->nullable()->constrained('import_batches')->nullOnDelete();
            $table->unsignedInteger('added')->default(0);
            $table->unsignedInteger('already_there')->default(0);
            $table->date('from_day')->nullable();
            $table->date('to_day')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'slack_file_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('statement_files');
        Schema::dropIfExists('payment_mails');
        Schema::dropIfExists('money_feeds');
    }
};
