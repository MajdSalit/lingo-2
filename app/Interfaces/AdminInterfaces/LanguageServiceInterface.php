<?php
namespace App\Interfaces\AdminInterfaces;

use Illuminate\Database\Eloquent\Collection;

interface LanguageServiceInterface{
    public function getAllLanguages():Collection;
}