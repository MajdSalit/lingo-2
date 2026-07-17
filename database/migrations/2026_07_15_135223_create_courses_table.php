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
    Schema::create('courses', function (Blueprint $table) {
        $table->id();
        
        // Multi-Tenancy: Which branch is hosting this course?
        $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
        
        $table->string('level');
        $table->string('language');
        $table->unsignedBigInteger('price_in_dollar');
        $table->unsignedBigInteger('price_in_new_syp');
        $table->integer('duration');
        $table->integer('session_count');
        $table->text('contract')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
}

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('courses');
    }
};
