<?php

use App\Enums\ManagerAppointmentStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manager_appointments', function (Blueprint $table) {
            $table->id();

            // No `secretaries` table exists — secretaries are employees.
            // nullOnDelete so an appointment survives the staff member who booked it.
            $table->foreignId('secretary_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();

            $table->date('appointment_date');
            $table->time('appointment_hour');

            $table->string('appointer_name');
            $table->text('description')->nullable();

            $table->enum('status', ManagerAppointmentStatus::values())
                ->default(ManagerAppointmentStatus::SCHEDULED->value);

            $table->timestamps();

            // Every realistic query is "appointments at this branch on/after this date"
            $table->index(['branch_id', 'appointment_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manager_appointments');
    }
};
