<?php

namespace App\Filament\Resources\Schedules\Schemas;

use App\Models\Schedule;
use App\Services\Attendance\ScheduleTimes;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class ScheduleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            // Three across, so the modal fills its width instead of leaving half of it blank.
            ->columns(3)
            ->components([
                TextInput::make('code')
                    ->required()
                    ->maxLength(10)
                    ->alphaDash()
                    ->notIn(['OFF'])
                    ->unique()
                    // Checked and saved in capitals: "reg" is REG.
                    ->mutateStateForValidationUsing(self::capitals(...))
                    ->mutateDehydratedStateUsing(self::capitals(...))
                    ->hintIcon(Heroicon::OutlinedInformationCircle, tooltip: 'Short, because it is typed in the duty roster: REG, CWW, AM, PM, N. OFF is the roster\'s day off.'),
                TextInput::make('name')
                    ->required()
                    ->maxLength(100),
                TextInput::make('leave_days')
                    ->label('Days charged to VL/SL')
                    ->required()
                    ->default('1.000')
                    ->regex('/^\d(\.\d{1,3})?\z/')
                    ->rules([
                        fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            if (preg_match('/^\d(\.\d{1,3})?\z/', (string) $value) === 1 && bccomp((string) $value, '0', 3) === 0) {
                                $fail('A day of leave must charge more than zero.');
                            }
                        },
                    ])
                    ->hintIcon(Heroicon::OutlinedInformationCircle, tooltip: 'Per day of leave: 1 for most schedules, 1.25 for the 4-Day Week (10-hour days). SPL and Wellness always charge 1.'),
                CheckboxList::make('work_days')
                    ->options(Schedule::WEEKDAYS)
                    ->columns(7)
                    ->columnSpan(2)
                    ->hintIcon(Heroicon::OutlinedInformationCircle, tooltip: 'For employees assigned this schedule. A schedule used only in the duty roster needs none.'),
                // Label on top, so the switch lines up with the fields beside it.
                Toggle::make('is_active')
                    ->label('Active')
                    ->default(true)
                    ->inline(false),
                // A heading, not a card: a card inside the modal is a box in a box.
                Section::make('Hours')
                    ->description('A time earlier than the one before it is the next day, so a night shift needs nothing extra.')
                    ->contained(false)
                    ->columns(4)
                    ->columnSpanFull()
                    ->schema([
                        self::time('block1_in', 'First in')
                            ->required()
                            ->rules([
                                fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    $times = array_values(array_filter(
                                        [$value, $get('block1_out'), $get('block2_in'), $get('block2_out')],
                                        filled(...),
                                    ));
                                    $offsets = ScheduleTimes::offsets($times);

                                    // A 24-hour duty, 8:00 to 8:00, is the longest (HR, 2026-11-24).
                                    if (end($offsets) > ScheduleTimes::DAY) {
                                        $fail('From the first in to the last out can be 24 hours at most. A time earlier than the one before it counts as the next day.');
                                    }
                                },
                            ]),
                        // One block may be typed as first in and first out, or as first in and second out with no break (HR, 2026-11-24);
                        // the second way is saved as the first.
                        self::time('block1_out', 'First out')
                            ->required(fn (Get $get): bool => blank($get('block2_out')) || filled($get('block2_in')))
                            ->mutateDehydratedStateUsing(fn (?string $state, Get $get): ?string => $state ?? (blank($get('block2_in')) ? $get('block2_out') : null)),
                        self::time('block2_in', 'Second in')
                            // Rules, not required(): required() also renders the browser's own "required",
                            // judged when the form opens, so clearing a break's times could not be saved (HR, 2026-12-28).
                            ->requiredWithAll(['block1_out', 'block2_out'])
                            // HR met a bare "required" and took Second in for a field that cannot be left out (2026-12-28).
                            ->validationMessages(['required_with_all' => 'A schedule with a lunch break needs its Second in. For hours with no break, put the end time in First out and clear Second out.']),
                        self::time('block2_out', 'Second out')
                            ->requiredWith('block2_in')
                            ->mutateDehydratedStateUsing(fn (?string $state, Get $get): ?string => blank($get('block1_out')) && blank($get('block2_in')) ? null : $state),
                        // The 4 PM to 8 AM duty is two days: typed on Nov 2 in the roster, it takes Nov 3 too (HR, 2026-12-02).
                        Select::make('days_covered')
                            ->label('Days covered')
                            ->options([1 => '1 day', 2 => '2 days'])
                            ->required()
                            ->default(1)
                            ->selectablePlaceholder(false)
                            ->rules([
                                fn (Get $get, ?Schedule $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                                    $times = array_values(array_filter(
                                        [$get('block1_in'), $get('block1_out'), $get('block2_in'), $get('block2_out')],
                                        filled(...),
                                    ));

                                    if ((int) $value !== 2 || $times === []) {
                                        return;
                                    }

                                    // Every assigned day would make the next one part of a duty, past DTRs included.
                                    if ($record?->assignments()->exists()) {
                                        $fail('Employees have this schedule as their fixed schedule. A 2-day duty is for the duty roster only.');

                                        return;
                                    }

                                    [$hours, $minutes] = array_map(intval(...), explode(':', $times[0]));
                                    $offsets = ScheduleTimes::offsets($times);

                                    if ($hours * 60 + $minutes + end($offsets) < ScheduleTimes::DAY) {
                                        $fail('2 days is for hours that end on the next day, such as 4:00 PM to 8:00 AM.');
                                    }
                                },
                            ])
                            ->hintIcon(Heroicon::OutlinedInformationCircle, tooltip: '2 for the 4 PM to 8 AM duty: typed on a day in the duty roster, it takes the next day too, which is locked. 1 for every other schedule, the 24-hour duty included.'),
                    ]),
            ]);
    }

    /**
     * Whole minutes, saved the way MySQL's TIME column returns them, so an
     * unchanged time is not a change.
     */
    private static function time(string $name, string $label): TimePicker
    {
        return TimePicker::make($name)
            ->label($label)
            ->seconds(false)
            ->format('H:i:s');
    }

    private static function capitals(?string $state): ?string
    {
        return $state === null ? null : mb_strtoupper(trim($state));
    }
}
