{{--
    A grid page's search bar, at its left as on every table (HR, 2026-12-01); the page uses
    App\Filament\Pages\Concerns\SearchesEmployees. The office and month stay at the right.
--}}
<div class="dtr-grid-toolbar">
    <label class="dtr-grid-search">
        <span class="fi-sr-only">Search</span>
        <x-filament::input.wrapper :prefix-icon="\Filament\Support\Icons\Heroicon::MagnifyingGlass" inline-prefix>
            <x-filament::input type="search" wire:model.live.debounce.400ms="search" placeholder="Search" autocomplete="off" />
        </x-filament::input.wrapper>
    </label>
</div>
