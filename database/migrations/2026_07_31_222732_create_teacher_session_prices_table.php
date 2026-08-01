<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // FIX 1: Standardized table naming (singular_prefix + plural_noun)
        Schema::create('teacher_session_prices', function (Blueprint $table) {
            $table->id();
            
            // FIX 4: Multi-tenancy denormalization for fast, secure scoping
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            
            // FIX 2: Restrict on delete to protect financial relationships
            $table->foreignId('teacher_id')->constrained('teachers')->restrictOnDelete();
            
            $table->decimal('plural_session_price', 10, 2);
            $table->decimal('dual_session_price', 10, 2)->nullable();
            
            $table->timestamps();
            
            // FIX 3: Keep historical records of old pricing tiers
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_session_prices');
    }
};