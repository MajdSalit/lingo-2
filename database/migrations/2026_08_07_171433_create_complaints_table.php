<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('complaints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches');

            // The Parties Involved
            $table->foreignId('complainant_id')->constrained('users');
            $table->foreignId('accused_id')->constrained('users');

            // The Incident
            $table->string('title');
            $table->text('description');
            $table->string('attachment_file')->nullable();

            // Triage & State
            $table->enum('priority', ['low', 'medium', 'high', 'critical'])->default('medium');
            $table->enum('status', ['pending', 'investigating', 'resolved', 'dismissed'])->default('pending');

            // The Audit Trail (Corrected to Employees)
            $table->text('resolution_notes')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('employees');
            $table->timestamp('resolved_at')->nullable();

            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('complaints');
    }
};
