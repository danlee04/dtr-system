@php
    // Blank where a figure is zero, as HR's card leaves it; the balance always shows.
    $figure = fn (string $days): string => bccomp($days, '0', 3) === 0 ? '' : $days;
    $isDraft = $card?->isDraft() ?? false;
@endphp
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Leave card — {{ $employee->full_name }} — {{ $year }}</title>
    {{-- HR's HRM-41 as its Excel template lays it out (HR, 2026-12-18): A4 portrait, the
         sizes of the sheet printed at its 74%, the document box and ISO mark at each page's foot. --}}
    <style>
        @page {
            size: A4 portrait;
            margin: 0.45in 0.45in 1.15in;

            @bottom-left {
                content: "Doc. Code:  {{ $form['doc_code'] }}\A Effectivity Date: {{ $form['effectivity'] }}\A Revision No.: {{ $form['revision'] }}\A Page No.: " counter(page, decimal-leading-zero);
                vertical-align: top;
                padding-top: 0.15in;
                font: 6.5pt/1.35 Calibri, Carlito, Arial, sans-serif;
                white-space: pre;
            }

            @bottom-center {
                content: "";
                width: 28mm;
                height: 0.95in;
                background: url("{{ asset('images/iso-9001-2015.png') }}") no-repeat left 0.1in / 28mm auto;
            }
        }

        * {
            box-sizing: border-box;
        }

        html {
            background: #e5e7eb;
        }

        body {
            margin: 0;
            color: #000;
            font-family: Calibri, Carlito, Arial, sans-serif;
            font-size: 8pt;
            line-height: 1.25;
        }

        p,
        h1 {
            margin: 0;
        }

        .toolbar {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            justify-content: center;
            align-items: center;
            padding: 12px 16px;
            font: 14px/1.4 Arial, sans-serif;
        }

        .toolbar button {
            padding: 8px 18px;
            font-size: 14px;
            cursor: pointer;
        }

        .sheet {
            width: 8.27in;
            margin: 0 auto 24px;
            padding: 0.45in;
            background: #fff;
            box-shadow: 0 1px 4px rgb(0 0 0 / 0.2);
        }

        /* The DOH seal at the left, DTRC Caraga's at the right, the heading between them. */
        .head {
            display: grid;
            grid-template-columns: 24mm 1fr 24mm;
            align-items: start;
            text-align: center;
        }

        .head .doh {
            width: 19mm;
            justify-self: center;
        }

        .head .trc {
            width: 23mm;
            justify-self: center;
        }

        .republic,
        .address {
            font-size: 6.5pt;
        }

        .department {
            font-size: 7.5pt;
        }

        .agency {
            font-size: 8.5pt;
            font-weight: 700;
        }

        h1 {
            margin-top: 3.5mm;
            font-size: 9pt;
        }

        .draft {
            margin-left: 2mm;
            padding: 0 1.5mm;
            border: 1px solid #000;
            font-size: 8pt;
        }

        /* Name and Office, then Position, ETD and Status, each value underlined as on the sheet. */
        .fields {
            display: grid;
            grid-template-columns: auto 2.2fr auto 1fr auto 1fr;
            gap: 2mm 2mm;
            align-items: end;
            margin: 4mm 0 3mm;
        }

        .fields .value {
            min-height: 1.3em;
            border-bottom: 1px solid #000;
            font-weight: 700;
        }

        .fields .wide {
            grid-column: span 3;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }

        th,
        td {
            padding: 0.6mm 1mm;
            border: 1px solid #000;
        }

        th {
            font-size: 7.5pt;
            font-weight: 700;
            text-align: center;
            vertical-align: middle;
        }

        thead tr:first-child th {
            height: 7mm;
        }

        thead tr:last-child th,
        thead th[rowspan] {
            border-bottom-width: 2px;
        }

        thead tr:last-child th {
            height: 11mm;
        }

        thead {
            display: table-header-group;
        }

        tr {
            break-inside: avoid;
        }

        .particulars {
            text-align: center;
        }

        .num {
            text-align: right;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }

        .date {
            white-space: nowrap;
        }

        .empty {
            padding: 6mm;
            text-align: center;
        }


        @media print {
            html {
                background: none;
            }

            .toolbar {
                display: none;
            }

            .sheet {
                width: auto;
                margin: 0;
                padding: 0;
                box-shadow: none;
            }
        }
    </style>
</head>

<body>
    <div class="toolbar">
        <button type="button" onclick="window.print()">Print</button>
        <span>Print on A4, portrait.</span>
    </div>

    <main class="sheet">
        <header class="head">
            <img class="doh" src="{{ asset('images/doh-seal.jpg') }}" alt="Department of Health seal">
            <div>
                <p class="republic">Republic of the Philippines</p>
                <p class="department">Department of Health</p>
                <p class="agency">TREATMENT AND REHABILITATION CENTER-CARAGA</p>
                <p class="address">Brgy. Anomar, Surigao City</p>
                <h1>EMPLOYEE'S LEAVE CARD @if ($isDraft)<span class="draft">DRAFT</span>@endif</h1>
            </div>
            <img class="trc" src="{{ asset('images/trc-caraga-logo.png') }}" alt="DTRC Caraga logo">
        </header>

        <div class="fields">
            <span>Name:</span>
            <span class="value">{{ $employee->full_name }}</span>
            <span>Office:</span>
            <span class="value wide">{{ $employee->office?->name }}</span>
            <span>Position:</span>
            <span class="value">{{ $employee->position }}</span>
            <span>ETD:</span>
            <span class="value">{{ $employee->date_hired?->format('m/d/Y') }}</span>
            <span>Status:</span>
            <span class="value">{{ $employee->employment_status?->getLabel() }}</span>
        </div>

        <table>
            <colgroup>
                <col style="width: 9%">
                <col style="width: 17%">
                @for ($i = 0; $i < 8; $i++)
                    <col style="width: 7.5%">
                @endfor
                <col style="width: 14%">
            </colgroup>
            <thead>
                <tr>
                    <th rowspan="2">PERIOD</th>
                    <th rowspan="2">PARTICULARS</th>
                    <th colspan="4">VACATION LEAVE</th>
                    <th colspan="4">SICK LEAVE</th>
                    <th rowspan="2">REMARKS</th>
                </tr>
                <tr>
                    @foreach (['VL', 'SL'] as $code)
                        <th>EARNED</th>
                        <th>ABS UND. W/P</th>
                        <th>BALANCE</th>
                        <th>ABS UNP. WOP</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse ($lines as $line)
                    <tr>
                        <td class="date">{{ $line->period->format('m/d/Y') }}</td>
                        <td class="particulars">{{ $line->particulars }}</td>
                        <td class="num">{{ $figure($line->vlEarned) }}</td>
                        <td class="num">{{ $figure($line->vlWithPay) }}</td>
                        <td class="num">{{ $line->vlBalance }}</td>
                        <td class="num">{{ $figure($line->vlWithoutPay) }}</td>
                        <td class="num">{{ $figure($line->slEarned) }}</td>
                        <td class="num">{{ $figure($line->slWithPay) }}</td>
                        <td class="num">{{ $line->slBalance }}</td>
                        <td class="num">{{ $figure($line->slWithoutPay) }}</td>
                        <td>{{ $line->remarks }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="11" class="empty">Nothing on the {{ $year }} card.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </main>

</body>

</html>
