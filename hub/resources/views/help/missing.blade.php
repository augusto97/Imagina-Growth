@extends('help.layout')
@section('title', __('Esta página no está disponible'))
@section('content')
    <main id="contenido" class="wrap" tabindex="-1">
        <div class="solo">
            <section class="card none">
                <h1 class="sub">{{ __('Esta página no está disponible') }}</h1>
                <p>{{ __('Revisa el enlace o escríbele directamente al negocio.') }}</p>
            </section>
            @include('help._ways', ['heading' => __('¿Necesitas ayuda?')])
        </div>
    </main>
@endsection
