<?php

namespace App\Http\Resources\Accountant;

use App\Enums\BatchStatus;
use App\Models\CourseBatch;
use App\Models\CourseBatchSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One cohort and the timetable generated for it — which is the point of the response,
 * since generation is what the endpoint actually does (spec §2.1).
 *
 * `instructor_name` is the frozen copy stored on the row, not a traversal to the user
 * behind `teacher_id`. Employee carries BelongsToBranch, whose global scope would null an
 * instructor attached to another branch out of the payload and turn a present name into a
 * missing one — the same reason AuditLogResource does not load its employee.
 *
 * `start_date` is the FIRST GENERATED SESSION rather than the date the caller typed: ask
 * for a Friday start on a Sun/Tue schedule and the cohort starts on the Sunday.
 *
 * Keys are snake_case, per Phase 1's standing deviation from the camelCase contract.
 *
 * @mixin CourseBatch
 */
class CourseBatchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'course_id' => $this->course_id,
            'course_name' => $this->course?->course_name,
            'branch_id' => $this->branch_id,
            'branch_name' => $this->branch?->name,
            'teacher_id' => $this->teacher_id,
            'instructor_name' => $this->instructor_name,
            'start_date' => $this->start_date?->toDateString(),
            'schedule_days' => $this->schedule_days,
            'total_sessions' => (int) $this->total_sessions,
            'max_capacity' => (int) $this->max_capacity,
            'status' => $this->status instanceof BatchStatus ? $this->status->value : $this->status,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toDateTimeString(),
            // whenLoaded, not a bare relation read: a list of cohorts that lazy-loaded
            // this would turn one page into an extra query per row, each returning up to
            // 365 sessions.
            'sessions' => $this->whenLoaded('sessions', fn () => $this->sessions
                ->map(fn (CourseBatchSession $session) => [
                    'id' => $session->id,
                    'sequence' => (int) $session->sequence,
                    'session_date' => $session->session_date?->toDateString(),
                    // The plan the instructor teaches from, and what
                    // student_session_reservations books against — the link that keeps the
                    // existing reservation machinery working over a cohort it knows
                    // nothing about.
                    'lesson_plan_id' => $session->lesson_plan_id,
                ])->values()),
        ];
    }
}
