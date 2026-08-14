<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usd_banknote_serials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('treasury_log_id')->constrained('main_treasury_logs')->cascadeOnDelete();
            $table->foreignId('student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->string('serial_number');
            $table->decimal('denomination', 8, 2);
            $table->timestamps();
            $table->index('serial_number');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usd_banknote_serials');
    }
};
