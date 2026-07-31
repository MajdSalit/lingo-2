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

    #[Override]
    public function getStudentDetails(int $id): Student
    {
        return Student::with([
            'user', 
            // Gets the Area, and the Governorate attached to that Area!
            'residenceArea.governorate', 
            // Gets the enrolled courses and their academic levels
            'courses.level', 
            // Gets the notes, ordered by the newest first
            'notes' => function($query) { 
                $query->latest(); 
            }
        ])->findOrFail($id);
    }

    #[Override]
    public function blacklistStudent(int $studentId, int $adminId, string $reason): void
    {
        // 1. Ensure the student actually exists before trying to blacklist them
        $student = Student::findOrFail($studentId);

        // 2. Create the blacklist record using the relationship
        $student->blacklist()->create([
            'admin_id'    => $adminId,
            'reason' => $reason, // Mapping CDC 'reason' to DB 'description'
        ]);

        /* * ARCHITECTURAL QUESTION FOR YOU: 
         * Should we also deactivate the user's account so they can't log in anymore? 
         * If yes, uncomment this line:
         * * $student->user()->update(['is_active' => false]);
         */
    }

    #[Override]
    public function addNoteToStudent(int $studentId, int $adminId, string $note): void
    {
        $student = Student::findOrFail($studentId);

        // Utilize the 'notes()' relationship we created on the Student model earlier
        $student->notes()->create([
            'admin_id'    => $adminId,
            'description' => $note, // Map the 'note' payload to the 'description' column
        ]);
    }
}