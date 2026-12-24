{{-- En qué va, lo primero que se lee. Nunca dice que quedó algo que no quedó. --}}
@php
    $paidOnly = $state !== 'accepted' && $money['paid'] !== null;
@endphp
@if ($notice)
    <div class="say err" role="alert">@include('sales-quotes._icon', ['name' => 'alert'])<p style="margin:0">{{ $notice }}</p></div>
@endif
@if ($errors !== [])
    <div class="say err" role="alert">@include('sales-quotes._icon', ['name' => 'alert'])<div><h2>{{ __('Falta un dato para aceptarla') }}</h2><ul>@foreach ($errors as $field => $text)<li><a href="#{{ $field }}">{{ $text }}</a></li>@endforeach</ul></div></div>
@endif
@if ($code !== null)
    <div class="say warn" role="status">@include('sales-quotes._icon', ['name' => 'clock'])<div>
        <h2>{{ __('Falta el código') }}</h2>
        <p>{{ $codeError ?? __('Ya firmaste. Queda aceptada cuando escribas el código que te mandamos.') }} <a href="#codigo">{{ __('Escribirlo') }}</a></p>
    </div></div>
@endif
@if ($changed !== null)
    <div class="say warn" role="alert">@include('sales-quotes._icon', ['name' => 'edit'])<div>
        <h2>{{ __('Cambió mientras la leías') }}</h2>
        @if ($changed !== [])<ul>@foreach ($changed as $text)<li>{{ $text }}</li>@endforeach</ul>@endif
        <p>{{ __('Todavía no queda aceptada. Mira cómo quedó y, si estás de acuerdo, acéptala abajo.') }}</p>
    </div></div>
@elseif ($changes !== [])
    <div class="say warn">@include('sales-quotes._icon', ['name' => 'edit'])<div>
        <h2>{{ __('Cambió desde la última vez que la viste') }}</h2>
        <ul>@foreach ($changes as $text)<li>{{ $text }}</li>@endforeach</ul>
    </div></div>
@endif

@if ($paidOnly)
    <div class="say ok" role="status">@include('sales-quotes._icon', ['name' => 'check'])<div>
        <h2>{{ __('Recibimos tu pago de :amount', ['amount' => $money['paid']]) }}</h2>
        <p>{{ $state === 'open' ? __('La cotización cambió después. Mira cómo quedó y, si estás de acuerdo, acéptala: lo que pagaste ya cuenta.') : __(':business te va a escribir para contarte qué sigue. No tienes que pagar nada más.', ['business' => $business]) }}</p>
    </div></div>
@endif

@switch($state)
    @case('accepted')
        <div class="say ok" role="status">@include('sales-quotes._icon', ['name' => 'check'])<div>
            @if ($said === 'ya')
                <h2>{{ __('Esta cotización ya estaba aceptada') }}</h2>
                <p>{{ $accepted['name'] ? __(':name la aceptó el :at. Así quedó.', ['name' => $accepted['name'], 'at' => $accepted['at']]) : __('Quedó aceptada el :at. Así quedó.', ['at' => $accepted['at']]) }}</p>
            @elseif ($said === 'si')
                <h2>{{ __('¡Listo, la aceptaste!') }}</h2>
                <p>{{ __('Quedó guardado exactamente lo que aceptaste.') }} @switch($copy)
                    @case('chat'){{ __('Te mandamos tu copia por el chat.') }}@break
                    @case('whatsapp'){{ __('Te mandamos tu copia por WhatsApp.') }}@break
                    @case('email'){{ __('Te mandamos tu copia al correo.') }}@break
                    @default{{ __('Tu copia es esta página: guarda el enlace.') }}
                @endswitch</p>
            @else
                <h2>{{ __('Cotización aceptada') }}</h2>
                <p>{{ match ($accepted['by']) {
                    'staff' => __(':business anotó que la aceptaste el :at.', ['business' => $business, 'at' => $accepted['at']]),
                    'payment' => __('Quedó aceptada con tu pago el :at.', ['at' => $accepted['at']]),
                    default => __(':name la aceptó el :at.', ['name' => $accepted['name'], 'at' => $accepted['at']]),
                } }}</p>
            @endif
        </div></div>
        @break
    @case('declined')
        @unless ($paidOnly)
            <div class="say" role="status">@include('sales-quotes._icon', ['name' => 'info'])<div>
                <h2>{{ $said === 'no' ? __('Gracias por contarnos') : __('Nos dijiste que por ahora no') }}</h2>
                <p>{{ $until ? __('Si cambias de idea, la puedes aceptar hasta el :date.', ['date' => $until]) : __('Si cambias de idea, la puedes aceptar aquí mismo.') }}</p>
            </div></div>
        @endunless
        @break
    @case('expired')
        @unless ($paidOnly)
            <div class="say warn" role="status">@include('sales-quotes._icon', ['name' => 'clock'])<div>
                <h2>{{ __('Esta cotización venció el :date', ['date' => $until]) }}</h2>
                @if ($renewAsked)
                    <p>{{ __('Ya le avisamos a :business. Te va a escribir cuando esté al día.', ['business' => $business]) }}</p>
                @else
                    <p>{{ __('Los precios pueden haber cambiado. Pide que la actualicen y te llega lista para aceptar.') }}</p>
                    @unless ($preview)<form method="post" action="{{ $base }}/actualizar" class="no-print" style="margin-top:12px" data-once><button class="btn" data-busy="{{ __('Avisando…') }}">{{ __('Pedir que la actualicen') }}</button></form>@endunless
                @endif
            </div></div>
        @endunless
        @break
    @case('cancelled')
        @unless ($paidOnly)
            <div class="say" role="status">@include('sales-quotes._icon', ['name' => 'info'])<div>
                <h2>{{ __('Esta cotización ya no está disponible') }}</h2>
                <p>{{ __(':business la retiró. Si todavía la necesitas, escríbele.', ['business' => $business]) }}</p>
            </div></div>
        @endunless
        @break
@endswitch

@if ($money['processing'])
    <div class="say warn" role="status">@include('sales-quotes._icon', ['name' => 'clock'])<div>
        <h2>{{ __('Tu pago está en camino') }}</h2>
        <p>{{ __('No pagues otra vez. Apenas se apruebe, lo ves aquí.') }}</p>
    </div></div>
@elseif ($back && $money['waiting'])
    <div class="say warn" role="status">@include('sales-quotes._icon', ['name' => 'clock'])<div>
        <h2>{{ __('Todavía no nos llega tu pago') }}</h2>
        <p>{{ __('Si ya pagaste, no pagues otra vez: puede tardar un momento y esta página se actualiza sola.') }}</p>
    </div></div>
@endif
@foreach ($money['extra'] as $amount)
    <div class="say" role="status">@include('sales-quotes._icon', ['name' => 'info'])<div>
        <h2>{{ __('Nos llegó un pago de más por :amount', ['amount' => $amount]) }}</h2>
        <p>{{ __(':business ya lo sabe y te lo va a devolver.', ['business' => $business]) }}</p>
    </div></div>
@endforeach
