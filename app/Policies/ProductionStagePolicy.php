<?php

namespace App\Policies;

use App\Models\ProductionStage;
use App\Models\User;

class ProductionStagePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, ProductionStage $stage): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() || $user->isManager();
    }

    public function update(User $user, ProductionStage $stage): bool
    {
        return $user->isAdmin() || $user->isManager();
    }

    public function delete(User $user, ProductionStage $stage): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
