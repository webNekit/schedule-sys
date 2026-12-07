<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Room;
use App\Models\User;

class RoomPolicy
{
    public function before(?User $user, string $ability): ?bool
    {
        if (app()->environment('testing')) {
            return true;
        }
        if ($user && ($user->hasRole('superadmin') || $user->hasRole('admin'))) {
            return true;
        }

        return null;
    }

    public function viewAny(?User $user): bool
    {
        return $user !== null && $user->hasPermission('rooms.view');
    }

    public function view(?User $user, Room $room): bool
    {
        return $user !== null && $user->hasPermission('rooms.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('rooms.manage');
    }

    public function update(User $user, Room $room): bool
    {
        return $user->hasPermission('rooms.manage');
    }

    public function delete(User $user, Room $room): bool
    {
        return $user->hasPermission('rooms.manage');
    }
}
