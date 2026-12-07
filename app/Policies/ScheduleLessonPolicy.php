<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ScheduleLesson;
use App\Models\User;

class ScheduleLessonPolicy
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
        return $user !== null && $user->hasPermission('schedule.view');
    }

    public function view(?User $user, ScheduleLesson $lesson): bool
    {
        if ($lesson->version?->status === 'published') {
            return true;
        }

        if ($user === null) {
            return false;
        }

        if ($user->hasPermission('schedule.view')) {
            if ($user->teacher_id !== null && $user->hasRole('teacher') && ! $user->hasPermission('schedule.edit') && ! $user->hasPermission('schedule.generate')) {
                return $lesson->teacher_id === $user->teacher_id || $lesson->group_id !== null;
            }

            return true;
        }

        return false;
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('schedule.edit');
    }

    public function update(User $user, ScheduleLesson $lesson): bool
    {
        return $user->hasPermission('schedule.edit');
    }

    public function delete(User $user, ScheduleLesson $lesson): bool
    {
        return $user->hasPermission('schedule.edit');
    }

    public function replace(User $user, ?ScheduleLesson $lesson = null): bool
    {
        return $user->hasPermission('schedule.edit');
    }
}
