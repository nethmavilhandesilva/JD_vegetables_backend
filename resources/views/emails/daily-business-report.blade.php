@php
    // Email clients drop <style> rules, so every rule is inline and the layout is made of tables
    use Carbon\Carbon;
    $t = $r['totals']; $prev = $r['previous']; $avg = $r['average']; $m = $r['month'];
    $day = Carbon::parse($r['date']);
    $rs = fn ($v) => ($v < 0 ? '-' : '') . 'Rs. ' . number_format(abs($v));
    $n = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
    $short = fn ($v) => abs($v) >= 1000000 ? number_format($v / 1000000, 2) . 'M' : (abs($v) >= 1000 ? number_format($v / 1000) . 'K' : number_format($v));
    $plural = fn ($c, $w) => number_format($c) . ' ' . $w . ($c == 1 ? '' : 's');
    $change = fn ($now, $was) => $was > 0 ? ($now - $was) / $was * 100 : null;
    $ink = '#0F2B3A'; $muted = '#5B7483'; $line = '#DCE8EF'; $navy = '#0E4766'; $blue = '#0277A8'; $good = '#15803D'; $bad = '#B42318'; $warn = '#B45309';
    $font = "font-family:Inter,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
    $delta = function ($pct, $label) use ($good, $bad, $muted) {
        if ($pct === null) return '';
        $p = round(abs($pct));
        $c = $p == 0 ? $muted : ($pct > 0 ? $good : $bad);
        return "<span style=\"color:{$c};font-weight:700;\">" . ($p == 0 ? '= same' : ($pct > 0 ? '▲ ' : '▼ ') . $p . '%') . "</span> <span style=\"color:{$muted};\">{$label}</span>";
    };
    $tones = ['good' => [$good, '#ECF8F0', '✔'], 'bad' => [$bad, '#FDF0EE', '!'], 'warn' => [$warn, '#FFF6E5', '!'], 'info' => [$blue, '#EBF6FB', 'i']];
    $th = "padding:8px 6px;border-bottom:2px solid {$navy};font-size:11px;font-weight:700;color:{$muted};text-align:";
    $td = "padding:9px 6px;border-bottom:1px solid {$line};font-size:13px;color:{$ink};text-align:";
    $prevName = $prev ? (Carbon::parse($prev['date'])->diffInDays($day) == 1 ? 'vs the day before' : 'vs ' . Carbon::parse($prev['date'])->format('D j M')) : '';

    $headline = 'No sales were recorded for this day.';
    if ($t['records']) {
        $p = $avg ? $change($t['sales'], $avg['sales']) : ($prev ? $change($t['sales'], $prev['sales']) : null);
        $than = $avg ? 'your last ' . $avg['days'] . ' trading days' : 'the day before';
        $headline = $p === null ? 'Here is how the day went.'
            : (abs($p) < 3 ? "A normal day: sales were level with {$than}." : 'Sales were ' . round(abs($p)) . '% ' . ($p > 0 ? 'above ' : 'below ') . $than . '.');
    }
    $card = fn ($title, $sub = '') => '<tr><td style="padding:0 12px 14px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#FFFFFF;border-radius:14px;"><tr><td style="padding:18px 16px 16px;">'
        . "<div style=\"font-size:17px;font-weight:700;color:{$ink};\">" . e($title) . '</div>' . ($sub !== '' ? "<div style=\"font-size:13px;color:{$muted};padding-top:3px;line-height:1.45;\">" . e($sub) . '</div>' : '') . '<div style="height:12px;line-height:12px;font-size:0;">&nbsp;</div>';
    $end = '</td></tr></table></td></tr>';
    $more = fn ($count, $shown, $sheet) => $count > $shown ? "<div style=\"font-size:12px;color:{$muted};padding-top:10px;\">" . ($count - $shown) . ' more' . ($hasWorkbook ? " in the Excel file, sheet \"{$sheet}\"" : '') . '</div>' : '';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><title>Daily report</title>
</head>
<body style="margin:0;padding:0;background:#E6F0F5;{{ $font }}">
<div style="display:none;max-height:0;overflow:hidden;">{{ $headline }} Profit {{ $rs($t['profit']) }}. {{ $r['actions'] ? $plural(count($r['actions']), 'thing') . ' to act on.' : '' }}</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#E6F0F5;{{ $font }}"><tr><td align="center" style="padding:16px 0;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:640px;{{ $font }}">

