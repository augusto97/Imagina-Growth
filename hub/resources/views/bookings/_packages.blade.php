{{-- Los paquetes que se venden aquí (0.83.0): en la lista, todos; en la página de un servicio, los que lo incluyen. Sin paquetes no se ve nada. --}}
@if (! empty($packages))
    <div class="packages">
        <h2 id="{{ empty($services) && ! isset($service) ? 'pane-title' : 'paquetes' }}">{{ __('Paquetes') }}</h2>
        <p class="muted small">{{ __('Compra varias sesiones juntas y agéndalas cuando quieras.') }}</p>
        @foreach ($packages as $p)
            <div class="pack">
                <span class="body">
                    <strong>{{ $p['name'] }}</strong>
                    <span>{{ $p['sessions'] }} · <b>{{ $p['price'] }}</b> · {{ $p['each'] }}</span>
                    @if ($p['savings'])<span class="save">{{ $p['savings'] }}</span>@endif
                    @if (! isset($service) && count($p['services']) > 0)<span>{{ __('Para: :services', ['services' => implode(', ', $p['services'])]) }}</span>@endif
                    <span>{{ $p['valid'] }}</span>
                </span>
                <a class="btn secondary" href="{{ $p['url'] }}" aria-label="{{ __('Comprar :package', ['package' => $p['name']]) }}">{{ __('Comprar') }}</a>
            </div>
        @endforeach
    </div>
@endif
