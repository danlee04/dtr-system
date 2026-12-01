{{-- The DBM's salary schedule of a year: SG 1 to 33 down, steps 1 to 8 across (App\Filament\Pages\SalarySchedules). --}}
<x-filament-panels::page>
    <x-filament::section
        class="dtr-grid is-salary"
        :heading="'Salary schedule for '.$loadedYear"
        description="Monthly salary in pesos for each salary grade and step, from the DBM's schedule for the year. Employees' salaries are read from it by their grade and step."
    >
        <x-slot name="afterHeader">
            <label class="dtr-grid-picker">
                Year
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="year">
                        @foreach ($years as $option)
                            <option value="{{ $option }}">{{ $option }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
        </x-slot>

        @if ($errors->any())
            <ul role="alert" class="dtr-grid-errors">
                @foreach ($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        @endif

        <div class="dtr-grid-wrap is-full">
            <table class="dtr-grid-table">
                <thead>
                    <tr>
                        <th scope="col" class="dtr-grid-name">Salary grade</th>
                        @foreach (range(1, \App\Models\SalarySchedule::STEPS) as $step)
                            <th scope="col">Step {{ $step }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($cells as $grade => $steps)
                        <tr wire:key="sg-{{ $loadedYear }}-{{ $grade }}">
                            <th scope="row" class="dtr-grid-name">SG {{ $grade }}</th>
                            @foreach ($steps as $step => $value)
                                @php($cell = "cells.{$grade}.{$step}")
                                <td>
                                    <div @class(['fi-input-wrp dtr-grid-cell-end', 'fi-invalid' => $errors->has($cell)])>
                                        <div class="fi-input-wrp-content-ctn">
                                            <input
                                                wire:model="{{ $cell }}"
                                                wire:dirty.class="dtr-grid-changed"
                                                class="fi-input dtr-grid-input"
                                                inputmode="decimal"
                                                autocomplete="off"
                                                maxlength="13"
                                                aria-label="SG {{ $grade }}, Step {{ $step }}"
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

        <div class="dtr-grid-bar">
            {{ $this->saveAction }}
            @if ($unsaved > 0)
                <x-filament::badge color="warning">{{ $unsaved }} unsaved {{ str('change')->plural($unsaved) }}</x-filament::badge>
            @else
                <x-filament::badge color="warning" wire:dirty>Unsaved changes</x-filament::badge>
            @endif
            <span class="dtr-grid-hint">
                Pesos a month, with or without commas. Leave a step blank where the grade has none (SG 33 has two). A new year starts from the latest; type the DBM's new values over it.
            </span>
        </div>
    </x-filament::section>
</x-filament-panels::page>
