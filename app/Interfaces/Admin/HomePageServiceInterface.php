<?php

namespace App\Interfaces\Admin;

interface HomePageServiceInterface
{
    /**
     * Get the statistical data for the admin dashboard.
     */
    public function getAdminGetHomePageStats(): array;
}
