@use('App\Filament\Resources\DtrUploads\DtrUploadResource')
@use('App\Filament\Resources\LeaveApplications\LeaveApplicationResource')
@use('Filament\Support\Icons\Heroicon')
@php
    // Blank where a figure is zero, as HR's card leaves it.
    $figure = fn (string $days): string => bccomp($days, '0', 3) === 0 ? '' : $days;
    $edit = $this->editLineAction;
    $delete = $this->deleteLineAction;
@endphp
<x-filament-panels::page>
    <div class="dtr-card">
        <div class="dtr-card-toolbar">
            <div class="dtr-grid-pickers">
                <label class="dtr-grid-picker">
                    <span>Year</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="year">
                            @foreach ($years as $option)
                                <option value="{{ $option }}">{{ $option }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>

                <x-filament::button tag="a" :href="route('leave-cards.print', [$this->employeeId, $this->cardYear()])" target="_blank"
                    :icon="Heroicon::OutlinedPrinter">
                    Print
                </x-filament::button>
            </div>

            <dl class="dtr-card-balances" aria-label="Balances today">
                @foreach (['VL', 'SL', 'SPL', 'WL'] as $code)
                    <div>
                        <dt>{{ $code }}</dt>
                        <dd @class(['is-negative' => bccomp($balances[$code], '0', 3) < 0])>{{ $balances[$code] }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>

        @if ($card?->isDraft())
            <x-filament::callout color="warning" :icon="Heroicon::OutlinedPencilSquare"
                heading="Draft: these lines do not count yet. Post the card when it matches the Excel card." />
        @endif

        @if ($old && ($old['dtrs']->isNotEmpty() || $old['applications']->isNotEmpty()))
            <x-filament::callout color="danger" :icon="Heroicon::OutlinedExclamationTriangle"
                heading="Below zero: these were charged against the old balance"
                description="Reopen each DTR and mark it final again, and cancel each application and file it again, so they are charged against the card's balance.">
                <x-slot name="footer">
                    <ul class="dtr-card-sources">
                        @foreach ($old['dtrs'] as $dtr)
                            <li><a href="{{ DtrUploadResource::getUrl('index', ['tableAction' => 'view', 'tableActionRecord' => $dtr->id]) }}">DTR {{ $dtr->period() }}</a></li>
                        @endforeach
                        @foreach ($old['applications'] as $application)
                            <li><a href="{{ LeaveApplicationResource::getUrl('index', ['tableAction' => 'view', 'tableActionRecord' => $application->id]) }}">{{ $application->leave_type->value }} {{ $application->dates() }}</a></li>
                        @endforeach
                    </ul>
                </x-slot>
            </x-filament::callout>
        @endif

        @if ($lines === [])
            <x-filament::empty-state :icon="Heroicon::OutlinedRectangleStack"
                heading="Nothing on the {{ $this->cardYear() }} card yet"
                description="{{ $card === null ? 'Start with Add line: the opening balance first, as on the Excel card.' : 'Add the lines of the Excel card.' }}" />
        @else
            {{-- 1280px and wider: HRM-41's columns. --}}
            <div class="dtr-grid dtr-card-table">
                <div class="dtr-grid-wrap is-full">
                    <table class="dtr-grid-table is-dense">
                        <thead>
                            <tr class="dtr-grid-group">
                                <th scope="col" rowspan="2" class="dtr-grid-start">Period</th>
                                <th scope="col" rowspan="2" class="dtr-grid-start">Particulars</th>
                                <th scope="colgroup" colspan="4">Vacation Leave</th>
                                <th scope="colgroup" colspan="4">Sick Leave</th>
                                <th scope="col" rowspan="2" class="dtr-grid-start">Remarks</th>
                                <th scope="col" rowspan="2"><span class="fi-sr-only">Actions</span></th>
                            </tr>
                            <tr>
                                @foreach (['VL', 'SL'] as $code)
                                    <th scope="col">Earned</th>
                                    <th scope="col">W/P</th>
                                    <th scope="col">Balance</th>
                                    <th scope="col">W/O P</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($lines as $index => $line)
                                <tr wire:key="card-line-{{ $line->line?->id ?? 'system-'.$index }}" @class(['is-system' => $line->line === null])>
                                    <td class="dtr-card-date">{{ $line->period->format('m/d/Y') }}</td>
                                    <td class="dtr-card-text">{{ $line->particulars }}</td>
                                    <td class="dtr-grid-value">{{ $figure($line->vlEarned) }}</td>
                                    <td class="dtr-grid-value">{{ $figure($line->vlWithPay) }}</td>
                                    <td class="dtr-grid-value dtr-card-balance">{{ $line->vlBalance }}</td>
                                    <td class="dtr-grid-value">{{ $figure($line->vlWithoutPay) }}</td>
                                    <td class="dtr-grid-value dtr-grid-divider">{{ $figure($line->slEarned) }}</td>
                                    <td class="dtr-grid-value">{{ $figure($line->slWithPay) }}</td>
                                    <td class="dtr-grid-value dtr-card-balance">{{ $line->slBalance }}</td>
                                    <td class="dtr-grid-value">{{ $figure($line->slWithoutPay) }}</td>
                                    <td class="dtr-card-text">{{ $line->remarks }}</td>
                                    <td class="dtr-card-actions">
                                        @if ($line->line)
                                            {{ $edit(['line' => $line->line->id]) }}
                                            @unless ($line->isOpening && ! $card?->isDraft())
                                                {{ $delete(['line' => $line->line->id]) }}
                                            @endunless
                                        @else
                                            <span class="dtr-card-system">System</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- Under 1280px: one block a line, VL and SL each a row of four. --}}
            <ol class="dtr-card-blocks">
                @foreach ($lines as $index => $line)
                    <li wire:key="card-block-{{ $line->line?->id ?? 'system-'.$index }}" @class(['dtr-card-block', 'is-system' => $line->line === null])>
                        <p class="dtr-card-block-head">
                            <span class="dtr-card-date">{{ $line->period->format('m/d/Y') }}</span>
                            <strong>{{ $line->particulars }}</strong>
                            @if (filled($line->remarks))
                                <span class="dtr-card-block-remarks">{{ $line->remarks }}</span>
                            @endif
                        </p>
                        <dl class="dtr-card-block-figures">
                            @foreach (['VL' => [$line->vlEarned, $line->vlWithPay, $line->vlBalance, $line->vlWithoutPay], 'SL' => [$line->slEarned, $line->slWithPay, $line->slBalance, $line->slWithoutPay]] as $code => $values)
                                <dt>{{ $code }}</dt>
                                @foreach (['Earned', 'W/P', 'Balance', 'W/O P'] as $i => $label)
                                    <dd><span>{{ $label }}</span> {{ $label === 'Balance' ? $values[$i] : ($figure($values[$i]) ?: '—') }}</dd>
                                @endforeach
                            @endforeach
                        </dl>
                        @if ($line->line)
                            <div class="dtr-card-actions">
                                {{ $edit(['line' => $line->line->id]) }}
                                @unless ($line->isOpening && ! $card?->isDraft())
                                    {{ $delete(['line' => $line->line->id]) }}
                                @endunless
                            </div>
                        @endif
                    </li>
                @endforeach
            </ol>

            <p class="dtr-grid-hint dtr-grid-after">
                Lines marked System are the system's own: monthly credits, leave applications, DTR deductions and the yearly grants. They change on their own pages, not here.
            </p>
        @endif
    </div>

</x-filament-panels::page>
