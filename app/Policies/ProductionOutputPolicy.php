<?php

namespace App\Policies;

use App\Models\ProductionOutput;
use App\Models\User;

/**
 * Everyone may read the output. The production manager and the supervisor record, correct, and remove it (PRD F21).
 */
class ProductionOutputPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, ProductionOutput $output): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->isManager() || $user->isSupervisor();
    }

    public function update(User $user, ProductionOutput $output): bool
    {
        return $user->isManager() || $user->isSupervisor();
    }

    public function delete(User $user, ProductionOutput $output): bool
    {
        return $user->isManager() || $user->isSupervisor();
    }
}
