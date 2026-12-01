<?php

namespace App\Policies;

use App\Models\SalarySchedule;
use App\Models\User;

/**
 * Staff keep the salary schedule; employees never see it, only what it makes
 * of their own salary.
 */
class SalarySchedulePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isStaff();
    }

    public function update(User $user, SalarySchedule $salarySchedule): bool
    {
        return $user->isStaff();
    }
}
