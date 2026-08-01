<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // FIX: Renamed to standard singular_plural syntax
        Schema::create('reservation_fines', function (Blueprint $table) {
            $table->id();
            
            // 1. MULTI-TENANCY: Tie the fine to a specific branch for fast, secure querying
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            
            $table->foreignId('reservation_id')->constrained('student_session_reservations')->cascadeOnDelete();
            $table->foreignId('student_course_id')->constrained('student_course')->cascadeOnDelete();
            
            $table->decimal('fine_amount', 10, 2);
            $table->boolean('paid')->default(false);
            
            $table->timestamps();
            
            // 2. FINANCIAL COMPLIANCE: Never hard-delete money records
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_fines');
    }
};