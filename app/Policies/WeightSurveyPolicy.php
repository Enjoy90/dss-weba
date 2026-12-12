<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WeightSurvey;

/**
 * Only the production manager and the leader read, fill in, and apply a survey (PRD Bab 9). An applied survey
 * cannot be changed.
 */
class WeightSurveyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isManager() || $user->isLeader();
    }

    public function view(User $user, WeightSurvey $survey): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->isManager() || $user->isLeader();
    }

    public function update(User $user, WeightSurvey $survey): bool
    {
        return ($user->isManager() || $user->isLeader()) && ! $survey->isApplied();
    }

    public function apply(User $user, WeightSurvey $survey): bool
    {
        return ($user->isManager() || $user->isLeader()) && ! $survey->isApplied();
    }

    public function delete(User $user, WeightSurvey $survey): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
