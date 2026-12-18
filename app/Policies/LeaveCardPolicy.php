<?php

namespace App\Policies;

use App\Models\LeaveCard;
use App\Models\User;

/**
 * Staff keep the leave cards (HR, 2026-12-18); employees do not see them.
 * A card is posted once, while it is a draft.
 */
class LeaveCardPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, LeaveCard $leaveCard): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isStaff();
    }

    public function update(User $user, LeaveCard $leaveCard): bool
    {
        return $user->isStaff();
    }

    public function delete(User $user, LeaveCard $leaveCard): bool
    {
        return $user->isStaff();
    }

    public function post(User $user, LeaveCard $leaveCard): bool
    {
        return $user->isStaff() && $leaveCard->isDraft();
    }
}
