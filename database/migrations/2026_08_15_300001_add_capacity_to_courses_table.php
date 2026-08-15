<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The default cohort size of a course, and the denominator of every occupancy figure
 * GET /accountant/courses reports.
 *
 * It lives on the course rather than only on the batch because the endpoint reports per
 * course, and a course with no batches yet must still answer.
 *
 * Nullable rather than defaulted to 0: a course nobody has sized is a real state and has
 * to stay distinguishable. Both are excluded from the institute-wide average — counting
 * an unsized course as 0% would drag the figure down with a number nobody entered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->unsignedInteger('capacity')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->dropColumn('capacity');
        });
    }
};
