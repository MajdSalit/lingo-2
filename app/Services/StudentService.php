<?php

namespace App\Services;

use App\Interfaces\AdminInterfaces\StudentServiceInterface;
use App\Models\Student;
use Illuminate\Pagination\LengthAwarePaginator;
use Override;

class StudentService implements StudentServiceInterface 
{
    #[Override]
    public function getAllStudentsPaginated(int $perPage = 8): LengthAwarePaginator
    {
        // 1. Eager load the user profile (for the name) 
        // 2. Eager load courses (to check the pivot 'ended' status)
        // 3. Paginate the database query instead of using ->get()
        return Student::with(['user', 'courses'])->paginate($perPage);
    }
}