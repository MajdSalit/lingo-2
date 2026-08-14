<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_commission_rule', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('commission_rule_id')->constrained('commission_rules')->cascadeOnDelete();
            $table->decimal('override_value', 10, 2)->nullable();
            $table->timestamps();

            // Ensures an employee doesn't get assigned the exact same rule twice
            $table->unique(['employee_id', 'commission_rule_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_commission_rule');
    }
};
