<?php

use App\Enums\BackupStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every backup attempt, including the ones that failed — a backup system that only
 * records its successes cannot tell you it stopped working.
 *
 * The dump itself is a pure-PHP, data-only file, because one technique has to cover both
 * engines: CI runs SQLite and production runs MySQL, and two shell-out paths would mean
 * the path CI tests is not the path production runs. (mysqldump and sqlite3 ARE both
 * present in this image — an earlier draft of this comment said otherwise and was wrong.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('database_backups', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();   // 'BK-20260815-001'
            $table->string('file_name');
            // Null while the attempt is pending, and for good if it failed: a failed
            // attempt has a row and no file.
            $table->string('file_path')->nullable();
            $table->string('disk')->default('local');
            $table->unsignedBigInteger('file_size_bytes')->default(0);
            // The row is written as pending before the dump starts, so a crash
            // mid-dump leaves evidence instead of nothing.
            $table->string('status')->default(BackupStatus::PENDING->value);
            $table->text('error')->nullable();
            $table->unsignedSmallInteger('table_count')->default(0);
            $table->unsignedBigInteger('row_count')->default(0);
            // Null = the scheduler. There is not one yet; the column is what a later one
            // needs, and nullOnDelete so a departed employee does not take the record
            // of the backup with them.
            $table->foreignId('created_by')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamps();
            $table->index('status');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_backups');
    }
};
