<?php

use App\Enums\TreasuryLogType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('main_treasury_logs', function (Blueprint $table) {
            $table->id();
            
            // 1. MULTI-TENANCY: The treasury belongs to a specific branch.
            // Using restrictOnDelete() because you cannot delete a branch if it has financial history!
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            
            // 2. FINANCIAL DATA: Decimals for absolute precision
            $table->decimal('amount', 15, 2);
            $table->decimal('amount_foreign_currency', 15, 2)->nullable(); // snake_case fix
            
            // 3. ENUM: Using the Backed Enum dynamically
            $table->enum('type', TreasuryLogType::values());
            
            $table->text('description')->nullable();
            $table->decimal('balance', 15, 2);
            
            $table->timestamps();
            
            // 4. COMPLIANCE: Financial records should never be hard-deleted
            $table->softDeletes(); 
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('main_treasury_logs');
    }
};