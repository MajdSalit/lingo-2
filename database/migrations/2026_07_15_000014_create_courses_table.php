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

            // The Foreign Keys\
            $table->string('course_name');
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('language_id')->constrained('languages')->restrictOnDelete();
            $table->foreignId('level_id')->constrained('levels')->restrictOnDelete();

            // The rest of your data
            $table->text('description')->nullable();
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
