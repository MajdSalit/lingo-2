<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teacher_payrolls', function (Blueprint $table) {
            $table->id();

            // Multi-Tenancy & Relations
            $table->foreignId('branch_id')->constrained('branches');
            $table->foreignId('teacher_id')->constrained('teachers')->cascadeOnDelete();

            // The Period
            $table->unsignedTinyInteger('month');
            $table->unsignedSmallInteger('year');
            $table->date('start_date');
            $table->date('end_date');

            // Session Tracking
            $table->unsignedSmallInteger('total_singular_sessions')->default(0);
            $table->unsignedSmallInteger('total_plural_sessions')->default(0);

            // Financial Breakdown
            $table->decimal('gross_salary', 12, 2)->default(0);
            $table->decimal('previous_month_remainder', 12, 2)->default(0);
            $table->decimal('bonus', 12, 2)->default(0);
            $table->decimal('advance_amount', 12, 2)->default(0);
            $table->decimal('deductions', 12, 2)->default(0);
            $table->decimal('net_salary', 12, 2)->default(0);

            // Workflow State & Audit
            $table->enum('status', ['draft', 'pending_approval', 'approved', 'paid'])->default('draft');
            $table->string('pdf_file_path')->nullable();

            $table->timestamps();

            // 🛡️ Database-Level Lock: Prevent duplicate payrolls
            $table->unique(['teacher_id', 'month', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_payrolls');
    }
};
