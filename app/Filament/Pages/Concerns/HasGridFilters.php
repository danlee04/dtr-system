<?php

namespace App\Filament\Pages\Concerns;

use Illuminate\Support\Str;

/**
 * A grid page's Filters dropdown (the grid-filters component, HR 2026-12-01):
 * its fields wait for Apply, Reset puts each back, and the button shows how
 * many are on. Reset goes through each property's updated hook, so a page
 * that guards a change (the roster with unsaved codes) still guards it.
 */
trait HasGridFilters
{
    /** @return array<string, mixed> each filter's property and its value when the filter is off */
    abstract protected function filterDefaults(): array;

    /** The fields arrive with this call; a new filter starts again on the first page. */
    public function applyFilters(): void
    {
        if (method_exists($this, 'resetPage')) {
            $this->resetPage();
        }
    }

    public function resetFilters(): void
    {
        foreach ($this->filterDefaults() as $property => $default) {
            if ($this->{$property} == $default) {
                continue;
            }

            $this->{$property} = $default;

            foreach (['updated'.Str::studly($property), 'updated'] as $hook) {
                if (method_exists($this, $hook)) {
                    $hook === 'updated' ? $this->updated($property) : $this->{$hook}();
                }
            }
        }

        $this->applyFilters();
    }

    /** How many filters are on, for the badge on the button; "" and null alike are off. */
    protected function filterCount(): int
    {
        return count(array_filter(
            $this->filterDefaults(),
            fn (mixed $default, string $property): bool => $this->{$property} != $default,
            ARRAY_FILTER_USE_BOTH,
        ));
    }
}
