@extends('help.layout')
@section('title', __('Espera un momento'))
@section('content')
    <main id="contenido" class="wrap" tabindex="-1">
        <div class="solo">
            <section class="card none">
                <h1 class="sub">{{ __('Espera un momento') }}</h1>
                <p>{{ __('Abriste muchas páginas seguidas. Espera un minuto y vuelve a intentarlo.') }}</p>
            </section>
        </div>
    </main>
@endsection
