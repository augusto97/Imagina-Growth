@extends('cases.layout')
@section('title', $status === 429 ? __('Espera un momento') : __('Este enlace no sirve'))
@section('content')
    <div class="card">
        @if ($status === 429)
            <h1>{{ __('Espera un momento') }}</h1>
            <p class="muted">{{ __('Abriste esta página muchas veces seguidas. Vuelve a intentarlo en un minuto.') }}</p>
        @else
            <h1>{{ __('Este enlace no sirve') }}</h1>
            <p class="muted">{{ __('Puede estar incompleto o ya no existir. Pídele a quien te lo mandó que te lo mande otra vez.') }}</p>
        @endif
    </div>
@endsection