{{-- Header: the day in one number --}}
<tr><td style="padding:0 12px 14px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="{{ $navy }}" style="background:{{ $navy }};border-radius:14px;"><tr><td style="padding:22px 20px;">
    <div style="font-size:15px;font-weight:700;color:#FFFFFF;">{{ config('reports.shop_name') }} <span style="font-weight:400;color:#B9D8E8;">{{ config('reports.shop_line') }}</span></div>
    <div style="font-size:13px;color:#B9D8E8;padding-top:2px;">{{ $day->format('l, j F Y') }}</div>
    <div style="font-size:13px;color:#B9D8E8;padding-top:20px;">Total sales</div>
    <div style="font-size:36px;line-height:1.15;font-weight:700;color:#FFFFFF;">{{ $rs($t['sales']) }}</div>
    <div style="font-size:15px;color:#FFFFFF;padding-top:8px;line-height:1.45;">{{ $headline }}</div>
</td></tr></table></td></tr>

{{-- Key numbers --}}
@php
    $tiles = [
        ['Profit', $rs($t['profit']), $prev ? $delta($change($t['profit'], $prev['profit']), $prevName) : '', number_format($t['margin'], 1) . '% of the goods sold'],
        ['Weight sold', number_format($t['weight']) . ' kg', $prev ? $delta($change($t['weight'], $prev['weight']), $prevName) : '', $plural($t['packs'], 'pack')],
        ['Bills', number_format($t['bills']), '', $plural($t['customers'], 'customer') . ', ' . $plural($t['suppliers'], 'supplier')],
        ['Average bill', $rs($t['bills'] ? $t['sales'] / $t['bills'] : 0), '', $t['sales'] > 0 ? round($t['credit'] / $t['sales'] * 100) . '% on credit, ' . round($t['cash'] / $t['sales'] * 100) . '% cash' : ''],
    ];
@endphp
<tr><td style="padding:0 6px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0">
@foreach (array_chunk($tiles, 2) as $pair)
<tr>@foreach ($pair as [$label, $value, $d, $sub])
<td width="50%" valign="top" style="padding:0 6px 12px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#FFFFFF;border-radius:14px;"><tr><td height="78" valign="top" style="padding:14px;height:78px;">
    <div style="font-size:13px;color:{{ $muted }};">{{ $label }}</div>
    <div style="font-size:21px;font-weight:700;color:{{ $ink }};padding:3px 0;">{{ $value }}</div>
    @if ($d)<div style="font-size:12px;">{!! $d !!}</div>@endif
    <div style="font-size:12px;color:{{ $muted }};padding-top:2px;">{{ $sub }}</div>
</td></tr></table></td>
@endforeach</tr>
@endforeach
</table></td></tr>

{{-- What to do --}}
@if ($r['actions'])
{!! $card('What to do next', 'Most urgent first.') !!}
@foreach ($r['actions'] as $i => [$tone, $title, $text])
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:8px;background:{{ $tones[$tone][1] }};border-radius:10px;"><tr>
    <td width="42" valign="top" style="padding:12px 0 12px 12px;"><div style="width:24px;height:24px;line-height:24px;border-radius:12px;background:{{ $tones[$tone][0] }};color:#FFFFFF;text-align:center;font-size:13px;font-weight:700;">{{ $i + 1 }}</div></td>
    <td style="padding:12px 12px 12px 4px;"><div style="font-size:14px;font-weight:700;color:{{ $ink }};">{{ $title }}</div><div style="font-size:13px;color:{{ $ink }};padding-top:2px;line-height:1.45;">{{ $text }}</div></td>
</tr></table>
@endforeach
{!! $end !!}
@endif

{{-- What happened --}}
@if ($r['insights'])
{!! $card('What the day tells you') !!}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0">
@foreach ($r['insights'] as [$tone, $title, $text])
<tr><td width="28" valign="top" style="padding:7px 0;"><div style="width:18px;height:18px;line-height:18px;border-radius:9px;background:{{ $tones[$tone][1] }};color:{{ $tones[$tone][0] }};text-align:center;font-size:11px;font-weight:700;">{{ $tones[$tone][2] }}</div></td>
<td style="padding:6px 0;font-size:13px;color:{{ $ink }};line-height:1.45;"><b style="font-size:14px;">{{ $title }}</b><br>{{ $text }}</td></tr>
@endforeach
</table>
{!! $end !!}
@endif

