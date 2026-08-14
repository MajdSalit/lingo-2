<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('treasury_closures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('treasury_id')->constrained('main_treasuries')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('closure_date');
            $table->decimal('expected_syp_new', 15, 2);
            $table->decimal('actual_syp_new', 15, 2);
            // actual - expected. Negative means the drawer is short.
            $table->decimal('discrepancy', 15, 2);
            $table->text('notes')->nullable();
            $table->boolean('is_locked')->default(true);
            $table->timestamps();
            // One closure per drawer per day, enforced by the database rather than
            // by a service-level check that a concurrent request could race past.
            $table->unique(['treasury_id', 'closure_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_closures');
    }
};
