<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('creditor_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('vendor_id')->constrained('vendors')->cascadeOnDelete();

            $table->date('date');
            $table->decimal('total_cod_amount', 15, 2)->default(0);
            $table->decimal('inside_valley_charges', 15, 2)->default(0);
            $table->decimal('outside_valley_charges', 15, 2)->default(0);
            $table->decimal('out_of_country_charges', 15, 2)->default(0);
            $table->decimal('additional_charges', 15, 2)->default(0);
            $table->string('additional_charges_label')->nullable();

            $table->text('description')->nullable();

            $table->string('status')->default('outstanding'); // outstanding | collected | cancelled

            $table->date('collected_date')->nullable();
            $table->decimal('collected_amount', 15, 2)->nullable();
            $table->string('collected_payment_method')->nullable();
            $table->text('collected_description')->nullable();

            $table->foreignUuid('created_by')->constrained('users');
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'vendor_id']);
            $table->index(['company_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('creditor_entries');
    }
};
