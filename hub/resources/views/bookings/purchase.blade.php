{{-- La compra de un paquete mientras llega el pago y después (0.83.0, `PackagePurchasePage`). Funciona sin JavaScript; con él, pregunta sola si ya entró. --}}
@extends('bookings.layout')
@section('title', $package['name'])
@php
    $waiting = in_array($state, ['pending', 'processing', 'paid'], true);
    $done = in_array($state, ['paid', 'active'], true);
@endphp
@section('head')
    @if ($waiting && ($back || $state !== 'pending'))<noscript><meta http-equiv="refresh" content="20"></noscript>@endif
    <style>
        .hero .mark.wait { background: var(--accent-soft); color: var(--accent-ink); }
        .pay .note, .foot { color: var(--muted); font-size: 13px; margin: 8px 0 0; }
        .foot { margin-top: 18px; padding: 12px 0 0; border-top: 1px solid var(--line); }
        .foot p { margin: 0 0 6px; white-space: pre-line; }
    </style>
@endsection
@section('content')
    <div class="shell">
        @if ($cover)<div class="cover" style="background-image: url('{{ $cover }}')" role="img" aria-label="{{ $business }}"></div>@endif
        @include('bookings._package-side', ['validText' => $state === 'active' && $expires ? $expires : $package['valid']])

        <section class="pane" aria-labelledby="pane-title">
            <div class="hero" role="status">
                <span class="mark {{ $done ? '' : ($waiting ? 'wait' : 'neutral') }}">@include('bookings._icon', ['name' => $done ? 'check' : 'clock'])</span>
                <div>
                    @switch($state)
                        @case('pending')
                            <h2 id="pane-title">{{ __('Falta pagar tu paquete') }}</h2>
                            <p>{{ __('Paga :amount para tenerlo listo.', ['amount' => $amount]) }}@if ($until) {{ __('El enlace sirve hasta el :date.', ['date' => $until]) }}@endif</p>
                            @break
                        @case('processing')
                            <h2 id="pane-title">{{ __('Tu pago está en proceso') }}</h2>
                            <p>{{ __('No pagues otra vez: apenas se apruebe, tu paquete queda listo.') }}</p>
                            @break
                        @case('paid')
                            <h2 id="pane-title">{{ __('¡Recibimos tu pago!') }}</h2>
                            <p>{{ __('Estamos dejando listo tu paquete. Es cosa de un momento.') }}</p>
                            @break
                        @case('active')
                            <h2 id="pane-title">{{ __('¡Listo! Ya tienes «:package»', ['package' => $package['name']]) }}</h2>
                            <p>{{ __('Agenda cada sesión cuando quieras.') }}@if ($expires) {{ $expires }}@endif</p>
                            @break
                        @case('refunded')
                            <h2 id="pane-title">{{ __('Te devolvimos el pago') }}</h2>
                            <p>{{ __('Puede tardar unos días en verse en tu cuenta.') }}</p>
                            @break
                        @default
                            <h2 id="pane-title">{{ __('Este enlace de pago ya venció') }}</h2>
                            <p>{{ __('Si ya pagaste, no te preocupes: apenas nos llegue el pago, tu paquete queda listo.') }}</p>
                    @endswitch
                </div>
            </div>

            @if ($state === 'pending')
                <div class="pay">
                    @if ($back)
                        <p class="info">@include('bookings._icon', ['name' => 'info'])<span>{{ __('Si ya pagaste, no pagues otra vez: la confirmación puede tardar un momento y esta página se actualiza sola.') }}</span></p>
                    @endif
                    @if ($payUrl)
                        <a class="btn block {{ $back ? 'secondary' : '' }}" href="{{ $payUrl }}" rel="noopener noreferrer">{{ __('Pagar :amount', ['amount' => $amount]) }}</a>
                        <p class="note">{{ __('Se abre :provider. Cuando termines, vuelve aquí: esta página se actualiza sola.', ['provider' => $provider]) }}</p>
                    @endif
                </div>
            @elseif ($state === 'active')
                @if ($bookUrl)
                    <a class="btn block" href="{{ $bookUrl }}">{{ __('Agendar la primera') }}</a>
                @else
                    <p class="info">@include('bookings._icon', ['name' => 'calendar'])<span>@switch($sent)
                        @case('whatsapp'){{ __('Te mandamos por WhatsApp tu enlace para agendar.') }}@break
                        @case('email'){{ __('Te mandamos a tu correo el enlace para agendar.') }}@break
                        @case('chat'){{ __('Te escribimos por el chat para que agendes la primera.') }}@break
                        @default{{ __('Para agendar la primera, escríbenos y te ayudamos.') }}
                    @endswitch</span></p>
                @endif
            @elseif ($again)
                <a class="btn block" href="{{ $again }}">{{ __('Comprar otra vez') }}</a>
            @endif

            @if ($whatsappUrl && ! $bookUrl)
                <a class="btn wa block" style="margin-top:10px" href="{{ $whatsappUrl }}" target="_blank" rel="noopener noreferrer">@include('bookings._icon', ['name' => 'wa']){{ __('Escríbenos por WhatsApp') }}</a>
            @endif
            @if ($state === 'active' && $askUrl)
                <p class="muted small" style="margin:14px 0 0">{{ $sent ? __('¿No te llegó?') : __('¿Ya tenemos tu correo?') }} <a href="{{ $askUrl }}">{{ __('Pide tu enlace para agendar.') }}</a></p>
            @endif

            {{-- Antes de pagar, qué pasa si cancela una cita, la política del negocio y su aviso de datos. --}}
            @if ($state === 'pending' && ($policy || $privacyUrl))
                <div class="foot">
                    @if ($policy)<p>{{ $policy }}</p>@endif
                    @if ($privacyUrl)<p><a href="{{ $privacyUrl }}" target="_blank" rel="noopener noreferrer">{{ __('Política de datos de :business', ['business' => $business]) }}</a></p>@endif
                </div>
            @endif
        </section>
    </div>
@endsection
@section('scripts')
    @include('bookings._script')
    @if ($waiting || $state === 'expired')
        <script>
            (function () {
                var state = @json($state), base = @json($base), extra = @json($back ? '?volvio=1' : ''), started = Date.now();
                function ask() {
                    fetch(base + '/estado' + extra, { headers: { 'Accept': 'application/json' } }).then(function (r) { return r.ok ? r.json() : null; }).then(function (now) {
                        if (now && now.state !== state) { window.location.reload(); }
                    }).catch(function () {});
                }
                // Cada 5 segundos hasta 10 minutos; al volver a esta pestaña (de pagar) empieza otra vez.
                setInterval(function () { if (!document.hidden && Date.now() - started < 600000) { ask(); } }, 5000);
                document.addEventListener('visibilitychange', function () { if (!document.hidden) { started = Date.now(); ask(); } });
            })();
        </script>
    @endif
@endsection
