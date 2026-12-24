@php
    use App\Domain\Intelligence\Insights\Money;
    $currency = (string) ($facts['moneda'] ?? 'COP');
    $money = (array) ($facts['dinero_generado'] ?? []);
    $modules = (array) ($money['por_modulo'] ?? []);
    $max = max(1, ...array_map(fn ($m) => (float) $m['ventas'], $modules ?: [['ventas' => 1]]));
    $fmt = fn ($k) => match ($k['unidad']) {
        'money' => Money::format($k['valor'], $currency),
        default => Money::number($k['valor']),
    };
    $fmtPrev = fn ($k) => match ($k['unidad']) {
        'money' => Money::format($k['anterior'], $currency),
        default => Money::number($k['anterior']),
    };
    $change = fn ($v) => $v === null ? '—' : (($v >= 0 ? '▲ ' : '▼ ').Money::percent(abs((float) $v) / 100));
    // Sitio corporativo (sin WooCommerce): las ventas son los leads ganados.
    $services = ($facts['modo'] ?? 'tienda') === 'servicios';
    $sales = fn (int $n) => $services
        ? ($n === 1 ? __('1 negocio cerrado') : __(':count negocios cerrados', ['count' => Money::number($n)]))
        : ($n === 1 ? __('1 pedido') : __(':count pedidos', ['count' => Money::number($n)]));
    // Borrador (0.76.0): el mes no había terminado al armarlo; se compara con los mismos días del mes anterior.
    $draftUntil = is_string($facts['periodo']['datos_hasta'] ?? null) ? $facts['periodo']['datos_hasta'] : null;
    $versus = $draftUntil ? __('Frente a los mismos días del mes anterior') : __('Frente al mes anterior');
    $severity = ['critical' => __('Urgente'), 'warning' => __('Atención'), 'opportunity' => __('Oportunidad'), 'info' => __('Informativo')];
