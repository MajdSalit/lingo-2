<?php

use App\Enums\PlacementTestStatus;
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
        Schema::create('placement_tests', function (Blueprint $table) {
            $table->id();
            $table->string('test_name');
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('language_id')->constrained('languages')->restrictOnDelete();
            $table->foreignId('level_id')->constrained('levels')->restrictOnDelete();
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $table->unsignedInteger('question_count');
            $table->unsignedInteger('duration_minutes');
            $table->enum('status', PlacementTestStatus::values())->default(PlacementTestStatus::ACTIVE->value);
            $table->string('test_file', 2048);
            $table->string('answer_file', 2048)->nullable();
            $table->string('media_file', 2048)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('placement_tests');
    }
};
