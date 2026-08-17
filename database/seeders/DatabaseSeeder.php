<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            // 1. Independent & Base System Data (No Foreign Keys)
            GovernoratesSeeder::class, //
            AreasSeeder::class,        // Depends on Governorates
            BranchSeeder::class,       // Depends on Areas
            LanguageSeeder::class,     //
            LanguageSessionDurationSeeder::class, // Depends on Languages — session length per language
            LevelSeeder::class,        //

            // 2. Users & Profiles
            UserSeeder::class,         // Depends on Roles/Branches
            // MUST run after UserSeeder: it reads `users` to fill role_user. It used to
            // run first, so role_user came out empty and TeacherSeeder/StudentSeeder —
            // both of which key off role_user — produced no rows at all.
            AuthorizationSeeder::class, // Roles, permissions and role assignments
            EmployeeSeeder::class,     // Depends on Users
            TeacherSeeder::class,      // Depends on Users
            StudentSeeder::class,      // Depends on Users

            // 3. Core Academic Entities
            CourseSeeder::class,       // Depends on Branches, Languages, Levels
            LessonPlanSeeder::class,   // Depends on Courses
            OperatingHourSeeder::class, // Depends on Branches

            // 4. Relational / Pivot Data
            StudentCourseSeeder::class, // Depends on Students and Courses
            PlacementTestSeeder::class, // Depends on Branches, Languages, Levels, Courses

            // 5. Operations & Assets
            SessionsSeeder::class,      // Depends on Students, Lesson Plans
            LibraryDirectorySeeder::class,
            LibraryFileSeeder::class,   // Depends on Library Directories

            // 6. Student-facing data
            TeacherCourseSeeder::class,              // Depends on Teachers, Courses
            TeacherWorkHourScheduleSeeder::class,    // Depends on TeacherCourses (for branch_id)
            HolidaySeeder::class,                    // Depends on Branches
            QuizSeeder::class,                       // Depends on Courses
            StudentAlertSeeder::class,               // Depends on StudentCourse
            StudentSessionSummarySeeder::class,      // Depends on Sessions
            StudentCertificateRequestSeeder::class,  // Depends on ended StudentCourse
            CourseSessionRenewRequestSeeder::class,  // Depends on active StudentCourse
            StudentInternationalExamRequestSeeder::class,
            UserPreferenceSeeder::class,             // Depends on Users
            FinalExamAppointmentSeeder::class,       // Depends on StudentCourse, Employees

            // 7. Finance & operations
            CommissionSeeder::class,                 // commission_rules + employee_commission_rule
            InstituteFinancialPolicySeeder::class,   // Depends on Branches
            TreasurySeeder::class,                   // main_treasuries + logs + employee_ledgers
            AdminTreasurySeeder::class,              // admin_treasuries + logs (Admin dashboard revenue)
            StudentFineSeeder::class,                // Depends on MainTreasuries, StudentCourse

            // Accountant schema (Task 1) — all depend on Treasury and Employee/Teacher
            // rows already existing.
            ExchangeRateSeeder::class,               // Depends on Employees
            UsdBanknoteSerialSeeder::class,           // Depends on MainTreasuryLogs, Students
            TreasuryClosureSeeder::class,             // Depends on MainTreasuries
            PayrollAdvanceSeeder::class,              // Depends on Branches, Employees, Teachers

            // Accountant Phase 2 (inventory & shipping) — after BranchSeeder, because the
            // item seeder is what flags one branch as the main warehouse.
            InventoryItemSeeder::class,               // Catalogue + branches.is_main_warehouse
            InventoryStockSeeder::class,              // Depends on InventoryItems, Branches

            // Accountant Phase 3 (courses & the accountant's inbox) — after CourseSeeder,
            // EmployeeSeeder, TeacherCourseSeeder and HolidaySeeder: a batch needs a
            // course, an instructor booked on it, an employee to have opened it, and the
            // holidays its generated timetable skips.
            CourseBatchSeeder::class,                 // courses.capacity + batches + their sessions
            StaffTaskSeeder::class,                   // Depends on Branches, Employees, role_user

            // Accountant Phase 4 (v4 gap analysis) — the two read surfaces that need
            // rows. The other three new tables are write paths under test and are left
            // empty on purpose (spec §8 / ContentDataSeedingTest).
            RegistrationReceiptSeeder::class,         // Depends on StudentCourse, MainTreasuries
            PayrollPeriodSeeder::class,               // Depends on Branches, Employees

            PayrollSeeder::class,                    // employee_payrolls + teacher_payrolls
            ReservationFineSeeder::class,            // Depends on Sessions
            MonthlyTeacherQuotaSeeder::class,
            TeacherSessionPriceSeeder::class,        // Depends on TeacherCourses
            ComplaintSeeder::class,
            InstituteStatisticsReportSeeder::class,

            // 8. Content & admin
            AnnouncementSeeder::class,        // announcements + announcments_multimedia
            AboutUsSeeder::class,             // about_us_sections + about_us_section_multimedia
            AdminStudentNoteSeeder::class,
            StudentBlacklistSeeder::class,
            ManagerAppointmentSeeder::class,
        ]);
    }
}
