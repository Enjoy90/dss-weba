<?php

namespace App\Policies;

use App\Models\StageAttendance;
use App\Models\User;

/**
 * Everyone may read the attendance. The production manager and the supervisor record it (PRD F19).
 */
class StageAttendancePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, StageAttendance $attendance): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->isManager() || $user->isSupervisor();
    }

    public function update(User $user, StageAttendance $attendance): bool
    {
        return $user->isManager() || $user->isSupervisor();
    }

    public function delete(User $user, StageAttendance $attendance): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
