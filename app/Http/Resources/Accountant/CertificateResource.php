<?php

namespace App\Http\Resources\Accountant;

use App\Enums\CertificateRequestStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A student_certificate_requests row. The student it belongs to is reached through the
 * enrolment — the table stores student_course_id and no student_id.
 */
class CertificateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $enrolment = $this->studentCourse;
        $user = $enrolment?->student?->user;

        return [
            'id' => $this->id,
            'student_id' => $enrolment?->student_id,
            'student_code' => $enrolment?->student?->student_code,
            // `users` has no name column, only first/middle/last.
            'student_name' => $user ? trim("{$user->first_name} {$user->last_name}") : null,
            // The contract calls this course_title; the column is courses.course_name.
            'course_title' => $enrolment?->course?->course_name,
            'branch_id' => $this->branch_id,
            'price' => (float) $this->price,
            'status' => $this->status instanceof CertificateRequestStatus
                ? $this->status->value
                : $this->status,
            'paid_at' => $this->paid_at?->toDateTimeString(),
            'delivered_at' => $this->delivered_at?->toDateTimeString(),
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
