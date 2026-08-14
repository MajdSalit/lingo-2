<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_alerts', function (Blueprint $table) {
            $table->id();

            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();

            // Denormalised so BelongsToBranch can scope directly, as student_course does
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();

            $table->text('alert');

            // Null = unread. Records when it was dismissed, not just whether.
            $table->timestamp('read_at')->nullable();

            $table->timestamps();

            $table->index(['student_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_alerts');
    }
};
