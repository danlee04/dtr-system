<x-filament-panels::page>
    @if ($asOf === null)
        <p role="alert" class="dtr-grid-errors">
            Set LEAVE_START_DATE in .env to the 1st of the month the system takes over, then come back.
        </p>
    @endif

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
            </x-grid-filters>
        </div>

        @if ($employees->total() > 0)
            <p class="dtr-grid-count">
                {{ $employees->total() }} {{ str('employee')->plural($employees->total()) }} who earn leave credits · {{ $entered }} with balances typed in
            </p>

            <div class="dtr-grid-wrap is-full">
                <table class="dtr-grid-table">
                    <thead>
                        <tr class="dtr-grid-group">
                            <th scope="col" class="dtr-grid-name"></th>
                            <th scope="colgroup" colspan="{{ count($columns) - 1 }}">Balance</th>
                            <th scope="col" class="dtr-grid-divider">Taken this year</th>
                        </tr>
                        <tr>
                            <th scope="col" class="dtr-grid-name">Employee</th>
                            @foreach ($columns as $code => $heading)
                                <th scope="col" @class(['dtr-grid-divider' => $code === 'FL'])>
                                    {{-- The group heading already says "taken this year". --}}
                                    {{ $code === 'FL' ? 'VL & FL' : $heading }}
                                    @isset($limits[$code])
                                        <span class="dtr-grid-sub">max {{ $limits[$code] }}</span>
                                    @endisset
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($employees as $employee)
                            @php($isCarded = in_array($employee->id, $carded, true))
                            @php($isLocked = in_array($employee->id, $locked, true))
                            <tr wire:key="opening-{{ $employee->id }}">
                                <th scope="row" class="dtr-grid-name">
                                    {{ $employee->full_name }}
                                    <span class="dtr-grid-sub">{{ $employee->office?->name ?? 'No office' }}</span>
                                    @if ($isCarded)
                                        {{-- The posted leave card replaced this opening (HR, 2026-12-18). --}}
                                        <span class="dtr-grid-lock">
                                            <x-filament::icon :icon="\Filament\Support\Icons\Heroicon::LockClosed" :size="\Filament\Support\Enums\IconSize::Small" />
                                            On the leave card: change it there.
                                        </span>
                                    @elseif ($isLocked)
                                        {{-- Still typed in; Save asks, then posts the difference (HR, 2026-11-23). --}}
                                        <span class="dtr-grid-lock">
                                            <x-filament::icon :icon="\Filament\Support\Icons\Heroicon::LockClosed" :size="\Filament\Support\Enums\IconSize::Small" />
                                            In use: a change is saved as an adjustment dated today.
                                        </span>
                                    @endif
                                </th>
                                @foreach ($columns as $code => $heading)
                                    @php($cell = "rows.{$employee->id}.{$code}")
                                    {{-- Taken this year is no balance, so nothing can adjust it. --}}
                                    @if ($isCarded || ($isLocked && $code === 'FL'))
                                        <td @class(['dtr-grid-value', 'dtr-grid-divider' => $code === 'FL'])>{{ $rows[$employee->id][$code] ?? '' }}</td>
                                    @else
                                        <td @class(['dtr-grid-divider' => $code === 'FL'])>
                                            <div @class(['fi-input-wrp dtr-grid-cell-end', 'fi-invalid' => $errors->has($cell)])>
                                                <div class="fi-input-wrp-content-ctn">
                                                    <input
                                                        wire:model="{{ $cell }}"
                                                        wire:dirty.class="dtr-grid-changed"
                                                        @class(['fi-input dtr-grid-input', 'dtr-grid-changed' => isset($unsaved["{$employee->id}.{$code}"])])
                                                        inputmode="decimal"
                                                        autocomplete="off"
                                                        maxlength="7"
                                                        aria-label="{{ $employee->full_name }}, {{ $heading }}"
                                                    />
                                                </div>
                                            </div>
                                        </td>
                                    @endif
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <x-filament::pagination
                :paginator="$employees"
                :page-options="$pageSizes"
                current-page-option-property="perPage"
                class="dtr-grid-after"
            />

            <div class="dtr-grid-bar">
                {{ $this->saveAction }}
                {{-- Counted on the server too: a cell typed on another page is off the screen, where the browser no longer marks it. --}}
                @if ($unsaved !== [])
                    <x-filament::badge color="warning">{{ count($unsaved) }} unsaved {{ str('change')->plural(count($unsaved)) }}</x-filament::badge>
                @else
                    <x-filament::badge color="warning" wire:dirty>Unsaved changes</x-filament::badge>
                @endif
                <span class="dtr-grid-hint">
                    {{ $asOf !== null ? 'Balances as of '.$asOf->format('M j, Y').', copied' : 'Copied' }} once from HR's own records; the system posts every credit after that date. Days, up to three decimals; leave a cell blank for none. <strong>Taken this year</strong> is the VL and forced leave already used, for the forced-leave rule on Dec 31. Save keeps every page and office, not only the one on screen.
                </span>
            </div>
        @else
            <x-filament::empty-state
                :contained="false"
                :icon="\Filament\Support\Icons\Heroicon::OutlinedUserGroup"
                :heading="filled(trim($search)) ? 'No one matches “'.trim($search).'”' : 'No one to enter'"
                :description="match (true) {
                    filled(trim($search)) => 'Try part of the last name, or the plantilla item.',
                    filled($officeId) => 'This office has no active employees who earn leave credits.',
                    default => 'No active employee earns leave credits yet.',
                }"
            />
        @endif
    </x-filament::section>
</x-filament-panels::page>
