<?php

namespace App\Filament\Resources\Employees\Pages;

use App\Filament\Resources\Employees\EmployeeResource;
use App\Models\Employee;
use App\Models\Schedule;
use App\Services\Attendance\ComputedDtr;
use App\Services\EmployeeOverview;
use App\Services\Leave\LeavePosting;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Computed;

/**
 * One employee, laid out after HR's reference: who they are in the heading,
 * then the Overview (cards, details, what needs a look) beside the Schedules
 * and Leave tabs, which need a page of their own. Editing opens in a modal.
 *
 * @property Employee $record
 */
class ViewEmployee extends ViewRecord
{
    protected static string $resource = EmployeeResource::class;

    /** A month's credit is due on its last day, even when the PC was off then. */
    public function mount(int|string $record): void
    {
        app(LeavePosting::class)->catchUp();

        parent::mount($record);
    }

    public function getTitle(): string
    {
        return $this->record->full_name;
    }

    /** Their photo, or their initials without one, beside their name. Both views escape what they print. */
    public function getHeading(): Htmlable
    {
        return new HtmlString(view('filament.employees.heading', [
            'employee' => $this->record,
            'avatar' => $this->record->avatarUrl(),
        ])->render());
    }

    /** Status, employment status, position, office and number, as chips. */
    public function getSubheading(): Htmlable
    {
        return new HtmlString(view('filament.employees.subheading', [
            'employee' => $this->record,
            'status' => $this->status(),
        ])->render());
    }

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return 'Overview';
    }

    public function getContentTabIcon(): string|BackedEnum|null
    {
        return Heroicon::OutlinedIdentification;
    }

    /**
     * What the Overview's cards and callout show, worked out once a request.
     * Computed, so the browser cannot call it.
     *
     * @return array{earns: bool, month: CarbonImmutable, lastMonth: ComputedDtr|null, balances: array<string, string>, schedule: Schedule|null, needsALook: array{step: string, count?: int}|null}
     */
    #[Computed]
    public function overview(): array
    {
        return app(EmployeeOverview::class)->for($this->record, CarbonImmutable::today());
    }

    protected function getHeaderActions(): array
    {
        // Outlined, each with its icon, after HR's reference (2026-11-23).
        return [
            // The same width as New employee.
            EditAction::make()
                ->outlined()
                ->icon(Heroicon::Pencil)
                ->modalWidth(Width::SixExtraLarge),
            DeleteAction::make()->outlined()->icon(Heroicon::Trash),
            RestoreAction::make()->outlined()->color('primary'),
        ];
    }

    /**
     * Where the employee stands, worded so it never rests on the colour alone.
     *
     * @return array{label: string, color: string}
     */
    private function status(): array
    {
        $employee = $this->record;

        return match (true) {
            $employee->trashed() => ['label' => 'Deleted', 'color' => 'danger'],
            $employee->date_separated?->lt(today()) === true => ['label' => 'Separated '.$employee->date_separated->format('M j, Y'), 'color' => 'danger'],
            ! $employee->is_active => ['label' => 'Inactive', 'color' => 'gray'],
            default => ['label' => 'Active', 'color' => 'success'],
        };
    }
}
