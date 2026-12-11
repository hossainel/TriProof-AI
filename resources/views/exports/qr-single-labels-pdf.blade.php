@php
    $merkleSnippet = strlen($merkle) > 16 ? substr($merkle, 0, 8) . '…' . substr($merkle, -8) : $merkle;
    $batchLabels = collect($serials)->pluck('batch_id')->filter()->unique()->values()->implode(', ');
    $outerMode = $mode === 'separate_outer';
@endphp
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <title>TriProof {{ $outerMode ? 'outer' : 'inner' }} sticker sheet — {{ $order->po_number }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 8mm;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            color: #0f172a;
            font-family: "DejaVu Sans", sans-serif;
            font-size: 8pt;
            line-height: 1.3;
        }

        .sheet-header {
            width: 100%;
            border-collapse: collapse;
            padding-bottom: 3mm;
            border-bottom: 1px solid #cbd5e1;
        }

        .sheet-header td {
            vertical-align: middle;
        }

        .brand {
            color: {{ $outerMode ? '#065f46' : '#b91c1c' }};
            font-size: 12pt;
            font-weight: bold;
        }

        .title {
            font-size: 10pt;
            font-weight: bold;
        }

        .meta {
            color: #475569;
            font-size: 7pt;
        }

        .mono {
            font-family: "DejaVu Sans Mono", monospace;
        }

        .pill {
            display: inline-block;
            padding: 1mm 2mm;
            border-radius: 2mm;
            background: {{ $outerMode ? '#ecfdf5' : '#fef2f2' }};
            color: {{ $outerMode ? '#065f46' : '#b91c1c' }};
            font-size: 6.5pt;
            font-weight: bold;
        }

        .note {
            margin: 2mm 0 3mm;
            padding: 1.5mm 2mm;
            background: #f8fafc;
            color: #334155;
            font-size: 6.5pt;
        }

        .grid {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }

        .cell {
            width: 50%;
            vertical-align: top;
            padding: 0 1.5mm 4mm;
        }

        .cell.left {
            padding-left: 0;
        }

        .cell.right {
            padding-right: 0;
        }

        .sticker {
            border: 1.2px dashed {{ $outerMode ? '#334155' : '#dc2626' }};
            border-radius: 3mm;
            padding: 5mm;
            text-align: center;
            height: 60mm;
        }

        .sticker-head {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 2mm;
        }

        .sticker-title {
            color: {{ $outerMode ? '#1e293b' : '#b91c1c' }};
            font-size: 7pt;
            font-weight: bold;
            text-align: left;
        }

        .badge {
            display: inline-block;
            min-width: 8mm;
            padding: 1mm 1.5mm;
            border-radius: 1.5mm;
            background: {{ $outerMode ? '#1e293b' : '#b91c1c' }};
            color: #fff;
            font-family: "DejaVu Sans Mono", monospace;
            font-size: 8pt;
            font-weight: bold;
        }

        .qr {
            display: block;
            margin: 0 auto;
            image-rendering: pixelated;
            width: 34mm;
            height: 34mm;
        }

        .human {
            margin-top: 2mm;
            font-family: "DejaVu Sans Mono", monospace;
            font-size: 8pt;
            font-weight: bold;
            line-height: 1.2;
            word-break: break-all;
        }

        .footer-note {
            margin-top: 2mm;
            color: #475569;
            font-size: 6.5pt;
            line-height: 1.35;
        }

        .placement {
            margin-top: 1.5mm;
            color: #b91c1c;
            font-size: 7pt;
            font-weight: bold;
        }

        .page-footer {
            margin-top: 3mm;
            padding-top: 1.5mm;
            border-top: 1px solid #e2e8f0;
            color: #64748b;
            font-size: 6pt;
            text-align: center;
        }
    </style>
</head>

<body>
    <table class="sheet-header">
        <tr>
            <td>
                <div class="brand">TriProof AI · {{ $outerMode ? 'Outer Serial' : 'Inner Seal' }} Sticker Sheet</div>
                <div class="title">PO {{ $order->po_number }} · Factory {{ $order->factory_id }}</div>
                <div class="meta">
                    Batch: {{ $batchLabels !== '' ? $batchLabels : '—' }}
                    · Labels: {{ $printedPairs }}{{ $truncated ? ' of ' . $totalPairs : '' }}
                    · Merkle: <span class="mono">{{ $merkleSnippet }}</span>
                </div>
            </td>
            <td style="text-align: right;">
                <span class="pill">{{ $outerMode ? 'OUTER QR ONLY' : 'INNER QR ONLY' }}</span>
                <div class="meta">Printed {{ $printedAt->format('d M Y, H:i') }}</div>
            </td>
        </tr>
    </table>

    <div class="note">
        <strong>{{ $modeLabel }}.</strong>
        @if ($outerMode)
            Apply each outer label to the exterior carton. Pair codes are intentionally omitted from this sheet.
        @else
            Apply each inner seal inside the package before closing. Match the unit and batch reference during sealing.
        @endif
        Print at 100% actual size; never "Fit to page".
    </div>

    <table class="grid">
        @foreach ($serials as $serial)
            @if ($loop->odd)
                <tr>
            @endif
            <td class="cell {{ $loop->odd ? 'left' : 'right' }}">
                <div class="sticker">
                    <table class="sticker-head">
                        <tr>
                            <td class="sticker-title">{{ $outerMode ? 'OUTER SERIAL' : 'INNER SEAL SIGNATURE' }} ·
                                {{ $serial['unit_number'] ?? '' }}</td>
                            <td style="text-align: right;"><span
                                    class="badge">{{ $outerMode ? 'O' : 'I' }}{{ $loop->iteration }}</span></td>
                        </tr>
                    </table>
                    <img class="qr" src="{{ $outerMode ? $serial['outer_qr'] : $serial['inner_qr'] }}"
                        alt="{{ $outerMode ? 'Outer public serial QR' : 'Inner private signature QR' }}">
                    @if ($outerMode)
                        <div class="human">{{ $serial['outer_serial'] }}</div>
                        <div class="footer-note">
                            {{ $serial['factory_id'] }} · {{ $serial['machine_id'] }} · {{ $serial['batch_id'] }} ·
                            Exp {{ $serial['exp_date'] }}
                        </div>
                    @else
                        <div class="footer-note">
                            Unit {{ $serial['unit_number'] ?? '—' }} · Batch {{ $serial['batch_id'] }} · Hash
                            {{ substr($serial['unit_hash'], 0, 12) }}...
                        </div>
                        <div class="placement">Apply inside sealed package</div>
                    @endif
                </div>
            </td>
            @if ($loop->even || $loop->last)
                </tr>
            @endif
        @endforeach
    </table>

    <div class="page-footer">
        TriProof AI · {{ $modeLabel }} · {{ $order->po_number }} · Keep inner signatures out of public photos
    </div>
</body>

</html>
