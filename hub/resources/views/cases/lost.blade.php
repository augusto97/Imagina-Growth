@extends('cases.layout')
@section('title', $asked !== null ? __('Revisa tu correo o tu WhatsApp') : ($errors !== [] || $notice ? __('Falta algo').' · ' : '').__('Pide el enlace de tu caso'))
@section('style')
    <style>
        form > * + * { margin-top: 18px; }
        .card > h2 { margin-top: 22px; }
        .send .btn { width: 100%; }
    </style>
@endsection
@section('content')
    <div class="card">
        @if ($asked !== null)
            {{-- Siempre lo mismo, exista o no ese caso (docs/diseno/casos-pqr-ayuda.md §4). --}}
            <div role="status">
                <h1>{{ __('Revisa tu correo o tu WhatsApp') }}</h1>
                <p class="muted intro">{{ __('Si los datos son los del caso :number, en unos minutos te llega el enlace por donde lo abriste. Mira también el correo no deseado.', ['number' => $asked]) }}</p>
            </div>
            @if ($wa)
                <h2>{{ __('¿No te llega?') }}</h2>
                <p class="muted">{{ __('Escríbenos desde el WhatsApp con el que abriste el caso y te lo mandamos por ahí.') }}</p>
                <p><a class="btn quiet" href="{{ $wa }}" target="_blank" rel="noopener noreferrer">@include('cases._icon', ['i' => 'chat']){{ __('Pedirlo por WhatsApp') }}</a></p>
            @endif
            <p><a class="link" href="{{ $base }}/pqr/mi-caso">{{ __('Intentar con otros datos') }}</a></p>
        @else
            <div>
                <h1>{{ __('Pide el enlace de tu caso') }}</h1>
                <p class="muted intro">{{ __('Escribe el número y el correo o el WhatsApp con el que lo abriste. Te mandamos el enlace para ver en qué va.') }}</p>
            </div>
            @if ($notice)
                <div class="note warn" role="alert"><p>{{ $notice }}</p>@include('cases._ways', ['ways' => $ways])</div>
            @endif
            <form method="post" action="{{ $base }}/pqr/mi-caso" novalidate>
                <input type="hidden" name="t" value="{{ $stamp }}">
                <div class="sr" aria-hidden="true"><label for="website">{{ __('No llenes este campo') }}</label><input type="text" id="website" name="website" tabindex="-1" autocomplete="off"></div>
                <div class="field">
                    <label for="number">{{ __('Número del caso') }}</label>
                    <input type="text" id="number" name="number" inputmode="numeric" maxlength="20" value="{{ $old['number'] ?? '' }}" autocomplete="off" aria-required="true" aria-describedby="number-error" @isset($errors['number']) aria-invalid="true" autofocus @endisset>
                    <p class="err" id="number-error">{{ $errors['number'] ?? '' }}</p>
                </div>
                <div class="field">
                    <label for="contact">{{ __('Tu correo o tu WhatsApp') }}</label>
                    <input type="text" id="contact" name="contact" maxlength="190" value="{{ $old['contact'] ?? '' }}" autocomplete="off" autocapitalize="off" spellcheck="false" aria-required="true" aria-describedby="contact-error" @isset($errors['contact']) aria-invalid="true" @if (! isset($errors['number'])) autofocus @endif @endisset>
                    <p class="err" id="contact-error">{{ $errors['contact'] ?? '' }}</p>
                </div>
                <div class="send"><button type="submit" class="btn">{{ __('Mandarme el enlace') }}</button></div>
            </form>
        @endif
    </div>
@endsection
@section('foot')
    <ul class="noprint">
        @if ($title)
            <li><a href="{{ $base }}/pqr">{{ __('Abrir un caso nuevo') }}</a></li>
        @endif
    </ul>
@endsection
