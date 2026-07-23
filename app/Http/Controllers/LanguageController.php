<?php

namespace App\Http\Controllers;

use App\Interfaces\AdminInterfaces\LanguageServiceInterface;
use Illuminate\Http\Request;

class LanguageController extends Controller
{
    public function __construct(private readonly LanguageServiceInterface $languageService){}
    public function getAllLanguages(){
        $allLanguages = $this->languageService->getAllLanguages();

        return response()->json([
            'status' => true,
            'message' => 'languages returned successfully!',
            'data' => $allLanguages
        ], 200);
    }
}
