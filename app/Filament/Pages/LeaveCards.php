<?php

namespace App\Filament\Pages;

use App\Enums\EmploymentStatus;
use App\Enums\NavigationGroup;
use App\Models\Employee;
use App\Models\LeaveCard;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * The staff whose leave cards HR keeps here, typed by hand from the Excel
 * cards (HR, 2026-12-18), each with where its card stands. A row opens the
 * card.
 */
class LeaveCards extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.leave-cards';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::RectangleStack;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Leave;

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Leave Card';

    public static function canAccess(): bool
    {
        return auth()->user()?->can('viewAny', LeaveCard::class) ?? false;
    }

    public function table(Table $table): Table
    {
        $earning = array_filter(EmploymentStatus::cases(), fn (EmploymentStatus $status): bool => $status->earnsLeaveCredits());

        return $table
            ->query(Employee::query()
                ->where('is_active', true)
                ->whereIn('employment_status', $earning)
                ->with(['office', 'leaveCards']))
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('last_name')->orderBy('first_name'))
            ->columns([
                TextColumn::make('full_name')
                    ->label('Employee')
                    ->searchable(['last_name', 'first_name'])
                    ->wrap(false),
                TextColumn::make('office.name')
                    ->label('Office')
                    ->placeholder('No office'),
                TextColumn::make('position')
                    ->placeholder('—')
                    ->visibleFrom('xl'),
                TextColumn::make('card')
                    ->label('Card')
                    ->badge()
                    ->state(fn (Employee $record): string => match (true) {
                        $record->leaveCards->contains(fn (LeaveCard $card): bool => $card->isDraft()) => 'Draft',
                        $record->leaveCards->isNotEmpty() => 'Posted',
                        default => 'No card',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'Draft' => 'warning',
                        'Posted' => 'success',
                        default => 'gray',
                    }),
            ])
            ->recordUrl(fn (Employee $record): string => LeaveCardSheet::getUrl(['employee' => $record->id]))
            ->emptyStateHeading('No staff who earn leave credits');
    }
}
