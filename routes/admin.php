<?php

use App\Http\Controllers\Api\Admin\AdminPayrollController;
use App\Http\Controllers\Api\Admin\AdminReceiptController;
use App\Http\Controllers\Api\Admin\BonusController;
use App\Http\Controllers\Api\Admin\CashboxController;
use App\Http\Controllers\Api\Admin\CourseController;
use App\Http\Controllers\Api\Admin\EmployeeController;
use App\Http\Controllers\Api\Admin\FinanceController;
use App\Http\Controllers\Api\Admin\HomePageController;
use App\Http\Controllers\Api\Admin\InstituteController;
use App\Http\Controllers\Api\Admin\LanguageController;
use App\Http\Controllers\Api\Admin\LibraryController;
use App\Http\Controllers\Api\Admin\ProfileController;
use App\Http\Controllers\Api\Admin\ReportsController;
use App\Http\Controllers\Api\Admin\RemovedUserController;
use App\Http\Controllers\Api\Admin\ScheduleController;
use App\Http\Controllers\Api\Admin\StudentController;
use App\Http\Controllers\Api\AuthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin routes
|--------------------------------------------------------------------------
| Split out of routes/api.php on 2026-08-17 (spec §4.3). NO PREFIX — every
| URL here is flat and unchanged, because the Postman contract writes them
| flat. Registered under the `api` middleware and the /api prefix by
| RouteServiceProvider, exactly as api.php is.
*/

