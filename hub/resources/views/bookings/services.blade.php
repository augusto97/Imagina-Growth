@extends('bookings.layout')
@section('title', __('Agenda tu cita'))
@section('content')
    <div class="shell">
        @if ($cover)<div class="cover" style="background-image: url('{{ $cover }}')" role="img" aria-label="{{ $business }}"></div>@endif
        <aside class="side">
            @include('bookings._brand')
            <h1>{{ $settings['page_title'] ?: __('Agenda tu cita con :business', ['business' => $business]) }}</h1>
            <p class="desc">{{ $settings['intro'] ?: __('Elige el servicio, el día y la hora que te queden mejor. Te confirmamos al instante.') }}</p>
            <p class="tz">@include('bookings._icon', ['name' => 'globe']){{ __('Horas de :zone', ['zone' => $zone]) }}</p>
        </aside>
        <section class="pane" aria-labelledby="pane-title">
            <div class="pane-head"><h2 id="pane-title">{{ __('¿Qué servicio necesitas?') }}</h2></div>
            <div class="services">
                @foreach ($services as $s)
                    <a class="service" href="{{ $s['url'] }}">
                        <span class="bar" @if ($s['color']) style="background: {{ $s['color'] }}" @endif aria-hidden="true"></span>
                        <span class="body">
                            <strong>{{ $s['name'] }}</strong>
                            <span class="sub">
                                @if ($settings['show_duration'])<span>@include('bookings._icon', ['name' => 'clock']){{ __(':min min', ['min' => $s['duration']]) }}</span>@endif
                                <span>@include('bookings._icon', ['name' => $s['location_kind']]){{ $s['location'] }}</span>
                                @if ($settings['show_price'] && $s['price'])<span>@include('bookings._icon', ['name' => 'tag']){{ $s['price'] }}</span>@endif
                            </span>
                            @if ($s['description'])<span class="text">{{ $s['description'] }}</span>@endif
                        </span>
                        <span class="go">@include('bookings._icon', ['name' => 'right'])</span>
                    </a>
                @endforeach
            </div>
        </section>
    </div>
@endsection
