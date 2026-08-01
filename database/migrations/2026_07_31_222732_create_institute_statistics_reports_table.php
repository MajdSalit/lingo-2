<?php

use App\Enums\ReportType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('institute_statistics_reports', function (Blueprint $table) {
            $table->id();
            
            // 1. MULTI-TENANCY: Strictly tie the report to the branch
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            
            // 2. AUTHORIZATION: Who generated this report? 
            // (Using nullOnDelete is safer here so if an admin is deleted, the report history isn't destroyed)
            $table->foreignId('generator_id')->nullable()->constrained('employees')->nullOnDelete();
            
            // 3. FILE PATH: Perfect use of the 2048 rule!
            $table->string('pdf', 2048)->nullable();
            
            // 4. STRICT TYPE SAFETY: Using the Backed Enum dynamically
            $table->enum('type', ReportType::values());
            
            $table->timestamps();
            
            // 5. COMPLIANCE: Never hard-delete official institute reports
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('institute_statistics_reports');
    }
};