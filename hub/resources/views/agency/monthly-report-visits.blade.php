{{-- Del anuncio a la persona que llegó (0.94.0): solo para un negocio con agenda. Las cifras de «Del anuncio a la venta». --}}
@php
    use App\Domain\Agency\Reports\MonthlyReportVisits;
    use App\Domain\Intelligence\Insights\Money;
    $before = is_array($visits['mes_anterior'] ?? null) ? $visits['mes_anterior'] : null;
    $note = MonthlyReportVisits::note($visits);
    $ads = (array) ($visits['anuncios'] ?? []);
    $cost = fn ($v) => $v === null ? '—' : Money::format($v, $currency);
@endphp
<div class="keep">
<h2>{{ __('Tus citas del mes') }}</h2>
<table class="hero" style="margin-top: 0;">
    <tr>
        <td style="width: 34%; padding-right: 8px;">
            <div class="tile">
                <div class="label">{{ __('Citas agendadas') }}</div>
                <div class="value">{{ Money::number((int) $visits['agendadas']) }}</div>
                <div class="muted" style="font-size: 8.5px;">@if ($before){{ $versus }}: {{ Money::number((int) $before['agendadas']) }}@endif</div>
            </div>
        </td>
        <td style="width: 33%; padding-right: 8px;">
            <div class="tile">
                <div class="label">{{ __('Llegaron') }}</div>
                <div class="value">{{ Money::number((int) $visits['llegaron']) }}</div>
                <div class="muted" style="font-size: 8.5px;">{{ $note !== '' ? $note : ($before ? $versus.': '.Money::number((int) $before['llegaron']) : '') }}</div>
            </div>
        </td>
        <td style="width: 33%;">
            <div class="tile">
                <div class="label">{{ __('Costo por persona que llegó') }}</div>
                <div class="value">{{ $cost($visits['costo_por_persona'] ?? null) }}</div>
                <div class="muted" style="font-size: 8.5px;">{{ ($visits['costo_por_persona'] ?? null) === null
                    ? __('Sale con el gasto de tus anuncios y al menos tres personas que llegaron.')
                    : (($before['costo_por_persona'] ?? null) !== null ? $versus.': '.$cost($before['costo_por_persona']) : __('Lo que gastaste en anuncios, entre las que llegaron por ellos.')) }}</div>
            </div>
        </td>
    </tr>
</table>
<p style="margin: 8px 0 6px;"><strong>{{ $visits['frase'] ?? '' }}</strong></p>
@if (count($ads) > 0)
    <table class="list">
        <thead><tr><th style="width: 42%;">{{ __('Campaña') }}</th><th class="num">{{ __('Gasto') }}</th><th class="num">{{ __('Citas') }}</th><th class="num">{{ __('Llegaron') }}</th><th class="num">{{ __('Por persona que llegó') }}</th></tr></thead>
        <tbody>
        @foreach ($ads as $ad)
            <tr>
                <td>{{ $ad['nombre'] }} <span class="muted">· {{ $ad['red'] }}</span></td>
                <td class="num">{{ $cost($ad['gasto']) }}</td>
                <td class="num">{{ Money::number((int) $ad['citas']) }}</td>
                <td class="num">{{ Money::number((int) $ad['llegaron']) }}</td>
                <td class="num"><strong>{{ $cost($ad['costo_por_persona']) }}</strong></td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endif
</div>
