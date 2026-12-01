<?php

namespace App\Filament\Pages\Concerns;

use App\Models\Employee;

/**
 * The search bar at the left of a grid page, as on every table (HR,
 * 2026-12-01): part of a name or plantilla item. Like the office filter, it
 * only hides rows, so nothing typed in the others is lost.
 */
trait SearchesEmployees
{
    public string $search = '';

    public function updatedSearch(): void
    {
        if (method_exists($this, 'resetPage')) {
            $this->resetPage();
        }
    }

    protected function matchesSearch(Employee $employee): bool
    {
        $search = mb_strtolower(trim($this->search));

        return $search === '' || str_contains(mb_strtolower("{$employee->full_name} {$employee->plantilla_item}"), $search);
    }
}
