<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quiz_question_answers', function (Blueprint $table) {
            $table->id();

            $table->foreignId('quiz_question_id')->constrained('quiz_questions')->cascadeOnDelete();

            $table->string('answer');
            $table->boolean('is_correct_answer')->default(false);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quiz_question_answers');
    }
};
