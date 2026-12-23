{{-- La hora apartada mientras llega el pago (0.79.0, `BookingHoldPage`). Funciona sin JavaScript; con él, la cuenta regresiva corre y la página pregunta sola si ya llegó el pago. --}}
@extends('bookings.layout')
@section('title', __('Tu hora apartada'))
@section('head')
    <style>
        .countdown { font-variant-numeric: tabular-nums; }
        .countdown[hidden] { display: none; }
        .pay { margin: 16px 0 0; }
        .pay .note { color: var(--muted); font-size: 13px; margin: 8px 0 0; }
        .hero .mark.wait { background: var(--accent-soft); color: var(--accent-ink); }
        .foot { margin: 18px 0 0; padding: 12px 0 0; border-top: 1px solid var(--line); color: var(--muted); font-size: 13px; }
        .foot p { margin: 0 0 6px; white-space: pre-line; }
    </style>
@endsection
@section('content')
    @php
        $parts = explode(' ', $day);
        $done = in_array($state, ['unplaced', 'confirmed'], true);
        $waiting = in_array($state, ['held', 'processing', 'closing'], true);
    @endphp
    <div class="shell">
        @if ($cover)<div class="cover" style="background-image: url('{{ $cover }}')" role="img" aria-label="{{ $business }}"></div>@endif
        @include('bookings._side')

        <section class="pane" aria-labelledby="pane-title">
            <div class="hero" role="status">
                <span class="mark {{ $waiting ? 'wait' : ($done ? '' : 'neutral') }}">@include('bookings._icon', ['name' => $done ? 'check' : 'clock'])</span>
                <div>
                    @switch($state)
                        @case('held')
                            <h2 id="pane-title">{{ __('Tu hora está apartada') }}</h2>
                            <p>{{ __('Paga :amount antes de :until para confirmarla.', ['amount' => $amount, 'until' => $payUntilLabel]) }}@if ($left) {{ __('Quedan :left para el día de la cita.', ['left' => $left]) }}@endif</p>
                            @break
                        @case('processing')
                            <h2 id="pane-title">{{ __('Tu pago está en proceso') }}</h2>
                            <p>{{ __('Te guardamos la hora hasta :until. Apenas se apruebe, te confirmamos.', ['until' => $payUntilLabel]) }}</p>
                            @break
                        @case('closing')
                            <h2 id="pane-title">{{ __('Se acabó el tiempo para pagar') }}</h2>
                            <p>{{ __('Si ya pagaste, espera un momento: estamos confirmando tu pago.') }}</p>
                            @break
                        @case('confirmed')
                            <h2 id="pane-title">{{ __('¡Recibimos tu pago! Tu cita quedó confirmada.') }}</h2>
                            @if ($left)<p>{{ __('Quedan :left por pagar.', ['left' => $left]) }}</p>@endif
                            @break
                        @case('unplaced')
                            <h2 id="pane-title">{{ __('Recibimos tu pago, pero la hora se ocupó') }}</h2>
                            <p>{{ __('Elige otra sin volver a pagar.') }}@if ($left) {{ __('Quedan :left para el día de la cita.', ['left' => $left]) }}@endif</p>
                            @break
                        @case('refunded')
                            <h2 id="pane-title">{{ __('Te devolvimos el pago') }}</h2>
                            <p>{{ __('Fueron :amount. Puede tardar unos días en verse en tu cuenta.', ['amount' => $amount]) }}</p>
                            @break
                        @default
                            <h2 id="pane-title">{{ $released ? __('Liberamos la hora') : __('Se acabó el tiempo para pagar y liberamos la hora') }}</h2>
                            <p>{{ __('Si ya pagaste, no te preocupes: apenas nos llegue el pago te confirmamos.') }}</p>
                    @endswitch
                </div>
            </div>

            @if (isset($errors['form']))<p class="alert" role="alert">@include('bookings._icon', ['name' => 'alert']){{ $errors['form'] }}</p>@endif

            @if ($waiting || $state === 'confirmed')
                <div class="ticket">
                    <div class="date" aria-hidden="true"><small>{{ mb_substr($parts[0] ?? '', 0, 3) }}</small><strong>{{ $parts[1] ?? '' }}</strong><span>{{ mb_substr($parts[3] ?? '', 0, 3) }}</span></div>
                    <div>
                        <div class="when">{{ $day }}</div>
                        <div class="time">{{ $time }}@if ($service['duration']) · {{ __(':min min', ['min' => $service['duration']]) }}@endif · {{ __('Hora de :zone', ['zone' => $zone]) }}</div>
                        @if ($state === 'held')<span class="badge countdown" data-until="{{ $payUntil }}" hidden>@include('bookings._icon', ['name' => 'clock'])<span></span></span>@endif
                    </div>
                </div>
            @endif

            @if ($state === 'held')
                <div class="pay">
                    @if ($back)
                        <p class="info">@include('bookings._icon', ['name' => 'info'])<span>{{ __('Si ya pagaste, no pagues otra vez: la confirmación puede tardar un momento y esta página se actualiza sola.') }}</span></p>
                    @endif
                    @if ($payUrl)
                        <a class="btn block {{ $back ? 'secondary' : '' }}" href="{{ $payUrl }}" rel="noopener noreferrer">{{ __('Pagar :amount', ['amount' => $amount]) }}</a>
                        <p class="note">{{ __('Se abre :provider. Cuando termines, vuelve aquí: esta página se actualiza sola.', ['provider' => $provider]) }}</p>
                    @endif
                    <form method="post" action="{{ $base }}/soltar" data-once data-confirm="{{ __('¿Seguro que ya no quieres esta hora?') }}" style="margin-top:10px"><button type="submit" class="danger block">{{ __('Ya no la quiero') }}</button></form>
                </div>
            @elseif ($state === 'unplaced')
                @if (isset($errors['start']))<p class="alert" role="alert">@include('bookings._icon', ['name' => 'alert']){{ $errors['start'] }}</p>@endif
                @if ($newStart)
                    <div class="next">
                        <span>{{ __('Nuevo horario') }}: <strong>{{ $newLabel }}</strong></span>
                        <a href="{{ $pickUrl }}" class="link">{{ __('Elegir otro') }}</a>
                    </div>
                    @if ($whoText ?? null)<p class="info" style="margin:12px 0 0">@include('bookings._icon', ['name' => 'user'])<span>{{ $whoText }}</span></p>@endif
                    <form method="post" action="{{ $base }}/hora{{ $listChoice }}" data-once style="margin-top:12px">
                        <input type="hidden" name="start" value="{{ $newStart }}">
                        @if ($who ?? null)<input type="hidden" name="persona" value="{{ $who }}">@endif
                        <button type="submit" class="block" data-busy="{{ __('Agendando…') }}">{{ __('Agendar a esta hora') }}</button>
                    </form>
                @elseif (isset($weeks))
                    @if (count($staffOptions) > 0)
                        <form method="get" action="{{ $selfUrl }}" class="staff" style="margin:0 0 12px">
                            <label for="persona">{{ __('¿Con quién?') }}</label>
                            <select id="persona" name="persona" data-autosubmit>
                                <option value="cualquiera" @selected($persona === null)>{{ __('Con quien esté disponible') }}</option>
                                @foreach ($staffOptions as $id => $name)
                                    <option value="{{ $id }}" @selected($persona === $id)>{{ $name }}</option>
                                @endforeach
                            </select>
                            <noscript><button type="submit" class="secondary">{{ __('Ver horarios') }}</button></noscript>
                        </form>
                    @endif
                    @include('bookings._picker')
                @else
                    <p>{{ __('Escríbenos y te ayudamos a elegir la hora.') }}</p>
                @endif
            @elseif ($bookUrl && ! $waiting && $state !== 'confirmed')
                <a class="btn block" href="{{ $bookUrl }}">{{ __('Elegir otra hora') }}</a>
            @endif

            @if ($whatsappUrl && $state !== 'confirmed')
                <a class="btn wa block" style="margin-top:10px" href="{{ $whatsappUrl }}" target="_blank" rel="noopener noreferrer">@include('bookings._icon', ['name' => 'wa']){{ __('Escríbenos por WhatsApp') }}</a>
            @endif

            {{-- Antes de pagar se dice cuándo se devuelve, la política del negocio y su aviso de datos (§13). --}}
            @if (($waiting || $state === 'unplaced') && ($refund || $policy || $privacyUrl))
                <div class="foot">
                    @if ($refund)<p>{{ $refund }}</p>@endif
                    @if ($policy)<p>{{ $policy }}</p>@endif
                    @if ($privacyUrl)<p><a href="{{ $privacyUrl }}" target="_blank" rel="noopener noreferrer">{{ __('Política de datos de :business', ['business' => $business]) }}</a></p>@endif
                </div>
            @endif
        </section>
    </div>
