{{--
    A grid page's filters behind one button, as a table's filter dropdown (HR, 2026-12-01): a
    funnel with the number of filters on, then "Filters" with Reset, the fields with their labels
    on top, and Apply filters. The fields are bound with plain wire:model, so nothing changes until
    Apply; the page has applyFilters() and resetFilters().
--}}
@props(['count' => 0])

<x-filament::dropdown placement="bottom-end" shift :flip="false" :width="\Filament\Support\Enums\Width::ExtraSmall" teleport class="dtr-filters-dropdown">
    <x-slot name="trigger">
        <x-filament::icon-button
            :icon="\Filament\Support\Icons\Heroicon::Funnel"
            color="gray"
            label="Filter"
            :badge="$count"
            badge-color="primary"
        />
    </x-slot>

    <div class="dtr-filters">
        <div class="dtr-filters-header">
            <h3 class="dtr-filters-heading">Filters</h3>
            <x-filament::link tag="button" color="danger" wire:click="resetFilters" x-on:click="close()">Reset</x-filament::link>
        </div>

        {{ $slot }}

        <div>
            <x-filament::button wire:click="applyFilters" x-on:click="close()">Apply filters</x-filament::button>
        </div>
    </div>
</x-filament::dropdown>
