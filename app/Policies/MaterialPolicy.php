<?php

namespace App\Policies;

use App\Models\Material;
use App\Models\User;

/**
 * Admin and the production manager keep the master data. Only the production manager records receipts and stock
 * taking (PRD F20). Everyone can read.
 */
class MaterialPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Material $material): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() || $user->isManager();
    }

    public function update(User $user, Material $material): bool
    {
        return $user->isAdmin() || $user->isManager();
    }

    public function adjustStock(User $user, Material $material): bool
    {
        return $user->isManager();
    }

    public function delete(User $user, Material $material): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
