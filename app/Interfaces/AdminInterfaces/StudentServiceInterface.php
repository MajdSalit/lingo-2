<?php
namespace App\Interfaces\AdminInterfaces;

use App\Models\Student;
use Illuminate\Pagination\LengthAwarePaginator;

interface StudentServiceInterface{
    public function getAllStudentsPaginated(int $perpage=8): LengthAwarePaginator;
    public function getStudentDetails(int $id): Student;
    public function blacklistStudent(int $studentId, int $adminId, string $reason): void;
    public function addNoteToStudent(int $studentId, int $adminId, string $note): void;
}