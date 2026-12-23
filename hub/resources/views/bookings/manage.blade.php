@extends('bookings.layout')
@section('title', __('Tu cita'))
@section('head')
    @if ($redirectUrl && ! $preview)<meta http-equiv="refresh" content="8;url={{ $redirectUrl }}">@endif
@endsection
@section('content')
    @php
        $live = ! $preview;
        // Vuelve de pagar lo que falta y todavía no aparece (0.82.0): la página pregunta sola y nadie debe pagar dos veces.
        $watching = $balance && ($balanceBack || $balance['state'] === 'processing');
        $parts = explode(' ', $day);
    @endphp
    <div class="shell">
        @if ($cover)<div class="cover" style="background-image: url('{{ $cover }}')" role="img" aria-label="{{ $business }}"></div>@endif
        @include('bookings._side')

        <section class="pane" aria-labelledby="pane-title">
            @if (in_array($ok, ['nueva', 'pagada', 'confirmada', 'reprogramada'], true))
                <div class="hero" role="status">
                    <span class="mark">@include('bookings._icon', ['name' => 'check'])</span>
                    <div>
                        <h2 id="pane-title">
                            @if ($ok === 'nueva') {{ __('¡Listo! Tu cita quedó agendada.') }}
                            @elseif ($ok === 'pagada') {{ __('¡Recibimos tu pago! Tu cita quedó confirmada.') }}
                            @elseif ($ok === 'confirmada') {{ __('Gracias, confirmaste tu cita.') }}
                            @else {{ __('Tu cita quedó en el nuevo horario.') }}
                            @endif
                        </h2>
                        @if (in_array($ok, ['nueva', 'pagada'], true) && $settings['success_message'])
                            <p>{{ $settings['success_message'] }}</p>
                        @endif
                        {{-- Solo se dice «te enviamos» por el canal que de verdad salió (lote 0.4.0). --}}
                        @if (($sentVia ?? null) === 'whatsapp')
                            <p>{{ __('Te enviamos los detalles por WhatsApp. Guarda este enlace para cambiarla si lo necesitas.') }}</p>
                        @elseif (($sentVia ?? null) === 'email')
                            <p>{{ __('Te enviamos los detalles por correo. Guarda este enlace para cambiarla si lo necesitas.') }}</p>
                        @else
                            <p>{{ __('Guarda este enlace: con él ves, cambias o cancelas tu cita cuando quieras.') }}</p>
                        @endif
                    </div>
                </div>
            @elseif ($ok === 'saldo')
                <div class="hero" role="status">
                    <span class="mark">@include('bookings._icon', ['name' => 'check'])</span>
                    <div>
                        <h2 id="pane-title">{{ __('¡Recibimos tu pago de :amount!', ['amount' => $balancePaid['paid']]) }}</h2>
                        <p>{{ $balancePaid['extra'] ? __('Esta cita ya no tenía nada por pagar: el equipo te lo devuelve.') : ($balance ? __('Todavía quedan :due por pagar.', ['due' => $balance['due']]) : __('Ya no debes nada de esta cita.')) }}</p>
                    </div>
                </div>
            @elseif ($ok === 'cancelada')
                <div class="hero" role="status">
                    <span class="mark neutral">@include('bookings._icon', ['name' => 'calendar'])</span>
                    <div>
                        <h2 id="pane-title">{{ __('Tu cita quedó cancelada.') }}</h2>
                        @if ($payment)<p>{{ $payment['told'] }}</p>@endif
                        @if ($package ?? null)<p>{{ $package['after'] }}</p>@endif
                        @if ($bookUrl)<p><a href="{{ $bookUrl }}" class="link">{{ __('Agendar otra cita') }}</a></p>@endif
                    </div>
                </div>
            @else
                <div class="pane-head"><h2 id="pane-title">{{ $rescheduling ? __('Elige el nuevo horario') : __('Tu cita') }}</h2></div>
            @endif

            @if (isset($errors['form']))<p class="alert" role="alert">@include('bookings._icon', ['name' => 'alert']){{ $errors['form'] }}</p>@endif

            @if ($rescheduling)
                @if ($ok !== null)<p class="block-title">{{ __('Elige el nuevo horario') }}</p>@endif
                @if (isset($errors['start']))<p class="alert" role="alert">@include('bookings._icon', ['name' => 'alert']){{ $errors['start'] }}</p>@endif
                @if ($newStart)
                    <div class="next">
                        <span>{{ __('Nuevo horario') }}: <strong>{{ $newLabel }}</strong></span>
                        <a href="{{ $pickUrl }}" class="link">{{ __('Elegir otro') }}</a>
                    </div>
                    @if ($whoText ?? null)<p class="info" style="margin:12px 0 0">@include('bookings._icon', ['name' => 'user'])<span>{{ $whoText }}</span></p>@endif
                    <form method="post" action="{{ $base }}/reprogramar{{ $listChoice }}" data-once style="margin-top:12px">
                        <input type="hidden" name="start" value="{{ $newStart }}">
                        @if ($who ?? null)<input type="hidden" name="persona" value="{{ $who }}">@endif
                        <button type="submit" class="block" data-busy="{{ __('Cambiando…') }}">{{ __('Cambiar a este horario') }}</button>
                    </form>
                @else
                    <p class="lead" style="margin-top:0">{{ __('Tu horario actual sigue apartado hasta que confirmes el cambio.') }}</p>
                    @if (count($staffOptions) > 0)
                        <form method="get" action="{{ $selfUrl }}" class="staff" style="margin:0 0 12px">
                            <input type="hidden" name="reprogramar" value="1">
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
                @endif
                <p style="margin:8px 0 0"><a href="{{ $base }}" class="link">{{ __('Mantener mi horario') }}</a></p>
            @else
                <div class="ticket">
                    <div class="date" aria-hidden="true"><small>{{ mb_substr($parts[0] ?? '', 0, 3) }}</small><strong>{{ $parts[1] ?? '' }}</strong><span>{{ mb_substr($parts[3] ?? '', 0, 3) }}</span></div>
                    <div>
                        <div class="when">{{ $day }}</div>
                        <div class="time">{{ $time }} – {{ $endTime }} · {{ __('Hora de :zone', ['zone' => $zone]) }}</div>
                        @switch($status)
                            @case('confirmed') <span class="badge ok">@include('bookings._icon', ['name' => 'check']){{ __('Confirmada') }}</span> @break
                            @case('cancelled') <span class="badge off">{{ __('Cancelada') }}</span> @break
                            @case('completed') <span class="badge ok">{{ __('Cumplida') }}</span> @break
                            @case('no_show') <span class="badge off">{{ __('No asististe') }}</span> @break
                            @default <span class="badge">{{ __('Agendada') }}</span>
                        @endswitch
                        @if ($payment)
                            @if ($payment['returned'] && ! $payment['missing'])<span class="badge">{{ __('Ya te devolvimos :amount', ['amount' => $payment['returned']]) }}</span>@endif
                            <span class="badge {{ $payment['status'] === 'paid' ? 'ok' : '' }}">{{ match ($payment['status']) { 'paid' => $payment['total'] ? __('Pagaste :amount de :total', ['amount' => $payment['amount'], 'total' => $payment['total']]) : __('Pagaste :amount', ['amount' => $payment['amount']]), 'refund_due' => $payment['total'] ? __('Te devolvemos :amount de :total', ['amount' => $payment['amount'], 'total' => $payment['total']]) : __('Te devolvemos :amount', ['amount' => $payment['amount']]), default => $payment['total'] ? __('Te devolvimos :amount de :total', ['amount' => $payment['amount'], 'total' => $payment['total']]) : __('Te devolvimos :amount', ['amount' => $payment['amount']]) } }}</span>
                            @if ($payment['missing'])<span class="badge">{{ __('Ya salieron :back y faltan :due', ['back' => $payment['returned'], 'due' => $payment['missing']]) }}</span>@endif
                        @endif
                    </div>
                </div>
                @if ($balance)
                    <div class="owe">
                        <p class="block-title">{{ __('Quedan :due por pagar', ['due' => $balance['due']]) }}</p>
                        @if ($balance['state'] === 'processing')
                            <p class="info">@include('bookings._icon', ['name' => 'clock'])<span>{{ __('Tu pago está en proceso: no pagues otra vez. Apenas se apruebe te confirmamos.') }}</span></p>
                        @elseif ($balance['state'] === 'due')
                            @if ($balanceBack)<p class="info">@include('bookings._icon', ['name' => 'info'])<span>{{ __('Si ya pagaste, no pagues otra vez: la confirmación puede tardar un momento y esta página se actualiza sola.') }}</span></p>@endif
                            <form method="post" action="{{ $base }}/saldo" data-once><button type="submit" class="block {{ $balanceBack ? 'secondary' : '' }}" data-busy="{{ __('Un momento…') }}">{{ __('Pagar lo que falta') }}</button></form>
                            @if ($upcoming)<p class="small muted" style="margin:8px 0 0">{{ __('Puedes pagarlo ahora o el día de la cita.') }}</p>@endif
                        @else
                            <p class="small muted" style="margin:0">{{ __('Para pagarlo, escríbele al negocio.') }}</p>
                        @endif
                    </div>
                @endif
                @if ($place && $status !== 'cancelled')
                    <div class="place">
                        @include('bookings._icon', ['name' => $place['kind'] === 'onsite' ? 'map' : $place['kind']])
                        <span>{{ $place['kind'] === 'online' ? (! empty($place['app']) ? __('Videollamada por :app', ['app' => $place['app']]) : __('Videollamada')) : $place['text'] }}</span>
                        @if ($place['url'])<a href="{{ $live ? $place['url'] : '#' }}" class="link" target="_blank" rel="noopener noreferrer">{{ $place['kind'] === 'online' ? __('Unirse') : __('Ver mapa') }}</a>@endif
                    </div>
                @endif

                @if ($status !== 'cancelled' && $changeable)
                    <p class="block-title">{{ __('Agrégala a tu calendario') }}</p>
                    <div class="row">
                        <a class="btn secondary" href="{{ $live ? $googleUrl : '#' }}" target="_blank" rel="noopener noreferrer">@include('bookings._icon', ['name' => 'calendar']){{ __('Google') }}</a>
                        <a class="btn secondary" href="{{ $live ? $outlookUrl : '#' }}" target="_blank" rel="noopener noreferrer">@include('bookings._icon', ['name' => 'outlook']){{ __('Outlook') }}</a>
                        <a class="btn secondary" href="{{ $icsUrl }}" title="{{ __('Archivo .ics para Apple Calendar y otros calendarios') }}">@include('bookings._icon', ['name' => 'download']){{ __('Archivo .ics') }}</a>
                    </div>
                    <p class="block-title">{{ __('¿Necesitas cambiarla?') }}</p>
                    <div class="row">
                        @if ($status !== 'confirmed')
                            <form method="post" action="{{ $base }}/confirmar" data-once><button type="submit" @disabled($preview)>{{ __('Confirmo') }}</button></form>
                        @endif
                        <a class="btn secondary" href="{{ $live ? $base.'?reprogramar=1' : '#' }}">{{ __('Reprogramar') }}</a>
                        @php
                            // Si pagó, se le dice antes de cancelar si se le devuelve (0.79.0).
                            $warning = ($package ?? null) ? $package['before'] : null;
                            $warning ??= ! $payment || $payment['status'] !== 'paid' ? null : ($payment['refundable'] ? __('Si la cancelas ahora, te devolvemos :amount.', ['amount' => $payment['amount']]) : __('Si la cancelas ahora, el pago no se devuelve.'));
                        @endphp
                        <form method="post" action="{{ $base }}/cancelar" data-once data-confirm="{{ trim(__('¿Seguro que quieres cancelar tu cita?').' '.$warning) }}">@if ($payment && $payment['refundable'])<input type="hidden" name="devuelve" value="1">@endif @if (($package ?? null) && $package['returns'])<input type="hidden" name="sesion" value="1">@endif<button type="submit" class="danger" @disabled($preview)>{{ __('Cancelar la cita') }}</button></form>
                    </div>
                    @if ($warning)<p class="small muted" style="margin:8px 0 0">{{ $warning }}</p>@endif
                    @if ($whatsappUrl)
                        <a class="btn wa block" style="margin-top:8px" href="{{ $live ? $whatsappUrl : '#' }}" target="_blank" rel="noopener noreferrer">@include('bookings._icon', ['name' => 'wa']){{ __('Escríbenos por WhatsApp') }}</a>
                    @endif
                @elseif ($status !== 'cancelled')
                    <p class="small muted" style="margin:14px 0 0">{{ __('Esta cita ya no se puede cambiar desde aquí. Si necesitas algo, escríbele al negocio.') }}</p>
                @endif

                @if ($redirectUrl)
                    <div class="next">
                        <span>{{ __('En unos segundos te llevamos a la página del negocio.') }}</span>
                        <a class="btn" href="{{ $live ? $redirectUrl : '#' }}">{{ __('Continuar') }}@include('bookings._icon', ['name' => 'arrow'])</a>
                    </div>
                @endif
            @endif
        </section>
    </div>
@endsection
@section('scripts')
    @include('bookings._script')
    @if ($balance && $live)
        <script>
            (function () {
                // Volver atrás desde la pasarela muestra la página guardada: se carga otra vez para no ofrecer lo que ya pagó.
                window.addEventListener('pageshow', function (e) { if (e.persisted) { window.location.reload(); } });
                @if ($watching)
                    var now = @json($balance['state']), url = @json($base.'/estado?volvio=1'), started = Date.now();
                    function ask() {
                        fetch(url, { headers: { 'Accept': 'application/json' } }).then(function (r) { return r.ok ? r.json() : null; }).then(function (s) {
                            if (s && s.balance !== undefined && s.balance !== now) { window.location.reload(); }
                        }).catch(function () {});
                    }
                    ask();
                    // Cada 5 segundos hasta 10 minutos; al volver a esta pestaña empieza otra vez.
                    setInterval(function () { if (!document.hidden && Date.now() - started < 600000) { ask(); } }, 5000);
                    document.addEventListener('visibilitychange', function () { if (!document.hidden) { started = Date.now(); ask(); } });
                @endif
            })();
        </script>
    @endif
@endsection
