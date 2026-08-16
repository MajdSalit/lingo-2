<?php

use App\Http\Controllers\Api\Accountant\BootstrapController;
use App\Http\Controllers\Api\Accountant\CertificateController;
use App\Http\Controllers\Api\Accountant\CourseController as AccountantCourseController;
use App\Http\Controllers\Api\Accountant\DashboardController;
use App\Http\Controllers\Api\Accountant\ExchangeRateController;
use App\Http\Controllers\Api\Accountant\FinancialReportController;
use App\Http\Controllers\Api\Accountant\InventoryController;
use App\Http\Controllers\Api\Accountant\PayrollController as AccountantPayrollController;
use App\Http\Controllers\Api\Accountant\RegistrationReceiptController;
use App\Http\Controllers\Api\Accountant\ShipmentController;
use App\Http\Controllers\Api\Accountant\StaffFeedController;
use App\Http\Controllers\Api\Accountant\StudentFinanceController;
use App\Http\Controllers\Api\Accountant\SystemController;
use App\Http\Controllers\Api\Accountant\TreasuryController;
use App\Http\Controllers\Api\Accountant\UserController as AccountantUserController;
use App\Http\Controllers\Api\Admin\CourseController;
use App\Http\Controllers\Api\Admin\EmployeeController;
use App\Http\Controllers\Api\Admin\FinanceController;
use App\Http\Controllers\Api\Admin\HomePageController;
use App\Http\Controllers\Api\Admin\InstituteController;
use App\Http\Controllers\Api\Admin\LanguageController;
use App\Http\Controllers\Api\Admin\LibraryController;
use App\Http\Controllers\Api\Admin\ProfileController;
use App\Http\Controllers\Api\Admin\RemovedUserController;
use App\Http\Controllers\Api\Admin\StudentController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\SecretaryController;
use App\Http\Controllers\Api\Student\CatalogController;
use App\Http\Controllers\Api\Student\CourseController as StudentCourseController;
use App\Http\Controllers\Api\Student\ExamController;
use App\Http\Controllers\Api\Student\HomeController;
use App\Http\Controllers\Api\Student\NotificationController;
use App\Http\Controllers\Api\Student\ProfileController as StudentProfileController;
use App\Http\Controllers\Api\Student\SessionController;
use App\Http\Controllers\Api\Student\ToolsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

