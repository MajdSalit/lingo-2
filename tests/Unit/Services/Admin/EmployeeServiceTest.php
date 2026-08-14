<?php

namespace Tests\Unit\Services\Admin;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Services\Admin\EmployeeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class EmployeeServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_employee_persists_user_and_employee(): void
    {
        $branch = Branch::factory()->create();
        $admin = User::factory()->create();
        Employee::create(['user_id' => $admin->id, 'branch_id' => $branch->id]);
        $role = Role::create(['name' => 'Secretary']);
        Auth::login($admin);

        $result = (new EmployeeService)->createEmployee([
            'first_name' => 'Nour',
            'middle_name' => 'A',
            'last_name' => 'Safa',
            'email' => 'nour@lingo.test',
            'phone_number' => '0999',
            'password' => 'secret123',
            'role_id' => $role->id,
        ]);

        $this->assertTrue($result);
        $this->assertDatabaseHas('users', ['email' => 'nour@lingo.test', 'first_name' => 'Nour']);
        $this->assertDatabaseHas('employees', ['branch_id' => $branch->id]);
        $this->assertDatabaseHas('role_user', ['role_id' => $role->id]);
    }
}
