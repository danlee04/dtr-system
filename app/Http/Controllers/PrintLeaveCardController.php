<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\LeaveCard;
use App\Services\Leave\LeaveCardRows;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * HR's HRM-41 leave card of one employee and year, as the card page shows
 * it, for the 201 file. Staff only, as the page is.
 */
class PrintLeaveCardController extends Controller
{
    public function __invoke(Request $request, Employee $employee, int $year, LeaveCardRows $rows): View
    {
        // The panel's own rule, since this page sits outside it: a deactivated
        // account, or one whose employee has left, prints nothing.
        abort_unless($request->user()->canAccessPanel(Filament::getDefaultPanel()), 403);

        Gate::authorize('viewAny', LeaveCard::class);

        $card = $rows->for($employee->load('office'), $year);

        return view('leave.card-print', [
            'employee' => $employee,
            'year' => $year,
            'card' => $card['card'],
            'lines' => $card['lines'],
            'form' => config('leave.card'),
        ]);
    }
}
