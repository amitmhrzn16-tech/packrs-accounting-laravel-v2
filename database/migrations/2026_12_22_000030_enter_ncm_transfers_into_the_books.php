<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an NCM transfer was made of, and which entries were written for it.
 *
 * A transfer row held only the amount NCM paid. The entries need the three
 * figures behind it: the COD NCM collected, the charges it kept, and anything
 * it credited back. They come from the statement and are kept here so the
 * books can be checked without adding up two hundred lines each time.
 *
 * The three entry ids are what makes "once only" true: a transfer that has one
 * is never entered again, even after the entry is approved, edited or deleted.
 * No foreign keys, on purpose. A deleted entry has to leave its id behind, or
 * the next run would write it again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ncm_cod_transfers', function (Blueprint $table) {
            $table->decimal('statement_cod', 15, 2)->nullable()->after('amount');
            $table->decimal('statement_charge', 15, 2)->nullable()->after('statement_cod');
            // Charges below zero: money NCM gave back inside the transfer.
            $table->decimal('statement_credit', 15, 2)->nullable()->after('statement_charge');
            $table->decimal('statement_net', 15, 2)->nullable()->after('statement_credit');
            $table->integer('statement_orders')->nullable()->after('statement_net');

            $table->uuid('collection_entry_id')->nullable()->after('orders_matched');
            $table->uuid('charge_entry_id')->nullable()->after('collection_entry_id');
            $table->uuid('credit_entry_id')->nullable()->after('charge_entry_id');
            $table->timestamp('entered_at')->nullable()->after('credit_entry_id');
        });

        Schema::table('ncm_configs', function (Blueprint $table) {
            // Off until somebody switches it on, and never before `enter_from`.
            $table->boolean('enter_transfers')->default(false)->after('cod_last_error');
            $table->date('enter_from')->nullable()->after('enter_transfers');
            // The entries need a person behind them; this is who switched it on.
            $table->uuid('enter_set_by')->nullable()->after('enter_from');

            // Dates somebody asked for with the Pull button. The scheduler
            // picks them up within the minute.
            $table->date('transfers_requested_from')->nullable()->after('enter_set_by');
            $table->date('transfers_requested_to')->nullable()->after('transfers_requested_from');
            $table->timestamp('transfers_requested_at')->nullable()->after('transfers_requested_to');
            $table->timestamp('transfers_pulled_at')->nullable()->after('transfers_requested_at');
        });
    }

    public function down(): void
    {
        Schema::table('ncm_cod_transfers', function (Blueprint $table) {
            $table->dropColumn([
                'statement_cod', 'statement_charge', 'statement_credit', 'statement_net', 'statement_orders',
                'collection_entry_id', 'charge_entry_id', 'credit_entry_id', 'entered_at',
            ]);
        });
        Schema::table('ncm_configs', function (Blueprint $table) {
            $table->dropColumn([
                'enter_transfers', 'enter_from', 'enter_set_by',
                'transfers_requested_from', 'transfers_requested_to',
                'transfers_requested_at', 'transfers_pulled_at',
            ]);
        });
    }
};
