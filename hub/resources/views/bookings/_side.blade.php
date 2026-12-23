{{-- El resumen de la izquierda: el negocio, el servicio y cómo es la cita. `$chosenBox` agrega el horario elegido. --}}
<aside class="side" aria-label="{{ __('Resumen de tu cita') }}">
    @include('bookings._brand')
    @if (! empty($servicesUrl))
        <a class="back" href="{{ $servicesUrl }}">@include('bookings._icon', ['name' => 'left']){{ __('Todos los servicios') }}</a>
    @endif
    <h1>{{ $service['name'] }}</h1>
    <ul class="meta" data-live="meta">
        @if ($service['duration'])<li>@include('bookings._icon', ['name' => 'clock'])<span>{{ __(':min min', ['min' => $service['duration']]) }}</span></li>@endif
        <li>@include('bookings._icon', ['name' => $service['location_kind']])<span>{{ $service['location'] }}@if (! empty($service['location_detail']))<span class="sub">{{ $service['location_detail'] }}</span>@endif</span></li>
        @if (! empty($staffName))<li>@include('bookings._icon', ['name' => 'user'])<span>{{ __('Con :name', ['name' => $staffName]) }}</span></li>@endif
        @if ($service['price'])<li>@include('bookings._icon', ['name' => 'tag'])<span><span class="price">{{ $service['price'] }}</span>@if (! empty($service['price_note']))<span class="sub">{{ $service['price_note'] }}</span>@endif</span></li>@endif
    </ul>
    @isset($chosenBox)
        <div class="chosen">
            @include('bookings._icon', ['name' => 'calendar'])
            <span><strong>{{ $chosenBox['day'] }}</strong>{{ $chosenBox['time'] }}<br>@if (! empty($chosenBox['change']))<a href="{{ $chosenBox['change'] }}" class="link">{{ __('Cambiar') }}</a>@endif</span>
        </div>
    @endisset
    @if (! empty($service['description']))
        <p class="desc">{{ $service['description'] }}</p>
    @endif
</aside>
