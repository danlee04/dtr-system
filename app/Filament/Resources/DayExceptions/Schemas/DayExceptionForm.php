<?php

namespace App\Filament\Resources\DayExceptions\Schemas;

use App\Enums\ExceptionType;
use App\Enums\LeaveCoverage;
use App\Models\DayException;
use App\Models\Employee;
use Closure;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class DayExceptionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            // Three across, so a short form fills the modal instead of leaving half of it blank.
            ->columns(3)
            ->components([
                Select::make('employee_id')
                    ->label('Employee')
                    ->options(fn (?DayException $record): array => self::employeeOptions($record?->employee_id))
                    ->searchable()
                    ->required()
                    ->columnSpan(2),
                ...self::fields(fn (Get $get): mixed => $get('employee_id')),
            ]);
    }

    /**
     * The entry's own fields: here, and on a DTR's view, where the employee is
     * the DTR's. $employeeId says whose entries the dates may not overlap;
     * $editing is the entry changed from a DTR's view, which overlaps nothing.
     *
     * @param  Closure(Get): mixed  $employeeId
     * @return array<int, DatePicker|Select|TextInput>
     */
    public static function fields(Closure $employeeId, ?DayException $editing = null): array
    {
        return [
            Select::make('type')
                ->options(ExceptionType::class)
                ->default(ExceptionType::OfficialBusiness->value)
                ->required(),
            DatePicker::make('date_from')
                ->label('From')
                ->required()
                ->rules([
                    // On a DTR's view the record is the DTR, so only an entry being edited is left out.
                    fn (Get $get, mixed $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record, $employeeId, $editing): void {
                        $employee = $employeeId($get);
                        $record = $record instanceof DayException ? $record : $editing;

                        if (blank($employee) || blank($get('date_to'))) {
                            return;
                        }

                        $coverage = $get->enum('coverage', LeaveCoverage::class);
                        $overlaps = DayException::query()
                            ->where('employee_id', $employee)
                            ->when($record, fn (Builder $query) => $query->whereKeyNot($record->getKey()))
                            ->whereDate('date_from', '<=', $get('date_to'))
                            ->whereDate('date_to', '>=', $value)
                            ->get()
                            // A morning and an afternoon may share a date.
                            ->reject(fn (DayException $other): bool => $coverage !== LeaveCoverage::WholeDay
                                && $other->coverage !== LeaveCoverage::WholeDay
                                && $other->coverage !== $coverage)
                            ->isNotEmpty();

                        if ($overlaps) {
                            $fail('These dates overlap an OB, travel order, leave or gate pass already recorded for this employee.');
                        }
                    },
                ]),
            DatePicker::make('date_to')
                ->label('To')
                ->required()
                ->afterOrEqual('date_from')
                ->rules([
                    fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        if ($get->enum('coverage', LeaveCoverage::class) !== LeaveCoverage::WholeDay && $value !== $get('date_from')) {
                            $fail('A morning or an afternoon covers one date only.');
                        }
                    },
                ]),
            Select::make('coverage')
                ->label('Covers')
                ->options(LeaveCoverage::class)
                ->default(LeaveCoverage::WholeDay->value)
                ->required(),
            TextInput::make('reference_no')
                ->label('Reference no.')
                ->maxLength(50)
                ->hintIcon(Heroicon::OutlinedInformationCircle, tooltip: 'The slip, travel order or gate pass number, if it has one.'),
            TextInput::make('remarks')
                ->maxLength(255)
                ->columnSpan(2),
        ];
    }

    /**
     * Active employees, and the one already on the entry, so editing an old
     * entry for someone since separated still works.
     *
     * @return array<int, string>
     */
    private static function employeeOptions(?int $current): array
    {
        return Employee::query()
            ->where(fn (Builder $query) => $query->where('is_active', true)->orWhere('id', $current))
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get()
            ->mapWithKeys(fn (Employee $employee): array => [$employee->id => $employee->nameAndItem()])
            ->all();
    }
}
