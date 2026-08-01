<?php

use App\Enums\MultimediaType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('about_us_section_multimedia', function (Blueprint $table) {
            $table->id();
            
            // Correctly cascades if the parent section is deleted
            $table->foreignId('section_id')->constrained('about_us_sections')->cascadeOnDelete();
            
            // FIX: Using the strict PHP Enum
            $table->enum('type', MultimediaType::values());
            
            // PERFECT: 2048 characters to prevent URL truncation crashes!
            $table->string('file_url', 2048);
            
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('about_us_section_multimedia');
    }
};