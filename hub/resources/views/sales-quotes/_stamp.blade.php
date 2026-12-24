{{-- Cómo quedó aceptada. Es una aceptación electrónica sencilla: aquí no se promete nada más. --}}
<section class="card stamp" aria-labelledby="t-sello">
    <h2 id="t-sello">{{ __('Cómo quedó aceptada') }}</h2>
    <dl>
        @if ($accepted['name'])<div><dt>{{ __('Quién') }}</dt><dd>{{ $accepted['name'] }}</dd></div>@endif
        <div><dt>{{ __('Cuándo') }}</dt><dd>{{ $accepted['at'] }}</dd></div>
        @if ($accepted['drawn'])
            <div><dt>{{ __('Firma') }}</dt><dd><img src="{{ $accepted['drawn'] }}" alt="{{ __('Firma de :name', ['name' => $accepted['name']]) }}"></dd></div>
        @elseif ($accepted['typed'])
            <div><dt>{{ __('Firma') }}</dt><dd>{{ __('Firmó escribiendo su nombre') }}</dd></div>
        @endif
        @if ($accepted['verified'])<div><dt>{{ __('Comprobación') }}</dt><dd>{{ $accepted['verified'] === 'whatsapp' ? __('Escribió un código que le llegó a su WhatsApp') : __('Escribió un código que le llegó a su correo') }}</dd></div>@endif
        @if ($accepted['mark'])<div><dt>{{ __('Código de lo que se aceptó') }}</dt><dd class="mark">{{ $accepted['mark'] }}</dd></div>@endif
    </dl>
    <p class="muted small" style="margin-top:6px">{{ __('Ese código sale de lo que dice la cotización: si algo cambiara, sería otro.') }}</p>
</section>
