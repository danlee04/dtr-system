@php
    use App\Services\Attendance\HabitualTardiness;
    use Filament\Support\Icons\Heroicon;
@endphp
<x-filament-panels::page>
    <x-filament::section class="dtr-grid">
        @if ($errors->any())
            <ul role="alert" class="dtr-grid-errors">
                @foreach ($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        @endif

        {{-- The search at the left, the filters behind one button at the right, as on a table (HR, 2026-12-01). --}}
        <div class="dtr-grid-toolbar-row">
            @include('filament.grid-search')
            <x-grid-filters :count="$filterCount">
                <label class="dtr-filters-field">
                    <span class="dtr-filters-label">Year</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model="year">
                            @foreach ($years as $option)
                                <option value="{{ $option }}">{{ $option }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>

                <label class="dtr-filters-field">
                    <span class="dtr-filters-label">Half</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model="half">
                            <option value="1">January–June</option>
                            <option value="2">July–December</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
            </x-grid-filters>
        </div>

        @if ($rows !== [])
            <p class="dtr-grid-count">
                <strong>{{ $label }}</strong> · {{ count($rows) }} {{ str('employee')->plural(count($rows)) }} late 10 or more times in a month · {{ $habitualCount }} habitual
            </p>

            <div class="dtr-grid-wrap is-full">
                <table class="dtr-grid-table is-dense dtr-tardiness">
                    <thead>
                        <tr class="dtr-grid-group">
                            <th scope="col" class="dtr-grid-name"></th>
                            @foreach ($months as $month)
                                <th scope="colgroup" colspan="2" class="dtr-grid-divider">{{ $month->format('M') }}</th>
                            @endforeach
                            <th scope="col" class="dtr-grid-divider"></th>
                        </tr>
                        <tr>
                            <th scope="col" class="dtr-grid-name">Employee</th>
                            @foreach ($months as $month)
                                <th scope="col" class="dtr-grid-divider">Late</th>
                                <th scope="col"><abbr title="Undertime">UT</abbr></th>
                            @endforeach
                            <th scope="col" class="dtr-grid-divider dtr-grid-start">Habitual</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as ['employee' => $employee, 'lates' => $lates, 'undertimes' => $undertimes, 'habitual' => $habitual])
                            <tr wire:key="habitual-{{ $employee->id }}">
                                <th scope="row" class="dtr-grid-name">
                                    {{ $employee->full_name }}
                                    <span class="dtr-grid-sub">{{ $employee->office?->name ?? 'No office' }}</span>
                                </th>
                                @foreach ($lates as $month => $count)
                                    <td class="dtr-grid-value dtr-grid-divider">
                                        @if ($count === null)
                                            —
                                        @elseif ($count >= HabitualTardiness::LATES)
                                            <x-filament::badge color="warning" size="sm">{{ $count }}</x-filament::badge>
                                        @else
                                            {{ $count }}
                                        @endif
                                    </td>
                                    <td class="dtr-grid-value">
                                        @if ($undertimes[$month] === null)
                                            —
                                        @elseif ($undertimes[$month] >= HabitualTardiness::UNDERTIMES)
                                            <x-filament::badge color="warning" size="sm">{{ $undertimes[$month] }}</x-filament::badge>
                                        @else
                                            {{ $undertimes[$month] }}
                                        @endif
                                    </td>
                                @endforeach
                                <td class="dtr-grid-divider">
                                    @if ($habitual !== [])
                                        <x-filament::badge color="danger">Habitual</x-filament::badge>
                                        <span class="dtr-grid-sub">{{ HabitualTardiness::monthNames($habitual) }}</span>
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <p class="dtr-grid-hint dtr-grid-after">
                Late ten or more times in a month, in two months of the same half year or in two months in a row, is habitual tardiness under CSC rules. Every late counts once: late in the morning and again after lunch is two. UT is the number of undertimes in the month, an absent day counting as one; ten or more is marked as the lates are, but UT does not count toward the rule. Only staff who earn leave credits are counted, from their uploaded DTRs. A DTR uploaded or removed, or a time HR fills in, shows at once; a change to a leave, OB, holiday or schedule shows within 10 minutes.
            </p>
        @else
            <x-filament::empty-state
                :contained="false"
                :icon="Heroicon::OutlinedCheckCircle"
                :heading="filled(trim($search)) ? 'No one matches “'.trim($search).'”' : 'No one late 10 or more times'"
                :description="filled(trim($search)) ? 'Try part of the last name, or the plantilla item.' : 'No one was late ten or more times in a month in '.$label.', from the DTRs uploaded.'"
            />
        @endif
    </x-filament::section>
</x-filament-panels::page>
