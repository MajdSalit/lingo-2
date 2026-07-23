<?php
namespace App\Interfaces\AdminInterfaces;

interface HomePageServiceInterface{
    /**
     * Get the statistical data for the admin dashboard.
     *
     * @return array
     */
    public function getAdminGetHomePageStats():array;
}