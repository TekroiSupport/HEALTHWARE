@php
    /** @var \App\Models\QuoteVersion $v */
    // Indian digit grouping: ₹1,97,200.00
    $fmt = new \NumberFormatter('en_IN', \NumberFormatter::DECIMAL);
    $fmt->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, 2);
    $fmt->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 2);
    $inr = fn ($n) => '₹'.$fmt->format((float) $n);
    $account = $v->opportunity->account;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $v->quote_no }} v{{ $v->version }} · {{ $account->name }}</title>
<style>
    @page { size: A4; margin: 16mm; }
    * { box-sizing: border-box; }
    body { margin: 0; font: 13px/1.45 -apple-system, "Segoe UI", Roboto, Arial, sans-serif; color: #16211e; background: #fff; }
    .page { max-width: 190mm; margin: 0 auto; padding: 16px; position: relative; }
    .watermark { position: fixed; top: 40%; left: 0; right: 0; text-align: center; font-size: 96px; font-weight: 700; color: rgba(180, 35, 24, .12); transform: rotate(-24deg); pointer-events: none; }
    header { display: flex; justify-content: space-between; gap: 24px; border-bottom: 2px solid #127a6a; padding-bottom: 12px; }
    h1 { margin: 0; font-size: 20px; }
    .muted { color: #5d6b67; }
    .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin: 16px 0; }
    table { width: 100%; border-collapse: collapse; margin-top: 8px; }
    th, td { padding: 6px 8px; border-bottom: 1px solid #d5ddda; text-align: left; vertical-align: top; }
    th { font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: #5d6b67; }
    .r { text-align: right; white-space: nowrap; }
    tfoot td { font-weight: 600; border-bottom: 0; }
    .terms { margin-top: 20px; white-space: pre-line; font-size: 12px; }
    .noprint { margin: 16px 0; }
    @media print { .noprint { display: none; } .page { padding: 0; } }
</style>
</head>
<body>
@unless ($valid)
    <div class="watermark" aria-hidden="true">NOT VALID</div>
@endunless
<div class="page">
    <p class="noprint"><button type="button" onclick="window.print()">Print or save as PDF</button>
        @unless ($valid) <strong style="color:#b42318">Not valid: this version has not been issued.</strong> @endunless</p>

    <header>
        <div>
            <h1>Healthware Pvt Ltd</h1>
            <div class="muted">{{ $v->opportunity->principal->name }} · authorised distributor</div>
        </div>
        <div style="text-align:right">
            <div style="font-size:16px;font-weight:600">{{ $v->categoryLabel() }}</div>
            <div>{{ $v->quote_no }} · version {{ $v->version }}</div>
            <div class="muted">Date {{ ($v->issued_at ?? now())->format('d M Y') }}@if ($v->valid_until) · valid until {{ $v->valid_until->format('d M Y') }}@endif</div>
        </div>
    </header>

    <div class="grid">
        <div>
            <div class="muted">To</div>
            <strong>{{ $account->name }}</strong><br>
            {{ $account->address }}@if ($account->area), {{ $account->area }}@endif<br>
            {{ $account->city }}@if ($account->state), {{ $account->state }}@endif {{ $account->pin }}
            @if ($account->gstin)<br>GSTIN {{ $account->gstin }}@endif
            @if ($v->opportunity->contact())<br>Kind attention: {{ $v->opportunity->contact() }}@endif
        </div>
        <div>
            <div class="muted">For</div>
            {{ $v->opportunity->title }}
            @if ($v->creator)
                <div class="muted" style="margin-top:8px">Contact</div>
                {{ $v->creator->name }}@if ($v->creator->email) · {{ $v->creator->email }}@endif
            @endif
        </div>
    </div>

    {{-- MRP, discount and net only. MSP and cost are never printed (docs/SPEC.md section 9.5). --}}
    <table>
        <thead>
            <tr><th>#</th><th>Item</th><th>Part no.</th><th class="r">Qty</th><th class="r">MRP</th><th class="r">Discount</th><th class="r">Net / unit</th><th class="r">Amount</th></tr>
        </thead>
        <tbody>
            @foreach ($v->lines as $i => $l)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $l->name }}</td>
                    <td>{{ $l->part_number }}</td>
                    <td class="r">{{ rtrim(rtrim(number_format((float) $l->quantity, 2), '0'), '.') }}</td>
                    <td class="r">{{ $inr($l->mrp) }}</td>
                    <td class="r">{{ (float) $l->discount_percent > 0 ? rtrim(rtrim(number_format((float) $l->discount_percent, 2), '0'), '.').'%' : '—' }}</td>
                    <td class="r">{{ $inr($l->net_unit) }}</td>
                    <td class="r">{{ $inr($l->net_total) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr><td colspan="7" class="r">Total (taxes extra as applicable)</td><td class="r">{{ $inr($v->total_net) }}</td></tr>
        </tfoot>
    </table>

    @if ($v->remarks)
        <p><strong>Remarks:</strong> {{ $v->remarks }}</p>
    @endif

    <div class="terms"><strong>Terms and conditions</strong>
{{ $v->opportunity->principal->terms ?: 'Prices are valid until the date above. Delivery, installation, warranty and payment terms as per the order.' }}</div>
</div>
</body>
</html>
