<?php

namespace App\Http\Resources\Accountant;

use App\Models\Course;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One course on the accountant's course list, with the two figures that only exist here:
 * `enrolled`, counted off live `student_course` rows, and `occupancy_rate`.
 *
 * `occupancy_rate` is **null**, never 0, for a course with no capacity set (spec §2.2).
 * That course is also left out of the institute's average, and reporting it as 0% here
 * would put a number on the screen that nobody entered and that the average deliberately
 * does not include.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract — the
 * same treatment every other Accountant resource got.
 *
 * @mixin Course
 */
class CourseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'course_name' => $this->course_name,
            'branch_id' => $this->branch_id,
            'language_id' => $this->language_id,
            'language_name' => $this->language?->name,
            'level_id' => $this->level_id,
            'level_name' => $this->level?->name,
            'price_in_dollar' => (float) $this->price_in_dollar,
            'price_in_new_syp' => (float) $this->price_in_new_syp,
            'duration' => $this->duration,
            'session_count' => $this->session_count,
            // Nullable in the column and left nullable here: "nobody has sized this
            // course" and "this course seats nobody" are different states.
            'capacity' => $this->capacity === null ? null : (int) $this->capacity,
            // Both set by CourseBatchService::courses() on the model before it reaches
            // this resource, so the page costs one grouped query rather than one per row.
            'enrolled' => (int) $this->enrolled,
            'occupancy_rate' => $this->occupancy_rate === null ? null : (float) $this->occupancy_rate,
            // From withCount() on the relation, so a cancelled (soft-deleted) cohort
            // stops being counted.
            'batches_count' => (int) $this->batches_count,
        ];
    }
}
