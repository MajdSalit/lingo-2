<?php

use App\Http\Controllers\Api\AuthController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Shared / public routes
|--------------------------------------------------------------------------
| On 2026-08-17 the role blocks that used to live here moved out into
| routes/admin.php, routes/accountant.php, routes/student.php and
| routes/secretary.php (spec §4.3). Every one of those files is loaded with
| the same `api` middleware and the same /api prefix as this one, so not a
| single URL changed. What is left here is what belongs to no single role.
*/

// Public Route (No auth required to hit this)
Route::post('/login', [AuthController::class, 'login']);
Route::post('/register', [AuthController::class, 'register']);

/**
 * ----------------------------------------------------------
 *  Payroll — DISABLED 2026-08-09
 * ----------------------------------------------------------
 * Parked pending a team decision on the approval flow (rejection +
 * resubmission has no representation in the current schema).
 *
 * Do not re-enable as-is: all three were broken. The route method names
 * don't exist on the controllers, PayrollService eager-loads a non-existent
 * `teacher.user` relation, the archive PDF is never written (dompdf absent),
 * and these routes sat outside the auth:sanctum group above.
 * (PayrollApprovalService not implementing its interface was fixed in 4f99766.)
 */
// Route::get('/payrolls', [PayrollController::class, 'getMonthlyOverview']);

// Route::patch('/payrolls/approve', [PayrollApprovalController::class, 'approveMonth']);

// Route::get('/finance/payrolls/archive/{year}/{month}', [PayrollController::class, 'downloadArchive']);
/*used for testing the data laravel recieves from jmeter requests
//guide on using this API:
1-first of all you point the jmeter request on this API
2-launch the request
3-open the following path Lingo/storage/logs/laravel.log
4-check the values that appear at the end of the log*/
Route::post('/test-jmeter', function (Request $request) {
    Log::info('--- JMeter Request Received ---');
    Log::info('Headers:', $request->headers->all());
    Log::info('Raw Body:', [$request->getContent()]);
    Log::info('Parsed Data:', $request->all());

    return response()->json(['status' => 'received']);
});
