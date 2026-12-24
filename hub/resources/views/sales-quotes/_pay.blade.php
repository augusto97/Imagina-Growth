{{-- Aceptada: qué toca pagar ahora y cómo. Las cifras son de `QuoteMoney`; el cobro lo crea `QuoteCharge`. --}}
@php
    [$label, $value] = match (true) {
        $money['free'] => [__('Total'), __('Sin costo')],
        $money['kind'] === null => [__('Pagado'), $money['paid']],
        $money['kind'] === 'deposit' => [__('Para empezar'), $money['next']],
        $money['paid'] !== null => [__('Te falta'), $money['next']],
        default => [__('Por pagar'), $money['next']],
    };
@endphp
<dl>
    <div class="big"><dt>{{ $label }}</dt><dd class="num">{{ $value }}</dd></div>
    @if ($money['kind'] !== null && ! $money['free'])
        <div class="pair"><dt>{{ __('Total') }}</dt><dd class="num">{{ $account['total'] }}</dd></div>
        @if ($money['paid'])<div class="pair"><dt>{{ __('Ya pagaste') }}</dt><dd class="num">{{ $money['paid'] }}</dd></div>@endif
        @if ($money['left'])<div class="pair"><dt>{{ __('Lo que queda después') }}</dt><dd class="num">{{ $money['left'] }}</dd></div>@endif
    @endif
</dl>
@if ($money['kind'] !== null && ! $money['processing'] && ! $preview)
    @if ($money['online'])
        <form method="post" action="{{ $base }}/pagar" class="go no-print" data-once>
            <button class="btn {{ $back ? 'quiet' : '' }}" data-busy="{{ __('Abriendo :provider…', ['provider' => $money['provider']]) }}">{{ match (true) {
                $money['kind'] === 'deposit' => __('Pagar el anticipo'),
                $money['paid'] !== null => __('Pagar lo que falta'),
                default => __('Pagar :amount', ['amount' => $money['next']]),
            } }}</button>
        </form>
        <p class="muted small no-print" style="margin-top:8px">{{ __('Se abre :provider. Cuando termines, vuelves a esta página.', ['provider' => $money['provider']]) }}</p>
    @endif
    @if ((! $money['online'] || ! empty($failed)) && $money['by_hand'])
        <h2 style="margin:16px 0 4px">{{ __('Cómo pagar') }}</h2>
        <p class="pre">{{ $money['by_hand'] }}</p>
    @elseif (! $money['online'])
        <p class="muted" style="margin-top:14px">{{ __(':business te va a escribir para acordar el pago.', ['business' => $business]) }}</p>
    @endif
@endif
@if ($money['payments'] !== [])
    <h2 style="margin:18px 0 4px;font-size:15px">{{ __('Tus pagos') }}</h2>
    <ul class="small">@foreach ($money['payments'] as $text)<li style="padding:2px 0">{{ $text }}</li>@endforeach</ul>
@endif