@endphp
<!DOCTYPE html>
<html lang="{{ $lang ?? 'es' }}">
<head>
<meta charset="utf-8">
<title>{{ __('Reporte mensual de :business · :month', ['business' => $facts['negocio'] ?? '', 'month' => $facts['mes'] ?? '']) }}</title>
<style>
    @page { margin: 34px 40px 48px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 10.5px; color: #1f2937; line-height: 1.45; }
    h2 { font-size: 12px; text-transform: uppercase; letter-spacing: 0.4px; color: #6b7280; margin: 22px 0 8px; font-weight: bold; }
    .muted { color: #6b7280; }
    .head { width: 100%; border-bottom: 2px solid {{ $barColor }}; padding-bottom: 10px; }
    .head td { vertical-align: middle; }
    .brand { font-size: 18px; font-weight: bold; color: #111827; }
    .right { text-align: right; }
    .hero { margin-top: 18px; width: 100%; }
    .hero td { vertical-align: top; }
    .big { font-size: 30px; font-weight: bold; color: #111827; line-height: 1.1; }
    .tile { border: 1px solid #e5e7eb; border-radius: 6px; padding: 8px 10px; }
    .tile .label { font-size: 9px; text-transform: uppercase; color: #6b7280; }
    .tile .value { font-size: 15px; font-weight: bold; color: #111827; }
    table.list { width: 100%; border-collapse: collapse; }
    table.list th { text-align: left; font-size: 9px; text-transform: uppercase; color: #6b7280; border-bottom: 1px solid #d1d5db; padding: 5px 4px; font-weight: normal; }
    table.list td { border-bottom: 1px solid #f3f4f6; padding: 6px 4px; vertical-align: middle; }
    .num, table.list th.num { text-align: right; white-space: nowrap; }
    .keep { page-break-inside: avoid; }
    .track { width: 100%; height: 9px; }
    .bar { height: 9px; background: {{ $barColor }}; border-radius: 0 4px 4px 0; }
    .summary p { margin: 0 0 7px; }
    .pill { font-size: 8.5px; border: 1px solid #d1d5db; border-radius: 3px; padding: 1px 5px; color: #374151; }
    .footer { position: fixed; bottom: -30px; left: 0; right: 0; font-size: 8.5px; color: #9ca3af; }
</style>
</head>
<body>
<div class="footer">
    {{ __('Preparado por :brand', ['brand' => $brand->name]) }}@if (! $brand->whiteLabel && $brand->fromAgency) · {{ __('con :platform', ['platform' => \App\Domain\Platform\Branding\PlatformBrandStore::name()]) }}@endif
    @if ($brand->supportEmail) · {{ $brand->supportEmail }}@endif
    · {{ $services ? __('Ventas atribuidas: cada lead ganado cuenta una sola vez, en el módulo que lo captó.') : __('Ventas atribuidas: cada pedido cuenta una sola vez, en el módulo que lo explica primero.') }}
</div>

<table class="head">
    <tr>
        <td>
            @if ($logo)
                <img src="{{ $logo }}" alt="{{ $brand->name }}" style="max-height: 34px; max-width: 180px;">
            @else
                <div class="brand">{{ $brand->name }}</div>
            @endif
        </td>
        <td class="right">
            <div style="font-size: 14px; font-weight: bold;">{{ $draftUntil ? __('Reporte mensual · Borrador') : __('Reporte mensual') }}</div>
            <div class="muted">{{ $facts['negocio'] ?? '' }} · {{ ucfirst((string) ($facts['mes'] ?? '')) }}</div>
            @if ($draftUntil)
                <div><strong>{{ __('Datos hasta el :date', ['date' => \App\Domain\Agency\Reports\MonthlyReportFacts::dayName($draftUntil)]) }}</strong></div>
            @endif
        </td>
    </tr>
</table>

<table class="hero">
    <tr>
        <td style="width: 46%; padding-right: 14px;">
            <div class="muted">{{ __('Dinero que generó la plataforma') }}</div>
            <div class="big">{{ Money::format($money['total'] ?? 0, $currency) }}</div>
            <div class="muted">
                {{ $sales((int) ($money['pedidos'] ?? 0)) }} · {{ $services
                    ? __(':share de las ventas del negocio', ['share' => Money::percent((float) ($money['participacion_pct'] ?? 0) / 100)])
                    : __(':share de las ventas de la tienda', ['share' => Money::percent((float) ($money['participacion_pct'] ?? 0) / 100)]) }}
            </div>
            <div style="margin-top: 3px;">
                {{ $versus }}: <strong>{{ $change($money['cambio_vs_anterior_pct'] ?? null) }}</strong>
                <span class="muted">({{ Money::format($money['mes_anterior'] ?? 0, $currency) }})</span>
            </div>
        </td>
        <td style="width: 27%; padding-right: 8px;">
            <div class="tile">
                <div class="label">{{ $services ? __('Ventas del negocio') : __('Ventas de la tienda') }}</div>
                <div class="value">{{ Money::format($money['ventas_tienda'] ?? 0, $currency) }}</div>
            </div>
        </td>
        <td style="width: 27%;">
            <div class="tile">
                @if ($services)
                    <div class="label">{{ __('Leads nuevos del mes') }}</div>
                    <div class="value">{{ Money::number((int) (collect((array) ($facts['kpis'] ?? []))->firstWhere('clave', 'leads_nuevos')['valor'] ?? 0)) }}</div>
                @else
                    <div class="label">{{ __('Valor futuro de los clientes (12 meses)') }}</div>
                    @if (is_numeric($facts['predicciones']['valor_futuro_12m'] ?? null))
                        <div class="value">{{ Money::format($facts['predicciones']['valor_futuro_12m'], $currency) }}</div>
                    @else
                        <div class="value">—</div>
                        <div class="muted" style="font-size: 8.5px;">{{ __('Todavía no hay predicciones: se calculan cada noche cuando hay compras suficientes.') }}</div>
                    @endif
                @endif
            </div>
        </td>
    </tr>
</table>

@php($chats = is_array($facts['conversaciones'] ?? null) ? $facts['conversaciones'] : null)
@if ($chats)
    {{-- La métrica que guía (0.29.0, R3): lo vendido desde los chats, las mismas cifras del Inicio. --}}
    <h2>{{ __('Ventas por tus chats') }}</h2>
    <table class="hero" style="margin-top: 0;">
        <tr>
            <td style="width: 34%; padding-right: 8px;">
                <div class="tile">
                    <div class="label">{{ __('Vendido por tus chats') }}</div>
                    <div class="value">{{ Money::format($chats['mes']['vendido'] ?? 0, $currency) }}</div>
                    <div class="muted" style="font-size: 8.5px;">{{ $versus }}: {{ $change($chats['cambio_vendido_pct'] ?? null) }} ({{ Money::format($chats['mes_anterior']['vendido'] ?? 0, $currency) }})</div>
                </div>
            </td>
            <td style="width: 33%; padding-right: 8px;">
                <div class="tile">
                    <div class="label">{{ __('Quién lo logró') }}</div>
                    @php($parts = \App\Domain\Reports\Queries\ChatResults::parts($chats['mes'] ?? []))
                    @forelse ($parts as $part)
                        <div style="font-size: {{ count($parts) === 1 ? 15 : 10.5 }}px; font-weight: bold; color: #111827;">{{ Money::format($part['amount'], $currency) }} <span class="muted" style="font-size: 8.5px; font-weight: normal;">{{ $part['who'] }}</span></div>
                    @empty
                        <div class="value">—</div>
                    @endforelse
                </div>
            </td>
            <td style="width: 33%;">
                <div class="tile">
                    <div class="label">{{ __('Chats con clientes') }}</div>
                    <div class="value">{{ Money::number((int) ($chats['mes']['chats'] ?? 0)) }}</div>
                    <div class="muted" style="font-size: 8.5px;">{{ __('La IA atendió :n y resolvió sola :m', ['n' => Money::number((int) ($chats['mes']['atendidos_por_la_ia'] ?? 0)), 'm' => Money::number((int) ($chats['mes']['resueltos_por_la_ia'] ?? 0))]) }}@if ((int) ($chats['mes']['minutos_ahorrados'] ?? 0) > 0) · {{ __('ahorró :time', ['time' => \App\Domain\Reports\Queries\ChatResults::duration((int) $chats['mes']['minutos_ahorrados'])]) }}@endif</div>
                </div>
            </td>
        </tr>
    </table>
@endif

@php($return = is_array($facts['retorno'] ?? null) ? $facts['retorno'] : null)
@if ($return)
    {{-- Lo que devolvió la plataforma frente a lo que cuesta (0.29.0, A5; la cuenta de PlatformReturn). --}}
    <h2>{{ __('Lo que te devolvió la plataforma') }}</h2>
    <div class="tile">
        @if (is_numeric($return['veces'] ?? null) && is_numeric($return['precio_plan'] ?? null))
            <div class="value">{{ __(':ratio veces lo que pagas', ['ratio' => \App\Domain\Agency\Reports\MonthlyReportSummary::times((float) $return['veces'])]) }}</div>
            <div class="muted" style="font-size: 9px;">{{ __('Generó :generated; el plan cuesta :price al mes.', ['generated' => Money::format($return['generado'] ?? 0, $currency), 'price' => Money::format($return['precio_plan'], $currency)]) }}@if (is_numeric($return['mes_anterior']['veces'] ?? null)) {{ __($draftUntil ? 'En los mismos días del mes anterior: :ratio veces.' : 'El mes anterior: :ratio veces.', ['ratio' => \App\Domain\Agency\Reports\MonthlyReportSummary::times((float) $return['mes_anterior']['veces'])]) }}@endif</div>
        @else
            <div class="value">{{ Money::format($return['generado'] ?? 0, $currency) }}</div>
            <div class="muted" style="font-size: 9px;">{{ __($draftUntil ? 'Lo que generó la plataforma este mes. En los mismos días del mes anterior: :previous.' : 'Lo que generó la plataforma este mes. El mes anterior: :previous.', ['previous' => Money::format($return['mes_anterior']['generado'] ?? 0, $currency)]) }}</div>
        @endif
    </div>
@endif

@if (is_array($facts['citas'] ?? null))
    @include('agency.monthly-report-visits', ['visits' => $facts['citas']])
@endif

@if (trim((string) $report->summary) !== '')
    <h2>{{ __('Resumen del mes') }}</h2>
    <div class="summary">
        @foreach (preg_split('/\n{2,}/', trim((string) $report->summary)) as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach
        @if ($report->summary_source === 'ai')
            <p class="muted" style="font-size: 8.5px;">{{ __('Redactado con IA a partir de tus cifras; cada número se verificó contra los datos.') }}</p>
        @endif
    </div>
@endif

@if (isset($note) && trim((string) $note) !== '')
    {{-- La nota de la agencia para este mes (0.29.0, A5): su texto, tal cual. --}}
    <h2>{{ __('Nota de :agency', ['agency' => $brand->name]) }}</h2>
    <div class="summary">
        @foreach (preg_split('/\n{2,}/', trim((string) $note)) as $paragraph)
            <p>{!! nl2br(e($paragraph)) !!}</p>
        @endforeach
    </div>
@endif

<div class="keep">
<h2>{{ __('Generado por la plataforma, en partes') }}</h2>
@if (count($modules) === 0)
    <p class="muted">{{ __('Este mes no hubo ventas atribuidas a un módulo.') }}</p>
@else
    <table class="list">
        <thead>
            <tr><th style="width: 30%;">{{ __('Módulo') }}</th><th style="width: 38%;"></th><th class="num">{{ __('Ventas') }}</th><th class="num">{{ $services ? __('Negocios') : __('Pedidos') }}</th><th class="num">{{ __('Del total') }}</th></tr>
        </thead>
        <tbody>
        @foreach ($modules as $m)
            <tr>
                <td>{{ $m['modulo'] }}</td>
                <td><div class="track"><div class="bar" style="width: {{ max(1, round((float) $m['ventas'] / $max * 100, 1)) }}%;"></div></div></td>
                <td class="num"><strong>{{ Money::format($m['ventas'], $currency) }}</strong></td>
                <td class="num">{{ Money::number((int) $m['pedidos']) }}</td>
                <td class="num">{{ Money::percent((float) $m['participacion_pct'] / 100) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endif
</div>

<div class="keep">
<h2>{{ $draftUntil ? __('Indicadores frente a los mismos días del mes anterior') : __('Indicadores frente al mes anterior') }}</h2>
<table class="list">
    <thead><tr><th>{{ __('Indicador') }}</th><th class="num">{{ __('Este mes') }}</th><th class="num">{{ $draftUntil ? __('Mismos días del mes anterior') : __('Mes anterior') }}</th><th class="num">{{ __('Cambio') }}</th></tr></thead>
    <tbody>
    @foreach ((array) ($facts['kpis'] ?? []) as $k)
        <tr>
            <td>{{ $k['nombre'] }}</td>
            <td class="num"><strong>{{ $fmt($k) }}</strong></td>
            <td class="num muted">{{ $fmtPrev($k) }}</td>
            <td class="num">{{ $change($k['cambio_pct']) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
</div>

@if (count((array) ($facts['hallazgos'] ?? [])) > 0)
    <div class="keep">
    <h2>{{ __('Lo que encontramos') }}</h2>
    <table class="list">
        <tbody>
        @foreach ($facts['hallazgos'] as $i)
            <tr>
                <td style="width: 14%;"><span class="pill">{{ $severity[$i['severidad']] ?? $i['severidad'] }}</span></td>
                <td>{{ $i['titulo'] }}</td>
                <td class="num">@if ($i['impacto'] !== null){{ __('Impacto estimado: :amount', ['amount' => Money::format($i['impacto'], $currency)]) }}@endif</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    </div>
@endif

@unless ($services)
<div class="keep">
<h2>{{ __('Lo que viene') }}</h2>
<table class="list">
    <tbody>
        <tr><td>{{ __('Clientes con riesgo alto de no volver') }}</td><td class="num"><strong>{{ Money::number((int) ($facts['predicciones']['clientes_en_riesgo_alto'] ?? 0)) }}</strong></td></tr>
        <tr><td>{{ __('Compras esperadas en los próximos 30 días') }}</td><td class="num"><strong>{{ Money::number((int) ($facts['predicciones']['compras_esperadas_30_dias'] ?? 0)) }}</strong></td></tr>
    </tbody>
</table>
</div>
@endunless
</body>
</html>
