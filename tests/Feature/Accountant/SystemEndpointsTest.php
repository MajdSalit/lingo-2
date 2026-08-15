<?php

namespace Tests\Feature\Accountant;

use App\Enums\AuditAction;
use App\Enums\BackupStatus;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\DatabaseBackup;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The system folder over HTTP: GET /accountant/system/audit-logs, and
 * POST + GET /accountant/system/backups.
 *
 * What the writer does is pinned in AuditLoggerTest; what is asserted here is what only
 * the HTTP layer can get wrong — the envelope, the root-level pagination block, the
 * filters reaching the query, and the branch rule of spec §4.1: the caller's own branch
 * plus the rows that have no branch at all, and nobody else's.
 *
 * Rows are written through the model rather than through AuditLogger, deliberately: this
 * is the read side, and driving it from the writer would make a broken reader pass
 * whenever the writer was broken the same way.
 */
class SystemEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $damascus;

    private Branch $aleppo;

    private User $user;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->damascus = Branch::factory()->create(['name' => 'Damascus']);
        $this->aleppo = Branch::factory()->create(['name' => 'Aleppo']);

        $this->user = User::factory()->create([
            'first_name' => 'Rana', 'middle_name' => 'Samir', 'last_name' => 'Haddad',
        ]);
        $this->employee = Employee::factory()->create([
            'user_id' => $this->user->id,
            'branch_id' => $this->damascus->id,
        ]);

        Sanctum::actingAs($this->user);

        // The backup endpoints write a real dump; faked so a suite run does not leave
        // copies of the testing schema in storage/app.
        Storage::fake('local');
    }

    private function line(array $attributes = []): AuditLog
    {
        return AuditLog::create(array_merge([
            'user_id' => $this->user->id,
            'employee_id' => $this->employee->id,
            'branch_id' => $this->damascus->id,
            'action' => AuditAction::REVERSE_TRANSACTION->value,
            'entity_name' => 'TreasuryTransactions',
            'entity_id' => '77',
            'ip_address' => '192.168.10.44',
            'metadata' => ['reason' => 'duplicate voucher'],
        ], $attributes));
    }

    public function test_the_trail_answers_with_the_envelope_and_a_root_level_pagination_block(): void
    {
        $line = $this->line();

        $this->getJson('/api/accountant/system/audit-logs')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Audit logs retrieved successfully.')
            ->assertJsonPath('data.0.id', $line->id)
            ->assertJsonPath('data.0.user_id', $this->user->id)
            // users has no name column; the resource assembles it from first/middle/last.
            ->assertJsonPath('data.0.user_name', 'Rana Samir Haddad')
            ->assertJsonPath('data.0.employee_id', $this->employee->id)
            ->assertJsonPath('data.0.branch_id', $this->damascus->id)
            ->assertJsonPath('data.0.branch_name', 'Damascus')
            ->assertJsonPath('data.0.action', AuditAction::REVERSE_TRANSACTION->value)
            ->assertJsonPath('data.0.entity_name', 'TreasuryTransactions')
            ->assertJsonPath('data.0.entity_id', '77')
            ->assertJsonPath('data.0.ip_address', '192.168.10.44')
            ->assertJsonPath('data.0.metadata.reason', 'duplicate voucher')
            // pagination is a ROOT-LEVEL sibling of data, matching the rest of the API.
            ->assertJsonPath('pagination.total_items', 1)
            ->assertJsonPath('pagination.current_page', 1)
            ->assertJsonStructure(['pagination' => ['total_items', 'page_size', 'current_page', 'total_pages']]);
    }

    public function test_the_trail_is_newest_first(): void
    {
        $first = $this->line(['entity_id' => '1']);
        $second = $this->line(['entity_id' => '2']);

        $this->getJson('/api/accountant/system/audit-logs')
            ->assertOk()
            ->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('data.1.id', $first->id);
    }

    /**
     * The branch rule of spec §4.1, and the reason the null case is not an oversight: a
     * console or scheduled operation has no branch, and an accountant who cannot see
     * those rows has a trail with holes in it exactly where nobody was signed in.
     */
    public function test_the_caller_sees_their_own_branch_and_the_branchless_rows_and_nothing_else(): void
    {
        $mine = $this->line();
        $console = $this->line([
            'user_id' => null, 'employee_id' => null, 'branch_id' => null,
            'action' => AuditAction::CREATE_BACKUP->value, 'entity_name' => 'DatabaseBackups',
        ]);
        $theirs = $this->line(['branch_id' => $this->aleppo->id]);

        $response = $this->getJson('/api/accountant/system/audit-logs')->assertOk();

        $ids = array_column($response->json('data'), 'id');

        $this->assertEqualsCanonicalizing([$mine->id, $console->id], $ids);
        $this->assertNotContains($theirs->id, $ids);
        $this->assertSame(2, $response->json('pagination.total_items'));
    }

    public function test_the_action_filter_narrows_the_trail(): void
    {
        $reversal = $this->line();
        $this->line(['action' => AuditAction::RECORD_PAYMENT->value, 'entity_name' => 'StudentPayments']);

        $this->getJson('/api/accountant/system/audit-logs?action='.AuditAction::REVERSE_TRANSACTION->value)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $reversal->id);
    }

    public function test_the_user_filter_narrows_the_trail(): void
    {
        $other = User::factory()->create();
        Employee::factory()->create(['user_id' => $other->id, 'branch_id' => $this->damascus->id]);

        $mine = $this->line();
        $this->line(['user_id' => $other->id]);

        $this->getJson('/api/accountant/system/audit-logs?userId='.$this->user->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->id);
    }

    /**
     * An unrecognised action must not come back as an empty page — "nobody ever did that"
     * is the worst possible answer to give somebody auditing. Both filters are also
     * interpolated into the cache key, so bounding them bounds the key's alphabet.
     */
    public function test_an_unknown_action_is_refused_rather_than_answered_with_nothing(): void
    {
        $this->getJson('/api/accountant/system/audit-logs?action=deleted_the_evidence')
            ->assertStatus(422)
            ->assertJsonValidationErrors('action');

        $this->getJson('/api/accountant/system/audit-logs?userId=999999')
            ->assertStatus(422)
            ->assertJsonValidationErrors('userId');
    }

    public function test_an_account_with_no_employee_record_is_turned_away(): void
    {
        $this->line();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/accountant/system/audit-logs')
            ->assertStatus(403)
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', 'Unauthorized. Your account is not linked to a branch.');
    }

    public function test_the_endpoint_is_behind_sanctum(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/accountant/system/audit-logs')->assertStatus(401);
    }

    // ---- backups (endpoints 8 and 9) ----------------------------------------------------

    /**
     * What the dump itself does is pinned in SystemBackupServiceTest; what is asserted
     * here is what only the HTTP layer can get wrong.
     */
    public function test_taking_a_backup_answers_201_with_the_record_of_it(): void
    {
        $response = $this->postJson('/api/accountant/system/backups')
            ->assertStatus(201)
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Backup created successfully.')
            ->assertJsonPath('data.status', BackupStatus::COMPLETED->value)
            ->assertJsonPath('data.error', null)
            ->assertJsonPath('data.disk', 'local')
            // The dump is stamped with the accountant who asked for it; `created_by` is
            // nullable for the scheduler that does not exist yet (spec §7).
            ->assertJsonPath('data.created_by', $this->employee->id)
            ->assertJsonPath('data.created_by_name', 'Rana Samir Haddad')
            ->assertJsonStructure(['data' => [
                'id', 'code', 'file_name', 'file_path', 'disk', 'file_size_bytes',
                'status', 'error', 'table_count', 'row_count', 'created_by',
                'created_by_name', 'created_at',
            ]]);

        $path = $response->json('data.file_path');

        Storage::disk('local')->assertExists($path);
        $this->assertStringContainsString('DATA ONLY', (string) Storage::disk('local')->get($path));

        $this->assertDatabaseHas('database_backups', [
            'id' => $response->json('data.id'),
            'status' => BackupStatus::COMPLETED->value,
            'created_by' => $this->employee->id,
        ]);
    }

    /**
     * Taking a backup is a sensitive operation and leaves a line in the trail — which is
     * also how AuditActionCoverageTest's last exemption comes off.
     */
    public function test_taking_a_backup_writes_an_audit_line(): void
    {
        $response = $this->postJson('/api/accountant/system/backups')->assertStatus(201);

        $line = AuditLog::query()->where('action', AuditAction::CREATE_BACKUP->value)->sole();

        $this->assertSame('DatabaseBackups', $line->entity_name);
        $this->assertSame((string) $response->json('data.id'), $line->entity_id);
        $this->assertSame($this->user->id, $line->user_id);
    }

    /**
     * A failure answers 500 rather than a cheerful 200 with `failed` buried in the
     * payload — and the attempt is still on record, which is the whole point of the table.
     */
    public function test_a_failed_backup_answers_500_and_is_still_recorded(): void
    {
        $armed = true;

        DB::listen(function ($query) use (&$armed) {
            if ($armed && preg_match('/from [`"]branches[`"]/', $query->sql) === 1) {
                // One shot: recording the failure is itself a query.
                $armed = false;

                throw new \RuntimeException('the disk went away mid-dump');
            }
        });

        $response = $this->postJson('/api/accountant/system/backups')
            ->assertStatus(500)
            ->assertJsonPath('status', false)
            ->assertJsonPath('data.status', BackupStatus::FAILED->value)
            ->assertJsonPath('data.file_path', null);

        $this->assertStringContainsString('the disk went away mid-dump', $response->json('message'));

        $this->assertDatabaseHas('database_backups', [
            'id' => $response->json('data.id'),
            'status' => BackupStatus::FAILED->value,
        ]);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_backup_list_answers_with_the_envelope_and_a_root_level_pagination_block(): void
    {
        $backup = DatabaseBackup::create([
            'code' => 'BK-20260101-001', 'file_name' => 'BK-20260101-001.sql',
            'file_path' => 'backups/BK-20260101-001.sql', 'disk' => 'local',
            'status' => BackupStatus::COMPLETED->value, 'file_size_bytes' => 2048,
            'table_count' => 76, 'row_count' => 1234, 'created_by' => $this->employee->id,
        ]);

        $this->getJson('/api/accountant/system/backups')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('message', 'Backups retrieved successfully.')
            ->assertJsonPath('data.0.id', $backup->id)
            ->assertJsonPath('data.0.code', 'BK-20260101-001')
            ->assertJsonPath('data.0.row_count', 1234)
            ->assertJsonPath('data.0.status', BackupStatus::COMPLETED->value)
            ->assertJsonPath('pagination.total_items', 1)
            ->assertJsonStructure(['pagination' => ['total_items', 'page_size', 'current_page', 'total_pages']]);
    }

    /**
     * Spec §4.1: backups are institute-wide, which is two claims — another branch's
     * backups are listed at all, AND the author's name survives. Employee carries
     * BelongsToBranch, so an unscoped eager load would report the Aleppo accountant's
     * dump as having no author whatsoever.
     */
    public function test_the_list_is_institute_wide_and_still_names_another_branch_s_author(): void
    {
        $theirUser = User::factory()->create([
            'first_name' => 'Bassel', 'middle_name' => 'Nour', 'last_name' => 'Khoury',
        ]);
        $theirs = Employee::factory()->create([
            'user_id' => $theirUser->id,
            'branch_id' => $this->aleppo->id,
        ]);

        $mine = DatabaseBackup::create([
            'code' => 'BK-20260101-001', 'file_name' => 'a.sql', 'disk' => 'local',
            'status' => BackupStatus::COMPLETED->value, 'created_by' => $this->employee->id,
        ]);
        $foreign = DatabaseBackup::create([
            'code' => 'BK-20260102-001', 'file_name' => 'b.sql', 'disk' => 'local',
            'status' => BackupStatus::FAILED->value, 'error' => 'no space left on device',
            'created_by' => $theirs->id,
        ]);

        $this->getJson('/api/accountant/system/backups')
            ->assertOk()
            // Newest first, and the failure is listed rather than hidden.
            ->assertJsonPath('data.0.id', $foreign->id)
            ->assertJsonPath('data.0.created_by_name', 'Bassel Nour Khoury')
            ->assertJsonPath('data.0.error', 'no space left on device')
            ->assertJsonPath('data.1.id', $mine->id)
            ->assertJsonPath('pagination.total_items', 2);
    }

    /**
     * The branch is not needed to take a backup, but an account with no employee record
     * is not staff — and `created_by` would have nothing to point at.
     */
    public function test_an_account_with_no_employee_record_may_neither_take_nor_list_backups(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/accountant/system/backups')
            ->assertStatus(403)
            ->assertJsonPath('message', 'Unauthorized. Your account is not linked to a branch.');
        $this->getJson('/api/accountant/system/backups')->assertStatus(403);

        $this->assertDatabaseCount('database_backups', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_backup_endpoints_are_behind_sanctum(): void
    {
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/accountant/system/backups')->assertStatus(401);
        $this->getJson('/api/accountant/system/backups')->assertStatus(401);
    }
}
