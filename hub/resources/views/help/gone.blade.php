@extends('help.layout')
@section('title', __('Esta respuesta ya no está').' · '.$business)
@section('content')
    <div class="hero small"><div class="wrap">@include('help._search')</div></div>
    <main id="contenido" class="wrap" tabindex="-1">
        <h1 class="title">{{ __('Esta respuesta ya no está') }}</h1>
        <p class="muted">{{ __('La quitaron o el enlace no está completo. Búscala arriba o mira los temas.') }}</p>
        <section>@include('help._topics', ['topics' => array_map(fn (array $t): array => ['rows' => array_slice($t['rows'], 0, 3)] + $t, $topics)])</section>
        @include('help._ways')
    </main>
@endsection
