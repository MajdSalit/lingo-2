<?php
namespace App\Services;

use App\Interfaces\AdminInterfaces\HomePageServiceInterface;
use App\Models\Course;
use App\Models\Employee;
use App\Models\Role;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Override;

class HomePageService implements HomePageServiceInterface{
    #[Override]
    public function getAdminGetHomePageStats(): array
    {
        //1-getting the core stats
        // (BelongsToBranch scope automatically filters these by the Admin's branch!)
        $totalStudents=Student::count();
        $totalCourses=Course::count();

        //getting the teacher role id
        $teacherRoleId=Role::where('name','Teacher')->value('id');

        
        // Teachers are Employees linked to the 'Teacher' role 
        $totalTeachers = Employee::whereHas('user.roles', function ($query) use ($teacherRoleId) {
            $query->where('roles.id', $teacherRoleId);
        })->count();
        

        //2-student registrations in the last 6 months 
        $studentRegistrations= $this->getMonthlyStudentRegistrations();

        //constructin the response
        return [
            'statistics' => [
                'total_students' => $totalStudents,
                'student_increase_percentage' => '+8%', // TODO: Calculate dynamically later
                'active_courses_count' => $totalCourses,
                'active_courses_increase' => '+3',      // TODO: Calculate dynamically later
                'total_teachers' => $totalTeachers,
                'teachers_increase' => '+2',            // TODO: Calculate dynamically later
                'total_revenue' => 8450.0,              // TODO: Wire to Financial module later
                'revenue_increase_percentage' => '+8%'  // TODO: Wire to Financial module later
            ],
            'student_registrations' => $studentRegistrations
        ];
    }

    private function getMonthlyStudentRegistrations(): array
    {
        // This is a senior-level time-series query. 
        $sixMonthsAgo = Carbon::now()->subMonths(5)->startOfMonth();

        // 1. Start from Course to trigger the BelongsToBranch global scope automatically!
        // 2. Join the pivot table to get the actual enrollments.
        $stats = Course::join('student_course', 'courses.id', '=', 'student_course.course_id')
            ->select(
                // CRITICAL: Explicitly specify student_course.created_at so it doesn't 
                // collide with the courses.created_at column!
                DB::raw("DATE_FORMAT(student_course.created_at, '%b') as month"), 
                DB::raw('count(student_course.id) as student_count')
            )
            ->where('student_course.created_at', '>=', $sixMonthsAgo)
            ->groupBy('month')
            ->orderByRaw('MIN(student_course.created_at) ASC') // Keeps chronological order
            ->get()
            ->toArray();

        return $stats;
    }
}