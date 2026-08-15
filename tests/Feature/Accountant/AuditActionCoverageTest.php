<?php

namespace Tests\Feature\Accountant;

use App\Enums\AuditAction;
use App\Http\Controllers\Api\Accountant\TreasuryController;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Spec §6 case 5: **the audit action list matches the code.**
 *
 * `AuditAction` is the fixed set of audited intents (spec §2.3) and `AuditLog` casts the
 * column to it, so the enum IS the contract. This file holds the other half of it — that
 * every case is really written by a real operation — so that an operation added later
 * without an audit call fails here instead of going unrecorded for a year.
 *
 * **How it checks: a source scan, not reflection.** Reflection can see that a service has
 * a method; it cannot see whether that method calls the logger without running it, and
 * running every money operation is what AuditTrailWiringTest already does. So this test
 * reads the owning file and requires the `AuditAction::CASE` reference to be in it. That
 * is also why every call site names the enum case rather than the raw string: a
 * mistyped string would be swallowed by record()'s own guard (the model's cast raises
 * ValueError, which record() catches) and lose the line in silence.
 *
 * No RefreshDatabase and no HTTP — nothing here touches the database, and the suite
 * shares one MySQL `testing` schema.
 */
class AuditActionCoverageTest extends TestCase
{
    /**
     * Spec §2.3's table, as code: which file must emit which action.
     *
     * Two deviations from the table, both deliberate:
     *
     * - `create_user` is written by `App\Services\Admin\EmployeeService`, not by a
     *   "UserService" — no such class exists. `POST /accountant/users` reuses the Admin
     *   service on purpose (see `Api\Accountant\UserController`), and that service is
     *   where a staff user is actually created.
     * - `adjust_transaction` has no owner at all; see UNEMITTABLE below.
     *
     * @var array<string, string>
     */
    private const OWNERS = [
        'record_transaction' => 'app/Services/Accountant/TreasuryService.php',
        'reverse_transaction' => 'app/Services/Accountant/TreasuryService.php',
        'close_treasury' => 'app/Services/Accountant/TreasuryService.php',
        'record_payment' => 'app/Services/Accountant/StudentFinanceService.php',
        'adjust_student' => 'app/Services/Accountant/StudentFinanceService.php',
        'withdraw_student' => 'app/Services/Accountant/StudentFinanceService.php',
        'payout_instructor' => 'app/Services/Accountant/AccountantPayrollService.php',
        'action_advance' => 'app/Services/Accountant/AccountantPayrollService.php',
        'submit_payroll' => 'app/Services/Accountant/AccountantPayrollService.php',
        'adjust_inventory' => 'app/Services/Accountant/InventoryService.php',
        'apply_reconciliation' => 'app/Services/Accountant/InventoryService.php',
        'claim_deliverable' => 'app/Services/Accountant/InventoryService.php',
        'update_shipment_status' => 'app/Services/Accountant/ShipmentService.php',
        'create_user' => 'app/Services/Admin/EmployeeService.php',
        'create_batch' => 'app/Services/Accountant/CourseBatchService.php',
        'create_backup' => 'app/Services/Accountant/SystemBackupService.php',
    ];

    /**
     * The exemption, and it expires by itself.
     *
     * An owner file that does not exist yet cannot emit anything, so the requirement is
     * simply skipped — and the day Task 4 writes `CourseBatchService.php` or Task 6
     * writes `SystemBackupService.php`, `file_exists()` flips and the emit is enforced
     * from that commit on. Nothing has to be remembered and no date has to pass.
     *
     * This list is NOT that exemption. It is the typo guard around it: a missing owner
     * file silently disables a check forever, so the only files allowed to be missing are
     * the two the plan says are still unwritten. Once they exist these entries are inert
     * and may be deleted.
     *
     * @var array<string, string>
     */
    private const NOT_WRITTEN_YET = [
        'create_batch' => 'Task 4 — CourseBatchService',
        'create_backup' => 'Task 6 — SystemBackupService',
    ];

    /**
     * The one case in the enum that no code path can emit, and the reason it stays.
     *
     * `adjust_transaction` is the audit line for editing a posted treasury voucher —
     * `PUT /accountant/treasury/transactions/{id}`. That endpoint is **403 by policy**
     * (Phase 1 design, §"treasury"): corrections go through a reversing entry so the
     * ledger keeps both sides of the mistake. The controller answers from the controller
     * and never reaches a service, so there is no operation to audit, and writing the
     * line anyway would record an adjustment the API refused to make.
     *
     * The exemption is not taken on trust: the test below re-reads that controller
     * method and fails the moment it stops being a refusal, which is the moment somebody
     * would owe an audit call.
     *
     * @var array<string, string>
     */
    private const UNEMITTABLE = [
        'adjust_transaction' => 'PUT /accountant/treasury/transactions/{id} is 403 by policy — reverse-only.',
    ];

