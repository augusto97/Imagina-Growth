{{-- El resumen del paquete a la izquierda (0.83.0): qué trae, cuánto vale y hasta cuándo sirve. --}}
<aside class="side" aria-label="{{ __('Resumen de tu compra') }}">
    @include('bookings._brand')
    @if (! empty($servicesUrl))
        <a class="back" href="{{ $servicesUrl }}">@include('bookings._icon', ['name' => 'left']){{ __('Volver') }}</a>
    @endif
    <h1>{{ $package['name'] }}</h1>
    <ul class="meta">
        <li>@include('bookings._icon', ['name' => 'calendar'])<span>{{ $package['sessions'] }}@if (count($package['services']) > 0)<span class="sub">{{ __('Para: :services', ['services' => implode(', ', $package['services'])]) }}</span>@endif</span></li>
        <li>@include('bookings._icon', ['name' => 'tag'])<span><span class="price">{{ $package['price'] }}</span><span class="sub">{{ $package['each'] }}@if ($package['savings'])<br>{{ $package['savings'] }}@endif</span></span></li>
        <li>@include('bookings._icon', ['name' => 'clock'])<span>{{ $validText ?? $package['valid'] }}<span class="sub">{{ $package['returns'] }}</span></span></li>
    </ul>
</aside>
