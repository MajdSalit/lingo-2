<?php

use App\Enums\SessionRenewRequestStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_session_renew_requests', function (Blueprint $table) {
            $table->id();

            // student_course already identifies the student
            $table->foreignId('student_course_id')->constrained('student_course')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();

            // Both are set by the admin when they action the request, not by the
            // student who files it — so they are null until then.
            $table->unsignedSmallInteger('renewal_sessions_count')->nullable();
            $table->decimal('price', 12, 2)->nullable();

            $table->enum('status', SessionRenewRequestStatus::values())
                ->default(SessionRenewRequestStatus::PENDING->value);

            $table->timestamps();

            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_session_renew_requests');
    }
};
