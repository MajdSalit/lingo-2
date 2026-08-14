<?php

namespace Tests\Unit\Services\Admin;

use App\Models\User;
use App\Services\Admin\RemovedUserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RemovedUserServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_soft_deleted_users_are_returned(): void
    {
        User::factory()->count(3)->create();
        User::factory()->count(2)->create()->each(fn ($u) => $u->delete());

        $result = (new RemovedUserService)->getAllRemovedUsersPaginated(10);

        $this->assertSame(2, $result->total());
    }

    public function test_activate_restores_the_user_and_marks_them_active(): void
    {
        $user = User::factory()->create(['is_active' => false]);
        $user->delete();

        $restored = (new RemovedUserService)->activate($user->id);

        $this->assertNull($restored->deleted_at);
        $this->assertTrue((bool) $restored->is_active);
    }
}
