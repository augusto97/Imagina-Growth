@extends('help.layout')
@section('title', $title)
@if ($intro)
    @section('summary', $intro)
@endif
@section('content')
    <div class="hero">
        <div class="wrap">
            <h1>{{ $title }}</h1>
            @if ($topics !== [])
                <p>{{ $intro ?? __('Busca tu pregunta o elige un tema.') }}</p>
                @include('help._search')
            @endif
        </div>
    </div>
    <main id="contenido" class="wrap" tabindex="-1">
        @if ($topics === [])
            <section class="card none">
                <h2 class="sub">{{ __('Estamos preparando esta página') }}</h2>
                <p>{{ __('Pronto vas a encontrar aquí las respuestas a las preguntas de siempre.') }}</p>
            </section>
        @else
            @include('help._topics')
        @endif
        @include('help._ways', ['heading' => $topics === [] ? __('¿Necesitas ayuda ahora?') : null])
    </main>
@endsection