{{-- Sales trend --}}
@if (count($r['trend']) >= 3)
@php $max = max(1, max(array_column($r['trend'], 'sales'))); $lastKey = array_key_last($r['trend']); $topKey = array_search($max, array_column($r['trend'], 'sales')); @endphp
{!! $card('Sales, last ' . count($r['trend']) . ' trading days', $avg ? 'Average of the ' . $avg['days'] . ' days before: ' . $rs($avg['sales']) . ' sales, ' . $rs($avg['profit']) . ' profit a day.' : '') !!}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="table-layout:fixed;"><tr>
@foreach ($r['trend'] as $i => $d)
<td valign="bottom" align="center" height="136" style="height:136px;padding:0 1px;border-bottom:1px solid #B8CDD8;">
    @if ($i === $lastKey || $i === $topKey)<div style="font-size:11px;font-weight:700;color:{{ $ink }};padding-bottom:3px;white-space:nowrap;">{{ $short($d['sales']) }}</div>@endif
    <div title="{{ $d['date'] }}: {{ $rs($d['sales']) }}" style="width:70%;max-width:24px;margin:0 auto;height:{{ max(2, (int) round($d['sales'] / $max * 112)) }}px;background:{{ $i === $lastKey ? $blue : '#A9CFE0' }};border-radius:4px 4px 0 0;font-size:0;line-height:0;">&nbsp;</div>
</td>
@endforeach
</tr><tr>
@foreach ($r['trend'] as $i => $d)
<td align="center" style="font-size:10px;line-height:1.3;padding-top:5px;color:{{ $i === $lastKey ? $ink : $muted }};{{ $i === $lastKey ? 'font-weight:700;' : '' }}">{{ Carbon::parse($d['date'])->format('D') }}<br>{{ Carbon::parse($d['date'])->format('j') }}</td>
@endforeach
</tr></table>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:16px;background:#F3F8FB;border-radius:10px;"><tr><td style="padding:12px;font-size:13px;color:{{ $ink }};line-height:1.55;">
    <b>{{ $m['name'] }} so far:</b> {{ $rs($m['sales']) }} sales, {{ $rs($m['profit']) }} profit in {{ $plural($m['days'], 'trading day') }}.
    @if ($m['last'])<br>{!! $delta($change($m['sales'], $m['last']['sales']), '') !!} sales and {!! $delta($change($m['profit'], $m['last']['profit']), '') !!} profit against the same part of {{ $m['last_name'] }} ({{ $plural($m['last']['days'], 'day') }}).@endif
</td></tr></table>
{!! $end !!}
@endif

{{-- Items --}}
@if ($r['items'])
{!! $card('Best selling items', $prev ? 'Price is the average per kg. The small figure is the change since the last trading day.' : 'Price is the average per kg.') !!}
<table width="100%" cellpadding="0" cellspacing="0">
<tr><th style="{{ $th }}left;">Item</th><th style="{{ $th }}right;">Kg</th><th style="{{ $th }}right;">Price</th><th style="{{ $th }}right;">Sales</th><th style="{{ $th }}right;">Profit</th></tr>
@foreach (array_slice($r['items'], 0, 10) as $i)
<tr><td style="{{ $td }}left;"><b>{{ $i['item'] }}</b></td><td style="{{ $td }}right;">{{ $n($i['weight']) }}</td>
<td style="{{ $td }}right;white-space:nowrap;">{{ number_format($i['price']) }}@if ($i['price_change'] !== null && abs($i['price_change']) >= 1)<br><span style="font-size:11px;color:{{ $muted }};">{{ $i['price_change'] > 0 ? '▲' : '▼' }} {{ round(abs($i['price_change'])) }}%</span>@endif</td>
<td style="{{ $td }}right;">{{ number_format($i['sales']) }}</td><td style="{{ $td }}right;font-weight:700;color:{{ $i['profit'] < 0 ? $bad : $ink }};">{{ number_format($i['profit']) }}<br><span style="font-size:11px;font-weight:400;color:{{ $muted }};">{{ number_format($i['margin'], 1) }}%</span></td></tr>
@endforeach
</table>{!! $more(count($r['items']), 10, 'Items') !!}
{!! $end !!}
@endif

