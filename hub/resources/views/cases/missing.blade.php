@extends('cases.layout')
@section('title', $status === 429 ? __('Espera un momento') : __('Esta página no está disponible'))
@section('content')
    <div class="card">
        @if ($status === 429)
            <h1>{{ __('Espera un momento') }}</h1>
            <p class="muted">{{ __('Abriste esta página muchas veces seguidas. Vuelve a intentarlo en un minuto.') }}</p>
        @else
            <h1>{{ __('Esta página no está disponible') }}</h1>
            <p class="muted">{{ __('El enlace puede estar incompleto o ya no servir. Si necesitas algo, escríbele directamente al negocio.') }}</p>
        @endif
        @include('cases._ways', ['ways' => $ways ?? null])
    </div>
@endsection
