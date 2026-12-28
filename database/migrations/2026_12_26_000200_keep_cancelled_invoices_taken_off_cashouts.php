<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which of the DMS's cancelled and return invoices a cashout took the charge
 * of. The DMS keeps them Unpaid until somebody presses Paid there, so without
 * this the next invoice would take the same charge again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cashout_cancelled_invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            // A cashout that is deleted took nothing.
            $table->foreignUuid('cod_cashout_id')->constrained('cod_cashouts')->cascadeOnDelete();
            $table->string('vendor_name');
            // From the DMS's own page for these. An ordinary invoice can have the same number.
            $table->string('number', 20);
            $table->date('issued_on');
            $table->decimal('charge', 15, 2);
            $table->timestamps();

            $table->index(['company_id', 'number'], 'cashout_cancelled_invoices_number');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cashout_cancelled_invoices');
    }
};
