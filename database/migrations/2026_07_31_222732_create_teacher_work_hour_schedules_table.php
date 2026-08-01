<?php

use App\Enums\DayOfWeek;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // FIX 1: Singular prefix, plural noun
        Schema::create('teacher_work_hour_schedules', function (Blueprint $table) {
            $table->id();
            
            // FIX 3: Multi-tenancy denormalization for fast scheduling queries
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            
            $table->foreignId('teacher_id')->constrained('teachers')->cascadeOnDelete();
            
            // FIX 2: Reusing our previously built Backed Enum!
            $table->enum('day', DayOfWeek::values());
            
            $table->time('start_hour');
            $table->time('end_hour');
            
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_work_hour_schedules');
    }
};