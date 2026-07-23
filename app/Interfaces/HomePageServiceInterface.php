<?php
namespace App\Interfaces;

interface HomePageServiceInterface{
    /**
     * Get the statistical data for the admin dashboard.
     *
     * @return array
     */
    public function getAdminGetHomePageStats():array;
}