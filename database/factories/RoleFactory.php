<?php

namespace Database\Factories;

use App\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class RoleFactory extends Factory
{
    protected $model = Role::class;

    /** The roles AuthorizationSeeder creates, in its order. `roles.name` is unique. */
    public const CORE_ROLES = ['Admin', 'Teacher', 'Student', 'Secretary', 'Accountant'];

    public function definition(): array
    {
        return [
            // Hand out the real role names first so a factory-built role reads like a
            // seeded one, then fall back to a random name once all five are taken.
            'name' => $this->firstUnusedCoreRole() ?? 'Role '.Str::random(8),
            'is_core' => true,
        ];
    }

    private function firstUnusedCoreRole(): ?string
    {
        $taken = Role::query()->pluck('name')->all();

        foreach (self::CORE_ROLES as $name) {
            if (! in_array($name, $taken, true)) {
                return $name;
            }
        }

        return null;
    }
}
