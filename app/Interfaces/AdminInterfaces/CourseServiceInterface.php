<?php 
namespace App\Interfaces\AdminInterfaces;

use App\Models\Course;

interface CourseServiceInterface{
    public function getCourseDetails(int $courseId):Course;
}