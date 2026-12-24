{{-- Aceptar: nombre y firma. Sin JavaScript, el nombre escrito es la firma; con él, aparece el recuadro para firmar con el dedo. --}}
<section class="card no-print" id="aceptar" aria-labelledby="t-aceptar" tabindex="-1">
    <h2 id="t-aceptar">{{ __('Aceptar la cotización') }}</h2>
@if ($ways === [])
    <p>{{ __(':business pide un código para aceptar y no tenemos a dónde mandártelo. Escríbele y la acepta contigo.', ['business' => $business]) }}</p>
    @if ($question)<form method="post" action="{{ $base }}/pregunta" style="margin-top:14px"><input type="hidden" name="para" value="aceptar"><button class="btn">@include('sales-quotes._icon', ['name' => 'chat']){{ __('Escribirle a :business', ['business' => $business]) }}</button></form>
    @elseif ($reach)<p class="muted" style="margin-top:8px">{{ $reach }}</p>@endif
@else
    <p class="muted">{{ __('Escribe tu nombre y firma. Queda guardado lo que aceptas, con la fecha y la hora, y te llega tu copia.') }}</p>
    <form class="form" method="post" action="{{ $base }}/aceptar" id="f-aceptar" data-once>
        <input type="hidden" name="v" value="{{ $version }}">
        <input type="hidden" name="_t" value="{{ $stamp }}">
        <input type="hidden" name="firma" value="">
        <div class="sr" aria-hidden="true"><label>{{ __('Deja esto en blanco') }} <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
        <label class="field" for="nombre">{{ __('Tu nombre y apellido') }}</label>
        <input type="text" id="nombre" name="nombre" value="{{ $old['nombre'] ?? '' }}" autocomplete="name" autocapitalize="words" maxlength="120" required @if (isset($errors['nombre'])) aria-invalid="true" aria-describedby="e-nombre" @endif>
        @if (isset($errors['nombre']))<p class="bad" id="e-nombre">{{ $errors['nombre'] }}</p>@endif
        <fieldset data-sign data-mode="{{ $old['modo'] ?? '' }}" hidden>
            <legend id="firma">{{ __('Tu firma') }}</legend>
            <div class="ways">
                <label><input type="radio" name="modo" value="dedo"><span><span class="touch">{{ __('Con el dedo') }}</span><span class="fine">{{ __('Dibujarla') }}</span></span></label>
                <label class="on"><input type="radio" name="modo" value="nombre" checked><span>{{ __('Con mi nombre') }}</span></label>
            </div>
            <div data-pad hidden>
                <div class="pad" @if (isset($errors['firma'])) aria-invalid="true" @endif><canvas role="img" aria-label="{{ __('Recuadro para firmar con el dedo o con el ratón') }}"></canvas><span aria-hidden="true">{{ __('Firma aquí') }}</span></div>
                <button type="button" class="link" data-clear>{{ __('Borrar y firmar otra vez') }}</button>
            </div>
            <p class="muted small" data-typed style="margin-top:8px">{{ __('Tu nombre escrito queda como tu firma.') }}</p>
            <p class="bad" data-missing role="alert" @if (! isset($errors['firma'])) hidden @endif>{{ __('Falta tu firma: hazla en el recuadro o elige firmar con tu nombre.') }}</p>
        </fieldset>
        <noscript><p class="muted small" style="margin-top:8px">{{ __('Tu nombre escrito queda como tu firma.') }}</p></noscript>
        @if ($ways)<p class="muted" style="margin-top:16px">{{ array_key_first($ways) === 'whatsapp' ? __('Después te mandamos un código a tu WhatsApp :to para comprobar que eres tú.', ['to' => reset($ways)]) : __('Después te mandamos un código a tu correo :to para comprobar que eres tú.', ['to' => reset($ways)]) }}</p>@endif
        <button class="btn" style="margin-top:18px" data-busy="{{ $ways ? __('Enviando el código…') : __('Guardando…') }}">{{ __('Aceptar la cotización') }}</button>
        <p class="muted small" style="margin-top:10px">{{ $terms ? __('Al tocar el botón aceptas lo que dice esta cotización y sus condiciones.') : __('Al tocar el botón aceptas lo que dice esta cotización.') }}</p>
        @if ($money['online'] && $plan)<p class="muted small" data-q-row="deposit" @if (! $account['deposit']) hidden @endif>{!! __('Después puedes pagar el anticipo de :amount aquí mismo.', ['amount' => '<span class="num" data-q="deposit">'.e((string) $account['deposit']).'</span>']) !!}</p>@endif
    </form>
@endif
</section>
