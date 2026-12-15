@extends('reviews.layout')

@section('title', __('Tu envío'))

@section('head')
<style>
    .bar { display: flex; gap: 6px; margin: 16px 0 6px; }
    .bar span { flex: 1; height: 6px; border-radius: 6px; background: var(--soft); }
    .bar span.on { background: var(--accent); }
    .bar.bad span.on { background: var(--err); }
    .stages { display: flex; justify-content: space-between; font-size: 12px; color: var(--muted); margin-bottom: 16px; }
    dl { display: grid; grid-template-columns: auto 1fr; gap: 6px 14px; margin: 0 0 16px; font-size: 14px; }
    dt { color: var(--muted); }
    dd { margin: 0; word-break: break-word; }
    ol.history { list-style: none; margin: 16px 0 0; padding: 0; border-top: 1px solid var(--line); }
    ol.history li { padding: 10px 0; border-bottom: 1px solid var(--line); font-size: 14px; }
    ol.history li strong { display: block; }
</style>
@endsection

@section('content')
    <p class="muted small">{{ __('Pedido :order', ['order' => $order]) }}</p>
    <h1>{{ $label }}</h1>
    @if ($progress !== null)
        <div class="bar {{ $status === 'exception' ? 'bad' : '' }}" role="img" aria-label="{{ __(':done de 4 pasos', ['done' => $progress]) }}">
            @for ($i = 1; $i <= 4; $i++)
                <span class="{{ $i <= $progress ? 'on' : '' }}"></span>
            @endfor
        </div>
        <div class="stages" aria-hidden="true">
            <span>{{ __('Guía creada') }}</span><span>{{ __('En camino') }}</span><span>{{ __('En reparto') }}</span><span>{{ __('Entregado') }}</span>
        </div>
    @endif
    <dl>
        @if ($carrier)
            <dt>{{ __('Transportadora') }}</dt><dd>{{ $carrier }}</dd>
        @endif
        @if ($tracking)
            <dt>{{ __('Guía') }}</dt><dd>{{ $tracking }}</dd>
        @endif
    </dl>
    @if ($trackingUrl)
        <a class="btn block" href="{{ $trackingUrl }}" rel="noopener noreferrer nofollow" target="_blank">{{ __('Ver en la página de la transportadora') }}</a>
    @endif
    @if (count($steps) > 0)
        <ol class="history" aria-label="{{ __('Historia del envío') }}">
            @foreach ($steps as $step)
                <li>
                    <strong>{{ $step['label'] }}</strong>
                    @if ($step['detail'])<span class="muted">{{ $step['detail'] }}</span>@endif
                    @if ($step['at'])<div class="muted small">{{ $step['at'] }}</div>@endif
                </li>
            @endforeach
        </ol>
    @endif
@endsection