// Public Route (No auth required to hit this)
Route::post('/login', [AuthController::class, 'login']);
Route::post('/register', [AuthController::class, 'register']);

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
     *  Student role — 21 endpoints from the frontend CDC
     * ----------------------------------------------------------
     * Paths are cleaned from the CDC (which carries literal spaces in
     * "Book _appointment", "renew_ course" and the "course_ id" query key)
     * and all response/request keys are snake_case.
     */
    Route::prefix('v1')->group(function () {
        //home page
        Route::get('/getHomePage', [HomeController::class, 'getHomePage']);


        // Catalog
        Route::get('/courses', [CatalogController::class, 'featuredCourses']);
        Route::get('/faculty', [CatalogController::class, 'faculty']);
        Route::get('/languages', [CatalogController::class, 'languages']);
        Route::get('/working-hours', [CatalogController::class, 'workingHours']);

        // Courses
        Route::get('/courses/my-courses', [StudentCourseController::class, 'myCourses']);
        Route::get('/courses-completed', [StudentCourseController::class, 'completed']);
        Route::get('/my-course-details', [StudentCourseController::class, 'details']);
        Route::post('/book-appointment', [StudentCourseController::class, 'bookAppointment']);
        Route::post('/renew-course', [StudentCourseController::class, 'renew']);

        // Exams
        Route::get('/exams/questions', [ExamController::class, 'questions']);
        Route::post('/exams/submit', [ExamController::class, 'submit']);
        Route::post('/international-exam-request', [ExamController::class, 'internationalRequest']);

        // Sessions
        Route::get('/booked-sessions', [SessionController::class, 'booked']);
        Route::get('/session-instructors', [SessionController::class, 'instructors']);
        Route::get('/instructor-schedule', [SessionController::class, 'instructorSchedule']);
        Route::post('/book-session', [SessionController::class, 'book']);

        // Profile
        Route::get('/profile', [StudentProfileController::class, 'show']);
        // PUT is what the contract documents, but PHP does not populate $_FILES on PUT,
        // so the avatar upload only works over POST. Both verbs hit the same handler.
        Route::match(['put', 'post'], '/update-profile', [StudentProfileController::class, 'update']);

        // Tools
        Route::get('/tools', [ToolsController::class, 'index']);

        // Notifications
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/fcm-token', [NotificationController::class, 'storeFcmToken']);
    });

    /*
    |--------------------------------------------------------------------------
    | Accountant role
    |--------------------------------------------------------------------------
    */
    Route::prefix('accountant')->group(function () {

        Route::get('/system/bootstrap', [BootstrapController::class, 'index']);

        Route::get('/users', [AccountantUserController::class, 'index']);
        Route::post('/users', [AccountantUserController::class, 'store']);

        Route::get('/settings/exchange-rates', [ExchangeRateController::class, 'show']);
        Route::put('/settings/exchange-rates', [ExchangeRateController::class, 'update']);
        Route::get('/settings/exchange-rates/history', [ExchangeRateController::class, 'history']);

        Route::get('/treasury/transactions', [TreasuryController::class, 'index']);
        Route::post('/treasury/transactions', [TreasuryController::class, 'store']);
        Route::put('/treasury/transactions/{id}', [TreasuryController::class, 'update']);
        Route::post('/treasury/transactions/{id}/reverse', [TreasuryController::class, 'reverse']);
        Route::post('/treasury/closures', [TreasuryController::class, 'close']);
        Route::get('/treasury/usd-serials', [TreasuryController::class, 'serials']);

        Route::get('/financials/students', [StudentFinanceController::class, 'index']);
        Route::post('/students', [StudentFinanceController::class, 'store']);
        Route::post('/financials/students/{id}/payments', [StudentFinanceController::class, 'payment']);
        Route::post('/financials/students/{id}/adjustments', [StudentFinanceController::class, 'adjustment']);
        Route::get('/reports/students/{id}/statement', [StudentFinanceController::class, 'statement']);
        Route::get('/financials/receipts/{id}/print', [StudentFinanceController::class, 'receipt']);

        Route::post('/attendance/sessions', [StudentFinanceController::class, 'attendance']);

        // Student financials and the registration collection queue (phase 4, spec §4
        // endpoints 6-10). All five are the caller's own branch: the summary heads the
        // dues list above it, the fines list is that branch's receivables, and both
        // writes are fenced inside their services — 403, nothing written.
        //
        // '/financials/students/summary' cannot be captured as an id: the only other
        // route under that prefix is the exact '/financials/students' above, and the two
        // '/financials/students/{id}/...' routes are POSTs that carry a further segment.
        Route::get('/financials/students/summary', [StudentFinanceController::class, 'summary']);
        Route::get('/financials/fines', [StudentFinanceController::class, 'fines']);
        Route::post('/financials/fines/{id}/pay', [StudentFinanceController::class, 'payFine']);
        Route::get('/registration/receipts', [RegistrationReceiptController::class, 'index']);
        Route::post('/registration/receipts/{id}/collect', [RegistrationReceiptController::class, 'collect']);

        Route::post('/students/{id}/withdraw', [StudentFinanceController::class, 'withdraw']);

        Route::get('/certificates', [CertificateController::class, 'index']);
        Route::put('/certificates/{id}/status', [CertificateController::class, 'updateStatus']);

        Route::get('/payroll/consolidated', [AccountantPayrollController::class, 'consolidated']);
        Route::post('/payroll/consolidated/submit-for-approval', [AccountantPayrollController::class, 'submit']);
        Route::get('/payroll/deductions-log', [AccountantPayrollController::class, 'deductions']);
        Route::post('/financials/instructors/{id}/payout', [AccountantPayrollController::class, 'payout']);
        Route::get('/instructors/{id}/timesheet', [AccountantPayrollController::class, 'timesheet']);
        Route::post('/payroll/advances', [AccountantPayrollController::class, 'storeAdvance']);
        Route::put('/payroll/advances/{id}/action', [AccountantPayrollController::class, 'actionAdvance']);

        // The pre-closure count (phase 4, spec §4 endpoint 11). A POST that writes
        // nothing: the cashier states what they counted and gets the system's figure
        // back. Registered before '/treasury/closures' would matter only if that were a
        // parameterised route — it is not, both are literals — but literal-first is the
        // rule here.
        Route::post('/treasury/closures/verify', [TreasuryController::class, 'verifyClosure']);

        // The payroll period's approval ladder (phase 4, spec §2.6, endpoints 12-16) and
        // the two per-record operations it gates (endpoints 17-18). {period} is the
        // project's M-Y form, 'Aug-2026'; {id} is the composite 'EMP-12' / 'TCH-12' of
        // spec §2.7, because teachers and staff are paid from two different tables.
        //
        // Every one of them is fenced to the caller's own branch inside the service.
        // THEY ARE NOT ROLE-GATED: the contract describes approval, rejection and the
        // funds transfer as the manager's ('من المدير'), and this API still has no
        // authorization layer (spec §6). Recorded as the phase's headline open item.
        //
        // '/payroll/consolidated/{period}/...' cannot collide with the two literal
        // '/payroll/consolidated' routes above: those carry no further segment, and
        // 'submit-for-approval' is a POST on the bare prefix.
        Route::put('/payroll/consolidated/{period}/approve', [AccountantPayrollController::class, 'approve']);
        Route::put('/payroll/consolidated/{period}/reject', [AccountantPayrollController::class, 'reject']);
        Route::post('/payroll/consolidated/{period}/request-funds', [AccountantPayrollController::class, 'requestFunds']);
        // The literal '/funds-transfer/confirm' is registered before the bare
        // '/funds-transfer' out of habit; the two differ by method, so the order is not
        // load-bearing here.
        Route::put('/payroll/consolidated/{period}/funds-transfer/confirm', [AccountantPayrollController::class, 'confirmFunds']);
        Route::post('/payroll/consolidated/{period}/funds-transfer', [AccountantPayrollController::class, 'fundsTransfer']);
        Route::put('/payroll/records/{id}', [AccountantPayrollController::class, 'updateRecord']);
        Route::post('/payroll/records/{id}/pay', [AccountantPayrollController::class, 'payRecord']);

        Route::get('/reports/financial/summary', [FinancialReportController::class, 'summary']);
        Route::get('/reports/branches/comparison', [FinancialReportController::class, 'comparison']);
        Route::post('/reports/export', [FinancialReportController::class, 'export']);

        // The two v4 report breakdowns (phase 4, spec §4 endpoints 19-20). Both are the
        // caller's own branch, like '/reports/financial/summary' above and unlike
        // '/reports/branches/comparison' — they read that branch's treasury log.
        Route::get('/reports/financial/revenue-sources', [FinancialReportController::class, 'revenueSources']);
        Route::get('/reports/financial/monthly-breakdown', [FinancialReportController::class, 'monthlyBreakdown']);

        // Inventory & shipping (phase 2). The two reads are open to every branch,
        // because looking at another location's shelf is the point of them; the
        // supply-request writes are fenced by branch inside the service (spec §2.2).
        Route::get('/inventory/main', [InventoryController::class, 'main']);
        Route::get('/inventory/branch/{branchId}', [InventoryController::class, 'branch']);
        Route::post('/inventory/requests', [InventoryController::class, 'storeRequest']);
        // Before /{id}: registered the other way round, 'action' would be captured as an
        // id and every approval would be routed to the editor.
        Route::put('/inventory/requests/{id}/action', [InventoryController::class, 'actionRequest']);
        Route::put('/inventory/requests/{id}', [InventoryController::class, 'updateRequest']);
        Route::delete('/inventory/requests/{id}', [InventoryController::class, 'cancelRequest']);

        // Adjustments and reconciliation. Both writes are fenced to the caller's own
        // branch inside the service; the read lists that branch's open counts.
        Route::post('/inventory/adjustments', [InventoryController::class, 'adjust']);
        // Before the bare /inventory/reconciliation out of habit — the two differ by
        // method, so the order is not load-bearing here, but literal-first is the rule.
        Route::post('/inventory/reconciliation/apply', [InventoryController::class, 'applyReconciliation']);
        Route::get('/inventory/reconciliation', [InventoryController::class, 'reconciliation']);

        // Handing an item to a student. Fenced to the caller's own branch AND to the
        // student's arrears, which the service asks StudentFinanceService for rather
        // than deriving (spec §2.9).
        Route::post('/students/{id}/deliverables/claim', [InventoryController::class, 'claimDeliverable']);

        // Stocking a shelf, dispensing over the counter, and the log of what went out
        // (phase 4, spec §4 endpoints 1-4). The two writes under /branch/{branchId} are
        // fenced to the caller's own branch inside the service — 403, nothing written —
        // while the operations log is a read and, like the stock reads above, is open to
        // any branch. The location for /main/items is resolved from
        // branches.is_main_warehouse, so that URL carries no branch segment at all.
        //
        // Registered after '/inventory/branch/{branchId}': that route is a GET and these
        // add a segment, so the order is not load-bearing here, but literal-last keeps
        // the block readable.
        Route::post('/inventory/branch/{branchId}/items', [InventoryController::class, 'storeItem']);
        Route::post('/inventory/main/items', [InventoryController::class, 'storeMainItem']);
        Route::post('/inventory/branch/{branchId}/dispense', [InventoryController::class, 'dispense']);
        Route::get('/inventory/branch/{branchId}/operations', [InventoryController::class, 'operations']);

        // Shipments. The board is cross-branch like the stock reads; the ladder is
        // fenced by branch inside the service — the source dispatches, the target
        // receives, either may cancel (spec §2.2).
        Route::get('/shipments', [ShipmentController::class, 'index']);
        Route::post('/shipments', [ShipmentController::class, 'store']);
        Route::put('/shipments/{id}/status', [ShipmentController::class, 'updateStatus']);
        // The RECEIVING branch's assertion that a waybill arrived (phase 4, spec §2.10,
        // endpoint 24). Addressed by tracking number rather than by shipment id, because
        // the paper reaches the counter before the row sometimes does — and it does NOT
        // flip the shipment's status, which stays the sender's explicit ladder move
        // above. 'receipts' is a literal segment and '/shipments/{id}/status' carries a
        // further segment of its own, so the two cannot collide.
        Route::post('/shipments/receipts/confirm', [ShipmentController::class, 'confirmReceipt']);

        // System administration (phase 3). Read-only: the trail is written by
        // AuditLogger from inside the operations it describes, never through an
        // endpoint (spec §2.3). Scoped to the caller's branch plus the branchless
        // rows a console or scheduled operation leaves behind (spec §4.1).
        Route::get('/system/audit-logs', [SystemController::class, 'auditLogs']);

        // Backups (phase 3). Institute-wide, not branch-scoped — a database dump is not
        // per-branch (spec §4.1) — and deliberately not cached: a stale backup list is a
        // safety problem, not a performance one (spec §5). There is no download route:
        // the dump lands on the `local` disk, which is not web-reachable.
        Route::post('/system/backups', [SystemController::class, 'createBackup']);
        Route::get('/system/backups', [SystemController::class, 'backups']);

        // Courses and cohorts (phase 3). The list is the caller's own branch, because
        // occupancy and expected revenue are that branch's numbers (spec §4.1); the
        // batch write is fenced to it inside the service. Route order is not
        // load-bearing here: /courses/batches is a POST and the only other nested route
        // is a GET on /courses/{id}/contract-pdf, so `batches` can never be captured as
        // an id.
        Route::get('/courses', [AccountantCourseController::class, 'index']);
        Route::post('/courses/batches', [AccountantCourseController::class, 'storeBatch']);
        Route::get('/courses/{id}/contract-pdf', [AccountantCourseController::class, 'contractPdf']);

        // The accountant's inbox (phase 3). Both reads are the caller's own branch —
        // unlike the shipping board there is nothing cross-branch about an inbox — and
        // the one write is fenced to it inside the service (spec §4.1).
        //
        Route::get('/notifications', [StaffFeedController::class, 'notifications']);
        Route::get('/tasks', [StaffFeedController::class, 'tasks']);
        Route::put('/tasks/{id}/status', [StaffFeedController::class, 'updateTaskStatus']);

        // The inbox's write side (phase 4, spec §2.1, endpoints 5, 21 and 23). For three
        // phases there was no POST here because the contract had none; v4 makes the
        // accountant a sender, and 'read_at' — built in Phase 3 with nothing able to set
        // it — finally has the write it was for.
        //
        // There is no new route for endpoint 22: 'GET /tasks?direction=sent' is the GET
        // above with a query parameter, so the same route answers both directions and
        // an absent 'direction' still means the branch's incoming inbox.
        //
        // '/notifications/{id}/read' cannot collide with the bare '/notifications': that
        // one is a GET and the POST below carries no further segment.
        Route::put('/notifications/{id}/read', [StaffFeedController::class, 'markNotificationRead']);
        Route::post('/notifications', [StaffFeedController::class, 'storeNotification']);
        Route::post('/tasks', [StaffFeedController::class, 'storeTask']);

        // The landing page (phase 4, spec §2.8-2.9, endpoints 25-27). Both reads are the
        // caller's own branch; the feed is additionally the caller's own EMPLOYEE, because
        // what it hides is hidden per person.
        //
        // The DELETE deletes nothing. `audit_logs` is append-only by design (Phase 3
        // §2.3) and letting a dashboard erase the audit trail would be the worst change
        // in this project — so the contract's verb is honoured at the URL and what it
        // removes is a row in `dashboard_activity_dismissals`, which hides the line from
        // one accountant's feed and from nobody else's. The line stays, and
        // GET /system/audit-logs above keeps serving it to everyone including them.
        //
        // ⚠️ Both read SHAPES are inferred, not contracted: the v4 descriptions say
        // AccDashboardContainer.jsx was never supplied and the shapes were read off the
        // View's props (spec §2.9). Expect these two to be reshaped.
        //
        // '/dashboard/activities/{id}' cannot collide with '/dashboard/activities': that
        // one is a GET and carries no further segment.
        Route::get('/dashboard/overview', [DashboardController::class, 'overview']);
        Route::get('/dashboard/activities', [DashboardController::class, 'activities']);
        Route::delete('/dashboard/activities/{id}', [DashboardController::class, 'destroyActivity']);
    });

});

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


/**
 * ----------------------------------------------------------
 *  Secretary API's by Komei.A.Fakeher 7/22/2026
 * ----------------------------------------------------------
 */

Route::get('/Dashboard',[SecretaryController::class, 'getDashboard']);//->middleware('auth:sanctum');
// student management
Route::get('/getAllStudents',[SecretaryController::class, 'getAllStudents']);//->middleware('auth:sanctum');
Route::post('/viewStudentCard',[SecretaryController::class, 'viewStudentCard']);//->middleware('auth:sanctum');
// sessions management