{{-- Customers --}}
@if ($r['customers'])
@php $top = max(1, $r['customers'][0]['sales']); @endphp
{!! $card('Biggest customers') !!}
<table width="100%" cellpadding="0" cellspacing="0">
@foreach (array_slice($r['customers'], 0, 8) as $c)
<tr><td width="26%" style="padding:6px 8px 6px 0;font-size:13px;font-weight:700;color:{{ $ink }};">{{ $c['customer'] }}</td>
<td style="padding:6px 0;"><div style="width:{{ max(1, round($c['sales'] / $top * 100)) }}%;height:14px;background:{{ $blue }};border-radius:0 4px 4px 0;font-size:0;line-height:0;">&nbsp;</div></td>
<td width="30%" align="right" style="padding:6px 0 6px 8px;font-size:13px;color:{{ $ink }};white-space:nowrap;">{{ $rs($c['sales']) }}<br><span style="font-size:11px;color:{{ $muted }};">{{ $t['sales'] > 0 ? round($c['sales'] / $t['sales'] * 100) : 0 }}% of the day{{ $c['cash'] >= $c['sales'] - 0.01 ? ', cash' : '' }}</span></td></tr>
@endforeach
</table>{!! $more(count($r['customers']), 8, 'Customers') !!}
{!! $end !!}
@endif

{{-- Money --}}
@php
    $money = [['Cash sales', $t['cash'], 'in'], ['New credit given to customers', $t['credit'], '']];
    if ($r['received']) $money[] = ['Payments received from customers', $r['received']['total'], 'in'];
    if ($r['loans']) { $money[] = ['Loans paid back and other income', $r['loans']['in'], 'in']; $money[] = ['Loans given', $r['loans']['out'] - $r['loans']['expenses'], 'out']; $money[] = ['Expenses', $r['loans']['expenses'], 'out']; }
    if ($r['workers'] && $r['workers']['total'] > 0) $money[] = ['Bag cost workers (' . count($r['workers']['rows']) . ')', $r['workers']['total'], 'out'];
    $in = array_sum(array_map(fn ($x) => $x[2] === 'in' ? $x[1] : 0, $money)); $out = array_sum(array_map(fn ($x) => $x[2] === 'out' ? $x[1] : 0, $money));
@endphp
{!! $card('Money in and out', 'What was entered in the system for the day. Payments to suppliers are in the next table.') !!}
<table width="100%" cellpadding="0" cellspacing="0">
@foreach ($money as [$label, $amount, $way])
<tr><td style="{{ $td }}left;">{{ $label }}</td><td style="{{ $td }}right;white-space:nowrap;color:{{ $way === '' ? $muted : $ink }};">{{ $way === 'in' && $amount > 0 ? '+ ' : ($way === 'out' && $amount > 0 ? '− ' : '') }}{{ $rs($amount) }}</td></tr>
@endforeach
<tr><td style="padding:11px 6px 0;font-size:14px;font-weight:700;color:{{ $ink }};">In less out</td><td style="padding:11px 6px 0;font-size:14px;font-weight:700;text-align:right;white-space:nowrap;color:{{ $in - $out < 0 ? $bad : $good }};">{{ $rs($in - $out) }}</td></tr>
</table>
{!! $end !!}

{{-- Suppliers --}}
@if ($r['suppliers'])
@php $s = collect($r['suppliers']); @endphp
{!! $card('To pay suppliers: ' . $rs($s->sum('net')), 'Goods and bag cost, less advance (' . $rs($s->sum('advance')) . ') and hire (' . $rs($s->sum('hire')) . '). ' . ($s->sum('unprinted') ? $plural($s->where('unprinted', '>', 0)->count(), 'supplier') . ' still without a printed bill.' : 'All supplier bills are printed.')) !!}
<table width="100%" cellpadding="0" cellspacing="0">
<tr><th style="{{ $th }}left;">Supplier</th><th style="{{ $th }}right;">Kg</th><th style="{{ $th }}right;">To pay</th><th style="{{ $th }}right;">Our profit</th></tr>
@foreach (array_slice($r['suppliers'], 0, 8) as $x)
<tr><td style="{{ $td }}left;"><b>{{ $x['supplier'] }}</b></td><td style="{{ $td }}right;">{{ $n($x['weight']) }}</td><td style="{{ $td }}right;">{{ number_format($x['net']) }}</td><td style="{{ $td }}right;font-weight:700;color:{{ $x['profit'] < 0 ? $bad : $ink }};">{{ number_format($x['profit']) }}</td></tr>
@endforeach
</table>{!! $more(count($r['suppliers']), 8, 'Suppliers') !!}
{!! $end !!}
@endif

