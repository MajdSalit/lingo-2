<?php
namespace App\Interfaces\AdminInterfaces;

use Illuminate\Pagination\LengthAwarePaginator;

interface StudentServiceInterface{
    public function getAllStudentsPaginated(int $perpage=8): LengthAwarePaginator;
}