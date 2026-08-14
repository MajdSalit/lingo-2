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
            // NOT NULL by the repo owner's ruling: every student has an email, and the
            // accountant collects it at registration.
            $table->string('email')->unique();
            $table->string('first_name');
            // middle_name IS nullable: not every student has one on file, and refusing a
            // registration over it would be a data-quality objection, not a business rule.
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