{{-- Money owed --}}
@if ($r['debt'] && $r['debt']['total'] > 0)
@php
    $ages = [['This month', $r['debt']['age']['this'], '#8CC3DB'], ['Last month', $r['debt']['age']['last'], '#2E8DB5'], ['Older', $r['debt']['age']['older'], '#0E4766']];
    $ageSum = max(1, array_sum(array_column($ages, 1)));
@endphp
{!! $card('Customers owe you ' . $rs($r['debt']['total']), 'From ' . $plural(count($r['debt']['rows']), 'customer') . ', by how old the bills are.') !!}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="table-layout:fixed;"><tr>
@foreach ($ages as [$label, $amount, $color])@if ($amount / $ageSum >= 0.005)<td width="{{ round($amount / $ageSum * 100) }}%" style="border-right:2px solid #FFFFFF;"><div style="height:18px;background:{{ $color }};border-radius:3px;font-size:0;line-height:0;">&nbsp;</div></td>@endif @endforeach
</tr></table>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:8px 0 12px;"><tr>
@foreach ($ages as [$label, $amount, $color])<td width="33%" valign="top" style="font-size:12px;color:{{ $muted }};"><span style="display:inline-block;width:9px;height:9px;border-radius:2px;background:{{ $color }};"></span> {{ $label }}<br><b style="color:{{ $ink }};font-size:13px;">{{ $rs($amount) }}</b></td>@endforeach
</tr></table>
<table width="100%" cellpadding="0" cellspacing="0">
<tr><th style="{{ $th }}left;">Customer</th><th style="{{ $th }}right;">Bills</th><th style="{{ $th }}right;">Oldest</th><th style="{{ $th }}right;">Balance</th></tr>
@foreach (array_slice($r['debt']['rows'], 0, 10) as $x)
<tr><td style="{{ $td }}left;"><b>{{ $x['customer'] }}</b></td><td style="{{ $td }}right;">{{ $x['bills'] }}</td><td style="{{ $td }}right;">{{ $x['since'] ? Carbon::parse($x['since'] . '-01')->format('M Y') : '-' }}</td><td style="{{ $td }}right;font-weight:700;">{{ number_format($x['balance']) }}</td></tr>
@endforeach
</table>{!! $more(count($r['debt']['rows']), 10, 'Money owed to us') !!}
{!! $end !!}
@endif

{{-- Cheques --}}
@if ($r['cheques'])
@php
    $open = collect($r['cheques']['rows'])->filter(fn ($c) => $c['group'] !== 'done')->sortBy(fn ($c) => ($c['group'] === 'returned' ? '0' : '1') . $c['date'])->values();
    $tag = ['returned' => ['Returned', $bad], 'due' => ['Bank now', $bad], 'soon' => ['This week', $warn], 'later' => ['Later', $muted]];
@endphp
@if ($open->isNotEmpty())
{!! $card('Cheques to follow: ' . $rs($open->sum('amount'))) !!}
<table width="100%" cellpadding="0" cellspacing="0">
<tr><th style="{{ $th }}left;">Customer</th><th style="{{ $th }}left;">Cheque date</th><th style="{{ $th }}left;">Status</th><th style="{{ $th }}right;">Amount</th></tr>
@foreach ($open->take(10) as $c)
<tr><td style="{{ $td }}left;"><b>{{ $c['customer'] }}</b></td><td style="{{ $td }}left;white-space:nowrap;">{{ Carbon::parse($c['date'])->format('D j M') }}</td><td style="{{ $td }}left;color:{{ $tag[$c['group']][1] }};font-weight:700;">{{ $tag[$c['group']][0] }}</td><td style="{{ $td }}right;font-weight:700;">{{ number_format($c['amount']) }}</td></tr>
@endforeach
</table>{!! $more($open->count(), 10, 'Cheques') !!}
{!! $end !!}
@endif
@endif

