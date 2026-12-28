<?php

namespace App\Policies;

use App\Models\Schedule;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Staff manage schedules. The policy exists so that is stated rather than
 * assumed, and so the delete rule has a home.
 */
class SchedulePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isStaff();
    }

    public function view(User $user, Schedule $schedule): bool
    {
        return $user->isStaff();
    }

    public function create(User $user): bool
    {
        return $user->isStaff();
    }

    public function update(User $user, Schedule $schedule): bool
    {
        return $user->isStaff();
    }

    /**
     * Not while anyone is assigned it or rostered on it, past months included:
     * they still say what those days were. Deactivate the schedule instead.
     * The reason is shown on the disabled Delete button (HR, 2026-12-28).
     */
    public function delete(User $user, Schedule $schedule): Response|bool
    {
        return match (true) {
            ! $user->isStaff() => false,
            $schedule->assignments()->exists() => Response::deny('Employees have this as their schedule, and their DTRs, past months included, are worked out from it. Turn off Active instead.'),
            $schedule->rosterEntries()->exists() => Response::deny('The duty roster uses this schedule, past months included, and DTRs are worked out from it. Turn off Active instead.'),
            default => true,
        };
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