Route::middleware('auth:sanctum')->group(function () {

    Route::post('logout', [AuthController::class, 'logout']);
    Route::post('/createEmployee', [EmployeeController::class, 'createEmployee']);
    Route::get('/dashboard/admin', [HomePageController::class, 'adminDashboard']);
    Route::get('/getAllLanguages', [LanguageController::class, 'getAllLanguages']);

    // 1. Add Language
    Route::post('/addLanguage', [LanguageController::class, 'store']);

    // 2. Delete Language
    Route::delete('/languages/{id}', [LanguageController::class, 'destroy']);

    // 3. Get Courses for a specific Language
    Route::get('/languages/{id}/courses', [LanguageController::class, 'courses']);

    Route::get('/courses/{id}/details', [CourseController::class, 'getCourseDetails']);
    // getting all the students
    Route::get('/getAllStudent', [StudentController::class, 'getAllStudent']);

    Route::get('/getStudentDetails/{id}', [StudentController::class, 'getStudentDetails']);

    Route::post('/blacklistStudent/{id}', [StudentController::class, 'blacklist']);

    // Add this with your other student-specific POST routes
    Route::post('/students/{id}/notes', [StudentController::class, 'storeNote']);

    Route::get('/getAllStaff', [EmployeeController::class, 'getAllStaff']);

    /**
     * ----------------------------------------------------------
     *  Admin > Library
     * ----------------------------------------------------------
     */
    Route::get('/getAllLanguagesFiles', [LibraryController::class, 'getAllLanguagesFiles']);
    Route::get('/getAllPlacementTestFiles', [LibraryController::class, 'getAllPlacementTestFiles']);
    Route::post('/addTestFile', [LibraryController::class, 'addTestFile']);
    Route::post('/editTestFile/{id}', [LibraryController::class, 'editTestFile']);
    Route::delete('/deleteTestFile/{id}', [LibraryController::class, 'deleteTestFile']);

    /**
     * ----------------------------------------------------------
     *  Admin > Settings
     * ----------------------------------------------------------
     */
    Route::get('/getPersonalInformation', [ProfileController::class, 'getPersonalInformation']);
    Route::post('/updatePersonalInformation', [ProfileController::class, 'updatePersonalInformation']);
    Route::post('/updateAvatar', [ProfileController::class, 'updateAvatar']);

    Route::get('/getInstituteInformation', [InstituteController::class, 'getInstituteInformation']);
    Route::put('/updateInstituteInformation', [InstituteController::class, 'updateInstituteInformation']);

    Route::get('/getInstituteWorkingHours', [InstituteController::class, 'getInstituteWorkingHours']);
    Route::put('/editInstituteWorkingHours', [InstituteController::class, 'editInstituteWorkingHours']);

    Route::get('/getAllRemovedUsers', [RemovedUserController::class, 'getAllRemovedUsers']);
    Route::post('/activateRemovedUser/{id}', [RemovedUserController::class, 'activateRemovedUser']);

    Route::get('/getAllInvoices', [FinanceController::class, 'getAllInvoices']);
    Route::get('/getSalaries', [FinanceController::class, 'getSalaries']);
    Route::patch('/editSalary/{employeeId}', [FinanceController::class, 'editSalary']);
    /**
     * ----------------------------------------------------------
     *  Admin > Finanace contract (2026-08-17)
     * ----------------------------------------------------------
     * The 27 endpoints of the `Finanace` Postman collection. Design in
     * docs/superpowers/specs/2026-08-17-admin-finance-contract-design.md,
     * plan in docs/superpowers/plans/2026-08-17-admin-finance-contract.md.
     *
     * URLs are flat and unprefixed because the contract writes them that
     * way, matching the Admin routes above.
     */

    // Payroll (spec §5.1). Pay is per session; hours and hourRate are derived
    // and reported, never stored (spec §3). The two POSTs delegate to the
    // Accountant's payroll_periods ladder rather than duplicating it — one
    // definition of "approved", one audit trail (spec §4.2).
    //
    // NOT ROLE-GATED. The contract describes approval and fund confirmation as
    // the manager's, and this API still has no authorization layer (spec §7).
    // This is the headline open item for the permissions phase.
    Route::get('/getPayroll', [AdminPayrollController::class, 'index']);
    Route::get('/getPayrollDetails/{teacherId}', [AdminPayrollController::class, 'details']);
    Route::post('/approvePayrollReport/{reportId}', [AdminPayrollController::class, 'approve']);
    Route::post('/confirmPayrollFund/{reportId}', [AdminPayrollController::class, 'confirmFunds']);

    // Cashbox (spec §5.2). Deliberately NOT cached — a stale balance is a money
    // bug, not a slow page.
    Route::get('/getCashbox', [CashboxController::class, 'index']);
    Route::post('/addTransaction', [CashboxController::class, 'storeTransaction']);
    // ⚠️ The Postman entry for this one is EMPTY — no body, no response example.
    // Its direction (accountant -> admin), request body and response shape are all
    // inferred from the endpoint registered below it (spec §8 item 2).
    Route::post('/cashbox/handover', [CashboxController::class, 'handover']);
    Route::get('/finance/accountant-cashbox', [CashboxController::class, 'accountantCashbox']);

    // Reports (spec §5.3). All figures in SYP, overriding the contract's USD
    // (spec §1 decision 9). These three are the cached reads of spec §4.5.
    Route::get('/getReportsOverview', [ReportsController::class, 'overview']);
    Route::get('/getFinancialReports', [ReportsController::class, 'financial']);
    Route::get('/getInventoryReports', [ReportsController::class, 'inventory']);

    // Complaints and announcements sit on ReportsService because the Postman
    // folder groups them there (spec §4.1) — they are not reports, and the
    // permissions phase will want them in three separate permission groups.
    Route::get('/getComplaints', [ReportsController::class, 'complaints']);
    Route::patch('/resolveComplaint/{id}', [ReportsController::class, 'resolveComplaint']);

    // The announcements read deliberately crosses the branch boundary:
    // announcements.branch_id is nullable for institute-wide posts, so the caller
    // sees their own branch PLUS the global rows. It is the one read in this
    // phase that does so, and the contract's example carries no pagination block.
    Route::get('/getAnnouncements', [ReportsController::class, 'announcements']);
    Route::post('/addAnnouncement', [ReportsController::class, 'storeAnnouncement']);
    Route::put('/editAnnouncement/{id}', [ReportsController::class, 'updateAnnouncement']);
    Route::delete('/deleteAnnouncement/{id}', [ReportsController::class, 'deleteAnnouncement']);

    // Schedule (spec §5.4). Not cached — date-keyed and it changes hourly.
    // Holidays ARE cached: they change a few times a year.
    Route::get('/getScheduleSessions', [ScheduleController::class, 'sessions']);
    Route::get('/getAppointments', [ScheduleController::class, 'appointments']);
    Route::get('/getHolidays', [ScheduleController::class, 'holidays']);
    Route::post('/addHoliday', [ScheduleController::class, 'storeHoliday']);

    // Registration receipts (spec §5.5). The accountant COLLECTS on these via
    // POST /accountant/registration/receipts/{id}/collect; this is the missing
    // SEND side. The student and course arrive as NAMES, not ids — an ambiguous
    // or unmatched name is a 422 with nothing written, never a guess.
    Route::get('/getRegistrationReceipts', [AdminReceiptController::class, 'index']);
    Route::post('/sendRegistrationReceipt', [AdminReceiptController::class, 'send']);

    // Bonuses are commissions — rows in employee_ledgers (spec §5.6). The list
    // returns both hand-granted and auto-earned rows so the totals match payroll,
    // but editBonus and deleteBonus refuse any row carrying a source_type: an
    // automatically earned commission is not the admin's to rewrite.
    Route::get('/getBonuses', [BonusController::class, 'index']);
    Route::post('/addBonus', [BonusController::class, 'store']);
    Route::put('/editBonus/{id}', [BonusController::class, 'update']);
    Route::delete('/deleteBonus/{id}', [BonusController::class, 'destroy']);
});
