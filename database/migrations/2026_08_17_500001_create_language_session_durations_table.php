<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Session length is fixed per language (spec §2.1). This is the only source of a
 * session's duration in the project — `courses.duration` is the course's length in
 * months, not a session length.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('language_session_durations', function (Blueprint $table) {
            $table->id();
            // Unique: one duration per language, enforced by the database rather than
            // by a service check a concurrent request could race.
            $table->foreignId('language_id')->unique()->constrained('languages')->restrictOnDelete();
            $table->unsignedSmallInteger('duration_minutes');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('language_session_durations');
    }
};
