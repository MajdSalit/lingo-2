<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            // 1 USD = syp_new_rate SYP-new. SYP-old is not stored: the currency was
            // cancelled by the government and every leg of it is out of the contract.
            $table->decimal('syp_new_rate', 12, 2);
            $table->text('notes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamps();
            // The rows ARE the history; the newest row is the current rate.
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
