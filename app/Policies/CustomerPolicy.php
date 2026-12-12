<?php

namespace App\Policies;

use App\Models\Customer;
use App\Models\User;

class CustomerPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Customer $customer): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() || $user->isManager();
    }

    public function update(User $user, Customer $customer): bool
    {
        return $user->isAdmin() || $user->isManager();
    }

    /**
     * Setting or clearing the manual category is for the production manager and the leader (PRD F03).
     */
    public function overrideCategory(User $user, Customer $customer): bool
    {
        return $user->isManager() || $user->isLeader();
    }

    public function delete(User $user, Customer $customer): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
