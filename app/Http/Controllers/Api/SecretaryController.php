<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Interfaces\SecretaryInterfaces\Student_Management\ISecretaryGetAllStudents;
use App\Interfaces\SecretaryInterfaces\Student_Management\ISecretaryViewStudentCard;
use App\Models\Course;
use App\Models\Student;
use App\Models\Teacher;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SecretaryController extends Controller
{
    public function __construct(
        private readonly ISecretaryGetAllStudents $isecretary_get_all_students,
        private readonly ISecretaryViewStudentCard $isecretary_view_student_card
    ) {}
    public function getDashboard(): JsonResponse
    {
        // 1. Get Date Ranges
        $now = Carbon::now();
        $startOfThisMonth = $now->copy()->startOfMonth();
        $startOfLastMonth = $now->copy()->subMonth()->startOfMonth();
        $endOfLastMonth = $now->copy()->subMonth()->endOfMonth();

        // 2. Student Calculations
        $totalStudents = Student::count();
        $thisMonthStudentsCount = Student::where('created_at', '>=', $startOfThisMonth)->count();
        $previousMonthStudentsCount = Student::whereBetween('created_at', [$startOfLastMonth, $endOfLastMonth])->count();

        // Calculate student percentage increase (preventing division by zero)
        $studentIncreasePct = 0;
        if ($previousMonthStudentsCount > 0) {
            $studentIncreasePct = (($thisMonthStudentsCount - $previousMonthStudentsCount) / $previousMonthStudentsCount) * 100;
        } else if ($thisMonthStudentsCount > 0) {
            $studentIncreasePct = 100; // If last month was 0 and this month has > 0
        }
        $formattedStudentIncrease = ($studentIncreasePct >= 0 ? '+' : '') . round($studentIncreasePct) . '%';

        // 3. Course Calculations
        $activeCoursesCount = Course::count(); // Adjust 'status' column as needed
        $thisMonthCourses = Course::where('created_at', '>=', $startOfThisMonth)->count();
        $prevMonthCourses = Course::whereBetween('created_at', [$startOfLastMonth, $endOfLastMonth])->count();
        $courseIncrease = $thisMonthCourses - $prevMonthCourses;
        $formattedCourseIncrease = ($courseIncrease >= 0 ? '+' : '') . $courseIncrease;

        // 4. Teacher Calculations
        $totalTeachers = Teacher::count();
        $thisMonthTeachers = Teacher::where('created_at', '>=', $startOfThisMonth)->count();
        $prevMonthTeachers = Teacher::whereBetween('created_at', [$startOfLastMonth, $endOfLastMonth])->count();
        $teacherIncrease = $thisMonthTeachers - $prevMonthTeachers;
        $formattedTeacherIncrease = ($teacherIncrease >= 0 ? '+' : '') . $teacherIncrease;

        // 5. Construct & Return JSON
        return response()->json([
            'status'  => true,
            'message' => 'dashboard returned successfully!',
            'data'    => [
                'statistics' => [
                    'total students'                => $totalStudents,
                    'student increase percentage'   => $formattedStudentIncrease,
                    'active courses count'          => $activeCoursesCount,
                    'active courses increase '      => $formattedCourseIncrease,
                    'this month students count'     => $thisMonthStudentsCount,
                    'previous month students count' => $previousMonthStudentsCount,
                    'total teachers'                => $totalTeachers,
                    'teachers increase'             => $formattedTeacherIncrease,
                ]
            ]
        ], 200);
    }
    public function getAllStudents()
    {

        $data = $this->isecretary_get_all_students->Execute();

        return response()->json([
            'status'  => true,
            'message' => 'all students retreived successfully!',
            'data'    => $data
        ], 200);
    }
    public function viewStudentCard(Request $request)
    {
        try {

            $validated = $request->validate([
                'student_code' => ['required', 'string'],
                'course_id' => ['required', 'integer']
            ]);

            $data = $this->isecretary_view_student_card->Execute();

            return response()->json([
                'status' => true,
                "message" => "all student course info retreived successfully!",
                'data' => $data
            ], 200);
        } catch (Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ]);
        }
    }
}
