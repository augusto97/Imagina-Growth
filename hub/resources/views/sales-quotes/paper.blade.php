{{-- Una cotización en papel (0.92.0, `QuotePaper`): el PDF y, con `screen`, la vista previa del equipo. Las tablas y los tamaños en px son para dompdf. --}}
<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $number }}{{ $title ? ' · '.$title : '' }}</title>
<style>
    @page { margin: 48px 52px 66px; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: 'DejaVu Sans', sans-serif; font-size: 12.5px; line-height: 1.4; color: #111827; background: #ffffff; }
    table { width: 100%; border-collapse: collapse; }
    td, th { padding: 0; vertical-align: top; text-align: left; }
    .muted { color: #4b5563; }
    .num { text-align: right; white-space: nowrap; }
    .head { border-bottom: 3px solid {{ $color }}; }
    .head td { padding-bottom: 14px; }
    .logo { height: 50px; width: auto; margin-bottom: 4px; }
    .business { font-size: 19px; font-weight: bold; line-height: 1.25; }
    .doc { font-size: 17px; font-weight: bold; }
    .tag { display: inline-block; margin-top: 4px; padding: 1px 8px; border: 1px solid #111827; font-size: 11.5px; font-weight: bold; }
    h1 { margin: 20px 0 2px; font-size: 20px; line-height: 1.3; }
    h2 { margin: 22px 0 6px; font-size: 14px; page-break-after: avoid; }
    .for { margin: 0; }
    .lines { margin-top: 16px; }
    .lines th { padding: 6px 0; border-bottom: 1px solid #111827; font-size: 11px; font-weight: bold; color: #374151; }
    .lines td { padding: 8px 0; border-bottom: 1px solid #d1d5db; }
    .lines tr { page-break-inside: avoid; }
    .lines .what { width: 50%; padding-right: 14px; word-wrap: break-word; }
    .lines .qty { width: 17%; padding-right: 10px; }
    .lines .num { width: 16%; }
    .lines .num + .num { width: 17%; padding-left: 10px; }
    .name { font-weight: bold; }
    .detail, .extra { margin-top: 2px; font-size: 11.5px; color: #374151; }
    .box { display: inline-block; width: 10px; height: 10px; margin-right: 7px; border: 1px solid #111827; text-align: center; font-size: 10px; line-height: 10px; }
    .sum { page-break-inside: avoid; margin-top: 14px; }
    .sum td { padding: 3px 0; }
    .sum .pad { width: 48%; }
    .sum .total td { padding: 8px 0 4px; border-top: 2px solid #111827; font-size: 18px; font-weight: bold; }
    .sum .notes { padding-bottom: 6px; font-size: 11.5px; color: #374151; text-align: right; }
    .sum .plan td { padding: 5px 0; border-top: 1px solid #d1d5db; font-weight: bold; }
    .terms { margin: 0; }
    .stamp { page-break-inside: avoid; margin-top: 22px; padding: 12px 14px; border: 1px solid #111827; }
    .stamp h2 { margin: 0 0 6px; }
    .stamp td { padding: 2px 0; }
    .stamp td:first-child { width: 190px; color: #374151; }
    .stamp img { height: 60px; width: auto; }
    .mark { font-family: 'DejaVu Sans Mono', monospace; }
    .open { page-break-inside: avoid; margin-top: 22px; }
    .open td { vertical-align: middle; }
    .open img { width: 84px; height: 84px; }
    .legal { margin: 18px 0 0; font-size: 11px; color: #374151; }
    .foot { position: fixed; left: 0; right: 0; bottom: -42px; height: 22px; border-top: 1px solid #d1d5db; font-size: 10px; color: #4b5563; }
    .foot td { padding-top: 6px; }
    .foot .page:after { content: counter(page); }
@if ($screen)
    body { padding: 20px 18px 28px; font-family: Inter, Arial, sans-serif; font-size: 15px; }
    .business { font-size: 19px; } .doc { font-size: 17px; } h1 { font-size: 22px; } h2 { font-size: 16px; }
    .tag { font-size: 13px; } .detail, .extra, .sum .notes, .legal { font-size: 14px; }
    .head tr, .head td { display: block; } .head td { padding-bottom: 12px; text-align: left; white-space: normal; }
    .lines thead { display: none; } .lines tr { display: flex; flex-wrap: wrap; gap: 2px 12px; border-bottom: 1px solid #d1d5db; padding: 12px 0; } .lines td { border: 0; padding: 0; }
    .lines .what { width: 100%; padding: 0; } .lines .num + .num { margin-left: auto; font-weight: bold; }
    .sum .pad { display: none; } .sum .total td { font-size: 20px; } .stamp td:first-child { width: 40%; } .box { width: 14px; height: 14px; line-height: 14px; font-size: 12px; }
@endif
</style>
</head>
<body>
@unless ($screen)
    <div class="foot"><table><tr><td>{{ $business }}@if ($reach !== []) · {{ implode(' · ', $reach) }}@endif</td><td class="num">{{ $number }} · {{ __('Página') }} <span class="page"></span></td></tr></table></div>
@endunless

<table class="head">
    <tr>
        <td>
            @if ($logo)<img class="logo" src="{{ $logo }}" alt="{{ $business }}">@else<div class="business">{{ $business }}</div>@endif
            @foreach ($reach as $line)<div class="muted">{{ $line }}</div>@endforeach
        </td>
        <td class="num">
            <div class="doc">{{ $number }}</div>
            @if ($sentOn)<div class="muted">{{ $sentOn }}</div>@endif
            @if ($until)<div>{{ $expired ? __('Valía hasta el :day', ['day' => $until]) : __('Vale hasta el :day', ['day' => $until]) }}</div>@endif
            @if ($accepted)<div class="tag">{{ __('Aceptada') }}</div>@elseif ($expired)<div class="tag">{{ __('Vencida') }}</div>@elseif ($draft)<div class="tag">{{ __('Borrador') }}</div>@endif
        </td>
    </tr>
</table>

<h1>{{ $title ?? ($person ? __('Cotización para :name', ['name' => $person]) : __('Cotización')) }}</h1>
@if ($person && $title)<p class="for muted">{{ __('Para :name', ['name' => $person]) }}</p>@endif

@if ($lines !== [])
    <table class="lines">
        <thead><tr><th class="what">{{ __('Qué incluye') }}</th><th class="qty">{{ __('Cantidad') }}</th><th class="num">{{ __('Precio') }}</th><th class="num">{{ __('Total') }}</th></tr></thead>
        <tbody>
            @foreach ($lines as $l)
                <tr>
                    <td class="what">
                        <div class="name">{{ $l['name'] }}</div>
                        @if ($l['detail'])<div class="detail">{!! nl2br(e($l['detail'])) !!}</div>@endif
                        @if ($l['saved'])<div class="extra">{{ $l['saved'] }}</div>@endif
                        @if ($l['tax'])<div class="extra">{{ $l['tax'] }}</div>@endif
                    </td>
                    <td class="qty">{{ $l['quantity'] }}</td>
                    <td class="num">{{ $l['price'] }}</td>
                    <td class="num">{{ $l['amount'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

@if ($options !== [])
    <h2>{{ $lines === [] ? __('Elige lo que quieras') : __('Puedes agregar') }}</h2>
    <table class="lines" style="margin-top: 0">
        <tbody>
            @foreach ($options as $l)
                <tr>
                    <td class="what">
                        <div class="name"><span class="box">{{ $l['chosen'] ? '✓' : '' }}</span>{{ $l['name'] }}</div>
                        @if ($l['detail'])<div class="detail">{!! nl2br(e($l['detail'])) !!}</div>@endif
                        @if ($l['saved'])<div class="extra">{{ $l['saved'] }}</div>@endif
                        @if ($l['tax'])<div class="extra">{{ $l['tax'] }}</div>@endif
                    </td>
                    <td class="qty">{{ $l['quantity'] }}</td>
                    <td class="num">{{ $l['price'] }}</td>
                    <td class="num">{{ $l['amount'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if (array_filter(array_column($options, 'chosen')) !== [])<p class="extra">{{ __('Lo que tiene ✓ ya está sumado en el total.') }}</p>@endif
@endif

<table class="sum">
    @foreach ($account['rows'] as [$label, $value])<tr><td class="pad"></td><td>{{ $label }}</td><td class="num">{{ $value }}</td></tr>@endforeach
    <tr class="total"><td class="pad" style="border: 0"></td><td>{{ __('Total') }}</td><td class="num">{{ $account['total'] }}</td></tr>
    @if ($account['note'])<tr><td class="pad"></td><td class="notes" colspan="2">{{ $account['note'] }}</td></tr>@endif
    @foreach ($account['plan'] as [$label, $value])<tr class="plan"><td class="pad" style="border: 0"></td><td>{{ $label }}</td><td class="num">{{ $value }}</td></tr>@endforeach
</table>

@if ($terms)
    <h2>{{ __('Condiciones') }}</h2>
    <p class="terms">{!! nl2br(e($terms)) !!}</p>
@endif

@if ($accepted)
    <div class="stamp">
        <h2>{{ __('Cómo quedó aceptada') }}</h2>
        <table>
            @if ($accepted['name'])<tr><td>{{ __('Quién') }}</td><td>{{ $accepted['name'] }}</td></tr>@endif
            @if ($accepted['at'])<tr><td>{{ __('Cuándo') }}</td><td>{{ $accepted['at'] }}</td></tr>@endif
            @if ($accepted['drawn'])<tr><td>{{ __('Firma') }}</td><td><img src="{{ $accepted['drawn'] }}" alt="{{ __('Firma') }}"></td></tr>@elseif ($accepted['typed'])<tr><td>{{ __('Firma') }}</td><td>{{ __('Firmó escribiendo su nombre') }}</td></tr>@endif
            @if ($accepted['by'] === 'payment')<tr><td>{{ __('Cómo') }}</td><td>{{ __('La aceptó al pagar') }}</td></tr>@elseif ($accepted['by'] === 'staff')<tr><td>{{ __('Cómo') }}</td><td>{{ __('La anotó el negocio') }}</td></tr>@endif
            @if ($accepted['mark'])<tr><td>{{ __('Código de lo que se aceptó') }}</td><td class="mark">{{ $accepted['mark'] }}</td></tr>@endif
        </table>
    </div>
@endif

@if ($qr && ! $screen)
    <table class="open"><tr><td style="width: 98px"><img src="{{ $qr }}" alt=""></td><td><strong>{{ __('Ábrela en tu celular') }}</strong><br>{{ __('Ahí la aceptas, eliges lo que quieras agregar o haces una pregunta.') }}</td></tr></table>
@endif

<p class="legal">{{ __('Es una cotización, no una factura.') }}</p>
</body>
</html>
