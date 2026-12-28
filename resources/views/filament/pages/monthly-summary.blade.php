@use('App\Filament\Resources\DtrUploads\Schemas\DtrUploadInfolist')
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
                            @foreach ($months as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>

                @if ($monthName !== null)
                    <label class="dtr-filters-check">
                        <x-filament::input.checkbox wire:model="withoutPayOnly" />
                        Without pay only
                    </label>
                @endif
            </x-grid-filters>
        </div>

        @if ($rows->total() > 0)
            <p class="dtr-grid-count">
                <strong>{{ $monthName }}</strong> · {{ $rows->total() }} {{ str('employee')->plural($rows->total()) }} who earn leave credits ·
                {{ $withDtr }} with a DTR for the month
            </p>

            <div class="dtr-grid-wrap is-full">
                <table class="dtr-grid-table">
                    {{-- The office under the name and the times under the hours, as on Duty Roster, so the report fits a laptop or a tablet. --}}
                    <thead>
                        <tr>
                            <th scope="col" class="dtr-grid-name">Employee</th>
                            <th scope="col" class="dtr-grid-divider">Late</th>
                            <th scope="col" class="dtr-grid-divider">Undertime</th>
                            <th scope="col" class="dtr-grid-divider">Absent<span class="dtr-grid-sub">days</span>
                            </th>
                            <th scope="col">Equivalent<span class="dtr-grid-sub">days of leave</span></th>
                            <th scope="col" class="dtr-grid-divider">Without pay<span class="dtr-grid-sub">days</span></th>
                            <th scope="col" class="dtr-grid-divider dtr-grid-start">Notes</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as ['employee' => $employee, 'dtr' => $dtr, 'final' => $final, 'notes' => $notes, 'withoutPay' => $withoutPay])
                            <tr wire:key="summary-{{ $employee->id }}" @class(['is-muted' => $dtr === null])>
                                <th scope="row" class="dtr-grid-name">
                                    {{ $employee->full_name }}
                                    <span class="dtr-grid-sub">{{ $employee->office?->name ?? 'No office' }}</span>
                                </th>
                                @foreach ([[$dtr?->late, $dtr?->lateCount], [$dtr?->undertime, $dtr?->undertimeCount]] as [$minutes, $times])
                                    <td class="dtr-grid-value dtr-grid-divider">
                                        @if ($dtr === null)
                                            —
                                        @else
                                            {{ DtrUploadInfolist::hours($minutes) }}
                                            <span class="dtr-grid-sub">{{ $times }} {{ str('time')->plural($times) }}</span>
                                        @endif
                                    </td>
                                @endforeach
                                <td class="dtr-grid-value dtr-grid-divider">{{ $dtr?->absent ?? '—' }}</td>
                                <td class="dtr-grid-value">{{ $dtr?->dayEquivalent ?? '—' }}</td>
                                {{-- One column on screen, so the report still fits a tablet; the Excel has the three. --}}
                                <td class="dtr-grid-value dtr-grid-divider">
                                    @if ($dtr === null && bccomp($withoutPay['leave'], '0', 3) === 0)
                                        —
                                    @else
                                        {{ $withoutPay['total'] }}
                                        @if (bccomp($withoutPay['total'], '0', 3) > 0)
                                            <span class="dtr-grid-sub">DTR {{ $withoutPay['dtr'] }} · leave {{ $withoutPay['leave'] }}</span>
                                        @endif
                                    @endif
                                </td>
                                <td class="dtr-grid-divider">
                                    <div class="dtr-grid-badges">
                                        {{-- Its figures can still change (HR, 2026-12-28); as on DTR Uploads. --}}
                                        @if ($final === false)
                                            <x-filament::badge color="gray" :icon="\Filament\Support\Icons\Heroicon::OutlinedLockOpen">Not final</x-filament::badge>
                                        @endif
                                        @foreach ($notes as $note)
                                            <x-filament::badge color="warning">{{ $note }}</x-filament::badge>
                                        @endforeach
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <x-filament::pagination :paginator="$rows" :page-options="$pageSizes" current-page-option-property="perPage"
                class="dtr-grid-after" />

            <p class="dtr-grid-hint dtr-grid-after">
                Late, undertime and absences of permanent and co-terminous staff, from their uploaded DTRs. The equivalent is late and undertime together, as days of leave by the CSC table. A DTR that matched no
                employee is left out until you choose its employee on DTR Uploads.
            </p>
        @elseif ($monthName === null)
            <x-filament::empty-state :contained="false" :icon="\Filament\Support\Icons\Heroicon::OutlinedCalendar" heading="Choose a month"
                description="The summary covers one calendar month." />
        @else
            <x-filament::empty-state :contained="false" :icon="\Filament\Support\Icons\Heroicon::OutlinedUserGroup" :heading="match (true) {
                    filled(trim($search)) => 'No one matches “'.trim($search).'”',
                    $withoutPayOnly => 'No one without pay',
                    default => 'No one to summarize',
                }"
                :description="match (true) {
                    filled(trim($search)) => 'Try part of the last name, or the plantilla item.',
                    $withoutPayOnly => 'No one went without pay in '.$monthName.'.',
                    filled($officeId) => 'This office has no active employees who earn leave credits.',
                    default => 'No active employee earns leave credits yet.',
                }" />
        @endif
    </x-filament::section>
</x-filament-panels::page>
