<?php

use App\Enums\MultimediaType;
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
        Schema::create('placement_test_media_URLs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('placement_test_id')->nullable()->constrained('placement_tests')->nullOnDelete();
            $table->enum('media_type', MultimediaType::values());
            $table->string('file_url');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('placement_test_media_URLs');
    }
};
