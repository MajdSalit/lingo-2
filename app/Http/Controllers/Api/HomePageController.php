<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Interfaces\AdminInterfaces\HomePageServiceInterface;
use Illuminate\Http\JsonResponse;

class HomePageController extends Controller
{
    public function __construct(
        private readonly HomePageServiceInterface $homePageService
    ) {}

    public function adminDashboard(): JsonResponse
    {
        $dashboardData = $this->homePageService->getAdminGetHomePageStats();

        return response()->json([
            'status' => true,
            'message' => 'dashboard returned successfully!',
            'data' => $dashboardData
        ], 200);
    }
}