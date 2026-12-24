{{-- El código para comprobar que es ella: ya firmó y falta esto para que quede aceptada. `$code` lo arma `AcceptCode::view`. --}}
@php
    $where = fn (string $way, string $to): string => trim(match ($way) {
        'whatsapp' => __('a tu WhatsApp :to', ['to' => $to]),
        default => __('a tu correo :to', ['to' => $to]),
    });
    $others = array_diff_key($code['ways'], [$code['channel'] => 1]);
@endphp
<section class="card no-print" id="aceptar" aria-labelledby="t-codigo" tabindex="-1">
    <h2 id="t-codigo">{{ __('Escribe el código') }}</h2>
    @if ($code['channel'])<p class="muted">{{ $code['again'] ? __('Te mandamos otro código :where. Solo sirve el último.', ['where' => $where($code['channel'], $code['to'])])
        : __('Te mandamos un código de seis números :where. Escríbelo aquí y queda aceptada.', ['where' => $where($code['channel'], $code['to'])]) }}</p>@endif
    <form class="form" method="post" action="{{ $base }}/codigo" data-once>
        <input type="hidden" name="intento" value="{{ $code['step'] }}">
        <label class="field" for="codigo">{{ __('Código de seis números') }}</label>
        <input class="code num" type="text" id="codigo" name="codigo" inputmode="numeric" autocomplete="one-time-code" maxlength="12" required @if ($codeError) aria-invalid="true" aria-describedby="e-codigo" autofocus @endif>
        @if ($codeError)<p class="bad" id="e-codigo">{{ $codeError }}</p>@endif
        <button class="btn" style="margin-top:16px" data-busy="{{ __('Comprobando…') }}">{{ __('Aceptar la cotización') }}</button>
    </form>
    <div class="links" style="margin-top:10px">
        @if ($code['channel'] && isset($code['ways'][$code['channel']]))
            <form method="post" action="{{ $base }}/codigo" data-once><input type="hidden" name="intento" value="{{ $code['step'] }}"><button class="link" name="otro" value="{{ $code['channel'] }}" data-busy="{{ __('Enviando…') }}" data-wait="{{ $code['wait'] }}" data-later="{{ __('Mandar otro en :seconds s') }}">{{ __('Mandar otro') }}</button></form>
        @endif
        @foreach ($others as $way => $to)
            <form method="post" action="{{ $base }}/codigo" data-once><input type="hidden" name="intento" value="{{ $code['step'] }}"><button class="link" name="otro" value="{{ $way }}" data-busy="{{ __('Enviando…') }}">{{ $way === 'whatsapp' ? __('Mandarlo a mi WhatsApp') : __('Mandarlo a mi correo') }}@if ($to) <span class="muted" style="font-weight:400;margin-left:5px">{{ $to }}</span>@endif</button></form>
        @endforeach
        <a class="link" href="{{ $base }}?corregir={{ $code['step'] }}#aceptar">{{ __('Cambiar lo que firmé') }}</a>
    </div>
</section>
