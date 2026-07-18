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
        
        // Foreign Keys (Primary Role and Address)
        //by komy, it's pointless here, as we already have the roles at role_user table.
        //$table->foreignId('role_id')->nullable()->constrained('roles')->nullOnDelete();
        
        $table->string('email')->unique();
        $table->string('first_name');
        $table->string('middle_name');
        $table->string('last_name');
        $table->string('user_name')->unique();
        $table->string('phone_number')->nullable();
        $table->string('password');
        
        $table->boolean('is_active')->default(true);
        //$table->text('bio')->nullable();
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
