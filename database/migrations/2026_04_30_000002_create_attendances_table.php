<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignUuid('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->date('date');
            // present | absent | half_day | leave | holiday | weekend
            $table->string('status')->default('present');
            // first_half | second_half (when status=half_day)
            $table->string('half_day_period')->nullable();
            $table->time('check_in')->nullable();
            $table->time('check_out')->nullable();
            $table->decimal('hours', 5, 2)->nullable();
            // 1.0 = full day paid, 0.5 = half day, 0 = absent / unpaid
            $table->decimal('paid_factor', 4, 2)->default(1.00);
            $table->uuid('leave_request_id')->nullable();
            $table->text('notes')->nullable();
            $table->uuid('marked_by')->nullable();
            $table->timestamps();

            $table->unique(['staff_id', 'date']);
            $table->index(['company_id', 'date']);
            $table->index(['company_id', 'staff_id', 'date']);
            $table->foreign('leave_request_id')->references('id')->on('leave_requests')->nullOnDelete();
            $table->foreign('marked_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendances');
    }
};
