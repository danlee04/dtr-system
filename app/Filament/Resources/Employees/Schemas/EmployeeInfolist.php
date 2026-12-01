<?php

namespace App\Filament\Resources\Employees\Schemas;

use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Models\Employee;
use Carbon\CarbonInterface;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * The employee page's Overview tab, after HR's reference: cards of last
 * month, the leave balances and the schedule; the job details as rows; and
 * beside them what needs a look and this year's deductions.
 */
class EmployeeInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                View::make('filament.employees.cards')
                    ->viewData(fn (ViewEmployee $livewire): array => $livewire->overview)
                    ->columnSpanFull(),
                Grid::make(['default' => 1, 'lg' => 3])
                    ->columnSpanFull()
                    ->schema([
                        // Title case and blue icons, after HR's reference (2026-11-23).
                        Section::make('Job Details')
                            ->icon(Heroicon::OutlinedBriefcase)
                            ->iconColor('primary')
                            ->compact()
                            ->divided()
                            ->inlineLabel()
                            ->columnSpan(['lg' => 2])
                            ->schema([
                                TextEntry::make('plantilla_item')
                                    ->label('Plantilla item')
                                    ->placeholder('—'),
                                TextEntry::make('office.name')
                                    ->label('Office'),
                                TextEntry::make('position')
                                    ->placeholder('—'),
                                TextEntry::make('employment_status')
                                    ->label('Employment Status')
                                    ->badge()
                                    ->color('success'),
                                TextEntry::make('salary_grade')
                                    ->label('Salary Grade')
                                    ->formatStateUsing(fn (int $state, Employee $record): string => "SG {$state} · Step ".($record->salary_step ?? 1))
                                    ->placeholder('—'),
                                // From this year's Salary Schedule by the grade and step (HR, 2026-12-01).
                                TextEntry::make('monthly_salary')
                                    ->label('Monthly Salary')
                                    ->state(fn (Employee $record): ?string => $record->monthlySalary())
                                    ->money('PHP')
                                    ->placeholder('—'),
                                // How long they have served, to the day they left if they have.
                                TextEntry::make('date_hired')
                                    ->label('Date Hired')
                                    ->icon(Heroicon::OutlinedCalendar)
                                    ->formatStateUsing(fn (CarbonInterface $state, Employee $record): string => $state->format('M j, Y').' · '.$state->longAbsoluteDiffForHumans($record->date_separated ?? today(), 2))
                                    ->placeholder('—'),
                                TextEntry::make('date_separated')
                                    ->label('Date Separated')
                                    ->date('M j, Y')
                                    ->placeholder('—'),
                                // Blank means their punches cannot be matched yet, so it says so.
                                TextEntry::make('biometric_id')
                                    ->label('Biometric ID')
                                    ->icon(Heroicon::OutlinedFingerPrint)
                                    ->placeholder('Not set'),
                            ]),
                        Group::make([
                            View::make('filament.employees.needs-a-look')
                                ->viewData(fn (ViewEmployee $livewire): array => [...$livewire->overview, 'employee' => $livewire->record])
                                ->visible(fn (ViewEmployee $livewire): bool => $livewire->overview['needsALook'] !== null),
                            // In the Name card's place (HR, 2026-11-23); the name stays in the heading and the form.
                            Section::make('Deductions')
                                ->icon(Heroicon::OutlinedCircleStack)
                                ->iconColor('primary')
                                ->compact()
                                ->visible(fn (ViewEmployee $livewire): bool => $livewire->overview['earns'])
                                ->schema([
                                    View::make('filament.employees.deductions')
                                        ->viewData(fn (ViewEmployee $livewire): array => $livewire->overview),
                                ]),
                        ]),
                    ]),
            ]);
    }
}
