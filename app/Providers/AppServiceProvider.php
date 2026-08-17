<?php

namespace App\Providers;

use App\Decorators\Accountant\AccountantPayrollService\CachedAccountantPayrollService;
use App\Decorators\Accountant\AccountantPayrollService\LoggedAccountantPayrollService;
use App\Decorators\Accountant\CourseBatchService\CachedCourseBatchService;
use App\Decorators\Accountant\CourseBatchService\LoggedCourseBatchService;
use App\Decorators\Accountant\DashboardService\CachedDashboardService;
use App\Decorators\Accountant\DashboardService\LoggedDashboardService;
use App\Decorators\Accountant\ExchangeRateService\CachedExchangeRateService;
use App\Decorators\Accountant\ExchangeRateService\LoggedExchangeRateService;
use App\Decorators\Accountant\FinancialReportService\CachedFinancialReportService;
use App\Decorators\Accountant\FinancialReportService\LoggedFinancialReportService;
use App\Decorators\Accountant\InventoryService\CachedInventoryService;
use App\Decorators\Accountant\InventoryService\LoggedInventoryService;
use App\Decorators\Accountant\RegistrationReceiptService\CachedRegistrationReceiptService;
use App\Decorators\Accountant\RegistrationReceiptService\LoggedRegistrationReceiptService;
use App\Decorators\Accountant\ShipmentService\CachedShipmentService;
use App\Decorators\Accountant\ShipmentService\LoggedShipmentService;
use App\Decorators\Accountant\StaffFeedService\CachedStaffFeedService;
use App\Decorators\Accountant\StaffFeedService\LoggedStaffFeedService;
use App\Decorators\Accountant\StudentFinanceService\CachedStudentFinanceService;
use App\Decorators\Accountant\StudentFinanceService\LoggedStudentFinanceService;
use App\Decorators\Accountant\SystemService\CachedSystemService;
use App\Decorators\Accountant\SystemService\LoggedSystemService;
use App\Decorators\Accountant\TreasuryService\CachedTreasuryService;
use App\Decorators\Accountant\TreasuryService\LoggedTreasuryService;
use App\Decorators\Admin\AdminPayrollService\LoggedAdminPayrollService;
use App\Decorators\Admin\AdminReceiptService\LoggedAdminReceiptService;
use App\Decorators\Admin\BonusService\LoggedBonusService;
use App\Decorators\Admin\CashboxService\LoggedCashboxService;
use App\Decorators\Admin\CourseService\CachedCourseService;
use App\Decorators\Admin\CourseService\LoggedCourseService;
use App\Decorators\Admin\FinanceService\CachedFinanceService;
use App\Decorators\Admin\FinanceService\LoggedFinanceService;
use App\Decorators\Admin\InstituteService\CachedInstituteService;
use App\Decorators\Admin\InstituteService\LoggedInstituteService;
use App\Decorators\Admin\LibraryFileService\CachedLibraryFileService;
use App\Decorators\Admin\LibraryFileService\LoggedLibraryFileService;
use App\Decorators\Admin\PlacementTestService\CachedPlacementTestService;
use App\Decorators\Admin\PlacementTestService\LoggedPlacementTestService;
use App\Decorators\Admin\ProfileService\CachedProfileService;
use App\Decorators\Admin\ProfileService\LoggedProfileService;
use App\Decorators\Admin\RemovedUserService\CachedRemovedUserService;
use App\Decorators\Admin\RemovedUserService\LoggedRemovedUserService;
use App\Decorators\Admin\ReportsService\CachedReportsService;
use App\Decorators\Admin\ReportsService\LoggedReportsService;
use App\Decorators\Admin\ScheduleService\CachedScheduleService;
use App\Decorators\Admin\ScheduleService\LoggedScheduleService;
use App\Decorators\Admin\WorkingHoursService\CachedWorkingHoursService;
use App\Decorators\Admin\WorkingHoursService\LoggedWorkingHoursService;
use App\Decorators\Student\StudentCatalogService\CachedStudentCatalogService;
use App\Decorators\Student\StudentCatalogService\LoggedStudentCatalogService;
use App\Decorators\Student\StudentCourseService\CachedStudentCourseService;
use App\Decorators\Student\StudentCourseService\LoggedStudentCourseService;
use App\Decorators\Student\StudentExamService\CachedStudentExamService;
use App\Decorators\Student\StudentExamService\LoggedStudentExamService;
use App\Decorators\Student\StudentNotificationService\CachedStudentNotificationService;
use App\Decorators\Student\StudentNotificationService\LoggedStudentNotificationService;
use App\Decorators\Student\StudentProfileService\CachedStudentProfileService;
use App\Decorators\Student\StudentProfileService\LoggedStudentProfileService;
use App\Decorators\Student\StudentSessionService\CachedStudentSessionService;
use App\Decorators\Student\StudentSessionService\LoggedStudentSessionService;
use App\Decorators\Student\StudentToolsService\CachedStudentToolsService;
use App\Decorators\Student\StudentToolsService\LoggedStudentToolsService;
use App\Interfaces\Accountant\AccountantPayrollServiceInterface;
use App\Interfaces\Accountant\CourseBatchServiceInterface;
use App\Interfaces\Accountant\DashboardServiceInterface;
use App\Interfaces\Accountant\ExchangeRateServiceInterface;
use App\Interfaces\Accountant\FinancialReportServiceInterface;
use App\Interfaces\Accountant\InventoryServiceInterface;
use App\Interfaces\Accountant\RegistrationReceiptServiceInterface;
use App\Interfaces\Accountant\ShipmentServiceInterface;
use App\Interfaces\Accountant\StaffFeedServiceInterface;
use App\Interfaces\Accountant\StudentFinanceServiceInterface;
use App\Interfaces\Accountant\SystemServiceInterface;
use App\Interfaces\Accountant\TreasuryServiceInterface;
use App\Interfaces\Admin\AdminPayrollServiceInterface;
use App\Interfaces\Admin\AdminReceiptServiceInterface;
use App\Interfaces\Admin\BonusServiceInterface;
use App\Interfaces\Admin\CashboxServiceInterface;
use App\Interfaces\Admin\CourseServiceInterface;
use App\Interfaces\Admin\EmployeeServiceInterface;
use App\Interfaces\Admin\FinanceServiceInterface;
use App\Interfaces\Admin\HomePageServiceInterface;
use App\Interfaces\Admin\InstituteServiceInterface;
use App\Interfaces\Admin\LanguageServiceInterface;
use App\Interfaces\Admin\LibraryFileServiceInterface;
use App\Interfaces\Admin\PayrollApprovalServiceInterface;
use App\Interfaces\Admin\PayrollServiceInterface;
use App\Interfaces\Admin\PlacementTestServiceInterface;
use App\Interfaces\Admin\ProfileServiceInterface;
use App\Interfaces\Admin\RemovedUserServiceInterface;
use App\Interfaces\Admin\ReportsServiceInterface;
use App\Interfaces\Admin\ScheduleServiceInterface;
use App\Interfaces\Admin\StudentServiceInterface;
use App\Interfaces\Admin\WorkingHoursServiceInterface;
use App\Interfaces\AuthServiceInterface;
use App\Interfaces\FileStorageServiceInterface;
use App\Interfaces\SecretaryInterfaces\Student_Management\ISecretaryGetAllStudents;
use App\Interfaces\SecretaryInterfaces\Student_Management\ISecretaryViewStudentCard;
use App\Interfaces\Student\StudentCatalogServiceInterface;
use App\Interfaces\Student\StudentCourseServiceInterface;
use App\Interfaces\Student\StudentExamServiceInterface;
use App\Interfaces\Student\StudentNotificationServiceInterface;
use App\Interfaces\Student\StudentProfileServiceInterface;
use App\Interfaces\Student\StudentSessionServiceInterface;
use App\Interfaces\Student\StudentToolsServiceInterface;
use App\Listeners\SendEmailOtpNotification;
use App\Notifications\SendWhatsAppOtpNotification;
use App\Services\Accountant\AccountantPayrollService;
use App\Services\Accountant\CourseBatchService;
use App\Services\Accountant\DashboardService;
use App\Services\Accountant\ExchangeRateService;
use App\Services\Accountant\FinancialReportService;
use App\Services\Accountant\InventoryService;
use App\Services\Accountant\RegistrationReceiptService;
use App\Services\Accountant\ShipmentService;
use App\Services\Accountant\StaffFeedService;
use App\Services\Accountant\StudentFinanceService;
use App\Services\Accountant\SystemService;
use App\Services\Accountant\TreasuryService;
use App\Services\Admin\AdminPayrollService;
use App\Services\Admin\AdminReceiptService;
use App\Services\Admin\BonusService;
use App\Services\Admin\CashboxService;
use App\Services\Admin\CourseService;
use App\Services\Admin\EmployeeService;
use App\Services\Admin\FinanceService;
use App\Services\Admin\HomePageService;
use App\Services\Admin\InstituteService;
use App\Services\Admin\LanguageService;
use App\Services\Admin\LibraryFileService;
use App\Services\Admin\PayrollApprovalService;
use App\Services\Admin\PayrollService;
use App\Services\Admin\PlacementTestService;
use App\Services\Admin\ProfileService;
use App\Services\Admin\RemovedUserService;
use App\Services\Admin\ReportsService;
use App\Services\Admin\ScheduleService;
use App\Services\Admin\StudentService;
use App\Services\Admin\WorkingHoursService;
use App\Services\AuthService;
use App\Services\FileStorageService;
use App\Services\SecretaryServices\Student_Management\SecretaryGetAllStudentsService;
use App\Services\SecretaryServices\Student_Management\SecretaryViewStudentCardService;
use App\Services\Student\StudentCatalogService;
use App\Services\Student\StudentCourseService;
use App\Services\Student\StudentExamService;
use App\Services\Student\StudentNotificationService;
use App\Services\Student\StudentProfileService;
use App\Services\Student\StudentSessionService;
use App\Services\Student\StudentToolsService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        /*
         * Admin "Finanace" contract (2026-08-17), decorated per spec §4.5.
         *
         * Reports and Schedule are Logged(Cached(Base)): between them they hold the
         * five stable reads of this phase — the three computed reports, the
         * announcement board and the holiday calendar. Everything else on those two
         * interfaces passes straight through the cache layer, complaints most
         * deliberately: a support queue an hour out of date is a support failure.
         *
         * The other four are Logged(Base) with NO cache layer, and that is a
         * decision rather than an omission — the cashbox because a stale balance is
         * a money bug, payroll because its figures move with the approval ladder,
         * receipts because the counter collects against them, and bonuses because
         * they sum into payroll.
         *
         * A service that is not registered here fails to resolve, which is the
         * classic way an endpoint ships broken. AdminRouteCoverageTest asserts
         * every one of these six resolves.
         */
        $this->app->bind(ReportsServiceInterface::class, fn ($app) => new LoggedReportsService(
            new CachedReportsService($app->make(ReportsService::class))
        ));

        $this->app->bind(ScheduleServiceInterface::class, fn ($app) => new LoggedScheduleService(
            new CachedScheduleService($app->make(ScheduleService::class))
        ));

        $this->app->bind(AdminPayrollServiceInterface::class, fn ($app) => new LoggedAdminPayrollService($app->make(AdminPayrollService::class)));
        $this->app->bind(CashboxServiceInterface::class, fn ($app) => new LoggedCashboxService($app->make(CashboxService::class)));
        $this->app->bind(AdminReceiptServiceInterface::class, fn ($app) => new LoggedAdminReceiptService($app->make(AdminReceiptService::class)));
        $this->app->bind(BonusServiceInterface::class, fn ($app) => new LoggedBonusService($app->make(BonusService::class)));

        // Only trigger WhatsApp OTP listener on Registered event
        Event::listen(
            Registered::class,
            SendWhatsAppOtpNotification::class
        );

        Event::listen(
            Registered::class,
            SendEmailOtpNotification::class
        );

        // Bind the Auth Interface to the concrete Service
        $this->app->bind(AuthServiceInterface::class, AuthService::class);

        $this->app->bind(EmployeeServiceInterface::class, EmployeeService::class);

        $this->app->bind(HomePageServiceInterface::class, HomePageService::class);

        // Shared by every upload path (placement tests, avatars) — no decorators:
        // filesystem writes are not worth caching and the disk driver logs its own errors.
        $this->app->bind(FileStorageServiceInterface::class, FileStorageService::class);

        // When a Controller asks for CourseServiceInterface, assemble the AOP pipeline!
        $this->app->bind(CourseServiceInterface::class, function ($app) {

            // 1. Instantiate the absolute core (The Database logic)
            $baseService = $app->make(CourseService::class);

            // 2. Wrap it in the Caching Aspect
            $cachedService = new CachedCourseService($baseService);

            // 3. Wrap the Caching Aspect in the Logging Aspect
            // The Controller will receive THIS outer layer.
            return new LoggedCourseService($cachedService);

        });

        $this->app->bind(LanguageServiceInterface::class, LanguageService::class);

        // Library: Logged(Cached(Base)), same pipeline shape as CourseService
        $this->app->bind(LibraryFileServiceInterface::class, function ($app) {
            return new LoggedLibraryFileService(
                new CachedLibraryFileService($app->make(LibraryFileService::class))
            );
        });

        $this->app->bind(PlacementTestServiceInterface::class, function ($app) {
            return new LoggedPlacementTestService(
                new CachedPlacementTestService($app->make(PlacementTestService::class))
            );
        });

        // Settings
        $this->app->bind(ProfileServiceInterface::class, function ($app) {
            return new LoggedProfileService(
                new CachedProfileService($app->make(ProfileService::class))
            );
        });

        $this->app->bind(InstituteServiceInterface::class, function ($app) {
            return new LoggedInstituteService(
                new CachedInstituteService($app->make(InstituteService::class))
            );
        });

        $this->app->bind(WorkingHoursServiceInterface::class, function ($app) {
            return new LoggedWorkingHoursService(
                new CachedWorkingHoursService($app->make(WorkingHoursService::class))
            );
        });

        $this->app->bind(RemovedUserServiceInterface::class, function ($app) {
            return new LoggedRemovedUserService(
                new CachedRemovedUserService($app->make(RemovedUserService::class))
            );
        });

        // Finance (stubbed data — see FinanceService)
        $this->app->bind(FinanceServiceInterface::class, function ($app) {
            return new LoggedFinanceService(
                new CachedFinanceService($app->make(FinanceService::class))
            );
        });
        // Secretary bindings by Komy Abo Fakher.
        $this->app->bind(ISecretaryGetAllStudents::class, SecretaryGetAllStudentsService::class);
        $this->app->bind(ISecretaryViewStudentCard::class, SecretaryViewStudentCardService::class);
        $this->app->bind(StudentServiceInterface::class, StudentService::class);

        $this->app->bind(PayrollServiceInterface::class, PayrollService::class);
        $this->app->bind(PayrollApprovalServiceInterface::class, PayrollApprovalService::class);

        /**
         * ----------------------------------------------------------
         *  Student role — Logged(Cached(Base)), same pipeline as Admin
         * ----------------------------------------------------------
         */
        $this->app->bind(StudentCatalogServiceInterface::class, function ($app) {
            return new LoggedStudentCatalogService(
                new CachedStudentCatalogService($app->make(StudentCatalogService::class))
            );
        });

        $this->app->bind(StudentCourseServiceInterface::class, function ($app) {
            return new LoggedStudentCourseService(
                new CachedStudentCourseService($app->make(StudentCourseService::class))
            );
        });

        $this->app->bind(StudentExamServiceInterface::class, function ($app) {
            return new LoggedStudentExamService(
                new CachedStudentExamService($app->make(StudentExamService::class))
            );
        });

        $this->app->bind(StudentSessionServiceInterface::class, function ($app) {
            return new LoggedStudentSessionService(
                new CachedStudentSessionService($app->make(StudentSessionService::class))
            );
        });

        $this->app->bind(StudentProfileServiceInterface::class, function ($app) {
            return new LoggedStudentProfileService(
                new CachedStudentProfileService($app->make(StudentProfileService::class))
            );
        });

        $this->app->bind(StudentToolsServiceInterface::class, function ($app) {
            return new LoggedStudentToolsService(
                new CachedStudentToolsService($app->make(StudentToolsService::class))
            );
        });

        $this->app->bind(StudentNotificationServiceInterface::class, function ($app) {
            return new LoggedStudentNotificationService(
                new CachedStudentNotificationService($app->make(StudentNotificationService::class))
            );
        });

        /**
         * ----------------------------------------------------------
         *  Accountant role — Logged(Cached(Base)), same pipeline as Admin
         * ----------------------------------------------------------
         */
        $this->app->bind(ExchangeRateServiceInterface::class, function ($app) {
            return new LoggedExchangeRateService(
                new CachedExchangeRateService($app->make(ExchangeRateService::class))
            );
        });

        $this->app->bind(TreasuryServiceInterface::class, function ($app) {
            return new LoggedTreasuryService(
                new CachedTreasuryService($app->make(TreasuryService::class))
            );
        });

        $this->app->bind(StudentFinanceServiceInterface::class, function ($app) {
            return new LoggedStudentFinanceService(
                new CachedStudentFinanceService($app->make(StudentFinanceService::class))
            );
        });

        $this->app->bind(AccountantPayrollServiceInterface::class, function ($app) {
            return new LoggedAccountantPayrollService(
                new CachedAccountantPayrollService($app->make(AccountantPayrollService::class))
            );
        });

        $this->app->bind(FinancialReportServiceInterface::class, function ($app) {
            return new LoggedFinancialReportService(
                new CachedFinancialReportService($app->make(FinancialReportService::class))
            );
        });

        // The base service is autowired, so its two constructor dependencies need nothing
        // here: InventoryMovementService is a concrete class, and
        // StudentFinanceServiceInterface — which Task 7's claim gate asks for the
        // student's arrears (spec §2.9) — is bound above. Resolving it therefore reaches
        // the FULL Logged(Cached(StudentFinanceService)) pipeline, which is deliberate:
        // the gate must see whatever the rest of the API sees.
        $this->app->bind(InventoryServiceInterface::class, function ($app) {
            return new LoggedInventoryService(
                new CachedInventoryService($app->make(InventoryService::class))
            );
        });

        // Same pipeline, and the same single `inventory_version` counter — every write
        // here orphans the inventory reads above and vice versa (spec §5.1). The base
        // service's dependencies need no binding either: InventoryMovementService is a
        // concrete class Laravel autowires, and TreasuryServiceInterface is bound above,
        // so a dispatch's shipping-fee expense goes through the treasury's own cache
        // pipeline and bumps that counter for us.
        $this->app->bind(ShipmentServiceInterface::class, function ($app) {
            return new LoggedShipmentService(
                new CachedShipmentService($app->make(ShipmentService::class))
            );
        });

        // The registration collection queue (phase 4, spec §2.5). Its own
        // `registration_version` counter, and a write that also bumps
        // `student_finance_version` and `treasury_version` from inside its Cached
        // decorator — a collection writes into all three domains (spec §5).
        //
        // The base service asks for the CONCRETE StudentFinanceService rather than the
        // interface, and that is deliberate: collect() wraps the payment in its own
        // transaction, and CachedStudentFinanceService bumps immediately rather than in
        // DB::afterCommit, so reaching it from inside an open transaction would publish
        // a version key ahead of the commit. Laravel autowires the concrete class, whose
        // own dependencies (TreasuryServiceInterface, ExchangeRateServiceInterface) are
        // bound above and still reach their full pipelines.
        $this->app->bind(RegistrationReceiptServiceInterface::class, function ($app) {
            return new LoggedRegistrationReceiptService(
                new CachedRegistrationReceiptService($app->make(RegistrationReceiptService::class))
            );
        });

        // The one read-only pipeline, and the one whose cache counter is bumped from
        // outside it: audit_logs is written by AuditLogger, which is undecorated,
        // needs no binding of its own, and increments `audit_version` itself (spec
        // §5). CachedSystemService reads that same constant.
        $this->app->bind(SystemServiceInterface::class, function ($app) {
            return new LoggedSystemService(
                new CachedSystemService($app->make(SystemService::class))
            );
        });

        // Its own `courses_version` counter rather than the inventory subsystem's shared
        // one (spec §5): a cohort being opened and a shelf moving have nothing to do with
        // each other, and one counter across both would make every stock adjustment throw
        // away the course list too. The base service's only dependency is AuditLogger, a
        // concrete class Laravel autowires, so it needs nothing here.
        $this->app->bind(CourseBatchServiceInterface::class, function ($app) {
            return new LoggedCourseBatchService(
                new CachedCourseBatchService($app->make(CourseBatchService::class))
            );
        });

        // The second pipeline whose cache counter is bumped from outside it. Most of what
        // invalidates the staff feed is not written through this interface at all: a
        // `low_stock` line comes out of InventoryMovementService and an `unpaid_student`
        // line out of InventoryService, both through StaffNotifier — which is undecorated,
        // needs no binding of its own, and increments `staff_feed_version` itself.
        // CachedStaffFeedService reads that same constant. The base service has no
        // dependencies at all: it neither writes notifications nor creates tasks (spec
        // §2.4 and §2.5).
        $this->app->bind(StaffFeedServiceInterface::class, function ($app) {
            return new LoggedStaffFeedService(
                new CachedStaffFeedService($app->make(StaffFeedService::class))
            );
        });

        // The accountant's landing page (phase 4, spec §2.8-2.9). Its own
        // `dashboard_version` counter, bumped by exactly one write: a dismissal.
        //
        // The base service has no dependencies at all, and that is the design rather than
        // an omission. It READS audit_logs, the treasury log, the enrolments and the
        // fines — every one of them through its own models — and the only table it WRITES
        // is `dashboard_activity_dismissals`. It holds no reference to AuditLogger,
        // because a dismissal is not an audited act (AuditAction declares nine new cases
        // this phase and this is not one), and no reference to anything that could reach
        // audit_logs' delete path, because there is no such path and this endpoint is
        // precisely the one that must never acquire one (spec §2.8).
        $this->app->bind(DashboardServiceInterface::class, function ($app) {
            return new LoggedDashboardService(
                new CachedDashboardService($app->make(DashboardService::class))
            );
        });
    }

    public function boot(): void
    {
        //
    }
}
/*
        $this->app->bind(CourseServiceInterface::class, function ($app) {

            // 1. Instantiate the absolute core (The Database logic)
            $baseService = $app->make(CourseService::class);

            // 2. Wrap it in the Caching Aspect
            $cachedService = new CachedCourseService($baseService);

            // 3. Wrap the Caching Aspect in the Logging Aspect
            // The Controller will receive THIS outer layer.
            return new LoggedCourseService($cachedService);

        });
*/
