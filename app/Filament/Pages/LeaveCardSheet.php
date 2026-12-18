<?php

namespace App\Filament\Pages;

use App\Enums\CardLineKind;
use App\Enums\LeaveType;
use App\Models\Employee;
use App\Models\LeaveCard;
use App\Models\LeaveCardLine;
use App\Services\Leave\LeaveCardRows;
use App\Services\Leave\LeaveCards as CardEntries;
use App\Services\Leave\LeaveLedger;
use App\Services\Leave\LeavePosting;
use App\Services\MonthOptions;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/**
 * One employee's leave card for a year, laid out as HRM-41 (HR, 2026-12-18):
 * HR types the lines of the Excel card, the system's own lines (credits,
 * leave, DTR deductions) fall in among them by date, and VL and SL run down
 * the card. The first card is a draft until HR posts it.
 */
class LeaveCardSheet extends Page
{
    /** The form fields a LeaveCards refusal can name. */
    private const array FIELDS = ['type', 'leave_type', 'dhm', 'month', 'posted_on', 'particulars', ...CardEntries::AMOUNTS, 'remarks'];

    protected string $view = 'filament.pages.leave-card-sheet';

    protected static ?string $slug = 'leave-card';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public int $employeeId = 0;

    /** From the year select, which sends a string. */
    #[Url]
    public int|string $year = 0;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('viewAny', LeaveCard::class) ?? false;
    }

    public function mount(): void
    {
        Gate::authorize('viewAny', LeaveCard::class);

        $this->employeeId = Employee::query()->findOrFail((int) request()->query('employee'))->id;
        $this->year = $this->cardYear();

        // A month's credit is due on its last day, even when the PC was off then.
        app(LeavePosting::class)->catchUp();
    }

    #[Computed]
    public function employee(): Employee
    {
        return Employee::query()->with('office')->findOrFail($this->employeeId);
    }

    /** The year shown: the one picked, within reason, or this year. */
    public function cardYear(): int
    {
        $year = (int) $this->year;

        return $year >= 1990 && $year <= today()->year + 1 ? $year : today()->year;
    }

    public function getTitle(): string|Htmlable
    {
        return $this->employee->full_name;
    }

    public function getSubheading(): ?string
    {
        return collect([$this->employee->office?->name, $this->employee->position])->filter()->implode(' · ') ?: null;
    }

    protected function getHeaderActions(): array
    {
        return [$this->addLineAction(), $this->postCardAction()];
    }

    public function addLineAction(): Action
    {
        return Action::make('addLine')
            ->label('Add line')
            ->icon(Heroicon::OutlinedPlus)
            ->authorize(fn (): bool => Gate::allows('create', LeaveCard::class))
            ->modalHeading(fn (): string => "Add Line to the {$this->cardYear()} Card")
            ->modalSubmitActionLabel('Add')
            ->schema(fn (): array => $this->lineForm(null))
            ->action(function (array $data, Action $action): void {
                $this->change($action, self::FIELDS, fn () => app(CardEntries::class)->addLine($this->employee, $this->cardYear(), self::serviceData($data)));

                Notification::make()->success()->title('Line added')->send();
            });
    }

    public function editLineAction(): Action
    {
        return Action::make('editLine')
            ->label('Edit')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->link()
            ->authorize(fn (array $arguments): bool => Gate::allows('update', $this->line($arguments)->card))
            ->modalHeading('Edit Line')
            ->modalSubmitActionLabel('Save')
            ->fillForm(fn (array $arguments): array => self::formData($this->line($arguments)))
            ->schema(fn (array $arguments): array => $this->lineForm($this->line($arguments)))
            ->action(function (array $data, array $arguments, Action $action): void {
                $this->change($action, self::FIELDS, fn () => app(CardEntries::class)->updateLine($this->line($arguments), self::serviceData($data)));

                Notification::make()->success()->title('Line saved')->send();
            });
    }

    public function deleteLineAction(): Action
    {
        return Action::make('deleteLine')
            ->label('Delete')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->link()
            ->authorize(fn (array $arguments): bool => Gate::allows('delete', $this->line($arguments)->card))
            ->requiresConfirmation()
            ->modalHeading('Delete this line?')
            ->modalDescription(fn (array $arguments): string => $this->line($arguments)->particulars)
            ->action(function (array $arguments, Action $action): void {
                $this->change($action, [], fn () => app(CardEntries::class)->deleteLine($this->line($arguments)));

                Notification::make()->success()->title('Line deleted')->send();
            });
    }

    public function postCardAction(): Action
    {
        return Action::make('postCard')
            ->label('Post card')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->visible(fn (): bool => $this->card()?->isDraft() ?? false)
            ->authorize(fn (): bool => $this->card() !== null && Gate::allows('post', $this->card()))
            ->requiresConfirmation()
            ->modalHeading(fn (): string => "Post the {$this->cardYear()} card?")
            ->modalDescription("The card's lines will count, and this employee's opening on the Opening Balances page is replaced by the card's.")
            ->modalSubmitActionLabel('Post')
            ->action(function (Action $action): void {
                $this->change($action, [], fn () => app(CardEntries::class)->post($this->card()));

                Notification::make()->success()->title("{$this->cardYear()} card posted")->send();
            });
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $rows = app(LeaveCardRows::class)->for($this->employee, $this->cardYear());

        return [
            'card' => $rows['card'],
            'lines' => $rows['lines'],
            'years' => collect($rows['years'])->push($this->cardYear())->unique()->sortDesc()->values()->all(),
            'balances' => app(LeaveLedger::class)->balances($this->employee),
            'old' => $rows['card'] === null ? null : app(LeaveCardRows::class)->oldBalanceSources($rows['card']),
        ];
    }

    private function card(): ?LeaveCard
    {
        return $this->employee->leaveCards()->where('year', $this->cardYear())->first();
    }

    /**
     * A line of this employee's card: the browser sends the id, so it is
     * looked up within the employee's own cards.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function line(array $arguments): LeaveCardLine
    {
        return LeaveCardLine::query()
            ->whereKey((int) ($arguments['line'] ?? 0))
            ->whereHas('card', fn ($query) => $query->where('employee_id', $this->employeeId))
            ->firstOrFail();
    }

    /**
     * Runs a change, showing a refusal on its field, or as a notification
     * when it names none.
     *
     * @param  list<string>  $fields
     */
    private function change(Action $action, array $fields, Closure $change): void
    {
        try {
            $change();
        } catch (ValidationException $exception) {
            $errors = collect($exception->errors())->mapWithKeys(fn (array $messages, string $key): array => [$key === 'kind' ? 'type' : $key => $messages]);
            $onFields = $errors->only($fields);

            if ($onFields->isEmpty()) {
                Notification::make()->danger()->title($errors->flatten()->first())->send();
                $action->halt();
            }

            // The modal's fields live under its own state path.
            throw ValidationException::withMessages($onFields->mapWithKeys(fn (array $messages, string $key): array => ["mountedActions.{$action->getNestingIndex()}.data.{$key}" => $messages])->all());
        }
    }

    /** @return array<Component> */
    private function lineForm(?LeaveCardLine $editing): array
    {
        $isOpening = fn (Get $get): bool => $get('type') === CardLineKind::Opening->value;
        $kindIs = fn (CardLineKind ...$kinds): Closure => fn (Get $get): bool => in_array(self::kindOf($get('type')), $kinds, true);
        $amount = fn (string $name, string $label): TextInput => TextInput::make($name)
            ->label($label)
            ->placeholder('0.000')
            ->regex('/^\d{1,3}(\.\d{1,3})?$/');

        return [Grid::make(3)->schema([
            Select::make('type')
                ->label('Type')
                ->options($this->typeOptions($editing))
                ->required()
                ->live()
                // An opening stays an opening; edit its balances instead.
                ->disabled($editing?->kind === CardLineKind::Opening)
                ->dehydrated()
                ->afterStateUpdated(fn (Get $get, Set $set) => self::refill($get, $set)),
            Select::make('leave_type')
                ->label('Leave returned')
                ->options(collect(LeaveType::cases())->mapWithKeys(fn (LeaveType $type): array => [$type->value => "{$type->value}: {$type->getLabel()}"])->all())
                ->visible($kindIs(CardLineKind::Returned))
                ->required()
                ->live()
                ->afterStateUpdated(fn (Get $get, Set $set) => self::refill($get, $set)),
            TextInput::make('dhm')
                ->label('Days-hours-minutes')
                ->placeholder('0-5-40')
                ->visible($kindIs(CardLineKind::Tardiness, CardLineKind::Leave, CardLineKind::Returned, CardLineKind::Monetization))
                ->required()
                ->regex(CardEntries::DHM)
                ->live(onBlur: true)
                ->afterStateUpdated(fn (Get $get, Set $set) => self::refill($get, $set)),
            Select::make('month')
                ->label('T/U for the month of')
                ->options(fn (): array => $this->tardinessMonths())
                ->visible($kindIs(CardLineKind::Tardiness))
                ->required(),
            DatePicker::make('posted_on')
                ->label('Period')
                ->helperText('The date HR wrote the line on the card.')
                ->visible(fn (Get $get): bool => ! $isOpening($get))
                ->required(),
            TextInput::make('particulars')
                ->label('Particulars')
                ->visible($kindIs(CardLineKind::Other))
                ->required()
                ->maxLength(120)
                ->columnSpan(2),
            Grid::make(3)->columnSpanFull()->schema([
                $amount('vl_earned', 'VL earned')->label(fn (Get $get): string => $isOpening($get) ? 'VL balance' : 'VL earned'),
                $amount('vl_with_pay', 'VL W/P')->hidden($isOpening),
                $amount('vl_without_pay', 'VL W/O P')->hidden($isOpening),
                $amount('sl_earned', 'SL earned')->label(fn (Get $get): string => $isOpening($get) ? 'SL balance' : 'SL earned'),
                $amount('sl_with_pay', 'SL W/P')->hidden($isOpening),
                $amount('sl_without_pay', 'SL W/O P')->hidden($isOpening),
            ]),
            TextInput::make('remarks')
                ->label('Remarks')
                ->maxLength(255)
                ->columnSpanFull(),
        ])];
    }

    /** @return array<string, string> */
    private function typeOptions(?LeaveCardLine $editing): array
    {
        $card = $this->card();
        $isDraft = $card?->isDraft() ?? ! $this->employee->leaveCards()->whereNotNull('posted_at')->exists();
        $hasOpening = $card?->lines()->where('kind', CardLineKind::Opening)->exists() ?? false;
        $options = [];

        if ($editing?->kind === CardLineKind::Opening || ($editing === null && $isDraft && ! $hasOpening)) {
            $options[CardLineKind::Opening->value] = 'Opening balance';
        }

        $options[CardLineKind::Earned->value] = 'Earned leave';
        $options[CardLineKind::Tardiness->value] = 'Late & undertime (T/U)';

        foreach (LeaveType::cases() as $type) {
            $options["leave:{$type->value}"] = "{$type->value}: {$type->getLabel()}";
        }

        return [
            ...$options,
            CardLineKind::Returned->value => 'Returned leave',
            CardLineKind::Monetization->value => 'Monetization',
            CardLineKind::Other->value => 'Other',
        ];
    }

    /**
     * The months a T/U line may be for: the card's year and the December
     * before it, up to the month before the system writes T/U itself.
     *
     * @return array<string, string>
     */
    private function tardinessMonths(): array
    {
        $first = CarbonImmutable::create($this->cardYear() - 1, 12, 1);
        $last = CarbonImmutable::create($this->cardYear(), 12, 1);
        $start = LeavePosting::configuredStart();

        if ($start !== null && $start->startOfMonth()->lessThanOrEqualTo($last)) {
            $last = $start->startOfMonth()->subMonth();
        }

        $months = [];

        for ($month = $first; $month->lessThanOrEqualTo($last); $month = $month->addMonth()) {
            $months[] = $month->format('Y-m');
        }

        return array_intersect_key(MonthOptions::options($months), array_flip($months));
    }

    /** The picker's choice as the line's kind: "leave:VL" is a Leave line. */
    private static function kindOf(mixed $type): ?CardLineKind
    {
        $type = (string) $type;

        return str_starts_with($type, 'leave:') ? CardLineKind::Leave : CardLineKind::tryFrom($type);
    }

    /** The amounts HR would write for the type and days, which HR may change. */
    private static function refill(Get $get, Set $set): void
    {
        $kind = self::kindOf($get('type'));

        if ($kind === null) {
            return;
        }

        $type = $kind === CardLineKind::Leave
            ? LeaveType::tryFrom(substr((string) $get('type'), 6))
            : LeaveType::tryFrom((string) $get('leave_type'));
        $dhm = trim((string) $get('dhm'));
        $fill = CardEntries::fill($kind, $type, preg_match(CardEntries::DHM, $dhm) === 1 ? CardEntries::days($dhm) : '0.000');

        foreach (CardEntries::AMOUNTS as $column) {
            $set($column, $fill[$column] ?? null);
        }
    }

    /**
     * What the form sent, as LeaveCards takes it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function serviceData(array $data): array
    {
        $kind = self::kindOf($data['type'] ?? null);

        return [
            ...$data,
            'kind' => $kind?->value ?? '',
            'leave_type' => $kind === CardLineKind::Leave ? substr((string) $data['type'], 6) : ($data['leave_type'] ?? null),
        ];
    }

    /** @return array<string, mixed> a line as the form shows it */
    private static function formData(LeaveCardLine $line): array
    {
        $amounts = [];

        foreach (CardEntries::AMOUNTS as $column) {
            $amounts[$column] = bccomp($line->{$column}, '0', 3) === 0 ? null : $line->{$column};
        }

        return [
            ...$amounts,
            'type' => $line->kind === CardLineKind::Leave ? "leave:{$line->leave_type?->value}" : $line->kind->value,
            'leave_type' => $line->kind === CardLineKind::Returned ? $line->leave_type?->value : null,
            'dhm' => CardEntries::dhm($line->days),
            'month' => $line->month,
            'posted_on' => $line->posted_on->toDateString(),
            'particulars' => $line->kind === CardLineKind::Other ? $line->particulars : null,
            'remarks' => $line->remarks,
        ];
    }
}
