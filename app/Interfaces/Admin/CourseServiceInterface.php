<?php

namespace App\Interfaces\Admin;

use App\Models\Course;

interface CourseServiceInterface
{
    public function getCourseDetails(int $courseId): Course;
}
