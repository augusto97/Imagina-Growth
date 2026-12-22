@extends('messaging.layout')
@section('title', __('Tus datos personales'))
@section('content')
    <h1>{{ __('Pide tus datos o que los borren') }}</h1>
    <p>{{ __('Es tu derecho. :brand recibe la solicitud y te responde al correo o al número que escribas aquí.', ['brand' => $brand]) }}</p>
    @if ($error)
        <p class="error" role="alert" id="who-error">{{ $error }}</p>
    @endif
    <form method="post" action="{{ $action }}">
        <input type="hidden" name="t" value="{{ $stamp }}">
        <div style="position:absolute;left:-9999px" aria-hidden="true"><label>{{ __('No llenes este campo') }} <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
        <fieldset>
            <legend>{{ __('¿Qué necesitas?') }}</legend>
            <label class="option"><input type="radio" name="kind" value="access" @checked($kind === 'access')> {{ __('Una copia de los datos que tienen de mí') }}</label>
            <label class="option"><input type="radio" name="kind" value="delete" @checked($kind === 'delete')> {{ __('Que borren mis datos') }}</label>
        </fieldset>
        <fieldset>
            <legend><label for="who">{{ __('Tu correo o tu número de WhatsApp') }}</label></legend>
            <input class="text" type="text" id="who" name="who" value="{{ $who }}" maxlength="254" autocomplete="email" autocapitalize="none" required @if ($error) aria-invalid="true" aria-describedby="who-error" @endif>
        </fieldset>
        <button type="submit">{{ __('Enviar solicitud') }}</button>
    </form>
    <hr>
    <p class="muted">{{ __('Antes de entregar o borrar algo, el negocio confirma contigo que eres tú.') }}</p>
@endsection
