<?php

namespace App\Filament\Pages;

use App\Enums\NavigationGroup;
use App\Models\SalarySchedule;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * The DBM's salary schedule of a year as a grid HR types into: salary grades
 * down the side, steps across (HR, 2026-12-01). The DBM changes it every
 * year, so a new year starts as a copy of the latest and HR types the new
 * values over it. Employees' monthly salaries are read from it by their grade
 * and step.
 */
class SalarySchedules extends Page
{
    protected string $view = 'filament.pages.salary-schedules';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::Banknotes;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Personnel;

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Salary Schedule';

    /** From the year picker, which sends a string. */
    public int|string $year = 0;

    /** @var array<int, array<int, string>> grade → step → typed monthly salary */
    public array $cells = [];

    /** @var array<int, array<int, string>> the cells as last read, to tell what is unsaved */
    #[Locked]
    public array $saved = [];

    /** The year the cells belong to, so a year change with unsaved cells can be undone. */
    #[Locked]
    public int $loadedYear = 0;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('viewAny', SalarySchedule::class) ?? false;
    }

    public function mount(): void
    {
        $years = $this->years();
        // This year's, or the latest before it while this year's is not in yet.
        $this->year = collect($years)->first(fn (int $year): bool => $year <= today()->year) ?? ($years[0] ?? today()->year);
        $this->loadCells();
    }

    public function updatedYear(): void
    {
        if (! in_array((int) $this->year, $this->years(), true) || $this->unsavedCount() > 0) {
            if ($this->unsavedCount() > 0) {
                Notification::make()->warning()->title('Save the schedule first')->send();
            }

            $this->year = $this->loadedYear;

            return;
        }

        $this->loadCells();
    }

    public function saveAction(): Action
    {
        return Action::make('save')
            ->label('Save salary schedule')
            ->authorize(fn (): bool => Gate::allows('create', SalarySchedule::class))
            ->action(fn () => $this->save());
    }

    /** The latest year copied to the next, for HR to type the DBM's new values over. */
    public function newYearAction(): Action
    {
        $next = (max($this->years() ?: [today()->year - 1])) + 1;

        return Action::make('newYear')
            ->label("New year ({$next})")
            ->icon(Heroicon::OutlinedPlus)
            ->authorize(fn (): bool => Gate::allows('create', SalarySchedule::class))
            ->requiresConfirmation()
            ->modalHeading("Start the {$next} schedule")
            ->modalDescription(fn (): string => ($this->years() === [] ? 'It starts empty' : 'It starts as a copy of '.max($this->years())).'; then type the DBM\'s new values over it and save.')
            ->modalSubmitActionLabel('Start')
            ->action(function () use ($next): void {
                $latest = max($this->years() ?: [0]);
                $now = now();

                DB::transaction(fn () => SalarySchedule::query()->where('year', $latest)->get()->each(
                    fn (SalarySchedule $cell) => SalarySchedule::query()->firstOrCreate(
                        ['year' => $next, 'grade' => $cell->grade, 'step' => $cell->step],
                        ['monthly_salary' => $cell->monthly_salary, 'created_at' => $now, 'updated_at' => $now],
                    ),
                ));

                $this->year = $next;
                $this->loadCells();
                Notification::make()->success()->title("{$next} schedule started from {$latest}")->send();
            });
    }

    protected function getHeaderActions(): array
    {
        return [$this->newYearAction()];
    }

    /** Private, so the browser reaches it only through Save. */
    private function save(): void
    {
        Gate::authorize('create', SalarySchedule::class);

        $this->resetErrorBag();
        $year = $this->loadedYear;
        $changes = [];
        $errors = [];

        foreach ($this->cells as $grade => $steps) {
            foreach (is_array($steps) ? $steps : [] as $step => $value) {
                $grade = (int) $grade;
                $step = (int) $step;

                if ($grade < 1 || $grade > SalarySchedule::GRADES || $step < 1 || $step > SalarySchedule::STEPS) {
                    continue;
                }

                // "16,103.50" as HR copies it from the DBM's table.
                $typed = str_replace(',', '', trim(is_scalar($value) ? (string) $value : ''));

                if ($typed !== '' && preg_match('/^\d{1,8}(\.\d{1,2})?\z/', $typed) !== 1) {
                    $errors["cells.{$grade}.{$step}"] = "SG {$grade} Step {$step}: type an amount in pesos, e.g. 16103 or 16,103.50.";

                    continue;
                }

                $amount = $typed === '' ? null : number_format((float) $typed, 2, '.', '');
                $saved = ($this->saved[$grade][$step] ?? '') === '' ? null : number_format((float) $this->saved[$grade][$step], 2, '.', '');

                if ($amount !== $saved) {
                    $changes[] = [$grade, $step, $amount];
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($changes, $year): void {
            foreach ($changes as [$grade, $step, $amount]) {
                $cell = SalarySchedule::query()->firstOrNew(['year' => $year, 'grade' => $grade, 'step' => $step]);

                if ($amount === null) {
                    // One by one, so each reaches the activity log.
                    $cell->exists && $cell->delete();
                } else {
                    $cell->fill(['monthly_salary' => $amount])->save();
                }
            }
        });

        $count = count($changes);
        Notification::make()->success()
            ->title($count === 0 ? 'No changes to save' : "Salary schedule saved: {$count} ".str('change')->plural($count))
            ->send();

        $this->loadCells();
    }

    /** @return list<int> the years with a schedule, latest first */
    private function years(): array
    {
        return SalarySchedule::query()->distinct()->orderByDesc('year')->pluck('year')->map(fn ($year): int => (int) $year)->all();
    }

    private function loadCells(): void
    {
        $this->resetErrorBag();
        $this->loadedYear = (int) $this->year;
        $cells = [];

        foreach (range(1, SalarySchedule::GRADES) as $grade) {
            $cells[$grade] = array_fill(1, SalarySchedule::STEPS, '');
        }

        foreach (SalarySchedule::query()->where('year', $this->loadedYear)->get() as $cell) {
            // Whole pesos without ".00", as the DBM prints them, so a cell fits on a tablet.
            $cells[$cell->grade][$cell->step] = str_ends_with($cell->monthly_salary, '.00') ? substr($cell->monthly_salary, 0, -3) : $cell->monthly_salary;
        }

        $this->cells = $this->saved = $cells;
    }

    private function unsavedCount(): int
    {
        $count = 0;

        foreach ($this->cells as $grade => $steps) {
            foreach (is_array($steps) ? $steps : [] as $step => $value) {
                $typed = str_replace(',', '', trim(is_scalar($value) ? (string) $value : ''));
                $saved = $this->saved[$grade][$step] ?? '';
                $same = $saved !== '' && is_numeric($typed) ? bccomp($typed, $saved, 2) === 0 : $typed === $saved;
                $count += $same ? 0 : 1;
            }
        }

        return $count;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        return [
            'years' => $this->years(),
            'unsaved' => $this->unsavedCount(),
        ];
    }
}
