<?php
namespace App\Services;

use App\Interfaces\AdminInterfaces\LanguageServiceInterface;
use App\Models\Course;
use App\Models\Language;
use App\Models\Level;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Override;

class LanguageService implements LanguageServiceInterface{
    #[Override]
    public function getAllLanguages()
    {
        $allLanguages = Language::pluck('name');
        Log::info($allLanguages);

        return;
    }
}