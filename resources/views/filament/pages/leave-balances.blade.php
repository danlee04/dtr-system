@use('App\Enums\LeaveType')
<x-filament-panels::page>
    <x-filament::section class="dtr-grid">
        {{-- The search at the left, the filters behind one button at the right, as on a table (HR, 2026-12-01). --}}
        <div class="dtr-grid-toolbar-row">
            @include('filament.grid-search')
            <x-grid-filters :count="$filterCount">
                <label class="dtr-filters-field">
                    <span class="dtr-filters-label">Office</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model="officeId">
                            <option value="">All offices</option>
                            @foreach ($offices as $id => $name)
                                <option value="{{ $id }}">{{ $name }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>

                <label class="dtr-filters-field">
                    <span class="dtr-filters-label">Month</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model="month">
                            @foreach ($this->months() as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
            </x-grid-filters>
        </div>

        @if ($employees->total() > 0)
            <p class="dtr-grid-count"><strong>{{ $monthName }}</strong> · {{ $employees->total() }} {{ str('employee')->plural($employees->total()) }} who earn leave credits</p>

            <div class="dtr-grid-wrap is-full">
                <table class="dtr-grid-table">
                    <thead>
                        <tr>
                            <th scope="col" class="dtr-grid-name">Employee</th>
                            @foreach (LeaveType::tracked() as $type)
                                <th scope="col" class="dtr-grid-divider">{{ $type->getLabel() }}<span class="dtr-grid-sub">days</span></th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($employees as $employee)
                            <tr wire:key="balances-{{ $employee->id }}">
                                <th scope="row" class="dtr-grid-name">
                                    {{ $employee->full_name }}
                                    <span class="dtr-grid-sub">{{ $employee->office?->name ?? 'No office' }}</span>
                                </th>
                                @foreach (LeaveType::tracked() as $type)
                                    @php($cell = $figures[$employee->id][$type->value])
                                    <td class="dtr-grid-value dtr-grid-divider">
                                        {{-- Where the month took something, a sum: the balance before it, what it took (HR, 2026-11-20), then the month's end (HR, 2026-11-23). --}}
                                        @if (bccomp($cell['taken'], '0', 3) > 0)
                                            <span class="dtr-grid-sum">
                                                <span class="dtr-grid-before"><span class="fi-sr-only">Before: </span>{{ bcadd($cell['balance'], $cell['taken'], 3) }}</span>
                                                <span class="dtr-grid-taken">&minus;{{ $cell['taken'] }}</span>
                                                <span class="dtr-grid-total"><span class="fi-sr-only">End of month: </span>{{ $cell['balance'] }}</span>
                                            </span>
                                        @else
                                            {{ $cell['balance'] }}
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <x-filament::pagination :paginator="$employees" :page-options="$pageSizes" current-page-option-property="perPage"
                class="dtr-grid-after" />

            <p class="dtr-grid-hint dtr-grid-after">
                Each balance at the end of the month. Where the month took from it: in grey the balance before, in red what it took (DTR deductions, leave, forced leave, lapse and adjustments). A leave counts in the month of its first date, a monthly credit or a DTR in the month it is for, even when
                posted later, so October's DTR marked final in November is October's.
            </p>
        @else
            <x-filament::empty-state :contained="false" :icon="\Filament\Support\Icons\Heroicon::OutlinedScale"
                :heading="filled(trim($search)) ? 'No one matches “'.trim($search).'”' : 'No one to show'"
                :description="filled(trim($search)) ? 'Try part of the last name, or the plantilla item.' : 'No staff who earn leave credits in this office.'" />
        @endif
    </x-filament::section>
</x-filament-panels::page>
