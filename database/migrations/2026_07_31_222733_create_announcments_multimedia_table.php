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
        Schema::create('announcments_multimedia', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcment_id')->constrained('announcements')->cascadeOnDelete();
            $table->string('media_url' , 2048);
            $table->enum('media_type', ['image', 'video', 'document']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('announcments_multimedia');
    }
};
