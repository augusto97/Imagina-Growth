@extends('bookings.layout')
@section('title', __('Agenda tu cita'))
@section('content')
    <div class="shell">
        @if ($cover)<div class="cover" style="background-image: url('{{ $cover }}')" role="img" aria-label="{{ $business }}"></div>@endif
        <aside class="side">
            @include('bookings._brand')
            @if ($visitor->known())
                <h1>{{ $visitor->firstName() !== null ? __('Hola, :name. Agenda tu cita', ['name' => $visitor->firstName()]) : __('Agenda tu cita') }}</h1>
                <p class="desc">{{ __('Elige el servicio, el día y la hora. La cita queda a nombre de :who.', ['who' => $visitor->who()]) }}</p>
            @else
                <h1>{{ $settings['page_title'] ?: __('Agenda tu cita con :business', ['business' => $business]) }}</h1>
                <p class="desc">{{ $settings['intro'] ?: __('Elige el servicio, el día y la hora que te queden mejor. Te confirmamos al instante.') }}</p>
            @endif
            <p class="tz">@include('bookings._icon', ['name' => 'globe']){{ __('Horas de :zone', ['zone' => $zone]) }}</p>
        </aside>
        <section class="pane" aria-labelledby="pane-title">
            @if (count($mine) > 0)
                <div class="mine">
                    @foreach ($mine as $p)
                        <div class="pack">
                            <span class="mark">@include('bookings._icon', ['name' => 'calendar'])</span>
                            <span class="body"><strong>{{ $p['name'] }}</strong><span>{{ $p['left'] }}@if ($p['expires']) {{ $p['expires'] }}@endif</span>@unless ($p['url'])<span>{{ __('Por ahora no hay servicios para agendar con este paquete. Escríbenos.') }}</span>@endunless</span>
                            @if ($p['url'])<a class="btn" href="{{ $p['url'] }}" aria-label="{{ __('Agendar con :package', ['package' => $p['name']]) }}">{{ __('Agendar') }}</a>@endif
                        </div>
                    @endforeach
                </div>
            @endif
            @if (count($services) > 0)
            <div class="pane-head"><h2 id="pane-title">{{ __('¿Qué servicio necesitas?') }}</h2></div>
            @endif
            <div class="services">
                @foreach ($services as $s)
                    <a class="service" @if ($s['url']) href="{{ $s['url'] }}" @else aria-disabled="true" @endif>
                        <span class="bar" @if ($s['color']) style="background: {{ $s['color'] }}" @endif aria-hidden="true"></span>
                        <span class="body">
                            <strong>{{ $s['name'] }}</strong>
                            <span class="sub">
                                @if ($settings['show_duration'])<span>@include('bookings._icon', ['name' => 'clock']){{ __(':min min', ['min' => $s['duration']]) }}</span>@endif
                                <span>@include('bookings._icon', ['name' => $s['location_kind']]){{ $s['location'] }}</span>
                                @if ($s['price'])<span>@include('bookings._icon', ['name' => 'tag']){{ $s['price'] }}</span>@endif
                            </span>
                            @if ($s['description'])<span class="text">{{ $s['description'] }}</span>@endif
                            @unless ($s['url'])<span class="text">{{ __('Ya lo agendaste. Si necesitas otra cita, escríbenos.') }}</span>@endunless
                        </span>
                        @if ($s['url'])<span class="go">@include('bookings._icon', ['name' => 'right'])</span>@endif
                    </a>
                @endforeach
            </div>
            @include('bookings._packages')
            @include('bookings._ask')
        </section>
    </div>
@endsection
