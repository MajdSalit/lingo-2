<?php

namespace App\Services;

use App\Interfaces\AdminInterfaces\CourseServiceInterface;
use App\Models\Course;
use Override;

class CourseService implements CourseServiceInterface 
{
    #[Override]
    public function getCourseDetails(int $courseId): Course
    {
        // We use Eloquent's nested eager loading (dot notation) to traverse the relationships
        // in a single optimized SQL query instead of the N+1 trap!
        return Course::with(['teachers.employee.user'])->findOrFail($courseId);
    } 
}