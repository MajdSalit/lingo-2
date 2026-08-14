<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        User::factory()->count(150)->create();

        // Soft-deleted users so getAllRemovedUsers returns real rows
        User::factory()->count(5)->create()->each(fn (User $user) => $user->delete());
    }
}
