<?php

namespace Tests\Feature\Accountant;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * GET /accountant/system/audit-logs over HTTP.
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
}
