<?php

namespace App\Filament\Resources\DtrUploads\Actions;

use App\Enums\AttendanceStatus;
use App\Enums\DtrSlot;
use App\Enums\ManualTapReason;
use App\Filament\Resources\DtrUploads\Schemas\DtrUploadInfolist;
use App\Models\DtrDay;
use App\Models\DtrUpload;
use App\Models\ManualTap;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * HR copies into a DTR the times the employee wrote on the paper and the
 * supervisor signed. It opens from a blank ("+ Add"), a printed time or a
 * time HR filled, over the DTR's view, and shows that date's four slots. A
 * printed time can be corrected when the device got it wrong (HR,
 * 2026-11-18), or erased when nobody tapped it; any blank can be typed in,
 * as the device can print a tap in the wrong column, except on a rest day,
 * holiday or suspension, where nothing is computed (HR, 2026-12-28).
 *
 * The date and slot come from the browser, so every step works the date out
 * again from the DTR on the server and acts on nothing else.
 */
class FillDayAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'fillDay';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->link()
            ->size(Size::Small)
            ->label(function (DtrUpload $record, array $arguments): string|Htmlable {
                $tap = self::filledTap($record, $arguments);

                // Both parts are built here; neither is text anyone typed. An erased time shows the printed one struck out.
                return match (true) {
                    $tap === null => DtrUploadInfolist::clock(self::printedTime($record, $arguments)) ?? 'Add',
                    $tap->time === null => new HtmlString('<s class="dtr-grid-time">'.e(DtrUploadInfolist::clock(self::printedTime($record, $arguments))).'</s> <span class="dtr-grid-hr-tag">HR</span>'),
                    default => new HtmlString('<span class="dtr-grid-time">'.e(DtrUploadInfolist::clock($tap->time)).'</span> <span class="dtr-grid-hr-tag">HR</span>'),
                };
            })
            ->icon(fn (DtrUpload $record, array $arguments): ?Heroicon => self::filledTap($record, $arguments) === null && self::printedTime($record, $arguments) === null ? Heroicon::Plus : null)
            // A blank the computation does not ask for is a bare "+", so the grid stays quiet.
            ->hiddenLabel(fn (DtrUpload $record, array $arguments): bool => self::isSpareBlank($record, $arguments))
            ->tooltip(fn (DtrUpload $record, array $arguments): ?string => match (true) {
                ($tap = self::filledTap($record, $arguments)) !== null => (($printed = self::printedTime($record, $arguments)) !== null ? 'Printed '.DtrUploadInfolist::clock($printed).($tap->time === null ? ', erased' : '').' · ' : '')
                    ."{$tap->reason->getLabel()} · ".($tap->filledBy->name ?? 'HR').", {$tap->updated_at->format('M j')}",
                self::isSpareBlank($record, $arguments) => 'Add a time',
                default => null,
            })
            ->extraAttributes(fn (DtrUpload $record, array $arguments): array => self::triggerAttributes($record, $arguments))
            ->authorize('update')
            ->visible(fn (DtrUpload $record, array $arguments): bool => in_array(DtrSlot::tryFrom((string) ($arguments['slot'] ?? '')), self::day($record, $arguments)['editable'] ?? [], true))
            ->modalHeading(fn (DtrUpload $record, array $arguments): string => 'Times for '.(self::day($record, $arguments)['date'] ?? null)?->format('D, M j'))
            ->modalDescription(fn (DtrUpload $record, array $arguments): string => self::description($record, $arguments))
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (DtrUpload $record, array $arguments): array => self::filledForm($record, $arguments))
            ->schema(fn (DtrUpload $record, array $arguments): array => self::fields($record, $arguments))
            ->extraModalFooterActions(fn (DtrUpload $record, array $arguments): array => [
                Action::make('removeHrTimes')
                    ->label('Remove HR times')
                    ->color('danger')
                    ->outlined()
                    ->authorize('update')
                    ->visible(fn (): bool => (self::day($record, $arguments)['filled'] ?? null)?->isNotEmpty() ?? false)
                    ->action(function () use ($record, $arguments): void {
                        // One by one, so each removal reaches the activity log.
                        (self::day($record, $arguments)['filled'] ?? new Collection)->each->delete();
                        $record->forgetComputed();

                        Notification::make()->title('HR times removed')->success()->send();
                    })
                    ->cancelParentActions('fillDay'),
            ])
            ->action(function (array $data, DtrUpload $record, array $arguments, Action $action): void {
                $day = self::day($record, $arguments);

                if ($day === null) {
                    return;
                }

                /** @var array<string, array{0: ?string}|null> $entered slot => [the HR time, null when erased], or null for no HR time */
                $entered = [];

                foreach ($day['editable'] as $slot) {
                    $time = filled($data[$slot->value] ?? null) ? substr($data[$slot->value], 0, 5).':00' : null;
                    $printed = $day['row']?->{$slot->value};
                    $entered[$slot->value] = match (true) {
                        // A printed time left as it is, or typed back, needs no HR time.
                        $printed !== null && $time === substr($printed, 0, 5).':00' => null,
                        // A printed time cleared is erased (HR, 2026-12-28); a blank left blank is nothing.
                        $printed !== null || $time !== null => [$time],
                        default => null,
                    };
                }

                if (array_filter($entered) === [] && $day['filled']->isEmpty()) {
                    Notification::make()->title('Nothing to save: enter or change a time')->danger()->send();

                    $action->halt();
                }

                $values = [
                    'reason' => $data['reason'] instanceof ManualTapReason ? $data['reason'] : ManualTapReason::from($data['reason']),
                    'remarks' => filled($data['remarks'] ?? null) ? $data['remarks'] : null,
                    'filled_by_user_id' => auth()->id(),
                ];

                // shortcut: two people saving the same blank at once can hit the unique key; lock the row if HR ever works one DTR from two desks.
                DB::transaction(function () use ($entered, $day, $values, $record): void {
                    foreach ($entered as $slot => $wanted) {
                        $tap = $day['filled']->get($slot);

                        if ($wanted === null) {
                            $tap?->delete();
                        } elseif ($tap !== null) {
                            $tap->update(['time' => $wanted[0], ...$values]);
                        } else {
                            ManualTap::create(['employee_id' => $record->employee_id, 'date' => $day['date']->toDateString(), 'slot' => $slot, 'time' => $wanted[0], ...$values]);
                        }
                    }
                });

                $record->forgetComputed();
                $saved = count(array_filter($entered));

                Notification::make()
                    ->title($saved > 0 ? $saved.' '.str('time')->plural($saved).' saved' : 'HR times removed')
                    ->success()
                    ->send();
            });
    }

    /**
     * The date asked for, if it is on this DTR: the slots HR may type in, the
     * printed times, the times HR filled, and the blanks the computation asks for.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{date: CarbonImmutable, row: ?DtrDay, filled: Collection<string, ManualTap>, editable: list<DtrSlot>, needed: list<DtrSlot>, schedule: array<string, string>}|null
     */
    public static function day(DtrUpload $record, array $arguments): ?array
    {
        [$date, $result] = $record->computedDayFor($arguments['date'] ?? null) ?? [null, null];

        if ($result === null) {
            return null;
        }

        $value = $date->toDateString();
        $row = $record->days->first(fn (DtrDay $day): bool => $day->date->toDateString() === $value);
        $filled = (new Collection(DtrSlot::cases()))
            ->mapWithKeys(fn (DtrSlot $slot): array => [$slot->value => $record->filledTimes()->get("{$value} {$slot->value}")])
            ->filter();

        // The blanks of a rest day, holiday or suspension take no time, as nothing on it is computed;
        // a printed time can still be fixed, such as a duty's time out the morning after (HR, 2026-12-28).
        $editable = ! in_array($result->status, [AttendanceStatus::RestDay, AttendanceStatus::Holiday, AttendanceStatus::Suspended], true) ? DtrSlot::cases() : array_values(array_filter(
            DtrSlot::cases(),
            fn (DtrSlot $slot): bool => $row?->{$slot->value} !== null || in_array($slot, $result->fillable, true) || $filled->has($slot->value),
        ));

        return $editable === [] ? null : ['date' => $date, 'row' => $row, 'filled' => $filled, 'editable' => $editable, 'needed' => $result->fillable, 'schedule' => $result->scheduleTimes];
    }

    /**
     * A blank, neither printed nor filled, that the computation does not ask for.
     *
     * @param  array<string, mixed>  $arguments
     */
    private static function isSpareBlank(DtrUpload $record, array $arguments): bool
    {
        $day = self::day($record, $arguments);
        $slot = DtrSlot::tryFrom((string) ($arguments['slot'] ?? ''));

        return $day !== null && $slot !== null
            && $day['row']?->{$slot->value} === null
            && ! $day['filled']->has($slot->value)
            && ! in_array($slot, $day['needed'], true);
    }

    /** @param  array<string, mixed>  $arguments */
    private static function filledTap(DtrUpload $record, array $arguments): ?ManualTap
    {
        $slot = DtrSlot::tryFrom((string) ($arguments['slot'] ?? ''));

        return $slot === null ? null : self::day($record, $arguments)['filled'][$slot->value] ?? null;
    }

    /** @param  array<string, mixed>  $arguments */
    private static function printedTime(DtrUpload $record, array $arguments): ?string
    {
        $slot = DtrSlot::tryFrom((string) ($arguments['slot'] ?? ''));

        return $slot === null ? null : (self::day($record, $arguments)['row'] ?? null)?->{$slot->value};
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, string>
     */
    private static function triggerAttributes(DtrUpload $record, array $arguments): array
    {
        $day = self::day($record, $arguments);
        $slot = DtrSlot::tryFrom((string) ($arguments['slot'] ?? ''));

        if ($day === null || $slot === null) {
            return [];
        }

        $filled = $day['filled']->has($slot->value);
        $printed = $day['row']?->{$slot->value} !== null;

        return [
            'class' => match (true) {
                $filled => 'dtr-grid-hr',
                $printed => 'dtr-grid-printed',
                in_array($slot, $day['needed'], true) => 'dtr-grid-add',
                default => 'dtr-grid-spare',
            },
            'aria-label' => ($filled || $printed ? 'Change' : 'Add')." {$slot->getLabel()}, {$day['date']->format('D, M j')}",
        ];
    }

    /** @param  array<string, mixed>  $arguments */
    private static function description(DtrUpload $record, array $arguments): string
    {
        $last = (self::day($record, $arguments)['filled'] ?? new Collection)->sortByDesc('updated_at')->first();

        return $last === null
            ? 'Copy the time written on the DTR and signed by the supervisor: into a blank, or over a time the device got wrong.'
            : 'Copied in by '.($last->filledBy->name ?? 'HR')." on {$last->updated_at->format('M j')} · {$last->reason->getLabel()}";
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private static function filledForm(DtrUpload $record, array $arguments): array
    {
        $day = self::day($record, $arguments);

        if ($day === null) {
            return [];
        }

        $times = [];

        foreach ($day['editable'] as $slot) {
            // HR's time wins, an erased one too.
            $tap = $day['filled']->get($slot->value);
            $time = $tap !== null ? $tap->time : $day['row']?->{$slot->value};

            if ($time !== null) {
                $times[$slot->value] = substr($time, 0, 5);
            }
        }

        $first = $day['filled']->first();
        $focus = DtrSlot::tryFrom((string) ($arguments['slot'] ?? ''));

        return [
            ...$times,
            // Opened on a printed time, HR is most likely correcting what the device got wrong.
            'reason' => $first->reason ?? ($focus !== null && $day['row']?->{$focus->value} !== null ? ManualTapReason::DeviceError : ManualTapReason::ForgotToTap),
            'remarks' => $first?->remarks,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<int, mixed>
     */
    private static function fields(DtrUpload $record, array $arguments): array
    {
        $day = self::day($record, $arguments);

        if ($day === null) {
            return [];
        }

        $focus = DtrSlot::tryFrom((string) ($arguments['slot'] ?? ''));

        return [
            Grid::make(['default' => 2, 'sm' => 4])
                ->schema(array_map(fn (DtrSlot $slot): TextEntry|TimePicker => ! in_array($slot, $day['editable'], true)
                    // A blank of a rest day, holiday or suspension.
                    ? TextEntry::make("shown_{$slot->value}")->label($slot->getLabel())->state('—')
                    : TimePicker::make($slot->value)
                        ->label($slot->getLabel())
                        // No "(optional)": none is needed on its own, but one of them is.
                        ->afterLabel(null)
                        ->seconds(false)
                        ->autofocus($slot === $focus)
                        // Where the time came from, beside the label, not on a line of its own. None is required:
                        // a printed time can be erased too, when nobody tapped it (HR, 2026-12-28).
                        ->hint(match (true) {
                            ($printed = $day['row']?->{$slot->value}) !== null && $day['filled']->has($slot->value) => 'Printed '.DtrUploadInfolist::clock($printed),
                            $printed !== null => 'Printed',
                            $day['filled']->has($slot->value) => 'By HR',
                            default => null,
                        })
                        ->rules([self::inOrder($slot, $day)]),
                    DtrSlot::cases())),
            Radio::make('reason')
                ->options(ManualTapReason::class)
                ->inline()
                ->required()
                // The schedule's time goes into a blank: on an OB every blank, on a gate pass only the time clicked; HR may still change it (HR, 2026-11-23).
                ->live()
                ->afterStateUpdated(function (mixed $state, Get $get, Set $set) use ($day, $focus): void {
                    $reason = $state instanceof ManualTapReason ? $state : ManualTapReason::tryFrom((string) $state);
                    $slots = match ($reason) {
                        ManualTapReason::OfficialBusiness => $day['editable'],
                        ManualTapReason::GatePass => array_filter([$focus], fn (?DtrSlot $slot): bool => in_array($slot, $day['editable'], true)),
                        default => [],
                    };

                    foreach ($slots as $slot) {
                        if (blank($get($slot->value)) && isset($day['schedule'][$slot->value])) {
                            $set($slot->value, $day['schedule'][$slot->value]);
                        }
                    }
                }),
            TextInput::make('remarks')
                ->label('Note')
                ->maxLength(255),
        ];
    }

    /**
     * A time falls between the times before and after it in the form, printed
     * ones included, so 5:00 AM typed for 5:00 PM is caught.
     *
     * @param  array{row: ?DtrDay, editable: list<DtrSlot>}  $day
     */
    private static function inOrder(DtrSlot $slot, array $day): Closure
    {
        return fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $slot, $day): void {
            if (blank($value)) {
                return;
            }

            $times = [];

            foreach (DtrSlot::cases() as $other) {
                $time = in_array($other, $day['editable'], true) ? $get($other->value) : null;

                if (filled($time)) {
                    $times[$other->value] = substr($time, 0, 5);
                }
            }

            $mine = substr($value, 0, 5);
            $position = array_search($slot, DtrSlot::cases(), true);
            $before = array_reverse(array_slice(DtrSlot::cases(), 0, $position));
            $after = array_slice(DtrSlot::cases(), $position + 1);
            $previous = array_find($before, fn (DtrSlot $other): bool => isset($times[$other->value]));
            $next = array_find($after, fn (DtrSlot $other): bool => isset($times[$other->value]));

            if ($previous !== null && $mine < $times[$previous->value]) {
                $fail(DtrUploadInfolist::clock($mine)." is before the {$previous->getLabel()}, ".DtrUploadInfolist::clock($times[$previous->value]).'. Check AM or PM.');
            } elseif ($next !== null && $mine > $times[$next->value]) {
                $fail(DtrUploadInfolist::clock($mine)." is after the {$next->getLabel()}, ".DtrUploadInfolist::clock($times[$next->value]).'. Check AM or PM.');
            }
        };
    }
}
