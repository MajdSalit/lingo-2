<?php

namespace App\Services\Admin;

use App\Interfaces\Admin\RemovedUserServiceInterface;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Override;

class RemovedUserService implements RemovedUserServiceInterface
{
    #[Override]
    public function getAllRemovedUsersPaginated(int $perPage = 10): LengthAwarePaginator
    {
        // users has no branch_id (only employees does), so this is institute-wide by necessity
        return User::onlyTrashed()->with('roles')->latest('deleted_at')->paginate($perPage);
    }

    #[Override]
    public function activate(int $userId): User
    {
        $user = User::onlyTrashed()->findOrFail($userId);

        $user->restore();
        $user->update(['is_active' => true]);

        return $user->fresh();
    }
}
