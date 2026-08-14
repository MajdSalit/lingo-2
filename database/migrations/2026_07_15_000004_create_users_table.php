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
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            // email and middle_name are nullable because the accountant registers
            // walk-in students at the counter: they have a name and a phone, and often
            // neither an email on file nor a middle name. UNIQUE tolerates repeated
            // NULLs on both MySQL and SQLite, and Auth::attempt() keys on email, so a
            // row without one simply never matches a login.
            $table->string('email')->nullable()->unique();
            $table->string('first_name');
            $table->string('middle_name')->nullable();
            $table->string('last_name');
            // $table->string('user_name')->unique();
            $table->string('phone_number')->nullable();
            $table->string('password');

            $table->boolean('is_active')->default(true);
            // $table->text('bio')->nullable();
            $table->string('profile_image')->nullable();
            // $table->string('cover_image')->nullable();

            $table->timestamp('email_verified_at')->nullable();
            $table->timestamps();

            // Adds the 'deleted_at' column shown in your ERD
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
