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
        Schema::create('students', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            
            // Operations: Which branch are they studying at?
            //$table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('governorate_id')->constrained('governorates')->cascadeOnDelete();
            // Demographics: Where do they sleep at night? 
            // Note: We explicitly name the foreign key constraint so Laravel doesn't get confused by our custom column name.
            $table->foreignId('residence_area_id')->nullable()->constrained('areas')->restrictOnDelete();
            
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('students');
    }
};
