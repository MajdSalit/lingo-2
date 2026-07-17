<?php

namespace App\Services;

use App\Interfaces\StudentServiceInterface;
use App\Models\Student;
use Illuminate\Database\Eloquent\Collection;

class StudentService implements StudentServiceInterface
{
    /**
     * Retrieve all students. 
     * (Remember: Our BelongsToBranch trait will automatically filter this!)
     */
    public function getAllStudents(): Collection
    {
        // Future CDC Logic: Filtering, pagination, sorting
        return Student::all();
    }

    /**
     * Register a new student into the system.
     */
    public function registerStudent(array $data): Student
    {
        // Future CDC Logic: 
        // 1. Create User account
        // 2. Assign primary/secondary roles
        // 3. Create Student profile linked to branch and area
        // 4. Dispatch "StudentRegistered" event for emails
        
        return new Student(); // Placeholder return
    }
}