@endsection
@section('scripts')
    @include('bookings._script')
    @if ($state !== 'unplaced' && $state !== 'refunded')
        <script>
            (function () {
                var state = @json($state), until = @json($payUntil), base = @json($base), extra = @json($back ? '?volvio=1' : ''), started = Date.now();
                var clock = document.querySelector('[data-until]');
                function tick() {
                    var left = Math.max(0, Math.floor((Date.parse(until) - Date.now()) / 1000)), h = Math.floor(left / 3600), m = Math.floor(left % 3600 / 60), s = left % 60;
                    clock.lastElementChild.textContent = (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(s).padStart(2, '0');
                    clock.hidden = false;
                }
                if (clock) { tick(); setInterval(tick, 1000); }
                function ask() {
                    fetch(base + '/estado' + extra, { headers: { 'Accept': 'application/json' } }).then(function (r) { return r.ok ? r.json() : null; }).then(function (now) {
                        if (!now) { return; }
                        if (now.state === 'confirmed') { window.location.replace(base + '?ok=pagada'); }
                        else if (now.state !== state || now.pay_until !== until) { window.location.reload(); }
                    }).catch(function () {});
                }
                // Cada 5 segundos hasta 10 minutos; al volver a esta pestaña (de pagar) empieza otra vez.
                setInterval(function () { if (!document.hidden && Date.now() - started < 600000) { ask(); } }, 5000);
                document.addEventListener('visibilitychange', function () { if (!document.hidden) { started = Date.now(); ask(); } });
            })();
        </script>
    @endif
@endsection
