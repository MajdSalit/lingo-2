<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->string('name'); // e.g., 'Homs City Center', 'Wadi Al Nasara - Al Hawash'

            // Where is this physical branch located?
            $table->foreignId('area_id')->constrained('areas')->restrictOnDelete();

            $table->string('phone')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('email')->nullable();
            $table->string('landline_number')->nullable();
            $table->string('address')->nullable();
            $table->text('description')->nullable();
            // Cashiers must record the serial of every $100 note taken at this branch.
            $table->boolean('require_100_dollar_serial')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('branches');
    }
};
