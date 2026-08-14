<?php

use App\Enums\AppearanceMode;
use App\Enums\Locale;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_preferences', function (Blueprint $table) {
            $table->id();

            // 1:1 with users — one preferences row per user
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();

            $table->enum('locale', Locale::values())->default(Locale::ARABIC->value);
            $table->enum('appearance', AppearanceMode::values())->default(AppearanceMode::SYSTEM->value);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_preferences');
    }
};
