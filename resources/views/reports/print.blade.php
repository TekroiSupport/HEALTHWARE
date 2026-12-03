@php
    /** @var \App\Reports\Report $report */
    $fmt = new \NumberFormatter('en_IN', \NumberFormatter::DECIMAL);
    $fmt->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 2);
    $show = function ($v, $type) use ($fmt) {
        if ($v === null || $v === '') return '—';
        return match ($type) {
            'money' => is_numeric($v) ? '₹'.$fmt->format((float) $v) : $v,
            'number' => is_numeric($v) ? $fmt->format((float) $v) : $v,
            'percent' => is_numeric($v) ? $fmt->format((float) $v).'%' : $v,
            'date' => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? date('d M Y', strtotime($v)) : $v,
            default => $v,
        };
    };
    $numeric = fn ($type) => in_array($type, ['money', 'number', 'percent'], true);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $report->code() }} {{ $report->title() }} · {{ $periodLabel }}</title>
<style>
    @page { size: A4 landscape; margin: 12mm; }
    * { box-sizing: border-box; }
    body { margin: 0; font: 11px/1.4 -apple-system, "Segoe UI", Roboto, Arial, sans-serif; color: #16211e; background: #fff; }
    .page { padding: 16px; }
    header { border-bottom: 2px solid #127a6a; padding-bottom: 8px; margin-bottom: 12px; }
    h1 { margin: 0; font-size: 18px; }
    .muted { color: #5d6b67; }
    table { width: 100%; border-collapse: collapse; }
    th, td { padding: 4px 6px; border-bottom: 1px solid #d5ddda; text-align: left; vertical-align: top; }
    th { font-size: 10px; text-transform: uppercase; letter-spacing: .04em; color: #5d6b67; }
    .r { text-align: right; white-space: nowrap; }
    tfoot td { font-weight: 600; border-top: 2px solid #16211e; border-bottom: 0; }
    .noprint { margin-bottom: 12px; }
    @media print { .noprint { display: none; } }
</style>
</head>
<body>
<div class="page">
    <p class="noprint"><button onclick="window.print()">Print or save as PDF</button></p>
    <header>
        <h1>{{ $report->code() }} · {{ $report->title() }}</h1>
        <p class="muted">Healthware CRM · {{ $periodLabel }}@if ($filters) · {{ $filters }}@endif · for {{ $user->name }} · printed {{ now()->format('d M Y, H:i') }}</p>
    </header>
    <table>
        <thead><tr>@foreach ($columns as $c)<th class="{{ $numeric($c['type'] ?? 'text') ? 'r' : '' }}">{{ $c['label'] }}</th>@endforeach</tr></thead>
        <tbody>
        @forelse ($result['rows'] as $row)
            <tr>@foreach ($columns as $c)<td class="{{ $numeric($c['type'] ?? 'text') ? 'r' : '' }}">{{ $show($row[$c['key']] ?? null, $c['type'] ?? 'text') }}</td>@endforeach</tr>
        @empty
            <tr><td colspan="{{ count($columns) }}" class="muted">Nothing for this period.</td></tr>
        @endforelse
        </tbody>
        @isset($result['totals'])
            <tfoot><tr>@foreach ($columns as $c)<td class="{{ $numeric($c['type'] ?? 'text') ? 'r' : '' }}">{{ array_key_exists($c['key'], $result['totals']) ? $show($result['totals'][$c['key']], $c['type'] ?? 'text') : '' }}</td>@endforeach</tr></tfoot>
        @endisset
    </table>
    @foreach ($result['notes'] ?? [] as $note)<p class="muted">{{ $note }}</p>@endforeach
</div>
</body>
</html>
