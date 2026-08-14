<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('student_course', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            // $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->date('start_date');
            $table->boolean('ended')->default(false);
            // decimal(15,2), matching main_treasury_logs.amount: these two columns hold
            // the same money as the treasury log that credits them. Blueprint's float()
            // helper emits double(8,2) in MySQL, which caps at 999,999.99 — below one
            // SYP-new course fee (6,750,000 at 15,000/USD), so every realistic payment
            // failed with "Out of range value for column 'total_price'". SQLite ignores
            // the width, so CI never saw it.
            $table->decimal('paid', 15, 2);
            $table->decimal('total_price', 15, 2);
            $table->integer('total_attended_sessions')->default(0);
            $table->date('due_date')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->text('withdrawal_reason')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('student_course');
    }
};
