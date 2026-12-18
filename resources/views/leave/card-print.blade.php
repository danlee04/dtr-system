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
    <style>
        /* HRM-41 on Letter, landscape; the document box at the foot of every page. */
        @page {
            size: letter landscape;
            margin: 0.4in 0.4in 0.55in;

            @bottom-left {
                content: "Doc. Code: {{ $form['doc_code'] }}     Effectivity Date: {{ $form['effectivity'] }}     Revision No.: {{ $form['revision'] }}";
                font: 8pt Arial, sans-serif;
                white-space: pre;
            }

            @bottom-right {
                content: "Page No.: " counter(page);
                font: 8pt Arial, sans-serif;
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
            font-family: Arial, sans-serif;
            font-size: 8.5pt;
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
            width: 10.2in;
            margin: 0 auto 24px;
            padding: 0.3in;
            background: #fff;
            box-shadow: 0 1px 4px rgb(0 0 0 / 0.2);
        }

        .head {
            display: grid;
            grid-template-columns: 18mm 1fr 18mm;
            align-items: center;
            text-align: center;
        }

        .head img {
            width: 16mm;
            height: 16mm;
        }

        .head p {
            font-size: 9pt;
        }

        .head .agency {
            font-weight: 700;
        }

        h1 {
            margin-top: 3mm;
            font-size: 12pt;
            letter-spacing: 0.04em;
        }

        .draft {
            margin-left: 3mm;
            padding: 0 2mm;
            border: 1px solid #000;
            font-size: 9pt;
        }

        .fields {
            display: grid;
            grid-template-columns: 2fr 2fr 1fr;
            gap: 1.5mm 6mm;
            margin: 4mm 0 3mm;
        }

        .fields span {
            font-weight: 700;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 1mm 1.2mm;
            border: 1px solid #000;
            vertical-align: top;
        }

        th {
            font-size: 7.5pt;
            font-weight: 700;
            text-align: center;
            vertical-align: middle;
        }

        thead {
            display: table-header-group;
        }

        tr {
            break-inside: avoid;
        }

        .num {
            text-align: right;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }

        .bal {
            font-weight: 700;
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
        <span>Print on Letter, landscape.</span>
    </div>

    <main class="sheet">
        <header class="head">
            <img src="{{ asset('images/trc-caraga-logo.png') }}" alt="DTRC Caraga logo">
            <div>
                <p>Republic of the Philippines</p>
                <p>Department of Health</p>
                <p class="agency">Treatment and Rehabilitation Center-Caraga</p>
                <p>Brgy. Anomar, Surigao City</p>
                <h1>EMPLOYEE'S LEAVE CARD @if ($isDraft)<span class="draft">DRAFT</span>@endif</h1>
            </div>
            <span></span>
        </header>

        <div class="fields">
            <p><span>Name:</span> {{ $employee->full_name }}</p>
            <p><span>Office:</span> {{ $employee->office?->name }}</p>
            <p><span>Year:</span> {{ $year }}</p>
            <p><span>Position:</span> {{ $employee->position }}</p>
            <p><span>ETD:</span> {{ $employee->date_hired?->format('m/d/Y') }}</p>
            <p><span>Status:</span> {{ $employee->employment_status?->getLabel() }}</p>
        </div>

        <table>
            <thead>
                <tr>
                    <th rowspan="2" style="width: 8%">PERIOD</th>
                    <th rowspan="2" style="width: 18%">PARTICULARS</th>
                    <th colspan="4">VACATION LEAVE</th>
                    <th colspan="4">SICK LEAVE</th>
                    <th rowspan="2" style="width: 18%">REMARKS</th>
                </tr>
                <tr>
                    @foreach (['VL', 'SL'] as $code)
                        <th>EARNED</th>
                        <th>ABS UND. W/P</th>
                        <th>BALANCE</th>
                        <th>ABS UND. WOP</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse ($lines as $line)
                    <tr>
                        <td class="date">{{ $line->period->format('m/d/Y') }}</td>
                        <td>{{ $line->particulars }}</td>
                        <td class="num">{{ $figure($line->vlEarned) }}</td>
                        <td class="num">{{ $figure($line->vlWithPay) }}</td>
                        <td class="num bal">{{ $line->vlBalance }}</td>
                        <td class="num">{{ $figure($line->vlWithoutPay) }}</td>
                        <td class="num">{{ $figure($line->slEarned) }}</td>
                        <td class="num">{{ $figure($line->slWithPay) }}</td>
                        <td class="num bal">{{ $line->slBalance }}</td>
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
