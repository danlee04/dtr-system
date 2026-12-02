<x-filament-panels::page>
    <x-filament::section class="dtr-grid is-roster">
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
            </x-grid-filters>
        </div>

        @if ($days === [])
            <x-filament::empty-state
                :contained="false"
                :icon="\Filament\Support\Icons\Heroicon::OutlinedCalendar"
                heading="Choose a month"
                description="The roster covers one calendar month, a column for each day."
            />
        @else
            {{-- The codes to type: a card each, its hours under it a block a line; it folds away to give the grid room (HR, 2026-12-01). --}}
            <details class="dtr-roster-legend" open>
                <summary>
                    <x-filament::icon :icon="\Filament\Support\Icons\Heroicon::ChevronDown" class="dtr-roster-legend-chevron" />
                    Schedule codes <span class="dtr-grid-sub">{{ $schedules->count() + 2 }}</span>
                </summary>
            <ul class="dtr-roster-codes" aria-label="Schedule codes">
                @foreach ($schedules as $schedule)
                    <li class="dtr-roster-code">
                        <span class="dtr-roster-code-name">{{ $schedule->code }}</span>
                        <span class="dtr-roster-code-hours">
                            @foreach (explode(', ', $schedule->hours) as $block)
                                <span>{{ $block }}</span>
                            @endforeach
                            @if ($schedule->days_covered === 2)
                                <span>2 days</span>
                            @endif
                        </span>
                    </li>
                @endforeach
                <li class="dtr-roster-code is-off">
                    <span class="dtr-roster-code-name">OFF</span>
                    <span class="dtr-roster-code-hours"><span>Day off</span></span>
                </li>
                <li class="dtr-roster-code is-blank">
                    <span class="dtr-roster-code-name">Blank</span>
                    <span class="dtr-roster-code-hours"><span>Their fixed schedule</span></span>
                </li>
            </ul>
            </details>
        @endif

        @if ($days === [])
        @elseif ($employees->total() === 0)
            <x-filament::empty-state
                :contained="false"
                :icon="\Filament\Support\Icons\Heroicon::OutlinedUserGroup"
                :heading="filled(trim($search)) ? 'No one matches “'.trim($search).'”' : 'No one to roster'"
                :description="match (true) {
                    filled(trim($search)) => 'Try part of the last name, or the plantilla item.',
                    filled($officeId) => 'This office has no active employees.',
                    default => 'There are no active employees yet.',
                }"
            />
        @else

            <p class="dtr-grid-count"><strong>{{ $days[0]->format('F Y') }}</strong> · {{ $employees->total() }} {{ str('employee')->plural($employees->total()) }}</p>

            <div class="dtr-grid-wrap is-full">
                <table class="dtr-grid-table is-dense is-centered" data-dtr-two-day="{{ json_encode((object) $twoDayCodes) }}">
                    <thead>
                        <tr>
                            <th scope="col" class="dtr-grid-name">Employee</th>
                            @foreach ($days as $day)
                                <th scope="col" @class(['dtr-grid-weekend' => $day->isWeekend()])>
                                    {{ $day->format('j') }}
                                    <span class="dtr-grid-sub">{{ mb_substr($day->format('D'), 0, 2) }}</span>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($employees as $employee)
                            {{-- The code before each day, as typed: a two-day code locks the day after it, which then locks nothing. --}}
                            @php
                                $previous = $carriedIn[$employee->id] ?? '';
                            @endphp
                            <tr wire:key="roster-{{ $employee->id }}">
                                <th scope="row" class="dtr-grid-name">
                                    {{ $employee->full_name }}
                                    <span class="dtr-grid-sub">{{ $employee->office?->name ?? 'No office' }}</span>
                                </th>
                                @foreach ($days as $day)
                                    @php
                                        $cell = "cells.{$employee->id}.{$day->day}";
                                        $coveredBy = $twoDayCodes[$previous] ?? null;
                                        $typed = $cells[$employee->id][$day->day] ?? '';
                                        $previous = $coveredBy === null && is_scalar($typed) ? mb_strtoupper(trim((string) $typed)) : '';
                                    @endphp
                                    <td @class(['dtr-grid-weekend' => $day->isWeekend()])>
                                        <div @class(['fi-input-wrp', 'fi-invalid' => $errors->has($cell)])>
                                            <div class="fi-input-wrp-content-ctn">
                                                <input
                                                    wire:model="{{ $cell }}"
                                                    wire:dirty.class="dtr-grid-changed"
                                                    @class(['fi-input dtr-grid-input is-code', 'dtr-grid-changed' => isset($unsaved["{$employee->id}.{$day->day}"]), 'is-covered' => $coveredBy !== null])
                                                    autocomplete="off"
                                                    maxlength="10"
                                                    aria-label="{{ $employee->full_name }}, {{ $day->format('M j') }}{{ $coveredBy !== null ? ', part of the '.$coveredBy.' duty on '.$day->subDay()->format('M j') : '' }}"
                                                    data-dtr-roster-cell
                                                    data-dtr-label="{{ $employee->full_name }}, {{ $day->format('M j') }}"
                                                    data-dtr-date="{{ $day->format('M j') }}"
                                                    @if ($coveredBy !== null)
                                                        disabled
                                                        data-dtr-covered
                                                        placeholder="↳"
                                                        title="Part of the {{ $coveredBy }} duty on {{ $day->subDay()->format('M j') }}"
                                                    @endif
                                                />
                                            </div>
                                        </div>
                                    </td>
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
                <x-filament::button wire:click="save">Save roster</x-filament::button>
                {{-- Counted on the server too: a cell typed on another page is off the screen, where the browser no longer marks it. --}}
                @if ($unsaved !== [])
                    <x-filament::badge color="warning">{{ count($unsaved) }} unsaved {{ str('change')->plural(count($unsaved)) }}</x-filament::badge>
                @else
                    <x-filament::badge color="warning" wire:dirty>Unsaved changes</x-filament::badge>
                @endif
                <span class="dtr-grid-hint">A schedule code for each day for staff whose duty changes; a blank day follows their fixed schedule. Type a code from the list above, or OFF for a day off. A code marked 2 days takes the next day too, which is locked. Save keeps every page and office, not only the one on screen.</span>
            </div>

            {{--
                Locks the day after a two-day code the moment it is typed, and unlocks it when the code is
                erased, without waiting for the server, which draws the same lock on every render. A
                locked day is emptied, as Save would leave it blank anyway (HR, 2026-12-02), and gets
                back what it held if the code is erased again before a save, so a slip loses nothing.
            --}}
            <script>
                (() => {
                    if (window.dtrRosterLock) return;
                    window.dtrRosterLock = true;

                    const codeOf = (input) => input.value.trim().toUpperCase();

                    // Emptied while still enabled, so every browser passes the blank to wire:model.
                    const lock = (cell, reason) => {
                        if (cell.value !== '') {
                            cell.dataset.dtrWas = cell.value;
                            cell.value = '';
                            cell.dispatchEvent(new Event('input', { bubbles: true }));
                        }

                        cell.disabled = true;
                        cell.dataset.dtrCovered = '';
                        cell.classList.add('is-covered');
                        cell.placeholder = '↳';
                        cell.title = `Part of the ${reason}`;
                        cell.setAttribute('aria-label', `${cell.dataset.dtrLabel}, part of the ${reason}`);
                    };

                    const unlock = (cell) => {
                        cell.disabled = false;
                        delete cell.dataset.dtrCovered;
                        cell.classList.remove('is-covered');
                        cell.placeholder = '';
                        cell.removeAttribute('title');
                        cell.setAttribute('aria-label', cell.dataset.dtrLabel);

                        if ('dtrWas' in cell.dataset) {
                            cell.value = cell.dataset.dtrWas;
                            delete cell.dataset.dtrWas;
                            cell.dispatchEvent(new Event('input', { bubbles: true }));
                        }
                    };

                    document.addEventListener('input', (event) => {
                        const input = event.target.closest?.('[data-dtr-roster-cell]');
                        const table = input?.closest('[data-dtr-two-day]');
                        const next = input?.closest('td')?.nextElementSibling?.querySelector('[data-dtr-roster-cell]');

                        if (! table || ! next) return;

                        const twoDay = JSON.parse(table.dataset.dtrTwoDay);
                        const code = codeOf(input);

                        if (Object.hasOwn(twoDay, code)) {
                            lock(next, `${twoDay[code]} duty on ${input.dataset.dtrDate}`);
                        } else if (next.hasAttribute('data-dtr-covered')) {
                            unlock(next);
                        }
                    });
                })();
            </script>
        @endif
    </x-filament::section>
</x-filament-panels::page>