{{-- Stock --}}
@if ($r['stock'] && $r['stock']['entered'])
{!! $card('Stock balance', 'Bought less sold packs, from Stock Management. ' . ($r['stock']['entered'] < $r['stock']['sold_lines'] ? 'Bought packs were typed for ' . $r['stock']['entered'] . ' items only; ' . $r['stock']['sold_lines'] . ' were sold.' : '')) !!}
<table width="100%" cellpadding="0" cellspacing="0">
<tr><th style="{{ $th }}left;">Item</th><th style="{{ $th }}right;">Bought</th><th style="{{ $th }}right;">Sold</th><th style="{{ $th }}right;">Balance</th></tr>
@foreach (collect($r['stock']['rows'])->filter(fn ($x) => $x['left'] != 0)->sortByDesc(fn ($x) => abs($x['left']))->take(10) as $x)
<tr><td style="{{ $td }}left;"><b>{{ $x['item'] }}</b> <span style="color:{{ $muted }};">{{ $x['supplier'] }}</span>@if ($x['note'])<br><span style="font-size:12px;color:{{ $muted }};">{{ \Illuminate\Support\Str::limit($x['note'], 80) }}</span>@endif</td><td style="{{ $td }}right;">{{ $n($x['bought']) }}</td><td style="{{ $td }}right;">{{ $n($x['sold']) }}</td><td style="{{ $td }}right;font-weight:700;color:{{ $x['left'] < 0 ? $bad : $warn }};">{{ $x['left'] > 0 ? '+' : '' }}{{ $n($x['left']) }}</td></tr>
@endforeach
</table>
@if ($r['stock']['over'] > 0)<div style="font-size:12px;color:{{ $muted }};padding-top:10px;">A minus balance means more packs were sold than typed as bought: check the count.</div>@endif
{!! $end !!}
@endif

{{-- Everything else worth a line --}}
@php
    $also = [];
    if ($r['corrections'] && ($r['corrections']['edited'] || $r['corrections']['deleted'])) $also[] = ['Bills changed after entry', $r['corrections']['edited'] . ' edited, ' . $r['corrections']['deleted'] . ' deleted' . ($r['corrections']['deleted'] ? ' (' . $rs($r['corrections']['deleted_amount']) . ')' : '')];
    if ($r['new_bills'] && $r['new_bills']['rows']) $also[] = ['New Bills page (not in the sales above)', $plural(count($r['new_bills']['rows']), 'bill') . ': customers ' . $rs($r['new_bills']['customer']) . ', suppliers ' . $rs($r['new_bills']['supplier'])];
    if ($r['supplier_loans'] && $r['supplier_loans']['total'] > 0) $also[] = ['Suppliers owe you (Supplier Loans)', $rs($r['supplier_loans']['total']) . ' from ' . $plural(collect($r['supplier_loans']['rows'])->unique('supplier')->count(), 'supplier')];
    if ($t['kuliya'] > 0) $also[] = ['Bag cost (kuliya) on customer bills', $rs($t['kuliya'])];
@endphp
@if ($also)
{!! $card('Also today') !!}
<table width="100%" cellpadding="0" cellspacing="0">
@foreach ($also as [$label, $text])
<tr><td style="{{ $td }}left;color:{{ $muted }};">{{ $label }}</td><td style="{{ $td }}right;font-weight:700;">{{ $text }}</td></tr>
@endforeach
</table>
{!! $end !!}
@endif

<tr><td style="padding:4px 24px 20px;font-size:12px;line-height:1.6;color:{{ $muted }};text-align:center;">
    @if ($hasWorkbook)The attached Excel file has every report in full: each bill, item, customer, supplier, cheque and balance.<br>@else The Excel file could not be made this time.<br>@endif
    @if ($r['skipped'])Not included because it could not be read: {{ implode(', ', $r['skipped']) }}.<br>@endif
    Sent by the day end process on {{ now(config('reports.timezone'))->format('j M Y, g:i A') }}.
</td></tr>
</table></td></tr></table>
</body></html>
