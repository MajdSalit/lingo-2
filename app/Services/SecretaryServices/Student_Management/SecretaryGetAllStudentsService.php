<?php

namespace App\Services\SecretaryServices\Student_Management;

use App\Interfaces\SecretaryInterfaces\Student_Management\ISecretaryGetAllStudents;
use Illuminate\Support\Facades\DB;
use Override;

class SecretaryGetAllStudentsService implements ISecretaryGetAllStudents
{
    #[Override]
    public function Execute(): array
    {

        $paginatedStudents = DB::table('users')
            ->join('students', 'users.id', '=', 'students.user_id')
            ->select(
                'students.id as student_id',
                'students.student_code',
                'users.first_name as full_name',
                'users.email',
                'users.phone_number'
            )
            ->paginate(10);

        $studentIds = collect($paginatedStudents->items())->pluck('student_id')->toArray();

        $coursesData = DB::table('students')
            ->leftJoin('student_course', 'students.id', '=', 'student_course.student_id')
            ->leftJoin('courses', 'student_course.course_id', '=', 'courses.id')
            ->whereIn('students.id', $studentIds)
            ->select(
                'students.id as student_id',
                'courses.id as course_id',
                'courses.course_name as course_name'
            )
            ->get()
            ->groupBy('student_id');

        $formattedData = [];

        foreach ($paginatedStudents->items() as $index => $student) {
            $studentKey = 'student-' . ($index + 1);

            $formattedCourses = [];
            $studentCourses = $coursesData->get($student->student_id) ?? collect();

            $courseCounter = 1;
            foreach ($studentCourses as $course) {

                if ($course->course_id) {
                    $formattedCourses[(string)$courseCounter] = [
                        'course_id'   => $course->course_id,
                        'course_name' => $course->course_name,
                    ];
                    $courseCounter++;
                }
            }

            $formattedData[$studentKey] = [
                'student_code' => $student->student_code,
                'full_name'    => $student->full_name,
                'email'        => $student->email,
                'phone_number' => $student->phone_number,
                //'status'       => $student->status,
                'courses'      => $formattedCourses,
            ];
        }

        $formattedData['next_student_page_URL'] = $paginatedStudents->nextPageUrl();

        return $formattedData;
    }
}
