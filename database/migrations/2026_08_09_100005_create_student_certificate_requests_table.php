<?php

use App\Enums\CertificateRequestStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_certificate_requests', function (Blueprint $table) {
            $table->id();

            // student_course already identifies the student
            $table->foreignId('student_course_id')->constrained('student_course')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();

            $table->decimal('price', 12, 2);

            $table->enum('status', CertificateRequestStatus::values())
                ->default(CertificateRequestStatus::PENDING->value);

            // status says where the request is; these say when it got there.
            // updated_at alone loses the payment date on the next state change.
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('delivered_at')->nullable();

            $table->timestamps();

            $table->index(['branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_certificate_requests');
    }
};
