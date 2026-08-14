<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Admin's own branch-level treasury, mirroring the Accountant's main_treasuries.
 * Kept separate on purpose: main_treasuries is the Accountant's operational cash, and
 * the Admin dashboard reports on its own branch ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_treasuries', function (Blueprint $table) {
            $table->id();

            $table->foreignId('branch_id')->constrained('branches');
            // The admin who owns this treasury. Admins are employees.
            $table->foreignId('employee_id')->constrained('employees');

            $table->string('name');
            $table->decimal('balance', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);

            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_treasuries');
    }
};
