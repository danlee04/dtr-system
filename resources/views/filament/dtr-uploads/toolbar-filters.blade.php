@php
    use App\Filament\Resources\DtrUploads\Tables\DtrUploadsTable;
    use App\Services\MonthOptions;
@endphp
{{--
    The DTR list's filters in its toolbar, at the right of the search, with no dropdown
    to open: each applies as it changes (HR, 2026-11-18). They drive the table's own
    filters, so the query, the default month and the bell's link work as before.
--}}
<div class="dtr-toolbar-filters">
    <label class="dtr-toolbar-filter">
        Month
        <x-filament::input.wrapper>
            <x-filament::input.select wire:model.live="tableFilters.month.value">
                <option value="">All months</option>
                {{-- Every month of the year, and any earlier month with a DTR (HR, 2026-12-01). --}}
                @foreach (MonthOptions::options(array_keys(DtrUploadsTable::months())) as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
    </label>

    <label class="dtr-toolbar-filter">
        <x-filament::input.checkbox wire:model.live="tableFilters.needs_employee.isActive" />
        Needs an employee
    </label>

    <label class="dtr-toolbar-filter">
        <x-filament::input.checkbox wire:model.live="tableFilters.not_final.isActive" />
        Not final yet
    </label>
</div>