    /**
     * Every case of the enum is emitted by the file spec §2.3 puts it in.
     */
    public function test_every_audit_action_is_emitted_by_the_service_that_owns_it(): void
    {
        $checked = 0;

        foreach (AuditAction::cases() as $case) {
            if (isset(self::UNEMITTABLE[$case->value])) {
                // Asserted on its own terms below, together with the reason it holds.
                continue;
            }

            $owner = self::OWNERS[$case->value] ?? null;

            $this->assertNotNull($owner,
                "AuditAction::{$case->name} was added to the enum but no file is named as its writer. "
                .'Add it to spec §2.3\'s table and to self::OWNERS, then call AuditLogger::record() there.');

            $path = base_path($owner);

            if (! file_exists($path)) {
                $this->assertArrayHasKey($case->value, self::NOT_WRITTEN_YET,
                    "{$owner} is named as the writer of AuditAction::{$case->name} but does not exist. "
                    .'Either the path is wrong or the service was renamed.');

                continue;
            }

            $this->assertMatchesRegularExpression(
                '/AuditAction::'.preg_quote($case->name, '/').'\b/',
                (string) file_get_contents($path),
                "AuditAction::{$case->name} is declared but {$owner} never emits it. "
                .'Call $this->audit->record(AuditAction::'.$case->name.'->value, ...) at the end of the '
                .'operation\'s DB::transaction(), or delete the case.'
            );

            $checked++;
        }

        // A guard on the guard: if the loop ever silently checks nothing — an empty enum,
        // an OWNERS list that stopped matching — this fails instead of passing green.
        $this->assertGreaterThanOrEqual(14, $checked,
            'the coverage loop checked only '.$checked.' actions; the enum or OWNERS has drifted');
    }

    /**
     * No action is emitted from anywhere except its owner.
     *
     * The mirror of the test above: that one catches a missing call, this one catches a
     * call in the wrong place — an audit line written by a controller, a resource, or
     * another service, where nobody would look for it and where it would not sit inside
     * the operation's transaction.
     */
    public function test_no_action_is_emitted_from_outside_the_service_that_owns_it(): void
    {
        $offenders = [];

        foreach ($this->phpFilesUnderApp() as $file) {
            // The enum declares the cases (`case ADJUST_STUDENT = ...`), which is not a
            // `AuditAction::` reference, so the file needs no exclusion of its own.
            $relative = str_replace(base_path().'/', '', $file);
            $source = (string) file_get_contents($file);

            foreach (AuditAction::cases() as $case) {
                if (preg_match('/AuditAction::'.preg_quote($case->name, '/').'\b/', $source) !== 1) {
                    continue;
                }

                if ((self::OWNERS[$case->value] ?? null) !== $relative) {
                    $offenders[] = $case->name.' emitted from '.$relative;
                }
            }
        }

        $this->assertSame([], $offenders,
            "audit lines written outside their owning service:\n".implode("\n", $offenders));
    }

    /**
     * The single unemitted action, and the policy that keeps it that way.
     *
     * Two halves, so the exemption cannot outlive its reason: `adjust_transaction` really
     * is written nowhere, AND the endpoint it belongs to is still the flat refusal that
     * makes it unwritable. Implement editing and this fails, pointing at the audit call
     * that now has to exist.
     */
    public function test_the_only_unemitted_action_is_the_one_the_api_refuses_to_perform(): void
    {
        $this->assertSame(['adjust_transaction'], array_keys(self::UNEMITTABLE),
            'the unemittable list grew; every other action must have a writer');

        foreach (self::UNEMITTABLE as $action => $reason) {
            $case = AuditAction::from($action);

            foreach ($this->phpFilesUnderApp() as $file) {
                $this->assertDoesNotMatchRegularExpression(
                    '/AuditAction::'.preg_quote($case->name, '/').'\b/',
                    (string) file_get_contents($file),
                    "AuditAction::{$case->name} is now emitted from ".str_replace(base_path().'/', '', $file)
                    .' — good, but it is still listed as unemittable. Move it into self::OWNERS.'
                );
            }

            $this->assertNotSame('', $reason, 'an exemption without a reason is not an exemption');
        }

        // The reason itself, re-read from the code rather than trusted: editing a posted
        // voucher is refused in the controller and never reaches a service.
        $update = new ReflectionMethod(TreasuryController::class, 'update');
        $body = implode('', array_slice(
            (array) file($update->getFileName()),
            $update->getStartLine() - 1,
            $update->getEndLine() - $update->getStartLine() + 1
        ));

        $this->assertStringContainsString('403', $body,
            'TreasuryController::update() no longer refuses outright. If a voucher can now be edited, '
            .'that operation owes an AuditAction::ADJUST_TRANSACTION line and this exemption must go.');
        $this->assertStringNotContainsString('treasuryService', $body,
            'TreasuryController::update() now calls the service, so an adjustment really happens; '
            .'audit it with AuditAction::ADJUST_TRANSACTION and delete this exemption.');
    }

    /**
     * Every .php file under app/, which is the whole of this project's shipped code.
     *
     * @return array<int, string>
     */
    private function phpFilesUnderApp(): array
    {
        $files = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
