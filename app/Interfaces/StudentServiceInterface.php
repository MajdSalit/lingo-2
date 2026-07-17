<?php

namespace App\Interfaces;

use Illuminate\Database\Eloquent\Collection;
use App\Models\Student;

interface StudentServiceInterface
{
    public function getAllStudents(): Collection;
    public function registerStudent(array $data): Student;
}