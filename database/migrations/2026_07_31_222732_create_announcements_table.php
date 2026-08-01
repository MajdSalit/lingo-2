<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // FIX: Spelled correctly as 'announcements'
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            
            // 1. MULTI-TENANCY: Nullable so it can be Global (null) OR Branch-Specific (ID)
            $table->foreignId('branch_id')->nullable()->constrained('branches')->cascadeOnDelete();
            
            // 2. AUTHORIZATION: Which admin posted this?
            $table->foreignId('admin_id')->constrained('users')->cascadeOnDelete();
            
            // 3. CLEAN NAMING: Changed 'annoucment_name' to 'title'
            $table->string('title');
            
            $table->text('description')->nullable();
            
            // 4. DYNAMIC ACTIONS: Excellent choice for frontend routing/buttons!
            $table->json('action_payload')->nullable();
            
            $table->timestamps();
            
            // 5. COMPLIANCE: Keep records of old announcements
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
    }
};