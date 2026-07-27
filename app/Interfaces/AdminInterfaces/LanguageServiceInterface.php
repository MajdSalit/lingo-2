<?php
namespace App\Interfaces\AdminInterfaces;

use App\Models\Language;
use Illuminate\Database\Eloquent\Collection;

interface LanguageServiceInterface{
    public function getAllLanguages():Collection;
    //for cruds
    public function createLanguage(array $data): Language;
    public function deleteLanguage(int $id): bool;
    public function getLanguageCourses(int $id): Collection;
}